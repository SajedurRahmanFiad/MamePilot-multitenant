import React, { useEffect, useMemo, useRef, useState } from 'react';
import { useQueryClient } from '@tanstack/react-query';
import { Link, useSearchParams } from 'react-router-dom';
import {
  AlertCircle,
  ArrowLeft,
  Check,
  FileText,
  Image as ImageIcon,
  Info,
  Loader2,
  Mic,
  MoreHorizontal,
  Paperclip,
  Plus,
  RefreshCw,
  Reply,
  Search,
  Send,
  Settings,
  Smile,
  ThumbsUp,
  X,
} from 'lucide-react';
import type { MessengerContact, MessengerMessage } from '../types';
import LeadIntelligencePanel from '../components/LeadIntelligencePanel';
import { useMessengerContacts, useMessengerMessages } from '../src/hooks/useQueries';
import { useLeadIntelligence } from '../src/hooks/useQueries';
import { fetchMessengerMessages, refreshMessengerContactProfile } from '../src/services/supabaseQueries';
import {
  useMarkMessengerConversationRead,
  useSendMessengerCard,
  useSendMessengerMediaMessage,
  useSendMessengerMessage,
  useSendMessengerQuickReplies,
  useSendMessengerReaction,
  useSendMessengerSenderAction,
  useMarkLeadSuggestionSent,
} from '../src/hooks/useMutations';
import { useToastNotifications } from '../src/contexts/ToastContext';
import { useCapabilities } from '../src/hooks/useCapabilities';
import { translateBusinessInventoryTerms } from '../src/utils/businessMode';
import { formatDate } from '../utils';

type ContactFilter = 'all' | 'unread';
const CONTACT_PAGE_SIZE = 50;

const EMOJIS = ['😀', '😂', '😍', '🙏', '👍', '❤️', '🎉', '✅', '📦', '🚚', '💳', '☎️'];
const REACTIONS = ['👍', '❤️', '😂', '😮', '😢', '😡'];

function formatTime(value?: string | null): string {
  if (!value) return '';
  const date = new Date(value);
  if (Number.isNaN(date.getTime())) return '';
  const now = new Date();
  if (date.toDateString() === now.toDateString()) return date.toLocaleTimeString('en-BD', { hour: 'numeric', minute: '2-digit' });
  const yesterday = new Date(now); yesterday.setDate(now.getDate() - 1);
  if (date.toDateString() === yesterday.toDateString()) return 'Yesterday';
  return formatDate(date);
}

function dateLabel(value?: string | null): string {
  if (!value) return '';
  const date = new Date(value);
  const now = new Date();
  if (date.toDateString() === now.toDateString()) return 'Today';
  const yesterday = new Date(now); yesterday.setDate(now.getDate() - 1);
  if (date.toDateString() === yesterday.toDateString()) return 'Yesterday';
  return formatDate(date);
}

function initials(name: string): string {
  return name.split(/\s+/).filter(Boolean).slice(0, 2).map((part) => part[0]).join('').toUpperCase() || 'M';
}

function friendlyError(error: unknown, fallback: string): string {
  const message = error instanceof Error ? error.message : '';
  return message && !/api|webhook|credential|token|configured|curl|http|meta|graph/i.test(message) ? message : fallback;
}

const ContactAvatar: React.FC<{ contact: Pick<MessengerContact, 'name' | 'profilePictureUrl'>; size?: 'sm' | 'md' | 'lg' }> = ({ contact, size = 'md' }) => {
  const classes = size === 'sm' ? 'h-8 w-8 text-xs' : size === 'lg' ? 'h-20 w-20 text-xl' : 'h-12 w-12 text-sm';
  return contact.profilePictureUrl ? <img src={contact.profilePictureUrl} alt="" className={`${classes} shrink-0 rounded-full object-cover`} /> : <div className={`${classes} flex shrink-0 items-center justify-center rounded-full bg-gradient-to-br from-blue-100 to-indigo-100 font-black text-[#0866ff]`}>{initials(contact.name)}</div>;
};

const CardView: React.FC<{ card: { title: string; subtitle: string; imageUrl: string; buttons: Array<{ type: string; title: string; url: string; payload: string }> } }> = ({ card }) => (
  <div className="min-w-[230px] max-w-full overflow-hidden rounded-2xl bg-white text-gray-900 shadow-sm">
    {card.imageUrl && <img src={card.imageUrl} alt="" className="h-36 w-full object-cover" />}
    <div className="space-y-2 p-3">
      <div><p className="font-black">{card.title || 'Shared card'}</p>{card.subtitle && <p className="mt-0.5 text-sm text-gray-500">{card.subtitle}</p>}</div>
      {card.buttons.length > 0 && <div className="flex flex-col gap-1.5">{card.buttons.map((button, index) => button.type === 'web_url' && button.url ? <a key={index} href={button.url} target="_blank" rel="noreferrer" className="rounded-xl border border-[#0866ff] px-3 py-1.5 text-center text-sm font-bold text-[#0866ff] hover:bg-blue-50">{button.title}</a> : <span key={index} className="rounded-xl border border-gray-200 px-3 py-1.5 text-center text-sm font-bold text-gray-600">{button.title}</span>)}</div>}
    </div>
  </div>
);

const MessageContent: React.FC<{ message: MessengerMessage }> = ({ message }) => {
  if (message.type === 'template' || message.card) {
    const card = message.card ?? (() => {
      const attachment = message.attachments.find((item) => item.type === 'template');
      return attachment ? { title: attachment.title, subtitle: attachment.subtitle ?? '', imageUrl: attachment.url, buttons: attachment.buttons ?? [] } : { title: message.text || 'Shared card', subtitle: '', imageUrl: message.attachmentUrl, buttons: [] };
    })();
    return <CardView card={card} />;
  }
  const attachments = message.attachments?.length ? message.attachments : (message.attachmentUrl ? [{ type: message.type, url: message.attachmentUrl }] : []);
  if (attachments.length > 0) {
    return (
      <div className="space-y-1.5">
        {attachments.map((attachment, index) => {
          const type = attachment.type || message.type;
          if ((type === 'image' || type === 'sticker') && attachment.url) return <a key={index} href={attachment.url} target="_blank" rel="noreferrer" className="block overflow-hidden rounded-2xl"><img src={attachment.url} alt={type === 'sticker' ? 'Sticker' : 'Photo'} className="max-h-96 w-full object-contain" /></a>;
          if (type === 'video' && attachment.url) return <video key={index} src={attachment.url} controls className="max-h-96 w-full rounded-2xl bg-black" />;
          if (type === 'audio' && attachment.url) return <audio key={index} src={attachment.url} controls className="max-w-full" />;
          return <a key={index} href={attachment.url || '#'} target={attachment.url ? '_blank' : undefined} rel="noreferrer" className="flex min-w-[210px] items-center gap-3 rounded-2xl bg-black/5 p-3"><FileText className="shrink-0 text-[#0866ff]" /><div className="min-w-0"><p className="truncate text-sm font-bold">{message.fileName || attachment.title || 'Attachment'}</p><p className="text-xs opacity-60">Open file</p></div></a>;
        })}
        {message.text && !['Photo', 'Video', 'File', 'Voice message', 'Sticker'].includes(message.text) && <p className="whitespace-pre-wrap break-words px-1 text-[15px] leading-relaxed">{message.text}</p>}
      </div>
    );
  }
  if (message.type === 'unsent') return <p className="text-sm italic opacity-60">Message was removed</p>;
  return <p className="whitespace-pre-wrap break-words text-[15px] leading-relaxed">{message.text || `[${message.type}]`}</p>;
};

