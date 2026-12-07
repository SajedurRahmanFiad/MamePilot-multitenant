import { GENERIC_ACTION_ERROR, userFacingErrorMessage } from '../utils/userFacingMessages';

const RAW_API_BASE_URL = (import.meta.env.VITE_API_BASE_URL as string | undefined)?.trim() || '/api/';
const AUTH_TOKEN_KEY = 'authToken';

export type ApiActionOptions = {
  timeoutMs?: number;
  signal?: AbortSignal;
};

type ApiErrorCode = 'TIMEOUT' | 'NETWORK' | 'HTTP_ERROR';

export class ApiError extends Error {
  status?: number;
  code: ApiErrorCode | string;

  constructor(message: string, options?: { status?: number; code?: ApiErrorCode | string }) {
    super(message);
    this.name = 'ApiError';
    this.status = options?.status;
    this.code = options?.code || 'HTTP_ERROR';
  }
}

function normalizeApiBaseUrl(value: string): string {
  if (value === '') {
    return '/api/';
  }

  if (value.includes('?') || /\.php$/i.test(value)) {
    return value;
  }

  return value.endsWith('/') ? value : `${value}/`;
}

const API_BASE_URL = normalizeApiBaseUrl(RAW_API_BASE_URL);
const SERVICE_ERROR_CODES = new Set(['SERVICE_EXPIRED', 'SERVICE_RENEWAL_PENDING']);
const EXPECTED_FEATURE_DENIAL_CODES = new Set(['FEATURE_LOCKED', 'FEATURE_NOT_ENABLED', 'CAPABILITY_NOT_ENABLED']);

export function isExpectedFeatureDenial(error: unknown): boolean {
  const code = String((error as any)?.code || '').toUpperCase();
  if (EXPECTED_FEATURE_DENIAL_CODES.has(code)) return true;
  const message = typeof (error as any)?.error === 'string' ? (error as any).error : '';
  return /(?:feature|capability|courier|integration)\b.*\bnot enabled\b/i.test(message);
}

function actionFailureMessage(action: string): string {
  const words = action.replace(/([a-z0-9])([A-Z])/g, '$1 $2').replace(/[^a-zA-Z0-9 ]/g, ' ').trim().toLowerCase();
  const match = words.match(/^(get|fetch|load|list|create|add|save|update|edit|delete|remove|archive|restore|duplicate|send|upload|download|sync|refresh|confirm|complete|cancel|assign|review|approve|reject|record|process|generate|start|stop|connect|disconnect|verify|search|export|import|submit|mark)\s+(.+)$/);
  if (!match) return 'The server could not complete this request. Please try again.';
  const verbs: Record<string, string> = {
    get: 'load', fetch: 'load', list: 'load', load: 'load', create: 'create', add: 'add', save: 'save',
    update: 'update', edit: 'update', delete: 'delete', remove: 'delete', archive: 'archive', restore: 'restore',
    duplicate: 'duplicate', send: 'send', upload: 'upload', download: 'download', sync: 'sync', refresh: 'refresh',
    confirm: 'confirm', complete: 'complete', cancel: 'cancel', assign: 'assign', review: 'review', approve: 'approve',
    reject: 'reject', record: 'record', process: 'process', generate: 'generate', start: 'start', stop: 'stop',
    connect: 'connect', disconnect: 'disconnect', verify: 'verify', search: 'search', export: 'export', import: 'import',
    submit: 'submit', mark: 'update',
  };
  const subject = match[2].replace(/\b(data|details|info|information|record)\b/g, '').replace(/\s+/g, ' ').trim();
  if (!subject) return 'The server could not complete this request. Please try again.';
  return `The server could not ${verbs[match[1]]} ${subject}. Please try again.`;
}

function apiErrorFallback(action: string, status: number): string {
  return status >= 500 ? actionFailureMessage(action) : 'We could not complete this request. Please try again.';
}

function restErrorFallback(path: string, method: string, status: number): string {
  if (status < 500) return 'We could not complete this request. Please try again.';
  const resource = path.split('/').filter(Boolean)[0]?.replace(/[-_]/g, ' ').toLowerCase();
  const verb = method === 'GET' ? 'load' : method === 'DELETE' ? 'delete' : 'save';
  return resource ? `The server could not ${verb} ${resource}. Please try again.` : GENERIC_ACTION_ERROR;
}

type PlatformTenantProxy = {
  action: (action: string, payload?: unknown, options?: ApiActionOptions) => Promise<unknown>;
  rest: (path: string, options?: ApiRestOptions) => Promise<unknown>;
};
let platformTenantProxy: PlatformTenantProxy | null = null;

export function setPlatformTenantProxy(proxy: PlatformTenantProxy | null): void {
  platformTenantProxy = proxy;
}

export function apiActionUrl(action: string): string {
  const separator = API_BASE_URL.includes('?') ? '&' : '?';
  return `${API_BASE_URL}${separator}action=${encodeURIComponent(action)}`;
}

export function getAuthToken(): string {
  return localStorage.getItem(AUTH_TOKEN_KEY) || '';
}

export function setAuthToken(token: string | null | undefined): void {
  if (token && token.trim()) {
    localStorage.setItem(AUTH_TOKEN_KEY, token.trim());
    return;
  }

  localStorage.removeItem(AUTH_TOKEN_KEY);
}

export function clearAuthToken(): void {
  localStorage.removeItem(AUTH_TOKEN_KEY);
}

