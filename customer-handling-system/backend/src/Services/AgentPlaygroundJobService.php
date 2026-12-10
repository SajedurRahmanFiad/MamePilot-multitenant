<?php
declare(strict_types=1);

/** DB-backed asynchronous Playground runs; one response may absorb queued turns. */
final class AgentPlaygroundJobService
{
    private const MAX_MESSAGES_PER_RUN = 10;

    public static function enqueue(string $tenantId, string $conversationId, ?string $customerId, string $question, array $attachments, string $userMessageId, string $channel = 'whatsapp'): array
    {
        $activeKey = hash('sha256', $tenantId . ':' . $conversationId);
        try {
            return Database::transaction(function () use ($tenantId, $conversationId, $customerId, $question, $attachments, $userMessageId, $channel, $activeKey): array {
                $lock = Database::driver() === 'mysql' ? ' FOR UPDATE' : '';
                $conversation = Database::fetchOne('SELECT * FROM agent_playground_conversations WHERE id = :id AND tenant_id = :t' . $lock, ['id' => $conversationId, 't' => $tenantId]);
                if (!$conversation) {
                    Database::insert('agent_playground_conversations', ['id' => $conversationId, 'tenant_id' => $tenantId, 'customer_id' => $customerId, 'title' => '', 'messages' => '[]', 'conversation_summary' => '']);
                    $conversation = ['id' => $conversationId, 'messages' => '[]', 'conversation_summary' => ''];
                }
                $messages = Database::decodeJson($conversation['messages'] ?? null) ?: [];
                foreach ($messages as $existingMessage) if (($existingMessage['id'] ?? null) === $userMessageId) {
                    foreach (Database::fetchAll('SELECT id, assistant_message_id, status, message_ids FROM agent_playground_jobs WHERE tenant_id = :t AND conversation_id = :c ORDER BY created_at DESC', ['t' => $tenantId, 'c' => $conversationId]) as $existingRun) {
                        if (in_array($userMessageId, Database::decodeJson($existingRun['message_ids'] ?? null) ?: [], true)) {
                            return ['runId' => $existingRun['id'], 'assistantMessageId' => $existingRun['assistant_message_id'], 'status' => $existingRun['status'], 'queued' => true, 'duplicate' => true];
                        }
                    }
                    throw new RuntimeException('This Playground message was already recorded. Refresh the conversation before retrying.');
                }

                $active = Database::fetchOne("SELECT * FROM agent_playground_jobs WHERE active_key = :k AND status IN ('pending','running','cancel_requested')" . $lock, ['k' => $activeKey]);
                if ($active && (int) $active['cancel_requested'] === 1) throw new RuntimeException('This run is cancelling. Wait for it to stop before sending another message.');
                if ($active) {
                    $messageIds = Database::decodeJson($active['message_ids'] ?? null) ?: [];
                    $pendingIds = Database::decodeJson($active['pending_message_ids'] ?? null) ?: [];
                    if (count($messageIds) >= self::MAX_MESSAGES_PER_RUN) throw new RuntimeException('This run has reached its queued-message limit. Send another message after it completes.');
                    $messages = self::insertUserMessage($messages, (string) $active['assistant_message_id'], $userMessageId, $question, $attachments, true);
                    $messageIds[] = $userMessageId;
                    $pendingIds[] = $userMessageId;
                    $attachmentCount = 0;
                    foreach ($messages as $message) if (in_array((string) ($message['id'] ?? ''), $messageIds, true)) $attachmentCount += count((array) ($message['attachments'] ?? []));
                    if ($attachmentCount > 10) throw new RuntimeException('A single Playground run can include up to 10 attachments.');
                    Database::update('agent_playground_jobs', ['message_ids' => Database::json(array_values(array_unique($messageIds))), 'pending_message_ids' => Database::json(array_values(array_unique($pendingIds))), 'updated_at' => Database::now()], 'id = :id AND tenant_id = :t', ['id' => $active['id'], 't' => $tenantId]);
                    self::saveConversation($conversationId, $tenantId, $customerId, $question, $messages, (string) ($conversation['conversation_summary'] ?? ''));
                    return ['runId' => $active['id'], 'assistantMessageId' => $active['assistant_message_id'], 'status' => $active['status'], 'queued' => true];
                }

                $runId = self::uuid();
                $assistantMessageId = self::uuid();
                // A Playground orchestration can recover from a short provider
                // outage. Writes use stable idempotency keys across these retries.
                $queueJobId = JobDispatcher::dispatch('playground_orchestration', ['runId' => $runId], $tenantId, 1, null, 4);
                $messages = self::insertUserMessage($messages, '', $userMessageId, $question, $attachments, false);
                $messages[] = ['id' => $assistantMessageId, 'role' => 'assistant', 'text' => '', 'activity' => [], 'activityOpen' => true, 'pending' => true, 'jobId' => $runId];
                Database::insert('agent_playground_jobs', [
                    'id' => $runId, 'job_id' => $queueJobId, 'tenant_id' => $tenantId, 'conversation_id' => $conversationId,
                    'assistant_message_id' => $assistantMessageId, 'status' => 'pending', 'active_key' => $activeKey,
                    'cancel_requested' => 0, 'pending_message_ids' => Database::json([$userMessageId]), 'message_ids' => Database::json([$userMessageId]),
                    'base_summary' => (string) ($conversation['conversation_summary'] ?? ''), 'created_at' => Database::now(), 'updated_at' => Database::now(),
                ]);
                self::saveConversation($conversationId, $tenantId, $customerId, $question, $messages, (string) ($conversation['conversation_summary'] ?? ''));
                return ['runId' => $runId, 'assistantMessageId' => $assistantMessageId, 'status' => 'pending', 'queued' => false];
            });
        } catch (Throwable $e) {
            // Concurrent first sends can race on the unique active_key. After
            // rollback, attach this turn to the winner's active run.
            $active = Database::fetchOne("SELECT id FROM agent_playground_jobs WHERE active_key = :k AND status IN ('pending','running')", ['k' => $activeKey]);
            $duplicateKey = $e instanceof PDOException && (in_array((string) $e->getCode(), ['23000', '19'], true) || str_contains(strtolower($e->getMessage()), 'unique'));
            if ($active && $duplicateKey) return self::enqueue($tenantId, $conversationId, $customerId, $question, $attachments, $userMessageId, $channel);
            throw $e;
        }
    }

