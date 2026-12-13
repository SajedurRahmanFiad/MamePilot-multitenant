import React, { useRef, useState } from 'react';
import type { AgentTool, ToolPermissionLevel } from '../../customer-handling-system/src/types/tools';
import { Check, ChevronDown, ChevronUp, LoaderCircle, LockKeyhole, Save, Wrench } from 'lucide-react';
import type { SharedModelAssignment } from './SharedToolsActionsPanel';

interface ModelOption {
  modelId: string;
  displayName: string;
  provider: string;
  status: 'active' | 'degraded' | 'disabled';
}

interface Props {
  tools: AgentTool[];
  onShowToast: (message: string) => void;
  onShowError: (message: string) => void;
  intelligentToolAssignments: Record<string, SharedModelAssignment>;
  models: ModelOption[];
  onSaveToolModelAssignment: (
    toolName: string,
    assignment: SharedModelAssignment,
  ) => Promise<SharedModelAssignment>;
  toolSettings?: Record<string, { enabled?: boolean; approvalRequirement?: string }>;
  onSaveToolEnabled: (toolName: string, settings: { enabled?: boolean; approvalRequirement?: string }) => Promise<void>;
}

const permissionLabel: Record<ToolPermissionLevel, string> = {
  Read: 'Read only',
  'Limited write': 'Limited write',
  Write: 'Write',
  'Restricted write': 'Restricted write',
  'High-impact action': 'High impact',
};

