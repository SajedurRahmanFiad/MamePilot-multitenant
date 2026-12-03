import React, { useEffect, useMemo, useRef, useState } from 'react';
import { AlertCircle, ArrowLeft, Check, FileText, Image as ImageIcon, Loader2, MessageCircle, Paperclip, Plus, RefreshCw, Search, Send, Smartphone, X } from 'lucide-react';
import type { MessengerContact, MessengerMessage, WhatsAppContact, WhatsAppMessage } from '../types';
import { useMessengerContacts, useMessengerMessages, useWhatsAppContacts, useWhatsAppMessages, useWhatsAppTemplates } from '../src/hooks/useQueries';
import { useCreateWhatsAppConversation, useMarkMessengerConversationRead, useMarkWhatsAppConversationRead, useSendMessengerMediaMessage, useSendMessengerMessage, useSendWhatsAppMediaMessage, useSendWhatsAppMessage, useSendWhatsAppTemplate } from '../src/hooks/useMutations';
import { useCapabilities } from '../src/hooks/useCapabilities';
import { Link } from 'react-router-dom';

type Channel = 'messenger' | 'whatsapp';
type InboxContact = { channel: Channel; contact: MessengerContact | WhatsAppContact };
type InboxMessage = MessengerMessage | WhatsAppMessage;
type InboxTemplate = { id: string; name: string; language: string; status: string; category: string; components?: any[] };
const PAGE_SIZE = 100;

