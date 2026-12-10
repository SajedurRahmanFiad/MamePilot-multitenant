import React, { createContext, useCallback, useContext, useEffect, useMemo, useState } from 'react';
import { api, ApiError, getApiToken, setApiToken } from '../lib/api';
import type { CurrentUser } from '../types/auth';

export interface TenantSummary {
  id: string;
  businessName: string;
  status?: string;
}

interface AuthContextValue {
  user: CurrentUser | null;
  availableTenants: TenantSummary[];
  booting: boolean;
  loggingIn: boolean;
  loginError: string | null;
  sessionError: string | null;
  login: (identifier: string, password: string) => Promise<boolean>;
  logout: () => void;
  refresh: () => Promise<void>;
}

const AuthContext = createContext<AuthContextValue | undefined>(undefined);

interface MeResponse {
  user: CurrentUser & { availableTenants?: TenantSummary[] };
}

export const AuthProvider: React.FC<{ children: React.ReactNode }> = ({ children }) => {
  const [user, setUser] = useState<CurrentUser | null>(null);
  const [availableTenants, setAvailableTenants] = useState<TenantSummary[]>([]);
  const [booting, setBooting] = useState<boolean>(true);
  const [loggingIn, setLoggingIn] = useState(false);
  const [loginError, setLoginError] = useState<string | null>(null);
  const [sessionError, setSessionError] = useState<string | null>(null);

  const applyMe = useCallback((payload: MeResponse) => {
    const { availableTenants: ats, ...u } = payload.user;
    setUser(u);
    setAvailableTenants(ats ?? []);
  }, []);

  const refresh = useCallback(async () => {
    if (!getApiToken()) {
      setUser(null);
      setAvailableTenants([]);
      setSessionError(null);
      return;
    }
    try {
      const me = await api.get<MeResponse>('/auth/me');
      applyMe(me);
      setSessionError(null);
    } catch (err: unknown) {
      setUser(null);
      setAvailableTenants([]);
      if (err instanceof ApiError && err.status === 401) {
        setApiToken(null);
        setSessionError(null);
      } else {
        setSessionError('We could not verify your MamePilot session. Check the connection and try again.');
      }
      setLoginError(err instanceof Error && err.message === 'Business is suspended' ? err.message : null);
    }
  }, [applyMe]);

  useEffect(() => {
    const handleBusinessSuspended = (event: Event) => {
      const { message } = (event as CustomEvent<{ message: string }>).detail;
      setApiToken(null);
      setUser(null);
      setAvailableTenants([]);
      setSessionError(null);
      setLoginError(message);
    };
    window.addEventListener('auth:business-suspended', handleBusinessSuspended);
    return () => window.removeEventListener('auth:business-suspended', handleBusinessSuspended);
  }, []);

  useEffect(() => {
    if (!getApiToken()) {
      setBooting(false);
      return;
    }
    refresh().finally(() => setBooting(false));
  }, [refresh]);

  useEffect(() => {
    if (!user || user.role === 'super_admin') return;
    const intervalId = window.setInterval(() => { void refresh(); }, 15000);
    return () => window.clearInterval(intervalId);
  }, [user?.id, user?.tenantId, user?.role, refresh]);

  const login = useCallback(
    async (_identifier: string, _password: string): Promise<boolean> => {
      setLoggingIn(true);
      setLoginError('Sign in through MamePilot to access this workspace.');
      setLoggingIn(false);
      return false;
    },
    []
  );

  const logout = useCallback(() => {
    setUser(null);
    setAvailableTenants([]);
    window.location.assign('/');
  }, []);

  const value = useMemo(
    () => ({ user, availableTenants, booting, loggingIn, loginError, sessionError, login, logout, refresh }),
    [user, availableTenants, booting, loggingIn, loginError, sessionError, login, logout, refresh]
  );

  return <AuthContext.Provider value={value}>{children}</AuthContext.Provider>;
};

export const useAuth = (): AuthContextValue => {
  const ctx = useContext(AuthContext);
  if (!ctx) throw new Error('useAuth must be used within an AuthProvider');
  return ctx;
};
