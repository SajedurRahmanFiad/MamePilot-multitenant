import React, { useEffect, useLayoutEffect, useMemo, useRef, useState } from 'react';
import { createPortal } from 'react-dom';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { useSearchParams } from 'react-router-dom';
import { AlertCircle, ArrowLeft, AudioLines, Bot, FileText, Heart, ImagePlus, Info, Loader2, MessageCircle, Paperclip, Pause, Phone, Play, RefreshCw, Reply, Search, Send, StopCircle, Trash2, UserRound, X, ZoomIn, ZoomOut } from 'lucide-react';
import type { MessengerContact, MessengerMessage, WhatsAppContact, WhatsAppMessage } from '../types';
import { theme } from '../theme';
import { useMessengerContacts, useMessengerMessages, useWhatsAppContacts, useWhatsAppMessages, useWhatsAppTemplates } from '../src/hooks/useQueries';
import { useCreateWhatsAppConversation, useMarkMessengerConversationRead, useMarkWhatsAppConversationRead, useSendMessengerMediaMessage, useSendMessengerMessage, useSendMessengerReaction, useSendWhatsAppMediaMessage, useSendWhatsAppMessage, useSendWhatsAppReaction, useSendWhatsAppTemplate, useSendMessengerSenderAction, useSendWhatsAppTypingIndicator } from '../src/hooks/useMutations';
import { useCapabilities } from '../src/hooks/useCapabilities';
import { fetchMessengerMessages, fetchMessengerMessagesByIds, fetchWhatsAppMessages, fetchWhatsAppMessagesByIds, refreshMessengerContactProfile } from '../src/services/supabaseQueries';
import { useAuth } from '../src/contexts/AuthProvider';
import { getAuthToken } from '../src/services/apiClient';

type Channel = 'messenger' | 'instagram' | 'whatsapp';
type InboxContact = { channel: Channel; contact: MessengerContact | WhatsAppContact };
type InboxMessage = MessengerMessage | WhatsAppMessage;
type PendingInboxMessage = InboxMessage;
type InboxReaction = { emoji: string; actor: 'page' | 'contact' };
type InboxMessagePage = { contact: MessengerContact | WhatsAppContact; data: InboxMessage[]; cursor?: { updatedAt: string; id: string }; hasOlder?: boolean; olderCursor?: { messageAt: string; id: string } | null };
type InboxTemplate = { id: string; name: string; language: string; status: string; category: string; components?: any[] };
type QueuedAttachment = { id: string; file: File; previewUrl: string; voice: boolean; asDocument: boolean; waveform?: number[] };
type AgentDebugEntry = {
  at?: string;
  stage?: string;
  status?: string;
  agentId?: string;
  toolName?: string;
  message?: string;
  error?: string;
  latencyMs?: number;
};
type AgentDebugPayload = { entries: AgentDebugEntry[] };
type ConversationProfile = {
  name: string;
  phone: string;
  address: string;
  interested_products: string[];
  profile_summary: string;
};
type ConversationProfilePayload = {
  profile: ConversationProfile;
  lastOrderUrl: string | null;
};
type InboxOrder = {
  id: string;
  orderNumber: string;
  status: string;
  url: string | null;
  orderedAt?: string;
};
type MessageTooltipInfo = { messageId: string; messageAt: string; senderLabel: string; outgoing: boolean };
type MessageTooltipPosition = { left: number; top: number };
const MESSAGE_TOOLTIP_DELAY_MS = 1000;

async function fetchAgentDebug(channel: Channel, externalContactId: string): Promise<AgentDebugPayload> {
  const token = getAuthToken();
  if (!token || !externalContactId) return { entries: [] };
  const params = new URLSearchParams({ channel, externalContactId });
  const response = await fetch(`/customer-handling/api/inbox/debug?${params.toString()}`, {
    headers: { Accept: 'application/json', Authorization: `Bearer ${token}` },
  });
  if (!response.ok) throw new Error(`Debug log request failed (${response.status})`);
  const payload = await response.json() as { entries?: AgentDebugEntry[] };
  return { entries: Array.isArray(payload.entries) ? payload.entries : [] };
}

async function fetchConversationControlState(channel: Channel, externalContactId: string): Promise<{ conversationId: string | null; handoff: boolean }> {
  const token = getAuthToken();
  if (!token || !externalContactId) throw new Error('Conversation control is unavailable.');
  const params = new URLSearchParams({ channel, externalContactId });
  const response = await fetch(`/customer-handling/api/inbox/control-state?${params.toString()}`, {
    headers: { Accept: 'application/json', Authorization: `Bearer ${token}` },
  });
  if (!response.ok) throw new Error(`Conversation control state request failed (${response.status}).`);
  const payload = await response.json() as { conversationId?: string | null; handoff?: boolean };
  return {
    conversationId: payload.conversationId || null,
    handoff: Boolean(payload.handoff),
  };
}

async function setConversationAiControl(conversationId: string, action: 'takeover' | 'release'): Promise<void> {
  const token = getAuthToken();
  if (!token || !conversationId) throw new Error('Conversation control is unavailable.');
  const response = await fetch(`/customer-handling/api/inbox/conversations/${encodeURIComponent(conversationId)}/ai-control`, {
    method: 'POST',
    headers: { Accept: 'application/json', 'Content-Type': 'application/json', Authorization: `Bearer ${token}` },
    body: JSON.stringify({ action }),
  });
  if (!response.ok) throw new Error(`Could not ${action === 'takeover' ? 'take over' : 'release'} this conversation (${response.status}).`);
}

async function clearConversationAiContext(conversationId: string): Promise<void> {
  const token = getAuthToken();
  if (!token || !conversationId) throw new Error('Conversation history is unavailable.');
  const response = await fetch(`/customer-handling/api/inbox/conversations/${encodeURIComponent(conversationId)}/debug`, {
    method: 'DELETE',
    headers: { Accept: 'application/json', Authorization: `Bearer ${token}` },
  });
  if (!response.ok) throw new Error(`Could not clear conversation history (${response.status}).`);
}

async function fetchConversationProfile(channel: Channel, externalContactId: string): Promise<ConversationProfilePayload> {
  const token = getAuthToken();
  if (!token || !externalContactId) throw new Error('Customer profile is unavailable.');
  const params = new URLSearchParams({ channel, externalContactId });
  const response = await fetch(`/customer-handling/api/inbox/profile?${params.toString()}`, {
    headers: { Accept: 'application/json', Authorization: `Bearer ${token}` },
  });
  if (!response.ok) throw new Error(`Customer profile request failed (${response.status})`);
  return await response.json() as ConversationProfilePayload;
}

async function updateConversationProfile(channel: Channel, externalContactId: string, input: Partial<ConversationProfile>): Promise<ConversationProfilePayload> {
  const token = getAuthToken();
  if (!token || !externalContactId) throw new Error('Customer profile is unavailable.');
  const params = new URLSearchParams({ channel, externalContactId });
  const response = await fetch(`/customer-handling/api/inbox/profile?${params.toString()}`, {
    method: 'PATCH',
    headers: { Accept: 'application/json', 'Content-Type': 'application/json', Authorization: `Bearer ${token}` },
    body: JSON.stringify(input),
  });
  if (!response.ok) throw new Error(`Customer profile update failed (${response.status})`);
  return await response.json() as ConversationProfilePayload;
}

async function fetchInboxOrders(channel: Channel, externalContactId: string): Promise<InboxOrder[]> {
  const token = getAuthToken();
  if (!token || !externalContactId) return [];
  const params = new URLSearchParams({ channel, externalContactId });
  const response = await fetch(`/customer-handling/api/inbox/orders?${params.toString()}`, {
    headers: { Accept: 'application/json', Authorization: `Bearer ${token}` },
  });
  if (!response.ok) throw new Error(`Customer orders request failed (${response.status})`);
  const payload = await response.json() as { orders?: InboxOrder[] };
  return Array.isArray(payload.orders) ? payload.orders : [];
}

const CustomerInfoPanel: React.FC<{
  selected: InboxContact;
  profile: ConversationProfilePayload | null;
  profileLoading: boolean;
  profileError: string;
  profileSaving: boolean;
  profileSaveError: string;
  onSaveProfile: (input: Partial<ConversationProfile>) => Promise<boolean>;
  orders: InboxOrder[];
  debugEntries: AgentDebugEntry[];
  debugLoading: boolean;
  debugError: string;
  conversationId: string | null;
  clearHistoryLoading: boolean;
  clearHistoryError: string;
  clearHistorySuccess: string;
  onClearHistory: () => Promise<boolean>;
  onClose?: () => void;
  isMobile?: boolean;
}> = ({ selected, profile, profileLoading, profileError, profileSaving, profileSaveError, onSaveProfile, orders, debugEntries, debugLoading, debugError, conversationId, clearHistoryLoading, clearHistoryError, clearHistorySuccess, onClearHistory, onClose, isMobile }) => {
  const contact = selected.contact;
  const whatsapp = selected.channel === 'whatsapp';
  const instagram = selected.channel === 'instagram';
  const whatsappContact = whatsapp ? contact as WhatsAppContact : null;
  const messengerContact = !whatsapp ? contact as MessengerContact : null;
  const username = messengerContact?.username?.trim() || '';
  const displayUsername = username ? (username.startsWith('@') ? username : `@${username}`) : '';
  const contactName = contact.name.trim();
  const profileName = profile?.profile.name.trim() || '';
  const fallbackNames = ['Messenger customer', 'Instagram customer'];
  const isUsernameLabel = (name: string) => Boolean(username && name.replace(/^@/, '').toLowerCase() === username.replace(/^@/, '').toLowerCase());
  const initialName = [contactName, profileName].find((name) => name && !fallbackNames.includes(name) && !isUsernameLabel(name))
    || contactName
    || profileName;
  const [form, setForm] = useState({ name: '', phone: '', address: '', interestedProduct: '', profileSummary: '' });
  const formDirtyRef = useRef(false);
  const [clearConfirmationOpen, setClearConfirmationOpen] = useState(false);
  const [clearPhrase, setClearPhrase] = useState('');
  const clearPhraseRef = useRef<HTMLInputElement>(null);
  const clearTriggerRef = useRef<HTMLButtonElement>(null);
  useEffect(() => {
    // Staff edits win: a live profile refresh must not overwrite a dirty form.
    if (formDirtyRef.current) return;
    setForm({
      name: initialName,
      phone: profile?.profile.phone?.trim() || whatsappContact?.phoneNumber || '',
      address: profile?.profile.address ?? '',
      interestedProduct: (profile?.profile.interested_products ?? []).join(', '),
      profileSummary: profile?.profile.profile_summary ?? '',
    });
  }, [profile, initialName, whatsappContact?.phoneNumber]);
  useEffect(() => {
    if (clearConfirmationOpen) clearPhraseRef.current?.focus();
  }, [clearConfirmationOpen]);
  useEffect(() => {
    setClearConfirmationOpen(false);
    setClearPhrase('');
    formDirtyRef.current = false;
  }, [selected.channel, contact.id]);
  const editForm = (patch: Partial<typeof form>) => {
    formDirtyRef.current = true;
    setForm((current) => ({ ...current, ...patch }));
  };
  const saveProfile = () => {
    // Keep the form marked dirty until the save succeeds so a live refresh
    // cannot overwrite the values the staff member is submitting.
    void Promise.resolve(onSaveProfile({
      name: form.name.trim(),
      phone: form.phone.trim(),
      address: form.address.trim(),
      interested_products: form.interestedProduct.split(',').map((value) => value.trim()).filter(Boolean),
      profile_summary: form.profileSummary.trim(),
    })).then((saved) => { if (saved) formDirtyRef.current = false; });
  };
  const confirmClearHistory = async () => {
    if (clearPhrase !== 'CLEAR' || clearHistoryLoading) return;
    if (await onClearHistory()) {
      setClearConfirmationOpen(false);
      setClearPhrase('');
      clearTriggerRef.current?.focus();
    }
  };
  return <aside className="flex h-full w-full flex-col bg-white">
    <div className="flex shrink-0 items-center justify-between border-b border-slate-200 px-4 py-3">
      <h3 className="text-xs font-bold uppercase tracking-wider text-slate-500">Customer information</h3>
      {isMobile && <button type="button" onClick={onClose} aria-label="Close customer information" className="rounded-lg p-2 text-slate-500 hover:bg-slate-100"><X size={18} /></button>}
    </div>
    <div className="flex-1 overflow-y-auto p-4">
      <div className="flex items-center gap-3">
        {messengerContact?.profilePictureUrl ? <img src={messengerContact.profilePictureUrl} alt="" className="h-12 w-12 rounded-full object-cover" /> : <div className="flex h-12 w-12 items-center justify-center rounded-full bg-slate-100 text-sm font-bold text-slate-600">{initials(initialName)}</div>}
        <div className="min-w-0"><p className="truncate text-sm font-bold text-slate-900">{initialName}</p><p className="mt-0.5 text-xs text-slate-500">{channelLabel(selected.channel)}</p></div>
      </div>
      <section className="mt-5 space-y-3 border-t border-slate-200 pt-4">
        <div className="flex items-center justify-between gap-2">
          <h4 className="text-xs font-bold uppercase tracking-wider text-slate-500">Conversation profile</h4>
          {profileLoading && <Loader2 size={14} className="animate-spin text-slate-400" />}
        </div>
        {profileError && <p className="rounded-lg bg-rose-50 p-2 text-xs text-rose-700">{profileError}</p>}
        <label className="block text-xs font-semibold text-slate-600">Customer name<input readOnly={instagram} value={form.name} onChange={(event) => editForm({ name: event.target.value })} className="mt-1 w-full rounded-lg border border-slate-200 px-3 py-2 text-sm font-normal text-slate-900 outline-none focus:border-[var(--primary-medium,#3c5a82)] focus-visible:ring-2 focus-visible:ring-[var(--primary-medium,#3c5a82)] focus-visible:ring-offset-2 read-only:bg-slate-50 read-only:text-slate-600" /></label>
        {isMobile && displayUsername && <label className="block text-xs font-semibold text-slate-600">Username<input readOnly value={displayUsername} className="mt-1 w-full rounded-lg border border-slate-200 bg-slate-50 px-3 py-2 text-sm font-normal text-slate-600 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[var(--primary-medium,#3c5a82)] focus-visible:ring-offset-2" /></label>}
        {!instagram && <>
          <label className="block text-xs font-semibold text-slate-600">Phone number<input value={form.phone} onChange={(event) => editForm({ phone: event.target.value })} placeholder={whatsapp && !whatsappContact?.phoneNumber ? 'Not provided by WhatsApp' : 'Enter a phone number'} className="mt-1 w-full rounded-lg border border-slate-200 px-3 py-2 font-mono text-sm font-normal text-slate-900 outline-none focus:border-[var(--primary-medium,#3c5a82)]" /></label>
          <label className="block text-xs font-semibold text-slate-600">Address<textarea rows={2} value={form.address} onChange={(event) => editForm({ address: event.target.value })} className="mt-1 w-full resize-y rounded-lg border border-slate-200 px-3 py-2 text-sm font-normal text-slate-900 outline-none focus:border-[var(--primary-medium,#3c5a82)]" /></label>
          <label className="block text-xs font-semibold text-slate-600">Interested product name<input value={form.interestedProduct} onChange={(event) => editForm({ interestedProduct: event.target.value })} placeholder="Comma-separated product names" className="mt-1 w-full rounded-lg border border-slate-200 px-3 py-2 text-sm font-normal text-slate-900 outline-none focus:border-[var(--primary-medium,#3c5a82)]" /></label>
        </>}
        {profile?.lastOrderUrl && <a href={profile.lastOrderUrl} target="_blank" rel="noreferrer" className="block rounded-lg border border-sky-200 bg-sky-50 px-3 py-2 text-xs font-semibold text-sky-800 hover:bg-sky-100">Open last order</a>}
        {!instagram && <>
          <label className="block text-xs font-semibold text-slate-600">Special note<textarea rows={4} value={form.profileSummary} onChange={(event) => editForm({ profileSummary: event.target.value })} placeholder="Important customer preference or note" className="mt-1 w-full resize-y rounded-lg border border-slate-200 px-3 py-2 text-sm font-normal text-slate-900 outline-none focus:border-[var(--primary-medium,#3c5a82)]" /></label>
          {profileSaveError && <p className="rounded-lg bg-rose-50 p-2 text-xs text-rose-700">{profileSaveError}</p>}
          <button type="button" disabled={profileSaving || profileLoading} onClick={saveProfile} className="flex w-full items-center justify-center gap-2 rounded-lg bg-slate-900 px-3 py-2 text-xs font-semibold text-white hover:bg-slate-800 disabled:opacity-50">{profileSaving && <Loader2 size={14} className="animate-spin" />}Save profile</button>
        </>}
      </section>
      <section className="mt-5 border-t border-slate-200 pt-4">
        <h4 className="text-xs font-bold uppercase tracking-wider text-slate-500">Orders</h4>
        {orders.length === 0 ? (
          <p className="mt-2 text-xs text-slate-500">No orders for this customer yet.</p>
        ) : (
          <ul className="mt-2 space-y-2">
            {orders.map((order) => (
              <li key={order.id} className="rounded-lg border border-slate-200 bg-slate-50 px-3 py-2">
                {order.url ? (
                  <a href={order.url} className="text-sm font-bold text-slate-900 underline decoration-slate-300 underline-offset-2 hover:text-[#0f2f57] hover:decoration-[#0f2f57] focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[var(--primary-medium,#3c5a82)]">{order.orderNumber}</a>
                ) : (
                  <span className="text-sm font-bold text-slate-900">{order.orderNumber}</span>
                )}
                <p className="mt-0.5 text-xs text-slate-600">{order.status || 'Status unavailable'}</p>
              </li>
            ))}
          </ul>
        )}
      </section>
      <section className="mt-5 border-t border-slate-200 pt-4">
        <div className="flex items-center justify-between gap-2">
          <h4 className="text-xs font-bold uppercase tracking-wider text-slate-500">Agent debug log</h4>
          <div className="flex items-center gap-2">
            {debugLoading && <Loader2 size={14} className="animate-spin text-slate-400" />}
            <button ref={clearTriggerRef} type="button" disabled={!conversationId || clearHistoryLoading} onClick={() => { setClearPhrase(''); setClearConfirmationOpen(true); }} aria-label="Clear conversation history and AI context" title="Clear conversation history and AI context" className={`inline-flex min-h-8 items-center gap-1.5 rounded-lg border ${theme.colors.border.secondary} px-2 py-1 text-xs font-semibold ${theme.colors.danger.text} transition hover:opacity-90 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[var(--primary-medium,#3c5a82)] disabled:cursor-not-allowed disabled:opacity-50`}>
              {clearHistoryLoading ? <Loader2 size={13} className="animate-spin" /> : <Trash2 size={13} aria-hidden="true" />}
              <span>Clear history</span>
            </button>
          </div>
        </div>
        {clearHistoryError && <p role="alert" className={`mt-2 rounded-lg ${theme.colors.danger[50]} p-2 text-xs ${theme.colors.danger[700]}`}>{clearHistoryError}</p>}
        {clearHistorySuccess && <p role="status" className={`mt-2 rounded-lg ${theme.colors.success[50]} p-2 text-xs ${theme.colors.text.primary}`}>{clearHistorySuccess}</p>}
        {clearConfirmationOpen && <div role="group" aria-labelledby="clear-agent-context-title" className={`mt-3 space-y-2 rounded-xl border ${theme.colors.border.secondary} ${theme.colors.danger[50]} p-3`}>
          <p id="clear-agent-context-title" className={`text-xs leading-5 ${theme.colors.danger[700]}`}>This permanently clears the conversation history and AI context. Customer profile information will be kept. Type CLEAR to confirm.</p>
          <input ref={clearPhraseRef} value={clearPhrase} onChange={(event) => setClearPhrase(event.target.value)} onKeyDown={(event) => { if (event.key === 'Escape') { setClearConfirmationOpen(false); setClearPhrase(''); clearTriggerRef.current?.focus(); } }} aria-label="Type CLEAR to confirm" autoComplete="off" className={`w-full rounded-lg border ${theme.colors.border.secondary} ${theme.colors.bg.primary} px-3 py-2 text-xs ${theme.colors.text.primary} outline-none focus-visible:ring-2 focus-visible:ring-[var(--primary-medium,#3c5a82)]`} />
          <div className="flex justify-end gap-2">
            <button type="button" disabled={clearHistoryLoading} onClick={() => { setClearConfirmationOpen(false); setClearPhrase(''); clearTriggerRef.current?.focus(); }} className={`min-h-8 rounded-lg px-3 py-1 text-xs font-semibold ${theme.colors.text.secondary} hover:opacity-80 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[var(--primary-medium,#3c5a82)] disabled:cursor-not-allowed disabled:opacity-50`}>Cancel</button>
            <button type="button" disabled={clearPhrase !== 'CLEAR' || clearHistoryLoading} onClick={() => void confirmClearHistory()} className={`inline-flex min-h-8 items-center gap-1.5 rounded-lg px-3 py-1 text-xs font-semibold ${theme.buttons.danger} focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[var(--primary-medium,#3c5a82)] focus-visible:ring-offset-2 disabled:cursor-not-allowed disabled:opacity-50`}>{clearHistoryLoading && <Loader2 size={13} className="animate-spin" />}Clear history and AI context</button>
          </div>
        </div>}
        <div className="mt-3 max-h-72 overflow-y-auto rounded-xl border border-slate-200 bg-slate-50 p-2">
          {debugError ? <p className="p-2 text-xs text-rose-700">{debugError}</p> : debugEntries.length === 0 ? <p className="p-2 text-xs text-slate-500">{debugLoading ? 'Loading agent activity…' : 'No agent activity recorded yet.'}</p> : <ol className="space-y-2">{debugEntries.map((entry, index) => <li key={`${entry.at ?? 'entry'}-${index}`} className="rounded-lg border border-slate-200 bg-white p-2.5">
            <div className="flex flex-wrap items-center gap-1.5 text-[10px]">
              <span className="font-semibold text-slate-700">{entry.stage || 'activity'}</span>
              {entry.toolName && <span className="rounded bg-violet-100 px-1.5 py-0.5 text-violet-700">{entry.toolName}</span>}
              <span className={`rounded px-1.5 py-0.5 ${entry.status === 'failed' ? 'bg-rose-100 text-rose-700' : entry.status === 'completed' ? 'bg-emerald-100 text-emerald-700' : 'bg-amber-100 text-amber-700'}`}>{entry.status || 'running'}</span>
              {entry.latencyMs != null && <span className="ml-auto font-mono text-slate-400">{entry.latencyMs}ms</span>}
            </div>
            {entry.message && <p className="mt-1.5 text-xs leading-5 text-slate-700">{entry.message}</p>}
            {entry.error && <p className="mt-1.5 text-xs leading-5 text-rose-700">{entry.error}</p>}
            {entry.at && <p className="mt-1 text-[10px] text-slate-400">{entry.at}</p>}
          </li>)}</ol>}
        </div>
      </section>
    </div>
  </aside>;
};
const PAGE_SIZE = 100;
const REACTIONS = ['❤️', '😆', '😮', '😢', '👍', '🎁', '✅'];
function normalizedReaction(value?: string) { return value && /^(?:❤️|❤|♥️|♥)$/.test(value) ? '❤️' : value || ''; }