    public static function status(string $tenantId, string $runId): array
    {
        $run = Database::fetchOne('SELECT id, conversation_id, assistant_message_id, status, cancel_requested, pending_message_ids FROM agent_playground_jobs WHERE id = :id AND tenant_id = :t', ['id' => $runId, 't' => $tenantId]);
        if (!$run) throw new RuntimeException('Playground job not found');
        $conversation = Database::fetchOne('SELECT messages, conversation_summary FROM agent_playground_conversations WHERE id = :id AND tenant_id = :t', ['id' => $run['conversation_id'], 't' => $tenantId]);
        return ['job' => ['id' => $run['id'], 'status' => $run['status'], 'cancelRequested' => (bool) $run['cancel_requested'], 'queuedMessages' => count(Database::decodeJson($run['pending_message_ids']) ?: [])], 'conversation' => ['id' => $run['conversation_id'], 'messages' => Database::decodeJson($conversation['messages'] ?? null) ?: [], 'conversationSummary' => (string) ($conversation['conversation_summary'] ?? '')]];
    }

    public static function cancel(string $tenantId, string $runId): array
    {
        $outcome = Database::transaction(function () use ($tenantId, $runId): array {
            $lock = Database::driver() === 'mysql' ? ' FOR UPDATE' : '';
            $run = Database::fetchOne('SELECT * FROM agent_playground_jobs WHERE id = :id AND tenant_id = :t' . $lock, ['id' => $runId, 't' => $tenantId]);
            if (!$run) throw new RuntimeException('Playground job not found');
            if (in_array($run['status'], ['completed', 'cancelled', 'failed'], true)) return ['status' => $run['status'], 'run' => null];
            if ($run['status'] === 'pending') {
                Database::update('jobs', ['status' => 'cancelled', 'finished_at' => Database::now()], 'id = :id AND status = :s', ['id' => $run['job_id'], 's' => 'pending']);
                Database::update('agent_playground_jobs', ['status' => 'cancelled', 'cancel_requested' => 1, 'active_key' => null, 'pending_message_ids' => '[]', 'finished_at' => Database::now(), 'updated_at' => Database::now()], 'id = :id', ['id' => $runId]);
                $run['status'] = 'cancelled';
                return ['status' => 'cancelled', 'run' => $run];
            } else {
                Database::update('agent_playground_jobs', ['status' => 'cancel_requested', 'cancel_requested' => 1, 'updated_at' => Database::now()], 'id = :id', ['id' => $runId]);
                return ['status' => 'cancel_requested', 'run' => null];
            }
        });
        if (($outcome['run'] ?? null) !== null) self::finishAssistantMessage($outcome['run'], 'This Primary Agent run was cancelled before it started.', null, 'cancelled');
        return ['status' => $outcome['status']];
    }

