import React, { useEffect, useState } from 'react';
import { Bot, Cpu, Globe2, Save, X } from 'lucide-react';

export interface SpecialistConfig {
  id: string;
  label: string;
  description: string;
  systemPrompt: string;
  isEnabled: boolean;
  tools: string[];
  availableTools: string[];
  settings: Record<string, unknown>;
  inputSchema: Record<string, unknown>;
  outputSchema: Record<string, unknown>;
  modelId: string | null;
  fallbackModelId: string | null;
  temperature: number;
  updatedAt?: string | null;
  updatedBy?: string | null;
}

interface Props {
  specialists: SpecialistConfig[];
  availableModels: Array<{ modelId: string; displayName: string; provider: string }>;
  canEdit: boolean;
  onSave: (specialist: Omit<SpecialistConfig, 'updatedAt' | 'updatedBy'>) => Promise<SpecialistConfig>;
}

export const SpecialistsView: React.FC<Props> = ({ specialists, availableModels, canEdit, onSave }) => {
  const [selectedId, setSelectedId] = useState<string | null>(null);
  const [draft, setDraft] = useState<SpecialistConfig | null>(null);
  const [settingsText, setSettingsText] = useState('{}');
  const [inputSchemaText, setInputSchemaText] = useState('{}');
  const [outputSchemaText, setOutputSchemaText] = useState('{}');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [saved, setSaved] = useState<string | null>(null);
  const [primaryModelId, setPrimaryModelId] = useState('');
  const [primaryModelBusy, setPrimaryModelBusy] = useState(false);
  const [primaryModelError, setPrimaryModelError] = useState<string | null>(null);
  const selected = specialists.find((item) => item.id === selectedId);
  const primaryAgent = specialists.find((item) => item.id === 'primary_conversation_agent');
  const primaryModel = availableModels.find((item) => item.modelId === (primaryAgent?.modelId ?? ''));

  useEffect(() => {
    setPrimaryModelId(primaryAgent?.modelId ?? '');
  }, [primaryAgent?.modelId]);

  const savePrimaryModel = async () => {
    if (!primaryAgent) return;
    setPrimaryModelBusy(true);
    setPrimaryModelError(null);
    try {
      const updated = await onSave({ ...primaryAgent, modelId: primaryModelId.trim() || null });
      setPrimaryModelId(updated.modelId ?? '');
    } catch (saveError) {
      setPrimaryModelError(saveError instanceof Error ? saveError.message : 'Could not save the primary agent model.');
    } finally {
      setPrimaryModelBusy(false);
    }
  };

  useEffect(() => {
    if (!selectedId) { setDraft(null); return; }
    const config = specialists.find((item) => item.id === selectedId);
    if (!config) return;
    setDraft({ ...config });
    setSettingsText(JSON.stringify(Array.isArray(config.settings) && config.settings.length === 0 ? {} : config.settings, null, 2));
    setInputSchemaText(JSON.stringify(config.inputSchema, null, 2));
    setOutputSchemaText(JSON.stringify(config.outputSchema, null, 2));
    setError(null);
    setSaved(null);
  }, [selectedId, specialists]);

  const save = async () => {
    if (!draft) return;
    setError(null);
    let settings: Record<string, unknown>;
    let inputSchema: Record<string, unknown>;
    let outputSchema: Record<string, unknown>;
    try {
      settings = JSON.parse(settingsText) as Record<string, unknown>;
      inputSchema = JSON.parse(inputSchemaText) as Record<string, unknown>;
      outputSchema = JSON.parse(outputSchemaText) as Record<string, unknown>;
      for (const [name, value] of [['settings', settings], ['input schema', inputSchema], ['output schema', outputSchema]] as const) {
        if (!value || Array.isArray(value) || typeof value !== 'object') throw new Error(`${name} must be a JSON object.`);
      }
    } catch (parseError) {
      setError(parseError instanceof Error ? parseError.message : 'Check the JSON fields.');
      return;
    }
    setBusy(true);
    try {
      const updated = await onSave({
        id: draft.id,
        label: draft.label,
        description: draft.description,
        systemPrompt: draft.systemPrompt,
        isEnabled: draft.isEnabled,
        tools: draft.tools,
        availableTools: draft.availableTools,
        settings,
        inputSchema,
        outputSchema,
        temperature: draft.temperature,
        modelId: draft.modelId,
        fallbackModelId: draft.fallbackModelId,
      });
      setDraft(updated);
      setSaved('Agent behavior settings saved.');
    } catch (saveError) {
      setError(saveError instanceof Error ? saveError.message : 'Could not save agent behavior settings.');
    } finally {
      setBusy(false);
    }
  };

  return (
    <section className="space-y-4 rounded-2xl border border-slate-200 bg-white p-5">
      <div className="flex items-start gap-3">
        <div className="rounded-xl bg-indigo-50 p-2 text-indigo-700"><Bot className="h-4 w-4" /></div>
        <div><h3 className="text-sm font-bold text-slate-900">Agent and tool configuration</h3><p className="mt-1 text-xs leading-5 text-slate-500">The primary agent decides which enabled capabilities to call and when to answer. Configure tenant-owned prompts, tools, contracts, model selection, and execution limits here.</p></div>
      </div>
      <div className="flex items-center gap-2 rounded-xl border border-blue-100 bg-blue-50 p-3 text-xs text-blue-800"><Globe2 className="h-4 w-4 shrink-0" />Agent models and behavior belong to this tenant. Platform settings assign models only to intelligent tools.{!canEdit && ' You do not have permission to edit this configuration.'}</div>

      {primaryAgent && <section aria-labelledby="primary-agent-model-title" className="rounded-2xl border border-slate-200 bg-slate-50 p-4 sm:p-5">
        <div className="flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
          <div className="min-w-0 flex-1">
            <h2 id="primary-agent-model-title" className="text-sm font-bold text-slate-900">Primary conversation model</h2>
            <p className="mt-1 text-xs leading-5 text-slate-600">This tenant-owned model decides which tools to call and writes customer replies.</p>
            <label htmlFor="primary-agent-model" className="mt-3 block text-[11px] font-semibold text-slate-700">Assigned model</label>
            <input id="primary-agent-model" list="primary-agent-model-options" disabled={!canEdit || primaryModelBusy} aria-invalid={!!primaryModelError} aria-describedby={primaryModelError ? 'primary-model-error' : undefined} value={primaryModelId} onChange={(event) => { setPrimaryModelId(event.target.value); setPrimaryModelError(null); }} placeholder="Choose an active model ID" className="mt-1 w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-xs font-normal focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ui-border-focus focus-visible:ring-offset-2 sm:max-w-xl" />
            <datalist id="primary-agent-model-options">{availableModels.map((model) => <option key={model.modelId} value={model.modelId}>{model.displayName} · {model.provider}</option>)}</datalist>
            {primaryModel && <p className="mt-1 text-[10px] text-slate-500">{primaryModel.displayName} · {primaryModel.provider}</p>}
            {!primaryModel && primaryModelId && <p className="mt-1 text-[10px] text-amber-700">The saved model is not in the currently available model list.</p>}
            {primaryModelError && <p id="primary-model-error" role="alert" className="mt-2 text-xs text-rose-700">{primaryModelError}</p>}
          </div>
          <button type="button" aria-busy={primaryModelBusy} disabled={!canEdit || primaryModelBusy || !primaryModelId.trim() || primaryModelId.trim() === (primaryAgent.modelId ?? '')} onClick={() => void savePrimaryModel()} className="rounded-lg bg-ui-action px-4 py-2.5 text-xs font-semibold text-ui-on-action hover:bg-ui-action-hover active:bg-ui-action-active focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ui-border-focus focus-visible:ring-offset-2 disabled:cursor-not-allowed disabled:opacity-50">{primaryModelBusy ? 'Saving…' : 'Save primary model'}</button>
        </div>
      </section>}

      <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 xl:grid-cols-3">
        {specialists.map((specialist) => <button key={specialist.id} type="button" onClick={() => setSelectedId(specialist.id)} className="min-h-36 rounded-2xl border border-slate-200 p-4 text-left transition hover:border-ui-action hover:bg-ui-sunken hover:shadow-sm focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ui-border-focus focus-visible:ring-offset-2">
          <div className="flex items-start justify-between gap-2"><span className="text-sm font-semibold text-slate-900">{specialist.label}</span><span className={`rounded-full px-2 py-0.5 text-[10px] font-semibold ${specialist.isEnabled ? 'bg-emerald-100 text-emerald-800' : 'bg-slate-100 text-slate-500'}`}>{specialist.isEnabled ? 'Enabled' : 'Disabled'}</span></div>
          <p className="mt-2 line-clamp-2 text-[11px] leading-5 text-slate-500">{specialist.description}</p>
          <div className="mt-3 flex items-center gap-1.5 truncate text-[10px] font-semibold text-ui-action"><Cpu className="h-3.5 w-3.5 shrink-0" />{specialist.modelId ? 'Tenant model configured' : 'No tenant model selected'}</div>
          <p className="mt-1 truncate font-mono text-[9px] text-slate-400">{specialist.id} · {specialist.tools.join(', ') || 'no tools'}</p>
        </button>)}
      </div>

      {selected && draft && <div role="presentation" onMouseDown={(event) => { if (event.target === event.currentTarget && !busy) setSelectedId(null); }} className="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/50 p-3 backdrop-blur-sm sm:p-6">
        <section role="dialog" aria-modal="true" aria-labelledby="specialist-modal-title" className="flex max-h-[94vh] w-full max-w-5xl flex-col overflow-hidden rounded-3xl border border-slate-200 bg-white shadow-2xl">
          <header className="flex items-start justify-between gap-4 border-b border-slate-100 px-5 py-4 sm:px-7">
            <div><h2 id="specialist-modal-title" className="text-base font-bold text-slate-900">{draft.label} configuration</h2><p className="mt-1 text-xs text-slate-500">Agent behavior settings · {draft.id}</p></div>
            <button type="button" aria-label="Close specialist configuration" onClick={() => setSelectedId(null)} className="rounded-lg p-2 text-slate-400 hover:bg-slate-100 hover:text-slate-800"><X className="h-4 w-4" /></button>
          </header>
          <div className="space-y-5 overflow-y-auto px-5 py-5 sm:px-7">
            <div className="grid gap-3 sm:grid-cols-2">
              <label className="space-y-1 text-[11px] font-semibold text-slate-700">Display name<input disabled={!canEdit} value={draft.label} onChange={(e) => setDraft({ ...draft, label: e.target.value })} className="w-full rounded-lg border border-slate-200 px-3 py-2 text-xs font-normal" /></label>
              <label className="flex items-center gap-2 self-end rounded-lg border border-slate-200 p-3 text-xs text-slate-700"><input type="checkbox" disabled={!canEdit} checked={draft.isEnabled} onChange={(e) => setDraft({ ...draft, isEnabled: e.target.checked })} />Enabled for this tenant</label>
            </div>
            <label className="block space-y-1 text-[11px] font-semibold text-slate-700">Description<textarea disabled={!canEdit} rows={2} value={draft.description} onChange={(e) => setDraft({ ...draft, description: e.target.value })} className="w-full rounded-lg border border-slate-200 px-3 py-2 text-xs font-normal" /></label>

            <p className="rounded-lg border border-slate-200 bg-slate-50 p-3 text-[11px] text-slate-600">Primary and specialist model assignments are tenant-owned. Intelligent tool model assignments are managed by platform administrators.</p>
            <div className="grid gap-3 sm:grid-cols-2">
              <label className="space-y-1 text-[11px] font-semibold text-slate-700">Tenant model<input list="agent-model-options" disabled={!canEdit} value={draft.modelId ?? ''} onChange={(e) => setDraft({ ...draft, modelId: e.target.value || null })} placeholder="Choose an active model ID" className="w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-xs font-normal" /><datalist id="agent-model-options">{availableModels.map((model) => <option key={model.modelId} value={model.modelId}>{model.displayName} · {model.provider}</option>)}</datalist></label>
              <label className="space-y-1 text-[11px] font-semibold text-slate-700">Fallback model<input list="agent-model-options" disabled={!canEdit} value={draft.fallbackModelId ?? ''} onChange={(e) => setDraft({ ...draft, fallbackModelId: e.target.value || null })} placeholder="Optional active model ID" className="w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-xs font-normal" /></label>
              <label className="space-y-1 text-[11px] font-semibold text-slate-700">Temperature: {draft.temperature}<input disabled={!canEdit} type="range" min="0" max="2" step="0.1" value={draft.temperature} onChange={(e) => setDraft({ ...draft, temperature: Number(e.target.value) })} className="w-full accent-indigo-600" /></label>
            </div>

            <label className="block space-y-1 text-[11px] font-semibold text-slate-700">{draft.id === 'primary_conversation_agent' ? 'Primary agent instructions' : 'Tool instructions'}<textarea disabled={!canEdit} rows={6} value={draft.systemPrompt} onChange={(e) => setDraft({ ...draft, systemPrompt: e.target.value })} className="w-full rounded-lg border border-slate-200 px-3 py-2 font-mono text-xs font-normal leading-5" /></label>
            <div className="space-y-2"><div className="text-[11px] font-semibold text-slate-700">Registered tools available to this specialist</div><div className="flex flex-wrap gap-2">{selected.availableTools.map((tool) => <label key={tool} className="flex items-center gap-2 rounded-lg border border-slate-200 px-3 py-2 font-mono text-[11px] text-slate-700"><input type="checkbox" disabled={!canEdit} checked={draft.tools.includes(tool)} onChange={(e) => setDraft({ ...draft, tools: e.target.checked ? [...draft.tools, tool] : draft.tools.filter((item) => item !== tool) })} />{tool}</label>)}</div><p className="text-[10px] text-slate-400">Tool execution remains server-owned and tenant scoped; model assignment controls the specialist's structured analysis of its tool results.</p></div>
            <div className="grid gap-3 lg:grid-cols-3">
              <label className="space-y-1 text-[11px] font-semibold text-slate-700">Runtime settings (JSON)<textarea disabled={!canEdit} rows={6} value={settingsText} onChange={(e) => setSettingsText(e.target.value)} className="w-full rounded-lg border border-slate-200 px-3 py-2 font-mono text-[10px] font-normal leading-4" /></label>
              <label className="space-y-1 text-[11px] font-semibold text-slate-700">Input contract (JSON)<textarea disabled={!canEdit} rows={6} value={inputSchemaText} onChange={(e) => setInputSchemaText(e.target.value)} className="w-full rounded-lg border border-slate-200 px-3 py-2 font-mono text-[10px] font-normal leading-4" /></label>
              <label className="space-y-1 text-[11px] font-semibold text-slate-700">Output contract (JSON)<textarea disabled={!canEdit} rows={6} value={outputSchemaText} onChange={(e) => setOutputSchemaText(e.target.value)} className="w-full rounded-lg border border-slate-200 px-3 py-2 font-mono text-[10px] font-normal leading-4" /></label>
            </div>
            {error && <p role="alert" className="text-xs text-rose-700">{error}</p>}{saved && <p role="status" className="text-xs text-emerald-700">{saved}</p>}
          </div>
          <footer className="flex items-center justify-between gap-3 border-t border-slate-100 px-5 py-4 sm:px-7">
            <span className="text-[10px] text-slate-400">Model assignment is managed in shared platform settings{draft.updatedAt ? ` · Updated ${draft.updatedAt}` : ''}</span>
            <div className="flex gap-2"><button type="button" onClick={() => setSelectedId(null)} className="rounded-lg border border-slate-200 px-3 py-2 text-xs font-semibold text-slate-600">Close</button>{canEdit && <button type="button" disabled={busy} onClick={() => void save()} className="inline-flex items-center gap-2 rounded-lg bg-ui-action px-3 py-2 text-xs font-semibold text-ui-on-action hover:bg-ui-action-hover active:bg-ui-action-active focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ui-border-focus focus-visible:ring-offset-2 disabled:cursor-not-allowed disabled:opacity-50"><Save className="h-3.5 w-3.5" />{busy ? 'Saving…' : 'Save global settings'}</button>}</div>
          </footer>
        </section>
      </div>}
    </section>
  );
};