const MessageBubble: React.FC<{
  message: MessengerMessage;
  repliedMessage?: MessengerMessage;
  onReply: () => void;
  onReact: (reaction: string) => void;
}> = ({ message, repliedMessage, onReply, onReact }) => {
  const outgoing = message.direction === 'outbound';
  const [actionsOpen, setActionsOpen] = useState(false);
  return (
    <div className={`group flex items-end gap-2 ${outgoing ? 'justify-end' : 'justify-start'}`}>
      {outgoing && <button type="button" onClick={() => setActionsOpen((value) => !value)} className="relative mb-1 rounded-full p-1.5 text-gray-400 opacity-0 transition hover:bg-gray-100 group-hover:opacity-100 focus:opacity-100"><Smile size={16} />{actionsOpen && <div className="absolute bottom-full right-0 z-20 mb-2 flex rounded-full border border-gray-100 bg-white p-1 shadow-xl">{REACTIONS.map((reaction) => <button key={reaction} type="button" onClick={(event) => { event.stopPropagation(); onReact(message.reaction === reaction ? '' : reaction); setActionsOpen(false); }} className="rounded-full p-1.5 text-lg hover:bg-gray-100">{reaction}</button>)}</div>}</button>}
      {outgoing && <button type="button" onClick={onReply} className="mb-1 rounded-full p-1.5 text-gray-400 opacity-0 transition hover:bg-gray-100 group-hover:opacity-100 focus:opacity-100"><Reply size={16} /></button>}
      <div className="relative max-w-[82%] sm:max-w-[70%] lg:max-w-[64%]">
        {repliedMessage && <div className={`mb-1 rounded-2xl px-3 py-2 text-xs ${outgoing ? 'bg-blue-100 text-blue-900' : 'bg-gray-100 text-gray-600'}`}><p className="mb-0.5 font-black">Replying to {repliedMessage.direction === 'outbound' ? 'your Page' : 'customer'}</p><p className="truncate opacity-70">{repliedMessage.text || repliedMessage.fileName || repliedMessage.type}</p></div>}
        <div className={`${outgoing ? 'rounded-[20px] rounded-br-[5px] bg-[#0866ff] text-white' : 'rounded-[20px] rounded-bl-[5px] bg-[#e4e6eb] text-gray-950'} ${message.type === 'image' || message.type === 'sticker' || message.type === 'video' || message.type === 'template' ? 'overflow-hidden p-0' : 'px-3.5 py-2'} shadow-[0_1px_1px_rgba(0,0,0,0.04)]`}>
          <MessageContent message={message} />
        </div>
        {message.quickReplies?.length > 0 && <div className="mt-1.5 flex flex-wrap justify-end gap-1.5">{message.quickReplies.map((reply, index) => <span key={`${reply.title}-${index}`} className="rounded-full border border-[#0866ff] bg-white px-3 py-1 text-xs font-bold text-[#0866ff]">{reply.title}</span>)}</div>}
        {message.reaction && <button type="button" onClick={() => onReact('')} className={`absolute -bottom-3 ${outgoing ? 'right-1' : 'left-1'} rounded-full border-2 border-white bg-white px-1.5 py-0.5 text-sm shadow`}>{message.reaction}</button>}
        <div className={`mt-1 flex items-center gap-1 px-1 text-[10px] text-gray-400 ${outgoing ? 'justify-end' : 'justify-start'}`}><span>{formatTime(message.messageAt)}</span>{outgoing && message.status === 'sending' && <span>Sending...</span>}{outgoing && message.status !== 'sending' && <span className="flex items-center gap-0.5">{message.status === 'read' || message.status === 'delivered' ? <><Check size={11} className={message.status === 'read' ? 'text-[#0866ff]' : ''} /><Check size={11} className={message.status === 'read' ? 'text-[#0866ff]' : ''} /></> : <Check size={11} />}</span>}{message.status === 'failed' && <AlertCircle size={12} className="text-red-500" />}</div>
        {message.errorMessage && <p className="max-w-sm px-1 text-right text-[11px] font-medium text-red-600">{message.errorMessage}</p>}
      </div>
      {!outgoing && <button type="button" onClick={onReply} className="mb-1 rounded-full p-1.5 text-gray-400 opacity-0 transition hover:bg-gray-100 group-hover:opacity-100 focus:opacity-100"><Reply size={16} /></button>}
      {!outgoing && <button type="button" onClick={() => setActionsOpen((value) => !value)} className="relative mb-1 rounded-full p-1.5 text-gray-400 opacity-0 transition hover:bg-gray-100 group-hover:opacity-100 focus:opacity-100"><Smile size={16} />{actionsOpen && <div className="absolute bottom-full left-0 z-20 mb-2 flex rounded-full border border-gray-100 bg-white p-1 shadow-xl">{REACTIONS.map((reaction) => <button key={reaction} type="button" onClick={(event) => { event.stopPropagation(); onReact(message.reaction === reaction ? '' : reaction); setActionsOpen(false); }} className="rounded-full p-1.5 text-lg hover:bg-gray-100">{reaction}</button>)}</div>}</button>}
    </div>
  );
};

