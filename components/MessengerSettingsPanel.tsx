import React, { useEffect, useState } from 'react';
import { CheckCircle2, Clipboard, ExternalLink, Facebook, Plus, Trash2 } from 'lucide-react';
import { Button } from './index';
import { useMessengerProfile, useMessengerSettings } from '../src/hooks/useQueries';
import {
  useCompleteMessengerBusinessLogin,
  useDisconnectMessengerAccount,
  useSubscribeMessengerPage,
  useTestMessengerConnection,
  useUpdateMessengerProfile,
  useUpdateMessengerSettings,
} from '../src/hooks/useMutations';
import { useToastNotifications } from '../src/contexts/ToastContext';
import type { MessengerProfileSettings, MessengerSettings } from '../types';

const EMPTY_SETTINGS: MessengerSettings = {
  pageAccessToken: '',
  pageId: '',
  verifyToken: '',
  appSecret: '',
  graphVersion: 'v25.0',
  pageName: '',
  pageUsername: '',
  pagePictureUrl: '',
  humanAgentEnabled: false,
  webhookUrl: '',
  configured: false,
  webhookConfigured: false,
  subscribed: false,
  subscribedFields: [],
  webhookEventsReceived: 0,
  webhookEventsProcessed: 0,
  lastWebhookAt: null,
  lastWebhookStatus: '',
};

const EMPTY_PROFILE: MessengerProfileSettings = { greeting: '', getStartedEnabled: false, iceBreakers: [] };

