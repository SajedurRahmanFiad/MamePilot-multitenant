import React, { useEffect, useState } from 'react';
import { PageId } from '../types/navigation';
import { ChannelMessageCount, MessageChartDataPoint, MetricCardData, TimePeriod } from '../types/overview';
import { useApiData } from '../hooks/useApiData';
import { PerformanceCards } from '../components/overview/PerformanceCards';
import { TotalMessagesChart } from '../components/overview/TotalMessagesChart';
import { LeadsWidget } from '../components/overview/LeadsWidget';
import { useUrlQueryState } from '../hooks/useUrlQueryState';

interface OverviewPageProps {
  onNavigate?: (page: PageId) => void;
}

export const OverviewPage: React.FC<OverviewPageProps> = ({ onNavigate }) => {
  const [selectedPeriod, setSelectedPeriod] = useUrlQueryState<TimePeriod>('period', '24h', ['24h', '7d', '30d']);
  const overviewQ = useApiData<{
    metrics: MetricCardData[];
    chart: MessageChartDataPoint[];
    channelCounts: ChannelMessageCount[];
  }>(`/overview?period=${selectedPeriod}`, [selectedPeriod]);

  useEffect(() => {
    const reloadAfterInboxMessage = () => overviewQ.reload();
    window.addEventListener('mamepilot:inbox-message-sent', reloadAfterInboxMessage);
    return () => window.removeEventListener('mamepilot:inbox-message-sent', reloadAfterInboxMessage);
  }, [overviewQ.reload]);

  const currentMetrics = overviewQ.data?.metrics ?? [];
  const currentChartData = overviewQ.data?.chart ?? [];
  const currentChannelCounts = overviewQ.data?.channelCounts ?? [];

  return (
    <div className="space-y-6 pb-12">
      <PerformanceCards
        metrics={currentMetrics}
        selectedPeriod={selectedPeriod}
        onSelectPeriod={setSelectedPeriod}
        onOpenUnanswered={() => onNavigate?.('inbox')}
      />

      <div className="grid grid-cols-1 gap-6 lg:grid-cols-3">
        <TotalMessagesChart
          chartData={currentChartData}
          loading={overviewQ.loading}
          error={overviewQ.error}
        />
        <LeadsWidget
          channelCounts={currentChannelCounts}
          loading={overviewQ.loading}
          error={overviewQ.error}
        />
      </div>
    </div>
  );
};
