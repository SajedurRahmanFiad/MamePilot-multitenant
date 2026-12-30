import React, { useEffect, useState } from 'react';
import {
  AgentConfigTab,
  AgentIdentityConfig,
  SystemInstructionsConfig,
  ConversationBehaviorConfig,
  AgentModeType,
  AgentConfigVersion,
  HandoverRule,
  ResponseRulesConfig,
} from '../types/agentConfig';
import { IdentityPersonalityView } from '../components/agent-config/IdentityPersonalityView';
import { SystemInstructionsView } from '../components/agent-config/SystemInstructionsView';
import { ConversationBehaviorView } from '../components/agent-config/ConversationBehaviorView';
import { AgentModesView } from '../components/agent-config/AgentModesView';
import { api } from '../lib/api';
import {
  User,
  FileCode,
  SlidersHorizontal,
  Zap,
  CheckCircle2,
  Save,
  Send,
  Bot,
} from 'lucide-react';
import { SubPageNav } from '../components/navigation/SubPageNav';
import { useUrlQueryState } from '../hooks/useUrlQueryState';

interface AgentConfigApiResponse {
  mode: AgentModeType;
  identity: AgentIdentityConfig;
  instructions: SystemInstructionsConfig;
  behavior: ConversationBehaviorConfig;
  responseRules: ResponseRulesConfig;
  handoverRules: HandoverRule[];
  versions: Array<AgentConfigVersion & { handoverRules?: HandoverRule[] }>;
}

