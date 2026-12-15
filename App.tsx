import React, { Suspense, lazy, useEffect } from 'react';
import { HashRouter, Routes, Route, Navigate, useLocation } from 'react-router-dom';
import { useAuth } from './src/contexts/AuthProvider';
import { AuthProvider } from './src/contexts/AuthProvider';
import { ToastProvider } from './src/contexts/ToastContext';
import { SearchProvider } from './src/contexts/SearchContext';
import { RealtimeProvider } from './src/contexts/RealtimeProvider';
import { NetworkProvider } from './src/contexts/NetworkProvider';
import { ApiError } from './src/services/apiClient';
import Layout from './components/Layout';
import ToastContainer from './components/ToastContainer';
import NetworkStatusBanner from './components/NetworkStatusBanner';
import { WRITE_FREEZE_ENABLED } from './src/config/incidentMode';
import GlobalApiEventWatcher from './src/components/GlobalApiEventWatcher';
import FeatureLocked from './src/components/FeatureLocked';
import { SubscriptionReadOnlyProvider, useSubscriptionReadOnly } from './src/contexts/SubscriptionReadOnlyContext';
import { BrandingProvider } from './src/contexts/BrandingProvider';

type PreloadableComponent<T extends React.ComponentType<any>> = React.LazyExoticComponent<T> & {
  preload: () => Promise<unknown>;
};

function lazyPage<T extends React.ComponentType<any>>(
  importer: () => Promise<{ default: T }>
): PreloadableComponent<T> {
  const Component = lazy(importer) as PreloadableComponent<T>;
  Component.preload = importer;
  return Component;
}

function scheduleIdlePreload(task: () => void): () => void {
  if (typeof window === 'undefined') {
    return () => {};
  }

  const idleApi = window as Window & {
    requestIdleCallback?: (callback: () => void, options?: { timeout?: number }) => number;
    cancelIdleCallback?: (handle: number) => void;
  };

  if (typeof idleApi.requestIdleCallback === 'function') {
    const handle = idleApi.requestIdleCallback(task, { timeout: 2000 });
    return () => idleApi.cancelIdleCallback?.(handle);
  }

  const timer = window.setTimeout(task, 600);
  return () => window.clearTimeout(timer);
}


import { hasAdminAccess, isEmployeeRole } from './types';
import { useRolePermissions } from './src/hooks/useRolePermissions';
import { useCapabilities } from './src/hooks/useCapabilities';
import { useGitUpdateDispatcher } from './src/hooks/useGitUpdateDispatcher';
import { useMaintenanceStatus } from './src/hooks/useQueries';
import { capabilityForPath } from './src/utils/capabilities';
import StartupScreen from './components/StartupScreen';
import PipraPayReturnHandler from './components/PipraPayReturnHandler';
import PrivacyPolicyPage from './pages/PrivacyPolicy';

const Login = lazyPage(() => import('./pages/Login'));
const TenantOnboardingGate = lazyPage(() => import('./pages/TenantOnboarding').then((module) => ({ default: module.TenantOnboardingGate })));
const TenantOnboardingGuard = lazyPage(() => import('./pages/TenantOnboarding').then((module) => ({ default: module.TenantOnboardingGuard })));
const MaintenancePage = lazyPage(() => import('./pages/Maintenance'));
const Dashboard = lazyPage(() => import('./pages/Dashboard'));
const Orders = lazyPage(() => import('./pages/Orders'));
const Pos = lazyPage(() => import('./pages/Pos'));
const OrderForm = lazyPage(() => import('./pages/OrderForm'));
const OrderDetails = lazyPage(() => import('./pages/OrderDetails'));
const PrintCollage = lazyPage(() => import('./pages/PrintCollage'));
const Bills = lazyPage(() => import('./pages/Bills'));
const BillForm = lazyPage(() => import('./pages/BillForm'));
const BillDetails = lazyPage(() => import('./pages/BillDetails'));
const Banking = lazyPage(() => import('./pages/Banking'));
const FraudCheckerPage = lazyPage(() => import('./pages/FraudChecker'));
const Transactions = lazyPage(() => import('./pages/Transactions'));
const TransactionForm = lazyPage(() => import('./pages/TransactionForm'));
const RecurringTransactions = lazyPage(() => import('./pages/RecurringTransactions'));
const Products = lazyPage(() => import('./pages/Products'));
const ProductForm = lazyPage(() => import('./pages/ProductForm'));
const Batches = lazyPage(() => import('./pages/Batches'));
const BatchForm = lazyPage(() => import('./pages/BatchForm'));
const BatchEventHistory = lazyPage(() => import('./pages/BatchEventHistory'));
const Users = lazyPage(() => import('./pages/Users'));
const DeliveryPersons = lazyPage(() => import('./pages/DeliveryPersons'));
const UserForm = lazyPage(() => import('./pages/UserForm'));
const UserDetails = lazyPage(() => import('./pages/UserDetails'));
const SettingsPage = lazyPage(() => import('./pages/Settings'));
const AdminSubscriptions = lazyPage(() => import('./pages/AdminSubscriptions'));
const Customers = lazyPage(() => import('./pages/Customers'));
const Leads = lazyPage(() => import('./pages/Leads'));
const LeadDetails = lazyPage(() => import('./pages/LeadDetails'));
const AutoCalling = lazyPage(() => import('./pages/AutoCalling'));
const Sms = lazyPage(() => import('./pages/Sms'));
const CustomerForm = lazyPage(() => import('./pages/CustomerForm'));
const CustomerDetails = lazyPage(() => import('./pages/CustomerDetails'));
const Vendors = lazyPage(() => import('./pages/Vendors'));
const VendorForm = lazyPage(() => import('./pages/VendorForm'));
const VendorDetails = lazyPage(() => import('./pages/VendorDetails'));
const Reports = lazyPage(() => import('./pages/Reports'));
const Payroll = lazyPage(() => import('./pages/Payroll'));
const DeliveryPersonPayroll = lazyPage(() => import('./pages/DeliveryPersonPayroll'));
const HumanResourceDashboard = lazyPage(() => import('./pages/HumanResourceDashboard'));
const SocialMediaAdsDashboard = lazyPage(() => import('./pages/SocialMediaAdsDashboard'));
const MetaAds = lazyPage(() => import('./pages/MetaAds'));
const RecycleBin = lazyPage(() => import('./pages/RecycleBin'));
const ExpenseSummary = lazyPage(() => import('./pages/reports/ExpenseSummary'));
const IncomeSummary = lazyPage(() => import('./pages/reports/IncomeSummary'));
const IncomeVsExpense = lazyPage(() => import('./pages/reports/IncomeVsExpense'));
const ProfitLoss = lazyPage(() => import('./pages/reports/ProfitLoss'));
const OrderReport = lazyPage(() => import('./pages/reports/OrderReport'));
const ProductQuantitySold = lazyPage(() => import('./pages/reports/ProductQuantitySold'));
const CustomerSalesReport = lazyPage(() => import('./pages/reports/CustomerSalesReport'));
const UserActivityPerformanceReport = lazyPage(() => import('./pages/reports/UserActivityPerformanceReport'));
const CompanywisePerformance = lazyPage(() => import('./pages/reports/CompanywisePerformance'));
const PosOrderDetails = lazyPage(() => import('./pages/PosOrderDetails'));
const PrintOrder = lazyPage(() => import('./pages/PrintOrder'));
const PrintBill = lazyPage(() => import('./pages/PrintBill'));
const WalletPage = lazyPage(() => import('./pages/Wallet'));
const Undoer = lazyPage(() => import('./pages/Undoer'));
const GrowYourBusiness = lazyPage(() => import('./pages/GrowYourBusiness'));
const InboxPage = lazyPage(() => import('./pages/Inbox'));
const SuperAdmin = lazyPage(() => import('./pages/SuperAdmin'));
const CustomerHandlingAgent = lazyPage(() => import('./customer-handling-system/src/MamePilotModule'));