    /** Restore a failed Playground run when its dead-letter job is manually or automatically retried. */
    public static function requeueAfterDead(string $runId): void
    {
        $run = Database::fetchOne('SELECT * FROM agent_playground_jobs WHERE id = :id', ['id' => $runId]);
        if (!$run || (int) ($run['cancel_requested'] ?? 0) === 1 || in_array($run['status'], ['completed', 'cancelled'], true)) return;
        $tenantId = (string) $run['tenant_id'];
        $conversationId = (string) $run['conversation_id'];
        Database::transaction(function () use ($run, $tenantId, $conversationId, $runId): void {
            $lock = Database::driver() === 'mysql' ? ' FOR UPDATE' : '';
            $current = Database::fetchOne('SELECT * FROM agent_playground_jobs WHERE id = :id AND tenant_id = :t' . $lock, ['id' => $runId, 't' => $tenantId]);
            if (!$current || (int) ($current['cancel_requested'] ?? 0) === 1 || in_array($current['status'], ['completed', 'cancelled'], true)) return;
            Database::update('agent_playground_jobs', [
                'status' => 'pending', 'active_key' => hash('sha256', $tenantId . ':' . $conversationId),
                'started_at' => null, 'finished_at' => null, 'updated_at' => Database::now(),
            ], 'id = :id AND tenant_id = :t', ['id' => $runId, 't' => $tenantId]);
            $conversation = Database::fetchOne('SELECT messages FROM agent_playground_conversations WHERE id = :id AND tenant_id = :t', ['id' => $conversationId, 't' => $tenantId]);
            if (!$conversation) return;
            $messages = Database::decodeJson($conversation['messages'] ?? null) ?: [];
            foreach ($messages as &$message) if (($message['id'] ?? '') === $current['assistant_message_id']) {
                $message['text'] = '';
                $message['pending'] = true;
                $message['activityOpen'] = true;
                $message['jobStatus'] = 'pending';
                unset($message['result']);
                break;
            }
            unset($message);
            Database::update('agent_playground_conversations', ['messages' => Database::json($messages)], 'id = :id AND tenant_id = :t', ['id' => $conversationId, 't' => $tenantId]);
        });
    }