export const AgentConfigPage: React.FC = () => {
  const [activeTab, setActiveTab] = useUrlQueryState<AgentConfigTab>('tab', 'identity', [
    'identity', 'instructions', 'behavior', 'modes', 'agents',
  ]);

  // Working Configuration State
  const [identity, setIdentity] = useState<AgentIdentityConfig>({} as AgentIdentityConfig);
  const [instructions, setInstructions] = useState<SystemInstructionsConfig>({} as SystemInstructionsConfig);
  const [behavior, setBehavior] = useState<ConversationBehaviorConfig>({} as ConversationBehaviorConfig);
  const [handoverRules, setHandoverRules] = useState<HandoverRule[]>([]);
  const [responseRules, setResponseRules] = useState<ResponseRulesConfig>({} as ResponseRulesConfig);
  const [mode, setMode] = useState<AgentModeType>('automatic');
  const [versions, setVersions] = useState<AgentConfigVersion[]>([]);
  const [isLoadingConfig, setIsLoadingConfig] = useState(true);
  const [configLoadError, setConfigLoadError] = useState<string | null>(null);
  const [configReloadKey, setConfigReloadKey] = useState(0);
  const [isSaving, setIsSaving] = useState(false);

  // Toast State
  const [toastMessage, setToastMessage] = useState<string | null>(null);

  useEffect(() => {
    let cancelled = false;
    setIsLoadingConfig(true);

    api.get<AgentConfigApiResponse>('/agent/config')
      .then((config) => {
        if (cancelled) return;
        setIdentity(config.identity);
        setInstructions(config.instructions);
        setBehavior(config.behavior);
        setMode(config.mode);
        setResponseRules(config.responseRules);
        setHandoverRules(config.handoverRules);
        setVersions(config.versions.map((version) => ({
          ...version,
          handoverRules: version.handoverRules ?? config.handoverRules,
        })));
        setConfigLoadError(null);
      })
      .catch((error: unknown) => {
        if (!cancelled) {
          setConfigLoadError(error instanceof Error ? error.message : 'Could not load agent configuration');
        }
      })
      .finally(() => {
        if (!cancelled) setIsLoadingConfig(false);
      });

    return () => { cancelled = true; };
  }, [configReloadKey]);

  const showToast = (msg: string) => {
    setToastMessage(msg);
    setTimeout(() => setToastMessage(null), 3000);
  };

  // 1. Mode Change
  const handleChangeMode = (newMode: AgentModeType) => {
    setMode(newMode);
    showToast(`Operational mode switched to ${newMode.replace('_', ' ').toUpperCase()}`);
  };

  const persistDraft = async () => {
    await api.put('/agent/identity', identity);
    await api.put('/agent/instructions', instructions);
    await api.put('/agent/behavior', behavior);
    await api.put('/agent/mode', { mode });
  };

  // 2. Save Draft
  const handleSaveDraft = async () => {
    setIsSaving(true);
    try {
      await persistDraft();
      showToast('Agent configuration draft saved');
    } catch (error) {
      showToast(error instanceof Error ? error.message : 'Could not save agent configuration');
    } finally {
      setIsSaving(false);
    }
  };

  // 3. Publish Version
  const handlePublish = async () => {
    setIsSaving(true);
    try {
      await persistDraft();
      await api.post('/agent/publish', { summary: 'Published changes' });
      setConfigReloadKey((key) => key + 1);
      showToast('Agent configuration published successfully');
    } catch (error) {
      showToast(error instanceof Error ? error.message : 'Could not publish agent configuration');
    } finally {
      setIsSaving(false);
    }
  };

  if (isLoadingConfig) {
    return <div className="p-6 text-sm text-slate-600">Loading agent configuration...</div>;
  }

  if (configLoadError) {
    return (
      <div className="p-6 space-y-3">
        <p className="text-sm text-red-700">{configLoadError}</p>
        <button
          type="button"
          onClick={() => setConfigReloadKey((key) => key + 1)}
          className="px-3 py-2 rounded-lg text-xs font-semibold bg-ui-action text-ui-on-action hover:bg-ui-action-hover active:bg-ui-action-active focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ui-border-focus focus-visible:ring-offset-2"
        >
          Retry loading
        </button>
      </div>
    );
  }

  const SUBPAGES = [
    {
      id: 'identity' as AgentConfigTab,
      label: 'Identity & Personality',
      icon: User,
      group: 'CONFIGURATION',
    },
    {
      id: 'instructions' as AgentConfigTab,
      label: 'System Instructions',
      icon: FileCode,
      group: 'CONFIGURATION',
    },
    {
      id: 'behavior' as AgentConfigTab,
      label: 'Conversation Behavior',
      icon: SlidersHorizontal,
      group: 'CONFIGURATION',
    },
    {
      id: 'modes' as AgentConfigTab,
      label: 'Agent Modes',
      icon: Zap,
      badge: mode === 'automatic' ? 'Auto' : mode === 'suggestion' ? 'Suggest' : 'Restricted',
      group: 'SAFETY & CONTROL',
    },
    { id: 'agents' as AgentConfigTab, label: 'Agent & Tools', icon: Bot, group: 'CONFIGURATION' },
  ];

  return (
    <div className="space-y-6">
      {/* Toast Notification */}
      {toastMessage && (
        <div role="status" className="fixed bottom-6 right-6 z-50 bg-ui-card text-ui-primary text-xs font-medium px-4 py-3 rounded-2xl shadow-xl flex items-center gap-2 border border-ui-border-default animate-in fade-in slide-in-from-bottom-2">
          <CheckCircle2 className="w-4 h-4 text-[var(--color-feedback-success-icon)] shrink-0" />
          <span>{toastMessage}</span>
        </div>
      )}

      {/* Main Responsive Two-Column Layout */}
      <div className="flex flex-col lg:flex-row gap-6 items-start">
        {/* Navigation Tabs (Vertical Sidebar on Desktop, Horizontal Scroll on Mobile) */}
        <SubPageNav
          tabs={SUBPAGES}
          activeTab={activeTab}
          onChangeTab={setActiveTab}
          extraSidebarContent={
            <div className="flex flex-col gap-2 pt-1">
              <button
                type="button"
                onClick={handlePublish}
                disabled={isSaving}
                className="w-full px-3 py-2 rounded-xl text-xs font-semibold bg-ui-action hover:bg-ui-action-hover active:bg-ui-action-active text-ui-on-action flex items-center justify-center gap-1.5 transition-colors shadow-xs cursor-pointer focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ui-border-focus focus-visible:ring-offset-2 disabled:cursor-not-allowed disabled:opacity-50"
              >
                <Send className="w-3.5 h-3.5" />
                <span>Publish Changes</span>
              </button>
              <button
                type="button"
                onClick={handleSaveDraft}
                disabled={isSaving}
                className="w-full px-3 py-2 rounded-xl text-xs font-semibold border border-ui-border-strong bg-ui-card text-ui-primary hover:bg-ui-sunken active:bg-ui-sunken flex items-center justify-center gap-1.5 transition-colors cursor-pointer focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ui-border-focus focus-visible:ring-offset-2 disabled:cursor-not-allowed disabled:opacity-50"
              >
                <Save className="w-3.5 h-3.5 text-ui-secondary" />
                <span>Save Draft</span>
              </button>
            </div>
          }
        />

        {/* Content Panel */}
        <div className="flex-1 min-w-0 w-full space-y-4">
          {/* Mobile Action Controls */}
          <div className="flex lg:hidden items-center justify-between p-2.5 bg-white rounded-2xl border border-slate-200/90 shadow-2xs">
            <span className="text-xs font-semibold text-slate-600">Quick Actions</span>
            <div className="flex items-center gap-2">
              <button
                type="button"
                onClick={handleSaveDraft}
                disabled={isSaving}
                className="px-3 py-1.5 rounded-xl text-xs font-semibold border border-ui-border-strong bg-ui-card text-ui-primary hover:bg-ui-sunken active:bg-ui-sunken flex items-center gap-1.5 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ui-border-focus focus-visible:ring-offset-2 disabled:cursor-not-allowed disabled:opacity-50"
              >
                <Save className="w-3.5 h-3.5 text-ui-secondary" />
                <span>Draft</span>
              </button>
              <button
                type="button"
                onClick={handlePublish}
                disabled={isSaving}
                className="px-3 py-1.5 rounded-xl text-xs font-semibold bg-ui-action hover:bg-ui-action-hover active:bg-ui-action-active text-ui-on-action flex items-center gap-1.5 shadow-xs focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ui-border-focus focus-visible:ring-offset-2 disabled:cursor-not-allowed disabled:opacity-50"
              >
                <Send className="w-3.5 h-3.5" />
                <span>Publish</span>
              </button>
            </div>
          </div>
        {activeTab === 'identity' && (
          <IdentityPersonalityView config={identity} onChange={setIdentity} />
        )}

        {activeTab === 'instructions' && (
          <SystemInstructionsView
            config={instructions}
            onChange={setInstructions}
          />
        )}

        {activeTab === 'behavior' && (
          <ConversationBehaviorView config={behavior} onChange={setBehavior} />
        )}

        {activeTab === 'modes' && (
          <AgentModesView
            currentMode={mode}
            onChangeMode={handleChangeMode}
          />
        )}

        {activeTab === 'agents' && (
          <section className="rounded-2xl border border-blue-200 bg-blue-50 p-5"><h2 className="text-lg font-bold text-slate-900">Agent and tool configuration is platform managed</h2><p className="mt-2 text-sm leading-6 text-slate-700">Primary and intelligent-tool model assignments, agent instructions, and shared tool permissions are configured by a platform administrator in Platform Console → Tools &amp; Actions. Tenant business data and conversation behavior remain isolated to this workspace.</p></section>
        )}

        </div>
      </div>

    </div>
  );
};
