import React, { useEffect, useMemo, useRef } from 'react';
import { ToolsActionsView } from './ToolsActionsView';
import type { AgentTool } from '../../customer-handling-system/src/types/tools';
import type { LlmSettings } from '../../types';

const PLATFORM_MODEL_PREFIX = 'platform:';

export interface SharedModelAssignment {
  modelId: string | null;
  fallbackModelId: string | null;
}

export interface SharedToolsSettings {
  toolModelAssignments?: Record<string, SharedModelAssignment>;
  primaryModelId?: string | null;
  primaryFallbackModelId?: string | null;
  attachmentModelId?: string | null;
  attachmentFallbackModelId?: string | null;
  [legacyField: string]: unknown;
}

interface ModelOption {
  modelId: string;
  displayName: string;
  provider: string;
  status: 'active' | 'degraded' | 'disabled';
}

interface Props {
  settings: SharedToolsSettings;
  catalog: AgentTool[];
  llmSettings: LlmSettings;
  onSave: (settings: SharedToolsSettings) => Promise<SharedToolsSettings>;
  onMessage: (message: string) => void;
  onError: (message: string) => void;
}

export const SharedToolsActionsPanel: React.FC<Props> = ({ settings, catalog, llmSettings, onSave, onMessage, onError }) => {
  const settingsRef = useRef(settings);
  const savesRef = useRef<Promise<void>>(Promise.resolve());
  const pendingRef = useRef(0);

  const models = useMemo<ModelOption[]>(() => (llmSettings.configurations ?? []).map((profile) => ({
    modelId: `${PLATFORM_MODEL_PREFIX}${profile.id}`,
    displayName: profile.label || profile.model,
    provider: profile.provider,
    status: profile.enabled ? 'active' : 'disabled',
  })), [llmSettings.configurations]);
  const modelTools = useMemo(() => catalog.filter((tool) => tool.requiresModel), [catalog]);
  const legacyPrimary = typeof settings.primaryModelId === 'string'
    ? settings.primaryModelId
    : llmSettings.assignments?.mame_ai_fast ?? llmSettings.assignments?.mame_ai ?? null;
  const legacyAttachment = typeof settings.attachmentModelId === 'string'
    ? settings.attachmentModelId
    : llmSettings.assignments?.mame_ai_multimodal ?? llmSettings.assignments?.mame_ai_reasoning ?? legacyPrimary;
  const effectiveAssignments = Object.fromEntries(modelTools.map((tool) => {
    const saved = settings.toolModelAssignments?.[tool.name];
    const legacy = tool.name === 'inspect_attachment' ? legacyAttachment : legacyPrimary;
    return [tool.name, saved ?? { modelId: legacy, fallbackModelId: tool.name === 'inspect_attachment'
      ? (typeof settings.attachmentFallbackModelId === 'string' ? settings.attachmentFallbackModelId : null)
      : (typeof settings.primaryFallbackModelId === 'string' ? settings.primaryFallbackModelId : null) }];
  }));
  const effectiveSettings: SharedToolsSettings = { ...settings, toolModelAssignments: effectiveAssignments };
  useEffect(() => { if (pendingRef.current === 0) settingsRef.current = effectiveSettings; }, [settings, effectiveSettings]);

  const toProfileId = (value: string | null): string | null => value?.startsWith(PLATFORM_MODEL_PREFIX)
    ? value.slice(PLATFORM_MODEL_PREFIX.length)
    : null;
  const toAssignment = (value: { modelId?: string | null; fallbackModelId?: string | null } | undefined): SharedModelAssignment => ({
    modelId: value?.modelId ? `${PLATFORM_MODEL_PREFIX}${value.modelId}` : null,
    fallbackModelId: value?.fallbackModelId ? `${PLATFORM_MODEL_PREFIX}${value.fallbackModelId}` : null,
  });

  const saveToolModelAssignment = async (toolName: string, next: SharedModelAssignment): Promise<SharedModelAssignment> => {
    const modelId = toProfileId(next.modelId);
    if (!modelId) throw new Error('Choose an enabled shared LLM profile.');
    const current = settingsRef.current;
    const value: SharedToolsSettings = {
      toolModelAssignments: {
        ...(current.toolModelAssignments ?? {}),
        [toolName]: { modelId, fallbackModelId: toProfileId(next.fallbackModelId) },
      },
    };
    const previous = current;
    settingsRef.current = value;
    pendingRef.current++;
    const queued = savesRef.current.then(() => onSave(value));
    savesRef.current = queued.then(() => undefined, () => undefined);
    try {
      const saved = await queued;
      if (settingsRef.current === value) settingsRef.current = saved;
      return toAssignment(saved.toolModelAssignments?.[toolName]);
    } catch (error) {
      if (settingsRef.current === value) settingsRef.current = previous;
      throw error;
    } finally {
      pendingRef.current--;
    }
  };

  const assignments = Object.fromEntries(modelTools.map((tool) => [tool.name, toAssignment(effectiveAssignments[tool.name])]));
  const saveToolEnabled = async (toolName: string, patch: { enabled?: boolean; approvalRequirement?: string }) => {
    const current = settingsRef.current;
    const next = { ...current, toolSettings: { ...(current.toolSettings as Record<string, Record<string, unknown>> || {}), [toolName]: { ...((current.toolSettings as Record<string, Record<string, unknown>> || {})[toolName] || {}), ...patch } } };
    settingsRef.current = next;
    try { const saved = await onSave(next); settingsRef.current = saved; }
    catch (error) { settingsRef.current = current; throw error; }
  };

  return <ToolsActionsView
    tools={catalog}
    onShowToast={onMessage}
    onShowError={onError}
    intelligentToolAssignments={assignments}
    models={models}
    onSaveToolModelAssignment={saveToolModelAssignment}
    toolSettings={settings.toolSettings as Record<string, { enabled?: boolean; approvalRequirement?: string }> | undefined}
    onSaveToolEnabled={saveToolEnabled}
  />;
};
