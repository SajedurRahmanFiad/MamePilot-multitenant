import React from 'react';
import { useCapabilities } from '../src/hooks/useCapabilities';
import MessengerSettingsPanel from './MessengerSettingsPanel';
import WhatsAppSettingsPanel from './WhatsAppSettingsPanel';

const MetaConnectionsSettingsPanel: React.FC = () => {
  const { hasCapability } = useCapabilities();
  return <div className="mx-auto max-w-5xl space-y-5">
    <header className="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm sm:p-6">
      <p className="text-xs font-bold uppercase tracking-[.16em] text-indigo-600">Channels</p>
      <h2 className="mt-1 text-xl font-black tracking-tight text-slate-900">Meta connections</h2>
      <p className="mt-2 max-w-2xl text-sm leading-6 text-slate-500">Connect each authorized Meta channel separately. Meta handles account consent in its own secure login window.</p>
    </header>
    <div className="grid gap-5 lg:grid-cols-2">
      {hasCapability('shared_inbox') && <MessengerSettingsPanel connectionOnly />}
      {hasCapability('shared_inbox') && <MessengerSettingsPanel connectionOnly channel="instagram" />}
      {hasCapability('shared_inbox') && <WhatsAppSettingsPanel connectionOnly />}
    </div>
  </div>;
};

export default MetaConnectionsSettingsPanel;
