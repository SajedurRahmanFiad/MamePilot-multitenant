import React, { useEffect, useMemo, useRef, useState } from 'react';
import { AlertCircle, ArrowLeft, AudioLines, Check, CircleHelp, FileText, Heart, Image as ImageIcon, Laugh, Loader2, MessageCircle, Paperclip, Plus, RefreshCw, Search, Send, StopCircle, ThumbsUp, X } from 'lucide-react';
import type { MessengerContact, MessengerMessage, WhatsAppContact, WhatsAppMessage } from '../types';
import { useMessengerContacts, useMessengerMessages, useWhatsAppContacts, useWhatsAppMessages, useWhatsAppTemplates } from '../src/hooks/useQueries';
import { useCreateWhatsAppConversation, useMarkMessengerConversationRead, useMarkWhatsAppConversationRead, useSendMessengerMediaMessage, useSendMessengerMessage, useSendMessengerReaction, useSendWhatsAppMediaMessage, useSendWhatsAppMessage, useSendWhatsAppReaction, useSendWhatsAppTemplate } from '../src/hooks/useMutations';
import { useCapabilities } from '../src/hooks/useCapabilities';
import { Link } from 'react-router-dom';

type Channel = 'messenger' | 'whatsapp';
type InboxContact = { channel: Channel; contact: MessengerContact | WhatsAppContact };
type InboxMessage = MessengerMessage | WhatsAppMessage;
type InboxTemplate = { id: string; name: string; language: string; status: string; category: string; components?: any[] };
type QueuedAttachment = { id: string; file: File; previewUrl: string; voice: boolean };
const PAGE_SIZE = 100;
const QUICK_REACTIONS = [
  { value: '❤️', label: 'Love', Icon: Heart },
  { value: '👍', label: 'Like', Icon: ThumbsUp },
  { value: '😂', label: 'Laugh', Icon: Laugh },
  { value: '😮', label: 'Surprise', Icon: CircleHelp },
];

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
  const [attachments, setAttachments] = useState<QueuedAttachment[]>([]);
  const [recording, setRecording] = useState(false);
  const [busy, setBusy] = useState(false);
  const [sendError, setSendError] = useState('');
  const [templatesOpen, setTemplatesOpen] = useState(false);
  const [templateSelection, setTemplateSelection] = useState('');
  const [templateValues, setTemplateValues] = useState<Record<string, string>>({});
  const [newChatOpen, setNewChatOpen] = useState(false);
  const [newChatPhone, setNewChatPhone] = useState('');
  const [newChatName, setNewChatName] = useState('');
  const fileRef = useRef<HTMLInputElement>(null);
  const recorderRef = useRef<MediaRecorder | null>(null);
  const audioContextRef = useRef<AudioContext | null>(null);
  const spectrumFrameRef = useRef<number>(0);
  const spectrumCanvasRef = useRef<HTMLCanvasElement>(null);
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
  const sendMessengerReaction = useSendMessengerReaction();
  const sendWhatsApp = useSendWhatsAppMessage();
  const sendWhatsAppMedia = useSendWhatsAppMediaMessage();
  const sendWhatsAppReaction = useSendWhatsAppReaction();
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
  const unreadConversationsCount = conversations.filter(({ contact }) => contact.unreadCount > 0).length;

  useEffect(() => {
    if (!selectedContact || selectedContact.unreadCount < 1) return;
    if (selected?.channel === 'messenger') markMessengerRead.mutate(selected.contact.id);
    else if (selected?.channel === 'whatsapp') markWhatsAppRead.mutate(selected.contact.id);
  }, [selected?.channel, selected?.contact.id, selectedContact?.unreadCount]);
  useEffect(() => { bottomRef.current?.scrollIntoView({ behavior: 'smooth' }); }, [selected?.channel, selectedId, messages.length]);

  const submitMessage = async () => {
    const text = draft.trim();
    if (!selected || (!text && attachments.length === 0) || sending) return;
    setSendError(''); setBusy(true);
    const queued = attachments;
    try {
      if (text) {
        if (selected.channel === 'messenger') await sendMessenger.mutateAsync({ contactId: selected.contact.id, text });
        else await sendWhatsApp.mutateAsync({ contactId: selected.contact.id, text });
      }
      setDraft('');
      for (const item of queued) {
        const dataUrl = await new Promise<string>((resolve, reject) => { const reader = new FileReader(); reader.onload = () => resolve(String(reader.result || '')); reader.onerror = () => reject(reader.error); reader.readAsDataURL(item.file); });
        if (selected.channel === 'messenger') await sendMessengerMedia.mutateAsync({ contactId: selected.contact.id, dataUrl, fileName: item.file.name, mimeType: item.file.type || 'application/octet-stream' });
        else await sendWhatsAppMedia.mutateAsync({ contactId: selected.contact.id, dataUrl, fileName: item.file.name, mimeType: item.file.type || 'application/octet-stream' });
        URL.revokeObjectURL(item.previewUrl);
        setAttachments((current) => current.filter((attachment) => attachment.id !== item.id));
      }
    } catch (error) { setSendError(errorText(error)); }
    finally { setBusy(false); }
  };
  const queueFiles = (files: FileList | null) => {
    if (!files) return;
    const incoming = Array.from(files);
    const tooLarge = incoming.find((file) => file.size > 16 * 1024 * 1024);
    if (tooLarge) { setSendError('Each attachment must be 16 MB or smaller.'); return; }
    setSendError('');
    setAttachments((current) => [...current, ...incoming.map((file) => ({ id: crypto.randomUUID(), file, previewUrl: URL.createObjectURL(file), voice: false }))]);
    if (fileRef.current) fileRef.current.value = '';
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
      recorder.ondataavailable = (event) => { if (event.data.size) chunks.push(event.data); };
      recorder.onstop = () => {
        const mimeType = recorder.mimeType || 'audio/webm';
        const blob = new Blob(chunks, { type: mimeType });
        const extension = mimeType.includes('ogg') ? 'ogg' : mimeType.includes('mp4') ? 'm4a' : 'webm';
        const file = new File([blob], `voice-message.${extension}`, { type: mimeType });
        setAttachments((current) => [...current, { id: crypto.randomUUID(), file, previewUrl: URL.createObjectURL(file), voice: true }]);
        stream.getTracks().forEach((track) => track.stop());
        void context.close(); audioContextRef.current = null; setRecording(false);
      };
      recorder.start(); setRecording(true);
      const canvas = spectrumCanvasRef.current;
      const draw = () => {
        if (!canvas || recorder.state !== 'recording') return;
        const ctx = canvas.getContext('2d'); if (!ctx) return;
        const bins = new Uint8Array(analyser.frequencyBinCount); analyser.getByteFrequencyData(bins);
        const image = ctx.getImageData(1, 0, canvas.width - 1, canvas.height); ctx.putImageData(image, 0, 0);
        const x = canvas.width - 1;
        for (let y = 0; y < canvas.height; y++) {
          const index = Math.min(bins.length - 1, Math.floor((1 - y / canvas.height) * bins.length));
          const strength = bins[index] / 255; ctx.fillStyle = `hsl(${225 - strength * 185} ${35 + strength * 55}% ${18 + strength * 55}%)`; ctx.fillRect(x, y, 1, 1);
        }
        spectrumFrameRef.current = requestAnimationFrame(draw);
      };
      spectrumFrameRef.current = requestAnimationFrame(draw);
    } catch (error) { setSendError(error instanceof Error ? error.message : 'Allow microphone access to record a voice message.'); }
  };
  const stopRecording = () => { if (recorderRef.current?.state === 'recording') recorderRef.current.stop(); cancelAnimationFrame(spectrumFrameRef.current); };
  const setReaction = async (message: InboxMessage, reaction: string) => {
    if (!selected) return;
    try {
      if (selected.channel === 'messenger') await sendMessengerReaction.mutateAsync({ contactId: selected.contact.id, messageId: message.id, reaction });
      else await sendWhatsAppReaction.mutateAsync({ contactId: selected.contact.id, messageId: message.id, reaction });
    } catch (error) { setSendError(errorText(error)); }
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

  return <div className="flex h-full min-h-0 flex-col overflow-hidden rounded-none border-0 bg-white shadow-none lg:flex-row lg:rounded-3xl lg:border lg:border-slate-200/90 lg:shadow-xs">
    <aside className={`${selected ? 'hidden lg:flex' : 'flex'} min-h-0 w-full shrink-0 flex-col lg:w-[320px] xl:w-[340px]`}>
      <div className="space-y-2.5 border-b border-slate-100 bg-white p-3.5">
        <div className="flex items-center justify-between gap-2"><span className="text-xs font-bold uppercase tracking-wider text-slate-400">Conversations</span><div className="flex items-center gap-2"><span className="text-[11px] font-mono text-slate-400">{conversations.length} total</span>{canWhatsApp && <button type="button" onClick={() => setNewChatOpen(true)} aria-label="Start WhatsApp chat" className="rounded-lg p-1.5 text-slate-500 transition hover:bg-slate-100 hover:text-slate-900"><Plus size={15} /></button>}<button type="button" onClick={() => { messengerQuery.refetch(); whatsappQuery.refetch(); }} aria-label="Refresh inbox" className="rounded-lg p-1.5 text-slate-500 transition hover:bg-slate-100 hover:text-slate-900"><RefreshCw size={14} className={refreshing ? 'animate-spin' : ''} /></button></div></div>
        <label className="relative flex items-center"><Search size={14} className="pointer-events-none absolute left-3 text-slate-400" /><input value={search} onChange={(event) => setSearch(event.target.value)} placeholder="Search conversations..." className="w-full rounded-xl border border-slate-200 bg-slate-50 py-1.5 pl-8 pr-3 text-xs text-slate-900 outline-none transition-all placeholder:text-slate-400 focus:border-[var(--primary-medium,#3c5a82)] focus:bg-white focus:ring-2 focus:ring-[var(--primary-medium,#3c5a82)]" />{search && <button type="button" aria-label="Clear search" onClick={() => setSearch('')} className="absolute right-2 rounded p-1 text-slate-400 hover:text-slate-700"><X size={13} /></button>}</label>
        <div className="flex items-center gap-1 overflow-x-auto pb-0.5">{([{ id: false, label: 'All', count: conversations.length }, { id: true, label: 'Unread', count: unreadConversationsCount }] as const).map((tab) => <button key={tab.label} type="button" onClick={() => setUnreadOnly(tab.id)} aria-pressed={unreadOnly === tab.id} className={`flex shrink-0 items-center gap-1 rounded-lg px-2 py-1 text-xs font-semibold transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[var(--primary-medium,#3c5a82)] focus-visible:ring-offset-2 ${unreadOnly === tab.id ? 'bg-[var(--primary-color,#0f2f57)] text-white shadow-xs' : 'text-slate-500 hover:bg-slate-100 hover:text-slate-900'}`}><span>{tab.label}</span><span className={`rounded-md px-1 text-[10px] font-mono ${unreadOnly === tab.id ? 'bg-[var(--primary-dark,#0c203b)] text-white/90' : 'bg-slate-100 text-slate-500'}`}>{tab.count}</span></button>)}</div>
        <div className="grid grid-cols-2 gap-1.5">{([{ id: 'messenger', label: 'Messenger', icon: '/channel-icons/messenger.png', enabled: canMessenger }, { id: 'whatsapp', label: 'WhatsApp', icon: '/channel-icons/whatsapp.png', enabled: canWhatsApp }] as const).filter((channel) => channel.enabled).map((channel) => { const active = channelFilter === channel.id; return <button key={channel.id} type="button" onClick={() => setChannelFilter(active ? 'all' : channel.id)} aria-pressed={active} className={`flex items-center justify-center gap-1.5 rounded-lg border px-2 py-1.5 text-xs font-semibold transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[var(--primary-medium,#3c5a82)] focus-visible:ring-offset-2 ${active ? 'border-[var(--primary-color,#0f2f57)] bg-[var(--primary-color,#0f2f57)] text-white' : 'border-slate-200 bg-white text-slate-600 hover:bg-slate-50'}`}><img src={channel.icon} alt="" className="h-4 w-4 rounded-full object-cover" /><span>{channel.label}</span></button>; })}</div>
      </div>
      <div className="min-h-0 flex-1 divide-y divide-slate-100 overflow-y-auto">
        {listPending ? <div className="space-y-2 p-2">{Array.from({ length: 7 }).map((_, index) => <div key={index} className="flex animate-pulse gap-3 rounded-xl p-3"><div className="h-11 w-11 rounded-full bg-slate-100" /><div className="flex-1 space-y-2 py-1"><div className="h-3 w-2/3 rounded bg-slate-100" /><div className="h-3 w-full rounded bg-slate-100" /></div></div>)}</div>
          : listError ? <div className="p-6 text-center"><AlertCircle className="mx-auto text-red-400" /><p className="mt-2 text-sm font-bold text-slate-700">Could not load conversations</p><button type="button" onClick={() => { messengerQuery.refetch(); whatsappQuery.refetch(); }} className="mt-3 text-xs font-bold text-[var(--primary-color,#0f2f57)]">Try again</button></div>
          : conversations.length === 0 ? <div className="px-6 py-14 text-center"><div className="mx-auto flex h-12 w-12 items-center justify-center rounded-2xl bg-slate-100 text-slate-400"><MessageCircle size={22} /></div><p className="mt-4 text-sm font-bold text-slate-700">No conversations found</p><p className="mt-1 text-xs leading-relaxed text-slate-400">New Messenger and WhatsApp messages will appear here.</p></div>
          : conversations.map(({ channel, contact }) => { const isSelected = selected?.channel === channel && selected.contact.id === contact.id; const channelIcon = channel === 'messenger' ? '/channel-icons/messenger.png' : '/channel-icons/whatsapp.png'; return <button key={`${channel}:${contact.id}`} type="button" onClick={() => { setSelected({ channel, contact }); setDraft(''); setSendError(''); }} aria-current={isSelected ? 'true' : undefined} className={`relative flex w-full items-center gap-3 p-3 text-left transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-[var(--primary-medium,#3c5a82)] ${isSelected ? 'bg-[var(--primary-soft,#ebf4ff)] ring-1 ring-inset ring-[var(--primary-medium,#3c5a82)]' : contact.unreadCount ? 'bg-white hover:bg-slate-50/80' : 'bg-slate-100/60 hover:bg-slate-50/80'}`}>
            <div className="relative mt-0.5 shrink-0">{'profilePictureUrl' in contact && contact.profilePictureUrl ? <img src={contact.profilePictureUrl} alt="" className="h-10 w-10 rounded-full object-cover" /> : <div className="flex h-10 w-10 items-center justify-center rounded-full border border-slate-200/80 bg-slate-100 text-xs font-semibold text-slate-500">{initials(contact.name)}</div>}<img src={channelIcon} alt="" className="absolute -bottom-1 -right-1 h-5 w-5 rounded-full border-2 border-white object-cover" /></div>
            <div className="flex min-w-0 flex-1 flex-col gap-1"><div className="flex items-center justify-between gap-2"><p className="truncate text-xs font-bold text-slate-900">{contact.name}</p><div className="flex shrink-0 items-center gap-1.5"><span className="font-mono text-[10px] text-slate-400">{timeLabel(contact.lastMessageAt)}</span>{contact.unreadCount > 0 && <span className="flex h-4 min-w-4 items-center justify-center rounded-full bg-[var(--primary-color,#0f2f57)] px-1 text-[9px] font-bold text-white">{contact.unreadCount > 99 ? '99+' : contact.unreadCount}</span>}</div></div><p className={`truncate text-xs leading-snug ${contact.unreadCount ? 'font-bold text-slate-900' : 'text-slate-500'}`}>{contact.lastMessagePreview || (channel === 'whatsapp' ? (contact as WhatsAppContact).phoneNumber : 'Conversation')}</p><div className="flex items-center gap-2 truncate pt-0.5"><span className={`inline-flex items-center rounded-full px-2 py-0.5 text-[9px] font-semibold uppercase tracking-wide ${channel === 'messenger' ? 'bg-blue-50 text-blue-700' : 'bg-emerald-50 text-emerald-700'}`}>{channelLabel(channel)}</span></div></div>
          </button>; })}
      </div>
    </aside>
    <section className={`${selected ? 'flex' : 'hidden lg:flex'} min-h-0 min-w-0 flex-1 flex-col bg-slate-50/50`}>
      {!selected || !selectedContact ? <div className="flex flex-1 items-center justify-center p-8 text-center"><div><div className="mx-auto flex h-16 w-16 items-center justify-center rounded-2xl text-white shadow-sm" style={{ backgroundColor: 'var(--primary-color, #0f2f57)' }}><MessageCircle size={28} /></div><h2 className="mt-5 text-xl font-black text-slate-900">Your conversations, together</h2><p className="mt-2 max-w-sm text-sm leading-relaxed text-slate-500">Choose a conversation to read and reply across Messenger and WhatsApp.</p>{!anyConfigured && <div className="mt-4 flex justify-center gap-2"><Link to="/settings?tab=connections" className="rounded-lg bg-[var(--primary-color,#0f2f57)] px-3 py-2 text-xs font-bold text-white hover:bg-[var(--primary-dark,#0c203b)] focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[var(--primary-medium,#3c5a82)] focus-visible:ring-offset-2">Connect a messaging account</Link></div>}</div></div> : <>
        <header className="flex min-h-[72px] shrink-0 items-center gap-3 border-b border-slate-200 bg-white px-4 sm:px-6"><button type="button" onClick={() => { setSelected(null); setDraft(''); }} aria-label="Back to conversations" className="rounded-lg p-2 text-slate-500 hover:bg-slate-100 lg:hidden"><ArrowLeft size={19} /></button><div className={`flex h-10 w-10 shrink-0 items-center justify-center rounded-full text-xs font-black ${selected.channel === 'messenger' ? 'bg-blue-100 text-blue-700' : 'bg-emerald-100 text-emerald-700'}`}>{initials(selectedContact.name)}</div><div className="min-w-0 flex-1"><h2 className="truncate text-sm font-black text-slate-900">{selectedContact.name}</h2><p className="mt-0.5 text-xs text-slate-500">{channelLabel(selected.channel)}{selected.channel === 'whatsapp' ? ` · +${(selectedContact as WhatsAppContact).phoneNumber}` : (selectedContact as MessengerContact).canReply ? ' · Ready to reply' : ' · Waiting for customer'}</p></div>{selected.channel === 'whatsapp' && <button type="button" onClick={() => { setTemplatesOpen(true); setTemplateSelection(''); setTemplateValues({}); }} className="rounded-lg border border-emerald-200 px-3 py-2 text-xs font-bold text-emerald-700 hover:bg-emerald-50">Saved message</button>}<span className={`hidden rounded-full px-3 py-1.5 text-[10px] font-black uppercase tracking-wide sm:inline-flex ${selected.channel === 'messenger' ? 'bg-blue-50 text-blue-700' : 'bg-emerald-50 text-emerald-700'}`}>{selected.channel}</span></header>
        {selected.channel === 'messenger' && !(selectedContact as MessengerContact).canReply && <div className="border-b border-amber-100 bg-amber-50 px-4 py-2 text-center text-xs font-bold text-amber-800">You can reply after this customer sends a new message.</div>}
        <div ref={scrollRef} className="min-h-0 flex-1 overflow-y-auto px-4 py-5 sm:px-8">{messageQuery.isPending ? <div className="flex h-full items-center justify-center"><Loader2 className="animate-spin text-[var(--primary-color,#0f2f57)]" /></div> : messageQuery.isError ? <div className="mx-auto mt-8 max-w-md rounded-2xl bg-white p-5 text-center shadow-sm"><AlertCircle className="mx-auto text-red-400" /><p className="mt-2 text-sm font-bold text-red-700">Messages could not be loaded</p><button type="button" onClick={() => messageQuery.refetch()} className="mt-2 text-xs font-bold text-[var(--primary-color,#0f2f57)]">Try again</button></div> : messages.length === 0 ? <div className="flex h-full items-center justify-center text-sm text-slate-400">No messages yet. Send the first reply below.</div> : <div className="mx-auto max-w-3xl space-y-3">{messages.map((message) => {
          const outgoing = message.direction === 'outbound';
          const mediaUrl = 'mediaUrl' in message ? message.mediaUrl : message.attachmentUrl;
          const caption = 'caption' in message ? message.caption : '';
          const body = message.text || caption;
          const reaction = 'reaction' in message ? message.reaction : '';
          return <div key={message.id} className={`flex ${outgoing ? 'justify-end' : 'justify-start'}`}><div className="max-w-[84%] sm:max-w-[70%]"><div className={`rounded-2xl px-3.5 py-2.5 shadow-sm ${outgoing ? 'rounded-br-md bg-[var(--primary-color,#0f2f57)] text-white' : 'rounded-bl-md border border-slate-100 bg-white text-slate-800'}`}>{mediaUrl && (message.type === 'image' || message.mimeType?.startsWith('image/')) ? <a href={mediaUrl} target="_blank" rel="noreferrer"><img src={mediaUrl} alt={body || 'Shared image'} className="mb-2 max-h-72 max-w-full rounded-xl object-contain" /></a> : mediaUrl ? <a href={mediaUrl} target="_blank" rel="noreferrer" className={`mb-2 flex items-center gap-2 rounded-xl p-2 text-xs font-bold ${outgoing ? 'bg-white/15' : 'bg-slate-50'}`}><FileText size={17} />{'fileName' in message ? message.fileName || 'Open attachment' : 'Open attachment'}</a> : null}{body && <p className="whitespace-pre-wrap break-words text-sm leading-relaxed">{body}</p>}{!body && !mediaUrl && <p className="text-sm">{messagePreview(message)}</p>}<div className={`mt-1 flex items-center justify-end gap-1 text-[10px] ${outgoing ? 'text-white/70' : 'text-slate-400'}`}><span>{timeLabel(message.messageAt)}</span>{outgoing && (message.status === 'read' || message.status === 'delivered' ? <><Check size={12} /><Check size={12} /></> : message.status === 'failed' ? <AlertCircle size={12} /> : <Check size={12} />)}</div>{message.errorMessage && <p className="mt-1 text-[10px] text-red-200">{message.errorMessage}</p>}</div>{reaction && <span className={`-mt-2 inline-flex rounded-full border border-slate-200 bg-white px-2 py-0.5 text-xs shadow-sm ${outgoing ? 'float-right' : ''}`} title="Message reaction">{reaction}</span>}<div className={`mt-1 flex gap-1 ${outgoing ? 'justify-end' : ''}`}>{QUICK_REACTIONS.map(({ value, label, Icon }) => <button key={value} type="button" onClick={() => void setReaction(message, reaction === value ? '' : value)} aria-label={reaction === value ? `Remove ${label} reaction` : `React with ${label}`} title={reaction === value ? `Remove ${label}` : label} className={`rounded-full p-1 hover:bg-[var(--primary-soft,#ebf4ff)] ${reaction === value ? 'bg-[var(--primary-soft,#ebf4ff)] text-[var(--primary-color,#0f2f57)]' : 'bg-white/70'}`}><Icon size={14} aria-hidden="true" /></button>)}</div></div></div>;
        })}<div ref={bottomRef} /></div>}</div>
        <footer className="shrink-0 border-t border-slate-200 bg-white px-3 py-3 sm:px-5"><input ref={fileRef} type="file" multiple className="hidden" accept="image/*,video/*,audio/*,.pdf,.doc,.docx,.xls,.xlsx,.zip,.txt" onChange={(event) => queueFiles(event.target.files)} />{sendError && <div className="mx-auto mb-2 flex max-w-3xl items-center justify-between rounded-lg bg-red-50 px-3 py-2 text-xs font-semibold text-red-700">{sendError}<button type="button" onClick={() => setSendError('')} aria-label="Dismiss error"><X size={14} /></button></div>}{recording && <div className="mx-auto mb-2 flex max-w-3xl items-center gap-3 rounded-xl bg-slate-900 p-2 text-white"><span className="h-2 w-2 animate-pulse rounded-full bg-red-400" /><span className="text-xs font-bold">Recording</span><canvas ref={spectrumCanvasRef} width={480} height={36} className="h-9 min-w-0 flex-1 rounded bg-slate-800" aria-label="Live audio frequency spectrogram" /><button type="button" onClick={stopRecording} className="rounded-lg bg-red-500 p-2" aria-label="Stop recording"><StopCircle size={16} /></button></div>}{attachments.length > 0 && <div className="mx-auto mb-3 flex max-w-3xl flex-wrap gap-2">{attachments.map((item) => <div key={item.id} className="relative flex h-16 max-w-[200px] items-center gap-2 rounded-xl border border-slate-200 bg-slate-50 p-2 pr-8">{item.file.type.startsWith('image/') ? <img src={item.previewUrl} alt="Attachment preview" className="h-12 w-12 rounded-lg object-cover" /> : item.voice ? <audio controls src={item.previewUrl} className="w-32" /> : <FileText size={20} className="shrink-0 text-[var(--primary-color,#0f2f57)]" />}<span className="max-w-24 truncate text-xs text-slate-600">{item.file.name}</span><button type="button" onClick={() => { URL.revokeObjectURL(item.previewUrl); setAttachments((current) => current.filter((attachment) => attachment.id !== item.id)); }} aria-label={`Remove ${item.file.name}`} className="absolute right-1 top-1 rounded p-1 text-slate-500 hover:bg-slate-200"><X size={14} /></button></div>)}</div>}<div className="mx-auto flex max-w-3xl items-end gap-2"><button type="button" disabled={sending || selected.channel === 'messenger' && !(selectedContact as MessengerContact).canReply} onClick={() => fileRef.current?.click()} aria-label="Upload image or attachment" className="rounded-xl p-2.5 text-slate-500 hover:bg-slate-100 disabled:opacity-40"><Paperclip size={19} /></button><button type="button" disabled={sending || recording || selected.channel === 'messenger' && !(selectedContact as MessengerContact).canReply} onClick={() => recording ? stopRecording() : void startRecording()} aria-label={recording ? 'Stop voice recording' : 'Record voice message'} className="rounded-xl p-2.5 text-slate-500 hover:bg-slate-100 disabled:opacity-40">{recording ? <StopCircle size={19} /> : <AudioLines size={19} />}</button><div className="flex min-h-11 min-w-0 flex-1 items-end rounded-2xl border border-slate-200 bg-slate-50 px-3 py-2 focus-within:border-[var(--primary-medium,#3c5a82)] focus-within:bg-white focus-within:ring-2 focus-within:ring-[var(--primary-medium,#3c5a82)]"><textarea value={draft} onChange={(event) => setDraft(event.target.value)} onKeyDown={(event) => { if (event.key === 'Enter' && !event.shiftKey) { event.preventDefault(); void submitMessage(); } }} disabled={sending || selected.channel === 'messenger' && !(selectedContact as MessengerContact).canReply} rows={1} placeholder={selected.channel === 'messenger' && !(selectedContact as MessengerContact).canReply ? 'Waiting for customer' : 'Write a reply…'} className="max-h-32 min-h-6 w-full resize-none bg-transparent text-sm leading-6 outline-none disabled:cursor-not-allowed" /></div><button type="button" onClick={() => void submitMessage()} disabled={(!draft.trim() && attachments.length === 0) || sending || selected.channel === 'messenger' && !(selectedContact as MessengerContact).canReply} aria-label="Send reply and attachments" className="flex h-11 w-11 shrink-0 items-center justify-center rounded-xl bg-[var(--primary-color,#0f2f57)] text-white shadow-sm transition hover:bg-[var(--primary-dark,#0c203b)] disabled:cursor-not-allowed disabled:opacity-40">{sending ? <Loader2 size={18} className="animate-spin" /> : <Send size={18} />}</button></div><p className="mx-auto mt-2 max-w-3xl text-[10px] text-slate-400">Enter to send · Shift + Enter for a new line · <ImageIcon size={11} className="inline" /> Attachments wait here until you send</p></footer>
        {templatesOpen && <div className="fixed inset-0 z-[100] flex items-center justify-center bg-slate-950/40 p-4 backdrop-blur-sm" onMouseDown={(event) => { if (event.target === event.currentTarget) setTemplatesOpen(false); }}><div className="w-full max-w-lg rounded-2xl bg-white p-5 shadow-2xl"><div className="flex items-center justify-between"><div><h3 className="text-lg font-black text-slate-900">Send a saved message</h3><p className="mt-1 text-xs text-slate-500">Choose an approved WhatsApp template.</p></div><button type="button" onClick={() => setTemplatesOpen(false)} className="rounded-lg p-2 text-slate-400 hover:bg-slate-100"><X size={18} /></button></div>{templatesQuery.isPending ? <div className="py-10 text-center"><Loader2 className="mx-auto animate-spin text-emerald-600" /></div> : templatesQuery.isError ? <p className="mt-4 rounded-lg bg-red-50 p-3 text-sm text-red-700">Could not load templates. Try again from WhatsApp.</p> : <><label className="mt-5 block text-xs font-bold text-slate-700">Template<select value={templateSelection} onChange={(event) => { setTemplateSelection(event.target.value); setTemplateValues({}); }} className="mt-1.5 w-full rounded-xl border border-slate-200 px-3 py-2.5 text-sm outline-none focus:border-emerald-400"><option value="">Choose a template</option>{templates.filter((template) => template.status.toLowerCase() === 'approved').map((template) => <option key={`${template.name}:${template.language}`} value={`${template.name}:${template.language}`}>{template.name} · {template.language}</option>)}</select></label>{activeTemplateFields.map((field, index) => <label key={field.key} className="mt-3 block text-xs font-bold text-slate-700">Message detail {index + 1}<input value={templateValues[field.key] || ''} onChange={(event) => setTemplateValues((current) => ({ ...current, [field.key]: event.target.value }))} className="mt-1.5 w-full rounded-xl border border-slate-200 px-3 py-2.5 text-sm font-normal outline-none focus:border-emerald-400" placeholder={`Value for {{${field.placeholder}}}`} /></label>)}<button type="button" disabled={!activeTemplate || activeTemplateFields.some((field) => !templateValues[field.key]?.trim()) || sendWhatsAppTemplate.isPending} onClick={() => void submitTemplate()} className="mt-5 flex w-full items-center justify-center gap-2 rounded-xl bg-emerald-600 px-4 py-3 text-sm font-black text-white hover:bg-emerald-700 disabled:opacity-50">{sendWhatsAppTemplate.isPending && <Loader2 size={16} className="animate-spin" />}Send template</button></>}</div></div>}
        {newChatOpen && <div className="fixed inset-0 z-[100] flex items-center justify-center bg-slate-950/40 p-4 backdrop-blur-sm" onMouseDown={(event) => { if (event.target === event.currentTarget) setNewChatOpen(false); }}><form onSubmit={(event) => { event.preventDefault(); void startWhatsAppChat(); }} className="w-full max-w-md rounded-2xl bg-white p-5 shadow-2xl"><div className="flex items-center justify-between"><div><h3 className="text-lg font-black text-slate-900">New WhatsApp chat</h3><p className="mt-1 text-xs text-slate-500">Start a conversation with a customer.</p></div><button type="button" onClick={() => setNewChatOpen(false)} className="rounded-lg p-2 text-slate-400 hover:bg-slate-100"><X size={18} /></button></div><label className="mt-5 block text-xs font-bold text-slate-700">Phone number<input autoFocus required value={newChatPhone} onChange={(event) => setNewChatPhone(event.target.value)} className="mt-1.5 w-full rounded-xl border border-slate-200 px-3 py-2.5 text-sm font-normal outline-none focus:border-emerald-400" placeholder="8801XXXXXXXXX" /></label><label className="mt-3 block text-xs font-bold text-slate-700">Name <span className="font-normal text-slate-400">optional</span><input value={newChatName} onChange={(event) => setNewChatName(event.target.value)} className="mt-1.5 w-full rounded-xl border border-slate-200 px-3 py-2.5 text-sm font-normal outline-none focus:border-emerald-400" placeholder="Customer name" /></label><button type="submit" disabled={!newChatPhone.replace(/\D/g, '') || createWhatsAppConversation.isPending} className="mt-5 flex w-full items-center justify-center gap-2 rounded-xl bg-emerald-600 px-4 py-3 text-sm font-black text-white hover:bg-emerald-700 disabled:opacity-50">{createWhatsAppConversation.isPending && <Loader2 size={16} className="animate-spin" />}Start chat</button></form></div>}
      </>}
    </section>
  </div>;
};

export default Inbox;
