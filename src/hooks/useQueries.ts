import { useQuery, UseQueryResult, UseQueryOptions } from '@tanstack/react-query';
import { useQueryClient } from '@tanstack/react-query';
import {
  fetchAllNotifications,
  fetchDeployments,
  fetchNotificationById,
  fetchNotificationHistoryPage,
  fetchCustomers,
  fetchCustomersPage,
  fetchCustomerById,
  fetchOrders,
  fetchOrderSearchPreview,
  fetchDashboardSnapshot,
  fetchDashboardSettings,
  fetchIncomeSummaryReport,
  fetchExpenseSummaryReport,
  fetchExpenseSummaryCsv,
  fetchIncomeVsExpenseReport,
  fetchProfitLossReport,
  fetchCompanywisePerformanceReport,
  fetchProductQuantitySoldReport,
  fetchCustomerSalesReport,
  fetchOrderReport,
  fetchOrdersPage,
  fetchOrderById,
  fetchOrdersByCustomerId,
  fetchEmployeeOrderCounts,
  fetchTransactionsPage,
  fetchProductsPage,
  fetchBills,
  fetchBillsByVendorId,
  fetchBillsPage,
  fetchBillById,
  fetchAccounts,
  fetchAccountById,
  fetchTransactions,
  fetchTransactionById,
  fetchUsers,
  fetchUsersMini,
  fetchUserFilterOptions,
  fetchUsersPage,
  fetchUserActivityPerformanceLog,
  fetchUserActivityPerformanceReportPage,
  fetchUserById,
  fetchUserByPhone,
  fetchVendors,
  fetchVendorsPage,
  fetchVendorById,
  fetchProducts,
  fetchProductById,
  fetchProductImagesByIds,
  fetchCategories,
  fetchCategoriesById,
  fetchMyNotifications,
  fetchMyNotificationsPaginated,
  fetchPaymentMethods,
  fetchPaymentMethodById,
  fetchUnits,
  fetchUnitById,
  fetchCompanySettings,
  fetchGlobalBranding,
  fetchOrderSettings,
  fetchInvoiceSettings,
  fetchSystemDefaults,
  fetchCapabilitySettings,
  fetchMaintenanceStatus,
  type MaintenanceStatus,
  fetchLocalUsageSummary,
  fetchPaymentGatewaySettings,
  fetchAgentSettings,
  fetchCourierSettings,
  fetchMetaAdById,
  fetchMetaAdOptions,
  fetchMetaAds,
  fetchMarketingDashboard,
  fetchMetaAdsSettings,
  fetchMetaAdsConnectionStatus,
  fetchMetaAdsSyncCache,
  fetchMetaAdsSyncStatus,
  fetchMetaAdInsightsDaily,
  fetchMetaAdInsightsDemographics,
  fetchMetaAdInsightsPlacements,
  fetchMetaAdInsightsDevices,
  fetchPermissionsSettings,
  fetchPayrollSettings,
  fetchPayrollEmployees,
  fetchPayrollHistory,
  fetchPayrollSummaries,
  fetchDeliveryPersonPayrollSummaries,
  fetchDeliveryPersonPayrollCreditsPage,
  fetchDeliveryPersonPayrollPaymentsPage,
  fetchWalletSettings,
  fetchEmployeeWalletCards,
  fetchEmployeeWalletCardsPage,
  fetchMyWallet,
  fetchWalletActivity,
  fetchWalletActivityPage,
  fetchServiceSubscriptionOverview,
  fetchRecycleBinItems,
  fetchRecycleBinPage,
  fetchRecycleBinFilterOptions,
  fetchOrderFilterOptions,
  fetchCustomerFilterOptions,
  fetchProductFilterOptions,
  fetchTransactionFilterOptions,
  fetchBillFilterOptions,
  fetchVendorFilterOptions,
  fetchDeliveryPersonFilterOptions,
  fetchDeliveryPersonsPage,
  fetchBusinessGrowthSettings,
  fetchLlmSettings,
  fetchBeSmartSettings,
  fetchBusinessRecommendations,
  fetchVoiceSurveySettings,
  fetchVoiceSurveyIntegrationSettings,
  fetchSmsSettings,
  fetchSmsBalance,
  fetchSmsSummary,
  fetchSmsHistory,
  fetchSmsRechargeHistory,
  fetchOrderSurveyStatus,
  fetchSurveyBalance,
  fetchSurveyHistory,
  fetchSurveySummary,
  fetchRechargeHistory,
  fetchDeveloperNotes,
  fetchEmailSettings,
  fetchWhatsAppSettings,
  fetchWhatsAppContacts,
  fetchWhatsAppMessages,
  fetchWhatsAppTemplates,
  fetchMessengerSettings,
  fetchMessengerProfile,
  fetchMessengerContacts,
  fetchMessengerMessages,
  fetchLeadsPage,
  fetchLeadById,
  fetchLeadIntelligence,
  fetchRecurringTransactionsPage,
  fetchRecurringTransactionFormOptions,
  type RecurringTransactionFilters,
} from '../services/supabaseQueries';
import {
  readNotificationFirstPageCache,
  readNotificationSummaryCache,
  readGlobalBrandingCache,
  readSystemDefaultsCache,
  writeNotificationFirstPageCache,
  writeNotificationSummaryCache,
  writeGlobalBrandingCache,
  writeSystemDefaultsCache,
} from '../utils/startupCache';
import { DEFAULT_PAGE_SIZE } from '../services/supabaseQueries';
import { useNetwork } from '../contexts/NetworkProvider';
import { usePageVisibility } from './usePageVisibility';
import type {
  Customer,
  Order,
  AppNotification,
  Bill,
  Account,
  Transaction,
  User,
  DeliveryPerson,
  Vendor,
  Product,
  CompanySettings,
  CourierSettings,
  CapabilitySettings,
  CustomerSalesReportData,
  DashboardSnapshot,
  DashboardSettings,
  ExpenseSummaryCsvRow,
  ExpenseSummaryReport,
  IncomeSummaryReport,
  IncomeVsExpenseReport,
  PermissionsSettings,
  PayrollPayment,
  PayrollSettings,
  DeliveryPersonPayrollSummary,
  PayrollSummaryRow,
  DeliveryPersonPayrollSummary,
  ProductQuantitySoldReport,
  ProfitLossReport,
  CompanywisePerformanceReport,
  RecycleBinPage,
  NotificationListResponse,
  NotificationListPageResponse,
  NotificationDetailResponse,
  ServiceSubscriptionOverview,
  WalletActivityEntry,
  UserActivityPerformanceLogEntry,
  MetaAdsSettings,
  MarketingDashboardResponse,
  UserActivityPerformanceReportPage,
  WalletEntryType,
  WalletBalanceCard,
  WalletBalanceCardPage,
  WalletSettings,
  RecurringTransaction,
  RecurringTransactionFormOptions,
  RecycleBinItem,
  LocalUsageSummary,
  PaymentGatewaySettings,
  AgentSettings,
  VoiceSurveySettings,
  VoiceSurveyIntegrationSettings,
  OrderSurveySnapshot,
  OrderReportData,
  OrderReportDateMode,
  WhatsAppSettings,
  WhatsAppContact,
  WhatsAppMessage,
  MessengerSettings,
  MessengerProfileSettings,
  MessengerContact,
  MessengerMessage,
  LlmSettings,
  BeSmartSettings,
  Lead,
} from '../../types';
import { db, saveDb } from '../../db';
import { hasAdminAccess } from '../../types';

// ========== CUSTOMERS ==========

export function useCustomers(): UseQueryResult<Customer[], Error> {
  return useQuery({
    queryKey: ['customers'],
    queryFn: fetchCustomers,
    staleTime: 5 * 60 * 1000, // 5 minutes
  });
}

export function useCustomersPage(
  page: number = 1,
  pageSize: number = DEFAULT_PAGE_SIZE,
  search?: string,
  filters?: { createdByIds?: string[]; createdByNotIds?: string[]; name?: string; nameNot?: string; phone?: string; phoneNot?: string; address?: string; addressNot?: string; totalOrders?: { operator: string; value: string }; dueAmount?: { operator: string; value: string } },
  options?: { enabled?: boolean },
): UseQueryResult<{ data: Customer[]; count: number }, Error> {
  return useQuery({
    queryKey: ['customers', page, pageSize, search, filters],
    queryFn: ({ signal }) => fetchCustomersPage(page, pageSize, search, filters, { signal }),
    placeholderData: (previousData) => previousData,
    staleTime: 5 * 60 * 1000,
    enabled: options?.enabled ?? true,
  });
}

export function useCustomerFilterOptions(): UseQueryResult<{ names?: string[]; phones?: string[]; addresses?: string[] }, Error> {
  return useQuery({
    queryKey: ['customerFilterOptions'],
    queryFn: () => fetchCustomerFilterOptions(),
    staleTime: 5 * 60 * 1000,
  });
}

export function useCustomer(id: string | undefined): UseQueryResult<Customer | null, Error> {
  return useQuery({
    queryKey: ['customer', id],
    queryFn: () => fetchCustomerById(id || ''),
    enabled: !!id && !(id || '').startsWith('temp-'),
    staleTime: 5 * 60 * 1000,
  });
}

// ========== ORDERS ==========

export function useOrders(): UseQueryResult<Order[], Error> {
  return useQuery({
    queryKey: ['orders'],
    queryFn: fetchOrders,
    staleTime: 5 * 60 * 1000,
  });
}

export function useDashboardSnapshot(
  filterRange: string = 'All Time',
  customDates: { from: string; to: string } = { from: '', to: '' },
  options?: { enabled?: boolean }
): UseQueryResult<DashboardSnapshot, Error> {
  const currentUser = db.currentUser ?? null;
  const normalizedCustomDates = {
    from: String(customDates?.from || ''),
    to: String(customDates?.to || ''),
  };

  return useQuery({
    queryKey: [
      'dashboard',
      currentUser?.id,
      currentUser?.role,
      filterRange,
      normalizedCustomDates.from,
      normalizedCustomDates.to,
    ],
    queryFn: () =>
      fetchDashboardSnapshot({
        filterRange,
        customDates: normalizedCustomDates,
      }),
    staleTime: 60 * 1000,
    refetchInterval: 60 * 1000,
    refetchIntervalInBackground: false,
    refetchOnWindowFocus: false,
    refetchOnReconnect: true,
    retry: 1,
    enabled: options?.enabled ?? true,
  });
}