export const ToolsActionsView: React.FC<Props> = ({
  tools,
  onShowToast,
  onShowError,
  intelligentToolAssignments,
  models,
  onSaveToolModelAssignment,
  toolSettings,
  onSaveToolEnabled,
}) => {
  const [filter, setFilter] = useState<'all' | ToolPermissionLevel>('all');
  const [expanded, setExpanded] = useState<string | null>(null);
  const shown = tools.filter((tool) => filter === 'all' || tool.permissionLevel === filter);

  return (
    <div className="space-y-5">
      <section className="space-y-5 rounded-3xl border border-slate-200 bg-white p-5 shadow-xs sm:p-7">
        <div className="flex items-start gap-3">
          <div className="rounded-2xl bg-slate-900 p-3 text-emerald-400"><Wrench className="h-5 w-5" /></div>
          <div>
            <h3 className="text-base font-bold text-slate-900">Intelligent Tool Model Assignments</h3>
            <p className="mt-1 max-w-3xl text-xs leading-5 text-slate-500">Assign shared profiles only to capabilities that need language or media understanding. Tool availability and approval policy are managed centrally; all tool data access stays scoped to the active tenant.</p>
          </div>
          <span className="ml-auto text-[10px] text-slate-500">Shared configuration</span>
        </div>

        <div className="flex flex-wrap items-center gap-2">
          {(['all', 'Read', 'Limited write', 'Write', 'Restricted write', 'High-impact action'] as const).map((level) => (
            <button key={level} type="button" aria-pressed={filter === level} onClick={() => setFilter(level)} className={`rounded-lg px-3 py-1.5 text-[11px] font-medium ${filter === level ? 'bg-slate-900 text-white' : 'bg-slate-100 text-slate-600 hover:bg-slate-200'}`}>
              {level === 'all' ? 'All tools' : permissionLabel[level]}
            </button>
          ))}
          <span className="ml-auto text-[10px] text-slate-400">{shown.length} tool(s)</span>
        </div>

        <div className="grid gap-3 lg:grid-cols-2">
          {shown.map((tool) => {
            const open = expanded === tool.id;
            return (
              <article key={tool.id} className="rounded-2xl border border-slate-200 p-4">
                <div className="flex items-start justify-between gap-3">
                  <div className="min-w-0">
                    <div className="flex flex-wrap items-center gap-2">
                      <h4 className="text-sm font-semibold text-slate-900">{tool.label}</h4>
                      <code className="rounded bg-slate-100 px-1.5 py-0.5 text-[10px] text-slate-500">{tool.name}</code>
                    </div>
                    <p className="mt-1 text-xs leading-5 text-slate-500">{tool.description}</p>
                  </div>
                  {tool.requiresModel && <span className="shrink-0 rounded-full border border-indigo-200 px-2 py-1 text-[10px] font-medium text-indigo-800">Model required</span>}
                </div>
                <div className="mt-3 flex flex-wrap items-center gap-4"><label className="inline-flex items-center gap-2 text-xs font-medium text-slate-700"><input type="checkbox" checked={toolSettings?.[tool.name]?.enabled !== false} onChange={(event) => { void onSaveToolEnabled(tool.name, { enabled: event.target.checked }).then(() => onShowToast(`${tool.label} availability saved for all tenants`)).catch((error: unknown) => onShowError(error instanceof Error ? error.message : 'Could not save tool availability')); }} />Available to all tenants</label>{tool.classification === 'write' && <label className="flex items-center gap-2 text-xs text-slate-600">Write approval<select value={toolSettings?.[tool.name]?.approvalRequirement || 'autonomous'} onChange={(event) => { void onSaveToolEnabled(tool.name, { approvalRequirement: event.target.value }).then(() => onShowToast(`${tool.label} approval policy saved`)).catch((error: unknown) => onShowError(error instanceof Error ? error.message : 'Could not save approval policy')); }} className="rounded-lg border border-slate-200 bg-white px-2 py-1"><option value="autonomous">Automatic</option><option value="staff_approval">Staff approval</option></select></label>}</div>
                <div className="mt-3 flex flex-wrap items-center gap-x-4 gap-y-1 text-[10px] text-slate-500">
                  <span>{permissionLabel[tool.permissionLevel]}</span><span>{tool.timeoutMs} ms timeout</span><span>{tool.rateLimit.requestsPerMin}/min</span><span>{tool.stats.callsToday.toLocaleString()} calls today</span>
                </div>
                  {tool.requiresModel && (
                    <ToolModelAssignment
                      tool={tool}
                      assignment={intelligentToolAssignments[tool.name]}
                      models={models}
                      onSave={onSaveToolModelAssignment}
                      onSaved={onShowToast}
                      onError={onShowError}
                    />
                  )}
                <button type="button" aria-expanded={open} aria-controls={`tool-${tool.id}-details`} onClick={() => setExpanded(open ? null : tool.id)} className="mt-3 flex min-h-8 w-full items-center justify-between border-t border-slate-100 pt-3 text-left text-[11px] font-semibold text-slate-600 hover:text-slate-900 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-slate-900">
                  Input contract and execution notes {open ? <ChevronUp className="h-3.5 w-3.5" /> : <ChevronDown className="h-3.5 w-3.5" />}
                </button>
                <div id={`tool-${tool.id}-details`} hidden={!open} className="mt-3 space-y-3 text-[11px]">
                  <div><div className="mb-1 font-semibold text-slate-700">Input schema</div><pre className="max-h-48 overflow-auto rounded-lg bg-slate-50 p-3 font-mono text-[10px] leading-4 text-slate-600">{JSON.stringify(tool.inputSchema, null, 2)}</pre></div>
                  <div className="rounded-lg border border-amber-100 bg-amber-50 p-3"><div className="mb-1 flex items-center gap-1.5 font-semibold text-amber-900"><LockKeyhole className="h-3.5 w-3.5" />Execution notes</div>{tool.hardcodedCodeGuardrails.length ? <ul className="list-inside list-disc space-y-1 text-amber-900">{tool.hardcodedCodeGuardrails.map((rule) => <li key={rule}>{rule}</li>)}</ul> : <p className="text-amber-900">Approval requirements and backend validation apply as configured.</p>}</div>
                  <div className="flex items-center gap-1 text-emerald-700"><Check className="h-3.5 w-3.5" />Tool calls are authorized and audited by the backend.</div>
                </div>
              </article>
            );
          })}
        </div>
      </section>
    </div>
  );
};