function timeLabel(value?: string | null) {
  if (!value) return '';
  const date = new Date(value);
  if (Number.isNaN(date.getTime())) return '';
  const zone = 'Asia/Dhaka';
  const dateParts = new Intl.DateTimeFormat('en-US', { timeZone: zone, year: 'numeric', month: 'numeric', day: 'numeric' });
  const toOrdinal = (value: Date) => {
    const parts = Object.fromEntries(dateParts.formatToParts(value).map(({ type, value: part }) => [type, part]));
    return Date.UTC(Number(parts.year), Number(parts.month) - 1, Number(parts.day));
  };
  const dayDistance = Math.round((toOrdinal(new Date()) - toOrdinal(date)) / 86_400_000);
  const time = new Intl.DateTimeFormat('en-US', { timeZone: zone, hour: 'numeric', minute: '2-digit', hour12: true })
    .format(date).replace(/\s?(a\.m\.|p\.m\.|am|pm)$/i, (_match, period: string) => ` ${period.toUpperCase().replaceAll('.', '')}`);
  if (dayDistance === 0) return time;
  if (dayDistance === 1) return `Yesterday, ${time}`;
  const dateText = new Intl.DateTimeFormat('en-US', { timeZone: zone, month: 'short', day: 'numeric', year: 'numeric' }).format(date);
  return `${dateText}, ${time}`;
}
function clockLabel(seconds: number, unknownAtZero = false) { if (!Number.isFinite(seconds) || (unknownAtZero && seconds <= 0)) return '--:--'; const m = Math.floor(seconds / 60); return `${m}:${String(Math.floor(seconds % 60)).padStart(2, '0')}`; }
function initials(name: string) { return name.split(/\s+/).filter(Boolean).slice(0, 2).map((part) => part[0]).join('').toUpperCase() || '?'; }
function channelLabel(channel: Channel) { return channel === 'messenger' ? 'Messenger' : channel === 'instagram' ? 'Instagram' : 'WhatsApp'; }
function channelIcon(channel: Channel) { return channel === 'messenger' ? '/channel-icons/messenger.png' : channel === 'instagram' ? '/channel-icons/instagram.png' : '/channel-icons/whatsapp.png'; }
function isMetaChannel(channel: Channel | null | undefined): channel is 'messenger' | 'instagram' { return channel === 'messenger' || channel === 'instagram'; }
function audioBufferToWav(buffer: AudioBuffer, sampleRate = 24_000) {
  const frames = Math.ceil(buffer.length * sampleRate / buffer.sampleRate);
  const bytes = new ArrayBuffer(44 + frames * 2);
  const view = new DataView(bytes);
  const write = (offset: number, value: string) => { for (let i = 0; i < value.length; i++) view.setUint8(offset + i, value.charCodeAt(i)); };
  write(0, 'RIFF'); view.setUint32(4, bytes.byteLength - 8, true); write(8, 'WAVE');
  write(12, 'fmt '); view.setUint32(16, 16, true); view.setUint16(20, 1, true); view.setUint16(22, 1, true);
  view.setUint32(24, sampleRate, true); view.setUint32(28, sampleRate * 2, true); view.setUint16(32, 2, true); view.setUint16(34, 16, true);
  write(36, 'data'); view.setUint32(40, frames * 2, true);
  const channels = Array.from({ length: buffer.numberOfChannels }, (_, channel) => buffer.getChannelData(channel));
  for (let frame = 0; frame < frames; frame++) {
    const sourceIndex = Math.min(buffer.length - 1, Math.floor(frame * buffer.sampleRate / sampleRate));
    const sample = channels.reduce((total, channel) => total + channel[sourceIndex], 0) / Math.max(1, channels.length);
    const clipped = Math.max(-1, Math.min(1, sample));
    view.setInt16(44 + frame * 2, clipped < 0 ? clipped * 32768 : clipped * 32767, true);
  }
  return new Blob([bytes], { type: 'audio/wav' });
}
const drawAudioBars = (canvas: HTMLCanvasElement, samples: number[], progress = 1) => {
  const context = canvas.getContext('2d');
  if (!context) return;
  const width = canvas.width;
  const height = canvas.height;
  context.clearRect(0, 0, width, height);
  const barCount = Math.floor(width / 7);
  const barWidth = 3;
  const playedUntil = Math.round(Math.max(0, Math.min(1, progress)) * barCount);
  context.fillStyle = getComputedStyle(canvas).color || 'currentColor';
  for (let index = 0; index < barCount; index++) {
    const sample = samples.length
      ? samples[Math.min(samples.length - 1, Math.floor(index * samples.length / barCount))]
      : 0;
    const amplitude = Math.max(0, Math.min(1, sample || 0));
    const barHeight = Math.max(2, amplitude * height * 0.86);
    const x = index * (width / barCount) + (width / barCount - barWidth) / 2;
    context.globalAlpha = index < playedUntil ? 0.95 : 0.35;
    context.fillRect(x, (height - barHeight) / 2, barWidth, barHeight);
  }
  context.globalAlpha = 1;
};
const RecordedAudioVisualizer: React.FC<{ waveform?: number[]; progress: number }> = ({ waveform = [], progress }) => {
  const canvasRef = useRef<HTMLCanvasElement>(null);
  useEffect(() => {
    const canvas = canvasRef.current;
    if (canvas) drawAudioBars(canvas, waveform, progress);
  }, [waveform, progress]);
  return <canvas ref={canvasRef} width={720} height={48} className="h-10 min-w-0 flex-1 rounded-lg" style={{ color: 'var(--primary-color,#0f2f57)' }} aria-label="Voice message audio visualizer" />;
};
function messagePreview(message: InboxMessage) {
  if ('text' in message && message.text) return message.text;
  if (message.type === 'image') return 'Photo';
  if (message.type === 'video') return 'Video';
  if (message.type === 'audio') return 'Voice message';
  if (message.type === 'template') return 'Saved message';
  return 'Attachment';
}
function platformMessageId(message: InboxMessage) { return 'mid' in message ? message.mid : message.waMessageId; }
function replyTargetId(message: InboxMessage) { return 'replyToMid' in message ? message.replyToMid : message.replyToMessageId; }
function mergePrefetchedMessages<T extends { id: string; messageAt?: string | null; createdAt?: string | null }>(current: T[], updates: T[]) {
  const merged = new Map(current.map((message) => [message.id, message]));
  const latestLoadedAt = current.reduce((latest, message) => {
    const at = String(message.messageAt || message.createdAt || '');
    return at > latest ? at : latest;
  }, '');
  updates.forEach((message) => {
    if (merged.has(message.id) || !latestLoadedAt || String(message.messageAt || message.createdAt || '') >= latestLoadedAt) merged.set(message.id, message);
  });
  return Array.from(merged.values()).sort((left, right) => String(left.messageAt || left.createdAt || '').localeCompare(String(right.messageAt || right.createdAt || '')) || left.id.localeCompare(right.id));
}
function fileSizeLabel(bytes: number | undefined) {
  if (!bytes || bytes < 0) return '';
  if (bytes < 1024) return `${bytes} B`;
  const units = ['KB', 'MB', 'GB'];
  let value = bytes / 1024;
  let unit = 0;
  while (value >= 1024 && unit < units.length - 1) { value /= 1024; unit += 1; }
  return `${value.toFixed(value >= 10 ? 0 : 1)} ${units[unit]}`;
}
function fileTypeLabel(fileName: string, mimeType: string) {
  const extension = fileName.split('.').pop()?.trim().toLowerCase() || '';
  const commonTypes: Record<string, string> = { pdf: 'PDF', doc: 'Word document', docx: 'Word document', xls: 'Excel spreadsheet', xlsx: 'Excel spreadsheet', zip: 'ZIP archive', txt: 'Text file', csv: 'CSV file', png: 'PNG image', jpg: 'JPEG image', jpeg: 'JPEG image', gif: 'GIF image', webp: 'WebP image', mp4: 'MP4 video', mov: 'MOV video' };
  if (commonTypes[extension]) return commonTypes[extension];
  const subtype = mimeType.split('/').pop()?.split(';')[0]?.trim();
  return subtype ? subtype.replace(/^x-/, '').replace(/[.+_-]/g, ' ').toUpperCase() : 'File';
}
function errorText(error: unknown) {
  const value = error instanceof Error ? error.message : '';
  return value && !/api|webhook|credential|token|configured|http|meta|graph/i.test(value) ? value : 'The message could not be sent. Please try again.';
}
async function extractAudioWaveform(src: string): Promise<{ samples: number[]; duration: number }> {
  const source = new URL(src, window.location.href);
  // Browser audio playback can use a cross-origin URL, but reading its samples
  // for visualization requires CORS permission from that media host.
  if (source.origin !== window.location.origin) throw new Error('Cross-origin audio cannot be analyzed in the browser.');
  const response = await fetch(src, { credentials: 'same-origin' });
  if (!response.ok) throw new Error('Voice audio is unavailable.');
  const bytes = await response.arrayBuffer();
  const context = new AudioContext();
  try {
    const audio = await context.decodeAudioData(bytes);
    const frameCount = 180;
    const mono = new Float32Array(audio.length);
    for (let channel = 0; channel < audio.numberOfChannels; channel++) {
      const data = audio.getChannelData(channel);
      for (let i = 0; i < data.length; i++) mono[i] += data[i] / audio.numberOfChannels;
    }
    const raw: number[] = [];
    let max = 0;
    for (let frame = 0; frame < frameCount; frame++) {
      const start = Math.floor((frame / frameCount) * mono.length);
      const end = Math.max(start + 1, Math.floor(((frame + 1) / frameCount) * mono.length));
      let energy = 0;
      for (let index = start; index < Math.min(end, mono.length); index++) energy += mono[index] * mono[index];
      const rms = Math.sqrt(energy / Math.max(1, Math.min(end, mono.length) - start));
      raw.push(rms);
      max = Math.max(max, rms);
    }
    const samples = max === 0 ? raw.map(() => 0) : raw.map((value) => Math.sqrt(Math.max(0, Math.min(1, value / max))));
    return { samples, duration: audio.duration };
  } finally {
    await context.close().catch(() => undefined);
  }
}
const AudioMessagePlayer: React.FC<{ src: string; audioAnalysisSrc?: string }> = ({ src, audioAnalysisSrc }) => {
  const audioRef = useRef<HTMLAudioElement>(null);
  const [playing, setPlaying] = useState(false);
  const [current, setCurrent] = useState(0);
  const [duration, setDuration] = useState(0);
  const [playError, setPlayError] = useState(false);
  const [waveform, setWaveform] = useState<number[]>([]);
  const muted = 'text-slate-600';
  useEffect(() => {
    let active = true;
    setWaveform([]);
    setDuration(0);
    setCurrent(0);
    void extractAudioWaveform(audioAnalysisSrc || src).then((result) => {
      if (!active) return;
      setWaveform(result.samples);
      if (Number.isFinite(result.duration) && result.duration > 0) setDuration(result.duration);
    }).catch(() => undefined);
    return () => { active = false; };
  }, [src, audioAnalysisSrc]);
  return <div className="flex w-full min-w-0 max-w-[340px] items-center gap-2.5 rounded-2xl bg-white px-2.5 py-2" onClick={(event) => event.stopPropagation()}>
    <audio ref={audioRef} src={src} preload="metadata" className="hidden" onLoadedMetadata={(event) => { if (Number.isFinite(event.currentTarget.duration)) setDuration(event.currentTarget.duration); setPlayError(false); }} onDurationChange={(event) => { if (Number.isFinite(event.currentTarget.duration)) setDuration(event.currentTarget.duration); }} onError={() => { setPlaying(false); setPlayError(true); }} onTimeUpdate={(event) => { setCurrent(event.currentTarget.currentTime); if (Number.isFinite(event.currentTarget.duration)) setDuration(event.currentTarget.duration); }} onPlay={() => { setPlayError(false); setPlaying(true); }} onPause={() => setPlaying(false)} onEnded={() => { setPlaying(false); setCurrent(0); if (audioRef.current) audioRef.current.currentTime = 0; }} />
    <button type="button" onClick={async () => { const audio = audioRef.current; if (!audio) return; if (!audio.paused) { audio.pause(); return; } setPlayError(false); try { await audio.play(); } catch (error) { if (error instanceof DOMException && error.name === 'AbortError') return; setPlaying(false); setPlayError(true); } }} aria-label={playing ? 'Pause voice message' : 'Play voice message'} className="flex h-10 w-10 shrink-0 items-center justify-center rounded-full bg-[var(--primary-color,#0f2f57)] text-white shadow-sm focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[var(--primary-medium,#3c5a82)] focus-visible:ring-offset-2">{playing ? <Pause size={17} /> : <Play size={17} />}</button>
    <div className="min-w-0 flex-1"><div className="relative flex h-9 items-center"><RecordedAudioVisualizer waveform={waveform} progress={duration ? current / duration : 0} /><input type="range" min={0} max={duration || 1} step={0.01} value={current} onChange={(event) => { const value = Number(event.target.value); setCurrent(value); if (audioRef.current) audioRef.current.currentTime = value; }} aria-label="Seek voice message" className="absolute inset-0 h-full w-full cursor-pointer opacity-0" /></div><div className={`mt-0.5 flex justify-between text-[10px] tabular-nums ${muted}`}><span>{clockLabel(current)}</span><span>{clockLabel(duration, true)}</span></div>{playError && <a href={src} target="_blank" rel="noreferrer" className={`mt-1 block text-[10px] underline ${muted}`}>Audio could not play · Open voice message</a>}</div>
  </div>;
};
function templateFields(template?: InboxTemplate) {
  const result: Array<{ key: string; componentIndex: number; componentType: string; placeholder: string }> = [];
  (template?.components || []).forEach((component, componentIndex) => {
    const componentType = String(component?.type || '').toLowerCase();
    const values = Array.from(new Set(Array.from(String(component?.text || '').matchAll(/\{\{(\d+)\}\}/g), (match) => match[1]))).sort((a, b) => Number(a) - Number(b));
    values.forEach((placeholder) => result.push({ key: `${componentIndex}:${placeholder}`, componentIndex, componentType, placeholder }));
  });
  return result;
}