export function useIncomeSummaryReport(
  options?: { enabled?: boolean }
): UseQueryResult<IncomeSummaryReport, Error> {
  return useQuery({
    queryKey: ['reports', 'income-summary'],
    queryFn: fetchIncomeSummaryReport,
    staleTime: 60 * 1000,
    refetchOnWindowFocus: false,
    enabled: options?.enabled ?? true,
  });
}

export function useExpenseSummaryReport(
  options?: { enabled?: boolean }
): UseQueryResult<ExpenseSummaryReport, Error> {
  return useQuery({
    queryKey: ['reports', 'expense-summary'],
    queryFn: fetchExpenseSummaryReport,
    staleTime: 60 * 1000,
    refetchOnWindowFocus: false,
    enabled: options?.enabled ?? true,
  });
}

export function useExpenseSummaryCsv(
  options?: { enabled?: boolean }
): UseQueryResult<ExpenseSummaryCsvRow[], Error> {
  return useQuery({
    queryKey: ['reports', 'expense-summary', 'csv'],
    queryFn: fetchExpenseSummaryCsv,
    staleTime: 60 * 1000,
    refetchOnWindowFocus: false,
    enabled: options?.enabled ?? true,
  });
}

export function useIncomeVsExpenseReport(
  options?: { enabled?: boolean }
): UseQueryResult<IncomeVsExpenseReport, Error> {
  return useQuery({
    queryKey: ['reports', 'income-vs-expense'],
    queryFn: fetchIncomeVsExpenseReport,
    staleTime: 60 * 1000,
    refetchOnWindowFocus: false,
    enabled: options?.enabled ?? true,
  });
}

export function useProfitLossReport(
  filterRange: string = 'This Year',
  customDates: { from: string; to: string } = { from: '', to: '' },
  companyPageIds: string[] = [],
  options?: { enabled?: boolean }
): UseQueryResult<ProfitLossReport, Error> {
  const normalizedCustomDates = {
    from: String(customDates?.from || ''),
    to: String(customDates?.to || ''),
  };
  const sortedIds = [...companyPageIds].sort().join(',');

  return useQuery({
    queryKey: ['reports', 'profit-loss', filterRange, normalizedCustomDates.from, normalizedCustomDates.to, sortedIds],
    queryFn: () =>
      fetchProfitLossReport({
        filterRange,
        customDates: normalizedCustomDates,
        companyPageIds,
      }),
    staleTime: 60 * 1000,
    refetchOnWindowFocus: false,
    enabled: options?.enabled ?? true,
  });
}

export function useCompanywisePerformanceReport(
  filterRange: string = 'This Year',
  customDates: { from: string; to: string } = { from: '', to: '' },
  companyPageIds: string[] = [],
  options?: { enabled?: boolean }
): UseQueryResult<CompanywisePerformanceReport, Error> {
  const normalizedCustomDates = {
    from: String(customDates?.from || ''),
    to: String(customDates?.to || ''),
  };
  const sortedIds = [...companyPageIds].sort().join(',');

  return useQuery({
    queryKey: ['reports', 'companywise-performance', filterRange, normalizedCustomDates.from, normalizedCustomDates.to, sortedIds],
    queryFn: () =>
      fetchCompanywisePerformanceReport({
        filterRange,
        customDates: normalizedCustomDates,
        companyPageIds,
      }),
    staleTime: 60 * 1000,
    refetchOnWindowFocus: false,
    enabled: options?.enabled ?? true,
  });
}

export function useOrderReport(
  filterRange: string = 'Today',
  customDates: { from: string; to: string } = { from: '', to: '' },
  companyPageIds: string[] = [],
  dateMode: OrderReportDateMode = 'completed',
  options?: { enabled?: boolean }
): UseQueryResult<OrderReportData, Error> {
  const normalizedCustomDates = {
    from: String(customDates?.from || ''),
    to: String(customDates?.to || ''),
  };
  const sortedIds = [...companyPageIds].sort().join(',');

  return useQuery({
    queryKey: ['reports', 'orders', filterRange, normalizedCustomDates.from, normalizedCustomDates.to, sortedIds, dateMode],
    queryFn: () =>
      fetchOrderReport({
        filterRange,
        customDates: normalizedCustomDates,
        companyPageIds,
        dateMode,
      }),
    staleTime: 60 * 1000,
    refetchOnWindowFocus: false,
    enabled: options?.enabled ?? true,
  });
}

export function useProductQuantitySoldReport(
  filterRange: string = 'All Time',
  customDates: { from: string; to: string } = { from: '', to: '' },
  search: string = '',
  options?: { enabled?: boolean }
): UseQueryResult<ProductQuantitySoldReport, Error> {
  const normalizedCustomDates = {
    from: String(customDates?.from || ''),
    to: String(customDates?.to || ''),
  };
  const normalizedSearch = String(search || '').trim();

  return useQuery({
    queryKey: ['reports', 'product-quantity-sold', filterRange, normalizedCustomDates.from, normalizedCustomDates.to, normalizedSearch],
    queryFn: () =>
      fetchProductQuantitySoldReport({
        filterRange,
        customDates: normalizedCustomDates,
        search: normalizedSearch,
      }),
    staleTime: 60 * 1000,
    refetchOnWindowFocus: false,
    enabled: options?.enabled ?? true,
  });
}

export function useCustomerSalesReportData(
  filterRange: string = 'All Time',
  customDates: { from: string; to: string } = { from: '', to: '' },
  search: string = '',
  options?: { enabled?: boolean }
): UseQueryResult<CustomerSalesReportData, Error> {
  const normalizedCustomDates = {
    from: String(customDates?.from || ''),
    to: String(customDates?.to || ''),
  };
  const normalizedSearch = String(search || '').trim();

  return useQuery({
    queryKey: ['reports', 'customer-sales', filterRange, normalizedCustomDates.from, normalizedCustomDates.to, normalizedSearch],
    queryFn: () =>
      fetchCustomerSalesReport({
        filterRange,
        customDates: normalizedCustomDates,
        search: normalizedSearch,
      }),
    staleTime: 60 * 1000,
    refetchOnWindowFocus: false,
    enabled: options?.enabled ?? true,
  });
}

export function useOrderSearchPreview(
  search: string,
  limit: number = 10,
  options?: { enabled?: boolean; pos?: boolean }
): UseQueryResult<Array<{ id: string; orderNumber: string; customerName?: string; customerPhone?: string }>, Error> {
  const normalizedSearch = String(search || '').trim();
  const posScope = options?.pos ?? false;

  return useQuery({
    queryKey: ['orders', 'search-preview', normalizedSearch, limit, posScope],
    queryFn: () => fetchOrderSearchPreview(normalizedSearch, limit, posScope),
    enabled: (options?.enabled ?? true) && normalizedSearch.length > 0,
    staleTime: 30 * 1000,
    refetchOnMount: false,
    refetchOnWindowFocus: false,
  });
}

// Paginated orders hook
export function useOrdersPage(
  page: number = 1,
  pageSize: number = DEFAULT_PAGE_SIZE,
  filters?: { status?: string; statusNot?: string; paymentStatus?: string; paymentStatusNot?: string; orderNumber?: string; orderNumberNot?: string; customerName?: string; customerNameNot?: string; customerPhone?: string; customerPhoneNot?: string; company?: string; companyNot?: string; courier?: string; courierNot?: string; sourceAd?: string; sourceAdNot?: string; from?: string; to?: string; createdFrom?: string; createdTo?: string; search?: string; createdByIds?: string[]; createdByNotIds?: string[]; statusHistoryField?: string | null; filterByStatusChange?: boolean; pos?: boolean },
  options?: { enabled?: boolean }
): UseQueryResult<{ data: Order[]; count: number }, Error> {
  return useQuery({
    queryKey: ['orders', page, pageSize, filters],
    queryFn: ({ signal }) => fetchOrdersPage(page, pageSize, filters, { signal }),
    placeholderData: (previousData) => previousData,
    staleTime: 5 * 60 * 1000,
    enabled: options?.enabled ?? true,
  });
}

export function useOrderFilterOptions(options?: { pos?: boolean }): UseQueryResult<{ customerNames?: string[]; customerPhones?: string[]; orderNumbers?: string[]; companyNames?: string[]; courierNames?: string[] }, Error> {
  const posScope = options?.pos ?? false;
  return useQuery({
    queryKey: ['orderFilterOptions', posScope],
    queryFn: () => fetchOrderFilterOptions({ pos: posScope }),
    staleTime: 5 * 60 * 1000,
  });
}

export function useOrder(id: string | undefined): UseQueryResult<Order | null, Error> {
  return useQuery({
    queryKey: ['order', id],
    queryFn: () => fetchOrderById(id || ''),
    enabled: !!id,
    staleTime: 5 * 60 * 1000,
  });
}

export function useOrdersByCustomerId(customerId: string | undefined): UseQueryResult<Order[], Error> {
  return useQuery({
    queryKey: ['ordersByCustomerId', customerId],
    queryFn: () => fetchOrdersByCustomerId(customerId || ''),
    enabled: !!customerId,
    staleTime: 5 * 60 * 1000,
  });
}

export function useEmployeeOrderCounts(
  createdByIds: string[],
  filters?: { from?: string; to?: string }
): UseQueryResult<Array<{ userId: string; orderCount: number }>, Error> {
  const normalizedIds = Array.from(new Set((createdByIds || []).map((id) => String(id || '').trim()).filter(Boolean))).sort();
  return useQuery({
    queryKey: ['employeeOrderCounts', ...normalizedIds, filters?.from, filters?.to],
    queryFn: () => fetchEmployeeOrderCounts(normalizedIds, filters),
    enabled: normalizedIds.length > 0,
    staleTime: 5 * 60 * 1000,
    refetchOnMount: 'always',
  });
}

// ========== BILLS ==========

export function useBills(): UseQueryResult<Bill[], Error> {
  return useQuery({
    queryKey: ['bills'],
    queryFn: fetchBills,
    staleTime: 5 * 60 * 1000,
  });
}