    public static function execute(array $job): array
    {
        $payload = Database::decodeJson($job['payload'] ?? null) ?: [];
        $runId = (string) ($payload['runId'] ?? '');
        $tenantId = (string) ($job['tenant_id'] ?? '');
        $run = Database::fetchOne('SELECT * FROM agent_playground_jobs WHERE id = :id AND tenant_id = :t AND job_id = :j', ['id' => $runId, 't' => $tenantId, 'j' => $job['id'] ?? '']);
        if (!$run || $run['status'] === 'cancelled') return ['status' => 'cancelled'];
        Database::update('agent_playground_jobs', ['status' => 'running', 'started_at' => Database::now(), 'updated_at' => Database::now()], 'id = :id AND status = :s', ['id' => $runId, 's' => 'pending']);

        try {
            $tokenTotals = self::emptyTokenTotals();
            while (true) {
                self::throwIfCancelled($runId);
                Database::update('agent_playground_jobs', ['pending_message_ids' => '[]', 'updated_at' => Database::now()], 'id = :id AND cancel_requested = 0', ['id' => $runId]);
                $state = self::loadRunConversation($tenantId, $runId);
                $allIds = Database::decodeJson($state['run']['message_ids'] ?? null) ?: [];
                $turns = array_values(array_filter((array) $state['messages'], static fn($m) => in_array((string) ($m['id'] ?? ''), $allIds, true) && ($m['role'] ?? '') === 'user'));
                if (!$turns) throw new RuntimeException('The queued Playground turn could not be found.');
                $questionParts = [];
                foreach ($turns as $index => $turn) $questionParts[] = 'Customer message ' . ($index + 1) . ":\n" . trim((string) ($turn['text'] ?? ''));
                $question = mb_substr(implode("\n\n", $questionParts), 0, 16000);
                $history = [];
                $firstId = (string) ($turns[0]['id'] ?? '');
                foreach ($state['messages'] as $message) {
                    if (($message['id'] ?? '') === $firstId) break;
                    if (
                        ($message['role'] ?? '') === 'assistant'
                        && is_array($message['result'] ?? null)
                        && (isset($message['result']['orchestration']) || isset($message['result']['specialistOutputs']))
                    ) continue;
                    if (in_array($message['role'] ?? '', ['user', 'assistant'], true) && trim((string) ($message['text'] ?? '')) !== '') $history[] = ['role' => ($message['role'] ?? '') === 'assistant' ? 'assistant' : 'user', 'text' => (string) $message['text']];
                }
                $history = array_slice($history, -5);
                $attachmentIds = [];
                foreach ($turns as $turn) foreach ((array) ($turn['attachments'] ?? []) as $attachment) if (is_string($attachment['id'] ?? null)) $attachmentIds[] = $attachment['id'];
                $attachmentIds = array_values(array_unique($attachmentIds));
                if (count($attachmentIds) > 10) $attachmentIds = array_slice($attachmentIds, 0, 10);
                $cacheEstimator = new PromptCacheEstimator($state['messages']);
                $onActivity = static function (array $event) use (&$tokenTotals, $runId, $job, $cacheEstimator): void {
                    JobDispatcher::heartbeat((string) ($job['id'] ?? ''), (string) ($job['locked_by'] ?? ''));
                    self::throwIfCancelled($runId);
                    $event = $cacheEstimator->annotate($event);
                    self::accumulateTokenUsage($tokenTotals, $event);
                    self::recordActivity($runId, $event);
                };
                $customerId = (string) ($state['conversation']['customer_id'] ?? '');
                if ($customerId === '') {
                    // Playground turns may have resolved a customer in an earlier
                    // turn without attaching that identity to the conversation row.
                    // Reuse only the tenant-scoped ID returned by Customer Management.
                    foreach (array_reverse($state['messages']) as $priorMessage) {
                        if (($priorMessage['role'] ?? '') !== 'assistant') continue;
                        $resolvedId = $priorMessage['result']['customerId'] ?? null;
                        if (is_string($resolvedId) && $resolvedId !== '') {
                            $customerId = $resolvedId;
                            break;
                        }
                        foreach ((array) ($priorMessage['result']['orchestration']['specialistOutputs'] ?? []) as $specialistResult) {
                            $resolvedId = $specialistResult['output']['data']['customer_id'] ?? null;
                            if (($specialistResult['agentId'] ?? '') === 'customer_management'
                                && ($specialistResult['output']['status'] ?? '') === 'completed'
                                && is_string($resolvedId) && $resolvedId !== '') {
                                $customerId = $resolvedId;
                                break 2;
                            }
                        }
                    }
                }
                $result = AgentPlaygroundToolAgent::run(
                    $tenantId,
                    (string) $state['run']['conversation_id'],
                    $runId,
                    $customerId,
                    $question,
                    $history,
                    (string) ($state['run']['base_summary'] ?? ''),
                    $attachmentIds,
                    $onActivity,
                );
                self::throwIfCancelled($runId);
                if (self::hasPendingMessages($runId)) continue;
                $tokenSummary = self::summarizeTokenUsage($tokenTotals);
                $result['tokenUsage'] = $tokenSummary;
                $finalized = self::completeIfStable($tenantId, $runId, $result);
                if ($finalized === 'pending') continue;
                if ($finalized === 'cancelled') return ['status' => 'cancelled'];
                return ['status' => 'completed', 'conversationId' => $state['run']['conversation_id'], 'assistantMessageId' => $state['run']['assistant_message_id']];
            }
        } catch (Throwable $e) {
            if (self::isCancelled($runId)) {
                self::finishCancelled($tenantId, $runId);
                return ['status' => 'cancelled'];
            }
            $attempts = (int) ($job['attempts'] ?? 1);
            $maxAttempts = (int) ($job['max_attempts'] ?? 1);
            if ($attempts < $maxAttempts) {
                Database::update('agent_playground_jobs', ['status' => 'pending', 'updated_at' => Database::now()], 'id = :id AND tenant_id = :t', ['id' => $runId, 't' => $tenantId]);
                self::recordActivity($runId, [
                    'stage' => 'retry', 'status' => 'retrying', 'type' => 'activity',
                    'message' => 'A temporary response-generation issue occurred. The run will retry automatically.',
                ]);
                throw $e;
            }
            self::finishFailed($tenantId, $runId, $e->getMessage());
            throw $e;
        }
    }

