import React, { FormEvent, KeyboardEvent, useEffect, useRef, useState } from 'react';
import { Activity, Bot, Check, ChevronRight, CircleAlert, LoaderCircle, Paperclip, RotateCcw, Send, ShieldCheck, Sparkles, StopCircle, X } from 'lucide-react';
import { api } from '../lib/api';

type Role = 'user' | 'assistant';
interface PlaygroundSource { id?: string | null; title: string; text: string; score: number; sourceType?: string }
interface TokenUsage { inputTokens: number | null; outputTokens: number | null; inputSource: 'reported' | 'estimated' | 'unavailable'; outputSource: 'reported' | 'estimated' | 'unavailable'; cachedInputTokens?: number | null; cachedInputSource?: 'reported' | 'estimated' | 'unavailable'; cacheWriteInputTokens?: number | null; cacheWriteInputSource?: 'reported' | 'estimated' | 'unavailable'; estimatedReusablePrefixTokens?: number; cacheEstimateMethod?: string; cacheEstimateConfidence?: string }
interface TokenUsageSummary { apiCalls: number; inputTokens: number; outputTokens: number; reportedInputTokens: number; estimatedInputTokens: number; reportedOutputTokens: number; estimatedOutputTokens: number; inputUnknownCalls: number; outputUnknownCalls: number; cachedInputTokens?: number; cachedInputUnknownCalls?: number; reportedCachedInputTokens?: number; estimatedCachedInputTokens?: number; reportedCacheWriteInputTokens?: number; estimatedCacheWriteInputTokens?: number; cacheWriteUnknownCalls?: number; estimatedReusablePrefixTokens?: number; unit?: string }
interface AgentReply {
  reply: string;
  customerId?: string | null;
  toolCalls?: Array<{ id: string; name: string; input: unknown; ok: boolean; result: unknown }>;
  sources?: PlaygroundSource[];
  model?: string;
  provider?: string;
  systemPrompt?: string;
  conversationSummary?: string;
  tokenUsage?: TokenUsageSummary;
  orchestration?: unknown;
  specialistOutputs?: unknown;
}
interface ActivityEvent { type?: string; stage?: string; modelRole?: string; status?: string; attempt?: number; maxAttempts?: number; iteration?: number; agentId?: string; tool?: string; toolName?: string; toolCallId?: string; modelId?: string; provider?: string; latencyMs?: number; message?: string; input?: unknown; request?: unknown; inputKeys?: string[]; availableTools?: string[]; toolResults?: number; resultSummary?: Record<string, unknown>; output?: unknown; systemPrompt?: string; productQuery?: string | null; location?: string | null; evidenceGaps?: string[]; decision?: string; error?: string; tokenUsage?: TokenUsage; tokenUsageSummary?: TokenUsageSummary; at?: string }
interface PlaygroundAttachment { id: string; name: string; mimeType: string; type: string; size: number; url?: string }
interface ChatMessage { id: string; role: Role; text: string; jobId?: string; jobStatus?: string; attachments?: PlaygroundAttachment[]; result?: AgentReply; systemPrompt?: string; activity?: ActivityEvent[]; activityOpen?: boolean; pending?: boolean; queued?: boolean }
interface SandboxCustomer { id: string; name: string; city: string | null; orderCount: number }

const suggestions = [
  'I need a device that helps with asthma breathing.',
  'What is your return policy?',
  'How long does delivery take to Chattogram?',
  'Can you check the status of my order?',
];
const PLAYGROUND_CONVERSATION_KEY = 'agent_playground_conversation_v1';

function activityAgentLabel(event: ActivityEvent): string {
  if (event.agentId === 'primary_conversation_agent') return 'Primary Agent';
  if (event.agentId === 'attachment_understanding') return 'Attachment Understanding';
  if (event.agentId === 'product_discovery') return 'Product search model';
  if (event.agentId === 'customer_search') return 'Customer search model';
  return 'Primary Agent';
}

function modelRequestLabel(event: ActivityEvent): string {
  if (event.agentId === 'product_discovery') return 'Product search tool model request';
  if (event.agentId === 'customer_search') return 'Customer search tool model request';
  return event.agentId === 'attachment_understanding'
    ? 'Attachment analysis model request'
    : 'Primary Agent model request';
}

function currentAgentActivity(events: ActivityEvent[] = []): ActivityEvent[] {
  return events.filter((event) =>
    event.agentId === 'primary_conversation_agent'
    || event.agentId === 'attachment_understanding'
    || event.agentId === 'product_discovery'
    || event.agentId === 'customer_search'
  );
}

function isLegacyPlaygroundReply(message: ChatMessage): boolean {
  return message.role === 'assistant'
    && Array.isArray(message.result?.specialistOutputs)
    && message.result.specialistOutputs.length > 0;
}

interface ModelCallOutputView { text: string; toolCalls: Array<{ name: string; arguments: unknown; argumentsError: boolean }> }

