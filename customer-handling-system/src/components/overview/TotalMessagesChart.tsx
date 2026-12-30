import React, { useMemo, useState } from 'react';
import { MessageChartDataPoint } from '../../types/overview';

interface TotalMessagesChartProps {
  chartData: MessageChartDataPoint[];
  loading: boolean;
  error: string | null;
}

interface MessageGroup {
  points: MessageChartDataPoint[];
  total: number;
}

const formatNumber = (value: number) => value.toLocaleString();

export const TotalMessagesChart: React.FC<TotalMessagesChartProps> = ({
  chartData,
  loading,
  error,
}) => {
  const [activeIndex, setActiveIndex] = useState<number | null>(null);
  const groups = useMemo<MessageGroup[]>(() => {
    const groupSize = chartData.some((point) => point.timeLabel.includes('AM') || point.timeLabel.includes('PM')) ? 6 : 7;
    const result: MessageGroup[] = [];

    for (let index = 0; index < chartData.length; index += groupSize) {
      const points = chartData.slice(index, index + groupSize);
      result.push({
        points,
        total: points.reduce((sum, point) => sum + point.aiMessages + point.agentMessages, 0),
      });
    }

    return result;
  }, [chartData]);

  const aiTotal = chartData.reduce((sum, point) => sum + point.aiMessages, 0);
  const agentTotal = chartData.reduce((sum, point) => sum + point.agentMessages, 0);
  const totalMessages = aiTotal + agentTotal;
  const aiPercent = totalMessages > 0 ? Math.round((aiTotal / totalMessages) * 100) : 0;
  const agentPercent = totalMessages > 0 ? 100 - aiPercent : 0;
  const isHourly = chartData.some((point) => point.timeLabel.includes('AM') || point.timeLabel.includes('PM'));
  const busiestPoint = chartData.reduce<MessageChartDataPoint | null>((busiest, point) => {
    if (!busiest || point.aiMessages + point.agentMessages > busiest.aiMessages + busiest.agentMessages) {
      return point;
    }
    return busiest;
  }, null);
  const busiestTotal = busiestPoint ? busiestPoint.aiMessages + busiestPoint.agentMessages : 0;
  const busiestLabel = busiestPoint
    ? isHourly
      ? `Busiest at ${busiestPoint.timeLabel}`
      : chartData.length > 7
        ? `Busiest on ${busiestPoint.dayOfWeek}s`
        : `Busiest: ${busiestPoint.dayOfWeek}`
    : '';
  const scaleMax = Math.max(
    ...chartData.map((point) => point.aiMessages + point.agentMessages),
    1,
  ) * 1.12;
  const busiestLineTop = busiestTotal > 0 ? 100 - (busiestTotal / scaleMax) * 100 : 100;
  const minChartWidth = Math.max(chartData.length * 28, 640);

  return (
    <section
      aria-labelledby="total-messages-title"
      className="rounded-3xl bg-neutral-950 p-5 text-white shadow-xs sm:p-7"
    >
      <header className="flex flex-col gap-5 sm:flex-row sm:items-start sm:justify-between">
        <div>
          <h2 id="total-messages-title" className="text-sm font-medium text-slate-300">
            Total Messages
          </h2>
          <div className="mt-1 flex flex-wrap items-center gap-2.5">
            <p className="text-3xl font-bold tracking-tight tabular-nums sm:text-4xl">
              {loading && chartData.length === 0 ? 'Loading' : formatNumber(totalMessages)}
            </p>
            {!loading && totalMessages > 0 && (
              <>
                <span className="rounded-full bg-emerald-950 px-2.5 py-1 text-[11px] font-semibold text-emerald-300">
                  AI handles {aiPercent}%
                </span>
                {busiestPoint && (
                  <span className="rounded-full bg-slate-800 px-2.5 py-1 text-[11px] font-medium text-slate-300">
                    {busiestLabel}
                  </span>
                )}
              </>
            )}
          </div>
        </div>

        <div aria-label="Message totals by sender" className="flex flex-wrap gap-x-5 gap-y-2 text-xs text-slate-300 sm:pt-3">
          <span className="inline-flex items-center gap-2">
            <span aria-hidden="true" className="h-2 w-2 rounded-sm bg-violet-600" />
            AI · {aiPercent}% ({formatNumber(aiTotal)})
          </span>
          <span className="inline-flex items-center gap-2">
            <span aria-hidden="true" className="h-2 w-2 rounded-sm bg-violet-300" />
            Agent · {agentPercent}% ({formatNumber(agentTotal)})
          </span>
        </div>
      </header>

      {error ? (
        <p role="alert" className="mt-8 rounded-xl border border-slate-700 p-4 text-sm text-slate-200">
          Could not load message activity: {error}
        </p>
      ) : totalMessages === 0 && !loading ? (
        <p className="mt-8 rounded-xl border border-slate-700 p-4 text-sm text-slate-300">
          No messages in this period.
        </p>
      ) : (
        <div
          aria-label="Daily AI and agent message totals"
          className="mt-8 overflow-x-auto pb-2"
          role="region"
        >
          <div style={{ minWidth: `${minChartWidth}px` }}>
            <div className="relative h-64">
              <div className="absolute inset-x-0 bottom-10 top-8">
                {!loading && busiestTotal > 0 && (
                  <>
                    <div
                      aria-hidden="true"
                      className="absolute inset-x-0 border-t border-dashed border-violet-700"
                      style={{ top: `${busiestLineTop}%` }}
                    />
                    <span
                      className="absolute right-0 -translate-y-full bg-neutral-950 pl-2 text-[10px] font-medium text-violet-400"
                      style={{ top: `${busiestLineTop}%` }}
                    >
                      Busiest: {busiestPoint?.timeLabel} · {formatNumber(busiestTotal)}
                    </span>
                  </>
                )}

                <div className="absolute inset-0 flex items-end justify-between gap-1">
                  {chartData.map((point, index) => {
                    const pointTotal = point.aiMessages + point.agentMessages;
                    const heightPercent = (pointTotal / scaleMax) * 100;
                    const aiHeightPercent = pointTotal > 0 ? (point.aiMessages / pointTotal) * 100 : 0;
                    const isActive = activeIndex === index;

                    return (
                      <div
                        key={`${point.timeLabel}-${index}`}
                        className="relative flex h-full min-w-6 flex-1 items-end justify-center"
                      >
                        {isActive && (
                          <div
                            aria-hidden="true"
                            className="pointer-events-none absolute z-20 min-w-32 -translate-x-1/2 rounded-lg bg-slate-900 px-3 py-2 text-[11px] text-white shadow-lg"
                            style={{
                              bottom: `calc(${Math.max(heightPercent, 18)}% + 0.5rem)`,
                              left: index === 0 ? '0' : index === chartData.length - 1 ? '100%' : '50%',
                              transform: index === 0 ? 'none' : index === chartData.length - 1 ? 'translateX(-100%)' : 'translateX(-50%)',
                            }}
                          >
                            <div className="mb-1 font-semibold">{point.detailLabel}</div>
                            <div className="flex items-center justify-between gap-4 text-slate-300">
                              <span>AI</span>
                              <span className="font-mono tabular-nums">{formatNumber(point.aiMessages)}</span>
                            </div>
                            <div className="flex items-center justify-between gap-4 text-slate-300">
                              <span>Agent</span>
                              <span className="font-mono tabular-nums">{formatNumber(point.agentMessages)}</span>
                            </div>
                          </div>
                        )}

                        <button
                          type="button"
                          aria-label={`${point.timeLabel}: ${formatNumber(point.aiMessages)} AI messages and ${formatNumber(point.agentMessages)} agent messages`}
                          className="group flex h-full w-full min-w-6 items-end justify-center rounded-sm focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-violet-300"
                          onFocus={() => setActiveIndex(index)}
                          onBlur={() => setActiveIndex(null)}
                          onMouseEnter={() => setActiveIndex(index)}
                          onMouseLeave={() => setActiveIndex(null)}
                        >
                          <span
                            aria-hidden="true"
                            className="flex w-full max-w-9 flex-col justify-end overflow-hidden bg-violet-300 transition-opacity duration-200 group-hover:opacity-90"
                            style={{ height: `${heightPercent}%` }}
                          >
                            <span
                              className="w-full bg-violet-300"
                              style={{ height: `${100 - aiHeightPercent}%` }}
                            />
                            <span
                              className="w-full bg-violet-600"
                              style={{ height: `${aiHeightPercent}%` }}
                            />
                          </span>
                        </button>
                      </div>
                    );
                  })}
                </div>
              </div>
            </div>

            <div
              aria-hidden="true"
              className="grid gap-2 border-t border-slate-800 pt-3 text-center text-[10px] text-slate-300"
              style={{ gridTemplateColumns: `repeat(${groups.length}, minmax(0, 1fr))` }}
            >
              {groups.map((group, index) => (
                <div
                  key={`${group.points[0]?.timeLabel}-${index}`}
                  className="min-w-0 border-r border-slate-800 px-1 last:border-r-0"
                >
                  <span className="whitespace-nowrap">
                    {group.points[0]?.timeLabel} to {group.points[group.points.length - 1]?.timeLabel}
                  </span>
                  <span className="ml-1 font-semibold text-white">{formatNumber(group.total)}</span>
                </div>
              ))}
            </div>
          </div>
          <p className="mt-2 text-right text-[11px] text-slate-400">
            Hover or focus bars for message counts. Scroll horizontally to inspect every interval.
          </p>
        </div>
      )}
    </section>
  );
};
