const BASE_URL: string =
  (import.meta.env.VITE_API_URL as string | undefined) ?? '/customer-handling/api';

export function apiAssetUrl(path: string): string {
  if (/^https?:\/\//i.test(path)) return path;
  try { return new URL(path, `${new URL(BASE_URL).origin}/`).toString(); }
  catch { return path; }
}

const TOKEN_KEY = 'authToken';

let token: string | null = null;
try {
  token = window.localStorage.getItem(TOKEN_KEY);
} catch {
  token = null;
}

let activeTenantId: string | null = null;
const tenantListeners = new Set<() => void>();

export function setApiToken(value: string | null) {
  token = value;
  try {
    if (value) window.localStorage.setItem(TOKEN_KEY, value);
    else window.localStorage.removeItem(TOKEN_KEY);
  } catch {
    // storage unavailable (private mode) — token kept in memory only
  }
}

export function getApiToken(): string | null {
  return token;
}

export function setApiTenant(tenantId: string | null) {
  if (tenantId === activeTenantId) return;
  activeTenantId = tenantId;
  queueMicrotask(() => tenantListeners.forEach((listener) => listener()));
}

export function subscribeApiTenantChanges(listener: () => void): () => void {
  tenantListeners.add(listener);
  return () => tenantListeners.delete(listener);
}

export class ApiError extends Error {
  status: number;
  errors?: Record<string, string | string[]>;

  constructor(status: number, message: string, errors?: Record<string, string | string[]>) {
    super(message);
    this.name = 'ApiError';
    this.status = status;
    this.errors = errors;
  }
}

function buildUrl(path: string, params?: Record<string, unknown>): string {
  const url = `${BASE_URL}${path.startsWith('/') ? path : `/${path}`}`;
  if (!params) return url;
  const search = new URLSearchParams();
  for (const [key, value] of Object.entries(params)) {
    if (value !== undefined && value !== null && value !== '') {
      search.set(key, String(value));
    }
  }
  const qs = search.toString();
  return qs ? `${url}?${qs}` : url;
}

async function request<T>(
  method: string,
  path: string,
  body?: unknown,
  params?: Record<string, unknown>
): Promise<T> {
  const headers: Record<string, string> = { Accept: 'application/json' };
  if (token) headers.Authorization = `Bearer ${token}`;
  if (activeTenantId) headers['X-Tenant-ID'] = activeTenantId;
  if (body !== undefined) headers['Content-Type'] = 'application/json';

  let response: Response;
  try {
    response = await fetch(buildUrl(path, params), {
      method,
      headers,
      body: body === undefined ? undefined : JSON.stringify(body),
    });
  } catch {
    throw new ApiError(0, 'Cannot reach the API server. Is the backend running?');
  }

  let payload: unknown = null;
  const text = await response.text();
  if (text) {
    try {
      payload = JSON.parse(text);
    } catch {
      payload = { message: text };
    }
  }

  if (!response.ok) {
    const body = (payload ?? {}) as {
      message?: string;
      error?: { message?: string; fields?: Record<string, string | string[]> };
      errors?: Record<string, string | string[]>;
    };
    const message = body.message || body.error?.message;
    const errors = body.errors || body.error?.fields;
    if (token && response.status === 403 && message === 'Business is suspended') {
      window.dispatchEvent(new CustomEvent('auth:business-suspended', { detail: { message } }));
    }
    throw new ApiError(
      response.status,
      message || `Request failed (${response.status})`,
      errors
    );
  }
  return payload as T;
}

export const api = {
  get: <T>(path: string, params?: Record<string, unknown>) => request<T>('GET', path, undefined, params),
  post: <T>(path: string, body?: unknown, params?: Record<string, unknown>) => request<T>('POST', path, body, params),
  delete: <T>(path: string, params?: Record<string, unknown>) => request<T>('DELETE', path, undefined, params),
  streamPost: async (path: string, body: unknown, onEvent: (event: Record<string, unknown>) => void): Promise<void> => {
    const headers: Record<string, string> = { Accept: 'text/event-stream', 'Content-Type': 'application/json' };
    if (token) headers.Authorization = `Bearer ${token}`;
    if (activeTenantId) headers['X-Tenant-ID'] = activeTenantId;
    let response: Response;
    try {
      response = await fetch(buildUrl(path), { method: 'POST', headers, body: JSON.stringify(body) });
    } catch {
      throw new ApiError(0, 'Cannot reach the API server. Is the backend running?');
    }
    if (!response.ok) {
      const text = await response.text();
      let payload: { message?: string; error?: { message?: string } } = {};
      try { payload = JSON.parse(text) as typeof payload; } catch { payload.message = text; }
      throw new ApiError(response.status, payload.message || payload.error?.message || `Request failed (${response.status})`);
    }
    if (!response.body) throw new ApiError(0, 'The API did not provide a streaming response.');
    const reader = response.body.getReader();
    const decoder = new TextDecoder();
    let buffer = '';
    let sawDone = false;
    let sawResult = false;
    let sawError = false;
    const consume = (packet: string) => {
      const data = packet.split(/\r?\n/).filter((line) => line.startsWith('data:')).map((line) => line.slice(5).trim()).join('\n');
      if (!data) return;
      let event: Record<string, unknown>;
      try {
        const parsed: unknown = JSON.parse(data);
        if (!parsed || typeof parsed !== 'object' || Array.isArray(parsed)) throw new Error('Stream event must be a JSON object.');
        event = parsed as Record<string, unknown>;
      } catch (error) {
        const detail = error instanceof Error ? error.message : 'invalid JSON';
        throw new ApiError(502, `The AI stream returned a malformed event (${detail}).`);
      }
      if (event.type === 'done') sawDone = true;
      else if (event.type === 'result') sawResult = true;
      else if (event.type === 'error') sawError = true;
      onEvent(event);
    };
    try {
      while (true) {
        const { value, done } = await reader.read();
        buffer += decoder.decode(value, { stream: !done });
        const packets = buffer.split(/\r?\n\r?\n/);
        buffer = packets.pop() ?? '';
        packets.forEach(consume);
        if (done) break;
      }
      if (buffer.trim()) consume(buffer);
      if (!sawDone) throw new ApiError(502, 'The AI response stream ended before it sent a completion event. The run may have been interrupted.');
      if (!sawResult && !sawError) throw new ApiError(502, 'The AI response stream completed without a result or an error event.');
    } catch (error) {
      try { await reader.cancel(error); } catch { /* Preserve the original stream failure. */ }
      throw error;
    } finally {
      reader.releaseLock();
    }
  },
  patch: <T>(path: string, body?: unknown, params?: Record<string, unknown>) => request<T>('PATCH', path, body, params),
  put: <T>(path: string, body?: unknown, params?: Record<string, unknown>) => request<T>('PUT', path, body, params),
  del: <T>(path: string, params?: Record<string, unknown>) => request<T>('DELETE', path, undefined, params),
  upload: async <T>(path: string, file: File, field = 'file', extraFields: Record<string, string> = {}): Promise<T> => {
    const headers: Record<string, string> = { Accept: 'application/json' };
    if (token) headers.Authorization = `Bearer ${token}`;
    if (activeTenantId) headers['X-Tenant-ID'] = activeTenantId;
    const form = new FormData();
    form.append(field, file);
    Object.entries(extraFields).forEach(([key, value]) => form.append(key, value));
    let response: Response;
    try { response = await fetch(buildUrl(path), { method: 'POST', headers, body: form }); }
    catch { throw new ApiError(0, 'Cannot reach the API server. Is the backend running?'); }
    const payload = await response.json().catch(() => ({})) as { message?: string };
    if (!response.ok) throw new ApiError(response.status, payload.message || `Request failed (${response.status})`);
    return payload as T;
  },
  baseUrl: BASE_URL,
};
