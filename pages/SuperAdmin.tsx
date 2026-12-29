import React, { FormEvent, useCallback, useEffect, useLayoutEffect, useMemo, useRef, useState } from 'react';
import { useQueryClient } from '@tanstack/react-query';
import { useLocation, useNavigate } from 'react-router-dom';
import { Activity, Bell, Building2, CalendarClock, Check, ChevronDown, ChevronRight, CircleHelp, CreditCard, Eye, Globe2, LayoutDashboard, LoaderCircle, LogOut, Plus, RefreshCw, Search, Send, ShieldCheck, UserRound, Users, X, Settings, Sparkles } from 'lucide-react';
import { apiActionUrl, setPlatformTenantProxy } from '../src/services/apiClient';
import { PlatformTenantDeveloperProvider } from '../src/contexts/AuthProvider';
import DeveloperSettings from './DeveloperSettings';
import DeveloperNotes from './DeveloperNotes';
import DeveloperSubscriptions from './DeveloperSubscriptions';
import DeveloperWebhooks from './DeveloperWebhooks';
import { CAPABILITY_KEYS, CAPABILITY_LABELS, CAPABILITY_DESCRIPTIONS, getSubCapabilities, SUB_CAPABILITY_LABELS, normalizeCapabilities, normalizeSubCapabilities, toggleCapabilityWithRequirements } from '../src/utils/capabilities';
import type { AppCapabilityKey, AppCapabilityMap, SubCapabilityKey, SubCapabilityMap } from '../types';
import { compressImage } from '../utils';
import MobileActionFab from '../components/MobileActionFab';
import MobileTableEmptyState from '../components/MobileTableEmptyState';
import LlmSettingsPanel from '../components/LlmSettingsPanel';
import type { LlmConfiguration, LlmSettings } from '../types';
import { SharedToolsActionsPanel } from '../components/platform-admin/SharedToolsActionsPanel';
import type { SharedToolsSettings } from '../components/platform-admin/SharedToolsActionsPanel';
import type { AgentTool } from '../customer-handling-system/src/types/tools';

const PLATFORM_TOKEN_KEY = 'mamepilotPlatformToken';
type Section = 'overview' | 'tenants' | 'tenant-developer' | 'domains' | 'plans' | 'notifications' | 'operations' | 'shared' | 'profile';
type Tenant = { id: string; name: string; slug: string; hostname?: string; owner_name?: string; owner_email?: string; owner_phone?: string; business_mode?: string; status: string; provisioning_status: string; subscription_status?: string; subscription_plan_name?: string; subscription_plan_key?: string; trial_ends_at?: string; ends_at?: string; database_name?: string; health_status?: string; database_size_bytes?: number | string; timezone?: string; currency?: string; locale?: string; created_at?: string };
type Domain = { id: string; hostname: string; domain_type: string; status: string; verification_status?: string; is_primary: number; tenant_name: string; slug: string };
type Plan = { id: string; plan_key: string; name: string; monthly_price: string | number; yearly_price?: string | number; annual_price?: string | number; currency?: string; status: string; features_json?: string | null; limits_json?: string | null };
type Overview = { tenants?: number; active_tenants?: number; failed_tenants?: number; active_domains?: number; running_jobs?: number };
type PlatformNotification = { id: string; subject: string; contentHtml: string; targetRoles: string[]; targetDeployments: string[]; deploymentScope: string; startsAt?: string | null; endsAt?: string | null; createdAt?: string | null; createdByName?: string; actionConfig?: Record<string, unknown>; isActive: boolean; isSystemGenerated: boolean; recipientCount: number; readCount: number; actedCount: number };

async function platformAction<T>(action: string, payload: Record<string, unknown> = {}, token = sessionStorage.getItem(PLATFORM_TOKEN_KEY) || ''): Promise<T> {
  const response = await fetch(apiActionUrl(action), {
    method: 'POST',
    cache: 'no-store',
    headers: { 'Content-Type': 'application/json', ...(token ? { Authorization: `Bearer ${token}` } : {}) },
    body: JSON.stringify(payload),
    credentials: 'same-origin',
  });
  const data = await response.json().catch(() => ({}));
  if (!response.ok) throw new Error(data.error || `Platform request failed (${response.status})`);
  return data as T;
}

const nav: { id: Section; label: string; icon: React.ElementType }[] = [
  { id: 'overview', label: 'Overview', icon: LayoutDashboard },
  { id: 'tenants', label: 'Tenants', icon: Building2 },
  { id: 'domains', label: 'Domains', icon: Globe2 },
  { id: 'plans', label: 'Plans', icon: CreditCard },
  { id: 'notifications', label: 'Notifications', icon: Bell },
  { id: 'operations', label: 'Operations', icon: Activity },
  { id: 'shared', label: 'Shared settings', icon: Settings },
];
const title: Record<Section, string> = { overview: 'Platform overview', tenants: 'Tenants', 'tenant-developer': 'Tenant developer controls', domains: 'Domains', plans: 'Plans', notifications: 'Notifications', operations: 'Provisioning operations', shared: 'Shared settings', profile: 'Profile' };
const date = (value?: string) => {
  if (!value) return '—';
  const parsed = new Date(value.includes('T') ? value : `${value.replace(' ', 'T')}Z`);
  return Number.isNaN(parsed.getTime()) ? '—' : parsed.toLocaleDateString();
};
const statusClass = (status: string) => status === 'active' || status === 'completed' ? 'bg-emerald-50 text-emerald-700' : status.includes('fail') || status === 'suspended' ? 'bg-rose-50 text-rose-700' : status === 'inactive' ? 'bg-slate-100 text-slate-600' : 'bg-amber-50 text-amber-800';
function planCapabilityNames(plan?: Plan) {
  if (!plan?.features_json) return [] as string[];
  try {
    const decoded = JSON.parse(plan.features_json);
    if (Array.isArray(decoded)) return decoded.map(String);
    if (!decoded || typeof decoded !== 'object') return [] as string[];
    const flags = decoded.capabilities && typeof decoded.capabilities === 'object' ? decoded.capabilities : decoded;
    return Object.entries(flags).filter(([, enabled]) => enabled === true).map(([key]) => key);
  } catch { return [] as string[]; }
}

