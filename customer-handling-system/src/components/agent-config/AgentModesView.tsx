import React from 'react';
import { AgentModeType } from '../../types/agentConfig';
import {
  Power,
  Bot,
  Zap,
  ShieldCheck,
  CheckCircle2,
} from 'lucide-react';

interface AgentModesViewProps {
  currentMode: AgentModeType;
  onChangeMode: (mode: AgentModeType) => void;
}

const MODES: {
  id: AgentModeType;
  title: string;
  badge: string;
  badgeColor: string;
  icon: any;
  description: string;
  bestFor: string;
  implications: string[];
}[] = [
  {
    id: 'automatic',
    title: 'Automatic Mode (Full Autonomous)',
    badge: 'Standard Production',
    badgeColor: 'bg-emerald-50 text-emerald-800 border-emerald-200',
    icon: Zap,
    description:
      'AI directly responds to customers across all connected channels (WhatsApp and Messenger) in real time without human intervention unless an escalation rule triggers.',
    bestFor: 'High-volume businesses with validated knowledge bases and active staff monitoring.',
    implications: [
      'Uses tenant-authorized tools for verified business facts',
      'Follows all response length, tone, and brand guardrails',
      'Yields immediately to staff if handover triggers fire',
    ],
  },
  {
    id: 'restricted_automatic',
    title: 'Restricted Automatic Mode',
    badge: 'Safeguarded Hybrid',
    badgeColor: 'bg-indigo-50 text-indigo-800 border-indigo-200',
    icon: ShieldCheck,
    description:
      'Uses read-only tools plus only the write tools listed in the tenant primary agent restrictedWriteTools setting. Operations that require configured approval are not executed and are handed to staff.',
    bestFor: 'Businesses that want automatic answers while keeping business changes under staff control.',
    implications: [
      'Can retrieve tenant-authorized product, order, policy, and delivery evidence',
      'Runs only tenant-enabled write tools explicitly allowlisted for this mode',
      'Does not execute approval-required writes; those are audited and handed to staff',
    ],
  },
  {
    id: 'suggestion',
    title: 'Suggestion Mode (Human-in-the-Loop)',
    badge: 'Safe Onboarding & QA',
    badgeColor: 'bg-amber-50 text-amber-800 border-amber-200',
    icon: Bot,
    description:
      'AI saves a draft response for staff review. It does not send the draft or execute writes.',
    bestFor: 'Initial pilot phase, agent evaluation, or training new customer service representatives.',
    implications: [
      'Staff review every customer-facing draft',
      'Staff can test and correct answers in real time',
      'Supports supervised evaluation before enabling automatic replies',
    ],
  },
  {
    id: 'disabled',
    title: 'Disabled (Emergency Shutdown)',
    badge: 'Inactive',
    badgeColor: 'bg-slate-100 text-slate-700 border-slate-300',
    icon: Power,
    description:
      'Complete suspension of AI generation across all channels. All incoming customer messages go directly into the unassigned human staff queue.',
    bestFor: 'System maintenance, catalog overhauls, or unexpected business policy transitions.',
    implications: [
      'No AI replies or draft suggestions are generated',
      'All incoming messages wait for human response',
      'Can be reactivated in one click at any time',
    ],
  },
];

