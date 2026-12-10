import React from 'react';
import { Link, Navigate, Route, Routes, useLocation, useNavigate } from 'react-router-dom';
import { ArrowUpRight, BookOpen, Bot, FlaskConical, LayoutDashboard } from 'lucide-react';
import { useAuth } from './context/AuthContext';
import { AgentConfigPage } from './pages/AgentConfigPage';
import { AgentPlaygroundPage } from './pages/AgentPlaygroundPage';
import { KnowledgePage } from './pages/KnowledgePage';
import { OverviewPage } from './pages/OverviewPage';
import type { PageId } from './types/navigation';

const CUSTOMER_HANDLING_PAGES = [
  { id: 'overview', path: '/overview', label: 'Overview', icon: LayoutDashboard },
  { id: 'knowledge', path: '/knowledge', label: 'AI knowledge', icon: BookOpen },
  { id: 'agent', path: '/agent', label: 'Agent configuration', icon: Bot },
  { id: 'ai_playground', path: '/ai-playground', label: 'AI playground', icon: FlaskConical },
] as const;

const MAMEPILOT_PATHS: Partial<Record<PageId, string>> = {
  inbox: '/inbox',
  orders: '/orders',
  channels: '/settings',
  team: '/users',
  settings: '/settings',
  platform_admin: '/super-admin',
};

function SignInRequired() {
  return (
    <main className="flex min-h-screen items-center justify-center bg-slate-50 px-6 text-slate-900">
      <section className="w-full max-w-md rounded-2xl border border-slate-200 bg-white p-8 text-center">
        <h1 className="text-xl font-semibold">Sign in to MamePilot first</h1>
        <p className="mt-2 text-sm text-slate-600">
          Customer handling uses your existing MamePilot account and tenant.
        </p>
        <a
          href="/"
          className="mt-6 inline-flex min-h-11 items-center justify-center gap-2 rounded-xl bg-slate-900 px-4 text-sm font-semibold text-white hover:bg-slate-700 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-slate-900"
        >
          Open MamePilot
          <ArrowUpRight aria-hidden="true" className="h-4 w-4" />
        </a>
      </section>
    </main>
  );
}

function SessionVerificationFailed({ onRetry }: { onRetry: () => void }) {
  return (
    <main className="flex min-h-screen items-center justify-center bg-slate-50 px-6 text-slate-900">
      <section role="alert" className="w-full max-w-md rounded-2xl border border-slate-200 bg-white p-8 text-center">
        <h1 className="text-xl font-semibold">We couldn’t verify your MamePilot session</h1>
        <p className="mt-2 text-sm text-slate-600">
          Check your connection and try again. Your MamePilot sign-in is unchanged.
        </p>
        <button
          type="button"
          onClick={onRetry}
          className="mt-6 inline-flex min-h-11 items-center justify-center rounded-xl bg-slate-900 px-4 text-sm font-semibold text-white hover:bg-slate-700 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-slate-900"
        >
          Try again
        </button>
        <a
          href="/"
          className="ml-3 inline-flex min-h-11 items-center justify-center rounded-xl border border-slate-200 px-4 text-sm font-medium text-slate-700 hover:bg-slate-50 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-slate-900"
        >
          Open MamePilot
        </a>
      </section>
    </main>
  );
}

export default function App() {
  const { user, booting, sessionError, refresh } = useAuth();
  const location = useLocation();
  const navigate = useNavigate();

  if (booting) {
    return (
      <div className="flex min-h-screen items-center justify-center bg-slate-50 text-sm text-slate-600" role="status">
        Loading your MamePilot workspace…
      </div>
    );
  }

  if (!user) {
    return sessionError
      ? <SessionVerificationFailed onRetry={() => { void refresh(); }} />
      : <SignInRequired />;
  }

  const activePage = CUSTOMER_HANDLING_PAGES.find((page) => page.path === location.pathname);
  const navigatePage = (page: PageId) => {
    const internalPage = CUSTOMER_HANDLING_PAGES.find((item) => item.id === page);
    if (internalPage) {
      navigate(internalPage.path);
      return;
    }

    const parentPath = MAMEPILOT_PATHS[page];
    if (parentPath) window.location.assign(`/#${parentPath}`);
  };

  return (
    <div className="min-h-screen bg-slate-50 text-slate-900">
      <header className="border-b border-slate-200 bg-white">
        <div className="mx-auto flex max-w-7xl flex-wrap items-center justify-between gap-4 px-4 py-4 sm:px-6 lg:px-8">
          <div>
            <Link to="/overview" className="text-base font-semibold tracking-tight text-slate-900">
              MamePilot
            </Link>
            <p className="mt-0.5 text-xs text-slate-500">
              Customer Handling Agent · {user.tenantName}
            </p>
          </div>
          <a
            href="/"
            className="inline-flex min-h-10 items-center gap-2 rounded-xl border border-slate-200 px-3 text-sm font-medium text-slate-700 hover:bg-slate-50 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-slate-900"
          >
            Back to MamePilot
            <ArrowUpRight aria-hidden="true" className="h-4 w-4" />
          </a>
        </div>
      </header>

      <div className="mx-auto max-w-7xl px-4 py-5 sm:px-6 lg:px-8">
        <nav aria-label="Customer handling" className="mb-6 flex flex-wrap gap-2">
          {CUSTOMER_HANDLING_PAGES.map(({ id, path, label, icon: Icon }) => {
            const selected = activePage?.id === id;
            return (
              <Link
                key={id}
                to={path}
                aria-current={selected ? 'page' : undefined}
                className={`inline-flex min-h-10 items-center gap-2 rounded-xl px-3 text-sm font-medium focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-slate-900 ${
                  selected ? 'bg-slate-900 text-white' : 'border border-slate-200 bg-white text-slate-700 hover:bg-slate-100'
                }`}
              >
                <Icon aria-hidden="true" className="h-4 w-4" />
                {label}
              </Link>
            );
          })}
        </nav>

        <main>
          <Routes>
            <Route path="/" element={<Navigate to="/overview" replace />} />
            <Route path="/overview" element={<OverviewPage onNavigate={navigatePage} />} />
            <Route path="/knowledge" element={<KnowledgePage />} />
            <Route path="/agent" element={<AgentConfigPage key={user.tenantId} />} />
            <Route path="/ai-playground" element={<AgentPlaygroundPage key={user.tenantId} />} />
            <Route path="*" element={<Navigate to="/overview" replace />} />
          </Routes>
        </main>
      </div>
    </div>
  );
}
