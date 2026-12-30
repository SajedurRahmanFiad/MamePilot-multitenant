import React from 'react';
import { AgentIdentityConfig } from '../../types/agentConfig';
import {
  User,
  Languages,
  Smile,
} from 'lucide-react';

interface IdentityPersonalityViewProps {
  config: AgentIdentityConfig;
  onChange: (updated: AgentIdentityConfig) => void;
}

const TONES: { id: AgentIdentityConfig['tone']; label: string; desc: string }[] = [
  {
    id: 'friendly',
    label: 'Friendly & Helpful',
    desc: 'Warm, approachable, and respectful',
  },
  {
    id: 'professional',
    label: 'Professional & Polished',
    desc: 'Clean corporate standard with polite clarity',
  },
  {
    id: 'formal',
    label: 'Formal & Traditional',
    desc: 'Structured, respectful honorifics',
  },
  {
    id: 'casual',
    label: 'Casual & Modern',
    desc: 'Direct, modern, conversational vibe',
  },
  {
    id: 'enthusiastic',
    label: 'Enthusiastic & High-Energy',
    desc: 'Dynamic, promotional, customer-delight oriented',
  },
];

const EMOJI_OPTIONS: { id: AgentIdentityConfig['emojiUsage']; label: string; desc: string; preview: string }[] = [
  { id: 'none', label: 'No Emojis', desc: 'Strict text only without any icons', preview: 'Text only' },
  { id: 'minimal', label: 'Minimal (Recommended)', desc: '1-2 emojis per conversation for warmth', preview: 'Rare' },
  { id: 'moderate', label: 'Moderate', desc: 'Friendly touch with occasional accents', preview: 'Sometimes' },
  { id: 'expressive', label: 'Expressive', desc: 'Vibrant and expressive engagement', preview: 'Often' },
];