function modelCallOutput(event: ActivityEvent): ModelCallOutputView | null {
  if (event.stage !== 'model_call' || !event.output || typeof event.output !== 'object' || Array.isArray(event.output)) return null;
  const output = event.output as { text?: unknown; toolCalls?: unknown };
  const text = typeof output.text === 'string' ? output.text.trim() : '';
  const toolCalls: ModelCallOutputView['toolCalls'] = [];
  if (Array.isArray(output.toolCalls)) {
    for (const raw of output.toolCalls) {
      if (!raw || typeof raw !== 'object') continue;
      const call = raw as { name?: unknown; arguments?: unknown; argumentsError?: unknown };
      const name = typeof call.name === 'string' ? call.name : '';
      if (name) toolCalls.push({ name, arguments: call.arguments, argumentsError: Boolean(call.argumentsError) });
    }
  }
  return text || toolCalls.length ? { text, toolCalls } : null;
}

const ModelCallOutput: React.FC<{ event: ActivityEvent }> = ({ event }) => {
  const output = modelCallOutput(event);
  if (!output) return null;
  return (
    <div className="mt-1 rounded-lg border border-violet-100 bg-white px-2 py-1.5 text-slate-700">
      <div className="text-[9px] font-semibold uppercase tracking-wide text-violet-700">Model output</div>
      {output.text && <p className="mt-0.5 whitespace-pre-wrap break-words">{output.text}</p>}
      {output.toolCalls.length > 0 && <div className="mt-1 space-y-1">
        {output.toolCalls.map((call, index) => <div key={`${call.name}-${index}`} className="rounded bg-violet-50 px-1.5 py-1 text-violet-900">
          <span className="font-semibold">Requested {call.name}</span>
          {call.argumentsError && <span className="ml-1 text-rose-700">invalid arguments</span>}
          <pre className="mt-0.5 max-h-40 overflow-auto whitespace-pre-wrap break-words text-[9px]">{JSON.stringify(call.arguments ?? {}, null, 2)}</pre>
        </div>)}
      </div>}
    </div>
  );
};

function savedConversationId(): string {
  try { return window.localStorage.getItem(PLAYGROUND_CONVERSATION_KEY) ?? ''; } catch { return ''; }
}

