
import React, { useMemo, useState } from 'react';
import { useParams, useNavigate, useLocation } from 'react-router-dom';
import { useQueries, useQuery, useQueryClient } from '@tanstack/react-query';
import { db } from '../db';
import { OrderStatus, Order, VaccineDosageRule, VaccineScheduleRule, type ProcessOrderReturnExchangePayload, type ConfirmPartialDeliveryPayload, type ConfirmationStatus } from '../types';
import { formatCurrency, ICONS, getPaymentStatusBadgeColor, getPaymentStatusLabel, getStatusColor, getStatusDisplayName } from '../constants';
import { Button, Dialog, Modal, FraudCheckModal, OrderCompletionModal, CommonPaymentModal, type OrderCompletionFormState, SteadfastModal, CarryBeeModal, PaperflyModal, PathaoModal, OrderReturnExchangeModal, ConfirmationStatusDot } from '../components';
import { theme, mixThemeColorWithWhite, resolveThemeColorPalette } from '../theme';
import { useAccounts, useCategories, useOrder, useOrderSurveyStatus, useCustomer, useProductImagesByIds, useCompanySettings, useInvoiceSettings, useUser, usePaymentMethods, useMetaAd, useCourierSettings, useSystemDefaults, useCourierTrackingEvents, useUnits } from '../src/hooks/useQueries';
import { useUpdateOrder, useCreateOrder, useCompletePickedOrder, useAddCourierCompletionExpense, useCheckFraudCourierHistory, useDeleteOrder, useProcessOrderReturnExchange, useConfirmPartialDelivery, useTriggerSurveyCall, useRetrySurveyCall, useCancelSurveyCall } from '../src/hooks/useMutations';
import { useToastNotifications } from '../src/contexts/ToastContext';
import { useAuth } from '../src/contexts/AuthProvider';
import { LoadingOverlay } from '../components';
import { handlePrintOrder } from '../src/utils/printUtils';
import { buildHistoryBackState, getPreservedRouteState } from '../src/utils/navigation';
import { useRolePermissions } from '../src/hooks/useRolePermissions';
import { useCapabilities } from '../src/hooks/useCapabilities';
import { getBusinessTerminology, isSofaCoverOrderStatusEditable, translateBusinessInventoryTerms } from '../src/utils/businessMode';
import {
  buildLocalDateTime,
  formatActivityStatusTimestamp,
  formatDate,
  formatDateTime,
  formatDateTimeParts,
  formatHistoryMoment,
  formatHistoryTextForTimeline,
  getCurrentTime,
  getPaperflyReferenceNumber,
  getCourierAutoFinalizedOutcome,
  getPreferredCourierFromHistory,
  getTodayDate,
  normalizePhoneSearchValue,
  parseHistoryTimestamp,
} from '../utils';
import { getOrderCompanyPage } from '../src/utils/companyPages';
import { fetchDeliveryPersonsPage, fetchProductById } from '../src/services/supabaseQueries';
import { CalendarDays, ChevronLeft, ChevronRight, ReceiptText, UserRound, VenusAndMars, Weight, Ruler, Droplets, MapPin, Phone } from 'lucide-react';
import { InvoiceContactIcon } from '../components/InvoiceContactIcon';
import { InvoiceLayout } from '../components';

const formatDoseDate = (date: Date): string => {
  const day = date.getDate();
  const suffix = day % 10 === 1 && day !== 11 ? 'st' : day % 10 === 2 && day !== 12 ? 'nd' : day % 10 === 3 && day !== 13 ? 'rd' : 'th';
  return `${day}${suffix} ${date.toLocaleString('en-US', { month: 'long' })}, ${date.getFullYear()}`;
};

