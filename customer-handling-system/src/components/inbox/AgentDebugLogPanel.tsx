import React, { useEffect, useMemo, useRef, useState } from 'react';
import { Eraser, RefreshCw } from 'lucide-react';
import { api } from '../../lib/api';
import { AgentDebugEntry } from '../../types/inbox';

interface AgentDebugLogPanelProps {
  conversationId: string;
  onHistoryCleared: (conversationId: string) => void;
}

function formatValue(value: unknown): string {
  if (typeof value === 'string') return value;
  try {
    return JSON.stringify(value, null, 2) ?? String(value);
  } catch {
    return String(value);
  }
}

function hasValue(value: unknown): boolean {
  return value !== undefined && value !== null && value !== '';
}

function modelCallOutput(value: unknown): { text: string; toolCalls: Array<{ name: string; arguments: unknown; argumentsError: boolean }> } | null {
  if (!value || typeof value !== 'object' || Array.isArray(value)) return null;
  const output = value as { text?: unknown; toolCalls?: unknown };
  const text = typeof output.text === 'string' ? output.text.trim() : '';
  const toolCalls: Array<{ name: string; arguments: unknown; argumentsError: boolean }> = [];
  if (Array.isArray(output.toolCalls)) {
    for (const raw of output.toolCalls) {
      if (!raw || typeof raw !== 'object') continue;
      const call = raw as { name?: unknown; arguments?: unknown; argumentsError?: unknown };
      if (typeof call.name === 'string' && call.name) {
        toolCalls.push({ name: call.name, arguments: call.arguments, argumentsError: Boolean(call.argumentsError) });
      }
    }
  }
  return text || toolCalls.length ? { text, toolCalls } : null;
}

function DetailBlock({ label, value }: { label: string; value: unknown }) {
  if (!hasValue(value)) return null;
  return (
    <details className="group rounded-lg border border-ui-border-default bg-ui-card">
      <summary className="cursor-pointer rounded-lg px-2.5 py-2 text-xs font-semibold text-ui-primary focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ui-border-focus">
        {label}
      </summary>
      <pre className="max-h-40 overflow-auto whitespace-pre-wrap break-words border-t border-ui-border-default p-2.5 text-xs leading-relaxed text-ui-secondary">
        {formatValue(value)}
      </pre>
    </details>
  );
}