    public static function heartbeat(string $jobId, string $workerId): void
    {
        if ($jobId !== '' && $workerId !== '') JobDispatcher::heartbeat($jobId, $workerId);
    }

    private static function completeIfStable(string $tenantId, string $runId, array $result): string
    {
        return Database::transaction(function () use ($tenantId, $runId, $result): string {
            $lock = Database::driver() === 'mysql' ? ' FOR UPDATE' : '';
            $run = Database::fetchOne('SELECT * FROM agent_playground_jobs WHERE id = :id AND tenant_id = :t' . $lock, ['id' => $runId, 't' => $tenantId]);
            if (!$run) throw new RuntimeException('Playground job disappeared before completion.');
            if ((int) $run['cancel_requested'] === 1) { self::finishCancelledLocked($run); return 'cancelled'; }
            if ((Database::decodeJson($run['pending_message_ids']) ?: []) !== []) return 'pending';
            if ($run['status'] === 'completed') return 'completed';

            // Publish the final reply and completed status in the same transaction.
            // Otherwise a poll can observe status=completed before the assistant
            // message has been saved, stop polling, and leave the UI on its spinner.
            $conversation = Database::fetchOne(
                'SELECT messages FROM agent_playground_conversations WHERE id = :id AND tenant_id = :t' . $lock,
                ['id' => $run['conversation_id'], 't' => $tenantId]
            );
            if (!$conversation) throw new RuntimeException('Playground conversation disappeared before completion.');
            $messages = Database::decodeJson($conversation['messages'] ?? null) ?: [];
            $foundAssistant = false;
            foreach ($messages as &$message) {
                if (($message['id'] ?? '') === $run['assistant_message_id']) {
                    $foundAssistant = true;
                    $message['text'] = (string) ($result['reply'] ?? '');
                    $message['pending'] = false;
                    $message['activityOpen'] = false;
                    $message['jobStatus'] = 'completed';
                    $message['result'] = AgentTrace::redact($result);
                    if (is_array($result['tokenUsage'] ?? null)) {
                        $message['activity'] ??= [];
                        $message['activity'][] = [
                            'type' => 'activity', 'stage' => 'token_usage_summary', 'status' => 'completed',
                            'message' => 'Total model token usage for this Playground run.',
                            'tokenUsageSummary' => AgentTrace::redact($result['tokenUsage']), 'at' => gmdate('c'),
                        ];
                    }
                }
                if (in_array((string) ($message['id'] ?? ''), Database::decodeJson($run['message_ids'] ?? null) ?: [], true)) unset($message['queued']);
            }
            unset($message);
            if (!$foundAssistant) throw new RuntimeException('Playground assistant message disappeared before completion.');
            $conversationUpdate = [
                'messages' => Database::json($messages) ?? '[]',
                'updated_at' => Database::now(),
                'conversation_summary' => mb_substr((string) ($result['conversationSummary'] ?? $run['base_summary'] ?? ''), 0, 2000),
            ];
            if (is_string($result['customerId'] ?? null) && trim($result['customerId']) !== '') {
                $conversationUpdate['customer_id'] = trim($result['customerId']);
            }
            Database::update('agent_playground_conversations', $conversationUpdate, 'id = :id AND tenant_id = :t', ['id' => $run['conversation_id'], 't' => $tenantId]);
            Database::update('agent_playground_jobs', ['status' => 'completed', 'active_key' => null, 'finished_at' => Database::now(), 'updated_at' => Database::now()], 'id = :id', ['id' => $runId]);
            return 'completed';
        });
    }

