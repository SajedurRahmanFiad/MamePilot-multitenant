
import React, { useCallback, useRef } from 'react';
import { useLocation, useNavigate, useSearchParams } from 'react-router-dom';
import { useQueryClient } from '@tanstack/react-query';
import { Customer, hasAdminAccess, isEmployeeRole } from '../types';
import { formatCurrency, ICONS } from '../constants';
import { Button, CustomerCreateModal, Table, TableCell, IconButton, TableLoadingSkeleton } from '../components';
import DynamicFilterBar from '../components/DynamicFilterBar';
import FilterBar, { FilterRange } from '../components/FilterBar';
import Pagination from '../src/components/Pagination';
import { theme } from '../theme';
import { useCustomersPage, useSystemDefaults, useUsersMini, useCustomerFilterOptions, useCourierSettings } from '../src/hooks/useQueries';
import { useDeleteCustomer, useCheckFraudCourierHistory } from '../src/hooks/useMutations';
import { useToastNotifications } from '../src/contexts/ToastContext';
import { useAuth } from '../src/contexts/AuthProvider';
import { useUrlSyncedSearchQuery } from '../src/hooks/useUrlSyncedSearchQuery';
import { DEFAULT_PAGE_SIZE, fetchCustomerById, getErrorMessage } from '../src/services/supabaseQueries';
import { useMemo, useEffect } from 'react';
import { isTempId } from '../src/utils/optimisticIdMap';
import { buildHistoryBackState, getPositivePageParam } from '../src/utils/navigation';
import { useRolePermissions } from '../src/hooks/useRolePermissions';
import { decodeDynamicTextFilterValue, encodeDynamicTextFilterValue, normalizePhoneSearchValue } from '../utils';
import { useSubscriptionReadOnly } from '../src/contexts/SubscriptionReadOnlyContext';
import { WRITE_FREEZE_ENABLED, WRITE_FREEZE_MESSAGE } from '../src/config/incidentMode';
import { useCapabilities } from '../src/hooks/useCapabilities';
import { getBusinessTerminology } from '../src/utils/businessMode';