export function useBillsPage(
  page: number = 1,
  pageSize: number = DEFAULT_PAGE_SIZE,
  filters?: { status?: string; from?: string; to?: string; search?: string; createdByIds?: string[]; createdByNotIds?: string[]; billNumber?: string; billNumberNot?: string; vendorName?: string; vendorNameNot?: string; vendorPhone?: string; vendorPhoneNot?: string; billStatus?: string; billStatusNot?: string; paymentStatus?: string; paymentStatusNot?: string; statusHistoryField?: string | null; filterByStatusChange?: boolean },
  options?: { enabled?: boolean }
): UseQueryResult<{ data: Bill[]; count: number }, Error> {
  return useQuery({
    queryKey: ['bills', page, pageSize, filters],
    queryFn: ({ signal }) => fetchBillsPage(page, pageSize, filters, { signal }),
    placeholderData: (previousData) => previousData,
    staleTime: 5 * 60 * 1000,
    enabled: options?.enabled ?? true,
  });
}

export function useBillFilterOptions(): UseQueryResult<{ billNumbers?: string[]; vendorNames?: string[]; vendorPhones?: string[] }, Error> {
  return useQuery({
    queryKey: ['billFilterOptions'],
    queryFn: () => fetchBillFilterOptions(),
    staleTime: 5 * 60 * 1000,
  });
}

export function useBillsByVendorId(vendorId: string | undefined): UseQueryResult<Bill[], Error> {
  return useQuery({
    queryKey: ['billsByVendorId', vendorId],
    queryFn: () => fetchBillsByVendorId(vendorId || ''),
    enabled: !!vendorId,
    staleTime: 5 * 60 * 1000,
    refetchOnMount: false,
  });
}

export function useBill(id: string | undefined): UseQueryResult<Bill | null, Error> {
  return useQuery({
    queryKey: ['bill', id],
    queryFn: () => fetchBillById(id || ''),
    enabled: !!id,
    staleTime: 5 * 60 * 1000,
  });
}

// ========== ACCOUNTS ==========

export function useAccounts(options?: { enabled?: boolean }): UseQueryResult<Account[], Error> {
  return useQuery({
    queryKey: ['accounts'],
    queryFn: fetchAccounts,
    staleTime: 15 * 60 * 1000, // 15 minutes for master accounts cache (prefetched on auth)
    refetchOnMount: 'always', // Always refetch on mount to get latest balances
    enabled: options?.enabled ?? true,
  });
}

export function useAccount(id: string | undefined): UseQueryResult<Account | null, Error> {
  return useQuery({
    queryKey: ['account', id],
    queryFn: () => fetchAccountById(id || ''),
    enabled: !!id,
    staleTime: 15 * 60 * 1000,
    refetchOnMount: 'always',
  });
}

// ========== TRANSACTIONS ==========

export function useTransactions(): UseQueryResult<Transaction[], Error> {
  return useQuery({
    queryKey: ['transactions'],
    queryFn: fetchTransactions,
    staleTime: 5 * 60 * 1000,
  });
}

// Paginated transactions hook
export function useTransactionsPage(
  page: number = 1,
  pageSize: number = DEFAULT_PAGE_SIZE,
  filters?: { type?: string; typeNot?: string; category?: string; categoryNot?: string; from?: string; to?: string; search?: string; createdByIds?: string[]; createdByNotIds?: string[]; account?: string; accountNot?: string; contact?: string; contactNot?: string; paymentMethod?: string; paymentMethodNot?: string; approvalStatus?: string; approvalStatusNot?: string },
  options?: { enabled?: boolean }
): UseQueryResult<{ data: Transaction[]; count: number; summary?: { income: number; expense: number; transfer: number } }, Error> {
  return useQuery({
    queryKey: ['transactions', page, pageSize, filters],
    queryFn: ({ signal }) => fetchTransactionsPage(page, pageSize, filters, { signal }),
    placeholderData: (previousData) => previousData,
    staleTime: 5 * 60 * 1000,
    enabled: options?.enabled ?? true,
  });
}

export function useTransactionFilterOptions(): UseQueryResult<{ accounts?: string[]; contacts?: string[]; paymentMethods?: string[] }, Error> {
  return useQuery({
    queryKey: ['transactionFilterOptions'],
    queryFn: () => fetchTransactionFilterOptions(),
    staleTime: 5 * 60 * 1000,
  });
}

export function useTransaction(id: string | undefined): UseQueryResult<Transaction | null, Error> {
  return useQuery({
    queryKey: ['transaction', id],
    queryFn: () => fetchTransactionById(id || ''),
    enabled: !!id,
    staleTime: 5 * 60 * 1000,
  });
}

export function useRecurringTransactionsPage(
  page: number = 1,
  pageSize: number = DEFAULT_PAGE_SIZE,
  filters?: RecurringTransactionFilters,
): UseQueryResult<{ data: RecurringTransaction[]; count: number }, Error> {
  return useQuery({
    queryKey: ['recurringTransactions', page, pageSize, filters],
    queryFn: ({ signal }) => fetchRecurringTransactionsPage(page, pageSize, filters, { signal }),
    placeholderData: (previousData) => previousData,
    staleTime: 30 * 1000,
    refetchInterval: 30 * 1000,
    refetchIntervalInBackground: false,
  });
}

export function useRecurringTransactionFormOptions(): UseQueryResult<RecurringTransactionFormOptions, Error> {
  return useQuery({
    queryKey: ['recurringTransactions', 'formOptions'],
    queryFn: fetchRecurringTransactionFormOptions,
    staleTime: 5 * 60 * 1000,
  });
}

// ========== USERS ==========

export function useUsers(): UseQueryResult<User[], Error> {
  return useQuery({
    queryKey: ['users'],
    queryFn: fetchUsers,
    staleTime: 5 * 60 * 1000, // 5 minutes - matches bills/orders cache, creator names stay fresh without refetch on every mutation
    refetchOnMount: 'always', // Always refetch to get latest user fields
  });
}

export function useUsersMini(): UseQueryResult<Array<{ id: string; name: string; phone?: string; role: string }>, Error> {
  return useQuery({
    queryKey: ['users', 'mini'],
    queryFn: fetchUsersMini,
    staleTime: 15 * 60 * 1000,
    refetchOnMount: false,
    refetchOnWindowFocus: false,
  });
}

export function useUserFilterOptions(): UseQueryResult<{ names: string[]; phones: string[]; roles: string[]; genders: string[]; nationalities: string[]; bloodGroups: string[] }, Error> {
  return useQuery({
    queryKey: ['users', 'filter-options'],
    queryFn: fetchUserFilterOptions,
    staleTime: 15 * 60 * 1000,
    refetchOnWindowFocus: false,
  });
}

export function useUsersPage(
  page: number = 1,
  pageSize: number = DEFAULT_PAGE_SIZE,
  filters?: { search?: string; role?: string; roleNot?: string; name?: string; nameNot?: string; phone?: string; phoneNot?: string; joined?: { operator: string; value: string }; gender?: string; genderNot?: string; nationality?: string; nationalityNot?: string; bloodGroup?: string; bloodGroupNot?: string },
  options?: { enabled?: boolean }
): UseQueryResult<{ data: User[]; count: number; roles: string[] }, Error> {
  return useQuery({
    queryKey: ['users', page, pageSize, filters],
    queryFn: ({ signal }) => fetchUsersPage(page, pageSize, filters, { signal }),
    placeholderData: (previousData) => previousData,
    staleTime: 5 * 60 * 1000,
    enabled: options?.enabled ?? true,
  });
}

export function useDeliveryPersonFilterOptions(): UseQueryResult<{ names: string[]; phones: string[]; genders: string[]; nationalities: string[]; bloodGroups: string[] }, Error> {
  return useQuery({
    queryKey: ['deliveryPersons', 'filter-options'],
    queryFn: fetchDeliveryPersonFilterOptions,
    staleTime: 15 * 60 * 1000,
  });
}

export function useDeliveryPersonsPage(
  page = 1,
  pageSize = DEFAULT_PAGE_SIZE,
  filters?: Parameters<typeof fetchDeliveryPersonsPage>[2],
  options?: { enabled?: boolean },
): UseQueryResult<{ data: DeliveryPerson[]; count: number }, Error> {
  return useQuery({
    queryKey: ['deliveryPersons', page, pageSize, filters],
    queryFn: ({ signal }) => fetchDeliveryPersonsPage(page, pageSize, filters, { signal }),
    placeholderData: (previous) => previous,
    staleTime: 5 * 60 * 1000,
    enabled: options?.enabled ?? true,
  });
}

export function useDeliveryPerson(id: string | undefined): UseQueryResult<DeliveryPerson | null, Error> {
  return useQuery({
    queryKey: ['deliveryPerson', id],
    queryFn: () => fetchDeliveryPersonsPage(1, 1, { search: id }).then((result) => result.data.find((person) => person.id === id) || null),
    enabled: Boolean(id),
    staleTime: 5 * 60 * 1000,
  });
}

export function useUserActivityPerformanceReportPage(
  page: number = 1,
  pageSize: number = 10,
  filters?: {
    search?: string;
    searchOperator?: string;
    rawSearch?: string;
    roleFilter?: string;
    roleOperator?: string;
    activityFilter?: string;
    activityOperator?: string;
    filterRange?: string;
    customDates?: { from?: string; to?: string };
    onlyActive?: boolean;
  },
  options?: { enabled?: boolean }
): UseQueryResult<UserActivityPerformanceReportPage, Error> {
  const normalizedFilters = {
    search: String(filters?.search || '').trim(),
    searchOperator: String(filters?.searchOperator || 'contains'),
    rawSearch: String(filters?.rawSearch || '').trim(),
    roleFilter: String(filters?.roleFilter || 'All Users'),
    roleOperator: String(filters?.roleOperator || '='),
    activityFilter: String(filters?.activityFilter || (filters?.onlyActive ? 'active' : 'all')),
    activityOperator: String(filters?.activityOperator || '='),
    filterRange: String(filters?.filterRange || 'All Time'),
    customDates: {
      from: String(filters?.customDates?.from || ''),
      to: String(filters?.customDates?.to || ''),
    },
    onlyActive: Boolean(filters?.onlyActive),
  };

  return useQuery({
    queryKey: ['reports', 'user-activity-performance', page, pageSize, normalizedFilters],
    queryFn: () => fetchUserActivityPerformanceReportPage(page, pageSize, normalizedFilters),
    placeholderData: (previousData) => previousData,
    staleTime: 60 * 1000,
    enabled: options?.enabled ?? true,
  });
}

