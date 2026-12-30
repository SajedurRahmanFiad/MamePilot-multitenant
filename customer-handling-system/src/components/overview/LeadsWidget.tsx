import React from 'react';
import { Instagram, MessageCircle, MessagesSquare } from 'lucide-react';
import { ChannelMessageCount } from '../../types/overview';

interface LeadsWidgetProps {
  channelCounts: ChannelMessageCount[];
  loading: boolean;
  error: string | null;
}

const channels = [
  { id: 'whatsapp', label: 'WhatsApp', icon: MessageCircle },
  { id: 'facebook', label: 'Messenger', icon: MessagesSquare },
  { id: 'instagram', label: 'Instagram', icon: Instagram },
] as const;

const formatNumber = (value: number) => value.toLocaleString();

export const LeadsWidget: React.FC<LeadsWidgetProps> = ({
  channelCounts,
  loading,
  error,
}) => {
  const countByChannel = new Map(channelCounts.map(({ channel, count }) => [channel, count]));
  const totalMessages = channelCounts.reduce((sum, { count }) => sum + count, 0);
  const unattributedCount = countByChannel.get('unattributed') ?? 0;

  return (
    <section
      aria-labelledby="leads-title"
      className="flex flex-col rounded-2xl border border-ui-border-default bg-ui-card p-5 text-ui-primary shadow-xs sm:p-7"
    >
      <header>
        <h2 id="leads-title" className="text-sm font-medium text-ui-secondary">
          Leads
        </h2>
        <p className="mt-1 text-xs text-ui-secondary">Inbound messages by channel</p>
        <p className="mt-4 text-3xl font-bold tracking-tight tabular-nums">
          {loading && channelCounts.length === 0 ? 'Loading' : formatNumber(totalMessages)}
        </p>
        <p className="text-xs text-ui-secondary">messages in this period</p>
      </header>

      {error ? (
        <p role="alert" className="mt-5 rounded-xl border border-ui-border-default p-3 text-sm text-ui-secondary">
          Could not load channel activity: {error}
        </p>
      ) : (
        <ul aria-label="Inbound messages by channel" className="mt-5 space-y-4">
          {channels.map(({ id, label, icon: Icon }) => {
            const channel = channelCounts.find((item) => item.channel === id);
            return (
              <li key={id}>
                <div className="flex items-center justify-between gap-3">
                  <span className="inline-flex min-w-0 items-center gap-2.5">
                    <Icon aria-hidden="true" className="h-4 w-4 shrink-0 text-ui-secondary" />
                    <span className="truncate text-sm font-medium">{label}</span>
                  </span>
                  <span className="shrink-0 font-mono text-sm font-semibold tabular-nums">
                    {formatNumber(channel?.count ?? 0)}
                  </span>
                </div>
                {channel?.accounts && channel.accounts.length > 0 && (
                  <ul aria-label={`${label} accounts`} className="ml-6 mt-2 space-y-2 border-l border-ui-border-default pl-3">
                    {channel.accounts.map((account) => (
                      <li key={account.id} className="flex items-center justify-between gap-3">
                        <span className="min-w-0 truncate text-xs text-ui-secondary">{account.name}</span>
                        <span className="shrink-0 font-mono text-xs font-medium tabular-nums text-ui-secondary">
                          {formatNumber(account.count)}
                        </span>
                      </li>
                    ))}
                  </ul>
                )}
              </li>
            );
          })}
          {unattributedCount > 0 && (
            <li className="flex items-center justify-between gap-3 border-t border-ui-border-default pt-3">
              <span className="min-w-0">
                <span className="block text-sm font-medium">Unattributed</span>
                <span className="block text-xs text-ui-secondary">Older messages without channel tracking</span>
              </span>
              <span className="shrink-0 font-mono text-sm font-semibold tabular-nums">
                {formatNumber(unattributedCount)}
              </span>
            </li>
          )}
        </ul>
      )}
    </section>
  );
};
