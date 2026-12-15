import React, { useEffect, useMemo, useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { CalendarDays, ChevronDown, RotateCcw, Save } from 'lucide-react';
import { CAPABILITY_KEYS, CAPABILITY_LABELS, CAPABILITY_DESCRIPTIONS, getSubCapabilities, normalizeCapabilities, normalizeSubCapabilities, toggleCapabilityWithRequirements, SUB_CAPABILITY_LABELS } from '../src/utils/capabilities';
import { fetchDeveloperTenantSubscriptions, saveDeveloperTenantSubscriptionOverrides, updateDeveloperTenantSubscriptionPricing, updateDeveloperTenantSubscriptionRenewalDate } from '../src/services/supabaseQueries';
import { useToastNotifications } from '../src/contexts/ToastContext';
import type { AppCapabilityKey, AppCapabilityMap, SubCapabilityKey, SubCapabilityMap } from '../types';

type TenantSubscription = {
  slug: string; name: string; domain: string; tenantStatus: string; subscriptionStatus: string;
  billingCycle: string; trialEndsAt?: string | null; endsAt?: string | null; planId: string;
  planKey: string; planName: string; monthlyPrice: number; yearlyPrice: number;
  planMonthlyPrice: number; planYearlyPrice: number;
  planFeatures: Record<string, any>; featureOverrides: Record<string, any> | null;
  effectiveFeatures: Record<string, any>;
};

const money = (amount: number) => new Intl.NumberFormat(undefined, { style: 'currency', currency: 'BDT', maximumFractionDigits: 0 }).format(amount);

export default function DeveloperSubscriptions({ tenantSlug }: { tenantSlug?: string } = {}) {
  const toast = useToastNotifications();
  const queryClient = useQueryClient();
  const tenantsQuery = useQuery({ queryKey: ['developer-tenant-subscriptions', tenantSlug || 'all'], queryFn: () => fetchDeveloperTenantSubscriptions(tenantSlug) });
  const tenants = (tenantsQuery.data?.tenants || []) as TenantSubscription[];
  const [selectedSlug, setSelectedSlug] = useState('');
  const [features, setFeatures] = useState<Record<string, any>>({});
  const [renewalDate, setRenewalDate] = useState('');
  const [monthlyPrice, setMonthlyPrice] = useState('');
  const [yearlyPrice, setYearlyPrice] = useState('');
  const [expanded, setExpanded] = useState<Set<string>>(new Set());
  const selected = tenantSlug ? tenants.find((tenant) => tenant.slug === tenantSlug) : tenants.find((tenant) => tenant.slug === selectedSlug) || tenants[0];

  useEffect(() => {
    if (!tenantSlug && !selectedSlug && tenants[0]) setSelectedSlug(tenants[0].slug);
  }, [selectedSlug, tenantSlug, tenants]);

  useEffect(() => {
    if (!selected) return;
    const current = normalizeCapabilities(selected.effectiveFeatures);
    current.subCapabilities = normalizeSubCapabilities(selected.effectiveFeatures.subCapabilities as SubCapabilityMap, current);
    setFeatures(current as Record<string, any>);
    setRenewalDate((selected.endsAt || selected.trialEndsAt || '').slice(0, 10));
    setMonthlyPrice(String(selected.monthlyPrice));
    setYearlyPrice(String(selected.yearlyPrice));
    setExpanded(new Set());
  }, [selected?.slug, selected?.effectiveFeatures, selected?.monthlyPrice, selected?.yearlyPrice]);

  const resetMutation = useMutation({
    mutationFn: () => saveDeveloperTenantSubscriptionOverrides({ slug: selected!.slug, resetOverrides: true }),
    onSuccess: async () => { await queryClient.invalidateQueries({ queryKey: ['developer-tenant-subscriptions'] }); toast.success('Tenant now uses its plan capabilities.'); },
    onError: (error: Error) => toast.error(error.message || 'Could not reset tenant overrides.'),
  });
  const saveMutation = useMutation({
    mutationFn: () => saveDeveloperTenantSubscriptionOverrides({ slug: selected!.slug, featureOverrides: features }),
    onSuccess: async () => { await queryClient.invalidateQueries({ queryKey: ['developer-tenant-subscriptions'] }); toast.success('Tenant capability overrides saved.'); },
    onError: (error: Error) => toast.error(error.message || 'Could not save tenant overrides.'),
  });
  const renewalDateMutation = useMutation({
    mutationFn: () => updateDeveloperTenantSubscriptionRenewalDate({ slug: selected!.slug, renewalDate }),
    onSuccess: async () => { await queryClient.invalidateQueries({ queryKey: ['developer-tenant-subscriptions'] }); toast.success('Tenant renewal date updated.'); },
    onError: (error: Error) => toast.error(error.message || 'Could not update the tenant renewal date.'),
  });
  const pricingMutation = useMutation({
    mutationFn: () => updateDeveloperTenantSubscriptionPricing({ slug: selected!.slug, monthlyPrice: Number(monthlyPrice), yearlyPrice: Number(yearlyPrice) }),
    onSuccess: async () => { await queryClient.invalidateQueries({ queryKey: ['developer-tenant-subscriptions'] }); toast.success('Tenant subscription prices updated.'); },
    onError: (error: Error) => toast.error(error.message || 'Could not update tenant subscription prices.'),
  });

  const planFeatures = useMemo(() => {
    if (!selected) return normalizeCapabilities({});
    return normalizeCapabilities(selected.planFeatures);
  }, [selected]);

  const toggleCapability = (key: AppCapabilityKey) => setFeatures((current) => {
    const { subCapabilities, ...capabilityFlags } = current as AppCapabilityMap & { subCapabilities?: SubCapabilityMap };
    const next = toggleCapabilityWithRequirements(capabilityFlags as AppCapabilityMap, key) as AppCapabilityMap & { subCapabilities?: SubCapabilityMap };
    next.subCapabilities = normalizeSubCapabilities(subCapabilities, next);
    return next;
  });
  const toggleSubCapability = (key: SubCapabilityKey) => setFeatures((current) => ({
    ...current,
    subCapabilities: { ...(current.subCapabilities || {}), [key]: !current.subCapabilities?.[key] },
  }));

  if (tenantsQuery.isPending) return <div className="p-8 text-sm font-semibold text-gray-500">Loading tenant subscriptions…</div>;
  if (tenantsQuery.isError) return <div className="rounded-2xl border border-rose-200 bg-rose-50 p-6 text-sm font-semibold text-rose-700">{(tenantsQuery.error as Error).message || 'Could not load tenants.'}</div>;

  return <div className="mx-auto max-w-7xl space-y-6 pb-12">
    {!tenantSlug && <header><p className="text-xs font-black uppercase tracking-[0.18em] text-gray-400">Developer tools</p><h1 className="mt-2 text-3xl font-black text-gray-900">Developer subscriptions</h1><p className="mt-2 max-w-3xl text-sm leading-6 text-gray-500">Review every tenant’s assigned plan and adjust capabilities for an individual tenant without changing its shared plan.</p></header>}
    {tenants.length === 0 ? <div className="rounded-2xl border border-dashed border-gray-300 bg-white p-10 text-center text-sm font-semibold text-gray-500">No centrally managed tenants found.</div> : <>
      <section className={`grid gap-5 rounded-2xl border border-gray-100 bg-white p-5 shadow-sm ${tenantSlug ? 'md:grid-cols-3' : 'md:grid-cols-[1.2fr_2fr_1fr_1fr]'}`}>
        {!tenantSlug && <label className="text-xs font-black uppercase tracking-wider text-gray-500">Tenant<select value={selected?.slug || ''} onChange={(event) => setSelectedSlug(event.target.value)} className="mt-2 w-full rounded-xl border border-gray-200 bg-white px-3 py-3 text-sm font-bold normal-case tracking-normal text-gray-900">{tenants.map((tenant) => <option key={tenant.slug} value={tenant.slug}>{tenant.name} · {tenant.slug}</option>)}</select></label>}
        <div><p className="text-xs font-black uppercase tracking-wider text-gray-500">Domain</p><p className="mt-3 text-sm font-bold text-gray-900">{selected?.domain || selected?.slug}</p><p className="mt-1 text-xs text-gray-500">Tenant: {selected?.tenantStatus} · Subscription: {selected?.subscriptionStatus}</p></div>
        <div><p className="text-xs font-black uppercase tracking-wider text-gray-500">Assigned plan</p><p className="mt-3 text-sm font-bold text-gray-900">{selected?.planName || 'No plan assigned'}</p><p className="mt-1 text-xs text-gray-500">{selected?.planKey || '—'}</p></div>
        <div><p className="text-xs font-black uppercase tracking-wider text-gray-500">Plan pricing</p><p className="mt-3 text-sm font-bold text-gray-900">{money(Number(selected?.monthlyPrice || 0))} / month</p><p className="mt-1 text-xs text-gray-500">{money(Number(selected?.yearlyPrice || 0))} / year</p></div>
      </section>
      {selected && <section className="rounded-2xl border border-gray-100 bg-white p-5 shadow-sm sm:p-7">
        <div className="mb-6 rounded-2xl border border-gray-100 bg-gray-50 p-4">
          <div className="mb-4"><h2 className="text-sm font-black text-gray-900">Subscription price overrides</h2><p className="mt-1 text-xs text-gray-500">These amounts apply only to this tenant. Entering the assigned plan price clears that override.</p></div>
          <div className="grid gap-4 sm:grid-cols-2">
            <label className="text-xs font-black uppercase tracking-wider text-gray-500">Monthly amount (BDT)<input type="number" min="0" step="0.01" value={monthlyPrice} onChange={(event) => setMonthlyPrice(event.target.value)} className="mt-2 w-full rounded-xl border border-gray-200 bg-white px-3 py-3 text-sm font-bold normal-case tracking-normal text-gray-900" /><span className="mt-1 block text-[11px] font-medium normal-case tracking-normal text-gray-400">Plan price: {money(Number(selected.planMonthlyPrice || 0))}</span></label>
            <label className="text-xs font-black uppercase tracking-wider text-gray-500">Yearly amount (BDT)<input type="number" min="0" step="0.01" value={yearlyPrice} onChange={(event) => setYearlyPrice(event.target.value)} className="mt-2 w-full rounded-xl border border-gray-200 bg-white px-3 py-3 text-sm font-bold normal-case tracking-normal text-gray-900" /><span className="mt-1 block text-[11px] font-medium normal-case tracking-normal text-gray-400">Plan price: {money(Number(selected.planYearlyPrice || 0))}</span></label>
          </div>
          <div className="mt-4 flex justify-end"><button type="button" onClick={() => pricingMutation.mutate()} disabled={!monthlyPrice.trim() || !yearlyPrice.trim() || !Number.isFinite(Number(monthlyPrice)) || !Number.isFinite(Number(yearlyPrice)) || Number(monthlyPrice) < 0 || Number(yearlyPrice) < 0 || pricingMutation.isPending} className="inline-flex items-center gap-2 rounded-xl bg-[var(--primary-color,#0f2f57)] px-4 py-3 text-sm font-black text-white disabled:opacity-50"><Save className="h-4 w-4" />{pricingMutation.isPending ? 'Saving…' : 'Save prices'}</button></div>
        </div>
        <div className="mb-6 flex flex-wrap items-end justify-between gap-4 rounded-2xl border border-gray-100 bg-gray-50 p-4">
          <label className="min-w-56 flex-1 text-xs font-black uppercase tracking-wider text-gray-500">Renewal date
            <span className="mt-2 flex items-center gap-2 rounded-xl border border-gray-200 bg-white px-3 py-2.5">
              <CalendarDays className="h-4 w-4 text-gray-400" />
              <input type="date" value={renewalDate} onChange={(event) => setRenewalDate(event.target.value)} className="w-full bg-transparent text-sm font-bold normal-case tracking-normal text-gray-900 outline-none" />
            </span>
          </label>
          <button type="button" onClick={() => renewalDateMutation.mutate()} disabled={!renewalDate || renewalDateMutation.isPending} className="inline-flex items-center gap-2 rounded-xl bg-[var(--primary-color,#0f2f57)] px-4 py-3 text-sm font-black text-white disabled:opacity-50"><Save className="h-4 w-4" />{renewalDateMutation.isPending ? 'Saving…' : 'Save renewal date'}</button>
          <p className="basis-full text-xs text-gray-500">Current valid until: {(selected.endsAt || selected.trialEndsAt || '').slice(0, 10) || 'Not set'}. The selected date remains valid through the end of that day.</p>
        </div>
        <div className="mb-5 flex flex-wrap items-start justify-between gap-3"><div><h2 className="text-lg font-black text-gray-900">Tenant capability overrides</h2><p className="mt-1 text-sm text-gray-500">Current controls include the assigned plan defaults and any tenant-specific changes.</p>{selected.featureOverrides && <span className="mt-2 inline-flex items-center gap-1 rounded-full bg-amber-50 px-2.5 py-1 text-[10px] font-black uppercase tracking-wider text-amber-700">Custom overrides active</span>}</div><div className="flex gap-2"><button type="button" onClick={() => { setFeatures({ ...planFeatures, subCapabilities: normalizeSubCapabilities(selected.planFeatures.subCapabilities, planFeatures) }); setExpanded(new Set()); }} className="inline-flex items-center gap-2 rounded-xl border border-gray-200 px-4 py-2.5 text-sm font-bold text-gray-700 hover:bg-gray-50"><RotateCcw className="h-4 w-4" />Preview plan defaults</button><button type="button" onClick={() => resetMutation.mutate()} disabled={!selected.featureOverrides || resetMutation.isPending} className="rounded-xl border border-gray-200 px-4 py-2.5 text-sm font-bold text-gray-700 disabled:opacity-40">Reset saved overrides</button></div></div>
        <div className="grid gap-3 sm:grid-cols-2 xl:grid-cols-3">{CAPABILITY_KEYS.map((key) => {
          const active = Boolean(features[key]);
          const subKeys = getSubCapabilities(key);
          const open = expanded.has(key);
          return <article key={key} className={`rounded-2xl border p-4 ${active ? 'border-emerald-200 bg-white' : 'border-dashed border-gray-200 bg-gray-50/60'}`}>
            <label className="flex cursor-pointer items-start gap-3"><input type="checkbox" checked={active} onChange={() => toggleCapability(key)} className="mt-1 h-4 w-4 rounded text-emerald-600" /><span><span className={`block text-sm font-black ${active ? 'text-gray-900' : 'text-gray-400'}`}>{CAPABILITY_LABELS[key]}</span><span className="mt-1 block text-xs leading-relaxed text-gray-500">{CAPABILITY_DESCRIPTIONS[key]}</span><span className={`mt-2 inline-block rounded-full px-2 py-0.5 text-[9px] font-black uppercase ${active === Boolean(planFeatures[key]) ? 'bg-gray-100 text-gray-500' : 'bg-amber-100 text-amber-800'}`}>{active === Boolean(planFeatures[key]) ? 'Plan default' : active ? 'Extra capability' : 'Disabled for tenant'}</span></span></label>
            {active && subKeys.length > 0 && <><button type="button" onClick={() => setExpanded((old) => { const next = new Set(old); next.has(key) ? next.delete(key) : next.add(key); return next; })} className="mt-3 flex items-center gap-1 text-xs font-black text-emerald-700">Sub-capabilities<ChevronDown className={`h-3.5 w-3.5 transition-transform ${open ? 'rotate-180' : ''}`} /></button>{open && <div className="mt-3 space-y-2 border-l-2 border-emerald-100 pl-3">{subKeys.map((subKey) => <label key={subKey} className="flex items-center justify-between gap-2 text-xs font-bold text-gray-600"><span>{SUB_CAPABILITY_LABELS[subKey]}</span><input type="checkbox" checked={Boolean(features.subCapabilities?.[subKey])} onChange={() => toggleSubCapability(subKey)} className="h-4 w-4 rounded" /></label>)}</div>}</>}
          </article>;
        })}</div>
        <div className="mt-5 flex flex-wrap items-center justify-between gap-3 border-t border-gray-100 pt-5"><p className="text-xs text-gray-500">Saving creates a tenant-specific override. The plan’s price and shared plan assignment stay unchanged.</p><button type="button" onClick={() => saveMutation.mutate()} disabled={saveMutation.isPending || !selected.planId} className="inline-flex items-center gap-2 rounded-xl bg-[var(--primary-color,#0f2f57)] px-5 py-3 text-sm font-black text-white disabled:opacity-50"><Save className="h-4 w-4" />{saveMutation.isPending ? 'Saving…' : 'Save tenant overrides'}</button></div>
      </section>}
    </>}
  </div>;
}