const getSofaCoverOptionLabel = (option: string | undefined, type: string | undefined, pricing?: string | null): string => {
  if (type === 'Tea table Cover' || type === 'Stool Cover') return 'N/A';
  if (type === 'Divan Cover') return 'Seat';
  if (!option) return '—';
  if (type !== 'Cushion' || !pricing) return option;

  try {
    const cushions = JSON.parse(pricing)?.cushions;
    const cushion = Array.isArray(cushions) ? cushions.find((entry: { id?: string }) => entry.id === option) : undefined;
    return String(cushion?.size || option);
  } catch {
    return option;
  }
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

const getMatchingDosageRule = (rules: VaccineDosageRule[], age: number): VaccineDosageRule | null => rules.find((rule) => {
  if (rule.ageFrom === '' || rule.ageFrom === undefined) return false;
  if (rule.operator === '<') return age < rule.ageFrom;
  if (rule.operator === '>') return age > rule.ageFrom;
  return rule.ageTo !== undefined && rule.ageTo !== '' && age >= rule.ageFrom && age <= rule.ageTo;
}) || null;

const OrderDetails: React.FC = () => {
  const { id } = useParams();
  const navigate = useNavigate();
  const queryClient = useQueryClient();
  const location = useLocation();
  const toast = useToastNotifications();
  const { user: authUser } = useAuth();
  const user = authUser || db.currentUser;
  const { can, canAccessRecord, isAdminAccessUser } = useRolePermissions();
  const { settings: capabilitySettings, hasCapability, hasSubCapability } = useCapabilities(Boolean(user));
  const terminology = getBusinessTerminology(capabilitySettings?.businessMode);
  const translateInventoryText = (text: string) => translateBusinessInventoryTerms(text, capabilitySettings?.businessMode);
  const isSofaCover = capabilitySettings?.businessMode === 'sofa_cover';
  const createCompletionForm = (activeOrder?: Order | null): OrderCompletionFormState => ({
    outcome: 'Delivered',
    date: getTodayDate(),
    time: getCurrentTime(),
    accountId: '',
    amount: activeOrder ? Math.max(activeOrder.total - activeOrder.paidAmount, 0) : 0,
    paymentMethod: '',
    categoryId: '',
    note: '',
    refundAmount: 0,
    refundAccountId: '',
    refundPaymentMethod: '',
    additionalExpenseAmount: 0,
    additionalExpenseCategoryId: '',
  });
  
  // Query data
  const { data: storedOrder, isPending: orderLoading, error: orderError } = useOrder(id || '');
  const hasSurvey = Boolean(storedOrder?.surveyStatus || storedOrder?.surveyEvents?.length);
  const { data: liveSurvey } = useOrderSurveyStatus(id || '', hasSurvey);
  const order = useMemo(() => (
    storedOrder && liveSurvey ? { ...storedOrder, ...liveSurvey } : storedOrder
  ), [storedOrder, liveSurvey]);
  const { data: customer, refetch: refetchCustomer } = useCustomer(order ? order.customerId : undefined);
  const { data: createdByUser } = useUser(order?.createdBy);
  const orderItemProductIds = useMemo(
    () => Array.from(new Set((order?.items || []).map((item) => String(item?.productId || '').trim()).filter(Boolean))),
    [order?.items]
  );
  const productQueries = useQueries({
    queries: orderItemProductIds.map((productId) => ({
      queryKey: ['product', productId],
      queryFn: () => fetchProductById(productId),
      enabled: Boolean(productId),
      staleTime: 5 * 60 * 1000,
    })),
  });
  const orderProducts = useMemo(
    () => productQueries.flatMap((query) => query.data ? [query.data] : []),
    [productQueries],
  );
  const { data: productImages = {} } = useProductImagesByIds(orderItemProductIds);
  const { data: units = [], isPending: unitsLoading } = useUnits();
  const unitById = useMemo(() => new Map(units.map((unit: any) => [String(unit.id), unit])), [units]);
  const productById = useMemo(() => new Map(orderProducts.map((product) => [product.id, product])), [orderProducts]);
  const readyFabricRows = useMemo(() => {
    const seenProductIds = new Set<string>();
    return (order?.items || []).map((item, index) => {
      const productId = String(item.productId || '').trim();
      const product = productById.get(item.productId);
      const unit = product?.unitId ? unitById.get(product.unitId) : undefined;
      return {
        item,
        index,
        productId,
        inputKey: productId || `item-${index}`,
        product,
        unit,
        isFraction: Boolean(unit?.isFraction ?? unit?.is_fraction),
      };
    }).filter(({ productId }) => {
      if (!productId) return true;
      if (seenProductIds.has(productId)) return false;
      seenProductIds.add(productId);
      return true;
    });
  }, [order?.items, productById, unitById]);
  const fabricConsumptionRows = readyFabricRows.filter(({ item }) => item.fabricStockUsed != null);
  const { data: companySettings } = useCompanySettings();
  const { data: invoiceSettings } = useInvoiceSettings();
  const showOrderCollages = isSofaCover || Boolean(invoiceSettings?.enableOrderCollages);
  const canPrintOrderCollages = isSofaCover || (capabilitySettings?.businessMode === 'general_retail' && Boolean(invoiceSettings?.enableOrderCollages));
  const collageImages = (order?.collageUrls || []).filter(Boolean);
  const weightUnit = companySettings?.weightUnit || 'kg';
  const heightUnit = companySettings?.heightUnit || 'cm';
  const weightLabel = weightUnit === 'pound' ? 'lb' : weightUnit === 'gram' ? 'g' : 'kg';
  const formattedCustomerHeight = customer?.height == null
    ? 'N/A'
    : heightUnit === 'feet-inches'
      ? `${Math.floor(customer.height / 12)} ft ${Math.round(customer.height % 12)} in`
      : `${customer.height} cm`;
  const { data: systemDefaults } = useSystemDefaults();
  const themeColorHex = useMemo(() => {
    const tc = systemDefaults?.themeColor || db.settings.defaults?.themeColor || '#0f2f57';
    return resolveThemeColorPalette(tc).primary;
  }, [systemDefaults?.themeColor]);
  const invoiceLogoWidth = Math.max(0, Number(invoiceSettings?.logoWidth || db.settings.invoice.logoWidth));
  const invoiceLogoHeight = Math.max(0, Number(invoiceSettings?.logoHeight || db.settings.invoice.logoHeight));
  const invoiceLogoStyle = {
    '--details-logo-mobile-width': `${Math.round(invoiceLogoWidth * 0.6)}px`,
    '--details-logo-mobile-height': `${Math.round(invoiceLogoHeight * 0.6)}px`,
    '--details-logo-tablet-width': `${Math.round(invoiceLogoWidth * 0.8)}px`,
    '--details-logo-tablet-height': `${Math.round(invoiceLogoHeight * 0.8)}px`,
    '--details-logo-width': `${invoiceLogoWidth}px`,
    '--details-logo-height': `${invoiceLogoHeight}px`,
  } as React.CSSProperties;
  const { data: accounts = [] } = useAccounts();
  const { data: expenseCategories = [] } = useCategories('Expense');
  const { data: paymentMethods = [] } = usePaymentMethods();
  const { data: sourceAdDetails } = useMetaAd(order?.sourceAd || undefined, Boolean(order?.sourceAd) && hasCapability('marketing'));
  const { data: courierSettings } = useCourierSettings();
  const { data: deliveryPersonsPage } = useQuery({
    queryKey: ['deliveryPersons', 'active-list'],
    queryFn: ({ signal }) => fetchDeliveryPersonsPage(1, 200, { search: '' }, { signal }),
    enabled: isSofaCover,
    staleTime: 60 * 1000,
  });
  const deliveryPersons = deliveryPersonsPage?.data || [];
  const { data: courierTrackingData } = useCourierTrackingEvents(id || '');
  const courierTrackingEvents = courierTrackingData?.data || [];
  const sourceAdInfo = useMemo(() => {
    if (!order?.sourceAd || !sourceAdDetails) return null;
    return sourceAdDetails;
  }, [order?.sourceAd, sourceAdDetails]);
  
  // Mutations
  const updateMutation = useUpdateOrder();
  const createOrderMutation = useCreateOrder();
  const completePickedOrderMutation = useCompletePickedOrder();
  const addCourierCompletionExpenseMutation = useAddCourierCompletionExpense();
  const deleteOrderMutation = useDeleteOrder();
  const processReturnExchangeMutation = useProcessOrderReturnExchange();
  const confirmPartialDeliveryMutation = useConfirmPartialDelivery();
  const triggerSurveyCallMutation = useTriggerSurveyCall();
  const retrySurveyCallMutation = useRetrySurveyCall();
  const cancelSurveyCallMutation = useCancelSurveyCall();
  const [showDeleteOrderConfirmation, setShowDeleteOrderConfirmation] = useState(false);
  const [showReturnExchangeModal, setShowReturnExchangeModal] = useState(false);
  
  const handleDeleteOrder = () => {
    setShowDeleteOrderConfirmation(true);
  };

  const confirmDeleteOrder = async () => {
    if (!order) return;

    try {
      await deleteOrderMutation.mutateAsync(order.id);
      toast.success('Order moved to the recycle bin');
      navigate('/orders', { state: { refreshOrders: true } });
    } catch (err) {
      console.error('Failed to delete order:', err);
      toast.error(err instanceof Error ? err.message : 'Could not delete the order. Please try again.');
    }
  };

  // Modal and form state
  const [showCompletionModal, setShowCompletionModal] = useState(false);
  const [completionExpenseOnly, setCompletionExpenseOnly] = useState(false);
  const [showSteadfast, setShowSteadfast] = useState(false);
  const [showCarryBee, setShowCarryBee] = useState(false);
  const [showPaperfly, setShowPaperfly] = useState(false);
  const [showPathao, setShowPathao] = useState(false);
  const [showFraudCheckModal, setShowFraudCheckModal] = useState(false);
  const [showSurveyIndicatorTooltip, setShowSurveyIndicatorTooltip] = useState(false);
  const [completionForm, setCompletionForm] = useState<OrderCompletionFormState>(createCompletionForm());
  const [isActionOpen, setIsActionOpen] = useState(false);
  const [isCollageViewerOpen, setIsCollageViewerOpen] = useState(false);
  const [activeCollageIndex, setActiveCollageIndex] = useState(0);
  const [showPaymentModal, setShowPaymentModal] = useState(false);
  const [showRefundModal, setShowRefundModal] = useState(false);
  const [showStatusTransitionModal, setShowStatusTransitionModal] = useState(false);
  const [showOnHoldModal, setShowOnHoldModal] = useState(false);
  const [onHoldNote, setOnHoldNote] = useState('');
  const [fabricStockInputs, setFabricStockInputs] = useState<Record<string, string>>({});
  const [showCourierSelectionModal, setShowCourierSelectionModal] = useState(false);
  const [isExchangeConsignment, setIsExchangeConsignment] = useState(false);
  const [courierHistoryData, setCourierHistoryData] = useState<any>(null);
  const courierHistoryMutation = useCheckFraudCourierHistory();
  const [showManualCourierModal, setShowManualCourierModal] = useState(false);
  const [manualCourierNote, setManualCourierNote] = useState('');
  const [manualDeliveryPersonId, setManualDeliveryPersonId] = useState('');
  const [manualShippingCost, setManualShippingCost] = useState('');
  const [isRepairCourierAssignment, setIsRepairCourierAssignment] = useState(false);
  const [isEditingManualCourier, setIsEditingManualCourier] = useState(false);
  const [pickedShippingAccountId, setPickedShippingAccountId] = useState('');
  const [pickedShippingCategoryId, setPickedShippingCategoryId] = useState('');

  const isBusinessGrowthEnabled = hasCapability('grow_your_business');
  const currentCustomerPhone = normalizePhoneSearchValue(customer?.phone || order?.customerPhone || '');
  const storedFraudPhone = normalizePhoneSearchValue(customer?.fraudCheckPhone || '');
  const storedFraudResult = customer?.fraudCheckResult && (!storedFraudPhone || storedFraudPhone === currentCustomerPhone)
    ? customer.fraudCheckResult
    : null;
  const activeFraudResult = courierHistoryMutation.data || storedFraudResult;
  const fraudPercentage = courierHistoryMutation.data?.summary?.successRatio
    ?? (storedFraudResult ? (customer?.fraudCheckPercentage ?? storedFraudResult.summary.successRatio) : null);

  React.useEffect(() => {
    if (!order?.customerId) return;
    const checkedAt = customer?.fraudCheckedAt ? new Date(customer.fraudCheckedAt).getTime() : 0;
    if (checkedAt >= orderCreatedAt && checkedAt > 0) return;

    const timer = window.setInterval(() => {
      void refetchCustomer();
      if (!courierHistoryMutation.data && !courierHistoryMutation.isPending && /^0\d{10}$/.test(currentCustomerPhone)) {
        courierHistoryMutation.mutate({
          phone: currentCustomerPhone,
          customerId: order.customerId,
        });
      }
    }, 2000);
    return () => window.clearInterval(timer);
  }, [order?.customerId, order?.createdAt, customer?.fraudCheckedAt, currentCustomerPhone, courierHistoryMutation.data, courierHistoryMutation.isPending, refetchCustomer]);

  // Auto-trigger partial delivery confirmation tab in the completion modal
  React.useEffect(() => {
    if ((order?.status === OrderStatus.PARTIALLY_DELIVERED || order?.status === OrderStatus.PENDING_PARTIAL) && order?.partialDeliveryActionRequired && !showCompletionModal) {
      setCompletionForm((current) => ({ ...current, outcome: 'Partially Delivered' }));
      setCompletionExpenseOnly(false);
      setShowCompletionModal(true);
    }
    if (order?.status === OrderStatus.PENDING_DELIVERED && order?.deliveryActionRequired && !showCompletionModal) {
      setCompletionForm((current) => ({ ...current, outcome: 'Delivered' }));
      setCompletionExpenseOnly(false);
      setShowCompletionModal(true);
    }
  }, [order?.status, order?.partialDeliveryActionRequired, order?.deliveryActionRequired]);

  const [isAssigningManualCourier, setIsAssigningManualCourier] = useState(false);
  type OrderStatusTransitionAction = 'confirm' | 'process' | 'cuttingAndSewing' | 'ready' | 'assignCourier' | 'pick' | 'complete' | 'exchangePick' | 'repair' | 'repairAssignCourier' | 'repairPick' | 'repairDeliver' | 'repairReturn' | 'repairCancel';
  type OrderStatusTransition = {
    action: OrderStatusTransitionAction;
    label: string;
    nextStatus: OrderStatus;
    historyKey?: keyof Order['history'];
    description: string;
    enabled: boolean;
  };
  type OrderTimelineLabel = 'Created' | 'Processing' | 'Cutting and Sewing' | 'Ready' | 'Courier assigned' | 'Picked up' | 'Delivered' | 'Delivery pending' | 'Partially Delivered' | 'Exchanged' | 'Exchange processing' | 'Exchange picked' | 'Exchange delivered' | 'Exchange returned' | 'Exchange cancelled' | 'Repair processing' | 'Repair Courier Assigned' | 'Repair picked' | 'Repair delivered' | 'Repair returned' | 'Repair canceled' | 'Returned' | 'Cancelled';
  type OrderTimelineItem = {
    label: OrderTimelineLabel;
    historyKey: keyof Order['history'];
    description: string;
  };
  type ActivityTimelineEntry = {
    key: string;
    label: string;
    icon: React.ReactNode;
    text: string;
    parsedAt: Date | null;
    fallbackOrder?: number;
    children?: ActivityTimelineEntry[];
  };
  const [pendingStatusTransition, setPendingStatusTransition] = useState<OrderStatusTransition | null>(null);
  const [paymentForm, setPaymentForm] = useState({
    date: getTodayDate(),
    time: getCurrentTime(),
    accountId: db.settings.defaults.defaultAccountId || '',
    amount: 0,
    paymentMethod: db.settings.defaults.defaultPaymentMethod || '',
  });
  const [refundForm, setRefundForm] = useState({
    date: getTodayDate(),
    time: getCurrentTime(),
    accountId: db.settings.defaults.defaultAccountId || '',
    amount: 0,
    paymentMethod: db.settings.defaults.defaultPaymentMethod || '',
  });
  const [expandedSection, setExpandedSection] = useState<Record<string, boolean>>({
    status: true,
    survey: true,
    activitySurvey: false,
    activity: false,
    tracking: false,
  });

  const hasExchangedItems = (o?: Order | null) =>
    Boolean(o?.items?.some((item) => (item.exchangedQty ?? 0) > 0));

  const canUseCourierAutomation = hasCapability('courier_automation') || isSofaCover;

  const showExchangeTimeline = canUseCourierAutomation && ([OrderStatus.EXCHANGE_PROCESSING, OrderStatus.EXCHANGE_PICKED, OrderStatus.EXCHANGE_DELIVERED, OrderStatus.EXCHANGE_RETURNED, OrderStatus.EXCHANGE_CANCELLED].includes(order?.status as OrderStatus) || hasExchangedItems(order));
  const showRepairTimeline = isSofaCover && ([OrderStatus.REPAIR_PROCESSING, OrderStatus.REPAIR_COURIER_ASSIGNED, OrderStatus.REPAIR_PICKED, OrderStatus.REPAIR_DELIVERED, OrderStatus.REPAIR_RETURNED, OrderStatus.REPAIR_CANCELLED].includes(order?.status as OrderStatus) || Boolean(order?.history?.repairProcessing));

  const timelineItems = React.useMemo<OrderTimelineItem[]>(
    () => {
      const items: OrderTimelineItem[] = [
        { label: 'Created', historyKey: 'created', description: 'Order created as a draft until processing begins.' },
        { label: 'Processing', historyKey: 'processing', description: isSofaCover ? 'The order has been printed.' : translateInventoryText('Items are being prepared and packed for shipping.') },
      ];

      if (isSofaCover) {
        items.push({ label: 'Cutting and Sewing', historyKey: 'cuttingAndSewing', description: 'The printed fabric is being cut and sewn.' });
        items.push({ label: 'Ready', historyKey: 'ready', description: 'The order is ready to be assigned to a courier.' });
      }

      if (!canUseCourierAutomation) {
        items.push(
          { label: 'Delivered', historyKey: 'completed', description: 'The order has been delivered to the customer.' },
          { label: 'Cancelled', historyKey: 'cancelled', description: 'The order has been cancelled and will not be fulfilled.' },
        );
        return items;
      }

      items.push(
        { label: 'Courier assigned', historyKey: 'courier', description: 'A courier has been assigned to this order.' },
        { label: 'Picked up', historyKey: 'picked', description: 'The courier has picked up the order.' },
        { label: 'Delivery pending', historyKey: 'pendingDelivered', description: 'The courier has reported delivery; confirmation is required.' },
        { label: 'Partially Delivered', historyKey: 'completed', description: translateInventoryText('Some items were delivered; the rest need follow-up.') },
        { label: 'Delivered', historyKey: 'completed', description: 'The order has been delivered to the customer.' },
      );
      if (showExchangeTimeline) {
        items.push(
          { label: 'Exchange processing', historyKey: 'exchangeProcessing', description: 'Exchange initiated and processing.' },
          { label: 'Exchange picked', historyKey: 'exchangePicked', description: translateInventoryText('Exchange items picked up by courier.') },
          { label: 'Exchange delivered', historyKey: 'exchangeDelivered', description: translateInventoryText('Exchange items delivered to the customer.') },
          { label: 'Exchange returned', historyKey: 'exchangeReturned', description: 'The exchange order has been returned.' },
          { label: 'Exchange cancelled', historyKey: 'exchangeCancelled', description: 'The exchange has been cancelled.' },
        );
      }
      if (showRepairTimeline) {
        items.push(
          { label: 'Repair processing', historyKey: 'repairProcessing', description: 'The order has entered the repair workflow.' },
          { label: 'Repair Courier Assigned', historyKey: 'repairCourier', description: translateInventoryText('A delivery person has been assigned to pick up the item for repair.') },
          { label: 'Repair picked', historyKey: 'repairPicked', description: translateInventoryText('The item has been picked up for repair.') },
          { label: 'Repair delivered', historyKey: 'repairDelivered', description: translateInventoryText('The repaired item has been delivered.') },
          { label: 'Repair returned', historyKey: 'repairReturned', description: 'The repair order has been returned.' },
          { label: 'Repair canceled', historyKey: 'repairCancelled', description: 'The repair workflow has been canceled.' },
        );
      }
      items.push(
        { label: 'Returned', historyKey: 'returned', description: 'The order has been returned.' },
        { label: 'Cancelled', historyKey: 'cancelled', description: 'The order has been cancelled and will not be fulfilled.' },
      );
      return items;
    },
    [canUseCourierAutomation, capabilitySettings?.businessMode, isSofaCover, showExchangeTimeline, showRepairTimeline]
  );

  const getTimelineIndex = (order?: Order) => {
    if (!order) return 0;
    if (!canUseCourierAutomation) {
      if (order.status === OrderStatus.CANCELLED) return timelineItems.length - 1;
      if ([OrderStatus.RETURNED, OrderStatus.PARTIALLY_DELIVERED, OrderStatus.PENDING_PARTIAL, OrderStatus.PENDING_DELIVERED, OrderStatus.COURIER_ASSIGNED, OrderStatus.PICKED, OrderStatus.COMPLETED].includes(order.status)) {
        return timelineItems.findIndex((item) => item.label === 'Delivered');
      }
      if (order.status === OrderStatus.PROCESSING) return timelineItems.findIndex((item) => item.label === 'Processing');
      return timelineItems.findIndex((item) => item.label === 'Created');
    }
    if (order.status === OrderStatus.CANCELLED) return timelineItems.length - 1;
    if (order.status === OrderStatus.RETURNED) return timelineItems.findIndex((item) => item.label === 'Returned');
    if (order.status === OrderStatus.EXCHANGE_CANCELLED) return timelineItems.findIndex((item) => item.label === 'Exchange cancelled');
    if (order.status === OrderStatus.EXCHANGE_PROCESSING) return timelineItems.findIndex((item) => item.label === 'Exchange processing');
    if (order.status === OrderStatus.EXCHANGE_PICKED) return timelineItems.findIndex((item) => item.label === 'Exchange picked');
    if (order.status === OrderStatus.EXCHANGE_DELIVERED) return timelineItems.findIndex((item) => item.label === 'Exchange delivered');
    if (order.status === OrderStatus.EXCHANGE_RETURNED) return timelineItems.findIndex((item) => item.label === 'Exchange returned');
    if (order.status === OrderStatus.REPAIR_PROCESSING) return timelineItems.findIndex((item) => item.label === (order.history?.repairCourier ? 'Repair Courier Assigned' : 'Repair processing'));
    if (order.status === OrderStatus.REPAIR_COURIER_ASSIGNED) return timelineItems.findIndex((item) => item.label === 'Repair Courier Assigned');
    if (order.status === OrderStatus.REPAIR_PICKED) return timelineItems.findIndex((item) => item.label === 'Repair picked');
    if (order.status === OrderStatus.REPAIR_DELIVERED) return timelineItems.findIndex((item) => item.label === 'Repair delivered');
    if (order.status === OrderStatus.REPAIR_RETURNED) return timelineItems.findIndex((item) => item.label === 'Repair returned');
    if (order.status === OrderStatus.REPAIR_CANCELLED) return timelineItems.findIndex((item) => item.label === 'Repair canceled');
    if (order.status === OrderStatus.COMPLETED) {
      return timelineItems.findIndex((item) => item.label === (hasExchangedItems(order) ? 'Exchange delivered' : 'Delivered'));
    }
    if (order.status === OrderStatus.PARTIALLY_DELIVERED || order.status === OrderStatus.PENDING_PARTIAL) return timelineItems.findIndex((item) => item.label === 'Partially Delivered');
    if (order.status === OrderStatus.PENDING_DELIVERED) return timelineItems.findIndex((item) => item.label === 'Delivery pending');
    if (order.status === OrderStatus.PICKED) return timelineItems.findIndex((item) => item.label === 'Picked up');
    if (order.status === OrderStatus.COURIER_ASSIGNED) return timelineItems.findIndex((item) => item.label === 'Courier assigned');
    if (order.status === OrderStatus.READY) return timelineItems.findIndex((item) => item.label === 'Ready');
    if (order.status === OrderStatus.CUTTING_AND_SEWING) return timelineItems.findIndex((item) => item.label === 'Cutting and Sewing');
    if (order.status === OrderStatus.PROCESSING) return timelineItems.findIndex((item) => item.label === 'Processing');
    return timelineItems.findIndex((item) => item.label === 'Created');
  };

  const getStatusDisplayName = (status: OrderStatus) => {
    if (status === OrderStatus.PROCESSING && isSofaCover) return 'Printed';
    if (status === OrderStatus.REPAIR_COURIER_ASSIGNED) return 'Repair Courier Assigned';
    if (status === OrderStatus.COMPLETED) return hasExchangedItems(order) ? 'Exchange Delivered' : 'Delivered';
    if (status === OrderStatus.EXCHANGE_DELIVERED) return 'Exchange Delivered';
    if (status === OrderStatus.PENDING_PARTIAL) return 'Pending Partial';
    if (status === OrderStatus.PENDING_DELIVERED) return 'Pending Delivered';
    return status;
  };

  const getFinalBranchStatus = (status: OrderStatus): OrderTimelineLabel | null => {
    if (status === OrderStatus.COMPLETED) return hasExchangedItems(order) ? 'Exchange delivered' : 'Delivered';
    if (status === OrderStatus.PARTIALLY_DELIVERED || status === OrderStatus.PENDING_PARTIAL) return 'Partially Delivered';
    if (status === OrderStatus.EXCHANGE_PROCESSING) return 'Exchange processing';
    if (status === OrderStatus.EXCHANGE_PICKED) return 'Exchange picked';
    if (status === OrderStatus.EXCHANGE_DELIVERED) return 'Exchange delivered';
    if (status === OrderStatus.EXCHANGE_RETURNED) return 'Exchange returned';
    if (status === OrderStatus.EXCHANGE_CANCELLED) return 'Exchange cancelled';
    if (status === OrderStatus.REPAIR_PROCESSING) return 'Repair processing';
    if (status === OrderStatus.REPAIR_COURIER_ASSIGNED) return 'Repair Courier Assigned';
    if (status === OrderStatus.REPAIR_PICKED) return 'Repair picked';
    if (status === OrderStatus.REPAIR_DELIVERED) return 'Repair delivered';
    if (status === OrderStatus.REPAIR_RETURNED) return 'Repair returned';
    if (status === OrderStatus.REPAIR_CANCELLED) return 'Repair canceled';
    if (status === OrderStatus.RETURNED) return 'Returned';
    if (status === OrderStatus.CANCELLED) return 'Cancelled';
    return null;
  };

  const getTimelineLabel = (item: OrderTimelineItem, index: number) => {
    if (index === timelineIndex) {
      switch (item.label) {
        case 'Created':
          return 'Created';
        case 'Processing':
          return isSofaCover ? 'Printed' : 'Processing';
        case 'Courier assigned':
          return item.label;
        case 'Picked up':
          return order?.history?.pathaoStatus ? 'Picked' : item.label;
        case 'Delivered':
          return order?.status === OrderStatus.COMPLETED ? 'Delivered' : 'Delivering';
        case 'Partially Delivered':
          return 'Partially Delivered';
        case 'Exchanged':
          return 'Delivered, Exchanged';
        case 'Exchange processing':
          return 'Exchange processing';
        case 'Exchange picked':
          return 'Exchange picked';
        case 'Exchange delivered':
          return 'Exchange delivered';
        case 'Exchange returned':
          return order?.status === OrderStatus.EXCHANGE_RETURNED ? 'Exchange returned' : 'Returning exchange';
        case 'Exchange cancelled':
          return order?.status === OrderStatus.EXCHANGE_CANCELLED ? 'Exchange cancelled' : 'Cancelling exchange';
        case 'Repair processing':
          return 'Repair processing';
        case 'Repair picked':
          return 'Repair picked';
        case 'Repair delivered':
          return 'Repair delivered';
        case 'Repair returned':
          return order?.status === OrderStatus.REPAIR_RETURNED ? 'Repair returned' : 'Returning repair';
        case 'Repair canceled':
          return order?.status === OrderStatus.REPAIR_CANCELLED ? 'Repair canceled' : 'Canceling repair';
        case 'Returned':
          return order?.status === OrderStatus.RETURNED ? 'Returned' : 'Returning';
        case 'Cancelled':
          return order?.status === OrderStatus.CANCELLED ? 'Cancelled' : 'Cancelling';
        default:
          return item.label;
      }
    }

    if (index < timelineIndex) {
      switch (item.label) {
        case 'Processing':
          return isSofaCover ? 'Printed' : 'Processed';
        default:
          return item.label;
      }
    }

    if (index > timelineIndex) {
      switch (item.label) {
        case 'Processing':
          return isSofaCover ? 'Mark as Printed' : 'Process';
        case 'Cutting and Sewing':
          return 'Cutting and Sewing';
        case 'Ready':
          return 'Mark as Ready';
        case 'Courier assigned':
          return 'Assign courier';
        case 'Picked up':
          return 'Pick up';
        case 'Delivered':
          return 'Deliver';
        case 'Exchanged':
          return 'Deliver, Exchange';
        case 'Exchange processing':
          return 'Assign courier for exchange';
        case 'Exchange picked':
          return 'Pick exchange';
        case 'Exchange delivered':
          return 'Deliver exchange';
        case 'Exchange returned':
          return 'Return exchange';
        case 'Repair processing':
          return 'Start repair';
        case 'Repair picked':
          return 'Mark repair picked';
        case 'Repair delivered':
          return 'Mark repair delivered';
        case 'Repair returned':
          return 'Return repair';
        case 'Repair canceled':
          return 'Cancel repair';
        case 'Returned':
          return 'Return';
        case 'Cancelled':
          return 'Cancel';
        default:
          return item.label;
      }
    }

    return item.label;
  };

  const getStatusSuffix = (item: OrderTimelineItem, index: number) => {
    if (index > timelineIndex) {
      return '';
    }

    if (!order) return '';

    const isActiveBranchItem = index === timelineIndex && ['Delivered', 'Exchanged', 'Partially Delivered', 'Exchange processing', 'Exchange picked', 'Exchange delivered', 'Exchange returned', 'Exchange cancelled', 'Returned', 'Cancelled'].includes(item.label);
    if (index === timelineIndex && !isActiveBranchItem) {
      return '';
    }

    const rawValue = (() => {
      switch (item.label) {
        case 'Created':
          return order.createdAt || order.history?.created;
        case 'Processing':
          return order.statusTimestamps?.processing || order.history?.processing;
        case 'Courier assigned':
          return order.statusTimestamps?.courier || order.history?.courier;
        case 'Picked up':
          return order.statusTimestamps?.picked || order.history?.picked;
        case 'Partially Delivered':
          return order.partialDeliveredAt || '';
        case 'Delivered':
          return order.statusTimestamps?.completed || order.history?.completed;
        case 'Exchanged':
          return order.statusTimestamps?.completed || order.history?.completed;
        case 'Exchange processing':
          return order.statusTimestamps?.exchangeProcessing || order.history?.exchangeProcessing || order.history?.exchangeCourier || '';
        case 'Exchange picked':
          return order.statusTimestamps?.exchangePicked || order.history?.exchangePicked || '';
        case 'Exchange delivered':
          return order.statusTimestamps?.exchangeDelivered || order.history?.exchangeDelivered || order.history?.completed || '';
        case 'Exchange returned':
          return order.statusTimestamps?.exchangeReturned || order.history?.exchangeReturned || '';
        case 'Exchange cancelled':
          return order.statusTimestamps?.exchangeCancelled || order.history?.exchangeCancelled || '';
        case 'Returned':
          return order.statusTimestamps?.returned || order.history?.returned;
        case 'Cancelled':
          return order.statusTimestamps?.cancelled || order.history?.cancelled;
        default:
          return item.historyKey ? order.history?.[item.historyKey] : '';
      }
    })();

    const parsed = parseHistoryTimestamp(rawValue);
    if (parsed) {
      return ` (${formatActivityStatusTimestamp(parsed)})`;
    }

    return '';
  };

  const timelineIndex = React.useMemo(
    () => getTimelineIndex(order ?? undefined),
    [order]
  );

  const getOrderProgressPercent = (activeOrder?: Order | null) => {
    if (!activeOrder) return 0;
    if ([OrderStatus.COMPLETED, OrderStatus.RETURNED, OrderStatus.CANCELLED, OrderStatus.EXCHANGE_RETURNED, OrderStatus.PARTIALLY_DELIVERED, OrderStatus.PENDING_PARTIAL, OrderStatus.PENDING_DELIVERED].includes(activeOrder.status)) {
      return 100;
    }
    const finalStepLabel = showExchangeTimeline ? 'Exchange delivered' : 'Delivered';
    const finalStepIndex = timelineItems.findIndex((item) => item.label === finalStepLabel);
    const stepIndex = getTimelineIndex(activeOrder);
    return Math.min(100, Math.round((stepIndex / Math.max(1, finalStepIndex)) * 100));
  };

  const orderProgressPercent = getOrderProgressPercent(order);

  const toggleSection = (section: string) => {
    setExpandedSection((current) => ({
      ...current,
      [section]: !current[section],
    }));
  };
  
  const isSectionExpanded = (section: string) => !!expandedSection[section];

  /**
   * Courier webhook payloads carry Bangladesh wall-clock timestamps with no
   * offset (e.g. `2026-08-03 14:30:00` is already UTC+6). Render them as-is
   * instead of letting formatDateTime shift them another +06:00.
   */
  const formatCourierWebhookTime = (value?: string | null): string => {
    const raw = String(value || '').trim();
    if (!raw) return '';
    const naive = raw.match(/^(\d{4})-(\d{2})-(\d{2})[T ](\d{2}):(\d{2})(?::(\d{2}))?$/);
    if (!naive) return formatDateTime(raw);
    const wallClockAsUtc = new Date(Date.UTC(
      Number(naive[1]),
      Number(naive[2]) - 1,
      Number(naive[3]),
      Number(naive[4]),
      Number(naive[5]),
      Number(naive[6] || 0),
    ));
    if (!Number.isFinite(wallClockAsUtc.getTime())) return formatDateTime(raw);
    return formatDateTime(new Date(wallClockAsUtc.getTime() - 6 * 60 * 60 * 1000));
  };
  
  // Get customer and created by user from query results
  // `customer` is obtained via `useCustomer` above
  const activityTimelineEntries = React.useMemo<ActivityTimelineEntry[]>(() => {
    if (!order) return [];

    const history: Partial<Order['history']> = order.history || {};
    const defaultCreated = order.createdAt
      ? `Created by ${createdByUser?.name || order.createdBy} on ${formatHistoryMoment(order.createdAt)}`
      : '';

    // Build timeline entries, expanding multi-line payment history into separate events
    const baseEntries = [
      { key: 'created', label: 'Created', icon: ICONS.Plus, text: history.created || defaultCreated, timestamp: order.createdAt },
      { key: 'onHold', label: 'On Hold', icon: ICONS.Clock, text: history.onHold },
      { key: 'processing', label: isSofaCover ? 'Printed' : 'Processing', icon: ICONS.ChevronRight, text: history.processing, timestamp: order.statusTimestamps?.processing },
      { key: 'cuttingAndSewing', label: 'Cutting and Sewing', icon: ICONS.ChevronRight, text: history.cuttingAndSewing, timestamp: order.statusTimestamps?.cuttingAndSewing },
      { key: 'ready', label: 'Ready', icon: ICONS.ChevronRight, text: history.ready, timestamp: order.statusTimestamps?.ready },
      { key: 'packed', label: 'Packed', icon: ICONS.ChevronRight, text: history.packed },
      { key: 'courier', label: 'Courier assigned', icon: ICONS.Courier, text: history.courier, timestamp: order.statusTimestamps?.courier },
      { key: 'picked', label: 'Picked up', icon: ICONS.Check, text: history.picked, timestamp: order.statusTimestamps?.picked },
      { key: 'pendingDelivered', label: 'Delivery pending', icon: ICONS.ChevronRight, text: history.pendingDelivered },
      { key: 'partiallyDelivered', label: 'Partially delivered', icon: ICONS.Check, text: history.partiallyDelivered },
      { key: 'partialDeliveryConfirmed', label: 'Partial delivery confirmed', icon: ICONS.Check, text: history.partialDeliveryConfirmed },
      { key: 'completed', label: 'Delivered', icon: ICONS.Check, text: history.completed, timestamp: order.statusTimestamps?.completed },
      { key: 'returned', label: 'Returned', icon: ICONS.Close, text: history.returned, timestamp: order.statusTimestamps?.returned },
      { key: 'returnExchange', label: 'Return/Exchange', icon: ICONS.Return, text: history.returnExchange },
      { key: 'exchangeProcessing', label: 'Exchange processing', icon: ICONS.ChevronRight, text: history.exchangeProcessing, timestamp: order.statusTimestamps?.exchangeProcessing },
      { key: 'exchangePicked', label: 'Exchange picked', icon: ICONS.Check, text: history.exchangePicked, timestamp: order.statusTimestamps?.exchangePicked },
      { key: 'exchangeDelivered', label: 'Exchange delivered', icon: ICONS.Check, text: history.exchangeDelivered, timestamp: order.statusTimestamps?.exchangeDelivered },
      { key: 'exchangeReturned', label: 'Exchange returned', icon: ICONS.Close, text: history.exchangeReturned, timestamp: order.statusTimestamps?.exchangeReturned },
      { key: 'exchangeCourier', label: 'Exchange courier', icon: ICONS.Courier, text: history.exchangeCourier },
      { key: 'repairCourier', label: 'Repair Courier Assigned', icon: ICONS.Courier, text: history.repairCourier },
      { key: 'courierReturn', label: 'Courier return notice', icon: ICONS.Courier, text: history.courierReturn },
      { key: 'cancelled', label: 'Cancelled', icon: ICONS.Close, text: history.cancelled, timestamp: order.statusTimestamps?.cancelled },
      { key: 'expense', label: 'Expense', icon: ICONS.Banking, text: history.expense },
    ].filter((entry) => entry.text);

    const paymentLines = String(history.payment || '').split(/\r?\n/).map(l => l.trim()).filter(Boolean);
    const paymentEntries = paymentLines.map((line, idx) => ({
      key: `payment-${idx}`,
      label: /refund/i.test(line) ? 'Refund' : 'Payment',
      icon: ICONS.Banking,
      text: line,
    }));

    const surveyEvents = order.surveyEvents || [];
    const firstQueuedIndex = surveyEvents.findIndex((event) => event.eventType === 'queued');
    const queuedEvent = firstQueuedIndex >= 0 ? surveyEvents[firstQueuedIndex] : null;
    const parentTimestamp = queuedEvent?.createdAt || order.surveyTriggeredAt || surveyEvents[0]?.createdAt;
    const parentEventDate = parentTimestamp ? new Date(parentTimestamp) : null;
    const parentParsedAt = parentEventDate && !Number.isNaN(parentEventDate.getTime())
      ? parentEventDate
      : null;

    const surveyChildren = surveyEvents
      .filter((_, index) => firstQueuedIndex < 0 || index !== firstQueuedIndex)
      .map<ActivityTimelineEntry>((event) => {
        const eventDate = event.createdAt ? new Date(event.createdAt) : null;
        const parsedAt = eventDate && !Number.isNaN(eventDate.getTime()) ? eventDate : null;
        const eventTimestamp = parsedAt ? formatDateTime(parsedAt) : '';
        const labels: Record<string, string> = {
          queued: 'Survey queued again',
          initiated: 'Call started',
          result_received: 'Customer response',
          retry_scheduled: 'Retry scheduled',
          retry_initiated: 'Retry started',
          failed: 'Call could not be completed',
          cancelled: 'Survey cancelled',
        };

        let message = 'Automatic survey updated.';
        if (event.eventType === 'queued') {
          message = 'A new automatic survey attempt was queued.';
        } else if (event.eventType === 'initiated') {
          message = 'The automatic survey call started.';
        } else if (event.eventType === 'result_received') {
          if (event.callStatus === 'not_answered') {
            message = 'The customer did not answer.';
          } else if (event.response === '1') {
            message = 'The customer confirmed the order.';
          } else if (event.response === '2') {
            message = 'The customer cancelled the order.';
          } else if (event.response) {
            message = 'The customer requested a follow-up.';
          } else {
            message = 'The call result was received.';
          }
        } else if (event.eventType === 'retry_scheduled') {
          const scheduledMatch = String(event.details || '').match(/Retry scheduled for\s+(.+?)\.?$/i);
          const scheduledAt = scheduledMatch?.[1] ? new Date(scheduledMatch[1]) : null;
          message = scheduledAt && !Number.isNaN(scheduledAt.getTime())
            ? `Next attempt: ${formatDateTime(scheduledAt)}`
            : 'Another attempt was scheduled.';
        } else if (event.eventType === 'retry_initiated') {
          message = 'Another automatic survey call started.';
        } else if (event.eventType === 'failed') {
          message = 'The automatic survey could not be completed.';
        } else if (event.eventType === 'cancelled') {
          message = 'The automatic survey was cancelled.';
        }

        return {
          key: `survey-${event.id}`,
          label: labels[event.eventType] || 'Survey update',
          icon: event.eventType === 'failed' || event.eventType === 'cancelled' ? ICONS.Close : ICONS.Bell,
          text: event.eventType === 'retry_scheduled' || !eventTimestamp
            ? message
            : `${message} · ${eventTimestamp}`,
          parsedAt,
        };
      });

    const surveyGroup: ActivityTimelineEntry | null = surveyEvents.length > 0 || order.surveyTriggeredAt
      ? {
          key: 'automatic-survey',
          label: 'Automatic survey queued',
          icon: ICONS.Bell,
          text: parentParsedAt && !Number.isNaN(parentParsedAt.getTime())
            ? `Queued ${formatDateTime(parentParsedAt)}`
            : 'The automatic survey was queued.',
          parsedAt: parentParsedAt && !Number.isNaN(parentParsedAt.getTime()) ? parentParsedAt : null,
          children: surveyChildren,
        }
      : null;

    const lifecycleOrder: Record<string, number> = {
      created: 0,
      onHold: 0.5,
      processing: 1,
      packed: 2,
      courier: 3,
      picked: 4,
      pendingDelivered: 4.5,
      partiallyDelivered: 5,
      partialDeliveryConfirmed: 5.5,
      completed: 6,
      returnExchange: 7,
      exchangeProcessing: 8,
      exchangeCourier: 9,
      exchangePicked: 10,
      exchangeDelivered: 11,
      exchangeReturned: 12,
      returned: 13,
      courierReturn: 14,
      cancelled: 15,
      expense: 16,
    };

    const entries: ActivityTimelineEntry[] = [...baseEntries, ...paymentEntries]
      .map((entry, index) => {
        const timestamp = 'timestamp' in entry ? entry.timestamp : undefined;
        return {
          ...entry,
          text: formatHistoryTextForTimeline(String(entry.text || ''), timestamp),
          parsedAt: parseHistoryTimestamp(timestamp || String(entry.text || '')),
          fallbackOrder: lifecycleOrder[entry.key] ?? (100 + index),
        };
      });

    if (surveyGroup) entries.push({ ...surveyGroup, fallbackOrder: 50 });
    (order.smsHistory || []).forEach((sms, index) => {
      const parsedAt = sms.createdAt ? new Date(sms.createdAt) : null;
      const validDate = parsedAt && !Number.isNaN(parsedAt.getTime()) ? parsedAt : null;
      const isSuccess = ['success', 'completed', 'sent'].includes(String(sms.status).toLowerCase());
      const responseMessage = typeof sms.response?.msg === 'string' ? sms.response.msg : '';
      const failureReason = responseMessage || 'The SMS provider did not return a reason.';
      entries.push({
        key: `sms-${sms.id || index}`,
        label: isSuccess ? 'SMS sent' : 'SMS failed',
        icon: isSuccess ? ICONS.Check : ICONS.Close,
        text: isSuccess
          ? `SMS sent successfully to ${sms.recipients || 'the customer'}${validDate ? ` · ${formatDateTime(validDate)}` : ''}`
          : `SMS failed: ${failureReason}${validDate ? ` · ${formatDateTime(validDate)}` : ''}`,
        parsedAt: validDate,
        fallbackOrder: 51 + index,
      });
    });
    entries.sort((a, b) => {
      if (a.parsedAt && b.parsedAt) return a.parsedAt.getTime() - b.parsedAt.getTime();
      if (a.parsedAt) return -1;
      if (b.parsedAt) return 1;
      return (a.fallbackOrder ?? 999) - (b.fallbackOrder ?? 999);
    });

    return entries;
  }, [order, createdByUser]);

  const orderBranding = React.useMemo(
    () => getOrderCompanyPage(order ?? undefined, companySettings || db.settings.company),
    [companySettings, order],
  );
  const vaccineDoseSchedule = useMemo(() => {
    if (capabilitySettings?.businessMode !== 'vaccine_center' || customer?.age === null || customer?.age === undefined || !order?.orderDate) {
      return [];
    }

    const startDate = new Date(`${order.orderDate}T00:00:00`);
    if (Number.isNaN(startDate.getTime())) return [];
    const patientAge = customer.age;

    const doses = (order.items || []).flatMap((item) => {
      const product = orderProducts.find((candidate) => candidate.id === item.productId);
      const dosageSequence = product?.recommendedDoseSequence;
      if (!dosageSequence) return [];

      try {
        const saved = JSON.parse(dosageSequence) as {
          dosageRules?: VaccineDosageRule[];
          scheduleRules?: VaccineScheduleRule[];
        };
        if (!Array.isArray(saved.dosageRules) || !Array.isArray(saved.scheduleRules)) return [];
        const dosageRule = getMatchingDosageRule(saved.dosageRules, patientAge);
        if (!dosageRule) return [];
        const schedule = saved.scheduleRules.find((entry) => entry.dosageRuleId === dosageRule.id);
        if (!schedule) return [];

        const generated = schedule.intervals.slice(0, dosageRule.dosageCount).map((interval, index) => {
          const dateValue = addMonths(startDate, Number(interval) || 0);
          return {
            productName: item.productName,
            doseLabel: `Dose ${index + 1}`,
            date: formatDoseDate(dateValue),
            dateValue,
          };
        });

        if (dosageRule.hasBoosterDose && schedule.boosterInterval !== undefined && schedule.boosterInterval !== '') {
          const boosterDateValue = addMonths(startDate, Number(schedule.boosterInterval) || 0);
          generated.push({
            productName: item.productName,
            doseLabel: 'Booster dose',
            date: formatDoseDate(boosterDateValue),
            dateValue: boosterDateValue,
          });
        }

        return generated;
      } catch {
        return [];
      }
    });

    return doses.sort((a, b) => a.dateValue.getTime() - b.dateValue.getTime());
  }, [capabilitySettings?.businessMode, customer?.age, order, orderProducts]);
  const orderPhone = React.useMemo(
    () => String(customer?.phone || order?.customerPhone || '').trim(),
    [customer?.phone, order?.customerPhone],
  );
  const normalizedOrderPhone = normalizePhoneSearchValue(orderPhone);
  
  const courierHistoryLower = String(order?.history?.courier || '').toLowerCase();
  const sentToSteadfast = courierHistoryLower.includes('steadfast') || !!order?.steadfastConsignmentId;
  const sentToCarryBee = courierHistoryLower.includes('carrybee') || !!order?.carrybeeConsignmentId;
  const sentToPaperfly = courierHistoryLower.includes('paperfly') || !!order?.paperflyTrackingNumber;
  const sentToPathao = courierHistoryLower.includes('pathao') || !!order?.pathaoConsignmentId;
  const sentToAnyCourier = sentToSteadfast || sentToCarryBee || sentToPaperfly || sentToPathao;

  // Exchange consignment tracking
  const sentToExchangeCourier = Boolean(
    order?.exchangeSteadfastConsignmentId ||
    order?.exchangeCarrybeeConsignmentId ||
    order?.exchangePaperflyTrackingNumber ||
    order?.exchangePathaoConsignmentId ||
    order?.exchangeCourierHistory ||
    order?.history?.exchangeCourier
  );

  const preferredCourier = getPreferredCourierFromHistory(order?.history?.courier);
  const courierDisplayName = preferredCourier === 'paperfly'
    ? 'Paperfly'
    : preferredCourier === 'carrybee'
      ? 'CarryBee'
      : preferredCourier === 'pathao'
        ? 'Pathao'
        : preferredCourier === 'steadfast'
          ? 'Steadfast'
          : '';
  
  const isCourierConfigured = (courier: 'steadfast' | 'carrybee' | 'paperfly' | 'pathao') => {
    if (!courierSettings) return false;
    if (courier === 'steadfast') {
      return !!(courierSettings.steadfast?.apiKey && courierSettings.steadfast?.secretKey);
    }
    if (courier === 'carrybee') {
      return !!(courierSettings.carryBee?.clientId && courierSettings.carryBee?.clientSecret);
    }
    if (courier === 'paperfly') {
      return !!(courierSettings.paperfly?.username && courierSettings.paperfly?.password);
    }
    if (courier === 'pathao') {
      return !!(courierSettings.pathao?.baseUrl && courierSettings.pathao?.clientId && courierSettings.pathao?.storeId);
    }
    return false;
  };
  
  const canUseFraudChecker = can('fraudChecker.check') && hasCapability('fraud_checker');
  const isFraudCheckerConfigured = Boolean(
    (courierSettings?.fraudChecker?.provider === 'fraudspy'
      ? (courierSettings?.fraudChecker?.fraudspyApiKey || courierSettings?.fraudChecker?.apiKey)
      : courierSettings?.fraudChecker?.apiKey)?.trim()
  );
  const canUseSteadfast = hasSubCapability('steadfast_courier');
  const canUseCarryBee = hasSubCapability('carrybee_courier');
  const canUsePaperfly = hasSubCapability('paperfly_courier');
  const canUsePathao = hasSubCapability('pathao_courier');
  const isValidFraudPhone = /^0\d{10}$/.test(normalizedOrderPhone);
  const canRunFraudChecker = canUseFraudChecker && isFraudCheckerConfigured && isValidFraudPhone;
  const orderCreatedAt = order?.createdAt ? new Date(order.createdAt).getTime() : 0;
  const fraudCheckedAt = customer?.fraudCheckedAt ? new Date(customer.fraudCheckedAt).getTime() : 0;
  const isAutomaticFraudCheckPending = Boolean(
    systemDefaults?.automaticFraudCheckOnOrderCreation
    &&
    canUseFraudChecker
    && isFraudCheckerConfigured
    && isValidFraudPhone
    && orderCreatedAt > 0
    && fraudCheckedAt < orderCreatedAt
  );
  const canMoveCurrentOrderToProcessing = order ? canAccessRecord(
    order.createdBy,
    'orders.moveOnHoldToProcessingOwn',
    'orders.moveOnHoldToProcessingAny',
  ) : false;
  const canMoveCurrentOrderToPrinted = order ? canAccessRecord(
    order.createdBy,
    'orders.moveToPrintedOwn',
    'orders.moveToPrintedAny',
  ) : false;
  const canMoveCurrentOrderToCuttingAndSewing = order ? canAccessRecord(
    order.createdBy,
    'orders.moveToCuttingAndSewingOwn',
    'orders.moveToCuttingAndSewingAny',
  ) : false;
  const canMoveCurrentOrderToReady = order ? canAccessRecord(
    order.createdBy,
    'orders.moveToReadyOwn',
    'orders.moveToReadyAny',
  ) : false;
  const canSendCurrentOrderToCourierPermission = order ? canAccessRecord(
    order.createdBy,
    'orders.sendToCourierOwn',
    'orders.sendToCourierAny',
  ) : false;
  const canMoveCurrentOrderToPickedPermission = order ? canAccessRecord(
    order.createdBy,
    'orders.moveToPickedOwn',
    'orders.moveToPickedAny',
  ) : false;
  const canMarkCurrentOrderCompleted = order ? canAccessRecord(
    order.createdBy,
    'orders.markCompletedOwn',
    'orders.markCompletedAny',
  ) : false;
  const canMarkCurrentOrderReturned = order ? canAccessRecord(
    order.createdBy,
    'orders.markReturnedOwn',
    'orders.markReturnedAny',
  ) : false;
  const canRecordCurrentOrderPayment = order ? canAccessRecord(
    order.createdBy,
    'orders.recordPaymentOwn',
    'orders.recordPaymentAny',
  ) : false;
  const canRecordCurrentOrderRefund = order ? canAccessRecord(
    order.createdBy,
    'orders.recordRefundOwn',
    'orders.recordRefundAny',
  ) : false;
  const canFinalizeOrders = canMarkCurrentOrderCompleted || canMarkCurrentOrderReturned;
  const courierCompletionExpenseOutcome = order
    ? order.status === OrderStatus.COMPLETED
      ? 'Delivered'
      : order.status === OrderStatus.RETURNED
        ? 'Returned'
        : order.status === OrderStatus.CANCELLED
          ? 'Delivered'
          : order.status === OrderStatus.EXCHANGE_DELIVERED
            ? 'Delivered'
            : order.status === OrderStatus.EXCHANGE_RETURNED
              ? 'Returned'
              : order.status === OrderStatus.EXCHANGE_CANCELLED
                ? 'Delivered'
                : null
    : null;
  const canAddCourierCompletionExpense = order
    ? order.status === OrderStatus.COMPLETED
      ? canMarkCurrentOrderCompleted
      : order.status === OrderStatus.RETURNED
        ? canMarkCurrentOrderReturned
        : order.status === OrderStatus.CANCELLED
          ? canMarkCurrentOrderCompleted
          : order.status === OrderStatus.EXCHANGE_DELIVERED
            ? canMarkCurrentOrderCompleted
            : order.status === OrderStatus.EXCHANGE_RETURNED
              ? canMarkCurrentOrderReturned
              : order.status === OrderStatus.EXCHANGE_CANCELLED
                ? canMarkCurrentOrderCompleted
                : false
    : false;
  const canCancelCurrentOrder = order ? canAccessRecord(order.createdBy, 'orders.cancelOwn', 'orders.cancelAny') : false;
  const canDeleteCurrentOrder = order ? canAccessRecord(order.createdBy, 'orders.deleteOwn', 'orders.deleteAny') : false;
  const canProcessReturnExchange = order ? canAccessRecord(order.createdBy, 'orders.processReturnExchangeOwn', 'orders.processReturnExchangeAny') : false;
  const canSendCurrentOrderToCourier =
    canSendCurrentOrderToCourierPermission
    && canUseCourierAutomation
    && order?.status !== OrderStatus.PICKED
    && order?.status !== OrderStatus.COMPLETED
    && order?.status !== OrderStatus.EXCHANGE_PROCESSING
    && order?.status !== OrderStatus.EXCHANGE_PICKED
    && order?.status !== OrderStatus.EXCHANGE_DELIVERED
    && order?.status !== OrderStatus.EXCHANGE_RETURNED
    && order?.status !== OrderStatus.EXCHANGE_CANCELLED
    && order?.status !== OrderStatus.RETURNED
    && order?.status !== OrderStatus.CANCELLED
    && order?.status !== OrderStatus.DRAFT
    && order?.status !== OrderStatus.ON_HOLD
    && !sentToAnyCourier;

  const canAssignExchangeCourier =
    canProcessReturnExchange
    && canUseCourierAutomation
    && order?.status === OrderStatus.EXCHANGE_PROCESSING
    && !sentToExchangeCourier;

  const statusTransition = useMemo<OrderStatusTransition | null>(() => {
    if (!order) return null;
    if (order.status === OrderStatus.CANCELLED || order.status === OrderStatus.RETURNED || order.status === OrderStatus.COMPLETED || order.status === OrderStatus.EXCHANGE_DELIVERED || order.status === OrderStatus.EXCHANGE_RETURNED || order.status === OrderStatus.EXCHANGE_CANCELLED || order.status === OrderStatus.REPAIR_DELIVERED || order.status === OrderStatus.REPAIR_RETURNED || order.status === OrderStatus.REPAIR_CANCELLED) {
      return null;
    }

    if (order.status === OrderStatus.REPAIR_PROCESSING && !order.history?.repairCourier) {
      return {
        action: 'repairAssignCourier' as const,
        label: 'Assign courier for repair',
        nextStatus: OrderStatus.REPAIR_COURIER_ASSIGNED,
        historyKey: 'repairCourier',
        description: 'Choose a delivery person and shipping cost before pickup for repair.',
        enabled: canFinalizeOrders,
      };
    }
    if (order.status === OrderStatus.REPAIR_COURIER_ASSIGNED || (order.status === OrderStatus.REPAIR_PROCESSING && order.history?.repairCourier)) {
      return {
        action: 'repairPick' as const,
        label: 'Mark repair picked',
        nextStatus: OrderStatus.REPAIR_PICKED,
        historyKey: 'repairPicked',
        description: translateInventoryText('Mark that the item has been picked up for repair.'),
        enabled: canFinalizeOrders,
      };
    }
    if (order.status === OrderStatus.REPAIR_PICKED) {
      return {
        action: 'repairDeliver' as const,
        label: 'Mark repair delivered',
        nextStatus: OrderStatus.REPAIR_DELIVERED,
        historyKey: 'repairDelivered',
        description: translateInventoryText('Mark that the repaired item has been delivered.'),
        enabled: canFinalizeOrders,
      };
    }
    if (order.status === OrderStatus.EXCHANGE_PROCESSING) {
      if (sentToExchangeCourier) {
        return {
          action: 'exchangePick' as const,
          label: 'Mark exchange picked',
          nextStatus: OrderStatus.EXCHANGE_PICKED,
          historyKey: 'exchangePicked',
          description: translateInventoryText('Mark that the exchange items have been picked up by the courier.'),
          enabled: canFinalizeOrders,
        };
      }
      return {
        action: 'assignCourier' as const,
        label: 'Assign courier for exchange',
        nextStatus: order.status,
        historyKey: 'exchangeCourier',
        description: translateInventoryText('Assign a courier to ship the replacement items to the customer.'),
        enabled: canAssignExchangeCourier,
      };
    }

    if ((order.status === OrderStatus.PARTIALLY_DELIVERED || order.status === OrderStatus.PENDING_PARTIAL) && order.partialDeliveryActionRequired) {
      return {
        action: 'complete' as const,
        label: 'Complete order',
        nextStatus: OrderStatus.COMPLETED,
        description: translateInventoryText('Confirm which items were delivered and finalize the order.'),
        enabled: canFinalizeOrders,
      };
    }

    if (order.status === OrderStatus.EXCHANGE_PICKED) {
      return {
        action: 'complete' as const,
        label: 'Complete order',
        nextStatus: OrderStatus.EXCHANGE_DELIVERED,
        description: 'Complete the order by marking the exchange as delivered.',
        enabled: canFinalizeOrders,
      };
    }

    const hasConfirmed = Boolean(order.paidAt || order.history?.payment);
    const hasProcessing = order.status === OrderStatus.PROCESSING || order.status === OrderStatus.CUTTING_AND_SEWING || order.status === OrderStatus.READY || order.status === OrderStatus.COURIER_ASSIGNED || Boolean(order.history?.processing);

    // Prefer 'Start processing' for newly created or on-hold orders so the CTA reads
    // as expected in the UI (Created -> Start processing). This allows
    // users to move orders into processing even when there's no explicit
    // payment history recorded yet.
    const isEffectivelyCreated = order.status === OrderStatus.CREATED || order.status === OrderStatus.DRAFT || order.status === OrderStatus.ON_HOLD;
    if (isEffectivelyCreated && !hasProcessing) {
      return {
        action: 'process' as const,
        label: isSofaCover ? 'Mark as Printed' : 'Start processing',
        nextStatus: OrderStatus.PROCESSING,
        historyKey: 'processing',
        description: isSofaCover ? 'Confirm that the order has been printed.' : 'Move the order into processing and begin fulfillment.',
        enabled: isSofaCover ? canMoveCurrentOrderToPrinted : canMoveCurrentOrderToProcessing,
      };
    }
    const hasPacked = Boolean(order.history?.packed);
    const hasCourierAssigned = order.status === OrderStatus.COURIER_ASSIGNED || Boolean(order.history?.courier);
    const hasPicked = Boolean(order.history?.picked) || order.status === OrderStatus.PICKED;

    if (!hasConfirmed && (order.status === OrderStatus.CREATED || order.status === OrderStatus.DRAFT || order.status === OrderStatus.ON_HOLD)) {
      return {
        action: 'confirm' as const,
        label: 'Confirm',
        nextStatus: order.status,
        historyKey: 'payment',
        description: 'Confirm the order and mark payment as verified.',
        enabled: canMoveCurrentOrderToProcessing,
      };
    }

    if (!hasProcessing) {
      return {
        action: 'process' as const,
        label: isSofaCover ? 'Mark as Printed' : 'Start processing',
        nextStatus: OrderStatus.PROCESSING,
        historyKey: 'processing',
        description: isSofaCover ? 'Confirm that the order has been printed.' : 'Move the order into processing and begin fulfillment.',
        enabled: canMoveCurrentOrderToProcessing,
      };
    }

    if (isSofaCover && order.status === OrderStatus.PROCESSING) {
      return {
        action: 'cuttingAndSewing' as const,
        label: 'Move to Cutting and Sewing',
        nextStatus: OrderStatus.CUTTING_AND_SEWING,
        historyKey: 'cuttingAndSewing',
        description: 'Confirm that the printed fabric is moving to cutting and sewing.',
        enabled: canMoveCurrentOrderToCuttingAndSewing,
      };
    }

    if (isSofaCover && order.status === OrderStatus.CUTTING_AND_SEWING) {
      return {
        action: 'ready' as const,
        label: 'Mark as Ready',
        nextStatus: OrderStatus.READY,
        historyKey: 'ready',
        description: 'Confirm that the order is ready to be assigned to a courier.',
        enabled: canMoveCurrentOrderToReady,
      };
    }

    if (!hasCourierAssigned) {
      return {
        action: 'assignCourier' as const,
        label: 'Assign courier',
        nextStatus: order.status,
        historyKey: 'courier',
        description: 'Assign a courier for pickup and delivery.',
        enabled: canSendCurrentOrderToCourier,
      };
    }

    // Courier-assigned orders always require the Picked step before manual
    // completion, even when a supported courier is also updating the order
    // automatically in the background.
    if (order.status === OrderStatus.COURIER_ASSIGNED || !hasPicked) {
      return {
        action: 'pick' as const,
        label: 'Mark order as picked',
        nextStatus: OrderStatus.PICKED,
        historyKey: 'picked',
        description: 'Record when the courier picks up the order.',
        enabled: canMoveCurrentOrderToPickedPermission,
      };
    }

    return {
      action: 'complete' as const,
      label: 'Complete order',
      nextStatus: OrderStatus.COMPLETED,
      description: 'Complete the order by marking it delivered or returned.',
      enabled: canFinalizeOrders,
    };
  }, [order, canMoveCurrentOrderToProcessing, canMoveCurrentOrderToPrinted, canMoveCurrentOrderToCuttingAndSewing, canMoveCurrentOrderToReady, canSendCurrentOrderToCourier, canMoveCurrentOrderToPickedPermission, canFinalizeOrders, sentToExchangeCourier, canAssignExchangeCourier, capabilitySettings?.businessMode, isSofaCover]);

  // Calculate payment status
  const settlementTotal = order?.status === OrderStatus.CANCELLED ? 0 : (order?.total ?? 0);
  const paymentStatusTotal = order?.status === OrderStatus.CANCELLED ? (order?.total ?? 0) : settlementTotal;
  const getPaymentStatus = () => {
    if (!order) return 'Unpaid';
    return getPaymentStatusLabel(order.paidAmount, paymentStatusTotal, order.history);
  };
  
  const loading = orderLoading;

  if (!user) return <div className="p-8 text-center text-gray-500">Loading order access...</div>;
  if (loading) return <div className="p-8 text-center text-gray-500">Loading order...</div>;
  if (orderError || !order) return <div className="p-8 text-center text-gray-500">{orderError?.message || 'Order not found.'}</div>;
  const additionalExpenses = order.additionalExpenses ?? [];
  let canEditCurrentOrder = false;
  if (isSofaCover && isSofaCoverOrderStatusEditable(order.status)) {
    canEditCurrentOrder = (order.status === OrderStatus.PICKED && !!isAdminAccessUser)
      || can('orders.editAny')
      || (can('orders.editOwn') && order.createdBy === user?.id);
  } else if (order.status === OrderStatus.DRAFT || order.status === OrderStatus.ON_HOLD || order.status === OrderStatus.PROCESSING || order.status === OrderStatus.EXCHANGE_PROCESSING) {
    canEditCurrentOrder = can('orders.editAny') || (can('orders.editOwn') && order.createdBy === user?.id);
  } else if (order.status === OrderStatus.PICKED) {
    // Admins and Developers are allowed to edit picked orders
    canEditCurrentOrder = !!isAdminAccessUser;
  }
  const updateStatus = async (
    newStatus: OrderStatus,
    historyKey?: keyof Order['history'],
    historyText?: string,
    extra?: {
      deliveryShippingExpenseAccountId?: string;
      deliveryShippingExpenseCategoryId?: string;
      history?: Order['history'];
      items?: Order['items'];
    },
  ): Promise<boolean> => {
    if (!order) return false;
    try {
      const updates: Partial<Order> & { deliveryShippingExpenseAccountId?: string; deliveryShippingExpenseCategoryId?: string } = {
        status: newStatus,
        ...extra,
      };

      if (historyKey) {
        updates.history = { ...order.history, ...extra?.history, [historyKey]: historyText };
      }

      await updateMutation.mutateAsync({ id: id!, updates });
      setIsActionOpen(false);
      toast.success('Order status updated successfully');
      return true;
    } catch (err) {
      console.error('Failed to update order status:', err);
      toast.error(err instanceof Error ? err.message : 'Failed to update order status');
      return false;
    }
  };

  const confirmMoveToOnHold = async () => {
    if (!order) return;
    try {
      await updateMutation.mutateAsync({
        id: order.id,
        updates: { status: OrderStatus.ON_HOLD, onHoldNote: onHoldNote.trim() },
      });
      setShowOnHoldModal(false);
      setOnHoldNote('');
      toast.success('Order moved to On Hold');
    } catch (err) {
      console.error('Failed to move order to On Hold:', err);
      toast.error(err instanceof Error ? err.message : 'Failed to move order to On Hold');
    }
  };

  const markConfirmed = async () => {
    if (!canMoveCurrentOrderToProcessing) {
      toast.error('You do not have permission to confirm this order.');
      return;
    }
    const historyText = `Confirmed by ${user.name}, on ${formatHistoryMoment(new Date())}`;
    await updateStatus(order.status, 'payment', historyText);
  };

  const markProcessing = async () => {
    if (!(isSofaCover ? canMoveCurrentOrderToPrinted : canMoveCurrentOrderToProcessing)) {
      toast.error('You do not have permission to move orders to processing.');
      return;
    }
    const historyText = `${isSofaCover ? 'Marked as printed' : 'Marked as processing'} by ${user.name}, on ${formatHistoryMoment(new Date())}`;
    await updateStatus(OrderStatus.PROCESSING, 'processing', historyText);
  };

  const markCuttingAndSewing = async () => {
    if (!canMoveCurrentOrderToCuttingAndSewing) {
      toast.error('You do not have permission to move this order to cutting and sewing.');
      return;
    }
    const historyText = `Moved to cutting and sewing by ${user.name}, on ${formatHistoryMoment(new Date())}`;
    await updateStatus(OrderStatus.CUTTING_AND_SEWING, 'cuttingAndSewing', historyText);
  };

  const markReady = async (items: Order['items']) => {
    if (!canMoveCurrentOrderToReady) {
      toast.error('You do not have permission to move this order to ready.');
      return;
    }
    await updateStatus(
      OrderStatus.READY,
      'ready',
      `Marked as ready by ${user.name}, on ${formatHistoryMoment(new Date())}`,
      { items },
    );
  };

  const markPacked = async () => {
    if (!canMoveCurrentOrderToProcessing) {
      toast.error('You do not have permission to mark this order packed.');
      return;
    }
    const historyText = `Marked as packed by ${user.name}, on ${formatHistoryMoment(new Date())}`;
    await updateStatus(order.status, 'packed', historyText);
  };

  const assignCourier = async (details?: string): Promise<string | null> => {
    if (isExchangeConsignment) {
      // Exchange consignment — don't change status, write to exchangeCourier history
      const noteText = details ? ` ${details.trim()}` : '';
      const historyText = `Exchange courier assigned by ${user.name}, on ${formatHistoryMoment(new Date())}.${noteText}`;
      await updateMutation.mutateAsync({
        id: order!.id,
        updates: {
          exchangeCourier: 'manual',
          exchangeCourierHistory: noteText.trim() || 'No details',
          history: { ...order!.history, exchangeCourier: historyText },
        },
      });
      return null;
    }
    if (isRepairCourierAssignment) {
      if (!canFinalizeOrders) throw new Error('You do not have permission to assign a courier for this repair.');
      const deliveryPerson = deliveryPersons.find((person) => person.id === manualDeliveryPersonId);
      const shippingCost = Number(manualShippingCost);
      if (!deliveryPerson) throw new Error('Select a delivery person.');
      if (!Number.isFinite(shippingCost) || shippingCost < 0) throw new Error('Enter a valid shipping cost.');
      const historyText = `Repair courier assigned by ${user.name}, on ${formatHistoryMoment(new Date())}. Delivery person: ${deliveryPerson.name}.`;
      await updateMutation.mutateAsync({
        id: order!.id,
        updates: {
          status: OrderStatus.REPAIR_COURIER_ASSIGNED,
          deliveryPersonId: deliveryPerson.id,
          deliveryPersonShippingCost: shippingCost,
          history: { ...order!.history, repairCourier: historyText },
        },
      });
      return null;
    }
    if (!canSendCurrentOrderToCourierPermission || (!canSendCurrentOrderToCourier && !isEditingManualCourier)) {
      throw new Error('You do not have permission to assign a courier to this order.');
    }
    const noteText = details ? ` ${details.trim()}` : '';
    const historyText = `Courier assigned by ${user.name}, on ${formatHistoryMoment(new Date())}.${noteText}`;
    if (isSofaCover) {
      const deliveryPerson = deliveryPersons.find((person) => person.id === manualDeliveryPersonId);
      const shippingCost = Number(manualShippingCost);
      if (!deliveryPerson) throw new Error('Select a delivery person.');
      if (!Number.isFinite(shippingCost) || shippingCost < 0) throw new Error('Enter a valid shipping cost.');
      const courierHistory = `${historyText} Delivery person: ${deliveryPerson.name}.`;
      await updateMutation.mutateAsync({
        id: order!.id,
        updates: {
          status: OrderStatus.COURIER_ASSIGNED,
          deliveryPersonId: deliveryPerson.id,
          deliveryPersonShippingCost: shippingCost,
          history: { ...order!.history, courier: courierHistory },
        },
      });
      return courierHistory;
    }
    await updateStatus(OrderStatus.COURIER_ASSIGNED, 'courier', historyText);
    return null;
  };

  const loadCourierHistory = () => {
    if (!isFraudCheckerConfigured) {
      toast.warning('Courier history is not available yet. Ask an administrator to enable it in Settings.');
      return;
    }

    if (!isValidFraudPhone) {
      toast.warning('Enter a valid 11-digit phone number starting with 0 to view courier history.');
      return;
    }

    courierHistoryMutation.mutate({ phone: normalizedOrderPhone, customerId: order?.customerId });
  };

  const openCourierSelectionModal = () => {
    setIsEditingManualCourier(false);
    setShowCourierSelectionModal(true);
  };

  const openManualCourierEdit = () => {
    setIsEditingManualCourier(true);
    setIsRepairCourierAssignment(order?.status === OrderStatus.REPAIR_COURIER_ASSIGNED);
    setIsExchangeConsignment(false);
    setManualDeliveryPersonId(order?.deliveryPersonId || '');
    setManualShippingCost(order?.deliveryPersonShippingCost == null ? '' : String(order.deliveryPersonShippingCost));
    setShowManualCourierModal(true);
  };

  const closeCourierSelectionModal = () => {
    setShowCourierSelectionModal(false);
    setIsExchangeConsignment(false);
  };

  const handleSelectCourierOption = (option: 'steadfast' | 'carrybee' | 'paperfly' | 'pathao' | 'manual') => {
    setShowCourierSelectionModal(false);
    if (option === 'steadfast') {
      setShowSteadfast(true);
    } else if (option === 'carrybee') {
      setShowCarryBee(true);
    } else if (option === 'paperfly') {
      setShowPaperfly(true);
    } else if (option === 'pathao') {
      setShowPathao(true);
    } else {
      if (isSofaCover) {
        setManualDeliveryPersonId(order?.deliveryPersonId || '');
        setManualShippingCost(order?.deliveryPersonShippingCost == null ? '' : String(order.deliveryPersonShippingCost));
      }
      setShowManualCourierModal(true);
    }
  };

  const handleAssignManualCourier = async () => {
    if (!order) return;
    setIsAssigningManualCourier(true);
    try {
      await assignCourier(manualCourierNote.trim() || 'No details');
      setShowManualCourierModal(false);
      setManualCourierNote('');
      const wasRepairCourierAssignment = isRepairCourierAssignment;
      const wasEditingManualCourier = isEditingManualCourier;
      const wasExchangeConsignment = isExchangeConsignment;
      setIsRepairCourierAssignment(false);
      setIsEditingManualCourier(false);
      setIsExchangeConsignment(false);
      if (wasEditingManualCourier) {
        toast.success(wasRepairCourierAssignment ? 'Repair delivery person assignment updated.' : 'Courier assignment updated.');
      } else if (wasRepairCourierAssignment) {
        toast.success('Repair delivery person assigned successfully.');
      } else if (wasExchangeConsignment) {
        toast.success('Exchange courier assigned successfully.');
      } else {
        toast.success(isSofaCover ? 'Delivery person assigned successfully.' : 'Courier assigned successfully.');
      }
    } catch (err) {
      console.error('Failed to assign courier manually:', err);
      toast.error(err instanceof Error ? err.message : 'Failed to assign courier');
    } finally {
      setIsAssigningManualCourier(false);
    }
  };

  const markPicked = async (shippingExpenseSelection?: { deliveryShippingExpenseAccountId: string; deliveryShippingExpenseCategoryId: string }) => {
    if (!canMoveCurrentOrderToPickedPermission) {
      toast.error('You do not have permission to mark orders as picked.');
      return;
    }
    const historyText = `Marked as picked by courier, on ${formatHistoryMoment(new Date())}`;
    await updateStatus(OrderStatus.PICKED, 'picked', historyText, shippingExpenseSelection);
  };

  const shippingCostsCategory = expenseCategories.find((category) => String(category.name || '').trim().toLowerCase() === 'shipping costs');
  const defaultShippingAccountId = accounts.some((account) => account.id === systemDefaults?.defaultAccountId)
    ? systemDefaults?.defaultAccountId || ''
    : accounts[0]?.id || '';
  const defaultShippingCategoryId = shippingCostsCategory?.id
    || expenseCategories.find((category) => category.id === systemDefaults?.expenseCategoryId)?.id
    || '';
  const selectedShippingAccountId = pickedShippingAccountId || defaultShippingAccountId;
  const selectedShippingCategoryId = pickedShippingCategoryId || defaultShippingCategoryId;
  const isRepairPickupTransition = pendingStatusTransition?.action === 'repairPick';
  const requiresDeliveryShippingExpenseSelection = isSofaCover
    && isRepairPickupTransition
    && Boolean(order?.deliveryPersonId)
    && Number(order?.deliveryPersonShippingCost || 0) > 0
    && (isRepairPickupTransition || !order?.deliveryPersonShippingExpenseRecorded);
  const handleConfirmStatusTransition = async () => {
    if (!pendingStatusTransition) return;
    if (pendingStatusTransition.action === 'ready') {
      const invalidRow = readyFabricRows.find(({ inputKey, isFraction }) => {
        const rawValue = fabricStockInputs[inputKey]?.trim() ?? '';
        const value = Number(rawValue);
        if (rawValue === '' || !Number.isFinite(value) || value < 0) return true;
        if (!isFraction && !Number.isInteger(value)) return true;
        return isFraction && (rawValue.split('.')[1]?.length ?? 0) > 3;
      });
      if (invalidRow) {
        toast.error('Enter a valid stock quantity for every fabric, using the unit precision shown.');
        return;
      }
      const firstItemIndexByProductId = new Map<string, number>();
      order.items.forEach((item, index) => {
        const productId = String(item.productId || '').trim();
        if (productId && !firstItemIndexByProductId.has(productId)) {
          firstItemIndexByProductId.set(productId, index);
        }
      });
      const nextItems = order.items.map((item, index) => {
        const productId = String(item.productId || '').trim();
        const inputKey = productId || `item-${index}`;
        return {
          ...item,
          fabricStockUsed: !productId || firstItemIndexByProductId.get(productId) === index
            ? Number(fabricStockInputs[inputKey])
            : 0,
        };
      });
      setShowStatusTransitionModal(false);
      setPendingStatusTransition(null);
      await markReady(nextItems);
      return;
    }
    if (requiresDeliveryShippingExpenseSelection && (!selectedShippingAccountId || !selectedShippingCategoryId)) {
      toast.error(translateInventoryText('Select an account and expense category before marking this item as picked.'));
      return;
    }
    setShowStatusTransitionModal(false);
    setPendingStatusTransition(null);

    if (pendingStatusTransition.action === 'confirm') {
      await markConfirmed();
    } else if (pendingStatusTransition.action === 'process') {
      await markProcessing();
    } else if (pendingStatusTransition.action === 'cuttingAndSewing') {
      await markCuttingAndSewing();
    } else if (pendingStatusTransition.action === 'assignCourier') {
      openCourierSelectionModal();
    } else if (pendingStatusTransition.action === 'repairAssignCourier') {
      setIsRepairCourierAssignment(true);
      openCourierSelectionModal();
    } else if (pendingStatusTransition.action === 'pick') {
      await markPicked(requiresDeliveryShippingExpenseSelection ? {
        deliveryShippingExpenseAccountId: selectedShippingAccountId,
        deliveryShippingExpenseCategoryId: selectedShippingCategoryId,
      } : undefined);
    } else if (pendingStatusTransition.action === 'exchangePick') {
      const historyText = `Exchange picked up by courier, on ${formatHistoryMoment(new Date())}`;
      await updateStatus(OrderStatus.EXCHANGE_PICKED, 'exchangePicked', historyText);
    } else if (pendingStatusTransition.action === 'repair') {
      await updateStatus(OrderStatus.REPAIR_PROCESSING, 'repairProcessing', `Repair started by ${user.name}, on ${formatHistoryMoment(new Date())}`);
    } else if (pendingStatusTransition.action === 'repairPick') {
      await updateStatus(
        OrderStatus.REPAIR_PICKED,
        'repairPicked',
        `Repair picked by ${user.name}, on ${formatHistoryMoment(new Date())}`,
        requiresDeliveryShippingExpenseSelection ? {
          deliveryShippingExpenseAccountId: selectedShippingAccountId,
          deliveryShippingExpenseCategoryId: selectedShippingCategoryId,
        } : undefined,
      );
    } else if (pendingStatusTransition.action === 'repairDeliver') {
      await updateStatus(OrderStatus.REPAIR_DELIVERED, 'repairDelivered', `Repair delivered by ${user.name}, on ${formatHistoryMoment(new Date())}`);
    } else if (pendingStatusTransition.action === 'repairReturn') {
      await updateStatus(OrderStatus.REPAIR_RETURNED, 'repairReturned', `Repair returned by ${user.name}, on ${formatHistoryMoment(new Date())}`);
    } else if (pendingStatusTransition.action === 'repairCancel') {
      await updateStatus(OrderStatus.REPAIR_CANCELLED, 'repairCancelled', `Repair canceled by ${user.name}, on ${formatHistoryMoment(new Date())}`);
    } else if (pendingStatusTransition.action === 'complete') {
      setShowCompletionModal(true);
    }
  };

  const handleCancelStatusTransition = () => {
    setPendingStatusTransition(null);
    setShowStatusTransitionModal(false);
  };

  const repairAction = isSofaCover && (order.status === OrderStatus.PICKED || order.status === OrderStatus.COMPLETED) ? (
    <button type="button" disabled={!canProcessReturnExchange} onClick={() => {
      setPendingStatusTransition({
        action: 'repair',
        label: 'Repair',
        nextStatus: OrderStatus.REPAIR_PROCESSING,
        historyKey: 'repairProcessing',
        description: 'Move this order into the repair workflow.',
        enabled: canProcessReturnExchange,
      });
      setShowStatusTransitionModal(true);
    }} className="w-full rounded-xl border border-amber-300 bg-amber-50 py-3 text-sm font-bold text-amber-800 transition hover:bg-amber-100 disabled:opacity-50">Repair</button>
  ) : null;

  const getNextStatusTransitionCTA = () => {
    if (canAddCourierCompletionExpense && courierCompletionExpenseOutcome) {
      return (
        <div className="space-y-3 pt-4">
          {repairAction}
          <button
            type="button"
            onClick={openCourierCompletionExpense}
            className={`w-full rounded-xl py-3 text-sm font-bold text-white transition ${theme.colors.primary[600]} hover:${theme.colors.primary[700]}`}
          >
            {courierCompletionExpenseOutcome === 'Delivered' ? 'Add Additional Expense' : 'Add Return Expense'}
          </button>
        </div>
      );
    }
    if (!statusTransition) {
      return repairAction ? <div className="pt-4">{repairAction}</div> : null;
    }
    const transition = statusTransition;
    return (
      <div className="pt-4">
        {repairAction && <div className="mb-3">{repairAction}</div>}
        <button
          type="button"
          disabled={!transition.enabled}
          onClick={() => {
            if (transition.action === 'assignCourier') {
              setIsRepairCourierAssignment(false);
              if (order?.status === OrderStatus.EXCHANGE_PROCESSING) {
                setIsExchangeConsignment(true);
              }
              openCourierSelectionModal();
              return;
            }
            if (transition.action === 'repairAssignCourier') {
              setIsRepairCourierAssignment(true);
              openCourierSelectionModal();
              return;
            }
            if (transition.action === 'complete' && (order?.status === OrderStatus.PICKED || order?.status === OrderStatus.EXCHANGE_PICKED)) {
              openCompletion();
              return;
            }
            if (transition.action === 'complete' && order?.status === OrderStatus.PENDING_DELIVERED) {
              openCompletion();
              return;
            }
            if (transition.action === 'complete' && order?.status === OrderStatus.PARTIALLY_DELIVERED) {
              openPartialDeliveryCompletion();
              return;
            }
            if (transition.action === 'complete' && order?.status === OrderStatus.PENDING_PARTIAL) {
              openPartialDeliveryCompletion();
              return;
            }
            if (transition.action === 'exchangePick') {
              setPendingStatusTransition(transition);
              setShowStatusTransitionModal(true);
              return;
            }
            if (transition.action === 'ready') {
              setFabricStockInputs((order?.items || []).reduce<Record<string, string>>((inputs, item, index) => {
                const productId = String(item.productId || '').trim();
                const inputKey = productId || `item-${index}`;
                if (item.fabricStockUsed == null) {
                  inputs[inputKey] ??= '';
                } else {
                  inputs[inputKey] = String(Number(inputs[inputKey] || 0) + Number(item.fabricStockUsed));
                }
                return inputs;
              }, {}));
            }
            setPendingStatusTransition(transition);
            setShowStatusTransitionModal(true);
          }}
          className={`w-full rounded-xl py-3 text-sm font-bold transition ${transition.enabled ? `${theme.colors.primary[600]} text-white hover:${theme.colors.primary[700]}` : 'bg-gray-100 text-gray-400 cursor-not-allowed'}`}
        >
          {transition.label}
        </button>
      </div>
    );
  };

  const transitionModalMessage = pendingStatusTransition
    ? `Are you sure you want to ${pendingStatusTransition.label.toLowerCase()}?${pendingStatusTransition.nextStatus && order && pendingStatusTransition.nextStatus !== order.status ? `` : ''}`
    : '';

  const transitionModalConfirmText = pendingStatusTransition?.label || 'Confirm';

  const transitionModalTitle = pendingStatusTransition
    ? `Confirm ${pendingStatusTransition.label}`
    : 'Confirm status change';

  const transitionModalVariant = pendingStatusTransition?.action === 'complete' ? 'warning' : 'info';

  const transitionModalDescription = pendingStatusTransition?.description || 'This action will advance the order to the next stage.';

  const transitionModalFooterText = pendingStatusTransition?.description || '';

  const transitionModalMessageText = pendingStatusTransition?.description || 'This action will advance the order to the next stage.';

  const transitionModalBodyMessage = pendingStatusTransition
    ? `${pendingStatusTransition.description} ${transitionModalMessage}`
    : '';

  const handleCompletePickedOrder = async () => {
    if (!order) return;
    const isExpenseOnly = completionExpenseOnly;

    if (!isExpenseOnly) {
      if (completionForm.outcome === 'Delivered' && !canMarkCurrentOrderCompleted) {
        toast.error('You do not have permission to mark orders as completed.');
        return;
      }
      if (completionForm.outcome === 'Returned' && !canMarkCurrentOrderReturned) {
        toast.error('You do not have permission to mark orders as returned.');
        return;
      }
    }

    if (completionForm.outcome === 'Returned') {
      if (completionForm.amount < 0 || (isExpenseOnly && completionForm.amount <= 0)) {
        toast.error(isExpenseOnly ? 'Enter a return expense amount greater than zero' : 'Return expense cannot be negative');
        return;
      }
      if (completionForm.amount > 0) {
        if (!completionForm.accountId || !completionForm.paymentMethod || !completionForm.categoryId) {
          toast.error('Select an account, payment method, and expense category for the return expense');
          return;
        }
        const selectedAccount = accounts.find((account) => account.id === completionForm.accountId);
        if (selectedAccount && selectedAccount.currentBalance < completionForm.amount) {
          toast.error(
            `${selectedAccount.name} does not have enough balance for this return. Available ${formatCurrency(selectedAccount.currentBalance)}, required ${formatCurrency(completionForm.amount)}.`
          );
          return;
        }
      }

      // Validate refund fields if a refund amount is entered
      if (!isExpenseOnly && completionForm.refundAmount > 0) {
        if (!canRecordCurrentOrderRefund) {
          toast.error('You do not have permission to record order refunds.');
          return;
        }
        if (!completionForm.refundAccountId) {
          toast.error('Please select a refund account');
          return;
        }
        if (!completionForm.refundPaymentMethod) {
          toast.error('Please select a refund payment method');
          return;
        }
        if (completionForm.refundAmount > order.paidAmount) {
          toast.error(`Refund amount cannot exceed the amount already paid (${formatCurrency(order.paidAmount)})`);
          return;
        }
      }
    }
    if (completionForm.outcome === 'Delivered') {
      if (completionForm.additionalExpenseAmount < 0 || (isExpenseOnly && completionForm.additionalExpenseAmount <= 0)) {
        toast.error(isExpenseOnly ? 'Enter an additional expense amount greater than zero' : 'Additional expenses cannot be negative');
        return;
      }
      if (completionForm.additionalExpenseAmount > 0 && !completionForm.additionalExpenseCategoryId) {
        toast.error('Select an additional expense category');
        return;
      }
    }

    const fullDatetime = buildLocalDateTime(completionForm.date, completionForm.time);
    if (!fullDatetime) {
      toast.error('Please enter a valid date and time');
      return;
    }

    try {
      const payload: any = {
        orderId: order.id,
        outcome: completionForm.outcome,
        date: fullDatetime.toISOString(),
      };
      if (completionForm.outcome === 'Returned') {
        payload.accountId = completionForm.accountId;
        payload.amount = completionForm.amount;
        payload.paymentMethod = completionForm.paymentMethod;
        payload.categoryId = completionForm.categoryId;
        payload.note = completionForm.note;
        if (completionForm.refundAmount > 0) {
          payload.refundAmount = completionForm.refundAmount;
          payload.refundAccountId = completionForm.refundAccountId;
          payload.refundPaymentMethod = completionForm.refundPaymentMethod;
        }
      } else if (completionForm.additionalExpenseAmount > 0) {
        payload.additionalExpenseAmount = completionForm.additionalExpenseAmount;
        payload.additionalExpenseCategoryId = completionForm.additionalExpenseCategoryId;
      }
      const updatedOrder = isExpenseOnly
        ? await addCourierCompletionExpenseMutation.mutateAsync(payload)
        : await completePickedOrderMutation.mutateAsync(payload);

      setShowCompletionModal(false);
      setCompletionExpenseOnly(false);
      setCompletionForm(createCompletionForm());
      if ((updatedOrder.pendingTransactionCount || 0) > 0) {
        toast.info(
          isExpenseOnly
            ? `Expense for order #${order.orderNumber} was sent for admin approval.`
            : `Order #${order.orderNumber} was finalized, and ${updatedOrder.pendingTransactionCount} transaction${updatedOrder.pendingTransactionCount === 1 ? '' : 's'} were sent for admin approval.`
        );
      } else {
        toast.success(
          isExpenseOnly
            ? `${completionForm.outcome === 'Returned' ? 'Return' : 'Additional delivery'} expense added to order #${order.orderNumber}`
            : completionForm.outcome === 'Returned'
              ? `Order #${order.orderNumber} marked as returned`
              : `Order #${order.orderNumber} marked as delivered`
        );
      }
    } catch (err) {
      console.error(isExpenseOnly ? 'Failed to add completion expense:' : 'Failed to finalize order:', err);
      toast.error(err instanceof Error ? err.message : isExpenseOnly ? 'Failed to add expense' : 'Failed to finalize order');
    }
  };

  const openPayment = () => {
    if (!order) return;
    if (!canRecordCurrentOrderPayment) {
      toast.error('You do not have permission to record order payments.');
      return;
    }

    setPaymentForm({
      date: getTodayDate(),
      time: getCurrentTime(),
      accountId: db.settings.defaults.defaultAccountId || '',
      amount: Math.max(settlementTotal - order.paidAmount, 0),
      paymentMethod: db.settings.defaults.defaultPaymentMethod || paymentMethods[0]?.name || '',
    });
    setShowPaymentModal(true);
  };

  const openRefund = () => {
    if (!order) return;
    if (!canRecordCurrentOrderRefund) {
      toast.error('You do not have permission to record order refunds.');
      return;
    }

    const refundDue = Math.max(order.paidAmount - settlementTotal, 0);

    setRefundForm({
      date: getTodayDate(),
      time: getCurrentTime(),
      accountId: db.settings.defaults.defaultAccountId || '',
      amount: refundDue > 0 ? refundDue : Math.max(order.paidAmount, 0),
      paymentMethod: db.settings.defaults.defaultPaymentMethod || paymentMethods[0]?.name || '',
    });
    setShowRefundModal(true);
  };

  const appendHistoryEntry = (history: Partial<Order['history']> | undefined, eventText: string): Order['history'] => {
    const existingPaymentHistory = String(history?.payment || '').trim();
    const base = { ...(history || {}), created: String(history?.created || '') } as Order['history'];

    if (!existingPaymentHistory) {
      return { ...base, payment: eventText };
    }

    return { ...base, payment: `${existingPaymentHistory}\n${eventText}` };
  };

  const handleAddPayment = async () => {
    if (!order) return;
    if (!canRecordCurrentOrderPayment) {
      toast.error('You do not have permission to record order payments.');
      return;
    }

    if (!paymentForm.accountId) {
      toast.error('Please select an account');
      return;
    }
    if (paymentForm.amount <= 0) {
      toast.error('Please enter an amount to record payment');
      return;
    }
    const remainingDue = Math.max(settlementTotal - order.paidAmount, 0);
    if (paymentForm.amount > remainingDue) {
      toast.error(`Payment cannot exceed the remaining due of ${formatCurrency(remainingDue)}`);
      return;
    }

    try {
      const fullDatetime = buildLocalDateTime(paymentForm.date, paymentForm.time) || new Date();
      const isoDatetime = fullDatetime.toISOString();
      const selectedAccount = accounts.find((account) => account.id === paymentForm.accountId);
      const paymentMethod = paymentForm.paymentMethod || db.settings.defaults.defaultPaymentMethod || 'Cash';
      const historyText = `Payment of ${formatCurrency(paymentForm.amount)} received by ${user.name} via ${paymentMethod} in ${selectedAccount?.name || 'Unknown account'} on ${formatHistoryMoment(fullDatetime)}`;

      const updates: any = {
        history: appendHistoryEntry(order.history, historyText) as any,
        paymentAmount: paymentForm.amount,
        paymentAccountId: paymentForm.accountId,
        paymentMethod,
        paymentDate: isoDatetime,
      };

      await updateMutation.mutateAsync({ id: id!, updates });
      setShowPaymentModal(false);
      toast.success('Payment recorded successfully');
    } catch (err) {
      console.error('Failed to record payment:', err);
      toast.error(err instanceof Error ? err.message : 'Failed to record payment');
    }
  };

  const handleRefund = async () => {
    if (!order) return;
    if (!canRecordCurrentOrderRefund) {
      toast.error('You do not have permission to record order refunds.');
      return;
    }

    if (!refundForm.accountId) {
      toast.error('Please select an account');
      return;
    }
    if (refundForm.amount <= 0) {
      toast.error('Please enter an amount to record refund');
      return;
    }
    if (refundForm.amount > order.paidAmount) {
      toast.error('Refund amount cannot be greater than the total amount received');
      return;
    }

    try {
      const fullDatetime = buildLocalDateTime(refundForm.date, refundForm.time) || new Date();
      const isoDatetime = fullDatetime.toISOString();
      const selectedAccount = accounts.find((account) => account.id === refundForm.accountId);
      const paymentMethod = refundForm.paymentMethod || db.settings.defaults.defaultPaymentMethod || 'Cash';
      const historyText = `Refund of ${formatCurrency(refundForm.amount)} issued by ${user.name} via ${paymentMethod} in ${selectedAccount?.name || 'Unknown account'} on ${formatHistoryMoment(fullDatetime)}`;
      const updates: any = {
        paidAt: isoDatetime,
        history: appendHistoryEntry(order.history, historyText) as any,
        refundAmount: refundForm.amount,
        refundAccountId: refundForm.accountId,
        refundPaymentMethod: paymentMethod,
      };

      await updateMutation.mutateAsync({ id: id!, updates });
      setShowRefundModal(false);
      toast.success('Refund recorded successfully');
    } catch (err) {
      console.error('Failed to record refund:', err);
      toast.error(err instanceof Error ? err.message : 'Failed to record refund');
    }
  };

  const openCompletion = () => {
    const baseForm = createCompletionForm(order);
    setCompletionForm({
      ...baseForm,
      outcome: canMarkCurrentOrderCompleted ? 'Delivered' : 'Returned',
      amount: !canMarkCurrentOrderCompleted && order ? order.shipping : baseForm.amount,
      refundAmount: order && order.paidAmount > 0 ? order.paidAmount : 0,
      refundAccountId: baseForm.accountId,
      refundPaymentMethod: baseForm.paymentMethod,
    });
    setCompletionExpenseOnly(false);
    setShowCompletionModal(true);
  };

  const openPartialDeliveryCompletion = () => {
    if (!order) return;
    setCompletionForm({
      ...createCompletionForm(order),
      outcome: 'Partially Delivered',
    });
    setCompletionExpenseOnly(false);
    setShowCompletionModal(true);
  };

  const openCourierCompletionExpense = () => {
    if (!order || !courierCompletionExpenseOutcome) return;
    const baseForm = createCompletionForm(order);
    setCompletionForm({
      ...baseForm,
      outcome: courierCompletionExpenseOutcome,
      amount: courierCompletionExpenseOutcome === 'Returned' ? order.shipping : 0,
      refundAmount: 0,
    });
    setCompletionExpenseOnly(true);
    setShowCompletionModal(true);
  };

  const handleProcessReturnExchange = async (payload: ProcessOrderReturnExchangePayload) => {
    try {
      const updatedOrder = await processReturnExchangeMutation.mutateAsync(payload);
      setShowReturnExchangeModal(false);
      if ((updatedOrder.pendingTransactionCount || 0) > 0) {
        toast.info(
          `Return/exchange processed. ${updatedOrder.pendingTransactionCount} transaction${updatedOrder.pendingTransactionCount === 1 ? '' : 's'} sent for admin approval.`
        );
      } else {
        toast.success('Return/exchange processed successfully');
      }
    } catch (err) {
      console.error('Failed to process return/exchange:', err);
      toast.error(err instanceof Error ? err.message : 'Failed to process return/exchange');
    }
  };

  const handleConfirmPartialDelivery = async (payload: ConfirmPartialDeliveryPayload) => {
    try {
      const updatedOrder = await confirmPartialDeliveryMutation.mutateAsync(payload);
      setShowCompletionModal(false);
      setCompletionExpenseOnly(false);
      setCompletionForm(createCompletionForm());
      if ((updatedOrder.pendingTransactionCount || 0) > 0) {
        toast.info(
          `Partial delivery confirmed. ${updatedOrder.pendingTransactionCount} transaction${updatedOrder.pendingTransactionCount === 1 ? '' : 's'} sent for admin approval.`
        );
      } else {
        toast.success('Partial delivery confirmed successfully');
      }
    } catch (err) {
      console.error('Failed to confirm partial delivery:', err);
      toast.error(err instanceof Error ? err.message : 'Failed to confirm partial delivery');
    }
  };

  const handleOpenTracking = () => {
    const preferredCourier = getPreferredCourierFromHistory(order.history?.courier);
    const courierHistory = String(order.history?.courier || '').toLowerCase();
    const sentToSteadfast = courierHistory.includes('steadfast') || !!order.steadfastConsignmentId;
    const sentToCarryBee = courierHistory.includes('carrybee') || !!order.carrybeeConsignmentId;
    const sentToPaperfly = courierHistory.includes('paperfly') || !!order.paperflyTrackingNumber;
    const sentToPathao = courierHistory.includes('pathao') || !!order.pathaoConsignmentId;
    const steadfastTrackingLink = String(order.steadfastTrackingLink || '').trim();
    const carryBeeConsignment = String(order.carrybeeConsignmentId || '').trim();
    const paperflyReference = getPaperflyReferenceNumber(order);
    const pathaoConsignment = String(order.pathaoConsignmentId || '').trim();

    const closeTrackingMenu = () => setIsActionOpen(false);

    const openSteadfastTracking = (): boolean => {
      if (!sentToSteadfast || !steadfastTrackingLink) return false;

      window.open(steadfastTrackingLink, '_blank', 'noopener,noreferrer');
      closeTrackingMenu();
      return true;
    };

    const openCarryBeeTracking = (): boolean => {
      if (!sentToCarryBee || !carryBeeConsignment) return false;

      window.open(`https://merchant.carrybee.com/order-track/${encodeURIComponent(carryBeeConsignment)}`, '_blank', 'noopener,noreferrer');
      closeTrackingMenu();
      return true;
    };

    const openPaperflyTracking = (): boolean => {
      if (!sentToPaperfly || !paperflyReference) return false;

      window.open(`https://go.paperfly.com.bd/track/order/${encodeURIComponent(paperflyReference)}`, '_blank', 'noopener,noreferrer');
      closeTrackingMenu();
      return true;
    };

    const openPathaoTracking = (): boolean => {
      if (!sentToPathao || !pathaoConsignment) return false;

      window.open(`https://merchant.pathao.com/public-tracking?consignment_id=${encodeURIComponent(pathaoConsignment)}`, '_blank', 'noopener,noreferrer');
      closeTrackingMenu();
      return true;
    };

    if (preferredCourier === 'pathao' && openPathaoTracking()) return;
    if (preferredCourier === 'paperfly' && openPaperflyTracking()) return;
    if (preferredCourier === 'carrybee' && openCarryBeeTracking()) return;
    if (preferredCourier === 'steadfast' && openSteadfastTracking()) return;

    if (openPathaoTracking()) return;
    if (openPaperflyTracking()) return;
    if (openCarryBeeTracking()) return;
    if (openSteadfastTracking()) return;

    if (courierHistory.includes('steadfast')) {
      toast.warning('Steadfast tracking link is missing for this order');
      closeTrackingMenu();
      return;
    }

    if (courierHistory.includes('carrybee')) {
      toast.warning('CarryBee tracking code is missing for this order');
      closeTrackingMenu();
      return;
    }

    if (courierHistory.includes('paperfly')) {
      toast.warning('Paperfly reference number is missing for this order');
      closeTrackingMenu();
      return;
    }

    if (courierHistory.includes('pathao')) {
      toast.warning('Pathao consignment ID is missing for this order');
      closeTrackingMenu();
      return;
    }

    toast.warning('Tracking unavailable');
    closeTrackingMenu();
  };

  const handleDuplicate = async () => {
    if (!order) return;
    try {
      const duplicateOrder = { 
        orderNumber: db.settings.order.prefix + db.settings.order.nextNumber,
        orderDate: order.orderDate,
        customerId: order.customerId,
        pageId: order.pageId,
        pageSnapshot: order.pageSnapshot,
        createdBy: user.id,
        status: order.status,
        items: order.items,
        subtotal: order.subtotal,
        discount: order.discount,
        shipping: order.shipping,
        total: order.total,
        notes: order.notes,
        paidAmount: 0,
        history: { created: `${user.name} created this order as duplicate on ${formatHistoryMoment(new Date())}` }
      };
      await createOrderMutation.mutateAsync(duplicateOrder as any);
      navigate('/orders');
    } catch (err) {
      toast.error(err instanceof Error ? err.message : 'Could not duplicate the order. Please try again.');
    }
  };

  const openFraudChecker = () => {
    if (!canRunFraudChecker) {
      toast.warning('This order does not have a valid 11-digit customer phone number.');
      setIsActionOpen(false);
      return;
    }

    setShowFraudCheckModal(true);
    setIsActionOpen(false);
  };

  const canMarkCurrentOrderPicked = canMoveCurrentOrderToPickedPermission && (order.status === OrderStatus.PROCESSING || order.status === OrderStatus.COURIER_ASSIGNED);
  const canMoveCurrentOrderToOnHold = canMoveCurrentOrderToProcessing
    && (order.status === OrderStatus.DRAFT || order.status === OrderStatus.CREATED);
  const canFinalizeCurrentOrder = canFinalizeOrders && (order.status === OrderStatus.PICKED || order.status === OrderStatus.EXCHANGE_PICKED || order.status === OrderStatus.PENDING_DELIVERED);
  const canShowActionsMenu =
    canEditCurrentOrder
    || canFinalizeCurrentOrder
    || canAddCourierCompletionExpense
    || (sentToAnyCourier && canUseCourierAutomation)
    || canCancelCurrentOrder
    || canDeleteCurrentOrder
    || canMoveCurrentOrderToOnHold
    || canUseFraudChecker
    || canProcessReturnExchange
    || canAssignExchangeCourier
    || showOrderCollages;

  const openPrintCollagePage = () => {
    if (!order?.id) return;

    const printCollagePath = `/print-collage/${encodeURIComponent(order.id)}`;
    navigate(printCollagePath);
  };

  const openCollageViewer = () => {
    setActiveCollageIndex(0);
    setIsCollageViewerOpen(true);
  };

  const customerTrust = (() => {
    if (isAutomaticFraudCheckPending) {
      return { label: 'Trust scan in motion', message: 'Checking if the customer is fraud...', className: 'bg-sky-100 text-sky-700 border-sky-200' };
    }
    if (fraudPercentage === null) return null;

    const totalParcels = activeFraudResult?.summary?.totalParcel ?? 0;
    const successParcels = activeFraudResult?.summary?.successParcel ?? 0;
    const cancelledParcels = activeFraudResult?.summary?.cancelledParcel ?? 0;
    const hasFraudReports = (activeFraudResult?.reports?.length ?? 0) > 0;

    // No courier history at all — brand new customer, cannot assess risk
    if (totalParcels === 0) {
      return { label: `New ${terminology.customer}`, message: 'No delivery history available', className: 'bg-gray-100 text-gray-600 border-gray-200' };
    }

    // Very few parcels and no successful deliveries — not enough data to judge
    if (totalParcels <= 2 && successParcels === 0) {
      // But if there are fraud reports from merchants, flag it
      if (hasFraudReports) {
        return { label: 'High Risk', message: 'Merchant fraud reports found — verify before sending', className: 'bg-rose-100 text-rose-700 border-rose-200' };
      }
      return { label: 'Insufficient History', message: 'Not enough deliveries to assess risk', className: 'bg-slate-100 text-slate-600 border-slate-200' };
    }

    // Enough data — use percentage-based classification
    if (fraudPercentage >= 90) {
      return { label: `Trusted ${terminology.customer}`, message: 'Safe to send', className: 'bg-emerald-100 text-emerald-700 border-emerald-200' };
    }
    if (fraudPercentage >= 70) {
      return { label: `Standard ${terminology.customer}`, message: 'Send with normal checks', className: 'bg-blue-100 text-blue-700 border-blue-200' };
    }
    if (fraudPercentage >= 40) {
      return { label: 'Moderate Risk', message: 'Confirm before sending', className: 'bg-amber-100 text-amber-700 border-amber-200' };
    }
    return { label: 'High Risk', message: 'Do not send without verification', className: 'bg-rose-100 text-rose-700 border-rose-200' };
  })();

  const latestSurveyEvent = order.surveyEvents?.[order.surveyEvents.length - 1];
  const SURVEY_INDICATOR_VISIBLE_STATUSES = new Set([
    OrderStatus.CREATED,
    OrderStatus.DRAFT,
    OrderStatus.DRAFT,
    OrderStatus.ON_HOLD,
    OrderStatus.PROCESSING,
    OrderStatus.COURIER_ASSIGNED,
    OrderStatus.EXCHANGE_PROCESSING,
    OrderStatus.EXCHANGE_PICKED,
  ]);
  const surveyIndicator = (() => {
    if (!order.surveyStatus && !latestSurveyEvent) return null;
    if (!SURVEY_INDICATOR_VISIBLE_STATUSES.has(order.status)) return null;
    const isAwaiting = ['queued', 'initiated', 'retry_initiated'].includes(latestSurveyEvent?.eventType || '')
      || ['pending', 'triggered', 'initiated'].includes(order.surveyStatus || '');
    if (isAwaiting && latestSurveyEvent?.eventType !== 'retry_scheduled') {
      return { loading: true, className: 'border-blue-600 border-t-transparent', text: 'Waiting for the voice survey result.' };
    }

    const response = latestSurveyEvent?.response || order.surveyResponse;
    const callStatus = latestSurveyEvent?.callStatus || order.surveyCallStatus;
    if (response === '1' || order.confirmationStatus === 'confirmed') {
      return { loading: false, className: 'bg-emerald-500', text: order.surveyResponseTranslation || `Customer pressed key ${response || '1'} and confirmed the order.` };
    }
    if (response === '2' || order.confirmationStatus === 'cancelled') {
      return { loading: false, className: 'bg-red-500', text: order.surveyResponseTranslation || `Customer pressed key ${response || '2'} and cancelled the order.` };
    }
    if ((response && !['1', '2'].includes(response)) || order.confirmationStatus === 'on_hold') {
      return { loading: false, className: 'bg-amber-400', text: order.surveyResponseTranslation || `Customer pressed key ${response || '3'} and requested follow-up.` };
    }
    if (callStatus === 'not_answered' || latestSurveyEvent?.eventType === 'retry_scheduled' || order.confirmationStatus === 'waiting') {
      return { loading: false, className: 'bg-black', text: callStatus === 'not_answered' ? 'Customer did not pick up.' : 'Customer answered without selecting an option.' };
    }
    return { loading: false, className: 'bg-gray-400', text: 'Voice survey is not complete.' };
  })();

  return (
    <div className="max-w-6xl mx-auto space-y-6">
      <LoadingOverlay isLoading={loading && !order} message="Loading order details..." />
      {/* Header with Top Action Bar */}
      <div className="flex items-center justify-between">
        <div className="flex items-center gap-3">
          <button onClick={() => {
            const navState = getPreservedRouteState(location.state);
            const refreshOrdersOnBack = !!navState.refreshOrdersOnBack;
            if (navState.backMode === 'history' && window.history.length > 1) {
              navigate(-1);
              return;
            }

            const from = navState.from;
            if (from) {
              navigate(from, { state: { refreshOrders: refreshOrdersOnBack } });
            } else {
              navigate('/orders', { state: { refreshOrders: true } });
            }
          }} className="p-2 hover:bg-white rounded-lg border border-transparent hover:border-gray-200 text-gray-500 transition-all">
            <svg className="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M10 19l-7-7m0 0l7-7m-7 7h18"></path></svg>
          </button>
          <h2 className="text-md md:text-lg font-bold text-gray-900">{order.orderNumber}</h2>
          <span className={`px-3 py-1 rounded-full text-xs font-bold uppercase tracking-wide ${getStatusColor(order.status)}`}>
            {getStatusDisplayName(order.status)}
          </span>
          {surveyIndicator ? (
            <button
              type="button"
              className="group relative flex h-7 w-7 items-center justify-center rounded-full focus:outline-none focus:ring-2 focus:ring-blue-300"
              aria-label={surveyIndicator.text}
              onClick={() => setShowSurveyIndicatorTooltip((visible) => !visible)}
              onBlur={() => setShowSurveyIndicatorTooltip(false)}
            >
              <span className={surveyIndicator.loading
                ? `h-4 w-4 animate-spin rounded-full border-2 ${surveyIndicator.className}`
                : `h-3.5 w-3.5 rounded-full shadow-sm ring-2 ring-white ${surveyIndicator.className}`}
              />
              <span className={`${showSurveyIndicatorTooltip ? 'block' : 'hidden'} absolute left-1/2 top-full z-30 mt-2 w-56 -translate-x-1/2 rounded-lg bg-gray-950 px-3 py-2 text-center text-xs font-medium normal-case tracking-normal text-white shadow-xl group-hover:block`}>
                {surveyIndicator.text}
              </span>
            </button>
          ) : null}
          {canUseCourierAutomation && ([OrderStatus.COURIER_ASSIGNED, OrderStatus.PICKED, OrderStatus.EXCHANGE_PICKED, OrderStatus.EXCHANGE_DELIVERED].includes(order.status)) && sentToSteadfast && (
            <img src="/uploads/steadfast.png" alt="Steadfast" className="w-6 h-6 rounded-full" />
          )}
          {canUseCourierAutomation && ([OrderStatus.COURIER_ASSIGNED, OrderStatus.PICKED, OrderStatus.EXCHANGE_PICKED, OrderStatus.EXCHANGE_DELIVERED].includes(order.status)) && sentToCarryBee && (
            <img src="/uploads/carrybee.png" alt="CarryBee" className="w-6 h-6 rounded-full" />
          )}
          {canUseCourierAutomation && ([OrderStatus.COURIER_ASSIGNED, OrderStatus.PICKED, OrderStatus.EXCHANGE_PICKED, OrderStatus.EXCHANGE_DELIVERED].includes(order.status)) && sentToPaperfly && (
            <img src="/uploads/paperfly.png" alt="Paperfly" className="w-6 h-6 rounded-full" />
          )}
          {canUseCourierAutomation && ([OrderStatus.COURIER_ASSIGNED, OrderStatus.PICKED, OrderStatus.EXCHANGE_PICKED, OrderStatus.EXCHANGE_DELIVERED].includes(order.status)) && sentToPathao && (
            <img src="/uploads/pathao.png" alt="Pathao" className="w-6 h-6 rounded-full" />
          )}
        </div>
        
        <div className="flex items-center gap-2 relative">
          <button onClick={() => handlePrintOrder(id!, navigate)} className="hidden md:flex items-center gap-2 px-4 py-2 text-sm font-semibold border rounded-lg bg-white hover:bg-gray-50 transition-all shadow-sm">
            {ICONS.Print} Print
          </button>
          {canShowActionsMenu && (
            <div className="relative">
              <button 
                onClick={() => setIsActionOpen(!isActionOpen)}
                className={`flex items-center gap-2 px-4 py-2 text-sm font-semibold border rounded-lg ${theme.colors.primary[600]} text-white hover:${theme.colors.primary[700]} transition-all shadow-md`}
              >
                {ICONS.More} <span className="hidden md:inline">Actions</span>
              </button>
              {isActionOpen && (
                <>
                  <div className="fixed inset-0 z-40" onClick={() => setIsActionOpen(false)}></div>
                  <div className="absolute right-0 mt-2 w-56 bg-white border border-gray-100 rounded-xl shadow-2xl z-50 py-2 animate-in fade-in zoom-in duration-150 origin-top-right">
                    <button onClick={() => { handlePrintOrder(id!, navigate); setIsActionOpen(false); }} className="md:hidden w-full text-left px-4 py-2.5 text-sm hover:bg-gray-50 flex items-center gap-2 font-bold text-gray-700">
                      {ICONS.Print} Print
                    </button>
                    {showOrderCollages && collageImages.length > 0 && (
                      <>
                        <button onClick={() => { openCollageViewer(); setIsActionOpen(false); }} className="w-full text-left px-4 py-2.5 text-sm hover:bg-gray-50 flex items-center gap-2 font-bold text-gray-700">
                          View Collage
                        </button>
                        {canPrintOrderCollages && (
                          <button onClick={() => { openPrintCollagePage(); setIsActionOpen(false); }} className="w-full text-left px-4 py-2.5 text-sm hover:bg-gray-50 flex items-center gap-2 font-bold text-gray-700">
                            {ICONS.Print} Print Collage
                          </button>
                        )}
                      </>
                    )}
                    <div className="md:hidden border-t my-1"></div>
                    {canEditCurrentOrder && (
                      <button onClick={() => navigate(`/orders/edit/${order.id}`)} className="w-full text-left px-4 py-2.5 text-sm hover:bg-gray-50 flex items-center gap-2 font-bold text-gray-700">
                        {ICONS.Edit} Edit Order
                      </button>
                    )}
                    {canMoveCurrentOrderToOnHold && (
                      <button onClick={() => { setOnHoldNote(''); setShowOnHoldModal(true); setIsActionOpen(false); }} className="w-full text-left px-4 py-2.5 text-sm hover:bg-amber-50 flex items-center gap-2 font-bold text-amber-700">
                        Move to On Hold
                      </button>
                    )}
                    {isSofaCover && order.deliveryPersonId && (
                      ((order.status === OrderStatus.COURIER_ASSIGNED && canSendCurrentOrderToCourierPermission)
                        || (order.status === OrderStatus.REPAIR_COURIER_ASSIGNED && canProcessReturnExchange)) && (
                        <button onClick={() => { openManualCourierEdit(); setIsActionOpen(false); }} className="w-full text-left px-4 py-2.5 text-sm hover:bg-gray-50 flex items-center gap-2 font-bold text-gray-700">
                          {ICONS.Edit} Edit courier assignment
                        </button>
                      )
                    )}
                    {canFinalizeCurrentOrder && (
                      <button className="w-full text-left px-4 py-2.5 text-sm hover:bg-gray-50 flex items-center gap-2 font-bold text-gray-700" onClick={() => { openCompletion(); setIsActionOpen(false); }}>
                        {ICONS.Check} Complete Order
                      </button>
                    )}
                    {canAddCourierCompletionExpense && courierCompletionExpenseOutcome && (
                      <button className="w-full text-left px-4 py-2.5 text-sm hover:bg-amber-50 flex items-center gap-2 font-bold text-amber-700" onClick={() => { openCourierCompletionExpense(); setIsActionOpen(false); }}>
                        {ICONS.Plus} {courierCompletionExpenseOutcome === 'Delivered' ? 'Add Additional Expense' : 'Add Return Expense'}
                      </button>
                    )}
                    {canProcessReturnExchange && (order.status === OrderStatus.COMPLETED || order.status === OrderStatus.EXCHANGE_DELIVERED) && (
                      <button className="w-full text-left px-4 py-2.5 text-sm hover:bg-orange-50 flex items-center gap-2 font-bold text-orange-700" onClick={() => { setShowReturnExchangeModal(true); setIsActionOpen(false); }}>
                        {ICONS.Return} Return / Exchange
                      </button>
                    )}
                    {isSofaCover && canProcessReturnExchange && showRepairTimeline && ![OrderStatus.REPAIR_DELIVERED, OrderStatus.REPAIR_RETURNED, OrderStatus.REPAIR_CANCELLED].includes(order.status) && (
                      <button className="w-full px-4 py-2.5 text-left text-sm font-bold text-red-700 hover:bg-red-50" onClick={() => {
                        setPendingStatusTransition({
                          action: 'repairCancel',
                          label: 'Cancel repair',
                          nextStatus: OrderStatus.REPAIR_CANCELLED,
                          historyKey: 'repairCancelled',
                          description: 'Cancel this repair workflow.',
                          enabled: true,
                        });
                        setShowStatusTransitionModal(true);
                        setIsActionOpen(false);
                      }}>
                        Cancel repair
                      </button>
                    )}
                    {(order.status === OrderStatus.PARTIALLY_DELIVERED || order.status === OrderStatus.PENDING_PARTIAL) && order.partialDeliveryActionRequired && (
                      <button className="w-full text-left px-4 py-2.5 text-sm hover:bg-amber-50 flex items-center gap-2 font-bold text-amber-700" onClick={() => { openPartialDeliveryCompletion(); setIsActionOpen(false); }}>
                        {ICONS.Check} Confirm Partial Delivery
                      </button>
                    )}
                    {canAssignExchangeCourier && (
                      <button className="w-full text-left px-4 py-2.5 text-sm hover:bg-amber-50 flex items-center gap-2 font-bold text-amber-700" onClick={() => { setIsExchangeConsignment(true); setShowCourierSelectionModal(true); setIsActionOpen(false); }}>
                        {ICONS.Courier} Assign courier for exchange
                      </button>
                    )}
                    {canUseFraudChecker && (
                      <button
                        onClick={openFraudChecker}
                        className={`w-full text-left px-4 py-2.5 text-sm hover:bg-gray-50 flex items-center gap-2 font-bold ${canRunFraudChecker ? 'text-gray-700' : 'cursor-not-allowed text-gray-300'}`}
                        disabled={!canRunFraudChecker}
                      >
                        {ICONS.FraudChecker} Customer Trust Details
                      </button>
                    )}
                    {sentToAnyCourier && canUseCourierAutomation && (
                      <button
                        className="w-full text-left px-4 py-2.5 text-sm hover:bg-gray-50 flex items-center gap-2 font-bold text-[#0f2f57]"
                        onClick={handleOpenTracking}
                      >
                        {ICONS.Courier} Tracking
                      </button>
                    )}
                    {canCancelCurrentOrder && (
                      <>
                        <div className="border-t my-1"></div>
                        <button onClick={() => updateStatus(OrderStatus.CANCELLED)} disabled={order.status === OrderStatus.COMPLETED} className="w-full text-left px-4 py-2.5 text-sm hover:bg-red-50 disabled:hover:bg-gray-50 flex items-center gap-2 text-red-500 font-bold disabled:text-gray-300 disabled:cursor-not-allowed">
                          {ICONS.Close} Cancel Order
                        </button>
                      </>
                    )}
                    {canDeleteCurrentOrder && (
                      <>
                        <div className="border-t my-1"></div>
                        <button onClick={() => { handleDeleteOrder(); setIsActionOpen(false); }} className="w-full text-left px-4 py-2.5 text-sm hover:bg-red-50 flex items-center gap-2 text-red-600 font-bold">
                          {ICONS.Delete} Delete Order
                        </button>
                      </>
                    )}
                  </div>
                </>
              )}
            </div>
          )}
        </div>
      </div>

      {order.courierReturnActionRequired && (
        <div className="flex flex-col gap-1 rounded-xl border border-orange-200 bg-orange-50 px-4 py-3 sm:flex-row sm:items-center sm:justify-between">
          <p className="text-sm font-black text-orange-800">Steadfast return notice received — action required</p>
          <p className="text-xs sm:text-sm font-bold text-orange-700">
            The courier reports a return in progress. Review the order and confirm it as returned, cancelled, or delivered.
          </p>
        </div>
      )}

      {hasCapability('fraud_checker') && customerTrust ? (
        <div className={`flex flex-col gap-1 rounded-xl border px-4 py-3 sm:flex-row sm:items-center sm:justify-between ${customerTrust.className}`}>
          <p className="text-sm font-black">{customerTrust.label}{!isAutomaticFraudCheckPending && activeFraudResult?.summary?.totalParcel ? ` · ${Math.round(fraudPercentage ?? 0)}% delivered` : ''}</p>
          <p className="text-sm font-bold">
            {isAutomaticFraudCheckPending || !activeFraudResult?.summary
              ? customerTrust.message
              : `Total ${activeFraudResult.summary.totalParcel} · Delivered ${activeFraudResult.summary.successParcel} · Cancelled ${activeFraudResult.summary.cancelledParcel}`}
          </p>
        </div>
      ) : null}

      <div className="grid grid-cols-1 lg:grid-cols-3 gap-4 sm:gap-6 lg:gap-8">
        <InvoiceLayout
          className="lg:col-span-2"
          contentClassName="p-3 sm:p-4 md:p-6 lg:p-10 space-y-3 sm:space-y-4 lg:space-y-5"
          brandBlock={(
            <div className="flex flex-row justify-between items-start gap-3 sm:gap-4 lg:gap-6">
              <div className="min-w-0 flex-1">
                <div className="flex items-center gap-3 lg:gap-4">
                  {(orderBranding?.logo || db.settings.company.logo) && (
                    <img
                      src={orderBranding?.logo || db.settings.company.logo}
                      className="details-invoice-logo rounded-lg object-contain flex-shrink-0"
                      width={invoiceLogoWidth}
                      height={invoiceLogoHeight}
                      style={invoiceLogoStyle}
                      alt="Company Logo"
                    />
                  )}
                  <div className="min-w-0 flex flex-col justify-center">
                    <h1 className="text-sm sm:text-base lg:text-xl font-black tracking-tighter break-words" style={{ color: themeColorHex }}>{orderBranding?.name || db.settings.company.name}</h1>
                    {(orderBranding?.tagline || '').trim() && <p className="mt-0 text-[9px] sm:text-[10px] lg:text-xs font-semibold text-gray-400 break-words">{orderBranding.tagline}</p>}
                  </div>
                </div>
                <div className="mt-3 flex flex-col gap-1 text-[9px] sm:flex-row sm:flex-wrap sm:items-center sm:gap-x-4 sm:gap-y-1 sm:text-[10px] lg:gap-x-5 lg:text-xs text-gray-500 font-medium">
                  <p className="flex items-center gap-2 break-words"><InvoiceContactIcon type="phone" className="flex-shrink-0 text-gray-400" />{orderBranding?.phone || db.settings.company.phone}</p>
                  <p className="flex items-center gap-2 break-words"><InvoiceContactIcon type="email" className="flex-shrink-0 text-gray-400" />{orderBranding?.email || db.settings.company.email}</p>
                  <p className="flex items-center gap-2 break-words"><InvoiceContactIcon type="location" className="flex-shrink-0 text-gray-400" />{orderBranding?.address || db.settings.company.address}</p>
                </div>
              </div>
              <div className="ml-auto inline-flex max-w-full flex-col items-start text-left sm:ml-0 sm:min-w-[210px] sm:flex-shrink-0">
                <div className="flex w-fit max-w-full flex-col gap-2 text-left sm:flex-row sm:gap-2">
                  <div className="inline-flex w-fit max-w-full items-center gap-2 rounded-lg px-2 py-1.5 sm:px-2.5" style={{ backgroundColor: mixThemeColorWithWhite(themeColorHex) }}>
                    <ReceiptText size={16} className="flex-shrink-0" style={{ color: themeColorHex }} />
                    <div><p className="text-[8px] sm:text-[9px] lg:text-[10px] font-semibold text-gray-500">Order No.</p><p className="mt-0.5 text-[9px] sm:text-[10px] lg:text-xs font-black text-slate-900 break-all">{order.orderNumber}</p></div>
                  </div>
                  <div className="inline-flex w-fit max-w-full items-center gap-2 rounded-lg px-2 py-1.5 sm:px-2.5" style={{ backgroundColor: mixThemeColorWithWhite(themeColorHex) }}>
                    <CalendarDays size={16} className="flex-shrink-0" style={{ color: themeColorHex }} />
                    <div><p className="text-[8px] sm:text-[9px] lg:text-[10px] font-semibold text-gray-500">Date</p><p className="mt-0.5 text-[9px] sm:text-[10px] lg:text-xs font-black text-slate-900">{formatDate(order.orderDate)}</p></div>
                  </div>
                </div>
              </div>
            </div>
          )}
          customerBlock={
            capabilitySettings?.businessMode === 'vaccine_center' ? (
              <div className="rounded-lg px-4 py-4" style={{ backgroundColor: mixThemeColorWithWhite(themeColorHex, 0.94) }}>
                <div className="flex items-center gap-2 text-[10px] font-bold uppercase tracking-[0.12em] text-gray-500 sm:text-[11px]"><UserRound size={14} fill="currentColor" style={{ color: themeColorHex }} />Patient Details</div>
                <div className="mt-3 grid grid-cols-[minmax(125px,1.2fr)_repeat(5,minmax(58px,1fr))] items-center">
                  <div className="min-w-0 pr-3"><h3 className="text-[10px] sm:text-xs font-black text-slate-900 break-words">{customer?.name}</h3><p className="mt-0.5 text-[9px] sm:text-[10px] font-medium text-gray-500">{orderPhone ? <a href={`tel:${orderPhone.replace(/[^\d+]/g, '')}`} className="hover:underline">{orderPhone}</a> : 'N/A'}</p></div>
                  {([
                    ['Age', customer?.age ?? 'N/A', CalendarDays],
                    ['Gender', customer?.gender || 'N/A', VenusAndMars],
                    ['Weight', customer?.weight != null ? `${customer.weight} ${weightLabel}` : 'N/A', Weight],
                    ['Height', formattedCustomerHeight, Ruler],
                    ['Blood group', customer?.bloodGroup || 'N/A', Droplets],
                  ] as Array<[string, string, React.ElementType]>).map(([label, value, FactIcon]) => <div key={String(label)} className="flex min-w-0 items-center gap-1.5 border-l border-gray-200 px-2"><span className="flex h-7 w-7 flex-shrink-0 items-center justify-center rounded-full" style={{ backgroundColor: mixThemeColorWithWhite(themeColorHex, 0.86), color: themeColorHex }}>{React.createElement(FactIcon, { size: 14 })}</span><div className="min-w-0"><p className="text-[8px] sm:text-[9px] font-medium text-gray-500 truncate">{String(label)}</p><p className="text-[10px] sm:text-xs font-black text-slate-900 truncate">{String(value)}</p></div></div>)}
                </div>
              </div>
            ) : (
              <div className="rounded-lg px-4 py-4" style={{ backgroundColor: mixThemeColorWithWhite(themeColorHex, 0.94) }}>
                <div className="flex items-center gap-2 text-[10px] font-bold uppercase tracking-[0.12em] text-gray-500 sm:text-[11px]"><UserRound size={14} fill="currentColor" style={{ color: themeColorHex }} />Billed To</div>
                <div className="mt-3 grid grid-cols-[max-content_minmax(0,1fr)] items-center gap-0">
                  <div className="min-w-0 pr-3"><h3 className="text-[10px] sm:text-xs font-black text-slate-900 break-words">{customer?.name}</h3><p className="mt-0.5 text-[9px] sm:text-[10px] font-medium text-gray-500">{orderPhone ? <a href={`tel:${orderPhone.replace(/[^\d+]/g, '')}`} className="hover:underline">{orderPhone}</a> : 'N/A'}</p></div>
                  <div className="flex min-w-0 items-start gap-1.5 border-l border-gray-200 pl-3">
                    <span className="flex h-7 w-7 flex-shrink-0 items-center justify-center rounded-full" style={{ backgroundColor: mixThemeColorWithWhite(themeColorHex, 0.86), color: themeColorHex }}><MapPin size={16} /></span>
                    <div className="invoice-address-content flex min-w-0 flex-col gap-0" style={{ rowGap: 0 }}><p className="m-0 text-[8px] sm:text-[9px] font-medium leading-tight text-gray-500" style={{ margin: 0, lineHeight: 1.1 }}>Address</p><p className="m-0 mt-0.5 text-[10px] sm:text-xs font-black leading-tight text-slate-900 whitespace-pre-line" style={{ margin: '0.125rem 0 0', lineHeight: 1.1 }}>{String(customer?.address || 'N/A').trim()}</p></div>
                  </div>
                </div>
              </div>
            )
          }
          tableBlock={
            <>
              <div className="overflow-x-auto -mx-3 sm:-mx-4 md:-mx-6 lg:-mx-10">
                <div className="px-3 sm:px-4 md:px-6 lg:px-10">
                  <table className="w-full border border-gray-200 border-collapse text-left text-[9px] sm:text-[10px] lg:text-xs overflow-hidden rounded-lg">
                    <thead>
                      <tr style={{ backgroundColor: mixThemeColorWithWhite(themeColorHex, 0.15), color: '#ffffff' }}>
                        {isSofaCover ? (
                          <>
                            <th className="py-2 sm:py-3 lg:py-4 font-black text-white uppercase tracking-wide px-2 sm:px-3">Item</th>
                            <th className="py-2 sm:py-3 lg:py-4 font-black text-white uppercase tracking-wide px-2 sm:px-3">Fabric</th>
                            <th className="py-2 sm:py-3 lg:py-4 font-black text-white uppercase tracking-wide px-2 sm:px-3">Option</th>
                            <th className="py-2 sm:py-3 lg:py-4 text-center font-black text-white uppercase tracking-wide whitespace-nowrap px-1">Qty</th>
                            <th className="py-2 sm:py-3 lg:py-4 text-right font-black text-white uppercase tracking-wide whitespace-nowrap px-1">Rate</th>
                            <th className="py-2 sm:py-3 lg:py-4 text-right font-black text-white uppercase tracking-wide whitespace-nowrap px-2 sm:px-3">Amount</th>
                          </>
                        ) : (
                          <>
                            <th className="hidden sm:table-cell py-2 sm:py-3 lg:py-4 font-black text-white uppercase tracking-wide px-2 sm:px-3 text-center w-10">#</th>
                            <th className="py-2 sm:py-3 lg:py-4 font-black text-white uppercase tracking-wide px-2 sm:px-3">Item Description</th>
                            <th className="py-2 sm:py-3 lg:py-4 text-center font-black text-white uppercase tracking-wide whitespace-nowrap px-1">Rate</th>
                            <th className="py-2 sm:py-3 lg:py-4 text-center font-black text-white uppercase tracking-wide whitespace-nowrap px-1">Qty</th>
                            <th className="py-2 sm:py-3 lg:py-4 text-right font-black text-white uppercase tracking-wide whitespace-nowrap px-2 sm:px-3">Total</th>
                          </>
                        )}
                      </tr>
                    </thead>
                    <tbody className="divide-y divide-gray-100 bg-white">
                      {order.items.map((item, idx) => {
                        const fallbackItemImage =
                          typeof (item as any)?.productImage === 'string'
                            ? (item as any).productImage
                            : typeof (item as any)?.image === 'string'
                              ? (item as any).image
                              : '';
                        const imageSrc = fallbackItemImage || productImages[String(item.productId || '').trim()] || '';
                        const returnedQty = item.returnedQty ?? 0;
                        const exchangedQty = item.exchangedQty ?? 0;
                        const activeQty = Math.max(0, item.quantity - returnedQty - exchangedQty);
                        const effectiveAmount = item.rate * activeQty;
                        const isFullyReturned = activeQty === 0;
                        return (
                          isSofaCover ? (
                            <tr key={idx} className={`group align-middle ${isFullyReturned ? 'opacity-50' : ''}`}>
                              <td className="py-3 sm:py-4 lg:py-5 px-2 sm:px-3 font-bold text-gray-900">{item.sofaCoverType || '—'}</td>
                              <td className="py-3 sm:py-4 lg:py-5 px-2 sm:px-3">
                                <div className="flex items-center gap-2 sm:gap-3 lg:gap-3 min-w-0">
                                  {imageSrc ? (
                                    <img src={imageSrc} className={`w-7 h-7 sm:w-8 sm:h-8 lg:w-10 lg:h-10 rounded-full object-cover border border-gray-100 shadow-sm flex-shrink-0 ${isFullyReturned ? 'grayscale' : ''}`} alt={item.productName} />
                                  ) : (
                                    <div className={`w-7 h-7 sm:w-8 sm:h-8 lg:w-10 lg:h-10 rounded-full border border-gray-100 shadow-sm flex items-center justify-center flex-shrink-0 text-[9px] font-black ${isFullyReturned ? 'grayscale' : ''}`} style={{ backgroundColor: mixThemeColorWithWhite(themeColorHex, 0.92), color: themeColorHex }}>
                                      {(item.productName || '?').slice(0, 1).toUpperCase()}
                                    </div>
                                  )}
                                  <div className="min-w-0">
                                    <span className={`font-bold text-[9px] sm:text-[10px] lg:text-xs break-words ${isFullyReturned ? 'line-through text-gray-400' : 'text-gray-900'}`}>{item.productName}</span>
                                    <div className="flex items-center gap-1.5 mt-0.5">
                                      {returnedQty > 0 && <span className="inline-flex items-center px-1.5 py-0.5 rounded-full text-[8px] font-bold bg-orange-100 text-orange-700">Returned ×{returnedQty}</span>}
                                      {exchangedQty > 0 && <span className="inline-flex items-center px-1.5 py-0.5 rounded-full text-[8px] font-bold bg-blue-100 text-blue-700">Exchanged ×{exchangedQty}</span>}
                                    </div>
                                  </div>
                                </div>
                              </td>
                              <td className="py-3 sm:py-4 lg:py-5 px-2 sm:px-3 text-gray-500">{getSofaCoverOptionLabel(item.sofaCoverOption, item.sofaCoverType, productById.get(item.productId)?.sofaCoverPricing)}</td>
                              <td className="py-3 sm:py-4 lg:py-5 text-center px-1 whitespace-nowrap">
                                <span className={`font-bold ${isFullyReturned ? 'line-through text-gray-400' : 'text-gray-500'}`}>{activeQty}</span>
                                {activeQty !== item.quantity && <span className="text-gray-300 text-[9px] ml-1">(of {item.quantity})</span>}
                              </td>
                              <td className="py-3 sm:py-4 lg:py-5 text-right text-gray-500 font-bold px-1 whitespace-nowrap">{formatCurrency(item.rate)}</td>
                              <td className="py-3 sm:py-4 lg:py-5 text-right px-2 sm:px-3 whitespace-nowrap">
                                <span className={`font-black ${isFullyReturned ? 'line-through text-gray-400' : 'text-gray-900'}`}>{formatCurrency(effectiveAmount)}</span>
                              </td>
                            </tr>
                          ) : (
                            <tr key={idx} className={`group align-middle ${isFullyReturned ? 'opacity-50' : ''}`}>
                              <td className="hidden sm:table-cell py-3 sm:py-4 lg:py-5 px-2 sm:px-3 text-center font-bold text-gray-500">{idx + 1}</td>
                              <td className="py-3 sm:py-4 lg:py-5 px-2 sm:px-3">
                                <div className="flex items-center gap-2 sm:gap-3 lg:gap-3 min-w-0">
                                  {imageSrc ? (
                                    <img src={imageSrc} className={`w-7 h-7 sm:w-8 sm:h-8 lg:w-10 lg:h-10 rounded-full object-cover border border-gray-100 shadow-sm flex-shrink-0 ${isFullyReturned ? 'grayscale' : ''}`} alt={item.productName} />
                                  ) : (
                                    <div className={`w-7 h-7 sm:w-8 sm:h-8 lg:w-10 lg:h-10 rounded-full border border-gray-100 shadow-sm flex items-center justify-center flex-shrink-0 text-[9px] font-black ${isFullyReturned ? 'grayscale' : ''}`} style={{ backgroundColor: mixThemeColorWithWhite(themeColorHex, 0.92), color: themeColorHex }}>
                                      {(item.productName || '?').slice(0, 1).toUpperCase()}
                                    </div>
                                  )}
                                  <div className="min-w-0">
                                    <span className={`font-bold text-[9px] sm:text-[10px] lg:text-xs break-words ${isFullyReturned ? 'line-through text-gray-400' : 'text-gray-900'}`}>{item.productName}</span>
                                    <div className="flex items-center gap-1.5 mt-0.5">
                                      {returnedQty > 0 && <span className="inline-flex items-center px-1.5 py-0.5 rounded-full text-[8px] font-bold bg-orange-100 text-orange-700">Returned ×{returnedQty}</span>}
                                      {exchangedQty > 0 && <span className="inline-flex items-center px-1.5 py-0.5 rounded-full text-[8px] font-bold bg-blue-100 text-blue-700">Exchanged ×{exchangedQty}</span>}
                                    </div>
                                  </div>
                                </div>
                              </td>
                              <td className="py-3 sm:py-4 lg:py-5 text-center text-gray-500 font-bold px-1 whitespace-nowrap">{formatCurrency(item.rate)}</td>
                              <td className="py-3 sm:py-4 lg:py-5 text-center px-1 whitespace-nowrap">
                                <span className={`font-bold ${isFullyReturned ? 'line-through text-gray-400' : 'text-gray-500'}`}>{activeQty}</span>
                                {activeQty !== item.quantity && <span className="text-gray-300 text-[9px] ml-1">(of {item.quantity})</span>}
                              </td>
                              <td className="py-3 sm:py-4 lg:py-5 text-right px-2 sm:px-3 whitespace-nowrap">
                                <span className={`font-black ${isFullyReturned ? 'line-through text-gray-400' : 'text-gray-900'}`}>{formatCurrency(effectiveAmount)}</span>
                              </td>
                            </tr>
                          )
                        );
                      })}
                    </tbody>
                  </table>
                </div>
              </div>
            </>
          }
          totalsBlock={
            <div className="flex flex-col items-end px-0">
              <div className="w-full sm:w-full md:w-98 lg:max-w-xs overflow-hidden rounded-lg border border-gray-200 bg-white shadow-sm">
                <div className="flex items-center justify-between px-3 py-2.5 border-b border-gray-100">
                  <span className="text-[10px] sm:text-[11px] lg:text-xs font-bold uppercase tracking-wide text-gray-500">Subtotal</span>
                  <span className="text-[10px] sm:text-[11px] lg:text-xs font-black text-gray-900">{formatCurrency(order.subtotal)}</span>
                </div>
                {capabilitySettings?.businessMode !== 'vaccine_center' && (
                  <>
                    <div className="flex items-center justify-between px-3 py-2.5 border-b border-gray-100">
                      <span className="text-[10px] sm:text-[11px] lg:text-xs font-bold uppercase tracking-wide text-gray-500">Discount</span>
                      <span className="text-[10px] sm:text-[11px] lg:text-xs font-bold text-emerald-600">-{formatCurrency(order.discount)}</span>
                    </div>
                    <div className="flex items-center justify-between px-3 py-2.5 border-b border-gray-100">
                      <span className="text-[10px] sm:text-[11px] lg:text-xs font-bold uppercase tracking-wide text-gray-500">Shipping</span>
                      <span className="text-[10px] sm:text-[11px] lg:text-xs font-bold text-gray-900">{formatCurrency(order.shipping)}</span>
                    </div>
                  </>
                )}
                <div className="flex items-center justify-between px-3 py-3 text-white" style={{ backgroundColor: mixThemeColorWithWhite(themeColorHex, 0.15), color: '#ffffff' }}>
                  <span className="text-[10px] sm:text-[11px] lg:text-base font-black">Net Total</span>
                  <span className="text-[10px] sm:text-[11px] lg:text-base font-black">
                    {formatCurrency(order.total)}
                  </span>
                </div>
              </div>
            </div>
          }
          notesBlock={
            <>
              {order.notes && (
                <div className="bg-gray-50 p-3 sm:p-4 rounded-[10px] border border-gray-100">
                  <p className="text-[8px] sm:text-[9px] lg:text-[10px] font-black text-gray-300 uppercase tracking-widest mb-1 sm:mb-2">Terms & Notes</p>
                  <p className="text-[9px] sm:text-[10px] lg:text-xs text-gray-600 font-medium italic leading-relaxed">{order.notes}</p>
                </div>
              )}
            </>
          }
          footerBlock={
            invoiceSettings?.footer ? (
              <div className="bg-gray-50 p-3 sm:p-4 rounded-[10px] border border-gray-100">
                <p className="text-[9px] sm:text-[10px] lg:text-sm text-gray-500 font-medium leading-relaxed whitespace-pre-line">
                  {invoiceSettings.footer}
                </p>
              </div>
            ) : null
          }
        />

        {/* Sidebar Payment Section */}
        <div className="space-y-6">
          {/* Payment Section */}
          <div className="bg-white rounded-2xl border border-gray-100 shadow-lg overflow-hidden">
            <button
              type="button"
              className="w-full px-5 py-4 bg-gray-50 border-b flex justify-between items-center text-left"
              onClick={() => toggleSection('payment')}
              aria-expanded={isSectionExpanded('payment')}
            >
              <div className="flex items-center gap-2">
                <h3 className="text-sm font-black text-gray-900 uppercase tracking-widest flex items-center gap-2">
                  Payment
                  <span className={`inline-flex items-center px-2.5 py-1 rounded-full text-[10px] font-black uppercase tracking-wider ${getPaymentStatusBadgeColor(getPaymentStatus())}`}>
                    {getPaymentStatus()}
                  </span>
                </h3>
              </div>
              <div className="flex items-center gap-2">
                <div className={`p-1 rounded-full ${theme.colors.primary[50]} ${theme.colors.primary.text}`}>{ICONS.Banking}</div>
                <div className={`transition-transform duration-200 ${isSectionExpanded('payment') ? 'rotate-90' : ''}`}>
                  {ICONS.ChevronRight}
                </div>
              </div>
            </button>
            {isSectionExpanded('payment') && (
              <div className="p-5 space-y-4">
                <div className="space-y-3">
                  <div className="flex justify-between items-center py-2">
                    <span className="text-xs text-gray-500 font-medium">Total Amount</span>
                    <span className="font-bold text-gray-900">{formatCurrency(order.total)}</span>
                  </div>
                  <div className="flex justify-between items-center py-2 border-t border-gray-100">
                    <span className="text-xs text-gray-500 font-medium">Received</span>
                    <span className="font-bold text-emerald-600">{formatCurrency(order.paidAmount)}</span>
                  </div>
                  <div className="flex justify-between items-center py-2 border-t border-gray-100">
                    <span className="text-xs text-gray-500 font-medium">Due Amount</span>
                    <span className={`font-bold ${settlementTotal - order.paidAmount > 0 ? 'text-red-600' : 'text-emerald-600'}`}>
                      {formatCurrency(Math.max(settlementTotal - order.paidAmount, 0))}
                    </span>
                  </div>
                  <div className="flex justify-between items-center py-2 border-t border-gray-100">
                    <span className="text-xs text-gray-500 font-medium">Customer Refund Due</span>
                    <span className="font-bold text-orange-600">{formatCurrency(Math.max(order.paidAmount - settlementTotal, 0))}</span>
                  </div>
                  {additionalExpenses.map((expense) => (
                    <div key={expense.categoryName} className="flex justify-between items-center py-2 border-t border-gray-100">
                      <span className="text-xs text-gray-500 font-medium">{expense.categoryName}</span>
                      <span className="font-bold text-gray-900">{formatCurrency(expense.amount)}</span>
                    </div>
                  ))}
                </div>

                <div className="space-y-2 pt-2">
                  <button
                    onClick={openPayment}
                    disabled={!canRecordCurrentOrderPayment || order.paidAmount >= settlementTotal || order.status === OrderStatus.CANCELLED}
                    className={`w-full py-2.5 ${theme.colors.primary[600]} hover:${theme.colors.primary[700]} text-white font-bold rounded-lg shadow-md transition-all active:scale-95 text-sm disabled:cursor-not-allowed disabled:opacity-50`}
                  >
                    Add Payment
                  </button>
                  <button
                    type="button"
                    onClick={openRefund}
                    disabled={!canRecordCurrentOrderRefund || order.paidAmount <= 0}
                    className="w-full py-2.5 border border-orange-200 text-orange-600 hover:bg-orange-50 font-bold rounded-lg transition-all active:scale-95 text-sm disabled:cursor-not-allowed disabled:opacity-50"
                  >
                    Issue Refund
                  </button>
                </div>
              </div>
            )}
          </div>

          {/* Order Progress Section */}
          {order ? (
            <div className="bg-white rounded-2xl border border-gray-100 shadow-lg overflow-hidden">
              <button
                type="button"
                className="w-full px-5 py-4 bg-gray-50 border-b flex justify-between items-center text-left"
                onClick={() => toggleSection('status')}
                aria-expanded={isSectionExpanded('status')}
              >
                <h3 className="text-sm font-black text-black uppercase tracking-widest">
                  Order Progress ({orderProgressPercent}%)
                </h3>
                <div className="flex items-center gap-2">
                  <div className={`p-1 rounded-full ${order.status !== OrderStatus.ON_HOLD ? 'bg-white text-black' : 'bg-gray-200 text-gray-400'}`}>
                    {ICONS.Check}
                  </div>
                  <div className={`transition-transform duration-200 ${isSectionExpanded('status') ? 'rotate-90' : ''}`}>
                    {ICONS.ChevronRight}
                  </div>
                </div>
              </button>
              {isSectionExpanded('status') && (
                <div className="p-4 space-y-3">
                  <div>
                    <div className="mb-3 flex items-center justify-between text-xs font-semibold uppercase tracking-[0.18em] text-gray-500">
                      <span>Progress</span>
                      <span>{orderProgressPercent}%</span>
                    </div>
                    <div className="h-2 w-full overflow-hidden rounded-full bg-gray-100">
                      <div
                        className="h-full rounded-full bg-emerald-500 transition-all duration-300"
                        style={{ width: `${orderProgressPercent}%` }}
                      />
                    </div>
                  </div>
                  <div className="space-y-0.5">
                    {timelineItems.map((item, index) => {
                      const hasReachedDeliveryPending = order.status === OrderStatus.PENDING_DELIVERED || Boolean(order.history?.pendingDelivered?.trim());
                      if (item.label === 'Delivery pending' && !hasReachedDeliveryPending) return null;
                      const branchStatus = getFinalBranchStatus(order?.status ?? OrderStatus.CREATED);
                      const isExchangeStep = ['Exchange processing', 'Exchange picked', 'Exchange delivered', 'Exchange returned'].includes(item.label);
                      const isInExchangeFlow = [OrderStatus.EXCHANGE_PROCESSING, OrderStatus.EXCHANGE_PICKED, OrderStatus.EXCHANGE_DELIVERED, OrderStatus.EXCHANGE_RETURNED].includes(order?.status as OrderStatus);
                      const isBranchItem = (item.label === 'Exchange processing' || item.label === 'Exchange picked' || item.label === 'Exchange delivered' || item.label === 'Exchange returned' || item.label === 'Exchange cancelled' || item.label === 'Exchanged' || item.label === 'Partially Delivered' || item.label === 'Repair delivered' || item.label === 'Repair returned' || item.label === 'Repair canceled' || item.label === 'Returned' || item.label === 'Cancelled')
                        || (item.label === 'Delivered' && !showExchangeTimeline);
                      const isPriorDeliveredStep = showRepairTimeline && item.label === 'Delivered' && Boolean(order.history?.completed);
                      const isUnavailableBranch = Boolean(branchStatus && isBranchItem && item.label !== branchStatus)
                        && !(isInExchangeFlow && isExchangeStep)
                        && !isPriorDeliveredStep;
                      if (isUnavailableBranch) return null;
                      const hasReachedShippingOutcome = (item.label === 'Returned' && (order.status === OrderStatus.RETURNED || Boolean(order.history?.returned)))
                        || (item.label === 'Exchange delivered' && (order.status === OrderStatus.EXCHANGE_DELIVERED || (order.status === OrderStatus.COMPLETED && hasExchangedItems(order)) || Boolean(order.history?.exchangeDelivered)))
                        || (item.label === 'Picked up' && (order.status === OrderStatus.PICKED || Boolean(order.history?.picked)))
                        || (item.label === 'Repair picked' && (order.status === OrderStatus.REPAIR_PICKED || Boolean(order.history?.repairPicked)));
                      const isActive = index === timelineIndex;
                      const isPast = (isPriorDeliveredStep || !isBranchItem || (isExchangeStep && isInExchangeFlow && index < timelineIndex)) && index < timelineIndex;
                      const isInProgressExchange = isActive && isBranchItem && (item.label === 'Exchange processing' || item.label === 'Exchange picked');
                      const isCompleted = isPast || (isActive && isBranchItem && !isInProgressExchange);

                      return (
                        <div
                          key={item.label}
                          className={`flex w-full items-center gap-2 rounded-lg px-3 py-1 text-left ${isActive ? 'bg-emerald-50' : ''}`}
                        >
                          <div className="flex h-5 w-5 items-center justify-center">
                            {isCompleted ? (
                              <span className="flex h-5 w-5 items-center justify-center rounded-full bg-emerald-200 text-emerald-800">
                                {ICONS.Check}
                              </span>
                            ) : isActive ? (
                              <span className="flex h-3.5 w-3.5 rounded-full bg-emerald-600 shadow-emerald-600/30 animate-pulse" />
                            ) : (
                              <span className="mx-auto h-2.5 w-2.5 rounded-full bg-gray-300" />
                            )}
                          </div>
                          <div className="min-w-0 flex-1">
                            <div className={`text-sm font-semibold ${isUnavailableBranch ? 'text-gray-400 line-through' : isCompleted ? 'text-emerald-700' : isActive ? 'text-gray-900' : 'text-gray-500'}`}>
                              {getTimelineLabel(item, index)}
                              <span className={`text-xs font-medium ${isUnavailableBranch ? 'text-gray-400' : 'text-gray-500'}`}>{getStatusSuffix(item, index)}</span>
                            </div>
                            {item.label === 'Picked up' && order.history?.pathaoStatus && (
                              <div className="mt-0.5 text-xs font-medium text-gray-600">Status: {order.history.pathaoStatus}</div>
                            )}
                            {isSofaCover && hasReachedShippingOutcome && order.deliveryPersonId && order.deliveryPersonShippingCost != null && (
                              <div className="mt-0.5 text-xs font-medium text-gray-600">Shipping cost: {formatCurrency(order.deliveryPersonShippingCost)}</div>
                            )}
                            {isSofaCover && item.label === 'Courier assigned' && order.deliveryPersonName && (
                              <div className="mt-0.5 text-xs font-medium text-gray-600">{order.deliveryPersonName}</div>
                            )}
                            {isActive && additionalExpenses.length > 0 && (
                              <div className="mt-1 space-y-0.5 text-xs text-gray-600">
                                {additionalExpenses.map((expense) => (
                                  <div key={expense.categoryName}>
                                    {expense.categoryName}: {formatCurrency(expense.amount)}
                                  </div>
                                ))}
                              </div>
                            )}
                          </div>
                        </div>
                      );
                    })}
                  </div>
                  {getNextStatusTransitionCTA()}
                </div>
              )}
            </div>
          ) : null}

          {/* Automatic Survey Section */}
          {order.surveyStatus && (
            <div className="bg-white rounded-2xl border border-gray-100 shadow-lg overflow-hidden">
              <button
                type="button"
                className="w-full px-5 py-4 bg-gray-50 border-b flex justify-between items-center gap-3 text-left"
                onClick={() => toggleSection('survey')}
                aria-expanded={isSectionExpanded('survey')}
              >
                <div className="flex min-w-0 flex-wrap items-center gap-2">
                  <h3 className="text-sm font-black text-black uppercase tracking-widest">Automatic Survey</h3>
                  {order.confirmationStatus ? (
                    <ConfirmationStatusDot status={order.confirmationStatus} size="md" showLabel />
                  ) : (
                    <span className="rounded-full bg-blue-50 px-3 py-1 text-xs font-bold text-blue-700">In progress</span>
                  )}
                </div>
                <div className="flex flex-shrink-0 items-center gap-2">
                  <div className={`p-1 rounded-full ${theme.colors.primary[50]} ${theme.colors.primary.text}`}>{ICONS.Bell}</div>
                  <div className={`transition-transform duration-200 ${isSectionExpanded('survey') ? 'rotate-90' : ''}`}>
                    {ICONS.ChevronRight}
                  </div>
                </div>
              </button>

              {isSectionExpanded('survey') && (
                <div className="p-5">
                  {order.confirmationStatus === 'confirmed' && (
                    <div className="rounded-xl bg-emerald-50 border border-emerald-100 p-4">
                      <p className="text-sm font-bold text-emerald-800">Confirmed by customer</p>
                      <p className="mt-1 text-xs text-emerald-700">{order.surveyResponseTranslation || `Customer pressed key ${order.surveyResponse || '1'}`}. This order is ready to process.</p>
                    </div>
                  )}
                  {order.confirmationStatus === 'cancelled' && (
                    <div className="rounded-xl bg-red-50 border border-red-100 p-4">
                      <p className="text-sm font-bold text-red-800">Cancelled by customer</p>
                      <p className="mt-1 text-xs text-red-700">{order.surveyResponseTranslation || `Customer pressed key ${order.surveyResponse || '2'}`}. Do not dispatch this parcel.</p>
                    </div>
                  )}
                  {order.confirmationStatus === 'on_hold' && (
                    <div className="rounded-xl bg-amber-50 border border-amber-100 p-4">
                      <p className="text-sm font-bold text-amber-800">Follow-up required</p>
                      <p className="mt-1 text-xs text-amber-700">{order.surveyResponseTranslation || `Customer pressed key ${order.surveyResponse || '3'}`}. Contact them before dispatch.</p>
                    </div>
                  )}
                  {(!order.confirmationStatus || order.confirmationStatus === 'waiting') && (
                    <div className="rounded-xl bg-gray-50 border border-gray-200 p-4">
                      <p className="text-sm font-bold text-gray-700">{order.surveyCallStatus === 'not_answered' ? 'Customer did not pick up' : 'Waiting for the call result'}</p>
                      <p className="mt-1 text-xs text-gray-500">
                        {order.surveyNextRetryAt ? `Retry scheduled for ${formatDateTime(order.surveyNextRetryAt)}.` : 'The status will update automatically.'}
                      </p>
                      {(order.surveyRetryCount ?? 0) > 0 ? <p className="mt-1 text-xs font-semibold text-gray-500">Retry attempt {order.surveyRetryCount}</p> : null}
                    </div>
                  )}

                  <div className="mt-3 flex flex-wrap gap-2">
                    {!order.surveyStatus || order.surveyStatus === 'skipped' || order.surveyStatus === 'failed' ? (
                      <Button
                        type="button"
                        variant="outline"
                        size="sm"
                        onClick={async () => {
                          try {
                            await triggerSurveyCallMutation.mutateAsync(order.id);
                            toast.success('Survey call started.');
                            queryClient.invalidateQueries({ queryKey: ['order', order.id] });
                          } catch {
                            toast.error('Could not start the survey call. Ask a developer if the problem continues.');
                          }
                        }}
                        loading={triggerSurveyCallMutation.isPending}
                      >
                        Trigger Call
                      </Button>
                    ) : null}
                    {order.surveyStatus === 'completed' && order.confirmationStatus === 'waiting' ? (
                      <Button
                        type="button"
                        variant="outline"
                        size="sm"
                        onClick={async () => {
                          try {
                            await retrySurveyCallMutation.mutateAsync(order.id);
                            toast.success('Survey call started again.');
                            queryClient.invalidateQueries({ queryKey: ['order', order.id] });
                          } catch {
                            toast.error('Could not start the survey call again. Ask a developer if the problem continues.');
                          }
                        }}
                        loading={retrySurveyCallMutation.isPending}
                      >
                        Retry Call
                      </Button>
                    ) : null}
                    {order.surveyStatus && !['completed', 'skipped', 'failed'].includes(order.surveyStatus) ? (
                      <Button
                        type="button"
                        variant="outline"
                        size="sm"
                        onClick={async () => {
                          try {
                            await cancelSurveyCallMutation.mutateAsync(order.id);
                            toast.success('Survey call cancelled.');
                            queryClient.invalidateQueries({ queryKey: ['order', order.id] });
                          } catch {
                            toast.error('Could not cancel the survey call. Please try again.');
                          }
                        }}
                        loading={cancelSurveyCallMutation.isPending}
                      >
                        Cancel Survey
                      </Button>
                    ) : null}
                  </div>
                </div>
              )}
            </div>
          )}

          {/* Metadata Section */}
          {order ? (
            <div className="bg-white rounded-2xl border border-gray-100 shadow-lg overflow-hidden">
              <button
                type="button"
                className="w-full px-5 py-4 bg-gray-50 border-b flex justify-between items-center text-left"
                onClick={() => toggleSection('metadata')}
                aria-expanded={isSectionExpanded('metadata')}
              >
                <h3 className="text-sm font-black text-black uppercase tracking-widest">Metadata</h3>
                <div className={`transition-transform duration-200 ${isSectionExpanded('metadata') ? 'rotate-90' : ''}`}>
                  {ICONS.ChevronRight}
                </div>
              </button>
              {isSectionExpanded('metadata') && (
                <div className="p-4 space-y-4">
                  {isSofaCover && fabricConsumptionRows.length > 0 && (
                    <div className="rounded-lg border border-emerald-100 bg-emerald-50 p-3">
                      <p className="mb-2 text-xs font-bold uppercase tracking-widest text-emerald-700">Fabric Consumption</p>
                      <div className="space-y-1">
                        {fabricConsumptionRows.map(({ item, product, unit, inputKey }) => (
                          <p key={inputKey} className="flex justify-between gap-3 text-sm text-gray-700">
                            <span className="min-w-0 truncate">{product?.name || item.productName}</span>
                            <span className="shrink-0 font-semibold text-gray-900">
                              {Number(item.fabricStockUsed).toLocaleString(undefined, { maximumFractionDigits: 3 })} {unit?.short_name || unit?.name || 'units'}
                            </span>
                          </p>
                        ))}
                      </div>
                    </div>
                  )}

                  {/* Ad Information */}
                  {sourceAdInfo ? (
                    <button
                      type="button"
                      onClick={() => navigate(`/meta-ads/${sourceAdInfo.id}`, { state: buildHistoryBackState(location, { backLabel: order?.orderNumber || order?.id }) })}
                      className="w-full text-left bg-blue-50 border border-blue-100 rounded-lg p-3 transition hover:bg-blue-100 focus:outline-none focus:ring-2 focus:ring-blue-400"
                    >
                      <p className="text-xs font-bold text-blue-600 uppercase tracking-widest mb-2">Source Ad</p>
                      <div className="space-y-1">
                        <p className="text-sm font-semibold text-gray-900">{sourceAdInfo.name}</p>
                        <p className="text-xs text-gray-600">ID: {sourceAdInfo.id}</p>
                        {sourceAdInfo.platformName && (
                          <p className="text-xs text-gray-600">Platform: {sourceAdInfo.platformName}</p>
                        )}
                      </div>
                    </button>
                  ) : (
                    <div className="bg-gray-50 border border-gray-200 rounded-lg p-3">
                      <p className="text-xs font-bold text-gray-500 uppercase tracking-widest mb-2">Source Ad</p>
                      <p className="text-sm text-gray-600">No source ad assigned</p>
                    </div>
                  )}

                  {/* Courier Info */}
                  {canUseCourierAutomation && sentToAnyCourier && (
                    <div className="bg-blue-50 border border-blue-100 rounded-lg p-3">
                      <p className="text-xs font-bold text-blue-600 uppercase tracking-widest mb-2">Courier Info</p>
                      <div className="space-y-1">
                        <p className="text-sm font-semibold text-gray-900">{courierDisplayName || 'Manual'}</p>
                        {order.steadfastConsignmentId && (
                          <p className="text-xs text-gray-600">Steadfast Consignment ID: <span className="font-bold text-gray-900">{order.steadfastConsignmentId}</span></p>
                        )}
                        {order.carrybeeConsignmentId && (
                          <p className="text-xs text-gray-600">CarryBee Consignment ID: <span className="font-bold text-gray-900">{order.carrybeeConsignmentId}</span></p>
                        )}
                        {order.paperflyTrackingNumber && (
                          <p className="text-xs text-gray-600">Paperfly Tracking: <span className="font-bold text-gray-900">{order.paperflyTrackingNumber}</span></p>
                        )}
                      </div>
                    </div>
                  )}

                  {/* Exchange Courier Info */}
                  {sentToExchangeCourier && (
                    <div className="bg-amber-50 border border-amber-100 rounded-lg p-3">
                      <p className="text-xs font-bold text-amber-600 uppercase tracking-widest mb-2">Exchange Courier Info</p>
                      <div className="space-y-1">
                        <p className="text-sm font-semibold text-gray-900 capitalize">{order.exchangeCourier || 'Manual'}</p>
                        {order.exchangeSteadfastConsignmentId && (
                          <p className="text-xs text-gray-600">Steadfast Consignment ID: <span className="font-bold text-gray-900">{order.exchangeSteadfastConsignmentId}</span></p>
                        )}
                        {order.exchangeCarrybeeConsignmentId && (
                          <p className="text-xs text-gray-600">CarryBee Consignment ID: <span className="font-bold text-gray-900">{order.exchangeCarrybeeConsignmentId}</span></p>
                        )}
                        {order.exchangePaperflyTrackingNumber && (
                          <p className="text-xs text-gray-600">Paperfly Tracking: <span className="font-bold text-gray-900">{order.exchangePaperflyTrackingNumber}</span></p>
                        )}
                      </div>
                    </div>
                  )}

                  {/* Fraud Reports Link if available */}
                  {(activeFraudResult?.reports?.length ?? customer?.fraudCheckResult?.reports?.length ?? 0) > 0 && (
                    <button
                      type="button"
                      onClick={openFraudChecker}
                      className="w-full flex items-center justify-between p-3 rounded-lg border border-red-200 bg-red-50 text-red-700 hover:bg-red-100 transition-colors text-left font-semibold text-xs"
                    >
                      <div className="flex items-center gap-2">
                        <span className="inline-block w-2 h-2 rounded-full bg-red-600 animate-pulse"></span>
                        <span>View {(activeFraudResult?.reports?.length ?? customer?.fraudCheckResult?.reports?.length ?? 0)} fraud report{(activeFraudResult?.reports?.length ?? customer?.fraudCheckResult?.reports?.length ?? 0) > 1 ? 's' : ''}</span>
                      </div>
                      <span className="text-red-500 font-bold">&rarr;</span>
                    </button>
                  )}

                  {/* Courier History Button */}
                  {canUseFraudChecker && (
                    <>
                      <Button
                        type="button"
                        onClick={loadCourierHistory}
                        disabled={!canRunFraudChecker || courierHistoryMutation.isPending}
                        variant="ghost"
                        className="w-full justify-center rounded-lg border border-orange-100 bg-orange-50 text-orange-700 hover:bg-orange-100"
                        loading={courierHistoryMutation.isPending}
                      >
                        {courierHistoryMutation.isPending ? 'Loading Courier History...' : 'View Courier History'}
                      </Button>
                      {!isFraudCheckerConfigured ? (
                        <p className="text-xs text-amber-700 mt-2">Fraud Checker module is not available in your plan.</p>
                      ) : !isValidFraudPhone ? (
                        <p className="text-xs text-amber-700 mt-2">Enter a valid 11-digit phone number starting with 0 to view courier history.</p>
                      ) : null}
                    </>
                  )}
                  
                  {courierHistoryMutation.error ? (
                    <div className="rounded-2xl border border-red-200 bg-red-50 px-4 py-3 text-sm font-semibold text-red-600">
                      {courierHistoryMutation.error.message}
                    </div>
                  ) : null}

                  {/* Courier History Display */}
                  {activeFraudResult?.summary && (
                    <div className="border border-gray-200 rounded-lg p-3 space-y-2">
                      <p className="text-xs font-bold text-gray-600 uppercase tracking-widest">Courier Statistics</p>
                      <div className="grid grid-cols-3 gap-3 text-center">
                        <div>
                          <p className="text-lg font-black text-gray-900">{activeFraudResult.summary.totalParcel}</p>
                          <p className="text-xs text-gray-600 mt-1">Total Orders</p>
                        </div>
                        <div>
                          <p className="text-lg font-black text-emerald-600">{activeFraudResult.summary.successParcel}</p>
                          <p className="text-xs text-gray-600 mt-1">Delivered</p>
                        </div>
                        <div>
                          <p className="text-lg font-black text-red-600">{activeFraudResult.summary.cancelledParcel}</p>
                          <p className="text-xs text-gray-600 mt-1">Cancelled</p>
                        </div>
                      </div>
                    </div>
                  )}
                </div>
              )}
            </div>
          ) : null}



        </div>
      </div>

      {/* Activity Timeline Section */}
      <div className="space-y-4 sm:space-y-6">
        <div className="bg-white rounded-2xl border border-gray-100 shadow-lg overflow-hidden">
          <button
            type="button"
            className="w-full px-5 py-4 bg-gray-50 border-b flex justify-between items-center text-left"
            onClick={() => toggleSection('activity')}
            aria-expanded={isSectionExpanded('activity')}
          >
            <h3 className="text-sm font-black text-gray-900 uppercase tracking-widest">Activity Timeline</h3>
            <div className={`flex-shrink-0 text-gray-400 transition-transform duration-200 ${isSectionExpanded('activity') ? 'rotate-90' : ''}`}>
              {ICONS.ChevronRight}
            </div>
          </button>
          {isSectionExpanded('activity') && (
            <div className="p-5 space-y-4">
              {activityTimelineEntries.length > 0 ? (
                activityTimelineEntries.map((entry) => entry.children ? (
                  <div key={entry.key} className="border-b border-gray-100 pb-4 last:border-b-0 last:pb-0">
                    <button
                      type="button"
                      className="flex w-full items-center gap-3 rounded-xl text-left transition-colors hover:bg-gray-50"
                      onClick={() => toggleSection('activitySurvey')}
                      aria-expanded={isSectionExpanded('activitySurvey')}
                    >
                      <div className="flex h-8 w-8 flex-shrink-0 items-center justify-center rounded-full bg-blue-50 text-blue-700">
                        {entry.icon}
                      </div>
                      <div className="min-w-0 flex-1">
                        <p className="mb-1 text-[10px] font-black uppercase tracking-widest text-gray-500">{entry.label}</p>
                        <p className="text-xs font-medium leading-relaxed text-gray-700">{entry.text}</p>
                      </div>
                      <div className={`flex-shrink-0 text-gray-400 transition-transform duration-200 ${isSectionExpanded('activitySurvey') ? 'rotate-90' : ''}`}>
                        {ICONS.ChevronRight}
                      </div>
                    </button>
                    {isSectionExpanded('activitySurvey') && (
                      <div className="ml-4 mt-4 space-y-4 border-l-2 border-blue-100 pl-6">
                        {entry.children.map((child) => (
                          <div key={child.key} className="relative flex items-center gap-3">
                            <div className="flex h-7 w-7 flex-shrink-0 items-center justify-center rounded-full bg-gray-100 text-gray-600">
                              {child.icon}
                            </div>
                            <div className="min-w-0 flex-1">
                              <p className="mb-1 text-[10px] font-black uppercase tracking-widest text-gray-400">{child.label}</p>
                              <p className="text-xs font-medium leading-relaxed text-gray-700">{child.text}</p>
                            </div>
                          </div>
                        ))}
                      </div>
                    )}
                  </div>
                ) : (
                  <div key={entry.key} className="relative flex items-center gap-3 border-b border-gray-100 pb-4 last:border-b-0 last:pb-0">
                    <div className="flex-shrink-0">
                      <div className="flex h-8 w-8 items-center justify-center rounded-full bg-gray-100 text-gray-600">
                        {entry.icon}
                      </div>
                    </div>
                    <div className="min-w-0 flex-1">
                      <p className="mb-1 text-[10px] font-black uppercase tracking-widest text-gray-400">{entry.label}</p>
                      <p className="text-xs font-medium leading-relaxed text-gray-700">{entry.text}</p>
                    </div>
                  </div>
                ))
              ) : (
                <p className="text-xs text-gray-400 text-center py-4">No activity recorded yet</p>
              )}
            </div>
          )}
        </div>

        {/* Courier Tracking Section */}
        {canUseCourierAutomation && (
          <div className="bg-white rounded-2xl border border-gray-100 shadow-lg overflow-hidden">
            <button
              type="button"
              className="w-full px-5 py-4 bg-gray-50 border-b flex justify-between items-center text-left"
              onClick={() => toggleSection('tracking')}
              aria-expanded={isSectionExpanded('tracking')}
            >
              <h3 className="text-sm font-black text-gray-900 uppercase tracking-widest">Courier Tracking</h3>
              <div className={`flex-shrink-0 text-gray-400 transition-transform duration-200 ${isSectionExpanded('tracking') ? 'rotate-90' : ''}`}>
                {ICONS.ChevronRight}
              </div>
            </button>
            {isSectionExpanded('tracking') && (
              <div className="p-5 space-y-4">
                {courierTrackingEvents.length > 0 ? (
                  courierTrackingEvents.map((event) => (
                    <div key={`${event.eventAt || ''}-${event.receivedAt}`} className="relative flex items-center gap-3 border-b border-gray-100 pb-4 last:border-b-0 last:pb-0">
                      <div className="flex-shrink-0">
                        <div className="flex h-8 w-8 items-center justify-center rounded-full bg-blue-50 text-blue-700">
                          {ICONS.Courier}
                        </div>
                      </div>
                      <div className="min-w-0 flex-1">
                        <p className="mb-1 text-[10px] font-black uppercase tracking-widest text-gray-400">
                          {event.eventAt
                            ? formatCourierWebhookTime(event.eventAt)
                            : formatDateTime(event.receivedAt)}
                        </p>
                        <p className="text-xs font-medium leading-relaxed text-gray-700">{event.trackingMessage}</p>
                      </div>
                    </div>
                  ))
                ) : (
                  <p className="text-xs text-gray-400 text-center py-4">No courier tracking updates yet</p>
                )}
              </div>
            )}
          </div>
        )}
      </div>

      <OrderCompletionModal
        isOpen={showCompletionModal}
        onClose={() => { setShowCompletionModal(false); setCompletionExpenseOnly(false); }}
        onSubmit={handleCompletePickedOrder}
        order={order}
        form={completionForm}
        setForm={setCompletionForm}
        isLoading={completePickedOrderMutation.isPending || addCourierCompletionExpenseMutation.isPending || confirmPartialDeliveryMutation.isPending}
        allowDeliveredOutcome={completionExpenseOnly ? completionForm.outcome === 'Delivered' : canMarkCurrentOrderCompleted}
        allowReturnedOutcome={completionExpenseOnly ? completionForm.outcome === 'Returned' : canMarkCurrentOrderReturned}
        allowRefund={canRecordCurrentOrderRefund}
        allowPartialDeliveryOutcome={!!order && (order.status === OrderStatus.PARTIALLY_DELIVERED || order.status === OrderStatus.PENDING_PARTIAL) && order.partialDeliveryActionRequired && (canMarkCurrentOrderCompleted || canMarkCurrentOrderReturned)}
        onSubmitPartialDelivery={handleConfirmPartialDelivery}
        partialDeliveryLoading={confirmPartialDeliveryMutation.isPending}
        expenseOnly={completionExpenseOnly}
        expenseOnlyStatusLabel={
          completionExpenseOnly && order
            ? order.status === 'Cancelled' ? 'Cancelled'
              : order.status === 'Exchange delivered' ? 'Exchange delivered'
              : order.status === 'Exchange returned' ? 'Exchange returned'
              : order.status === 'Exchange cancelled' ? 'Exchange cancelled'
              : order.status === 'Completed' ? 'Delivered'
              : order.status === 'Returned' ? 'Returned'
              : undefined
            : undefined
        }
      />

      <CommonPaymentModal
        isOpen={showPaymentModal}
        onClose={() => setShowPaymentModal(false)}
        onSubmit={handleAddPayment}
        accounts={accounts}
        paymentForm={paymentForm}
        setPaymentForm={setPaymentForm}
        paymentMethods={paymentMethods}
        isLoading={updateMutation.isPending}
        title="Add Payment"
        buttonText="Save Payment"
        hideDateTime
      />

      <CommonPaymentModal
        isOpen={showRefundModal}
        onClose={() => setShowRefundModal(false)}
        onSubmit={handleRefund}
        accounts={accounts}
        paymentForm={refundForm}
        setPaymentForm={setRefundForm}
        paymentMethods={paymentMethods}
        isLoading={updateMutation.isPending}
        title="Issue Refund"
        buttonText="Save Refund"
        hideDateTime
      />

      <Modal
        isOpen={showOnHoldModal}
        onClose={() => { if (!updateMutation.isPending) setShowOnHoldModal(false); }}
        title="Move Order to On Hold"
        size="sm"
        footer={(
          <div className="flex w-full gap-2">
            <Button variant="ghost" className="flex-1" disabled={updateMutation.isPending} onClick={() => setShowOnHoldModal(false)}>Cancel</Button>
            <Button className="flex-1" loading={updateMutation.isPending} onClick={() => { void confirmMoveToOnHold(); }}>
              Confirm On Hold
            </Button>
          </div>
        )}
      >
        <div className="space-y-3">
          <p className="text-sm text-gray-600">Add an optional note about why this order is on hold.</p>
          <label className="block space-y-1.5 text-sm font-semibold text-gray-700" htmlFor="on-hold-note">
            Note <span className="font-normal text-gray-400">(optional)</span>
            <textarea
              id="on-hold-note"
              value={onHoldNote}
              onChange={(event) => setOnHoldNote(event.target.value)}
              maxLength={1000}
              rows={4}
              placeholder="Add context for the team..."
              className="w-full resize-y rounded-xl border border-gray-200 bg-white px-3 py-3 text-sm font-normal outline-none focus:border-amber-400 focus:ring-2 focus:ring-amber-100"
            />
          </label>
        </div>
      </Modal>

      <Modal
        isOpen={isCollageViewerOpen && collageImages.length > 0}
        onClose={() => setIsCollageViewerOpen(false)}
        title={`Collage ${activeCollageIndex + 1} of ${collageImages.length}`}
        containerClassName="!w-fit !max-w-[calc(100vw-2rem)] !overflow-hidden"
        contentClassName="!max-h-none !overflow-hidden !p-3"
      >
        <div className="relative flex items-center justify-center">
          <img
            src={collageImages[activeCollageIndex]}
            alt={`Order collage ${activeCollageIndex + 1}`}
            className="block h-auto w-auto max-h-[72vh] max-w-[85vw] object-contain"
          />
          {collageImages.length > 1 && (
            <>
              <button
                type="button"
                aria-label="Previous collage"
                onClick={() => setActiveCollageIndex((index) => (index - 1 + collageImages.length) % collageImages.length)}
                className="absolute left-2 top-1/2 -translate-y-1/2 rounded-full bg-black/60 p-2 text-white shadow-lg transition hover:bg-black/80"
              >
                <ChevronLeft size={22} />
              </button>
              <button
                type="button"
                aria-label="Next collage"
                onClick={() => setActiveCollageIndex((index) => (index + 1) % collageImages.length)}
                className="absolute right-2 top-1/2 -translate-y-1/2 rounded-full bg-black/60 p-2 text-white shadow-lg transition hover:bg-black/80"
              >
                <ChevronRight size={22} />
              </button>
            </>
          )}
        </div>
      </Modal>

      {isSofaCover && (pendingStatusTransition?.action === 'process' || pendingStatusTransition?.action === 'ready' || requiresDeliveryShippingExpenseSelection) ? (
        <Modal
          isOpen={showStatusTransitionModal}
          onClose={handleCancelStatusTransition}
          title={transitionModalTitle}
          size="sm"
          footer={(
            <div className="flex w-full flex-col gap-2">
              {pendingStatusTransition?.action === 'process' && showOrderCollages && order.collageUrls?.some(Boolean) && (
                <Button
                  type="button"
                  variant="outline"
                  icon={ICONS.Print}
                  className="w-full justify-center"
                  onClick={openPrintCollagePage}
                >
                  Print Collage
                </Button>
              )}
              <div className="flex w-full gap-2">
                <Button variant="ghost" className="flex-1" disabled={updateMutation.isPending} onClick={handleCancelStatusTransition}>Cancel</Button>
                <Button
                  className="flex-1"
                  loading={updateMutation.isPending}
                  disabled={updateMutation.isPending || (pendingStatusTransition?.action === 'ready' && (unitsLoading || productQueries.some((query) => query.isPending) || readyFabricRows.length === 0))}
                  onClick={() => { void handleConfirmStatusTransition(); }}
                >
                  {transitionModalConfirmText}
                </Button>
              </div>
            </div>
          )}
        >
          {pendingStatusTransition?.action === 'ready' ? (
            <div className="space-y-4">
              <p className="text-sm text-gray-600">Enter the stock used for each fabric in this invoice.</p>
              {unitsLoading || productQueries.some((query) => query.isPending) ? (
                <p className="text-sm text-gray-500">Loading fabric units...</p>
              ) : readyFabricRows.length === 0 ? (
                <p className="text-sm text-red-600">This order has no fabric lines to deduct stock from.</p>
              ) : (
                <div className="max-h-80 space-y-3 overflow-y-auto pr-1">
                  {readyFabricRows.map(({ item, inputKey, product, unit, isFraction }) => (
                    <label key={inputKey} className="block space-y-1.5 text-sm font-semibold text-gray-700">
                      <span className="flex items-center justify-between gap-3">
                        <span className="truncate">{product?.name || item.productName}</span>
                        <span className="shrink-0 text-xs font-medium text-gray-500">{unit?.name || 'Unit not set'}</span>
                      </span>
                      <input
                        type="number"
                        min="0"
                        step={isFraction ? '0.001' : '1'}
                        inputMode={isFraction ? 'decimal' : 'numeric'}
                        value={fabricStockInputs[inputKey] ?? ''}
                        onChange={(event) => setFabricStockInputs((current) => ({ ...current, [inputKey]: event.target.value }))}
                        className="w-full rounded-xl border border-gray-200 bg-white px-3 py-3 text-sm outline-none focus:border-blue-400 focus:ring-2 focus:ring-blue-100"
                        required
                      />
                    </label>
                  ))}
                </div>
              )}
            </div>
          ) : requiresDeliveryShippingExpenseSelection ? (
            <div className="space-y-4">
              <p className="text-sm text-gray-600">
                Select where to deduct the {formatCurrency(order.deliveryPersonShippingCost || 0)} {isRepairPickupTransition ? 'repair pickup' : 'delivery'} shipping cost before marking it as picked.
              </p>
              <label className="block space-y-1.5 text-sm font-semibold text-gray-700">
                Account <span className="text-red-500">*</span>
                <select
                  value={selectedShippingAccountId}
                  onChange={(event) => setPickedShippingAccountId(event.target.value)}
                  className="w-full rounded-xl border border-gray-200 bg-white px-3 py-3 text-sm outline-none focus:border-blue-400 focus:ring-2 focus:ring-blue-100"
                  required
                >
                  <option value="">Select account</option>
                  {accounts.map((account) => <option key={account.id} value={account.id}>{account.name} · {formatCurrency(account.currentBalance)}</option>)}
                </select>
              </label>
              <label className="block space-y-1.5 text-sm font-semibold text-gray-700">
                Expense category <span className="text-red-500">*</span>
                <select
                  value={selectedShippingCategoryId}
                  onChange={(event) => setPickedShippingCategoryId(event.target.value)}
                  className="w-full rounded-xl border border-gray-200 bg-white px-3 py-3 text-sm outline-none focus:border-blue-400 focus:ring-2 focus:ring-blue-100"
                  required
                >
                  <option value="">Select expense category</option>
                  {expenseCategories.map((category) => <option key={category.id} value={category.id}>{category.name}</option>)}
                </select>
              </label>
            </div>
          ) : (
            <p className="text-sm text-gray-600">{transitionModalBodyMessage || 'Confirm this status change.'}</p>
          )}
        </Modal>
      ) : (
        <Dialog
          isOpen={showStatusTransitionModal}
          onClose={handleCancelStatusTransition}
          onConfirm={handleConfirmStatusTransition}
          title={transitionModalTitle}
          message={transitionModalBodyMessage || 'Confirm this status change.'}
          confirmText={transitionModalConfirmText}
          cancelText="Cancel"
          variant={transitionModalVariant}
        />
      )}

      <Dialog
        isOpen={showDeleteOrderConfirmation}
        onClose={() => setShowDeleteOrderConfirmation(false)}
        onConfirm={async () => {
          await confirmDeleteOrder();
          setShowDeleteOrderConfirmation(false);
        }}
        title="Delete Order"
        message="Move this order to the recycle bin? You can restore it later."
        confirmText="Delete"
        cancelText="Cancel"
        variant="danger"
      />

      {showCourierSelectionModal && (
        <div className="fixed inset-0 z-50 flex items-center justify-center p-4">
          <div className="fixed inset-0 bg-black/40" onClick={closeCourierSelectionModal} />
          <div className="relative w-full max-w-lg rounded-3xl bg-white shadow-2xl overflow-hidden animate-in fade-in scale-in-100 duration-300 max-h-[90vh] overflow-y-auto">
            <div className="flex items-center justify-between p-6 border-b border-gray-200">
              <div>
                <h2 className="text-xl font-bold text-gray-900">Assign Courier</h2>
                <p className="text-sm text-gray-500">Choose a courier service or assign manually.</p>
              </div>
              <button onClick={closeCourierSelectionModal} className="text-gray-400 hover:text-gray-600 text-3xl leading-none flex-shrink-0">×</button>
            </div>
            
            {/* Courier History Section */}
            {activeFraudResult && (
              <div className="border-b border-gray-100 p-6 bg-gray-50">
                <h3 className="text-sm font-bold text-gray-700 uppercase tracking-widest mb-4">Customer Courier History</h3>
                <div className="grid grid-cols-3 gap-4 text-center">
                  <div>
                    <p className="text-2xl font-black text-gray-900">{activeFraudResult.summary?.totalParcel || 0}</p>
                    <p className="text-xs text-gray-500 font-medium mt-1">Total Orders</p>
                  </div>
                  <div>
                    <p className="text-2xl font-black text-emerald-600">{activeFraudResult.summary?.successParcel || 0}</p>
                    <p className="text-xs text-gray-500 font-medium mt-1">Delivered</p>
                  </div>
                  <div>
                    <p className="text-2xl font-black text-red-600">{activeFraudResult.summary?.cancelledParcel || 0}</p>
                    <p className="text-xs text-gray-500 font-medium mt-1">Cancelled</p>
                  </div>
                </div>
              </div>
            )}
            
            <div className="space-y-4 p-6">
              {canUseSteadfast && (isSofaCover || isCourierConfigured('steadfast')) && (
                <Button
                  type="button"
                  onClick={() => handleSelectCourierOption('steadfast')}
                  variant="ghost"
                  size="md"
                  className="w-full justify-start gap-3 rounded-2xl border border-gray-200 bg-slate-50 px-5 py-4 text-left text-sm font-semibold text-slate-900 hover:bg-slate-100"
                >
                  <img src="/uploads/steadfast.png" alt="Steadfast" className="h-6 w-6 rounded-full" />
                  <span>Steadfast</span>
                </Button>
              )}
              {canUseCarryBee && (isSofaCover || isCourierConfigured('carrybee')) && (
                <Button
                  type="button"
                  onClick={() => handleSelectCourierOption('carrybee')}
                  variant="ghost"
                  size="md"
                  className="w-full justify-start gap-3 rounded-2xl border border-gray-200 bg-slate-50 px-5 py-4 text-left text-sm font-semibold text-slate-900 hover:bg-slate-100"
                >
                  <img src="/uploads/carrybee.png" alt="CarryBee" className="h-6 w-6 rounded-full" />
                  <span>CarryBee</span>
                </Button>
              )}
              {canUsePaperfly && (isSofaCover || isCourierConfigured('paperfly')) && (
                <Button
                  type="button"
                  onClick={() => handleSelectCourierOption('paperfly')}
                  variant="ghost"
                  size="md"
                  className="w-full justify-start gap-3 rounded-2xl border border-gray-200 bg-slate-50 px-5 py-4 text-left text-sm font-semibold text-slate-900 hover:bg-slate-100"
                >
                  <img src="/uploads/paperfly.png" alt="Paperfly" className="h-6 w-6 rounded-full" />
                  <span>Paperfly</span>
                </Button>
              )}
              {canUsePathao && (isSofaCover || isCourierConfigured('pathao')) && (
                <Button
                  type="button"
                  onClick={() => handleSelectCourierOption('pathao')}
                  variant="ghost"
                  size="md"
                  className="w-full justify-start gap-3 rounded-2xl border border-gray-200 bg-slate-50 px-5 py-4 text-left text-sm font-semibold text-slate-900 hover:bg-slate-100"
                >
                  <img src="/uploads/pathao.png" alt="Pathao" className="h-6 w-6 rounded-full" />
                  <span>Pathao</span>
                </Button>
              )}
              <Button
                type="button"
                onClick={() => handleSelectCourierOption('manual')}
                variant="ghost"
                size="md"
                className="w-full justify-start gap-3 rounded-2xl border border-gray-200 bg-white px-5 py-4 text-left text-sm font-semibold text-slate-900 hover:bg-gray-50"
              >
                <span className="inline-flex h-6 w-6 items-center justify-center rounded-full bg-slate-100 text-slate-600">+</span>
                <span>Other / Manual courier assignment</span>
              </Button>
            </div>
          </div>
        </div>
      )}

      {showManualCourierModal && (
        <div className="fixed inset-0 z-50 flex items-center justify-center p-4">
          <div className="fixed inset-0 bg-black/40" onClick={() => { setShowManualCourierModal(false); setIsRepairCourierAssignment(false); setIsEditingManualCourier(false); }} />
          <div className="relative w-full max-w-2xl rounded-3xl bg-white shadow-2xl overflow-hidden animate-in fade-in scale-in-100 duration-300">
            <div className="flex items-center justify-between p-6 border-b border-gray-200">
              <div>
                <h2 className="text-xl font-bold text-gray-900">{isEditingManualCourier ? (isRepairCourierAssignment ? 'Edit Repair Delivery Person' : 'Edit Delivery Person') : isRepairCourierAssignment ? 'Assign Repair Delivery Person' : isSofaCover ? 'Assign Delivery Person' : 'Manual Courier Assignment'}</h2>
                <p className="text-sm text-gray-500">{isSofaCover ? translateInventoryText(`${isEditingManualCourier ? 'Update' : 'Choose'} ${isRepairCourierAssignment ? 'who will pick up the item for repair' : 'the delivery person'} and enter the shipping cost.`) : 'Add a note and assign the order to a courier manually.'}</p>
              </div>
              <button onClick={() => { setShowManualCourierModal(false); setIsRepairCourierAssignment(false); setIsEditingManualCourier(false); }} className="text-gray-400 hover:text-gray-600 text-3xl leading-none">×</button>
            </div>
            <div className="p-6 space-y-4">
              {isSofaCover ? (
                <>
                  <label className="block space-y-2 text-sm font-semibold text-gray-700">
                    Delivery person <span className="text-red-500">*</span>
                    <select value={manualDeliveryPersonId} onChange={(event) => setManualDeliveryPersonId(event.target.value)} required className="w-full rounded-xl border border-gray-200 bg-white px-3 py-3 text-sm outline-none focus:border-blue-400 focus:ring-2 focus:ring-blue-100">
                      <option value="">Select delivery person</option>
                      {deliveryPersons.map((person) => <option key={person.id} value={person.id}>{person.name} · {person.phone}</option>)}
                    </select>
                    {deliveryPersons.length === 0 && (
                      <span className="block text-xs font-medium text-amber-700">
                        No delivery persons are available. <button type="button" onClick={() => { setShowManualCourierModal(false); navigate('/delivery-persons'); }} className="font-bold underline">Manage delivery persons</button>
                      </span>
                    )}
                  </label>
                  <label className="block space-y-2 text-sm font-semibold text-gray-700">
                    Shipping cost <span className="text-red-500">*</span>
                    <input type="number" min="0" step="0.01" inputMode="decimal" value={manualShippingCost} onChange={(event) => setManualShippingCost(event.target.value)} required className="w-full rounded-xl border border-gray-200 bg-white px-3 py-3 text-sm outline-none focus:border-blue-400 focus:ring-2 focus:ring-blue-100" />
                  </label>
                </>
              ) : (
                <>
                  <label className="block text-sm font-semibold text-gray-700">Courier assignment details <span className="text-gray-400 font-normal">(optional)</span></label>
                  <textarea
                    value={manualCourierNote}
                    onChange={(e) => setManualCourierNote(e.target.value)}
                    rows={5}
                    className="w-full rounded-2xl border border-gray-200 bg-gray-50 px-4 py-3 text-sm text-gray-900 outline-none focus:border-blue-300 focus:ring-2 focus:ring-blue-100"
                    placeholder="Enter courier name, pickup instructions, or booking reference"
                  />
                </>
              )}
              <div className="flex flex-col gap-3 sm:flex-row sm:justify-end">
                <Button
                  type="button"
                  onClick={() => { setShowManualCourierModal(false); setIsRepairCourierAssignment(false); setIsEditingManualCourier(false); }}
                  variant="ghost"
                  className="w-full sm:w-auto"
                >
                  Cancel
                </Button>
                <Button
                  type="button"
                  onClick={handleAssignManualCourier}
                  variant="primary"
                  className="w-full sm:w-auto"
                  loading={isAssigningManualCourier}
                  disabled={isAssigningManualCourier || (isSofaCover && (!manualDeliveryPersonId || manualShippingCost === ''))}
                >
                  {isAssigningManualCourier ? (isEditingManualCourier ? 'Saving...' : 'Assigning...') : isEditingManualCourier ? 'Save Changes' : isSofaCover ? 'Assign Delivery Person' : 'Assign Courier'}
                </Button>
              </div>
            </div>
          </div>
        </div>
      )}

      {canUseCourierAutomation && (
        <>
          <SteadfastModal
            isOpen={showSteadfast}
            onClose={() => { setShowSteadfast(false); setIsExchangeConsignment(false); }}
            order={order}
            customer={customer}
            isExchangeConsignment={isExchangeConsignment}
          />
          <CarryBeeModal
            isOpen={showCarryBee}
            onClose={() => { setShowCarryBee(false); setIsExchangeConsignment(false); }}
            order={order}
            customer={customer}
            isExchangeConsignment={isExchangeConsignment}
          />
          <PaperflyModal
            isOpen={showPaperfly}
            onClose={() => { setShowPaperfly(false); setIsExchangeConsignment(false); }}
            order={order}
            customer={customer}
            isExchangeConsignment={isExchangeConsignment}
          />
          <PathaoModal
            isOpen={showPathao}
            onClose={() => { setShowPathao(false); setIsExchangeConsignment(false); }}
            order={order}
            customer={customer}
            isExchangeConsignment={isExchangeConsignment}
          />
        </>
      )}
      {canUseFraudChecker && (
        <FraudCheckModal
          isOpen={showFraudCheckModal}
          onClose={() => setShowFraudCheckModal(false)}
          phone={orderPhone}
          customerName={customer?.name || order.customerName || ''}
          result={activeFraudResult}
          checkedAt={customer?.fraudCheckedAt}
        />
      )}

      <OrderReturnExchangeModal
        isOpen={showReturnExchangeModal}
        onClose={() => setShowReturnExchangeModal(false)}
        onSubmit={handleProcessReturnExchange}
        order={order}
        isLoading={processReturnExchangeMutation.isPending}
      />
    </div>
  );
};

export default OrderDetails;

