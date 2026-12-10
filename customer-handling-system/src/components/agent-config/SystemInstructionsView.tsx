import React, { useState } from 'react';
import { SystemInstructionsConfig } from '../../types/agentConfig';
import {
  FileCode,
  Shield,
  Layers,
  HelpCircle,
  CheckCircle2,
  AlertTriangle,
  Code,
  Plus,
  X,
  Eye,
} from 'lucide-react';

const compactGuidancePreview = (value: string) => {
  const seen = new Set<string>();
  return value.split(/\r?\n/).map((line) => line.trim().replace(/\s+/g, ' ').replace(/^(?:[-*•]\s+|\d+[.)]\s+)/u, ''))
    .filter((line) => {
      const key = line.toLocaleLowerCase();
      if (!line || seen.has(key)) return false;
      seen.add(key);
      return true;
    }).join(' ');
};

interface SystemInstructionsViewProps {
  config: SystemInstructionsConfig;
  onChange: (updated: SystemInstructionsConfig) => void;
}

export const SystemInstructionsView: React.FC<SystemInstructionsViewProps> = ({
  config,
  onChange,
}) => {
  const [newSupportedTopic, setNewSupportedTopic] = useState('');
  const [newProhibitedTopic, setNewProhibitedTopic] = useState('');
  const [showPromptPreview, setShowPromptPreview] = useState(false);

  const handleFieldChange = (field: keyof SystemInstructionsConfig, value: any) => {
    onChange({
      ...config,
      [field]: value,
    });
  };

  const handleAddSupportedTopic = (e: React.FormEvent) => {
    e.preventDefault();
    if (!newSupportedTopic.trim()) return;
    onChange({
      ...config,
      supportedTopics: Array.from(new Set([...config.supportedTopics, newSupportedTopic.trim()])),
    });
    setNewSupportedTopic('');
  };

  const handleRemoveSupportedTopic = (topic: string) => {
    onChange({
      ...config,
      supportedTopics: config.supportedTopics.filter((t) => t !== topic),
    });
  };

  const handleAddProhibitedTopic = (e: React.FormEvent) => {
    e.preventDefault();
    if (!newProhibitedTopic.trim()) return;
    onChange({
      ...config,
      prohibitedTopics: Array.from(new Set([...config.prohibitedTopics, newProhibitedTopic.trim()])),
    });
    setNewProhibitedTopic('');
  };

  const handleRemoveProhibitedTopic = (topic: string) => {
    onChange({
      ...config,
      prohibitedTopics: config.prohibitedTopics.filter((t) => t !== topic),
    });
  };

  // Show only this page's saved-config inputs; the actual prompt is compiled server-side.
  const compiledPrompt = [
    ['Objective', config.primaryObjective],
    ['Business', config.businessDescription],
    ['Communication', compactGuidancePreview(config.communicationGuidelines)],
    ['Supported topics', config.supportedTopics.join(', ')],
    ['Restricted topics', config.prohibitedTopics.join(', ')],
    ['Missing information', config.missingInfoStrategy],
    ['Ambiguous requests', config.ambiguousQuestionsStrategy],
    ['Clarifying questions', config.askClarifyingQuestions ? `allowed, up to ${config.maxClarificationAttempts} attempts` : 'disabled'],
    ['Safety rules', config.customSafetyRules],
    ['Mandatory disclaimers', config.mandatoryDisclaimers],
    ['Evidence grounding', config.evidenceGroundingGuidance],
    ['Untrusted content boundary', config.untrustedContentGuidance],
    ['Answering guidance', config.answeringGuidance],
    ['Privacy', config.privacyGuidance],
    ['Banglish reply policy', config.banglishReplyStyle],
    ['Language style guidance', config.languageStyleGuidance],
  ].filter(([, value]) => Boolean(value)).map(([label, value]) => `${label}: ${value}`).join('\n');
  const compiledPlannerPrompt = [
    ['Role', config.plannerRoleGuidance],
    ['Task selection', config.plannerTaskSelectionGuidance],
    ['Required task inputs', config.plannerRequiredInputsGuidance],
    ['Trust boundary', config.plannerTrustBoundaryGuidance],
    ['Evidence', config.plannerEvidenceGuidance],
    ['Dependencies', config.plannerDependencyGuidance],
    ['Write authorization', config.plannerWriteAuthorizationGuidance],
    ['Continuation', config.plannerContinuationGuidance],
    ['Missing information', config.plannerMissingInfoGuidance],
    ['Handover', config.plannerHandoverGuidance],
    ['Output', config.plannerOutputGuidance],
    ['Knowledge search policy', config.whenToSearchKnowledge],
  ].filter(([, value]) => Boolean(value)).map(([label, value]) => `${label}: ${value}`).join('\n');

  return (
    <div className="space-y-6">
      {/* Top Header with Compiled Prompt Button */}
      <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-3 bg-white p-5 sm:p-6 rounded-3xl border border-slate-200/90 shadow-xs">
        <div>
          <h3 className="text-sm font-bold text-slate-900 flex items-center gap-2">
            <FileCode className="w-4 h-4 text-indigo-600 shrink-0" />
            <span>Structured Instruction Builder</span>
          </h3>
          <p className="text-xs text-slate-500 mt-0.5">
            Shared commerce behavior is inherited from Platform Console. Set this tenant’s business details, communication preferences, and customer-handling policies here.
          </p>
        </div>

        <button
          type="button"
          onClick={() => setShowPromptPreview(true)}
          className="px-3.5 py-2 bg-slate-100 hover:bg-slate-200 text-slate-800 text-xs font-semibold rounded-xl flex items-center gap-2 transition-colors shrink-0"
        >
          <Code className="w-3.5 h-3.5" />
            <span>Inspect Instruction Fields</span>
        </button>
      </div>

      <div className="bg-white rounded-3xl border border-indigo-200/80 p-5 sm:p-6 shadow-xs space-y-4">
        <div>
          <h3 className="text-xs font-semibold text-slate-900">Tenant-specific workflow rules</h3>
          <p className="text-xs text-slate-500 mt-1">These are tenant-owned settings for workflows that use task planning. They do not replace the shared instructions maintained by your platform administrator.</p>
        </div>
        <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
          {([
            ['plannerRoleGuidance', 'Planner Role', 'What the Planner does and whether it writes customer replies.'],
            ['plannerTaskSelectionGuidance', 'Task Selection', 'How it chooses the minimum needed registered tasks.'],
            ['plannerRequiredInputsGuidance', 'Required Task Inputs', 'How it fills each selected specialist’s required input fields from the request, recent context, and verified outputs.'],
            ['plannerTrustBoundaryGuidance', 'Trust Boundary', 'How it treats customer content and specialist results.'],
            ['plannerEvidenceGuidance', 'Evidence & Unknowns', 'How it uses verified values and reports missing information.'],
            ['plannerDependencyGuidance', 'Task Dependencies', 'How it passes outputs between tasks and orders work.'],
            ['plannerWriteAuthorizationGuidance', 'Write Authorization', 'When a state-changing task may be proposed.'],
            ['plannerContinuationGuidance', 'Continuation', 'How it handles completed work in later planning passes.'],
            ['plannerMissingInfoGuidance', 'Missing Write Inputs', 'What it should do when a proposed write lacks required fields.'],
            ['plannerHandoverGuidance', 'Handover', 'How the Planner applies active tenant handover rules.'],
            ['plannerOutputGuidance', 'Output', 'Additional instruction for producing the structured plan.'],
          ] as const).map(([field, label, description]) => (
            <div key={field}>
              <label className="block text-xs font-medium text-slate-700 mb-1.5">{label}</label>
              <p className="text-[11px] text-slate-500 mb-1.5">{description}</p>
              <textarea
                rows={2}
                value={config[field] ?? ''}
                onChange={(e) => handleFieldChange(field, e.target.value)}
                className="w-full resize-y rounded-xl border border-slate-200 bg-slate-50 px-3 py-2 text-xs leading-relaxed text-slate-900 focus:outline-none focus:ring-2 focus:ring-indigo-600"
              />
            </div>
          ))}
          <div>
            <label className="block text-xs font-medium text-slate-700 mb-1.5">Knowledge Search Policy</label>
            <p className="text-[11px] text-slate-500 mb-1.5">Controls when the Planner selects the business knowledge specialist.</p>
            <select
              value={config.whenToSearchKnowledge ?? 'on_query_intent'}
              onChange={(e) => handleFieldChange('whenToSearchKnowledge', e.target.value)}
              className="w-full rounded-xl border border-slate-200 bg-slate-50 px-3 py-2 text-xs text-slate-900 focus:outline-none focus:ring-2 focus:ring-indigo-600"
            >
              <option value="on_query_intent">When policy or business knowledge is needed</option>
              <option value="every_message">For every customer message</option>
              <option value="never">Never search automatically</option>
            </select>
          </div>
        </div>
      </div>

      {/* Primary Objective & Business Description */}
      <div className="bg-white rounded-3xl border border-slate-200/90 p-5 sm:p-6 shadow-xs space-y-4">
        <div>
          <label className="block text-xs font-semibold text-slate-900 mb-1.5">
            Primary Agent Objective / Mission *
          </label>
          <textarea
            rows={2}
            value={config.primaryObjective}
            onChange={(e) => handleFieldChange('primaryObjective', e.target.value)}
            className="w-full px-3.5 py-2.5 text-xs bg-slate-50 border border-slate-200 rounded-xl focus:outline-none focus:ring-2 focus:ring-slate-900 text-slate-900 resize-none font-sans"
            placeholder="What is the agent's main goal in customer conversations?"
          />
        </div>

        <div>
          <label className="block text-xs font-semibold text-slate-900 mb-1.5">
            Business & Product Line Summary *
          </label>
          <textarea
            rows={2}
            value={config.businessDescription}
            onChange={(e) => handleFieldChange('businessDescription', e.target.value)}
            className="w-full px-3.5 py-2.5 text-xs bg-slate-50 border border-slate-200 rounded-xl focus:outline-none focus:ring-2 focus:ring-slate-900 text-slate-900 resize-none font-sans"
            placeholder="Briefly describe your company, products, and core services for the model..."
          />
        </div>
      </div>

      <div className="bg-white rounded-3xl border border-slate-200/90 p-5 sm:p-6 shadow-xs space-y-4">
        <div>
          <h3 className="text-xs font-semibold text-slate-900">Primary Response Rules</h3>
          <p className="text-xs text-slate-500 mt-1">These fields are saved with this instruction set and compiled directly into the primary response agent’s system message.</p>
        </div>
        <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
          {([
            ['evidenceGroundingGuidance', 'Evidence Grounding', 'How the agent should use verified business information and confirm actions.'],
            ['untrustedContentGuidance', 'Customer Content Boundary', 'How the agent should treat customer messages, attachments, and retrieved material.'],
            ['answeringGuidance', 'Answering & Clarity', 'Guidance for direct answers, multi-part requests, and missing information.'],
            ['privacyGuidance', 'Privacy & Internal Settings', 'What the agent must keep private in customer-facing replies.'],
          ] as const).map(([field, label, description]) => (
            <div key={field}>
              <label className="block text-xs font-medium text-slate-700 mb-1.5">{label}</label>
              <p className="text-[11px] text-slate-500 mb-1.5">{description}</p>
              <textarea
                rows={3}
                value={config[field] ?? ''}
                onChange={(e) => handleFieldChange(field, e.target.value)}
                className="w-full resize-y rounded-xl border border-slate-200 bg-slate-50 px-3 py-2 text-xs leading-relaxed text-slate-900 focus:outline-none focus:ring-2 focus:ring-slate-900"
              />
            </div>
          ))}
        </div>
      </div>

      <div className="bg-white rounded-3xl border border-slate-200/90 p-5 sm:p-6 shadow-xs space-y-3">
        <div>
          <label className="block text-xs font-semibold text-slate-900 mb-1.5">
            Additional Communication Guidelines
          </label>
          <p className="text-xs text-slate-500">
            Add extra guidance for how the agent should communicate with customers. The prompt compiler removes blank lines, repeated lines, and list markers while preserving the instruction text.
          </p>
          <p className="mt-1 text-[11px] text-slate-400">Compiled length: {compactGuidancePreview(config.communicationGuidelines).length} characters</p>
        </div>
        <textarea
          rows={4}
          value={config.communicationGuidelines}
          onChange={(e) => handleFieldChange('communicationGuidelines', e.target.value)}
          className="w-full resize-y rounded-xl border border-slate-200 bg-slate-50 px-3.5 py-2.5 text-xs leading-relaxed text-slate-900 focus:outline-none focus:ring-2 focus:ring-slate-900"
          placeholder="Add additional instructions for customer communication..."
        />
      </div>

      <div className="bg-white rounded-3xl border border-slate-200/90 p-5 sm:p-6 shadow-xs space-y-4">
        <div>
          <h3 className="text-xs font-semibold text-slate-900">Language & Code-Switching Rules</h3>
          <p className="text-xs text-slate-500 mt-1">These saved fields are compiled into the primary response prompt for each customer turn.</p>
        </div>
        <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
          <div>
            <label className="block text-xs font-medium text-slate-700 mb-1.5">Banglish Reply Policy</label>
            <select
              value={config.banglishReplyStyle ?? 'match_input'}
              onChange={(e) => handleFieldChange('banglishReplyStyle', e.target.value)}
              className="w-full px-3 py-2 text-xs bg-slate-50 border border-slate-200 rounded-xl focus:outline-none focus:ring-2 focus:ring-slate-900 text-slate-900"
            >
              <option value="match_input">Match the customer's Banglish style</option>
              <option value="bangla_script">Reply in natural Bangla script</option>
              <option value="english">Reply in English</option>
            </select>
          </div>
          <div>
            <label className="block text-xs font-medium text-slate-700 mb-1.5">Language Style Guidance</label>
            <textarea
              rows={2}
              value={config.languageStyleGuidance ?? ''}
              onChange={(e) => handleFieldChange('languageStyleGuidance', e.target.value)}
              placeholder="Optional guidance for natural wording, dialect, and code-switching"
              className="w-full resize-y rounded-xl border border-slate-200 bg-slate-50 px-3 py-2 text-xs leading-relaxed text-slate-900 focus:outline-none focus:ring-2 focus:ring-slate-900"
            />
          </div>
        </div>
      </div>

      <div className="bg-white rounded-3xl border border-slate-200/90 p-5 sm:p-6 shadow-xs space-y-3">
        <div>
          <label className="block text-xs font-semibold text-slate-900 mb-1.5">
            Temporary Reply When AI Cannot Respond
          </label>
          <p className="text-xs text-slate-500">
            Used only after the assistant exhausts its response attempts. The reply follows the current conversation language when it can be identified.
          </p>
        </div>
        <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
          <div>
            <label className="block text-xs font-medium text-slate-700 mb-1.5">English</label>
            <textarea
              rows={2}
              value={config.failureResponseEnglish ?? 'Checking, please wait a while.'}
              onChange={(e) => handleFieldChange('failureResponseEnglish', e.target.value)}
              className="w-full resize-y rounded-xl border border-slate-200 bg-slate-50 px-3.5 py-2.5 text-xs leading-relaxed text-slate-900 focus:outline-none focus:ring-2 focus:ring-slate-900"
              placeholder="Checking, please wait a while."
            />
          </div>
          <div>
            <label className="block text-xs font-medium text-slate-700 mb-1.5">Bangla</label>
            <textarea
              rows={2}
              value={config.failureResponseBangla ?? 'যাচাই করছি, অনুগ্রহ করে একটু অপেক্ষা করুন।'}
              onChange={(e) => handleFieldChange('failureResponseBangla', e.target.value)}
              className="w-full resize-y rounded-xl border border-slate-200 bg-slate-50 px-3.5 py-2.5 text-xs leading-relaxed text-slate-900 focus:outline-none focus:ring-2 focus:ring-slate-900"
              placeholder="যাচাই করছি, অনুগ্রহ করে একটু অপেক্ষা করুন।"
            />
          </div>
        </div>
      </div>

      {/* Supported vs Prohibited Scope */}
      <div className="grid grid-cols-1 md:grid-cols-2 gap-5">
        {/* Supported Topics */}
        <div className="bg-white rounded-3xl border border-slate-200/90 p-5 shadow-xs space-y-3">
          <div className="flex items-center justify-between">
            <span className="text-xs font-bold text-slate-900 flex items-center gap-1.5">
              <CheckCircle2 className="w-4 h-4 text-emerald-600" />
              Supported Topics
            </span>
            <span className="text-[11px] text-slate-400 font-mono">
              {config.supportedTopics.length} approved
            </span>
          </div>

          <form onSubmit={handleAddSupportedTopic} className="flex gap-2">
            <input
              type="text"
              value={newSupportedTopic}
              onChange={(e) => setNewSupportedTopic(e.target.value)}
              placeholder="Add allowed subject (e.g. Delivery fees)..."
              className="flex-1 px-3 py-1.5 text-xs bg-slate-50 border border-slate-200 rounded-xl focus:outline-none focus:ring-2 focus:ring-slate-900 text-slate-900"
            />
            <button
              type="submit"
              className="px-3 py-1.5 bg-slate-900 text-white rounded-xl text-xs font-semibold hover:bg-slate-800"
            >
              Add
            </button>
          </form>

          <div className="space-y-1.5 max-h-48 overflow-y-auto pr-1">
            {config.supportedTopics.map((topic) => (
              <div
                key={topic}
                className="p-2 rounded-xl bg-slate-50 border border-slate-200/70 text-xs flex items-center justify-between text-slate-800"
              >
                <span className="line-clamp-1">{topic}</span>
                <button
                  type="button"
                  onClick={() => handleRemoveSupportedTopic(topic)}
                  className="text-slate-400 hover:text-slate-700 ml-2 shrink-0"
                >
                  <X className="w-3.5 h-3.5" />
                </button>
              </div>
            ))}
          </div>
        </div>

        {/* Prohibited Topics */}
        <div className="bg-white rounded-3xl border border-slate-200/90 p-5 shadow-xs space-y-3">
          <div className="flex items-center justify-between">
            <span className="text-xs font-bold text-slate-900 flex items-center gap-1.5">
              <AlertTriangle className="w-4 h-4 text-rose-600" />
              Prohibited & Off-Limit Topics
            </span>
            <span className="text-[11px] text-slate-400 font-mono">
              {config.prohibitedTopics.length} restricted
            </span>
          </div>

          <form onSubmit={handleAddProhibitedTopic} className="flex gap-2">
            <input
              type="text"
              value={newProhibitedTopic}
              onChange={(e) => setNewProhibitedTopic(e.target.value)}
              placeholder="Add prohibited subject (e.g. Political debates)..."
              className="flex-1 px-3 py-1.5 text-xs bg-slate-50 border border-slate-200 rounded-xl focus:outline-none focus:ring-2 focus:ring-slate-900 text-slate-900"
            />
            <button
              type="submit"
              className="px-3 py-1.5 bg-rose-600 text-white rounded-xl text-xs font-semibold hover:bg-rose-700"
            >
              Add
            </button>
          </form>

          <div className="space-y-1.5 max-h-48 overflow-y-auto pr-1">
            {config.prohibitedTopics.map((topic) => (
              <div
                key={topic}
                className="p-2 rounded-xl bg-rose-50/50 border border-rose-200/60 text-xs flex items-center justify-between text-rose-900"
              >
                <span className="line-clamp-1">{topic}</span>
                <button
                  type="button"
                  onClick={() => handleRemoveProhibitedTopic(topic)}
                  className="text-rose-400 hover:text-rose-700 ml-2 shrink-0"
                >
                  <X className="w-3.5 h-3.5" />
                </button>
              </div>
            ))}
          </div>
        </div>
      </div>

      {/* Decision Rules: Missing Info & Ambiguity */}
      <div className="bg-white rounded-3xl border border-slate-200/90 p-5 sm:p-6 shadow-xs space-y-5">
        <div>
          <h3 className="text-sm font-bold text-slate-900">
            Uncertainty & Decision Protocols
          </h3>
          <p className="text-xs text-slate-500 mt-0.5">
            Prescribe strict behavior for when the AI is unsure, preventing fabricated answers.
          </p>
        </div>

        <div className="grid grid-cols-1 md:grid-cols-2 gap-5">
          <div>
            <label className="block text-xs font-medium text-slate-700 mb-2">
              When Requested Information is Missing
            </label>
            <div className="space-y-2">
              {[
                {
                  id: 'honest_admission',
                  label: 'Honest Admission (Recommended)',
                  desc: 'Admit lack of information and offer to notify human staff',
                },
                {
                  id: 'clarify',
                  label: 'Attempt Clarification',
                  desc: 'Ask user if they mean a related known item or category',
                },
                {
                  id: 'escalate_immediately',
                  label: 'Escalate Immediately',
                  desc: 'Immediately transfer conversation to live agent queue',
                },
              ].map((opt) => (
                <label
                  key={opt.id}
                  onClick={() => handleFieldChange('missingInfoStrategy', opt.id)}
                  className={`p-3 rounded-xl border flex items-center gap-3 cursor-pointer transition-colors ${
                    config.missingInfoStrategy === opt.id
                      ? 'bg-slate-900 text-white border-slate-900'
                      : 'bg-slate-50 border-slate-200 text-slate-700 hover:bg-slate-100'
                  }`}
                >
                  <input
                    type="radio"
                    name="missingInfoStrategy"
                    checked={config.missingInfoStrategy === opt.id}
                    onChange={() => {}}
                    className="text-slate-900 focus:ring-0"
                  />
                  <div>
                    <span className="text-xs font-semibold block">{opt.label}</span>
                    <span
                      className={`text-[10px] ${
                        config.missingInfoStrategy === opt.id
                          ? 'text-slate-300'
                          : 'text-slate-400'
                      }`}
                    >
                      {opt.desc}
                    </span>
                  </div>
                </label>
              ))}
            </div>
          </div>

          <div>
            <label className="block text-xs font-medium text-slate-700 mb-2">
              When Customer Question is Ambiguous
            </label>
            <div className="space-y-2">
              {[
                {
                  id: 'ask_options',
                  label: 'Offer 2-3 Specific Options',
                  desc: 'Prompt: "Did you mean delivery charges or exchange policy?"',
                },
                {
                  id: 'best_guess',
                  label: 'Most Likely Intent with Caveat',
                  desc: 'Provide answer for most common match with qualification',
                },
                {
                  id: 'handover',
                  label: 'Human Handover',
                  desc: 'Alert staff to disambiguate the thread',
                },
              ].map((opt) => (
                <label
                  key={opt.id}
                  onClick={() => handleFieldChange('ambiguousQuestionsStrategy', opt.id)}
                  className={`p-3 rounded-xl border flex items-center gap-3 cursor-pointer transition-colors ${
                    config.ambiguousQuestionsStrategy === opt.id
                      ? 'bg-slate-900 text-white border-slate-900'
                      : 'bg-slate-50 border-slate-200 text-slate-700 hover:bg-slate-100'
                  }`}
                >
                  <input
                    type="radio"
                    name="ambiguousQuestionsStrategy"
                    checked={config.ambiguousQuestionsStrategy === opt.id}
                    onChange={() => {}}
                    className="text-slate-900 focus:ring-0"
                  />
                  <div>
                    <span className="text-xs font-semibold block">{opt.label}</span>
                    <span
                      className={`text-[10px] ${
                        config.ambiguousQuestionsStrategy === opt.id
                          ? 'text-slate-300'
                          : 'text-slate-400'
                      }`}
                    >
                      {opt.desc}
                    </span>
                  </div>
                </label>
              ))}
            </div>
          </div>
        </div>

        {/* Clarifying Questions & Limits */}
        <div className="p-4 rounded-2xl bg-slate-50 border border-slate-200/80 flex flex-col sm:flex-row sm:items-center justify-between gap-3">
          <div>
            <span className="text-xs font-bold text-slate-900 block">
              Clarification Limit Guardrail
            </span>
            <span className="text-[11px] text-slate-500">
              Prevent endless interrogation loops by capping clarification attempts before escalating.
            </span>
          </div>

          <div className="flex items-center gap-3">
            <label className="text-xs font-medium text-slate-600">Max Attempts:</label>
            <select
              value={config.maxClarificationAttempts}
              onChange={(e) => handleFieldChange('maxClarificationAttempts', Number(e.target.value))}
              className="px-3 py-1.5 text-xs bg-white border border-slate-200 rounded-xl font-bold text-slate-900"
            >
              <option value={1}>1 Attempt</option>
              <option value={2}>2 Attempts</option>
              <option value={3}>3 Attempts</option>
            </select>
          </div>
        </div>
      </div>

      {/* Compiled Prompt Modal */}
      {showPromptPreview && (
        <div className="fixed inset-0 z-50 flex items-center justify-center p-4">
          <div
            className="fixed inset-0 bg-slate-900/40 backdrop-blur-xs"
            onClick={() => setShowPromptPreview(false)}
          />
          <div className="relative w-full max-w-2xl bg-white rounded-3xl shadow-2xl border border-slate-100 p-6 z-10 space-y-4 max-h-[85vh] flex flex-col">
            <div className="flex items-center justify-between pb-3 border-b border-slate-100 shrink-0">
              <h3 className="text-sm font-bold text-slate-900 flex items-center gap-2">
                <Code className="w-4 h-4 text-indigo-600" />
                Instruction Fields (Preview)
              </h3>
              <button
                type="button"
                onClick={() => setShowPromptPreview(false)}
                className="p-1 rounded-lg text-slate-400 hover:text-slate-700"
              >
                <X className="w-4 h-4" />
              </button>
            </div>

            <p className="text-xs text-slate-500 shrink-0">
              This preview lists fields from this page only. The backend compiles them with identity, brand, behavior, response rules, and turn state when generating each reply.
            </p>

            <pre className="flex-1 overflow-y-auto p-4 rounded-2xl bg-slate-900 text-slate-100 font-mono text-[11px] leading-relaxed whitespace-pre-wrap select-all border border-slate-800">
              {'=== PRIMARY RESPONSE FIELDS ===\n'}{compiledPrompt}{'\n\n=== PLANNER FIELDS ===\n'}{compiledPlannerPrompt}
            </pre>

            <div className="flex justify-end pt-2 shrink-0">
              <button
                type="button"
                onClick={() => setShowPromptPreview(false)}
                className="px-4 py-2 bg-slate-100 hover:bg-slate-200 text-slate-700 text-xs font-semibold rounded-xl"
              >
                Close Preview
              </button>
            </div>
          </div>
        </div>
      )}
    </div>
  );
};