    private static function finishAssistantMessage(array $run, string $text, ?array $result, string $state, ?string $summary = null): void
    {
        self::mutateConversation((string) $run['tenant_id'], (string) $run['conversation_id'], function (array $messages) use ($run, $text, $result, $state): array {
            foreach ($messages as &$message) {
                if (($message['id'] ?? '') === $run['assistant_message_id']) {
                    $message['text'] = $text;
                    $message['pending'] = false;
                    $message['activityOpen'] = $state !== 'completed';
                    $message['jobStatus'] = $state;
                    if ($result !== null) {
                        $message['result'] = AgentTrace::redact($result);
                        if (is_array($result['tokenUsage'] ?? null)) {
                            $message['activity'] ??= [];
                            $message['activity'][] = [
                                'type' => 'activity', 'stage' => 'token_usage_summary', 'status' => 'completed',
                                'message' => 'Total model token usage for this Playground run.',
                                'tokenUsageSummary' => AgentTrace::redact($result['tokenUsage']), 'at' => gmdate('c'),
                            ];
                        }
                    }
                }
                if (in_array((string) ($message['id'] ?? ''), Database::decodeJson($run['message_ids'] ?? null) ?: [], true)) unset($message['queued']);
            }
            unset($message);
            return $messages;
        }, $summary ?? (string) ($run['base_summary'] ?? ''));
    }

    private static function finishCancelled(string $tenantId, string $runId): void
    {
        $run = Database::transaction(function () use ($tenantId, $runId): ?array {
            $lock = Database::driver() === 'mysql' ? ' FOR UPDATE' : '';
            $run = Database::fetchOne('SELECT * FROM agent_playground_jobs WHERE id = :id AND tenant_id = :t' . $lock, ['id' => $runId, 't' => $tenantId]);
            if (!$run) return null;
            self::finishCancelledLocked($run);
            return $run;
        });
        if ($run) self::finishAssistantMessage($run, 'This Primary Agent run was cancelled.', null, 'cancelled');
    }

    private static function finishCancelledLocked(array $run): void
    {
        Database::update('agent_playground_jobs', ['status' => 'cancelled', 'active_key' => null, 'cancel_requested' => 1, 'pending_message_ids' => '[]', 'finished_at' => Database::now(), 'updated_at' => Database::now()], 'id = :id', ['id' => $run['id']]);
    }

    private static function finishFailed(string $tenantId, string $runId, string $error): void
    {
        $run = Database::transaction(function () use ($tenantId, $runId): ?array {
            $lock = Database::driver() === 'mysql' ? ' FOR UPDATE' : '';
            $run = Database::fetchOne('SELECT * FROM agent_playground_jobs WHERE id = :id AND tenant_id = :t' . $lock, ['id' => $runId, 't' => $tenantId]);
            if (!$run || (int) $run['cancel_requested'] === 1) return null;
            Database::update('agent_playground_jobs', ['status' => 'failed', 'active_key' => null, 'finished_at' => Database::now(), 'updated_at' => Database::now()], 'id = :id', ['id' => $runId]);
            return $run;
        });
        if ($run) self::finishAssistantMessage($run, Config::get('APP_ENV', 'local') === 'local' ? mb_substr($error, 0, 500) : 'The Primary Agent run failed. Please try again.', null, 'failed');
    }