export const IdentityPersonalityView: React.FC<IdentityPersonalityViewProps> = ({
  config,
  onChange,
}) => {
  const handleTextChange = (field: keyof AgentIdentityConfig, value: any) => {
    onChange({
      ...config,
      [field]: value,
    });
  };

  const handleLanguageToggle = (lang: 'Bangla' | 'English' | 'Banglish') => {
    let updated = [...config.supportedLanguages];
    if (updated.includes(lang)) {
      if (updated.length > 1) {
        updated = updated.filter((l) => l !== lang);
      }
    } else {
      updated.push(lang);
    }
    onChange({
      ...config,
      supportedLanguages: updated,
      primaryLanguage: updated.includes(config.primaryLanguage) ? config.primaryLanguage : updated[0],
    });
  };

  return (
    <div className="space-y-6">
      {/* Basic Agent Profile */}
      <div className="bg-white rounded-3xl border border-slate-200/90 p-5 sm:p-6 shadow-xs space-y-5">
        <div>
          <h3 className="text-sm font-bold text-slate-900 flex items-center gap-2">
            <User className="w-4 h-4 text-ui-action shrink-0" />
            <span>Agent Identity & Brand Baseline</span>
          </h3>
          <p className="text-xs text-slate-500 mt-0.5">
            Define how your agent introduces itself and identifies your business across WhatsApp and Messenger.
          </p>
        </div>

        <div>
          <div>
            <label className="block text-xs font-medium text-slate-700 mb-1.5">
              Agent Persona / Display Name *
            </label>
            <input
              type="text"
              value={config.agentName}
              onChange={(e) => handleTextChange('agentName', e.target.value)}
              placeholder="e.g. Aria, Zara, Nexura Assistant"
              className="w-full px-3.5 py-2.5 text-xs bg-slate-50 border border-slate-200 rounded-xl focus:outline-none focus:ring-2 focus:ring-slate-900 text-slate-900"
            />
          </div>
        </div>
      </div>

      {/* Language Preferences */}
      <div className="bg-white rounded-3xl border border-slate-200/90 p-5 sm:p-6 shadow-xs space-y-5">
        <div>
          <h3 className="text-sm font-bold text-slate-900 flex items-center gap-2">
            <Languages className="w-4 h-4 text-emerald-600 shrink-0" />
            <span>Multi-Language & Dialect Configuration</span>
          </h3>
          <p className="text-xs text-slate-500 mt-0.5">
            Select the languages your AI supports for South Asian and global customers.
          </p>
        </div>

        <div className="space-y-4">
          <div>
            <label className="block text-xs font-medium text-slate-700 mb-2">
              Supported Customer Languages (Select all that apply)
            </label>
            <div className="grid grid-cols-1 sm:grid-cols-3 gap-3">
              {(['Bangla', 'English', 'Banglish'] as const).map((lang) => {
                const isChecked = config.supportedLanguages.includes(lang);
                return (
                  <label
                    key={lang}
                    onClick={() => handleLanguageToggle(lang)}
                    className={`p-3.5 rounded-2xl border cursor-pointer transition-all flex items-start gap-3 ${
                      isChecked
                        ? 'bg-ui-action text-ui-on-action border-ui-action shadow-xs'
                        : 'bg-slate-50 border-slate-200 text-slate-700 hover:bg-slate-100'
                    }`}
                  >
                    <input
                      type="checkbox"
                      checked={isChecked}
                      onChange={() => {}}
                      className="mt-0.5 rounded accent-ui-action focus:ring-0"
                    />
                    <div>
                      <div className="text-xs font-bold">{lang}</div>
                      <div
                        className={`text-[11px] mt-0.5 ${
                          isChecked ? 'text-slate-300' : 'text-slate-400'
                        }`}
                      >
                        {lang === 'Bangla' && 'বাংলা লিপি ও প্রাতিষ্ঠানিক বার্তা'}
                        {lang === 'English' && 'Global English customer queries'}
                        {lang === 'Banglish' && 'Romanized Bangla (e.g. koto taka?)'}
                      </div>
                    </div>
                  </label>
                );
              })}
            </div>
          </div>

          <fieldset className="w-full sm:w-1/2">
            <legend className="mb-1.5 text-xs font-medium text-slate-700">Primary language fallback</legend>
            <div className="flex flex-wrap gap-2">
              {config.supportedLanguages.map((language) => (
                <button
                  key={language}
                  type="button"
                  aria-pressed={config.primaryLanguage === language}
                  onClick={() => handleTextChange('primaryLanguage', language)}
                  className={`rounded-xl border px-3 py-2 text-xs font-medium transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ui-border-focus focus-visible:ring-offset-2 ${config.primaryLanguage === language ? 'border-ui-action bg-ui-action text-ui-on-action' : 'border-slate-200 bg-slate-50 text-slate-700 hover:bg-slate-100'}`}
                >
                  {language}
                </button>
              ))}
            </div>
          </fieldset>

        </div>
      </div>

      {/* Tone of Voice */}
      <div className="bg-white rounded-3xl border border-slate-200/90 p-5 sm:p-6 shadow-xs space-y-5">
        <div>
          <h3 className="text-sm font-bold text-slate-900 flex items-center gap-2">
            <Smile className="w-4 h-4 text-amber-600 shrink-0" />
            <span>Tone of Voice & Conversational Style</span>
          </h3>
          <p className="text-xs text-slate-500 mt-0.5">
            Calibrate the personality of your AI to match your retail brand identity.
          </p>
        </div>

        <div className="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-3">
          {TONES.map((t) => {
            const isSelected = config.tone === t.id;
            return (
              <button
                key={t.id}
                type="button"
                aria-pressed={isSelected}
                onClick={() => handleTextChange('tone', t.id)}
                style={isSelected ? {
                  backgroundColor: 'color-mix(in srgb, var(--primary-color, var(--color-action-primary)) 14%, var(--color-surface-card))',
                  borderColor: 'var(--primary-color, var(--color-action-primary))',
                } : undefined}
                className={`w-full p-4 rounded-2xl border text-left cursor-pointer transition-all focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ui-border-focus focus-visible:ring-offset-2 ${
                  isSelected
                    ? 'border-2 border-ui-action bg-ui-card'
                    : 'border-ui-border-strong bg-ui-card hover:bg-ui-sunken'
                }`}
              >
                <span className="flex items-center justify-between">
                  <span className="text-xs font-bold text-ui-primary">{t.label}</span>
                  {isSelected && <span aria-hidden="true" className="w-2 h-2 rounded-full bg-ui-action" />}
                </span>
                <span className="mt-1 block text-[11px] text-ui-secondary">{t.desc}</span>
              </button>
            );
          })}
        </div>

        {/* Emoji and Length Preference */}
        <div className="grid grid-cols-1 md:grid-cols-2 gap-5 pt-3 border-t border-slate-100">
          <div>
            <label className="block text-xs font-medium text-slate-700 mb-2">
              Emoji Usage Calibration
            </label>
            <div className="space-y-2">
              {EMOJI_OPTIONS.map((eOpt) => (
                <label
                  key={eOpt.id}
                  onClick={() => handleTextChange('emojiUsage', eOpt.id)}
                  className={`p-2.5 rounded-xl border flex items-center justify-between cursor-pointer transition-colors ${
                    config.emojiUsage === eOpt.id
                      ? 'bg-ui-action text-ui-on-action border-ui-action'
                      : 'bg-slate-50 border-slate-200 text-slate-700 hover:bg-slate-100'
                  }`}
                >
                  <div className="flex items-center gap-2">
                    <input
                      type="radio"
                      name="emojiUsage"
                      checked={config.emojiUsage === eOpt.id}
                      onChange={() => {}}
                      className="accent-ui-action focus:ring-0"
                    />
                    <span className="text-xs font-semibold">{eOpt.label}</span>
                  </div>
                  <span className="text-xs">{eOpt.preview}</span>
                </label>
              ))}
            </div>
          </div>

          <div>
            <label className="block text-xs font-medium text-slate-700 mb-2">
              Message Length Preference
            </label>
            <div className="space-y-2">
              {[
                { id: 'concise', label: 'Concise & Direct', desc: '1-2 brief sentences, ideal for quick WhatsApp inquiries' },
                { id: 'balanced', label: 'Balanced (Standard)', desc: 'Clear answer with necessary context and polite closing' },
                { id: 'detailed', label: 'Detailed & Thorough', desc: 'Step-by-step instructions, terms, and thorough specs' },
              ].map((mOpt) => (
                <label
                  key={mOpt.id}
                  onClick={() => handleTextChange('messageLength', mOpt.id)}
                  className={`p-2.5 rounded-xl border flex items-center justify-between cursor-pointer transition-colors ${
                    config.messageLength === mOpt.id
                      ? 'bg-ui-action text-ui-on-action border-ui-action'
                      : 'bg-slate-50 border-slate-200 text-slate-700 hover:bg-slate-100'
                  }`}
                >
                  <div className="flex items-center gap-2">
                    <input
                      type="radio"
                      name="messageLength"
                      checked={config.messageLength === mOpt.id}
                      onChange={() => {}}
                      className="accent-ui-action focus:ring-0"
                    />
                    <div>
                      <span className="text-xs font-semibold block">{mOpt.label}</span>
                      <span
                        className={`text-[10px] ${
                          config.messageLength === mOpt.id
                            ? 'text-slate-300'
                            : 'text-slate-400'
                        }`}
                      >
                        {mOpt.desc}
                      </span>
                    </div>
                  </div>
                </label>
              ))}
            </div>
          </div>
        </div>
      </div>

      <section className="rounded-3xl border border-slate-200/90 bg-white p-5 shadow-xs sm:p-6">
        <div className="mb-4">
          <h3 className="flex items-center gap-2 text-sm font-bold text-slate-900">
            <Languages className="h-4 w-4 shrink-0 text-emerald-600" />
            <span>Language & code-switching</span>
          </h3>
          <p className="mt-1 text-xs text-slate-500">Set the reply language policy and any dialect guidance. The customer’s current message takes priority when it is clear.</p>
        </div>
        <fieldset className="space-y-2">
          <legend className="mb-2 text-xs font-medium text-slate-700">Banglish reply policy</legend>
          {([
            ['match_input', 'Match the customer’s Banglish'],
            ['bangla_script', 'Reply in Bangla script'],
            ['english', 'Reply in English'],
          ] as const).map(([value, label]) => (
            <button
              key={value}
              type="button"
              aria-pressed={config.banglishReplyStyle === value}
              onClick={() => handleTextChange('banglishReplyStyle', value)}
              className={`w-full rounded-xl border px-3 py-2 text-left text-xs font-medium transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ui-border-focus focus-visible:ring-offset-2 ${config.banglishReplyStyle === value ? 'border-ui-action bg-ui-action text-ui-on-action' : 'border-slate-200 bg-slate-50 text-slate-700 hover:bg-slate-100'}`}
            >
              {label}
            </button>
          ))}
        </fieldset>
        <label className="mt-4 block text-xs font-medium text-slate-700" htmlFor="language-style-guidance">Language style guidance</label>
        <textarea
          id="language-style-guidance"
          rows={3}
          maxLength={2000}
          value={config.languageStyleGuidance ?? ''}
          onChange={(event) => handleTextChange('languageStyleGuidance', event.target.value)}
          placeholder="Optional guidance for dialect, spelling, and natural code-switching."
          className="mt-1.5 w-full resize-y rounded-xl border border-slate-200 bg-slate-50 px-3 py-2 text-xs leading-relaxed text-slate-900 focus:outline-none focus:ring-2 focus:ring-slate-900"
        />
        <p className="mt-1 text-[11px] text-slate-500">{(config.languageStyleGuidance ?? '').length}/2000</p>
      </section>

    </div>
  );
};
