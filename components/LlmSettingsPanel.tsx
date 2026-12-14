import React, { useEffect, useMemo, useRef, useState } from 'react';
import { Button, LoadingOverlay } from '.';
import type { LlmConfiguration, LlmFeatureKey, LlmProvider, LlmSettings, MultimodalLlmConfiguration, VisionEmbeddingConfiguration } from '../types';
import { useLlmSettings } from '../src/hooks/useQueries';
import { useUpdateLlmSettings } from '../src/hooks/useMutations';
import { discoverLlmModels } from '../src/services/supabaseQueries';
import { useToastNotifications } from '../src/contexts/ToastContext';
import { translateBusinessInventoryTerms } from '../src/utils/businessMode';

const PROVIDERS: Array<{ id: LlmProvider; label: string; baseUrl: string; note: string }> = [
  { id: 'google', label: 'Google Gemini', baseUrl: 'https://generativelanguage.googleapis.com', note: 'Uses an AI Studio or Google Cloud API key with the Gemini generateContent API.' },
  { id: 'openai', label: 'OpenAI', baseUrl: 'https://api.openai.com/v1', note: 'Organization and project headers are optional; add them only when your OpenAI account requires them.' },
  { id: 'openrouter', label: 'OpenRouter', baseUrl: 'https://openrouter.ai/api/v1', note: 'Site URL and app name are optional attribution headers recommended by OpenRouter.' },
  { id: 'groq', label: 'Groq', baseUrl: 'https://api.groq.com/openai/v1', note: 'Uses Groq’s OpenAI-compatible API. Choose a chat-capable model returned by the account.' },
  { id: 'anthropic', label: 'Anthropic', baseUrl: 'https://api.anthropic.com', note: 'Anthropic requires both x-api-key and an API version header; the stable default version is filled in.' },
  { id: 'deepseek', label: 'DeepSeek', baseUrl: 'https://api.deepseek.com', note: 'Uses DeepSeek’s OpenAI-compatible chat API and Bearer authentication.' },
];

const FEATURE_DETAILS: Array<{ key: LlmFeatureKey; label: string; description: string }> = [
  { key: 'information_extraction', label: 'Information extraction', description: 'Extracts customer and vendor name, Bangladesh phone, and address for Be smart.' },
  { key: 'mame_ai', label: 'Mame AI fallback', description: 'Explicit fallback only when a dedicated Mame AI role below is not assigned.' },
  { key: 'mame_ai_fast', label: 'Mame AI fast', description: 'Routes direct, agent, and needs-input requests without accessing business tools.' },
  { key: 'mame_ai_reasoning', label: 'Mame AI reasoning', description: 'Runs the multi-step tool loop. The selected profile must support tool calling.' },
  { key: 'mame_ai_multimodal', label: 'Mame AI multimodal', description: 'Reads private image or audio attachments before routing and analysis.' },
  { key: 'business_growth', label: 'Grow Your Business', description: 'Analyzes business summaries and produces growth recommendations.' },
];

const EMPTY_SETTINGS: LlmSettings = {
  configurations: [],
  assignments: { information_extraction: null, mame_ai: null, mame_ai_fast: null, mame_ai_reasoning: null, mame_ai_multimodal: null, business_growth: null },
  multimodalConfigurations: [],
  multimodalAssignment: null,
  visionEmbeddingConfigurations: [],
  visionEmbeddingAssignment: null,
};

const createId = () => `llm-${Date.now()}-${Math.random().toString(36).slice(2, 9)}`;

const newConfiguration = (): LlmConfiguration => ({
  id: createId(),
  label: '',
  provider: 'openai',
  enabled: true,
  baseUrl: 'https://api.openai.com/v1',
  apiKey: '',
  model: '',
  organization: '',
  project: '',
  siteUrl: '',
  appName: 'MamePilot',
  anthropicVersion: '2023-06-01',
  supportsToolCalling: false,
  supportsStructuredOutput: false,
  supportsVision: false,
  supportsAudio: false,
  contextWindowTokens: 32768,
  defaultOutputTokens: 4096,
});

const newMultimodalConfiguration = (): MultimodalLlmConfiguration => ({
  ...newConfiguration(),
  id: `mm-${Date.now()}-${Math.random().toString(36).slice(2, 9)}`,
  label: 'Lead analysis model',
  systemPrompt: '',
  temperature: 0.1,
  maxTokens: 4096,
  supportsVision: true,
  supportsAudio: true,
});

const newVisionEmbeddingConfiguration = (): VisionEmbeddingConfiguration => ({
  id: `vision-${Date.now()}-${Math.random().toString(36).slice(2, 9)}`,
  label: '', provider: '', model: '', apiKey: '', baseUrl: '', dimensions: null,
  taskType: '', enabled: false, additionalConfig: {},
});

const inputClass = 'w-full rounded-xl border border-gray-200 bg-gray-50 px-4 py-3 text-sm font-semibold text-gray-800 outline-none transition focus:border-[#3c5a82] focus:bg-white focus:ring-2 focus:ring-[#3c5a82]/10';