function isCentralPlatformHostname(): boolean {
  const hostname = window.location.hostname.toLowerCase().replace(/\.$/, '');
  const rootDomain = String(import.meta.env.VITE_PLATFORM_ROOT_DOMAIN || 'localhost')
    .toLowerCase()
    .replace(/^\.+|\.+$/g, '');
  return hostname === rootDomain
    || hostname === `admin.${rootDomain}`
    || hostname === 'localhost'
    || hostname === '127.0.0.1'
    || hostname === '::1';
}

const CentralPlatformApp: React.FC = () => {
  useEffect(() => {
    document.title = 'Mame Pilot - Central Platform';
  }, []);

  return (
    <ToastProvider>
      <HashRouter>
        <Suspense fallback={<RouteFallback />}>
          <Routes>
            <Route path="/platform/*" element={<SuperAdmin />} />
            <Route path="/" element={<Navigate to="/platform" replace />} />
            <Route path="*" element={<Navigate to="/platform" replace />} />
          </Routes>
        </Suspense>
        <ToastContainer />
      </HashRouter>
    </ToastProvider>
  );
};

const RouteFallback: React.FC = () => (
  <div className="min-h-[40vh] flex items-center justify-center px-6 py-12 text-center text-sm font-medium text-gray-500">
    Loading page...
  </div>
);