interface ToolModelAssignmentProps {
  tool: AgentTool;
  assignment: SharedModelAssignment;
  models: ModelOption[];
  onSave: Props['onSaveToolModelAssignment'];
  onSaved: Props['onShowToast'];
  onError: Props['onShowError'];
}

const ToolModelAssignment: React.FC<ToolModelAssignmentProps> = ({ tool, assignment, models, onSave, onSaved, onError }) => {
  const [modelId, setModelId] = useState(assignment.modelId ?? '');
  const [fallbackModelId, setFallbackModelId] = useState(assignment.fallbackModelId ?? '');
  const [saving, setSaving] = useState(false);
  const savingRef = useRef(false);

  React.useEffect(() => {
    setModelId(assignment.modelId ?? '');
    setFallbackModelId(assignment.fallbackModelId ?? '');
  }, [assignment.modelId, assignment.fallbackModelId]);

  const available = models.filter((model) => model.status === 'active' || model.status === 'degraded');
  const selectedModel = available.find((model) => model.modelId === modelId);
  const selectedFallback = available.find((model) => model.modelId === fallbackModelId);
  const label = tool.label || tool.name.replace(/_/g, ' ').replace(/\b\w/g, (character) => character.toUpperCase());

  const submit = async () => {
    if (savingRef.current) return;
    savingRef.current = true;
    setSaving(true);
    try {
      const saved = await onSave(tool.name, { modelId: modelId || null, fallbackModelId: fallbackModelId || null });
      setModelId(saved.modelId ?? '');
      setFallbackModelId(saved.fallbackModelId ?? '');
      onSaved(`${label} model assignment saved for all tenants`);
    } catch (error) {
      onError(error instanceof Error ? error.message : `Could not save the ${label.toLowerCase()} model`);
    } finally {
      savingRef.current = false;
      setSaving(false);
    }
  };

  return (
    <div className="mt-3 space-y-3 rounded-xl border border-slate-200 bg-slate-50 p-3">
      <p className="text-[11px] font-semibold text-slate-700">Intelligent tool model</p>
      <ModelProfilePicker label={`${label} model`} value={modelId} options={available} onChange={setModelId} />
      <ModelProfilePicker label={`${label} fallback model`} value={fallbackModelId} options={available.filter((model) => model.modelId !== modelId)} allowEmpty onChange={setFallbackModelId} />
      <p className="text-[10px] text-slate-500">
        Assigned: {selectedModel?.displayName ?? 'No shared profile assigned'}
        {selectedFallback ? ` · Fallback: ${selectedFallback.displayName}` : ''}
      </p>
      <div className="flex justify-end">
        <button type="button" aria-busy={saving} disabled={!modelId} onClick={() => void submit()} className="inline-flex min-h-9 items-center gap-1.5 rounded-lg bg-slate-900 px-3 py-2 text-[11px] font-semibold text-white focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-slate-900 disabled:opacity-50">
          {saving ? <LoaderCircle className="h-3.5 w-3.5 motion-safe:animate-spin" /> : <Save className="h-3.5 w-3.5" />}{saving ? 'Saving...' : 'Save tool model'}
        </button>
      </div>
    </div>
  );
};

interface ModelProfilePickerProps {
  label: string;
  value: string;
  options: ModelOption[];
  allowEmpty?: boolean;
  onChange: (value: string) => void;
}

