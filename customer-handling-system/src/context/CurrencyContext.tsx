import React, { createContext, useContext, useState, useMemo, useEffect } from 'react';
import {
  CustomCurrency,
  formatCurrencyAmount,
  convertAndFormatUSD,
} from '../types/currency';
import { useAuth } from './AuthContext';
import { useApiData } from '../hooks/useApiData';

interface CurrencyContextType {
  currencies: CustomCurrency[];
  exchangeRatesByCode: Record<string, number>;
  exchangeRatesStatus: 'loading' | 'live' | 'unavailable';
  exchangeRatesUpdatedAt: number | null;
  platformDefaultCurrencyCode: string;
  platformDefaultCurrency: CustomCurrency;
  activeTenantCurrency: CustomCurrency;
  selectedTenantId: string;
  setSelectedTenantId: (tenantId: string) => void;
  getCurrency: (code?: string) => CustomCurrency;
  getTenantCurrency: (tenantId?: string) => CustomCurrency;
  formatForActiveTenant: (amountUSD: number) => string;
  formatForTenant: (amountUSD: number, tenantId?: string) => string;
  formatForPlatform: (amountUSD: number) => string;
  formatRawAmount: (amount: number, currencyCode?: string) => string;
  convertUSDToTenant: (amountUSD: number, tenantId?: string) => number;
  convertUSDToCurrency: (amountUSD: number, currencyCode: string) => number;
  addCurrency: (currency: CustomCurrency) => void;
  updateCurrency: (currency: CustomCurrency) => void;
  deleteCurrency: (code: string) => boolean;
  setPlatformDefaultCurrency: (code: string) => void;
  setTenantCurrency: (tenantId: string, currencyCode: string) => void;
  tenantCurrencyMap: Record<string, string>;

  // Wallet Balance & Message Pricing
  tenantBalances: Record<string, number>;
  tenantMessagePrices: Record<string, number>;
  getTenantBalance: (tenantId?: string) => number;
  getTenantPricePerMessage: (tenantId?: string) => number;
  rechargeTenantBalance: (amount: number, tenantId?: string) => void;
  deductMessageBalance: (tenantId?: string) => { success: boolean; newBalance: number; deducted: number };
  setTenantPricing: (tenantId: string, pricePerMessage: number, initialBalance?: number) => void;
}

const CurrencyContext = createContext<CurrencyContextType | undefined>(undefined);

interface ExchangeRateResponse {
  result?: string;
  time_last_update_unix?: number;
  rates?: Record<string, number>;
}

const USD_FALLBACK: CustomCurrency = {
  id: 'curr_usd',
  code: 'USD',
  name: 'US Dollar',
  symbol: '$',
  symbolPosition: 'before',
  symbolSpacing: false,
  exchangeRateFromUSD: 1,
  decimalPlaces: 2,
  thousandsSeparator: ',',
  decimalSeparator: '.',
  isPlatformDefault: true,
  isActive: true,
};

interface TenantContextResponse {
  tenantId: string;
  currencyCode: string;
}

