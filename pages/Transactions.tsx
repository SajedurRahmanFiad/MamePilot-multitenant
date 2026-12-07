import React, { useCallback, useEffect, useMemo, useState } from 'react';
import { useLocation, useNavigate, useSearchParams } from 'react-router-dom';
import { useQueryClient } from '@tanstack/react-query';
import PortalMenu from '../components/PortalMenu';
import { Transaction, hasAdminAccess, isEmployeeRole } from '../types';
import { formatCurrency, ICONS } from '../constants';
import FilterBar, { FilterRange } from '../components/FilterBar';
import DynamicFilterBar from '../components/DynamicFilterBar';
import { Button, TableLoadingSkeleton } from '../components';
import MobileActionFab from '../components/MobileActionFab';
import { useTransactionsPage, useUsersMini, useCategories, useSystemDefaults, useTransactionFilterOptions } from '../src/hooks/useQueries';
import Pagination from '../src/components/Pagination';
import { useToastNotifications } from '../src/contexts/ToastContext';
import { DEFAULT_PAGE_SIZE } from '../src/services/supabaseQueries';
import { useUrlSyncedSearchQuery } from '../src/hooks/useUrlSyncedSearchQuery';
import { buildHistoryBackState, getPositivePageParam } from '../src/utils/navigation';
import { useRolePermissions } from '../src/hooks/useRolePermissions';
import { useDeleteTransaction, useReviewTransactionApproval } from '../src/hooks/useMutations';
import { decodeDynamicTextFilterValue, encodeDynamicTextFilterValue, formatDateTimeParts, getDateTimeFilters, openAttachmentPreview } from '../utils';

