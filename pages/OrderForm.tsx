
import React, { useState } from 'react';
import { useNavigate, useParams } from 'react-router-dom';
import { Customer, Order, OrderStatus, OrderItem, DynamicPricingRule, Product, VaccineDosageRule, VaccineScheduleRule } from '../types';
import { formatCurrency, ICONS } from '../constants';
import { Button, CustomerCreateModal, NumericInput, DuplicateOrderModal } from '../components';
import { theme } from '../theme';
import { useCapabilities } from '../src/hooks/useCapabilities';
import { getBusinessTerminology, isSofaCoverOrderStatusEditable } from '../src/utils/businessMode';
import { useCompanySettings, useCustomer, useMetaAdOptions, useOrder, useOrderSettings, useInvoiceSettings, useOrdersByCustomerId, useSystemDefaults, useBeSmartSettings, useUnits } from '../src/hooks/useQueries';
import { useQueryClient, useQuery, useInfiniteQuery } from '@tanstack/react-query';
import { fetchProductsSearchPage, fetchProductById, fetchCustomersPage, getNextOrderNumber, getErrorMessage, lookupCustomerBySmartInput } from '../src/services/supabaseQueries';
import { useLocation } from 'react-router-dom';
import { useCreateOrder, useUpdateOrder, useCreateCustomer } from '../src/hooks/useMutations';
import PortalMenu from '../components/PortalMenu';
import { isTempId, waitForRealId } from '../src/utils/optimisticIdMap';
import { useToastNotifications } from '../src/contexts/ToastContext';
import { useAuth } from '../src/contexts/AuthProvider';
import { useRolePermissions } from '../src/hooks/useRolePermissions';
import { formatDateTimeParts, getTodayDate, sanitizePhoneInput } from '../utils';
import { buildOrderPageSnapshot, getGlobalCompanyPage, normalizeCompanyPage, normalizeCompanySettings } from '../src/utils/companyPages';
import { saveOrderFormDraft, restoreOrderFormDraft } from '../src/utils/formDraft';
import { buildHistoryBackState, getPreservedRouteState } from '../src/utils/navigation';

type CustomerSearchOption = Pick<Customer, 'id' | 'name'> & Partial<Customer>;
type SofaCoverItemType = NonNullable<OrderItem['sofaCoverType']>;
type SofaCoverPriceOption = { value: string; label: string; price: number };

const SOFA_COVER_ITEM_TYPES: SofaCoverItemType[] = ['Sofa Cover', 'Cushion', 'Divan Cover', 'Chair Cover', 'Tea table Cover', 'Stool Cover'];

const parseSofaCoverPricing = (product?: Product | null): Record<string, any> => {
  if (!product?.sofaCoverPricing) return {};
  try {
    const parsed = JSON.parse(product.sofaCoverPricing);
    return parsed && typeof parsed === 'object' ? parsed : {};
  } catch {
    return {};
  }
};

const getSofaCoverPriceOptions = (type: SofaCoverItemType | undefined, product?: Product | null): SofaCoverPriceOption[] => {
  if (type === 'Sofa Cover') {
    const pricing = parseSofaCoverPricing(product).sofaCover || {};
    return [
      { value: 'Seat', label: 'Seat', price: Number(pricing.perSeat) || 0 },
      { value: 'Foam', label: 'Foam', price: Number(pricing.perFoam) || 0 },
    ];
  }
  if (type === 'Cushion') {
    const cushions = parseSofaCoverPricing(product).cushions;
    return Array.isArray(cushions) ? cushions.filter((cushion: { size?: string }) => Boolean(String(cushion.size || '').trim())).map((cushion: { id?: string; size?: string; price?: number }, index: number) => ({
      value: String(cushion.id || cushion.size || index),
      label: String(cushion.size).trim(),
      price: Number(cushion.price) || 0,
    })) : [];
  }
  if (type === 'Chair Cover') {
    const pricing = parseSofaCoverPricing(product).chairCover || {};
    return [
      { value: 'Seat only', label: 'Seat only', price: Number(pricing.perSeat) || 0 },
      { value: 'Backrest only', label: 'Backrest only', price: Number(pricing.perBackrest) || 0 },
      { value: 'Seat+Backrest', label: 'Seat+Backrest', price: Number(pricing.perSeatAndBackrest) || 0 },
      { value: 'Armchair', label: 'Armchair', price: Number(pricing.perArmchair) || 0 },
    ];
  }
  return [];
};

const normalizeSofaCoverOption = (value?: string): string => ({
  perSeat: 'Seat',
  perFoam: 'Foam',
  perBackrest: 'Backrest only',
  perSeatAndBackrest: 'Seat+Backrest',
  perArmchair: 'Armchair',
}[value || ''] || value || '');

const getSofaCoverItemRate = (item: OrderItem, product?: Product | null): number => {
  const pricing = parseSofaCoverPricing(product);
  if (item.sofaCoverType === 'Divan Cover') return Number(pricing.divanCover?.perSeat) || 0;
  if (item.sofaCoverType === 'Tea table Cover') return Number(pricing.teaTableCover) || 0;
  if (item.sofaCoverType === 'Stool Cover') return Number(pricing.stoolCover) || 0;
  const selectedOption = normalizeSofaCoverOption(item.sofaCoverOption);
  return getSofaCoverPriceOptions(item.sofaCoverType, product).find((option) => option.value === selectedOption)?.price || 0;
};

/**
 * Evaluate dynamic pricing rules for a product based on quantity.
 * Returns the action type, adjusted rate, and per-unit discount amount.
 */
function applyDynamicPricing(
  dynamicPricingJson: string | undefined | null,
  quantity: number,
  originalRate: number,
): { action: 'none' | 'setRate' | 'discount'; adjustedRate: number; discountPerUnit: number; discountScope: 'product' | 'order' } {
  if (!dynamicPricingJson) return { action: 'none', adjustedRate: originalRate, discountPerUnit: 0, discountScope: 'product' };

  try {
    const rules: DynamicPricingRule[] = JSON.parse(dynamicPricingJson);
    if (!Array.isArray(rules) || rules.length === 0) return { action: 'none', adjustedRate: originalRate, discountPerUnit: 0, discountScope: 'product' };

    // Find the best matching rule (last matching rule wins for specificity)
    let bestRule: DynamicPricingRule | null = null;
    for (const rule of rules) {
      if (!rule.operator || rule.quantity <= 0 || !rule.action || rule.amount <= 0) continue;
      let matches = false;
      switch (rule.operator) {
        case '=': matches = quantity === rule.quantity; break;
        case '<': matches = quantity < rule.quantity; break;
        case '>': matches = quantity > rule.quantity; break;
      }
      if (matches) bestRule = rule;
    }

    if (bestRule) {
      if (bestRule.action === 'discount') {
        return {
          action: 'discount',
          adjustedRate: originalRate,
          discountPerUnit: Math.min(bestRule.amount, Math.max(0, originalRate)),
          discountScope: bestRule.discountScope || 'product',
        };
      } else if (bestRule.action === 'setRate') {
        return { action: 'setRate', adjustedRate: Math.max(0, bestRule.amount), discountPerUnit: 0, discountScope: 'product' };
      }
    }
  } catch {
    // Ignore invalid JSON
  }

  return { action: 'none', adjustedRate: originalRate, discountPerUnit: 0, discountScope: 'product' };
}

const roundMoney = (value: number): number => Math.round((value + Number.EPSILON) * 100) / 100;

const readImageAsDataUrl = (file: File): Promise<string> => new Promise((resolve, reject) => {
  const reader = new FileReader();
  reader.onload = () => resolve(String(reader.result || ''));
  reader.onerror = () => reject(new Error(`Could not read ${file.name}.`));
  reader.readAsDataURL(file);
});

const formatDoseDate = (date: Date): string => {
  const day = date.getDate();
  const suffix = day % 10 === 1 && day !== 11 ? 'st' : day % 10 === 2 && day !== 12 ? 'nd' : day % 10 === 3 && day !== 13 ? 'rd' : 'th';
  return `${day}${suffix} ${date.toLocaleString('en-US', { month: 'long' })}, ${date.getFullYear()}`;
};

const addMonths = (date: Date, months: number): Date => {
  const result = new Date(date);
  const originalDay = result.getDate();
  result.setDate(1);
  result.setMonth(result.getMonth() + months);
  const lastDay = new Date(result.getFullYear(), result.getMonth() + 1, 0).getDate();
  result.setDate(Math.min(originalDay, lastDay));
  return result;
};

const getMatchingDosageRule = (rules: VaccineDosageRule[], age: number): VaccineDosageRule | null => {
  const matchingRule = rules.find((rule) => {
    if (rule.ageFrom === '' || rule.ageFrom === undefined) return false;
    if (rule.operator === '<') return age < rule.ageFrom;
    if (rule.operator === '>') return age > rule.ageFrom;
    return rule.ageTo !== undefined && rule.ageTo !== '' && age >= rule.ageFrom && age <= rule.ageTo;
  });
  return matchingRule || null;
};

type VaccineDoseDisplay = {
  productName: string;
  productId: string;
  doseLabel: string;
  date: string;
  dateInput: string;
  interval: number;
  isFirstDose: boolean;
};