const ChoicesModal: React.FC<{ open: boolean; pending: boolean; onClose: () => void; onSend: (text: string, options: string[]) => void }> = ({ open, pending, onClose, onSend }) => {
  const [text, setText] = useState('');
  const [options, setOptions] = useState(['', '']);
  useEffect(() => { if (!open) { setText(''); setOptions(['', '']); } }, [open]);
  if (!open) return null;
  return <div className="fixed inset-0 z-[90] flex items-center justify-center bg-gray-950/40 p-4 backdrop-blur-sm" onMouseDown={(event) => event.target === event.currentTarget && onClose()}><div className="w-full max-w-lg rounded-3xl bg-white p-6 shadow-2xl"><div className="flex items-center justify-between"><div><h3 className="text-lg font-black">Send reply choices</h3><p className="mt-1 text-sm text-gray-500">Make it easy for the customer to answer with one tap.</p></div><button type="button" onClick={onClose} className="rounded-full p-2 hover:bg-gray-100"><X size={18} /></button></div><label className="mt-5 block space-y-2 text-sm font-bold"><span>Question</span><textarea autoFocus value={text} onChange={(event) => setText(event.target.value)} rows={3} className="w-full rounded-2xl border border-gray-200 px-4 py-3 outline-none focus:border-[#0866ff]" placeholder="How can we help?" /></label><div className="mt-4 space-y-2">{options.map((option, index) => <div key={index} className="flex gap-2"><input value={option} maxLength={20} onChange={(event) => setOptions((current) => current.map((item, itemIndex) => itemIndex === index ? event.target.value : item))} className="min-w-0 flex-1 rounded-xl border border-gray-200 px-3 py-2.5 text-sm outline-none focus:border-[#0866ff]" placeholder={`Choice ${index + 1}`} /><button type="button" disabled={options.length <= 1} onClick={() => setOptions((current) => current.filter((_, itemIndex) => itemIndex !== index))} className="rounded-xl p-2.5 text-gray-400 hover:bg-red-50 hover:text-red-600 disabled:opacity-30"><X size={16} /></button></div>)}</div>{options.length < 13 && <button type="button" onClick={() => setOptions((current) => [...current, ''])} className="mt-3 inline-flex items-center gap-1.5 text-sm font-black text-[#0866ff]"><Plus size={16} /> Add choice</button>}<button type="button" disabled={pending || !text.trim() || !options.some((option) => option.trim())} onClick={() => onSend(text, options.filter((option) => option.trim()))} className="mt-6 flex w-full items-center justify-center gap-2 rounded-xl bg-[#0866ff] px-4 py-3 text-sm font-black text-white disabled:opacity-50">{pending && <Loader2 size={17} className="animate-spin" />} Send choices</button></div></div>;
};

const CardModal: React.FC<{ open: boolean; pending: boolean; onClose: () => void; onSend: (value: { title: string; subtitle: string; imageUrl: string; buttons: Array<{ type: 'web_url' | 'postback'; title: string; value: string }> }) => void }> = ({ open, pending, onClose, onSend }) => {
  const { settings: capabilitySettings } = useCapabilities();
  const [title, setTitle] = useState(''); const [subtitle, setSubtitle] = useState(''); const [imageUrl, setImageUrl] = useState(''); const [buttons, setButtons] = useState([{ title: '', url: '' }]);
  useEffect(() => { if (!open) { setTitle(''); setSubtitle(''); setImageUrl(''); setButtons([{ title: '', url: '' }]); } }, [open]);
  if (!open) return null;
  return <div className="fixed inset-0 z-[90] flex items-center justify-center bg-gray-950/40 p-4 backdrop-blur-sm" onMouseDown={(event) => event.target === event.currentTarget && onClose()}><div className="max-h-[90vh] w-full max-w-lg overflow-y-auto rounded-3xl bg-white p-6 shadow-2xl"><div className="flex items-center justify-between"><div><h3 className="text-lg font-black">Share a card</h3><p className="mt-1 text-sm text-gray-500">{translateBusinessInventoryTerms('Send a product, service, or useful link.', capabilitySettings?.businessMode)}</p></div><button type="button" onClick={onClose} className="rounded-full p-2 hover:bg-gray-100"><X size={18} /></button></div><div className="mt-5 space-y-4"><label className="block space-y-2 text-sm font-bold"><span>Title</span><input autoFocus value={title} maxLength={80} onChange={(event) => setTitle(event.target.value)} className="w-full rounded-xl border border-gray-200 px-3 py-2.5 outline-none focus:border-[#0866ff]" /></label><label className="block space-y-2 text-sm font-bold"><span>Description <span className="font-medium text-gray-400">(optional)</span></span><input value={subtitle} maxLength={80} onChange={(event) => setSubtitle(event.target.value)} className="w-full rounded-xl border border-gray-200 px-3 py-2.5 outline-none focus:border-[#0866ff]" /></label><label className="block space-y-2 text-sm font-bold"><span>Image link <span className="font-medium text-gray-400">(optional)</span></span><input type="url" value={imageUrl} onChange={(event) => setImageUrl(event.target.value)} className="w-full rounded-xl border border-gray-200 px-3 py-2.5 outline-none focus:border-[#0866ff]" placeholder="https://..." /></label><div><p className="text-sm font-black">Buttons</p><p className="mt-1 text-xs text-gray-500">Leave the link blank to send a simple one-tap response.</p><div className="mt-2 space-y-3">{buttons.map((button, index) => <div key={index} className="grid grid-cols-[1fr_1.4fr_auto] gap-2"><input value={button.title} maxLength={20} onChange={(event) => setButtons((current) => current.map((item, itemIndex) => itemIndex === index ? { ...item, title: event.target.value } : item))} className="min-w-0 rounded-xl border border-gray-200 px-3 py-2 text-sm outline-none focus:border-[#0866ff]" placeholder="Button label" /><input type="url" value={button.url} onChange={(event) => setButtons((current) => current.map((item, itemIndex) => itemIndex === index ? { ...item, url: event.target.value } : item))} className="min-w-0 rounded-xl border border-gray-200 px-3 py-2 text-sm outline-none focus:border-[#0866ff]" placeholder="Link (optional)" /><button type="button" disabled={buttons.length <= 1} onClick={() => setButtons((current) => current.filter((_, itemIndex) => itemIndex !== index))} className="rounded-xl p-2 text-gray-400 hover:bg-red-50 hover:text-red-600 disabled:opacity-30"><X size={16} /></button></div>)}</div>{buttons.length < 3 && <button type="button" onClick={() => setButtons((current) => [...current, { title: '', url: '' }])} className="mt-3 inline-flex items-center gap-1 text-sm font-black text-[#0866ff]"><Plus size={15} /> Add button</button>}</div></div><button type="button" disabled={pending || !title.trim()} onClick={() => onSend({ title, subtitle, imageUrl, buttons: buttons.filter((button) => button.title.trim()).map((button) => ({ type: button.url.trim() ? 'web_url' : 'postback', title: button.title.trim(), value: button.url.trim() || button.title.trim() })) })} className="mt-6 flex w-full items-center justify-center gap-2 rounded-xl bg-[#0866ff] px-4 py-3 text-sm font-black text-white disabled:opacity-50">{pending && <Loader2 size={17} className="animate-spin" />} Share card</button></div></div>;
};