const Transactions: React.FC = () => {
  const navigate = useNavigate();
  const location = useLocation();
  const queryClient = useQueryClient();
  const toast = useToastNotifications();
  const { can, isAdminAccessUser } = useRolePermissions();
  const canCreateTransactions = can('transactions.create');
  const canEditTransactions = can('transactions.edit');
  const canDeleteTransactions = can('transactions.delete');
  const canReviewApprovals = isAdminAccessUser;
  const {
    data: systemDefaults,
    isPending: systemDefaultsLoading,
    isError: systemDefaultsError,
  } = useSystemDefaults();
  const pageSize = systemDefaults?.recordsPerPage || DEFAULT_PAGE_SIZE;
  const canLoadTransactions = !systemDefaultsLoading || !!systemDefaults || systemDefaultsError;
  const [searchParams, setSearchParams] = useSearchParams();
  const currentSearchParams = searchParams.toString();
  const urlPage = getPositivePageParam(searchParams.get('page'));
  const urlFilterRange = (searchParams.get('range') as FilterRange | null) || 'All Time';
  const urlCustomDates = {
    from: searchParams.get('from') || '',
    to: searchParams.get('to') || '',
  };
  const urlTypeTab = (searchParams.get('type') as 'All' | 'Income' | 'Expense' | 'Transfer' | null) || 'All';
  const urlTypeNotFilter = searchParams.get('typeNot') || '';
  const urlCreatedByFilter = searchParams.get('createdBy') || 'all';
  const urlCreatedByNotFilter = searchParams.get('createdByNot') || '';
  const urlCategoryFilter = searchParams.get('category') || 'all';
  const urlCategoryNotFilter = searchParams.get('categoryNot') || '';
  const urlAccountFilter = searchParams.get('account') || '';
  const urlAccountNotFilter = searchParams.get('accountNot') || '';
  const urlContactFilter = searchParams.get('contact') || '';
  const urlContactNotFilter = searchParams.get('contactNot') || '';
  const urlPaymentMethodFilter = searchParams.get('paymentMethod') || '';
  const urlPaymentMethodNotFilter = searchParams.get('paymentMethodNot') || '';
  const urlApprovalStatusFilter = searchParams.get('approvalStatus') || '';
  const urlApprovalStatusNotFilter = searchParams.get('approvalStatusNot') || '';
  const { searchQuery, setSearchQuery } = useUrlSyncedSearchQuery(searchParams.get('search') || '');
  const [syncedSearchParams, setSyncedSearchParams] = useState<string | null>(null);
  const shouldHydrateFromUrl = syncedSearchParams !== currentSearchParams;
  const [filterRange, setFilterRange] = useState<FilterRange>(urlFilterRange);
  const [customDates, setCustomDates] = useState(urlCustomDates);
  const [typeTab, setTypeTab] = useState<'All' | 'Income' | 'Expense' | 'Transfer'>(urlTypeTab);
  const [createdByFilter, setCreatedByFilter] = useState<string>(urlCreatedByFilter);
  const [createdByNotFilter, setCreatedByNotFilter] = useState<string>(urlCreatedByNotFilter);
  const [categoryFilter, setCategoryFilter] = useState<string>(urlCategoryFilter);
  const [accountFilter, setAccountFilter] = useState<string>(urlAccountFilter);
  const [accountNotFilter, setAccountNotFilter] = useState<string>(urlAccountNotFilter);
  const [contactFilter, setContactFilter] = useState<string>(urlContactFilter);
  const [contactNotFilter, setContactNotFilter] = useState<string>(urlContactNotFilter);
  const [paymentMethodFilter, setPaymentMethodFilter] = useState<string>(urlPaymentMethodFilter);
  const [paymentMethodNotFilter, setPaymentMethodNotFilter] = useState<string>(urlPaymentMethodNotFilter);
  const [approvalStatusFilter, setApprovalStatusFilter] = useState<string>(urlApprovalStatusFilter);
  const [approvalStatusNotFilter, setApprovalStatusNotFilter] = useState<string>(urlApprovalStatusNotFilter);
  const [typeNotFilter, setTypeNotFilter] = useState<string>(urlTypeNotFilter);
  const [categoryNotFilter, setCategoryNotFilter] = useState<string>(urlCategoryNotFilter);
  const [page, setPage] = useState<number>(urlPage);
  const [hoveredRow, setHoveredRow] = useState<string | null>(null);
  const [openActionsMenu, setOpenActionsMenu] = useState<string | null>(null);
  const [anchorEl, setAnchorEl] = useState<HTMLElement | null>(null);
  const highlightedTransactionId = searchParams.get('highlightTx') || '';
  const previousSearchQueryRef = React.useRef(searchQuery);

  const { data: users = [] } = useUsersMini();
  const { data: allCategories = [] } = useCategories();

  useEffect(() => {
    if (!shouldHydrateFromUrl) return;

    setPage(urlPage);
    setFilterRange(urlFilterRange);
    setCustomDates(urlCustomDates);
    setTypeTab(urlTypeTab);
    setTypeNotFilter(urlTypeNotFilter);
    setCreatedByFilter(urlCreatedByFilter);
    setCreatedByNotFilter(urlCreatedByNotFilter);
    setCategoryFilter(urlCategoryFilter);
    setCategoryNotFilter(urlCategoryNotFilter);
    setAccountFilter(urlAccountFilter);
    setAccountNotFilter(urlAccountNotFilter);
    setContactFilter(urlContactFilter);
    setContactNotFilter(urlContactNotFilter);
    setPaymentMethodFilter(urlPaymentMethodFilter);
    setPaymentMethodNotFilter(urlPaymentMethodNotFilter);
    setApprovalStatusFilter(urlApprovalStatusFilter);
    setApprovalStatusNotFilter(urlApprovalStatusNotFilter);
    setSyncedSearchParams(currentSearchParams);
  }, [
    shouldHydrateFromUrl,
    urlPage,
    urlFilterRange,
    urlCustomDates,
    urlTypeTab,
    urlTypeNotFilter,
    urlCreatedByFilter,
    urlCreatedByNotFilter,
    urlCategoryFilter,
    urlCategoryNotFilter,
    urlAccountFilter,
    urlAccountNotFilter,
    urlContactFilter,
    urlContactNotFilter,
    urlPaymentMethodFilter,
    urlPaymentMethodNotFilter,
    urlApprovalStatusFilter,
    urlApprovalStatusNotFilter,
    currentSearchParams,
  ]);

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

  const effectivePage = shouldHydrateFromUrl ? urlPage : page;
  const effectiveFilterRange = shouldHydrateFromUrl ? urlFilterRange : filterRange;
  const effectiveCustomDates = shouldHydrateFromUrl ? urlCustomDates : customDates;
  const effectiveTypeTab = shouldHydrateFromUrl ? urlTypeTab : typeTab;
  const effectiveTypeNotFilter = shouldHydrateFromUrl ? urlTypeNotFilter : typeNotFilter;
  const effectiveCreatedByFilter = shouldHydrateFromUrl ? urlCreatedByFilter : createdByFilter;
  const effectiveCreatedByNotFilter = shouldHydrateFromUrl ? urlCreatedByNotFilter : createdByNotFilter;
  const effectiveCategoryFilter = shouldHydrateFromUrl ? urlCategoryFilter : categoryFilter;
  const effectiveCategoryNotFilter = shouldHydrateFromUrl ? urlCategoryNotFilter : categoryNotFilter;
  const effectiveAccountFilter = shouldHydrateFromUrl ? urlAccountFilter : accountFilter;
  const effectiveAccountNotFilter = shouldHydrateFromUrl ? urlAccountNotFilter : accountNotFilter;
  const effectiveContactFilter = shouldHydrateFromUrl ? urlContactFilter : contactFilter;
  const effectiveContactNotFilter = shouldHydrateFromUrl ? urlContactNotFilter : contactNotFilter;
  const effectivePaymentMethodFilter = shouldHydrateFromUrl ? urlPaymentMethodFilter : paymentMethodFilter;
  const effectivePaymentMethodNotFilter = shouldHydrateFromUrl ? urlPaymentMethodNotFilter : paymentMethodNotFilter;
  const effectiveApprovalStatusFilter = shouldHydrateFromUrl ? urlApprovalStatusFilter : approvalStatusFilter;
  const effectiveApprovalStatusNotFilter = shouldHydrateFromUrl ? urlApprovalStatusNotFilter : approvalStatusNotFilter;
  const timeFilters = useMemo(
    () => getDateTimeFilters(effectiveFilterRange, effectiveCustomDates),
    [effectiveFilterRange, effectiveCustomDates]
  );
  const categoryNameMap = useMemo(
    () => new Map(allCategories.map((category) => [category.id, category.name || (category.id === 'income_sales' ? 'Sales' : category.id)])),
    [allCategories]
  );
  const createdByIds = useMemo(() => {
    const requireMatch = (ids: string[]) => ids.length > 0 ? ids : ['__no_matching_creator__'];
    if (effectiveCreatedByFilter === 'all') return undefined;
    if (effectiveCreatedByFilter === 'admins') {
      return requireMatch(users.filter((user) => user.role === 'Admin').map((user) => user.id));
    }
    if (effectiveCreatedByFilter === 'employees') {
      return requireMatch(users.filter((user) => isEmployeeRole(user.role)).map((user) => user.id));
    }
    if (effectiveCreatedByFilter === 'developers') {
      return requireMatch(users.filter((user) => user.role === 'Developer').map((user) => user.id));
    }
    return [effectiveCreatedByFilter];
  }, [effectiveCreatedByFilter, users]);
  const createdByNotIds = useMemo(() => {
    if (!effectiveCreatedByNotFilter) return undefined;
    if (effectiveCreatedByNotFilter === 'admins') return users.filter((user) => user.role === 'Admin').map((user) => user.id);
    if (effectiveCreatedByNotFilter === 'employees') return users.filter((user) => isEmployeeRole(user.role)).map((user) => user.id);
    if (effectiveCreatedByNotFilter === 'developers') return users.filter((user) => user.role === 'Developer').map((user) => user.id);
    return [effectiveCreatedByNotFilter];
  }, [effectiveCreatedByNotFilter, users]);
  const categoryOptions = useMemo(() => {
    const optionMap = new Map<string, string>();
    const categoryTypes = effectiveTypeTab === 'All'
      ? ['Income', 'Expense']
      : effectiveTypeTab === 'Transfer'
        ? []
        : [effectiveTypeTab];

    allCategories
      .filter((category) => categoryTypes.includes(category.type))
      .forEach((category) => {
        optionMap.set(category.id, category.name || (category.id === 'income_sales' ? 'Sales' : category.id));
      });

    if (effectiveTypeTab === 'All' || effectiveTypeTab === 'Transfer') {
      optionMap.set('Transfer', 'Transfer');
    }

    if (effectiveTypeTab === 'All' || effectiveTypeTab === 'Expense') {
      optionMap.set('expense_purchases', optionMap.get('expense_purchases') || 'Purchases');
    }

    return Array.from(optionMap.entries())
      .map(([value, label]) => ({ value, label }))
      .sort((left, right) => left.label.localeCompare(right.label));
  }, [allCategories, effectiveTypeTab]);

  const allCategoryOptions = useMemo(() => {
    const optionMap = new Map<string, string>();
    allCategories.forEach((category) => {
      optionMap.set(category.id, category.name || (category.id === 'income_sales' ? 'Sales' : category.id));
    });
    optionMap.set('Transfer', 'Transfer');
    optionMap.set('expense_purchases', optionMap.get('expense_purchases') || 'Purchases');
    return Array.from(optionMap.entries())
      .map(([value, label]) => ({ value, label }))
      .sort((left, right) => left.label.localeCompare(right.label));
  }, [allCategories]);

  const handleRefreshTransactions = useCallback(() => {
    queryClient.refetchQueries({ queryKey: ['transactions'], exact: false, type: 'active' });
  }, [queryClient]);

  const { data: transactionsPage, isFetching: transactionsLoading } = useTransactionsPage(effectivePage, pageSize, {
    type: effectiveTypeTab === 'All' ? undefined : effectiveTypeTab,
    category: effectiveCategoryFilter === 'all' ? undefined : effectiveCategoryFilter,
    from: timeFilters.from,
    to: timeFilters.to,
    search: searchQuery,
    createdByIds,
    createdByNotIds,
    typeNot: effectiveTypeNotFilter || undefined,
    categoryNot: effectiveCategoryNotFilter || undefined,
    account: effectiveAccountFilter || undefined,
    accountNot: effectiveAccountNotFilter || undefined,
    contact: effectiveContactFilter || undefined,
    contactNot: effectiveContactNotFilter || undefined,
    paymentMethod: effectivePaymentMethodFilter || undefined,
    paymentMethodNot: effectivePaymentMethodNotFilter || undefined,
    approvalStatus: effectiveApprovalStatusFilter || undefined,
    approvalStatusNot: effectiveApprovalStatusNotFilter || undefined,
  }, {
    enabled: canLoadTransactions,
  });
  const transactions = transactionsPage?.data ?? [];
  const showTransactionsTableLoading = !canLoadTransactions || transactionsLoading;
  const totalTransactions = transactionsPage?.count ?? 0;
  const totalPages = Math.max(1, Math.ceil(totalTransactions / pageSize));
  const deleteTransactionMutation = useDeleteTransaction();
  const reviewTransactionApprovalMutation = useReviewTransactionApproval();
  const { data: transactionFilterOpts } = useTransactionFilterOptions();

  const accountOptions = useMemo(() => {
    return transactionFilterOpts?.accounts || [];
  }, [transactionFilterOpts]);

  const contactOptions = useMemo(() => {
    return transactionFilterOpts?.contacts || [];
  }, [transactionFilterOpts]);

  const paymentMethodOptions = useMemo(() => {
    return transactionFilterOpts?.paymentMethods || [];
  }, [transactionFilterOpts]);

  const transactionFilterDefinitions = useMemo(() => {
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
        type: 'Category',
        operators: ['=', '≠'] as const,
        renderOptions: (query: string) => {
          const normalized = query.trim().toLowerCase();
          return normalized
            ? allCategoryOptions.filter((option) => option.label.toLowerCase().includes(normalized))
            : allCategoryOptions;
        },
      },
      {
        type: 'Type',
        operators: ['=', '≠'] as const,
        values: ['Income', 'Expense', 'Transfer'],
      },
      {
        type: 'Account',
        operators: ['=', '≠', 'contains', 'does not contain'] as const,
        allowCustomValue: true,
        renderOptions: (query: string) => {
          const normalized = query.trim().toLowerCase();
          return accountOptions
            .filter((value) => value.toLowerCase().includes(normalized))
            .map((value) => ({ value, label: value }));
        },
      },
      {
        type: 'Contact',
        operators: ['=', '≠', 'contains', 'does not contain'] as const,
        allowCustomValue: true,
        renderOptions: (query: string) => {
          const normalized = query.trim().toLowerCase();
          return contactOptions
            .filter((value) => value.toLowerCase().includes(normalized))
            .map((value) => ({ value, label: value }));
        },
      },
      {
        type: 'Payment Method',
        operators: ['=', '≠', 'contains', 'does not contain'] as const,
        allowCustomValue: true,
        renderOptions: (query: string) => {
          const normalized = query.trim().toLowerCase();
          return paymentMethodOptions
            .filter((value) => value.toLowerCase().includes(normalized))
            .map((value) => ({ value, label: value }));
        },
      },
      {
        type: 'Approval Status',
        operators: ['=', '≠'] as const,
        values: ['approved', 'pending', 'declined'],
      },
    ];
  }, [users, allCategoryOptions, accountOptions, contactOptions, paymentMethodOptions]);

  const initialFilters = useMemo(() => {
    const filters = [];
    const decodeText = (encoded: string, negative = false) => {
      const { contains, value } = decodeDynamicTextFilterValue(encoded);
      return { operator: contains ? (negative ? 'does not contain' : 'contains') : (negative ? '≠' : '='), value };
    };
    if (effectiveCreatedByFilter !== 'all') {
      const user = users.find((u) => u.id === effectiveCreatedByFilter);
      const display = effectiveCreatedByFilter === 'admins' ? 'Admins'
        : effectiveCreatedByFilter === 'employees' ? 'Employees'
        : effectiveCreatedByFilter === 'developers' ? 'Developers'
        : user ? `${user.role}: ${user.name}` : effectiveCreatedByFilter;
      filters.push({ id: 'created-by', type: 'Created by', operator: '=' as const, value: effectiveCreatedByFilter, display });
    }
    if (effectiveCreatedByNotFilter) {
      const user = users.find((u) => u.id === effectiveCreatedByNotFilter);
      const display = effectiveCreatedByNotFilter === 'admins' ? 'Admins'
        : effectiveCreatedByNotFilter === 'employees' ? 'Employees'
          : effectiveCreatedByNotFilter === 'developers' ? 'Developers'
            : user ? `${user.role}: ${user.name}` : effectiveCreatedByNotFilter;
      filters.push({ id: 'created-by-not', type: 'Created by', operator: '≠' as const, value: effectiveCreatedByNotFilter, display });
    }
    const selectedCategoryIds = effectiveCategoryFilter === 'all' ? [] : effectiveCategoryFilter.split(',').filter(Boolean);
    selectedCategoryIds.forEach((value, index) => {
      const category = allCategoryOptions.find((c) => c.value === value);
      filters.push({ id: `category-${index}`, type: 'Category', operator: '=' as const, value, display: category?.label || (value === 'income_sales' ? 'Sales' : value) });
    });
    effectiveCategoryNotFilter.split(',').filter(Boolean).forEach((value, index) => {
      const category = allCategoryOptions.find((c) => c.value === value);
      filters.push({ id: `category-not-${index}`, type: 'Category', operator: '≠' as const, value, display: category?.label || (value === 'income_sales' ? 'Sales' : value) });
    });
    if (effectiveTypeTab !== 'All') {
      filters.push({ id: 'type', type: 'Type', operator: '=' as const, value: effectiveTypeTab });
    }
    if (effectiveTypeNotFilter) {
      filters.push({ id: 'type-not', type: 'Type', operator: '≠' as const, value: effectiveTypeNotFilter });
    }
    if (effectiveAccountFilter) {
      filters.push({ id: 'account', type: 'Account', ...decodeText(effectiveAccountFilter) });
    }
    if (effectiveAccountNotFilter) {
      filters.push({ id: 'account-not', type: 'Account', ...decodeText(effectiveAccountNotFilter, true) });
    }
    if (effectiveContactFilter) {
      filters.push({ id: 'contact', type: 'Contact', ...decodeText(effectiveContactFilter) });
    }
    if (effectiveContactNotFilter) {
      filters.push({ id: 'contact-not', type: 'Contact', ...decodeText(effectiveContactNotFilter, true) });
    }
    if (effectivePaymentMethodFilter) {
      filters.push({ id: 'payment-method', type: 'Payment Method', ...decodeText(effectivePaymentMethodFilter) });
    }
    if (effectivePaymentMethodNotFilter) {
      filters.push({ id: 'payment-method-not', type: 'Payment Method', ...decodeText(effectivePaymentMethodNotFilter, true) });
    }
    if (effectiveApprovalStatusFilter) {
      filters.push({ id: 'approval-status', type: 'Approval Status', operator: '=' as const, value: effectiveApprovalStatusFilter });
    }
    if (effectiveApprovalStatusNotFilter) {
      filters.push({ id: 'approval-status-not', type: 'Approval Status', operator: '≠' as const, value: effectiveApprovalStatusNotFilter });
    }
    return filters;
  }, [
    effectiveCreatedByFilter,
    effectiveCreatedByNotFilter,
    effectiveCategoryFilter,
    effectiveCategoryNotFilter,
    effectiveTypeTab,
    effectiveTypeNotFilter,
    effectiveAccountFilter,
    effectiveAccountNotFilter,
    effectiveContactFilter,
    effectiveContactNotFilter,
    effectivePaymentMethodFilter,
    effectivePaymentMethodNotFilter,
    effectiveApprovalStatusFilter,
    effectiveApprovalStatusNotFilter,
    users,
    allCategoryOptions,
  ]);

  useEffect(() => {
    if (shouldHydrateFromUrl || categoryFilter === 'all') return;
    if (categoryOptions.some((option) => option.value === categoryFilter)) return;

    setPage(1);
    setCategoryFilter('all');
  }, [categoryFilter, categoryOptions, shouldHydrateFromUrl]);

  useEffect(() => {
    if (shouldHydrateFromUrl) return;

    const params: Record<string, string> = {};
    if (effectivePage > 1) params.page = String(effectivePage);
    if (effectiveTypeTab !== 'All') params.type = effectiveTypeTab;
    if (effectiveTypeNotFilter) params.typeNot = effectiveTypeNotFilter;
    if (effectiveFilterRange !== 'All Time') params.range = effectiveFilterRange;
    if (effectiveCustomDates.from) params.from = effectiveCustomDates.from;
    if (effectiveCustomDates.to) params.to = effectiveCustomDates.to;
    if (effectiveCreatedByFilter !== 'all') params.createdBy = effectiveCreatedByFilter;
    if (effectiveCreatedByNotFilter) params.createdByNot = effectiveCreatedByNotFilter;
    if (effectiveCategoryFilter !== 'all') params.category = effectiveCategoryFilter;
    if (effectiveCategoryNotFilter) params.categoryNot = effectiveCategoryNotFilter;
    if (effectiveAccountFilter) params.account = effectiveAccountFilter;
    if (effectiveAccountNotFilter) params.accountNot = effectiveAccountNotFilter;
    if (effectiveContactFilter) params.contact = effectiveContactFilter;
    if (effectiveContactNotFilter) params.contactNot = effectiveContactNotFilter;
    if (effectivePaymentMethodFilter) params.paymentMethod = effectivePaymentMethodFilter;
    if (effectivePaymentMethodNotFilter) params.paymentMethodNot = effectivePaymentMethodNotFilter;
    if (effectiveApprovalStatusFilter) params.approvalStatus = effectiveApprovalStatusFilter;
    if (effectiveApprovalStatusNotFilter) params.approvalStatusNot = effectiveApprovalStatusNotFilter;
    if (searchQuery) params.search = searchQuery;

    if (new URLSearchParams(params).toString() !== currentSearchParams) {
      setSearchParams(params, { replace: true });
    }
  }, [
    shouldHydrateFromUrl,
    effectivePage,
    effectiveTypeTab,
    effectiveTypeNotFilter,
    effectiveFilterRange,
    effectiveCustomDates.from,
    effectiveCustomDates.to,
    effectiveCreatedByFilter,
    effectiveCreatedByNotFilter,
    effectiveCategoryFilter,
    effectiveCategoryNotFilter,
    effectiveAccountFilter,
    effectiveAccountNotFilter,
    effectiveContactFilter,
    effectiveContactNotFilter,
    effectivePaymentMethodFilter,
    effectivePaymentMethodNotFilter,
    effectiveApprovalStatusFilter,
    effectiveApprovalStatusNotFilter,
    searchQuery,
    currentSearchParams,
    setSearchParams,
  ]);

  useEffect(() => {
    if (!highlightedTransactionId || showTransactionsTableLoading) return;

    const row = document.getElementById(`transaction-row-${highlightedTransactionId}`);
    if (!row) return;

    row.scrollIntoView({ behavior: 'smooth', block: 'center' });
    const timer = window.setTimeout(() => {
      const nextParams = new URLSearchParams(searchParams);
      nextParams.delete('highlightTx');
      setSearchParams(nextParams, { replace: true });
    }, 4500);

    return () => window.clearTimeout(timer);
  }, [highlightedTransactionId, searchParams, setSearchParams, showTransactionsTableLoading]);

  const handleTypeTabChange = (type: 'All' | 'Income' | 'Expense' | 'Transfer') => {
    setPage(1);
    setTypeTab(type);
  };

  const handleFilterRangeChange = (range: FilterRange) => {
    setPage(1);
    setFilterRange(range);
    if (range !== 'Custom') {
      setCustomDates({ from: '', to: '' });
    }
  };

  const handleCustomDatesChange = (dates: { from: string; to: string }) => {
    setPage(1);
    setCustomDates(dates);
  };

  const userMap = useMemo(() => new Map(users.map((user) => [user.id, user])), [users]);

  const getCreatorName = (transaction: Transaction) => {
    if (!transaction.createdBy?.trim()) return null;
    const user = userMap.get(transaction.createdBy);
    if (user?.name) return user.name;

    if (transaction.history?.created) {
      const match = transaction.history.created.match(/Created by (.+?) on/);
      if (match) return match[1];
    }

    return null;
  };

  const getContactName = (contactId: string, transaction?: Transaction) => {
    if (transaction?.contactName) {
      return {
        name: transaction.contactName,
        type: transaction.contactType || 'Customer',
      };
    }
    if (!contactId) return null;

    const customer = queryClient.getQueryData<any>(['customer', contactId]);
    if (customer) return { name: customer.name, type: 'Customer' };

    const vendor = queryClient.getQueryData<any>(['vendor', contactId]);
    if (vendor) return { name: vendor.name, type: 'Vendor' };

    return null;
  };

  const displayedTransactions = transactions;

  const transactionSummary = useMemo(() => {
    const summary = transactionsPage?.summary || { income: 0, expense: 0, transfer: 0 };

    return {
      count: totalTransactions,
      income: summary.income,
      expense: summary.expense,
      transfer: summary.transfer,
      net: summary.income - summary.expense,
    };
  }, [transactionsPage?.summary, totalTransactions]);

  const formatDateAndTime = (dateString?: string, createdAt?: string) => {
    const candidate = (dateString && dateString.toString().length > 10) ? dateString : (createdAt || dateString || '');
    return formatDateTimeParts(candidate);
  };

  const handleRowClick = (transaction: Transaction) => {
    if (!transaction.referenceId) return;

    if (transaction.type === 'Income') {
      navigate(`/orders/${transaction.referenceId}`, { state: buildHistoryBackState(location) });
      return;
    }

    if (transaction.type === 'Expense' && transaction.category === 'expense_purchases') {
      navigate(`/bills/${transaction.referenceId}`, { state: buildHistoryBackState(location) });
    }
  };

  const canEditTransaction = (transaction: Transaction) => canEditTransactions && !transaction.referenceId && transaction.type !== 'Transfer';
  const canDeleteTransaction = (transaction: Transaction) => canDeleteTransactions && !transaction.referenceId && transaction.type !== 'Transfer';
  const canViewAttachment = (transaction: Transaction) => Boolean(transaction.attachmentUrl?.trim());
  const hasRowActions = (transaction: Transaction) => canEditTransaction(transaction) || canDeleteTransaction(transaction) || canViewAttachment(transaction);

  const closeActionsMenu = () => {
    setOpenActionsMenu(null);
    setAnchorEl(null);
  };

  const handleEditTransaction = (transaction: Transaction) => {
    navigate(`/transactions/edit/${transaction.id}`, { state: buildHistoryBackState(location) });
  };

  const handleViewAttachment = (transaction: Transaction) => {
    if (!transaction.attachmentUrl || !openAttachmentPreview(transaction.attachmentUrl)) {
      toast.error('Attachment could not be opened.');
    }
  };

  const handleDeleteTransaction = async (transaction: Transaction) => {
    if (!canDeleteTransaction(transaction)) {
      toast.error('You do not have permission to delete this transaction.');
      return;
    }
    if (!confirm('Move this transaction to the recycle bin? You can restore it later.')) return;

    try {
      await deleteTransactionMutation.mutateAsync(transaction.id);
      toast.success('Transaction moved to the recycle bin');
      closeActionsMenu();
    } catch (error) {
      console.error('Failed to delete transaction:', error);
      toast.error('Failed to delete transaction');
    }
  };

  const handleReviewTransaction = async (transaction: Transaction, decision: 'approve' | 'decline') => {
    if (transaction.approvalStatus !== 'pending') {
      toast.warning('This transaction is no longer pending approval.');
      return;
    }

    try {
      await reviewTransactionApprovalMutation.mutateAsync({
        transactionId: transaction.id,
        decision,
      });
      toast.success(
        decision === 'approve'
          ? 'Transaction approved successfully.'
          : 'Transaction declined and any pending effect was cancelled.'
      );
      closeActionsMenu();
    } catch (error) {
      console.error('Failed to review transaction:', error);
      toast.error(error instanceof Error ? error.message : 'Failed to review transaction.');
    }
  };

  return (
    <div className="space-y-6">
      <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-4">
        <div className="flex items-center gap-4 w-full sm:w-auto">
          <div className="hidden sm:block">
            <FilterBar
              title="Transactions"
              filterRange={effectiveFilterRange}
              setFilterRange={handleFilterRangeChange}
              customDates={effectiveCustomDates}
              setCustomDates={handleCustomDatesChange}
              compact={true}
              onRefresh={handleRefreshTransactions}
              isRefreshing={transactionsLoading}
            />
          </div>
        </div>
        {canCreateTransactions && (
          <div className="flex flex-wrap gap-2">
            <Button onClick={() => navigate('/transactions/new/income')} variant="primary" size="md" icon={ICONS.Plus} className="hidden sm:inline-flex">Income</Button>
            <Button onClick={() => navigate('/transactions/new/expense')} variant="danger" size="md" icon={ICONS.Minus} className="hidden sm:inline-flex">Expense</Button>
          </div>
        )}
      </div>
      <div className="sm:hidden">
        <FilterBar
          title="Transactions"
          filterRange={effectiveFilterRange}
          setFilterRange={handleFilterRangeChange}
          customDates={effectiveCustomDates}
          setCustomDates={handleCustomDatesChange}
          onRefresh={handleRefreshTransactions}
          isRefreshing={transactionsLoading}
        />
      </div>

      <DynamicFilterBar
        filterDefinitions={transactionFilterDefinitions}
        initialFilters={initialFilters}
        users={users}
        freeTextLabel="Transactions"
        rawSearchValue={searchQuery}
        onRawSearchChange={setSearchQuery}
        onApply={(appliedFilters) => {
          setPage(1);
          const encodeTextValue = (filter: { operator: string; value: string }) => encodeDynamicTextFilterValue(filter.value, filter.operator.includes('contain'));

          const createdByFilter = appliedFilters.find((f) => f.type === 'Created by' && f.operator === '=');
          const createdByNotFilter = appliedFilters.find((f) => f.type === 'Created by' && f.operator === '≠');
          setCreatedByFilter(createdByFilter?.value ?? 'all');
          setCreatedByNotFilter(createdByNotFilter?.value ?? '');

          const categoryEqFilters = appliedFilters.filter((f) => f.type === 'Category' && f.operator === '=');
          const categoryNeFilters = appliedFilters.filter((f) => f.type === 'Category' && f.operator === '≠');
          setCategoryFilter(categoryEqFilters.length > 0 ? categoryEqFilters.map(f => f.value).join(',') : 'all');
          setCategoryNotFilter(categoryNeFilters.length > 0 ? categoryNeFilters.map(f => f.value).join(',') : '');

          const typeEqFilters = appliedFilters.filter((f) => f.type === 'Type' && f.operator === '=');
          const typeNeFilters = appliedFilters.filter((f) => f.type === 'Type' && f.operator === '≠');
          if (typeEqFilters.length > 0) {
            setTypeTab(typeEqFilters[0].value as 'All' | 'Income' | 'Expense' | 'Transfer');
            setTypeNotFilter('');
          } else if (typeNeFilters.length > 0) {
            setTypeTab('All');
            setTypeNotFilter(typeNeFilters.map(f => f.value).join(','));
          } else {
            setTypeTab('All');
            setTypeNotFilter('');
          }

          const accountFilter = appliedFilters.find((f) => f.type === 'Account' && (f.operator === '=' || f.operator === 'contains'));
          const accountNotFilter = appliedFilters.find((f) => f.type === 'Account' && (f.operator === '≠' || f.operator === 'does not contain'));
          setAccountFilter(accountFilter ? encodeTextValue(accountFilter) : '');
          setAccountNotFilter(accountNotFilter ? encodeTextValue(accountNotFilter) : '');

          const contactFilter = appliedFilters.find((f) => f.type === 'Contact' && (f.operator === '=' || f.operator === 'contains'));
          const contactNotFilter = appliedFilters.find((f) => f.type === 'Contact' && (f.operator === '≠' || f.operator === 'does not contain'));
          setContactFilter(contactFilter ? encodeTextValue(contactFilter) : '');
          setContactNotFilter(contactNotFilter ? encodeTextValue(contactNotFilter) : '');

          const paymentMethodFilter = appliedFilters.find((f) => f.type === 'Payment Method' && (f.operator === '=' || f.operator === 'contains'));
          const paymentMethodNotFilter = appliedFilters.find((f) => f.type === 'Payment Method' && (f.operator === '≠' || f.operator === 'does not contain'));
          setPaymentMethodFilter(paymentMethodFilter ? encodeTextValue(paymentMethodFilter) : '');
          setPaymentMethodNotFilter(paymentMethodNotFilter ? encodeTextValue(paymentMethodNotFilter) : '');

          const approvalStatusEqFilters = appliedFilters.filter((f) => f.type === 'Approval Status' && f.operator === '=');
          const approvalStatusNeFilters = appliedFilters.filter((f) => f.type === 'Approval Status' && f.operator === '≠');
          setApprovalStatusFilter(approvalStatusEqFilters.length > 0 ? approvalStatusEqFilters.map(f => f.value).join(',') : '');
          setApprovalStatusNotFilter(approvalStatusNeFilters.length > 0 ? approvalStatusNeFilters.map(f => f.value).join(',') : '');
        }}
      />

      <div className="bg-white rounded-xl shadow-sm border border-gray-100 overflow-visible">
        <div className="overflow-x-auto">
          <table className="w-full text-left whitespace-nowrap">
            <thead>
              <tr className="bg-gray-50 border-b border-gray-100">
                <th className="px-6 py-4 text-[10px] font-black text-gray-400 uppercase tracking-widest">Date</th>
                <th className="px-6 py-4 text-[10px] font-black text-gray-400 uppercase tracking-widest">Type</th>
                <th className="px-6 py-4 text-[10px] font-black text-gray-400 uppercase tracking-widest">Contact</th>
                <th className="px-6 py-4 text-[10px] font-black text-gray-400 uppercase tracking-widest">Category / Notes</th>
                <th className="px-6 py-4 text-[10px] font-black text-gray-400 uppercase tracking-widest text-center">Amount</th>
                <th className="px-6 py-4 text-[10px] font-black text-gray-400 uppercase tracking-widest sm:hidden">Actions</th>
              </tr>
            </thead>
            <tbody className="divide-y divide-gray-50">
              {showTransactionsTableLoading ? (
                <TableLoadingSkeleton columns={5} rows={8} />
              ) : displayedTransactions.length === 0 ? (
                <tr>
                  <td colSpan={6} className="px-6 py-16 text-center text-gray-400 italic font-medium">No transactions found.</td>
                </tr>
              ) : (
                displayedTransactions.map((transaction) => {
                  const contact = transaction.contactId ? getContactName(transaction.contactId, transaction) : null;
                  const creator = getCreatorName(transaction);
                  const hasLink = Boolean(transaction.referenceId) && (
                    transaction.type === 'Income' ||
                    (transaction.type === 'Expense' && transaction.category === 'expense_purchases')
                  );
                  const isLinkedTransaction = Boolean(transaction.referenceId);
                  const canEdit = canEditTransaction(transaction);
                  const canDelete = canDeleteTransaction(transaction);
                  const canPreviewAttachment = canViewAttachment(transaction);
                  const showActions = hasRowActions(transaction);
                  const { date: dateStr, time: timeStr } = formatDateAndTime(transaction.date, transaction.createdAt);

                  return (
                    <tr
                      id={`transaction-row-${transaction.id}`}
                      key={transaction.id}
                      onMouseEnter={() => setHoveredRow(transaction.id)}
                      onMouseLeave={() => setHoveredRow(null)}
                      onClick={() => handleRowClick(transaction)}
                      className={`group relative transition-all ${hasLink ? 'cursor-pointer' : ''} ${
                        highlightedTransactionId === transaction.id
                          ? 'bg-amber-50 ring-2 ring-amber-300'
                          : 'hover:bg-gray-50'
                      }`}
                    >
                      <td className="px-6 py-5 text-sm font-bold text-gray-700">
                        <div className="flex flex-col">
                          <span className="font-bold text-gray-900">{dateStr}</span>
                          <span className="text-[11px] text-gray-400 font-medium">{timeStr}</span>
                        </div>
                      </td>
                      <td className="px-6 py-5">
                        <div className="flex flex-col gap-2">
                          <span className={`inline-flex w-fit px-2.5 py-1 rounded-lg text-[9px] font-black uppercase tracking-widest ${transaction.type === 'Income' ? 'bg-[#ebf4ff]' : transaction.type === 'Expense' ? 'bg-red-50 text-red-600' : 'bg-[#e6f0ff]'}`}>
                            {transaction.type}
                          </span>
                          {transaction.approvalStatus && transaction.approvalStatus !== 'approved' && (
                            <span
                              className={`inline-flex w-fit rounded-full px-2.5 py-1 text-[9px] font-black uppercase tracking-[0.18em] ${
                                transaction.approvalStatus === 'pending'
                                  ? 'bg-amber-50 text-amber-700'
                                  : 'bg-gray-200 text-gray-600'
                              }`}
                            >
                              {transaction.approvalStatus}
                            </span>
                          )}
                        </div>
                      </td>
                      <td className="px-6 py-5">
                        {isLinkedTransaction ? (
                          contact ? (
                            <div className="flex flex-col">
                              <span className="text-sm font-bold text-gray-900">{contact.name}</span>
                              <span className="text-[9px] text-gray-400 uppercase font-bold tracking-widest">{contact.type}</span>
                            </div>
                          ) : (
                            <span className="text-gray-300 font-bold text-xs">-</span>
                          )
                        ) : creator ? (
                          <div className="flex flex-col">
                            <span className="text-sm font-bold text-gray-900">{creator}</span>
                            <span className="text-[9px] text-gray-400 uppercase font-bold tracking-widest">Created By</span>
                          </div>
                        ) : (
                          <span className="text-gray-300 font-bold text-xs">-</span>
                        )}
                      </td>
                      <td className="px-6 py-5">
                        <div className="flex flex-col">
                          <p className="text-sm font-bold text-gray-800">{categoryNameMap.get(transaction.category) || (transaction.category === 'income_sales' ? 'Sales' : transaction.category) || 'Uncategorized'}</p>
                          <p className="text-xs text-gray-400 italic max-w-xs truncate">{transaction.description}</p>
                          {transaction.approvalStatus === 'pending' && (
                            <p className="mt-1 text-[11px] font-bold text-amber-700">Awaiting admin approval</p>
                          )}
                        </div>
                      </td>
                      <td className="px-6 py-5 text-center">
                        <span className={`font-black text-base ${transaction.type === 'Income' ? 'text-emerald-600' : transaction.type === 'Expense' ? 'text-red-600' : 'text-black'}`}>
                          {transaction.type === 'Income' ? '+' : transaction.type === 'Expense' ? '-' : ''}
                          {formatCurrency(transaction.amount)}
                        </span>
                      </td>

                      <td className="px-6 py-5 sm:hidden relative z-10" onClick={(event) => event.stopPropagation()}>
                        {showActions && (
                          <div className="relative z-10">
                            <button
                              onClick={(event) => {
                                const target = event.currentTarget as HTMLElement;
                                if (openActionsMenu === transaction.id) {
                                  closeActionsMenu();
                                } else {
                                  setOpenActionsMenu(transaction.id);
                                  setAnchorEl(target);
                                }
                              }}
                              className="p-2 text-gray-400 hover:text-[#0f2f57] hover:bg-[#ebf4ff] rounded-lg transition-all"
                            >
                              {ICONS.More}
                            </button>
                            <PortalMenu anchorEl={anchorEl} open={openActionsMenu === transaction.id} onClose={closeActionsMenu}>
                              <>
                                {canReviewApprovals && transaction.approvalStatus === 'pending' && (
                                  <>
                                    <button
                                      onClick={() => handleReviewTransaction(transaction, 'approve')}
                                      className="w-full text-left px-4 py-2.5 text-sm hover:bg-emerald-50 flex items-center gap-2 font-bold text-emerald-700"
                                    >
                                      {ICONS.Check} Approve
                                    </button>
                                    <button
                                      onClick={() => handleReviewTransaction(transaction, 'decline')}
                                      className="w-full text-left px-4 py-2.5 text-sm hover:bg-red-50 flex items-center gap-2 font-bold text-red-600"
                                    >
                                      {ICONS.Close} Decline
                                    </button>
                                    {(canEdit || canDelete || canPreviewAttachment) && <div className="border-t my-1"></div>}
                                  </>
                                )}
                                {canEdit && (
                                  <button
                                    onClick={() => {
                                      handleEditTransaction(transaction);
                                      closeActionsMenu();
                                    }}
                                    className="w-full text-left px-4 py-2.5 text-sm hover:bg-gray-50 flex items-center gap-2 font-bold text-gray-700"
                                  >
                                    {ICONS.Edit} Edit
                                  </button>
                                )}
                                {canDelete && (
                                  <button
                                    onClick={() => handleDeleteTransaction(transaction)}
                                    className="w-full text-left px-4 py-2.5 text-sm hover:bg-red-50 flex items-center gap-2 font-bold text-red-600"
                                  >
                                    {ICONS.Delete} Delete
                                  </button>
                                )}
                                {(canEdit || canDelete) && canPreviewAttachment && <div className="border-t my-1"></div>}
                                {canPreviewAttachment && (
                                  <button
                                    onClick={() => {
                                      handleViewAttachment(transaction);
                                      closeActionsMenu();
                                    }}
                                    className="w-full text-left px-4 py-2.5 text-sm hover:bg-gray-50 flex items-center gap-2 font-bold text-[#0f2f57]"
                                  >
                                    {ICONS.View} View Attachment
                                  </button>
                                )}
                              </>
                            </PortalMenu>
                          </div>
                        )}
                      </td>

                      {hoveredRow === transaction.id && showActions && (
                        <td
                          className="absolute right-6 top-1/2 -translate-y-1/2 z-10 animate-in fade-in slide-in-from-right-2 duration-200 hidden sm:table-cell"
                          onClick={(event) => event.stopPropagation()}
                        >
                          <div className="flex items-center gap-1.5 bg-white p-1.5 rounded-2xl shadow-[0_20px_50px_rgba(0,0,0,0.15)] border border-[#ebf4ff]">
                            {canReviewApprovals && transaction.approvalStatus === 'pending' && (
                              <>
                                <button
                                  onClick={() => handleReviewTransaction(transaction, 'approve')}
                                  className="p-2.5 text-gray-400 hover:text-emerald-700 hover:bg-emerald-50 rounded-xl transition-all"
                                  title="Approve"
                                >
                                  {ICONS.Check}
                                </button>
                                <button
                                  onClick={() => handleReviewTransaction(transaction, 'decline')}
                                  className="p-2.5 text-gray-400 hover:text-red-600 hover:bg-red-50 rounded-xl transition-all"
                                  title="Decline"
                                >
                                  {ICONS.Close}
                                </button>
                                {(canEdit || canDelete || canPreviewAttachment) && <div className="h-5 w-px bg-gray-100 mx-1"></div>}
                              </>
                            )}
                            {canEdit && (
                              <button
                                onClick={() => handleEditTransaction(transaction)}
                                className="p-2.5 text-gray-400 hover:text-[#0f2f57] hover:bg-[#ebf4ff] rounded-xl transition-all"
                                title="Edit"
                              >
                                {ICONS.Edit}
                              </button>
                            )}
                            {canDelete && (
                              <button
                                onClick={() => handleDeleteTransaction(transaction)}
                                className="p-2.5 text-gray-400 hover:text-red-600 hover:bg-red-50 rounded-xl transition-all"
                                title="Delete"
                              >
                                {ICONS.Delete}
                              </button>
                            )}
                            {(canEdit || canDelete) && canPreviewAttachment && <div className="h-5 w-px bg-gray-100 mx-1"></div>}
                            {canPreviewAttachment && (
                              <button
                                onClick={() => handleViewAttachment(transaction)}
                                className="p-2.5 text-[#0f2f57] hover:bg-[#ebf4ff] rounded-xl transition-all"
                                title="View attachment"
                              >
                                {ICONS.View}
                              </button>
                            )}
                          </div>
                        </td>
                      )}
                    </tr>
                  );
                })
              )}
            </tbody>
          </table>
        </div>
      </div>

      <section className="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
        <div className="rounded-2xl border border-gray-100 bg-white p-5 shadow-sm">
          <p className="text-[10px] font-black uppercase tracking-[0.2em] text-gray-400">Filtered Transactions</p>
          <p className="mt-3 text-lg font-black text-gray-900">{transactionSummary.count}</p>
          <p className="mt-2 text-sm font-medium text-gray-500">Matching records across all filtered pages.</p>
        </div>
        <div className="rounded-2xl border border-gray-100 bg-white p-5 shadow-sm">
          <p className="text-[10px] font-black uppercase tracking-[0.2em] text-gray-400">Total Income</p>
          <p className="mt-3 text-lg font-black text-emerald-600">{formatCurrency(transactionSummary.income)}</p>
          <p className="mt-2 text-sm font-medium text-gray-500">Sum of all income transactions in view.</p>
        </div>
        <div className="rounded-2xl border border-gray-100 bg-white p-5 shadow-sm">
          <p className="text-[10px] font-black uppercase tracking-[0.2em] text-gray-400">Total Expense</p>
          <p className="mt-3 text-lg font-black text-red-600">{formatCurrency(transactionSummary.expense)}</p>
          <p className="mt-2 text-sm font-medium text-gray-500">Sum of all expense transactions in view.</p>
        </div>
        <div className={`rounded-2xl border p-5 shadow-sm ${transactionSummary.net >= 0 ? 'border-emerald-100 bg-emerald-50' : 'border-red-100 bg-red-50'}`}>
          <p className="text-[10px] font-black uppercase tracking-[0.2em] text-gray-400">Net Total</p>
          <p className={`mt-3 text-lg font-black ${transactionSummary.net >= 0 ? 'text-emerald-700' : 'text-red-700'}`}>
            {transactionSummary.net >= 0 ? '' : '-'}{formatCurrency(Math.abs(transactionSummary.net))}
          </p>
          <p className="mt-2 text-sm font-medium text-gray-500">Income minus expenses for filtered transactions.</p>
        </div>
      </section>

      <div className="mt-4 flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between">
        <div className="hidden text-sm text-gray-600 sm:block">
          {`Showing ${Math.min((effectivePage - 1) * pageSize + 1, totalTransactions || 0)} - ${Math.min(effectivePage * pageSize, totalTransactions || 0)} of ${totalTransactions} transactions`}
        </div>
        <Pagination
          page={effectivePage}
          totalPages={totalPages}
          pageSize={pageSize}
          totalItems={totalTransactions}
          itemLabel="transactions"
          onPageChange={(nextPage) => setPage(nextPage)}
          disabled={transactionsLoading}
        />
      </div>
      {canCreateTransactions && (
        <MobileActionFab
          label="Create transaction"
          actions={[
            { label: 'Income', onClick: () => navigate('/transactions/new/income'), icon: ICONS.Plus },
            { label: 'Expense', onClick: () => navigate('/transactions/new/expense'), icon: ICONS.Minus, variant: 'danger' },
          ]}
        />
      )}
    </div>
  );
};

export default Transactions;