export const AgentPlaygroundPage: React.FC = () => {
  const [messages, setMessages] = useState<ChatMessage[]>([]);
  const [draft, setDraft] = useState('');
  const [busy, setBusy] = useState(false);
  const [activeJobId, setActiveJobId] = useState('');
  const [uploading, setUploading] = useState(false);
  const [pendingAttachments, setPendingAttachments] = useState<PlaygroundAttachment[]>([]);
  const [error, setError] = useState<string | null>(null);
  const [customers, setCustomers] = useState<SandboxCustomer[]>([]);
  const [customerId, setCustomerId] = useState('');
  const [conversationSummary, setConversationSummary] = useState('');
  const initialConversationId = useRef(savedConversationId());
  const [conversationId, setConversationId] = useState(initialConversationId.current);
  const [loadingSavedConversation, setLoadingSavedConversation] = useState(Boolean(initialConversationId.current));
  const bottomRef = useRef<HTMLDivElement>(null);
  const attachmentInputRef = useRef<HTMLInputElement>(null);
  const busyRef = useRef(false);
  const activeJobRef = useRef('');

  useEffect(() => {
    let active = true;
    const fetchCustomers = async () => {
      try {
        const result = await api.get<{ customers: SandboxCustomer[] }>('/overview/test-agent/customers');
        if (active) setCustomers(result.customers);
      } catch {
        if (active) setCustomers([]);
      }
    };
    void fetchCustomers();
    return () => { active = false; };
  }, []);
  useEffect(() => {
    const savedId = initialConversationId.current;
    if (!savedId) return;
    let active = true;
    void api.get<{ conversation: { id: string; customerId: string | null; messages: ChatMessage[]; pendingAttachments?: PlaygroundAttachment[]; conversationSummary: string } }>(`/overview/test-agent/conversations/${encodeURIComponent(savedId)}`)
      .then(({ conversation }) => {
        if (!active) return;
        setCustomerId(conversation.customerId ?? '');
        setConversationSummary(conversation.conversationSummary ?? '');
        setPendingAttachments(conversation.pendingAttachments ?? []);
        const savedMessages = conversation.messages ?? [];
        setMessages(savedMessages.map((message) => ({ ...message, activityOpen: message.activityOpen ?? true })));
        const pendingRun = [...savedMessages].reverse().find((message) => message.role === 'assistant' && message.pending && message.jobId);
        if (pendingRun?.jobId) { activeJobRef.current = pendingRun.jobId; setActiveJobId(pendingRun.jobId); busyRef.current = true; setBusy(true); }
      })
      .catch(() => {
        try { window.localStorage.removeItem(PLAYGROUND_CONVERSATION_KEY); } catch { /* Ignore unavailable storage. */ }
        if (active) setConversationId('');
      })
      .finally(() => { if (active) setLoadingSavedConversation(false); });
    return () => { active = false; };
  }, []);
  useEffect(() => {
    bottomRef.current?.scrollIntoView({ behavior: 'smooth', block: 'end' });
  }, [messages, busy]);

  const watchJob = async (runId: string, isActive: () => boolean = () => true) => {
    let consecutiveErrors = 0;
    while (activeJobRef.current === runId && isActive()) {
      try {
        const state = await api.get<{ job: { id: string; status: string; cancelRequested: boolean }; conversation: { messages: ChatMessage[]; conversationSummary: string } }>(`/overview/test-agent/jobs/${encodeURIComponent(runId)}`);
        consecutiveErrors = 0;
        setMessages((current) => {
          const currentById = new Map(current.map((message) => [message.id, message]));
          const serverMessages = (state.conversation.messages ?? []).map((message) => {
            const previous = currentById.get(message.id);
            currentById.delete(message.id);
            const merged: ChatMessage = {
              ...previous,
              ...message,
              // Keep a locally visible reply if a lagging snapshot temporarily
              // carries an empty text field; completion snapshots otherwise win.
              text: message.text || previous?.text || '',
              activity: message.activity?.length ? message.activity : previous?.activity ?? [],
              activityOpen: previous?.activityOpen ?? message.activityOpen ?? true,
            };
            return merged.jobId === runId ? { ...merged, jobStatus: state.job.status } : merged;
          });
          // A poll can race with a message submit or a worker write. Preserve
          // optimistic/local items until they appear in the persisted snapshot.
          return [...serverMessages, ...currentById.values()];
        });
        setConversationSummary(state.conversation.conversationSummary ?? '');
        const status = state.job.status;
        if (['completed', 'cancelled', 'failed'].includes(status)) {
          activeJobRef.current = '';
          setActiveJobId('');
          busyRef.current = false;
          setBusy(false);
          return;
        }
      } catch (err) {
        consecutiveErrors += 1;
        if (consecutiveErrors >= 5) {
          setError(err instanceof Error ? `Could not read the background run status: ${err.message}` : 'Could not read the background run status.');
          activeJobRef.current = '';
          setActiveJobId('');
          busyRef.current = false;
          setBusy(false);
          return;
        }
      }
      await new Promise((resolve) => window.setTimeout(resolve, 1000));
    }
  };

  useEffect(() => {
    if (!activeJobId) return;
    let active = true;
    void watchJob(activeJobId, () => active);
    return () => { active = false; };
  }, [activeJobId]);

  const send = async (rawText: string) => {
    const text = rawText.trim() || (pendingAttachments.length ? 'Please review the attached file(s) in detail.' : '');
    if (!text || uploading || loadingSavedConversation) return;
    const attached = [...pendingAttachments];
    if (attached.length > 10) { setError('A playground conversation can have up to 10 pending attachments.'); return; }
    const activeConversationId = conversationId || crypto.randomUUID();
    const userMessageId = crypto.randomUUID();
    const isNewRun = !busyRef.current;
    const assistantId = isNewRun ? crypto.randomUUID() : '';
    setConversationId(activeConversationId);
    try { window.localStorage.setItem(PLAYGROUND_CONVERSATION_KEY, activeConversationId); } catch { /* Database persistence remains available. */ }
    setMessages((current) => isNewRun ? [...current, { id: userMessageId, role: 'user', text, attachments: attached }, { id: assistantId, role: 'assistant', text: '', activity: [], activityOpen: true, pending: true }] : [...current, { id: userMessageId, role: 'user', text, attachments: attached, queued: true }]);
    setDraft('');
    setError(null);
    if (isNewRun) { busyRef.current = true; setBusy(true); }
    try {
      const response = await api.post<{ job: { runId: string; status: string; queued: boolean } }>('/overview/test-agent/jobs', { question: text, attachmentIds: attached.map((attachment) => attachment.id), customerId: customerId || undefined, playgroundConversationId: activeConversationId, userMessageId });
      const runId = response.job.runId;
      if (!response.job.queued) {
        activeJobRef.current = runId;
        setActiveJobId(runId);
        busyRef.current = true;
        setBusy(true);
      } else {
        setMessages((current) => current.map((message) => message.id === userMessageId ? { ...message, queued: true } : message));
      }
      setPendingAttachments((current) => current.filter((item) => !attached.some((used) => used.id === item.id)));
      if (activeJobRef.current === '' || activeJobRef.current === runId) { activeJobRef.current = runId; setActiveJobId(runId); }
    } catch (err) {
      const messageText = err instanceof Error ? err.message : 'The AI request failed. Try again.';
      setError(messageText);
      if (isNewRun) setMessages((current) => current.map((message) => message.id === assistantId ? { ...message, text: messageText, pending: false } : message));
      else setMessages((current) => current.filter((message) => message.id !== userMessageId));
      if (isNewRun) { busyRef.current = false; setBusy(false); }
    }
  };

  const cancelRun = async () => {
    const runId = activeJobId;
    if (!runId) return;
    try {
      await api.post(`/overview/test-agent/jobs/${encodeURIComponent(runId)}/cancel`, {});
      setError('Cancellation requested. The worker will stop at its next safe checkpoint.');
    } catch (err) {
      setError(err instanceof Error ? `Could not cancel the run: ${err.message}` : 'Could not cancel the run.');
    }
  };

  const uploadAttachments = async (files: FileList | null) => {
    if (!files?.length || uploading || loadingSavedConversation) return;
    const activeConversationId = conversationId || crypto.randomUUID();
    setConversationId(activeConversationId);
    try { window.localStorage.setItem(PLAYGROUND_CONVERSATION_KEY, activeConversationId); } catch { /* Database persistence remains available. */ }
    setUploading(true);
    setError(null);
    try {
      for (const file of Array.from(files)) {
        const response = await api.upload<{ attachment: PlaygroundAttachment }>('/overview/test-agent/attachments', file, 'file', { playgroundConversationId: activeConversationId });
        setPendingAttachments((current) => [...current, response.attachment]);
      }
    } catch (err) {
      setError(err instanceof Error ? err.message : 'The attachment could not be uploaded.');
    } finally {
      setUploading(false);
      if (attachmentInputRef.current) attachmentInputRef.current.value = '';
    }
  };

  const clearChat = async () => {
      if (busy || uploading) return;
    setError(null);
    try {
      if (conversationId) await api.del(`/overview/test-agent/conversations/${encodeURIComponent(conversationId)}`);
      try { window.localStorage.removeItem(PLAYGROUND_CONVERSATION_KEY); } catch { /* Ignore unavailable storage. */ }
      setMessages([]);
      setPendingAttachments([]);
      setConversationSummary('');
      setCustomerId('');
      setConversationId('');
    } catch (err) {
      setError(err instanceof Error ? `Could not delete the saved conversation: ${err.message}` : 'Could not delete the saved conversation.');
    }
  };

  const handleSubmit = (event: FormEvent) => {
    event.preventDefault();
    void send(draft);
  };

  const handleKeyDown = (event: KeyboardEvent<HTMLTextAreaElement>) => {
    if (event.key === 'Enter' && !event.shiftKey) {
      event.preventDefault();
      void send(draft);
    }
  };

  return (
    <div className="mx-auto flex min-h-[calc(100dvh-180px)] max-w-5xl flex-col overflow-hidden rounded-3xl border border-slate-200 bg-white shadow-sm">
      <header className="flex flex-wrap items-center justify-between gap-3 border-b border-slate-100 px-5 py-4 sm:px-7">
        <div className="flex items-center gap-3">
          <div className="flex h-10 w-10 items-center justify-center rounded-2xl bg-slate-900 text-white"><Bot className="h-5 w-5" /></div>
          <div>
            <div className="flex items-center gap-2">
              <h1 className="text-sm font-bold text-slate-900">AI Orchestration Playground</h1>
              <span className="rounded-full bg-amber-100 px-2 py-0.5 text-[10px] font-semibold text-amber-800">Temporary</span>
            </div>
            <p className="mt-0.5 text-xs text-slate-500">Test the shared Primary Agent, its tools, and reply generation.</p>
          </div>
        </div>
        <div className="flex items-center gap-2">
          {busy && <button type="button" onClick={() => void cancelRun()} disabled={!activeJobId} className="inline-flex items-center gap-2 rounded-xl border border-rose-200 px-3 py-2 text-xs font-semibold text-rose-700 hover:bg-rose-50 disabled:opacity-40"><StopCircle className="h-3.5 w-3.5" /> Cancel run</button>}
          <button type="button" onClick={() => void clearChat()} disabled={busy || uploading || (messages.length === 0 && pendingAttachments.length === 0 && !conversationId)} className="inline-flex items-center gap-2 rounded-xl border border-slate-200 px-3 py-2 text-xs font-semibold text-slate-600 hover:bg-slate-50 disabled:cursor-not-allowed disabled:opacity-40">
            <RotateCcw className="h-3.5 w-3.5" /> Clear chat
          </button>
        </div>
      </header>

      <div className="flex items-start gap-2 border-b border-amber-200 bg-amber-50 px-5 py-2.5 text-[11px] text-amber-900 sm:px-7">
        <ShieldCheck className="mt-0.5 h-4 w-4 shrink-0 text-amber-700" /> <span><strong>Live tenant data:</strong> confirmed order requests can create or update customer records and create real orders. Clear chat removes its transcript and playground uploads; customer and order records remain.</span>
      </div>

      {conversationSummary && <div className="border-b border-slate-100 bg-indigo-50/40 px-5 py-2.5 text-xs text-indigo-950 sm:px-7"><strong>Rolling conversation summary:</strong> {conversationSummary}</div>}

      <div className="flex flex-wrap items-center gap-3 border-b border-slate-100 px-5 py-3 sm:px-7">
        <label htmlFor="sandbox-customer" className="text-xs font-semibold text-slate-600">Customer context</label>
        <select id="sandbox-customer" value={customerId} disabled={busy || messages.length > 0} onChange={(event) => setCustomerId(event.target.value)} className="max-w-full rounded-xl border border-slate-200 bg-white px-3 py-2 text-xs text-slate-700 disabled:bg-slate-50">
          <option value="">Generic test customer</option>
          {customers.map((customer) => <option key={customer.id} value={customer.id}>{customer.name}{customer.city ? ` · ${customer.city}` : ''} · {customer.orderCount} order(s)</option>)}
        </select>
        {messages.length > 0 && <span className="text-[10px] text-slate-400">Clear the chat to change customer context.</span>}
      </div>

      <section className="flex-1 space-y-5 overflow-y-auto px-4 py-5 sm:px-7" aria-live="polite">
        {messages.length === 0 && (
          <div className="mx-auto max-w-2xl py-10 text-center">
            <div className="mx-auto mb-4 flex h-12 w-12 items-center justify-center rounded-2xl bg-indigo-50 text-indigo-700"><Sparkles className="h-6 w-6" /></div>
            <h2 className="text-lg font-bold text-slate-900">Start a test conversation</h2>
            <p className="mx-auto mt-2 max-w-lg text-sm leading-6 text-slate-500">Messages stay in this browser session. The Primary Agent uses shared model settings and tools with this tenant’s knowledge, products, and customer records.</p>
            <div className="mt-6 grid gap-2 sm:grid-cols-2">
          {suggestions.map((suggestion) => <button key={suggestion} type="button" onClick={() => void send(suggestion)} disabled={loadingSavedConversation || uploading} className="rounded-2xl border border-slate-200 bg-white p-3 text-left text-xs leading-5 text-slate-600 hover:border-indigo-300 hover:bg-indigo-50/50 disabled:opacity-50">{suggestion}</button>)}
            </div>
          </div>
        )}

        {messages.map((message) => {
          const activity = currentAgentActivity(message.activity);
          return (
          <article key={message.id} className={`flex gap-3 ${message.role === 'user' ? 'justify-end' : 'justify-start'}`}>
            {message.role === 'assistant' && <div className="mt-1 flex h-8 w-8 shrink-0 items-center justify-center rounded-xl bg-slate-900 text-white"><Bot className="h-4 w-4" /></div>}
            <div className={`max-w-[88%] space-y-2 sm:max-w-[78%] ${message.role === 'user' ? 'items-end' : ''}`}>
              {(message.text || message.pending) && <div className={`whitespace-pre-wrap rounded-2xl px-4 py-3 text-sm leading-6 ${message.role === 'user' ? 'rounded-br-md bg-indigo-600 text-white' : 'rounded-bl-md border border-slate-200 bg-white text-slate-800'}`}>{message.pending && !message.text ? <span className="inline-flex items-center gap-2 text-slate-500"><LoaderCircle className="h-4 w-4 animate-spin" />{activity.length ? 'The Primary Agent is working; live details are below…' : message.jobStatus === 'pending' ? 'Queued for the background worker…' : 'Starting the Primary Agent…'}</span> : message.text}{message.queued && <span className="mt-1 flex items-center gap-1.5 text-[10px] text-indigo-100"><LoaderCircle className="h-3 w-3 animate-spin" />Added to the active run; one reply will cover the queued messages.</span>}</div>}
              {isLegacyPlaygroundReply(message) && <p className="text-xs text-[var(--color-text-secondary)]">Saved from an earlier Playground workflow. New replies use the Primary Agent.</p>}
              {message.attachments?.length ? <div className="flex flex-wrap gap-1.5">{message.attachments.map((attachment) => <span key={attachment.id} className="rounded-lg border border-slate-200 bg-white px-2 py-1 text-[10px] text-slate-600">{attachment.name} · {attachment.mimeType}</span>)}</div> : null}
              {activity.length > 0 && <details open={message.activityOpen ?? true} onToggle={(event) => { const open = event.currentTarget.open; setMessages((current) => current.map((item) => item.id === message.id && item.activityOpen !== open ? { ...item, activityOpen: open } : item)); }} className="rounded-xl border border-indigo-100 bg-indigo-50/60 px-3 py-2">
                <summary className="flex cursor-pointer list-none items-center gap-2 text-[11px] font-semibold text-indigo-900"><Activity className="h-3.5 w-3.5" /> Primary Agent activity · {activity.length} steps {message.pending && <span className="ml-auto inline-flex items-center gap-1 font-medium text-indigo-600"><LoaderCircle className="h-3 w-3 animate-spin" />Live</span>}</summary>
                {activity.some((event) => event.stage === 'model_call') && !activity.some((event) => event.stage === 'model_call' && event.tokenUsage) && !message.result?.tokenUsage && <p className="mt-2 rounded-lg bg-amber-50 px-2.5 py-2 text-[10px] text-amber-800">Token usage was not recorded for this saved run, so its per-call counts cannot be recovered.</p>}
                <ol className="mt-2 space-y-2 border-l border-indigo-200 pl-3">
                  {activity.map((event, index) => <li key={`${event.at ?? 'event'}-${index}`} className="relative text-[10px] leading-4 text-slate-700">
                    <span className="absolute -left-[17px] top-0.5 flex h-3 w-3 items-center justify-center rounded-full bg-white text-indigo-600">{event.status === 'failed' || event.status === 'fallback' ? <CircleAlert className="h-3 w-3 text-rose-600" /> : event.status === 'completed' ? <Check className="h-3 w-3" /> : <LoaderCircle className="h-3 w-3 animate-spin" />}</span>
                    <div className="flex flex-wrap items-center gap-1.5"><strong>{activityAgentLabel(event)}</strong>{(event.toolName || event.tool) && <><ChevronRight className="h-3 w-3 text-slate-400" /><span>{event.toolName || event.tool}</span></>}{event.modelId && <span className="rounded bg-white/80 px-1.5 py-0.5 text-slate-500">{event.modelId}</span>}{event.iteration && <span className="rounded bg-violet-100 px-1.5 py-0.5 text-violet-700">step {event.iteration}</span>}{event.attempt && <span className="rounded bg-violet-100 px-1.5 py-0.5 text-violet-700">attempt {event.attempt}/{event.maxAttempts ?? 3}</span>}{event.tokenUsage && <span className="rounded bg-sky-100 px-1.5 py-0.5 text-sky-800">In: {event.tokenUsage.inputTokens ?? 'unavailable'} ({event.tokenUsage.inputSource}) · Out: {event.tokenUsage.outputTokens ?? 'unavailable'} ({event.tokenUsage.outputSource}) · Cache read: {event.tokenUsage.cachedInputTokens ?? 'not reported'} ({event.tokenUsage.cachedInputSource ?? 'unavailable'}) · Cache write: {event.tokenUsage.cacheWriteInputTokens ?? 'not reported'} ({event.tokenUsage.cacheWriteInputSource ?? 'unavailable'}){event.tokenUsage.estimatedReusablePrefixTokens != null ? ` · Reusable prefix estimate: ~${event.tokenUsage.estimatedReusablePrefixTokens.toLocaleString()} (${event.tokenUsage.cacheEstimateConfidence ?? 'estimate'})` : ''}{event.tokenUsage.cachedInputTokens != null && event.tokenUsage.inputTokens != null && event.tokenUsage.inputTokens > 0 ? ` · reported read share ${((event.tokenUsage.cachedInputTokens / event.tokenUsage.inputTokens) * 100).toFixed(1)}%` : ''}</span>}{(event.stage === 'tool' || event.stage === 'tool_execution') && !event.tokenUsage && <span className="rounded bg-slate-100 px-1.5 py-0.5 text-slate-500">No model tokens</span>}<span className={`rounded px-1.5 py-0.5 ${event.status === 'failed' ? 'bg-rose-100 text-rose-700' : event.status === 'completed' ? 'bg-emerald-100 text-emerald-700' : event.status === 'fallback' ? 'bg-orange-100 text-orange-700' : 'bg-amber-100 text-amber-700'}`}>{event.status ?? 'info'}</span></div>
                    <p className="mt-0.5">{event.message ?? 'Processing.'}{event.availableTools?.length ? ` Tools offered: ${event.availableTools.join(', ')}.` : ''}{event.productQuery ? ` Normalized product query: ${event.productQuery}.` : ''}{event.location ? ` Location passed: ${event.location}.` : ''}{event.toolResults !== undefined ? ` Tool results received: ${event.toolResults}.` : ''}</p>
                    <ModelCallOutput event={event} />
                    {event.tokenUsageSummary && <div className="mt-1 flex flex-wrap gap-1.5"><span className="rounded bg-sky-100 px-1.5 py-0.5 text-sky-800">Total input: {event.tokenUsageSummary.inputTokens.toLocaleString()}</span><span className="rounded bg-sky-100 px-1.5 py-0.5 text-sky-800">Total output: {event.tokenUsageSummary.outputTokens.toLocaleString()}</span><span className="rounded bg-emerald-100 px-1.5 py-0.5 text-emerald-800">Provider cache reads: {(event.tokenUsageSummary.reportedCachedInputTokens ?? event.tokenUsageSummary.cachedInputTokens ?? 0).toLocaleString()} reported</span><span className="rounded bg-emerald-50 px-1.5 py-0.5 text-emerald-800">Provider cache writes: {(event.tokenUsageSummary.reportedCacheWriteInputTokens ?? 0).toLocaleString()} reported</span><span className="rounded bg-amber-100 px-1.5 py-0.5 text-amber-900">Estimated reusable prompt prefix: ~{(event.tokenUsageSummary.estimatedReusablePrefixTokens ?? event.tokenUsageSummary.estimatedCachedInputTokens ?? 0).toLocaleString()} tokens (not a provider-confirmed cache hit)</span>{(event.tokenUsageSummary.cachedInputUnknownCalls ?? 0) > 0 && <span className="rounded bg-white/80 px-1.5 py-0.5 text-slate-600">Read data omitted by {event.tokenUsageSummary.cachedInputUnknownCalls} call(s)</span>}<span className="rounded bg-white/80 px-1.5 py-0.5 text-slate-600">{event.tokenUsageSummary.apiCalls} model API attempts</span></div>}
                    {(event.input !== undefined || event.request !== undefined || event.inputKeys?.length || event.resultSummary || event.output !== undefined || event.evidenceGaps?.length || event.error) && <div className="mt-1 space-y-1.5 rounded-lg bg-white/80 px-2 py-1.5 text-slate-500">
                      {event.inputKeys?.length ? <div>Input fields: {event.inputKeys.join(', ')}</div> : null}
                      {event.input !== undefined && <details><summary className="cursor-pointer">Tool input</summary><pre className="mt-1 max-h-64 overflow-auto whitespace-pre-wrap break-words rounded bg-slate-950 p-2 text-[9px] text-slate-100">{JSON.stringify(event.input, null, 2)}</pre></details>}
                      {event.request !== undefined && <details><summary className="cursor-pointer">{modelRequestLabel(event)}</summary><pre className="mt-1 max-h-96 overflow-auto whitespace-pre-wrap break-words rounded bg-slate-950 p-2 text-[9px] text-slate-100">{JSON.stringify(event.request, null, 2)}</pre></details>}
                      {event.resultSummary && <div>Result returned: {JSON.stringify(event.resultSummary)}</div>}
                      {event.output !== undefined && <details><summary className="cursor-pointer">Full output passed onward</summary><pre className="mt-1 max-h-96 overflow-auto whitespace-pre-wrap break-words rounded bg-slate-950 p-2 text-[9px] text-slate-100">{JSON.stringify(event.output, null, 2)}</pre></details>}
                      {event.evidenceGaps?.length ? <div>Evidence gaps: {event.evidenceGaps.join(', ')}</div> : null}
                      {event.error && <div className="text-rose-700">{event.error}</div>}
                    </div>}
                  </li>)}
                </ol>
              </details>}
              {message.result && <div className="space-y-2">
                <div className="flex flex-wrap items-center gap-1.5 text-[10px] text-slate-500">
                  <span className="rounded-full bg-slate-100 px-2 py-1">Primary Agent</span>
                  <span className="rounded-full bg-slate-100 px-2 py-1">{message.result.provider || 'Model'} · {message.result.model || 'unknown model'}</span>
                  {message.result.toolCalls && <span className="rounded-full bg-slate-100 px-2 py-1">{message.result.toolCalls.length} tool call(s)</span>}
                  {message.result.tokenUsage && <><span className="rounded-full bg-sky-50 px-2 py-1 text-sky-800">Input tokens{message.result.tokenUsage.inputUnknownCalls ? ' (known)' : ''}: {message.result.tokenUsage.inputTokens.toLocaleString()} ({message.result.tokenUsage.reportedInputTokens.toLocaleString()} reported, {message.result.tokenUsage.estimatedInputTokens.toLocaleString()} estimated)</span><span className="rounded-full bg-sky-50 px-2 py-1 text-sky-800">Output tokens{message.result.tokenUsage.outputUnknownCalls ? ' (known)' : ''}: {message.result.tokenUsage.outputTokens.toLocaleString()} ({message.result.tokenUsage.reportedOutputTokens.toLocaleString()} reported, {message.result.tokenUsage.estimatedOutputTokens.toLocaleString()} estimated)</span><span className="rounded-full bg-emerald-50 px-2 py-1 text-emerald-800">Provider cache reads: {(message.result.tokenUsage.reportedCachedInputTokens ?? message.result.tokenUsage.cachedInputTokens ?? 0).toLocaleString()} reported</span><span className="rounded-full bg-emerald-50 px-2 py-1 text-emerald-800">Provider cache writes: {(message.result.tokenUsage.reportedCacheWriteInputTokens ?? 0).toLocaleString()} reported</span><span className="rounded-full bg-amber-50 px-2 py-1 text-amber-900">Reusable prompt prefix estimate: ~{(message.result.tokenUsage.estimatedReusablePrefixTokens ?? message.result.tokenUsage.estimatedCachedInputTokens ?? 0).toLocaleString()} tokens; provider may not cache them</span>{(message.result.tokenUsage.cachedInputUnknownCalls ?? 0) > 0 && <span className="rounded-full bg-slate-100 px-2 py-1 text-slate-700">Cache reads omitted by {message.result.tokenUsage.cachedInputUnknownCalls} API call(s)</span>}{(message.result.tokenUsage.inputUnknownCalls + message.result.tokenUsage.outputUnknownCalls) > 0 && <span className="rounded-full bg-amber-50 px-2 py-1 text-amber-800">Counts unavailable for {message.result.tokenUsage.inputUnknownCalls} input and {message.result.tokenUsage.outputUnknownCalls} output API attempts</span>}</>}
                </div>
                {message.result.toolCalls?.length ? <div className="rounded-xl bg-indigo-50/70 px-3 py-2 text-[10px] leading-5 text-indigo-900">
                  <details>
                    <summary className="cursor-pointer font-semibold">Primary Agent tool calls ({message.result.toolCalls.length})</summary>
                    <div className="mt-2 space-y-2">{message.result.toolCalls.map((call, index) => <div key={`${call.id}-${index}`} className="rounded-lg border border-indigo-100 bg-white/80 p-2">
                      <div className="font-semibold">{call.name.replaceAll('_', ' ')} · {call.ok ? 'completed' : 'failed'}</div>
                      <details className="mt-1"><summary className="cursor-pointer">Input</summary><pre className="mt-1 max-h-40 overflow-auto whitespace-pre-wrap break-words">{JSON.stringify(call.input, null, 2)}</pre></details>
                      <details className="mt-1"><summary className="cursor-pointer">Output</summary><pre className="mt-1 max-h-64 overflow-auto whitespace-pre-wrap break-words">{JSON.stringify(call.result, null, 2)}</pre></details>
                    </div>)}</div>
                  </details>
                </div> : null}
                {message.result.sources?.length ? <details className="rounded-xl border border-slate-200 bg-white px-3 py-2">
                  <summary className="cursor-pointer text-[11px] font-semibold text-slate-600">Evidence used ({message.result.sources.length})</summary>
                  <div className="mt-2 space-y-2">
                    {message.result.sources.map((source, index) => <div key={`${source.id ?? source.title}-${index}`} className="rounded-lg bg-slate-50 p-2">
                      <div className="flex flex-wrap items-center gap-2 text-[10px] font-semibold text-slate-700"><span>{source.title}</span><span className="text-slate-400">{source.sourceType || 'knowledge'} · score {Number(source.score).toFixed(2)}</span></div>
                      <p className="mt-1 max-h-24 overflow-y-auto whitespace-pre-wrap break-words text-[10px] leading-4 text-slate-500">{source.text}</p>
                    </div>)}
                  </div>
                </details> : null}
              </div>}
              {(message.systemPrompt || message.result?.systemPrompt) && <details className="rounded-xl border border-slate-200 bg-white px-3 py-2">
                <summary className="cursor-pointer text-[11px] font-semibold text-slate-600">Primary response prompt captured for this turn ({(message.systemPrompt ?? message.result?.systemPrompt ?? '').length.toLocaleString()} characters)</summary>
                <p className="mt-2 text-[10px] text-slate-500">Saved prompt snapshot for this run. Earlier turns keep the prompt that was used at the time.</p>
                <pre className="mt-2 max-h-96 overflow-auto whitespace-pre-wrap break-words rounded-lg bg-slate-950 p-3 text-[10px] leading-4 text-slate-100">{message.systemPrompt ?? message.result?.systemPrompt}</pre>
              </details>}
            </div>
            {message.role === 'user' && <div className="mt-1 flex h-8 w-8 shrink-0 items-center justify-center rounded-xl bg-indigo-100 text-xs font-bold text-indigo-800">You</div>}
          </article>
        )})}
        {error && <div role="alert" className="ml-11 rounded-xl border border-rose-200 bg-rose-50 px-3 py-2 text-xs text-rose-700">{error}</div>}
        <div ref={bottomRef} />
      </section>

      <form onSubmit={handleSubmit} className="border-t border-slate-100 bg-white p-3 sm:p-5">
        <input ref={attachmentInputRef} type="file" multiple accept="image/*,video/*,audio/*,.pdf,.txt,.csv,.tsv,.json,.xml,.yaml,.yml,.html,.htm,.log,.eml,.md,.doc,.docx,.odt,.xls,.xlsx,.ods,.ppt,.pptx,.odp,.rtf" className="hidden" onChange={(event) => void uploadAttachments(event.target.files)} />
        {pendingAttachments.length > 0 && <div className="mb-2 flex flex-wrap gap-2">{pendingAttachments.map((attachment) => <span key={attachment.id} className="inline-flex max-w-full items-center gap-1.5 rounded-xl border border-indigo-200 bg-indigo-50 px-2.5 py-1.5 text-[10px] text-indigo-800"><span className="max-w-56 truncate">{attachment.name}</span><span className="text-indigo-500">{attachment.mimeType}</span><button type="button" disabled={uploading} aria-label={`Remove ${attachment.name}`} onClick={() => { setPendingAttachments((current) => current.filter((item) => item.id !== attachment.id)); void api.del(`/overview/test-agent/attachments/${encodeURIComponent(attachment.id)}`).catch(() => setError('Could not remove the uploaded attachment from storage.')); }} className="rounded p-0.5 hover:bg-indigo-100 disabled:opacity-40"><X className="h-3 w-3" /></button></span>)}</div>}
        <div className="flex items-end gap-2 rounded-2xl border border-slate-200 bg-slate-50 p-2 focus-within:border-indigo-300 focus-within:ring-2 focus-within:ring-indigo-100">
          <button type="button" onClick={() => attachmentInputRef.current?.click()} disabled={uploading || loadingSavedConversation || pendingAttachments.length >= 10} className="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl text-slate-500 hover:bg-white hover:text-indigo-700 disabled:opacity-40" aria-label="Attach files" title="Attach files"><Paperclip className="h-4 w-4" /></button>
          <textarea value={draft} onChange={(event) => setDraft(event.target.value)} onKeyDown={handleKeyDown} rows={1} maxLength={1500} placeholder={pendingAttachments.length ? 'Add a question about these files (optional)…' : busy ? 'The agent is working; send another message to queue it…' : 'Ask about a product, policy, order, or delivery…'} disabled={uploading || loadingSavedConversation} className="max-h-36 min-h-10 flex-1 resize-y bg-transparent px-2 py-2 text-sm text-slate-800 outline-none placeholder:text-slate-400 disabled:opacity-50" />
          <button type="submit" disabled={uploading || loadingSavedConversation || (!draft.trim() && pendingAttachments.length === 0)} className="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-indigo-600 text-white hover:bg-indigo-700 disabled:cursor-not-allowed disabled:opacity-40" aria-label={busy ? 'Queue message' : 'Send message'}>{uploading ? <LoaderCircle className="h-4 w-4 animate-spin" /> : busy ? <span className="text-[9px] font-bold">QUEUE</span> : <Send className="h-4 w-4" />}</button>
        </div>
        <p className="px-2 pt-2 text-[10px] text-slate-400">{uploading ? 'Uploading attachment…' : `${messages.filter((message) => message.role === 'user' && message.queued).length} message${messages.filter((message) => message.role === 'user' && message.queued).length === 1 ? '' : 's'} queued for the active response. Images, video, audio, PDF, and common documents · 20 MB per file · up to 10 files`}</p>
      </form>
    </div>
  );
};