export const AgentDebugLogPanel: React.FC<AgentDebugLogPanelProps> = ({ conversationId, onHistoryCleared }) => {
  const [entries, setEntries] = useState<AgentDebugEntry[]>([]);
  const [loadedConversationId, setLoadedConversationId] = useState('');
  const [dismissedIds, setDismissedIds] = useState<string[]>([]);
  const [loading, setLoading] = useState(true);
  const [loadError, setLoadError] = useState<string | null>(null);
  const [storageError, setStorageError] = useState<string | null>(null);
  const [statusMessage, setStatusMessage] = useState('');
  const [resetError, setResetError] = useState<string | null>(null);
  const [confirmingReset, setConfirmingReset] = useState(false);
  const [confirmationText, setConfirmationText] = useState('');
  const [isClearing, setIsClearing] = useState(false);
  const requestSequence = useRef(0);
  const storageKey = `mamepilot:inbox-debug-dismissed:${conversationId}`;

  useEffect(() => {
    let active = true;
    setEntries([]);
    setLoadedConversationId('');
    setLoading(true);
    setLoadError(null);
    setStorageError(null);
    setStatusMessage('');
    setResetError(null);
    setConfirmingReset(false);
    setConfirmationText('');

    try {
      const saved = window.localStorage.getItem(storageKey);
      const parsed: unknown = saved ? JSON.parse(saved) : [];
      setDismissedIds(Array.isArray(parsed) ? parsed.filter((id): id is string => typeof id === 'string') : []);
    } catch {
      setDismissedIds([]);
      setStorageError('Could not restore the cleared-log view for this conversation.');
    }

    const load = async () => {
      const requestId = ++requestSequence.current;
      try {
        const result = await api.get<{ entries: AgentDebugEntry[] }>(`/inbox/conversations/${conversationId}/debug`);
        if (active && requestId === requestSequence.current) {
          setEntries(result.entries);
          setLoadedConversationId(conversationId);
          setLoadError(null);
        }
      } catch (error) {
        if (active && requestId === requestSequence.current) {
          setLoadError(error instanceof Error ? error.message : 'Could not load agent activity.');
        }
      } finally {
        if (active && requestId === requestSequence.current) setLoading(false);
      }
    };

    void load();
    const intervalId = window.setInterval(() => { void load(); }, 5000);
    return () => {
      active = false;
      window.clearInterval(intervalId);
    };
  }, [conversationId, storageKey]);

  const visibleEntries = useMemo(() => (
    loadedConversationId === conversationId
      ? entries.filter((entry) => !dismissedIds.includes(entry.id))
      : []
  ), [conversationId, dismissedIds, entries, loadedConversationId]);
  const newestFirstEntries = useMemo(() => [...visibleEntries].reverse(), [visibleEntries]);

  const clearVisibleEntries = async () => {
    if (confirmationText !== 'CLEAR' || isClearing) return;
    setIsClearing(true);
    setResetError(null);
    setStorageError(null);
    try {
      await api.delete<{ cleared: boolean }>(`/inbox/conversations/${conversationId}/debug`);
      requestSequence.current++;
      setEntries([]);
      setDismissedIds([]);
      setConfirmingReset(false);
      setConfirmationText('');
      onHistoryCleared(conversationId);
      try {
        window.localStorage.removeItem(storageKey);
      } catch {
        setStorageError('History was cleared, but this browser could not clear its saved log filter.');
      }
      setStatusMessage('Conversation history and AI context cleared. Customer profile information was kept.');
    } catch (error) {
      setResetError(error instanceof Error ? error.message : 'Could not clear agent history.');
    } finally {
      setIsClearing(false);
    }
  };

  return (
    <section className="space-y-3 pt-3 border-t border-ui-border-default" aria-labelledby="agent-activity-heading">
      <div className="flex items-center justify-between gap-2">
        <div className="min-w-0">
          <h4 id="agent-activity-heading" className="text-xs font-bold uppercase tracking-wider text-ui-secondary">
            Agent activity
          </h4>
          <p className="mt-1 text-xs text-ui-secondary">Primary Agent trace for this conversation.</p>
        </div>
        {!confirmingReset ? (
          <button
            type="button"
            onClick={() => { setConfirmingReset(true); setConfirmationText(''); setResetError(null); }}
            className="inline-flex min-h-11 shrink-0 items-center gap-1.5 rounded-lg border border-ui-border-default bg-ui-card px-2.5 py-1.5 text-xs font-semibold text-ui-primary transition-colors hover:bg-ui-sunken focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ui-border-focus focus-visible:ring-offset-2"
            aria-label="Clear agent activity, conversation history, and AI context"
            title="Clears messages and AI context while keeping the customer profile."
          >
            <Eraser className="h-3.5 w-3.5" aria-hidden="true" />
            Clear history
          </button>
        ) : null}
      </div>

      {confirmingReset && (
        <form
          className="space-y-2 rounded-xl border border-ui-border-default bg-ui-sunken p-3"
          onSubmit={(event) => { event.preventDefault(); void clearVisibleEntries(); }}
          aria-labelledby="clear-history-confirmation"
        >
          <p id="clear-history-confirmation" className="text-xs font-semibold text-ui-primary">
            This permanently removes conversation messages, agent traces, and AI context. Customer profile information will remain.
          </p>
          <label htmlFor="clear-history-confirmation-input" className="block text-xs text-ui-secondary">
            Type CLEAR to confirm
          </label>
          <input
            id="clear-history-confirmation-input"
            value={confirmationText}
            onChange={(event) => setConfirmationText(event.target.value)}
            autoComplete="off"
            className="block w-full min-w-0 rounded-lg border border-ui-border-strong bg-ui-card px-3 py-2 text-sm text-ui-primary focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ui-border-focus"
            aria-describedby="clear-history-confirmation"
            disabled={isClearing}
          />
          <div className="flex flex-wrap gap-2">
            <button
              type="submit"
              disabled={confirmationText !== 'CLEAR' || isClearing}
              aria-busy={isClearing}
              className="inline-flex min-h-11 items-center gap-1.5 rounded-lg bg-[var(--color-action-destructive)] px-3 py-2 text-xs font-semibold text-[var(--color-text-on-action)] transition-colors hover:bg-[var(--color-action-destructive-hover)] focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ui-border-focus focus-visible:ring-offset-2 disabled:cursor-not-allowed disabled:opacity-50"
            >
              {isClearing
                ? <RefreshCw className="h-3.5 w-3.5 motion-safe:animate-spin" aria-hidden="true" />
                : <Eraser className="h-3.5 w-3.5" aria-hidden="true" />}
              {isClearing ? 'Clearing history...' : 'Clear history & context'}
            </button>
            <button
              type="button"
              onClick={() => { setConfirmingReset(false); setConfirmationText(''); setResetError(null); }}
              disabled={isClearing}
              className="inline-flex min-h-11 items-center rounded-lg border border-ui-border-default bg-ui-card px-3 py-2 text-xs font-semibold text-ui-primary hover:bg-ui-sunken focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ui-border-focus focus-visible:ring-offset-2 disabled:cursor-not-allowed disabled:opacity-50"
            >
              Cancel
            </button>
          </div>
          {resetError && <p className="text-xs text-ui-error-text" role="alert">{resetError}</p>}
        </form>
      )}

      {statusMessage && <p className="text-xs text-ui-secondary" role="status">{statusMessage}</p>}
      {storageError && <p className="text-xs text-[var(--color-feedback-warning-text)]" role="status">{storageError}</p>}
      {loadError && <p className="text-xs text-ui-error-text" role="alert">{loadError}</p>}
      {loading && visibleEntries.length === 0 && (
        <p className="flex items-center gap-2 text-xs text-ui-secondary" role="status">
          <RefreshCw className="h-3.5 w-3.5 motion-safe:animate-spin" aria-hidden="true" />
          Loading agent activity…
        </p>
      )}

      {!loading && !loadError && visibleEntries.length === 0 && (
        <p className="rounded-xl border border-ui-border-default bg-ui-sunken p-3 text-xs text-ui-secondary">
          No visible agent activity for this conversation.
        </p>
      )}

      {newestFirstEntries.length > 0 && (
        <ol
          className="max-h-80 space-y-2 overflow-y-auto rounded-xl border border-ui-border-default bg-ui-sunken p-2.5"
          role="log"
          aria-label="Primary Agent activity log"
          aria-live="polite"
          aria-relevant="additions"
        >
          {newestFirstEntries.map((entry) => {
            const failed = entry.status === 'failed' || Boolean(entry.error);
            const output = entry.stage === 'model_call' ? modelCallOutput(entry.output) : null;
            return (
              <li key={entry.id} className="space-y-2 rounded-lg border border-ui-border-default bg-ui-card p-3">
                <div className="flex items-start justify-between gap-2">
                  <div className="min-w-0">
                    <p className="break-words text-xs font-semibold text-ui-primary">
                      {entry.toolName || entry.stage.replace(/_/g, ' ')}
                    </p>
                    <p className="mt-0.5 break-all font-mono text-xs text-ui-secondary">
                      {entry.agentId || 'Primary Agent'}{entry.modelId ? ` · ${entry.modelId}` : ''}
                    </p>
                  </div>
                  <span className={`shrink-0 rounded-md px-2 py-1 text-xs font-semibold ${
                    failed ? 'bg-ui-error-bg text-ui-error-text' : 'bg-ui-sunken text-ui-primary'
                  }`}>
                    {failed ? 'Failed' : entry.status || 'Recorded'}
                  </span>
                </div>

                <div className="flex flex-wrap gap-x-3 gap-y-1 text-xs text-ui-secondary">
                  <time dateTime={entry.at}>{new Date(entry.at).toLocaleString()}</time>
                  {entry.provider && <span>Provider: {entry.provider}</span>}
                  {typeof entry.latencyMs === 'number' && <span>{entry.latencyMs} ms</span>}
                  {entry.iteration !== undefined && entry.iteration !== null && <span>Iteration {entry.iteration}</span>}
                  {entry.attempt !== undefined && entry.attempt !== null && <span>Attempt {entry.attempt}{entry.maxAttempts ? `/${entry.maxAttempts}` : ''}</span>}
                  {entry.tokenUsage && Object.keys(entry.tokenUsage).length > 0 && (
                    <span>Tokens: {formatValue(entry.tokenUsage)}</span>
                  )}
                </div>

                {entry.message && <p className="break-words text-xs leading-relaxed text-ui-primary">{entry.message}</p>}
                {entry.resultSummary && <p className="break-words text-xs leading-relaxed text-ui-secondary">{entry.resultSummary}</p>}
                {entry.error && <p className="break-words text-xs text-ui-error-text" role="alert">{entry.error}</p>}
                {entry.decision && <p className="text-xs text-ui-secondary">Decision: {entry.decision}{entry.confidence !== null && entry.confidence !== undefined ? ` · Confidence ${entry.confidence}` : ''}</p>}
                {entry.inputKeys && entry.inputKeys.length > 0 && <p className="break-words text-xs text-ui-secondary">Input fields: {entry.inputKeys.join(', ')}</p>}
                {entry.toolResults !== undefined && entry.toolResults !== null && <p className="text-xs text-ui-secondary">Tool results received: {entry.toolResults}</p>}
                {entry.productQuery && <p className="break-words text-xs text-ui-secondary">Normalized product query: {entry.productQuery}</p>}
                {entry.location && <p className="break-words text-xs text-ui-secondary">Location passed: {entry.location}</p>}
                {entry.evidenceGaps && entry.evidenceGaps.length > 0 && <p className="break-words text-xs text-ui-secondary">Evidence gaps: {entry.evidenceGaps.join(', ')}</p>}

                {entry.availableTools && entry.availableTools.length > 0 && (
                  <p className="break-words text-xs text-ui-secondary">
                    Available tools: {entry.availableTools.join(', ')}
                  </p>
                )}
                {output && (
                  <div className="space-y-1 rounded-lg border border-ui-border-default bg-ui-sunken p-2.5 text-xs text-ui-primary">
                    <p className="font-semibold">Model output</p>
                    {output.text && <p className="whitespace-pre-wrap break-words">{output.text}</p>}
                    {output.toolCalls.map((call, index) => (
                      <div key={`${call.name}-${index}`} className="rounded-md border border-ui-border-default bg-ui-card p-2">
                        <p className="font-semibold">Requested {call.name}{call.argumentsError ? ' (invalid arguments)' : ''}</p>
                        <pre className="mt-1 max-h-40 overflow-auto whitespace-pre-wrap break-words text-xs text-ui-secondary">{formatValue(call.arguments ?? {})}</pre>
                      </div>
                    ))}
                  </div>
                )}
                <div className="space-y-1.5">
                  <DetailBlock label="Input" value={entry.input} />
                  <DetailBlock label="Model request" value={entry.request} />
                  <DetailBlock label="Output" value={entry.output} />
                  <DetailBlock label="Run plan" value={entry.plan} />
                  <DetailBlock label="System prompt" value={entry.systemPrompt} />
                  <DetailBlock label="Token usage summary" value={entry.tokenUsageSummary} />
                </div>
              </li>
            );
          })}
        </ol>
      )}
    </section>
  );
};