const ModelProfilePicker: React.FC<ModelProfilePickerProps> = ({ label, value, options, allowEmpty = false, onChange }) => {
  const [open, setOpen] = useState(false);
  const [activeIndex, setActiveIndex] = useState(0);
  const typeahead = useRef('');
  const timer = useRef<number | null>(null);
  const choices = [
    ...(allowEmpty ? [{ modelId: '', displayName: 'No fallback', provider: '', status: 'active' as const }] : []),
    ...options,
  ];
  const selected = choices.find((option) => option.modelId === value);
  const active = choices[Math.min(activeIndex, Math.max(0, choices.length - 1))];
  const listId = `model-list-${label.toLowerCase().replace(/[^a-z0-9]+/g, '-')}`;

  const handleKeyDown = (event: React.KeyboardEvent<HTMLButtonElement>) => {
    if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
      event.preventDefault();
      if (!open) {
        setActiveIndex(Math.max(0, choices.findIndex((option) => option.modelId === value)));
        setOpen(true);
        return;
      }
      const direction = event.key === 'ArrowDown' ? 1 : -1;
      setActiveIndex((index) => (index + direction + choices.length) % choices.length);
      return;
    }
    if (event.key === 'Home' || event.key === 'End') {
      event.preventDefault();
      setOpen(true);
      setActiveIndex(event.key === 'Home' ? 0 : choices.length - 1);
      return;
    }
    if (event.key === 'Escape' && open) {
      event.preventDefault();
      setOpen(false);
      return;
    }
    if ((event.key === 'Enter' || event.key === ' ') && open) {
      event.preventDefault();
      if (active) onChange(active.modelId);
      setOpen(false);
      return;
    }
    if (event.key.length === 1 && !event.ctrlKey && !event.metaKey && !event.altKey) {
      typeahead.current += event.key.toLowerCase();
      if (timer.current !== null) window.clearTimeout(timer.current);
      timer.current = window.setTimeout(() => { typeahead.current = ''; }, 700);
      const found = choices.findIndex((option) => option.displayName.toLowerCase().startsWith(typeahead.current));
      if (found >= 0) {
        event.preventDefault();
        setActiveIndex(found);
        setOpen(true);
      }
    }
  };

  return (
    <div className="relative">
      <span className="mb-1 block text-[11px] font-semibold text-slate-700">{label}</span>
      <button
        type="button"
        role="combobox"
        aria-label={label}
        aria-haspopup="listbox"
        aria-expanded={open}
        aria-controls={listId}
        aria-activedescendant={open && active ? `${listId}-${activeIndex}` : undefined}
        onClick={() => {
          setActiveIndex(Math.max(0, choices.findIndex((option) => option.modelId === value)));
          setOpen((current) => !current);
        }}
        onKeyDown={handleKeyDown}
        onBlur={(event) => {
          if (!event.currentTarget.parentElement?.contains(event.relatedTarget as Node | null)) setOpen(false);
        }}
        className="flex min-h-10 w-full items-center justify-between gap-2 rounded-lg border border-slate-200 bg-white px-3 py-2 text-left text-xs font-normal text-slate-700 hover:bg-slate-50 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-slate-900"
      >
        <span className="truncate">{selected ? `${selected.displayName}${selected.provider ? ` · ${selected.provider}` : ''}` : 'Choose an active shared profile'}</span>
        <ChevronDown aria-hidden="true" className="h-3.5 w-3.5 shrink-0" />
      </button>
      {open && (
        <ul id={listId} role="listbox" aria-label={label} className="absolute z-20 mt-1 max-h-56 w-full overflow-auto rounded-lg border border-slate-200 bg-white p-1 shadow-lg">
          {choices.map((option, index) => (
            <li
              key={option.modelId || 'none'}
              id={`${listId}-${index}`}
              role="option"
              aria-selected={option.modelId === value}
              onMouseEnter={() => setActiveIndex(index)}
              onMouseDown={(event) => event.preventDefault()}
              onClick={() => {
                onChange(option.modelId);
                setOpen(false);
              }}
              className={`cursor-pointer rounded-md px-3 py-2 text-xs ${index === activeIndex ? 'bg-slate-100 text-slate-900' : 'text-slate-700'} ${option.modelId === value ? 'font-semibold' : ''}`}
            >
              {option.displayName}{option.provider ? ` · ${option.provider}` : ''}
            </li>
          ))}
          {choices.length === 0 && <li className="px-3 py-2 text-xs text-slate-500">Add an enabled profile in shared LLM settings first.</li>}
        </ul>
      )}
    </div>
  );
};
