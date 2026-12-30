import React, { useMemo, useState } from 'react';
import { ArrowDownRight, ArrowUpRight } from 'lucide-react';
import { MessageChartDataPoint } from '../../types/overview';

interface TotalMessagesChartProps {
  chartData: MessageChartDataPoint[];
  loading: boolean;
  error: string | null;
}

interface MessageGroup {
  points: MessageChartDataPoint[];
  total: number;
  trend: 'up' | 'down' | 'steady' | null;
}

const formatNumber = (value: number) => value.toLocaleString();

const parsePointDate = (point: MessageChartDataPoint): Date | null => {
  const [day, month, year] = point.detailLabel.split('/').map(Number);
  if (!day || !month || !year) return null;
  return new Date(year, month - 1, day);
};

const formatGroupLabel = (points: MessageChartDataPoint[]) => {
  const first = points[0];
  const last = points[points.length - 1];
  const start = parsePointDate(first);
  const end = parsePointDate(last);
  if (!start || !end) return first.timeLabel === last.timeLabel
    ? first.timeLabel
    : `${first.timeLabel} to ${last.timeLabel}`;

  const startMonth = start.toLocaleDateString('en-US', { month: 'short' });
  const endMonth = end.toLocaleDateString('en-US', { month: 'short' });
  if (start.getTime() === end.getTime()) return `${startMonth} ${start.getDate()}`;
  if (start.getMonth() === end.getMonth() && start.getFullYear() === end.getFullYear()) {
    return `${startMonth} ${start.getDate()}-${end.getDate()}`;
  }
  return `${startMonth} ${start.getDate()} to ${endMonth} ${end.getDate()}`;
};