type ListboxOption = { value: string; label: string };
const ProfileListbox: React.FC<{ label: string; value: string; options: ListboxOption[]; onChange: (value: string) => void; placeholder?: string }> = ({ label, value, options, onChange, placeholder = 'Select an option' }) => {
  const [open, setOpen] = useState(false);
  const rootRef = useRef<HTMLDivElement>(null);
  const triggerRef = useRef<HTMLButtonElement>(null);
  const optionRefs = useRef<Array<HTMLButtonElement | null>>([]);
  const activeIndex = Math.max(0, options.findIndex((option) => option.value === value));
  useEffect(() => {
    if (!open) return;
    optionRefs.current[activeIndex]?.focus();
    const closeOutside = (event: MouseEvent) => { if (!rootRef.current?.contains(event.target as Node)) setOpen(false); };
    document.addEventListener('mousedown', closeOutside);
    return () => document.removeEventListener('mousedown', closeOutside);
  }, [open, activeIndex]);
  const moveFocus = (index: number) => optionRefs.current[(index + options.length) % options.length]?.focus();
  const choose = (option: ListboxOption) => { onChange(option.value); setOpen(false); triggerRef.current?.focus(); };
  return <div ref={rootRef} className="relative">
    <button ref={triggerRef} type="button" aria-label={label} aria-haspopup="listbox" aria-expanded={open} onClick={() => setOpen((old) => !old)} onKeyDown={(event) => { if (event.key === 'ArrowDown' || event.key === 'ArrowUp') { event.preventDefault(); setOpen(true); } }} className={`${inputClass} flex min-h-11 items-center justify-between gap-3 text-left hover:bg-white active:bg-gray-100`}>
      <span className="truncate">{options.find((option) => option.value === value)?.label || placeholder}</span><span aria-hidden="true" className="shrink-0 text-gray-500">⌄</span>
    </button>
    {open && <div role="listbox" aria-label={label} className="absolute z-30 mt-1 max-h-64 w-full overflow-auto rounded-xl border border-gray-200 bg-white p-1 shadow-lg">
      {options.map((option, index) => <button key={option.value} ref={(node) => { optionRefs.current[index] = node; }} type="button" role="option" aria-selected={value === option.value} onClick={() => choose(option)} onKeyDown={(event) => {
        if (event.key === 'ArrowDown') { event.preventDefault(); moveFocus(index + 1); }
        else if (event.key === 'ArrowUp') { event.preventDefault(); moveFocus(index - 1); }
        else if (event.key === 'Home') { event.preventDefault(); moveFocus(0); }
        else if (event.key === 'End') { event.preventDefault(); moveFocus(options.length - 1); }
        else if (event.key === 'Escape') { event.preventDefault(); setOpen(false); triggerRef.current?.focus(); }
        else if (event.key.length === 1 && /\S/.test(event.key)) { const match = options.findIndex((candidate) => candidate.label.toLocaleLowerCase().startsWith(event.key.toLocaleLowerCase())); if (match >= 0) moveFocus(match); }
      }} className="w-full rounded-lg px-3 py-2 text-left text-sm text-gray-800 hover:bg-gray-100 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-[-2px] focus-visible:outline-[#3c5a82] aria-selected:bg-gray-100">{option.label}</button>)}
      {options.length === 0 && <p role="status" className="px-3 py-2 text-sm text-gray-500">No enabled profiles.</p>}
    </div>}
  </div>;
};

type LlmSettingsPanelProps = {
  platformMode?: boolean;
  platformSettings?: LlmSettings;
  onPlatformSave?: (settings: LlmSettings) => Promise<LlmSettings>;
  onPlatformDiscover?: (configuration: LlmConfiguration) => Promise<string[]>;
};