function timeLabel(value?: string | null) {
  if (!value) return '';
  const date = new Date(value);
  if (Number.isNaN(date.getTime())) return '';
  return date.toLocaleDateString() === new Date().toLocaleDateString()
    ? date.toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' })
    : date.toLocaleDateString([], { month: 'short', day: 'numeric' });
}
function initials(name: string) { return name.split(/\s+/).filter(Boolean).slice(0, 2).map((part) => part[0]).join('').toUpperCase() || '?'; }
function channelLabel(channel: Channel) { return channel === 'messenger' ? 'Messenger' : 'WhatsApp'; }
function messagePreview(message: InboxMessage) {
  if ('text' in message && message.text) return message.text;
  if (message.type === 'image') return 'Photo';
  if (message.type === 'video') return 'Video';
  if (message.type === 'audio') return 'Voice message';
  if (message.type === 'template') return 'Saved message';
  return 'Attachment';
}
function errorText(error: unknown) {
  const value = error instanceof Error ? error.message : '';
  return value && !/api|webhook|credential|token|configured|http|meta|graph/i.test(value) ? value : 'The message could not be sent. Please try again.';
}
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
  const canMessenger = hasCapability('messenger');
  const canWhatsApp = hasCapability('whatsapp');
  const [channelFilter, setChannelFilter] = useState<'all' | Channel>('all');
  const [unreadOnly, setUnreadOnly] = useState(false);
  const [search, setSearch] = useState('');
  const [selected, setSelected] = useState<InboxContact | null>(null);
  const [draft, setDraft] = useState('');
  const [busy, setBusy] = useState(false);
  const [sendError, setSendError] = useState('');
  const [templatesOpen, setTemplatesOpen] = useState(false);
  const [templateSelection, setTemplateSelection] = useState('');
  const [templateValues, setTemplateValues] = useState<Record<string, string>>({});
  const [newChatOpen, setNewChatOpen] = useState(false);
  const [newChatPhone, setNewChatPhone] = useState('');
  const [newChatName, setNewChatName] = useState('');
  const fileRef = useRef<HTMLInputElement>(null);
  const scrollRef = useRef<HTMLDivElement>(null);
  const bottomRef = useRef<HTMLDivElement>(null);
  const messengerQuery = useMessengerContacts({ search, filter: unreadOnly ? 'unread' : 'all', page: 1, pageSize: PAGE_SIZE }, canMessenger && (channelFilter === 'all' || channelFilter === 'messenger'));
  const whatsappQuery = useWhatsAppContacts({ search, filter: unreadOnly ? 'unread' : 'all', page: 1, pageSize: PAGE_SIZE }, canWhatsApp && (channelFilter === 'all' || channelFilter === 'whatsapp'));
  const messengerMessages = useMessengerMessages(selected?.channel === 'messenger' ? selected.contact.id : null, selected?.channel === 'messenger');
  const whatsappMessages = useWhatsAppMessages(selected?.channel === 'whatsapp' ? selected.contact.id : null, selected?.channel === 'whatsapp');
  const markMessengerRead = useMarkMessengerConversationRead();
  const markWhatsAppRead = useMarkWhatsAppConversationRead();
  const sendMessenger = useSendMessengerMessage();
  const sendMessengerMedia = useSendMessengerMediaMessage();
  const sendWhatsApp = useSendWhatsAppMessage();
  const sendWhatsAppMedia = useSendWhatsAppMediaMessage();
  const sendWhatsAppTemplate = useSendWhatsAppTemplate();
  const createWhatsAppConversation = useCreateWhatsAppConversation();
  const templatesQuery = useWhatsAppTemplates(templatesOpen);
  const templates = (templatesQuery.data?.data || []) as InboxTemplate[];
  const activeTemplate = templates.find((template) => `${template.name}:${template.language}` === templateSelection);
  const activeTemplateFields = templateFields(activeTemplate);

  const conversations = useMemo<InboxContact[]>(() => {
    const combined: InboxContact[] = [];
    if (channelFilter !== 'whatsapp' && canMessenger) (messengerQuery.data?.data || []).forEach((contact) => combined.push({ channel: 'messenger', contact }));
    if (channelFilter !== 'messenger' && canWhatsApp) (whatsappQuery.data?.data || []).forEach((contact) => combined.push({ channel: 'whatsapp', contact }));
    return combined.sort((a, b) => new Date(b.contact.lastMessageAt || b.contact.createdAt || 0).getTime() - new Date(a.contact.lastMessageAt || a.contact.createdAt || 0).getTime());
  }, [messengerQuery.data, whatsappQuery.data, channelFilter, canMessenger, canWhatsApp]);

  const messageQuery = selected?.channel === 'messenger' ? messengerMessages : whatsappMessages;
  const messages: InboxMessage[] = messageQuery.data?.data || [];
  const selectedContact = selected?.contact || null;
  const selectedId = selected?.contact.id;
  const messengerEnabled = canMessenger && channelFilter !== 'whatsapp';
  const whatsappEnabled = canWhatsApp && channelFilter !== 'messenger';
  const listPending = ((messengerEnabled && messengerQuery.isPending) || (whatsappEnabled && whatsappQuery.isPending));
  const listError = (!messengerEnabled || messengerQuery.isError) && (!whatsappEnabled || whatsappQuery.isError);
  const refreshing = messengerQuery.isFetching || whatsappQuery.isFetching;
  const anyConfigured = (!canMessenger || messengerQuery.data?.configured !== false) && (!canWhatsApp || whatsappQuery.data?.configured !== false);
  const sending = sendMessenger.isPending || sendMessengerMedia.isPending || sendWhatsApp.isPending || sendWhatsAppMedia.isPending || sendWhatsAppTemplate.isPending || busy;

  useEffect(() => {
    if (!selectedContact || selectedContact.unreadCount < 1) return;
    if (selected?.channel === 'messenger') markMessengerRead.mutate(selected.contact.id);
    else if (selected?.channel === 'whatsapp') markWhatsAppRead.mutate(selected.contact.id);
  }, [selected?.channel, selected?.contact.id, selectedContact?.unreadCount]);
  useEffect(() => { bottomRef.current?.scrollIntoView({ behavior: 'smooth' }); }, [selected?.channel, selectedId, messages.length]);

  const submitText = async () => {
    const text = draft.trim();
    if (!selected || !text || sending) return;
    setSendError(''); setBusy(true);
    try {
      if (selected.channel === 'messenger') await sendMessenger.mutateAsync({ contactId: selected.contact.id, text });
      else await sendWhatsApp.mutateAsync({ contactId: selected.contact.id, text });
      setDraft('');
    } catch (error) { setSendError(errorText(error)); }
    finally { setBusy(false); }
  };
  const sendFile = async (file?: File) => {
    if (!selected || !file) return;
    if (file.size > 16 * 1024 * 1024) { setSendError('Choose a file smaller than 16 MB.'); return; }
    setBusy(true); setSendError('');
    try {
      const dataUrl = await new Promise<string>((resolve, reject) => { const reader = new FileReader(); reader.onload = () => resolve(String(reader.result || '')); reader.onerror = () => reject(reader.error); reader.readAsDataURL(file); });
      if (selected.channel === 'messenger') await sendMessengerMedia.mutateAsync({ contactId: selected.contact.id, dataUrl, fileName: file.name, mimeType: file.type || 'application/octet-stream' });
      else await sendWhatsAppMedia.mutateAsync({ contactId: selected.contact.id, dataUrl, fileName: file.name, mimeType: file.type || 'application/octet-stream' });
    } catch (error) { setSendError(errorText(error)); }
    finally { setBusy(false); if (fileRef.current) fileRef.current.value = ''; }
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
      setSelected({ channel: 'whatsapp', contact }); setDraft(''); setNewChatPhone(''); setNewChatName(''); setNewChatOpen(false);
    } catch (error) { setSendError(errorText(error)); setNewChatOpen(false); }
  };

  if (!canMessenger && !canWhatsApp) return <div className="flex h-full items-center justify-center p-8 text-center"><div><MessageCircle className="mx-auto text-gray-300" size={42} /><h2 className="mt-4 text-lg font-black text-gray-800">Inbox is unavailable</h2><p className="mt-2 text-sm text-gray-500">Enable Messenger or WhatsApp to use the shared inbox.</p></div></div>;

  return <div className="flex h-full min-h-0 flex-col overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm lg:flex-row">
    <aside className={`${selected ? 'hidden lg:flex' : 'flex'} min-h-0 w-full shrink-0 flex-col lg:w-[360px] xl:w-[390px]`}>
      <div className="border-b border-slate-100 bg-white px-5 pb-4 pt-5">
        <div className="flex items-center justify-between"><div><p className="text-[11px] font-bold uppercase tracking-[.18em] text-indigo-600">Conversations</p><h1 className="mt-1 text-2xl font-black tracking-tight text-slate-900">Inbox</h1></div><div className="flex gap-2">{canWhatsApp && <button type="button" onClick={() => setNewChatOpen(true)} aria-label="Start WhatsApp chat" className="rounded-xl border border-emerald-200 p-2.5 text-emerald-700 transition hover:bg-emerald-50"><Plus size={17} /></button>}<button type="button" onClick={() => { messengerQuery.refetch(); whatsappQuery.refetch(); }} aria-label="Refresh inbox" className="rounded-xl border border-slate-200 p-2.5 text-slate-500 transition hover:border-indigo-200 hover:bg-indigo-50 hover:text-indigo-700"><RefreshCw size={17} className={refreshing ? 'animate-spin' : ''} /></button></div></div>
        <label className="mt-4 flex items-center gap-2.5 rounded-xl border border-slate-200 bg-slate-50 px-3.5 py-2.5 focus-within:border-indigo-300 focus-within:bg-white focus-within:ring-4 focus-within:ring-indigo-50"><Search size={17} className="shrink-0 text-slate-400" /><input value={search} onChange={(event) => setSearch(event.target.value)} placeholder="Search people or messages" className="min-w-0 flex-1 bg-transparent text-sm outline-none placeholder:text-slate-400" />{search && <button type="button" aria-label="Clear search" onClick={() => setSearch('')}><X size={15} className="text-slate-400" /></button>}</label>
        <div className="mt-3 flex items-center gap-2"><div className="flex flex-1 rounded-xl bg-slate-100 p-1">{(['all', 'messenger', 'whatsapp'] as const).filter((item) => item === 'all' || item === 'messenger' && canMessenger || item === 'whatsapp' && canWhatsApp).map((item) => <button key={item} type="button" onClick={() => setChannelFilter(item)} className={`flex-1 rounded-lg px-2 py-2 text-xs font-bold transition ${channelFilter === item ? 'bg-white text-slate-900 shadow-sm' : 'text-slate-500 hover:text-slate-800'}`}>{item === 'all' ? 'All' : item === 'messenger' ? 'Messenger' : 'WhatsApp'}</button>)}</div><button type="button" onClick={() => setUnreadOnly((value) => !value)} className={`rounded-xl px-3 py-2.5 text-xs font-bold transition ${unreadOnly ? 'bg-indigo-600 text-white' : 'border border-slate-200 text-slate-600 hover:bg-slate-50'}`}>Unread</button></div>
        <div className="mt-3 flex gap-2 text-[11px] font-semibold text-slate-500"><span className="rounded-full bg-indigo-50 px-2.5 py-1 text-indigo-700">{canMessenger ? 'Messenger connected' : 'Messenger unavailable'}</span><span className="rounded-full bg-emerald-50 px-2.5 py-1 text-emerald-700">{canWhatsApp ? 'WhatsApp connected' : 'WhatsApp unavailable'}</span></div>
      </div>
      <div className="min-h-0 flex-1 overflow-y-auto p-2">
        {listPending ? <div className="space-y-2 p-2">{Array.from({ length: 7 }).map((_, index) => <div key={index} className="flex animate-pulse gap-3 rounded-xl p-3"><div className="h-11 w-11 rounded-full bg-slate-100" /><div className="flex-1 space-y-2 py-1"><div className="h-3 w-2/3 rounded bg-slate-100" /><div className="h-3 w-full rounded bg-slate-100" /></div></div>)}</div>
          : listError ? <div className="p-6 text-center"><AlertCircle className="mx-auto text-red-400" /><p className="mt-2 text-sm font-bold text-slate-700">Could not load conversations</p><button type="button" onClick={() => { messengerQuery.refetch(); whatsappQuery.refetch(); }} className="mt-3 text-xs font-bold text-indigo-600">Try again</button></div>
          : conversations.length === 0 ? <div className="px-6 py-14 text-center"><div className="mx-auto flex h-12 w-12 items-center justify-center rounded-2xl bg-slate-100 text-slate-400"><MessageCircle size={22} /></div><p className="mt-4 text-sm font-bold text-slate-700">No conversations found</p><p className="mt-1 text-xs leading-relaxed text-slate-400">New Messenger and WhatsApp messages will appear here.</p></div>
          : conversations.map(({ channel, contact }) => <button key={`${channel}:${contact.id}`} type="button" onClick={() => { setSelected({ channel, contact }); setDraft(''); setSendError(''); }} className={`flex w-full items-center gap-3 rounded-xl p-3 text-left transition ${selected?.channel === channel && selected.contact.id === contact.id ? 'bg-indigo-50 ring-1 ring-indigo-100' : 'hover:bg-slate-50'}`}>
            <div className="relative shrink-0">{'profilePictureUrl' in contact && contact.profilePictureUrl ? <img src={contact.profilePictureUrl} alt="" className="h-11 w-11 rounded-full object-cover" /> : <div className={`flex h-11 w-11 items-center justify-center rounded-full text-xs font-black ${channel === 'messenger' ? 'bg-blue-100 text-blue-700' : 'bg-emerald-100 text-emerald-700'}`}>{initials(contact.name)}</div>}<span className={`absolute -bottom-0.5 -right-0.5 flex h-5 w-5 items-center justify-center rounded-full border-2 border-white text-white ${channel === 'messenger' ? 'bg-blue-600' : 'bg-emerald-600'}`}>{channel === 'messenger' ? <MessageCircle size={10} /> : <Smartphone size={10} />}</span></div>
            <div className="min-w-0 flex-1"><div className="flex items-center gap-2"><p className={`min-w-0 flex-1 truncate text-sm ${contact.unreadCount ? 'font-black text-slate-900' : 'font-bold text-slate-700'}`}>{contact.name}</p><span className="shrink-0 text-[10px] text-slate-400">{timeLabel(contact.lastMessageAt)}</span></div><div className="mt-1 flex items-center gap-2"><span className={`shrink-0 rounded-md px-1.5 py-0.5 text-[9px] font-black uppercase tracking-wide ${channel === 'messenger' ? 'bg-blue-50 text-blue-700' : 'bg-emerald-50 text-emerald-700'}`}>{channel === 'messenger' ? 'Messenger' : 'WhatsApp'}</span><p className="min-w-0 flex-1 truncate text-xs text-slate-500">{contact.lastMessagePreview || (channel === 'whatsapp' ? (contact as WhatsAppContact).phoneNumber : 'Conversation')}</p>{contact.unreadCount > 0 && <span className="flex h-5 min-w-5 items-center justify-center rounded-full bg-indigo-600 px-1 text-[10px] font-black text-white">{contact.unreadCount > 99 ? '99+' : contact.unreadCount}</span>}</div></div>
          </button>)}
      </div>
    </aside>
    <section className={`${selected ? 'flex' : 'hidden lg:flex'} min-h-0 min-w-0 flex-1 flex-col bg-[#f7f8fc]`}>
      {!selected || !selectedContact ? <div className="flex flex-1 items-center justify-center p-8 text-center"><div><div className="mx-auto flex h-16 w-16 items-center justify-center rounded-2xl bg-gradient-to-br from-indigo-600 to-violet-500 text-white shadow-lg shadow-indigo-200"><MessageCircle size={28} /></div><h2 className="mt-5 text-xl font-black text-slate-900">Your conversations, together</h2><p className="mt-2 max-w-sm text-sm leading-relaxed text-slate-500">Choose a conversation to read and reply across Messenger and WhatsApp.</p>{!anyConfigured && <div className="mt-4 flex justify-center gap-2"><Link to="/settings?tab=messenger" className="rounded-lg bg-blue-600 px-3 py-2 text-xs font-bold text-white">Set up Messenger</Link><Link to="/settings?tab=whatsapp" className="rounded-lg bg-emerald-600 px-3 py-2 text-xs font-bold text-white">Set up WhatsApp</Link></div>}</div></div> : <>
        <header className="flex min-h-[72px] shrink-0 items-center gap-3 border-b border-slate-200 bg-white px-4 sm:px-6"><button type="button" onClick={() => { setSelected(null); setDraft(''); }} aria-label="Back to conversations" className="rounded-lg p-2 text-slate-500 hover:bg-slate-100 lg:hidden"><ArrowLeft size={19} /></button><div className={`flex h-10 w-10 shrink-0 items-center justify-center rounded-full text-xs font-black ${selected.channel === 'messenger' ? 'bg-blue-100 text-blue-700' : 'bg-emerald-100 text-emerald-700'}`}>{initials(selectedContact.name)}</div><div className="min-w-0 flex-1"><h2 className="truncate text-sm font-black text-slate-900">{selectedContact.name}</h2><p className="mt-0.5 text-xs text-slate-500">{channelLabel(selected.channel)}{selected.channel === 'whatsapp' ? ` · +${(selectedContact as WhatsAppContact).phoneNumber}` : (selectedContact as MessengerContact).canReply ? ' · Ready to reply' : ' · Waiting for customer'}</p></div>{selected.channel === 'whatsapp' && <button type="button" onClick={() => { setTemplatesOpen(true); setTemplateSelection(''); setTemplateValues({}); }} className="rounded-lg border border-emerald-200 px-3 py-2 text-xs font-bold text-emerald-700 hover:bg-emerald-50">Saved message</button>}<span className={`hidden rounded-full px-3 py-1.5 text-[10px] font-black uppercase tracking-wide sm:inline-flex ${selected.channel === 'messenger' ? 'bg-blue-50 text-blue-700' : 'bg-emerald-50 text-emerald-700'}`}>{selected.channel}</span></header>
        {selected.channel === 'messenger' && !(selectedContact as MessengerContact).canReply && <div className="border-b border-amber-100 bg-amber-50 px-4 py-2 text-center text-xs font-bold text-amber-800">You can reply after this customer sends a new message.</div>}
        <div ref={scrollRef} className="min-h-0 flex-1 overflow-y-auto px-4 py-5 sm:px-8">{messageQuery.isPending ? <div className="flex h-full items-center justify-center"><Loader2 className="animate-spin text-indigo-600" /></div> : messageQuery.isError ? <div className="mx-auto mt-8 max-w-md rounded-2xl bg-white p-5 text-center shadow-sm"><AlertCircle className="mx-auto text-red-400" /><p className="mt-2 text-sm font-bold text-red-700">Messages could not be loaded</p><button type="button" onClick={() => messageQuery.refetch()} className="mt-2 text-xs font-bold text-indigo-600">Try again</button></div> : messages.length === 0 ? <div className="flex h-full items-center justify-center text-sm text-slate-400">No messages yet. Send the first reply below.</div> : <div className="mx-auto max-w-3xl space-y-3">{messages.map((message) => {
          const outgoing = message.direction === 'outbound';
          const mediaUrl = 'mediaUrl' in message ? message.mediaUrl : message.attachmentUrl;
          const caption = 'caption' in message ? message.caption : '';
          const body = message.text || caption;
          return <div key={message.id} className={`flex ${outgoing ? 'justify-end' : 'justify-start'}`}><div className={`max-w-[84%] rounded-2xl px-3.5 py-2.5 shadow-sm sm:max-w-[70%] ${outgoing ? 'rounded-br-md bg-indigo-600 text-white' : 'rounded-bl-md border border-slate-100 bg-white text-slate-800'}`}>{mediaUrl && (message.type === 'image' || message.mimeType?.startsWith('image/')) ? <a href={mediaUrl} target="_blank" rel="noreferrer"><img src={mediaUrl} alt={body || 'Shared image'} className="mb-2 max-h-72 max-w-full rounded-xl object-contain" /></a> : mediaUrl ? <a href={mediaUrl} target="_blank" rel="noreferrer" className={`mb-2 flex items-center gap-2 rounded-xl p-2 text-xs font-bold ${outgoing ? 'bg-white/15' : 'bg-slate-50'}`}><FileText size={17} />{'fileName' in message ? message.fileName || 'Open attachment' : 'Open attachment'}</a> : null}{body && <p className="whitespace-pre-wrap break-words text-sm leading-relaxed">{body}</p>}{!body && !mediaUrl && <p className="text-sm">{messagePreview(message)}</p>}<div className={`mt-1 flex items-center justify-end gap-1 text-[10px] ${outgoing ? 'text-white/70' : 'text-slate-400'}`}><span>{timeLabel(message.messageAt)}</span>{outgoing && (message.status === 'read' || message.status === 'delivered' ? <><Check size={12} /><Check size={12} /></> : message.status === 'failed' ? <AlertCircle size={12} /> : <Check size={12} />)}</div>{message.errorMessage && <p className="mt-1 text-[10px] text-red-200">{message.errorMessage}</p>}</div></div>;
        })}<div ref={bottomRef} /></div>}</div>
        <footer className="shrink-0 border-t border-slate-200 bg-white px-3 py-3 sm:px-5"><input ref={fileRef} type="file" className="hidden" accept="image/*,video/*,audio/*,.pdf,.doc,.docx,.xls,.xlsx,.zip,.txt" onChange={(event) => sendFile(event.target.files?.[0])} />{sendError && <div className="mx-auto mb-2 flex max-w-3xl items-center justify-between rounded-lg bg-red-50 px-3 py-2 text-xs font-semibold text-red-700">{sendError}<button type="button" onClick={() => setSendError('')} aria-label="Dismiss error"><X size={14} /></button></div>}<div className="mx-auto flex max-w-3xl items-end gap-2"><button type="button" disabled={sending || selected.channel === 'messenger' && !(selectedContact as MessengerContact).canReply} onClick={() => fileRef.current?.click()} aria-label="Attach file" className="rounded-xl p-2.5 text-slate-500 hover:bg-slate-100 disabled:opacity-40"><Paperclip size={19} /></button><div className="flex min-h-11 min-w-0 flex-1 items-end rounded-2xl border border-slate-200 bg-slate-50 px-3 py-2 focus-within:border-indigo-300 focus-within:bg-white focus-within:ring-4 focus-within:ring-indigo-50"><textarea value={draft} onChange={(event) => setDraft(event.target.value)} onKeyDown={(event) => { if (event.key === 'Enter' && !event.shiftKey) { event.preventDefault(); void submitText(); } }} disabled={sending || selected.channel === 'messenger' && !(selectedContact as MessengerContact).canReply} rows={1} placeholder={selected.channel === 'messenger' && !(selectedContact as MessengerContact).canReply ? 'Waiting for customer' : 'Write a reply…'} className="max-h-32 min-h-6 w-full resize-none bg-transparent text-sm leading-6 outline-none disabled:cursor-not-allowed" /></div><button type="button" onClick={() => void submitText()} disabled={!draft.trim() || sending || selected.channel === 'messenger' && !(selectedContact as MessengerContact).canReply} aria-label="Send reply" className="flex h-11 w-11 shrink-0 items-center justify-center rounded-xl bg-indigo-600 text-white shadow-sm transition hover:bg-indigo-700 disabled:cursor-not-allowed disabled:opacity-40">{sending ? <Loader2 size={18} className="animate-spin" /> : <Send size={18} />}</button></div><p className="mx-auto mt-2 max-w-3xl text-[10px] text-slate-400">Enter to send · Shift + Enter for a new line · <ImageIcon size={11} className="inline" /> Attachments supported</p></footer>
        {templatesOpen && <div className="fixed inset-0 z-[100] flex items-center justify-center bg-slate-950/40 p-4 backdrop-blur-sm" onMouseDown={(event) => { if (event.target === event.currentTarget) setTemplatesOpen(false); }}><div className="w-full max-w-lg rounded-2xl bg-white p-5 shadow-2xl"><div className="flex items-center justify-between"><div><h3 className="text-lg font-black text-slate-900">Send a saved message</h3><p className="mt-1 text-xs text-slate-500">Choose an approved WhatsApp template.</p></div><button type="button" onClick={() => setTemplatesOpen(false)} className="rounded-lg p-2 text-slate-400 hover:bg-slate-100"><X size={18} /></button></div>{templatesQuery.isPending ? <div className="py-10 text-center"><Loader2 className="mx-auto animate-spin text-emerald-600" /></div> : templatesQuery.isError ? <p className="mt-4 rounded-lg bg-red-50 p-3 text-sm text-red-700">Could not load templates. Try again from WhatsApp.</p> : <><label className="mt-5 block text-xs font-bold text-slate-700">Template<select value={templateSelection} onChange={(event) => { setTemplateSelection(event.target.value); setTemplateValues({}); }} className="mt-1.5 w-full rounded-xl border border-slate-200 px-3 py-2.5 text-sm outline-none focus:border-emerald-400"><option value="">Choose a template</option>{templates.filter((template) => template.status.toLowerCase() === 'approved').map((template) => <option key={`${template.name}:${template.language}`} value={`${template.name}:${template.language}`}>{template.name} · {template.language}</option>)}</select></label>{activeTemplateFields.map((field, index) => <label key={field.key} className="mt-3 block text-xs font-bold text-slate-700">Message detail {index + 1}<input value={templateValues[field.key] || ''} onChange={(event) => setTemplateValues((current) => ({ ...current, [field.key]: event.target.value }))} className="mt-1.5 w-full rounded-xl border border-slate-200 px-3 py-2.5 text-sm font-normal outline-none focus:border-emerald-400" placeholder={`Value for {{${field.placeholder}}}`} /></label>)}<button type="button" disabled={!activeTemplate || activeTemplateFields.some((field) => !templateValues[field.key]?.trim()) || sendWhatsAppTemplate.isPending} onClick={() => void submitTemplate()} className="mt-5 flex w-full items-center justify-center gap-2 rounded-xl bg-emerald-600 px-4 py-3 text-sm font-black text-white hover:bg-emerald-700 disabled:opacity-50">{sendWhatsAppTemplate.isPending && <Loader2 size={16} className="animate-spin" />}Send template</button></>}</div></div>}
        {newChatOpen && <div className="fixed inset-0 z-[100] flex items-center justify-center bg-slate-950/40 p-4 backdrop-blur-sm" onMouseDown={(event) => { if (event.target === event.currentTarget) setNewChatOpen(false); }}><form onSubmit={(event) => { event.preventDefault(); void startWhatsAppChat(); }} className="w-full max-w-md rounded-2xl bg-white p-5 shadow-2xl"><div className="flex items-center justify-between"><div><h3 className="text-lg font-black text-slate-900">New WhatsApp chat</h3><p className="mt-1 text-xs text-slate-500">Start a conversation with a customer.</p></div><button type="button" onClick={() => setNewChatOpen(false)} className="rounded-lg p-2 text-slate-400 hover:bg-slate-100"><X size={18} /></button></div><label className="mt-5 block text-xs font-bold text-slate-700">Phone number<input autoFocus required value={newChatPhone} onChange={(event) => setNewChatPhone(event.target.value)} className="mt-1.5 w-full rounded-xl border border-slate-200 px-3 py-2.5 text-sm font-normal outline-none focus:border-emerald-400" placeholder="8801XXXXXXXXX" /></label><label className="mt-3 block text-xs font-bold text-slate-700">Name <span className="font-normal text-slate-400">optional</span><input value={newChatName} onChange={(event) => setNewChatName(event.target.value)} className="mt-1.5 w-full rounded-xl border border-slate-200 px-3 py-2.5 text-sm font-normal outline-none focus:border-emerald-400" placeholder="Customer name" /></label><button type="submit" disabled={!newChatPhone.replace(/\D/g, '') || createWhatsAppConversation.isPending} className="mt-5 flex w-full items-center justify-center gap-2 rounded-xl bg-emerald-600 px-4 py-3 text-sm font-black text-white hover:bg-emerald-700 disabled:opacity-50">{createWhatsAppConversation.isPending && <Loader2 size={16} className="animate-spin" />}Start chat</button></form></div>}
      </>}
    </section>
  </div>;
};

export default Inbox;