// Inner app component that uses auth context
const AppRouter: React.FC<{ user: any; profile: any }> = ({ user, profile }) => {
  // Check authentication state - only require user since profile is GUARANTEED to exist when user exists
  // Profile is always loaded along with user by AuthProvider, never null during normal operation
  const isAuthenticated = !!user;
  const activeUser = profile || user;
  const isAdmin = hasAdminAccess(activeUser?.role);
  const location = useLocation();
  const { can, canAny, canViewAdminDashboard, canViewEmployeeDashboard, canViewSettings, canViewSubscriptions, canViewMarketing } = useRolePermissions();
  const { hasCapability, hasSubCapability, isDeveloper, settings: capabilitySettings, isLoading: capabilitiesLoading } = useCapabilities(isAuthenticated);
  const writeFreezeEnabled = WRITE_FREEZE_ENABLED;
  const { isReadOnly } = useSubscriptionReadOnly();
  const writeDisabled = writeFreezeEnabled || isReadOnly;
  const canViewDashboard = (canViewAdminDashboard || canViewEmployeeDashboard) && hasCapability('dashboard');
  const canAccessEmployeeWallet = isEmployeeRole(activeUser?.role) && can('wallet.view') && hasSubCapability('payroll');
  const defaultProtectedRoute = canViewDashboard
    ? '/dashboard'
    : can('orders.view') && hasCapability('sales')
      ? '/orders'
      : can('customers.view') && hasCapability('sales')
        ? '/customers'
        : can('products.view') && hasCapability('inventory')
          ? '/products'
          : can('bills.view') && hasCapability('purchases')
            ? '/bills'
            : can('vendors.view') && hasCapability('purchases')
              ? '/vendors'
              : can('transactions.view') && hasCapability('recurring_transactions')
                ? '/recurring-transactions'
              : can('transactions.view') && hasSubCapability('transactions')
                ? '/banking/transactions'
                : can('accounts.view') && hasSubCapability('accounts')
                  ? '/banking/accounts'
                  : can('fraudChecker.check') && hasCapability('fraud_checker')
                    ? '/fraud-checker'
                  : canAccessEmployeeWallet
                      ? '/wallet'
                      : can('reports.view') && hasCapability('advanced_reports')
                        ? '/reports'
                        : can('recycleBin.view') && hasSubCapability('recycle_bin')
                          ? '/recycle-bin'
          : can('users.view') && hasSubCapability('hr_management')
            ? '/users'
            : hasCapability('shared_inbox')
              ? '/inbox'
            : isAdmin
              ? '/subscriptions'
            : '/dashboard';

  React.useEffect(() => {
    if (!isAuthenticated) return;

    const preloaders = new Set<() => Promise<unknown>>();
    if (canViewDashboard) preloaders.add(Dashboard.preload);
    if (can('orders.view')) {
      preloaders.add(Orders.preload);
      preloaders.add(OrderDetails.preload);
    }
    if (can('orders.create')) {
      preloaders.add(Pos.preload);
    }
    if (can('orders.create') || canAny(['orders.editOwn', 'orders.editAny'])) {
      preloaders.add(OrderForm.preload);
    }
    if (can('bills.view')) {
      preloaders.add(Bills.preload);
      preloaders.add(BillDetails.preload);
    }
    if (can('bills.create') || canAny(['bills.editOwn', 'bills.editAny'])) {
      preloaders.add(BillForm.preload);
    }
    if (can('customers.view')) {
      preloaders.add(Customers.preload);
      preloaders.add(CustomerDetails.preload);
    }
    if (can('customers.edit')) {
      preloaders.add(CustomerForm.preload);
    }
    if (can('vendors.view')) {
      preloaders.add(Vendors.preload);
      preloaders.add(VendorDetails.preload);
    }
    if (can('vendors.edit')) {
      preloaders.add(VendorForm.preload);
    }
    if (can('products.view')) preloaders.add(Products.preload);
    if (can('products.create') || can('products.edit')) preloaders.add(ProductForm.preload);
    if (can('batches.view') && hasSubCapability('batch_management')) preloaders.add(Batches.preload);
    if ((can('batches.create') || can('batches.edit')) && hasSubCapability('batch_management')) preloaders.add(BatchForm.preload);
    if (can('batch_events.view') && hasSubCapability('batch_management')) preloaders.add(BatchEventHistory.preload);
    if (can('transactions.view') && hasSubCapability('transactions')) preloaders.add(Transactions.preload);
    if ((can('transactions.create') || can('transactions.edit')) && hasSubCapability('transactions')) preloaders.add(TransactionForm.preload);
    if (can('transactions.view') && hasCapability('recurring_transactions')) preloaders.add(RecurringTransactions.preload);
    if (can('accounts.view') && hasSubCapability('accounts')) preloaders.add(Banking.preload);
    if (can('fraudChecker.check')) preloaders.add(FraudCheckerPage.preload);
    if (hasCapability('grow_your_business')) preloaders.add(GrowYourBusiness.preload);
    if (hasCapability('auto_calling')) preloaders.add(AutoCalling.preload);
    if (can('users.view') && hasSubCapability('hr_management')) {
      preloaders.add(Users.preload);
      preloaders.add(UserDetails.preload);
    }
    if ((can('users.create') || can('users.edit')) && hasSubCapability('hr_management')) preloaders.add(UserForm.preload);
    if (canAccessEmployeeWallet) preloaders.add(WalletPage.preload);
    if (can('payroll.view') && hasSubCapability('payroll')) preloaders.add(Payroll.preload);
    if (can('reports.view')) {
      preloaders.add(Reports.preload);
      preloaders.add(ExpenseSummary.preload);
      preloaders.add(IncomeSummary.preload);
      preloaders.add(IncomeVsExpense.preload);
      preloaders.add(ProfitLoss.preload);
      preloaders.add(OrderReport.preload);
      preloaders.add(ProductQuantitySold.preload);
      preloaders.add(CustomerSalesReport.preload);
      if (isAdmin) {
        preloaders.add(UserActivityPerformanceReport.preload);
      }
    }
    if (can('recycleBin.view') && hasSubCapability('recycle_bin')) preloaders.add(RecycleBin.preload);
    if (isAdmin) preloaders.add(SettingsPage.preload);
    if (can('undoer.view')) preloaders.add(Undoer.preload);

    return scheduleIdlePreload(() => {
      Array.from(preloaders).forEach((preload, index) => {
        window.setTimeout(() => {
          preload().catch(() => {});
        }, index * 180);
      });
    });
  }, [isAuthenticated, can, canAny, canViewDashboard, isAdmin, activeUser?.role]);
  
  const maintenanceQuery = useMaintenanceStatus(true);
  const maintenanceEnabled = maintenanceQuery.data?.maintenanceEnabled ?? false;
  const isMaintenanceRoute = location.pathname === '/maintenance' || location.pathname.startsWith('/maintenance');
  const isLoginRoute = location.pathname === '/login';
  const isPrivacyPolicyRoute = location.pathname === '/privacy-policy';
  const isDeveloperRoute = activeUser?.role === 'Developer' && location.pathname.startsWith('/developer');

  const enforceForDeveloper = maintenanceQuery.data?.sharedPlatformMaintenance === true;
  if (maintenanceEnabled && (enforceForDeveloper || !isDeveloper) && !isLoginRoute && !isPrivacyPolicyRoute && !isMaintenanceRoute) {
    return <Navigate to="/maintenance" replace />;
  }

  const lockedCapability = isAuthenticated && !isDeveloper ? capabilityForPath(location.pathname) : null;
  if (lockedCapability && !hasCapability(lockedCapability)) {
    return <Layout><FeatureLocked capability={lockedCapability} /></Layout>;
  }

  return (
    <>
      <PipraPayReturnHandler />
      <Suspense fallback={<Layout deferDockNavigationCleanup><RouteFallback /></Layout>}>
        <Routes>
        <Route path="/privacy-policy" element={<PrivacyPolicyPage />} />
        <Route path="/customer-handling" element={<Navigate to="/ai-support/overview" replace />} />
        <Route path="/customer-handling/overview" element={<Navigate to="/ai-support/overview" replace />} />
        <Route path="/customer-handling/knowledge" element={<Navigate to="/ai-support/knowledge" replace />} />
        <Route path="/customer-handling/agent" element={<Navigate to="/ai-support/agent" replace />} />
        <Route path="/customer-handling/ai-playground" element={<Navigate to="/ai-support/ai-playground" replace />} />
        <Route path="/customer-handling/*" element={<Navigate to="/ai-support/overview" replace />} />
        <Route path="/customer-handling-agent" element={<Navigate to="/ai-support/overview" replace />} />
        <Route path="/customer-handling-agent/overview" element={<Navigate to="/ai-support/overview" replace />} />
        <Route path="/customer-handling-agent/knowledge" element={<Navigate to="/ai-support/knowledge" replace />} />
        <Route path="/customer-handling-agent/agent" element={<Navigate to="/ai-support/agent" replace />} />
        <Route path="/customer-handling-agent/ai-playground" element={<Navigate to="/ai-support/ai-playground" replace />} />
        <Route path="/customer-handling-agent/*" element={<Navigate to="/ai-support/overview" replace />} />
        <Route path="/ai-support/*" element={
          isAuthenticated
            ? (hasCapability('mamecx')
              ? <Layout><CustomerHandlingAgent /></Layout>
              : <Navigate to={defaultProtectedRoute} replace />)
            : <Navigate to="/login" replace />
        } />
        <Route path="/maintenance" element={
          maintenanceEnabled ? <MaintenancePage /> : (isAuthenticated ? <Navigate to={defaultProtectedRoute} replace /> : <Navigate to="/login" replace />)
        } />
      {/* Public login route - redirect to dashboard if logged in */}
      <Route path="/login" element={
        isAuthenticated ? <Navigate to={defaultProtectedRoute} replace /> : <TenantOnboardingGate />
      } />
      <Route path="/platform/*" element={<SuperAdmin />} />

      {/* Protected routes - require authenticated user (profile guaranteed) */}
      <Route path="/" element={
        isAuthenticated ? <Navigate to={defaultProtectedRoute} replace /> : <TenantOnboardingGate />
      } />
      
      <Route path="/dashboard" element={
        isAuthenticated ? (canViewDashboard ? <Layout><Dashboard /></Layout> : <Navigate to={defaultProtectedRoute} replace />) : <TenantOnboardingGate />
      } />

      <Route path="/developer/notifications" element={<Navigate to="/platform/notifications" replace />} />
      <Route path="/developer/notifications/:id" element={<Navigate to="/platform/notifications" replace />} />
      <Route path="/developer/settings" element={isAuthenticated ? <Navigate to={defaultProtectedRoute} replace /> : <Navigate to="/login" replace />} />
      <Route path="/developer/subscriptions" element={isAuthenticated ? <Navigate to={defaultProtectedRoute} replace /> : <Navigate to="/login" replace />} />
      <Route path="/developer/notes" element={isAuthenticated ? <Navigate to={defaultProtectedRoute} replace /> : <Navigate to="/login" replace />} />
      <Route path="/developer/webhooks" element={isAuthenticated ? <Navigate to={defaultProtectedRoute} replace /> : <Navigate to="/login" replace />} />
      <Route path="/developer" element={isAuthenticated ? <Navigate to={defaultProtectedRoute} replace /> : <Navigate to="/login" replace />} />
      
      <Route path="/orders" element={
        isAuthenticated ? (can('orders.view') ? <Layout><Orders /></Layout> : <Navigate to={defaultProtectedRoute} replace />) : <Navigate to="/login" replace />
      } />
      <Route path="/pos-sales" element={
        isAuthenticated ? (can('orders.view') && hasCapability('pos') ? <Layout><Orders mode="pos" /></Layout> : <Navigate to={defaultProtectedRoute} replace />) : <Navigate to="/login" replace />
      } />
      <Route path="/pos-orders/:id" element={
        isAuthenticated ? (can('orders.view') && hasCapability('pos') ? <Layout><PosOrderDetails /></Layout> : <Navigate to={defaultProtectedRoute} replace />) : <Navigate to="/login" replace />
      } />
      <Route path="/pos" element={
        isAuthenticated ? (can('orders.create') && hasCapability('pos') ? (writeDisabled ? <Navigate to="/orders" replace /> : <Layout hideSidebar><Pos /></Layout>) : <Navigate to={defaultProtectedRoute} replace />) : <Navigate to="/login" replace />
      } />
      <Route path="/orders/new" element={
        isAuthenticated ? (can('orders.create') ? (writeDisabled ? <Navigate to="/orders" replace /> : <Layout><OrderForm /></Layout>) : <Navigate to={defaultProtectedRoute} replace />) : <Navigate to="/login" replace />
      } />
      <Route path="/orders/edit/:id" element={
        isAuthenticated ? (canAny(['orders.editOwn', 'orders.editAny']) ? (writeDisabled ? <Navigate to="/orders" replace /> : <Layout><OrderForm /></Layout>) : <Navigate to={defaultProtectedRoute} replace />) : <Navigate to="/login" replace />
      } />
      <Route path="/orders/:id" element={
        isAuthenticated ? (can('orders.view') ? <Layout><OrderDetails /></Layout> : <Navigate to={defaultProtectedRoute} replace />) : <Navigate to="/login" replace />
      } />
      <Route path="/print-collage/:id" element={
        isAuthenticated ? (capabilitiesLoading ? <RouteFallback /> : can('orders.view') && (capabilitySettings?.businessMode === 'sofa_cover' || capabilitySettings?.businessMode === 'general_retail') ? <PrintCollage /> : <Navigate to={defaultProtectedRoute} replace />) : <Navigate to="/login" replace />
      } />
      <Route path="/orders/:id/print-collage" element={
        isAuthenticated ? (capabilitiesLoading ? <RouteFallback /> : can('orders.view') && (capabilitySettings?.businessMode === 'sofa_cover' || capabilitySettings?.businessMode === 'general_retail') ? <PrintCollage /> : <Navigate to={defaultProtectedRoute} replace />) : <Navigate to="/login" replace />
      } />
      <Route path="/print-order/:id" element={
        isAuthenticated ? (can('orders.view') ? <PrintOrder /> : <Navigate to={defaultProtectedRoute} replace />) : <Navigate to="/login" replace />
      } />
      
      <Route path="/bills" element={
        isAuthenticated ? (can('bills.view') ? <Layout><Bills /></Layout> : <Navigate to={defaultProtectedRoute} replace />) : <Navigate to="/login" replace />
      } />
      <Route path="/bills/new" element={
        isAuthenticated ? (can('bills.create') ? (writeDisabled ? <Navigate to="/bills" replace /> : <Layout><BillForm /></Layout>) : <Navigate to={defaultProtectedRoute} replace />) : <Navigate to="/login" replace />
      } />
      <Route path="/bills/edit/:id" element={
        isAuthenticated ? (canAny(['bills.editOwn', 'bills.editAny']) ? (writeDisabled ? <Navigate to="/bills" replace /> : <Layout><BillForm /></Layout>) : <Navigate to={defaultProtectedRoute} replace />) : <Navigate to="/login" replace />
      } />
      <Route path="/bills/:id" element={
        isAuthenticated ? (can('bills.view') ? <Layout><BillDetails /></Layout> : <Navigate to={defaultProtectedRoute} replace />) : <Navigate to="/login" replace />
      } />
      <Route path="/print-bill/:id" element={
        isAuthenticated ? (can('bills.view') ? <PrintBill /> : <Navigate to={defaultProtectedRoute} replace />) : <Navigate to="/login" replace />
      } />

      <Route path="/banking/accounts" element={
        isAuthenticated ? (can('accounts.view') && hasSubCapability('accounts') ? <Layout><Banking /></Layout> : <Navigate to={defaultProtectedRoute} replace />) : <Navigate to="/login" replace />
      } />
      <Route path="/fraud-checker" element={
        isAuthenticated ? (can('fraudChecker.check') ? <Layout><FraudCheckerPage /></Layout> : <Navigate to={defaultProtectedRoute} replace />) : <Navigate to="/login" replace />
      } />
      <Route path="/grow-your-business" element={
        isAuthenticated ? (hasCapability('grow_your_business') ? <Layout><GrowYourBusiness /></Layout> : <Navigate to={defaultProtectedRoute} replace />) : <Navigate to="/login" replace />
      } />
      <Route path="/whatsapp" element={
        <Navigate to="/inbox" replace />
      } />
      <Route path="/messenger" element={
        <Navigate to="/inbox" replace />
      } />
      <Route path="/inbox" element={
        isAuthenticated ? (hasCapability('shared_inbox') ? <Layout><InboxPage /></Layout> : <Navigate to={defaultProtectedRoute} replace />) : <Navigate to="/login" replace />
      } />
      <Route path="/leads" element={
        isAuthenticated ? (can('leads.view') && hasCapability('mamecx') ? <Layout><Leads /></Layout> : <Navigate to={defaultProtectedRoute} replace />) : <Navigate to="/login" replace />
      } />
      <Route path="/leads/:id" element={
        isAuthenticated ? (can('leads.view') && hasCapability('mamecx') ? <Layout><LeadDetails /></Layout> : <Navigate to={defaultProtectedRoute} replace />) : <Navigate to="/login" replace />
      } />
      <Route path="/auto-calling" element={
        isAuthenticated ? (hasCapability('auto_calling') ? <Layout><AutoCalling /></Layout> : <Navigate to={defaultProtectedRoute} replace />) : <Navigate to="/login" replace />
      } />
      <Route path="/sms" element={
        isAuthenticated ? (hasCapability('sms') ? <Layout><Sms /></Layout> : <Navigate to={defaultProtectedRoute} replace />) : <Navigate to="/login" replace />
      } />
      <Route path="/banking/transfer" element={
        isAuthenticated ? (can('transfers.create') && can('accounts.view') && hasSubCapability('transfer') && hasSubCapability('accounts') ? <Navigate to="/banking/accounts?transfer=open" replace /> : <Navigate to={defaultProtectedRoute} replace />) : <Navigate to="/login" replace />
      } />
      <Route path="/banking/transactions" element={
        isAuthenticated ? (can('transactions.view') && hasSubCapability('transactions') ? <Layout><Transactions /></Layout> : <Navigate to={defaultProtectedRoute} replace />) : <Navigate to="/login" replace />
      } />

      <Route path="/recurring-transactions" element={
        isAuthenticated ? (can('transactions.view') && hasCapability('recurring_transactions') ? <Layout><RecurringTransactions /></Layout> : <Navigate to={defaultProtectedRoute} replace />) : <Navigate to="/login" replace />
      } />
      
      <Route path="/transactions" element={
        isAuthenticated ? (can('transactions.view') && hasSubCapability('transactions') ? <Navigate to="/banking/transactions" replace /> : <Navigate to={defaultProtectedRoute} replace />) : <Navigate to="/login" replace />
      } />
      <Route path="/transactions/new/:type" element={
        isAuthenticated ? (can('transactions.create') && hasSubCapability('transactions') ? (writeDisabled ? <Navigate to="/banking/transactions" replace /> : <Layout><TransactionForm /></Layout>) : <Navigate to={defaultProtectedRoute} replace />) : <Navigate to="/login" replace />
      } />
      <Route path="/transactions/edit/:id" element={
        isAuthenticated ? (can('transactions.edit') && hasSubCapability('transactions') ? (writeDisabled ? <Navigate to="/banking/transactions" replace /> : <Layout><TransactionForm /></Layout>) : <Navigate to={defaultProtectedRoute} replace />) : <Navigate to="/login" replace />
      } />

      <Route path="/customers" element={
        isAuthenticated ? (can('customers.view') ? <Layout><Customers /></Layout> : <Navigate to={defaultProtectedRoute} replace />) : <Navigate to="/login" replace />
      } />
      <Route path="/customers/new" element={
        isAuthenticated ? (can('customers.create') ? (writeDisabled ? <Navigate to="/customers" replace /> : <Navigate to="/customers" replace state={{ openCreateCustomer: true }} />) : <Navigate to={defaultProtectedRoute} replace />) : <Navigate to="/login" replace />
      } />
      <Route path="/customers/edit/:id" element={
        isAuthenticated ? (can('customers.edit') ? (writeDisabled ? <Navigate to="/customers" replace /> : <Layout><CustomerForm /></Layout>) : <Navigate to={defaultProtectedRoute} replace />) : <Navigate to="/login" replace />
      } />
      <Route path="/customers/:id" element={
        isAuthenticated ? (can('customers.view') ? <Layout><CustomerDetails /></Layout> : <Navigate to={defaultProtectedRoute} replace />) : <Navigate to="/login" replace />
      } />
      
      <Route path="/vendors" element={
        isAuthenticated ? (can('vendors.view') ? <Layout><Vendors /></Layout> : <Navigate to={defaultProtectedRoute} replace />) : <Navigate to="/login" replace />
      } />
      <Route path="/vendors/new" element={
        isAuthenticated ? (can('vendors.create') ? (writeDisabled ? <Navigate to="/vendors" replace /> : <Navigate to="/vendors" replace state={{ openCreateVendor: true }} />) : <Navigate to={defaultProtectedRoute} replace />) : <Navigate to="/login" replace />
      } />
      <Route path="/vendors/edit/:id" element={
        isAuthenticated ? (can('vendors.edit') ? (writeDisabled ? <Navigate to="/vendors" replace /> : <Layout><VendorForm /></Layout>) : <Navigate to={defaultProtectedRoute} replace />) : <Navigate to="/login" replace />
      } />
      <Route path="/vendors/:id" element={
        isAuthenticated ? (can('vendors.view') ? <Layout><VendorDetails /></Layout> : <Navigate to={defaultProtectedRoute} replace />) : <Navigate to="/login" replace />
      } />

      <Route path="/products" element={
        isAuthenticated ? (can('products.view') ? <Layout><Products /></Layout> : <Navigate to={defaultProtectedRoute} replace />) : <Navigate to="/login" replace />
      } />
      <Route path="/products/new" element={
        isAuthenticated ? (can('products.create') ? (writeDisabled ? <Navigate to="/products" replace /> : <Layout><ProductForm /></Layout>) : <Navigate to={defaultProtectedRoute} replace />) : <Navigate to="/login" replace />
      } />
      <Route path="/products/edit/:id" element={
        isAuthenticated ? (can('products.edit') ? (writeDisabled ? <Navigate to="/products" replace /> : <Layout><ProductForm /></Layout>) : <Navigate to={defaultProtectedRoute} replace />) : <Navigate to="/login" replace />
      } />

      <Route path="/batches" element={
        isAuthenticated ? (can('batches.view') && hasSubCapability('batch_management') ? <Layout><Batches /></Layout> : <Navigate to={defaultProtectedRoute} replace />) : <Navigate to="/login" replace />
      } />
      <Route path="/batches/new" element={
        isAuthenticated ? (can('batches.create') && hasSubCapability('batch_management') ? (writeDisabled ? <Navigate to="/batches" replace /> : <Layout><BatchForm /></Layout>) : <Navigate to={defaultProtectedRoute} replace />) : <Navigate to="/login" replace />
      } />
      <Route path="/batches/edit/:id" element={
        isAuthenticated ? (can('batches.edit') && hasSubCapability('batch_management') ? (writeDisabled ? <Navigate to="/batches" replace /> : <Layout><BatchForm /></Layout>) : <Navigate to={defaultProtectedRoute} replace />) : <Navigate to="/login" replace />
      } />
      <Route path="/batch-event-history" element={
        isAuthenticated ? (can('batch_events.view') && hasSubCapability('batch_management') ? <Layout><BatchEventHistory /></Layout> : <Navigate to={defaultProtectedRoute} replace />) : <Navigate to="/login" replace />
      } />

      <Route path="/users" element={
        isAuthenticated ? (can('users.view') && hasSubCapability('hr_management') ? <Layout><Users /></Layout> : <Navigate to={defaultProtectedRoute} replace />) : <Navigate to="/login" replace />
      } />
      <Route path="/users/new" element={
        isAuthenticated ? (can('users.create') && hasSubCapability('hr_management') ? (writeDisabled ? <Navigate to="/users" replace /> : <Layout><UserForm /></Layout>) : <Navigate to={defaultProtectedRoute} replace />) : <Navigate to="/login" replace />
      } />
      <Route path="/users/edit/:id" element={
        isAuthenticated ? (can('users.edit') && hasSubCapability('hr_management') ? (writeDisabled ? <Navigate to="/users" replace /> : <Layout><UserForm /></Layout>) : <Navigate to={defaultProtectedRoute} replace />) : <Navigate to="/login" replace />
      } />
      <Route path="/users/:id" element={
        isAuthenticated ? (can('users.view') && hasSubCapability('hr_management') ? <Layout><UserDetails /></Layout> : <Navigate to={defaultProtectedRoute} replace />) : <Navigate to="/login" replace />
      } />
      <Route path="/delivery-persons" element={
        isAuthenticated ? (capabilitiesLoading ? <RouteFallback /> : capabilitySettings?.businessMode === 'sofa_cover' && can('users.view') ? <Layout><DeliveryPersons /></Layout> : <Navigate to={defaultProtectedRoute} replace />) : <Navigate to="/login" replace />
      } />
      <Route path="/delivery-persons/new" element={
        isAuthenticated ? (capabilitiesLoading ? <RouteFallback /> : capabilitySettings?.businessMode === 'sofa_cover' && can('users.create') ? (writeDisabled ? <Navigate to="/delivery-persons" replace /> : <Layout><UserForm mode="delivery-person" /></Layout>) : <Navigate to={defaultProtectedRoute} replace />) : <Navigate to="/login" replace />
      } />
      <Route path="/delivery-persons/edit/:id" element={
        isAuthenticated ? (capabilitiesLoading ? <RouteFallback /> : capabilitySettings?.businessMode === 'sofa_cover' && can('users.edit') ? (writeDisabled ? <Navigate to="/delivery-persons" replace /> : <Layout><UserForm mode="delivery-person" /></Layout>) : <Navigate to={defaultProtectedRoute} replace />) : <Navigate to="/login" replace />
      } />

      <Route path="/reports" element={
        isAuthenticated ? (can('reports.view') ? <Layout><Reports /></Layout> : <Navigate to={defaultProtectedRoute} replace />) : <Navigate to="/login" replace />
      } />
      <Route path="/human-resource-dashboard" element={
        isAuthenticated
          ? can('users.view') && hasSubCapability('hr_management')
            ? <Layout><HumanResourceDashboard /></Layout>
            : <Navigate to={defaultProtectedRoute} replace />
          : <Navigate to="/login" replace />
      } />
      <Route path="/social-media-ads" element={
        isAuthenticated
          ? canViewMarketing && canViewDashboard
            ? <Layout><SocialMediaAdsDashboard /></Layout>
            : <Navigate to={defaultProtectedRoute} replace />
          : <Navigate to="/login" replace />
      } />
      <Route path="/meta-ads" element={
        isAuthenticated
          ? canViewMarketing
            ? <Layout><MetaAds /></Layout>
            : <Navigate to={defaultProtectedRoute} replace />
          : <Navigate to="/login" replace />
      } />
      <Route path="/meta-ads/:id" element={
        isAuthenticated
          ? canViewMarketing
            ? <Layout><MetaAds /></Layout>
            : <Navigate to={defaultProtectedRoute} replace />
          : <Navigate to="/login" replace />
      } />
      <Route path="/payroll" element={
        isAuthenticated
          ? can('payroll.view') && hasSubCapability('payroll')
            ? <Layout><Payroll /></Layout>
            : canAccessEmployeeWallet
              ? <Navigate to="/wallet" replace />
              : <Navigate to={defaultProtectedRoute} replace />
          : <Navigate to="/login" replace />
      } />
      <Route path="/delivery-person-payroll" element={
        isAuthenticated
          ? (capabilitiesLoading ? <RouteFallback /> : capabilitySettings?.businessMode === 'sofa_cover' && can('payroll.view') && hasSubCapability('payroll')
            ? <Layout><DeliveryPersonPayroll /></Layout>
            : <Navigate to={defaultProtectedRoute} replace />)
          : <Navigate to="/login" replace />
      } />
      <Route path="/recycle-bin" element={
        isAuthenticated
          ? can('recycleBin.view') && hasSubCapability('recycle_bin')
            ? <Layout><RecycleBin /></Layout>
            : canAccessEmployeeWallet
              ? <Navigate to="/wallet" replace />
              : <Navigate to={defaultProtectedRoute} replace />
          : <Navigate to="/login" replace />
      } />
      <Route path="/wallet" element={
        isAuthenticated
          ? canAccessEmployeeWallet
            ? <Layout><WalletPage /></Layout>
            : <Navigate to={defaultProtectedRoute} replace />
          : <Navigate to="/login" replace />
      } />
      <Route path="/reports/expense" element={
        isAuthenticated ? (can('reports.view') ? <Layout><ExpenseSummary /></Layout> : <Navigate to={defaultProtectedRoute} replace />) : <Navigate to="/login" replace />
      } />
      <Route path="/reports/income" element={
        isAuthenticated ? (can('reports.view') ? <Layout><IncomeSummary /></Layout> : <Navigate to={defaultProtectedRoute} replace />) : <Navigate to="/login" replace />
      } />
      <Route path="/reports/income-vs-expense" element={
        isAuthenticated ? (can('reports.view') ? <Layout><IncomeVsExpense /></Layout> : <Navigate to={defaultProtectedRoute} replace />) : <Navigate to="/login" replace />
      } />
      <Route path="/reports/profit-loss" element={
        isAuthenticated ? (can('reports.view') ? <Layout><ProfitLoss /></Layout> : <Navigate to={defaultProtectedRoute} replace />) : <Navigate to="/login" replace />
      } />
      <Route path="/reports/companywise-performance" element={
        isAuthenticated ? (can('reports.view') ? <Layout><CompanywisePerformance /></Layout> : <Navigate to={defaultProtectedRoute} replace />) : <Navigate to="/login" replace />
      } />
      <Route path="/reports/orders" element={
        isAuthenticated ? (can('reports.view') ? <Layout><OrderReport /></Layout> : <Navigate to={defaultProtectedRoute} replace />) : <Navigate to="/login" replace />
      } />
      <Route path="/reports/product-quantity-sold" element={
        isAuthenticated ? (can('reports.view') ? <Layout><ProductQuantitySold /></Layout> : <Navigate to={defaultProtectedRoute} replace />) : <Navigate to="/login" replace />
      } />
      <Route path="/reports/customer-sales" element={
        isAuthenticated ? (can('reports.view') ? <Layout><CustomerSalesReport /></Layout> : <Navigate to={defaultProtectedRoute} replace />) : <Navigate to="/login" replace />
      } />
      <Route path="/reports/user-activity-performance" element={
        isAuthenticated ? (can('reports.view') ? <Layout><UserActivityPerformanceReport /></Layout> : <Navigate to={defaultProtectedRoute} replace />) : <Navigate to="/login" replace />
      } />

      <Route path="/settings" element={
        isAuthenticated ? (canViewSettings ? <Layout><SettingsPage /></Layout> : <Navigate to={defaultProtectedRoute} replace />) : <Navigate to="/login" replace />
      } />

      <Route path="/subscriptions" element={
        isAuthenticated ? (canViewSubscriptions ? <Layout><AdminSubscriptions /></Layout> : <Navigate to={defaultProtectedRoute} replace />) : <Navigate to="/login" replace />
      } />

      <Route path="/undoer" element={
        isAuthenticated ? (can('undoer.view') && hasSubCapability('undoer') ? <Layout><Undoer /></Layout> : <Navigate to={defaultProtectedRoute} replace />) : <Navigate to="/login" replace />
      } />

      {/* Catch all - redirect based on auth state */}
      <Route path="*" element={isAuthenticated ? <Navigate to={defaultProtectedRoute} replace /> : <Navigate to="/login" replace />} />
      </Routes>
    </Suspense>
    </>
  );
};

