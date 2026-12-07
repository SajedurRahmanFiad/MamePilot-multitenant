import type {
  AppCapabilityKey,
  DashboardConfiguration,
  DashboardItemSetting,
  DashboardSettings,
  OrderKpiTimeBasis,
} from '../types';

export const ADMIN_DEFAULT_DASHBOARD_ID = 'admin-default';
export const EMPLOYEE_DEFAULT_DASHBOARD_ID = 'employee-default';

export type DashboardDataScope = 'admin' | 'employee';

export interface OrderKpiTimeBasisOption {
  value: OrderKpiTimeBasis;
  label: string;
  description: string;
}

export const ORDER_KPI_TIME_BASIS_OPTIONS: OrderKpiTimeBasisOption[] = [
  {
    value: 'created_at',
    label: 'By order creation',
    description: 'Order KPI cards count orders created within the selected period.',
  },
  {
    value: 'status_at',
    label: 'By status action',
    description: 'Order KPI cards count orders whose status action (delivered, picked, paid, and so on) happened within the selected period.',
  },
];

export const DEFAULT_ORDER_KPI_TIME_BASIS: OrderKpiTimeBasis = 'created_at';

export interface DashboardItemDefinition {
  key: string;
  label: string;
  description: string;
  scope: DashboardDataScope;
  defaultFor: Array<'admin' | 'employee'>;
  requiredCapabilities?: AppCapabilityKey[];
  requiredSubCapabilities?: string[];
  width?: 'full' | 'half' | 'twoThirds' | 'oneThird';
}

export const DASHBOARD_KPI_DEFINITIONS: DashboardItemDefinition[] = [
  { key: 'admin.totalSales', label: 'Total Sales', description: 'Sales value for the selected date range.', scope: 'admin', defaultFor: ['admin'] },
  { key: 'admin.totalPurchases', label: 'Total Purchases', description: 'Purchase value for the selected date range.', scope: 'admin', defaultFor: ['admin'], requiredCapabilities: ['purchases'] },
  { key: 'admin.otherExpenses', label: 'Other Expenses', description: 'Non-purchase expenses for the selected date range.', scope: 'admin', defaultFor: ['admin'], requiredCapabilities: ['banking'] },
  { key: 'admin.totalProfit', label: 'Total Profit', description: 'Sales minus purchases and other expenses.', scope: 'admin', defaultFor: ['admin'], requiredCapabilities: ['purchases', 'banking'] },
  { key: 'admin.totalOrders', label: 'Total Orders', description: 'All orders and their total value.', scope: 'admin', defaultFor: ['admin'] },
  { key: 'admin.draftOrders', label: 'Draft Orders', description: 'Orders waiting as drafts.', scope: 'admin', defaultFor: [] },
  { key: 'admin.onHoldOrders', label: 'On Hold Orders', description: 'Orders deliberately placed on hold.', scope: 'admin', defaultFor: [] },
  { key: 'admin.processingOrders', label: 'Processing Orders', description: 'Orders currently being processed.', scope: 'admin', defaultFor: [] },
  { key: 'admin.courierAssignedOrders', label: 'Courier Assigned Orders', description: 'Orders currently assigned to a courier.', scope: 'admin', defaultFor: [] },
  { key: 'admin.pickedOrders', label: 'Picked Orders', description: 'Orders picked by a courier.', scope: 'admin', defaultFor: [] },
  { key: 'admin.deliveredOrders', label: 'Delivered Orders', description: 'Completed and delivered orders.', scope: 'admin', defaultFor: [] },
  { key: 'admin.partiallyDeliveredOrders', label: 'Partially Delivered Orders', description: 'Orders in a partial delivery state.', scope: 'admin', defaultFor: [] },
  { key: 'admin.exchangedOrders', label: 'Exchanged Orders', description: 'Orders in any exchange workflow status.', scope: 'admin', defaultFor: [] },
  { key: 'admin.exchangeProcessingOrders', label: 'Exchange Processing Orders', description: 'Orders whose exchange is being processed.', scope: 'admin', defaultFor: [] },
  { key: 'admin.exchangePickedOrders', label: 'Exchange Picked Orders', description: 'Exchange orders picked by a courier.', scope: 'admin', defaultFor: [] },
  { key: 'admin.exchangeDeliveredOrders', label: 'Exchange Delivered Orders', description: 'Successfully delivered exchange orders.', scope: 'admin', defaultFor: [] },
  { key: 'admin.exchangeReturnedOrders', label: 'Exchange Returned Orders', description: 'Exchange orders returned by the courier.', scope: 'admin', defaultFor: [] },
  { key: 'admin.exchangeCancelledOrders', label: 'Exchange Cancelled Orders', description: 'Cancelled exchange orders.', scope: 'admin', defaultFor: [] },
  { key: 'admin.returnedOrders', label: 'Returned Orders', description: 'Returned orders and their total value.', scope: 'admin', defaultFor: [] },
  { key: 'admin.cancelledOrders', label: 'Cancelled Orders', description: 'Cancelled orders and their total value.', scope: 'admin', defaultFor: [] },
  { key: 'admin.paidOrders', label: 'Paid Orders', description: 'Orders whose settlement is fully paid.', scope: 'admin', defaultFor: [] },
  { key: 'admin.partiallyPaidOrders', label: 'Partially Paid Orders', description: 'Orders with a partial payment.', scope: 'admin', defaultFor: [] },
  { key: 'admin.unpaidOrders', label: 'Unpaid Orders', description: 'Orders without a payment.', scope: 'admin', defaultFor: [] },
  { key: 'admin.overpaidOrders', label: 'Overpaid Orders', description: 'Orders paid above their settlement total.', scope: 'admin', defaultFor: [] },
  { key: 'admin.refundedOrders', label: 'Refunded Orders', description: 'Orders whose payment was refunded.', scope: 'admin', defaultFor: [] },
  { key: 'employee.allTimeOrders', label: 'All-time Orders', description: 'Every order created by the signed-in user.', scope: 'employee', defaultFor: ['employee'] },
  { key: 'employee.createdToday', label: 'Created Today', description: 'Orders created by the signed-in user today.', scope: 'employee', defaultFor: ['employee'] },
  { key: 'employee.activeOrders', label: 'Active in This View', description: 'On hold, processing, and picked orders.', scope: 'employee', defaultFor: ['employee'] },
  { key: 'employee.availableBalance', label: 'Available Balance', description: 'The signed-in employee wallet balance.', scope: 'employee', defaultFor: ['employee'], requiredCapabilities: ['human_resources'], requiredSubCapabilities: ['payroll'] },
];