export async function apiAction<T>(action: string, payload?: unknown, options?: ApiActionOptions): Promise<T> {
  if (platformTenantProxy) return await platformTenantProxy.action(action, payload, options) as T;
  const token = getAuthToken();
  const controller = typeof AbortController !== 'undefined' ? new AbortController() : null;
  const timeoutMs = Math.max(0, Number(options?.timeoutMs || 0));
  let timedOut = false;
  const abortFromCaller = () => controller?.abort();
  if (options?.signal?.aborted) abortFromCaller();
  else options?.signal?.addEventListener('abort', abortFromCaller, { once: true });
  const timeoutId = controller && timeoutMs > 0
    ? window.setTimeout(() => {
        timedOut = true;
        controller.abort();
      }, timeoutMs)
    : null;

  let response: Response;
  try {
    response = await fetch(apiActionUrl(action), {
      method: 'POST',
      cache: 'no-store',
      headers: {
        'Content-Type': 'application/json',
        ...(token ? { Authorization: `Bearer ${token}` } : {}),
      },
      body: JSON.stringify(payload ?? {}),
      ...(controller ? { signal: controller.signal } : {}),
    });
  } catch (error: any) {
    if (timeoutId !== null) {
      window.clearTimeout(timeoutId);
    }

    options?.signal?.removeEventListener('abort', abortFromCaller);

    if (error?.name === 'AbortError' && timedOut) {
      throw new ApiError('This is taking longer than expected. Please try again.', { code: 'TIMEOUT' });
    }

    if (error?.name === 'AbortError') throw error;

    if (error instanceof TypeError) {
      throw new ApiError('Could not connect. Check your internet connection and try again.', { code: 'NETWORK' });
    }

    throw error;
  }

  if (timeoutId !== null) {
    window.clearTimeout(timeoutId);
  }
  options?.signal?.removeEventListener('abort', abortFromCaller);

  const rawText = await response.text();
  let parsed: any = null;
  let validJson = true;
  if (rawText) {
    try {
      parsed = JSON.parse(rawText);
    } catch {
      validJson = false;
      parsed = { error: rawText };
    }
  }

  if (!response.ok) {
    if (
      typeof window !== 'undefined'
      && parsed?.code
      && SERVICE_ERROR_CODES.has(String(parsed.code))
    ) {
      window.dispatchEvent(new CustomEvent('api:service-blocked', {
        detail: {
          code: String(parsed.code),
          message: userFacingErrorMessage(parsed?.error, 'Your service is currently unavailable. Please contact an administrator.'),
        },
      }));
    }

    const fallback = apiErrorFallback(action, response.status);
    const rawMessage = validJson ? (parsed?.error || `Request failed with status ${response.status}`) : fallback;
    const error = new ApiError(userFacingErrorMessage(rawMessage, fallback), {
      status: response.status,
      code: parsed?.code || 'HTTP_ERROR',
    });
    (error as any).raw = parsed;

    if (typeof window !== 'undefined' && !isExpectedFeatureDenial(parsed)) {
      console.warn(`[api:${action}] HTTP ${response.status} failed`, {
        url: apiActionUrl(action),
        response: parsed,
        detail: parsed?.debug ?? error.message,
      });
    }

    throw error;
  }

  return parsed as T;
}

export type ApiRestOptions = {
  method?: 'GET' | 'POST' | 'DELETE';
  body?: unknown;
  signal?: AbortSignal;
};

function apiRestUrl(path: string): string {
  const basePath = API_BASE_URL.split('?')[0].replace(/\/+$/, '');
  const versionedBase = /\/index\.php$/i.test(basePath)
    ? basePath.replace(/\/index\.php$/i, '/v1')
    : `${basePath}/v1`;
  return `${versionedBase}/${path.replace(/^\/+/, '')}`;
}

export async function apiRest<T>(path: string, options: ApiRestOptions = {}): Promise<T> {
  if (platformTenantProxy) return await platformTenantProxy.rest(path, options) as T;
  const token = getAuthToken();
  const method = options.method || 'GET';
  const url = apiRestUrl(path);
  let response: Response;

  try {
    response = await fetch(url, {
      method,
      cache: 'no-store',
      headers: {
        ...(options.body !== undefined ? { 'Content-Type': 'application/json' } : {}),
        ...(token ? { Authorization: `Bearer ${token}` } : {}),
      },
      ...(options.body !== undefined ? { body: JSON.stringify(options.body) } : {}),
      ...(options.signal ? { signal: options.signal } : {}),
    });
  } catch (error: any) {
    if (error?.name === 'AbortError') throw error;
    if (error instanceof TypeError) {
      throw new ApiError('Could not connect. Check your internet connection and try again.', { code: 'NETWORK' });
    }
    throw error;
  }

  const rawText = await response.text();
  let parsed: any = null;
  let validJson = true;
  if (rawText) {
    try {
      parsed = JSON.parse(rawText);
    } catch {
      validJson = false;
      parsed = { error: rawText };
    }
  }

  if (!response.ok) {
    const fallback = restErrorFallback(path, method, response.status);
    const rawMessage = validJson ? (parsed?.error || `Request failed with status ${response.status}`) : fallback;
    const error = new ApiError(userFacingErrorMessage(rawMessage, fallback), {
      status: response.status,
      code: parsed?.code || 'HTTP_ERROR',
    });
    (error as any).raw = parsed;
    throw error;
  }

  return parsed as T;
}