export const CurrencyProvider: React.FC<{
  children: React.ReactNode;
  initialSelectedTenantId?: string;
}> = ({ children, initialSelectedTenantId = 'all' }) => {
  const { user } = useAuth();

  const [currencies, setCurrencies] = useState<CustomCurrency[]>([USD_FALLBACK]);
  const [exchangeRatesByCode, setExchangeRatesByCode] = useState<Record<string, number>>({});
  const [exchangeRatesStatus, setExchangeRatesStatus] = useState<'loading' | 'live' | 'unavailable'>('loading');
  const [exchangeRatesUpdatedAt, setExchangeRatesUpdatedAt] = useState<number | null>(null);
  const [selectedTenantId, setSelectedTenantId] = useState<string>(initialSelectedTenantId);
  const [tenantCurrencyMap, setTenantCurrencyMap] = useState<Record<string, string>>({});
  const currencyCodes = currencies.map((currency) => currency.code).sort().join(',');

  const tenantContextQ = useApiData<TenantContextResponse>(user ? '/tenant/context' : null);
  useEffect(() => {
    if (tenantContextQ.data) {
      const code = tenantContextQ.data.currencyCode.trim().toUpperCase() || 'BDT';
      const symbols: Record<string, string> = { BDT: '৳', EUR: '€', GBP: '£', INR: '₹', USD: '$' };
      const tenantCurrency: CustomCurrency = {
        id: `tenant-${code.toLowerCase()}`,
        code,
        name: code,
        symbol: symbols[code] ?? code,
        symbolPosition: code === 'BDT' ? 'after' : 'before',
        symbolSpacing: code === 'BDT',
        exchangeRateFromUSD: 1,
        decimalPlaces: 2,
        thousandsSeparator: ',',
        decimalSeparator: '.',
        isPlatformDefault: false,
        isActive: true,
      };
      setCurrencies((previous) => [
        ...previous.filter((currency) => currency.code.toUpperCase() !== code),
        tenantCurrency,
      ]);
      setSelectedTenantId(tenantContextQ.data.tenantId);
      setTenantCurrencyMap({ [tenantContextQ.data.tenantId]: code });
    }
  }, [tenantContextQ.data]);

  const tenantBalances: Record<string, number> = {};
  const tenantMessagePrices: Record<string, number> = {};

  useEffect(() => {
    const controller = new AbortController();

    const refreshRates = () => {
      fetch('https://open.er-api.com/v6/latest/USD', { signal: controller.signal })
        .then((response) => {
          if (!response.ok) throw new Error('Exchange-rate request failed');
          return response.json() as Promise<ExchangeRateResponse>;
        })
        .then((data) => {
          if (data.result !== 'success' || !data.rates) {
            throw new Error('Exchange-rate response was invalid');
          }

          const ratesByCode = Object.fromEntries(
            Object.entries(data.rates)
              .filter((entry): entry is [string, number] => typeof entry[1] === 'number' && Number.isFinite(entry[1]))
              .map(([code, rate]) => [code.toUpperCase(), rate])
          );
          setExchangeRatesByCode(ratesByCode);
          setCurrencies((previous) => previous.map((currency) => {
            const rate = ratesByCode[currency.code.trim().toUpperCase()];
            return rate !== undefined
              ? { ...currency, exchangeRateFromUSD: rate }
              : currency;
          }));
          setExchangeRatesUpdatedAt(data.time_last_update_unix ?? Math.floor(Date.now() / 1000));
          setExchangeRatesStatus('live');
        })
        .catch(() => {
          if (!controller.signal.aborted) setExchangeRatesStatus('unavailable');
        });
    };

    refreshRates();
    const intervalId = window.setInterval(refreshRates, 24 * 60 * 60 * 1000);

    return () => {
      controller.abort();
      window.clearInterval(intervalId);
    };
  }, [currencyCodes]);

  // Determine platform default currency
  const platformDefaultCurrency = useMemo(() => {
    return (
      currencies.find((c) => c.isPlatformDefault && c.isActive) ||
      currencies.find((c) => c.code === 'USD') ||
      currencies[0] ||
      USD_FALLBACK
    );
  }, [currencies]);

  const platformDefaultCurrencyCode = platformDefaultCurrency.code;

  // Safe lookup for currency object
  const getCurrency = (code?: string): CustomCurrency => {
    if (!code) return platformDefaultCurrency;
    const found = currencies.find((c) => c.code.toUpperCase() === code.toUpperCase());
    return found || platformDefaultCurrency;
  };

  // Safe lookup for tenant's currency
  const getTenantCurrency = (tenantId?: string): CustomCurrency => {
    const targetId = tenantId || selectedTenantId;
    if (targetId === 'all') {
      return platformDefaultCurrency;
    }
    const currCode = tenantCurrencyMap[targetId];
    return getCurrency(currCode);
  };

  const activeTenantCurrency = useMemo(() => {
    return getTenantCurrency(selectedTenantId);
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [selectedTenantId, tenantCurrencyMap, currencies, platformDefaultCurrency]);

  const formatForActiveTenant = (amountUSD: number): string => {
    return convertAndFormatUSD(amountUSD, activeTenantCurrency);
  };

  const formatForTenant = (amountUSD: number, tenantId?: string): string => {
    const currency = getTenantCurrency(tenantId);
    return convertAndFormatUSD(amountUSD, currency);
  };

  const formatForPlatform = (amountUSD: number): string => {
    return convertAndFormatUSD(amountUSD, platformDefaultCurrency);
  };

  const formatRawAmount = (amount: number, currencyCode?: string): string => {
    const currency = getCurrency(currencyCode);
    return formatCurrencyAmount(amount, currency);
  };

  const convertUSDToTenant = (amountUSD: number, tenantId?: string): number => {
    const currency = getTenantCurrency(tenantId);
    return amountUSD * currency.exchangeRateFromUSD;
  };

  const convertUSDToCurrency = (amountUSD: number, currencyCode: string): number => {
    const currency = getCurrency(currencyCode);
    return amountUSD * currency.exchangeRateFromUSD;
  };

  const addCurrency = (_newCurrency: CustomCurrency) => {
    throw new Error('Currency settings are managed by MamePilot.');
  };

  const updateCurrency = (_updated: CustomCurrency) => {
    throw new Error('Currency settings are managed by MamePilot.');
  };

  const deleteCurrency = (_code: string): boolean => {
    throw new Error('Currency settings are managed by MamePilot.');
  };

  const setPlatformDefaultCurrency = (_code: string) => {
    throw new Error('Currency settings are managed by MamePilot.');
  };

  const setTenantCurrency = (_tenantId: string, _currencyCode: string) => {
    throw new Error('Tenant currency is managed by MamePilot.');
  };

  const getTenantBalance = (_tenantId?: string): number => {
    return 0;
  };

  const getTenantPricePerMessage = (_tenantId?: string): number => {
    return 0;
  };

  const rechargeTenantBalance = (_amount: number, _tenantId?: string) => {
    throw new Error('Wallet balance is managed by MamePilot.');
  };

  const deductMessageBalance = (_tenantId?: string): { success: boolean; newBalance: number; deducted: number } => {
    throw new Error('Message billing is managed by MamePilot.');
  };

  const setTenantPricing = (_tenantId: string, _pricePerMessage: number, _initialBalance?: number) => {
    throw new Error('Tenant pricing is managed by MamePilot.');
  };

  return (
    <CurrencyContext.Provider
      value={{
        currencies,
        exchangeRatesByCode,
        exchangeRatesStatus,
        exchangeRatesUpdatedAt,
        platformDefaultCurrencyCode,
        platformDefaultCurrency,
        activeTenantCurrency,
        selectedTenantId,
        setSelectedTenantId,
        getCurrency,
        getTenantCurrency,
        formatForActiveTenant,
        formatForTenant,
        formatForPlatform,
        formatRawAmount,
        convertUSDToTenant,
        convertUSDToCurrency,
        addCurrency,
        updateCurrency,
        deleteCurrency,
        setPlatformDefaultCurrency,
        setTenantCurrency,
        tenantCurrencyMap,
        tenantBalances,
        tenantMessagePrices,
        getTenantBalance,
        getTenantPricePerMessage,
        rechargeTenantBalance,
        deductMessageBalance,
        setTenantPricing,
      }}
    >
      {children}
    </CurrencyContext.Provider>
  );

};

export const useCurrency = () => {
  const context = useContext(CurrencyContext);
  if (!context) {
    throw new Error('useCurrency must be used within a CurrencyProvider');
  }
  return context;
};
