import React, { useState } from 'react';
import { PageId } from '../types/navigation';
import { MessageChartDataPoint, MetricCardData, TimePeriod } from '../types/overview';
import { useApiData } from '../hooks/useApiData';
import { PerformanceCards } from '../components/overview/PerformanceCards';
import { TotalMessagesChart } from '../components/overview/TotalMessagesChart';
import { useUrlQueryState } from '../hooks/useUrlQueryState';

interface OverviewPageProps {
  onNavigate?: (page: PageId) => void;
}

export const OverviewPage: React.FC<OverviewPageProps> = ({ onNavigate }) => {
  const [selectedPeriod, setSelectedPeriod] = useUrlQueryState<TimePeriod>('period', '24h', ['24h', '7d', '30d']);
  const overviewQ = useApiData<{ metrics: MetricCardData[]; chart: MessageChartDataPoint[] }>(`/overview?period=${selectedPeriod}`, [selectedPeriod]);
  const currentMetrics = overviewQ.data?.metrics ?? [];
  const currentChartData = overviewQ.data?.chart ?? [];

  return (
    <div className="space-y-6 pb-12">
      <PerformanceCards
        metrics={currentMetrics}
        selectedPeriod={selectedPeriod}
        onSelectPeriod={setSelectedPeriod}
        onOpenUnanswered={() => onNavigate?.('inbox')}
      />

      <TotalMessagesChart
        chartData={currentChartData}
        loading={overviewQ.loading}
        error={overviewQ.error}
      />
    </div>
  );
};