export const DASHBOARD_WIDGET_DEFINITIONS: DashboardItemDefinition[] = [
  { key: 'admin.orderProgress', label: 'Order progress', description: 'Order counts through the fulfillment stages, with returned and cancelled orders shown separately.', scope: 'admin', defaultFor: ['admin'], width: 'full' },
  { key: 'admin.lowStockProducts', label: 'Low stock alert', description: 'The five products with the lowest stock at or below the configured threshold.', scope: 'admin', defaultFor: ['admin'], requiredCapabilities: ['inventory'], width: 'half' },
  { key: 'admin.actionRequired', label: 'Action Required', description: 'Orders awaiting partial delivery confirmation with courier-reported COD amounts.', scope: 'admin', defaultFor: ['admin'], width: 'half' },
  { key: 'admin.cashFlow', label: 'Cash Flow', description: 'Monthly income, expense, and profit chart.', scope: 'admin', defaultFor: ['admin'], requiredCapabilities: ['banking'], width: 'full' },
  { key: 'admin.topSoldProducts', label: 'Top 5 Sold Items', description: 'Best-selling items by quantity.', scope: 'admin', defaultFor: ['admin'], width: 'half' },
  { key: 'admin.topCustomers', label: 'Top 5 Customers', description: 'Highest-value customers by completed sales.', scope: 'admin', defaultFor: ['admin'], width: 'half' },
  { key: 'admin.profitLoss', label: 'Profit & Loss Summary', description: 'Income, expense, and net profit summary.', scope: 'admin', defaultFor: ['admin'], requiredCapabilities: ['purchases', 'banking'], width: 'half' },
  { key: 'admin.expensesByCategory', label: 'Expenses by Category', description: 'Expense distribution chart by category.', scope: 'admin', defaultFor: ['admin'], requiredCapabilities: ['purchases', 'banking'], width: 'half' },
  { key: 'admin.topSoldBatches', label: 'Top 5 Sold Batches', description: 'Best-selling batches by quantity.', scope: 'admin', defaultFor: ['admin'], requiredSubCapabilities: ['batch_management'], width: 'half' },
  { key: 'employee.ordersByStatus', label: 'My Orders by Status', description: 'Clickable status breakdown for the signed-in user.', scope: 'employee', defaultFor: ['employee'], width: 'twoThirds' },
  { key: 'employee.performanceOverview', label: 'Performance Overview', description: 'Completion, active workflow, exception, and daily indicators.', scope: 'employee', defaultFor: ['employee'], width: 'oneThird' },
  { key: 'employee.orderActivity', label: 'Order Activity', description: 'Team ranking and the signed-in employee position.', scope: 'employee', defaultFor: ['employee'], width: 'full' },
];