const Customers: React.FC = () => {
  const navigate = useNavigate();
  const location = useLocation();
  const queryClient = useQueryClient();
  const toast = useToastNotifications();
  const { user } = useAuth();
  const { settings: capabilitySettings, hasCapability } = useCapabilities(Boolean(user));
  const terminology = getBusinessTerminology(capabilitySettings?.businessMode);
  const entityLabel = terminology.customer;
  const entityPlural = terminology.customers;
  const { isReadOnly, showReadOnlyWarning } = useSubscriptionReadOnly();
  const openCreateRequested = Boolean((location.state as { openCreateCustomer?: boolean } | null)?.openCreateCustomer);
  const [isCreateCustomerOpen, setIsCreateCustomerOpen] = React.useState(openCreateRequested);
  const {
    data: systemDefaults,
    isPending: systemDefaultsLoading,
    isError: systemDefaultsError,
  } = useSystemDefaults();
  const pageSize = systemDefaults?.recordsPerPage || DEFAULT_PAGE_SIZE;
  const canLoadCustomers = !systemDefaultsLoading || !!systemDefaults || systemDefaultsError;
  const [searchParams, setSearchParams] = useSearchParams();
  const currentSearchParams = searchParams.toString();
  const urlPage = getPositivePageParam(searchParams.get('page'));
  const { searchQuery, setSearchQuery } = useUrlSyncedSearchQuery(searchParams.get('search') || '');
  const [syncedSearchParams, setSyncedSearchParams] = React.useState<string | null>(null);
  const shouldHydrateFromUrl = syncedSearchParams !== currentSearchParams;
  const [page, setPage] = React.useState<number>(urlPage);
  const previousSearchQueryRef = React.useRef(searchQuery);
  const effectivePage = shouldHydrateFromUrl ? urlPage : page;
  const { data: users = [] } = useUsersMini();
  const handleRefreshCustomers = useCallback(() => {
    queryClient.refetchQueries({ queryKey: ['customers'], exact: false, type: 'active' });
  }, [queryClient]);
  const handleOpenCreateCustomer = useCallback(() => {
    if (isReadOnly) {
      showReadOnlyWarning();
      return;
    }
    if (!WRITE_FREEZE_ENABLED) setIsCreateCustomerOpen(true);
  }, [isReadOnly, showReadOnlyWarning]);
  const handleCloseCreateCustomer = useCallback(() => {
    setIsCreateCustomerOpen(false);
    const currentState = (location.state || {}) as Record<string, unknown>;
    if (!currentState.openCreateCustomer) return;
    const { openCreateCustomer: _ignored, ...remainingState } = currentState;
    navigate(`${location.pathname}${location.search}`, {
      replace: true,
      state: Object.keys(remainingState).length > 0 ? remainingState : null,
    });
  }, [location.pathname, location.search, location.state, navigate]);
  const deleteCustomerMutation = useDeleteCustomer();
  const { data: customerFilterOpts } = useCustomerFilterOptions();
  const isAdmin = hasAdminAccess(user?.role);
  const { can } = useRolePermissions();
  const canCreateCustomers = can('customers.create');
  const canEditCustomers = can('customers.edit');
  const canDeleteCustomers = can('customers.delete');
  const canUseFraudChecker = can('fraudChecker.check') && hasCapability('fraud_checker');
  const { data: courierSettings } = useCourierSettings();
  const fraudSettings = courierSettings?.fraudChecker;
  const fraudCheckerConfigured = fraudSettings?.provider === 'fraudspy'
    ? Boolean(fraudSettings.fraudspyApiKeyConfigured || fraudSettings.fraudspyApiKey?.trim() || fraudSettings.apiKeyConfigured || fraudSettings.apiKey?.trim())
    : Boolean(fraudSettings?.apiKeyConfigured || fraudSettings?.apiKey?.trim());
  const fraudCheckMutation = useCheckFraudCourierHistory();
  const [calculatingCustomerId, setCalculatingCustomerId] = React.useState<string | null>(null);
  const [ratingOverrides, setRatingOverrides] = React.useState<Record<string, number>>({});

  const handleCalculateRating = React.useCallback((customer: Customer) => {
    if (isReadOnly) {
      showReadOnlyWarning();
      return;
    }
    if (!canUseFraudChecker) {
      toast.warning('You do not have permission to use the Fraud Checker.');
      return;
    }
    if (!fraudCheckerConfigured) {
      toast.warning('Courier history is not available yet. Ask an administrator to configure it in Settings.');
      return;
    }
    const phone = normalizePhoneSearchValue(customer.phone);
    if (!/^0\d{10}$/.test(phone)) {
      toast.warning('A valid 11-digit phone number starting with 0 is required.');
      return;
    }

    setCalculatingCustomerId(customer.id);
    fraudCheckMutation.mutate(
      { phone, customerId: customer.id },
      {
        onSuccess: (result) => {
          const percentage = Math.max(0, Math.min(100, Number(result.summary?.successRatio ?? 0)));
          setRatingOverrides((current) => ({ ...current, [customer.id]: percentage }));
          setCalculatingCustomerId(null);
          toast.success(`Fraud rating calculated: ${Math.round(percentage)}%.`);
          queryClient.invalidateQueries({ queryKey: ['customers'], exact: false, type: 'active' });
        },
        onError: (error) => {
          setCalculatingCustomerId(null);
          toast.error(getErrorMessage(error));
        },
      },
    );
  }, [canUseFraudChecker, fraudCheckMutation, fraudCheckerConfigured, isReadOnly, queryClient, showReadOnlyWarning, toast]);

  useEffect(() => {
    if (openCreateRequested) setIsCreateCustomerOpen(true);
  }, [location.key, openCreateRequested]);

  const [createdByFilter, setCreatedByFilter] = React.useState<string>('all');
  const [createdByNotFilter, setCreatedByNotFilter] = React.useState<string>('');
  const [nameFilter, setNameFilter] = React.useState<string>('');
  const [nameNotFilter, setNameNotFilter] = React.useState<string>('');
  const [phoneFilter, setPhoneFilter] = React.useState<string>('');
  const [phoneNotFilter, setPhoneNotFilter] = React.useState<string>('');
  const [addressFilter, setAddressFilter] = React.useState<string>('');
  const [addressNotFilter, setAddressNotFilter] = React.useState<string>('');
  const [totalOrdersFilter, setTotalOrdersFilter] = React.useState<{ operator: string; value: string } | null>(null);
  const [dueAmountFilter, setDueAmountFilter] = React.useState<{ operator: string; value: string } | null>(null);
  const includedCreatorIds = useMemo(() => {
    const requireMatch = (ids: string[]) => ids.length > 0 ? ids : ['__no_matching_creator__'];
    if (createdByFilter === 'all') return undefined;
    if (createdByFilter === 'admins') return requireMatch(users.filter((u) => u.role === 'Admin').map((u) => u.id));
    if (createdByFilter === 'employees') return requireMatch(users.filter((u) => isEmployeeRole(u.role)).map((u) => u.id));
    if (createdByFilter === 'developers') return requireMatch(users.filter((u) => u.role === 'Developer').map((u) => u.id));
    return [createdByFilter];
  }, [createdByFilter, users]);
  const excludedCreatorIds = useMemo(() => {
    if (!createdByNotFilter) return undefined;
    if (createdByNotFilter === 'admins') return users.filter((u) => u.role === 'Admin').map((u) => u.id);
    if (createdByNotFilter === 'employees') return users.filter((u) => isEmployeeRole(u.role)).map((u) => u.id);
    if (createdByNotFilter === 'developers') return users.filter((u) => u.role === 'Developer').map((u) => u.id);
    return [createdByNotFilter];
  }, [createdByNotFilter, users]);
  const { data: customersPage, isFetching, error } = useCustomersPage(effectivePage, pageSize, searchQuery, {
    createdByIds: includedCreatorIds,
    createdByNotIds: excludedCreatorIds,
    name: nameFilter || undefined,
    nameNot: nameNotFilter || undefined,
    phone: phoneFilter || undefined,
    phoneNot: phoneNotFilter || undefined,
    address: addressFilter || undefined,
    addressNot: addressNotFilter || undefined,
    totalOrders: totalOrdersFilter || undefined,
    dueAmount: dueAmountFilter || undefined,
  }, { enabled: canLoadCustomers });
  const customers = customersPage?.data ?? [];
  const total = customersPage?.count ?? 0;
  const totalPages = Math.max(1, Math.ceil(total / pageSize));

  const nameOptions = useMemo(() => {
    return customerFilterOpts?.names || [];
  }, [customerFilterOpts]);

  const phoneOptions = useMemo(() => {
    return customerFilterOpts?.phones || [];
  }, [customerFilterOpts]);

  const addressOptions = useMemo(() => {
    return customerFilterOpts?.addresses || [];
  }, [customerFilterOpts]);

  const customerFilterDefinitions = useMemo(() => {
    const userOptions = [
      { value: 'admins', label: 'Admins' },
      { value: 'employees', label: 'Employees' },
      { value: 'developers', label: 'Developers' },
      ...users
        .slice()
        .sort((a, b) => a.role.localeCompare(b.role))
        .map((u) => ({ value: u.id, label: `${u.role}: ${u.name}` })),
    ];

    return [
      {
        type: 'Created by',
        operators: ['=', '≠'] as const,
        renderOptions: (query: string) => {
          const normalized = query.trim().toLowerCase();
          return normalized
            ? userOptions.filter((option) => option.label.toLowerCase().includes(normalized))
            : userOptions;
        },
      },
      {
        type: 'Name',
        operators: ['=', '≠', 'contains', 'does not contain'] as const,
        allowCustomValue: true,
        renderOptions: (query: string) => {
          const normalized = query.trim().toLowerCase();
          return nameOptions
            .filter((value) => value.toLowerCase().includes(normalized))
            .map((value) => ({ value, label: value }));
        },
      },
      {
        type: 'Phone',
        operators: ['=', '≠', 'contains', 'does not contain'] as const,
        allowCustomValue: true,
        renderOptions: (query: string) => {
          const normalized = query.trim().toLowerCase();
          return phoneOptions
            .filter((value) => value.toLowerCase().includes(normalized))
            .map((value) => ({ value, label: value }));
        },
      },
      {
        type: 'Address',
        operators: ['=', '≠', 'contains', 'does not contain'] as const,
        allowCustomValue: true,
        renderOptions: (query: string) => {
          const normalized = query.trim().toLowerCase();
          return addressOptions
            .filter((value) => value.toLowerCase().includes(normalized))
            .map((value) => ({ value, label: value }));
        },
      },
      {
        type: 'Total Orders',
        operators: ['=', '≠', '<', '>'] as const,
        valueType: 'number' as const,
        allowCustomValue: true,
      },
      {
        type: 'Due Amount',
        operators: ['=', '≠', '<', '>'] as const,
        valueType: 'number' as const,
        allowCustomValue: true,
      },
    ];
  }, [users, nameOptions, phoneOptions, addressOptions]);

  const initialFilters = useMemo(() => {
    const filters = [];
    const decodeText = (encoded: string, negative = false) => {
      const { contains, value } = decodeDynamicTextFilterValue(encoded);
      return {
        operator: contains ? (negative ? 'does not contain' : 'contains') : (negative ? '≠' : '='),
        value,
      };
    };
    if (createdByFilter !== 'all') {
      const user = users.find((u) => u.id === createdByFilter);
      const display = createdByFilter === 'admins' ? 'Admins'
        : createdByFilter === 'employees' ? 'Employees'
        : user ? `${user.role}: ${user.name}` : createdByFilter;
      filters.push({ id: 'created-by', type: 'Created by', operator: '=' as const, value: createdByFilter, display });
    }
    if (createdByNotFilter) {
      const user = users.find((u) => u.id === createdByNotFilter);
      const display = createdByNotFilter === 'admins' ? 'Admins'
        : createdByNotFilter === 'employees' ? 'Employees'
          : createdByNotFilter === 'developers' ? 'Developers'
            : user ? `${user.role}: ${user.name}` : createdByNotFilter;
      filters.push({ id: 'created-by-not', type: 'Created by', operator: '≠' as const, value: createdByNotFilter, display });
    }
    if (nameFilter) {
      filters.push({ id: 'name', type: 'Name', ...decodeText(nameFilter) });
    }
    if (nameNotFilter) {
      filters.push({ id: 'name-not', type: 'Name', ...decodeText(nameNotFilter, true) });
    }
    if (phoneFilter) {
      filters.push({ id: 'phone', type: 'Phone', ...decodeText(phoneFilter) });
    }
    if (phoneNotFilter) {
      filters.push({ id: 'phone-not', type: 'Phone', ...decodeText(phoneNotFilter, true) });
    }
    if (addressFilter) {
      filters.push({ id: 'address', type: 'Address', ...decodeText(addressFilter) });
    }
    if (addressNotFilter) {
      filters.push({ id: 'address-not', type: 'Address', ...decodeText(addressNotFilter, true) });
    }
    if (totalOrdersFilter) {
      filters.push({ id: 'total-orders', type: 'Total Orders', operator: totalOrdersFilter.operator as any, value: totalOrdersFilter.value });
    }
    if (dueAmountFilter) {
      filters.push({ id: 'due-amount', type: 'Due Amount', operator: dueAmountFilter.operator as any, value: dueAmountFilter.value });
    }
    return filters;
  }, [createdByFilter, createdByNotFilter, nameFilter, nameNotFilter, phoneFilter, phoneNotFilter, addressFilter, addressNotFilter, totalOrdersFilter, dueAmountFilter, users]);

  // Track location to detect browser back navigation
  const previousLocationRef = useRef<string>(location.pathname + location.search);
  const [isNavigatingViaHistory, setIsNavigatingViaHistory] = React.useState(false);

  React.useEffect(() => {
    const currentLocation = location.pathname + location.search;
    const prevLocation = previousLocationRef.current;

    // Detect back navigation: same pathname but different search params
    if (
      location.pathname === prevLocation.split('?')[0] &&
      currentLocation !== prevLocation &&
      location.search !== ''
    ) {
      setIsNavigatingViaHistory(true);
      const timer = setTimeout(() => setIsNavigatingViaHistory(false), 0);
      previousLocationRef.current = currentLocation;
      return () => clearTimeout(timer);
    }

    previousLocationRef.current = currentLocation;
  }, [location.pathname, location.search]);

  useEffect(() => {
    if (!shouldHydrateFromUrl) return;

    setPage(urlPage);
    setSyncedSearchParams(currentSearchParams);
  }, [shouldHydrateFromUrl, urlPage, currentSearchParams]);

  useEffect(() => {
    if (shouldHydrateFromUrl) {
      previousSearchQueryRef.current = searchQuery;
      return;
    }

    if (previousSearchQueryRef.current !== searchQuery) {
      setPage(1);
      previousSearchQueryRef.current = searchQuery;
    }
  }, [searchQuery, shouldHydrateFromUrl]);

  useEffect(() => {
    if (shouldHydrateFromUrl || isNavigatingViaHistory) return;

    const params: Record<string, string> = {};
    if (effectivePage > 1) params.page = String(effectivePage);
    if (searchQuery) params.search = searchQuery;

    if (new URLSearchParams(params).toString() !== currentSearchParams) {
      setSearchParams(params, { replace: true });
    }
  }, [shouldHydrateFromUrl, isNavigatingViaHistory, effectivePage, searchQuery, currentSearchParams, setSearchParams]);

  const filteredCustomers = customers;

  const handleDelete = async (customerId: string) => {
    if (!confirm(`Move this ${terminology.customerLower} to the recycle bin? You can restore it later.`)) return;

    // If this is an optimistic local-only item (temp id), remove it from the cache
    if (isTempId(customerId)) {
      queryClient.setQueryData(['customers'], (old: any[] | undefined) => {
        if (!old) return old;
        return old.filter(c => c.id !== customerId);
      });
      toast.success(`${terminology.customer} removed from this list.`);
      return;
    }

    try {
      await deleteCustomerMutation.mutateAsync(customerId);
      toast.success(`${terminology.customer} moved to the recycle bin`);
    } catch (err) {
      console.error('Failed to delete customer:', err);
      const msg = getErrorMessage(err);
      if (msg.includes('fk_orders_customer') || msg.toLowerCase().includes('orders')) {
        toast.error('Cannot delete customer: this customer is referenced by one or more orders. Delete or reassign those orders first.');
      } else {
        toast.error(`Failed to delete customer: ${msg}`);
      }
    }
  };

  return (
    <div className="space-y-6">
      <div className="flex flex-col-reverse sm:flex-row sm:items-center justify-between gap-3 sm:gap-4">
        <div className="flex-1 min-w-0">
          <DynamicFilterBar
          filterDefinitions={customerFilterDefinitions}
          initialFilters={initialFilters}
          users={users}
          freeTextLabel={entityPlural}
          rawSearchValue={searchQuery}
          onRawSearchChange={setSearchQuery}
          onApply={(appliedFilters) => {
          setPage(1);
          const encodeTextValue = (filter: { operator: string; value: string }) =>
            encodeDynamicTextFilterValue(filter.value, filter.operator.includes('contain'));
          
          const createdByFilter = appliedFilters.find((f) => f.type === 'Created by' && f.operator === '=');
          const createdByNotFilter = appliedFilters.find((f) => f.type === 'Created by' && f.operator === '≠');
          setCreatedByFilter(createdByFilter?.value ?? 'all');
          setCreatedByNotFilter(createdByNotFilter?.value ?? '');
          
          const nameFilter = appliedFilters.find((f) => f.type === 'Name' && (f.operator === '=' || f.operator === 'contains'));
          const nameNotFilter = appliedFilters.find((f) => f.type === 'Name' && (f.operator === '≠' || f.operator === 'does not contain'));
          setNameFilter(nameFilter ? encodeTextValue(nameFilter) : '');
          setNameNotFilter(nameNotFilter ? encodeTextValue(nameNotFilter) : '');
          
          const phoneFilter = appliedFilters.find((f) => f.type === 'Phone' && (f.operator === '=' || f.operator === 'contains'));
          const phoneNotFilter = appliedFilters.find((f) => f.type === 'Phone' && (f.operator === '≠' || f.operator === 'does not contain'));
          setPhoneFilter(phoneFilter ? encodeTextValue(phoneFilter) : '');
          setPhoneNotFilter(phoneNotFilter ? encodeTextValue(phoneNotFilter) : '');
          
          const addressFilter = appliedFilters.find((f) => f.type === 'Address' && (f.operator === '=' || f.operator === 'contains'));
          const addressNotFilter = appliedFilters.find((f) => f.type === 'Address' && (f.operator === '≠' || f.operator === 'does not contain'));
          setAddressFilter(addressFilter ? encodeTextValue(addressFilter) : '');
          setAddressNotFilter(addressNotFilter ? encodeTextValue(addressNotFilter) : '');
          
          const totalOrdersFilter = appliedFilters.find((f) => f.type === 'Total Orders');
          setTotalOrdersFilter(totalOrdersFilter ? { operator: totalOrdersFilter.operator, value: totalOrdersFilter.value } : null);
          
          const dueAmountFilter = appliedFilters.find((f) => f.type === 'Due Amount');
          setDueAmountFilter(dueAmountFilter ? { operator: dueAmountFilter.operator, value: dueAmountFilter.value } : null);
          }}
          />
        </div>
        <button
          onClick={handleRefreshCustomers}
          disabled={isFetching}
          className="hidden items-center gap-1.5 rounded-xl border border-gray-100 bg-white px-3 py-2.5 text-sm font-bold text-gray-500 shadow-sm transition-all hover:bg-gray-50 disabled:opacity-50 sm:flex"
          title="Refresh"
        >
          <svg className={`w-4 h-4 ${isFetching ? 'animate-spin' : ''}`} fill="none" stroke="currentColor" viewBox="0 0 24 24"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M4 4v5h.582m15.356 2A8.001 8.001 0 004.582 9m0 0H9m11 11v-5h-.581m0 0a8.003 8.003 0 01-15.357-2m15.357 2H15" /></svg>
          Refresh
        </button>
        {canCreateCustomers && (
          <Button
            onClick={handleOpenCreateCustomer}
            variant="primary"
            size="md"
            icon={ICONS.Plus}
            mobileFabLabel={`New ${entityLabel.toLowerCase()}`}
            disabled={WRITE_FREEZE_ENABLED}
            title={WRITE_FREEZE_ENABLED ? WRITE_FREEZE_MESSAGE : undefined}
          >
            New {entityLabel}
          </Button>
        )}
      </div>
      {error && (
            <div className="p-4 bg-red-50 border border-red-200 rounded-lg">
              <p className="text-red-800"><strong>Error loading customers:</strong> {error instanceof Error ? error.message : String(error)}</p>
            </div>
          )}

      <Table
        columns={[
          {
            key: 'name',
            label: `${entityLabel} Name`,
            nowrap: true,
            render: (_, customer) => (
              <div className="flex min-w-max items-center gap-3">
                <img
                  src="/uploads/Empty_avatar.png"
                  alt={customer.name}
                  className="w-10 h-10 rounded-full object-cover border"
                />
                <div>
                  <span className="block whitespace-nowrap font-bold text-gray-900">{customer.name}</span>
                  <p className="text-xs text-gray-400 truncate max-w-[200px]">{customer.address}</p>
                </div>
              </div>
            ),
          },
          {
            key: 'phone',
            label: 'Contact',
            nowrap: true,
            render: (phone) => <span className="whitespace-nowrap text-sm font-medium text-gray-700">{phone}</span>,
          },
          {
            key: 'totalOrders',
            label: 'Total Orders',
            align: 'center' as const,
            nowrap: true,
            render: (count) => (
              <span className="px-2 py-1 bg-gray-100 rounded-lg text-xs font-bold text-gray-600">
                {count}
              </span>
            ),
          },
          {
            key: 'dueAmount',
            label: 'Due Amount',
            align: 'right' as const,
            nowrap: true,
            render: (amount) => (
              <span className={`font-bold ${amount > 0 ? 'text-red-500' : 'text-green-500'}`}>
                {formatCurrency(amount)}
              </span>
            ),
          },
          {
            key: 'fraudCheckPercentage',
            label: 'Rating',
            align: 'center' as const,
            nowrap: true,
            render: (_customerId: string, customer: Customer) => {
              const isCalculating = calculatingCustomerId === customer.id;
              if (isCalculating) {
                return (
                  <div
                    role="status"
                    aria-label="Calculating fraud rating"
                    className="flex h-12 w-12 items-center justify-center gap-1 rounded-full border border-gray-200 bg-gray-50"
                  >
                    {[0, 120, 240].map((delay) => (
                      <span
                        key={delay}
                        aria-hidden="true"
                        className="h-1.5 w-1.5 motion-safe:animate-bounce rounded-full bg-gray-500"
                        style={{ animationDelay: `${delay}ms` }}
                      />
                    ))}
                  </div>
                );
              }

              const phone = normalizePhoneSearchValue(customer.phone);
              const storedPhone = normalizePhoneSearchValue(customer.fraudCheckPhone || '');
              const storedMatchesPhone = !storedPhone || storedPhone === phone;
              const percentage = ratingOverrides[customer.id]
                ?? (storedMatchesPhone ? customer.fraudCheckPercentage : null);

              if (percentage == null) {
                return (
                  <button
                    type="button"
                    onClick={(event) => {
                      event.stopPropagation();
                      handleCalculateRating(customer);
                    }}
                    disabled={!canUseFraudChecker || !fraudCheckerConfigured || !/^0\d{10}$/.test(phone) || WRITE_FREEZE_ENABLED}
                    title={!fraudCheckerConfigured
                      ? 'Fraud Checker is not configured'
                      : !/^0\d{10}$/.test(phone)
                        ? 'A valid Bangladeshi phone number is required'
                        : 'Calculate fraud rating'}
                    className="min-h-8 rounded-lg border border-gray-200 bg-white px-2.5 py-1.5 text-xs font-bold text-gray-700 transition-colors hover:bg-gray-50 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-gray-700 disabled:cursor-not-allowed disabled:opacity-50"
                  >
                    Calculate
                  </button>
                );
              }

              const normalizedPercentage = Math.max(0, Math.min(100, Number(percentage)));
              const roundedPercentage = Math.round(normalizedPercentage);
              const hue = normalizedPercentage * 1.2;
              const radius = 19;
              const circumference = 2 * Math.PI * radius;
              const dashOffset = circumference * (1 - normalizedPercentage / 100);

              return (
                <div
                  role="img"
                  aria-label={`Fraud rating ${roundedPercentage}%`}
                  title={`Fraud rating ${roundedPercentage}%`}
                  className="relative mx-auto h-12 w-12"
                >
                  <svg className="h-12 w-12 -rotate-90" viewBox="0 0 48 48" aria-hidden="true">
                    <circle cx="24" cy="24" r={radius} fill="none" stroke="#e5e7eb" strokeWidth="5" />
                    <circle
                      cx="24"
                      cy="24"
                      r={radius}
                      fill="none"
                      stroke={`hsl(${hue} 72% 42%)`}
                      strokeWidth="5"
                      strokeLinecap="round"
                      strokeDasharray={circumference}
                      strokeDashoffset={dashOffset}
                    />
                  </svg>
                  <span className="absolute inset-0 flex items-center justify-center text-xs font-black text-gray-800">
                    {roundedPercentage}%
                  </span>
                </div>
              );
            },
          },
          ...(canEditCustomers || canDeleteCustomers
            ? [{
                key: 'id',
                label: 'Actions',
                align: 'right' as const,
                nowrap: true,
                render: (customerId: string) => (
                  <div className="justify-end flex items-center gap-2">
                    {canEditCustomers && (
                      <IconButton
                        icon={ICONS.Edit}
                        variant="primary"
                        title="Edit"
                        onClick={(e) => {
                          e.stopPropagation();
                          navigate(`/customers/edit/${customerId}`);
                        }}
                      />
                    )}
                    {canDeleteCustomers && (
                      <IconButton
                        icon={ICONS.Delete}
                        variant="danger"
                        title="Delete"
                        onClick={(e) => {
                          e.stopPropagation();
                          handleDelete(customerId);
                        }}
                      />
                    )}
                  </div>
                ),
              }]
            : []),
        ]}
        data={filteredCustomers}
        loading={!canLoadCustomers || isFetching}
        onRowHover={(customer) => {
          queryClient.prefetchQuery({
            queryKey: ['customer', customer.id],
            queryFn: () => fetchCustomerById(customer.id),
            staleTime: 5 * 60 * 1000,
          }).catch(() => {});
        }}
        onRowClick={(customer) => navigate(`/customers/${customer.id}`, { state: buildHistoryBackState(location) })}
        emptyMessage={`No ${entityPlural.toLowerCase()} found`}
        mobileEmptyState={{
          entityName: entityLabel.toLowerCase(),
          entityPlural: entityPlural.toLowerCase(),
          onCreate: canCreateCustomers ? handleOpenCreateCustomer : undefined,
          disabled: WRITE_FREEZE_ENABLED,
        }}
      />
      <Pagination
        page={effectivePage}
        totalPages={totalPages}
        pageSize={pageSize}
        totalItems={total}
        itemLabel={entityPlural.toLowerCase()}
        onPageChange={(p) => setPage(p)}
        disabled={isFetching}
      />
      {isCreateCustomerOpen && <CustomerCreateModal isOpen onClose={handleCloseCreateCustomer} />}
    </div>
  );
};

export default Customers;