export function useUserActivityPerformanceLog(
  userId: string | undefined,
  filters?: { filterRange?: string; customDates?: { from?: string; to?: string } },
  options?: { enabled?: boolean }
): UseQueryResult<UserActivityPerformanceLogEntry[], Error> {
  const normalizedUserId = String(userId || '').trim();
  const normalizedFilters = {
    filterRange: String(filters?.filterRange || 'All Time'),
    customDates: {
      from: String(filters?.customDates?.from || ''),
      to: String(filters?.customDates?.to || ''),
    },
  };

  return useQuery({
    queryKey: ['reports', 'user-activity-performance', 'log', normalizedUserId, normalizedFilters],
    queryFn: () => fetchUserActivityPerformanceLog({ userId: normalizedUserId, ...normalizedFilters }),
    enabled: (options?.enabled ?? true) && normalizedUserId !== '',
    staleTime: 60 * 1000,
  });
}

export function useUser(id: string | undefined): UseQueryResult<User | null, Error> {
  return useQuery({
    queryKey: ['user', id],
    queryFn: () => fetchUserById(id || ''),
    enabled: !!id,
    staleTime: 10 * 1000, // 10 seconds - shorter for user details to ensure fresh password
    refetchOnWindowFocus: true,
    refetchOnReconnect: true,
  });
}

export function useUserByPhone(phone: string | undefined): UseQueryResult<User | null, Error> {
  return useQuery({
    queryKey: ['userByPhone', phone],
    queryFn: () => fetchUserByPhone(phone || ''),
    enabled: !!phone,
    staleTime: 30 * 60 * 1000,
  });
}

// ========== VENDORS ==========

export function useVendors(): UseQueryResult<Vendor[], Error> {
  return useQuery({
    queryKey: ['vendors'],
    queryFn: fetchVendors,
    staleTime: 5 * 60 * 1000,
  });
}

export function useVendorsPage(
  page: number = 1,
  pageSize: number = DEFAULT_PAGE_SIZE,
  search?: string,
  filters?: { name?: string; nameNot?: string; phone?: string; phoneNot?: string; address?: string; addressNot?: string; purchases?: { operator: string; value: string }; payable?: { operator: string; value: string } },
  options?: { enabled?: boolean }
): UseQueryResult<{ data: Vendor[]; count: number }, Error> {
  return useQuery({
    queryKey: ['vendors', page, pageSize, search, filters],
    queryFn: ({ signal }) => fetchVendorsPage(page, pageSize, search, filters, { signal }),
    placeholderData: (previousData) => previousData,
    staleTime: 5 * 60 * 1000,
    enabled: options?.enabled ?? true,
  });
}

export function useVendorFilterOptions(): UseQueryResult<{ names?: string[]; phones?: string[]; addresses?: string[] }, Error> {
  return useQuery({
    queryKey: ['vendorFilterOptions'],
    queryFn: () => fetchVendorFilterOptions(),
    staleTime: 5 * 60 * 1000,
  });
}

export function useVendor(id: string | undefined): UseQueryResult<Vendor | null, Error> {
  return useQuery({
    queryKey: ['vendor', id],
    queryFn: () => fetchVendorById(id || ''),
    enabled: !!id,
    staleTime: 5 * 60 * 1000,
  });
}

// ========== PRODUCTS ==========

export function useProducts(category?: string): UseQueryResult<Product[], Error> {
  return useQuery({
    // Canonical key for non-paginated products list. Category is passed
    // to the fetcher but kept out of the root cache key to avoid
    // duplicate cache entries like ['products'] vs ['products', undefined].
    queryKey: ['products'],
    queryFn: () => fetchProducts(category),
    staleTime: 15 * 60 * 1000, // 15 minutes for master product cache (prefetched on auth)
  });
}

export function useProductsPage(
  page: number = 1,
  pageSize: number = DEFAULT_PAGE_SIZE,
  search?: string,
  category?: string,
  createdByIds?: string[],
  filters?: { createdByNotIds?: string[]; category?: string; categoryNot?: string; name?: string; nameNot?: string; sku?: string; skuNot?: string; stock?: { operator: string; value: string }; salePrice?: { operator: string; value: string }; purchasePrice?: { operator: string; value: string } },
  queryOptions?: { enabled?: boolean }
): UseQueryResult<{ data: Product[]; count: number }, Error> {
  const options: UseQueryOptions<
    { data: Product[]; count: number },
    Error,
    { data: Product[]; count: number },
    (string | number | boolean | undefined)[]
  > & { keepPreviousData?: boolean } = {
    queryKey: ['products', page, pageSize, category, search, JSON.stringify(createdByIds || []), JSON.stringify(filters || {})],
    queryFn: ({ signal }) => fetchProductsPage(page, pageSize, search, category, createdByIds, filters, { signal }),
    placeholderData: (previousData) => previousData as any,
    staleTime: 15 * 60 * 1000,
    keepPreviousData: true,
    refetchOnWindowFocus: false,
    enabled: queryOptions?.enabled ?? true,
  };

  return useQuery(options);
}

export function useProductFilterOptions(): UseQueryResult<{ names?: string[]; categories?: string[]; skus?: string[] }, Error> {
  return useQuery({
    queryKey: ['productFilterOptions'],
    queryFn: () => fetchProductFilterOptions(),
    staleTime: 5 * 60 * 1000,
  });
}

export function useProduct(id: string | undefined): UseQueryResult<Product | null, Error> {
  return useQuery({
    queryKey: ['product', id],
    queryFn: () => fetchProductById(id || ''),
    enabled: !!id,
    staleTime: 15 * 60 * 1000,
    refetchOnMount: 'always',
  });
}

// ========== RECYCLE BIN ==========

export function useRecycleBin(): UseQueryResult<RecycleBinItem[], Error> {
  return useQuery({
    queryKey: ['recycle-bin'],
    queryFn: fetchRecycleBinItems,
    staleTime: 60 * 1000,
    refetchOnMount: false,
  });
}

export function useRecycleBinPage(
  page: number = 1,
  pageSize: number = DEFAULT_PAGE_SIZE,
  options?: {
    search?: string;
    entityType?: string;
    entityTypeNot?: string;
    deletedBy?: string;
    deletedByNot?: string;
    title?: string;
    titleNot?: string;
    deletedDate?: { operator: string; value: string };
    enabled?: boolean;
  }
): UseQueryResult<RecycleBinPage, Error> {
  const normalizedSearch = String(options?.search || '').trim();
  const normalizedEntityType = String(options?.entityType || 'all');

  return useQuery({
    queryKey: ['recycle-bin', 'page', page, pageSize, normalizedSearch, normalizedEntityType, options?.entityTypeNot, options?.deletedBy, options?.deletedByNot, options?.title, options?.titleNot, options?.deletedDate],
    queryFn: ({ signal }) =>
      fetchRecycleBinPage(page, pageSize, {
        search: normalizedSearch,
        entityType: normalizedEntityType,
        entityTypeNot: options?.entityTypeNot,
        deletedBy: options?.deletedBy,
        deletedByNot: options?.deletedByNot,
        title: options?.title,
        titleNot: options?.titleNot,
        deletedDate: options?.deletedDate,
      }, { signal }),
    enabled: options?.enabled ?? true,
    placeholderData: (previousData) => previousData,
    staleTime: 60 * 1000,
    refetchOnMount: false,
  });
}

export function useRecycleBinFilterOptions(): UseQueryResult<{ deletedByNames?: string[]; titles?: string[] }, Error> {
  return useQuery({
    queryKey: ['recycleBinFilterOptions'],
    queryFn: () => fetchRecycleBinFilterOptions(),
    staleTime: 5 * 60 * 1000,
  });
}

export function useProductImagesByIds(
  productIds: string[] | undefined
): UseQueryResult<Record<string, string>, Error> {
  const ids = Array.from(
    new Set((productIds || []).map((id) => String(id || '').trim()).filter(Boolean))
  ).sort();

  return useQuery({
    queryKey: ['product-images', ...ids],
    queryFn: async () => {
      const rows = await fetchProductImagesByIds(ids);
      return rows.reduce((acc, row) => {
        acc[row.id] = row.image || '';
        return acc;
      }, {} as Record<string, string>);
    },
    enabled: ids.length > 0,
    staleTime: 15 * 60 * 1000,
    refetchOnMount: false,
    refetchOnWindowFocus: false,
  });
}

// ========== CATEGORIES ==========

export function useCategories(type?: string, options?: { enabled?: boolean }): UseQueryResult<any[], Error> {
  return useQuery({
    queryKey: ['categories', type],
    queryFn: () => fetchCategories(type),
    staleTime: 60 * 60 * 1000, // 60 minutes for categories
    enabled: options?.enabled ?? true,
  });
}

export function useCategory(id: string | undefined): UseQueryResult<any | null, Error> {
  return useQuery({
    queryKey: ['category', id],
    queryFn: () => fetchCategoriesById(id || ''),
    enabled: !!id,
    staleTime: 60 * 60 * 1000,
  });
}

// ========== PAYMENT METHODS ==========

export function usePaymentMethods(activeOnly?: boolean, options?: { enabled?: boolean }): UseQueryResult<any[], Error> {
  return useQuery({
    queryKey: ['paymentMethods', activeOnly],
    queryFn: () => fetchPaymentMethods(activeOnly),
    staleTime: 60 * 60 * 1000, // 60 minutes for payment methods
    enabled: options?.enabled ?? true,
  });
}

export function usePaymentMethod(id: string | undefined): UseQueryResult<any | null, Error> {
  return useQuery({
    queryKey: ['paymentMethod', id],
    queryFn: () => fetchPaymentMethodById(id || ''),
    enabled: !!id,
    staleTime: 60 * 60 * 1000,
  });
}

// ========== UNITS ==========

export function useUnits(): UseQueryResult<any[], Error> {
  return useQuery({
    queryKey: ['units'],
    queryFn: fetchUnits,
    staleTime: 60 * 60 * 1000, // 60 minutes for units
  });
}

