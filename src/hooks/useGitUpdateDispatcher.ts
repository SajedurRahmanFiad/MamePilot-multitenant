import { useEffect } from 'react';
import { triggerGitUpdate, type GitUpdateDispatchResponse } from '../services/supabaseQueries';

const DEFAULT_INTERVAL_SECONDS = 120;

function normalizedDelay(response: GitUpdateDispatchResponse): number {
  const configured = Number(response.retryAfterSeconds || response.intervalSeconds || DEFAULT_INTERVAL_SECONDS);
  return Math.max(1, Number.isFinite(configured) ? Math.round(configured) : DEFAULT_INTERVAL_SECONDS);
}

export function useGitUpdateDispatcher(enabled: boolean): void {
  useEffect(() => {
    if (!enabled) {
      return;
    }

    let stopped = false;
    let timerId: number | null = null;

    const clearTimer = () => {
      if (timerId !== null) {
        window.clearTimeout(timerId);
        timerId = null;
      }
    };

    const dispatch = async (): Promise<void> => {
      if (stopped) {
        return;
      }

      try {
        const response = await triggerGitUpdate();
        if (stopped) {
          return;
        }

        if (response.status === 'cron_only' || response.mode === 'package') {
          stopped = true;
          clearTimer();
          return;
        }

        if (response.status === 'disabled' || !response.enabled) {
          stopped = true;
          clearTimer();
          return;
        }

        schedule(normalizedDelay(response));
      } catch (error) {
        if (stopped) {
          return;
        }
        schedule(DEFAULT_INTERVAL_SECONDS);
      }
    };

    const schedule = (delaySeconds: number) => {
      clearTimer();
      const deadline = Date.now() + delaySeconds * 1000;

      const tick = () => {
        if (stopped) {
          return;
        }

        const secondsRemaining = Math.max(0, Math.ceil((deadline - Date.now()) / 1000));
        if (secondsRemaining <= 0) {
          void dispatch();
          return;
        }

        timerId = window.setTimeout(tick, 1000);
      };

      tick();
    };

    void dispatch();

    return () => {
      stopped = true;
      clearTimer();
    };
  }, [enabled]);
}
