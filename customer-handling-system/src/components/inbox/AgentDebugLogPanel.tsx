import React, { useEffect, useMemo, useState } from 'react';
import { Eraser, RefreshCw } from 'lucide-react';
import { api } from '../../lib/api';
import { AgentDebugEntry } from '../../types/inbox';

interface AgentDebugLogPanelProps {
  conversationId: string;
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

export const AgentDebugLogPanel: React.FC<AgentDebugLogPanelProps> = ({ conversationId }) => {
  const [entries, setEntries] = useState<AgentDebugEntry[]>([]);
  const [loadedConversationId, setLoadedConversationId] = useState('');
  const [dismissedIds, setDismissedIds] = useState<string[]>([]);
  const [loading, setLoading] = useState(true);
  const [loadError, setLoadError] = useState<string | null>(null);
  const [storageError, setStorageError] = useState<string | null>(null);
  const [statusMessage, setStatusMessage] = useState('');
  const storageKey = `mamepilot:inbox-debug-dismissed:${conversationId}`;

  useEffect(() => {
    let active = true;
    let requestSequence = 0;
    setEntries([]);
    setLoadedConversationId('');
    setLoading(true);
    setLoadError(null);
    setStorageError(null);
    setStatusMessage('');

    try {
      const saved = window.localStorage.getItem(storageKey);
      const parsed: unknown = saved ? JSON.parse(saved) : [];
      setDismissedIds(Array.isArray(parsed) ? parsed.filter((id): id is string => typeof id === 'string') : []);
    } catch {
      setDismissedIds([]);
      setStorageError('Could not restore the cleared-log view for this conversation.');
    }

    const load = async () => {
      const requestId = ++requestSequence;
      try {
        const result = await api.get<{ entries: AgentDebugEntry[] }>(`/inbox/conversations/${conversationId}/debug`);
        if (active && requestId === requestSequence) {
          setEntries(result.entries);
          setLoadedConversationId(conversationId);
          setLoadError(null);
        }
      } catch (error) {
        if (active && requestId === requestSequence) {
          setLoadError(error instanceof Error ? error.message : 'Could not load agent activity.');
        }
      } finally {
        if (active && requestId === requestSequence) setLoading(false);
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

  const clearVisibleEntries = () => {
    const next = Array.from(new Set([...dismissedIds, ...entries.map((entry) => entry.id)]));
    try {
      window.localStorage.setItem(storageKey, JSON.stringify(next));
      setDismissedIds(next);
      setStorageError(null);
      setStatusMessage('Agent activity cleared from this view. Saved history is unchanged.');
    } catch {
      setStorageError('Could not save the cleared-log view. The saved agent history is unchanged.');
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
        <button
          type="button"
          onClick={clearVisibleEntries}
          disabled={visibleEntries.length === 0}
          className="inline-flex min-h-8 shrink-0 items-center gap-1.5 rounded-lg border border-ui-border-default bg-ui-card px-2.5 py-1.5 text-xs font-semibold text-ui-primary transition-colors hover:bg-ui-sunken focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ui-border-focus focus-visible:ring-offset-2 disabled:cursor-not-allowed disabled:opacity-50"
          aria-label="Clear agent activity from this view"
          title="Clears this view only. Saved agent history is unchanged."
        >
          <Eraser className="h-3.5 w-3.5" aria-hidden="true" />
          Clear
        </button>
      </div>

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
                  {entry.tokenUsage && Object.keys(entry.tokenUsage).length > 0 && (
                    <span>Tokens: {formatValue(entry.tokenUsage)}</span>
                  )}
                </div>

                {entry.message && <p className="break-words text-xs leading-relaxed text-ui-primary">{entry.message}</p>}
                {entry.resultSummary && <p className="break-words text-xs leading-relaxed text-ui-secondary">{entry.resultSummary}</p>}
                {entry.error && <p className="break-words text-xs text-ui-error-text" role="alert">{entry.error}</p>}
                {entry.decision && <p className="text-xs text-ui-secondary">Decision: {entry.decision}{entry.confidence !== null && entry.confidence !== undefined ? ` · Confidence ${entry.confidence}` : ''}</p>}

                {entry.availableTools && entry.availableTools.length > 0 && (
                  <p className="break-words text-xs text-ui-secondary">
                    Available tools: {entry.availableTools.join(', ')}
                  </p>
                )}
                <div className="space-y-1.5">
                  <DetailBlock label="Input" value={entry.input} />
                  <DetailBlock label="Model request" value={entry.request} />
                  <DetailBlock label="Output" value={entry.output} />
                  <DetailBlock label="Run plan" value={entry.plan} />
                </div>
              </li>
            );
          })}
        </ol>
      )}
    </section>
  );
};
