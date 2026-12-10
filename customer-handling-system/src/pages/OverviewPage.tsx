import React, { useState } from 'react';
import { PageId } from '../types/navigation';
import { TimePeriod, TopStatusData } from '../types/overview';
import { useApiData } from '../hooks/useApiData';
import { api } from '../lib/api';
import { PerformanceCards } from '../components/overview/PerformanceCards';
import { ChartsSection } from '../components/overview/ChartsSection';
import { ActivityAndInsightsSection } from '../components/overview/ActivityAndInsightsSection';
import { AddKnowledgeModal } from '../components/overview/AddKnowledgeModal';
import { BookOpen, CheckCircle2, Users, AlertCircle } from 'lucide-react';
import { useUrlQueryState } from '../hooks/useUrlQueryState';

interface OverviewPageProps {
  onNavigate?: (page: PageId) => void;
}

export const OverviewPage: React.FC<OverviewPageProps> = ({ onNavigate }) => {
  const [selectedPeriod, setSelectedPeriod] = useUrlQueryState<TimePeriod>('period', '24h', ['24h', '7d', '30d']);
  const overviewQ = useApiData<{ status: TopStatusData; metrics: any[]; chart: any[]; commonQuestions: any[]; handoverReasons: any[]; failedOrUnresolved: any[]; activities: any[] }>(`/overview?period=${selectedPeriod}`, [selectedPeriod]);
  const statusData = overviewQ.data?.status ?? { agentStatus: 'Disconnected', messengerStatus: 'Disconnected', whatsAppStatus: 'Disconnected', knowledgeStatus: 'Indexing', indexedDocsCount: 0, aiProvider: 'Not configured', aiProviderStatus: 'Normal', quotaUsedPercent: 0, unansweredCount: 0 } as TopStatusData;
  const currentMetrics = overviewQ.data?.metrics ?? [];
  const currentChartData = overviewQ.data?.chart ?? [];
  const [isAddKnowledgeOpen, setIsAddKnowledgeOpen] = useState(false);
  const [toastMessage, setToastMessage] = useState<string | null>(null);

  const showToast = (msg: string) => {
    setToastMessage(msg);
    setTimeout(() => setToastMessage(null), 3000);
  };

  const handleKnowledgeAdded = ({ title, content, type }: { title: string; content: string; type: 'policy' | 'faq' | 'manual' }) => {
    api.post('/knowledge/sources', { name: title, type: type === 'faq' ? 'faq' : 'manual', content, originDetails: 'Added from overview' })
      .then(() => { overviewQ.reload(); showToast(`"${title}" saved and queued for indexing`); })
      .catch((e: unknown) => showToast(e instanceof Error ? e.message : 'Could not save knowledge source'));
  };

  return (
    <div className="space-y-6 pb-12">
      {/* Toast Notification */}
      {toastMessage && (
        <div className="fixed bottom-6 right-6 z-50 bg-slate-900 text-white text-xs font-medium px-4 py-3 rounded-2xl shadow-xl flex items-center gap-2 border border-slate-700 animate-in fade-in slide-in-from-bottom-2">
          <CheckCircle2 className="w-4 h-4 text-emerald-400 shrink-0" />
          <span>{toastMessage}</span>
        </div>
      )}

      {/* Immediate 4-Question Executive Summary Grid */}
      <section className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3.5">
        {/* Q1: Is my AI agent working? */}
        <div className="p-4 rounded-2xl bg-white border border-slate-200/80 shadow-xs flex flex-col justify-between">
          <div className="flex items-center justify-between gap-2">
            <div className="flex items-center gap-2 text-slate-400 text-xs font-semibold">
              <CheckCircle2 className="w-3.5 h-3.5 text-emerald-600" />
              <span>1. Agent Status</span>
            </div>
            <span className="text-[10px] font-semibold text-slate-500">Workflow setup pending</span>
          </div>
          <div className="my-2">
            <div className="text-sm font-bold text-slate-900">
              {statusData.agentStatus === 'Active' ? 'Active & Healthy' : 'Currently Paused'}
            </div>
            <p className="text-[11px] text-slate-500 mt-0.5">
              Agent workflow is not configured yet
            </p>
          </div>
          <div className="mt-2 text-[10px] text-emerald-700 font-semibold font-mono">
            {statusData.aiProvider} · {statusData.aiProviderStatus}
          </div>
        </div>

        {/* Q2: What is happening with my customers? */}
        <div className="p-4 rounded-2xl bg-white border border-slate-200/80 shadow-xs flex flex-col justify-between">
          <div className="flex items-center gap-2 text-slate-400 text-xs font-semibold">
            <Users className="w-3.5 h-3.5 text-blue-600" />
            <span>2. Customer Activity</span>
          </div>
          <div className="my-2">
            <div className="text-sm font-bold text-slate-900">
              {currentMetrics[0]?.value ?? '—'} conversations
            </div>
            <p className="text-[11px] text-slate-500 mt-0.5">
              {overviewQ.loading ? 'Loading activity…' : 'Recorded in this workspace'}
            </p>
          </div>
          <div className="text-[10px] text-slate-500 font-mono">
            {currentMetrics[1]?.value ?? '—'} messages exchanged
          </div>
        </div>

        {/* Q3: Is anything waiting for my attention? */}
        <div className="p-4 rounded-2xl bg-white border border-slate-200/80 shadow-xs flex flex-col justify-between">
          <div className="flex items-center gap-2 text-slate-400 text-xs font-semibold">
            <AlertCircle className="w-3.5 h-3.5 text-amber-600" />
            <span>3. Needs Attention</span>
          </div>
          <div className="my-2">
            <div className="text-sm font-bold text-amber-800">
              {statusData.unansweredCount} cases pending review
            </div>
            <p className="text-[11px] text-slate-500 mt-0.5">
              Payment verification & return disputes
            </p>
          </div>
          <button
            type="button"
            onClick={() => onNavigate?.('inbox')}
            className="text-[10px] font-semibold text-slate-900 hover:underline text-left"
          >
            Open unanswered inbox →
          </button>
        </div>

        {/* Q4: Knowledge readiness */}
        <div className="p-4 rounded-2xl bg-white border border-slate-200/80 shadow-xs flex flex-col justify-between">
          <div className="flex items-center justify-between">
            <div className="flex items-center gap-1.5 text-slate-500 text-xs font-semibold">
              <BookOpen className="w-3.5 h-3.5 text-slate-600" />
              <span>4. Knowledge readiness</span>
            </div>
            <button
              type="button"
              onClick={() => onNavigate?.('knowledge')}
              className="text-[11px] font-semibold text-slate-700 hover:text-slate-900 hover:underline"
            >
              Manage knowledge
            </button>
          </div>

          <div className="my-2">
            <div className="text-sm font-bold text-slate-900">
              {statusData.knowledgeStatus}
            </div>
            <p className="mt-1 text-[11px] text-slate-500">
              {statusData.indexedDocsCount} indexed knowledge sources
            </p>
          </div>
        </div>
      </section>

      {/* Key Performance Cards */}
      <PerformanceCards
        metrics={currentMetrics}
        selectedPeriod={selectedPeriod}
        onSelectPeriod={setSelectedPeriod}
        onOpenUnanswered={() => onNavigate?.('inbox')}
      />

      {/* Charts Section */}
      <ChartsSection
        chartData={currentChartData}
        selectedPeriod={selectedPeriod}
      />

      {/* Activity & Insights: Common Questions, Handovers, Unresolved Cases, Timeline */}
      <ActivityAndInsightsSection
        questions={overviewQ.data?.commonQuestions ?? []}
        handovers={overviewQ.data?.handoverReasons ?? []}
        unresolvedCases={overviewQ.data?.failedOrUnresolved ?? []}
        activities={overviewQ.data?.activities ?? []}
        onOpenInbox={() => onNavigate?.('inbox')}
        onOpenKnowledge={() => setIsAddKnowledgeOpen(true)}
      />

      {/* Modals */}
      <AddKnowledgeModal
        isOpen={isAddKnowledgeOpen}
        onClose={() => setIsAddKnowledgeOpen(false)}
        onSuccess={handleKnowledgeAdded}
      />
    </div>
  );
};