const LEGACY_ADMIN_DEFAULT_WIDGET_ORDERS = [
  [
    'admin.cashFlow',
    'admin.topSoldProducts',
    'admin.topSoldBatches',
    'admin.lowStockProducts',
    'admin.topCustomers',
    'admin.profitLoss',
    'admin.expensesByCategory',
    'admin.actionRequired',
  ],
  [
    'admin.cashFlow',
    'admin.lowStockProducts',
    'admin.actionRequired',
    'admin.topSoldProducts',
    'admin.topCustomers',
    'admin.profitLoss',
    'admin.expensesByCategory',
    'admin.topSoldBatches',
  ],
  [
    'admin.lowStockProducts',
    'admin.actionRequired',
    'admin.cashFlow',
    'admin.topSoldProducts',
    'admin.topCustomers',
    'admin.profitLoss',
    'admin.expensesByCategory',
    'admin.topSoldBatches',
  ],
];

const LEGACY_ADMIN_DEFAULT_ORDER_KPI_KEYS = new Set([
  'admin.draftOrders',
  'admin.processingOrders',
  'admin.pickedOrders',
  'admin.deliveredOrders',
  'admin.cancelledOrders',
]);

const normalizeItemSettings = (
  raw: DashboardItemSetting[] | undefined,
  definitions: DashboardItemDefinition[],
  systemKey?: 'admin' | 'employee' | null,
): DashboardItemSetting[] => {
  const definitionKeys = new Set(definitions.map((definition) => definition.key));
  const seen = new Set<string>();
  const normalized: DashboardItemSetting[] = [];

  for (const item of raw || []) {
    const key = String(item?.key || '');
    if (!definitionKeys.has(key) || seen.has(key)) continue;
    seen.add(key);
    const entry: DashboardItemSetting = { key, enabled: Boolean(item.enabled) };
    if (item.widthPercent != null && typeof item.widthPercent === 'number') {
      entry.widthPercent = item.widthPercent;
    }
    normalized.push(entry);
  }

  for (const definition of definitions) {
    if (seen.has(definition.key)) continue;
    normalized.push({
      key: definition.key,
      enabled: Boolean(systemKey && definition.defaultFor.includes(systemKey)),
    });
  }

  return normalized;
};

const normalizeLegacyAdminDefaultKpis = (
  kpis: DashboardItemSetting[],
  definitions: DashboardItemDefinition[],
): DashboardItemSetting[] => {
  const definitionByKey = new Map(definitions.map((definition) => [definition.key, definition]));
  const isLegacyDefault = kpis.length === definitions.length && kpis.every((item) => {
    const definition = definitionByKey.get(item.key);
    return definition !== undefined
      && item.widthPercent == null
      && item.enabled === (definition.defaultFor.includes('admin') || LEGACY_ADMIN_DEFAULT_ORDER_KPI_KEYS.has(item.key));
  });
  if (!isLegacyDefault) return kpis;

  return kpis.map((item) => ({
    ...item,
    enabled: definitionByKey.get(item.key)?.defaultFor.includes('admin') ?? false,
  }));
};

const normalizeLegacyAdminDefaultWidgetOrder = (
  widgets: DashboardItemSetting[],
  definitions: DashboardItemDefinition[],
): DashboardItemSetting[] => {
  const definitionByKey = new Map(definitions.map((definition) => [definition.key, definition]));
  const isUncustomizedDefault = widgets.length === definitions.length && widgets.every((item) => {
    const definition = definitionByKey.get(item.key);
    return definition !== undefined
      && item.widthPercent == null
      && item.enabled === definition.defaultFor.includes('admin');
  });
  const enabledAdminOrder = widgets
    .filter((item) => item.enabled
      && item.key !== 'admin.orderProgress'
      && definitionByKey.get(item.key)?.scope === 'admin')
    .map((item) => item.key);
  const isLegacyOrder = LEGACY_ADMIN_DEFAULT_WIDGET_ORDERS.some((legacyOrder) =>
    enabledAdminOrder.length === legacyOrder.length
      && enabledAdminOrder.every((key, index) => key === legacyOrder[index]));
  if (!isUncustomizedDefault || !isLegacyOrder) {
    return widgets;
  }

  const orderByKey = new Map(definitions.map((definition, index) => [definition.key, index]));
  return [...widgets].sort((left, right) => (orderByKey.get(left.key) ?? 0) - (orderByKey.get(right.key) ?? 0));
};

export const createDefaultDashboard = (systemKey: 'admin' | 'employee'): DashboardConfiguration => ({
  id: systemKey === 'admin' ? ADMIN_DEFAULT_DASHBOARD_ID : EMPLOYEE_DEFAULT_DASHBOARD_ID,
  name: systemKey === 'admin' ? 'Admin Dashboard (Default)' : 'Employee Dashboard (Default)',
  isSystem: true,
  systemKey,
  kpiCards: normalizeItemSettings([], DASHBOARD_KPI_DEFINITIONS, systemKey),
  widgets: normalizeItemSettings([], DASHBOARD_WIDGET_DEFINITIONS, systemKey),
  orderKpiTimeBasis: DEFAULT_ORDER_KPI_TIME_BASIS,
  createdAt: null,
  updatedAt: null,
});

