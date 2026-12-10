import React from 'react';
import { Navigate, useLocation, useNavigate } from 'react-router-dom';
import { AuthProvider, useAuth } from './context/AuthContext';
import { CurrencyProvider } from './context/CurrencyContext';
import { AgentConfigPage } from './pages/AgentConfigPage';
import { AgentPlaygroundPage } from './pages/AgentPlaygroundPage';
import { KnowledgePage } from './pages/KnowledgePage';
import { OverviewPage } from './pages/OverviewPage';
import type { PageId } from './types/navigation';
import './design-tokens.css';

const CUSTOMER_HANDLING_BASE = '/customer-handling-agent';

const pagePaths: Partial<Record<PageId, string>> = {
  overview: `${CUSTOMER_HANDLING_BASE}/overview`,
  knowledge: `${CUSTOMER_HANDLING_BASE}/knowledge`,
  agent: `${CUSTOMER_HANDLING_BASE}/agent`,
  ai_playground: `${CUSTOMER_HANDLING_BASE}/ai-playground`,
  inbox: '/inbox',
  orders: '/orders',
  channels: '/settings',
  team: '/users',
  settings: '/settings',
  platform_admin: '/platform',
};

function CustomerHandlingContent() {
  const { user, booting, sessionError, refresh } = useAuth();
  const location = useLocation();
  const navigate = useNavigate();
  const currentPath = location.pathname.replace(`${CUSTOMER_HANDLING_BASE}/`, '').replace(/\/+$/, '');

  if (booting) {
    return <div className="py-12 text-center text-sm text-slate-600" role="status">Loading your workspace…</div>;
  }

  if (!user) {
    return (
      <section className="mx-auto max-w-lg rounded-2xl border border-slate-200 bg-white p-6 text-slate-900" role="alert">
        <h1 className="text-lg font-semibold">Customer Handling Agent is unavailable</h1>
        <p className="mt-2 text-sm text-slate-600">
          {sessionError ?? 'Your MamePilot session could not be verified.'}
        </p>
        <button
          type="button"
          onClick={() => { void refresh(); }}
          className="mt-4 min-h-11 rounded-xl bg-slate-900 px-4 text-sm font-semibold text-white hover:bg-slate-700 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-slate-900"
        >
          Try again
        </button>
      </section>
    );
  }

  const navigatePage = (page: PageId) => {
    const path = pagePaths[page];
    if (path) navigate(path);
  };

  if (currentPath === 'overview') return <OverviewPage onNavigate={navigatePage} />;
  if (currentPath === 'knowledge') return <KnowledgePage />;
  if (currentPath === 'agent') return <AgentConfigPage key={user.tenantId} />;
  if (currentPath === 'ai-playground') return <AgentPlaygroundPage key={user.tenantId} />;

  return <Navigate to={`${CUSTOMER_HANDLING_BASE}/overview`} replace />;
}

export default function MamePilotModule() {
  return (
    <AuthProvider>
      <CurrencyProvider>
        <CustomerHandlingContent />
      </CurrencyProvider>
    </AuthProvider>
  );
}