    private static function recordActivity(string $runId, array $event): void
    {
        $run = Database::fetchOne('SELECT tenant_id, conversation_id, assistant_message_id, base_summary FROM agent_playground_jobs WHERE id = :id', ['id' => $runId]);
        if (!$run) return;
        self::mutateConversation((string) $run['tenant_id'], (string) $run['conversation_id'], static function (array $messages) use ($run, $event): array {
            foreach ($messages as &$message) if (($message['id'] ?? '') === $run['assistant_message_id']) {
                if (($event['type'] ?? '') === 'activity') {
                    $message['activity'] ??= [];
                    $message['activity'][] = AgentTrace::redact($event);
                    $output = (array) ($event['output'] ?? []);
                    if (($event['agentId'] ?? '') === 'conversation_summarizer' && ($event['status'] ?? '') === 'completed' && is_string($output['summary'] ?? null)) $message['conversationSummary'] = $output['summary'];
                }
                break;
            }
            unset($message);
            return $messages;
        }, (string) $run['base_summary']);
    }

    private static function emptyTokenTotals(): array
    {
        return [
            'apiCalls' => 0, 'inputTokens' => 0, 'outputTokens' => 0,
            'reportedInputTokens' => 0, 'estimatedInputTokens' => 0,
            'reportedOutputTokens' => 0, 'estimatedOutputTokens' => 0,
            'inputUnknownCalls' => 0, 'outputUnknownCalls' => 0,
            'cachedInputTokens' => 0, 'cachedInputUnknownCalls' => 0,
            'reportedCachedInputTokens' => 0, 'estimatedCachedInputTokens' => 0,
            'reportedCacheWriteInputTokens' => 0, 'estimatedCacheWriteInputTokens' => 0,
            'cacheWriteUnknownCalls' => 0, 'estimatedReusablePrefixTokens' => 0,
        ];
    }

    private static function accumulateTokenUsage(array &$totals, array $event): void
    {
        if (($event['stage'] ?? '') !== 'model_call' || !is_array($event['tokenUsage'] ?? null)) return;
        $usage = $event['tokenUsage'];
        $totals['apiCalls']++;
        foreach (['input', 'output'] as $direction) {
            $tokenKey = $direction . 'Tokens';
            $sourceKey = $direction . 'Source';
            $unknownKey = $direction . 'UnknownCalls';
            if (!is_numeric($usage[$tokenKey] ?? null) || !in_array($usage[$sourceKey] ?? '', ['reported', 'estimated'], true)) {
                $totals[$unknownKey]++;
                continue;
            }
            $count = max(0, (int) $usage[$tokenKey]);
            $totals[$tokenKey] += $count;
            $bucket = ($usage[$sourceKey] === 'reported' ? 'reported' : 'estimated') . ucfirst($direction) . 'Tokens';
            $totals[$bucket] += $count;
        }
        if (!is_numeric($usage['cachedInputTokens'] ?? null) || !in_array($usage['cachedInputSource'] ?? '', ['reported', 'estimated'], true)) $totals['cachedInputUnknownCalls']++;
        else {
            $count = max(0, (int) $usage['cachedInputTokens']);
            $totals['cachedInputTokens'] += $count;
            $totals[$usage['cachedInputSource'] . 'CachedInputTokens'] += $count;
        }
        if (!is_numeric($usage['cacheWriteInputTokens'] ?? null) || !in_array($usage['cacheWriteInputSource'] ?? '', ['reported', 'estimated'], true)) $totals['cacheWriteUnknownCalls']++;
        else $totals[$usage['cacheWriteInputSource'] . 'CacheWriteInputTokens'] += max(0, (int) $usage['cacheWriteInputTokens']);
        $totals['estimatedReusablePrefixTokens'] += max(0, (int) ($usage['estimatedReusablePrefixTokens'] ?? 0));
    }