const LlmSettingsPanel: React.FC<LlmSettingsPanelProps> = ({ platformMode = false, platformSettings, onPlatformSave, onPlatformDiscover }) => {
  const toast = useToastNotifications();
  const { data, isPending: loadingTenantSettings } = useLlmSettings(!platformMode);
  const updateSettings = useUpdateLlmSettings();
  const [form, setForm] = useState<LlmSettings>(EMPTY_SETTINGS);
  const [modelsById, setModelsById] = useState<Record<string, string[]>>({});
  const [loadingModelsId, setLoadingModelsId] = useState<string | null>(null);

  useEffect(() => {
    const settings = platformMode ? (platformSettings || EMPTY_SETTINGS) : data;
    if (settings) setForm({ ...EMPTY_SETTINGS, ...settings, multimodalConfigurations: settings.multimodalConfigurations || [], multimodalAssignment: settings.multimodalAssignment || null, visionEmbeddingConfigurations: settings.visionEmbeddingConfigurations || [], visionEmbeddingAssignment: settings.visionEmbeddingAssignment || null });
  }, [data, platformMode, platformSettings]);
  const isPending = platformMode ? false : loadingTenantSettings;

  const selectableConfigurations = useMemo(
    () => form.configurations.filter((configuration) => configuration.enabled && configuration.model.trim()),
    [form.configurations],
  );
  const assignmentIssues = useMemo(() => {
    const byId = new Map(selectableConfigurations.map((configuration) => [configuration.id, configuration]));
    const fallback = form.assignments.mame_ai ? byId.get(form.assignments.mame_ai) : undefined;
    const fast = form.assignments.mame_ai_fast ? byId.get(form.assignments.mame_ai_fast) : fallback;
    const reasoning = form.assignments.mame_ai_reasoning ? byId.get(form.assignments.mame_ai_reasoning) : fallback;
    const multimodal = form.assignments.mame_ai_multimodal ? byId.get(form.assignments.mame_ai_multimodal) : fallback;
    const issues: string[] = [];
    if (!fast) issues.push('Assign a fast Mame AI profile or an explicit Mame AI fallback.');
    if (!reasoning) issues.push('Assign a reasoning Mame AI profile or an explicit fallback.');
    else if (!reasoning.supportsToolCalling) issues.push('The effective reasoning profile must be marked as supporting tool calls.');
    if (!multimodal) issues.push('Assign a multimodal Mame AI profile or fallback to enable image and audio requests.');
    else if (!multimodal.supportsVision && !multimodal.supportsAudio) issues.push('The effective multimodal profile must support image or audio input.');
    return issues;
  }, [form.assignments, selectableConfigurations]);

  const patchConfiguration = (id: string, updates: Partial<LlmConfiguration>) => {
    setForm((current) => ({
      ...current,
      configurations: current.configurations.map((configuration) => configuration.id === id ? { ...configuration, ...updates } : configuration),
    }));
  };

  const patchMultimodalConfiguration = (id: string, updates: Partial<MultimodalLlmConfiguration>) => {
    setForm((current) => ({
      ...current,
      multimodalConfigurations: current.multimodalConfigurations.map((configuration) => configuration.id === id ? { ...configuration, ...updates } : configuration),
    }));
  };

  const patchVisionConfiguration = (id: string, updates: Partial<VisionEmbeddingConfiguration>) => {
    setForm((current) => ({ ...current, visionEmbeddingConfigurations: (current.visionEmbeddingConfigurations || []).map((profile) => profile.id === id ? { ...profile, ...updates } : profile) }));
  };

  const changeProvider = (configuration: LlmConfiguration, provider: LlmProvider) => {
    const definition = PROVIDERS.find((item) => item.id === provider)!;
    patchConfiguration(configuration.id, {
      provider,
      baseUrl: definition.baseUrl,
      model: '',
      organization: '',
      project: '',
      siteUrl: '',
      appName: provider === 'openrouter' ? 'MamePilot' : '',
      anthropicVersion: '2023-06-01',
    });
    setModelsById((current) => ({ ...current, [configuration.id]: [] }));
  };

  const removeConfiguration = (id: string) => {
    setForm((current) => ({
      ...current,
      configurations: current.configurations.filter((configuration) => configuration.id !== id),
      assignments: Object.fromEntries(
        Object.entries(current.assignments).map(([feature, selected]) => [feature, selected === id ? null : selected]),
      ) as LlmSettings['assignments'],
    }));
  };

  const removeMultimodalConfiguration = (id: string) => {
    setForm((current) => ({
      ...current,
      multimodalConfigurations: current.multimodalConfigurations.filter((configuration) => configuration.id !== id),
      multimodalAssignment: current.multimodalAssignment === id ? null : current.multimodalAssignment,
    }));
  };

  const loadModels = async (configuration: LlmConfiguration) => {
    setLoadingModelsId(configuration.id);
    try {
      const models = onPlatformDiscover ? await onPlatformDiscover(configuration) : (await discoverLlmModels(configuration)).models;
      setModelsById((current) => ({ ...current, [configuration.id]: models }));
      if (models.length === 0) toast.warning('The provider returned no compatible models. You can still enter a model id manually.');
      else toast.success(`Loaded ${models.length} models from ${PROVIDERS.find((item) => item.id === configuration.provider)?.label}.`);
    } catch (error) {
      toast.error(error instanceof Error ? error.message : 'Could not load models from this provider.');
    } finally {
      setLoadingModelsId(null);
    }
  };

  const save = async () => {
    const toastId = toast.loading('Saving LLM profiles and feature assignments...');
    try {
      const saved = onPlatformSave ? await onPlatformSave(form) : await updateSettings.mutateAsync(form);
      setForm(saved);
      toast.update(toastId, 'LLM settings saved.', 'success');
    } catch (error) {
      toast.update(toastId, error instanceof Error ? error.message : 'Could not save LLM settings.', 'error');
    }
  };

  return (
    <div className="relative space-y-8 animate-in fade-in duration-300">
      <LoadingOverlay isLoading={isPending || updateSettings.isPending} message="Loading LLM settings..." />

      <section className="space-y-5">
        <div className="flex flex-col gap-3 border-b border-gray-100 pb-5 md:flex-row md:items-end md:justify-between">
          <div>
            <h3 className="text-xl font-black text-gray-900">Feature model assignments</h3>
            <p className="mt-1 max-w-3xl text-sm font-medium text-gray-500">Each AI feature uses exactly one enabled model profile. Credentials stay on the server and are never exposed to customer or vendor forms.</p>
          </div>
          <Button type="button" onClick={save} variant="primary" disabled={updateSettings.isPending}>Save LLM Settings</Button>
        </div>
        <div className="grid gap-4">
          <div className={`rounded-2xl border px-5 py-4 ${assignmentIssues.length === 0 ? 'border-emerald-200 bg-emerald-50 text-emerald-800' : 'border-amber-200 bg-amber-50 text-amber-900'}`}>
            <p className="text-sm font-black">Mame AI assignments {assignmentIssues.length === 0 ? 'are ready' : 'need attention'}</p>
            {assignmentIssues.length > 0 && <ul className="mt-2 list-disc space-y-1 pl-5 text-xs font-semibold">{assignmentIssues.map((issue) => <li key={issue}>{issue}</li>)}</ul>}
          </div>
          {FEATURE_DETAILS.map((feature) => (
            <div key={feature.key} className="grid gap-3 rounded-2xl border border-gray-100 bg-gray-50/70 p-5 md:grid-cols-[1fr_minmax(260px,420px)] md:items-center">
              <div>
                <p className="font-black text-gray-900">{feature.label}</p>
                <p className="mt-1 text-sm font-medium text-gray-500">{feature.description}</p>
              </div>
              <ProfileListbox label={`${feature.label} model profile`} value={form.assignments[feature.key] || ''} onChange={(selected) => setForm((current) => ({ ...current, assignments: { ...current.assignments, [feature.key]: selected || null } }))} options={[{ value: '', label: 'Not assigned' }, ...selectableConfigurations.map((configuration) => ({ value: configuration.id, label: `${configuration.label || 'Unnamed profile'} · ${configuration.provider} / ${configuration.model}` }))]} />
            </div>
          ))}
        </div>
      </section>

      <section className="space-y-5">
        <div className="flex flex-col gap-3 border-b border-gray-100 pb-5 md:flex-row md:items-end md:justify-between">
          <div>
            <h3 className="text-xl font-black text-gray-900">Model API profiles</h3>
            <p className="mt-1 text-sm font-medium text-gray-500">Add multiple keys or models from the same provider when different features need different cost, speed, or privacy profiles.</p>
          </div>
          <Button type="button" onClick={() => setForm((current) => ({ ...current, configurations: [...current.configurations, newConfiguration()] }))} variant="secondary">Add Model API</Button>
        </div>

        {form.configurations.length === 0 && (
          <div className="rounded-2xl border-2 border-dashed border-gray-200 px-6 py-12 text-center">
            <p className="font-black text-gray-800">No model APIs have been added yet.</p>
            <p className="mt-1 text-sm font-medium text-gray-500">Add one, load its available models, then assign it to a feature above.</p>
          </div>
        )}

        <div className="space-y-6">
          {form.configurations.map((configuration, index) => {
            const provider = PROVIDERS.find((item) => item.id === configuration.provider)!;
            const modelOptions = modelsById[configuration.id] || [];
            return (
              <article key={configuration.id} className="space-y-5 rounded-2xl border border-gray-200 bg-white p-6 shadow-sm">
                <div className="flex flex-col gap-4 md:flex-row md:items-center md:justify-between">
                  <div className="flex items-center gap-3">
                    <span className="flex h-9 w-9 items-center justify-center rounded-xl bg-[#eef4fb] text-sm font-black text-[#0f2f57]">{index + 1}</span>
                    <div>
                      <p className="font-black text-gray-900">{configuration.label || 'New model API'}</p>
                      <p className="text-xs font-bold uppercase tracking-wider text-gray-400">{provider.label}</p>
                    </div>
                  </div>
                  <div className="flex items-center gap-3">
                    <label className="flex cursor-pointer items-center gap-2 text-sm font-bold text-gray-600">
                      <input type="checkbox" checked={configuration.enabled} onChange={(event) => patchConfiguration(configuration.id, { enabled: event.target.checked })} className="h-4 w-4 rounded text-[#3c5a82]" />
                      Enabled
                    </label>
                    <Button type="button" onClick={() => removeConfiguration(configuration.id)} variant="danger" size="sm">Remove</Button>
                  </div>
                </div>

                <div className="grid gap-4 md:grid-cols-2">
                  <label className="space-y-2">
                    <span className="text-xs font-black uppercase tracking-widest text-gray-400">Profile name</span>
                    <input className={inputClass} value={configuration.label} onChange={(event) => patchConfiguration(configuration.id, { label: event.target.value })} placeholder="e.g. Fast extraction model" />
                  </label>
                  <label className="space-y-2">
                    <span className="text-xs font-black uppercase tracking-widest text-gray-400">Provider</span>
                    <ProfileListbox label="Model API provider" value={configuration.provider} onChange={(selected) => changeProvider(configuration, selected as LlmProvider)} options={PROVIDERS.map((item) => ({ value: item.id, label: item.label }))} />
                  </label>
                </div>

                <div className="rounded-xl border border-blue-100 bg-blue-50 px-4 py-3 text-sm font-medium text-blue-800">{provider.note}</div>

                <div className="grid gap-4 md:grid-cols-2">
                  <label className="space-y-2 md:col-span-2">
                    <span className="text-xs font-black uppercase tracking-widest text-gray-400">Base URL</span>
                    <input className={inputClass} value={configuration.baseUrl} onChange={(event) => patchConfiguration(configuration.id, { baseUrl: event.target.value })} />
                  </label>
                  <label className="space-y-2">
                    <span className="text-xs font-black uppercase tracking-widest text-gray-400">API key</span>
                    <input className={inputClass} type="text" value={configuration.apiKey} onChange={(event) => patchConfiguration(configuration.id, { apiKey: event.target.value })} autoComplete="off" placeholder="Paste API key" />
                  </label>
                  <label className="space-y-2">
                    <span className="text-xs font-black uppercase tracking-widest text-gray-400">Model</span>
                    <div className="flex gap-2">
                      <input className={inputClass} list={`models-${configuration.id}`} value={configuration.model} onChange={(event) => patchConfiguration(configuration.id, { model: event.target.value })} placeholder="Enter or load a model id" />
                      <button type="button" className="whitespace-nowrap rounded-xl border border-gray-200 px-4 text-xs font-black text-gray-600 hover:bg-gray-50 disabled:opacity-50" disabled={loadingModelsId === configuration.id || !configuration.apiKey.trim()} onClick={() => loadModels(configuration)}>{loadingModelsId === configuration.id ? 'Loading...' : 'Load models'}</button>
                    </div>
                    <datalist id={`models-${configuration.id}`}>{modelOptions.map((model) => <option key={model} value={model} />)}</datalist>
                    {modelOptions.length > 0 && <span className="block text-xs font-semibold text-emerald-600">{modelOptions.length} models available. Start typing to filter.</span>}
                  </label>
                </div>

                {configuration.provider === 'openai' && (
                  <div className="grid gap-4 md:grid-cols-2">
                    <label className="space-y-2"><span className="text-xs font-black uppercase tracking-widest text-gray-400">Organization ID (optional)</span><input className={inputClass} value={configuration.organization || ''} onChange={(event) => patchConfiguration(configuration.id, { organization: event.target.value })} placeholder="org_..." /></label>
                    <label className="space-y-2"><span className="text-xs font-black uppercase tracking-widest text-gray-400">Project ID (optional)</span><input className={inputClass} value={configuration.project || ''} onChange={(event) => patchConfiguration(configuration.id, { project: event.target.value })} placeholder="proj_..." /></label>
                  </div>
                )}
                {configuration.provider === 'openrouter' && (
                  <div className="grid gap-4 md:grid-cols-2">
                    <label className="space-y-2"><span className="text-xs font-black uppercase tracking-widest text-gray-400">Site URL (optional)</span><input className={inputClass} value={configuration.siteUrl || ''} onChange={(event) => patchConfiguration(configuration.id, { siteUrl: event.target.value })} placeholder="https://your-domain.com" /></label>
                    <label className="space-y-2"><span className="text-xs font-black uppercase tracking-widest text-gray-400">App name (optional)</span><input className={inputClass} value={configuration.appName || ''} onChange={(event) => patchConfiguration(configuration.id, { appName: event.target.value })} placeholder="MamePilot" /></label>
                  </div>
                )}
                {configuration.provider === 'anthropic' && (
                  <label className="block space-y-2"><span className="text-xs font-black uppercase tracking-widest text-gray-400">Anthropic API version</span><input className={`${inputClass} max-w-md`} value={configuration.anthropicVersion || '2023-06-01'} onChange={(event) => patchConfiguration(configuration.id, { anthropicVersion: event.target.value })} /></label>
                )}
                <div className="space-y-4 rounded-xl border border-gray-100 bg-gray-50 p-4">
                  <div>
                    <p className="text-sm font-black text-gray-800">Model capabilities</p>
                    <p className="mt-1 text-xs font-semibold text-gray-500">These flags control which Mame AI roles can use this profile. Set them to match the selected provider model.</p>
                  </div>
                  <div className="flex flex-wrap gap-5 text-sm font-bold text-gray-600">
                    <label className="flex items-center gap-2"><input type="checkbox" checked={configuration.supportsToolCalling} onChange={(event) => patchConfiguration(configuration.id, { supportsToolCalling: event.target.checked })} />Tool calling</label>
                    <label className="flex items-center gap-2"><input type="checkbox" checked={configuration.supportsStructuredOutput} onChange={(event) => patchConfiguration(configuration.id, { supportsStructuredOutput: event.target.checked })} />Structured output</label>
                    <label className="flex items-center gap-2"><input type="checkbox" checked={configuration.supportsVision} onChange={(event) => patchConfiguration(configuration.id, { supportsVision: event.target.checked })} />Vision input</label>
                    <label className="flex items-center gap-2"><input type="checkbox" checked={configuration.supportsAudio} onChange={(event) => patchConfiguration(configuration.id, { supportsAudio: event.target.checked })} />Audio input</label>
                  </div>
                  <div className="grid gap-4 md:grid-cols-2">
                    <label className="space-y-2"><span className="text-xs font-black uppercase tracking-widest text-gray-400">Context window tokens</span><input className={inputClass} type="number" min="1024" max="2000000" value={configuration.contextWindowTokens} onChange={(event) => patchConfiguration(configuration.id, { contextWindowTokens: Number(event.target.value) })} /></label>
                    <label className="space-y-2"><span className="text-xs font-black uppercase tracking-widest text-gray-400">Default output tokens</span><input className={inputClass} type="number" min="64" max="65536" value={configuration.defaultOutputTokens} onChange={(event) => patchConfiguration(configuration.id, { defaultOutputTokens: Number(event.target.value) })} /></label>
                  </div>
                </div>
              </article>
            );
          })}
        </div>
      </section>

      <section className="space-y-5">
        <div className="flex flex-col gap-3 border-b border-gray-100 pb-5 md:flex-row md:items-end md:justify-between">
          <div>
            <h3 className="text-xl font-black text-gray-900">Multimodal lead analysis profiles</h3>
            <p className="mt-1 max-w-3xl text-sm font-medium text-gray-500">{translateBusinessInventoryTerms('Store separate vision/audio-capable API profiles for realtime lead analysis. The lead analyst uses database tools to search products and customer data only when needed.')}</p>
          </div>
          <Button type="button" onClick={() => setForm((current) => ({ ...current, multimodalConfigurations: [...current.multimodalConfigurations, newMultimodalConfiguration()] }))} variant="secondary">Add Multimodal API</Button>
        </div>
        <div className="grid gap-4 rounded-2xl border border-purple-100 bg-purple-50/60 p-5 md:grid-cols-[1fr_minmax(260px,420px)] md:items-center">
          <div><p className="font-black text-gray-900">Active lead analysis profile</p><p className="mt-1 text-sm font-medium text-gray-500">This model analyzes new Messenger and WhatsApp messages.</p></div>
          <ProfileListbox label="Active lead analysis profile" value={form.multimodalAssignment || ''} onChange={(selected) => setForm((current) => ({ ...current, multimodalAssignment: selected || null }))} options={[{ value: '', label: 'Not assigned' }, ...form.multimodalConfigurations.filter((configuration) => configuration.enabled && configuration.model.trim()).map((configuration) => ({ value: configuration.id, label: `${configuration.label || 'Unnamed profile'} · ${configuration.provider} / ${configuration.model}` }))]} />
        </div>
        {form.multimodalConfigurations.length === 0 && <div className="rounded-2xl border-2 border-dashed border-purple-200 px-6 py-10 text-center"><p className="font-black text-gray-800">No multimodal profiles have been added.</p><p className="mt-1 text-sm font-medium text-gray-500">Add a vision/audio-capable model, then assign it above.</p></div>}
        <div className="space-y-6">
          {form.multimodalConfigurations.map((configuration, index) => {
            const provider = PROVIDERS.find((item) => item.id === configuration.provider)!;
            const modelOptions = modelsById[configuration.id] || [];
            return <article key={configuration.id} className="space-y-5 rounded-2xl border border-purple-100 bg-white p-6 shadow-sm">
              <div className="flex flex-col gap-4 md:flex-row md:items-center md:justify-between"><div className="flex items-center gap-3"><span className="flex h-9 w-9 items-center justify-center rounded-xl bg-purple-100 text-sm font-black text-purple-800">{index + 1}</span><div><p className="font-black text-gray-900">{configuration.label || 'New multimodal profile'}</p><p className="text-xs font-bold uppercase tracking-wider text-gray-400">{provider.label}</p></div></div><div className="flex items-center gap-3"><label className="flex cursor-pointer items-center gap-2 text-sm font-bold text-gray-600"><input type="checkbox" checked={configuration.enabled} onChange={(event) => patchMultimodalConfiguration(configuration.id, { enabled: event.target.checked })} className="h-4 w-4 rounded text-purple-700" />Enabled</label><Button type="button" onClick={() => removeMultimodalConfiguration(configuration.id)} variant="danger" size="sm">Remove</Button></div></div>
              <div className="grid gap-4 md:grid-cols-2"><label className="space-y-2"><span className="text-xs font-black uppercase tracking-widest text-gray-400">Profile name</span><input className={inputClass} value={configuration.label} onChange={(event) => patchMultimodalConfiguration(configuration.id, { label: event.target.value })} /></label><label className="space-y-2"><span className="text-xs font-black uppercase tracking-widest text-gray-400">Provider</span><ProfileListbox label="Multimodal provider" value={configuration.provider} onChange={(selected) => { const providerId = selected as LlmProvider; patchMultimodalConfiguration(configuration.id, { provider: providerId, baseUrl: PROVIDERS.find((item) => item.id === providerId)?.baseUrl || '', model: '' }); setModelsById((current) => ({ ...current, [configuration.id]: [] })); }} options={PROVIDERS.map((item) => ({ value: item.id, label: item.label }))} /></label></div>
              <div className="rounded-xl border border-purple-100 bg-purple-50 px-4 py-3 text-sm font-medium text-purple-800">{provider.note}</div>
              <div className="grid gap-4 md:grid-cols-2"><label className="space-y-2 md:col-span-2"><span className="text-xs font-black uppercase tracking-widest text-gray-400">Base URL</span><input className={inputClass} value={configuration.baseUrl} onChange={(event) => patchMultimodalConfiguration(configuration.id, { baseUrl: event.target.value })} /></label><label className="space-y-2"><span className="text-xs font-black uppercase tracking-widest text-gray-400">API key</span><input className={inputClass} type="text" value={configuration.apiKey} onChange={(event) => patchMultimodalConfiguration(configuration.id, { apiKey: event.target.value })} autoComplete="off" /></label><label className="space-y-2"><span className="text-xs font-black uppercase tracking-widest text-gray-400">Model</span><div className="flex gap-2"><input className={inputClass} list={`models-${configuration.id}`} value={configuration.model} onChange={(event) => patchMultimodalConfiguration(configuration.id, { model: event.target.value })} placeholder="Enter or load a model id" /><button type="button" className="whitespace-nowrap rounded-xl border border-gray-200 px-4 text-xs font-black text-gray-600 hover:bg-gray-50 disabled:opacity-50" disabled={loadingModelsId === configuration.id || !configuration.apiKey.trim()} onClick={() => loadModels(configuration)}>{loadingModelsId === configuration.id ? 'Loading...' : 'Load models'}</button></div><datalist id={`models-${configuration.id}`}>{modelOptions.map((model) => <option key={model} value={model} />)}</datalist></label></div>
              <div className="grid gap-4 md:grid-cols-4"><label className="space-y-2 md:col-span-2"><span className="text-xs font-black uppercase tracking-widest text-gray-400">System behavior</span><textarea className={`${inputClass} min-h-28`} value={configuration.systemPrompt || ''} onChange={(event) => patchMultimodalConfiguration(configuration.id, { systemPrompt: event.target.value })} placeholder="Describe the sales tone, language, and business rules." /></label><label className="space-y-2"><span className="text-xs font-black uppercase tracking-widest text-gray-400">Temperature</span><input className={inputClass} type="number" min="0" max="2" step="0.1" value={configuration.temperature ?? 0.1} onChange={(event) => patchMultimodalConfiguration(configuration.id, { temperature: Number(event.target.value) })} /></label><label className="space-y-2"><span className="text-xs font-black uppercase tracking-widest text-gray-400">Max tokens</span><input className={inputClass} type="number" min="64" max="16384" value={configuration.maxTokens ?? 4096} onChange={(event) => patchMultimodalConfiguration(configuration.id, { maxTokens: Number(event.target.value) })} /></label></div>
              <div className="flex flex-wrap gap-5 text-sm font-bold text-gray-600"><label className="flex items-center gap-2"><input type="checkbox" checked={configuration.supportsVision !== false} onChange={(event) => patchMultimodalConfiguration(configuration.id, { supportsVision: event.target.checked })} />Analyze images</label><label className="flex items-center gap-2"><input type="checkbox" checked={configuration.supportsAudio !== false} onChange={(event) => patchMultimodalConfiguration(configuration.id, { supportsAudio: event.target.checked })} />Analyze voice/audio</label></div>
            </article>;
          })}
        </div>
      </section>

      {platformMode && <section className="space-y-5 border-t border-gray-200 pt-7">
        <div className="flex flex-col gap-3 sm:flex-row sm:items-end sm:justify-between"><div><h3 className="text-xl font-black text-gray-900">Vision Embedding Models</h3><p className="mt-1 max-w-3xl text-sm font-medium text-gray-500">Configure backend profiles for product image indexing and visual catalog search. Credentials stay encrypted in shared settings. No model is preconfigured.</p></div><Button type="button" variant="secondary" onClick={() => setForm((old) => ({ ...old, visionEmbeddingConfigurations: [...(old.visionEmbeddingConfigurations || []), newVisionEmbeddingConfiguration()] }))}>Add Vision Embedding Model</Button></div>
        <div className="grid gap-4 rounded-2xl border border-slate-200 bg-slate-50 p-5 md:grid-cols-[1fr_minmax(260px,420px)] md:items-center"><div><p className="font-bold text-gray-900">Active profile</p><p className="mt-1 text-sm text-gray-500">Used for queued product indexing and customer image retrieval.</p></div><ProfileListbox label="Active vision embedding profile" value={form.visionEmbeddingAssignment || ''} onChange={(selected) => setForm((old) => ({ ...old, visionEmbeddingAssignment: selected || null }))} options={[{ value: '', label: 'Not assigned' }, ...(form.visionEmbeddingConfigurations || []).filter((profile) => profile.enabled).map((profile) => ({ value: profile.id, label: profile.label || profile.model }))]} /></div>
        {(form.visionEmbeddingConfigurations || []).length === 0 && <div className="rounded-2xl border border-dashed border-gray-300 px-6 py-8 text-sm text-gray-600">No vision embedding profiles configured.</div>}
        <div className="space-y-4">{(form.visionEmbeddingConfigurations || []).map((profile, index) => <article key={profile.id} className="space-y-4 rounded-2xl border border-gray-200 bg-white p-5">
          <header className="flex flex-wrap items-center justify-between gap-3"><div><p className="font-bold text-gray-900">{profile.label || 'New vision profile'}</p><p className="text-xs text-gray-500">Profile {index + 1}{profile.hasApiKey ? ' · Credential saved' : ''}</p></div><div className="flex items-center gap-3"><label className="flex items-center gap-2 text-sm font-semibold text-gray-700"><input type="checkbox" checked={profile.enabled} onChange={(event) => { patchVisionConfiguration(profile.id, { enabled: event.target.checked }); if (!event.target.checked && form.visionEmbeddingAssignment === profile.id) setForm((old) => ({ ...old, visionEmbeddingAssignment: null })); }} />Enabled</label><Button type="button" variant="danger" size="sm" onClick={() => setForm((old) => ({ ...old, visionEmbeddingConfigurations: (old.visionEmbeddingConfigurations || []).filter((item) => item.id !== profile.id), visionEmbeddingAssignment: old.visionEmbeddingAssignment === profile.id ? null : old.visionEmbeddingAssignment }))}>Remove</Button></div></header>
          <div className="grid gap-4 sm:grid-cols-2"><label className="space-y-2"><span className="text-xs font-bold uppercase tracking-wide text-gray-500">Profile name</span><input className={inputClass} value={profile.label} onChange={(event) => patchVisionConfiguration(profile.id, { label: event.target.value })} /></label><label className="space-y-2"><span className="text-xs font-bold uppercase tracking-wide text-gray-500">Provider</span><input className={inputClass} value={profile.provider} onChange={(event) => patchVisionConfiguration(profile.id, { provider: event.target.value })} placeholder="Provider adapter name" /></label><label className="space-y-2"><span className="text-xs font-bold uppercase tracking-wide text-gray-500">Model identifier</span><input className={inputClass} value={profile.model} onChange={(event) => patchVisionConfiguration(profile.id, { model: event.target.value })} /></label><label className="space-y-2"><span className="text-xs font-bold uppercase tracking-wide text-gray-500">API key</span><input className={inputClass} type="password" value={profile.apiKey} onChange={(event) => patchVisionConfiguration(profile.id, { apiKey: event.target.value })} placeholder={profile.hasApiKey ? 'Leave blank to keep saved key' : 'Enter provider key'} autoComplete="new-password" /></label><label className="space-y-2"><span className="text-xs font-bold uppercase tracking-wide text-gray-500">API endpoint (optional)</span><input className={inputClass} type="url" value={profile.baseUrl} onChange={(event) => patchVisionConfiguration(profile.id, { baseUrl: event.target.value })} /></label><label className="space-y-2"><span className="text-xs font-bold uppercase tracking-wide text-gray-500">Output dimensions (optional)</span><input className={inputClass} type="number" min="1" max="65536" value={profile.dimensions ?? ''} onChange={(event) => patchVisionConfiguration(profile.id, { dimensions: event.target.value ? Number(event.target.value) : null })} /></label><label className="space-y-2"><span className="text-xs font-bold uppercase tracking-wide text-gray-500">Task type (provider-specific)</span><input className={inputClass} value={profile.taskType} onChange={(event) => patchVisionConfiguration(profile.id, { taskType: event.target.value })} placeholder="Leave blank if not supported" /></label><label className="space-y-2"><span className="text-xs font-bold uppercase tracking-wide text-gray-500">Additional configuration (JSON)</span><textarea className={`${inputClass} min-h-20 font-mono`} value={JSON.stringify(profile.additionalConfig || {}, null, 2)} onChange={(event) => { try { const parsed = JSON.parse(event.target.value); if (parsed && typeof parsed === 'object' && !Array.isArray(parsed)) patchVisionConfiguration(profile.id, { additionalConfig: parsed }); } catch { /* Keep the last valid structured value while the JSON is being edited. */ } }} /></label></div>
        </article>)}</div>
      </section>}
    </div>
  );
};

export default LlmSettingsPanel;