const Inbox: React.FC = () => {
  const { hasCapability } = useCapabilities();
  const { user: currentUser } = useAuth();
  const queryClient = useQueryClient();
  const [searchParams, setSearchParams] = useSearchParams();
  const canMessenger = hasCapability('shared_inbox');
  const canWhatsApp = canMessenger;
  const [channelFilter, setChannelFilter] = useState<'all' | Channel>('all');
  const [unreadOnly, setUnreadOnly] = useState(false);
  const [handoffOnly, setHandoffOnly] = useState(false);
  const [search, setSearch] = useState('');
  const [selected, setSelected] = useState<InboxContact | null>(null);
  const [infoPanelOpen, setInfoPanelOpen] = useState(false);
  const [debugEntries, setDebugEntries] = useState<AgentDebugEntry[]>([]);
  const [debugLoading, setDebugLoading] = useState(false);
  const [debugError, setDebugError] = useState('');
  const [conversationId, setConversationId] = useState<string | null>(null);
  const [handoffActive, setHandoffActive] = useState(false);
  const [aiControlLoading, setAiControlLoading] = useState(false);
  const [aiControlError, setAiControlError] = useState('');
  const [clearHistoryLoading, setClearHistoryLoading] = useState(false);
  const [clearHistoryError, setClearHistoryError] = useState('');
  const [clearHistorySuccess, setClearHistorySuccess] = useState('');
  const debugLoadVersionRef = useRef(0);
  const [conversationProfile, setConversationProfile] = useState<ConversationProfilePayload | null>(null);
  const [profileLoading, setProfileLoading] = useState(false);
  const [profileError, setProfileError] = useState('');
  const [profileSaving, setProfileSaving] = useState(false);
  const [profileSaveError, setProfileSaveError] = useState('');
  const [customerOrders, setCustomerOrders] = useState<InboxOrder[]>([]);
  const profileSavingRef = useRef(profileSaving);
  profileSavingRef.current = profileSaving;
  const [draft, setDraft] = useState('');
  const [optimisticMessages, setOptimisticMessages] = useState<PendingInboxMessage[]>([]);
  const [reactionOverrides, setReactionOverrides] = useState<Record<string, string>>({});
  const [visualViewportHeight, setVisualViewportHeight] = useState<number | null>(null);
  const [messageTooltip, setMessageTooltip] = useState<MessageTooltipInfo | null>(null);
  const [messageTooltipPosition, setMessageTooltipPosition] = useState<MessageTooltipPosition | null>(null);
  const [messageTooltipVisible, setMessageTooltipVisible] = useState(false);
  const [attachments, setAttachments] = useState<QueuedAttachment[]>([]);
  const [recording, setRecording] = useState(false);
  const [voicePreview, setVoicePreview] = useState<QueuedAttachment | null>(null);
  const [voicePlaying, setVoicePlaying] = useState(false);
  const [voiceProgress, setVoiceProgress] = useState(0);
  const [voiceDuration, setVoiceDuration] = useState(0);
  const [activeReactionMessage, setActiveReactionMessage] = useState<string | null>(null);
  const [reactionPickerMessage, setReactionPickerMessage] = useState<string | null>(null);
  const [mobileReactionMessage, setMobileReactionMessage] = useState<InboxMessage | null>(null);
  const [mobileTimeMessage, setMobileTimeMessage] = useState<string | null>(null);
  const [replyTarget, setReplyTarget] = useState<InboxMessage | null>(null);
  const [draggedMessageId, setDraggedMessageId] = useState<string | null>(null);
  const [dragOffset, setDragOffset] = useState(0);
  const [imagePreview, setImagePreview] = useState<{ url: string; alt: string } | null>(null);
  const [imageZoom, setImageZoom] = useState(1);
  const [loadingOlderMessages, setLoadingOlderMessages] = useState(false);
  const [sendError, setSendError] = useState('');
  const [templatesOpen, setTemplatesOpen] = useState(false);
  const [templateSelection, setTemplateSelection] = useState('');
  const [templateValues, setTemplateValues] = useState<Record<string, string>>({});

  useEffect(() => {
    if (!selected) {
      setConversationProfile(null);
      setProfileError('');
      setCustomerOrders([]);
      return;
    }
    if (selected.channel === 'instagram') {
      setConversationProfile(null);
      setProfileError('Instagram customer profiles are not synced with the AI workspace yet.');
      setProfileLoading(false);
      return;
    }
    let active = true;
    const externalContactId = selected.channel === 'messenger'
      ? (selected.contact as MessengerContact).psid
      : (selected.contact as WhatsAppContact).waId;
    setProfileLoading(true);
    setProfileError('');
    void fetchConversationProfile(selected.channel, externalContactId)
      .then((payload) => { if (active) setConversationProfile(payload); })
      .catch((error) => { if (active) setProfileError(error instanceof Error ? error.message : 'Could not load customer profile.'); })
      .finally(() => { if (active) setProfileLoading(false); });
    return () => { active = false; };
  }, [selected]);

  const handleSaveProfile = async (input: Partial<ConversationProfile>): Promise<boolean> => {
    if (!selected || selected.channel === 'instagram') return false;
    const externalContactId = selected.channel === 'messenger'
      ? (selected.contact as MessengerContact).psid
      : (selected.contact as WhatsAppContact).waId;
    setProfileSaving(true);
    setProfileSaveError('');
    try {
      const payload = await updateConversationProfile(selected.channel, externalContactId, input);
      setConversationProfile(payload);
      return true;
    } catch (error) {
      setProfileSaveError(error instanceof Error ? error.message : 'Could not save customer profile.');
      return false;
    } finally {
      setProfileSaving(false);
    }
  };

  useEffect(() => {
    if (!selected) {
      setDebugEntries([]);
      setDebugError('');
      setConversationId(null);
      setHandoffActive(false);
      setCustomerOrders([]);
      return;
    }
    setDebugEntries([]);
    setDebugError('');
    setConversationId(null);
    setHandoffActive(Boolean(selected.contact.handoff));
    setAiControlError('');
    setClearHistoryError('');
    setClearHistorySuccess('');
    if (selected.channel === 'instagram') {
      setDebugError('AI controls are not synced with Instagram conversations yet.');
      setDebugLoading(false);
      setInfoPanelOpen(false);
      setCustomerOrders([]);
      return;
    }
    let active = true;
    const externalContactId = selected.channel === 'messenger'
      ? (selected.contact as MessengerContact).psid
      : (selected.contact as WhatsAppContact).waId;
    const load = async () => {
      const requestVersion = ++debugLoadVersionRef.current;
      setDebugLoading(true);
      try {
        const payload = await fetchAgentDebug(selected.channel, externalContactId);
        if (active && requestVersion === debugLoadVersionRef.current) {
          setDebugEntries(payload.entries);
          setDebugError('');
        }
      } catch (error) {
        if (active && requestVersion === debugLoadVersionRef.current) {
          setDebugError(error instanceof Error ? error.message : 'Could not load agent debug log.');
        }
      }
      try {
        const controlState = await fetchConversationControlState(selected.channel, externalContactId);
        if (active && requestVersion === debugLoadVersionRef.current) {
          setConversationId(controlState.conversationId);
          setHandoffActive(controlState.handoff);
          setAiControlError('');
        }
      } catch (error) {
        if (active && requestVersion === debugLoadVersionRef.current) {
          setConversationId(null);
          setAiControlError(error instanceof Error ? error.message : 'Could not load conversation control state.');
        }
      } finally {
        if (active && requestVersion === debugLoadVersionRef.current) setDebugLoading(false);
      }
      // Live sidebar data: order statuses and profile notes refresh on the same
      // cadence. A failed poll keeps the last known values instead of erroring.
      try {
        const orders = await fetchInboxOrders(selected.channel, externalContactId);
        if (active && requestVersion === debugLoadVersionRef.current) setCustomerOrders(orders);
      } catch (error) {
        // Keep the last known orders, but leave a trace: a silent catch here
        // hid an SQL error that made the sidebar show "no orders" forever.
        console.warn('Customer orders refresh failed:', error);
      }
      if (!profileSavingRef.current) {
        try {
          const profilePayload = await fetchConversationProfile(selected.channel, externalContactId);
          if (active && requestVersion === debugLoadVersionRef.current && !profileSavingRef.current) setConversationProfile(profilePayload);
        } catch { /* keep the last loaded profile */ }
      }
    };
    setCustomerOrders([]);
    void load();
    const timer = window.setInterval(() => void load(), 5000);
    return () => {
      active = false;
      window.clearInterval(timer);
    };
  }, [selected]);
  const [newChatOpen, setNewChatOpen] = useState(false);
  const [newChatPhone, setNewChatPhone] = useState('');
  const [newChatName, setNewChatName] = useState('');
  const fileRef = useRef<HTMLInputElement>(null);
  const imageFileRef = useRef<HTMLInputElement>(null);
  const composerInputRef = useRef<HTMLTextAreaElement>(null);
  const composerContainerRef = useRef<HTMLDivElement>(null);
  const recorderRef = useRef<MediaRecorder | null>(null);
  const audioContextRef = useRef<AudioContext | null>(null);
  const spectrumFrameRef = useRef<number>(0);
  const spectrumCanvasRef = useRef<HTMLCanvasElement>(null);
  const recordedSpectrumRef = useRef<number[]>([]);
  const lastSpectrumSampleRef = useRef(0);
  const voiceAudioRef = useRef<HTMLAudioElement>(null);
  const longPressTimerRef = useRef<number | null>(null);
  const longPressedRef = useRef(false);
  const messageTooltipTimerRef = useRef<number | null>(null);
  const messageTooltipRef = useRef<HTMLDivElement>(null);
  const lastSeenInboundRef = useRef<string | null>(null);
  const dragDistanceRef = useRef(0);
  const dragStartRef = useRef<{ id: string; x: number; outgoing: boolean; imagePreview: boolean } | null>(null);
  const preventClickAfterReplyDragRef = useRef(false);
  const scrollRef = useRef<HTMLDivElement>(null);
  const messageFlowRef = useRef<HTMLDivElement>(null);
  const stickToBottomRef = useRef(true);
  const initialScrollPendingRef = useRef(false);
  const initialScrollFramesRef = useRef<number[]>([]);
  const typingStopTimerRef = useRef<number | null>(null);
  const typingRefreshTimerRef = useRef<number | null>(null);
  const typingKeyRef = useRef<string | null>(null);
  const sentBlobUrlsRef = useRef<Set<string>>(new Set());
  const inboxRootRef = useRef<HTMLDivElement>(null);
  const viewportFrameRef = useRef<number>(0);
  const viewportBaseHeightRef = useRef(0);
  const olderLoadLockRef = useRef(false);
  const prependAnchorRef = useRef<{ messageId: string; top: number } | null>(null);
  const activeConversationKeyRef = useRef<string | null>(null);
  const selectedRef = useRef<InboxContact | null>(selected);
  const pendingSelectionKeyRef = useRef<string | null>(null);
  const prefetchedConversationVersionRef = useRef(new Map<string, string>());
  const prefetchingConversationKeysRef = useRef(new Set<string>());
  const profileRefreshStartedRef = useRef(new Set<string>());
  selectedRef.current = selected;
  const initialScrollConversationRef = useRef<string | null>(null);
  const composerExpanded = draft.length > 0;
  const inboxFilter = handoffOnly ? 'handoff' : unreadOnly ? 'unread' : 'all';
  const messengerChannel = channelFilter === 'all' ? 'all' : channelFilter === 'instagram' ? 'instagram' : 'messenger';
  const messengerQuery = useMessengerContacts({ search, filter: inboxFilter, channel: messengerChannel, page: 1, pageSize: PAGE_SIZE }, canMessenger && channelFilter !== 'whatsapp');
  const canInstagram = canMessenger;
  const whatsappQuery = useWhatsAppContacts({ search, filter: inboxFilter, page: 1, pageSize: PAGE_SIZE }, canWhatsApp && (channelFilter === 'all' || channelFilter === 'whatsapp'));
  const messengerMessages = useMessengerMessages(isMetaChannel(selected?.channel) ? selected.contact.id : null, isMetaChannel(selected?.channel));
  const whatsappMessages = useWhatsAppMessages(selected?.channel === 'whatsapp' ? selected.contact.id : null, selected?.channel === 'whatsapp');
  const markMessengerRead = useMarkMessengerConversationRead();
  const markWhatsAppRead = useMarkWhatsAppConversationRead();
  const sendMessenger = useSendMessengerMessage();
  const sendMessengerMedia = useSendMessengerMediaMessage();
  const sendMessengerReaction = useSendMessengerReaction();
  const sendWhatsApp = useSendWhatsAppMessage();
  const sendWhatsAppMedia = useSendWhatsAppMediaMessage();
  const sendWhatsAppReaction = useSendWhatsAppReaction();
  const sendWhatsAppTemplate = useSendWhatsAppTemplate();
  const sendMessengerTyping = useSendMessengerSenderAction();
  const sendWhatsAppTyping = useSendWhatsAppTypingIndicator();
  const createWhatsAppConversation = useCreateWhatsAppConversation();
  const templatesQuery = useWhatsAppTemplates(templatesOpen);
  const templates = (templatesQuery.data?.data || []) as InboxTemplate[];
  const activeTemplate = templates.find((template) => `${template.name}:${template.language}` === templateSelection);
  const activeTemplateFields = templateFields(activeTemplate);

  useEffect(() => {
    if (channelFilter === 'whatsapp') return;
    let cancelled = false;
    const incompleteContacts = (messengerQuery.data?.data || []).filter((contact) =>
      (!contact.name || contact.name === 'Messenger customer' || (contact.channel === 'instagram' && (contact.name === 'Instagram customer' || !contact.username)))
      && !profileRefreshStartedRef.current.has(contact.id));
    const refreshProfiles = async () => {
      let refreshed = false;
      for (const contact of incompleteContacts) {
        if (cancelled) return;
        profileRefreshStartedRef.current.add(contact.id);
        try {
          const refreshedContact = await refreshMessengerContactProfile(contact.id);
          const active = selectedRef.current;
          if (active?.contact.id === contact.id && active.channel === (contact.channel || 'messenger')) {
            setSelected({ channel: active.channel, contact: refreshedContact });
          }
          refreshed = true;
        } catch (error) {
          console.warn('[Inbox] Contact profile lookup failed', { contactId: contact.id, error });
        }
      }
      if (refreshed && !cancelled) await messengerQuery.refetch();
    };
    void refreshProfiles();
    return () => { cancelled = true; };
  }, [channelFilter, messengerQuery.data?.data, messengerQuery.refetch]);

  const handleAiControl = async (action: 'takeover' | 'release') => {
    if (!conversationId || aiControlLoading) return;
    setAiControlLoading(true);
    setAiControlError('');
    try {
      await setConversationAiControl(conversationId, action);
      setHandoffActive(action === 'takeover');
      void queryClient.invalidateQueries({ queryKey: ['messenger', 'contacts'] });
      void queryClient.invalidateQueries({ queryKey: ['whatsapp', 'contacts'] });
    } catch (error) {
      setAiControlError(error instanceof Error ? error.message : 'Could not update AI control for this conversation.');
    } finally {
      setAiControlLoading(false);
    }
  };
  const handleClearHistory = async (): Promise<boolean> => {
    if (!conversationId || clearHistoryLoading) return false;
    setClearHistoryLoading(true);
    setClearHistoryError('');
    setClearHistorySuccess('');
    try {
      await clearConversationAiContext(conversationId);
      debugLoadVersionRef.current++;
      setDebugEntries([]);
      setDebugLoading(false);
      setClearHistorySuccess('Conversation history and AI context cleared. Customer profile information was kept.');
      return true;
    } catch (error) {
      setClearHistoryError(error instanceof Error ? error.message : 'Could not clear conversation history and AI context.');
      return false;
    } finally {
      setClearHistoryLoading(false);
    }
  };

  const conversations = useMemo<InboxContact[]>(() => {
    const combined: InboxContact[] = [];
    if (channelFilter !== 'whatsapp' && canMessenger) (messengerQuery.data?.data || []).forEach((contact) => {
      const channel = contact.channel || 'messenger';
      combined.push({ channel, contact });
    });
    if (channelFilter !== 'instagram' && channelFilter !== 'messenger' && canWhatsApp) (whatsappQuery.data?.data || []).forEach((contact) => combined.push({ channel: 'whatsapp', contact }));
    return combined.sort((a, b) => new Date(b.contact.lastMessageAt || b.contact.createdAt || 0).getTime() - new Date(a.contact.lastMessageAt || a.contact.createdAt || 0).getTime());
  }, [messengerQuery.data, whatsappQuery.data, channelFilter, canMessenger, canWhatsApp]);

  const selectedConversationKey = selected ? `${selected.channel}:${selected.contact.id}` : null;
  useEffect(() => {
    const backgroundCandidates = conversations.filter(({ channel, contact }, index) => index < 8 || contact.unreadCount > 0);
    backgroundCandidates.forEach(({ channel, contact }) => {
      const conversationKey = `${channel}:${contact.id}`;
      if (conversationKey === selectedConversationKey) return;
      const messageVersion = String(contact.lastMessageAt || '');
      const queryKey = isMetaChannel(channel)
        ? ['messenger', 'messages', contact.id] as const
        : ['whatsapp', 'messages', contact.id] as const;
      const cached = queryClient.getQueryData<InboxMessagePage>(queryKey);
      const latestCachedTime = cached?.data.reduce((latest, message) => {
        const at = Date.parse(String(message.messageAt || message.createdAt || ''));
        return Number.isFinite(at) ? Math.max(latest, at) : latest;
      }, 0) || 0;
      const contactMessageTime = Date.parse(messageVersion);
      if (cached && (!Number.isFinite(contactMessageTime) || latestCachedTime >= contactMessageTime)) {
        prefetchedConversationVersionRef.current.set(conversationKey, messageVersion);
        return;
      }
      if (prefetchedConversationVersionRef.current.get(conversationKey) === messageVersion || prefetchingConversationKeysRef.current.has(conversationKey)) return;

      prefetchingConversationKeysRef.current.add(conversationKey);
      void queryClient.prefetchQuery({
        queryKey,
        queryFn: async ({ signal }) => {
          const cached = queryClient.getQueryData<InboxMessagePage>(queryKey);
          const response = isMetaChannel(channel)
            ? await fetchMessengerMessages(contact.id, cached?.cursor, { signal })
            : await fetchWhatsAppMessages(contact.id, cached?.cursor, { signal });
          if (!response.incremental || !cached) return response;
          const current = queryClient.getQueryData<InboxMessagePage>(queryKey) || cached;
          return {
            ...response,
            contact: response.contact || current.contact,
            data: mergePrefetchedMessages(current.data, response.data),
            hasOlder: current.hasOlder,
            olderCursor: current.olderCursor,
          };
        },
        staleTime: 0,
      }).then(() => {
        const latestCached = queryClient.getQueryData<InboxMessagePage>(queryKey);
        if (latestCached) prefetchedConversationVersionRef.current.set(conversationKey, String(latestCached.contact?.lastMessageAt || ''));
      }).catch(() => {}).finally(() => prefetchingConversationKeysRef.current.delete(conversationKey));
    });
  }, [conversations, queryClient, selectedConversationKey]);

  useEffect(() => {
    const contactId = searchParams.get('contactId');
    const channel = searchParams.get('channel') || '';
    const routeSelectionKey = `${channel}:${contactId || ''}`;
    if (pendingSelectionKeyRef.current && pendingSelectionKeyRef.current !== routeSelectionKey) return;
    if (pendingSelectionKeyRef.current === routeSelectionKey) pendingSelectionKeyRef.current = null;
    if (!contactId) {
      if (selectedRef.current) setSelected(null);
      return;
    }
    const match = conversations.find((conversation) => conversation.contact.id === contactId && (!channel || conversation.channel === channel));
    const current = selectedRef.current;
    if (match && (current?.contact.id !== match.contact.id || current.channel !== match.channel)) setSelected(match);
  }, [searchParams, conversations]);

  const messageQuery = isMetaChannel(selected?.channel) ? messengerMessages : whatsappMessages;
  const messages = useMemo<InboxMessage[]>(() => (Array.isArray(messageQuery.data?.data) ? messageQuery.data.data : [])
    .filter((message): message is InboxMessage => Boolean(message && typeof message === 'object')), [messageQuery.data?.data]);
  const baseMessages = useMemo(() => {
    const combined = new Map<string, InboxMessage>();
    messages.forEach((message) => combined.set(message.id, message));
    optimisticMessages.forEach((message) => {
      if (!combined.has(message.id)) combined.set(message.id, message);
    });
    return Array.from(combined.values());
  }, [messages, optimisticMessages]);
  const replyTargetQueryPrefix = ['inbox', 'reply-targets', selected?.channel ?? null, selected?.contact.id ?? null] as const;
  const getCachedReplyTargets = () => {
    const targets = new Map<string, InboxMessage>();
    queryClient.getQueriesData<InboxMessage[]>({ queryKey: replyTargetQueryPrefix }).forEach(([, data]) => {
      data?.forEach((message) => {
        const id = platformMessageId(message);
        if (id) targets.set(id, message);
      });
    });
    return Array.from(targets.values());
  };
  const cachedReplyTargets = getCachedReplyTargets();
  const replyReferenceMessages = useMemo(() => {
    const references = new Map<string, InboxMessage>();
    baseMessages.forEach((message) => references.set(message.id, message));
    cachedReplyTargets.forEach((message) => {
      if (!references.has(message.id)) references.set(message.id, message);
    });
    return Array.from(references.values());
  }, [baseMessages, cachedReplyTargets]);
  const replyReferenceIds = useMemo(
    () => Array.from(new Set(replyReferenceMessages.map(replyTargetId).filter((id): id is string => Boolean(id)))).sort(),
    [replyReferenceMessages],
  );
  const unloadedReplyIds = useMemo(() => {
    const loadedIds = new Set(replyReferenceMessages.map(platformMessageId).filter(Boolean));
    return replyReferenceIds.filter((id) => !loadedIds.has(id));
  }, [replyReferenceIds, replyReferenceMessages]);
  const replyTargetsQuery = useQuery<InboxMessage[]>({
    queryKey: [...replyTargetQueryPrefix, replyReferenceIds],
    queryFn: async ({ signal }) => {
      if (!selected) return [];
      const cached = getCachedReplyTargets();
      const cachedIds = new Set(cached.map(platformMessageId));
      const idsToLoad = unloadedReplyIds.filter((id) => !cachedIds.has(id));
      const batches: string[][] = [];
      for (let offset = 0; offset < idsToLoad.length; offset += 100) batches.push(idsToLoad.slice(offset, offset + 100));
      const fetched = (await Promise.all(batches.map((ids) => isMetaChannel(selected.channel)
        ? fetchMessengerMessagesByIds(selected.contact.id, ids, { signal })
        : fetchWhatsAppMessagesByIds(selected.contact.id, ids, { signal })))).flat();
      const merged = new Map<string, InboxMessage>();
      cached.forEach((message) => merged.set(message.id, message));
      fetched.forEach((message) => merged.set(message.id, message));
      return Array.from(merged.values());
    },
    enabled: Boolean(selected && unloadedReplyIds.length > 0),
    initialData: getCachedReplyTargets,
    initialDataUpdatedAt: 0,
    staleTime: 60_000,
  });
  const replyMessageByPlatformId = useMemo(() => {
    const messages = new Map<string, InboxMessage>();
    replyReferenceMessages.forEach((message) => {
      const id = platformMessageId(message);
      if (id) messages.set(id, message);
    });
    return messages;
  }, [replyReferenceMessages]);
  const visibleMessages = useMemo(() => {
    const combined = baseMessages.filter((message): message is InboxMessage => Boolean(message && typeof message === 'object'));
    const reactionEvents = selected?.channel === 'whatsapp' ? combined.filter((message) => message.type === 'reaction' && 'reactionTargetId' in message && message.reactionTargetId) as WhatsAppMessage[] : [];
    return combined.filter((message) => !(selected?.channel === 'whatsapp' && message.type === 'reaction')).map((message) => {
      if (selected?.channel !== 'whatsapp' || !('waMessageId' in message)) return message;
      let reactions: InboxReaction[] = Array.isArray(message.reactions) ? message.reactions.map((item) => ({ emoji: normalizedReaction(item.emoji), actor: item.actor === 'contact' ? 'contact' : 'page' })) : [];
      reactionEvents.filter((event) => event.reactionTargetId === message.waMessageId || event.reactionTargetId === message.id).forEach((event) => {
        const actor: InboxReaction['actor'] = event.direction === 'inbound' ? 'contact' : 'page';
        reactions = reactions.filter((item) => item.actor !== actor);
        if (event.reaction) reactions.push({ emoji: normalizedReaction(event.reaction), actor });
      });
      return { ...message, reactions } as InboxMessage;
    }).sort((left, right) => String(left.messageAt || left.createdAt || '').localeCompare(String(right.messageAt || right.createdAt || '')) || left.id.localeCompare(right.id));
  }, [baseMessages, selected?.channel]);
  const selectedContact = selected?.contact || null;
  const selectedPhoneNumber = selected?.channel === 'whatsapp'
    ? (selected.contact as WhatsAppContact).phoneNumber?.trim() || conversationProfile?.profile.phone?.trim() || ''
    : '';
  const selectedUsername = selected && selected.channel !== 'whatsapp'
    ? (selected.contact as MessengerContact).username?.trim() || ''
    : '';
  const selectedUsernameLabel = selectedUsername ? (selectedUsername.startsWith('@') ? selectedUsername : `@${selectedUsername}`) : '';
  const selectedCanReply = selected
    ? !isMetaChannel(selected.channel) || (selected.contact as MessengerContact).canReply
    : false;
  activeConversationKeyRef.current = selected ? `${selected.channel}:${selected.contact.id}` : null;
  const lastOutboundMessage = useMemo(() => [...visibleMessages].reverse().find((message) => message.direction === 'outbound') || null, [visibleMessages]);
  const readReceiptMessageId = useMemo(() => {
    let readOutboundIndex = -1;
    let latestOutboundIndex = -1;
    let latestInboundIndex = -1;
    visibleMessages.forEach((message, index) => {
      if (message.direction === 'outbound') {
        latestOutboundIndex = index;
        if (message.status === 'read') readOutboundIndex = index;
      } else latestInboundIndex = index;
    });
    if (readOutboundIndex < 0) return null;
    const markerIndex = latestInboundIndex > latestOutboundIndex ? latestInboundIndex : readOutboundIndex;
    return visibleMessages[markerIndex]?.id || null;
  }, [visibleMessages]);
  const reactionsFor = (message: InboxMessage): InboxReaction[] => {
    const base = 'reactions' in message && Array.isArray(message.reactions) ? message.reactions.map((reaction) => ({ emoji: normalizedReaction(reaction.emoji), actor: reaction.actor === 'contact' ? 'contact' as const : 'page' as const })) : [];
    if (Object.prototype.hasOwnProperty.call(reactionOverrides, message.id)) {
      const ownReaction = normalizedReaction(reactionOverrides[message.id]);
      const reactions = base.filter((reaction) => reaction.actor !== 'page');
      if (ownReaction) reactions.push({ emoji: ownReaction, actor: 'page' });
      return reactions;
    }
    if (base.length > 0) return base;
    const legacy = 'reaction' in message ? normalizedReaction(message.reaction) : '';
    if (!legacy) return [];
    const actor = 'reactionActor' in message && message.reactionActor === 'contact' ? 'contact' : 'page';
    return [{ emoji: legacy, actor }];
  };
  const mobileSelectedReaction = mobileReactionMessage ? reactionsFor(mobileReactionMessage).find((reaction) => reaction.actor === 'page')?.emoji || '' : '';
  const selectedId = selected?.contact.id;
  const messengerEnabled = canMessenger && channelFilter !== 'whatsapp';
  const whatsappEnabled = canWhatsApp && (channelFilter === 'all' || channelFilter === 'whatsapp');
  const listPending = ((messengerEnabled && messengerQuery.isPending) || (whatsappEnabled && whatsappQuery.isPending));
  const listError = (!messengerEnabled || messengerQuery.isError) && (!whatsappEnabled || whatsappQuery.isError);
  const refreshing = messengerQuery.isFetching || whatsappQuery.isFetching;
  const unreadConversationsCount = conversations.filter(({ contact }) => contact.unreadCount > 0).length;
  const handoffConversationsCount = conversations.filter(({ contact }) => contact.handoff).length;
  const loadOlderMessages = async (): Promise<boolean> => {
    if (!selected || olderLoadLockRef.current) return false;
    const queryKey = isMetaChannel(selected.channel)
      ? ['messenger', 'messages', selected.contact.id] as const
      : ['whatsapp', 'messages', selected.contact.id] as const;
    const cached = queryClient.getQueryData<InboxMessagePage>(queryKey);
    const cursor = cached?.olderCursor;
    const scroll = scrollRef.current;
    if (!cached?.hasOlder || !cursor?.messageAt || !cursor.id || !scroll) return false;
    olderLoadLockRef.current = true;
    setLoadingOlderMessages(true);
    const conversationKey = `${selected.channel}:${selected.contact.id}`;
    try {
      const older = isMetaChannel(selected.channel)
        ? await fetchMessengerMessages(selected.contact.id, { beforeMessageAt: cursor.messageAt, beforeId: cursor.id })
        : await fetchWhatsAppMessages(selected.contact.id, { beforeMessageAt: cursor.messageAt, beforeId: cursor.id });
      const loadedMessages = older.data.length > 0;
      if (loadedMessages && activeConversationKeyRef.current === conversationKey) {
        const scrollRect = scroll.getBoundingClientRect();
        const visibleNode = Array.from(scroll.querySelectorAll<HTMLElement>('[data-inbox-message-id]'))
          .find((node) => node.getBoundingClientRect().bottom > scrollRect.top);
        prependAnchorRef.current = visibleNode
          ? { messageId: visibleNode.dataset.inboxMessageId || '', top: visibleNode.getBoundingClientRect().top }
          : null;
      }
      queryClient.setQueryData<InboxMessagePage>(queryKey, (current) => {
        if (!current) return current;
        const combined = new Map(current.data.map((message) => [message.id, message]));
        older.data.forEach((message) => combined.set(message.id, message));
        const data = Array.from(combined.values()).sort((left, right) => String(left.messageAt || left.createdAt || '').localeCompare(String(right.messageAt || right.createdAt || '')) || left.id.localeCompare(right.id));
        return { ...current, data, hasOlder: older.hasOlder ?? false, olderCursor: older.olderCursor ?? null };
      });
      return loadedMessages;
    } catch (error) {
      prependAnchorRef.current = null;
      console.warn('Could not load older inbox messages:', error);
      return false;
    } finally {
      olderLoadLockRef.current = false;
      setLoadingOlderMessages(false);
    }
  };

  const stopTyping = () => {
    if (typingStopTimerRef.current !== null) window.clearTimeout(typingStopTimerRef.current);
    if (typingRefreshTimerRef.current !== null) window.clearInterval(typingRefreshTimerRef.current);
    typingStopTimerRef.current = null;
    typingRefreshTimerRef.current = null;
    const key = typingKeyRef.current;
    typingKeyRef.current = null;
    if (key?.startsWith('messenger:')) {
      const contactId = key.slice('messenger:'.length);
      void sendMessengerTyping.mutateAsync({ contactId, senderAction: 'typing_off' }).catch((error) => console.warn('Messenger typing_off failed:', error));
    }
  };
  const startOrRefreshTyping = () => {
    if (!selected) return;
    if (selected.channel === 'instagram') return;
    const key = `${selected.channel}:${selected.contact.id}`;
    if (typingKeyRef.current !== key) {
      stopTyping();
      typingKeyRef.current = key;
      const sendOn = () => selected.channel === 'messenger'
        ? sendMessengerTyping.mutateAsync({ contactId: selected.contact.id, senderAction: 'typing_on' })
        : sendWhatsAppTyping.mutateAsync({ contactId: selected.contact.id });
      void sendOn().catch((error) => console.warn(`${selected.channel} typing indicator failed:`, error));
      typingRefreshTimerRef.current = window.setInterval(() => { void sendOn().catch((error) => console.warn(`${selected.channel} typing indicator refresh failed:`, error)); }, selected.channel === 'messenger' ? 10000 : 15000);
    }
    if (typingStopTimerRef.current !== null) window.clearTimeout(typingStopTimerRef.current);
    typingStopTimerRef.current = window.setTimeout(stopTyping, 4000);
  };
  useEffect(() => () => stopTyping(), [selected?.channel, selected?.contact.id]);

  useEffect(() => {
    const latestInbound = [...visibleMessages].reverse().find((message) => message.direction === 'inbound');
    if (!selected || !latestInbound || lastSeenInboundRef.current === `${selected.channel}:${selected.contact.id}:${latestInbound.id}`) return;
    lastSeenInboundRef.current = `${selected.channel}:${selected.contact.id}:${latestInbound.id}`;
    if (isMetaChannel(selected.channel)) markMessengerRead.mutate(selected.contact.id);
    else markWhatsAppRead.mutate(selected.contact.id);
  }, [selected?.channel, selected?.contact.id, visibleMessages]);
  useLayoutEffect(() => {
    const anchor = prependAnchorRef.current;
    const scroll = scrollRef.current;
    if (!anchor || !scroll) return;
    const node = Array.from(scroll.querySelectorAll<HTMLElement>('[data-inbox-message-id]'))
      .find((candidate) => candidate.dataset.inboxMessageId === anchor.messageId);
    if (node) scroll.scrollTop += node.getBoundingClientRect().top - anchor.top;
    prependAnchorRef.current = null;
  }, [visibleMessages.length]);
  useLayoutEffect(() => {
    if (prependAnchorRef.current) return;
    const scroll = scrollRef.current;
    if (scroll && stickToBottomRef.current) scroll.scrollTop = scroll.scrollHeight;
  }, [visibleMessages.length]);
  useLayoutEffect(() => {
    if (!selected) { initialScrollConversationRef.current = null; prependAnchorRef.current = null; return; }
    if (messageQuery.isPending) return;
    const conversationKey = `${selected.channel}:${selected.contact.id}`;
    if (initialScrollConversationRef.current !== conversationKey) {
      initialScrollConversationRef.current = conversationKey;
      const queryKey = isMetaChannel(selected.channel)
        ? ['messenger', 'messages', selected.contact.id] as const
        : ['whatsapp', 'messages', selected.contact.id] as const;
      queryClient.setQueryData<InboxMessagePage>(queryKey, (current) => {
        if (!current || current.data.length <= 15) return current;
        const data = current.data.slice(-15);
        const oldest = data[0];
        return {
          ...current,
          data,
          hasOlder: true,
          olderCursor: { messageAt: String(oldest.messageAt || oldest.createdAt || ''), id: oldest.id },
        };
      });
      prependAnchorRef.current = null;
      initialScrollPendingRef.current = true;
      stickToBottomRef.current = true;
      initialScrollFramesRef.current.forEach((frame) => cancelAnimationFrame(frame));
      const first = requestAnimationFrame(() => {
        const scroll = scrollRef.current;
        if (scroll) scroll.scrollTop = scroll.scrollHeight;
        const second = requestAnimationFrame(() => {
          const currentScroll = scrollRef.current;
          if (currentScroll) currentScroll.scrollTop = currentScroll.scrollHeight;
          stickToBottomRef.current = true;
          initialScrollPendingRef.current = false;
          initialScrollFramesRef.current = [];
        });
        initialScrollFramesRef.current = [second];
      });
      initialScrollFramesRef.current = [first];
      return () => initialScrollFramesRef.current.forEach((frame) => cancelAnimationFrame(frame));
    }
    if (stickToBottomRef.current && scrollRef.current) scrollRef.current.scrollTop = scrollRef.current.scrollHeight;
  }, [selected?.channel, selectedId, messageQuery.isPending, visibleMessages[visibleMessages.length - 1]?.id]);
  useLayoutEffect(() => {
    const scroll = scrollRef.current;
    if (scroll && stickToBottomRef.current) scroll.scrollTop = scroll.scrollHeight;
  }, [reactionOverrides, mobileTimeMessage]);
  useEffect(() => {
    const flow = messageFlowRef.current;
    const scroll = scrollRef.current;
    if (!flow || !scroll || typeof ResizeObserver === 'undefined') return;
    const observer = new ResizeObserver(() => {
      if (initialScrollPendingRef.current || stickToBottomRef.current) scroll.scrollTop = scroll.scrollHeight;
    });
    observer.observe(flow);
    return () => observer.disconnect();
  }, [selected?.channel, selectedId, messageQuery.isPending]);
  useEffect(() => {
    sentBlobUrlsRef.current.forEach((url) => URL.revokeObjectURL(url));
    sentBlobUrlsRef.current.clear();
    if (messageTooltipTimerRef.current !== null) window.clearTimeout(messageTooltipTimerRef.current);
    messageTooltipTimerRef.current = null;
    setMessageTooltip(null);
    setMessageTooltipPosition(null);
    setMessageTooltipVisible(false);
    setActiveReactionMessage(null);
    setReactionPickerMessage(null);
    setMobileReactionMessage(null);
    setMobileTimeMessage(null);
    setReplyTarget(null);
    setVoicePreview(null);
    setOptimisticMessages([]);
    setReactionOverrides({});
    lastSeenInboundRef.current = null;
  }, [selected?.channel, selectedId]);
  useEffect(() => {
    const updateViewportHeight = () => {
      const viewportHeight = Math.round(window.visualViewport?.height ?? window.innerHeight);
      if (window.innerWidth >= 1024) {
        viewportBaseHeightRef.current = viewportHeight;
        setVisualViewportHeight(null);
        return;
      }
      if (viewportBaseHeightRef.current === 0) viewportBaseHeightRef.current = viewportHeight;
      const composerFocused = document.activeElement === composerInputRef.current;
      const keyboardOpen = composerFocused && viewportBaseHeightRef.current - viewportHeight > 120;
      if (!composerFocused) viewportBaseHeightRef.current = viewportHeight;
      const rootTop = Math.max(0, inboxRootRef.current?.getBoundingClientRect().top ?? 0);
      const availableHeight = Math.max(0, Math.round(viewportHeight - rootTop));
      setVisualViewportHeight(keyboardOpen ? availableHeight : null);
    };
    const scheduleUpdate = () => { cancelAnimationFrame(viewportFrameRef.current); viewportFrameRef.current = requestAnimationFrame(updateViewportHeight); };
    scheduleUpdate();
    window.visualViewport?.addEventListener('resize', scheduleUpdate);
    window.addEventListener('resize', scheduleUpdate);
    document.addEventListener('focusin', scheduleUpdate);
    document.addEventListener('focusout', scheduleUpdate);
    return () => { cancelAnimationFrame(viewportFrameRef.current); window.visualViewport?.removeEventListener('resize', scheduleUpdate); window.removeEventListener('resize', scheduleUpdate); document.removeEventListener('focusin', scheduleUpdate); document.removeEventListener('focusout', scheduleUpdate); };
  }, []);
  useEffect(() => { if (messages.length) setOptimisticMessages((current) => current.filter((local) => !messages.some((server) => server.id === local.id))); }, [messages]);
  useEffect(() => { const onKeyDown = (event: KeyboardEvent) => { if (event.key === 'Escape') { setImagePreview(null); setMobileReactionMessage(null); setReactionPickerMessage(null); } }; window.addEventListener('keydown', onKeyDown); return () => { window.removeEventListener('keydown', onKeyDown); if (longPressTimerRef.current) window.clearTimeout(longPressTimerRef.current); if (messageTooltipTimerRef.current !== null) window.clearTimeout(messageTooltipTimerRef.current); }; }, []);

  const addOptimisticMessage = (text: string, item?: QueuedAttachment) => {
    if (!selected) return '';
    const id = `pending-${crypto.randomUUID()}`;
    const type = item ? (item.asDocument ? 'file' : item.file.type.startsWith('image/') ? 'image' : item.file.type.startsWith('audio/') ? 'audio' : item.file.type.startsWith('video/') ? 'video' : 'file') : 'text';
    const common = { id, direction: 'outbound', type, text, status: 'sending', messageAt: new Date().toISOString(), createdAt: new Date().toISOString(), createdBy: currentUser?.id || null, createdByName: currentUser?.name || 'You', reaction: '', errorMessage: '', fileName: item?.file.name || '', mimeType: item?.file.type || '', fileSize: item?.file.size || 0, isDocument: item?.asDocument || false };
    const optimistic = selected.channel === 'whatsapp'
      ? { ...common, waMessageId: id, contactId: selected.contact.id, caption: '', mediaId: '', mediaUrl: item?.previewUrl || '' } as unknown as InboxMessage
      : { ...common, mid: id, contactId: selected.contact.id, attachmentUrl: item?.previewUrl || '', attachmentId: '', attachments: [], replyToMid: '', reactionActor: '', quickReplies: [] } as unknown as InboxMessage;
    if (item) sentBlobUrlsRef.current.add(item.previewUrl);
    stickToBottomRef.current = true;
    setOptimisticMessages((current) => [...current, optimistic]);
    return id;
  };
  const settleOptimisticMessage = (id: string, result: InboxMessage) => setOptimisticMessages((current) => current.map((message) => message.id === id ? { ...result, status: result.status || 'sent' } as InboxMessage : message));
  const failOptimisticMessage = (id: string) => setOptimisticMessages((current) => current.map((message) => message.id === id ? { ...message, status: 'failed', errorMessage: 'The message could not be sent.' } as InboxMessage : message));

  const submitMessage = async () => {
    const text = draft.trim();
    const queued = voicePreview ? [...attachments, voicePreview] : attachments;
    if (!selected || (!text && queued.length === 0)) return;
    stopTyping();
    setSendError('');
    setDraft('');
    setAttachments((current) => current.filter((attachment) => !queued.some((item) => item.id === attachment.id)));
    if (voicePreview) setVoicePreview(null);
    stickToBottomRef.current = true;
    const submittedReplyTarget = replyTarget;
    setReplyTarget(null);
    const failures: string[] = [];
    if (text) {
      const pendingId = addOptimisticMessage(text);
      try {
        const sent = isMetaChannel(selected.channel)
          ? await sendMessenger.mutateAsync({ contactId: selected.contact.id, text, replyToMid: submittedReplyTarget && 'mid' in submittedReplyTarget ? submittedReplyTarget.mid || undefined : undefined })
          : await sendWhatsApp.mutateAsync({ contactId: selected.contact.id, text, replyToMessageId: submittedReplyTarget && 'waMessageId' in submittedReplyTarget ? submittedReplyTarget.waMessageId || undefined : undefined });
        settleOptimisticMessage(pendingId, sent as InboxMessage);
      } catch (error) {
        failOptimisticMessage(pendingId);
        failures.push(errorText(error));
      }
    }
    for (const item of queued) {
      const pendingId = addOptimisticMessage('', item);
      try {
        const dataUrl = await new Promise<string>((resolve, reject) => { const reader = new FileReader(); reader.onload = () => resolve(String(reader.result || '')); reader.onerror = () => reject(reader.error); reader.readAsDataURL(item.file); });
        const sent = isMetaChannel(selected.channel)
          ? await sendMessengerMedia.mutateAsync({ contactId: selected.contact.id, dataUrl, fileName: item.file.name, mimeType: item.file.type || 'application/octet-stream', asDocument: item.asDocument, replyToMid: submittedReplyTarget && 'mid' in submittedReplyTarget ? submittedReplyTarget.mid || undefined : undefined })
          : await sendWhatsAppMedia.mutateAsync({ contactId: selected.contact.id, dataUrl, fileName: item.file.name, mimeType: item.file.type || 'application/octet-stream', asDocument: item.asDocument, replyToMessageId: submittedReplyTarget && 'waMessageId' in submittedReplyTarget ? submittedReplyTarget.waMessageId || undefined : undefined });
        const sentMessage = sent as InboxMessage;
        if (isMetaChannel(selected.channel) && item.voice && !(sentMessage as MessengerMessage).attachmentUrl) {
          const localAudioUrl = URL.createObjectURL(item.file);
          sentBlobUrlsRef.current.add(localAudioUrl);
          (sentMessage as MessengerMessage).attachmentUrl = localAudioUrl;
        }
        settleOptimisticMessage(pendingId, { ...sentMessage, fileSize: sentMessage.fileSize || item.file.size } as InboxMessage);
        URL.revokeObjectURL(item.previewUrl);
        sentBlobUrlsRef.current.delete(item.previewUrl);
        setAttachments((current) => current.filter((attachment) => attachment.id !== item.id));
      } catch (error) {
        failOptimisticMessage(pendingId);
        failures.push(`${item.file.name}: ${errorText(error)}`);
      }
    }
    if (failures.length) setSendError(failures.length === 1 ? failures[0] : `${failures.length} items failed to send. ${failures[0]}`);
  };
  const queueFiles = (files: FileList | null, asDocument = true) => {
    if (!files) return;
    const incoming = Array.from(files);
    const tooLarge = incoming.find((file) => file.size > 16 * 1024 * 1024);
    if (tooLarge) { setSendError('Each attachment must be 16 MB or smaller.'); return; }
    setSendError('');
    setAttachments((current) => [...current, ...incoming.map((file) => ({ id: crypto.randomUUID(), file, previewUrl: URL.createObjectURL(file), voice: false, asDocument }))]);
    if (fileRef.current) fileRef.current.value = '';
    if (imageFileRef.current) imageFileRef.current.value = '';
  };
  const resizeComposerInput = (input = composerInputRef.current) => {
    if (!input) return;
    // Reset before measuring so the scrollHeight reflects the current draft
    // and the field can shrink after a line is removed.
    input.style.height = 'auto';
    const contentHeight = input.scrollHeight;
    const nextHeight = Math.max(24, Math.min(contentHeight, 96));
    input.style.height = `${nextHeight}px`;
    input.style.overflowY = contentHeight > 96 ? 'auto' : 'hidden';
  };
  useLayoutEffect(() => { resizeComposerInput(); }, [draft, selectedId]);
  useLayoutEffect(() => {
    if (!messageTooltip) {
      setMessageTooltipPosition(null);
      return;
    }
    const updatePosition = () => {
      const bubble = document.getElementById(`inbox-message-${messageTooltip.messageId}`)?.querySelector<HTMLElement>('[data-message-bubble]');
      const tooltip = messageTooltipRef.current;
      if (!bubble || !tooltip || window.innerWidth < 1024) {
        setMessageTooltipPosition(null);
        return;
      }
      const bubbleRect = bubble.getBoundingClientRect();
      const tooltipRect = tooltip.getBoundingClientRect();
      const edgeGap = 8;
      let left = messageTooltip.outgoing
        ? bubbleRect.right + edgeGap
        : bubbleRect.left - tooltipRect.width - edgeGap;
      left = Math.max(edgeGap, Math.min(left, window.innerWidth - tooltipRect.width - edgeGap));
      const top = Math.max(edgeGap, Math.min(
        bubbleRect.top + bubbleRect.height / 2 - tooltipRect.height / 2,
        window.innerHeight - tooltipRect.height - edgeGap,
      ));
      setMessageTooltipPosition((current) => current?.left === left && current.top === top ? current : { left, top });
    };
    updatePosition();
    const scroll = scrollRef.current;
    scroll?.addEventListener('scroll', updatePosition, { passive: true });
    window.addEventListener('resize', updatePosition);
    return () => {
      scroll?.removeEventListener('scroll', updatePosition);
      window.removeEventListener('resize', updatePosition);
    };
  }, [messageTooltip]);
  useEffect(() => {
    if (!messageTooltip) {
      setMessageTooltipVisible(false);
      return;
    }
    setMessageTooltipVisible(false);
    const frame = window.requestAnimationFrame(() => setMessageTooltipVisible(true));
    return () => window.cancelAnimationFrame(frame);
  }, [messageTooltip]);
  const clearMessageTooltip = () => {
    if (messageTooltipTimerRef.current !== null) window.clearTimeout(messageTooltipTimerRef.current);
    messageTooltipTimerRef.current = null;
    setMessageTooltip(null);
    setMessageTooltipPosition(null);
    setMessageTooltipVisible(false);
  };
  const scheduleMessageTooltip = (message: InboxMessage, senderLabel: string, outgoing: boolean) => {
    if (!window.matchMedia('(min-width: 1024px)').matches) return;
    if (messageTooltipTimerRef.current !== null) window.clearTimeout(messageTooltipTimerRef.current);
    setMessageTooltip(null);
    setMessageTooltipPosition(null);
    messageTooltipTimerRef.current = window.setTimeout(() => {
      messageTooltipTimerRef.current = null;
      setMessageTooltip({
        messageId: message.id,
        messageAt: String(message.messageAt || message.createdAt || ''),
        senderLabel,
        outgoing,
      });
    }, MESSAGE_TOOLTIP_DELAY_MS);
  };
  const scrollToRepliedMessage = async (messageId: string) => {
    const nodeSelector = `[data-inbox-message-id="${CSS.escape(messageId)}"]`;
    let node = document.querySelector(nodeSelector);
    const conversationKey = activeConversationKeyRef.current;
    const queryKey = isMetaChannel(selected?.channel)
      ? ['messenger', 'messages', selected.contact.id] as const
      : selected?.channel === 'whatsapp'
        ? ['whatsapp', 'messages', selected.contact.id] as const
        : null;
    while (!node && conversationKey && queryKey && activeConversationKeyRef.current === conversationKey) {
      const current = queryClient.getQueryData<InboxMessagePage>(queryKey);
      if (!current?.hasOlder || olderLoadLockRef.current) break;
      const loaded = await loadOlderMessages();
      if (!loaded) break;
      await new Promise<void>((resolve) => requestAnimationFrame(() => requestAnimationFrame(() => resolve())));
      node = document.querySelector(nodeSelector);
    }
    if (!node) return;
    const bubble = node.querySelector('.inbox-message-body');
    const animateBubble = () => {
      if (bubble instanceof HTMLElement && !window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
        bubble.animate([{ transform: 'scale(1)' }, { transform: 'scale(1.055)', offset: 0.35 }, { transform: 'scale(1)' }], { duration: 700, easing: 'ease-in-out', fill: 'both' });
      }
    };
    const container = scrollRef.current;
    if (!container) {
      node.scrollIntoView({ behavior: 'smooth', block: 'center' });
      requestAnimationFrame(animateBubble);
      return;
    }
    const messageRect = node.getBoundingClientRect();
    const containerRect = container.getBoundingClientRect();
    const requiresScroll = Math.abs((messageRect.top + messageRect.height / 2) - (containerRect.top + containerRect.height / 2)) > 8;
    if (!requiresScroll) {
      node.scrollIntoView({ behavior: 'smooth', block: 'center' });
      requestAnimationFrame(animateBubble);
      return;
    }
    let idleTimer = 0;
    let fallbackTimer = 0;
    let finished = false;
    const finishAfterScroll = () => {
      if (finished) return;
      finished = true;
      window.clearTimeout(idleTimer);
      window.clearTimeout(fallbackTimer);
      container.removeEventListener('scroll', onScroll);
      container.removeEventListener('scrollend', finishAfterScroll);
      animateBubble();
    };
    const onScroll = () => {
      window.clearTimeout(idleTimer);
      idleTimer = window.setTimeout(finishAfterScroll, 140);
    };
    container.addEventListener('scroll', onScroll, { passive: true });
    container.addEventListener('scrollend', finishAfterScroll, { once: true });
    fallbackTimer = window.setTimeout(finishAfterScroll, 1800);
    node.scrollIntoView({ behavior: 'smooth', block: 'center' });
  };
  const startRecording = async () => {
    try {
      const stream = await navigator.mediaDevices.getUserMedia({ audio: true });
      const context = new AudioContext();
      const analyser = context.createAnalyser(); analyser.fftSize = 256;
      context.createMediaStreamSource(stream).connect(analyser);
      audioContextRef.current = context;
      const supportedTypes = selected?.channel === 'whatsapp'
        ? ['audio/ogg;codecs=opus', 'audio/mp4']
        : ['audio/ogg;codecs=opus', 'audio/mp4', 'audio/webm;codecs=opus'];
      const mimeType = supportedTypes.find((type) => MediaRecorder.isTypeSupported(type));
      if (selected?.channel === 'whatsapp' && !mimeType) {
        stream.getTracks().forEach((track) => track.stop());
        void context.close(); audioContextRef.current = null;
        throw new Error('This browser cannot record an audio format accepted by WhatsApp. Try a browser that supports OGG or MP4 audio.');
      }
      const recorder = new MediaRecorder(stream, mimeType ? { mimeType } : undefined);
      recorderRef.current = recorder;
      const chunks: BlobPart[] = [];
      recordedSpectrumRef.current = [];
      lastSpectrumSampleRef.current = 0;
      recorder.ondataavailable = (event) => { if (event.data.size) chunks.push(event.data); };
      recorder.onstop = () => {
        const mimeType = recorder.mimeType || 'audio/webm';
        const blob = new Blob(chunks, { type: mimeType });
        const waveform = recordedSpectrumRef.current;
        const finishRecording = async () => {
          try {
            let audioBlob = blob;
            let extension = mimeType.includes('ogg') ? 'ogg' : mimeType.includes('mp4') ? 'm4a' : 'webm';
            let outputType = mimeType.split(';', 1)[0].trim().toLowerCase() || 'audio/webm';
            if (isMetaChannel(selected?.channel)) {
              try {
                audioBlob = audioBufferToWav(await context.decodeAudioData(await blob.arrayBuffer()));
                extension = 'wav';
                outputType = 'audio/wav';
              } catch {
                // Keep the browser recording if WAV conversion is unavailable.
              }
            }
            const file = new File([audioBlob], `voice-message.${extension}`, { type: outputType });
            setVoicePreview({ id: crypto.randomUUID(), file, previewUrl: URL.createObjectURL(file), voice: true, asDocument: false, waveform });
          } catch {
            setSendError('The voice recording could not be prepared. Please record it again.');
          } finally {
            stream.getTracks().forEach((track) => track.stop());
            void context.close(); audioContextRef.current = null; setRecording(false);
          }
        };
        void finishRecording();
      };
      recorder.start(); setRecording(true);
      const draw = () => {
        const currentCanvas = spectrumCanvasRef.current;
        if (recorder.state !== 'recording') return;
        if (!currentCanvas) { spectrumFrameRef.current = requestAnimationFrame(draw); return; }
        const ctx = currentCanvas.getContext('2d'); if (!ctx) return;
        const samples = new Uint8Array(analyser.fftSize); analyser.getByteTimeDomainData(samples);
        const now = performance.now();
        if (now - lastSpectrumSampleRef.current >= 50) {
          lastSpectrumSampleRef.current = now;
          let energy = 0;
          for (const sample of samples) { const value = (sample - 128) / 128; energy += value * value; }
          recordedSpectrumRef.current.push(Math.min(1, Math.sqrt(energy / samples.length) * 4));
        }
        drawAudioBars(currentCanvas, recordedSpectrumRef.current.slice(-Math.floor(currentCanvas.width / 7)));
        spectrumFrameRef.current = requestAnimationFrame(draw);
      };
      spectrumFrameRef.current = requestAnimationFrame(draw);
    } catch (error) { setSendError(error instanceof Error ? error.message : 'Allow microphone access to record a voice message.'); }
  };
  const stopRecording = () => { if (recorderRef.current?.state === 'recording') recorderRef.current.stop(); cancelAnimationFrame(spectrumFrameRef.current); };
  const discardVoicePreview = () => { if (!voicePreview) return; voiceAudioRef.current?.pause(); URL.revokeObjectURL(voicePreview.previewUrl); setVoicePreview(null); setVoicePlaying(false); setVoiceProgress(0); setVoiceDuration(0); };
  const toggleVoicePlayback = () => { const audio = voiceAudioRef.current; if (!audio) return; if (audio.paused) void audio.play(); else audio.pause(); };
  const setReaction = async (message: InboxMessage, reaction: string) => {
    if (!selected || selected.channel === 'instagram') return;
    reaction = normalizedReaction(reaction);
    const previous = reactionsFor(message).find((item) => item.actor === 'page')?.emoji || '';
    setReactionOverrides((current) => ({ ...current, [message.id]: reaction }));
    try {
      if (selected.channel === 'messenger') await sendMessengerReaction.mutateAsync({ contactId: selected.contact.id, messageId: message.id, reaction });
      else await sendWhatsAppReaction.mutateAsync({ contactId: selected.contact.id, messageId: message.id, reaction });
    } catch (error) { setReactionOverrides((current) => ({ ...current, [message.id]: previous })); setSendError(errorText(error)); }
  };
  const submitTemplate = async () => {
    if (selected?.channel !== 'whatsapp' || !activeTemplate || activeTemplateFields.some((field) => !templateValues[field.key]?.trim())) return;
    const grouped = new Map<number, { type: string; parameters: Array<{ type: 'text'; text: string }> }>();
    activeTemplateFields.forEach((field) => {
      const component = grouped.get(field.componentIndex) || { type: field.componentType, parameters: [] };
      component.parameters.push({ type: 'text', text: templateValues[field.key].trim() });
      grouped.set(field.componentIndex, component);
    });
    setSendError('');
    try {
      await sendWhatsAppTemplate.mutateAsync({ contactId: selected.contact.id, templateName: activeTemplate.name, languageCode: activeTemplate.language, components: Array.from(grouped.values()) });
      setTemplatesOpen(false); setTemplateSelection(''); setTemplateValues({});
    } catch (error) { setSendError(errorText(error)); }
  };
  const startWhatsAppChat = async () => {
    const phoneNumber = newChatPhone.replace(/\D/g, '');
    if (!phoneNumber || createWhatsAppConversation.isPending) return;
    try {
      const contact = await createWhatsAppConversation.mutateAsync({ phoneNumber, name: newChatName.trim() || undefined });
      setSelected({ channel: 'whatsapp', contact }); setSearchParams({ channel: 'whatsapp', contactId: contact.id }); setDraft(''); setNewChatPhone(''); setNewChatName(''); setNewChatOpen(false);
    } catch (error) { setSendError(errorText(error)); setNewChatOpen(false); }
  };

  if (!canMessenger && !canWhatsApp) return <div className="flex h-full items-center justify-center p-8 text-center"><div><MessageCircle className="mx-auto text-gray-300" size={42} /><h2 className="mt-4 text-lg font-black text-gray-800">Inbox is unavailable</h2><p className="mt-2 text-sm text-gray-500">Enable a messaging channel to use the shared inbox.</p></div></div>;

  return <div ref={inboxRootRef} className="flex h-full min-h-0 flex-col overflow-hidden rounded-none border-0 bg-white shadow-none lg:flex-row lg:rounded-3xl lg:border lg:border-slate-200/90 lg:shadow-xs" style={visualViewportHeight !== null ? { height: `${visualViewportHeight}px`, maxHeight: `${visualViewportHeight}px`, transition: 'height 180ms ease-out' } : undefined}>
    <aside className={`${selected ? 'hidden lg:flex' : 'flex'} min-h-0 w-full shrink-0 flex-col lg:w-[320px] xl:w-[340px]`}>
      <div className="space-y-2.5 border-b border-slate-100 bg-white p-3.5">
        <div className="flex items-center justify-between gap-2"><span className="text-xs font-bold uppercase tracking-wider text-slate-400">Conversations</span><button type="button" onClick={() => { messengerQuery.refetch(); whatsappQuery.refetch(); }} aria-label="Refresh inbox" className="rounded-lg p-1.5 text-slate-500 transition hover:bg-slate-100 hover:text-slate-900"><RefreshCw size={14} className={refreshing ? 'animate-spin' : ''} /></button></div>
        <label className="relative flex items-center"><Search size={14} className="pointer-events-none absolute left-3 text-slate-400" /><input value={search} onChange={(event) => setSearch(event.target.value)} placeholder="Search conversations..." className="w-full rounded-xl border border-slate-200 bg-slate-50 py-1.5 pl-8 pr-3 text-xs text-slate-900 outline-none transition-all placeholder:text-slate-400 focus:border-[var(--primary-medium,#3c5a82)] focus:bg-white focus:ring-2 focus:ring-[var(--primary-medium,#3c5a82)]" />{search && <button type="button" aria-label="Clear search" onClick={() => setSearch('')} className="absolute right-2 rounded p-1 text-slate-400 hover:text-slate-700"><X size={13} /></button>}</label>
        <div className="flex items-center gap-1 overflow-x-auto pb-0.5">{([
          { id: 'all', label: 'All', count: conversations.length, active: !unreadOnly && !handoffOnly },
          { id: 'unread', label: 'Unread', count: unreadConversationsCount, active: unreadOnly },
          { id: 'handoff', label: 'Needs attention', count: handoffConversationsCount, active: handoffOnly },
        ] as const).map((tab) => <button key={tab.label} type="button" onClick={() => { setUnreadOnly(tab.id === 'unread'); setHandoffOnly(tab.id === 'handoff'); }} aria-pressed={tab.active} className={`flex shrink-0 items-center gap-1 rounded-lg px-2 py-1 text-xs font-semibold transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[var(--primary-medium,#3c5a82)] focus-visible:ring-offset-2 ${tab.active ? 'bg-[var(--primary-color,#0f2f57)] text-white shadow-xs' : 'text-slate-500 hover:bg-slate-100 hover:text-slate-900'}`}><span>{tab.label}</span><span className={`rounded-md px-1 text-[10px] font-mono ${tab.active ? 'bg-[var(--primary-dark,#0c203b)] text-white/90' : 'bg-slate-100 text-slate-500'}`}>{tab.count}</span></button>)}</div>
        <div className={`grid ${canInstagram ? 'grid-cols-3' : 'grid-cols-2'} gap-1.5`}>
          {([
            { id: 'messenger', label: 'Messenger', enabled: canMessenger },
            { id: 'instagram', label: 'Instagram', enabled: canInstagram },
            { id: 'whatsapp', label: 'WhatsApp', enabled: canWhatsApp },
          ] as const).filter((channel) => channel.enabled).map((channel) => {
            const active = channelFilter === channel.id;
            return <button
              key={channel.id}
              type="button"
              onClick={() => setChannelFilter(active ? 'all' : channel.id)}
              aria-label={`${active ? 'Show all channels instead of' : 'Filter by'} ${channel.label}`}
              aria-pressed={active}
              className={`flex min-h-8 items-center justify-center gap-1.5 rounded-lg border px-2 py-1.5 text-xs font-semibold transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[var(--primary-medium,#3c5a82)] focus-visible:ring-offset-2 ${active ? 'border-[var(--primary-color,#0f2f57)] bg-[var(--primary-color,#0f2f57)] text-white' : 'border-slate-200 bg-white text-slate-600 hover:bg-slate-50'}`}
            >
              <img src={channelIcon(channel.id)} alt="" className="h-4 w-4 rounded-full object-cover" />
              <span className="sr-only">{channel.label}</span>
            </button>;
          })}
        </div>
      </div>
      <div className="min-h-0 flex-1 divide-y divide-slate-100 overflow-y-auto">
        {listPending ? <div className="space-y-2 p-2">{Array.from({ length: 7 }).map((_, index) => <div key={index} className="flex animate-pulse gap-3 rounded-xl p-3"><div className="h-11 w-11 rounded-full bg-slate-100" /><div className="flex-1 space-y-2 py-1"><div className="h-3 w-2/3 rounded bg-slate-100" /><div className="h-3 w-full rounded bg-slate-100" /></div></div>)}</div>
          : listError ? <div className="p-6 text-center"><AlertCircle className="mx-auto text-red-400" /><p className="mt-2 text-sm font-bold text-slate-700">Could not load conversations</p><button type="button" onClick={() => { messengerQuery.refetch(); whatsappQuery.refetch(); }} className="mt-3 text-xs font-bold text-[var(--primary-color,#0f2f57)]">Try again</button></div>
          : conversations.length === 0 ? <div className="px-6 py-14 text-center"><div className="mx-auto flex h-12 w-12 items-center justify-center rounded-2xl bg-slate-100 text-slate-400"><MessageCircle size={22} /></div><p className="mt-4 text-sm font-bold text-slate-700">No conversations found</p><p className="mt-1 text-xs leading-relaxed text-slate-400">New messages from connected channels will appear here.</p></div>
          : conversations.map(({ channel, contact }) => {
            const isSelected = selected?.channel === channel && selected.contact.id === contact.id;
            const preview = channel === 'whatsapp' ? (contact as WhatsAppContact).phoneNumber : 'Conversation';
            return <button
              key={`${channel}:${contact.id}`}
              type="button"
              onClick={() => {
                stickToBottomRef.current = true;
                pendingSelectionKeyRef.current = `${channel}:${contact.id}`;
                setSelected({ channel, contact });
                setSearchParams({ channel, contactId: contact.id });
                setDraft('');
                setSendError('');
              }}
              aria-current={isSelected ? 'true' : undefined}
              className={`relative flex w-full items-center gap-3 p-3 text-left transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-[var(--primary-medium,#3c5a82)] ${isSelected ? 'bg-slate-200 hover:bg-slate-200' : contact.unreadCount ? 'bg-white hover:bg-slate-50/80' : 'bg-slate-100/60 hover:bg-slate-50/80'}`}
            >
              <div className="relative mt-0.5 shrink-0">
                {'profilePictureUrl' in contact && contact.profilePictureUrl
                  ? <img src={contact.profilePictureUrl} alt="" className="h-10 w-10 rounded-full object-cover" />
                  : <div className="flex h-10 w-10 items-center justify-center rounded-full border border-slate-200/80 bg-slate-100 text-xs font-semibold text-slate-500">{initials(contact.name)}</div>}
                <img src={channelIcon(channel)} alt={channelLabel(channel)} className="absolute -bottom-1 -right-1 h-5 w-5 rounded-full border-2 border-white object-cover" />
              </div>
              <div className="flex min-w-0 flex-1 flex-col gap-1">
                <div className="flex items-center justify-between gap-2">
                  <div className="flex min-w-0 items-center gap-1.5">
                    {contact.handoff && <span role="img" aria-label="Needs attention" title="Needs attention" className={`inline-flex h-6 w-6 shrink-0 items-center justify-center rounded-full ${theme.colors.warning[100]} ${theme.colors.text.primary}`}><AlertCircle className="h-3.5 w-3.5" aria-hidden="true" /></span>}
                    <p className="truncate text-xs font-bold text-slate-900">{contact.name}</p>
                  </div>
                  <span className="shrink-0 font-mono text-[10px] text-slate-400">{timeLabel(contact.lastMessageAt)}</span>
                </div>
                <div className="flex min-w-0 items-center justify-between gap-2">
                  <p className={`min-w-0 flex-1 truncate text-xs leading-snug ${contact.unreadCount ? 'font-bold text-slate-900' : 'text-slate-500'}`}>{contact.lastMessagePreview || preview}</p>
                  {contact.unreadCount > 0 && <span className="flex h-4 min-w-4 shrink-0 items-center justify-center rounded-full bg-[var(--primary-color,#0f2f57)] px-1 text-[9px] font-bold text-white">{contact.unreadCount > 99 ? '99+' : contact.unreadCount}</span>}
                </div>
              </div>
            </button>;
          })}
      </div>
    </aside>
    <section className={`${selected ? 'flex' : 'hidden lg:flex'} min-h-0 min-w-0 flex-1 flex-col ${theme.colors.bg.secondary}`}>
      {!selected || !selectedContact ? <div className="flex flex-1 items-center justify-center p-8 text-center"><div><div className="mx-auto flex h-14 w-14 items-center justify-center rounded-full bg-white text-slate-400"><MessageCircle size={24} /></div><h2 className="mt-4 text-base font-semibold text-slate-800">No conversation selected</h2><p className="mt-1.5 max-w-sm text-sm leading-relaxed text-slate-500">Select a conversation from the list to view its messages.</p></div></div> : <>
        <header className="flex min-h-[72px] shrink-0 items-center gap-2 border-b border-slate-200 bg-white px-3 sm:gap-3 sm:px-6">
          <button type="button" onClick={() => { setSearchParams({}); setDraft(''); }} aria-label="Back to conversations" className="rounded-lg p-2 text-slate-500 hover:bg-slate-100 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[var(--primary-medium,#3c5a82)] lg:hidden"><ArrowLeft size={19} /></button>
          <div className={`flex h-10 w-10 shrink-0 items-center justify-center rounded-full text-xs font-black ${selected.channel === 'messenger' ? 'bg-blue-100 text-blue-700' : selected.channel === 'instagram' ? 'bg-fuchsia-100 text-fuchsia-700' : 'bg-emerald-100 text-emerald-700'}`}>{initials(selectedContact.name)}</div>
          <div className="min-w-0 flex-1">
            <h2 className="truncate text-sm font-black text-slate-900">{selectedContact.name}</h2>
            {(selectedPhoneNumber || selectedUsernameLabel) && <p className="hidden min-w-0 items-center gap-1.5 truncate text-xs text-slate-500 lg:flex">
              {selectedPhoneNumber && <span className="shrink-0">{selectedPhoneNumber.startsWith('+') ? selectedPhoneNumber : `+${selectedPhoneNumber}`}</span>}
              {selectedPhoneNumber && selectedUsernameLabel && <span aria-hidden="true" className="shrink-0">·</span>}
              {selectedUsernameLabel && <span className="truncate">{selectedUsernameLabel}</span>}
            </p>}
            <p className="mt-0.5 flex items-center gap-1.5 text-xs text-slate-500">
              <img src={channelIcon(selected.channel)} alt="" className="h-4 w-4 shrink-0 rounded-full object-cover" />
              {selected.channel === 'whatsapp'
                ? 'WhatsApp'
                : (selectedContact as MessengerContact).canReply ? 'Ready to reply' : 'Waiting for customer'}
            </p>
          </div>
          {selected.channel === 'whatsapp' &&                     <button type="button" onClick={() => { setTemplatesOpen(true); setTemplateSelection(''); setTemplateValues({}); }} aria-label="Saved message" title="Saved message" className={`inline-flex shrink-0 items-center gap-1.5 rounded-lg border ${theme.colors.border.secondary} px-2 py-2 text-xs font-bold ${theme.colors.text.primary} hover:opacity-80 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[var(--primary-medium,#3c5a82)] sm:px-3`}><FileText size={14} aria-hidden="true" /><span className="hidden sm:inline">Saved message</span></button>}
          {selected.channel !== 'instagram' && <button type="button" onClick={() => void handleAiControl(handoffActive ? 'release' : 'takeover')} disabled={!conversationId || aiControlLoading} aria-label={handoffActive ? 'Release to AI' : 'Take over conversation'} title={!conversationId ? 'Conversation is not available for AI control' : handoffActive ? 'Release to AI' : 'Take over conversation'} className={`inline-flex min-h-9 shrink-0 items-center gap-1.5 rounded-lg border px-2.5 py-2 text-xs font-semibold transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[var(--primary-medium,#3c5a82)] focus-visible:ring-offset-2 disabled:cursor-not-allowed disabled:opacity-50 ${handoffActive ? 'border-[var(--primary-color,#0f2f57)] bg-[var(--primary-color,#0f2f57)] text-white hover:bg-[var(--primary-dark,#0c203b)]' : `border ${theme.colors.border.secondary} ${theme.colors.warning[50]} ${theme.colors.text.primary} hover:opacity-80`}`}>
            {aiControlLoading ? <Loader2 size={15} className="animate-spin" aria-hidden="true" /> : handoffActive ? <Bot size={15} aria-hidden="true" /> : <UserRound size={15} aria-hidden="true" />}
            <span>{aiControlLoading ? 'Updating…' : handoffActive ? 'Release to AI' : 'Take over'}</span>
          </button>}
          <button type="button" onClick={() => setInfoPanelOpen((open) => !open)} aria-label="View customer information" title="View customer information" className="rounded-lg p-2 text-slate-500 hover:bg-slate-100 hover:text-slate-900 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[var(--primary-medium,#3c5a82)]"><Info size={19} /></button>
        </header>
        {aiControlError && <p role="alert" className="border-b border-rose-100 bg-rose-50 px-4 py-2 text-xs text-rose-700">{aiControlError}</p>}
        {isMetaChannel(selected.channel) && !(selectedContact as MessengerContact).canReply && <div className="border-b border-amber-100 bg-amber-50 px-4 py-2 text-center text-xs font-bold text-amber-800">You can reply after this customer sends a new message.</div>}
        {selected.channel === 'instagram' && <div className="border-b border-slate-200 bg-white px-4 py-2 text-center text-xs text-slate-600">AI automation and customer profile controls are not available for Instagram conversations yet.</div>}
        <div ref={scrollRef} onScroll={(event) => { if (initialScrollPendingRef.current) return; const element = event.currentTarget; stickToBottomRef.current = element.scrollHeight - element.scrollTop - element.clientHeight < 64; if (element.scrollTop < 80 && !olderLoadLockRef.current && messageQuery.data?.hasOlder) void loadOlderMessages(); }} className="relative min-h-0 flex-1 overflow-y-auto px-4 py-5 sm:px-8">{messageQuery.isPending ? <div className="flex h-full items-center justify-center"><Loader2 className="animate-spin text-[var(--primary-color,#0f2f57)]" /></div> : messageQuery.isError ? <div className="mx-auto mt-8 max-w-md rounded-2xl bg-white p-5 text-center shadow-sm"><AlertCircle className="mx-auto text-red-400" /><p className="mt-2 text-sm font-bold text-red-700">Messages could not be loaded</p><button type="button" onClick={() => messageQuery.refetch()} className="mt-2 text-xs font-bold text-[var(--primary-color,#0f2f57)]">Try again</button></div> : visibleMessages.length === 0 ? <div className="flex h-full items-center justify-center text-sm text-slate-400">No messages yet. Send the first reply below.</div> : <div ref={messageFlowRef} className="mx-auto max-w-3xl space-y-3">{loadingOlderMessages && <div className="flex justify-center py-2" role="status" aria-label="Loading older messages"><Loader2 size={18} className="animate-spin text-[var(--primary-color,#0f2f57)]" /></div>}{visibleMessages.map((message, index) => {
          const outgoing = message.direction === 'outbound';
          const mediaUrl = 'mediaUrl' in message ? message.mediaUrl : (message.attachmentUrl || message.attachments?.find((attachment) => attachment.type === message.type && attachment.url)?.url || message.attachments?.find((attachment) => attachment.url)?.url || '');
          const audioAnalysisSrc = isMetaChannel(selected.channel) && message.type === 'audio' ? (message as MessengerMessage).audioSourceUrl : undefined;
          const caption = 'caption' in message ? message.caption : '';
          const body = message.text || caption;
          const isDocument = Boolean(('isDocument' in message && message.isDocument) || message.type === 'document');
          const isImage = Boolean(mediaUrl && !isDocument && (message.type === 'image' || message.mimeType?.startsWith('image/')));
          const isAudio = message.type === 'audio' || Boolean(message.mimeType?.startsWith('audio/')) || ('attachments' in message && Boolean(message.attachments?.some((attachment) => attachment.type === 'audio' && attachment.url)));
          const isFileAttachment = Boolean(isDocument || (mediaUrl && !isImage && !isAudio));
          const shownBody = isAudio || (isImage && body.trim().toLowerCase() === 'photo') ? '' : body;
          const messageReactions = reactionsFor(message);
          const ownReaction = messageReactions.find((item) => item.actor === 'page')?.emoji || '';
          const replyToId = replyTargetId(message);
          const repliedMessage = replyToId ? replyMessageByPlatformId.get(replyToId) : undefined;
          const repliedMediaUrl = repliedMessage
            ? 'mediaUrl' in repliedMessage
              ? repliedMessage.mediaUrl
              : (repliedMessage.attachmentUrl || repliedMessage.attachments?.find((attachment) => attachment.type === repliedMessage.type && attachment.url)?.url || repliedMessage.attachments?.find((attachment) => attachment.url)?.url || '')
            : '';
          const repliedIsImage = Boolean(repliedMessage && repliedMediaUrl && !(('isDocument' in repliedMessage && repliedMessage.isDocument) || repliedMessage.type === 'document') && (repliedMessage.type === 'image' || repliedMessage.mimeType?.startsWith('image/')));
          const replyPreview = repliedMessage ? (repliedMessage.text || ('caption' in repliedMessage ? repliedMessage.caption : '') || messagePreview(repliedMessage)) : '';
          const date = message.messageAt ? new Date(message.messageAt) : null;
          const previousDate = index > 0 && visibleMessages[index - 1]?.messageAt ? new Date(visibleMessages[index - 1].messageAt!) : null;
          const showTimeDivider = Boolean(date && previousDate && !Number.isNaN(date.getTime()) && date.getTime() - previousDate.getTime() >= 15 * 60 * 1000);
          const senderLabel = outgoing ? (message.createdByName || (message.createdBy ? 'MamePilot team member' : 'MamePilot')) : (selectedContact?.name || 'Contact');
          const reactionButton = <button type="button" onClick={(event) => { event.stopPropagation(); setReactionPickerMessage(reactionPickerMessage === message.id ? null : message.id); }} aria-label="Add reaction" title="React" className="rounded-full bg-white p-2 text-slate-500 shadow-md ring-1 ring-slate-200 transition hover:text-[var(--primary-color,#0f2f57)] focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[var(--primary-medium,#3c5a82)]"><Heart size={16} /></button>;
          const messageActions = selected.channel !== 'instagram' && <div className={`absolute top-1/2 z-20 hidden -translate-y-1/2 items-center gap-1 lg:flex ${outgoing ? 'right-full mr-2' : 'left-full ml-2'} ${activeReactionMessage === message.id ? 'opacity-100' : 'opacity-0 group-hover:opacity-100'}`}><button type="button" onClick={(event) => { event.stopPropagation(); setReplyTarget(message); }} aria-label="Reply to message" title="Reply" className="rounded-full bg-white p-2 text-slate-500 shadow-md ring-1 ring-slate-200 transition hover:text-[var(--primary-color,#0f2f57)] focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[var(--primary-medium,#3c5a82)]"><Reply size={16} /></button>{reactionButton}</div>;
          return <React.Fragment key={message.id}>{showTimeDivider && <div className="pt-4 pb-2 text-center text-[11px] font-medium text-slate-400">{timeLabel(message.messageAt)}</div>}{mobileTimeMessage === message.id && <div className="w-full py-0.5 text-center text-[11px] font-medium text-slate-500 lg:hidden">{!showTimeDivider && <div>{timeLabel(message.messageAt)}</div>}{outgoing && <div>Sent by - {senderLabel}</div>}</div>}<div className={`relative flex items-center ${outgoing ? 'justify-end' : 'justify-start'}`} onTouchStart={() => { longPressedRef.current = false; if (selected.channel !== 'instagram') longPressTimerRef.current = window.setTimeout(() => { longPressedRef.current = true; setMobileReactionMessage(message); }, 500); }} onTouchEnd={() => { if (longPressTimerRef.current) window.clearTimeout(longPressTimerRef.current); }} onTouchMove={() => { if (longPressTimerRef.current) window.clearTimeout(longPressTimerRef.current); }} onClick={() => { if (preventClickAfterReplyDragRef.current) { preventClickAfterReplyDragRef.current = false; return; } if (longPressedRef.current) { longPressedRef.current = false; return; } setMobileTimeMessage((id) => id === message.id ? null : message.id); }}>
            <div id={`inbox-message-${message.id}`} data-inbox-message-id={message.id} aria-describedby={messageTooltip?.messageId === message.id ? 'inbox-message-tooltip' : undefined} className={`group relative flex max-w-[84%] flex-col sm:max-w-[70%] ${outgoing ? 'items-end' : 'items-start'}`} onMouseEnter={() => { setActiveReactionMessage(message.id); scheduleMessageTooltip(message, senderLabel, outgoing); }} onMouseLeave={(event) => { if (event.currentTarget.contains(document.activeElement)) return; clearMessageTooltip(); setActiveReactionMessage((id) => id === message.id ? null : id); setReactionPickerMessage((id) => id === message.id ? null : id); }} onFocusCapture={() => { setActiveReactionMessage(message.id); scheduleMessageTooltip(message, senderLabel, outgoing); }} onBlurCapture={(event) => { const nextTarget = event.relatedTarget; if (nextTarget instanceof Node && event.currentTarget.contains(nextTarget)) return; clearMessageTooltip(); setActiveReactionMessage((id) => id === message.id ? null : id); }} style={{ transform: draggedMessageId === message.id ? `translateX(${dragOffset}px)` : undefined, transition: draggedMessageId === message.id ? 'none' : 'transform 180ms cubic-bezier(.2,.8,.2,1)' }}>

              {repliedMessage && <div className={`flex max-w-[min(18rem,84vw)] flex-col ${outgoing ? 'items-end' : 'items-start'}`}>
                <span className={`mb-1 px-1 text-[10px] font-medium leading-4 text-slate-500 ${outgoing ? 'text-right' : 'text-left'}`}>{outgoing ? `You replied to ${selectedContact.name}` : `${selectedContact.name} replied to you`}</span>
                <button type="button" aria-label={`${repliedIsImage ? 'View replied image' : 'View replied message'} from ${repliedMessage.direction === 'outbound' ? 'you' : selectedContact.name}`} title="Go to replied message" onClick={(event) => { event.stopPropagation(); scrollToRepliedMessage(repliedMessage.id); }} className={`relative z-0 -mb-2.5 block max-w-full text-left text-xs transition-opacity hover:opacity-90 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[var(--primary-medium,#3c5a82)] focus-visible:ring-offset-2 ${repliedIsImage ? 'overflow-hidden rounded-xl bg-slate-500/20 p-1' : 'rounded-xl bg-slate-300/75 px-3 pt-2 pb-5 text-slate-700'}`}>
                  {repliedIsImage && repliedMediaUrl ? <img src={repliedMediaUrl} alt="" className="max-h-24 max-w-44 rounded-lg object-cover opacity-70" /> : <span className="block max-w-64 truncate opacity-80">{replyPreview}</span>}
                </button>
              </div>}
              {replyToId && !repliedMessage && <div className={`flex max-w-[min(18rem,84vw)] flex-col ${outgoing ? 'items-end' : 'items-start'}`}>
                <span className={`mb-1 px-1 text-[10px] font-medium leading-4 text-slate-500 ${outgoing ? 'text-right' : 'text-left'}`}>{outgoing ? `You replied to ${selectedContact.name}` : `${selectedContact.name} replied to you`}</span>
                {replyTargetsQuery.isError
                  ? <button type="button" onClick={(event) => { event.stopPropagation(); void replyTargetsQuery.refetch(); }} className="min-h-6 rounded-xl bg-amber-50 px-3 py-1 text-left text-xs text-amber-800 underline focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[var(--primary-medium,#3c5a82)] focus-visible:ring-offset-2">Could not load the original message. Retry</button>
                  : <span role={replyTargetsQuery.isFetching ? 'status' : undefined} aria-live={replyTargetsQuery.isFetching ? 'polite' : undefined} className="rounded-xl bg-slate-200/75 px-3 py-2 text-xs text-slate-600">{replyTargetsQuery.isFetching ? 'Loading replied message…' : 'Original message is unavailable.'}</span>}
              </div>}
              <div data-message-bubble className={`inbox-message-body relative z-10 ${isImage || isAudio || isFileAttachment ? '' : `rounded-xl px-3.5 py-2.5 shadow-sm ${outgoing ? 'rounded-br-sm bg-[var(--primary-color,#0f2f57)] text-white' : 'rounded-bl-sm border border-slate-100 bg-white text-slate-800'}`} `} onPointerDown={(event) => { if (selected.channel === 'instagram') return; const target = event.target as HTMLElement; const imagePreview = target.closest<HTMLButtonElement>('button[data-inbox-image-preview]'); if (event.button !== 0 || (target.closest('button,input,a') && !imagePreview)) return; dragStartRef.current = { id: message.id, x: event.clientX, outgoing, imagePreview: Boolean(imagePreview) }; dragDistanceRef.current = 0; (imagePreview || event.currentTarget).setPointerCapture(event.pointerId); }} onPointerMove={(event) => { const start = dragStartRef.current; if (!start || start.id !== message.id) return; const raw = event.clientX - start.x; const signed = start.outgoing ? Math.min(0, raw) : Math.max(0, raw); dragDistanceRef.current = signed; const resisted = Math.sign(signed) * Math.min(78, 78 * (1 - Math.exp(-Math.abs(signed) / 58))); setDraggedMessageId(message.id); setDragOffset(resisted); }} onPointerUp={() => { const start = dragStartRef.current; const replyDrag = start?.id === message.id && Math.abs(dragDistanceRef.current) >= 72; if (replyDrag) { preventClickAfterReplyDragRef.current = true; setReplyTarget(message); } dragStartRef.current = null; dragDistanceRef.current = 0; setDraggedMessageId(null); setDragOffset(0); }} onPointerCancel={() => { dragStartRef.current = null; dragDistanceRef.current = 0; setDraggedMessageId(null); setDragOffset(0); }} style={{ touchAction: 'pan-y' }}>
                {messageActions}{isImage ? <button type="button" data-inbox-image-preview onClick={(event) => { if (preventClickAfterReplyDragRef.current) { preventClickAfterReplyDragRef.current = false; event.preventDefault(); event.stopPropagation(); return; } event.stopPropagation(); setImagePreview({ url: mediaUrl!, alt: shownBody || 'Shared image' }); setImageZoom(1); }} className="block cursor-zoom-in"><img src={mediaUrl!} alt={shownBody || 'Shared image'} className="max-h-72 max-w-full rounded-xl object-contain" /></button> : isAudio && mediaUrl ? <AudioMessagePlayer src={mediaUrl} audioAnalysisSrc={audioAnalysisSrc} /> : isFileAttachment ? <a href={mediaUrl} target="_blank" rel="noreferrer" className={`flex max-w-[min(20rem,78vw)] items-center gap-3 rounded-xl border px-3.5 py-3 text-left shadow-sm ${outgoing ? 'rounded-br-sm border-[var(--primary-dark,#0c203b)] bg-[var(--primary-color,#0f2f57)]' : 'rounded-bl-sm border-slate-200 bg-white'}`}><FileText size={24} className={`shrink-0 ${outgoing ? 'text-white' : 'text-[var(--primary-color,#0f2f57)]'}`} /><span className="flex min-w-0 flex-col"><span className={`truncate text-sm font-semibold ${outgoing ? 'text-white' : 'text-slate-800'}`}>{'fileName' in message && message.fileName ? message.fileName : 'Attachment'}</span><span className={`mt-0.5 text-xs ${outgoing ? 'text-white/75' : 'text-slate-500'}`}>{fileTypeLabel('fileName' in message ? message.fileName || '' : '', message.mimeType || '')}{message.fileSize ? ` · ${fileSizeLabel(message.fileSize)}` : ''}</span></span></a> : null}
                {shownBody && !isFileAttachment && <p className="whitespace-pre-wrap break-words text-sm leading-relaxed">{shownBody}</p>}{!shownBody && !mediaUrl && !isAudio && !isImage && !isDocument && <p className="text-sm">{messagePreview(message)}</p>}
                {message.errorMessage && <p className="mt-1 text-[10px] text-red-200">{message.errorMessage}</p>}
              </div>
              {messageReactions.length > 0 && <div className={`relative z-20 flex ${outgoing ? 'justify-end' : 'justify-start'} -mt-1`}><span role="img" aria-label={`Reactions: ${messageReactions.map((item) => `${item.emoji} ${item.actor === 'page' ? 'You' : selectedContact.name}`).join(', ')}`} title={messageReactions.map((item) => `${item.emoji} ${item.actor === 'page' ? 'You' : selectedContact.name}`).join(', ')} className="inline-flex h-7 items-center rounded-full border border-slate-200 bg-white px-1.5 shadow-sm">{Array.from(new Set(messageReactions.map((item) => item.emoji))).map((emoji, index) => { const count = messageReactions.filter((item) => item.emoji === emoji).length; return <span key={emoji} className={`relative flex h-5 min-w-5 items-center justify-center rounded-full bg-white text-sm leading-none ${index ? '-ml-2.5' : ''}`} style={{ zIndex: index + 1 }}>{emoji}{count > 1 && <span className="ml-0.5 text-[10px] font-semibold text-slate-500">{count}</span>}</span>; })}</span></div>}
              {outgoing && (message.status === 'sending' || (lastOutboundMessage?.id === message.id && message.status !== 'read')) && <div className="mt-1 flex justify-end pr-1 text-[10px] font-medium text-slate-500">{message.status === 'sending' ? 'Sending' : message.status === 'failed' ? 'Failed' : message.status === 'delivered' ? 'Delivered' : 'Sent'}</div>}
              {selected.channel !== 'instagram' && reactionPickerMessage === message.id && <div className={`absolute top-1/2 z-20 flex -translate-y-1/2 gap-1.5 rounded-2xl border border-slate-200 bg-white p-2 shadow-xl ${outgoing ? 'right-full mr-2' : 'left-full ml-2'}`}>{REACTIONS.map((emoji) => { const isActive = ownReaction === emoji; return <button key={emoji} type="button" aria-pressed={isActive} onClick={(event) => { event.stopPropagation(); void setReaction(message, isActive ? '' : emoji); setReactionPickerMessage(null); }} aria-label={isActive ? `Remove your ${emoji} reaction` : `React ${emoji}`} className={`flex h-10 w-10 shrink-0 items-center justify-center rounded-xl text-xl transition focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[var(--primary-medium,#3c5a82)] ${isActive ? 'bg-[var(--primary-soft,#ebf4ff)] ring-2 ring-[var(--primary-medium,#3c5a82)]' : 'hover:bg-slate-100'}`}>{emoji}</button>; })}</div>}
          </div>
          </div>
          {readReceiptMessageId === message.id && <div aria-label={`Read by ${selectedContact?.name || 'contact'}`} title={`Read by ${selectedContact?.name || 'contact'}`} className="flex w-full justify-end pr-1"><div className="flex h-5 w-5 items-center justify-center overflow-hidden rounded-full border-2 border-white bg-slate-200 text-[8px] font-bold text-slate-600 shadow">{selectedContact && 'profilePictureUrl' in selectedContact && selectedContact.profilePictureUrl ? <img src={selectedContact.profilePictureUrl} alt="" className="h-full w-full object-cover" /> : initials(selectedContact?.name || '?')}</div></div>}</React.Fragment>;
        })}</div>}</div>
        <footer className="shrink-0 border-t border-slate-200 bg-white px-3 pt-3 pb-[max(0.75rem,env(safe-area-inset-bottom,0px))] sm:px-5">
          <input ref={fileRef} type="file" multiple className="hidden" accept="image/*,video/*,audio/*,.pdf,.doc,.docx,.xls,.xlsx,.zip,.txt" onChange={(event) => queueFiles(event.target.files, true)} />
          <input ref={imageFileRef} type="file" multiple className="hidden" accept="image/*" onChange={(event) => queueFiles(event.target.files, false)} />
          {sendError && <div className="mx-auto mb-2 flex max-w-3xl items-center justify-between rounded-lg bg-red-50 px-3 py-2 text-xs font-semibold text-red-700">{sendError}<button type="button" onClick={() => setSendError('')} aria-label="Dismiss error"><X size={14} /></button></div>}
          {replyTarget && <div className="mx-auto mb-2 flex max-w-3xl items-center gap-3 rounded-xl bg-slate-100 px-3 py-2"><Reply size={15} className="shrink-0 text-slate-500" /><div className="min-w-0 flex-1 border-l border-slate-300 pl-2.5"><p className="text-[10px] font-bold text-slate-500">Replying to {replyTarget.direction === 'outbound' ? 'yourself' : selectedContact.name}</p><p className="truncate text-xs text-slate-500">{replyTarget.text || ('caption' in replyTarget ? replyTarget.caption : '') || messagePreview(replyTarget)}</p></div><button type="button" onClick={() => setReplyTarget(null)} aria-label="Cancel reply" className="rounded-lg p-1.5 text-slate-500 hover:bg-slate-200"><X size={14} /></button></div>}
          {recording && <div className="mx-auto flex w-full max-w-3xl items-center gap-3 rounded-2xl border border-slate-200 bg-slate-50 p-2"><span className="h-2 w-2 shrink-0 animate-pulse rounded-full bg-red-500" /><span className="shrink-0 text-xs font-bold text-slate-600">Recording</span><canvas ref={spectrumCanvasRef} width={720} height={48} className="h-12 min-w-0 flex-1 rounded-lg text-[var(--primary-color,#0f2f57)]" aria-label="Live voice message visualizer" /><button type="button" onClick={stopRecording} className="rounded-xl bg-red-50 p-2.5 text-red-600 hover:bg-red-100" aria-label="Stop recording"><StopCircle size={19} /></button></div>}
          {voicePreview && !recording && <div className="mx-auto flex w-full max-w-3xl items-center gap-3 rounded-2xl border border-slate-200 bg-slate-50 p-2"><audio ref={voiceAudioRef} src={voicePreview.previewUrl} className="hidden" onLoadedMetadata={(event) => setVoiceDuration(event.currentTarget.duration || 0)} onTimeUpdate={(event) => setVoiceProgress(event.currentTarget.currentTime)} onPlay={() => setVoicePlaying(true)} onPause={() => setVoicePlaying(false)} onEnded={() => { setVoicePlaying(false); setVoiceProgress(0); if (voiceAudioRef.current) voiceAudioRef.current.currentTime = 0; }} /><button type="button" onClick={toggleVoicePlayback} aria-label={voicePlaying ? 'Pause voice message' : 'Play voice message'} className="flex h-11 w-11 shrink-0 items-center justify-center rounded-full bg-[var(--primary-color,#0f2f57)] text-white">{voicePlaying ? <Pause size={18} /> : <Play size={18} />}</button><span className="w-10 shrink-0 text-xs tabular-nums text-slate-500">{clockLabel(voiceProgress)}</span><div className="relative flex h-10 min-w-0 flex-1 items-center"><RecordedAudioVisualizer waveform={voicePreview.waveform} progress={voiceDuration ? voiceProgress / voiceDuration : 0} /><input aria-label="Seek voice message" type="range" min={0} max={voiceDuration || 1} step={0.01} value={voiceProgress} onChange={(event) => { const value = Number(event.target.value); setVoiceProgress(value); if (voiceAudioRef.current) voiceAudioRef.current.currentTime = value; }} className="absolute inset-0 h-full w-full cursor-pointer opacity-0" /></div><span className="w-10 shrink-0 text-right text-xs tabular-nums text-slate-500">{clockLabel(voiceDuration, true)}</span><button type="button" disabled={!selectedCanReply} onClick={() => void submitMessage()} aria-label="Send voice message" className="flex h-11 w-11 shrink-0 items-center justify-center rounded-xl bg-[var(--primary-color,#0f2f57)] text-white disabled:opacity-40"><Send size={18} /></button><button type="button" onClick={discardVoicePreview} aria-label="Delete voice message" className="rounded-xl p-2.5 text-slate-500 hover:bg-red-50 hover:text-red-600"><X size={19} /></button></div>}
          {attachments.length > 0 && <div className="mx-auto mb-3 flex max-w-3xl flex-wrap gap-2">{attachments.map((item) => <div key={item.id} className="relative flex h-16 max-w-[200px] items-center gap-2 rounded-xl border border-slate-200 bg-slate-50 p-2 pr-8">{item.file.type.startsWith('image/') ? <img src={item.previewUrl} alt="Attachment preview" className="h-12 w-12 rounded-lg object-cover" /> : <FileText size={20} className="shrink-0 text-[var(--primary-color,#0f2f57)]" />}<span className="max-w-24 truncate text-xs text-slate-600">{item.file.name}</span><button type="button" onClick={() => { URL.revokeObjectURL(item.previewUrl); setAttachments((current) => current.filter((attachment) => attachment.id !== item.id)); }} aria-label={`Remove ${item.file.name}`} className="absolute right-1 top-1 rounded p-1 text-slate-500 hover:bg-slate-200"><X size={14} /></button></div>)}</div>}
          {!recording && !voicePreview && <div className="mx-auto flex max-w-3xl items-center gap-2">
            <div className="flex min-w-0 flex-1 items-end gap-2">
              <div className={`flex h-10 shrink-0 flex-nowrap items-center overflow-hidden transition-all duration-200 ease-out ${composerExpanded ? 'w-0 opacity-0' : 'w-[132px] opacity-100'}`}>
                <button type="button" disabled={!selectedCanReply} onClick={() => fileRef.current?.click()} aria-label="Upload image or attachment" className="shrink-0 rounded-xl p-2.5 text-slate-500 hover:bg-slate-100 disabled:opacity-40"><Paperclip size={19} /></button>
                <button type="button" disabled={!selectedCanReply} onClick={() => imageFileRef.current?.click()} aria-label="Select images from gallery" className="shrink-0 rounded-xl p-2.5 text-slate-500 hover:bg-slate-100 disabled:opacity-40"><ImagePlus size={19} /></button>
                <button type="button" disabled={!selectedCanReply} onClick={() => void startRecording()} aria-label="Record voice message" className="shrink-0 rounded-xl p-2.5 text-slate-500 hover:bg-slate-100 disabled:opacity-40"><AudioLines size={19} /></button>
              </div>
              <div className="flex min-h-11 min-w-0 flex-1 items-end rounded-2xl border border-slate-200 bg-slate-50 px-3 py-2 transition-all focus-within:border-[var(--primary-medium,#3c5a82)] focus-within:bg-white" ref={composerContainerRef}>
                <textarea ref={composerInputRef} value={draft} onChange={(event) => { setDraft(event.target.value); resizeComposerInput(event.currentTarget); if (event.target.value.trim()) startOrRefreshTyping(); else stopTyping(); }} onKeyDown={(event) => { if (event.key === 'Enter' && !event.shiftKey) { event.preventDefault(); void submitMessage(); } }} disabled={!selectedCanReply} aria-label="Write a reply" rows={1} placeholder={!selectedCanReply ? 'Waiting for customer' : 'Write a reply...'} className="max-h-24 min-h-6 min-w-0 w-full shrink resize-none overflow-y-hidden bg-transparent text-sm leading-6 outline-none transition-[height] duration-200 disabled:cursor-not-allowed" />
              </div>
            </div>
            <button type="button" onClick={() => void submitMessage()} disabled={(!draft.trim() && attachments.length === 0) || !selectedCanReply} aria-label="Send reply" className="flex h-11 w-11 shrink-0 items-center justify-center rounded-xl bg-[var(--primary-color,#0f2f57)] text-white shadow-sm transition hover:bg-[var(--primary-dark,#0c203b)] disabled:cursor-not-allowed disabled:opacity-40"><Send size={18} /></button>
          </div>}
        </footer>
        {mobileReactionMessage && selected.channel !== 'instagram' && <div className="fixed inset-0 z-[110] flex items-end bg-slate-950/35 lg:hidden" onMouseDown={(event) => { if (event.target === event.currentTarget) setMobileReactionMessage(null); }}><div className="w-full rounded-t-3xl bg-white px-5 pb-[max(1.5rem,env(safe-area-inset-bottom))] pt-3 shadow-2xl"><div className="mx-auto mb-4 h-1 w-10 rounded-full bg-slate-300" /><div className="mb-3 text-xs font-semibold text-slate-500">React to message</div><div className="grid grid-cols-6 gap-2">{REACTIONS.map((emoji) => { const isActive = mobileSelectedReaction === emoji; return <button key={emoji} type="button" aria-pressed={isActive} onClick={() => { void setReaction(mobileReactionMessage, isActive ? '' : emoji); setMobileReactionMessage(null); }} aria-label={isActive ? `Remove ${emoji} reaction` : `React ${emoji}`} className={`rounded-xl py-2 text-2xl ${isActive ? 'bg-[var(--primary-soft,#ebf4ff)] ring-2 ring-[var(--primary-medium,#3c5a82)]' : 'hover:bg-slate-100'}`}>{emoji}</button>; })}</div></div></div>}
        {imagePreview && <div className="fixed inset-0 z-[120] flex items-center justify-center bg-slate-950/90 p-3 sm:p-6" onMouseDown={(event) => { if (event.target === event.currentTarget) setImagePreview(null); }}><div className="absolute right-3 top-3 flex items-center gap-2"><button type="button" onClick={() => setImageZoom((zoom) => Math.max(0.5, zoom - 0.25))} aria-label="Zoom out" className="rounded-full bg-white/10 p-2.5 text-white hover:bg-white/20"><ZoomOut size={20} /></button><button type="button" onClick={() => setImageZoom((zoom) => Math.min(3, zoom + 0.25))} aria-label="Zoom in" className="rounded-full bg-white/10 p-2.5 text-white hover:bg-white/20"><ZoomIn size={20} /></button><button type="button" onClick={() => setImagePreview(null)} aria-label="Close image" className="rounded-full bg-white/10 p-2.5 text-white hover:bg-white/20"><X size={20} /></button></div><div className="max-h-full max-w-full overflow-auto"><img src={imagePreview.url} alt={imagePreview.alt} className="max-h-[88vh] max-w-[94vw] object-contain transition-transform duration-150" style={{ transform: `scale(${imageZoom})` }} /></div></div>}
        {templatesOpen && <div className="fixed inset-0 z-[100] flex items-center justify-center bg-slate-950/40 p-4 backdrop-blur-sm" onMouseDown={(event) => { if (event.target === event.currentTarget) setTemplatesOpen(false); }}><div className="w-full max-w-lg rounded-2xl bg-white p-5 shadow-2xl"><div className="flex items-center justify-between"><div><h3 className="text-lg font-black text-slate-900">Send a saved message</h3><p className="mt-1 text-xs text-slate-500">Choose an approved WhatsApp template.</p></div><button type="button" onClick={() => setTemplatesOpen(false)} className="rounded-lg p-2 text-slate-400 hover:bg-slate-100"><X size={18} /></button></div>{templatesQuery.isPending ? <div className="py-10 text-center"><Loader2 className="mx-auto animate-spin text-emerald-600" /></div> : templatesQuery.isError ? <p className="mt-4 rounded-lg bg-red-50 p-3 text-sm text-red-700">Could not load templates. Try again from WhatsApp.</p> : <><label className="mt-5 block text-xs font-bold text-slate-700">Template<select value={templateSelection} onChange={(event) => { setTemplateSelection(event.target.value); setTemplateValues({}); }} className="mt-1.5 w-full rounded-xl border border-slate-200 px-3 py-2.5 text-sm outline-none focus:border-emerald-400"><option value="">Choose a template</option>{templates.filter((template) => template.status.toLowerCase() === 'approved').map((template) => <option key={`${template.name}:${template.language}`} value={`${template.name}:${template.language}`}>{template.name} · {template.language}</option>)}</select></label>{activeTemplateFields.map((field, index) => <label key={field.key} className="mt-3 block text-xs font-bold text-slate-700">Message detail {index + 1}<input value={templateValues[field.key] || ''} onChange={(event) => setTemplateValues((current) => ({ ...current, [field.key]: event.target.value }))} className="mt-1.5 w-full rounded-xl border border-slate-200 px-3 py-2.5 text-sm font-normal outline-none focus:border-emerald-400" placeholder={`Value for {{${field.placeholder}}}`} /></label>)}<button type="button" disabled={!activeTemplate || activeTemplateFields.some((field) => !templateValues[field.key]?.trim()) || sendWhatsAppTemplate.isPending} onClick={() => void submitTemplate()} className="mt-5 flex w-full items-center justify-center gap-2 rounded-xl bg-emerald-600 px-4 py-3 text-sm font-black text-white hover:bg-emerald-700 disabled:opacity-50">{sendWhatsAppTemplate.isPending && <Loader2 size={16} className="animate-spin" />}Send template</button></>}</div></div>}
        {newChatOpen && <div className="fixed inset-0 z-[100] flex items-center justify-center bg-slate-950/40 p-4 backdrop-blur-sm" onMouseDown={(event) => { if (event.target === event.currentTarget) setNewChatOpen(false); }}><form onSubmit={(event) => { event.preventDefault(); void startWhatsAppChat(); }} className="w-full max-w-md rounded-2xl bg-white p-5 shadow-2xl"><div className="flex items-center justify-between"><div><h3 className="text-lg font-black text-slate-900">New WhatsApp chat</h3><p className="mt-1 text-xs text-slate-500">Start a conversation with a customer.</p></div><button type="button" onClick={() => setNewChatOpen(false)} className="rounded-lg p-2 text-slate-400 hover:bg-slate-100"><X size={18} /></button></div><label className="mt-5 block text-xs font-bold text-slate-700">Phone number<input autoFocus required value={newChatPhone} onChange={(event) => setNewChatPhone(event.target.value)} className="mt-1.5 w-full rounded-xl border border-slate-200 px-3 py-2.5 text-sm font-normal outline-none focus:border-emerald-400" placeholder="8801XXXXXXXXX" /></label><label className="mt-3 block text-xs font-bold text-slate-700">Name <span className="font-normal text-slate-400">optional</span><input value={newChatName} onChange={(event) => setNewChatName(event.target.value)} className="mt-1.5 w-full rounded-xl border border-slate-200 px-3 py-2.5 text-sm font-normal outline-none focus:border-emerald-400" placeholder="Customer name" /></label><button type="submit" disabled={!newChatPhone.replace(/\D/g, '') || createWhatsAppConversation.isPending} className="mt-5 flex w-full items-center justify-center gap-2 rounded-xl bg-emerald-600 px-4 py-3 text-sm font-black text-white hover:bg-emerald-700 disabled:opacity-50">{createWhatsAppConversation.isPending && <Loader2 size={16} className="animate-spin" />}Start chat</button></form></div>}
      </>}
    </section>
    {selected && infoPanelOpen && (
      <>
        <aside className="hidden h-full w-[320px] shrink-0 border-l border-slate-200 lg:flex xl:w-[360px]">
          <CustomerInfoPanel selected={selected} profile={conversationProfile} profileLoading={profileLoading} profileError={profileError} profileSaving={profileSaving} profileSaveError={profileSaveError} onSaveProfile={handleSaveProfile} orders={customerOrders} debugEntries={debugEntries} debugLoading={debugLoading} debugError={debugError} conversationId={conversationId} clearHistoryLoading={clearHistoryLoading} clearHistoryError={clearHistoryError} clearHistorySuccess={clearHistorySuccess} onClearHistory={handleClearHistory} />
        </aside>
        <div className="fixed inset-0 z-[100] flex justify-end bg-slate-950/40 lg:hidden" onMouseDown={(event) => { if (event.target === event.currentTarget) setInfoPanelOpen(false); }}>
          <div className="h-full w-[85vw] max-w-sm bg-white shadow-2xl">
            <CustomerInfoPanel selected={selected} profile={conversationProfile} profileLoading={profileLoading} profileError={profileError} profileSaving={profileSaving} profileSaveError={profileSaveError} onSaveProfile={handleSaveProfile} orders={customerOrders} debugEntries={debugEntries} debugLoading={debugLoading} debugError={debugError} conversationId={conversationId} clearHistoryLoading={clearHistoryLoading} clearHistoryError={clearHistoryError} clearHistorySuccess={clearHistorySuccess} onClearHistory={handleClearHistory} onClose={() => setInfoPanelOpen(false)} isMobile />
          </div>
        </div>
      </>
    )}
    {messageTooltip && typeof document !== 'undefined' && createPortal(
      <div
        ref={messageTooltipRef}
        id="inbox-message-tooltip"
        role="tooltip"
        aria-hidden={!messageTooltipVisible}
        className={`pointer-events-none fixed z-[130] flex w-max max-w-[calc(100vw-16px)] flex-col break-words rounded-md bg-slate-800 px-2 py-1 text-[10px] font-medium text-white shadow transition-opacity duration-200 ease-out motion-reduce:transition-none ${messageTooltipVisible ? 'opacity-100' : 'opacity-0'}`}
        style={{
          left: messageTooltipPosition?.left ?? 0,
          top: messageTooltipPosition?.top ?? 0,
          visibility: messageTooltipPosition ? 'visible' : 'hidden',
        }}
      >
        <span>{timeLabel(messageTooltip.messageAt)}</span>
        <span>Sent by: {messageTooltip.senderLabel}</span>
      </div>,
      document.body,
    )}
  </div>;
};

export default Inbox;