    private static function summarizeTokenUsage(array $totals): array
    {
        return $totals + ['unit' => 'tokens'];
    }

    private static function mutateConversation(string $tenantId, string $conversationId, callable $mutator, ?string $summary = null): void
    {
        Database::transaction(function () use ($tenantId, $conversationId, $mutator, $summary): void {
            $lock = Database::driver() === 'mysql' ? ' FOR UPDATE' : '';
            $row = Database::fetchOne('SELECT messages, conversation_summary FROM agent_playground_conversations WHERE id = :id AND tenant_id = :t' . $lock, ['id' => $conversationId, 't' => $tenantId]);
            if (!$row) return;
            $messages = $mutator(Database::decodeJson($row['messages']) ?: []);
            $data = ['messages' => Database::json($messages) ?? '[]', 'updated_at' => Database::now()];
            if ($summary !== null) $data['conversation_summary'] = mb_substr($summary, 0, 2000);
            Database::update('agent_playground_conversations', $data, 'id = :id AND tenant_id = :t', ['id' => $conversationId, 't' => $tenantId]);
        });
    }

    private static function loadRunConversation(string $tenantId, string $runId): array
    {
        $run = Database::fetchOne('SELECT * FROM agent_playground_jobs WHERE id = :id AND tenant_id = :t', ['id' => $runId, 't' => $tenantId]);
        if (!$run) throw new RuntimeException('Playground job not found');
        $conversation = Database::fetchOne('SELECT * FROM agent_playground_conversations WHERE id = :id AND tenant_id = :t', ['id' => $run['conversation_id'], 't' => $tenantId]);
        if (!$conversation) throw new RuntimeException('Playground conversation not found');
        return ['run' => $run, 'conversation' => $conversation, 'messages' => Database::decodeJson($conversation['messages']) ?: []];
    }

    private static function hasPendingMessages(string $runId): bool
    {
        $run = Database::fetchOne('SELECT pending_message_ids FROM agent_playground_jobs WHERE id = :id', ['id' => $runId]);
        return (Database::decodeJson($run['pending_message_ids'] ?? null) ?: []) !== [];
    }

    private static function throwIfCancelled(string $runId): void
    {
        if (self::isCancelled($runId)) throw new RuntimeException('playground_job_cancelled');
    }

    private static function isCancelled(string $runId): bool
    {
        $run = Database::fetchOne('SELECT cancel_requested FROM agent_playground_jobs WHERE id = :id', ['id' => $runId]);
        return !$run || (int) $run['cancel_requested'] === 1;
    }

    private static function insertUserMessage(array $messages, string $beforeAssistantId, string $messageId, string $text, array $attachments, bool $queued): array
    {
        $entry = ['id' => $messageId, 'role' => 'user', 'text' => $text, 'attachments' => $attachments];
        if ($queued) $entry['queued'] = true;
        if ($beforeAssistantId !== '') foreach ($messages as $i => $message) if (($message['id'] ?? '') === $beforeAssistantId) { array_splice($messages, $i, 0, [$entry]); return $messages; }
        $messages[] = $entry;
        return $messages;
    }

    private static function saveConversation(string $conversationId, string $tenantId, ?string $customerId, string $question, array $messages, string $summary): void
    {
        Database::update('agent_playground_conversations', [
            'customer_id' => $customerId ?: null, 'title' => mb_substr($question, 0, 255),
            'messages' => Database::json($messages) ?? '[]', 'conversation_summary' => mb_substr($summary, 0, 2000), 'updated_at' => Database::now(),
        ], 'id = :id AND tenant_id = :t', ['id' => $conversationId, 't' => $tenantId]);
    }

    private static function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        $hex = bin2hex($bytes);
        return substr($hex, 0, 8) . '-' . substr($hex, 8, 4) . '-' . substr($hex, 12, 4) . '-' . substr($hex, 16, 4) . '-' . substr($hex, 20);
    }
}