const OrderForm: React.FC = () => {
  const { id } = useParams();
  const navigate = useNavigate();
  const { user, isLoading: authLoading } = useAuth();
  const { can, canAccessRecord, isAdminAccessUser } = useRolePermissions();
  const { capabilities, settings: capabilitySettings, hasCapability } = useCapabilities(Boolean(user));
  const hasMarketing = hasCapability('marketing');
  const isEdit = Boolean(id);

  // Wait for auth to load before rendering form
  if (authLoading) {
    return (
      <div className="p-8 text-center">
        <h2 className="text-2xl font-bold text-gray-900 mb-4">Loading...</h2>
        <p className="text-gray-500 mb-6">Authenticating session...</p>
      </div>
    );
  }

  // Safety check - user not logged in
  if (!user) {
    return (
      <div className="p-8 text-center">
        <h2 className="text-2xl font-bold text-gray-900 mb-4">Not Authenticated</h2>
        <p className="text-gray-500 mb-6">Please log in first.</p>
        <Button onClick={() => navigate('/login')} variant="primary">Back to Login</Button>
      </div>
    );
  }

  // Route used when leaving this form; keeps the caller's URL (including list filters).
  const location = useLocation();
  const preservedRouteState = getPreservedRouteState(location.state);
  const returnTo = preservedRouteState.from || '/orders';

  // Query data
  const queryClient = useQueryClient();
  const [showProductSearch, setShowProductSearch] = useState(false);
  const [fabricPickerAnchor, setFabricPickerAnchor] = useState<HTMLElement | null>(null);
  const [fabricPickerRowIndex, setFabricPickerRowIndex] = useState<number | null>(null);
  const [searchTerm, setSearchTerm] = useState('');
  const [selectedProductIds, setSelectedProductIds] = useState<Set<string>>(new Set());
  // Cumulative map of all products seen across mini, search, and full caches.
  // Ensures addItem can find products even after the search filter changes the visible list.
  const allProductsRef = React.useRef<Map<string, any>>(new Map());

  // Be Smart: order customer selection
  const terminology = getBusinessTerminology(capabilitySettings?.businessMode);
  const isVaccineCenter = capabilitySettings?.businessMode === 'vaccine_center';
  const isSofaCover = capabilitySettings?.businessMode === 'sofa_cover';
  const { data: invoiceSettings } = useInvoiceSettings();
  const showOrderCollages = isSofaCover || (capabilitySettings?.businessMode === 'general_retail' && Boolean(invoiceSettings?.enableOrderCollages));
  const hasBeSmart = Boolean(capabilities.be_smart);
  const { data: beSmartSettings, isPending: smartSettingsLoading } = useBeSmartSettings(hasBeSmart);
  const smartCustomerSelection = !isEdit && hasBeSmart && Boolean(beSmartSettings?.smartOrderCustomerSelection);
  const [orderSmartInput, setOrderSmartInput] = useState('');
  const [smartLookupUsed, setSmartLookupUsed] = useState(false);
  const [smartLookupLoading, setSmartLookupLoading] = useState(false);
  const [smartLookupFound, setSmartLookupFound] = useState<boolean | null>(null);
  const createCustomerMutation = useCreateCustomer();

  // Debounced search term to avoid firing on every keystroke
  const [debouncedSearch, setDebouncedSearch] = React.useState('');
  React.useEffect(() => {
    const t = setTimeout(() => setDebouncedSearch(searchTerm.trim()), 300);
    return () => clearTimeout(t);
  }, [searchTerm]);

  // Bounded server-side catalog search. Pages are fetched only as the user
  // asks for more, so opening an order never downloads the whole catalog.
  const productsSearchQuery = useInfiniteQuery({
    queryKey: ['productsSearchPage', debouncedSearch],
    queryFn: ({ pageParam = 1, signal }) => fetchProductsSearchPage(debouncedSearch, pageParam, 30, { signal }),
    initialPageParam: 1,
    getNextPageParam: (lastPage) => lastPage.hasMore ? lastPage.page + 1 : undefined,
    enabled: showProductSearch || isSofaCover,
    staleTime: 60 * 1000,
    refetchOnWindowFocus: false,
  });
  const productSearchSettled = searchTerm.trim() === debouncedSearch;
  const products = React.useMemo(
    () => productSearchSettled ? (productsSearchQuery.data?.pages || []).flatMap((page) => page.data || []) : [],
    [productSearchSettled, productsSearchQuery.data?.pages],
  );

  // Accumulate all seen products into the ref so addItem can find them after search changes
  React.useEffect(() => {
    for (const p of products) {
      if (p?.id) allProductsRef.current.set(p.id, p);
    }
  }, [products]);

  const { data: existingOrderData, isPending: existingOrderLoading } = useOrder(isEdit ? id : undefined);
  const { data: orderSettings } = useOrderSettings();
  const { data: companySettings, isPending: companySettingsLoading } = useCompanySettings();
  const { data: systemDefaults } = useSystemDefaults();
  const { data: units = [] } = useUnits();
  const isMultiSelectMode = (systemDefaults?.productSelectionMode ?? 'simple') === 'multi';
  
  // Mutations
  const createMutation = useCreateOrder();
  const updateMutation = useUpdateOrder();
  const toast = useToastNotifications();

  // Form state
  const [customerId, setCustomerId] = useState('');
  const [pageId, setPageId] = useState('');
  const [sourceAdId, setSourceAdId] = useState('');
  const [orderDate, setOrderDate] = useState(getTodayDate());
  const [orderNumber, setOrderNumber] = useState('Generating...');
  const [orderNumberLoading, setOrderNumberLoading] = useState(false);
  const [items, setItems] = useState<OrderItem[]>([]);
  const [orderProductDetails, setOrderProductDetails] = useState<Record<string, Product>>({});
  const [firstDoseDates, setFirstDoseDates] = useState<Record<string, string>>({});
  // Keep discount/shipping as strings for the inputs to avoid
  // controlled-number UX problems; parse when calculating/saving.
  const [discount, setDiscount] = useState('0');
  const [shipping, setShipping] = useState('0');
  const [notes, setNotes] = useState('');
  const [collageUploads, setCollageUploads] = useState<Array<{ dataUrl: string; name: string }>>([]);
  const [savedCollageUrls, setSavedCollageUrls] = useState<string[]>([]);

  const getItemUnitLabel = (productId: string): string => {
    const product = orderProductDetails[productId]
      ?? allProductsRef.current.get(productId)
      ?? products.find((candidate) => candidate.id === productId);
    const unit = units.find((candidate) => candidate.id === product?.unitId);
    return unit?.shortName || unit?.short_name || unit?.name || '';
  };
  
  
  const [showCustomerSearch, setShowCustomerSearch] = useState(false);
  const [custSearchTerm, setCustSearchTerm] = useState('');
  const [isCustomerCreateOpen, setIsCustomerCreateOpen] = useState(false);
  const [customerCreateInitialValues, setCustomerCreateInitialValues] = useState<Partial<Pick<Customer, 'name' | 'phone' | 'address'>>>();
  const [customerToEdit, setCustomerToEdit] = useState<CustomerSearchOption | null>(null);
  const [showSourceAdSearch, setShowSourceAdSearch] = useState(false);
  const [sourceAdSearchTerm, setSourceAdSearchTerm] = useState('');
  const [debouncedCustSearch, setDebouncedCustSearch] = React.useState('');
  React.useEffect(() => {
    const t = setTimeout(() => setDebouncedCustSearch(custSearchTerm.trim()), 300);
    return () => clearTimeout(t);
  }, [custSearchTerm]);
  const [debouncedSourceAdSearch, setDebouncedSourceAdSearch] = React.useState('');
  React.useEffect(() => {
    const t = setTimeout(() => setDebouncedSourceAdSearch(sourceAdSearchTerm.trim()), 300);
    return () => clearTimeout(t);
  }, [sourceAdSearchTerm]);
  const { data: metaAdsData } = useMetaAdOptions(hasMarketing, {
    search: debouncedSourceAdSearch || undefined,
    activeOnly: true,
    limit: 100,
  });
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState<string | null>(null);
  
  // Duplicate order modal state
  const [showDuplicateModal, setShowDuplicateModal] = useState(false);
  const [duplicateOrder, setDuplicateOrder] = useState<Order | null>(null);
  const [pendingOrderData, setPendingOrderData] = useState<any>(null);

  // Customers: fetch just the visible search window instead of the full list.
  const custPageSize = 20;
  const { data: customersPage, isFetching: customersFetching } = useQuery({
    queryKey: ['customers', 1, custPageSize, debouncedCustSearch],
    queryFn: ({ signal }) => fetchCustomersPage(1, custPageSize, debouncedCustSearch, undefined, { signal }),
    enabled: showCustomerSearch,
    staleTime: 5 * 60 * 1000,
    refetchOnWindowFocus: false,
  });
  const { data: selectedCustomerRecord } = useCustomer(customerId || undefined);
  const { data: customerOrders = [] } = useOrdersByCustomerId(customerId || undefined);
  const normalizedCompanySettings = React.useMemo(
    () => normalizeCompanySettings(companySettings),
    [companySettings],
  );
  const companyPages = normalizedCompanySettings.pages;
  const archivedPageOption = React.useMemo(() => {
    if (!existingOrderData?.pageSnapshot || Object.keys(existingOrderData.pageSnapshot).length === 0) {
      return null;
    }

    const snapshotPage = normalizeCompanyPage(existingOrderData.pageSnapshot, companyPages.length);
    return companyPages.some((page) => page.id === snapshotPage.id) ? null : snapshotPage;
  }, [companyPages, existingOrderData?.pageSnapshot]);
  const availablePages = React.useMemo(
    () => (archivedPageOption ? [...companyPages, archivedPageOption] : companyPages),
    [archivedPageOption, companyPages],
  );
  const selectedPage = React.useMemo(
    () => availablePages.find((page) => page.id === pageId) || null,
    [availablePages, pageId],
  );
  const activeAds = React.useMemo(() => {
    const ads = Array.isArray(metaAdsData?.ads) ? metaAdsData.ads : [];
    return ads.filter((ad: any) => {
      const status = String(ad?.status ?? '').toUpperCase();
      return status === 'ACTIVE' || status === 'ENABLED' || status === 'LIVE' || status === 'RUNNING';
    });
  }, [metaAdsData?.ads]);
  const sourceAdOptions = React.useMemo(() => {
    const fixedOption = { id: '', label: 'Not from an ad', metaAdId: '', platformName: '', name: 'Not from an ad' };
    const search = debouncedSourceAdSearch.toLowerCase();
    const adOptions = activeAds
      .filter((ad: any) => {
        if (!search) return true;
        const haystack = `${ad?.name ?? ''} ${ad?.metaAdId ?? ''} ${ad?.platformName ?? ''}`.toLowerCase();
        return haystack.includes(search);
      })
      .map((ad: any) => ({
        id: ad?.id ?? '',
        label: ad?.name ?? 'Untitled ad',
        metaAdId: ad?.metaAdId ?? '',
        platformName: ad?.platformName ?? 'Meta',
        name: ad?.name ?? 'Untitled ad',
      }));
    return [fixedOption, ...adOptions];
  }, [activeAds, debouncedSourceAdSearch]);
  const selectedSourceAd = React.useMemo(() => sourceAdOptions.find((option) => option.id === sourceAdId) || null, [sourceAdId, sourceAdOptions]);

  const seedCustomerCache = (customer: Pick<Customer, 'id'> & Partial<Customer>) => {
    if (!customer.id) return;
    queryClient.setQueryData(
      ['customer', customer.id],
      (existing: Customer | null | undefined) => ({
        id: customer.id,
        name: customer.name ?? existing?.name ?? '',
        phone: customer.phone ?? existing?.phone ?? '',
        address: customer.address ?? existing?.address ?? '',
        age: customer.age ?? existing?.age ?? null,
        gender: customer.gender ?? existing?.gender ?? null,
        dateOfBirth: customer.dateOfBirth ?? existing?.dateOfBirth ?? null,
        weight: customer.weight ?? existing?.weight ?? null,
        height: customer.height ?? existing?.height ?? null,
        bloodGroup: customer.bloodGroup ?? existing?.bloodGroup ?? null,
        guardianName: customer.guardianName ?? existing?.guardianName ?? null,
        emergencyContact: customer.emergencyContact ?? existing?.emergencyContact ?? null,
        additionalNotes: customer.additionalNotes ?? existing?.additionalNotes ?? null,
        totalOrders: customer.totalOrders ?? existing?.totalOrders ?? 0,
        dueAmount: customer.dueAmount ?? existing?.dueAmount ?? 0,
        createdBy: customer.createdBy ?? existing?.createdBy,
      }),
      { updatedAt: 0 },
    );
  };

  // Initialize form with existing order data when loaded
  const initializedRef = React.useRef(false);
  const orderNumberRequestedRef = React.useRef(false);
  const initializationGenerationRef = React.useRef(0);
  const restoredFromDraftRef = React.useRef(false);

  // Reset before the initialization effect runs when the route/account
  // changes. The generation prevents an older preview request from writing
  // into a different order form after navigation.
  React.useEffect(() => {
    initializedRef.current = false;
    orderNumberRequestedRef.current = false;
    initializationGenerationRef.current += 1;
  }, [id, user?.id]);

  // Restore form draft from sessionStorage when navigating back from customer details
  React.useEffect(() => {
    if (initializedRef.current || restoredFromDraftRef.current) return;
    const draft = restoreOrderFormDraft();
    if (draft) {
      restoredFromDraftRef.current = true;
      setCustomerId(draft.customerId);
      setPageId(draft.pageId);
      setSourceAdId(draft.sourceAdId);
      setOrderDate(draft.orderDate);
      setOrderNumber(draft.orderNumber);
      setItems(draft.items as OrderItem[]);
      setDiscount(draft.discount);
      setShipping(draft.shipping);
      setNotes(draft.notes);
      setOrderSmartInput(draft.orderSmartInput);
      setSmartLookupUsed(draft.smartLookupUsed);
      setSmartLookupFound(draft.smartLookupFound);
      initializedRef.current = true;
    }
  }, []);

  React.useEffect(() => {
    // Only initialize the local form state once from server data. This
    // prevents background refetches of `existingOrderData` from resetting
    // user input while editing.
    if (existingOrderData && !initializedRef.current) {
      if (isEdit) {
          const allowedByStatus = isSofaCover
            ? isSofaCoverOrderStatusEditable(existingOrderData.status)
            : [OrderStatus.DRAFT, OrderStatus.ON_HOLD, OrderStatus.PROCESSING, OrderStatus.EXCHANGE_PROCESSING].includes(existingOrderData.status)
              || (existingOrderData.status === OrderStatus.PICKED && isAdminAccessUser);
          if (!allowedByStatus) {
            toast.warning(isSofaCover
              ? 'Delivered, returned, cancelled, partially delivered, or exchanged orders cannot be edited.'
              : 'Orders can only be edited while Draft, On Hold, or Processing, while an exchange is processing, or by an admin after an ordinary pickup.');
            navigate(returnTo);
            return;
          }

          const canEditExistingOrder =
            // Admin/Developer can edit picked orders regardless of scoped permissions
            (isAdminAccessUser && existingOrderData.status === OrderStatus.PICKED)
            || can('orders.editAny')
            || canAccessRecord(existingOrderData.createdBy, 'orders.editOwn', 'orders.editAny');

          if (!canEditExistingOrder) {
            toast.warning('You do not have permission to edit this order.');
            navigate(returnTo);
            return;
          }
      }

      // For admins (or permitted employees) populate form once
      seedCustomerCache({
        id: existingOrderData.customerId,
        name: existingOrderData.customerName,
        phone: existingOrderData.customerPhone,
        address: existingOrderData.customerAddress,
      });
      setPageId(existingOrderData.pageId || existingOrderData.pageSnapshot?.id || '');
      setSourceAdId(existingOrderData.sourceAd || '');
      setCustomerId(existingOrderData.customerId);
      setOrderDate(existingOrderData.orderDate);
      setOrderNumber(existingOrderData.orderNumber);
      setItems(existingOrderData.items);
      setDiscount(String(existingOrderData.discount ?? 0));
      setShipping(String(existingOrderData.shipping ?? 0));
      setNotes(existingOrderData.notes || '');
      setSavedCollageUrls(existingOrderData.collageUrls || []);
      initializedRef.current = true;
    } else if (!isEdit && !orderNumberRequestedRef.current) {
      // For new orders, fetch the next order number from the server
      orderNumberRequestedRef.current = true;
      const requestGeneration = initializationGenerationRef.current;
      setOrderNumberLoading(true);
      getNextOrderNumber()
        .then(nextNumber => {
          if (requestGeneration !== initializationGenerationRef.current) return;
          setOrderNumber(nextNumber);
          initializedRef.current = true;
        })
        .catch(err => {
          if (requestGeneration !== initializationGenerationRef.current) return;
          console.error('Failed to fetch next order number:', err);
          setOrderNumber('ERROR');
          toast.error('Failed to generate order number. Please refresh the page.');
        })
        .finally(() => {
          if (requestGeneration === initializationGenerationRef.current) {
            setOrderNumberLoading(false);
          }
        });
    }
  }, [can, canAccessRecord, existingOrderData, isEdit, isSofaCover, navigate, normalizedCompanySettings, toast, user?.id]);

  React.useEffect(() => {
    if (companySettingsLoading || pageId || companyPages.length === 0) {
      return;
    }

    if (isEdit && !existingOrderData) {
      return;
    }

    const defaultPageId =
      existingOrderData?.pageId ||
      existingOrderData?.pageSnapshot?.id ||
      getGlobalCompanyPage(normalizedCompanySettings).id;

    if (defaultPageId) {
      setPageId(defaultPageId);
    }
  }, [companyPages.length, companySettingsLoading, existingOrderData, isEdit, normalizedCompanySettings, pageId]);

  // If redirected back from creating a new customer, pre-select it (read query param first, then fallback to location.state)
  React.useEffect(() => {
    try {
      const params = new URLSearchParams(location.search);
      const selectedFromQuery = params.get('selectedCustomerId');
      if (selectedFromQuery) {
        setCustomerId(selectedFromQuery);
        // remove the query param without reloading
        const newUrl = window.location.pathname + window.location.hash;
        window.history.replaceState({}, document.title, newUrl);
        return;
      }
    } catch (e) {
      // ignore
    }

    const state: any = (location && (location as any).state) || {};
    if (state.selectedCustomerId) {
      setCustomerId(state.selectedCustomerId);
      try {
        window.history.replaceState({}, document.title);
      } catch (e) {
        // ignore
      }
    }
  }, [location]);

  // Calculate totals
  // For "setRate" rules: rate is already adjusted, amount reflects the new rate
  // For "discount" rules: rate stays original, discount is tracked per-unit
  const subtotal = items.reduce((sum, item) => sum + item.rate * item.quantity, 0);
  const dynamicDiscountTotal = React.useMemo(() => {
    let total = 0;
    const orderScopeSeen = new Set<string>();
    for (const item of items) {
      if (!item.dynamicDiscount || item.dynamicDiscount <= 0) continue;
      if (item.dynamicDiscountScope === 'order') {
        const key = `${item.productId}:${item.dynamicDiscount}`;
        if (!orderScopeSeen.has(key)) {
          orderScopeSeen.add(key);
          total += item.dynamicDiscount;
        }
      } else {
        total += item.dynamicDiscount * item.quantity;
      }
    }
    return Math.min(subtotal, total);
  }, [items, subtotal]);
  const parsedDiscount = parseFloat(discount) || 0;
  const parsedShipping = parseFloat(shipping) || 0;
  const calculatedTotal = roundMoney(Math.max(0, subtotal + parsedShipping));
  const total = roundMoney(Math.max(0, calculatedTotal - parsedDiscount));

  const handleDiscountChange = (value: number) => {
    setDiscount(String(roundMoney(Math.min(calculatedTotal, Math.max(0, value)))));
  };

  const handleTotalChange = (value: number) => {
    const nextTotal = roundMoney(Math.min(calculatedTotal, Math.max(0, value)));
    setDiscount(String(roundMoney(calculatedTotal - nextTotal)));
  };

  // Auto-populate discount field with dynamic pricing discount when items change
  React.useEffect(() => {
    setDiscount(String(dynamicDiscountTotal));
  }, [dynamicDiscountTotal]);

  const toggleProductSelection = (productId: string) => {
    setSelectedProductIds(prev => {
      const next = new Set(prev);
      if (next.has(productId)) next.delete(productId);
      else next.add(productId);
      return next;
    });
  };

  const addItem = (productId: string) => {
    const product = allProductsRef.current.get(productId) ?? products.find(p => p.id === productId);
    if (!product) return;

    // For batches, check population instead of stock
    const isBatch = product.itemType === 'batch';
    const stockCheck = isBatch ? (product.population ?? 0) : (product.stock ?? 0);

    if (stockCheck <= 0) {
      toast.warning(`"${product.name}" is out of stock — will be created as a Draft.`);
    }

    // Apply dynamic pricing for initial quantity of 1 (only for products, not batches)
    const pricing = applyDynamicPricing(isBatch ? undefined : product.dynamicPricing, 1, product.salePrice);

    let itemRate = product.salePrice;
    let itemDiscount = 0;
    let itemDiscountScope: 'product' | 'order' = 'product';

    if (pricing.action === 'setRate') {
      // setRate: change the rate, track original for strikethrough display
      itemRate = pricing.adjustedRate;
    } else if (pricing.action === 'discount') {
      // discount: keep original rate, track per-unit discount for auto-populating discount field
      itemDiscount = pricing.discountPerUnit;
      itemDiscountScope = pricing.discountScope;
    }

    const newItem: OrderItem = {
      productId: product.id,
      productName: product.itemType === 'batch' ? `[Batch] ${product.name}` : product.name,
      rate: itemRate,
      quantity: 1,
      amount: itemRate,
      originalRate: pricing.action !== 'none' ? product.salePrice : undefined,
      dynamicDiscount: itemDiscount > 0 ? itemDiscount : undefined,
      dynamicDiscountScope: itemDiscount > 0 ? itemDiscountScope : undefined,
    };
    setOrderProductDetails((previous) => ({ ...previous, [product.id]: product as Product }));
    setItems(prev => [...prev, newItem]);
    if (!isMultiSelectMode) {
      setShowProductSearch(false);
      setSearchTerm('');
    }
  };

  const addSelectedItems = () => {
    selectedProductIds.forEach(id => addItem(id));
    setSelectedProductIds(new Set());
    setShowProductSearch(false);
    setSearchTerm('');
  };

  const addSofaCoverRow = () => {
    setItems((previous) => [...previous, {
      productId: '',
      productName: '',
      sofaCoverType: undefined,
      sofaCoverOption: '',
      rate: 0,
      quantity: 1,
      amount: 0,
    }]);
  };

  const updateSofaCoverRow = (index: number, updates: Partial<OrderItem>, selectedFabric?: Product) => {
    if (selectedFabric) {
      allProductsRef.current.set(selectedFabric.id, selectedFabric);
      setOrderProductDetails((previous) => ({ ...previous, [selectedFabric.id]: selectedFabric }));
    }
    setItems((previous) => previous.map((item, itemIndex) => {
      if (itemIndex !== index) return item;
      const nextItem = { ...item, ...updates };
      const fabric = selectedFabric
        ?? orderProductDetails[nextItem.productId]
        ?? allProductsRef.current.get(nextItem.productId)
        ?? products.find((product) => product.id === nextItem.productId);
      const rate = getSofaCoverItemRate(nextItem, fabric as Product | undefined);
      return { ...nextItem, rate, amount: rate * nextItem.quantity };
    }));
  };

  const selectSofaCoverFabric = (index: number, fabric: Product) => {
    const item = items[index];
    const options = getSofaCoverPriceOptions(item.sofaCoverType, fabric);
    const currentOption = normalizeSofaCoverOption(item.sofaCoverOption);
    const sofaCoverOption = options.some((option) => option.value === currentOption) ? currentOption : '';
    updateSofaCoverRow(index, { productId: fabric.id, productName: fabric.name, sofaCoverOption }, fabric);
    setFabricPickerAnchor(null);
    setFabricPickerRowIndex(null);
    setSearchTerm('');
  };

  React.useEffect(() => {
    if (items.length === 0) return;
    let active = true;
    const missingProductIds = Array.from(new Set(
      items
        .map((item) => String(item.productId || '').trim())
        .filter((productId) => {
          if (!productId || orderProductDetails[productId]) return false;
          const cachedProduct = allProductsRef.current.get(productId) ?? products.find((candidate) => candidate.id === productId);
          return !cachedProduct?.unitId;
        }),
    ));
    if (missingProductIds.length === 0) return;

    Promise.all(missingProductIds.map(async (productId) => {
      try {
        return await fetchProductById(productId);
      } catch {
        return null;
      }
    })).then((fetchedProducts) => {
      if (!active) return;
      setOrderProductDetails((previous) => {
        const next = { ...previous };
        fetchedProducts.forEach((product) => {
          if (product?.id) next[product.id] = product as Product;
        });
        return next;
      });
    });

    return () => {
      active = false;
    };
  }, [items, orderProductDetails, products]);

  const updateQuantity = (index: number, qty: number) => {
    const newItems = [...items];
    const item = newItems[index];
    const newQty = Math.max(1, qty);
    if (isSofaCover) {
      item.quantity = newQty;
      item.amount = item.rate * newQty;
      setItems(newItems);
      return;
    }
    item.quantity = newQty;

    // Re-evaluate dynamic pricing based on new quantity (only for products, not batches)
    const product = allProductsRef.current.get(item.productId) ?? products.find(p => p.id === item.productId);
    const isBatch = product?.itemType === 'batch';
    const baseRate = product?.salePrice ?? item.rate;
    const pricing = applyDynamicPricing(isBatch ? undefined : product?.dynamicPricing, newQty, baseRate);

    if (pricing.action === 'setRate') {
      // setRate: change the rate, track original for strikethrough display
      item.rate = pricing.adjustedRate;
      item.originalRate = baseRate;
      item.dynamicDiscount = undefined;
      item.dynamicDiscountScope = undefined;
    } else if (pricing.action === 'discount') {
      // discount: keep original rate, track discount
      item.rate = baseRate;
      item.originalRate = baseRate;
      item.dynamicDiscount = pricing.discountPerUnit;
      item.dynamicDiscountScope = pricing.discountScope;
    } else {
      // no rule matches
      item.rate = baseRate;
      item.originalRate = undefined;
      item.dynamicDiscount = undefined;
      item.dynamicDiscountScope = undefined;
    }

    item.amount = item.rate * newQty;
    setItems(newItems);
  };

  const removeItem = (index: number) => {
    setItems(items.filter((_, i) => i !== index));
    if (fabricPickerRowIndex === index) {
      setFabricPickerAnchor(null);
      setFabricPickerRowIndex(null);
      setSearchTerm('');
    } else if (fabricPickerRowIndex !== null && fabricPickerRowIndex > index) {
      setFabricPickerRowIndex((current) => current === null ? null : current - 1);
    }
  };

  const checkForDuplicateOrder = (orderItems: OrderItem[]): Order | null => {
    if (!customerOrders || customerOrders.length === 0) return null;
    
    // Sort items by productId for comparison
    const newItemsKey = orderItems
      .map(item => isSofaCover
        ? `${item.productId}:${item.sofaCoverType || ''}:${item.sofaCoverOption || ''}:${item.quantity}`
        : `${item.productId}:${item.quantity}`)
      .sort()
      .join('|');

    // Check existing orders for same product set
    for (const existingOrder of customerOrders) {
      if (!existingOrder.items || existingOrder.items.length !== orderItems.length) {
        continue;
      }

      const existingItemsKey = existingOrder.items
        .map(item => isSofaCover
          ? `${item.productId}:${item.sofaCoverType || ''}:${item.sofaCoverOption || ''}:${item.quantity}`
          : `${item.productId}:${item.quantity}`)
        .sort()
        .join('|');

      if (newItemsKey === existingItemsKey) {
        return existingOrder;
      }
    }

    return null;
  };

  const handleCustomerSelect = (customer: CustomerSearchOption) => {
    seedCustomerCache(customer);
    setCustomerId(customer.id);
    setShowCustomerSearch(false);
    setCustSearchTerm('');
  };

  const handleSmartLookup = async () => {
    if (!orderSmartInput.trim()) return;
    setSmartLookupLoading(true);
    try {
      const result = await lookupCustomerBySmartInput(orderSmartInput.trim());
      if (result.found && result.customer) {
        seedCustomerCache(result.customer);
        setCustomerId(result.customer.id);
      }
      setSmartLookupUsed(true);
      setSmartLookupFound(result.found);
    } catch (err) {
      const msg = err instanceof Error ? err.message : 'Failed to look up customer.';
      toast.error(msg);
    } finally {
      setSmartLookupLoading(false);
    }
  };

  const handleViewCustomer = () => {
    if (!customerId) return;
    saveOrderFormDraft({
      customerId,
      pageId,
      sourceAdId,
      orderDate,
      orderNumber,
      items,
      discount,
      shipping,
      notes,
      orderSmartInput,
      smartLookupUsed,
      smartLookupFound,
    });
    navigate(`/customers/${customerId}`, { state: buildHistoryBackState(location) });
  };

  const addCollageFiles = async (files: FileList | null) => {
    if (!files?.length) return;
    const images = Array.from(files).filter((file) => file.type.startsWith('image/'));
    if (images.length !== files.length) toast.error('Only image files can be uploaded as collages.');
    try {
      const uploads = await Promise.all(images.map(async (file) => ({ dataUrl: await readImageAsDataUrl(file), name: file.name })));
      setCollageUploads((current) => [...current, ...uploads]);
    } catch (uploadError) {
      toast.error(uploadError instanceof Error ? uploadError.message : 'Could not read the selected collage.');
    }
  };

  const handleSave = async () => {
    // When smart customer selection is enabled, resolve the smart input to a customer first
    let resolvedCustomerId = customerId;
    if (smartCustomerSelection && orderSmartInput.trim()) {
      if (!pageId || items.length === 0 || !orderNumber || orderNumber === 'Generating...' || orderNumber === 'ERROR') {
        const msg = !pageId
          ? 'Please select a page.'
          : !items.length
            ? `Please add at least one ${terminology.itemLower}.`
            : 'Order number is still being generated. Please wait a moment.';
        setError(msg);
        toast.error(msg);
        return;
      }
      setSaving(true);
      setError(null);
      try {
        const created = await createCustomerMutation.mutateAsync({
          name: '', phone: '', address: '', totalOrders: 0, dueAmount: 0,
          smartInput: orderSmartInput.trim(),
        });
        resolvedCustomerId = created.id;
      } catch (err) {
        setSaving(false);
        const msg = err instanceof Error ? err.message : 'Failed to resolve customer details.';
        setError(msg);
        toast.error(msg);
        return;
      }
    }

    if (!pageId || !resolvedCustomerId || items.length === 0 || !orderNumber || orderNumber === 'Generating...' || orderNumber === 'ERROR') {
      const msg = !pageId
        ? 'Please select a page.'
        : !resolvedCustomerId
          ? smartCustomerSelection ? 'Please enter customer details.' : 'Please select a customer.'
          : !items.length
            ? `Please add at least one ${terminology.itemLower}.`
            : 'Order number is still being generated. Please wait a moment.';
      setError(msg);
      toast.error(msg);
      return;
    }

    if (isSofaCover && items.some((item) => !item.sofaCoverType || !item.productId || (!['Divan Cover', 'Tea table Cover', 'Stool Cover'].includes(item.sofaCoverType) && !item.sofaCoverOption))) {
      const msg = 'Select a cover type, its required option, and a fabric for every item row.';
      setError(msg);
      toast.error(msg);
      return;
    }

    if (!user?.id) {
      toast.error('User session expired. Please log in again.');
      setError('User session expired. Please log in again.');
      return;
    }
    if (parsedDiscount < 0 || parsedDiscount > calculatedTotal) {
      toast.error(`Discount must be between ${formatCurrency(0)} and ${formatCurrency(calculatedTotal)}.`);
      return;
    }
    if (parsedShipping < 0) {
      toast.error('Shipping charge cannot be negative.');
      return;
    }
    if (isSofaCover && savedCollageUrls.length + collageUploads.length === 0) {
      toast.error('Upload at least one order collage.');
      return;
    }

    // Check for duplicate orders (only if creating new order, not editing)
    if (!isEdit) {
      const duplicateOrderFound = checkForDuplicateOrder(items);
      if (duplicateOrderFound) {
        setDuplicateOrder(duplicateOrderFound);
        setShowDuplicateModal(true);
        
        // Prepare order data for later use
        const subtotal = items.reduce((sum, item) => sum + item.amount, 0);
        const parsedDiscount = parseFloat(discount) || 0;
        const parsedShipping = parseFloat(shipping) || 0;
        const total = Math.max(0, subtotal - parsedDiscount + parsedShipping);
        const now = new Date();
        const { date: dateStr, time: timeStr } = formatDateTimeParts(now);
        
        setPendingOrderData({
          orderNumber,
          orderDate,
          customerId: resolvedCustomerId,
          pageId,
          sourceAdId,
          selectedPage,
          items,
          subtotal,
          discount: parsedDiscount,
          shipping: parsedShipping,
          collageUrls: [...savedCollageUrls, ...collageUploads.map((upload) => upload.dataUrl)],
          total,
          dateStr,
          timeStr,
        });
        return;
      }
    }

    setSaving(true);
    setError(null);

    try {
      const subtotal = items.reduce((sum, item) => sum + item.amount, 0);
      const parsedDiscount = parseFloat(discount) || 0;
      const parsedShipping = parseFloat(shipping) || 0;
      const total = Math.max(0, subtotal - parsedDiscount + parsedShipping);
      const now = new Date();
      const { date: dateStr, time: timeStr } = formatDateTimeParts(now);

      // Resolve temporary customer id (if any) to a real id before saving.
      let finalCustomerId = resolvedCustomerId;
      if (isTempId(finalCustomerId)) {
        const realId = await waitForRealId(finalCustomerId, 7000);
        if (!realId) {
          const msg = 'Customer is still being saved. Please wait a moment and try again.';
          setError(msg);
          toast.error(msg);
          return;
        }
        finalCustomerId = realId;
      }

      const orderData: any = {
        orderNumber,
        orderDate,
        customerId: finalCustomerId,
        pageId,
        sourceAd: sourceAdId || null,
        pageSnapshot: buildOrderPageSnapshot(selectedPage),
        createdBy: '', // Will be auto-set by server
        status: isEdit && existingOrderData ? existingOrderData.status : OrderStatus.DRAFT,
        items,
        subtotal,
        discount: parsedDiscount,
        shipping: parsedShipping,
        collageUrls: [...savedCollageUrls, ...collageUploads.map((upload) => upload.dataUrl)],
        total,
        notes,
        paidAmount: isEdit && existingOrderData ? existingOrderData.paidAmount : 0,
        history: isEdit && existingOrderData ? existingOrderData.history : {
          created: `${user.name} created this order on ${dateStr}, at ${timeStr}`
        },
      };

      if (isEdit) {
        await updateMutation.mutateAsync({ id: id!, updates: orderData });
        toast.success('Order updated successfully');
        queryClient.invalidateQueries({ queryKey: ['orders'], exact: false });
        // Land on the edited order's details page; replacing the form keeps Back pointing at the caller (filters intact).
        navigate(`/orders/${id}`, { replace: true, state: { from: returnTo, backMode: 'route', refreshOrdersOnBack: true } });
      } else {
        const createdOrder = await createMutation.mutateAsync(orderData as any);
        toast.success('Order created successfully');
        // Ensure orders cache is fresh before navigating
        queryClient.invalidateQueries({ queryKey: ['orders'], exact: false });
        navigate(`/orders/${createdOrder.id}`, { replace: true, state: { from: returnTo, backMode: 'route', refreshOrdersOnBack: true } });
      }
    } catch (err) {
      console.error('Failed to save order:', err);
      const errorMsg = getErrorMessage(err);
      setError(errorMsg);
      toast.error(errorMsg);
    } finally {
      setSaving(false);
    }
  };

  const handleConfirmDuplicateOrder = async () => {
    if (!pendingOrderData || !user?.id) {
      toast.error('Something went wrong. Please try again.');
      setShowDuplicateModal(false);
      return;
    }

    setSaving(true);

    try {
      // Resolve temporary customer id if needed
      let finalCustomerId = pendingOrderData.customerId;
      if (isTempId(finalCustomerId)) {
        const realId = await waitForRealId(finalCustomerId, 7000);
        if (!realId) {
          const msg = 'Customer is still being saved. Please wait a moment and try again.';
          setError(msg);
          toast.error(msg);
          setSaving(false);
          return;
        }
        finalCustomerId = realId;
      }

      const orderData: any = {
        orderNumber: pendingOrderData.orderNumber,
        orderDate: pendingOrderData.orderDate,
        customerId: finalCustomerId,
        pageId: pendingOrderData.pageId,
        sourceAd: pendingOrderData.sourceAdId || null,
        pageSnapshot: buildOrderPageSnapshot(pendingOrderData.selectedPage),
        createdBy: '', // Will be auto-set by server
        status: OrderStatus.DRAFT,
        items: pendingOrderData.items,
        subtotal: pendingOrderData.subtotal,
        discount: pendingOrderData.discount,
        shipping: pendingOrderData.shipping,
        collageUrls: pendingOrderData.collageUrls,
        total: pendingOrderData.total,
        notes,
        paidAmount: 0,
        history: {
          created: `${user.name} created this order on ${pendingOrderData.dateStr}, at ${pendingOrderData.timeStr}`
        },
      };

      const createdOrder = await createMutation.mutateAsync(orderData as any);
      toast.success('Order created successfully');
      setShowDuplicateModal(false);
      setPendingOrderData(null);
      setDuplicateOrder(null);
      // Ensure orders cache is fresh before navigating
      queryClient.invalidateQueries({ queryKey: ['orders'], exact: false });
      navigate(`/orders/${createdOrder.id}`, { replace: true, state: { from: returnTo, backMode: 'route', refreshOrdersOnBack: true } });
    } catch (err) {
      console.error('Failed to save order:', err);
      const errorMsg = getErrorMessage(err);
      setError(errorMsg);
      toast.error(errorMsg);
    } finally {
      setSaving(false);
    }
  };

  const handleCancelDuplicate = () => {
    setShowDuplicateModal(false);
    setPendingOrderData(null);
    setDuplicateOrder(null);
  };

  const baseVisibleCustomers = React.useMemo<CustomerSearchOption[]>(() => {
    return customersPage?.data || [];
  }, [customersPage?.data]);
  const selectedCustomer =
    selectedCustomerRecord ||
    baseVisibleCustomers.find((customer) => customer.id === customerId) ||
    (existingOrderData?.customerId === customerId
      ? {
          id: existingOrderData.customerId,
          name: existingOrderData.customerName || '',
          phone: existingOrderData.customerPhone || '',
          address: existingOrderData.customerAddress || '',
          totalOrders: 0,
          dueAmount: 0,
        }
      : undefined);
  const allVisibleCustomers =
    selectedCustomer && !baseVisibleCustomers.some((customer) => customer.id === selectedCustomer.id)
      ? [selectedCustomer, ...baseVisibleCustomers]
      : baseVisibleCustomers;

  const vaccineDoseDisplay = React.useMemo<VaccineDoseDisplay[]>(() => {
    if (!isVaccineCenter || selectedCustomer?.age === null || selectedCustomer?.age === undefined || !orderDate) return [];
    const patientAge = selectedCustomer.age;

    return items.flatMap((item) => {
      const product = orderProductDetails[item.productId]
        ?? allProductsRef.current.get(item.productId)
        ?? products.find((candidate) => candidate.id === item.productId) as Product | undefined;
      const dosageSequence = (product as (Product & { recommended_dose_sequence?: string | null }) | undefined)?.recommendedDoseSequence
        ?? (product as (Product & { recommended_dose_sequence?: string | null }) | undefined)?.recommended_dose_sequence;
      if (!dosageSequence) return [];
      const firstDoseDate = firstDoseDates[product.id] || orderDate;
      const firstDoseStartDate = new Date(`${firstDoseDate}T00:00:00`);
      if (Number.isNaN(firstDoseStartDate.getTime())) return [];

      try {
        const saved = (typeof dosageSequence === 'string' ? JSON.parse(dosageSequence) : dosageSequence) as {
          dosageRules?: VaccineDosageRule[];
          scheduleRules?: VaccineScheduleRule[];
        };
        if (!Array.isArray(saved.dosageRules) || !Array.isArray(saved.scheduleRules)) return [];

        const dosageRule = getMatchingDosageRule(saved.dosageRules, patientAge);
        if (!dosageRule) return [];
        const schedule = saved.scheduleRules.find((entry) => entry.dosageRuleId === dosageRule.id);
        if (!schedule) return [];

        const doses = schedule.intervals.slice(0, dosageRule.dosageCount).map((interval, index) => ({
          productName: item.productName,
          productId: product.id,
          doseLabel: `Dose ${index + 1}`,
          date: formatDoseDate(addMonths(firstDoseStartDate, Number(interval) || 0)),
          dateInput: addMonths(firstDoseStartDate, Number(interval) || 0).toISOString().slice(0, 10),
          interval: Number(interval) || 0,
          isFirstDose: index === 0,
        }));
        if (dosageRule.hasBoosterDose && schedule.boosterInterval !== undefined && schedule.boosterInterval !== '') {
          doses.push({
            productName: item.productName,
            productId: product.id,
            doseLabel: 'Booster dose',
            date: formatDoseDate(addMonths(firstDoseStartDate, Number(schedule.boosterInterval) || 0)),
            dateInput: addMonths(firstDoseStartDate, Number(schedule.boosterInterval) || 0).toISOString().slice(0, 10),
            interval: Number(schedule.boosterInterval) || 0,
            isFirstDose: false,
          });
        }
        return doses;
      } catch {
        return [];
      }
    });
  }, [firstDoseDates, isVaccineCenter, items, orderDate, orderProductDetails, products, selectedCustomer?.age]);

  if (isEdit && !existingOrderLoading && !existingOrderData) {
    return (
      <div className="p-8 text-center">
        <h2 className="text-2xl font-bold text-gray-900 mb-4">Order Unavailable</h2>
        <p className="text-gray-500 mb-6">This order could not be found or is no longer available.</p>
        <Button onClick={() => navigate(returnTo)} variant="primary">Back to Orders</Button>
      </div>
    );
  }

  return (
    <div className="max-w-4xl mx-auto space-y-6 pb-20">
      <div className="flex items-center justify-between">
        <h2 className="text-2xl font-bold text-gray-900">{isEdit ? 'Edit Order' : 'New Order'}</h2>
        <button onClick={() => {
          // Step back to the page the form was opened from (keeps its filters);
          // fall back to the orders list when the form was opened directly.
          if (preservedRouteState.from && window.history.length > 1) {
            navigate(-1);
          } else {
            navigate(returnTo);
          }
        }} className="text-gray-500 hover:text-gray-700 font-medium text-sm px-4 py-2 border border-gray-200 rounded-lg bg-white transition-all">
          Cancel
        </button>
      </div>

      <div className="bg-white p-6 rounded-lg border border-gray-100 shadow-sm space-y-6">
        {smartCustomerSelection ? (
          <div className="grid grid-cols-1 gap-6">
            <div className="space-y-1 relative">
              <div className="flex items-center gap-1.5">
                <label className="text-[10px] font-black text-gray-400 uppercase tracking-widest ml-1">{terminology.customer} Details</label>
              </div>
              <textarea
                autoFocus
                className="min-h-[120px] w-full rounded-xl border border-gray-100 bg-gray-50 px-4 py-3 text-sm font-medium leading-7 outline-none transition-all focus:border-[#3c5a82] focus:bg-white"
                value={orderSmartInput}
                onChange={(e) => {
                  setOrderSmartInput(e.target.value);
                  if (smartLookupUsed) {
                    setSmartLookupUsed(false);
                    setSmartLookupFound(null);
                    setCustomerId('');
                  }
                }}
                placeholder={`Paste the ${terminology.customerLower} details exactly as the ${terminology.customerLower} sent it.\n\nExample:\nRahim Ahmed\n01712345678\nHouse 12, Road 4, Mirpur, Dhaka`}
              />
              <div className="flex items-center gap-2 mt-1">
                {!smartLookupUsed ? (
                  <button
                    type="button"
                    onClick={handleSmartLookup}
                    disabled={smartLookupLoading || !orderSmartInput.trim()}
                    className="px-3 py-1.5 text-[10px] font-black uppercase tracking-widest rounded-lg border border-gray-200 bg-white hover:bg-gray-50 disabled:opacity-40 disabled:cursor-not-allowed transition-all"
                  >
                    {smartLookupLoading ? 'Looking up...' : 'Lookup'}
                  </button>
                ) : smartLookupFound ? (
                  <>
                    <span className="text-[11px] font-bold text-orange-500">Existing {terminology.customerLower}</span>
                    <button
                      type="button"
                      onClick={handleViewCustomer}
                      className="px-3 py-1.5 text-[10px] font-black uppercase tracking-widest rounded-lg border border-gray-200 bg-white hover:bg-gray-50 transition-all"
                    >
                      View
                    </button>
                  </>
                ) : (
                  <span className="text-[11px] font-bold text-green-600">New {terminology.customerLower}</span>
                )}
              </div>
            </div>
            <div className="grid grid-cols-1 gap-6 md:grid-cols-2">
              <div className="space-y-1">
                <label className="text-[10px] font-black text-gray-400 uppercase tracking-widest ml-1">Order Date</label>
                <input 
                  type="date" 
                  value={orderDate} 
                  onChange={(e) => setOrderDate(e.target.value)} 
                  className="w-full px-4 py-3 bg-gray-50 border border-gray-100 rounded-xl focus:ring-2 focus:ring-[#3c5a82] focus:bg-white transition-all cursor-pointer font-bold text-sm" 
                />
              </div>
              <div className="space-y-1">
                <label className="text-[10px] font-black text-gray-400 uppercase tracking-widest ml-1">Order Number</label>
                <input 
                  type="text" 
                  readOnly 
                  value={orderNumber}
                  placeholder="Generating..."
                  className={`w-full px-4 py-3 bg-gray-100 border border-gray-100 rounded-xl font-mono text-sm font-bold ${orderNumber === 'ERROR' ? 'text-red-600' : ``}`} 
                />
              </div>
            </div>
          </div>
        ) : (
          <div className="grid grid-cols-1 gap-6 md:grid-cols-3">
            <div className="space-y-1 relative md:col-span-1">
              <label className="text-[10px] font-black text-gray-400 uppercase tracking-widest ml-1">Select {terminology.customer}</label>
              <div className="relative">
                {selectedCustomer ? (
                  <div className="w-full text-left px-4 py-3 bg-gray-50 border border-gray-100 rounded-xl hover:bg-white focus-within:ring-2 focus-within:ring-[#3c5a82] transition-all flex items-center group">
                    <button onClick={() => setShowCustomerSearch(!showCustomerSearch)} className="flex-1 min-w-0 overflow-hidden text-left">
                      <span className="font-bold block text-sm text-gray-900">{selectedCustomer.name}</span>
                      <p className="text-[10px] text-gray-500 leading-none mt-0.5">{selectedCustomer.phone}</p>
                      {isVaccineCenter && (
                        <p className="text-[10px] text-gray-500 leading-none mt-1">Age: {selectedCustomer.age ?? 'N/A'}</p>
                      )}
                      <p className="text-[10px] ${theme.colors.primary[600]} italic truncate mt-1">{selectedCustomer.address}</p>
                    </button>
                    {can('customers.edit') && (
                      <button
                        title="Edit customer"
                        onClick={() => {
                          setCustomerToEdit(selectedCustomer);
                          setShowCustomerSearch(false);
                        }}
                        className="mr-1.5 shrink-0 p-1.5 rounded-lg text-gray-400 sm:text-gray-300 opacity-100 sm:opacity-0 sm:group-hover:opacity-100 hover:text-[#3c5a82] hover:bg-white transition-all"
                      >
                        {ICONS.Edit}
                      </button>
                    )}
                    <button onClick={() => setShowCustomerSearch(!showCustomerSearch)} aria-label={`Select ${terminology.customer}`} className={`shrink-0 transition-transform duration-200 ${showCustomerSearch ? 'rotate-90' : ''}`}>
                      {ICONS.ChevronRight}
                    </button>
                  </div>
                ) : (
                  <button
                    onClick={() => setShowCustomerSearch(!showCustomerSearch)}
                    className="w-full text-left px-4 py-3 bg-gray-50 border border-gray-100 rounded-xl hover:bg-white focus:ring-2 focus:ring-[#3c5a82] transition-all flex justify-between items-center group"
                  >
                    <span className="text-gray-400 text-sm">Select {terminology.customer}...</span>
                    <div className={`transition-transform duration-200 ${showCustomerSearch ? 'rotate-90' : ''}`}>
                      {ICONS.ChevronRight}
                    </div>
                  </button>
                )}
                
                {showCustomerSearch && (
                  <div className="absolute top-full left-0 mt-2 w-full max-w-xs bg-white border border-gray-200 shadow-2xl rounded-lg z-[110] p-2 overflow-hidden animate-in fade-in zoom-in-95 duration-200">
                    <div className="relative mb-2">
                      <div className="absolute inset-y-0 left-3 flex items-center pointer-events-none text-gray-300">
                        {ICONS.Search}
                      </div>
                      <input 
                        autoFocus 
                        type="text" 
                        placeholder="Search name or phone..." 
                        className="w-full pl-9 pr-4 py-2.5 bg-gray-50 border border-gray-100 rounded-xl outline-none focus:ring-2 focus:ring-[#3c5a82] text-sm font-medium" 
                        value={custSearchTerm} 
                        onChange={(e) => setCustSearchTerm(e.target.value)} 
                      />
                    </div>
                    <div className="max-h-[220px] overflow-y-auto space-y-0.5 custom-scrollbar">
                      {(allVisibleCustomers || []).length === 0 && customersFetching ? (
                        <div className="p-4 space-y-3">
                          <div className="h-10 bg-gray-100 rounded-xl animate-pulse w-full"></div>
                          <div className="h-10 bg-gray-100 rounded-xl animate-pulse w-full"></div>
                        </div>
                      ) : (allVisibleCustomers || []).length === 0 ? (
                        <div className="p-4 text-center text-gray-400 text-sm font-medium">No {terminology.customersLower} found</div>
                      ) : (
                        (allVisibleCustomers || []).map((c: any) => (
                          <div key={c.id} className="group flex items-center gap-1 rounded-lg hover:bg-[#ebf4ff] transition-colors">
                            <button 
                              onClick={() => handleCustomerSelect(c)} 
                              className="flex-1 min-w-0 px-4 py-2.5 text-left transition-colors"
                            >
                              <p className="text-sm font-bold text-gray-800 group-hover:${theme.colors.primary[700]} truncate">{c.name}</p>
                              <p className="text-[10px] text-gray-400 group-hover:${theme.colors.primary[600]}/60 truncate">{c.phone}</p>
                            </button>
                            {can('customers.edit') && (
                              <button
                                title="Edit customer"
                                onClick={() => {
                                  setCustomerToEdit(c);
                                  setShowCustomerSearch(false);
                                }}
                                className="mr-1.5 shrink-0 p-1.5 rounded-lg text-gray-400 sm:text-gray-300 opacity-100 sm:opacity-0 sm:group-hover:opacity-100 hover:text-[#3c5a82] hover:bg-white transition-all"
                              >
                                {ICONS.Edit}
                              </button>
                            )}
                          </div>
                        ))
                      )}
                    </div>
                    {can('customers.create') && (
                      <button
                        onClick={() => {
                          const preFilledPhone = sanitizePhoneInput(custSearchTerm);
                          setCustomerCreateInitialValues(preFilledPhone ? { phone: preFilledPhone } : undefined);
                          setShowCustomerSearch(false);
                          setIsCustomerCreateOpen(true);
                        }}
                        className="w-full mt-2 py-3 ${theme.colors.primary[600]} text-[10px] font-black uppercase tracking-widest border-t border-gray-50 hover:bg-[#ebf4ff] transition-colors"
                      >
                        + Add New {terminology.customer}
                      </button>
                    )}
                  </div>
                )}
              </div>
            </div>

            <div className="space-y-1">
              <label className="text-[10px] font-black text-gray-400 uppercase tracking-widest ml-1">Order Date</label>
              <input 
                type="date" 
                value={orderDate} 
                onChange={(e) => setOrderDate(e.target.value)} 
                className="w-full px-4 py-3 bg-gray-50 border border-gray-100 rounded-xl focus:ring-2 focus:ring-[#3c5a82] focus:bg-white transition-all cursor-pointer font-bold text-sm" 
              />
            </div>

            <div className="space-y-1">
              <label className="text-[10px] font-black text-gray-400 uppercase tracking-widest ml-1">Order Number</label>
              <input 
                type="text" 
                readOnly 
                value={orderNumber}
                placeholder="Generating..."
                className={`w-full px-4 py-3 bg-gray-100 border border-gray-100 rounded-xl font-mono text-sm font-bold ${orderNumber === 'ERROR' ? 'text-red-600' : ``}`} 
              />
            </div>
          </div>
        )}

        <div className={`grid grid-cols-1 gap-6 ${availablePages.length > 1 && hasMarketing ? 'md:grid-cols-2' : ''}`}>
          {availablePages.length > 1 && (
          <div className="space-y-1">
            <label className="text-[10px] font-black text-gray-400 uppercase tracking-widest ml-1">Select Page</label>
            <select
              value={pageId}
              onChange={(event) => setPageId(event.target.value)}
              className="w-full px-4 py-3 bg-gray-50 border border-gray-100 rounded-xl focus:ring-2 focus:ring-[#3c5a82] focus:bg-white transition-all font-bold text-sm"
            >
              <option value="">Select Page...</option>
              {availablePages.map((page) => (
                <option key={page.id} value={page.id}>
                  {page.name}
                </option>
              ))}
            </select>
            {selectedPage && (
              <p className="ml-1 text-[10px] font-medium text-gray-500">
                {selectedPage.phone}
                {selectedPage.email ? ` • ${selectedPage.email}` : ''}
              </p>
            )}
          </div>
          )}

          {hasMarketing && (
          <div className="space-y-1 relative">
            <label className="text-[10px] font-black text-gray-400 uppercase tracking-widest ml-1">Source Ad</label>
            <div className="relative">
              <button
                type="button"
                onClick={() => setShowSourceAdSearch(!showSourceAdSearch)}
                className="w-full text-left px-4 py-3 bg-gray-50 border border-gray-100 rounded-xl hover:bg-white focus:ring-2 focus:ring-[#3c5a82] transition-all flex justify-between items-center group"
              >
                <div className="flex-1 overflow-hidden">
                  <span className="font-bold block text-sm text-gray-900">{selectedSourceAd ? selectedSourceAd.label : 'Not from an ad'}</span>
                  <p className="text-[10px] text-gray-500 leading-none mt-0.5">
                    {selectedSourceAd && selectedSourceAd.id !== '' ? (selectedSourceAd.metaAdId ? `Ad ID: ${selectedSourceAd.metaAdId}` : `Platform: ${selectedSourceAd.platformName}`) : 'No ad attribution'}
                  </p>
                </div>
                <div className={`transition-transform duration-200 ${showSourceAdSearch ? 'rotate-90' : ''}`}>
                  {ICONS.ChevronRight}
                </div>
              </button>
              {showSourceAdSearch && (
                <div className="absolute top-full left-0 mt-2 w-full bg-white border border-gray-200 shadow-2xl rounded-lg z-[110] p-2 overflow-hidden animate-in fade-in zoom-in-95 duration-200">
                  <div className="relative mb-2">
                    <div className="absolute inset-y-0 left-3 flex items-center pointer-events-none text-gray-300">
                      {ICONS.Search}
                    </div>
                    <input
                      autoFocus
                      type="text"
                      placeholder="Search ad name or ID..."
                      className="w-full pl-9 pr-4 py-2.5 bg-gray-50 border border-gray-100 rounded-xl outline-none focus:ring-2 focus:ring-[#3c5a82] text-sm font-medium"
                      value={sourceAdSearchTerm}
                      onChange={(e) => setSourceAdSearchTerm(e.target.value)}
                    />
                  </div>
                  <div className="max-h-[220px] overflow-y-auto space-y-0.5 custom-scrollbar">
                    {sourceAdOptions.length === 0 ? (
                      <div className="p-4 text-center text-gray-400 text-sm font-medium">No active ads found</div>
                    ) : (
                      sourceAdOptions.map((option) => (
                        <button
                          key={option.id || 'not-from-ad'}
                          type="button"
                          onClick={() => { setSourceAdId(option.id || ''); setShowSourceAdSearch(false); setSourceAdSearchTerm(''); }}
                          className="w-full px-4 py-2.5 text-left hover:bg-[#ebf4ff] rounded-lg group transition-colors"
                        >
                          <p className="text-sm font-bold text-gray-800 group-hover:${theme.colors.primary[700]}">{option.label}</p>
                          {option.id ? (
                            <p className="text-[10px] text-gray-500 group-hover:${theme.colors.primary[600]}/60">{option.platformName ? `${option.platformName} • Ad ID: ${option.metaAdId}` : `Ad ID: ${option.metaAdId}`}</p>
                          ) : (
                            <p className="text-[10px] text-gray-500">Select this if the order was not created from an ad</p>
                          )}
                        </button>
                      ))
                    )}
                  </div>
                </div>
              )}
            </div>
          </div>
          )}
        </div>

        {isSofaCover && (
          <div className="space-y-1">
            <label className="text-[10px] font-black uppercase tracking-widest text-gray-400">Select item</label>
          </div>
        )}

        <div className="border border-gray-100 rounded-lg overflow-x-auto bg-white">
          <table className="w-full min-w-max text-left">
            <thead>
              <tr className="bg-gray-50 border-b border-gray-100">
                {isSofaCover ? (
                  <>
                    <th className="px-4 py-4 text-[10px] font-black text-gray-400 uppercase tracking-widest">Item</th>
                    <th className="px-4 py-4 text-[10px] font-black text-gray-400 uppercase tracking-widest">Fabric</th>
                    <th className="px-4 py-4 text-[10px] font-black text-gray-400 uppercase tracking-widest">Option</th>
                    <th className="px-4 py-4 text-[10px] font-black text-gray-400 uppercase tracking-widest text-center">Qty</th>
                    <th className="px-4 py-4 text-[10px] font-black text-gray-400 uppercase tracking-widest text-right">Rate</th>
                    <th className="px-4 py-4 text-[10px] font-black text-gray-400 uppercase tracking-widest text-right">Amount</th>
                    <th className="px-4 py-4"></th>
                  </>
                ) : (
                  <>
                    <th className="px-6 py-4 text-[10px] font-black text-gray-400 uppercase tracking-widest">{`${terminology.item} Item`}</th>
                    <th className="px-4 py-4 text-[10px] font-black text-gray-400 uppercase tracking-widest text-center">Rate</th>
                    <th className="px-4 py-4 text-[10px] font-black text-gray-400 uppercase tracking-widest text-center">Qty</th>
                    <th className="px-6 py-4 text-[10px] font-black text-gray-400 uppercase tracking-widest text-right">Amount</th>
                    <th className="px-4 py-4"></th>
                  </>
                )}
              </tr>
            </thead>
            <tbody className="divide-y divide-gray-50">
              {isSofaCover && items.map((item, idx) => {
                const currentFabric = orderProductDetails[item.productId]
                  ?? allProductsRef.current.get(item.productId)
                  ?? products.find((product) => product.id === item.productId) as Product | undefined;
                const priceOptions = getSofaCoverPriceOptions(item.sofaCoverType, currentFabric);
                const hasOptionSelector = Boolean(item.sofaCoverType && !['Divan Cover', 'Tea table Cover', 'Stool Cover'].includes(item.sofaCoverType));

                return (
                  <tr key={idx} className="group hover:bg-gray-50/50">
                    <td className="min-w-44 px-4 py-3">
                      <select
                        value={item.sofaCoverType || ''}
                        onChange={(event) => updateSofaCoverRow(idx, { sofaCoverType: (event.target.value || undefined) as SofaCoverItemType | undefined, sofaCoverOption: '' })}
                        className="w-full rounded-xl border border-gray-200 bg-white px-3 py-2.5 text-sm font-semibold text-gray-800 outline-none focus:border-blue-400 focus:ring-2 focus:ring-blue-100"
                      >
                        <option value="">Select item</option>
                        {SOFA_COVER_ITEM_TYPES.map((type) => <option key={type} value={type}>{type}</option>)}
                      </select>
                    </td>
                    <td className="min-w-56 px-4 py-3">
                      <button
                        type="button"
                        onClick={(event) => {
                          setFabricPickerRowIndex(idx);
                          setSearchTerm('');
                          setFabricPickerAnchor(event.currentTarget);
                        }}
                        className="w-full rounded-xl border border-gray-200 bg-white px-3 py-2.5 text-left text-sm text-gray-700 outline-none hover:border-blue-300 focus:border-blue-400 focus:ring-2 focus:ring-blue-100"
                      >
                        <span className={currentFabric ? 'font-semibold text-gray-800' : 'text-gray-400'}>{currentFabric?.name || 'Select item'}</span>
                      </button>
                    </td>
                    <td className="min-w-44 px-4 py-3">
                      {hasOptionSelector ? (
                        <select
                          value={item.sofaCoverOption || ''}
                          onChange={(event) => updateSofaCoverRow(idx, { sofaCoverOption: event.target.value })}
                          disabled={item.sofaCoverType === 'Cushion' && !currentFabric}
                          className="w-full rounded-xl border border-gray-200 bg-white px-3 py-2.5 text-sm text-gray-700 outline-none focus:border-blue-400 focus:ring-2 focus:ring-blue-100 disabled:bg-gray-50 disabled:text-gray-400"
                        >
                          <option value="">{item.sofaCoverType === 'Cushion' && !currentFabric ? 'Select fabric first' : 'Select option'}</option>
                          {priceOptions.map((option) => <option key={option.value} value={option.value}>{option.label}</option>)}
                        </select>
                      ) : item.sofaCoverType === 'Divan Cover' ? (
                        <span className="px-3 text-sm text-gray-500">Seat</span>
                      ) : item.sofaCoverType === 'Tea table Cover' || item.sofaCoverType === 'Stool Cover' ? (
                        <span className="px-3 text-sm text-gray-500">N/A</span>
                      ) : (
                        <span className="px-3 text-sm text-gray-400">Select cover type</span>
                      )}
                    </td>
                    <td className="px-4 py-3 text-center">
                      <NumericInput
                        value={item.quantity}
                        onChange={(value) => updateQuantity(idx, value)}
                        className="w-16 text-center border border-gray-100 rounded-xl focus:ring-2 focus:ring-[#3c5a82] py-2"
                        allowDecimals={false}
                      />
                    </td>
                    <td className="whitespace-nowrap px-4 py-3 text-right text-sm font-semibold text-gray-600">{item.productId && item.sofaCoverType ? formatCurrency(item.rate) : '—'}</td>
                    <td className="whitespace-nowrap px-4 py-3 text-right text-sm font-black text-gray-900">{formatCurrency(item.amount)}</td>
                    <td className="px-4 py-3 text-right">
                      <button type="button" onClick={() => removeItem(idx)} aria-label="Remove item" className="p-2 text-red-300 hover:text-red-600 hover:bg-red-50 rounded-lg transition-all">
                        {ICONS.Delete}
                      </button>
                    </td>
                  </tr>
                );
              })}
              {!isSofaCover && items.map((item, idx) => (
                <tr key={idx} className="group hover:bg-gray-50/50">
                  <td className="px-6 py-4">
                    <div className="flex items-center gap-4">
                      {(allProductsRef.current.get(item.productId) ?? products.find(p => p.id === item.productId))?.image && (
                        <img src={(allProductsRef.current.get(item.productId) ?? products.find(p => p.id === item.productId))?.image} className="w-12 h-12 rounded-full object-cover border border-gray-100 shadow-sm" />
                      )}
                      <span className="font-bold text-gray-800 text-sm">{item.productName}</span>
                    </div>
                  </td>
                  <td className="px-4 py-4 text-center text-sm font-bold text-gray-600">
                    {item.originalRate && item.originalRate !== item.rate ? (
                      <div className="flex items-center justify-center gap-2">
                        <span className="line-through text-gray-300 text-xs">{formatCurrency(item.originalRate)}</span>
                        <span className="text-emerald-600">{formatCurrency(item.rate)}</span>
                      </div>
                    ) : (
                      formatCurrency(item.rate)
                    )}
                  </td>
                  <td className="px-4 py-4 text-center">
                    <div className="flex items-center justify-center gap-2">
                      <NumericInput
                        value={item.quantity}
                        onChange={(value) => updateQuantity(idx, value)}
                        className="w-16 text-center border border-gray-100 rounded-xl focus:ring-2 focus:ring-[#3c5a82] py-2"
                        allowDecimals={false}
                      />
                      {getItemUnitLabel(item.productId) && (
                        <span className="whitespace-nowrap text-xs font-semibold text-gray-500">
                          {getItemUnitLabel(item.productId)}
                        </span>
                      )}
                    </div>
                  </td>
                  <td className="px-6 py-4 text-right font-black text-gray-900 text-sm">{formatCurrency(item.amount)}</td>
                  <td className="px-4 py-4 text-right">
                    <button onClick={() => removeItem(idx)} className="p-2 text-red-200 hover:text-red-500 hover:bg-red-50 rounded-lg transition-all">
                      {ICONS.Delete}
                    </button>
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>

        {isSofaCover && (
          <div className="relative mt-2">
            <button
              type="button"
              onClick={addSofaCoverRow}
              className={`flex items-center gap-2 ${theme.colors.primary.text} font-black text-[10px] uppercase tracking-widest hover:${theme.colors.primary[50]} px-4 py-2.5 rounded-xl border-2 border-dashed ${theme.colors.primary.border} transition-all`}
            >
              {ICONS.Plus} Add an item
            </button>
          </div>
        )}

        {isSofaCover && fabricPickerRowIndex !== null && (
          <PortalMenu
            anchorEl={fabricPickerAnchor}
            open={Boolean(fabricPickerAnchor)}
            onClose={() => {
              setFabricPickerAnchor(null);
              setFabricPickerRowIndex(null);
              setSearchTerm('');
            }}
            align="left"
            width={Math.min(380, window.innerWidth - 24)}
          >
            <div className="p-2">
              <div className="relative mb-2">
                <div className="pointer-events-none absolute inset-y-0 left-3 flex items-center text-gray-300">{ICONS.Search}</div>
                <input
                  autoFocus
                  type="search"
                  value={searchTerm}
                  onChange={(event) => setSearchTerm(event.target.value)}
                  placeholder="Search catalog..."
                  className="w-full rounded-xl border border-gray-100 bg-gray-50 py-2.5 pl-9 pr-4 text-sm font-medium outline-none focus:ring-2 focus:ring-[#3c5a82]"
                />
              </div>
              <div className="max-h-[min(55vh,320px)] overflow-y-auto space-y-0.5 custom-scrollbar">
                {productsSearchQuery.isError && productSearchSettled ? (
                  <div className="p-4 text-center text-sm font-medium text-red-500">Unable to search fabrics. Please try again.</div>
                ) : products.length === 0 && (!productSearchSettled || productsSearchQuery.isFetching) ? (
                  <div className="space-y-3 p-4">
                    <div className="h-10 w-full animate-pulse rounded-xl bg-gray-100" />
                    <div className="h-10 w-full animate-pulse rounded-xl bg-gray-100" />
                  </div>
                ) : products.filter((product) => product.itemType !== 'batch').length === 0 ? (
                  <div className="p-4 text-center text-sm font-medium text-gray-400">No fabrics found</div>
                ) : (
                  products.filter((product) => product.itemType !== 'batch').map((fabric) => {
                    const pickerItem = items[fabricPickerRowIndex];
                    const fabricPriceOptions = getSofaCoverPriceOptions(pickerItem?.sofaCoverType, fabric);
                    const selectedPriceOption = fabricPriceOptions.find((option) => option.value === normalizeSofaCoverOption(pickerItem?.sofaCoverOption));
                    const fabricPricing = parseSofaCoverPricing(fabric);
                    const previewPrice = pickerItem?.sofaCoverType === 'Divan Cover'
                      ? Number(fabricPricing.divanCover?.perSeat) || 0
                      : pickerItem?.sofaCoverType === 'Tea table Cover'
                        ? Number(fabricPricing.teaTableCover) || 0
                        : pickerItem?.sofaCoverType === 'Stool Cover'
                          ? Number(fabricPricing.stoolCover) || 0
                          : selectedPriceOption?.price;
                    return (
                      <button
                        key={fabric.id}
                        type="button"
                        onClick={() => selectSofaCoverFabric(fabricPickerRowIndex, fabric as Product)}
                        className="group flex w-full items-center gap-3 rounded-xl px-3 py-2.5 text-left transition-colors hover:bg-[#ebf4ff]"
                      >
                        {fabric.image ? <img src={fabric.image} alt="" className="h-10 w-10 shrink-0 rounded-full border border-gray-100 object-cover shadow-sm" /> : null}
                        <div className="min-w-0 flex-1">
                          <p className="truncate text-sm font-bold text-gray-800">{fabric.name}</p>
                          <p className="text-[10px] font-bold uppercase tracking-widest text-gray-400">
                            {previewPrice === undefined ? 'Select option to view price' : formatCurrency(previewPrice)}
                          </p>
                          <p className={`text-[10px] font-bold uppercase tracking-widest ${(fabric.stock ?? 0) <= 0 ? 'text-red-500' : 'text-gray-400'}`}>
                            Stock: {fabric.stock ?? 0}
                          </p>
                        </div>
                      </button>
                    );
                  })
                )}
              </div>
              {productsSearchQuery.hasNextPage && (
                <button
                  type="button"
                  onClick={() => productsSearchQuery.fetchNextPage()}
                  disabled={productsSearchQuery.isFetchingNextPage}
                  className="mt-2 w-full border-t border-gray-100 px-1 pb-1 pt-2 text-xs font-bold text-gray-500 hover:text-gray-800 disabled:opacity-50"
                >
                  {productsSearchQuery.isFetchingNextPage ? 'Loading...' : 'Load more products'}
                </button>
              )}
            </div>
          </PortalMenu>
        )}

        {isVaccineCenter && selectedCustomer && items.length > 0 && (
          <section className="border border-[#c7dff5] rounded-lg bg-[#f7fbff] p-5 space-y-4" aria-label="Vaccine dosage schedule">
            <div>
              <h3 className="text-sm font-black text-gray-800 uppercase tracking-widest">Dosage Schedule</h3>
            </div>
            {selectedCustomer.age === null || selectedCustomer.age === undefined ? (
              <p className="text-sm text-gray-500">The selected patient does not have an age recorded.</p>
            ) : vaccineDoseDisplay.length === 0 ? (
              <p className="text-sm text-gray-500">No matching dosage schedule was found for this patient.</p>
            ) : (
              <div className="space-y-3">
                {vaccineDoseDisplay.map((dose, index) => (
                  <div key={`${dose.productName}-${dose.doseLabel}-${index}`} className="flex flex-col gap-1 sm:flex-row sm:items-center sm:justify-between border-t border-[#dceafb] pt-3 first:border-t-0 first:pt-0">
                    <div>
                      <p className="text-sm font-bold text-gray-800">{dose.productName}</p>
                      <p className="text-xs text-gray-500">{dose.doseLabel}</p>
                    </div>
                    <div className="flex items-center gap-3">
                      <p className="text-sm font-black text-[#3c5a82]">{dose.date}</p>
                      {dose.isFirstDose && (
                        <input
                          type="date"
                          value={dose.dateInput}
                          onChange={(event) => setFirstDoseDates((previous) => ({
                            ...previous,
                            [dose.productId]: event.target.value,
                          }))}
                          className="h-8 w-8 appearance-none rounded-lg border border-[#c7dff5] bg-white p-1 text-transparent focus:ring-2 focus:ring-[#3c5a82] [&::-webkit-calendar-picker-indicator]:m-0 [&::-webkit-calendar-picker-indicator]:opacity-100 [&::-webkit-datetime-edit]:hidden"
                          aria-label={`Select first dose date for ${dose.productName}`}
                        />
                      )}
                    </div>
                  </div>
                ))}
              </div>
            )}
          </section>
        )}

        {!isSofaCover && <div className="relative mt-2">
          <button
            onClick={() => {
              setShowProductSearch(prev => !prev);
              setSelectedProductIds(new Set());
              setSearchTerm('');
            }}
            className={`flex items-center gap-2 ${theme.colors.primary.text} font-black text-[10px] uppercase tracking-widest hover:${theme.colors.primary[50]} px-4 py-2.5 rounded-xl border-2 border-dashed ${theme.colors.primary.border} transition-all`}
          >
            {ICONS.Plus} Add an item
          </button>

          {showProductSearch && (
            <div className="absolute top-full left-0 mt-2 w-full max-w-md bg-white border border-gray-200 shadow-2xl rounded-lg z-[100] p-2 animate-in slide-in-from-top-2 duration-200">
              <div className="relative mb-2">
                <div className="absolute inset-y-0 left-3 flex items-center pointer-events-none text-gray-300">
                  {ICONS.Search}
                </div>
                <input
                  autoFocus
                  type="text"
                  placeholder="Search catalog..."
                  className="w-full pl-9 pr-4 py-2.5 bg-gray-50 border border-gray-100 rounded-xl outline-none focus:ring-2 focus:ring-[#3c5a82] text-sm font-medium"
                  value={searchTerm}
                  onChange={(e) => setSearchTerm(e.target.value)}
                />
              </div>
              <div className="max-h-[260px] overflow-y-auto space-y-0.5 custom-scrollbar">
                {productsSearchQuery.isError && productSearchSettled ? (
                  <div className="p-4 text-center text-red-500 text-sm font-medium">
                    Unable to search {terminology.itemsLower}. Please try again.
                  </div>
                ) : products.length === 0 && (!productSearchSettled || productsSearchQuery.isFetching) ? (
                  <div className="p-4 space-y-3">
                    <div className="h-10 bg-gray-100 rounded-xl animate-pulse w-full"></div>
                    <div className="h-10 bg-gray-100 rounded-xl animate-pulse w-full"></div>
                    <div className="h-10 bg-gray-100 rounded-xl animate-pulse w-full"></div>
                  </div>
                ) : products.length === 0 ? (
                  <div className="p-4 text-center text-gray-400 text-sm font-medium">No {terminology.itemsLower} found</div>
                ) : (
                  products.map(p => (
                    <button
                      key={p.id}
                      onClick={() => isMultiSelectMode ? toggleProductSelection(p.id) : addItem(p.id)}
                      className={`flex items-center gap-4 w-full px-4 py-3 text-left rounded-xl group transition-all ${
                        isMultiSelectMode && selectedProductIds.has(p.id) ? 'bg-[#dbeafe] ring-2 ring-[#3c5a82]' : 'hover:bg-[#ebf4ff]'
                      }`}
                    >
                      {isMultiSelectMode && (
                        <div className={`w-5 h-5 rounded border-2 flex items-center justify-center transition-all shrink-0 ${
                          selectedProductIds.has(p.id) ? 'bg-[#3c5a82] border-[#3c5a82]' : 'border-gray-300'
                        }`}>
                          {selectedProductIds.has(p.id) && (
                            <svg className="w-3 h-3 text-white" fill="none" viewBox="0 0 24 24" stroke="currentColor" strokeWidth={3}>
                              <path strokeLinecap="round" strokeLinejoin="round" d="M5 13l4 4L19 7" />
                            </svg>
                          )}
                        </div>
                      )}
                      {(allProductsRef.current.get(p.id) ?? p).image && (
                        <img src={(allProductsRef.current.get(p.id) ?? p).image} className="w-10 h-10 rounded-full object-cover border border-gray-100 shadow-sm" />
                      )}
                      <div className="flex-1 min-w-0">
                        <p className="text-sm font-bold text-gray-800 group-hover:${theme.colors.primary[700]} truncate">{p.name}</p>
                        <p className="text-[10px] font-bold ${theme.colors.primary[600]}/60 uppercase tracking-widest">{formatCurrency(p.salePrice)}</p>
                        {p.itemType === 'batch' ? (
                          <p className="text-[10px] font-bold text-gray-400 uppercase tracking-widest">Population: {p.population ?? 0} • Age: {p.averageAgeDays ?? 0} days</p>
                        ) : (
                          <p className={`text-[10px] font-bold uppercase tracking-widest ${p.stock <= 0 ? 'text-red-500' : 'text-gray-400'}`}>Stock: {p.stock ?? 0}</p>
                        )}
                      </div>
                    </button>
                  ))
                )}
              </div>
              {productsSearchQuery.hasNextPage && (
                <button
                  type="button"
                  onClick={() => productsSearchQuery.fetchNextPage()}
                  disabled={productsSearchQuery.isFetchingNextPage}
                  className="w-full mt-2 border-t border-gray-100 pt-2 pb-1 text-xs font-bold text-gray-500 hover:text-gray-800 disabled:opacity-50"
                >
                  {productsSearchQuery.isFetchingNextPage ? 'Loading more…' : 'Load more products'}
                </button>
              )}
              {isMultiSelectMode && selectedProductIds.size > 0 && (
                <div className="mt-2 pt-2 border-t border-gray-100 px-1">
                  <button
                    onClick={addSelectedItems}
                    className={`w-full py-2.5 ${theme.colors.primary[600]} text-white font-bold text-sm rounded-xl hover:${theme.colors.primary[700]} transition-all flex items-center justify-center gap-2`}
                  >
                    {ICONS.Check} Add {selectedProductIds.size} {selectedProductIds.size > 1 ? terminology.itemsLower : terminology.itemLower}
                  </button>
                </div>
              )}
            </div>
          )}
        </div>}

        {showOrderCollages && (
          <section className="mt-6 space-y-3" aria-label={isSofaCover ? 'Required order collage' : 'Order collage'}>
            <div>
              <h3 className="ml-1 text-[10px] font-black uppercase tracking-widest text-gray-400">Order Collage {isSofaCover && <span className="text-red-500">*</span>}</h3>
            </div>
            <div className="grid grid-cols-3 gap-3 sm:grid-cols-4 md:grid-cols-6">
              {savedCollageUrls.map((url, index) => (
                <div key={`${url}-${index}`} className="relative aspect-square overflow-hidden rounded-lg border border-gray-200 bg-gray-50">
                  <img src={url} alt={`Saved collage ${index + 1}`} className="h-full w-full object-cover" />
                  <button type="button" onClick={() => setSavedCollageUrls((current) => current.filter((_, itemIndex) => itemIndex !== index))} aria-label={`Remove saved collage ${index + 1}`} className="absolute right-1 top-1 flex h-7 w-7 items-center justify-center rounded-full bg-black/65 text-lg leading-none text-white">×</button>
                </div>
              ))}
              {collageUploads.map((upload, index) => (
                <div key={`${upload.name}-${index}`} className="relative aspect-square overflow-hidden rounded-lg border border-gray-200 bg-gray-50">
                  <img src={upload.dataUrl} alt={upload.name} className="h-full w-full object-cover" />
                  <button type="button" onClick={() => setCollageUploads((current) => current.filter((_, itemIndex) => itemIndex !== index))} aria-label={`Remove ${upload.name}`} className="absolute right-1 top-1 flex h-7 w-7 items-center justify-center rounded-full bg-black/65 text-lg leading-none text-white">×</button>
                </div>
              ))}
              <label className="flex aspect-square cursor-pointer items-center justify-center rounded-lg border-2 border-dashed border-gray-300 bg-white text-gray-500 transition hover:border-blue-400 hover:bg-blue-50" aria-label="Add collage images">
                <input type="file" accept="image/*" multiple className="sr-only" onChange={(event) => { void addCollageFiles(event.target.files); event.target.value = ''; }} />
                <span className="flex h-11 w-11 items-center justify-center rounded-md border border-gray-300"><span className="text-3xl font-light leading-none">+</span></span>
              </label>
            </div>
          </section>
        )}

        <div className="flex flex-col md:flex-row justify-between gap-12 pt-6">
          <div className="flex-1 space-y-2">
            <label className="text-[10px] font-black text-gray-400 uppercase tracking-widest ml-1">Order Notes / Terms</label>
            <textarea 
              placeholder="Internal notes or special instructions for this order..." 
              value={notes} 
              onChange={(e) => setNotes(e.target.value)} 
              className="w-full px-5 py-4 bg-gray-50 border border-gray-100 rounded-lg h-32 focus:ring-2 focus:ring-[#3c5a82] focus:bg-white outline-none font-medium text-sm transition-all" 
            />
          </div>
          <div className="w-full md:w-96 space-y-4 bg-gray-50/50 p-8 rounded-lg border border-gray-100">
            <div className="flex justify-between items-center text-gray-500 text-[12px] font-bold uppercase tracking-widest">
              <span>Subtotal</span>
              <span className="text-gray-900 font-black">{formatCurrency(subtotal)}</span>
            </div>
            <div className="flex justify-between items-center text-gray-500 text-[12px] font-bold uppercase tracking-widest">
              <span>Discount</span>
              <div className="flex items-center gap-2">
                <span className="text-xs text-gray-500 font-black">৳</span>
                <NumericInput 
                  value={discount} 
                  onChange={handleDiscountChange}
                  className="w-20 text-right py-1.5 border border-gray-100 rounded-lg focus:ring-2 focus:ring-[#3c5a82] text-gray-900 bg-white"
                  allowDecimals={true}
                  decimalPlaces={2}
                />
              </div>
            </div>
            <div className="flex justify-between items-center text-gray-500 text-[12px] font-bold uppercase tracking-widest">
              <span>Shipping</span>
              <div className="flex items-center gap-2">
                <span className="text-xs text-gray-500 font-black">৳</span>
                <NumericInput
                  value={shipping}
                  onChange={(value) => setShipping(String(value))}
                  className="w-20 text-right py-1.5 border border-gray-100 rounded-lg focus:ring-2 focus:ring-[#3c5a82] text-gray-900 bg-white"
                  allowDecimals={true}
                  decimalPlaces={2}
                />
              </div>
            </div>
            <div className="pt-6 border-t-4 border-[#c7dff5] flex justify-between items-center">
              <span className="text-sm font-black text-gray-900 uppercase tracking-tighter">Total</span>
              <div className="flex items-center gap-2">
                <span className="text-xs text-[#3c5a82] font-black">৳</span>
                <NumericInput
                  value={total}
                  onChange={handleTotalChange}
                  min={0}
                  max={calculatedTotal}
                  className="w-24 text-right py-1.5 border border-[#c7dff5] rounded-lg focus:ring-2 focus:ring-[#3c5a82] text-[#3c5a82] bg-white font-black"
                  allowDecimals={true}
                  decimalPlaces={2}
                  aria-label="Order total"
                />
              </div>
            </div>
            {error && (
              <div className="p-4 bg-red-50 border border-red-200 rounded-lg">
                <p className="text-sm font-bold text-red-600">{String(error)}</p>
              </div>
            )}
            <Button 
              onClick={handleSave}
              variant="primary"
              size="lg"
              className="w-full mt-4"
              disabled={saving}
              loading={saving}
            >
              {isEdit ? 'Update Order' : 'Create Order'}
            </Button>
          </div>
        </div>
      </div>

      <DuplicateOrderModal
        isOpen={showDuplicateModal}
        duplicateOrder={duplicateOrder}
        onConfirm={handleConfirmDuplicateOrder}
        onCancel={handleCancelDuplicate}
        isLoading={saving}
      />
      {isCustomerCreateOpen && (
        <CustomerCreateModal
          isOpen
          onClose={() => setIsCustomerCreateOpen(false)}
          initialValues={customerCreateInitialValues}
          onCreated={handleCustomerSelect}
        />
      )}
      {customerToEdit && (
        <CustomerCreateModal
          isOpen
          onClose={() => setCustomerToEdit(null)}
          editingCustomer={customerToEdit}
          onUpdated={(updated) => {
            seedCustomerCache(updated);
            setCustomerToEdit(null);
          }}
        />
      )}
    </div>
  );
};

export default OrderForm;