export function useUnit(id: string | undefined): UseQueryResult<any | null, Error> {
  return useQuery({
    queryKey: ['unit', id],
    queryFn: () => fetchUnitById(id || ''),
    enabled: !!id,
    staleTime: 60 * 60 * 1000,
  });
}

// ========== SETTINGS ==========

export function useCompanySettings(): UseQueryResult<CompanySettings, Error> {
  return useQuery({
    queryKey: ['settings', 'company'],
    queryFn: fetchCompanySettings,
    staleTime: 60 * 60 * 1000, // 60 minutes for settings
  });
}

export function useGlobalBranding(enabled: boolean = true): UseQueryResult<{ name: string; logo: string; version: string }, Error> {
  const cached = readGlobalBrandingCache();
  return useQuery({
    queryKey: ['settings', 'global-branding'],
    queryFn: async () => {
      const data = await fetchGlobalBranding();
      writeGlobalBrandingCache(data);
      return data;
    },
    initialData: cached?.data,
    initialDataUpdatedAt: cached?.cachedAt,
    staleTime: 30 * 1000,
    refetchInterval: enabled ? 30 * 1000 : false,
    refetchIntervalInBackground: false,
    refetchOnWindowFocus: true,
    enabled,
  });
}

export function useOrderSettings(): UseQueryResult<any, Error> {
  return useQuery({
    queryKey: ['settings', 'order'],
    queryFn: fetchOrderSettings,
    staleTime: 60 * 60 * 1000,
  });
}

export function useInvoiceSettings(): UseQueryResult<any, Error> {
  return useQuery({
    queryKey: ['settings', 'invoice'],
    queryFn: fetchInvoiceSettings,
    staleTime: 60 * 60 * 1000,
  });
}

export function useSystemDefaults(): UseQueryResult<any, Error> {
  const cached = readSystemDefaultsCache();
  return useQuery({
    queryKey: ['settings', 'defaults'],
    queryFn: async () => {
      const data = await fetchSystemDefaults();
      writeSystemDefaultsCache(data);
      db.settings.defaults = { ...db.settings.defaults, ...data };
      saveDb();
      return data;
    },
    initialData: cached?.data ?? db.settings.defaults,
    initialDataUpdatedAt: cached?.cachedAt ?? 0,
    staleTime: 5 * 60 * 1000,
    retry: 3,
    retryDelay: (attempt) => Math.min(1000 * (attempt + 1), 5000),
    refetchOnWindowFocus: true,
    refetchOnReconnect: true,
  });
}

export function useCapabilitySettings(enabled: boolean = true): UseQueryResult<CapabilitySettings, Error> {
  return useQuery({
    queryKey: ['settings', 'capabilities'],
    queryFn: fetchCapabilitySettings,
    staleTime: 5 * 60 * 1000,
    enabled,
  });
}

export function useMaintenanceStatus(enabled: boolean = true): UseQueryResult<MaintenanceStatus, Error> {
  return useQuery({
    queryKey: ['maintenance-status'],
    queryFn: fetchMaintenanceStatus,
    staleTime: 5000,
    refetchInterval: 10000,
    refetchOnWindowFocus: true,
    enabled,
  });
}

export function usePaymentGatewaySettings(enabled: boolean = true): UseQueryResult<PaymentGatewaySettings, Error> {
  return useQuery({
    queryKey: ['settings', 'payment-gateway'],
    queryFn: fetchPaymentGatewaySettings,
    staleTime: 60 * 60 * 1000,
    enabled,
  });
}

export function useAgentSettings(enabled: boolean = true): UseQueryResult<AgentSettings, Error> {
  return useQuery({
    queryKey: ['settings', 'agent'],
    queryFn: fetchAgentSettings,
    staleTime: 60 * 60 * 1000,
    enabled,
  });
}

export function useBusinessGrowthSettings(enabled: boolean = true) {
  return useQuery({
    queryKey: ['settings', 'business-growth'],
    queryFn: fetchBusinessGrowthSettings,
    staleTime: 60 * 60 * 1000,
    enabled,
  });
}

export function useLlmSettings(enabled: boolean = true): UseQueryResult<LlmSettings, Error> {
  return useQuery({
    queryKey: ['settings', 'llms'],
    queryFn: fetchLlmSettings,
    staleTime: 60 * 60 * 1000,
    enabled,
  });
}

export function useLeadsPage(params: { page?: number; pageSize?: number; search?: string; status?: string; statusOperator?: string; channel?: string; channelOperator?: string; name?: string; nameOperator?: string; phone?: string; phoneOperator?: string; orderChance?: string; orderChanceOperator?: string } = {}, enabled: boolean = true): UseQueryResult<{ data: Lead[]; count: number }, Error> {
  return useQuery({ queryKey: ['leads', params], queryFn: ({ signal }) => fetchLeadsPage(params, { signal }), staleTime: 2_000, refetchInterval: enabled ? 5_000 : false, enabled });
}

export function useLead(leadId: string | null | undefined, enabled: boolean = true): UseQueryResult<Lead, Error> {
  return useQuery({ queryKey: ['lead', leadId], queryFn: () => fetchLeadById(leadId || ''), enabled: enabled && Boolean(leadId), staleTime: 2_000 });
}

export function useLeadIntelligence(params: { leadId?: string; channel?: string; contactId?: string }, enabled: boolean = true): UseQueryResult<Lead, Error> {
  const key = params.leadId || `${params.channel || ''}:${params.contactId || ''}`;
  return useQuery({ queryKey: ['lead-intelligence', key], queryFn: () => fetchLeadIntelligence(params), enabled: enabled && Boolean(params.leadId || (params.channel && params.contactId)), staleTime: 5_000, refetchOnWindowFocus: true });
}

export function useBeSmartSettings(enabled: boolean = true): UseQueryResult<BeSmartSettings, Error> {
  return useQuery({
    queryKey: ['settings', 'be-smart'],
    queryFn: fetchBeSmartSettings,
    staleTime: 5 * 60 * 1000,
    enabled,
  });
}

export function useBusinessRecommendations(enabled: boolean = true) {
  return useQuery({
    queryKey: ['business-recommendations'],
    queryFn: fetchBusinessRecommendations,
    staleTime: 5 * 60 * 1000,
    enabled,
  });
}

export function useLocalUsageSummary(enabled: boolean = true): UseQueryResult<LocalUsageSummary, Error> {
  return useQuery({
    queryKey: ['local-usage-summary'],
    queryFn: fetchLocalUsageSummary,
    staleTime: 2 * 60 * 1000,
    enabled,
  });
}

export function useMyNotifications(enabled: boolean = true): UseQueryResult<NotificationListResponse, Error> {
  const currentUser = db.currentUser ?? null;
  const { isOnline } = useNetwork();
  const isPageVisible = usePageVisibility();
  const canPoll = enabled && !!currentUser?.id && isOnline && isPageVisible;
  const userId = currentUser?.id ?? '';
  const role = currentUser?.role ?? '';
  const cached = userId ? readNotificationSummaryCache(userId, role) : null;

  return useQuery({
    queryKey: ['notifications', 'me', currentUser?.id, currentUser?.role],
    queryFn: async () => {
      const data = await fetchMyNotifications();
      writeNotificationSummaryCache(userId, role, data);
      return data;
    },
    initialData: cached?.data,
    initialDataUpdatedAt: cached?.cachedAt,
    staleTime: 5 * 60 * 1000,
    refetchInterval: canPoll ? 5 * 1000 : false,
    refetchIntervalInBackground: false,
    refetchOnWindowFocus: true,
    refetchOnReconnect: true,
    refetchOnMount: true,
    enabled: enabled && !!currentUser?.id,
  });
}

export function useMyNotificationsPaginated(
  page: number = 1,
  pageSize: number = 10,
  options?: {
    enabled?: boolean;
    staleTime?: number;
    refetchInterval?: number | false;
    refetchIntervalInBackground?: boolean;
    refetchOnWindowFocus?: boolean;
    refetchOnReconnect?: boolean;
    refetchOnMount?: boolean | 'always';
  }
): UseQueryResult<NotificationListPageResponse, Error> {
  const currentUser = db.currentUser ?? null;
  const { isOnline } = useNetwork();
  const effectiveRefetchInterval = isOnline ? (options?.refetchInterval ?? false) : false;
  const userId = currentUser?.id ?? '';
  const role = currentUser?.role ?? '';
  const cached = page === 1 && userId ? readNotificationFirstPageCache(userId, role) : null;

  return useQuery({
    queryKey: ['notifications', 'me', 'paginated', page, pageSize, currentUser?.id, currentUser?.role],
    queryFn: async () => {
      const data = await fetchMyNotificationsPaginated(page, pageSize);
      if (page === 1) writeNotificationFirstPageCache(userId, role, data);
      return data;
    },
    initialData: cached?.data,
    initialDataUpdatedAt: cached?.cachedAt,
    placeholderData: (previousData) => previousData,
    staleTime: options?.staleTime ?? 5 * 60 * 1000,
    refetchInterval: effectiveRefetchInterval,
    refetchIntervalInBackground: options?.refetchIntervalInBackground ?? true,
    refetchOnWindowFocus: options?.refetchOnWindowFocus ?? false,
    refetchOnReconnect: options?.refetchOnReconnect ?? true,
    refetchOnMount: options?.refetchOnMount ?? true,
    enabled: (options?.enabled ?? true) && !!currentUser?.id,
  });
}

export function useAllNotifications(enabled: boolean = true): UseQueryResult<AppNotification[], Error> {
  const currentUser = db.currentUser ?? null;
  const { isOnline } = useNetwork();
  const isPageVisible = usePageVisibility();
  const canPoll = enabled && !!currentUser?.id && isOnline && isPageVisible;

  return useQuery({
    queryKey: ['notifications', 'all', currentUser?.id, currentUser?.role],
    queryFn: fetchAllNotifications,
    staleTime: 30 * 1000,
    refetchInterval: canPoll ? 5 * 1000 : false,
    refetchIntervalInBackground: false,
    refetchOnWindowFocus: true,
    refetchOnReconnect: true,
    refetchOnMount: true,
    enabled: enabled && !!currentUser?.id,
  });
}