const messengerOAuthRedirectUri = (() => {
  const rootDomain = String(import.meta.env.VITE_PLATFORM_ROOT_DOMAIN || '').trim().replace(/^https?:\/\//i, '').replace(/\/+$/, '');
  if (!rootDomain || rootDomain === 'localhost') return `${window.location.origin}/`;
  return `https://${rootDomain}/`;
})();

function openInstagramUnifiedLogin(appId: string, configId: string): Promise<string> {
  const state = Array.from(crypto.getRandomValues(new Uint8Array(24)), (byte) => byte.toString(16).padStart(2, '0')).join('');
  const redirect = new URL(messengerOAuthRedirectUri);
  const authorizationUrl = new URL('https://www.facebook.com/dialog/oauth');
  authorizationUrl.search = new URLSearchParams({
    client_id: appId,
    config_id: configId,
    redirect_uri: redirect.toString(),
    response_type: 'code',
    state,
    display: 'popup',
    prompt: 'login',
  }).toString();

  return new Promise((resolve, reject) => {
    let finished = false;
    let closeCheck: number | undefined;
    let timeout: number | undefined;
    const popup = window.open(authorizationUrl.toString(), 'mamepilot-instagram-unified-login', 'popup,width=600,height=720');
    if (!popup) {
      reject(new Error('Meta login was blocked. Allow pop-ups for this site and try again.'));
      return;
    }

    const cleanup = () => {
      window.removeEventListener('message', handleMessage);
      if (closeCheck !== undefined) window.clearInterval(closeCheck);
      if (timeout !== undefined) window.clearTimeout(timeout);
      if (!popup.closed) popup.close();
    };
    const finish = (callback: () => void) => {
      if (finished) return;
      finished = true;
      cleanup();
      callback();
    };
    const handleMessage = (event: MessageEvent) => {
      if (event.origin !== redirect.origin || event.source !== popup || !event.data || typeof event.data !== 'object') return;
      const data = event.data as { type?: string; state?: string; code?: string; error?: string; errorDescription?: string };
      if (data.type !== 'mamepilot-instagram-oauth' || data.state !== state) return;
      if (data.error || !data.code) {
        finish(() => reject(new Error(data.errorDescription || 'Meta login was cancelled. Try again if you want to connect.')));
        return;
      }
      finish(() => resolve(data.code as string));
    };

    window.addEventListener('message', handleMessage);
    closeCheck = window.setInterval(() => {
      if (popup.closed) finish(() => reject(new Error('Meta login was cancelled. Try again if you want to connect.')));
    }, 400);
    timeout = window.setTimeout(() => {
      finish(() => reject(new Error('Meta login timed out. Close the login window and try again.')));
    }, 5 * 60 * 1000);
  });
}

const MessengerSettingsPanel: React.FC<{ connectionOnly?: boolean; channel?: 'messenger' | 'instagram' }> = ({ connectionOnly = false, channel = 'messenger' }) => {
  const toast = useToastNotifications();
  const { data, isPending, error } = useMessengerSettings(true);
  const { data: profileData, isPending: profilePending } = useMessengerProfile(true);
  const saveSettings = useUpdateMessengerSettings();
  const testConnection = useTestMessengerConnection();
  const subscribePage = useSubscribeMessengerPage();
  const saveProfile = useUpdateMessengerProfile();
  const completeBusinessLogin = useCompleteMessengerBusinessLogin();
  const disconnectAccount = useDisconnectMessengerAccount();
  const [settings, setSettings] = useState<MessengerSettings>(EMPTY_SETTINGS);
  const [profile, setProfile] = useState<MessengerProfileSettings>(EMPTY_PROFILE);
  const [loginError, setLoginError] = useState('');
  const [connectionWarning, setConnectionWarning] = useState('');
  const [instagramLoginPending, setInstagramLoginPending] = useState(false);

  useEffect(() => { if (data) setSettings(data); }, [data]);
  useEffect(() => { if (profileData) setProfile(profileData); }, [profileData]);

  const setField = <K extends keyof MessengerSettings>(key: K, value: MessengerSettings[K]) => setSettings((current) => ({ ...current, [key]: value }));

  const handleSave = async () => {
    const toastId = toast.loading('Saving Messenger settings...');
    try {
      const saved = await saveSettings.mutateAsync(settings);
      setSettings(saved);
      toast.update(toastId, 'Messenger settings saved.', 'success');
    } catch (saveError) {
      toast.update(toastId, saveError instanceof Error ? saveError.message : 'Could not save Messenger settings.', 'error');
    }
  };

  const handleTest = async () => {
    const toastId = toast.loading('Connecting to the Facebook Page...');
    try {
      const result = await testConnection.mutateAsync();
      console.log('[Messenger] Test connection succeeded:', result);
      if (result.warning) {
        console.warn('[Messenger] Page subscription check warning:', result.warning);
        toast.update(toastId, `Connected to ${result.pageName || 'the Facebook Page'}. The page subscription could not be verified — check the browser console for the Meta error.`, 'warning');
        return;
      }
      toast.update(toastId, `Connected to ${result.pageName || 'Facebook Page'}.`, 'success');
    } catch (testError) {
      console.error('[Messenger] Test connection failed:', testError);
      toast.update(toastId, testError instanceof Error ? testError.message : 'Messenger connection test failed.', 'error');
    }
  };

  const handleSubscribe = async () => {
    const toastId = toast.loading('Turning on Page message delivery...');
    try {
      const result = await subscribePage.mutateAsync({ channel });
      console.log('[Messenger] Subscribe result:', result);
      const subscribed = channel === 'instagram' ? result.instagramSubscribed : result.subscribed;
      toast.update(toastId, subscribed ? `${channel === 'instagram' ? 'Instagram' : 'Page'} message delivery is active.` : `${channel === 'instagram' ? 'Instagram' : 'Page'} messages could not be turned on. Check the saved details and try again.`, subscribed ? 'success' : 'error');
    } catch (subscribeError) {
      console.error('[Messenger] Subscribe failed:', subscribeError);
      toast.update(toastId, subscribeError instanceof Error ? subscribeError.message : 'Could not turn on Page messages. Check the saved details and try again.', 'error');
    }
  };

  const handleSaveProfile = async () => {
    const toastId = toast.loading('Saving the Messenger welcome experience...');
    try {
      const saved = await saveProfile.mutateAsync(profile);
      setProfile(saved);
      toast.update(toastId, 'Messenger welcome experience updated.', 'success');
    } catch (profileError) {
      toast.update(toastId, profileError instanceof Error ? profileError.message : 'Could not update the Messenger welcome experience.', 'error');
    }
  };

  const copyWebhook = async () => {
    try { await navigator.clipboard.writeText(settings.webhookUrl); toast.success('Message delivery address copied.'); }
    catch { toast.error('Could not copy the message delivery address. Please try again.'); }
  };

  const connectWithMeta = async () => {
    setLoginError('');
    setConnectionWarning('');
    if (channel === 'instagram') {
      const appId = settings.loginAppId || '';
      const configId = settings.instagramUnifiedConfigId || '';
      if (!settings.instagramUnifiedConfigured || !appId || !configId) {
        setLoginError('Instagram Unified Login is not set up yet. Ask the platform administrator to add the shared Meta app details and Instagram configuration ID.');
        return;
      }
      setInstagramLoginPending(true);
      try {
        const code = await openInstagramUnifiedLogin(appId, configId);
        const connected = await completeBusinessLogin.mutateAsync({ code, channel: 'instagram' });
        setSettings(connected);
        setConnectionWarning([connected.connectionWarning, connected.instagramWarning].filter(Boolean).join(' '));
      } catch (err) {
        setLoginError(err instanceof Error ? err.message : 'Could not connect the Instagram account.');
      } finally {
        setInstagramLoginPending(false);
      }
      return;
    }
    const configId = settings.loginConfigId;
    if (!settings.loginAppId || !configId) { setLoginError('Messenger Login for Business is not configured by the platform administrator.'); return; }
    try {
      const sdk = await new Promise<any>((resolve, reject) => {
        if ((window as any).FB) { resolve((window as any).FB); return; }
        const existing = document.getElementById('facebook-jssdk');
        if (existing) { existing.addEventListener('load', () => resolve((window as any).FB), { once: true }); existing.addEventListener('error', () => reject(new Error('Could not load Meta login.')), { once: true }); return; }
        const script = document.createElement('script'); script.id = 'facebook-jssdk'; script.src = 'https://connect.facebook.net/en_US/sdk.js'; script.async = true; script.defer = true;
        script.onload = () => resolve((window as any).FB); script.onerror = () => reject(new Error('Could not load Meta login.')); document.head.appendChild(script);
      });
      if (!sdk.__mamePilotInitialized) {
        sdk.init({ appId: settings.loginAppId, autoLogAppEvents: true, xfbml: false, version: settings.graphVersion || 'v26.0' });
        sdk.__mamePilotInitialized = true;
      }
      sdk.login((response: any) => {
        const code = String(response?.authResponse?.code || '');
        if (!code) { setLoginError('Meta login was cancelled or did not return an authorization code.'); return; }
        void completeBusinessLogin.mutateAsync({ code, channel }).then((connected) => {
          setSettings(connected);
          setConnectionWarning([connected.connectionWarning, connected.instagramWarning].filter(Boolean).join(' '));
        }).catch((err) => {
          setLoginError(err instanceof Error ? err.message : 'Could not connect the Facebook Page.');
        });
      }, { config_id: configId, response_type: 'code', override_default_response_type: true, fallback_redirect_uri: messengerOAuthRedirectUri, scope: 'pages_show_list,pages_messaging,pages_manage_metadata,pages_read_engagement' });
    } catch (err) { setLoginError(err instanceof Error ? err.message : 'Could not start Meta login.'); }
  };

  const handleDisconnect = async (accountId: string) => {
    const accountName = (channel === 'instagram' ? settings.instagramConnections : settings.messengerConnections)
      ?.find((account) => account.externalAccountId === accountId)?.name || 'account';
    const channelName = channel === 'instagram' ? 'Instagram account' : 'Messenger Page';
    if (!window.confirm(`Disconnect ${accountName} from MamePilot?`)) return;
    try {
      const updated = await disconnectAccount.mutateAsync({ channel, accountId });
      setSettings(updated);
      toast.success(`${channelName} disconnected.`);
    } catch (disconnectError) {
      toast.error(disconnectError instanceof Error ? disconnectError.message : `Could not disconnect the ${channelName.toLowerCase()}.`);
    }
  };

  if (isPending) return <div className="py-16 text-center text-sm font-medium text-gray-500">Loading Messenger settings...</div>;
  if (error) return <div className="rounded-2xl border border-red-100 bg-red-50 p-5 text-sm font-semibold text-red-700">{error.message}</div>;

  if (connectionOnly) {
    const instagramMode = channel === 'instagram';
    const accounts = instagramMode ? settings.instagramConnections ?? [] : settings.messengerConnections ?? [];
    const connected = accounts.length > 0 || (instagramMode ? Boolean(settings.instagramLinked) : settings.configured);
    const needsInstagramReconnect = instagramMode && Boolean(settings.instagramNeedsReconnect);
    return (
      <section className="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm sm:p-6">
        <div className="flex items-start gap-4">
          <div className={`grid h-11 w-11 shrink-0 place-items-center rounded-xl text-white ${instagramMode ? 'bg-gradient-to-br from-fuchsia-500 to-orange-400' : 'bg-blue-600'}`}>
            {instagramMode ? <img src="/channel-icons/instagram.png" alt="" className="h-7 w-7 rounded-lg object-cover" /> : <Facebook size={21} />}
          </div>
          <div className="min-w-0 flex-1">
            <h3 className="text-base font-black text-slate-900">{instagramMode ? 'Instagram messages' : 'Facebook Messenger'}</h3>
            <p className="mt-1 text-sm text-slate-500">{instagramMode ? 'Connect Business or Creator accounts through Meta. A Facebook Page is not required.' : 'Connect Facebook Pages to the shared Messenger inbox.'}</p>
          </div>
          <span className={`rounded-full px-3 py-1 text-xs font-bold ${needsInstagramReconnect ? 'bg-amber-50 text-amber-800' : connected ? 'bg-emerald-50 text-emerald-700' : 'bg-slate-100 text-slate-600'}`}>
            {needsInstagramReconnect ? 'Reconnect needed' : connected ? 'Connected' : 'Not connected'}
          </span>
        </div>
        {accounts.length > 0 && (
          <ul aria-label={instagramMode ? 'Connected Instagram accounts' : 'Connected Messenger Pages'} className="mt-4 space-y-2">
            {accounts.map((account) => (
              <li key={account.externalAccountId} className="flex items-center gap-3 rounded-xl border border-slate-200 p-3">
                {account.pictureUrl && <img src={account.pictureUrl} alt="" className="h-9 w-9 shrink-0 rounded-full object-cover" />}
                <span className="min-w-0 flex-1">
                  <span className="block truncate text-sm font-semibold text-slate-900">{account.name || account.externalAccountId}</span>
                  {account.username && <span className="block truncate text-xs text-slate-500">@{account.username}</span>}
                  <span className="block text-xs text-slate-500">{account.subscribed ? 'Message delivery active' : 'Message delivery needs setup'}</span>
                </span>
                <button type="button" onClick={() => void handleDisconnect(account.externalAccountId)} disabled={disconnectAccount.isPending} className="rounded-lg border border-red-200 px-3 py-2 text-xs font-bold text-red-700 hover:bg-red-50 disabled:opacity-50">
                  {disconnectAccount.isPending ? 'Disconnecting' : 'Disconnect'}
                </button>
              </li>
            ))}
          </ul>
        )}
        {instagramMode && !settings.instagramUnifiedConfigured && <p role="status" className="mt-4 rounded-xl bg-amber-50 px-4 py-3 text-sm font-semibold text-amber-800">Instagram is not ready to connect. Ask the platform administrator to add the shared Meta app details and Instagram Unified Login configuration ID.</p>}
        {loginError && <p role="alert" className="mt-4 rounded-xl bg-red-50 px-4 py-3 text-sm font-semibold text-red-700">{loginError}</p>}
        {connectionWarning && <p role="status" className="mt-4 rounded-xl bg-amber-50 px-4 py-3 text-sm font-semibold text-amber-800">{connectionWarning}</p>}
        <div className="mt-4 flex flex-wrap gap-3">
          {connected && !needsInstagramReconnect && (instagramMode ? !settings.instagramSubscribed : !settings.subscribed) && <Button type="button" onClick={handleSubscribe} loading={subscribePage.isPending}>Retry message setup</Button>}
          <Button type="button" onClick={() => void connectWithMeta()} loading={completeBusinessLogin.isPending || instagramLoginPending} disabled={instagramMode ? !settings.instagramUnifiedConfigured : !settings.loginAppId || !settings.loginConfigId}>
            {connected ? (instagramMode ? 'Connect another Instagram account' : 'Connect another Page') : (instagramMode ? 'Connect Instagram' : 'Connect Messenger')}
          </Button>
        </div>
      </section>
    );
  }

  return (
    <div className="space-y-8 animate-in fade-in duration-300">
      <section className="space-y-6">
        <div className="flex flex-col gap-4 border-b border-gray-100 pb-5 lg:flex-row lg:items-start lg:justify-between">
          <div className="flex items-start gap-4">
            <div className="flex h-12 w-12 shrink-0 items-center justify-center rounded-2xl bg-[#0866ff] text-white"><Facebook size={24} /></div>
            <div>
              <h3 className="text-xl font-bold text-gray-800">Facebook Page Messenger</h3>
              <p className="mt-2 max-w-3xl text-sm text-gray-500">Connect one Facebook Page to the shared Messenger inbox. Daily users will only see the familiar inbox; connection details stay here.</p>
            </div>
          </div>
          <Button type="button" onClick={handleSave} loading={saveSettings.isPending}>Save Messenger</Button>
        </div>

        {settings.configured && (
          <div className="flex flex-col gap-4 rounded-2xl border border-blue-100 bg-blue-50/60 p-5 sm:flex-row sm:items-center">
            {settings.pagePictureUrl ? <img src={settings.pagePictureUrl} alt="Facebook Page" className="h-14 w-14 rounded-full object-cover" /> : <div className="flex h-14 w-14 items-center justify-center rounded-full bg-[#0866ff] text-white"><Facebook size={24} /></div>}
            <div className="min-w-0 flex-1">
              <p className="truncate font-black text-blue-950">{settings.pageName || 'Facebook Page'}</p>
              <p className="mt-1 text-sm font-medium text-blue-700">{settings.pageUsername ? `@${settings.pageUsername}` : `Page ${settings.pageId}`}</p>
            </div>
            <span className={`inline-flex w-fit items-center gap-2 rounded-full px-3 py-1.5 text-xs font-black ${settings.subscribed ? 'bg-emerald-100 text-emerald-700' : 'bg-amber-100 text-amber-800'}`}>
              <CheckCircle2 size={14} /> {settings.subscribed ? 'Messages active' : 'Subscription needed'}
            </span>
          </div>
        )}

        <div className="grid gap-5 lg:grid-cols-2">
          <label className="space-y-2 text-sm font-bold text-gray-700">
            <span>Page ID</span>
            <input value={settings.pageId} onChange={(event) => setField('pageId', event.target.value)} className="w-full rounded-xl border border-gray-200 px-3 py-2.5 font-medium outline-none focus:border-[#0866ff]" placeholder="Facebook Page ID" />
          </label>
          <label className="space-y-2 text-sm font-bold text-gray-700">
            <span>Page access token</span>
            <input type="text" value={settings.pageAccessToken} onChange={(event) => setField('pageAccessToken', event.target.value)} className="w-full rounded-xl border border-gray-200 px-3 py-2.5 font-medium outline-none focus:border-[#0866ff]" placeholder="Permanent Page access token" />
          </label>
        </div>

        <details className="rounded-2xl border border-gray-200 bg-gray-50/60 p-5">
          <summary className="cursor-pointer text-sm font-black text-gray-800">Advanced connection details</summary>
          <p className="mt-2 text-sm text-gray-500">Meta uses these details to deliver new Page messages securely.</p>
          <div className="mt-5 grid gap-5 lg:grid-cols-2">
            <label className="space-y-2 text-sm font-bold text-gray-700"><span>Security code (Verify token in Meta)</span><input type="text" value={settings.verifyToken} onChange={(event) => setField('verifyToken', event.target.value)} className="w-full rounded-xl border border-gray-200 bg-white px-3 py-2.5 font-medium outline-none focus:border-[#0866ff]" /></label>
            <label className="space-y-2 text-sm font-bold text-gray-700"><span>Meta App Secret</span><input type="text" value={settings.appSecret} onChange={(event) => setField('appSecret', event.target.value)} className="w-full rounded-xl border border-gray-200 bg-white px-3 py-2.5 font-medium outline-none focus:border-[#0866ff]" /></label>
            <label className="space-y-2 text-sm font-bold text-gray-700"><span>Connection version</span><input value={settings.graphVersion} onChange={(event) => setField('graphVersion', event.target.value)} className="w-full rounded-xl border border-gray-200 bg-white px-3 py-2.5 font-medium outline-none focus:border-[#0866ff]" /></label>
          </div>
        </details>

        <label className="flex items-start gap-3 rounded-2xl border border-gray-200 p-4">
          <input type="checkbox" checked={settings.humanAgentEnabled} onChange={(event) => setField('humanAgentEnabled', event.target.checked)} className="mt-1 h-4 w-4 accent-[#0866ff]" />
          <span><span className="block text-sm font-black text-gray-800">Allow support follow-up for up to 7 days</span><span className="mt-1 block text-sm text-gray-500">Uses Meta's Human Agent access for genuine support replies after the normal 24-hour window. Your Meta app must be approved for it.</span></span>
        </label>

        <div className="flex flex-wrap gap-3">
          <Button type="button" variant="outline" onClick={handleTest} loading={testConnection.isPending}>Test connection</Button>
          <Button type="button" onClick={handleSubscribe} loading={subscribePage.isPending} disabled={!settings.webhookConfigured}>Turn on Page messages</Button>
        </div>
      </section>

      <section className="rounded-2xl border border-blue-100 bg-blue-50/50 p-5">
        <h4 className="font-black text-blue-950">Message delivery address</h4>
        <p className="mt-1 text-sm text-blue-700">Copy this address into the Messenger section of your Meta app, then turn on message delivery.</p>
        <div className="mt-4 flex gap-2"><input readOnly value={settings.webhookUrl} className="min-w-0 flex-1 rounded-xl border border-blue-200 bg-white px-3 py-2.5 text-sm font-medium" /><Button type="button" variant="outline" onClick={copyWebhook} aria-label="Copy message delivery address"><Clipboard size={17} /></Button></div>
      </section>

      <section className="rounded-2xl border border-gray-200 bg-gray-50/60 p-5">
        <h4 className="font-black text-gray-900">Message delivery activity</h4>
        <p className="mt-1 text-sm text-gray-500">Shows whether Meta is delivering new page messages to this address. Send a message to the page, then reload this panel.</p>
        <dl className="mt-4 grid gap-4 text-sm sm:grid-cols-3">
          <div><dt className="font-black text-gray-800">Events received</dt><dd className="mt-1 text-lg font-black text-gray-900">{settings.webhookEventsReceived}</dd></div>
          <div><dt className="font-black text-gray-800">Events processed</dt><dd className="mt-1 text-lg font-black text-gray-900">{settings.webhookEventsProcessed}</dd></div>
          <div><dt className="font-black text-gray-800">Last delivery</dt><dd className="mt-1 font-medium text-gray-700">{settings.lastWebhookAt ? new Date(settings.lastWebhookAt).toLocaleString() : 'Never'}</dd></div>
        </dl>
        {settings.lastWebhookStatus && <p className="mt-4 rounded-xl border border-gray-200 bg-white px-3 py-2.5 text-xs font-medium text-gray-700">Last status: {settings.lastWebhookStatus}</p>}
        {settings.webhookEventsReceived === 0 && settings.configured && <p className="mt-3 text-xs font-semibold text-amber-700">No events received yet. Check that this address is saved in the Messenger section of your Meta app and message delivery is turned on.</p>}
      </section>

      <section className="space-y-5 border-t border-gray-100 pt-7">
        <div className="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
          <div><h4 className="text-lg font-black text-gray-900">Welcome experience</h4><p className="mt-1 text-sm text-gray-500">Friendly first-touch options shown inside Messenger before a customer starts chatting.</p></div>
          <Button type="button" variant="outline" onClick={handleSaveProfile} loading={saveProfile.isPending} disabled={profilePending || !settings.configured}>Save welcome experience</Button>
        </div>
        <label className="block space-y-2 text-sm font-bold text-gray-700"><span>Greeting</span><textarea value={profile.greeting} maxLength={160} onChange={(event) => setProfile((current) => ({ ...current, greeting: event.target.value }))} rows={3} className="w-full rounded-xl border border-gray-200 px-3 py-2.5 font-medium outline-none focus:border-[#0866ff]" placeholder="Hi! How can we help you today?" /><span className="block text-right text-xs font-medium text-gray-400">{profile.greeting.length}/160</span></label>
        <label className="flex items-start gap-3 rounded-xl bg-gray-50 p-4"><input type="checkbox" checked={profile.getStartedEnabled} onChange={(event) => setProfile((current) => ({ ...current, getStartedEnabled: event.target.checked }))} className="mt-1 h-4 w-4 accent-[#0866ff]" /><span><span className="block text-sm font-black text-gray-800">Show Get Started</span><span className="mt-1 block text-sm text-gray-500">Lets new customers begin the conversation with one tap.</span></span></label>
        <div>
          <div className="flex items-center justify-between"><div><p className="text-sm font-black text-gray-800">Conversation starters</p><p className="mt-1 text-sm text-gray-500">Up to four common questions.</p></div><button type="button" disabled={profile.iceBreakers.length >= 4} onClick={() => setProfile((current) => ({ ...current, iceBreakers: [...current.iceBreakers, ''] }))} className="inline-flex items-center gap-1.5 rounded-lg px-3 py-2 text-sm font-black text-[#0866ff] hover:bg-blue-50 disabled:opacity-40"><Plus size={16} /> Add</button></div>
          <div className="mt-3 space-y-3">{profile.iceBreakers.map((question, index) => <div key={index} className="flex gap-2"><input value={question} maxLength={80} onChange={(event) => setProfile((current) => ({ ...current, iceBreakers: current.iceBreakers.map((item, itemIndex) => itemIndex === index ? event.target.value : item) }))} className="min-w-0 flex-1 rounded-xl border border-gray-200 px-3 py-2.5 text-sm font-medium outline-none focus:border-[#0866ff]" placeholder="Where is my order?" /><button type="button" onClick={() => setProfile((current) => ({ ...current, iceBreakers: current.iceBreakers.filter((_, itemIndex) => itemIndex !== index) }))} className="rounded-xl p-3 text-gray-400 hover:bg-red-50 hover:text-red-600"><Trash2 size={17} /></button></div>)}</div>
        </div>
      </section>

      <a href="https://developers.facebook.com/docs/messenger-platform/" target="_blank" rel="noreferrer" className="inline-flex items-center gap-2 text-sm font-bold text-blue-700 hover:text-blue-900">Meta Messenger Platform documentation <ExternalLink size={15} /></a>
    </div>
  );
};

export default MessengerSettingsPanel;