export default function SuperAdmin() {
  const location = useLocation();
  const navigate = useNavigate();
  const pathSection = location.pathname.split('/')[2] as Section | undefined;
  const pathNotificationId = location.pathname.split('/')[3] || '';
  const validSections: Section[] = ['overview', 'tenants', 'tenant-developer', 'domains', 'plans', 'notifications', 'operations', 'shared', 'profile'];
  const section: Section = pathSection && validSections.includes(pathSection) ? pathSection : 'overview';
  const setSection = (next: Section) => navigate(`/platform/${next}`);
  const [token, setToken] = useState(() => sessionStorage.getItem(PLATFORM_TOKEN_KEY) || '');
  const [admin, setAdmin] = useState<{ name: string; phone: string; role: string } | null>(null);
  const [phone, setPhone] = useState('');
  const [password, setPassword] = useState('');
  const [tenants, setTenants] = useState<Tenant[]>([]);
  const [tenantsLoaded, setTenantsLoaded] = useState(false);
  const [domains, setDomains] = useState<Domain[]>([]);
  const [plans, setPlans] = useState<Plan[]>([]);
  const [overview, setOverview] = useState<Overview>({});
  const [profileMenuOpen, setProfileMenuOpen] = useState(false);
  const [search, setSearch] = useState('');
  const [error, setError] = useState('');
  const [notice, setNotice] = useState('');
  const [busy, setBusy] = useState(false);
  const [loading, setLoading] = useState(false);
  const [showCreate, setShowCreate] = useState(false);
  const [form, setForm] = useState({ name: '', slug: '', businessMode: 'general_retail', planId: '', trialEnabled: false, trialDays: 14 });
  const [deleteTenant, setDeleteTenant] = useState<Tenant | null>(null);
  const [deleteDomain, setDeleteDomain] = useState('');
  const developerTenantId = section === 'tenant-developer' ? location.pathname.split('/')[3] || '' : '';
  const developerTenant = tenants.find((tenant) => tenant.id === developerTenantId) || null;

  const load = useCallback(async (activeToken = token) => {
    if (!activeToken) return;
    setLoading(true);
    setError('');
    try {
      const tasks: Promise<unknown>[] = [
        platformAction<{ tenants: Tenant[] }>('listTenants', { search }, activeToken).then((r) => { setTenants(r.tenants || []); setTenantsLoaded(true); }),
        platformAction<{ counts: Overview }>('platformOverview', {}, activeToken).then((r) => setOverview(r.counts || {})),
      ];
      if (section === 'domains') tasks.push(platformAction<{ domains: Domain[] }>('listDomains', {}, activeToken).then((r) => setDomains(r.domains || [])));
      if (section === 'plans' || showCreate) tasks.push(platformAction<{ plans: Plan[] }>('listSubscriptionPlans', {}, activeToken).then((r) => setPlans(r.plans || [])));
      await Promise.all(tasks);
    } catch (err) {
      const message = err instanceof Error ? err.message : 'Unable to load platform data.';
      if (/authentication required/i.test(message)) {
        sessionStorage.removeItem(PLATFORM_TOKEN_KEY);
        setToken('');
        setAdmin(null);
      }
      setError(message);
    } finally { setLoading(false); }
  }, [token, search, section, showCreate]);

  useEffect(() => {
    if (!token) return;
    platformAction<{ admin: { name: string; phone: string; role: string } }>('platformBootstrap', {}, token)
      .then((r) => setAdmin(r.admin))
      .catch((err) => { sessionStorage.removeItem(PLATFORM_TOKEN_KEY); setToken(''); setAdmin(null); setError(err.message); });
  // Bootstrap once per token; subsequent data refreshes use the current section.
  // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [token]);

  useEffect(() => { if (token) load(token); }, [load, token]);
  useEffect(() => {
    if (location.pathname === '/platform' || location.pathname === '/platform/' || !pathSection || !validSections.includes(pathSection)) {
      navigate('/platform/overview', { replace: true });
    }
  }, [location.pathname, navigate, pathSection]);

  const metricCards = useMemo(() => [
    ['Tenants', overview.tenants ?? 0, 'Registered businesses', Building2],
    ['Active', overview.active_tenants ?? 0, 'Currently available', ShieldCheck],
    ['Domains', overview.active_domains ?? 0, 'Active tenant domains', Globe2],
    ['Provisioning', overview.running_jobs ?? 0, 'Operations in progress', Activity],
    ['Needs attention', overview.failed_tenants ?? 0, 'Failed provisioning', CircleHelp],
  ] as const, [overview]);

  async function signIn(event: FormEvent) {
    event.preventDefault(); setBusy(true); setError('');
    try {
      const result = await platformAction<{ token?: string; admin?: { name: string; phone: string; role: string }; error?: string }>('platformLogin', { phone, password }, '');
      if (!result.token || !result.admin) throw new Error(result.error || 'Sign in failed. Check your phone and password.');
      sessionStorage.setItem(PLATFORM_TOKEN_KEY, result.token); setToken(result.token); setAdmin(result.admin); setPassword(''); navigate('/platform/overview', { replace: true });
    } catch (err) { setError(err instanceof Error ? err.message : 'Sign in failed.'); }
    finally { setBusy(false); }
  }

  async function createTenant(event: FormEvent) {
    event.preventDefault(); setBusy(true); setError(''); setNotice('');
    try {
      const result = await platformAction<{ tenant?: Tenant; provisioning?: { job?: { status?: string }; steps?: unknown[] } }>('createTenant', form);
      setNotice(result.provisioning?.job?.status === 'completed' ? `${form.name} was created and provisioned.` : `Tenant request accepted for ${form.name}.`);
      setForm({ name: '', slug: '', businessMode: 'general_retail', planId: '', trialEnabled: false, trialDays: 14 });
      setShowCreate(false); await load();
    } catch (err) { setError(err instanceof Error ? err.message : 'Tenant creation failed.'); }
    finally { setBusy(false); }
  }

  async function setTenantStatus(tenant: Tenant) {
    const next = tenant.status === 'suspended' ? 'active' : 'suspended';
    if (!window.confirm(`${next === 'suspended' ? 'Suspend' : 'Reactivate'} ${tenant.name}?`)) return;
    setBusy(true); setError(''); setNotice('');
    try {
      await platformAction(next === 'active' ? 'activateTenant' : 'suspendTenant', { tenantId: tenant.id, reason: 'Changed from platform dashboard' });
      setNotice(`${tenant.name} is now ${next}.`); await load();
    } catch (err) { setError(err instanceof Error ? err.message : 'Tenant update failed.'); }
    finally { setBusy(false); }
  }

  async function retryProvisioning(tenant: Tenant) {
    if (!window.confirm(`Retry provisioning for ${tenant.name}?`)) return;
    setBusy(true); setError(''); setNotice('');
    try {
      const result = await platformAction<{ job?: { status?: string } }>('retryTenantProvisioning', { tenantId: tenant.id });
      setNotice(result.job?.status === 'completed' ? `${tenant.name} was provisioned successfully.` : `Provisioning retry started for ${tenant.name}.`);
      await load();
    } catch (err) { setError(err instanceof Error ? err.message : 'Provisioning retry failed.'); }
    finally { setBusy(false); }
  }

  async function permanentlyDeleteTenant() {
    if (!deleteTenant) return;
    setBusy(true); setError('');
    try {
      await platformAction('deleteTenant', { tenantId: deleteTenant.id, hostname: deleteDomain });
      setNotice(`${deleteTenant.hostname || deleteTenant.name} was deleted and its domain released.`);
      setDeleteTenant(null); setDeleteDomain(''); await load();
    } catch (err) { setError(err instanceof Error ? err.message : 'Tenant deletion failed.'); }
    finally { setBusy(false); }
  }

  function logout() { sessionStorage.removeItem(PLATFORM_TOKEN_KEY); setToken(''); setAdmin(null); setTenants([]); setError(''); }

  if (!token) return (
    <main className="min-h-screen bg-slate-50 px-4 py-10 flex items-center justify-center">
      <div className="w-full max-w-[440px] overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-xl shadow-slate-200/60">
        <div className="border-b border-slate-100 px-8 pb-7 pt-8">
          <div className="mb-6 flex items-center gap-3"><img src="/uploads/Avatar.png" alt="MamePilot" className="h-11 w-11 rounded-xl object-cover" onError={(e) => { e.currentTarget.style.display = 'none'; }} /><div><div className="text-xl font-bold tracking-tight text-slate-900">MamePilot</div><div className="text-xs font-medium text-slate-500">Central platform</div></div></div>
          <h1 className="text-2xl font-semibold tracking-tight text-slate-900">Platform administration</h1>
          <p className="mt-2 text-sm leading-6 text-slate-500">Sign in with your MamePilot platform administrator account.</p>
        </div>
        <form onSubmit={signIn} className="space-y-5 px-8 py-7">
          {error && <div role="alert" className="rounded-lg border border-rose-200 bg-rose-50 px-4 py-3 text-sm text-rose-700">{error}</div>}
          <label className="block text-sm font-medium text-slate-700">Administrator phone<input type="tel" autoComplete="username" required value={phone} onChange={(e) => setPhone(e.target.value)} className="mt-2 block w-full rounded-lg border border-slate-300 bg-white px-3.5 py-3 text-base text-slate-900 outline-none transition focus:border-blue-500 focus:ring-4 focus:ring-blue-100" /></label>
          <label className="block text-sm font-medium text-slate-700">Password<input type="password" autoComplete="current-password" required value={password} onChange={(e) => setPassword(e.target.value)} className="mt-2 block w-full rounded-lg border border-slate-300 bg-white px-3.5 py-3 text-base text-slate-900 outline-none transition focus:border-blue-500 focus:ring-4 focus:ring-blue-100" /></label>
          <button disabled={busy} className="flex w-full items-center justify-center gap-2 rounded-lg bg-blue-700 px-4 py-3 font-semibold text-white shadow-sm transition hover:bg-blue-800 focus:outline-none focus:ring-4 focus:ring-blue-200 disabled:cursor-wait disabled:opacity-60">{busy && <LoaderCircle className="h-4 w-4 animate-spin" />}{busy ? 'Signing in…' : 'Sign in securely'}</button>
          <p className="text-center text-xs text-slate-500">Use the primary platform phone and password.</p>
        </form>
      </div>
    </main>
  );

  if (section === 'tenant-developer') {
    if (!developerTenant) return <main className="min-h-screen bg-slate-50 p-8 text-center text-sm font-medium text-slate-500">{loading || (!tenantsLoaded && !error) ? 'Loading tenant...' : error || 'Tenant not found.'}</main>;
    return <PlatformTenantDeveloperPage tenant={developerTenant} token={token} onBack={() => navigate('/platform/tenants')} />;
  }

  return (
    <div className="min-h-screen bg-[#f4f7fb] text-slate-800">
      <aside className="fixed inset-y-0 left-0 z-20 hidden w-64 border-r border-slate-200/80 bg-white lg:flex lg:flex-col">
        <div className="flex h-[72px] items-center gap-3 border-b border-slate-100 px-6"><img src="/uploads/Avatar.png" alt="" className="h-9 w-9 rounded-xl object-cover shadow-sm" onError={(e) => { e.currentTarget.style.display = 'none'; }} /><div><div className="font-bold tracking-tight text-slate-900">MamePilot</div><div className="text-[11px] font-medium text-slate-500">Platform console</div></div></div>
        <nav className="flex-1 space-y-1.5 px-3 py-5" aria-label="Platform navigation">{nav.map(({ id, label, icon: Icon }) => <button key={id} onClick={() => setSection(id)} className={`flex w-full items-center gap-3 rounded-xl px-3 py-2.5 text-left text-sm font-medium transition duration-200 focus:outline-none focus-visible:ring-4 focus-visible:ring-blue-100 ${section === id ? 'bg-blue-50 font-semibold text-blue-800 shadow-sm shadow-blue-950/5' : 'text-slate-600 hover:bg-slate-50 hover:text-slate-900'}`}><Icon className="h-[18px] w-[18px]" />{label}{section === id && <ChevronRight className="ml-auto h-4 w-4" />}</button>)}</nav>
      </aside>
      <header className="sticky top-0 z-10 flex h-[72px] items-center justify-between border-b border-slate-200/80 bg-white/95 px-4 shadow-sm shadow-slate-900/[0.02] backdrop-blur sm:px-7 lg:ml-64"><div className="flex items-center gap-3"><img src="/uploads/Avatar.png" alt="" className="h-8 w-8 rounded-lg object-cover lg:hidden" /><div><div className="text-xs font-medium text-slate-500">Platform <span className="px-1 text-slate-300">/</span> {title[section]}</div><h1 className="text-lg font-semibold tracking-tight text-slate-900">{title[section]}</h1></div></div><div className="flex items-center gap-3"><button onClick={() => load()} disabled={loading} aria-label="Refresh page" className="hidden items-center gap-2 rounded-xl border border-slate-200 bg-white px-3 py-2 text-sm font-medium text-slate-600 transition hover:border-slate-300 hover:bg-slate-50 focus:outline-none focus-visible:ring-4 focus-visible:ring-blue-100 disabled:opacity-50 sm:inline-flex"><RefreshCw className={`h-4 w-4 ${loading || tenants.length === 0 ? 'animate-spin' : ''}`} /><span className="hidden sm:inline">Refresh</span></button><div className="relative"><button onClick={() => setProfileMenuOpen((open) => !open)} aria-haspopup="menu" aria-expanded={profileMenuOpen} className="flex items-center gap-2 rounded-full p-1.5 pr-2 transition hover:bg-slate-100 focus:outline-none focus-visible:ring-4 focus-visible:ring-blue-100"><img src="/uploads/Empty_avatar.png" alt="" className="h-9 w-9 rounded-full border border-slate-200 object-cover" /><span className="hidden text-left sm:block"><span className="block max-w-36 truncate text-sm font-semibold text-slate-800">{admin?.name || 'Developer'}</span><span className="block text-xs text-slate-500">{admin?.phone}</span></span><ChevronDown className="h-4 w-4 text-slate-500" /></button>{profileMenuOpen && <div role="menu" className="absolute right-0 top-full z-30 mt-2 w-56 rounded-xl border border-slate-200 bg-white p-2 shadow-xl"><div className="border-b border-slate-100 px-3 py-2"><p className="truncate text-sm font-semibold text-slate-900">{admin?.name}</p><p className="truncate text-xs text-slate-500">{admin?.phone}</p></div><button role="menuitem" onClick={() => { setSection('profile'); setProfileMenuOpen(false); }} className="mt-1 flex w-full items-center gap-2 rounded-lg px-3 py-2 text-left text-sm text-slate-700 hover:bg-slate-50"><UserRound className="h-4 w-4" />Profile</button><button role="menuitem" onClick={logout} className="flex w-full items-center gap-2 rounded-lg px-3 py-2 text-left text-sm text-rose-700 hover:bg-rose-50"><LogOut className="h-4 w-4" />Logout</button></div>}</div></div></header>
      <nav className="flex gap-1 overflow-x-auto border-b border-slate-200 bg-white px-3 py-2 lg:hidden">{nav.map(({ id, label, icon: Icon }) => <button key={id} onClick={() => setSection(id)} className={`flex shrink-0 items-center gap-2 rounded-lg px-3 py-2 text-sm ${section === id ? 'bg-blue-50 font-semibold text-blue-700' : 'text-slate-600'}`}><Icon className="h-4 w-4" />{label}</button>)}</nav>
      <main className="mx-auto max-w-[1560px] p-4 sm:p-7 lg:ml-64">
        {error && <div role="alert" className="mb-5 flex items-start justify-between rounded-lg border border-rose-200 bg-rose-50 px-4 py-3 text-sm text-rose-700"><span>{error}</span><button onClick={() => setError('')} aria-label="Dismiss error"><X className="h-4 w-4" /></button></div>}
        {notice && <div role="status" className="mb-5 flex items-start justify-between rounded-lg border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800"><span>{notice}</span><button onClick={() => setNotice('')} aria-label="Dismiss message"><X className="h-4 w-4" /></button></div>}
        {section === 'overview' && (
          <>
            <div className="mb-6 flex flex-wrap items-end justify-between gap-4">
              <div>
                <p className="text-sm text-slate-500">A live view of businesses running on the central platform.</p>
                <p className="mt-1 text-xs text-slate-400">Counts are read directly from the platform database.</p>
              </div>
              <button onClick={() => { setSection('tenants'); setShowCreate(true); }} className="hidden items-center gap-2 rounded-lg bg-blue-700 px-4 py-2.5 text-sm font-semibold text-white hover:bg-blue-800 sm:inline-flex"><Plus className="h-4 w-4" />Create tenant</button>
            </div>
            <div className="grid gap-4 sm:grid-cols-2 xl:grid-cols-5">
              {metricCards.map(([label, value, hint, Icon]) => (
                <section key={label} className="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
                  <div className="flex items-center justify-between">
                    <span className="text-sm font-medium text-slate-500">{label}</span>
                    <Icon className="h-5 w-5 text-blue-600" />
                  </div>
                  <div className="mt-4 text-3xl font-semibold tracking-tight text-slate-900">{loading || tenants.length === 0 ? '—' : value}</div>
                  <div className="mt-1 text-xs text-slate-400">{hint}</div>
                </section>
              ))}
            </div>
            <section className="mt-6 overflow-hidden rounded-xl border border-slate-200 bg-white shadow-sm">
              <div className="flex items-center justify-between border-b border-slate-100 px-5 py-4">
                <div>
                  <h2 className="font-semibold text-slate-900">Recently added tenants</h2>
                  <p className="mt-1 text-xs text-slate-500">Most recently registered businesses</p>
                </div>
                <button onClick={() => setSection('tenants')} className="text-sm font-medium text-blue-700 hover:text-blue-900">View all</button>
              </div>
              <TenantTable
                tenants={tenants.slice(0, 6)}
                onStatus={setTenantStatus}
                onRetry={retryProvisioning}
                onDelete={setDeleteTenant}
                onDeveloper={(tenant) => navigate(`/platform/tenant-developer/${encodeURIComponent(tenant.id)}`)}
                onCreate={() => {
                  setSection('tenants');
                  setShowCreate(true);
                }}
                loading={loading}
                busy={busy}
              />
            </section>
          </>
        )}
        {section === 'tenants' && (
          <>
            <div className="mb-5 flex flex-wrap items-center justify-between gap-3">
              <div className="relative w-full max-w-md">
                <Search className="absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-slate-400" />
                <input value={search} onChange={(e) => setSearch(e.target.value)} onKeyDown={(e) => { if (e.key === 'Enter') load(); }} placeholder="Search business, slug or domain" className="w-full rounded-lg border border-slate-300 bg-white py-2.5 pl-9 pr-3 text-sm outline-none focus:border-blue-500 focus:ring-4 focus:ring-blue-100" />
              </div>
              <button onClick={() => setShowCreate(true)} className="hidden items-center gap-2 rounded-lg bg-blue-700 px-4 py-2.5 text-sm font-semibold text-white hover:bg-blue-800 sm:inline-flex"><Plus className="h-4 w-4" />Create tenant</button>
            </div>
            <section className="overflow-hidden rounded-xl border border-slate-200 bg-white shadow-sm">
              <TenantTable
                tenants={tenants}
                onStatus={setTenantStatus}
                onRetry={retryProvisioning}
                onDelete={setDeleteTenant}
                onDeveloper={(tenant) => navigate(`/platform/tenant-developer/${encodeURIComponent(tenant.id)}`)}
                onCreate={() => setShowCreate(true)}
                loading={loading}
                busy={busy}
              />
            </section>
          </>
        )}
        {section === 'domains' && <section className="overflow-hidden rounded-xl border border-slate-200 bg-white shadow-sm"><div className="border-b border-slate-100 px-5 py-4"><h2 className="font-semibold">Registered tenant domains</h2><p className="mt-1 text-xs text-slate-500">Domain and verification status from the central registry.</p></div><div className="overflow-x-auto"><table className="w-full min-w-[720px] text-left text-sm"><thead className="bg-slate-50 text-xs uppercase tracking-wide text-slate-500"><tr>{['Domain', 'Tenant', 'Type', 'Verification', 'Status'].map((x) => <th key={x} className="px-5 py-3 font-semibold">{x}</th>)}</tr></thead><tbody>{domains.map((d) => <tr key={d.id} className="border-t border-slate-100"><td className="px-5 py-4 font-medium text-slate-900">{d.hostname}{!!d.is_primary && <span className="ml-2 rounded bg-blue-50 px-2 py-0.5 text-[11px] text-blue-700">Primary</span>}</td><td>{d.tenant_name}<div className="text-xs text-slate-400">{d.slug}</div></td><td className="capitalize text-slate-600">{d.domain_type}</td><td><StatusPill status={d.verification_status || 'pending'} /></td><td><StatusPill status={d.status} /></td></tr>)}</tbody></table>{domains.length === 0 && <Empty label="No registered domains found." />}</div></section>}
        {section === 'plans' && <PlanManagementPanel plans={plans} onSaved={() => load()} />}
        {section === 'notifications' && <PlatformNotificationsPanel tenants={tenants} notificationId={pathNotificationId} onOpen={(id) => navigate(`/platform/notifications/${encodeURIComponent(id)}`)} onClose={() => navigate('/platform/notifications')} />}
        {section === 'operations' && <section className="overflow-hidden rounded-xl border border-slate-200 bg-white shadow-sm"><div className="border-b border-slate-100 px-5 py-4"><h2 className="font-semibold">Tenant provisioning</h2><p className="mt-1 text-xs text-slate-500">Provisioning state is sourced from the tenant registry.</p></div><TenantTable tenants={tenants.filter((t) => t.provisioning_status !== 'completed' || t.status === 'provisioning_failed')} onStatus={setTenantStatus} onRetry={retryProvisioning} onDelete={setDeleteTenant} onDeveloper={(tenant) => navigate(`/platform/tenant-developer/${encodeURIComponent(tenant.id)}`)} busy={busy} showProvisioning /></section>}
        {section === 'shared' && <SharedPlatformSettingsPanel />}
        {section === 'profile' && admin && <PlatformProfilePanel account={admin} onAccount={(account) => setAdmin(account)} />}
      </main>
      {!showCreate && !deleteTenant && tenants.length > 0 && (section === 'overview' || section === 'tenants') && (
        <MobileActionFab
          label="Create tenant"
          actions={[{
            label: 'Create tenant',
            onClick: () => {
              if (section === 'overview') setSection('tenants');
              setShowCreate(true);
            },
          }]}
        />
      )}
      {deleteTenant && <div className="fixed inset-0 z-40 grid place-items-center bg-slate-950/50 p-4"><form onSubmit={(event) => { event.preventDefault(); void permanentlyDeleteTenant(); }} className="w-full max-w-lg rounded-2xl bg-white p-6 shadow-2xl"><div className="flex items-start gap-3"><span className="grid h-10 w-10 shrink-0 place-items-center rounded-xl bg-rose-50 text-rose-700"><X className="h-5 w-5" /></span><div><h2 className="text-lg font-semibold text-slate-900">Delete tenant permanently?</h2><p className="mt-1 text-sm leading-6 text-slate-600">This removes its database, user, subscription, and domain reservation. This cannot be undone.</p></div></div><label className="mt-5 block text-sm font-medium text-slate-700">Type <span className="font-bold">{deleteTenant.hostname}</span> to confirm<input autoFocus required value={deleteDomain} onChange={(event) => setDeleteDomain(event.target.value)} className="mt-2 w-full rounded-lg border border-slate-300 px-3 py-2.5 font-mono text-sm focus:border-rose-500 focus:outline-none focus:ring-4 focus:ring-rose-100" placeholder={deleteTenant.hostname} /></label><div className="mt-6 flex justify-end gap-3"><button type="button" onClick={() => { setDeleteTenant(null); setDeleteDomain(''); }} className="rounded-lg border border-slate-300 px-4 py-2.5 text-sm font-medium text-slate-700 hover:bg-slate-50">Cancel</button><button disabled={busy || deleteDomain !== deleteTenant.hostname} className="rounded-lg bg-rose-700 px-4 py-2.5 text-sm font-semibold text-white hover:bg-rose-800 disabled:cursor-not-allowed disabled:opacity-50">{busy ? 'Deleting…' : 'Delete tenant'}</button></div></form></div>}
      {showCreate && <div className="fixed inset-0 z-30 flex items-center justify-center overflow-y-auto bg-slate-950/40 p-4" role="presentation" onMouseDown={(e) => { if (e.target === e.currentTarget) setShowCreate(false); }}><form onSubmit={createTenant} className="my-auto w-full max-w-2xl rounded-2xl bg-white p-6 shadow-2xl sm:p-8"><div className="mb-6 flex items-start justify-between"><div><h2 className="text-xl font-semibold text-slate-900">Create a tenant</h2><p className="mt-1 text-sm text-slate-500">Provision a business on the shared MamePilot platform.</p></div><button type="button" onClick={() => setShowCreate(false)} aria-label="Close dialog" className="rounded-lg p-2 text-slate-400 hover:bg-slate-100"><X className="h-5 w-5" /></button></div><div className="grid gap-4 sm:grid-cols-2">{([['name','Business name'],['slug','Subdomain slug']] as const).map(([key,label]) => <label key={key} className="text-sm font-medium text-slate-700">{label}<input required type="text" value={form[key]} onChange={(e) => setForm((old) => ({ ...old, [key]: e.target.value, ...(key === 'name' && !old.slug ? { slug: e.target.value.toLowerCase().trim().replace(/[^a-z0-9]+/g, '-').replace(/^-|-$/g, '') } : {}) }))} className="mt-1.5 block w-full rounded-lg border border-slate-300 px-3 py-2.5 outline-none focus:border-blue-500 focus:ring-4 focus:ring-blue-100" /></label>)}<label className="text-sm font-medium text-slate-700 sm:col-span-2">Business mode<select value={form.businessMode} onChange={(e) => setForm((old) => ({ ...old, businessMode: e.target.value }))} className="mt-1.5 block w-full rounded-lg border border-slate-300 bg-white px-3 py-2.5 outline-none focus:border-blue-500"><option value="general_retail">General retail</option><option value="sofa_cover">Sofa cover</option></select></label><label className="text-sm font-medium text-slate-700 sm:col-span-2">Subscription tier<select required value={form.planId} onChange={(e) => setForm((old) => ({ ...old, planId: e.target.value }))} className="mt-1.5 block w-full rounded-lg border border-slate-300 bg-white px-3 py-2.5 outline-none focus:border-blue-500"><option value="">Select a tier</option>{plans.filter((plan) => plan.status === 'active').map((plan) => <option key={plan.id} value={plan.id}>{plan.name} ({plan.plan_key}) � {Number(plan.monthly_price || 0).toLocaleString()} monthly</option>)}</select>{form.planId && <span className="mt-1 block text-xs text-slate-500">Included capabilities: {planCapabilityNames(plans.find((plan) => plan.id === form.planId)).map((capability) => capability.replaceAll('_', ' ')).join(', ') || 'Default app capabilities'}</span>}{!plans.some((plan) => plan.status === 'active') && <span className="mt-1 block text-xs text-amber-700">No active tiers are configured. Add an active plan in Subscription plans before creating a tenant.</span>}</label><p className="text-sm text-emerald-700 sm:col-span-2">Every new tenant automatically starts with a 3-day free trial.</p></div><div className="mt-6 flex justify-end gap-3"><button type="button" onClick={() => setShowCreate(false)} className="rounded-lg border border-slate-300 px-4 py-2.5 text-sm font-medium text-slate-700 hover:bg-slate-50">Cancel</button><button disabled={busy || !plans.some((plan) => plan.status === 'active')} className="inline-flex items-center gap-2 rounded-lg bg-blue-700 px-5 py-2.5 text-sm font-semibold text-white hover:bg-blue-800 disabled:opacity-60">{busy && <LoaderCircle className="h-4 w-4 animate-spin" />}{busy ? 'Provisioning…' : 'Create tenant'}</button></div></form></div>}
    </div>
  );
}

function StatusPill({ status }: { status: string }) { return <span className={`inline-flex rounded-full px-2.5 py-1 text-xs font-medium ${statusClass(status)}`}>{status.replaceAll('_', ' ')}</span>; }
function Empty({ label }: { label: string }) { return <div className="px-5 py-12 text-center text-sm text-slate-500">{label}</div>; }
function PlanManagementPanel({ plans, onSaved }: { plans: Plan[]; onSaved: () => Promise<void> }) {
  const defaultFeatures = () => {
    const capabilities = normalizeCapabilities({ dashboard: true, inventory: true, sales: true, pos: true });
    return { ...capabilities, subCapabilities: normalizeSubCapabilities(undefined, capabilities) } as Record<string, any>;
  };
  const blank = () => ({ id: '', planKey: '', name: '', monthlyPrice: 0, yearlyPrice: 0, active: true, features: defaultFeatures() });
  const [form, setForm] = useState(blank);
  const [expanded, setExpanded] = useState<Set<string>>(new Set());
  const [modalOpen, setModalOpen] = useState(false);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const [notice, setNotice] = useState('');
  useEffect(() => {
    if (!modalOpen) return;
    const closeOnEscape = (event: KeyboardEvent) => { if (event.key === 'Escape' && !busy) setModalOpen(false); };
    window.addEventListener('keydown', closeOnEscape);
    return () => window.removeEventListener('keydown', closeOnEscape);
  }, [modalOpen, busy]);
  function edit(plan: Plan) {
    let saved: Record<string, unknown> = {};
    try { saved = JSON.parse(plan.features_json || '{}'); } catch { saved = {}; }
    const rawCapabilities = (Array.isArray(saved) ? Object.fromEntries(saved.map((k) => [String(k), true])) : (saved.capabilities && typeof saved.capabilities === 'object' ? saved.capabilities : saved)) as Record<string, boolean>;
    const capabilities = normalizeCapabilities(rawCapabilities);
    const subCapabilities = normalizeSubCapabilities((saved.subCapabilities || {}) as SubCapabilityMap, capabilities);
    setForm({ id: plan.id, planKey: plan.plan_key, name: plan.name, monthlyPrice: Number(plan.monthly_price || 0), yearlyPrice: Number(plan.yearly_price || plan.annual_price || 0), active: plan.status === 'active', features: { ...capabilities, subCapabilities } });
    setExpanded(new Set());
    setNotice(''); setError('');
    setModalOpen(true);
  }
  async function save(event: FormEvent) {
    event.preventDefault(); setBusy(true); setError(''); setNotice('');
    try {
      await platformAction<{ plan: Plan }>('saveSubscriptionPlan', form as unknown as Record<string, unknown>);
      await onSaved(); setModalOpen(false); setNotice('Plan saved successfully.');
    } catch (err) { setError(err instanceof Error ? err.message : 'Unable to save this tier.'); }
    finally { setBusy(false); }
  }
  const toggleCapability = (key: AppCapabilityKey) => setForm((current) => {
    const { subCapabilities: rawSubs, ...capabilityFlags } = current.features as Record<string, any>;
    const capabilities = toggleCapabilityWithRequirements(capabilityFlags as AppCapabilityMap, key) as Record<string, any>;
    return { ...current, features: { ...capabilities, subCapabilities: normalizeSubCapabilities(rawSubs || {}, capabilities as AppCapabilityMap) } };
  });
  const toggleSubCapability = (key: SubCapabilityKey) => setForm((current) => ({ ...current, features: { ...current.features, subCapabilities: { ...(current.features.subCapabilities || {}), [key]: !current.features.subCapabilities?.[key] } } }));
  const selectedCapabilities = CAPABILITY_KEYS.filter((key) => Boolean(form.features[key])).length;
  const currency = plans.find((plan) => plan.id === form.id)?.currency || 'BDT';
  const inputClass = 'mt-2 w-full rounded-xl border border-slate-200 bg-white px-3.5 py-3 text-sm text-slate-900 outline-none transition placeholder:text-slate-400 hover:border-slate-300 focus:border-blue-500 focus:ring-4 focus:ring-blue-100 disabled:bg-slate-50';
  return <div className="space-y-6">
    <section className="relative overflow-hidden rounded-3xl bg-gradient-to-br from-[#102d50] via-[#174b77] to-[#1f6d95] p-6 text-white shadow-lg shadow-blue-950/10 sm:p-8">
      <div className="absolute -right-12 -top-20 h-64 w-64 rounded-full border border-white/10 bg-white/[0.04]" /><div className="absolute -bottom-28 right-28 h-64 w-64 rounded-full border border-white/10" />
      <div className="relative flex flex-col gap-6 sm:flex-row sm:items-end sm:justify-between"><div><span className="inline-flex items-center gap-2 rounded-full border border-white/15 bg-white/10 px-3 py-1.5 text-xs font-semibold text-blue-100"><Sparkles className="h-3.5 w-3.5" />Subscription catalog</span><h2 className="mt-4 text-2xl font-bold tracking-tight sm:text-3xl">Build plans that fit every business</h2><p className="mt-2 max-w-xl text-sm leading-6 text-blue-100/85">Set clear pricing, shape the capabilities each tier includes, and keep tenant subscriptions consistent.</p></div><button type="button" onClick={() => { setForm(blank()); setExpanded(new Set()); setError(''); setNotice(''); setModalOpen(true); }} className="inline-flex shrink-0 items-center justify-center gap-2 rounded-xl bg-white px-4 py-3 text-sm font-semibold text-[#123b61] shadow-sm transition hover:-translate-y-0.5 hover:bg-blue-50 focus:outline-none focus:ring-4 focus:ring-white/30"><Plus className="h-4 w-4" />Create plan</button></div>
      <div className="relative mt-7 grid gap-3 border-t border-white/15 pt-5 sm:grid-cols-3"><div><p className="text-xs font-medium text-blue-100/75">Total plans</p><p className="mt-1 text-2xl font-bold">{plans.length}</p></div><div><p className="text-xs font-medium text-blue-100/75">Available to tenants</p><p className="mt-1 text-2xl font-bold">{plans.filter((plan) => plan.status === 'active').length}</p></div><div><p className="text-xs font-medium text-blue-100/75">Capability catalog</p><p className="mt-1 text-2xl font-bold">{CAPABILITY_KEYS.length}</p></div></div>
    </section>

    {notice && <div role="status" className="rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800">{notice}</div>}
    <section className="overflow-hidden rounded-2xl border border-slate-200/80 bg-white shadow-sm shadow-slate-200/50">
      <div className="flex items-start justify-between gap-3 border-b border-slate-100 px-5 py-5 sm:px-6"><div><h3 className="font-bold text-slate-900">Your plans</h3><p className="mt-1 text-sm leading-5 text-slate-500">Select a card to edit its pricing and capabilities.</p></div><span className="rounded-lg bg-slate-100 px-2.5 py-1 text-xs font-semibold text-slate-600">{plans.length} plans</span></div>
      <div className="grid gap-4 p-4 sm:grid-cols-2 sm:p-5 xl:grid-cols-3">{plans.map((plan) => { const features = planCapabilityNames(plan); const annual = Number(plan.yearly_price || plan.annual_price || 0); return <button key={plan.id} type="button" onClick={() => edit(plan)} className="group relative flex min-h-[220px] flex-col rounded-2xl border border-slate-200 bg-white p-5 text-left shadow-sm transition duration-200 hover:-translate-y-0.5 hover:border-blue-200 hover:shadow-lg hover:shadow-slate-900/[0.06] focus:outline-none focus-visible:ring-4 focus-visible:ring-blue-100"><div className="flex items-start justify-between gap-3"><span className="grid h-10 w-10 place-items-center rounded-xl bg-blue-50 text-blue-700 transition group-hover:bg-blue-100"><CreditCard className="h-5 w-5" /></span><StatusPill status={plan.status} /></div><div className="mt-4"><p className="truncate text-lg font-bold tracking-tight text-slate-900">{plan.name}</p><p className="mt-1 truncate font-mono text-xs text-slate-500">{plan.plan_key}</p></div><div className="mt-4 flex items-end justify-between gap-2"><p className="text-xl font-bold tracking-tight text-slate-900">{plan.currency || 'BDT'} {Number(plan.monthly_price || 0).toLocaleString()}<span className="ml-1 text-xs font-medium text-slate-500">/ month</span></p><span className="shrink-0 text-xs text-slate-500">{features.length} features</span></div><div className="mt-auto flex items-center justify-between border-t border-slate-100 pt-4 text-xs"><span className="text-slate-500">Yearly {plan.currency || 'BDT'} {annual.toLocaleString()}</span><span className="font-semibold text-blue-700">Edit plan<ChevronRight className="ml-1 inline h-3.5 w-3.5 transition-transform group-hover:translate-x-0.5" /></span></div></button>; })}{plans.length === 0 && <div className="rounded-2xl border border-dashed border-slate-300 px-5 py-12 text-center sm:col-span-2 xl:col-span-3"><div className="mx-auto grid h-11 w-11 place-items-center rounded-2xl bg-slate-100 text-slate-500"><CreditCard className="h-5 w-5" /></div><p className="mt-3 text-sm font-semibold text-slate-800">No plans yet</p><p className="mt-1 text-xs leading-5 text-slate-500">Create your first plan to set tenant pricing and capabilities.</p><button type="button" onClick={() => { setForm(blank()); setError(''); setNotice(''); setModalOpen(true); }} className="mt-4 inline-flex items-center gap-2 rounded-lg bg-blue-700 px-4 py-2.5 text-sm font-semibold text-white transition hover:bg-blue-800"><Plus className="h-4 w-4" />Create plan</button></div>}</div>
    </section>

    {modalOpen && <div className="fixed inset-0 z-50 flex items-end justify-center bg-slate-950/55 p-0 backdrop-blur-[2px] sm:items-center sm:p-5" role="presentation" onMouseDown={(event) => { if (event.target === event.currentTarget && !busy) setModalOpen(false); }} onKeyDown={(event) => { if (event.key === 'Escape' && !busy) setModalOpen(false); }}><section role="dialog" aria-modal="true" aria-labelledby="plan-modal-title" className="flex max-h-[96dvh] w-full max-w-5xl flex-col overflow-hidden rounded-t-2xl bg-white shadow-2xl shadow-slate-950/30 sm:max-h-[92vh] sm:rounded-2xl">
        <div className="flex shrink-0 items-start justify-between gap-4 border-b border-slate-100 px-5 py-4 sm:px-7"><div><div className="flex items-center gap-2"><span className="grid h-8 w-8 place-items-center rounded-lg bg-blue-50 text-blue-700"><CreditCard className="h-4 w-4" /></span><h3 id="plan-modal-title" className="font-bold text-slate-900">{form.id ? 'Edit plan' : 'Create a plan'}</h3>{form.id && <StatusPill status={form.active ? 'active' : 'inactive'} />}</div><p className="mt-2 text-sm text-slate-500">Set pricing and choose the capabilities included in this plan.</p></div><button type="button" aria-label="Close plan editor" autoFocus disabled={busy} onClick={() => setModalOpen(false)} className="grid h-9 w-9 shrink-0 place-items-center rounded-lg text-slate-500 transition hover:bg-slate-100 hover:text-slate-800 focus:outline-none focus-visible:ring-4 focus-visible:ring-blue-100 disabled:opacity-50"><X className="h-5 w-5" /></button></div>
        <form onSubmit={save} className="min-h-0 flex-1 space-y-7 overflow-y-auto p-5 sm:p-7">
          <div><div className="mb-4 flex items-center gap-2"><span className="grid h-6 w-6 place-items-center rounded-full bg-slate-100 text-xs font-bold text-slate-600">1</span><h4 className="text-sm font-bold text-slate-900">Plan details</h4></div><div className="grid gap-4 sm:grid-cols-2"><label className="text-sm font-semibold text-slate-700">Plan name<input required value={form.name} onChange={(e) => setForm((f) => ({ ...f, name: e.target.value }))} placeholder="e.g. Growth" className={inputClass} /></label><label className="text-sm font-semibold text-slate-700">Plan identifier<input required pattern="[a-z0-9][a-z0-9_-]{1,63}" disabled={!!form.id} value={form.planKey} onChange={(e) => setForm((f) => ({ ...f, planKey: e.target.value }))} placeholder="e.g. growth" className={`${inputClass} font-mono`} /><span className="mt-1 block text-xs font-normal text-slate-500">Lowercase letters, numbers, hyphens, or underscores.</span></label><label className="text-sm font-semibold text-slate-700">Monthly price <span className="font-normal text-slate-400">({currency})</span><input type="number" min="0" step="0.01" value={form.monthlyPrice} onChange={(e) => setForm((f) => ({ ...f, monthlyPrice: Number(e.target.value) }))} className={inputClass} /></label><label className="text-sm font-semibold text-slate-700">Yearly price <span className="font-normal text-slate-400">({currency})</span><input type="number" min="0" step="0.01" value={form.yearlyPrice} onChange={(e) => setForm((f) => ({ ...f, yearlyPrice: Number(e.target.value) }))} className={inputClass} /></label></div></div>
          <div><div className="mb-4 flex flex-wrap items-center justify-between gap-3"><div><div className="flex items-center gap-2"><span className="grid h-6 w-6 place-items-center rounded-full bg-slate-100 text-xs font-bold text-slate-600">2</span><h4 className="text-sm font-bold text-slate-900">Included capabilities</h4></div><p className="mt-2 text-xs leading-5 text-slate-500">Choose what tenants on this plan can access. Expand a capability to fine-tune it.</p></div><span className="rounded-full bg-blue-50 px-3 py-1.5 text-xs font-semibold text-blue-700">{selectedCapabilities} of {CAPABILITY_KEYS.length} selected</span></div><div className="grid gap-3 sm:grid-cols-2">{CAPABILITY_KEYS.map((capability) => { const active = Boolean(form.features[capability]); const subKeys = getSubCapabilities(capability); const expandedCard = expanded.has(capability); return <article key={capability} className={`rounded-xl border p-4 transition duration-200 ${active ? 'border-blue-200 bg-blue-50/40' : 'border-slate-200 bg-white hover:border-slate-300'}`}><div className="flex items-start justify-between gap-3"><label className="flex min-w-0 flex-1 cursor-pointer items-start gap-3"><input type="checkbox" checked={active} onChange={() => toggleCapability(capability)} className="mt-0.5 h-4 w-4 rounded border-slate-300 text-blue-700 accent-blue-700 focus:ring-blue-500" /><span className="min-w-0"><span className={`block text-sm font-semibold ${active ? 'text-slate-900' : 'text-slate-600'}`}>{CAPABILITY_LABELS[capability]}</span><span className="mt-1 block text-xs leading-5 text-slate-500">{CAPABILITY_DESCRIPTIONS[capability]}</span></span></label>{active && <span className="grid h-5 w-5 shrink-0 place-items-center rounded-full bg-blue-100 text-blue-700"><Check className="h-3 w-3" /></span>}</div>{active && subKeys.length > 0 && <><button type="button" aria-expanded={expandedCard} onClick={() => setExpanded((old) => { const next = new Set(old); next.has(capability) ? next.delete(capability) : next.add(capability); return next; })} className="mt-3 inline-flex items-center gap-1.5 rounded-md text-xs font-semibold text-blue-700 transition hover:text-blue-900 focus:outline-none focus-visible:ring-4 focus-visible:ring-blue-100">Configure {subKeys.length} options<ChevronDown className={`h-3.5 w-3.5 transition-transform duration-200 ${expandedCard ? 'rotate-180' : ''}`} /></button>{expandedCard && <div className="mt-3 space-y-1 rounded-lg bg-white/80 p-3">{subKeys.map((subKey) => <label key={subKey} className="flex min-h-9 cursor-pointer items-center justify-between gap-3 rounded-md px-2 text-xs font-medium text-slate-700 transition hover:bg-slate-50"><span>{SUB_CAPABILITY_LABELS[subKey]}</span><input type="checkbox" checked={Boolean(form.features.subCapabilities?.[subKey])} onChange={() => toggleSubCapability(subKey)} className="h-4 w-4 rounded border-slate-300 text-blue-700 accent-blue-700 focus:ring-blue-500" /></label>)}</div>}</>}</article>; })}</div></div>
          <label className="flex cursor-pointer items-start gap-3 rounded-xl bg-slate-50 p-4 text-sm"><input type="checkbox" checked={form.active} onChange={(e) => setForm((f) => ({ ...f, active: e.target.checked }))} className="mt-0.5 h-4 w-4 rounded border-slate-300 accent-blue-700" /><span><span className="block font-semibold text-slate-800">Available for new tenants</span><span className="mt-1 block text-xs leading-5 text-slate-500">Turn this off to keep the plan on existing subscriptions without offering it to new tenants.</span></span></label>
          {(error || notice) && <div role={error ? 'alert' : 'status'} className={`rounded-xl px-4 py-3 text-sm ${error ? 'border border-rose-200 bg-rose-50 text-rose-700' : 'border border-emerald-200 bg-emerald-50 text-emerald-800'}`}>{error || notice}</div>}
          <div className="flex flex-col-reverse gap-3 border-t border-slate-100 pt-5 sm:flex-row sm:items-center sm:justify-between"><button type="button" onClick={() => { setForm(blank()); setExpanded(new Set()); setError(''); setNotice(''); }} className="rounded-xl px-4 py-2.5 text-sm font-semibold text-slate-600 transition hover:bg-slate-100 focus:outline-none focus-visible:ring-4 focus-visible:ring-slate-100">Clear form</button><button disabled={busy} className="inline-flex items-center justify-center gap-2 rounded-xl bg-[var(--primary-color,#0f2f57)] px-5 py-3 text-sm font-semibold text-white shadow-sm transition hover:-translate-y-0.5 hover:shadow-md focus:outline-none focus:ring-4 focus:ring-blue-100 disabled:cursor-wait disabled:opacity-60">{busy && <LoaderCircle className="h-4 w-4 animate-spin" />}{busy ? 'Saving plan…' : form.id ? 'Save changes' : 'Create plan'}</button></div>
        </form>
      </section></div>}
  </div>;
}
function PlatformNotificationsPanel({ tenants, notificationId, onOpen, onClose }: { tenants: Tenant[]; notificationId: string; onOpen: (id: string) => void; onClose: () => void }) {
  const [items, setItems] = useState<PlatformNotification[]>([]);
  const [loading, setLoading] = useState(true);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const [notice, setNotice] = useState('');
  const [detail, setDetail] = useState<{ notification: { id: string; subject: string; contentHtml: string }; targetRoles: string[]; deploymentScope: string; targetDeployments: string[]; recipients: Array<{ tenant_slug?: string; user_name?: string; user_role?: string; is_read?: number; read_at?: string | null; action_result?: string | null; acted_at?: string | null }> } | null>(null);
  const [detailLoading, setDetailLoading] = useState(false);
  const [form, setForm] = useState({ subject: '', content: '', targetRoles: ['Admin'], deploymentScope: 'all' as 'all' | 'include' | 'exclude', targetDeployments: [] as string[], scheduleMode: 'instant' as 'instant' | 'scheduled', startsAt: '', endsAt: '', actionKind: 'none' as 'none' | 'decision' | 'link_and_decision', actionUrl: '', decisionScope: 'all_users' as 'all_users' | 'single_user' });
  const roles = ['Admin', 'Developer', 'Employee'];
  const load = useCallback(async () => {
    setLoading(true);
    try {
      const response = await platformAction<{ notifications: PlatformNotification[] }>('listCentralNotifications');
      setItems(response.notifications || []); setError('');
    } catch (err) { setError(err instanceof Error ? err.message : 'Unable to load notifications.'); }
    finally { setLoading(false); }
  }, []);
  useEffect(() => { void load(); }, [load]);
  useEffect(() => {
    if (!notificationId) { setDetail(null); return; }
    let active = true;
    setDetailLoading(true); setDetail(null); setError('');
    platformAction<NonNullable<typeof detail>>('centralNotificationRecipients', { id: notificationId })
      .then((response) => { if (active) setDetail(response); })
      .catch((err) => { if (active) setError(err instanceof Error ? err.message : 'Unable to load notification details.'); })
      .finally(() => { if (active) setDetailLoading(false); });
    return () => { active = false; };
  }, [notificationId]);
  const toggleRole = (role: string) => setForm((current) => ({ ...current, targetRoles: current.targetRoles.includes(role) ? current.targetRoles.filter((value) => value !== role) : [...current.targetRoles, role] }));
  const toggleTenant = (slug: string) => setForm((current) => ({ ...current, targetDeployments: current.targetDeployments.includes(slug) ? current.targetDeployments.filter((value) => value !== slug) : [...current.targetDeployments, slug] }));
  const submit = async (event: FormEvent) => {
    event.preventDefault(); setBusy(true); setError(''); setNotice('');
    try {
      const toUtc = (value: string) => value ? new Date(value).toISOString().slice(0, 19).replace('T', ' ') : '';
      await platformAction('createCentralNotification', {
        subject: form.subject.trim(), content: form.content.trim(), targetRoles: form.targetRoles,
        deploymentScope: form.deploymentScope, targetDeployments: form.deploymentScope === 'all' ? [] : form.targetDeployments,
        startsAt: form.scheduleMode === 'scheduled' ? toUtc(form.startsAt) : '', endsAt: toUtc(form.endsAt),
        actionConfig: { kind: form.actionKind, linkUrl: form.actionUrl.trim(), decisionScope: form.decisionScope, decisionMode: 'record_only' },
      });
      setForm((current) => ({ ...current, subject: '', content: '', targetDeployments: [], scheduleMode: 'instant', startsAt: '', endsAt: '', actionKind: 'none', actionUrl: '' }));
      setNotice('Notification created. Tenants will receive it according to the selected schedule.');
      await load();
    } catch (err) { setError(err instanceof Error ? err.message : 'Unable to create notification.'); }
    finally { setBusy(false); }
  };
  const toggleStatus = async (item: PlatformNotification) => {
    setBusy(true); setError(''); setNotice('');
    try { await platformAction('setCentralNotificationStatus', { id: item.id, active: !item.isActive }); setNotice(`Notification ${item.isActive ? 'paused' : 'activated'}.`); await load(); }
    catch (err) { setError(err instanceof Error ? err.message : 'Unable to update notification.'); }
    finally { setBusy(false); }
  };
  const plain = (value: string) => value.replace(/<style[\s\S]*?<\/style>/gi, ' ').replace(/<script[\s\S]*?<\/script>/gi, ' ').replace(/<[^>]+>/g, ' ').replace(/&nbsp;/gi, ' ').replace(/&amp;/gi, '&').replace(/\s+/g, ' ').trim();
  const dateTime = (value?: string | null) => value ? new Date(value.includes('T') ? value : `${value.replace(' ', 'T')}Z`).toLocaleString() : '—';
  const inputClass = 'w-full rounded-xl border border-slate-200 bg-white px-3.5 py-3 text-sm text-slate-900 outline-none transition placeholder:text-slate-400 focus:border-blue-500 focus:ring-4 focus:ring-blue-100';

  if (notificationId) return <div className="space-y-5">
    <button type="button" onClick={onClose} className="inline-flex items-center gap-2 rounded-lg px-3 py-2 text-sm font-semibold text-slate-600 transition hover:bg-white hover:text-blue-700"><ChevronRight className="h-4 w-4 rotate-180" />Back to notifications</button>
    {error && <div role="alert" className="rounded-xl border border-rose-200 bg-rose-50 px-4 py-3 text-sm text-rose-700">{error}</div>}
    {detailLoading ? <section className="rounded-2xl border border-slate-200 bg-white p-10 text-center text-sm text-slate-500">Loading notification details…</section> : detail && <section className="overflow-hidden rounded-2xl border border-slate-200/80 bg-white shadow-sm"><div className="border-b border-slate-100 bg-slate-50/70 px-6 py-5"><p className="text-xs font-semibold uppercase tracking-wider text-blue-700">Notification report</p><h2 className="mt-2 text-xl font-bold text-slate-900">{detail.notification.subject}</h2><p className="mt-2 text-sm text-slate-600">For {detail.targetRoles.join(', ') || 'selected roles'} · {detail.deploymentScope === 'all' ? 'All tenants' : `${detail.targetDeployments.length} selected tenant(s)`}</p></div><div className="grid gap-3 border-b border-slate-100 p-5 sm:grid-cols-3"><div className="rounded-xl bg-slate-50 p-4"><p className="text-xs font-medium text-slate-500">Recipients</p><p className="mt-1 text-xl font-bold text-slate-900">{detail.recipients.length}</p></div><div className="rounded-xl bg-slate-50 p-4"><p className="text-xs font-medium text-slate-500">Read</p><p className="mt-1 text-xl font-bold text-slate-900">{detail.recipients.filter((recipient) => Number(recipient.is_read) === 1).length}</p></div><div className="rounded-xl bg-slate-50 p-4"><p className="text-xs font-medium text-slate-500">Responded</p><p className="mt-1 text-xl font-bold text-slate-900">{detail.recipients.filter((recipient) => Boolean(recipient.action_result)).length}</p></div></div><div className="border-b border-slate-100 px-6 py-5"><h3 className="text-sm font-bold text-slate-800">Message</h3><p className="mt-2 whitespace-pre-wrap text-sm leading-6 text-slate-600">{plain(detail.notification.contentHtml)}</p></div><div className="overflow-x-auto"><table className="w-full min-w-[620px] text-left text-sm"><thead className="bg-slate-50 text-xs uppercase tracking-wide text-slate-500"><tr>{['Tenant', 'Recipient', 'Role', 'Read', 'Response'].map((label) => <th key={label} className="px-5 py-3 font-semibold">{label}</th>)}</tr></thead><tbody>{detail.recipients.map((recipient, index) => <tr key={`${recipient.tenant_slug}-${index}`} className="border-t border-slate-100"><td className="px-5 py-3 font-medium text-slate-800">{recipient.tenant_slug || '—'}</td><td className="px-5 py-3 text-slate-600">{recipient.user_name || '—'}</td><td className="px-5 py-3 text-slate-600">{recipient.user_role || '—'}</td><td className="px-5 py-3 text-slate-600">{Number(recipient.is_read) === 1 ? dateTime(recipient.read_at) : 'Unread'}</td><td className="px-5 py-3 text-slate-600">{recipient.action_result || '—'}</td></tr>)}</tbody></table>{detail.recipients.length === 0 && <Empty label="No tenant recipients have received this notification yet." />}</div></section>}
  </div>;

  return <div className="space-y-6">
    <section className="relative overflow-hidden rounded-3xl bg-gradient-to-br from-[#102d50] via-[#174b77] to-[#1f6d95] p-6 text-white shadow-lg shadow-blue-950/10 sm:p-8"><div className="absolute -right-12 -top-20 h-64 w-64 rounded-full border border-white/10 bg-white/[0.04]" /><div className="relative flex flex-col gap-3 sm:flex-row sm:items-end sm:justify-between"><div><span className="inline-flex items-center gap-2 rounded-full border border-white/15 bg-white/10 px-3 py-1.5 text-xs font-semibold text-blue-100"><Bell className="h-3.5 w-3.5" />Central announcements</span><h2 className="mt-4 text-2xl font-bold tracking-tight sm:text-3xl">Notifications across your tenants</h2><p className="mt-2 max-w-2xl text-sm leading-6 text-blue-100/85">Write an announcement once, choose who sees it and where, and track tenant reach from the platform.</p></div><button type="button" onClick={() => void load()} disabled={loading} className="inline-flex items-center justify-center gap-2 rounded-xl border border-white/20 bg-white/10 px-4 py-2.5 text-sm font-semibold text-white transition hover:bg-white/20 disabled:opacity-50"><RefreshCw className={`h-4 w-4 ${loading || tenants.length === 0 ? 'animate-spin' : ''}`} />Refresh</button></div><div className="relative mt-6 grid gap-3 border-t border-white/15 pt-5 sm:grid-cols-3"><div><p className="text-xs text-blue-100/75">Announcements</p><p className="mt-1 text-2xl font-bold">{items.length}</p></div><div><p className="text-xs text-blue-100/75">Currently active</p><p className="mt-1 text-2xl font-bold">{items.filter((item) => item.isActive).length}</p></div><div><p className="text-xs text-blue-100/75">Registered tenants</p><p className="mt-1 text-2xl font-bold">{tenants.length}</p></div></div></section>
    {error && <div role="alert" className="rounded-xl border border-rose-200 bg-rose-50 px-4 py-3 text-sm text-rose-700">{error}</div>}{notice && <div role="status" className="rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800">{notice}</div>}
    <div className="grid items-start gap-6 2xl:grid-cols-[minmax(0,0.95fr)_minmax(0,1.05fr)]">
      <section className="overflow-hidden rounded-2xl border border-slate-200/80 bg-white shadow-sm shadow-slate-200/50"><div className="border-b border-slate-100 px-5 py-5"><p className="text-xs font-semibold uppercase tracking-wider text-blue-700">Compose</p><h3 className="mt-1 text-lg font-bold text-slate-900">Create notification</h3><p className="mt-1 text-sm text-slate-500">Send now or schedule a notice for selected tenant users.</p></div><form onSubmit={submit} className="space-y-5 p-5 sm:p-6">
        <label className="block text-sm font-semibold text-slate-700">Subject<input required maxLength={255} value={form.subject} onChange={(event) => setForm((current) => ({ ...current, subject: event.target.value }))} className={`${inputClass} mt-2`} placeholder="What should tenants know?" /></label>
        <label className="block text-sm font-semibold text-slate-700">Message<textarea required rows={5} value={form.content} onChange={(event) => setForm((current) => ({ ...current, content: event.target.value }))} className={`${inputClass} mt-2 resize-y`} placeholder="Write a clear announcement…" /></label>
        <div><p className="text-sm font-semibold text-slate-700">Recipient roles</p><div className="mt-2 flex flex-wrap gap-2">{roles.map((role) => { const selected = form.targetRoles.includes(role); return <button key={role} type="button" onClick={() => toggleRole(role)} className={`rounded-full px-3.5 py-2 text-xs font-semibold transition ${selected ? 'bg-blue-700 text-white shadow-sm' : 'border border-slate-200 bg-white text-slate-600 hover:border-blue-300 hover:text-blue-700'}`}>{role}</button>; })}</div></div>
        <div className="rounded-xl bg-slate-50 p-4"><div className="flex items-center gap-2"><Users className="h-4 w-4 text-blue-700" /><p className="text-sm font-semibold text-slate-800">Tenant audience</p></div><div className="mt-3 flex flex-wrap gap-2">{(['all', 'include', 'exclude'] as const).map((scope) => <button key={scope} type="button" onClick={() => setForm((current) => ({ ...current, deploymentScope: scope, targetDeployments: scope === 'all' ? [] : current.targetDeployments }))} className={`rounded-full px-3 py-1.5 text-xs font-semibold capitalize transition ${form.deploymentScope === scope ? 'bg-slate-900 text-white' : 'border border-slate-200 bg-white text-slate-600 hover:border-slate-300'}`}>{scope === 'all' ? 'All tenants' : scope === 'include' ? 'Only selected' : 'All except selected'}</button>)}</div>{form.deploymentScope !== 'all' && <div className="mt-3 max-h-40 space-y-1 overflow-y-auto rounded-lg border border-slate-200 bg-white p-2">{tenants.filter((tenant) => tenant.status === 'active').map((tenant) => <label key={tenant.id} className="flex cursor-pointer items-center gap-2 rounded-md px-2 py-2 text-sm text-slate-700 hover:bg-slate-50"><input type="checkbox" checked={form.targetDeployments.includes(tenant.slug)} onChange={() => toggleTenant(tenant.slug)} className="h-4 w-4 rounded border-slate-300 accent-blue-700" /><span className="min-w-0 flex-1 truncate">{tenant.name}</span><code className="text-[11px] text-slate-400">{tenant.slug}</code></label>)}{tenants.filter((tenant) => tenant.status === 'active').length === 0 && <p className="px-2 py-3 text-xs text-slate-500">No active tenants are available.</p>}</div>}</div>
        <div className="grid gap-4 sm:grid-cols-2"><label className="block text-sm font-semibold text-slate-700">Delivery<select value={form.scheduleMode} onChange={(event) => setForm((current) => ({ ...current, scheduleMode: event.target.value as 'instant' | 'scheduled' }))} className={`${inputClass} mt-2`}><option value="instant">Send immediately</option><option value="scheduled">Schedule</option></select></label><label className="block text-sm font-semibold text-slate-700"><span className="inline-flex items-center gap-1.5"><CalendarClock className="h-3.5 w-3.5" />Starts at</span><input type="datetime-local" disabled={form.scheduleMode === 'instant'} required={form.scheduleMode === 'scheduled'} value={form.startsAt} onChange={(event) => setForm((current) => ({ ...current, startsAt: event.target.value }))} className={`${inputClass} mt-2 disabled:bg-slate-50 disabled:text-slate-400`} /></label><label className="block text-sm font-semibold text-slate-700 sm:col-span-2">Ends at <span className="font-normal text-slate-400">(optional)</span><input type="datetime-local" value={form.endsAt} onChange={(event) => setForm((current) => ({ ...current, endsAt: event.target.value }))} className={`${inputClass} mt-2`} /></label></div>
        <div className="grid gap-4 sm:grid-cols-2"><label className="block text-sm font-semibold text-slate-700">Action<select value={form.actionKind} onChange={(event) => setForm((current) => ({ ...current, actionKind: event.target.value as typeof current.actionKind }))} className={`${inputClass} mt-2`}><option value="none">No action</option><option value="decision">Accept or decline</option><option value="link_and_decision">Link and decision</option></select></label>{(form.actionKind === 'decision' || form.actionKind === 'link_and_decision') && <label className="block text-sm font-semibold text-slate-700">Response requirement<select value={form.decisionScope} onChange={(event) => setForm((current) => ({ ...current, decisionScope: event.target.value as typeof current.decisionScope }))} className={`${inputClass} mt-2`}><option value="all_users">Every recipient</option><option value="single_user">First response</option></select></label>}{form.actionKind === 'link_and_decision' && <label className="block text-sm font-semibold text-slate-700 sm:col-span-2">Action URL<input type="url" required value={form.actionUrl} onChange={(event) => setForm((current) => ({ ...current, actionUrl: event.target.value }))} className={`${inputClass} mt-2`} placeholder="https://…" /></label>}</div>
        <div className="flex flex-col-reverse gap-3 border-t border-slate-100 pt-5 sm:flex-row sm:items-center sm:justify-between"><p className="text-xs leading-5 text-slate-500">Sent once, then delivered and tracked centrally.</p><button disabled={busy} className="inline-flex items-center justify-center gap-2 rounded-xl bg-[var(--primary-color,#0f2f57)] px-5 py-3 text-sm font-semibold text-white shadow-sm transition hover:-translate-y-0.5 hover:shadow-md disabled:cursor-wait disabled:opacity-60">{busy ? <LoaderCircle className="h-4 w-4 animate-spin" /> : <Send className="h-4 w-4" />}{busy ? 'Sending…' : form.scheduleMode === 'scheduled' ? 'Schedule notification' : 'Send notification'}</button></div>
      </form></section>
      <section className="overflow-hidden rounded-2xl border border-slate-200/80 bg-white shadow-sm shadow-slate-200/50"><div className="flex items-center justify-between gap-3 border-b border-slate-100 px-5 py-5"><div><p className="text-xs font-semibold uppercase tracking-wider text-blue-700">History</p><h3 className="mt-1 text-lg font-bold text-slate-900">Recent notifications</h3></div><span className="rounded-lg bg-slate-100 px-2.5 py-1 text-xs font-semibold text-slate-600">{items.length}</span></div><div className="space-y-3 p-4">{loading && items.length === 0 ? <div className="py-10 text-center text-sm text-slate-500">Loading notifications…</div> : items.length === 0 ? <Empty label="No platform notifications have been created yet." /> : items.map((item) => { const scheduled = Boolean(item.startsAt && new Date(item.startsAt.includes('T') ? item.startsAt : `${item.startsAt.replace(' ', 'T')}Z`).getTime() > Date.now()); return <article key={item.id} className="rounded-xl border border-slate-200 p-4 transition hover:border-slate-300"><div className="flex items-start justify-between gap-3"><button type="button" onClick={() => onOpen(item.id)} className="min-w-0 text-left focus:outline-none focus-visible:ring-4 focus-visible:ring-blue-100"><span className="block truncate font-semibold text-slate-900">{item.subject}</span><span className="mt-1 block text-xs text-slate-500">{item.targetRoles.join(', ')} · {item.deploymentScope === 'all' ? 'All tenants' : `${item.targetDeployments.length} selected tenant(s)`}</span></button><span className={`shrink-0 rounded-full px-2.5 py-1 text-[11px] font-semibold ${scheduled ? 'bg-blue-50 text-blue-700' : item.isActive ? 'bg-emerald-50 text-emerald-700' : 'bg-slate-100 text-slate-600'}`}>{scheduled ? 'Scheduled' : item.isActive ? 'Active' : 'Paused'}</span></div><p className="mt-3 line-clamp-2 text-sm leading-5 text-slate-600">{plain(item.contentHtml) || 'No message content'}</p><div className="mt-4 flex flex-wrap items-center justify-between gap-3 border-t border-slate-100 pt-3"><div className="flex flex-wrap gap-x-4 gap-y-1 text-xs text-slate-500"><span>{dateTime(item.createdAt)}</span><span>{item.recipientCount} recipients · {item.readCount} read</span><span>By {item.createdByName || 'Platform admin'}</span></div><div className="flex items-center gap-2"><button type="button" onClick={() => onOpen(item.id)} aria-label={`View ${item.subject} report`} className="rounded-lg p-2 text-slate-500 transition hover:bg-slate-100 hover:text-blue-700"><Eye className="h-4 w-4" /></button>{!item.isSystemGenerated && <button type="button" disabled={busy} onClick={() => void toggleStatus(item)} className={`rounded-lg px-3 py-2 text-xs font-semibold transition disabled:opacity-50 ${item.isActive ? 'text-amber-700 hover:bg-amber-50' : 'text-emerald-700 hover:bg-emerald-50'}`}>{item.isActive ? 'Pause' : 'Activate'}</button>}</div></div></article>; })}</div></section>
    </div>
  </div>;
}

function SharedPlatformSettingsPanel() {
  type SharedSettingKey = 'maintenance' | 'paymentGateway' | 'fraudChecker' | 'email' | 'llms' | 'metaMessaging' | 'tools';
  const [key, setKey] = useState<SharedSettingKey>('maintenance');
  const [values, setValues] = useState<Record<string, unknown>>({});
  const [llmSettings, setLlmSettings] = useState<LlmSettings>({ configurations: [], assignments: {} as LlmSettings['assignments'], multimodalConfigurations: [], multimodalAssignment: null });
  const [toolCatalog, setToolCatalog] = useState<AgentTool[]>([]);

  const [sharedAgents, setSharedAgents] = useState<Record<string, Record<string, unknown>>>({});
  const [loadedKey, setLoadedKey] = useState<SharedSettingKey | null>(null);
  const [message, setMessage] = useState('');
  const [error, setError] = useState('');
  const [busy, setBusy] = useState(false);
  const [compressingImage, setCompressingImage] = useState(false);
  const loadRequestRef = useRef(0);
  const activeKeyRef = useRef(key);
  const tabs = [
    { id: 'maintenance', label: 'Maintenance' },
    { id: 'llms', label: 'LLMs' },
    { id: 'paymentGateway', label: 'Payment Gateway' },
    { id: 'fraudChecker', label: 'Fraud Checker' },
    { id: 'email', label: 'Email' },
    { id: 'metaMessaging', label: 'Meta Messaging' },
    { id: 'tools', label: 'Tools & Actions' },
  ] as const;
  const labels = { maintenance: 'Maintenance mode', paymentGateway: 'Payment gateway', fraudChecker: 'Fraud checker', email: 'Email configuration', llms: 'Shared LLM settings', metaMessaging: 'Meta messaging', tools: 'Tools & Actions' };
  const load = useCallback(async () => {
    const requestId = ++loadRequestRef.current;
    setLoadedKey(null);
    setError('');
    try {
      const response = await platformAction<{
        settings: Record<string, Record<string, unknown>>;
        customerHandlingToolsCatalog: AgentTool[];

      }>('fetchPlatformSharedSettings');
      if (requestId !== loadRequestRef.current) return;
      setToolCatalog(response.customerHandlingToolsCatalog || []);

      setLlmSettings((response.settings?.llmSettings || {}) as unknown as LlmSettings);
      const savedAgents = ((response.settings?.customerHandlingAgents as { agents?: Record<string, Record<string, unknown>> } | undefined)?.agents) || {};
      setSharedAgents(savedAgents.primary_conversation_agent ? { primary_conversation_agent: savedAgents.primary_conversation_agent } : {});
      const loadedValues = (key === 'llms' ? response.settings?.llmSettings : key === 'tools' ? response.settings?.customerHandlingTools : response.settings?.[key]) || {};
      if (key === 'metaMessaging') {
        loadedValues.appId ||= loadedValues.messengerAppId || loadedValues.whatsappAppId || '';
        loadedValues.hasAppSecret ||= loadedValues.hasMessengerAppSecret || loadedValues.hasWhatsappAppSecret || Boolean(loadedValues.appSecret);
      }
      setValues(loadedValues);
      setLoadedKey(key);
    } catch (err) {
      if (requestId !== loadRequestRef.current) return;
      setError(err instanceof Error ? err.message : 'Unable to load shared settings.');
    }
  }, [key]);
  useEffect(() => { void load(); }, [load]);
  function selectSetting(nextKey: SharedSettingKey) {
    if (nextKey === key) {
      void load();
      return;
    }
    loadRequestRef.current += 1;
    activeKeyRef.current = nextKey;
    setLoadedKey(null);
    setError('');
    setMessage('');
    setKey(nextKey);
  }
  function setField(name: string, value: unknown) { setValues((old) => ({ ...old, [name]: value })); }
  async function save(event: FormEvent) {
    event.preventDefault(); setBusy(true); setError(''); setMessage('');
    try {
      const settingKey = key === 'llms' ? 'llmSettings' : key;
      const response = await platformAction<{ value?: Record<string, unknown> }>('savePlatformSharedSetting', { key: settingKey, value: values });
      if (response.value) setValues(response.value);
      if (key === 'metaMessaging') setValues((current) => ({ ...current, appSecret: '', messengerAppSecret: '', whatsappAppSecret: '', hasAppSecret: Boolean(current.appSecret || current.hasAppSecret || current.hasMessengerAppSecret || current.hasWhatsappAppSecret), hasMessengerAppSecret: Boolean(current.messengerAppSecret || current.hasMessengerAppSecret), hasWhatsappAppSecret: Boolean(current.whatsappAppSecret || current.hasWhatsappAppSecret), hasVerifyToken: Boolean(current.verifyToken || current.hasVerifyToken) }));
      setMessage(`${labels[key]} saved. All tenants will use this configuration.`);
    } catch (err) { setError(err instanceof Error ? err.message : 'Unable to save shared settings.'); }
    finally { setBusy(false); }
  }
  async function handleMaintenanceImageUpload(event: React.ChangeEvent<HTMLInputElement>) {
    const file = event.target.files?.[0];
    event.target.value = '';
    if (!file) return;
    if (!file.type.startsWith('image/')) { setError('Select a valid image file.'); return; }
    setCompressingImage(true); setError('');
    try {
      const imageUrl = await compressImage(file, { maxWidth: 1200, maxHeight: 1200, quality: 0.82, force: true });
      setValues((old) => ({ ...old, imageUrl, imageName: file.name }));
    } catch (err) { setError(err instanceof Error ? err.message : 'Failed to process the image.'); }
    finally { setCompressingImage(false); }
  }
  async function savePlatformLlmSettings(settings: LlmSettings): Promise<LlmSettings> {
    const requestId = ++loadRequestRef.current;
    const response = await platformAction<{ value: LlmSettings }>('savePlatformSharedSetting', { key: 'llmSettings', value: settings as unknown as Record<string, unknown> });
    setLlmSettings(response.value);
    if (activeKeyRef.current === 'llms' && requestId === loadRequestRef.current) {
      setValues(response.value as unknown as Record<string, unknown>);
      setLoadedKey('llms');
    }
    return response.value;
  }
  async function discoverPlatformLlmModels(configuration: LlmConfiguration): Promise<string[]> {
    const response = await platformAction<{ models: string[] }>('discoverPlatformLlmModels', { configuration });
    return response.models || [];
  }
  async function saveCustomerHandlingTools(settings: SharedToolsSettings): Promise<SharedToolsSettings> {
    const requestId = ++loadRequestRef.current;
    const response = await platformAction<{ value: Record<string, unknown> }>('savePlatformSharedSetting', { key: 'customerHandlingTools', value: settings });
    if (activeKeyRef.current === 'tools' && requestId === loadRequestRef.current) {
      setValues(response.value);
      setLoadedKey('tools');
    }
    return response.value as SharedToolsSettings;
  }
  const input = (name: string, label: string, type = 'text', placeholder = '') => <label key={name} className="block space-y-2"><span className="text-xs font-semibold text-slate-600">{label}</span><input type={type} value={String(values[name] ?? '')} onChange={(event) => setField(name, type === 'number' ? Number(event.target.value) : event.target.value)} placeholder={placeholder} className="w-full rounded-xl border border-slate-200 bg-white px-4 py-3 text-sm text-slate-900 outline-none transition hover:border-slate-300 focus:border-blue-500 focus:ring-4 focus:ring-blue-100" /></label>;
  return <div className="max-w-6xl space-y-6">
    <div className="rounded-2xl border border-blue-100 bg-blue-50/60 p-5 sm:p-6"><div className="flex items-start gap-3"><span className="mt-0.5 grid h-9 w-9 shrink-0 place-items-center rounded-xl bg-white text-blue-700 shadow-sm"><Settings className="h-4 w-4" /></span><div><h2 className="text-lg font-bold tracking-tight text-slate-900">Shared tenant settings</h2><p className="mt-1 max-w-2xl text-sm leading-6 text-slate-600">These values are managed once and applied to every registered tenant domain.</p></div></div></div>
    <div className="overflow-x-auto border-b border-slate-200"><div className="flex min-w-max gap-1" role="tablist" aria-label="Shared settings tabs">{tabs.map((tab) => <button key={tab.id} type="button" role="tab" aria-selected={key === tab.id} onClick={() => selectSetting(tab.id)} className={`border-b-2 px-4 py-3 text-sm font-semibold transition ${key === tab.id ? 'border-blue-700 text-blue-800' : 'border-transparent text-slate-500 hover:text-slate-800'}`}>{tab.label}</button>)}</div></div>
    <form onSubmit={(event) => { if (key === 'llms' || key === 'tools') event.preventDefault(); else void save(event); }} className="rounded-2xl border border-slate-200/80 bg-white p-5 shadow-sm shadow-slate-200/50 sm:p-8">
      {key === 'llms' && <div className="space-y-4"><div><h3 className="text-xl font-black text-gray-900">Shared LLM settings</h3><p className="mt-1 text-sm text-gray-500">These encrypted model profiles and assignments power AI features across every tenant.</p></div>{loadedKey === 'llms' ? <LlmSettingsPanel platformMode platformSettings={values as unknown as LlmSettings} onPlatformSave={savePlatformLlmSettings} onPlatformDiscover={discoverPlatformLlmModels} /> : error ? <div role="alert" className="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-rose-200 bg-rose-50 px-4 py-3 text-sm text-rose-700"><span>{error}</span><button type="button" onClick={() => void load()} className="rounded-lg border border-rose-300 px-3 py-2 font-semibold hover:bg-rose-100">Retry</button></div> : <p role="status" className="rounded-xl border border-slate-200 bg-slate-50 px-4 py-3 text-sm text-slate-600">Loading shared LLM settings…</p>}</div>}
      {key === 'tools' && (loadedKey === 'tools' ? <div className="space-y-6"><section className="space-y-4 rounded-2xl border border-slate-200 p-5"><div><h3 className="text-xl font-bold text-slate-900">Shared Primary Agent</h3><p className="mt-1 text-sm text-slate-600">Choose the main conversation model once for every tenant. Business data and tool execution remain tenant scoped.</p></div><label className="block max-w-xl space-y-2"><span className="text-xs font-semibold text-slate-600">Primary agent model</span><select value={String(sharedAgents.primary_conversation_agent?.modelId || '')} onChange={(event) => { const next = { ...sharedAgents, primary_conversation_agent: { ...(sharedAgents.primary_conversation_agent || {}), modelId: event.target.value || null } }; setSharedAgents(next); void platformAction('savePlatformSharedSetting', { key: 'customerHandlingAgents', value: { agents: { primary_conversation_agent: next.primary_conversation_agent } } }).then(() => setMessage('Primary model assigned across all tenants.')).catch((err: unknown) => setError(err instanceof Error ? err.message : 'Unable to save primary model.')); }} className="w-full rounded-xl border border-slate-200 bg-white px-4 py-3 text-sm"><option value="">Select a shared LLM profile</option>{(llmSettings.configurations || []).filter((profile) => profile.enabled).map((profile) => <option key={profile.id} value={profile.id}>{profile.label || profile.model}</option>)}</select></label><label className="block space-y-2"><span className="text-xs font-semibold text-slate-600">Shared primary instructions</span><textarea rows={5} value={String(sharedAgents.primary_conversation_agent?.systemPrompt || '')} onChange={(event) => setSharedAgents((old) => ({ ...old, primary_conversation_agent: { ...(old.primary_conversation_agent || {}), systemPrompt: event.target.value } }))} className="w-full rounded-xl border border-slate-200 px-4 py-3 text-sm" /><button type="button" disabled={busy} onClick={() => { setBusy(true); void platformAction('savePlatformSharedSetting', { key: 'customerHandlingAgents', value: { agents: { primary_conversation_agent: sharedAgents.primary_conversation_agent } } }).then((response: { value?: { agents?: Record<string, Record<string, unknown>> } }) => { setSharedAgents(response.value?.agents || sharedAgents); setMessage('Primary agent instructions saved for all tenants.'); }).catch((err: unknown) => setError(err instanceof Error ? err.message : 'Unable to save instructions.')).finally(() => setBusy(false)); }} className="rounded-lg bg-slate-900 px-4 py-2 text-sm font-semibold text-white disabled:opacity-50">Save instructions</button></label><p className="text-xs text-slate-500">The Primary Agent selects registered tools for each request. Model assignments for intelligent tools are configured below.</p></section><SharedToolsActionsPanel
        settings={values as SharedToolsSettings}
        catalog={toolCatalog}
        llmSettings={llmSettings}
        onSave={saveCustomerHandlingTools}
        onMessage={(text) => { setMessage(text); setError(''); }}
        onError={(text) => { setError(text); setMessage(''); }}
      /> </div> : error ? <div role="alert" className="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-rose-200 bg-rose-50 px-4 py-3 text-sm text-rose-700"><span>{error}</span><button type="button" onClick={() => void load()} className="rounded-lg border border-rose-300 px-3 py-2 font-semibold hover:bg-rose-100">Retry</button></div> : <p role="status" className="rounded-xl border border-slate-200 bg-slate-50 px-4 py-3 text-sm text-slate-600">Loading shared tool settings…</p>)}
      {key === 'metaMessaging' && <div className="space-y-5"><div><h3 className="text-xl font-black text-gray-900">Combined Meta developer app</h3><p className="mt-1 text-sm text-gray-500">Messenger, Instagram, and WhatsApp can use the same developer app. Messenger and WhatsApp use their own configuration IDs. Instagram uses its product-specific Business Login credentials and does not need a Facebook Page or configuration ID.</p></div><section className="rounded-xl border border-slate-200 p-4"><h4 className="mb-3 font-bold text-slate-800">Shared app credentials</h4><div className="grid gap-5 md:grid-cols-2">{input('appId', 'Meta App ID')}{input('appSecret', 'Meta App Secret', 'password', values.hasAppSecret ? 'Saved. Leave blank to keep current secret.' : 'Enter the combined Meta app secret')}</div></section><section className="rounded-xl border border-slate-200 p-4"><h4 className="mb-3 font-bold text-slate-800">Instagram Business Login credentials</h4><p className="mb-4 text-sm leading-6 text-slate-500">Copy both values from App Dashboard &gt; Instagram &gt; API setup with Instagram Login &gt; Set up Instagram business login &gt; Business login settings. These are required even when Instagram is part of the same Meta app.</p><div className="grid gap-5 md:grid-cols-2">{input('instagramAppId', 'Instagram App ID', 'text', 'Copy the Instagram App ID from Business login settings')}{input('instagramAppSecret', 'Instagram App Secret', 'password', values.hasInstagramAppSecret ? 'Saved. Leave blank to keep current secret.' : 'Copy the Instagram App Secret from Business login settings')}</div></section><section className="rounded-xl border border-slate-200 p-4"><h4 className="mb-3 font-bold text-slate-800">Channel configurations</h4><div className="grid gap-5 md:grid-cols-2">{input('messengerConfigId', 'Messenger Login for Business configuration ID')}{input('whatsappConfigId', 'WhatsApp Embedded Signup v4 configuration ID')}</div></section><div className="grid gap-5 md:grid-cols-2">{input('verifyToken', 'Webhook verify token', 'text', values.hasVerifyToken ? 'Saved. You can reuse or replace this token.' : 'Create a secure random token')}{input('graphVersion', 'Graph API version', 'text', 'v27.0')}</div><p className="text-xs leading-5 text-slate-500">Configure Messenger/Instagram and WhatsApp webhook subscriptions with their channel callback URLs. Both use this verify token and shared app secret. Add https://app.fiad.me/ to the Instagram product's Redirect URL and OAuth Redirect URIs.</p></div>}
      {key === 'maintenance' && <div className="space-y-5"><div><h3 className="text-xl font-black text-gray-900">Maintenance Mode</h3><p className="mt-1 text-sm text-gray-500">Control the maintenance page across every tenant.</p></div><label className="flex items-center gap-3 rounded-xl border border-gray-200 p-4 text-sm font-bold text-gray-700"><input type="checkbox" checked={Boolean(values.maintenanceEnabled)} onChange={(event) => setField('maintenanceEnabled', event.target.checked)} className="h-4 w-4 rounded" />Enable maintenance mode for all tenants</label><div className="grid gap-5 md:grid-cols-2"><div className="space-y-3"><span className="block text-xs font-semibold text-slate-600">Maintenance image</span><div className="flex items-center gap-4"><div className="grid h-24 w-32 shrink-0 place-items-center overflow-hidden rounded-xl border border-slate-200 bg-slate-50">{values.imageUrl ? <img src={String(values.imageUrl)} alt="Maintenance page preview" className="h-full w-full object-cover" /> : <span className="px-2 text-center text-xs text-slate-400">No image selected</span>}</div><div><label className="inline-flex cursor-pointer items-center rounded-lg border border-slate-200 px-3 py-2 text-sm font-semibold text-slate-700 hover:bg-slate-50">{compressingImage ? 'Processing…' : values.imageUrl ? 'Change image' : 'Upload image'}<input type="file" accept="image/*" className="hidden" disabled={compressingImage} onChange={(event) => void handleMaintenanceImageUpload(event)} /></label><p className="mt-2 text-xs text-slate-500">{String(values.imageName || (values.imageUrl ? 'Current maintenance image' : 'Choose an image to upload'))}</p></div></div></div>{input('endsAt', 'End time', 'datetime-local')}{input('caption', 'Caption')}{input('subtitle', 'Subtitle')}</div><label className="block space-y-2"><span className="text-xs font-black uppercase tracking-widest text-gray-400">Explanation</span><textarea rows={4} value={String(values.explanation ?? '')} onChange={(event) => setField('explanation', event.target.value)} className="w-full rounded-xl border border-gray-200 px-4 py-3 outline-none focus:border-[var(--primary-color,#0f2f57)]" /></label></div>}
      {key === 'paymentGateway' && <div className="space-y-5"><div><h3 className="text-xl font-black text-gray-900">PipraPay Gateway</h3><p className="mt-1 text-sm text-gray-500">Configure the payment gateway shared by all tenant domains. Webhook and return URLs are assigned automatically for each tenant.</p></div><div className="grid gap-5 md:grid-cols-2">{input('piprapayBaseUrl', 'PipraPay Base URL', 'url', 'https://checkout.my-domain.com')}{input('piprapayApiKey', 'PipraPay API Key', 'password')}{input('piprapayMerchantId', 'PipraPay Merchant ID')}{input('piprapayIpnSecret', 'PipraPay IPN Secret', 'password')}</div></div>}
      {key === 'fraudChecker' && <div className="space-y-5"><div><h3 className="text-xl font-black text-gray-900">Fraud Checker</h3><p className="mt-1 text-sm text-gray-500">Choose the shared fraud checker and configure its credentials.</p></div><div className="grid gap-3 md:grid-cols-2">{(['bdcourier', 'fraudspy'] as const).map((provider) => <label key={provider} className={`flex cursor-pointer items-center gap-3 rounded-xl border p-4 transition ${values.provider === provider ? 'border-[var(--primary-color,#0f2f57)] bg-blue-50/40 ring-1 ring-[var(--primary-color,#0f2f57)]' : 'border-gray-200 hover:border-gray-300'}`}><input type="radio" name="shared-fraud-provider" checked={values.provider === provider} onChange={() => setField('provider', provider)} /><span><b className="block text-sm text-gray-900">{provider === 'bdcourier' ? 'BDCourier' : 'FraudSpy'}</b><span className="text-xs text-gray-500">{provider === 'bdcourier' ? 'api.bdcourier.com' : 'FraudSpy API'}</span></span></label>)}</div><div className="grid gap-5 md:grid-cols-2">{input('apiKey', 'BDCourier API Key', 'password')}{input('fraudspyApiKey', 'FraudSpy API Key', 'password')}</div></div>}
      {key === 'email' && <div className="space-y-5"><div><h3 className="text-xl font-black text-gray-900">Email Configuration</h3><p className="mt-1 text-sm text-gray-500">Configure the recipient and authenticated SMTP server shared by every tenant.</p></div><div className="grid gap-5 md:grid-cols-2">{input('recipientEmail', 'Notification recipient', 'email')}{input('smtpHost', 'SMTP host')}{input('smtpPort', 'SMTP port', 'number')}{input('smtpUsername', 'SMTP username')}{input('smtpPassword', 'SMTP password', 'password')}{input('senderEmail', 'Sender email', 'email')}{input('senderName', 'Sender name')}<label className="block space-y-2"><span className="text-xs font-black uppercase tracking-widest text-gray-400">SMTP encryption</span><select value={String(values.smtpEncryption ?? 'tls')} onChange={(event) => setField('smtpEncryption', event.target.value)} className="w-full rounded-xl border border-gray-200 bg-white px-4 py-3"><option value="tls">TLS</option><option value="ssl">SSL</option><option value="none">None</option></select></label></div></div>}
      {key !== 'llms' && key !== 'tools' && <div className="mt-7 flex items-center gap-3"><button disabled={busy} className="rounded-xl bg-[var(--primary-color,#0f2f57)] px-5 py-3 text-sm font-black text-white disabled:opacity-50">{busy ? 'Saving…' : `Save ${tabs.find((tab) => tab.id === key)?.label}`}</button>{message && <p role="status" className="text-sm font-semibold text-emerald-700">{message}</p>}</div>}{key !== 'llms' && key !== 'tools' && error && <p role="alert" className="mt-4 text-sm text-rose-700">{error}</p>}
      {key === 'tools' && message && <p role="status" className="mt-4 text-sm font-semibold text-emerald-700">{message}</p>}
      {key === 'tools' && error && <p role="alert" className="mt-4 text-sm text-rose-700">{error}</p>}
    </form>
  </div>;
}

function PlatformProfilePanel({ account, onAccount }: { account: { name: string; phone: string; role: string }; onAccount: (account: { name: string; phone: string; role: string }) => void }) {
  const [name, setName] = useState(account.name);
  const [phone, setPhone] = useState(account.phone);
  const [password, setPassword] = useState('');
  const [message, setMessage] = useState('');
  const [error, setError] = useState('');
  const [busy, setBusy] = useState(false);
  async function save(event: FormEvent) {
    event.preventDefault(); setBusy(true); setError(''); setMessage('');
    try {
      const result = await platformAction<{ admin: typeof account }>('updatePlatformDeveloperAccount', { name, phone, password });
      onAccount(result.admin); setPassword(''); setMessage('Profile updated. These credentials sign in across the platform and all tenants.');
    } catch (err) { setError(err instanceof Error ? err.message : 'Unable to update the profile.'); }
    finally { setBusy(false); }
  }
  const profileInput = 'mt-2 w-full rounded-xl border border-slate-200 bg-white px-4 py-3 text-sm text-slate-900 outline-none transition hover:border-slate-300 focus:border-blue-500 focus:ring-4 focus:ring-blue-100';
  return <section className="max-w-2xl overflow-hidden rounded-2xl border border-slate-200/80 bg-white shadow-sm shadow-slate-200/50"><div className="flex items-center gap-4 border-b border-slate-100 bg-slate-50/70 p-6 sm:p-8"><img src="/uploads/Empty_avatar.png" alt="" className="h-16 w-16 rounded-full border border-slate-200 bg-white object-cover" /><div><h2 className="text-xl font-bold tracking-tight text-slate-900">Developer profile</h2><p className="mt-1 text-sm leading-5 text-slate-500">Update the shared developer account used for platform and tenant sign-in.</p></div></div><form onSubmit={save} className="space-y-5 p-6 sm:p-8"><label className="block text-sm font-semibold text-slate-700">Display name<input required value={name} onChange={(event) => setName(event.target.value)} className={profileInput} /></label><label className="block text-sm font-semibold text-slate-700">Phone<input required type="tel" autoComplete="tel" value={phone} onChange={(event) => setPhone(event.target.value)} className={profileInput} /></label><label className="block text-sm font-semibold text-slate-700">New password<input type="password" minLength={12} autoComplete="new-password" value={password} onChange={(event) => setPassword(event.target.value)} className={profileInput} placeholder="Leave blank to keep the current password" /></label><button disabled={busy} className="rounded-xl bg-[var(--primary-color,#0f2f57)] px-5 py-3 text-sm font-semibold text-white shadow-sm transition hover:-translate-y-0.5 hover:shadow-md focus:outline-none focus:ring-4 focus:ring-blue-100 disabled:opacity-50">{busy ? 'Saving…' : 'Save profile'}</button>{message && <p role="status" className="text-sm text-emerald-700">{message}</p>}{error && <p role="alert" className="text-sm text-rose-700">{error}</p>}</form></section>;
}
function PlatformTenantDeveloperPage({ tenant, token, onBack }: { tenant: Tenant; token: string; onBack: () => void }) {
  const queryClient = useQueryClient();
  const [tab, setTab] = useState<'overview' | 'settings' | 'notes' | 'subscription' | 'webhooks'>('overview');
  const [readyTenantId, setReadyTenantId] = useState('');
  useLayoutEffect(() => {
    setPlatformTenantProxy({
      action: (action, payload = {}) => platformAction('runPlatformTenantDeveloperAction', { tenantId: tenant.id, developerAction: action, payload: payload as Record<string, unknown> }, token),
      rest: (path, options = {}) => platformAction('runPlatformTenantDeveloperRest', { tenantId: tenant.id, path, method: options.method || 'GET', body: options.body || {} }, token),
    });
    void queryClient.invalidateQueries({ predicate: (query) => {
      const key = query.queryKey.map(String).join(':');
      return key.includes('developer') || key.includes('settings') || key.includes('deployments');
    } });
    setReadyTenantId(tenant.id);
    return () => setPlatformTenantProxy(null);
  }, [tenant.id, token, queryClient]);
  const tabs = [{ id: 'overview', label: 'Tenant overview' }, { id: 'settings', label: 'Developer settings' }, { id: 'notes', label: 'Developer notes' }, { id: 'subscription', label: 'Developer subscription' }, { id: 'webhooks', label: 'Webhooks' }] as const;
  return <div className="min-h-screen bg-slate-50"><header className="border-b border-slate-200 bg-white px-4 py-5 shadow-sm sm:px-8"><div className="mx-auto flex max-w-7xl items-center gap-4"><button type="button" onClick={onBack} className="rounded-lg border border-slate-200 px-3 py-2 text-sm font-semibold text-slate-700 hover:bg-slate-50">Back to tenants</button><div><p className="text-xs font-semibold uppercase tracking-wider text-blue-700">Tenant developer controls</p><h1 className="mt-1 text-xl font-bold text-slate-900">{tenant.name} <span className="font-medium text-slate-500">· {tenant.slug}</span></h1></div></div></header><main className="mx-auto max-w-7xl p-4 sm:p-8"><nav className="mb-6 flex gap-1 overflow-x-auto border-b border-slate-200 bg-white px-4" role="tablist" aria-label="Tenant developer controls">{tabs.map((item) => <button key={item.id} type="button" role="tab" aria-selected={tab === item.id} onClick={() => setTab(item.id)} className={`shrink-0 border-b-2 px-4 py-3 text-sm font-semibold ${tab === item.id ? 'border-blue-700 text-blue-800' : 'border-transparent text-slate-500 hover:text-slate-800'}`}>{item.label}</button>)}</nav>{readyTenantId !== tenant.id ? <div className="rounded-xl border border-slate-200 bg-white p-8 text-center text-sm text-slate-500">Loading tenant controls…</div> : tab === 'overview' ? <TenantOverview tenant={tenant} /> : <PlatformTenantDeveloperProvider tenant={tenant}>{tab === 'settings' ? <DeveloperSettings platformMode /> : tab === 'notes' ? <DeveloperNotes /> : tab === 'subscription' ? <DeveloperSubscriptions tenantSlug={tenant.slug} /> : <DeveloperWebhooks tenantHostname={tenant.hostname} />}</PlatformTenantDeveloperProvider>}</main></div>;
}
function TenantOverview({ tenant }: { tenant: Tenant }) {
  const item = (label: string, value?: string | number | null) => <div key={label}><dt className="text-xs font-medium uppercase tracking-wide text-slate-500">{label}</dt><dd className="mt-1 break-words text-sm font-semibold text-slate-900">{value === undefined || value === null || value === '' ? '—' : String(value)}</dd></div>;
  const card = (title: string, rows: React.ReactNode[]) => <section className="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm"><h2 className="mb-5 text-sm font-bold text-slate-900">{title}</h2><dl className="grid gap-4 sm:grid-cols-2">{rows}</dl></section>;
  return <div className="grid gap-5 md:grid-cols-2 xl:grid-cols-4">
    {card('Tenant', [item('Business name', tenant.name), item('Tenant ID', tenant.id), item('Slug', tenant.slug), item('Business type', tenant.business_mode), item('Created', date(tenant.created_at))])}
    {card('Owner', [item('Full name', tenant.owner_name), item('Phone', tenant.owner_phone), item('Email', tenant.owner_email)])}
    {card('Domain and database', [item('Primary domain', tenant.hostname), item('Tenant status', tenant.status), item('Provisioning', tenant.provisioning_status), item('Database', tenant.database_name), item('Database health', tenant.health_status), item('Database size', tenant.database_size_bytes === undefined ? undefined : (Number(tenant.database_size_bytes) / 1048576).toFixed(1) + ' MB'), item('Timezone', tenant.timezone), item('Currency / locale', [tenant.currency, tenant.locale].filter(Boolean).join(' / '))])}
    {card('Subscription', [item('Plan', tenant.subscription_plan_name || tenant.subscription_plan_key), item('Status', tenant.subscription_status), item('Trial ends', date(tenant.trial_ends_at)), item('Subscription ends', date(tenant.ends_at))])}
  </div>;
}
function TenantTable({ tenants, onStatus, onRetry, onDeveloper, onDelete, onCreate, loading = false, busy, showProvisioning = false }: { tenants: Tenant[]; onStatus: (tenant: Tenant) => void; onRetry: (tenant: Tenant) => void; onDeveloper?: (tenant: Tenant) => void; onDelete?: (tenant: Tenant) => void; onCreate?: () => void; loading?: boolean; busy: boolean; showProvisioning?: boolean }) {
  const showMobileEmptyState = !loading && tenants.length === 0 && Boolean(onCreate);

  return (
    <>
      {showMobileEmptyState && (
        <MobileTableEmptyState
          className="sm:hidden"
          entityName="tenant"
          entityPlural="tenants"
          onCreate={onCreate}
        />
      )}
      <div className={`${showMobileEmptyState ? 'hidden sm:block' : ''} overflow-x-auto`}>
        <table className="w-full min-w-[820px] text-left text-sm">
          <thead className="bg-slate-50 text-xs uppercase tracking-wide text-slate-500">
            <tr>{['Business', 'Owner', 'Domain', 'Tenant status', ...(showProvisioning ? ['Provisioning'] : []), 'Created', ''].map((x, i) => <th key={`${x}-${i}`} className="px-5 py-3 font-semibold">{x}</th>)}</tr>
          </thead>
          <tbody>
            {tenants.map((tenant) => (
              <tr key={tenant.id} className="border-t border-slate-100 hover:bg-slate-50/70">
                <td className="px-5 py-4">
                  <div className="font-semibold text-slate-900">{tenant.name}</div>
                  <div className="mt-0.5 text-xs text-slate-500">{tenant.slug} · {tenant.business_mode || 'general_retail'}</div>
                </td>
                <td className="text-slate-600">{tenant.owner_name || '—'}<div className="text-xs text-slate-400">{tenant.owner_email || tenant.owner_phone || ''}</div></td>
                <td className="text-slate-600">{tenant.hostname || '—'}</td>
                <td><StatusPill status={tenant.status} /></td>
                {showProvisioning && <td><StatusPill status={tenant.provisioning_status} /></td>}
                <td className="text-slate-500">{date(tenant.created_at)}</td>
                <td className="pr-5 text-right">
                  {onDeveloper && <button type="button" onClick={() => onDeveloper(tenant)} className="mr-2 rounded-md px-3 py-1.5 text-xs font-semibold text-blue-700 hover:bg-blue-50">Developer controls</button>}
                  {tenant.provisioning_status === 'failed' && <button disabled={busy} onClick={() => onRetry(tenant)} className="mr-2 rounded-md px-3 py-1.5 text-xs font-semibold text-amber-800 hover:bg-amber-50 disabled:opacity-40">Retry provisioning</button>}
                  {tenant.status === 'suspended' && tenant.provisioning_status !== 'completed' ? <span className="text-xs text-slate-400">Provision first</span> : <button disabled={busy} onClick={() => onStatus(tenant)} className={`rounded-md px-3 py-1.5 text-xs font-semibold disabled:opacity-40 ${tenant.status === 'suspended' ? 'text-blue-700 hover:bg-blue-50' : 'text-rose-700 hover:bg-rose-50'}`}>{tenant.status === 'suspended' ? 'Reactivate' : 'Suspend'}</button>}
                  {onDelete && <button disabled={busy} onClick={() => onDelete(tenant)} className="ml-2 rounded-md px-3 py-1.5 text-xs font-semibold text-rose-700 hover:bg-rose-50 disabled:opacity-40">Delete</button>}
                </td>
              </tr>
            ))}
          </tbody>
        </table>
        {tenants.length === 0 && <Empty label="No tenants match this view." />}
      </div>
    </>
  );
}