export function useNotificationHistoryPage(
  page: number = 1,
  pageSize: number = 12,
  options?: {
    enabled?: boolean;
    staleTime?: number;
    refetchOnWindowFocus?: boolean;
    refetchOnReconnect?: boolean;
    refetchOnMount?: boolean | 'always';
  }
): UseQueryResult<NotificationListPageResponse, Error> {
  const currentUser = db.currentUser ?? null;

  return useQuery({
    queryKey: ['notifications', 'history', page, pageSize, currentUser?.id, currentUser?.role],
    queryFn: () => fetchNotificationHistoryPage(page, pageSize),
    placeholderData: (previousData) => previousData,
    staleTime: options?.staleTime ?? 30 * 1000,
    refetchOnWindowFocus: options?.refetchOnWindowFocus ?? true,
    refetchOnReconnect: options?.refetchOnReconnect ?? true,
    refetchOnMount: options?.refetchOnMount ?? true,
    enabled: (options?.enabled ?? true) && !!currentUser?.id,
  });
}

export function useNotificationById(id: string | undefined, enabled: boolean = true): UseQueryResult<NotificationDetailResponse | null, Error> {
  const currentUser = db.currentUser ?? null;

  return useQuery({
    queryKey: ['notification', id, currentUser?.id, currentUser?.role],
    queryFn: () => fetchNotificationById(id || ''),
    enabled: enabled && !!currentUser?.id && !!id,
    staleTime: 30 * 1000,
    refetchOnWindowFocus: true,
    refetchOnReconnect: true,
  });
}

export function useDeployments(enabled: boolean = true): UseQueryResult<Array<{ slug: string; name: string; domain?: string | null; planKey?: string }>, Error> {
  const currentUser = db.currentUser ?? null;

  return useQuery({
    queryKey: ['deployments', currentUser?.id],
    queryFn: () => fetchDeployments(),
    enabled: enabled && !!currentUser?.id,
    staleTime: 5 * 60 * 1000,
    refetchOnWindowFocus: false,
    refetchOnReconnect: true,
  });
}

export function useServiceSubscriptionOverview(enabled: boolean = true): UseQueryResult<ServiceSubscriptionOverview, Error> {
  const currentUser = db.currentUser ?? null;
  const { isOnline } = useNetwork();
  const isPageVisible = usePageVisibility();
  const isAdminAccessUser = hasAdminAccess(currentUser?.role);
  const refetchInterval = isAdminAccessUser ? 2 * 60 * 1000 : false;
  const canPoll = enabled && !!currentUser?.id && isOnline && isPageVisible && refetchInterval !== false;

  return useQuery({
    queryKey: ['service-subscription', currentUser?.id, currentUser?.role],
    queryFn: fetchServiceSubscriptionOverview,
    staleTime: isAdminAccessUser ? 2 * 60 * 1000 : 10 * 60 * 1000,
    refetchInterval: canPoll ? refetchInterval : false,
    refetchIntervalInBackground: false,
    refetchOnWindowFocus: isAdminAccessUser,
    refetchOnReconnect: true,
    refetchOnMount: true,
    enabled: enabled && !!currentUser?.id,
  });
}

export function useCourierSettings(): UseQueryResult<CourierSettings, Error> {
  return useQuery({
    queryKey: ['settings', 'courier'],
    queryFn: fetchCourierSettings,
    staleTime: 0,
    refetchOnMount: 'always',
    refetchOnWindowFocus: true,
  });
}

export function useMetaAdsConnectionStatus(enabled: boolean = true): UseQueryResult<any, Error> {
  return useQuery({
    queryKey: ['meta-ads', 'connection-status'],
    queryFn: fetchMetaAdsConnectionStatus,
    staleTime: 60 * 1000,
    enabled,
  });
}

export function useWhatsAppSettings(enabled: boolean = true): UseQueryResult<WhatsAppSettings, Error> {
  return useQuery({
    queryKey: ['whatsapp', 'settings'],
    queryFn: fetchWhatsAppSettings,
    staleTime: 60 * 1000,
    enabled,
  });
}

export function useWhatsAppContacts(params?: { search?: string; filter?: 'all' | 'unread' | 'handoff'; page?: number; pageSize?: number }, enabled: boolean = true): UseQueryResult<{ data: WhatsAppContact[]; count: number; configured: boolean }, Error> {
  return useQuery({
    queryKey: ['whatsapp', 'contacts', params || {}],
    queryFn: ({ signal }) => fetchWhatsAppContacts(params, { signal }),
    staleTime: 2 * 1000,
    refetchInterval: enabled ? 5000 : false,
    enabled,
  });
}

function mergeConversationMessageUpdates<T extends { id: string; messageAt?: string | null; createdAt?: string | null }>(current: T[], updates: T[]): T[] {
  const messages = new Map(current.map((message) => [message.id, message]));
  const latestLoadedAt = current.reduce((latest, message) => {
    const at = String(message.messageAt || message.createdAt || '');
    return at > latest ? at : latest;
  }, '');
  updates.forEach((message) => {
    if (messages.has(message.id)) {
      messages.set(message.id, message);
      return;
    }
    const at = String(message.messageAt || message.createdAt || '');
    if (!latestLoadedAt || at >= latestLoadedAt) messages.set(message.id, message);
  });
  return Array.from(messages.values()).sort((left, right) => String(left.messageAt || left.createdAt || '').localeCompare(String(right.messageAt || right.createdAt || '')) || left.id.localeCompare(right.id));
}

export function useWhatsAppMessages(contactId: string | null, enabled: boolean = true): UseQueryResult<{ contact: WhatsAppContact; data: WhatsAppMessage[]; incremental?: boolean; cursor?: { updatedAt: string; id: string }; hasOlder?: boolean; olderCursor?: { messageAt: string; id: string } | null }, Error> {
  const queryClient = useQueryClient();
  const queryKey = ['whatsapp', 'messages', contactId] as const;
  return useQuery({
    queryKey,
    queryFn: async ({ signal }) => {
      const cached = queryClient.getQueryData<{ contact: WhatsAppContact; data: WhatsAppMessage[]; cursor?: { updatedAt: string; id: string }; hasOlder?: boolean; olderCursor?: { messageAt: string; id: string } | null }>(queryKey);
      const response = await fetchWhatsAppMessages(contactId || '', cached?.cursor, { signal });
      if (!response.incremental || !cached) return response;
      const current = queryClient.getQueryData<typeof cached>(queryKey) || cached;
      const data = mergeConversationMessageUpdates(current.data, response.data);
      return { ...response, contact: response.contact || current.contact, data, hasOlder: current.hasOlder, olderCursor: current.olderCursor };
    },
    staleTime: 2 * 1000,
    refetchInterval: enabled && Boolean(contactId) ? 5000 : false,
    enabled: enabled && Boolean(contactId),
  });
}

export function useWhatsAppTemplates(enabled: boolean = false): UseQueryResult<{ data: Array<{ id: string; name: string; language: string; status: string; category: string; components?: any[] }> }, Error> {
  return useQuery({
    queryKey: ['whatsapp', 'templates'],
    queryFn: fetchWhatsAppTemplates,
    staleTime: 5 * 60 * 1000,
    enabled,
  });
}

export function useMessengerSettings(enabled: boolean = true): UseQueryResult<MessengerSettings, Error> {
  return useQuery({ queryKey: ['messenger', 'settings'], queryFn: fetchMessengerSettings, staleTime: 60 * 1000, enabled });
}

export function useMessengerProfile(enabled: boolean = true): UseQueryResult<MessengerProfileSettings, Error> {
  return useQuery({ queryKey: ['messenger', 'profile'], queryFn: fetchMessengerProfile, staleTime: 60 * 1000, enabled });
}

export function useMessengerContacts(params?: { search?: string; filter?: 'all' | 'unread' | 'handoff'; channel?: 'all' | 'messenger' | 'instagram'; page?: number; pageSize?: number }, enabled: boolean = true): UseQueryResult<{ data: MessengerContact[]; count: number; configured: boolean; instagramLinked: boolean }, Error> {
  return useQuery({ queryKey: ['messenger', 'contacts', params || {}], queryFn: ({ signal }) => fetchMessengerContacts(params, { signal }), staleTime: 2 * 1000, refetchInterval: enabled ? 5000 : false, enabled });
}

export function useMessengerMessages(contactId: string | null, enabled: boolean = true): UseQueryResult<{ contact: MessengerContact; data: MessengerMessage[]; incremental?: boolean; cursor?: { updatedAt: string; id: string }; hasOlder?: boolean; olderCursor?: { messageAt: string; id: string } | null }, Error> {
  const queryClient = useQueryClient();
  const queryKey = ['messenger', 'messages', contactId] as const;
  return useQuery({
    queryKey,
    queryFn: async ({ signal }) => {
      const cached = queryClient.getQueryData<{ contact: MessengerContact; data: MessengerMessage[]; cursor?: { updatedAt: string; id: string }; hasOlder?: boolean; olderCursor?: { messageAt: string; id: string } | null }>(queryKey);
      const response = await fetchMessengerMessages(contactId || '', cached?.cursor, { signal });
      if (!response.incremental || !cached) return response;
      const current = queryClient.getQueryData<typeof cached>(queryKey) || cached;
      const data = mergeConversationMessageUpdates(current.data, response.data);
      return { ...response, contact: response.contact || current.contact, data, hasOlder: current.hasOlder, olderCursor: current.olderCursor };
    },
    staleTime: 2 * 1000,
    refetchInterval: enabled && Boolean(contactId) ? 4000 : false,
    enabled: enabled && Boolean(contactId),
  });
}

export function useMetaAdsSettings(enabled: boolean = true): UseQueryResult<MetaAdsSettings, Error> {
  return useQuery({
    queryKey: ['meta-ads', 'settings'],
    queryFn: fetchMetaAdsSettings,
    staleTime: 60 * 1000,
    enabled,
  });
}

export function useMarketingDashboard(
  filters?: { from?: string; to?: string },
  enabled: boolean = true
): UseQueryResult<MarketingDashboardResponse, Error> {
  const normalized = {
    from: String(filters?.from || ''),
    to: String(filters?.to || ''),
  };
  return useQuery({
    queryKey: ['meta-ads', 'marketing-dashboard', normalized],
    queryFn: () => fetchMarketingDashboard(normalized),
    staleTime: 30 * 1000,
    refetchOnWindowFocus: true,
    enabled: enabled && Boolean(normalized.from && normalized.to),
  });
}