const MessengerPage: React.FC = () => {
  const [searchParams, setSearchParams] = useSearchParams();
  const toast = useToastNotifications();
  const { hasCapability } = useCapabilities();
  const [search, setSearch] = useState('');
  const [debouncedSearch, setDebouncedSearch] = useState('');
  const [filter, setFilter] = useState<ContactFilter>('all');
  const [contactPage, setContactPage] = useState(1);
  const [selectedId, setSelectedId] = useState<string | null>(() => searchParams.get('contactId'));
  const [mobileChatOpen, setMobileChatOpen] = useState(false);
  const [infoOpen, setInfoOpen] = useState(false);
  const [draft, setDraft] = useState('');
  const [isLoadingOlder, setIsLoadingOlder] = useState(false);
  const [emojiOpen, setEmojiOpen] = useState(false);
  const [moreOpen, setMoreOpen] = useState(false);
  const [choicesOpen, setChoicesOpen] = useState(false);
  const [cardOpen, setCardOpen] = useState(false);
  const [replyingTo, setReplyingTo] = useState<MessengerMessage | null>(null);
  const [pendingMessages, setPendingMessages] = useState<MessengerMessage[]>([]);
  const [selectedAttachment, setSelectedAttachment] = useState<{ file: File; dataUrl: string } | null>(null);
  const [recording, setRecording] = useState(false);
  const fileInputRef = useRef<HTMLInputElement>(null);
  const messageScrollRef = useRef<HTMLDivElement>(null);
  const textareaRef = useRef<HTMLTextAreaElement>(null);
  const messagesEndRef = useRef<HTMLDivElement>(null);
  const shouldStickToBottom = useRef(true);
  const restoreScrollHeight = useRef<number | null>(null);
  const queryClient = useQueryClient();
  const typingTimerRef = useRef<number | null>(null);
  const typingActiveRef = useRef(false);
  const recorderRef = useRef<MediaRecorder | null>(null);
  const recorderStreamRef = useRef<MediaStream | null>(null);
  const audioChunksRef = useRef<Blob[]>([]);
  const profileRefreshStartedRef = useRef(new Set<string>());

  const contactsQuery = useMessengerContacts({ search: debouncedSearch, filter, page: contactPage, pageSize: CONTACT_PAGE_SIZE }, true);
  const contacts = contactsQuery.data?.data || [];
  const contactCount = contactsQuery.data?.count || 0;
  const contactPageCount = Math.max(1, Math.ceil(contactCount / CONTACT_PAGE_SIZE));
  const messagesQuery = useMessengerMessages(selectedId, Boolean(selectedId));
  const leadIntelligenceEnabled = hasCapability('mamecx');
  const leadIntelligence = useLeadIntelligence({ channel: 'messenger', contactId: selectedId || undefined }, leadIntelligenceEnabled && infoOpen && Boolean(selectedId));
  const messages = [...(messagesQuery.data?.data || []), ...pendingMessages.filter((message) => message.contactId === selectedId)];
  const selectedContact = messagesQuery.data?.contact || contacts.find((contact) => contact.id === selectedId) || null;
  const markRead = useMarkMessengerConversationRead();
  const sendText = useSendMessengerMessage();
  const sendMedia = useSendMessengerMediaMessage();
  const sendChoices = useSendMessengerQuickReplies();
  const sendCard = useSendMessengerCard();
  const sendReaction = useSendMessengerReaction();
  const senderAction = useSendMessengerSenderAction();
  const markSuggestionSent = useMarkLeadSuggestionSent();
  const busy = sendText.isPending || sendMedia.isPending || sendChoices.isPending || sendCard.isPending;

  useEffect(() => { const timer = window.setTimeout(() => setDebouncedSearch(search.trim()), 250); return () => window.clearTimeout(timer); }, [search]);
  useEffect(() => { const contactId = searchParams.get('contactId'); setSelectedId(contactId); setMobileChatOpen(Boolean(contactId)); }, [searchParams]);
  useEffect(() => { setContactPage(1); }, [debouncedSearch, filter]);
  useEffect(() => { if (selectedId && selectedContact?.unreadCount && document.hasFocus()) markRead.mutate(selectedId); }, [selectedId, selectedContact?.unreadCount]);
  useEffect(() => { const clearOnFocus = () => { if (selectedId && selectedContact?.unreadCount) markRead.mutate(selectedId); }; window.addEventListener('focus', clearOnFocus); return () => window.removeEventListener('focus', clearOnFocus); }, [selectedId, selectedContact?.unreadCount]);
  useEffect(() => {
    let cancelled = false;
    const incompleteContacts = contacts.filter((contact) => (!contact.profilePictureUrl || !contact.name || contact.name === 'Messenger customer' || (contact.channel === 'instagram' && (contact.name === 'Instagram customer' || !contact.username))) && !profileRefreshStartedRef.current.has(contact.id));
    const refreshProfiles = async () => {
      let refreshed = false;
      for (const contact of incompleteContacts) {
        if (cancelled) return;
        profileRefreshStartedRef.current.add(contact.id);
        try {
          const refreshedContact = await refreshMessengerContactProfile(contact.id);
          console.info('[Messenger] Contact profile lookup completed', {
            contactId: contact.id,
            name: refreshedContact.name,
            hasProfilePicture: Boolean(refreshedContact.profilePictureUrl),
          });
          refreshed = true;
        } catch (error) {
          console.warn('[Messenger] Contact profile lookup failed', { contactId: contact.id, error });
        }
      }
      if (refreshed && !cancelled) await contactsQuery.refetch();
    };
    void refreshProfiles();
    return () => { cancelled = true; };
  }, [contacts]);
  useEffect(() => {
    const container = messageScrollRef.current;
    if (!container) return;
    if (restoreScrollHeight.current !== null) {
      container.scrollTop = container.scrollHeight - restoreScrollHeight.current;
      restoreScrollHeight.current = null;
    } else if (shouldStickToBottom.current) {
      container.scrollTop = container.scrollHeight;
    }
  }, [messages.length, selectedId]);
  useEffect(() => { const textarea = textareaRef.current; if (!textarea) return; textarea.style.height = 'auto'; textarea.style.height = `${Math.min(textarea.scrollHeight, 128)}px`; }, [draft]);
  useEffect(() => () => { if (typingTimerRef.current) window.clearTimeout(typingTimerRef.current); recorderStreamRef.current?.getTracks().forEach((track) => track.stop()); }, []);

  const groupedMessages = useMemo(() => {
    const groups: Array<{ label: string; messages: MessengerMessage[] }> = [];
    messages.forEach((message) => { const label = dateLabel(message.messageAt); const last = groups[groups.length - 1]; if (!last || last.label !== label) groups.push({ label, messages: [message] }); else last.messages.push(message); });
    return groups;
  }, [messages]);
  const messageByMid = useMemo(() => new Map(messages.map((message) => [message.mid, message])), [messages]);

  const stopTyping = () => {
    if (typingTimerRef.current) window.clearTimeout(typingTimerRef.current);
    typingTimerRef.current = null;
    if (typingActiveRef.current && selectedId) senderAction.mutate({ contactId: selectedId, senderAction: 'typing_off' });
    typingActiveRef.current = false;
  };
  const notifyTyping = () => {
    if (!selectedId || !selectedContact?.canReply) return;
    if (!typingActiveRef.current) { typingActiveRef.current = true; senderAction.mutate({ contactId: selectedId, senderAction: 'typing_on' }); }
    if (typingTimerRef.current) window.clearTimeout(typingTimerRef.current);
    typingTimerRef.current = window.setTimeout(stopTyping, 4000);
  };

  const selectContact = (contact: MessengerContact) => { stopTyping(); setSelectedId(contact.id); setSearchParams({ contactId: contact.id }); setMobileChatOpen(true); setReplyingTo(null); shouldStickToBottom.current = true; };
  const loadOlderMessages = async () => {
    const current = messagesQuery.data;
    const container = messageScrollRef.current;
    if (!selectedId || !current?.hasOlder || !current.olderCursor || isLoadingOlder || !container) return;
    setIsLoadingOlder(true);
    const oldHeight = container.scrollHeight - container.scrollTop;
    try {
      const response = await fetchMessengerMessages(selectedId, { beforeMessageAt: current.olderCursor.messageAt, beforeId: current.olderCursor.id });
      restoreScrollHeight.current = oldHeight;
      queryClient.setQueryData<typeof current>(['messenger', 'messages', selectedId], (cached) => {
        if (!cached) return cached;
        const merged = new Map(cached.data.map((message) => [message.id, message]));
        response.data.forEach((message) => merged.set(message.id, message));
        const data = Array.from(merged.values()).sort((a, b) => String(a.messageAt || a.createdAt || '').localeCompare(String(b.messageAt || b.createdAt || '')) || a.id.localeCompare(b.id));
        return { ...cached, data, hasOlder: response.hasOlder, olderCursor: response.olderCursor };
      });
      shouldStickToBottom.current = false;
    } catch (error) { toast.error(friendlyError(error, 'Older messages could not be loaded. Please try again.')); }
    finally { setIsLoadingOlder(false); }
  };
  const handleSendText = async (text = draft) => {
    if (!selectedId || !text.trim() || busy) return;
    stopTyping();
    const pending = createPendingMessage(selectedId, 'text', text.trim(), replyingTo?.mid || '');
    setPendingMessages((current) => [...current, pending]);
    setDraft(''); setReplyingTo(null); setEmojiOpen(false);
    try { await sendText.mutateAsync({ contactId: selectedId, text: text.trim(), replyToMid: pending.replyToMid || undefined }); setPendingMessages((current) => current.filter((message) => message.id !== pending.id)); }
    catch (error) { setPendingMessages((current) => current.map((message) => message.id === pending.id ? { ...message, status: 'failed', errorMessage: friendlyError(error, 'Message could not be sent. Please try again.') } : message)); toast.error(friendlyError(error, 'Message could not be sent. Please try again.')); }
  };
  const sendSuggestedReply = async (suggestion: { id: string; text: string }) => {
    if (!selectedId || busy) return;
    try {
      await sendText.mutateAsync({ contactId: selectedId, text: suggestion.text });
      await markSuggestionSent.mutateAsync({ suggestionId: suggestion.id });
    } catch (error) {
      toast.error(friendlyError(error, 'Suggested reply could not be sent. Please try again.'));
    }
  };
  const fileToDataUrl = (file: File) => new Promise<string>((resolve, reject) => { const reader = new FileReader(); reader.onload = () => resolve(String(reader.result || '')); reader.onerror = () => reject(new Error('Could not read the selected file.')); reader.readAsDataURL(file); });
  const createPendingMessage = (contactId: string, type: string, text: string, replyToMid = '', dataUrl = '', fileName = ''): MessengerMessage => ({
    id: `pending-${Date.now()}-${Math.random().toString(36).slice(2)}`, mid: '', contactId, direction: 'outbound', type, text,
    attachmentUrl: dataUrl, attachmentId: '', attachments: dataUrl ? [{ type, url: dataUrl, title: fileName }] : [], mimeType: '', fileName,
    status: 'sending', errorCode: '', errorMessage: '', replyToMid, reaction: '', reactionActor: '', quickReplies: [],
    messageAt: new Date().toISOString(), createdAt: new Date().toISOString(), updatedAt: new Date().toISOString(),
  });
  const sendFile = async (file: File, dataUrl: string) => {
    if (!selectedId || sendMedia.isPending) return;
    const type = file.type.startsWith('image/') ? 'image' : file.type.startsWith('video/') ? 'video' : file.type.startsWith('audio/') ? 'audio' : 'file';
    const pending = createPendingMessage(selectedId, type, '', replyingTo?.mid || '', dataUrl, file.name);
    setPendingMessages((current) => [...current, pending]); setSelectedAttachment(null); setReplyingTo(null);
    try { await sendMedia.mutateAsync({ contactId: selectedId, dataUrl, fileName: file.name, mimeType: file.type || 'application/octet-stream', replyToMid: pending.replyToMid || undefined }); setPendingMessages((current) => current.filter((message) => message.id !== pending.id)); }
    catch (error) { setPendingMessages((current) => current.map((message) => message.id === pending.id ? { ...message, status: 'failed', errorMessage: friendlyError(error, 'Attachment could not be sent. Please try again.') } : message)); toast.error(friendlyError(error, 'Attachment could not be sent. Please try again.')); }
  };
  const handleFiles = async (files: FileList | null) => { const file = files?.[0]; if (file) setSelectedAttachment({ file, dataUrl: await fileToDataUrl(file) }); if (fileInputRef.current) fileInputRef.current.value = ''; };
  const toggleRecording = async () => {
    if (recording) { recorderRef.current?.stop(); setRecording(false); return; }
    if (!navigator.mediaDevices?.getUserMedia || typeof MediaRecorder === 'undefined') { toast.error('Voice recording is not supported in this browser.'); return; }
    try {
      const stream = await navigator.mediaDevices.getUserMedia({ audio: true }); recorderStreamRef.current = stream; audioChunksRef.current = [];
      const recorder = new MediaRecorder(stream); recorderRef.current = recorder;
      recorder.ondataavailable = (event) => { if (event.data.size > 0) audioChunksRef.current.push(event.data); };
      recorder.onstop = async () => { const mimeType = (recorder.mimeType || 'audio/webm').split(';')[0]; const blob = new Blob(audioChunksRef.current, { type: mimeType }); stream.getTracks().forEach((track) => track.stop()); recorderStreamRef.current = null; const file = new File([blob], `voice-${Date.now()}.webm`, { type: mimeType }); await sendFile(file, await fileToDataUrl(file)); };
      recorder.start(); setRecording(true);
    } catch { toast.error('Microphone access was not available.'); }
  };
  const handleReaction = async (message: MessengerMessage, reaction: string) => { if (!selectedId) return; try { await sendReaction.mutateAsync({ contactId: selectedId, messageId: message.id, reaction }); } catch (error) { toast.error(friendlyError(error, 'Reaction could not be sent. Please try again.')); } };

  if (contactsQuery.error) return <div className="flex h-full items-center justify-center p-8"><div className="max-w-md rounded-3xl border border-red-100 bg-red-50 p-6 text-center"><AlertCircle className="mx-auto text-red-500" /><p className="mt-3 font-black text-red-800">Messenger could not be loaded</p><p className="mt-2 text-sm text-red-700">Please try again. If it still does not work, ask an administrator for help.</p></div></div>;
  if (contactsQuery.data && !contactsQuery.data.configured) return <div className="flex h-full items-center justify-center bg-[#f0f2f5] p-6"><div className="w-full max-w-lg rounded-3xl bg-white p-8 text-center shadow-sm"><div className="mx-auto flex h-16 w-16 items-center justify-center rounded-full bg-[#0866ff] text-white"><Send size={28} /></div><h2 className="mt-5 text-2xl font-black text-gray-900">Set up Messenger</h2><p className="mt-2 text-sm leading-relaxed text-gray-500">Messenger is not ready yet. Open settings to finish the setup.</p><Link to="/settings?tab=connections" className="mt-6 inline-flex items-center gap-2 rounded-xl bg-[#0866ff] px-5 py-3 text-sm font-black text-white"><Settings size={17} /> Open settings</Link></div></div>;

  return (
    <div className="relative flex h-full min-h-0 overflow-hidden bg-white text-gray-950">
      <aside className={`${mobileChatOpen ? 'hidden md:flex' : 'flex'} w-full shrink-0 flex-col border-r border-gray-200 bg-white md:w-[340px] xl:w-[370px]`}>
        <div className="flex items-center justify-between px-4 pb-2 pt-4"><h1 className="text-[27px] font-black tracking-tight">Chats</h1><button type="button" onClick={() => contactsQuery.refetch()} className="hidden rounded-full bg-gray-100 p-2.5 text-gray-700 hover:bg-gray-200 sm:inline-flex" aria-label="Refresh chats"><RefreshCw size={18} className={contactsQuery.isFetching ? 'animate-spin' : ''} /></button></div>
        <div className="px-4 py-2"><div className="flex items-center gap-2 rounded-full bg-[#f0f2f5] px-3 py-2.5"><Search size={17} className="text-gray-500" /><input value={search} onChange={(event) => setSearch(event.target.value)} className="min-w-0 flex-1 bg-transparent text-[15px] outline-none" placeholder="Search Messenger" />{search && <button type="button" onClick={() => setSearch('')}><X size={15} /></button>}</div></div>
        <div className="flex gap-2 px-4 py-2">{(['all', 'unread'] as ContactFilter[]).map((item) => <button key={item} type="button" onClick={() => setFilter(item)} className={`rounded-full px-4 py-2 text-sm font-black capitalize ${filter === item ? 'bg-blue-50 text-[#0866ff]' : 'bg-gray-100 text-gray-700 hover:bg-gray-200'}`}>{item}</button>)}</div>
        <div className="min-h-0 flex-1 overflow-y-auto px-2 pb-3">
          {contactsQuery.isPending ? <div className="space-y-2 p-2">{Array.from({ length: 7 }).map((_, index) => <div key={index} className="flex animate-pulse gap-3 rounded-xl p-2"><div className="h-14 w-14 rounded-full bg-gray-100" /><div className="flex-1 space-y-2 py-1"><div className="h-3 w-2/3 rounded bg-gray-100" /><div className="h-3 w-full rounded bg-gray-100" /></div></div>)}</div> : contacts.length === 0 ? <div className="px-6 py-16 text-center"><div className="mx-auto flex h-14 w-14 items-center justify-center rounded-full bg-blue-50 text-[#0866ff]"><Search /></div><p className="mt-4 font-black">No chats yet</p><p className="mt-1 text-sm text-gray-500">New messages will appear here.</p></div> : <>{contacts.map((contact) => <button key={contact.id} type="button" onClick={() => selectContact(contact)} className={`flex w-full items-center gap-3 rounded-xl px-2 py-2.5 text-left transition ${selectedId === contact.id ? 'bg-[#f0f2f5]' : 'hover:bg-gray-50'}`}><ContactAvatar contact={contact} /><div className="min-w-0 flex-1"><div className="flex items-center justify-between gap-2"><p className={`truncate text-[15px] ${contact.unreadCount ? 'font-black' : 'font-semibold'}`}>{contact.name}</p><span className={`shrink-0 text-xs ${contact.unreadCount ? 'font-black text-[#0866ff]' : 'text-gray-400'}`}>{formatTime(contact.lastMessageAt)}</span></div><div className="mt-0.5 flex items-center gap-2"><p className={`min-w-0 flex-1 truncate text-sm ${contact.lastMessageDirection === 'inbound' ? 'font-bold text-gray-900' : 'text-gray-500'}`}>{contact.lastMessagePreview || 'Messenger conversation'}</p>{contact.unreadCount > 0 && <span className="flex h-5 min-w-5 items-center justify-center rounded-full bg-[#0866ff] px-1.5 text-[10px] font-black text-white">{contact.unreadCount}</span>}</div></div></button>)}{contactPageCount > 1 && <div className="sticky bottom-0 flex items-center justify-between border-t border-gray-100 bg-white/95 px-2 py-2 text-xs font-bold text-gray-600 backdrop-blur"><button type="button" disabled={contactPage <= 1 || contactsQuery.isFetching} onClick={() => setContactPage((page) => Math.max(1, page - 1))} className="rounded-lg border border-gray-200 px-3 py-1.5 disabled:opacity-40">Previous</button><span>{contactPage} / {contactPageCount}</span><button type="button" disabled={contactPage >= contactPageCount || contactsQuery.isFetching} onClick={() => setContactPage((page) => Math.min(contactPageCount, page + 1))} className="rounded-lg border border-gray-200 px-3 py-1.5 disabled:opacity-40">Next</button></div>}</>}
        </div>
      </aside>

      <main className={`${mobileChatOpen ? 'flex' : 'hidden md:flex'} min-w-0 flex-1 flex-col bg-white`}>
        {!selectedContact ? <div className="flex flex-1 items-center justify-center bg-white p-6 text-center"><div><div className="mx-auto flex h-24 w-24 items-center justify-center rounded-full bg-gradient-to-br from-[#0a7cff] to-[#8b5cf6] text-white shadow-xl"><Send size={42} /></div><h2 className="mt-6 text-2xl font-black">Messenger conversations</h2><p className="mt-2 text-sm text-gray-500">Choose a conversation to start replying.</p></div></div> : <>
          <header className="flex h-[65px] shrink-0 items-center gap-3 border-b border-gray-200 bg-white px-3 shadow-[0_1px_2px_rgba(0,0,0,0.04)] sm:px-4"><button type="button" onClick={() => { setMobileChatOpen(false); setSelectedId(null); setSearchParams({}); }} className="rounded-full p-2 text-[#0866ff] hover:bg-blue-50 md:hidden"><ArrowLeft size={21} /></button><ContactAvatar contact={selectedContact} size="sm" /><div className="min-w-0 flex-1"><p className="truncate text-[15px] font-black">{selectedContact.name}</p><p className={`text-xs font-medium ${selectedContact.canReply ? 'text-gray-500' : 'text-amber-600'}`}>{selectedContact.canReply ? 'You can reply' : 'Waiting for a new message'}</p></div>{leadIntelligenceEnabled && <button type="button" onClick={() => setInfoOpen((value) => !value)} className={`rounded-full p-2.5 ${infoOpen ? 'bg-blue-50 text-[#0866ff]' : 'text-[#0866ff] hover:bg-blue-50'}`}><Info size={21} /></button>}</header>
          {!selectedContact.canReply && <div className="border-b border-amber-100 bg-amber-50 px-4 py-2.5 text-center text-xs font-bold text-amber-800">You can reply after this customer sends a new message.</div>}
          <div ref={messageScrollRef} onScroll={(event) => { const element = event.currentTarget; shouldStickToBottom.current = element.scrollHeight - element.scrollTop - element.clientHeight < 100; if (element.scrollTop < 80) void loadOlderMessages(); }} className="min-h-0 flex-1 overflow-y-auto overscroll-contain px-3 py-5 sm:px-6">
            {messagesQuery.isPending ? <div className="flex h-full items-center justify-center"><Loader2 className="animate-spin text-[#0866ff]" /></div> : <div className="mx-auto max-w-3xl space-y-5">{messagesQuery.data?.hasOlder && <div className="py-1 text-center text-xs font-semibold text-gray-400">{isLoadingOlder ? 'Loading older messages…' : 'Scroll up for older messages'}</div>}{groupedMessages.map((group) => <section key={group.label} className="space-y-2"><div className="py-2 text-center"><span className="text-xs font-bold text-gray-400">{group.label}</span></div>{group.messages.map((message) => <MessageBubble key={message.id} message={message} repliedMessage={message.replyToMid ? messageByMid.get(message.replyToMid) : undefined} onReply={() => setReplyingTo(message)} onReact={(reaction) => handleReaction(message, reaction)} />)}</section>)}<div ref={messagesEndRef} /></div>}
          </div>
          <footer className="shrink-0 border-t border-gray-100 bg-white px-2 pb-3 pt-2 sm:px-4">
            {replyingTo && <div className="mx-auto mb-2 flex max-w-3xl items-center gap-3 rounded-xl bg-gray-50 px-3 py-2"><div className="min-w-0 flex-1 border-l-2 border-[#0866ff] pl-3"><p className="text-xs font-black text-[#0866ff]">Replying to {replyingTo.direction === 'outbound' ? 'your Page' : selectedContact.name}</p><p className="truncate text-xs text-gray-500">{replyingTo.text || replyingTo.fileName || replyingTo.type}</p></div><button type="button" onClick={() => setReplyingTo(null)} className="rounded-full p-1.5 hover:bg-gray-200"><X size={15} /></button></div>}
            {selectedAttachment && <div className="mx-auto mb-2 flex max-w-3xl items-center gap-3 rounded-2xl border border-blue-100 bg-blue-50/60 p-2.5"><div className="flex h-16 w-16 shrink-0 items-center justify-center overflow-hidden rounded-xl bg-white">{selectedAttachment.file.type.startsWith('image/') ? <img src={selectedAttachment.dataUrl} alt={selectedAttachment.file.name} className="h-full w-full object-cover" /> : selectedAttachment.file.type.startsWith('video/') ? <video src={selectedAttachment.dataUrl} className="h-full w-full object-cover" /> : <FileText className="text-[#0866ff]" />}</div><div className="min-w-0 flex-1"><p className="truncate text-sm font-bold text-gray-800">{selectedAttachment.file.name}</p><p className="text-xs text-gray-500">Ready to send</p></div><button type="button" onClick={() => setSelectedAttachment(null)} className="rounded-full p-2 text-gray-500 hover:bg-white" aria-label="Remove attachment"><X size={17} /></button><button type="button" disabled={busy} onClick={() => sendFile(selectedAttachment.file, selectedAttachment.dataUrl)} className="rounded-full bg-[#0866ff] p-2.5 text-white hover:bg-blue-700 disabled:opacity-40" aria-label="Send attachment"><Send size={18} fill="currentColor" /></button></div>}
            <div className="relative mx-auto flex max-w-3xl items-end gap-1.5">
              <input ref={fileInputRef} type="file" multiple className="hidden" onChange={(event) => handleFiles(event.target.files)} accept="image/*,video/*,audio/*,.pdf,.doc,.docx,.xls,.xlsx,.zip,.txt" />
              <div className={`relative overflow-hidden transition-all duration-200 ease-out ${draft.length ? 'w-0 opacity-0' : 'w-11 opacity-100'}`} aria-hidden={Boolean(draft.length)}><button type="button" disabled={!selectedContact.canReply || busy || Boolean(draft.length)} onClick={() => setMoreOpen((value) => !value)} className="rounded-full p-2.5 text-[#0866ff] hover:bg-blue-50 disabled:opacity-40"><Plus size={22} /></button>{moreOpen && <div className="absolute bottom-full left-0 z-30 mb-2 w-52 rounded-2xl border border-gray-100 bg-white p-2 shadow-xl"><button type="button" onClick={() => { fileInputRef.current?.click(); setMoreOpen(false); }} className="flex w-full items-center gap-3 rounded-xl px-3 py-2.5 text-left text-sm font-bold hover:bg-gray-50"><Paperclip size={18} className="text-[#0866ff]" /> Add attachment</button><button type="button" onClick={() => { setChoicesOpen(true); setMoreOpen(false); }} className="flex w-full items-center gap-3 rounded-xl px-3 py-2.5 text-left text-sm font-bold hover:bg-gray-50"><MoreHorizontal size={18} className="text-[#0866ff]" /> Reply choices</button><button type="button" onClick={() => { setCardOpen(true); setMoreOpen(false); }} className="flex w-full items-center gap-3 rounded-xl px-3 py-2.5 text-left text-sm font-bold hover:bg-gray-50"><ImageIcon size={18} className="text-[#0866ff]" /> Share a card</button></div>}</div>
              <button type="button" disabled={!selectedContact.canReply || busy} onClick={() => fileInputRef.current?.click()} className="hidden rounded-full p-2.5 text-[#0866ff] hover:bg-blue-50 disabled:opacity-40 sm:block"><ImageIcon size={21} /></button>
              <button type="button" disabled={!selectedContact.canReply || busy || Boolean(draft.length)} onClick={toggleRecording} className={`overflow-hidden transition-all duration-200 ease-out ${draft.length ? 'w-0 p-0 opacity-0' : `rounded-full p-2.5 hover:bg-blue-50 disabled:opacity-40 ${recording ? 'animate-pulse bg-red-50 text-red-600' : 'text-[#0866ff]'}`}`}><Mic size={21} /></button>
              <div className={`relative flex min-h-10 min-w-0 flex-1 items-end rounded-[22px] bg-[#f0f2f5] px-3 transition-all duration-200 ease-out ${draft.length ? 'min-h-12' : ''}`}><textarea ref={textareaRef} value={draft} disabled={!selectedContact.canReply || busy} onChange={(event) => { setDraft(event.target.value); notifyTyping(); }} onKeyDown={(event) => { if (event.key === 'Enter' && !event.shiftKey) { event.preventDefault(); handleSendText(); } }} rows={1} className="max-h-32 min-h-5 min-w-0 flex-1 resize-none bg-transparent py-2.5 text-[15px] leading-5 outline-none transition-[height] duration-200 disabled:cursor-not-allowed" placeholder={selectedContact.canReply ? 'Aa' : 'Waiting for customer'} /><button type="button" disabled={!selectedContact.canReply || Boolean(draft.length)} onClick={() => setEmojiOpen((value) => !value)} className={`mb-1 overflow-hidden rounded-full p-1.5 text-[#0866ff] transition-all duration-200 hover:bg-blue-100 disabled:opacity-30 ${draft.length ? 'w-0 p-0 opacity-0' : ''}`}><Smile size={20} /></button>{emojiOpen && <div className="absolute bottom-full right-0 z-30 mb-2 grid w-56 grid-cols-6 gap-1 rounded-2xl border border-gray-100 bg-white p-3 shadow-xl">{EMOJIS.map((emoji) => <button key={emoji} type="button" onClick={() => { setDraft((current) => current + emoji); notifyTyping(); }} className="rounded-lg p-1 text-xl hover:bg-gray-100">{emoji}</button>)}</div>}</div>
              {draft.length ? <button type="button" disabled={busy || !selectedContact.canReply || !draft.trim()} onClick={() => handleSendText()} className="rounded-full p-2.5 text-[#0866ff] hover:bg-blue-50 disabled:opacity-40">{sendText.isPending ? <Loader2 size={22} className="animate-spin" /> : <Send size={22} fill="currentColor" />}</button> : <button type="button" disabled={busy || !selectedContact.canReply} onClick={() => handleSendText('👍')} className="rounded-full p-2.5 text-[#0866ff] hover:bg-blue-50 disabled:opacity-40"><ThumbsUp size={22} fill="currentColor" /></button>}
            </div>
          </footer>
        </>}
      </main>

      {selectedContact && leadIntelligenceEnabled && infoOpen && <LeadIntelligencePanel lead={leadIntelligence.data} loading={leadIntelligence.isPending || leadIntelligence.isFetching} error={leadIntelligence.error instanceof Error ? leadIntelligence.error.message : null} onClose={() => setInfoOpen(false)} onRefresh={() => leadIntelligence.refetch()} onSendSuggestion={sendSuggestedReply} />}

      <ChoicesModal open={choicesOpen} pending={sendChoices.isPending} onClose={() => setChoicesOpen(false)} onSend={async (text, options) => { if (!selectedId) return; try { await sendChoices.mutateAsync({ contactId: selectedId, text, options: options.map((title) => ({ title })), replyToMid: replyingTo?.mid || undefined }); setChoicesOpen(false); setReplyingTo(null); } catch (error) { toast.error(friendlyError(error, 'Choices could not be sent. Please try again.')); } }} />
      <CardModal open={cardOpen} pending={sendCard.isPending} onClose={() => setCardOpen(false)} onSend={async (card) => { if (!selectedId) return; try { await sendCard.mutateAsync({ contactId: selectedId, ...card, replyToMid: replyingTo?.mid || undefined }); setCardOpen(false); setReplyingTo(null); } catch (error) { toast.error(friendlyError(error, 'Card could not be sent. Please try again.')); } }} />
    </div>
  );
};

export default MessengerPage;
