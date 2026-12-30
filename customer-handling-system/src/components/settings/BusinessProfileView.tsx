import React, { useEffect, useState } from 'react';
import { BusinessProfile } from '../../types/businessSettings';
import {
  CheckCircle2,
  Save,
  Coins,
} from 'lucide-react';
import { useCurrency } from '../../context/CurrencyContext';

const TIME_ZONES = typeof Intl.supportedValuesOf === 'function'
  ? Intl.supportedValuesOf('timeZone')
  : ['UTC', 'America/New_York', 'Europe/London', 'Asia/Dhaka', 'Asia/Dubai', 'Asia/Kolkata', 'Asia/Tokyo', 'Australia/Sydney'];


interface BusinessProfileViewProps {
  profile: BusinessProfile;
  onSaveProfile: (profile: BusinessProfile) => void;
}

export const BusinessProfileView: React.FC<BusinessProfileViewProps> = ({
  profile,
  onSaveProfile,
}) => {
  const {
    currencies,
    exchangeRatesStatus,
    exchangeRatesUpdatedAt,
    activeTenantCurrency,
    selectedTenantId,
    setTenantCurrency,
    formatForActiveTenant,
  } = useCurrency();

  // Local editing states
  const [localProfile, setLocalProfile] = useState<BusinessProfile>(profile);

  useEffect(() => setLocalProfile(profile), [profile]);

  const [toastMessage, setToastMessage] = useState<string | null>(null);

  const showToast = (msg: string) => {
    setToastMessage(msg);
    setTimeout(() => setToastMessage(null), 3000);
  };

  const handleSaveAll = () => {
    onSaveProfile(localProfile);
    showToast('Business profile updated successfully');
  };

  return (
    <div className="space-y-6">
      {/* Toast Alert */}
      {toastMessage && (
        <div className="fixed bottom-6 right-6 z-50 px-4 py-2.5 bg-slate-900 text-white text-xs font-semibold rounded-xl shadow-xl flex items-center gap-2">
          <CheckCircle2 className="w-4 h-4 text-emerald-400" />
          {toastMessage}
        </div>
      )}

      <div className="flex justify-end pb-2 border-b border-slate-200">
        <button
          type="button"
          onClick={handleSaveAll}
          className="inline-flex items-center gap-2 px-4 py-2 bg-ui-action text-ui-on-action rounded-xl text-xs font-semibold hover:bg-ui-action-hover active:bg-ui-action-active focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ui-border-focus focus-visible:ring-offset-2 transition-colors shadow-xs"
        >
          <Save className="w-3.5 h-3.5" />
          Save Changes
        </button>
      </div>

      {/* 1. Business Profile Tab */}
      <div className="space-y-5">
          <div className="bg-white rounded-2xl border border-slate-200 p-5 shadow-xs space-y-4">
            <div className="pb-2 border-b border-slate-100">
              <p className="font-bold text-slate-900 text-sm">General Company Information</p>
              <p className="text-slate-500 text-xs">
                Essential business context injected automatically into the AI system prompt and customer greeting.
              </p>
            </div>

            <div className="grid grid-cols-1 md:grid-cols-2 gap-4 text-xs">
              <div>
                <label className="block font-semibold text-slate-700 mb-1">Business Name</label>
                <input
                  type="text"
                  value={localProfile.businessName}
                  onChange={(e) => setLocalProfile({ ...localProfile, businessName: e.target.value })}
                  className="w-full px-3 py-2 border border-slate-200 rounded-xl focus:outline-none focus:ring-1 focus:ring-slate-900"
                />
              </div>

              <div>
                <label className="block font-semibold text-slate-700 mb-1">Industry</label>
                <input
                  type="text"
                  value={localProfile.industry}
                  onChange={(e) => setLocalProfile({ ...localProfile, industry: e.target.value })}
                  className="w-full px-3 py-2 border border-slate-200 rounded-xl focus:outline-none focus:ring-1 focus:ring-slate-900"
                />
              </div>

              <div className="md:col-span-2">
                <label className="block font-semibold text-slate-700 mb-1">Business Description</label>
                <textarea
                  rows={2}
                  value={localProfile.businessDescription}
                  onChange={(e) => setLocalProfile({ ...localProfile, businessDescription: e.target.value })}
                  className="w-full px-3 py-2 border border-slate-200 rounded-xl focus:outline-none focus:ring-1 focus:ring-slate-900"
                />
              </div>

              <div>
                <label className="block font-semibold text-slate-700 mb-1">Official Website</label>
                <input
                  type="url"
                  value={localProfile.website}
                  onChange={(e) => setLocalProfile({ ...localProfile, website: e.target.value })}
                  className="w-full px-3 py-2 border border-slate-200 rounded-xl focus:outline-none focus:ring-1 focus:ring-slate-900"
                />
              </div>

              <div>
                <label className="block font-semibold text-slate-700 mb-1">Contact Phone</label>
                <input
                  type="text"
                  value={localProfile.contactPhone}
                  onChange={(e) => setLocalProfile({ ...localProfile, contactPhone: e.target.value })}
                  className="w-full px-3 py-2 border border-slate-200 rounded-xl focus:outline-none focus:ring-1 focus:ring-slate-900"
                />
              </div>

              <div>
                <label className="block font-semibold text-slate-700 mb-1">Support Email</label>
                <input
                  type="email"
                  value={localProfile.supportEmail}
                  onChange={(e) => setLocalProfile({ ...localProfile, supportEmail: e.target.value })}
                  className="w-full px-3 py-2 border border-slate-200 rounded-xl focus:outline-none focus:ring-1 focus:ring-slate-900"
                />
              </div>

              <div>
                <label className="block font-semibold text-slate-700 mb-1">Timezone</label>
                <select
                  value={localProfile.timeZone}
                  onChange={(e) => setLocalProfile({ ...localProfile, timeZone: e.target.value })}
                  className="w-full px-3 py-2 border border-slate-200 rounded-xl focus:outline-none focus:ring-1 focus:ring-slate-900"
                >
                  {!TIME_ZONES.includes(localProfile.timeZone) && (
                    <option value={localProfile.timeZone}>{localProfile.timeZone}</option>
                  )}
                  {TIME_ZONES.map((timeZone) => (
                    <option key={timeZone} value={timeZone}>{timeZone.replaceAll('_', ' ')}</option>
                  ))}
                </select>
              </div>
            </div>
          </div>

          {/* Operating Currency & Financial Localization Card */}
          <div className="bg-white rounded-2xl border border-slate-200 p-5 shadow-xs space-y-4">
            <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-3 pb-3 border-b border-slate-100">
              <div className="flex items-center gap-2.5">
                <div className="p-2 bg-emerald-50 text-emerald-700 rounded-xl">
                  <Coins className="w-5 h-5" />
                </div>
                <div>
                  <h4 className="font-bold text-slate-900 text-sm">Tenant Operating Currency</h4>
                  <p className="text-slate-500 text-xs">
                    Choose the currency used across all analytics, token bills, order lookups, and message costs for this tenant.
                  </p>
                </div>
              </div>

              <span className="px-2.5 py-1 rounded-xl text-xs font-bold bg-slate-100 text-slate-800 border border-slate-200 self-start sm:self-auto font-mono">
                Active: {activeTenantCurrency.code} ({activeTenantCurrency.symbol})
              </span>
            </div>

            <div className="grid grid-cols-1 md:grid-cols-2 gap-4 text-xs">
              <div className="space-y-1.5">
                <label className="block font-semibold text-slate-700">
                  Select Currency for Workspace
                </label>
                <select
                  value={activeTenantCurrency.code}
                  onChange={(e) => {
                    const newCode = e.target.value;
                    setTenantCurrency(selectedTenantId, newCode);
                    showToast(`Operating currency updated to ${newCode} (${currencies.find((c) => c.code === newCode)?.name})`);
                  }}
                  className="w-full px-3 py-2.5 bg-white border border-slate-200 rounded-xl focus:outline-none focus:ring-1 focus:ring-slate-900 font-semibold text-slate-900 text-xs"
                >
                  {currencies.map((curr) => (
                    <option key={curr.code} value={curr.code}>
                      {curr.code} ({curr.symbol}), {curr.name} (1 USD = {curr.exchangeRateFromUSD} {curr.code})
                    </option>
                  ))}
                </select>
                <p className="text-[11px] text-slate-400">
                  {exchangeRatesStatus === 'loading' && 'Loading live USD exchange rates...'}
                  {exchangeRatesStatus === 'live' && `Live rates from open.er-api.com${exchangeRatesUpdatedAt ? `, updated ${new Date(exchangeRatesUpdatedAt * 1000).toLocaleString()}` : ''}.`}
                  {exchangeRatesStatus === 'unavailable' && 'Live rates are temporarily unavailable; showing the last configured rates.'}
                </p>
              </div>

              <div className="p-3.5 bg-slate-50 rounded-xl border border-slate-200/80 space-y-2 text-xs">
                <span className="font-bold text-slate-900 block">Currency Specifications</span>
                <div className="grid grid-cols-2 gap-2 text-[11px] text-slate-600">
                  <div>
                    <span className="text-slate-400 block">Exchange Rate:</span>
                    <span className="font-mono font-bold text-slate-900">
                      1 USD = {activeTenantCurrency.exchangeRateFromUSD} {activeTenantCurrency.code}
                    </span>
                  </div>
                  <div>
                    <span className="text-slate-400 block">Symbol Placement:</span>
                    <span className="font-medium text-slate-900">
                      {activeTenantCurrency.symbolPosition === 'before' ? 'Before amount' : 'After amount'}
                    </span>
                  </div>
                  <div>
                    <span className="text-slate-400 block">Live Sample ($100 USD):</span>
                    <span className="font-mono font-bold text-emerald-700">
                      {formatForActiveTenant(100)}
                    </span>
                  </div>
                  <div>
                    <span className="text-slate-400 block">Decimal Precision:</span>
                    <span className="font-mono text-slate-900">
                      {activeTenantCurrency.decimalPlaces} decimals
                    </span>
                  </div>
                </div>
              </div>
            </div>
          </div>
        </div>
    </div>
  );
};