export const normalizeOrderKpiTimeBasis = (value: unknown): OrderKpiTimeBasis =>
  value === 'status_at' ? 'status_at' : DEFAULT_ORDER_KPI_TIME_BASIS;

export const normalizeDashboardConfiguration = (value: Partial<DashboardConfiguration>): DashboardConfiguration => {
  const systemKey = value.systemKey === 'admin' || value.id === ADMIN_DEFAULT_DASHBOARD_ID
    ? 'admin'
    : value.systemKey === 'employee' || value.id === EMPLOYEE_DEFAULT_DASHBOARD_ID
      ? 'employee'
      : null;
  const widgets = normalizeItemSettings(value.widgets, DASHBOARD_WIDGET_DEFINITIONS, systemKey);
  return {
    id: String(value.id || ''),
    name: systemKey === 'admin'
      ? 'Admin Dashboard (Default)'
      : systemKey === 'employee'
        ? 'Employee Dashboard (Default)'
        : String(value.name || '').trim(),
    isSystem: Boolean(systemKey),
    systemKey,
    kpiCards: (() => {
      const rawKpis = value.kpiCards || [];
      const hasDraftKpi = rawKpis.some((item) => item?.key === 'admin.draftOrders');
      const normalizedKpis = normalizeItemSettings(
        !hasDraftKpi
          ? rawKpis.map((item) => item?.key === 'admin.onHoldOrders' ? { ...item, key: 'admin.draftOrders' } : item)
          : rawKpis,
        DASHBOARD_KPI_DEFINITIONS,
        systemKey,
      );
      return systemKey === 'admin'
        ? normalizeLegacyAdminDefaultKpis(normalizedKpis, DASHBOARD_KPI_DEFINITIONS)
        : normalizedKpis;
    })(),
    widgets: systemKey === 'admin'
      ? normalizeLegacyAdminDefaultWidgetOrder(widgets, DASHBOARD_WIDGET_DEFINITIONS)
      : widgets,
    orderKpiTimeBasis: normalizeOrderKpiTimeBasis(value.orderKpiTimeBasis),
    createdAt: value.createdAt ?? null,
    updatedAt: value.updatedAt ?? null,
  };
};

export const normalizeDashboardSettings = (value?: Partial<DashboardSettings> | null): DashboardSettings => {
  const byId = new Map<string, DashboardConfiguration>();
  byId.set(ADMIN_DEFAULT_DASHBOARD_ID, createDefaultDashboard('admin'));
  byId.set(EMPLOYEE_DEFAULT_DASHBOARD_ID, createDefaultDashboard('employee'));

  for (const candidate of value?.dashboards || []) {
    const normalized = normalizeDashboardConfiguration(candidate);
    if (!normalized.id || !normalized.name) continue;
    byId.set(normalized.id, normalized);
  }

  return { dashboards: Array.from(byId.values()) };
};

export const cloneDashboardSettings = (value?: Partial<DashboardSettings> | null): DashboardSettings => ({
  dashboards: normalizeDashboardSettings(value).dashboards.map((dashboard) => ({
    ...dashboard,
    kpiCards: dashboard.kpiCards.map((item) => ({ ...item })),
    widgets: dashboard.widgets.map((item) => ({ ...item })),
  })),
});

export const dashboardHasScope = (dashboard: DashboardConfiguration, scope: DashboardDataScope): boolean => {
  const definitionByKey = new Map(
    [...DASHBOARD_KPI_DEFINITIONS, ...DASHBOARD_WIDGET_DEFINITIONS].map((definition) => [definition.key, definition]),
  );
  return [...dashboard.kpiCards, ...dashboard.widgets].some((item) => item.enabled && definitionByKey.get(item.key)?.scope === scope);
};

export const dashboardItemIsAvailable = (
  definition: DashboardItemDefinition,
  hasCapability: (key: AppCapabilityKey) => boolean,
  hasSubCapability: (key: string) => boolean,
): boolean => (definition.requiredCapabilities || []).every(hasCapability)
  && (definition.requiredSubCapabilities || []).every(hasSubCapability);

export const getDefaultWidgetWidthPercent = (definitionKey: string): number => {
  const definition = DASHBOARD_WIDGET_DEFINITIONS.find((d) => d.key === definitionKey);
  if (!definition) return 100;
  switch (definition.width) {
    case 'half': return 50;
    case 'twoThirds': return 67;
    case 'oneThird': return 33;
    default: return 100;
  }
};