export const TotalMessagesChart: React.FC<TotalMessagesChartProps> = ({
  chartData,
  loading,
  error,
}) => {
  const [activeIndex, setActiveIndex] = useState<number | null>(null);
  const groups = useMemo<MessageGroup[]>(() => {
    if (chartData.length <= 7) {
      return chartData.map((point, index) => {
        const total = point.aiMessages + point.agentMessages;
        const previousPoint = chartData[index - 1];
        const previousTotal = previousPoint
          ? previousPoint.aiMessages + previousPoint.agentMessages
          : undefined;
        return {
          points: [point],
          total,
          trend: previousTotal === undefined
            ? null
            : total > previousTotal
              ? 'up'
              : total < previousTotal
                ? 'down'
                : 'steady',
        };
      });
    }

    const firstGroupSize = chartData.length % 7 || 7;
    const result: MessageGroup[] = [];

    for (let index = 0; index < chartData.length;) {
      const size = index === 0 ? firstGroupSize : 7;
      const points = chartData.slice(index, index + size);
      const total = points.reduce(
        (sum, point) => sum + point.aiMessages + point.agentMessages,
        0,
      );
      const previousGroup = result[result.length - 1];
      const dailyAverage = total / points.length;
      const previousDailyAverage = previousGroup
        ? previousGroup.total / previousGroup.points.length
        : undefined;
      result.push({
        points,
        total,
        trend: previousDailyAverage === undefined
          ? null
          : dailyAverage > previousDailyAverage
            ? 'up'
            : dailyAverage < previousDailyAverage
              ? 'down'
              : 'steady',
      });
      index += size;
    }

    return result;
  }, [chartData]);

  const aiTotal = chartData.reduce((sum, point) => sum + point.aiMessages, 0);
  const agentTotal = chartData.reduce((sum, point) => sum + point.agentMessages, 0);
  const totalMessages = aiTotal + agentTotal;
  const aiPercent = totalMessages > 0 ? Math.round((aiTotal / totalMessages) * 100) : 0;
  const agentPercent = totalMessages > 0 ? 100 - aiPercent : 0;
  const busiestPoint = chartData.reduce<MessageChartDataPoint | null>((busiest, point) => {
    if (!busiest || point.aiMessages + point.agentMessages > busiest.aiMessages + busiest.agentMessages) {
      return point;
    }
    return busiest;
  }, null);
  const busiestTotal = busiestPoint ? busiestPoint.aiMessages + busiestPoint.agentMessages : 0;
  const scaleMax = Math.max(
    ...chartData.map((point) => point.aiMessages + point.agentMessages),
    1,
  ) * 1.12;
  const busiestLineTop = busiestTotal > 0 ? 100 - (busiestTotal / scaleMax) * 100 : 100;
  const handleChartKeyDown = (event: React.KeyboardEvent<HTMLDivElement>) => {
    if (chartData.length === 0) return;
    let nextIndex: number;
    if (event.key === 'ArrowLeft') nextIndex = Math.max(0, (activeIndex ?? 0) - 1);
    else if (event.key === 'ArrowRight') nextIndex = Math.min(chartData.length - 1, (activeIndex ?? 0) + 1);
    else if (event.key === 'Home') nextIndex = 0;
    else if (event.key === 'End') nextIndex = chartData.length - 1;
    else return;
    event.preventDefault();
    setActiveIndex(nextIndex);
  };

  return (
    <section
      aria-labelledby="total-messages-title"
      className="rounded-3xl border border-ui-border-default bg-ui-card p-5 text-ui-primary shadow-xs sm:p-7 lg:col-span-2"
    >
      <header className="flex flex-col gap-5 sm:flex-row sm:items-start sm:justify-between">
        <div>
          <h2 id="total-messages-title" className="text-sm font-medium text-ui-secondary">
            Total Messages
          </h2>
          <div className="mt-1 flex flex-wrap items-center gap-2.5">
            <p className="text-3xl font-bold tracking-tight tabular-nums sm:text-4xl">
              {loading && chartData.length === 0 ? 'Loading' : formatNumber(totalMessages)}
            </p>
            {!loading && totalMessages > 0 && (
              <>
                <span className="rounded-full bg-ui-sunken px-2.5 py-1 text-xs font-semibold text-ui-secondary">
                  AI handles {aiPercent}%
                </span>
                {busiestPoint && (
                  <span className="rounded-full bg-ui-sunken px-2.5 py-1 text-xs font-medium text-ui-secondary">
                    Busiest day, {busiestPoint.timeLabel}
                  </span>
                )}
              </>
            )}
          </div>
        </div>

        <div aria-label="Message totals by sender" className="flex flex-wrap gap-x-5 gap-y-2 text-xs text-ui-secondary sm:pt-3">
          <span className="inline-flex items-center gap-2">
            <span aria-hidden="true" className="h-2 w-2 rounded-sm bg-[var(--color-action-primary)]" />
            AI · {aiPercent}% ({formatNumber(aiTotal)})
          </span>
          <span className="inline-flex items-center gap-2">
            <span aria-hidden="true" className="h-2 w-2 rounded-sm bg-[var(--color-text-secondary)]" />
            Agent · {agentPercent}% ({formatNumber(agentTotal)})
          </span>
        </div>
      </header>

      {error ? (
        <p role="alert" className="mt-8 rounded-xl border border-ui-border-default p-4 text-sm text-ui-secondary">
          Could not load message activity: {error}
        </p>
      ) : totalMessages === 0 && !loading ? (
        <p className="mt-8 rounded-xl border border-ui-border-default p-4 text-sm text-ui-secondary">
          No messages in this period.
        </p>
      ) : (
        <div
          aria-label="Daily AI and agent message totals"
          aria-describedby="total-messages-chart-instructions"
          className="mt-8 rounded-sm focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ui-border-focus"
          onBlur={() => setActiveIndex(null)}
          onFocus={() => setActiveIndex((index) => index ?? 0)}
          onKeyDown={handleChartKeyDown}
          onMouseLeave={() => setActiveIndex(null)}
          role="region"
          tabIndex={0}
        >
          <p id="total-messages-chart-instructions" className="sr-only">
            Use the left and right arrow keys, Home, and End to inspect daily message counts.
          </p>
          <p className="sr-only" aria-atomic="true" aria-live="polite">
            {activeIndex === null
              ? ''
              : `${chartData[activeIndex]?.detailLabel}: ${formatNumber(chartData[activeIndex]?.aiMessages ?? 0)} AI messages and ${formatNumber(chartData[activeIndex]?.agentMessages ?? 0)} agent messages`}
          </p>
          <div className="relative h-64">
            <div className="absolute inset-x-0 bottom-10 top-8">
              {!loading && busiestTotal > 0 && (
                <>
                  <div
                    aria-hidden="true"
                    className="absolute inset-x-0 border-t border-dashed border-[var(--color-action-primary)]"
                    style={{ top: `${busiestLineTop}%` }}
                  />
                  <span
                    className="absolute right-0 -translate-y-full bg-ui-card pl-2 text-xs font-medium text-ui-action"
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
                      key={`${point.detailLabel}-${index}`}
                      className="relative flex h-full min-w-0 flex-1 items-end justify-center"
                      onMouseEnter={() => setActiveIndex(index)}
                      onMouseLeave={() => setActiveIndex(null)}
                    >
                      {isActive && (
                        <div
                          aria-hidden="true"
                          className="pointer-events-none absolute z-20 min-w-32 rounded-lg border border-ui-border-default bg-ui-card px-3 py-2 text-xs text-ui-primary shadow-lg"
                          style={{
                            bottom: `calc(${Math.max(heightPercent, 18)}% + 0.5rem)`,
                            left: index === 0 ? '0' : index === chartData.length - 1 ? '100%' : '50%',
                            transform: index === 0 ? 'none' : index === chartData.length - 1 ? 'translateX(-100%)' : 'translateX(-50%)',
                          }}
                        >
                          <div className="mb-1 font-semibold">{point.detailLabel}</div>
                          <div className="flex items-center justify-between gap-4 text-ui-secondary">
                            <span>AI</span>
                            <span className="font-mono tabular-nums">{formatNumber(point.aiMessages)}</span>
                          </div>
                          <div className="flex items-center justify-between gap-4 text-ui-secondary">
                            <span>Agent</span>
                            <span className="font-mono tabular-nums">{formatNumber(point.agentMessages)}</span>
                          </div>
                        </div>
                      )}

                      <div className="group flex h-full w-full min-w-0 items-end justify-center rounded-sm">
                        <span
                          aria-hidden="true"
                          className="flex w-full max-w-3 flex-col justify-end overflow-hidden transition-opacity duration-200 group-hover:opacity-80"
                          style={{ height: `${heightPercent}%` }}
                        >
                          <span
                            className="w-full bg-[var(--color-text-secondary)]"
                            style={{ height: `${100 - aiHeightPercent}%` }}
                          />
                          <span
                            className="w-full bg-[var(--color-action-primary)]"
                            style={{ height: `${aiHeightPercent}%` }}
                          />
                        </span>
                      </div>
                    </div>
                  );
                })}
              </div>
            </div>
          </div>

          <ul
            aria-label="Message totals by date interval"
            className="grid list-none gap-2 border-t border-ui-border-default pt-3 text-center text-xs text-ui-secondary"
            style={{ gridTemplateColumns: `repeat(${groups.length}, minmax(0, 1fr))` }}
          >
            {groups.map((group, index) => (
              <li
                key={`${group.points[0]?.detailLabel}-${index}`}
                aria-label={`${formatGroupLabel(group.points)}: ${formatNumber(group.total)} messages${group.trend ? `, ${group.trend} compared with the previous interval` : ''}`}
                className="flex min-w-0 flex-col items-center justify-start gap-1 px-1 lg:flex-row lg:justify-center lg:gap-1.5"
              >
                <span>{formatGroupLabel(group.points)}</span>
                <span className="inline-flex items-center justify-center gap-1 font-semibold tabular-nums text-ui-primary">
                  <span aria-hidden="true" className="h-1.5 w-1.5 shrink-0 rounded-full bg-ui-secondary" />
                  {formatNumber(group.total)}
                  {group.trend === 'up' && (
                    <>
                      <ArrowUpRight aria-hidden="true" className="h-3.5 w-3.5" />
                      <span className="sr-only">Up from previous interval</span>
                    </>
                  )}
                  {group.trend === 'down' && (
                    <>
                      <ArrowDownRight aria-hidden="true" className="h-3.5 w-3.5" />
                      <span className="sr-only">Down from previous interval</span>
                    </>
                  )}
                </span>
              </li>
            ))}
          </ul>
        </div>
      )}
    </section>
  );
};