export function useMetaAds(
  filters?: {
    businessId?: string;
    businessOperator?: string;
    adAccountId?: string;
    adAccountOperator?: string;
    campaignId?: string;
    campaignOperator?: string;
    status?: string;
    statusOperator?: string;
    from?: string;
    to?: string;
    search?: string;
    searchOperator?: string;
    rawSearch?: string;
    page?: number;
    pageSize?: number;
  },
  enabled: boolean = true
): UseQueryResult<any, Error> {
  const normalizedFilters = {
    businessId: String(filters?.businessId || ''),
    businessOperator: String(filters?.businessOperator || '='),
    adAccountId: String(filters?.adAccountId || ''),
    adAccountOperator: String(filters?.adAccountOperator || '='),
    campaignId: String(filters?.campaignId || ''),
    campaignOperator: String(filters?.campaignOperator || '='),
    status: String(filters?.status || ''),
    statusOperator: String(filters?.statusOperator || '='),
    from: String(filters?.from || ''),
    to: String(filters?.to || ''),
    search: String(filters?.search || '').trim(),
    searchOperator: String(filters?.searchOperator || 'contains'),
    rawSearch: String(filters?.rawSearch || '').trim(),
    page: Math.max(1, Number(filters?.page || 1)),
    pageSize: Math.max(1, Math.min(100, Number(filters?.pageSize || 24))),
  };

  return useQuery({
    queryKey: ['meta-ads', 'list', normalizedFilters],
    queryFn: ({ signal }) => fetchMetaAds(normalizedFilters, { signal }),
    staleTime: 30 * 1000,
    refetchOnWindowFocus: true,
    enabled,
  });
}

export function useMetaAdOptions(
  enabled: boolean = true,
  params: { search?: string; activeOnly?: boolean; limit?: number } = {},
): UseQueryResult<{ ads: Array<{ id: string; metaAdId: string; name: string; status: string; platformName: string }> }, Error> {
  return useQuery({
    queryKey: ['meta-ads', 'options', params],
    queryFn: ({ signal }) => fetchMetaAdOptions(params, { signal }),
    staleTime: 15 * 60 * 1000,
    refetchOnWindowFocus: false,
    enabled,
  });
}

export function useMetaAd(id: string | undefined, enabled: boolean = true): UseQueryResult<any | null, Error> {
  return useQuery({
    queryKey: ['meta-ads', 'detail', id],
    queryFn: () => fetchMetaAdById(id || ''),
    enabled: enabled && !!id,
    staleTime: 30 * 1000,
    refetchOnWindowFocus: true,
  });
}

export function useMetaAdsSyncCache(enabled: boolean = true): UseQueryResult<any, Error> {
  return useQuery({
    queryKey: ['meta-ads', 'sync-cache'],
    queryFn: fetchMetaAdsSyncCache,
    staleTime: 10 * 1000,
    enabled,
  });
}

export function useMetaAdsSyncStatus(enabled: boolean = true): UseQueryResult<{ lastSyncedAt: string | null; lastManualSyncAt: string | null; syncDurationMs: number | null; cooldownRemainingSeconds: number }, Error> {
  return useQuery({
    queryKey: ['meta-ads', 'sync-status'],
    queryFn: fetchMetaAdsSyncStatus,
    staleTime: 5 * 1000,
    refetchInterval: 10 * 1000,
    enabled,
  });
}

// ========== VOICE SURVEY ==========

export function useVoiceSurveySettings(enabled: boolean = true): UseQueryResult<VoiceSurveySettings, Error> {
  return useQuery({
    queryKey: ['settings', 'voice-survey'],
    queryFn: fetchVoiceSurveySettings,
    staleTime: 5 * 60 * 1000,
    enabled,
  });
}

export function useVoiceSurveyIntegrationSettings(enabled: boolean = true): UseQueryResult<VoiceSurveyIntegrationSettings, Error> {
  return useQuery({
    queryKey: ['settings', 'voice-survey-integration'],
    queryFn: fetchVoiceSurveyIntegrationSettings,
    staleTime: 5 * 60 * 1000,
    enabled,
  });
}

export function useSmsSettings(enabled: boolean = true) { return useQuery({ queryKey: ['settings', 'sms'], queryFn: fetchSmsSettings, staleTime: 0, refetchOnMount: 'always', enabled }); }
export function useSmsBalance(enabled: boolean = true) { return useQuery({ queryKey: ['sms', 'balance'], queryFn: fetchSmsBalance, staleTime: 30 * 1000, enabled }); }
export function useSmsSummary(enabled: boolean = true) { return useQuery({ queryKey: ['sms', 'summary'], queryFn: fetchSmsSummary, staleTime: 30 * 1000, enabled }); }
export function useSmsHistory(enabled: boolean = true) { return useQuery({ queryKey: ['sms', 'history'], queryFn: fetchSmsHistory, staleTime: 30 * 1000, enabled }); }
export function useSmsRechargeHistory(enabled: boolean = true) { return useQuery({ queryKey: ['sms', 'recharges'], queryFn: fetchSmsRechargeHistory, staleTime: 30 * 1000, enabled }); }

export function useOrderSurveyStatus(orderId: string | undefined, enabled: boolean = true): UseQueryResult<OrderSurveySnapshot, Error> {
  const { isOnline } = useNetwork();
  const isPageVisible = usePageVisibility();
  const canPoll = enabled && !!orderId && isOnline && isPageVisible;

  return useQuery({
    queryKey: ['survey', 'order-status', orderId],
    queryFn: () => fetchOrderSurveyStatus(orderId || ''),
    enabled: enabled && !!orderId,
    staleTime: 1000,
    refetchInterval: (query) => {
      if (!canPoll) return false;
      const status = query.state.data?.surveyStatus || '';
      return ['completed', 'failed', 'skipped'].includes(status) ? false : 3000;
    },
    refetchIntervalInBackground: false,
    refetchOnWindowFocus: true,
    refetchOnReconnect: true,
  });
}

export function useSurveyBalance(enabled: boolean = true) {
  return useQuery({
    queryKey: ['survey', 'balance'],
    queryFn: fetchSurveyBalance,
    staleTime: 60 * 1000,
    refetchInterval: 5 * 60 * 1000,
    enabled,
  });
}

export function useSurveyHistory(params: { startDate?: string; endDate?: string; page?: number; pageSize?: number }, enabled: boolean = true) {
  return useQuery({
    queryKey: ['survey', 'history', params.startDate, params.endDate, params.page, params.pageSize],
    queryFn: () => fetchSurveyHistory(params),
    staleTime: 30 * 1000,
    enabled,
  });
}

export function useSurveySummary(enabled: boolean = true) {
  return useQuery({
    queryKey: ['survey', 'summary'],
    queryFn: fetchSurveySummary,
    staleTime: 30 * 1000,
    enabled,
  });
}

export function useRechargeHistory(enabled: boolean = true) {
  return useQuery({
    queryKey: ['survey', 'recharges'],
    queryFn: fetchRechargeHistory,
    staleTime: 30 * 1000,
    enabled,
  });
}

export function useDeveloperNotes(enabled: boolean = true) {
  return useQuery({
    queryKey: ['developer', 'notes'],
    queryFn: fetchDeveloperNotes,
    staleTime: 60 * 1000,
    enabled,
  });
}

export function useEmailSettings(enabled: boolean = true) {
  return useQuery({
    queryKey: ['developer', 'email-settings'],
    queryFn: fetchEmailSettings,
    staleTime: 5 * 60 * 1000,
    enabled,
  });
}

export function usePermissionsSettings(enabled: boolean = true): UseQueryResult<PermissionsSettings, Error> {
  return useQuery({
    queryKey: ['settings', 'permissions'],
    queryFn: fetchPermissionsSettings,
    staleTime: 60 * 60 * 1000,
    enabled,
  });
}

export function useDashboardSettings(enabled: boolean = true): UseQueryResult<DashboardSettings, Error> {
  return useQuery({
    queryKey: ['settings', 'dashboards'],
    queryFn: fetchDashboardSettings,
    staleTime: 60 * 60 * 1000,
    enabled,
  });
}

export function usePayrollSettings(): UseQueryResult<PayrollSettings, Error> {
  return useQuery({
    queryKey: ['settings', 'payroll'],
    queryFn: fetchPayrollSettings,
    staleTime: 60 * 60 * 1000,
  });
}

export function usePayrollEmployees(enabled: boolean = true): UseQueryResult<User[], Error> {
  return useQuery({
    queryKey: ['payroll', 'employees'],
    queryFn: fetchPayrollEmployees,
    staleTime: 15 * 60 * 1000,
    enabled,
  });
}

export function usePayrollSummaries(
  periodStart: string | undefined,
  periodEnd: string | undefined,
  employeeId?: string
): UseQueryResult<PayrollSummaryRow[], Error> {
  const currentUser = db.currentUser ?? null;

  return useQuery({
    queryKey: ['payroll', 'summaries', periodStart, periodEnd, employeeId, currentUser?.id, currentUser?.role],
    queryFn: () =>
      fetchPayrollSummaries({
        periodStart: periodStart || '',
        periodEnd: periodEnd || '',
        employeeId,
        currentUser,
      }),
    enabled: !!currentUser?.id && !!periodStart && !!periodEnd,
    staleTime: 60 * 1000,
    refetchOnMount: false,
  });
}

export function usePayrollHistory(
  paidAtFrom?: string,
  paidAtTo?: string,
  employeeId?: string,
  enabled: boolean = true
): UseQueryResult<PayrollPayment[], Error> {
  const currentUser = db.currentUser ?? null;

  return useQuery({
    queryKey: ['payroll', 'history', paidAtFrom, paidAtTo, employeeId, currentUser?.id, currentUser?.role],
    queryFn: () =>
      fetchPayrollHistory({
        paidAtFrom,
        paidAtTo,
        employeeId,
        currentUser,
      }),
    enabled: enabled && !!currentUser?.id,
    staleTime: 60 * 1000,
    refetchOnMount: false,
  });
}

