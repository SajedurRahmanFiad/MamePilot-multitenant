import React, { useEffect, useState } from 'react';
import { apiActionUrl } from '../src/services/apiClient';

const PLATFORM_TOKEN_KEY = 'mamepilotPlatformToken';

async function platformAction<T>(action: string, payload: Record<string, unknown> = {}): Promise<T> {
  const token = localStorage.getItem(PLATFORM_TOKEN_KEY) || '';
  const response = await fetch(apiActionUrl(action), {
    method: 'POST',
    headers: {
      'Content-Type': 'application/json',
      ...(token ? { Authorization: `Bearer ${token}` } : {}),
    },
    body: JSON.stringify(payload),
  });
  const data = await response.json();
  if (!response.ok) throw new Error(data.error || 'Platform request failed');
  return data as T;
}

type Tenant = {
  id: string;
  name: string;
  slug: string;
  hostname?: string;
  status: string;
  provisioning_status: string;
};

export default function SuperAdmin() {
  const [token, setToken] = useState(() => localStorage.getItem(PLATFORM_TOKEN_KEY) || '');
  const [email, setEmail] = useState('');
  const [password, setPassword] = useState('');
  const [tenants, setTenants] = useState<Tenant[]>([]);
  const [error, setError] = useState('');
  const [busy, setBusy] = useState(false);
  const [form, setForm] = useState({
    name: '',
    slug: '',
    ownerName: '',
    ownerEmail: '',
    ownerPhone: '',
    ownerPassword: '',
  });

  const load = async () => {
    if (!token) return;
    const result = await platformAction<{ tenants: Tenant[] }>('listTenants');
    setTenants(result.tenants);
  };

  useEffect(() => {
    load().catch((err) => setError(err.message));
  }, [token]);

  return (
    <div className="min-h-screen bg-slate-950 px-6 py-10 text-slate-100">
      <div className="mx-auto max-w-6xl">
        <h1 className="text-2xl font-bold">Mame Pilot Platform Administration</h1>
        {error && <div className="mt-4 rounded border border-red-500/40 bg-red-500/10 px-4 py-3 text-red-200">{error}</div>}
        {!token ? (
          <form className="mt-8 max-w-md rounded-xl border border-slate-800 bg-slate-900 p-6" onSubmit={async (event) => {
            event.preventDefault();
            setBusy(true);
            setError('');
            try {
              const result = await platformAction<{ token: string }>('platformLogin', { email, password });
              localStorage.setItem(PLATFORM_TOKEN_KEY, result.token);
              setToken(result.token);
            } catch (err: any) {
              setError(err.message);
            } finally {
              setBusy(false);
            }
          }}>
            <label className="block text-sm">Administrator email</label>
            <input className="mt-1 w-full rounded border border-slate-700 bg-slate-950 px-3 py-2" value={email} onChange={(e) => setEmail(e.target.value)} />
            <label className="mt-4 block text-sm">Password</label>
            <input type="password" className="mt-1 w-full rounded border border-slate-700 bg-slate-950 px-3 py-2" value={password} onChange={(e) => setPassword(e.target.value)} />
            <button disabled={busy} className="mt-5 rounded bg-cyan-600 px-4 py-2 font-semibold">{busy ? 'Signing in...' : 'Sign in'}</button>
          </form>
        ) : (
          <div className="mt-8 grid gap-6 lg:grid-cols-[360px_1fr]">
            <form className="rounded-xl border border-slate-800 bg-slate-900 p-5" onSubmit={async (event) => {
              event.preventDefault();
              setBusy(true);
              setError('');
              try {
                await platformAction('createTenant', form);
                setForm({ name: '', slug: '', ownerName: '', ownerEmail: '', ownerPhone: '', ownerPassword: '' });
                await load();
              } catch (err: any) {
                setError(err.message);
              } finally {
                setBusy(false);
              }
            }}>
              <h2 className="font-semibold">Create tenant</h2>
              {([
                ['name', 'Business name'],
                ['slug', 'Subdomain slug'],
                ['ownerName', 'Owner name'],
                ['ownerEmail', 'Owner email'],
                ['ownerPhone', 'Owner phone'],
                ['ownerPassword', 'Initial password'],
              ] as const).map(([key, label]) => (
                <label className="mt-3 block text-sm" key={key}>
                  {label}
                  <input
                    type={key === 'ownerPassword' ? 'password' : 'text'}
                    className="mt-1 w-full rounded border border-slate-700 bg-slate-950 px-3 py-2"
                    required
                    minLength={key === 'ownerPassword' ? 12 : undefined}
                    value={form[key]}
                    onChange={(e) => setForm((current) => ({ ...current, [key]: e.target.value }))}
                  />
                </label>
              ))}
              <button disabled={busy} className="mt-5 rounded bg-cyan-600 px-4 py-2 font-semibold">{busy ? 'Provisioning...' : 'Create tenant'}</button>
            </form>
            <div className="overflow-hidden rounded-xl border border-slate-800">
              <table className="w-full text-left text-sm">
                <thead className="bg-slate-900 text-slate-300">
                  <tr><th className="px-4 py-3">Tenant</th><th>Domain</th><th>Status</th><th>Provisioning</th></tr>
                </thead>
                <tbody>
                  {tenants.map((tenant) => (
                    <tr key={tenant.id} className="border-t border-slate-800">
                      <td className="px-4 py-3"><div className="font-medium">{tenant.name}</div><div className="text-slate-500">{tenant.slug}</div></td>
                      <td>{tenant.hostname || '-'}</td>
                      <td>{tenant.status}</td>
                      <td>{tenant.provisioning_status}</td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          </div>
        )}
      </div>
    </div>
  );
}
