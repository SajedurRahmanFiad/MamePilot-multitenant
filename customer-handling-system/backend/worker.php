<?php
declare(strict_types=1);

/**
 * Background worker. Run via cron every minute:
 *   * * * * * MAMEPILOT_TENANT_HOST=abc.app.fiad.me php /path/to/backend/worker.php >> /path/to/backend/storage/worker.log 2>&1
 * Or pass --tenant-host=abc.app.fiad.me. The first run records channel cursors
 * without importing or replying to historical messages.
 * For Playground's long-running jobs, use a dedicated persistent process:
 *   php /path/to/backend/worker.php --playground --daemon
 * Processes up to JOBS_PER_TICK pending jobs (process_message leftovers,
 * reindexing, delayed replies, integration syncs, training jobs).
 */

$tenantHost = getenv('MAMEPILOT_TENANT_HOST') ?: '';
foreach ($argv ?? [] as $argument) {
    if (str_starts_with($argument, '--tenant-host=')) {
        $tenantHost = substr($argument, strlen('--tenant-host='));
    }
}
if ($tenantHost !== '') {
    $_SERVER['HTTP_HOST'] = $tenantHost;
}

require_once __DIR__ . '/bootstrap.php';

const JOBS_PER_TICK = 20;
$daemon = in_array('--daemon', $argv ?? [], true);
$playgroundOnly = in_array('--playground', $argv ?? [], true);
$regularOnly = in_array('--regular', $argv ?? [], true);
$jobKind = $playgroundOnly ? 'playground_orchestration' : null;
$tenantId = MamePilotTenantContext::tenantId();

$workerId = 'w' . gethostname() . '-' . getmypid();
$claimed = 0;

do {
    $claimed = 0;
    while ($claimed < JOBS_PER_TICK) {
        $job = JobDispatcher::claimNext($workerId, $jobKind, $regularOnly, $tenantId);
        if (!$job) break;
        $claimed++;
        echo '[' . date('c') . "] job {$job['id']} ({$job['kind']}) claimed by $workerId\n";
        try {
            $result = JobDispatcher::execute($job);
            JobDispatcher::complete($job['id'], $result);
            echo '[' . date('c') . "] job {$job['id']} completed\n";
        } catch (Throwable $e) {
            JobDispatcher::fail($job['id'], $e->getMessage(), (int) $job['max_attempts']);
            echo '[' . date('c') . "] job {$job['id']} failed: {$e->getMessage()}\n";
        }
    }

// Sweep stale running jobs (worker died mid-run) back to pending.
    Database::run(
        "UPDATE jobs SET status = 'pending', locked_at = NULL, locked_by = NULL
         WHERE status = 'running' AND ((kind = 'playground_orchestration' AND locked_at < :playground_stale) OR (kind <> 'playground_orchestration' AND locked_at < :regular_stale))"
            . ($playgroundOnly ? " AND kind = 'playground_orchestration'" : '')
            . ($regularOnly ? " AND kind <> 'playground_orchestration'" : ''),
        // Playground work can outlive a worker restart. Reclaim abandoned
        // locks promptly; active runs refresh locked_at at each model/tool
        // activity checkpoint. A one-hour lease left the UI spinning after
        // npm/dev workers were restarted.
        ['playground_stale' => date('Y-m-d H:i:s', time() - 300), 'regular_stale' => date('Y-m-d H:i:s', time() - 600)]
    );

    if (!$playgroundOnly) {
        $synced = MamePilotChannelSyncService::syncPending();
        if ($synced > 0) echo '[' . date('c') . "] synchronized $synced channel messages\n";
    }

    if ($tenantId !== null) {
        try {
            $indexed = VisionEmbeddingService::processPending((string) $tenantId, 5);
            if ($indexed > 0) echo '[' . date('c') . "] processed $indexed product image embedding jobs\n";
        } catch (Throwable $e) {
            echo '[' . date('c') . "] product image indexing worker error: " . mb_substr($e->getMessage(), 0, 180) . "\n";
        }
    }

    if (!$daemon || $claimed > 0) echo '[' . date('c') . "] worker tick done ($claimed jobs)\n";
    if ($daemon && $claimed === 0) sleep(1);
} while ($daemon);