// App content component - safely uses auth context and passes to router
const AppContent: React.FC = () => {
  const { user, profile, startupStatus, startupError, retrySessionRestore, signOut } = useAuth();
  useGitUpdateDispatcher(startupStatus === 'ready' && !!user);

  if (startupStatus === 'idle' || startupStatus === 'checking') {
    return <StartupScreen status={startupStatus} />;
  }

  if (startupStatus === 'timeout' || startupStatus === 'offline' || startupStatus === 'error') {
    return (
      <StartupScreen
        status={startupStatus}
        error={startupError}
        onRetry={retrySessionRestore}
        onBackToLogin={signOut}
      />
    );
  }

  return <AppRouter user={user} profile={profile} />;
};

function legacyCustomerHandlingPage(): string | null {
  if (window.location.hash) return null;
  const match = window.location.pathname.match(/^\/(?:customer-handling|customer-handling-agent|ai-support)(?:\/(overview|knowledge|agent|ai-playground))?\/?$/);
  return match ? match[1] || 'overview' : null;
}

const App: React.FC = () => {
  const legacyCustomerHandlingPath = legacyCustomerHandlingPage();

  useEffect(() => {
    if (legacyCustomerHandlingPath === null) return;
    window.location.replace(`/#/ai-support/${legacyCustomerHandlingPath}${window.location.search}`);
  }, [legacyCustomerHandlingPath]);

  if (legacyCustomerHandlingPath !== null) return <RouteFallback />;
  if (window.location.pathname === '/privacy-policy') {
    return <PrivacyPolicyPage />;
  }
  if (isCentralPlatformHostname()) {
    return <CentralPlatformApp />;
  }

  return (
    <AuthProvider>
      <BrandingProvider>
        <NetworkProvider>
          <ToastProvider>
            <SearchProvider>
              <RealtimeProvider>
                <HashRouter useTransitions={false}>
                <SubscriptionReadOnlyProvider>
                  <Suspense fallback={<RouteFallback />}>
                    <TenantOnboardingGuard><AppContent /></TenantOnboardingGuard>
                  </Suspense>
                </SubscriptionReadOnlyProvider>
                <GlobalApiEventWatcher />
                <NetworkStatusBanner />
                <ToastContainer />
              </HashRouter>
              </RealtimeProvider>
            </SearchProvider>
          </ToastProvider>
        </NetworkProvider>
      </BrandingProvider>
    </AuthProvider>
  );
};

export default App;