export const AgentModesView: React.FC<AgentModesViewProps> = ({
  currentMode,
  onChangeMode,
}) => {
  return (
    <div className="space-y-6">
      {/* Top Banner */}
      <div className="bg-white rounded-3xl border border-slate-200/90 p-5 sm:p-6 shadow-xs flex flex-col sm:flex-row sm:items-center justify-between gap-4">
        <div>
          <h3 className="text-sm font-bold text-slate-900 flex items-center gap-2">
            <Zap className="w-4 h-4 text-ui-action shrink-0" />
            <span>Autonomous Operational Modes</span>
          </h3>
          <p className="text-xs text-slate-500 mt-0.5">
            Control the degree of autonomy given to the AI across your customer communication channels.
          </p>
        </div>

        <div className="flex items-center gap-2">
          <span className="text-xs text-slate-400">Current Mode:</span>
          <span className="text-xs font-bold px-3 py-1 rounded-xl bg-ui-action text-ui-on-action capitalize">
            {currentMode.replace('_', ' ')}
          </span>
        </div>
      </div>

      {/* Mode Selection Cards */}
      <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
        {MODES.map((mode) => {
          const isSelected = currentMode === mode.id;
          const Icon = mode.icon;

          return (
            <button
              key={mode.id}
              type="button"
              aria-pressed={isSelected}
              onClick={() => onChangeMode(mode.id)}
              style={isSelected ? {
                backgroundColor: 'color-mix(in srgb, var(--primary-color, var(--color-action-primary)) 14%, var(--color-surface-card))',
                borderColor: 'var(--primary-color, var(--color-action-primary))',
              } : undefined}
              className={`w-full p-5 rounded-3xl border text-left cursor-pointer transition-all focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ui-border-focus focus-visible:ring-offset-2 flex flex-col justify-between space-y-4 shadow-2xs ${
                isSelected
                  ? 'border-2 border-ui-action bg-ui-card'
                  : 'border-ui-border-strong bg-ui-card hover:bg-ui-sunken'
              }`}
            >
              <div className="space-y-3">
                <div className="flex items-center justify-between">
                  <div className="flex items-center gap-2.5">
                    <div
                      className={`w-9 h-9 rounded-2xl flex items-center justify-center shrink-0 ${
                        isSelected
                          ? 'bg-ui-action text-ui-on-action'
                          : 'bg-slate-100 text-slate-700'
                      }`}
                    >
                      <Icon className="w-4 h-4" />
                    </div>
                    <div>
                      <h4 className="text-xs font-bold text-slate-900">
                        {mode.title}
                      </h4>
                      <span
                        className={`text-[10px] font-semibold px-2 py-0.5 rounded-md border mt-0.5 inline-block ${mode.badgeColor}`}
                      >
                        {mode.badge}
                      </span>
                    </div>
                  </div>

                  <div
                    className={`w-5 h-5 rounded-full border flex items-center justify-center ${
                      isSelected
                        ? 'border-ui-action bg-ui-action text-ui-on-action'
                        : 'border-slate-300 bg-white'
                    }`}
                  >
                    {isSelected && <CheckCircle2 className="w-3.5 h-3.5" />}
                  </div>
                </div>

                <p className="text-xs text-slate-600 leading-relaxed">
                  {mode.description}
                </p>

                <div className="p-3 rounded-2xl bg-slate-50 border border-slate-200/70 text-xs">
                  <span className="text-[10px] uppercase font-bold text-slate-400 block mb-1">
                    Ideal Scenario
                  </span>
                  <p className="text-[11px] text-slate-700">{mode.bestFor}</p>
                </div>
              </div>

              {/* Bullet implications */}
              <div className="pt-3 border-t border-slate-100 space-y-1.5">
                {mode.implications.map((imp, idx) => (
                  <div
                    key={idx}
                    className="flex items-center gap-2 text-[11px] text-slate-500"
                  >
                    <span className="w-1.5 h-1.5 rounded-full bg-slate-300 shrink-0" />
                    <span>{imp}</span>
                  </div>
                ))}
              </div>
            </button>
          );
        })}
      </div>

      {/* Conditional Configuration for Restricted Automatic Mode */}
      {currentMode === 'restricted_automatic' && (
        <div className="bg-white rounded-3xl border border-ui-border-default p-5 sm:p-6 shadow-xs space-y-4">
          <div>
            <h4 className="text-xs font-bold text-slate-900 flex items-center gap-2">
              <ShieldCheck className="w-4 h-4 text-ui-action" />
              <span>Restricted Mode Permissions</span>
            </h4>
            <p className="text-[11px] text-slate-500 mt-0.5">
              Restricted mode permits tenant-enabled read tools and write tools listed in the primary agent's restrictedWriteTools runtime setting. Configure that tenant-owned setting under Agents. Any tool configured to require approval is audited and handed to staff without execution; approval and resume are not yet available.
            </p>
          </div>
        </div>
      )}
    </div>
  );
};