export function useDeliveryPersonPayrollSummaries(periodStart?: string, periodEnd?: string, enabled: boolean = true): UseQueryResult<DeliveryPersonPayrollSummary[], Error> {
  return useQuery({
    queryKey: ['delivery-person-payroll', 'summaries', periodStart, periodEnd],
    queryFn: () => fetchDeliveryPersonPayrollSummaries({ periodStart: periodStart || '', periodEnd: periodEnd || '' }),
    enabled: enabled && !!periodStart && !!periodEnd,
    staleTime: 60 * 1000,
  });
}

export function useDeliveryPersonPayrollCreditsPage(page: number, pageSize: number, enabled: boolean = true) {
  return useQuery({
    queryKey: ['delivery-person-payroll', 'credits', page, pageSize],
    queryFn: () => fetchDeliveryPersonPayrollCreditsPage(page, pageSize),
    enabled,
    staleTime: 60 * 1000,
  });
}

export function useDeliveryPersonPayrollPaymentsPage(page: number, pageSize: number, enabled: boolean = true) {
  return useQuery({
    queryKey: ['delivery-person-payroll', 'payments', page, pageSize],
    queryFn: () => fetchDeliveryPersonPayrollPaymentsPage(page, pageSize),
    enabled,
    staleTime: 60 * 1000,
  });
}

export function useWalletSettings(options?: { enabled?: boolean }): UseQueryResult<WalletSettings, Error> {
  return useQuery({
    queryKey: ['settings', 'wallet'],
    queryFn: fetchWalletSettings,
    staleTime: 60 * 60 * 1000,
    enabled: options?.enabled ?? true,
  });
}

export function useEmployeeWalletCards(
  enabled: boolean = true
): UseQueryResult<WalletBalanceCard[], Error> {
  const currentUser = db.currentUser ?? null;

  return useQuery({
    queryKey: ['wallet', 'cards', currentUser?.id, currentUser?.role],
    queryFn: () =>
      fetchEmployeeWalletCards({
        currentUser,
      }),
    enabled: enabled && !!currentUser?.id,
    staleTime: 60 * 1000,
    refetchOnMount: false,
  });
}

export function useEmployeeWalletCardsPage(
  page: number = 1,
  pageSize: number = DEFAULT_PAGE_SIZE,
  options?: {
    search?: string;
    enabled?: boolean;
  }
): UseQueryResult<WalletBalanceCardPage, Error> {
  const currentUser = db.currentUser ?? null;
  const normalizedSearch = String(options?.search || '').trim();

  return useQuery({
    queryKey: ['wallet', 'cards', 'page', page, pageSize, normalizedSearch, currentUser?.id, currentUser?.role],
    queryFn: () =>
      fetchEmployeeWalletCardsPage(page, pageSize, {
        search: normalizedSearch,
        currentUser,
      }),
    enabled: (options?.enabled ?? true) && !!currentUser?.id,
    placeholderData: (previousData) => previousData,
    staleTime: 60 * 1000,
    refetchOnMount: false,
  });
}

export function useMyWallet(enabled: boolean = true): UseQueryResult<WalletBalanceCard | null, Error> {
  const currentUser = db.currentUser ?? null;

  return useQuery({
    queryKey: ['wallet', 'me', currentUser?.id, currentUser?.role],
    queryFn: () =>
      fetchMyWallet({
        currentUser,
      }),
    enabled: enabled && !!currentUser?.id,
    staleTime: 60 * 1000,
    refetchOnMount: false,
  });
}

export function useWalletActivity(
  employeeId?: string,
  enabled: boolean = true,
  entryTypes?: WalletEntryType[]
): UseQueryResult<WalletActivityEntry[], Error> {
  const currentUser = db.currentUser ?? null;

  return useQuery({
    queryKey: ['wallet', 'activity', employeeId, currentUser?.id, currentUser?.role, entryTypes?.join(',') || 'all'],
    queryFn: () =>
      fetchWalletActivity({
        employeeId,
        currentUser,
        entryTypes,
      }),
    enabled: enabled && !!currentUser?.id,
    staleTime: 60 * 1000,
    refetchOnMount: false,
  });
}

export function useWalletActivityPage(
  page: number = 1,
  pageSize: number = DEFAULT_PAGE_SIZE,
  options?: {
    employeeId?: string;
    enabled?: boolean;
    entryTypes?: WalletEntryType[];
  }
): UseQueryResult<{ data: WalletActivityEntry[]; count: number }, Error> {
  const currentUser = db.currentUser ?? null;

  return useQuery({
    queryKey: [
      'wallet',
      'activity',
      'page',
      page,
      pageSize,
      options?.employeeId,
      currentUser?.id,
      currentUser?.role,
      options?.entryTypes?.join(',') || 'all',
    ],
    queryFn: () =>
      fetchWalletActivityPage(page, pageSize, {
        employeeId: options?.employeeId,
        currentUser,
        entryTypes: options?.entryTypes,
      }),
    enabled: (options?.enabled ?? true) && !!currentUser?.id,
    placeholderData: (previousData) => previousData,
    staleTime: 60 * 1000,
    refetchOnMount: false,
  });
}

// ========== META ADS INSIGHTS ==========

export function useMetaAdInsightsDaily(id: string | undefined, enabled = true) {
  return useQuery({
    queryKey: ['meta-ads', 'insights', 'daily', id],
    queryFn: () => fetchMetaAdInsightsDaily(id || ''),
    enabled: !!id && enabled,
    staleTime: 5 * 60 * 1000,
  });
}

export function useMetaAdInsightsDemographics(id: string | undefined, enabled = true) {
  return useQuery({
    queryKey: ['meta-ads', 'insights', 'demographics', id],
    queryFn: () => fetchMetaAdInsightsDemographics(id || ''),
    enabled: !!id && enabled,
    staleTime: 5 * 60 * 1000,
  });
}

export function useMetaAdInsightsPlacements(id: string | undefined, enabled = true) {
  return useQuery({
    queryKey: ['meta-ads', 'insights', 'placements', id],
    queryFn: () => fetchMetaAdInsightsPlacements(id || ''),
    enabled: !!id && enabled,
    staleTime: 5 * 60 * 1000,
  });
}

export function useMetaAdInsightsDevices(id: string | undefined, enabled = true) {
  return useQuery({
    queryKey: ['meta-ads', 'insights', 'devices', id],
    queryFn: () => fetchMetaAdInsightsDevices(id || ''),
    enabled: !!id && enabled,
    staleTime: 5 * 60 * 1000,
  });
}

// ===== Batch Management Queries =====

import {
  fetchBatchesPage,
  fetchBatchById,
  fetchBatchCategories,
  fetchBatchEventTypes,
  fetchBatchEventsPage,
} from '../services/supabaseQueries';

export function useBatchesPage(
  page: number,
  pageSize: number,
  searchQuery?: string,
  categoryId?: string,
  filters?: {
    createdByIds?: string[];
    createdByNotIds?: string[];
    name?: string;
    nameNot?: string;
    categoryNot?: string;
    sku?: string;
    skuNot?: string;
    population?: { operator: string; value: string };
    salePrice?: { operator: string; value: string };
    purchasePrice?: { operator: string; value: string };
    averageAge?: { operator: string; value: string };
  },
) {
  return useQuery({
    queryKey: ['batches', page, pageSize, searchQuery, categoryId, filters],
    queryFn: () => fetchBatchesPage(page, pageSize, searchQuery, categoryId, filters),
    placeholderData: (previousData) => previousData,
    staleTime: 15 * 60 * 1000,
  });
}

export function useBatch(id: string | undefined) {
  return useQuery({
    queryKey: ['batch', id],
    queryFn: () => fetchBatchById(id || ''),
    enabled: !!id,
    staleTime: 15 * 60 * 1000,
  });
}

export function useBatchCategories() {
  return useQuery({
    queryKey: ['batch-categories'],
    queryFn: fetchBatchCategories,
    staleTime: 15 * 60 * 1000,
  });
}

export function useBatchEventTypes() {
  return useQuery({
    queryKey: ['batch-event-types'],
    queryFn: fetchBatchEventTypes,
    staleTime: 15 * 60 * 1000,
  });
}

export function useBatchEventsPage(
  page: number,
  pageSize: number,
  filters?: { batchId?: string; eventTypeId?: string; dateFrom?: string; dateTo?: string },
  dynamicFilters?: {
    batchNotIds?: string[];
    eventTypeNotIds?: string[];
    populationChange?: { operator: string; value: string };
    expenseAmount?: { operator: string; value: string };
    createdByIds?: string[];
    createdByNotIds?: string[];
  },
) {
  return useQuery({
    queryKey: ['batch-events', page, pageSize, filters, dynamicFilters],
    queryFn: () => fetchBatchEventsPage(page, pageSize, filters, dynamicFilters),
    placeholderData: (previousData) => previousData,
    staleTime: 15 * 60 * 1000,
  });
}

// ===== Developer Webhook Event Queries =====

import {
  fetchWebhookEventsPage,
  fetchWebhookEventDetail,
  fetchCourierTrackingEvents,
  type WebhookEventFilters,
  type WebhookEventDynamicFilters,
} from '../services/supabaseQueries';

export function useWebhookEventsPage(
  page: number,
  pageSize: number,
  filters?: WebhookEventFilters,
  dynamicFilters?: WebhookEventDynamicFilters,
) {
  return useQuery({
    queryKey: ['webhook-events', page, pageSize, filters, dynamicFilters],
    queryFn: () => fetchWebhookEventsPage(page, pageSize, filters, dynamicFilters),
    placeholderData: (previousData) => previousData,
    staleTime: 30 * 1000,
  });
}

export function useWebhookEventDetail(id: string | null) {
  return useQuery({
    queryKey: ['webhook-event', id],
    queryFn: () => fetchWebhookEventDetail(id || ''),
    enabled: !!id,
    staleTime: 30 * 1000,
  });
}

export function useCourierTrackingEvents(orderId: string) {
  return useQuery({
    queryKey: ['courier-tracking-events', orderId],
    queryFn: () => fetchCourierTrackingEvents(orderId || ''),
    enabled: !!orderId,
    staleTime: 60 * 1000,
  });
}
