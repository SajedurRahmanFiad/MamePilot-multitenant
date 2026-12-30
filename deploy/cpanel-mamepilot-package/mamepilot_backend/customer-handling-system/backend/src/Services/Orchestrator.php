<?php
declare(strict_types=1);

/**
 * MessageProcessor â€” the end-to-end inbound pipeline (mirrors the original
 * orchestrator):
 *  1 validate tenant  2 dedupe  3 resolve customer  4 resolve conversation
 *  5 save inbound     6 attachments  7 context (memory+history)
 *  8 knowledge retrieval  9 build prompt  10 LLM  11 moderation/rules
 *  12 save reply  13 usage/audit  14 memory update  15 follow-up jobs
 */
final class Orchestrator
{
    private const MAX_BUFFERED_INBOUND_MESSAGES = 9;
    private const MAX_BUFFERED_ATTACHMENTS = 10;
    private const CHANNEL_TYPING_REFRESH_SECONDS = 15;

    private static function sourceChannel(array $payload, string $channel): string
    {
        $sourceChannel = (string) ($payload['sourceChannel'] ?? '');
        if (in_array($sourceChannel, ['whatsapp', 'facebook', 'instagram'], true)) return $sourceChannel;
        return in_array($channel, ['whatsapp', 'instagram'], true) ? $channel : 'facebook';
    }

    /** Entry: ingest payload (API or webhook-normalized). */
    public static function processInbound(string $tenantId, array $payload): array
    {
        $startedAt = microtime(true);

        $tenant = Database::fetchOne('SELECT * FROM tenants WHERE id = :id', ['id' => $tenantId]);
        if (!$tenant) throw new RuntimeException('Tenant not found');
        if ($tenant['status'] !== 'active') throw new RuntimeException('Tenant suspended');

        $requestedChannel = (string) ($payload['channel'] ?? 'whatsapp');
        $channel = in_array($requestedChannel, ['messenger', 'instagram', 'whatsapp'], true) ? $requestedChannel : 'whatsapp';
        $sourceChannel = self::sourceChannel($payload, $channel);
        $text = trim((string) ($payload['text'] ?? $payload['message'] ?? ''));
        $externalId = (string) ($payload['externalMessageId'] ?? '');
        $senderName = trim((string) ($payload['senderName'] ?? 'Customer'));
        $resumeRunId = null;
        $resumeInbound = null;

        // Step 2: duplicate detection
        if ($externalId !== '') {
            $dup = Database::fetchOne(
                "SELECT m.id, m.text, m.created_at, c.id AS conv_id, c.customer_id FROM messages m JOIN conversations c ON c.id = m.conversation_id
                 WHERE m.tenant_id = :t AND m.external_message_id = :e LIMIT 1", ['t' => $tenantId, 'e' => $externalId]);
            if ($dup) {
                $incomplete = Database::fetchOne("SELECT * FROM orchestration_runs WHERE tenant_id = :t AND conversation_id = :c AND inbound_message_id = :m ORDER BY created_at DESC LIMIT 1", ['t' => $tenantId, 'c' => $dup['conv_id'], 'm' => $dup['id']]);
                if ($incomplete && empty($incomplete['reply_message_id'])) {
                    $savedReply = Database::fetchOne("SELECT id, text, ai_status_decision FROM messages WHERE tenant_id = :t AND conversation_id = :c AND sender = 'ai' AND created_at >= :at ORDER BY created_at ASC LIMIT 1", ['t' => $tenantId, 'c' => $dup['conv_id'], 'at' => $dup['created_at']]);
                    if ($savedReply) {
                        $savedDecision = ($savedReply['ai_status_decision'] ?? '') === 'suggestion' ? 'suggestion' : 'send';
                        Database::update('orchestration_runs', ['status' => 'completed', 'decision' => $savedDecision, 'reply_message_id' => $savedReply['id']], 'id = :id AND tenant_id = :t AND reply_message_id IS NULL', ['id' => $incomplete['id'], 't' => $tenantId]);
                        return ['duplicate' => true, 'conversationId' => $dup['conv_id'], 'previousReply' => $savedDecision === 'suggestion' ? null : $savedReply['text']];
                    }
                }
                $staleBefore = date('Y-m-d H:i:s', time() - 600);
                $resumable = false;
                if (!$incomplete) $resumable = (string) $dup['created_at'] <= $staleBefore;
                elseif (empty($incomplete['reply_message_id'])) $resumable = $incomplete['status'] === 'failed'
                    || (in_array($incomplete['status'], ['running', 'completed'], true) && (string) $incomplete['created_at'] <= $staleBefore);
                if ($resumable) {
                    if (!$incomplete) {
                        $resumeInbound = $dup;
                        $text = (string) $dup['text'];
                    } else {
                        $claim = Database::run("UPDATE orchestration_runs SET status = 'resuming', created_at = :now WHERE id = :id AND tenant_id = :t AND reply_message_id IS NULL AND (status = 'failed' OR (status IN ('running','completed') AND created_at <= :stale))", ['now' => Database::now(), 'id' => $incomplete['id'], 't' => $tenantId, 'stale' => $staleBefore]);
                        if ($claim->rowCount() > 0) {
                            $resumeRunId = (string) $incomplete['id'];
                            $resumeInbound = $dup;
                            $text = (string) $dup['text'];
                        }
                    }
                }
                if ($resumeInbound === null) {
                    $last = Database::fetchOne("SELECT text FROM messages WHERE tenant_id = :t AND conversation_id = :c AND sender != 'customer' AND created_at >= :at ORDER BY created_at DESC LIMIT 1", ['t' => $tenantId, 'c' => $dup['conv_id'], 'at' => $dup['created_at']]);
                    return ['duplicate' => true, 'conversationId' => $dup['conv_id'], 'previousReply' => $last['text'] ?? null, 'processing' => (bool) ($incomplete && empty($incomplete['reply_message_id']))];
                }
            }
        }

        // Step 3: resolve/create customer
        $customer = $resumeInbound
            ? (Database::fetchOne('SELECT * FROM customers WHERE tenant_id = :t AND id = :id', ['t' => $tenantId, 'id' => $resumeInbound['customer_id']]) ?? throw new RuntimeException('Retry customer context not found in this tenant.'))
            : self::resolveCustomer($tenantId, $channel, $payload);
        if ($senderName !== '' && $customer['name'] === 'Unknown Customer' && $senderName !== 'Customer') {
            Database::update('customers', ['name' => $senderName], 'id = :id', ['id' => $customer['id']]);
        }

        // Step 4: resolve/create conversation
        $conversation = $resumeInbound
            ? (Database::fetchOne('SELECT * FROM conversations WHERE tenant_id = :t AND id = :id AND customer_id = :c', ['t' => $tenantId, 'id' => $resumeInbound['conv_id'], 'c' => $customer['id']]) ?? throw new RuntimeException('Retry conversation context not found in this tenant.'))
            : self::resolveConversation($tenantId, $customer, $channel);

        // Serialize turns per conversation. Messages arriving during an active
        // run are buffered so that run can answer them together.
        $processingToken = Util::id('proc');
        $staleLockBefore = date('Y-m-d H:i:s', time() - 1800);
        $processingClaim = Database::run(
            'UPDATE conversations SET ai_processing_token = :token, ai_processing_started_at = :started
             WHERE id = :id AND tenant_id = :tenant AND (ai_processing_token IS NULL OR ai_processing_started_at IS NULL OR ai_processing_started_at < :stale)',
            ['token' => $processingToken, 'started' => Database::now(), 'id' => $conversation['id'], 'tenant' => $tenantId, 'stale' => $staleLockBefore]
        );
        if ($processingClaim->rowCount() !== 1) {
            if (self::appendProcessingMessage($tenantId, (string) $conversation['id'], $payload)) {
                return ['conversationId' => $conversation['id'], 'queued' => true, 'processing' => true, 'combined' => true];
            }
            JobDispatcher::dispatch('process_message', $payload, $tenantId, 2, 5);
            return ['conversationId' => $conversation['id'], 'queued' => true, 'processing' => true];
        }

        $processingFinished = false;
        $channelContactId = trim((string) ($payload['channelContactId'] ?? ''));
        $channelPresenceStarted = false;
        $replyDeliveryPending = false;
        try {

        // Step 5: save inbound message
        $inboundId = $resumeInbound ? (string) $resumeInbound['id'] : Util::id('msg');
        if (!$resumeInbound) Database::insert('messages', [
            'id' => $inboundId,
            'tenant_id' => $tenantId,
            'conversation_id' => $conversation['id'],
            'sender' => 'customer',
            'source_channel' => $sourceChannel,
            'source_account_id' => trim((string) ($payload['sourceAccountId'] ?? '')) ?: null,
            'source_account_name' => trim((string) ($payload['sourceAccountName'] ?? '')) ?: null,
            'sender_name' => $customer['name'] !== 'Unknown Customer' ? $customer['name'] : ($senderName ?: 'Customer'),
            'text' => $text,
            'delivery_state' => 'delivered',
            'external_message_id' => $externalId ?: null,
        ]);

        // Step 6: attachments
        foreach (($resumeInbound ? [] : ($payload['attachments'] ?? [])) as $att) {
            if (!is_array($att)) continue;
            Database::insert('message_attachments', [
                'id' => Util::id('att'),
                'message_id' => $inboundId,
                'tenant_id' => $tenantId,
            ] + self::attachmentStorageRecord($att));
        }

        if ($resumeInbound) $conversation['summary'] = (string) ($conversation['summary'] ?? '');

        // Human-controlled or explicitly handed off: persist the inbound message but never answer.
        if (!empty($conversation['handoff']) || $conversation['ai_status'] !== 'active') {
            $bufferedTurns = self::persistBufferedMessages($tenantId, $conversation, $customer, $processingToken);
            self::clearProcessingBuffer($tenantId, (string) $conversation['id'], $processingToken);
            $processingFinished = true;
            return self::suppressInboundReply($tenantId, $conversation, $inboundId, $text, inboundCount: count($bufferedTurns) + 1);
        }

        // Do not refresh agent context for inbound messages received during a handoff.
        if (!$resumeInbound) $conversation['summary'] = self::refreshConversationSummary($tenantId, $conversation, $inboundId);

        // Wallet guard: if balance is below price, fall back to safe non-AI message.
        $agentCfg = AgentConfigService::liveConfig($tenantId);
        $mode = $agentCfg['mode'] ?? 'automatic';
        if ($mode === 'disabled') {
            self::persistBufferedMessages($tenantId, $conversation, $customer, $processingToken);
            self::clearProcessingBuffer($tenantId, (string) $conversation['id'], $processingToken);
            $processingFinished = true;
            return ['conversationId' => $conversation['id'], 'inboundMessageId' => $inboundId, 'reply' => null, 'agentDisabled' => true];
        }

        $processingTurns = [[
            'id' => $inboundId,
            'text' => $text,
            'channelSourceMessageId' => (string) ($payload['_channelSourceMessageId'] ?? ''),
        ]];
        $bufferedTurns = self::persistBufferedMessages($tenantId, $conversation, $customer, $processingToken);
        foreach ($bufferedTurns as $turn) $processingTurns[] = $turn;
        if (count($processingTurns) > 1) {
            $lastTurn = $processingTurns[count($processingTurns) - 1];
            $conversation['summary'] = self::refreshConversationSummary($tenantId, $conversation, (string) $lastTurn['id']);
        }

        $inboundIds = array_values(array_unique(array_map(static fn(array $turn): string => (string) $turn['id'], $processingTurns)));
        $text = self::combinedInboundText($processingTurns);
        $recentMessages = self::recentMessagesExcluding($conversation['id'], $inboundIds);
        $attachmentIds = self::attachmentIdsForMessages($tenantId, $inboundIds);
        $agentContext = [
            'summary' => (string) ($conversation['summary'] ?? ''),
            'recentMessages' => $recentMessages,
            'resumeRunId' => $resumeRunId,
            'attachmentIds' => $attachmentIds,
            'replyContext' => self::replyContext($channel, $payload),
        ];

        if ($channelContactId !== '') {
            MamePilotChannelSyncService::notifyAgentProcessingStarted($channel, $channelContactId);
            $channelPresenceStarted = true;
        }
        $lastTypingRefreshAt = microtime(true);
        $refreshTypingIndicator = $channelPresenceStarted
            ? static function () use (&$lastTypingRefreshAt, $channel, $channelContactId): void {
                if (microtime(true) - $lastTypingRefreshAt < self::CHANNEL_TYPING_REFRESH_SECONDS) return;
                MamePilotChannelSyncService::refreshAgentTypingIndicator($channel, $channelContactId);
                $lastTypingRefreshAt = microtime(true);
            }
            : null;

        try {
            $agentWork = AgentPlaygroundToolAgent::runLive($tenantId, $conversation, $customer, $text, $inboundId, $agentContext, $mode, $refreshTypingIndicator);
        } catch (Throwable $e) {
            Database::update('orchestration_runs', ['status' => 'failed', 'error_message' => mb_substr($e->getMessage(), 0, 500)], 'tenant_id = :t AND conversation_id = :c AND inbound_message_id = :m AND status IN (:running,:resuming)', ['t' => $tenantId, 'c' => $conversation['id'], 'm' => $inboundId, 'running' => 'running', 'resuming' => 'resuming']);
            throw $e;
        }

        while (true) {
            if ($channelContactId !== '' && !empty($payload['_channelSourceMessageAt'])) {
                if (!empty($result['pendingMessages'])) {
                    self::queueChannelMessagesSafely($tenantId, (string) $conversation['id'], $payload);
                } else {
                    self::collectChannelMessagesUntilQuiet($tenantId, (string) $conversation['id'], $payload);
                }
            }
            $bufferedTurns = self::persistBufferedMessages($tenantId, $conversation, $customer, $processingToken);
            $newTurns = array_values(array_filter(
                $bufferedTurns,
                static fn(array $turn): bool => !in_array((string) $turn['id'], $inboundIds, true),
            ));
            if ($newTurns !== []) {
                foreach ($newTurns as $turn) {
                    $processingTurns[] = $turn;
                    $inboundIds[] = (string) $turn['id'];
                }
                $lastTurn = $processingTurns[count($processingTurns) - 1];
                $text = self::combinedInboundText($processingTurns);
                $recentMessages = self::recentMessagesExcluding($conversation['id'], $inboundIds);
                $attachmentIds = self::attachmentIdsForMessages($tenantId, $inboundIds);
                $liveState = Database::fetchOne(
                    'SELECT handoff, ai_status, handover_reason FROM conversations WHERE id = :id AND tenant_id = :t',
                    ['id' => $conversation['id'], 't' => $tenantId],
                );
                if (!$liveState) throw new RuntimeException('Conversation state could not be reloaded before combining inbound messages.');
                if (!empty($liveState['handoff']) || $liveState['ai_status'] !== 'active') {
                    self::clearProcessingBuffer($tenantId, (string) $conversation['id'], $processingToken);
                    $processingFinished = true;
                    return self::suppressInboundReply(
                        $tenantId,
                        $conversation,
                        $inboundId,
                        $text,
                        (string) $agentWork['runId'],
                        !empty($liveState['handoff']),
                        !empty($agentWork['handoffActivated']),
                        (string) ($agentWork['handover'] ?? $liveState['handover_reason'] ?? 'Staff review requested.'),
                        (string) $customer['name'],
                        count($inboundIds),
                        trim((string) ($agentWork['handoffReply'] ?? '')) ?: self::failureReply($agentCfg, $customer, $recentMessages, $text),
                    );
                }
                $conversation['summary'] = self::refreshConversationSummary($tenantId, $conversation, (string) $lastTurn['id']);
                Database::update('orchestration_runs', ['status' => 'resuming'], 'id = :id AND tenant_id = :t', ['id' => $agentWork['runId'], 't' => $tenantId]);
                $agentContext = [
                    'summary' => (string) ($conversation['summary'] ?? ''),
                    'recentMessages' => $recentMessages,
                    'resumeRunId' => (string) $agentWork['runId'],
                    'attachmentIds' => $attachmentIds,
                    'replyContext' => self::replyContext($channel, $payload),
                ];
                try {
                    $agentWork = AgentPlaygroundToolAgent::runLive($tenantId, $conversation, $customer, $text, $inboundId, $agentContext, $mode, $refreshTypingIndicator);
                } catch (Throwable $e) {
                    Database::update('orchestration_runs', ['status' => 'failed', 'error_message' => mb_substr($e->getMessage(), 0, 500)], 'id = :id', ['id' => $agentWork['runId']]);
                    throw $e;
                }
                continue;
            }

            $liveState = Database::fetchOne(
                'SELECT handoff, ai_status, handover_reason FROM conversations WHERE id = :id AND tenant_id = :t',
                ['id' => $conversation['id'], 't' => $tenantId],
            );
            if (!$liveState) throw new RuntimeException('Conversation state could not be reloaded before generating a reply.');
            if (!empty($liveState['handoff']) || $liveState['ai_status'] !== 'active') {
                self::clearProcessingBuffer($tenantId, (string) $conversation['id'], $processingToken);
                $processingFinished = true;
                return self::suppressInboundReply(
                    $tenantId,
                    $conversation,
                    $inboundId,
                    $text,
                    (string) $agentWork['runId'],
                    !empty($liveState['handoff']),
                    !empty($agentWork['handoffActivated']),
                    (string) ($agentWork['handover'] ?? $liveState['handover_reason'] ?? 'Staff review requested.'),
                    (string) $customer['name'],
                    count($inboundIds),
                    trim((string) ($agentWork['handoffReply'] ?? '')) ?: self::failureReply($agentCfg, $customer, $recentMessages, $text),
                );
            }
            try {
                $result = self::generate($tenantId, $tenant, $customer, $conversation, $text, $inboundId, $agentCfg, $agentWork, $inboundIds, $processingToken);
            } catch (Throwable $e) {
                Database::update('orchestration_runs', ['status' => 'failed', 'error_message' => mb_substr($e->getMessage(), 0, 500)], 'id = :id', ['id' => $agentWork['runId']]);
                throw $e;
            }
            if ($channelContactId !== '' && !empty($payload['_channelSourceMessageAt'])) {
                self::queueChannelMessagesSafely($tenantId, (string) $conversation['id'], $payload);
            }
            if (!empty($result['pendingMessages'])) continue;
            if (self::reopenFinalizedReplyForBufferedMessages($tenantId, (string) $conversation['id'], $processingToken, (string) ($result['replyMessageId'] ?? ''))) continue;
            break;
        }
        if (!empty($result['suppressed'])) {
            $liveState = Database::fetchOne(
                'SELECT handoff, ai_status, handover_reason FROM conversations WHERE id = :id AND tenant_id = :t',
                ['id' => $conversation['id'], 't' => $tenantId],
            );
            if (!$liveState) throw new RuntimeException('Conversation state could not be reloaded after reply suppression.');
            self::clearProcessingBuffer($tenantId, (string) $conversation['id'], $processingToken);
            $processingFinished = true;
            return self::suppressInboundReply(
                $tenantId,
                $conversation,
                $inboundId,
                $text,
                (string) $agentWork['runId'],
                !empty($liveState['handoff']),
                !empty($agentWork['handoffActivated']),
                (string) ($liveState['handover_reason'] ?? 'Staff review requested.'),
                (string) $customer['name'],
                count($inboundIds),
                trim((string) ($agentWork['handoffReply'] ?? '')) ?: self::failureReply($agentCfg, $customer, $recentMessages, $text),
            );
        }
        $processingFinished = true;
        ConversationAgentOrchestrator::finish($agentWork['runId'], !empty($result['suggestionMode']) ? 'suggestion' : ($result['handoff'] ? 'handoff' : ($result['clarify'] ? 'clarify' : 'send')), (float) $result['confidence'], $result['replyMessageId']);
        $latencyMs = (int) round((microtime(true) - $startedAt) * 1000);

        // Step 13: usage
        UsageService::logTurn($tenantId, $conversation['id'], $result['replyMessageId'], $result['modelId'], $result['provider'], $result['inputTokens'], $result['outputTokens'], $latencyMs);

        // Step 14: memory extraction (cheap heuristics)

        // Update conversation rollups
        $firstResponse = $conversation['first_response_at'] ?: Database::now();
        $rollups = [
            'last_message_preview' => mb_substr($result['replyText'], 0, 250),
            'last_message_at' => Database::now(),
            'first_response_at' => $firstResponse,
        ];
        if ($result['handoff']) {
            $rollups['status'] = 'needs_human';
            $rollups['handover_reason'] = $result['handoffReason'] ?? 'Low confidence';
            $rollups['handoff'] = 1;
            Database::update('conversations', $rollups + ['ai_status' => 'paused'], 'id = :id AND tenant_id = :t', ['id' => $conversation['id'], 't' => $tenantId]);
        } else {
            Database::update('conversations', $rollups, 'id = :id AND tenant_id = :t', ['id' => $conversation['id'], 't' => $tenantId]);
        }

        if ($result['handoff']) {
            UsageService::bumpHandoff($tenantId);
            NotificationsService::notifyHandoff($tenantId, $conversation['id'], $customer['name'], $result['handoffReason'] ?? 'Escalated');
            $escaped = null;
            JobDispatcher::dispatch('deliver_delayed_reply', ['conversationId' => $conversation['id']], $tenantId, 8, 5);
        } else {
            // charge wallet per AI message
            if (!WalletService::chargeMessage($tenantId)) {
                Database::insert('notifications', [
                    'id' => Util::id('ntf'),
                    'tenant_id' => $tenantId,
                    'title' => 'Wallet balance too low',
                    'message' => 'Wallet balance is below the per-message price. Top up to keep AI automation running.',
                    'type' => 'urgent',
                    'source_module' => 'Billing',
                ]);
            }
        }

        AuditService::log($tenantId, 'tool_call_executed', 'AI reply generated', 'Generated AI reply with confidence ' . $result['confidence'], 'success', [
            'target' => $conversation['id'],
            'confidence' => $result['confidence'],
            'model' => $result['modelId'],
        ], null);

        $replyDeliveryPending = empty($result['suggestionMode']) && trim((string) $result['replyText']) !== '';
        return [
            'conversationId' => $conversation['id'],
            'inboundMessageId' => $inboundId,
            'replyMessageId' => $result['replyMessageId'],
            'reply' => !empty($result['suggestionMode']) ? null : $result['replyText'],
            'draftReply' => !empty($result['suggestionMode']) ? $result['replyText'] : null,
            'confidence' => $result['confidence'],
            'handoff' => $result['handoff'],
            'status' => !empty($result['suggestionMode']) ? 'suggestion' : ($result['handoff'] ? 'send' : ($result['clarify'] ? 'clarify' : 'send')),
            'sources' => $result['sources'],
            'orchestrationRunId' => $agentWork['runId'],
            'coalescedSourceMessageIds' => array_values(array_unique(array_filter(array_map(
                static fn(array $turn): string => (string) ($turn['channelSourceMessageId'] ?? ''),
                array_slice($processingTurns, 1),
            )))),
        ];
        } finally {
            if ($channelPresenceStarted && !$replyDeliveryPending) {
                MamePilotChannelSyncService::notifyAgentProcessingFinished($channel, $channelContactId);
            }
            self::releaseProcessingLease($tenantId, (string) $conversation['id'], $processingToken, $processingFinished);
        }
    }

    private static function attachmentStorageRecord(array $attachment): array
    {
        $url = trim((string) ($attachment['url'] ?? ''));
        $insights = is_array($attachment['insights'] ?? null) ? $attachment['insights'] : [];
        if (strlen($url) > 255) {
            $insights['_sourceUrl'] = $url;
            $url = '';
        }

        $type = $attachment['type'] ?? '';
        return [
            'type' => in_array($type, ['image', 'audio', 'file'], true) ? $type : 'file',
            'url' => $url,
            'name' => mb_substr((string) ($attachment['name'] ?? 'attachment'), 0, 200),
            'size' => $attachment['size'] ?? null,
            'duration' => $attachment['duration'] ?? null,
            'insights' => Database::json($insights),
        ];
    }

    private static function queueChannelMessagesSafely(string $tenantId, string $conversationId, array $payload): int
    {
        try {
            return MamePilotChannelSyncService::queuePendingMessagesForActiveTurn($tenantId, $conversationId, $payload);
        } catch (Throwable $error) {
            error_log('[Inbox coalescing] Could not collect new channel messages: ' . mb_substr($error->getMessage(), 0, 300));
            return 0;
        }
    }

    private static function collectChannelMessagesUntilQuiet(string $tenantId, string $conversationId, array $payload): void
    {
        $startedAt = microtime(true);
        $quietSince = $startedAt;
        $quietWindowSeconds = 0.8;
        $maximumWaitSeconds = 3.0;
        do {
            $added = self::queueChannelMessagesSafely($tenantId, $conversationId, $payload);
            if ($added > 0) $quietSince = microtime(true);
            if (microtime(true) - $quietSince >= $quietWindowSeconds || microtime(true) - $startedAt >= $maximumWaitSeconds) break;
            usleep(200_000);
        } while (true);
    }

    private static function appendProcessingMessage(string $tenantId, string $conversationId, array $payload): bool
    {
        return Database::transaction(static function () use ($tenantId, $conversationId, $payload): bool {
            $query = 'SELECT ai_processing_token, ai_processing_started_at, ai_processing_buffer, handoff, ai_status FROM conversations WHERE id = :id AND tenant_id = :t';
            if (Database::driver() === 'mysql') $query .= ' FOR UPDATE';
            $conversation = Database::fetchOne($query, ['id' => $conversationId, 't' => $tenantId]);
            $staleBefore = date('Y-m-d H:i:s', time() - 1800);
            if (!$conversation
                || empty($conversation['ai_processing_token'])
                || empty($conversation['ai_processing_started_at'])
                || (string) $conversation['ai_processing_started_at'] < $staleBefore
                || !empty($conversation['handoff'])
                || ($conversation['ai_status'] ?? '') !== 'active') return false;

            $externalId = trim((string) ($payload['externalMessageId'] ?? ''));
            if ($externalId !== '') {
                $existing = Database::fetchOne(
                    'SELECT id FROM messages WHERE tenant_id = :t AND external_message_id = :e LIMIT 1',
                    ['t' => $tenantId, 'e' => $externalId],
                );
                if ($existing) return true;
            }

            $buffer = Database::decodeJson($conversation['ai_processing_buffer'] ?? null) ?: [];
            if (is_array($buffer[0] ?? null) && !empty($buffer[0]['_deliveryReady'])) return false;
            $finalizing = null;
            if (self::isFinalizingProcessingBuffer($buffer)) $finalizing = array_shift($buffer);
            if (count($buffer) >= self::MAX_BUFFERED_INBOUND_MESSAGES) return false;
            $attachmentCount = count((array) ($payload['attachments'] ?? []));
            foreach ($buffer as $item) $attachmentCount += count((array) ($item['attachments'] ?? []));
            if ($attachmentCount > self::MAX_BUFFERED_ATTACHMENTS) return false;
            foreach ($buffer as $item) {
                if ($externalId !== '' && (string) ($item['externalMessageId'] ?? '') === $externalId) return true;
            }
            $payload['_bufferId'] = Util::id('inbound');
            $buffer[] = $payload;
            if ($finalizing !== null) array_unshift($buffer, $finalizing);
            Database::update(
                'conversations',
                ['ai_processing_buffer' => Database::json($buffer)],
                'id = :id AND tenant_id = :t AND ai_processing_token = :token',
                ['id' => $conversationId, 't' => $tenantId, 'token' => $conversation['ai_processing_token']],
            );
            return true;
        });
    }

    /** Reopen an unsent reply if a customer message arrived during reply finalization. */
    private static function reopenFinalizedReplyForBufferedMessages(string $tenantId, string $conversationId, string $processingToken, string $replyMessageId): bool
    {
        if ($replyMessageId === '') return false;
        return Database::transaction(static function () use ($tenantId, $conversationId, $processingToken, $replyMessageId): bool {
            $query = 'SELECT ai_processing_token, ai_processing_buffer FROM conversations WHERE id = :id AND tenant_id = :t';
            if (Database::driver() === 'mysql') $query .= ' FOR UPDATE';
            $row = Database::fetchOne($query, ['id' => $conversationId, 't' => $tenantId]);
            if (!$row || ($row['ai_processing_token'] ?? '') !== $processingToken) return false;
            $buffer = Database::decodeJson($row['ai_processing_buffer'] ?? null) ?: [];
            if (!self::isFinalizingProcessingBuffer($buffer)) return false;
            $marker = array_shift($buffer);
            if ((string) ($marker['replyMessageId'] ?? '') !== $replyMessageId) return false;
            if ($buffer === []) {
                Database::update('conversations', ['ai_processing_buffer' => Database::json([['_deliveryReady' => true, 'replyMessageId' => $replyMessageId]])], 'id = :id AND tenant_id = :t AND ai_processing_token = :token', ['id' => $conversationId, 't' => $tenantId, 'token' => $processingToken]);
                return false;
            }
            Database::run('DELETE FROM message_sources WHERE tenant_id = :t AND message_id = :m', ['t' => $tenantId, 'm' => $replyMessageId]);
            Database::run('DELETE FROM messages WHERE tenant_id = :t AND conversation_id = :c AND id = :m AND sender = :sender', ['t' => $tenantId, 'c' => $conversationId, 'm' => $replyMessageId, 'sender' => 'ai']);
            Database::update('conversations', ['ai_processing_buffer' => Database::json(array_values($buffer))], 'id = :id AND tenant_id = :t AND ai_processing_token = :token', ['id' => $conversationId, 't' => $tenantId, 'token' => $processingToken]);
            return true;
        });
    }

    /** Persist queued arrivals once, while retaining them until the combined reply commits. */
    private static function persistBufferedMessages(string $tenantId, array $conversation, array $customer, string $processingToken): array
    {
        return Database::transaction(static function () use ($tenantId, $conversation, $customer, $processingToken): array {
            $query = 'SELECT ai_processing_token, ai_processing_buffer FROM conversations WHERE id = :id AND tenant_id = :t';
            if (Database::driver() === 'mysql') $query .= ' FOR UPDATE';
            $row = Database::fetchOne($query, ['id' => $conversation['id'], 't' => $tenantId]);
            if (!$row || ($row['ai_processing_token'] ?? '') !== $processingToken) return [];
            $buffer = Database::decodeJson($row['ai_processing_buffer'] ?? null) ?: [];
            $turns = [];
            $changed = false;
            $finalizing = [];
            $buffer = array_values(array_filter($buffer, static function ($entry) use (&$finalizing): bool {
                if (is_array($entry) && (!empty($entry['_finalizing']) || !empty($entry['_deliveryReady']))) { $finalizing[] = $entry; return false; }
                return true;
            }));
            foreach ($buffer as &$entry) {
                if (!is_array($entry)) throw new RuntimeException('An inbox processing buffer entry is malformed.');
                $messageId = (string) ($entry['_savedMessageId'] ?? '');
                if ($messageId === '') {
                    $externalId = trim((string) ($entry['externalMessageId'] ?? ''));
                    $existing = $externalId !== '' ? Database::fetchOne(
                        'SELECT id FROM messages WHERE tenant_id = :t AND external_message_id = :e LIMIT 1',
                        ['t' => $tenantId, 'e' => $externalId],
                    ) : null;
                    $messageId = (string) ($existing['id'] ?? Util::id('msg'));
                    if (!$existing) {
                        Database::insert('messages', [
                            'id' => $messageId,
                            'tenant_id' => $tenantId,
                            'conversation_id' => $conversation['id'],
                            'sender' => 'customer',
                            'source_channel' => self::sourceChannel($entry, (string) ($conversation['channel'] ?? '')),
                            'source_account_id' => trim((string) ($entry['sourceAccountId'] ?? '')) ?: null,
                            'source_account_name' => trim((string) ($entry['sourceAccountName'] ?? '')) ?: null,
                            'sender_name' => $customer['name'] !== 'Unknown Customer'
                                ? $customer['name']
                                : (trim((string) ($entry['senderName'] ?? 'Customer')) ?: 'Customer'),
                            'text' => trim((string) ($entry['text'] ?? $entry['message'] ?? '')),
                            'delivery_state' => 'delivered',
                            'external_message_id' => $externalId !== '' ? $externalId : null,
                        ]);
                        foreach ((array) ($entry['attachments'] ?? []) as $attachment) {
                            if (!is_array($attachment)) continue;
                            Database::insert('message_attachments', [
                                'id' => Util::id('att'),
                                'message_id' => $messageId,
                                'tenant_id' => $tenantId,
                            ] + self::attachmentStorageRecord($attachment));
                        }
                    }
                    $entry['_savedMessageId'] = $messageId;
                    $changed = true;
                }
                $turns[] = [
                    'id' => $messageId,
                    'text' => trim((string) ($entry['text'] ?? $entry['message'] ?? '')),
                    'channelSourceMessageId' => (string) ($entry['_channelSourceMessageId'] ?? ''),
                ];
            }
            unset($entry);
            if ($changed) {
                Database::update(
                    'conversations',
                    ['ai_processing_buffer' => Database::json(array_merge($finalizing, $buffer))],
                    'id = :id AND tenant_id = :t AND ai_processing_token = :token',
                    ['id' => $conversation['id'], 't' => $tenantId, 'token' => $processingToken],
                );
            }
            return $turns;
        });
    }

    private static function clearProcessingBuffer(string $tenantId, string $conversationId, string $processingToken): void
    {
        Database::update(
            'conversations',
            ['ai_processing_buffer' => null],
            'id = :id AND tenant_id = :t AND ai_processing_token = :token',
            ['id' => $conversationId, 't' => $tenantId, 'token' => $processingToken],
        );
    }

    private static function releaseProcessingLease(string $tenantId, string $conversationId, string $processingToken, bool $completed): void
    {
        Database::transaction(static function () use ($tenantId, $conversationId, $processingToken, $completed): void {
            $query = 'SELECT ai_processing_buffer FROM conversations WHERE id = :id AND tenant_id = :t AND ai_processing_token = :token';
            if (Database::driver() === 'mysql') $query .= ' FOR UPDATE';
            $row = Database::fetchOne($query, ['id' => $conversationId, 't' => $tenantId, 'token' => $processingToken]);
            if (!$row) return;

            $buffer = Database::decodeJson($row['ai_processing_buffer'] ?? null) ?: [];
            $clearBuffer = $completed;
            $data = ['ai_processing_token' => null, 'ai_processing_started_at' => null];
            if ($clearBuffer) $data['ai_processing_buffer'] = null;
            else {
                $queued = array_values(array_filter($buffer, static fn($entry): bool => !is_array($entry) || (empty($entry['_finalizing']) && empty($entry['_deliveryReady']))));
                if (count($queued) !== count($buffer)) $data['ai_processing_buffer'] = Database::json($queued);
            }
            Database::update('conversations', $data, 'id = :id AND tenant_id = :t AND ai_processing_token = :token', [
                'id' => $conversationId,
                't' => $tenantId,
                'token' => $processingToken,
            ]);
        });
    }

    /**
     * The message this inbound message replies to. The channel sync already read
     * the quoted text when it could; otherwise it is resolved from the root
     * channel tables so the primary agent always sees the quoted message too.
     */
    private static function replyContext(string $channel, array $payload): ?array
    {
        $replyToId = trim((string) ($payload['replyToMessageId'] ?? ''));
        $quotedText = trim((string) ($payload['quotedText'] ?? ''));
        $senderName = trim((string) ($payload['quotedSenderName'] ?? ''));

        if ($quotedText === '' && $replyToId !== '') {
            try {
                $quoted = MamePilotChannelSyncService::quotedMessage($channel, $replyToId);
            } catch (Throwable) {
                $quoted = null;
            }
            if (is_array($quoted)) {
                $quotedText = trim((string) ($quoted['text'] ?? ''));
                $senderName = trim((string) ($quoted['senderName'] ?? ''));
            }
        }
        if ($quotedText === '') return null;

        return [
            'messageId' => $replyToId,
            'text' => mb_substr($quotedText, 0, 1200),
            'senderName' => mb_substr($senderName, 0, 120),
        ];
    }

    private static function combinedInboundText(array $turns): string
    {
        $parts = [];
        foreach (array_values($turns) as $index => $turn) {
            $parts[] = 'Customer message ' . ($index + 1) . ":\n" . trim((string) ($turn['text'] ?? ''));
        }
        return mb_substr(implode("\n\n", $parts), 0, 16000);
    }

    private static function bufferContainsUnprocessedMessages(array $buffer, array $processingMessageIds): bool
    {
        foreach ($buffer as $entry) {
            $savedMessageId = (string) ($entry['_savedMessageId'] ?? '');
            if ($savedMessageId === '' || !in_array($savedMessageId, $processingMessageIds, true)) return true;
        }
        return false;
    }

    private static function isFinalizingProcessingBuffer(array $buffer): bool
    {
        return is_array($buffer[0] ?? null) && !empty($buffer[0]['_finalizing']);
    }

    private static function recentMessagesExcluding(string $conversationId, array $inboundIds): array
    {
        $params = ['c' => $conversationId];
        $exclusions = [];
        foreach (array_values(array_unique($inboundIds)) as $index => $messageId) {
            $key = 'message_' . $index;
            $exclusions[] = ':' . $key;
            $params[$key] = $messageId;
        }
        $rows = Database::fetchAll(
            "SELECT sender, text FROM messages WHERE conversation_id = :c AND is_internal_note = 0 AND sender IN ('customer', 'ai', 'staff') AND id NOT IN (" . implode(', ', $exclusions) . ') ORDER BY created_at DESC LIMIT 5',
            $params,
        );
        return array_reverse($rows);
    }

    private static function attachmentIdsForMessages(string $tenantId, array $messageIds): array
    {
        if ($messageIds === []) return [];
        $params = ['t' => $tenantId];
        $placeholders = [];
        foreach (array_values(array_unique($messageIds)) as $index => $messageId) {
            $key = 'message_' . $index;
            $placeholders[] = ':' . $key;
            $params[$key] = $messageId;
        }
        $rows = Database::fetchAll(
            'SELECT id FROM message_attachments WHERE tenant_id = :t AND message_id IN (' . implode(', ', $placeholders) . ') ORDER BY created_at LIMIT 10',
            $params,
        );
        return array_values(array_filter(array_column($rows, 'id'), 'is_string'));
    }

    private static function suppressInboundReply(
        string $tenantId,
        array $conversation,
        string $inboundId,
        string $text,
        ?string $runId = null,
        bool $handoff = false,
        bool $handoffActivated = false,
        string $reason = 'Staff review requested.',
        string $customerName = '',
        int $inboundCount = 1,
        ?string $handoffReply = null,
    ): array {
        $updated = Database::run(
            "UPDATE conversations
             SET unread_count = unread_count + :count,
                 last_message_preview = :preview,
                 last_message_at = :now,
                 status = CASE WHEN status = 'resolved' THEN 'waiting' ELSE status END
             WHERE id = :id AND tenant_id = :t",
            ['count' => max(1, $inboundCount), 'preview' => mb_substr($text, 0, 250), 'now' => Database::now(), 'id' => $conversation['id'], 't' => $tenantId],
        );
        if ($updated->rowCount() !== 1) throw new RuntimeException('Conversation could not be updated after suppressing an AI reply.');

        if ($handoff) {
            Database::update('conversations', [
                'handoff' => 1,
                'ai_status' => 'human_controlled',
                'status' => 'needs_human',
                'handover_reason' => mb_substr(trim($reason) ?: 'Staff review requested.', 0, 255),
            ], 'id = :id AND tenant_id = :t', ['id' => $conversation['id'], 't' => $tenantId]);
        }

        $reply = null;
        $replyMessageId = null;
        if ($handoff && $handoffActivated) {
            $reply = trim((string) $handoffReply);
            if ($reply === '') throw new RuntimeException('The configured handoff reply could not be generated.');
            $replyMessageId = Util::id('msg');
            Database::insert('messages', [
                'id' => $replyMessageId,
                'tenant_id' => $tenantId,
                'conversation_id' => $conversation['id'],
                'sender' => 'ai',
                'sender_name' => 'AI Assistant',
                'text' => $reply,
                'delivery_state' => 'sent',
                'ai_status_decision' => 'handoff',
            ]);
            Database::update(
                'conversations',
                ['last_message_preview' => mb_substr($reply, 0, 250), 'last_message_at' => Database::now()],
                'id = :id AND tenant_id = :t',
                ['id' => $conversation['id'], 't' => $tenantId],
            );
        }
        if ($runId !== null && $runId !== '') {
            ConversationAgentOrchestrator::finish($runId, $handoff ? 'handoff' : 'suppressed', 0.0, $replyMessageId);
        }
        if ($handoff && $handoffActivated) {
            UsageService::bumpHandoff($tenantId);
            NotificationsService::notifyHandoff($tenantId, (string) $conversation['id'], $customerName, $reason);
        }

        return [
            'conversationId' => $conversation['id'],
            'inboundMessageId' => $inboundId,
            'reply' => $reply,
            'replyMessageId' => $replyMessageId,
            'handoff' => $handoff,
            'preventedBecauseHumanControl' => true,
        ];
    }

    private static function resolveCustomer(string $tenantId, string $channel, array $payload): array
    {
        $external = trim((string) ($payload['customerExternalId'] ?? $payload['externalId'] ?? ''));
        $phone = trim((string) ($payload['customerPhone'] ?? $payload['phone'] ?? ''));

        if ($phone !== '' && $channel === 'whatsapp' && $external === '') {
            $external = 'wa_' . preg_replace('/\D/', '', $phone);
        }
        if ($external === '' && ($payload['messengerSenderId'] ?? null)) {
            $external = 'fb_' . $payload['messengerSenderId'];
        }
        if ($external === '') {
            $external = 'anon_' . bin2hex(random_bytes(5));
        }

        $customer = Database::fetchOne(
            'SELECT * FROM customers WHERE tenant_id = :t AND external_id = :e LIMIT 1',
            ['t' => $tenantId, 'e' => $external]
        );
        if ($customer) {
            Database::update('customers', ['last_active_at' => Database::now()], 'id = :id', ['id' => $customer['id']]);
            return $customer;
        }

        $id = Util::id('cst');
        Database::insert('customers', [
            'id' => $id,
            'tenant_id' => $tenantId,
            'name' => trim((string) ($payload['customerName'] ?? '')) ?: 'Unknown Customer',
            'phone' => $phone ?: null,
            'email' => $payload['customerEmail'] ?? null,
            'city' => $payload['customerCity'] ?? null,
            'external_id' => $external,
            'channel' => $channel,
            'language' => $payload['language'] ?? 'Bangla',
        ]);
        return Database::fetchOne('SELECT * FROM customers WHERE id = :id', ['id' => $id]);
    }

    private static function resolveConversation(string $tenantId, array $customer, string $channel): array
    {
        $conv = Database::fetchOne(
            "SELECT * FROM conversations WHERE tenant_id = :t AND customer_id = :c
             AND channel = :channel AND status != 'resolved' ORDER BY last_message_at DESC LIMIT 1",
            ['t' => $tenantId, 'c' => $customer['id'], 'channel' => $channel]
        );
        if ($conv) return $conv;

        $id = Util::id('cnv');
        Database::insert('conversations', [
            'id' => $id,
            'tenant_id' => $tenantId,
            'customer_id' => $customer['id'],
            'channel' => $channel,
            'status' => 'ai_handling',
            'ai_status' => 'active',
            'tags' => Database::json([]),
        ]);
        UsageService::bumpConversationCounter($tenantId);
        return Database::fetchOne('SELECT * FROM conversations WHERE id = :id', ['id' => $id]);
    }

    private static function refreshConversationSummary(string $tenantId, array $conversation, string $messageId): string
    {
        $messages = Database::fetchAll(
            "SELECT sender, text FROM messages WHERE conversation_id = :c AND is_internal_note = 0 AND sender IN ('customer', 'ai', 'staff') ORDER BY created_at DESC LIMIT 5",
            ['c' => $conversation['id']]
        );
        $messages = array_reverse($messages);
        $summary = ConversationSummarizer::summarize($tenantId, $messages, (string) ($conversation['summary'] ?? ''), null, $conversation['id'], $messageId, true);
        if ($summary['summary'] !== '') Database::update('conversations', ['summary' => $summary['summary']], 'id = :id', ['id' => $conversation['id']]);
        return (string) $summary['summary'];
    }

    public static function promptRuntimeContext(string $tenantId, array $tenant, array $agentCfg, array $agentWork = [], ?string $conversationId = null): array
    {
        $profile = Database::fetchOne(
            'SELECT business_name, industry, business_description, website, contact_phone, support_email, operating_locations, time_zone
             FROM business_profiles WHERE tenant_id = :t', ['t' => $tenantId]
        );
        if ($profile) $profile['operating_locations'] = Database::decodeJson($profile['operating_locations']) ?: [];

        $quickTemplates = Database::fetchAll('SELECT trigger_keyword, template_text FROM quick_templates WHERE tenant_id = :t ORDER BY created_at LIMIT 50', ['t' => $tenantId]);
        $handoverRules = Database::fetchAll(
            "SELECT name, description, trigger_type, priority, handover_message, confidence_threshold_percent
             FROM handover_rules WHERE tenant_id = :t AND is_active = 1
             ORDER BY CASE priority WHEN 'urgent' THEN 1 WHEN 'high' THEN 2 WHEN 'medium' THEN 3 ELSE 4 END",
            ['t' => $tenantId]
        );
        $specialistOutputs = array_values(array_filter((array) ($agentWork['specialistOutputs'] ?? []), static fn($item) => is_array($item) && in_array((string) ($item['output']['status'] ?? ''), ['completed', 'no_results'], true)));
        $plannerError = $agentWork['plan']['plannerError'] ?? null;
        $writesSuppressed = self::writesSuppressed((array) ($agentWork['plan'] ?? []));
        $timezone = (string) ($profile['time_zone'] ?? $tenant['timezone'] ?? 'UTC');
        try { $now = new DateTimeImmutable('now', new DateTimeZone($timezone)); }
        catch (Throwable) { $timezone = 'UTC'; $now = new DateTimeImmutable('now', new DateTimeZone($timezone)); }
        $clarificationCountRow = $conversationId !== null && $conversationId !== ''
            ? Database::fetchOne("SELECT COUNT(*) AS total FROM messages WHERE conversation_id = :c AND sender = 'ai' AND ai_status_decision = 'clarify'", ['c' => $conversationId])
            : null;
        return [
            'tenantId' => $tenantId,
            'businessProfile' => $profile ?: ['business_name' => $tenant['business_name'] ?? null],
            'currentLocalDate' => $now->format('l, Y-m-d'),
            'currentLocalDateTime' => $now->format('Y-m-d H:i:s'),
            'currentLocalTimezone' => $timezone,
            'clarificationCount' => (int) ($clarificationCountRow['total'] ?? 0),
            'quickTemplates' => $quickTemplates,
            'handoverRules' => $handoverRules,
            'agentMode' => $agentCfg['mode'] ?? 'automatic',
            'executionStatus' => [
                'dispatch' => $plannerError === null ? 'completed' : ($specialistOutputs ? 'partial' : 'failed'),
                'plannerError' => $plannerError,
                'writesSuppressed' => $writesSuppressed,
                'completedCapabilities' => array_values(array_unique(array_filter(array_map(static fn($item) => (string) ($item['agentId'] ?? ''), $specialistOutputs)))),
                'evidenceGaps' => array_values(array_unique(array_filter((array) ($agentWork['gaps'] ?? []), 'is_string'))),
            ],
        ];
    }

    /** A failed read-only plan is not evidence that a customer write was suppressed. */
    public static function writesSuppressed(array $plan): bool
    {
        if (!empty($plan['writeTasksDropped'])) return true;
        $orderAuthorized = !empty($plan['taskGraph']['response_requirements']['order_authorized']);
        return $orderAuthorized && (!empty($plan['plannerError']) || !empty($plan['readOnlyRecovery']));
    }

    private static function generate(string $tenantId, array $tenant, array $customer, array $conversation, string $text, string $inboundId, array $agentCfg, ?array $agentWork = null, array $processingMessageIds = [], string $processingToken = ''): array
    {
        // Specialist results are tenant-scoped and source-linked.
        $sources = $agentWork['sources'] ?? KnowledgeService::retrieve($tenantId, $text, 4);

        // History + memory (step 7)
        $history = $agentWork['recentMessages'] ?? Database::fetchAll(
            "SELECT sender, text FROM messages WHERE conversation_id = :c AND is_internal_note = 0 AND id != :current ORDER BY created_at DESC LIMIT 5",
            ['c' => $conversation['id'], 'current' => $inboundId]
        );
        if (!isset($agentWork['recentMessages'])) $history = array_reverse($history);

        $identity = $agentCfg['identity'] ?? [];
        $instructions = $agentCfg['instructions'] ?? [];
        $behavior = $agentCfg['behavior'] ?? [];
        $responseRules = $agentCfg['responseRules'] ?? [];
        $brand = Database::fetchOne('SELECT * FROM brand_identity WHERE tenant_id = :t', ['t' => $tenantId]);
        $primaryAgent = AgentRegistry::get('primary_conversation_agent') ?? [];
        $runtimeContext = self::promptRuntimeContext($tenantId, $tenant, $agentCfg, $agentWork ?? [], (string) $conversation['id']);

        $prompt = PromptBuilder::build($tenant, $customer, $conversation, $identity, $instructions, $behavior, $responseRules, $brand, $sources, $history, $text, $agentWork['specialistInstructions'] ?? [], $agentWork['specialistOutputs'] ?? [], $primaryAgent, $runtimeContext, (string) ($conversation['summary'] ?? ''));

        $temperature = (float) ($primaryAgent['temperature'] ?? 0.3);

        $generationError = null;
        try {
            if (!empty($agentWork['agentExecution'])) {
                $replyText = trim((string) ($agentWork['reply'] ?? ''));
                if ($replyText === '') throw new RuntimeException('The shared agent execution loop returned an empty final response.');
                $completion = [
                    'model' => $agentWork['model'] ?? $primaryAgent['modelId'] ?? 'unavailable',
                    'provider' => $agentWork['provider'] ?? 'unknown',
                    'inputTokens' => (int) ($agentWork['inputTokens'] ?? 0),
                    'outputTokens' => (int) ($agentWork['outputTokens'] ?? 0),
                ];
                $modelId = (string) $completion['model'];
            } else {
                [$provider, $modelId] = AgentRegistry::providerFor('primary_conversation_agent');
                $retry = AgentRegistry::completeStructuredWithRetry('primary_conversation_agent', $provider, $prompt['messages'], ['model' => $modelId, 'temperature' => $temperature, 'cacheSessionId' => LLMFactory::cacheSessionId($tenantId, (string) $conversation['id'])]);
                $completion = $retry['completion']; $replyText = $retry['output']['reply'];
            }
        } catch (Throwable $e) {
            $generationError = $e->getMessage();
            $replyText = self::failureReply($agentCfg, $customer, $history, $text);
            $completion = ['model' => $primaryAgent['modelId'] ?? 'unavailable', 'provider' => 'fallback', 'inputTokens' => 0, 'outputTokens' => 0];
        }

        $orderWriteGuard = self::orderWriteGuard($agentWork ?? []);
        if ($orderWriteGuard['blocked']) $replyText = $orderWriteGuard['reply'];
        $dispatchFailed = !empty($agentWork['plan']['plannerError']);

        // Step 11: moderation + rules + handover
        $mod = ModerationService::evaluate($tenantId, $text, $replyText, $sources, $agentCfg, $agentWork['gaps'] ?? [], !empty($agentWork['plan']['taskGraph']['response_requirements']['needs_human_handover']));
        if ($generationError !== null) { $mod['decision'] = 'handoff'; $mod['confidence'] = min(0.2, (float) $mod['confidence']); $mod['handoffReason'] = 'The reply could not be safely generated after structured-output retries.'; $mod['failedCase'] = true; $mod['failedReason'] = $mod['handoffReason']; $mod['failedCaseStatus'] = 'open'; }
        if ($orderWriteGuard['blocked']) { $mod['decision'] = 'handoff'; $mod['confidence'] = min(0.2, (float) $mod['confidence']); $mod['handoffReason'] = 'The authorized order write was not confirmed by Order Handling.'; $mod['rewriteTo'] = null; }
        if ($dispatchFailed) { $mod['decision'] = 'handoff'; $mod['confidence'] = min(0.2, (float) $mod['confidence']); $mod['handoffReason'] = 'Some requested checks could not be completed, so staff follow-up is required.'; $mod['rewriteTo'] = null; }
        if ($mod['rewriteTo']) {
            $replyText = $mod['rewriteTo'];
        }

        $confidence = $mod['confidence'];
        $decision = $mod['decision'];   // send | clarify | handoff
        if ($decision === 'handoff') {
            $replyText = self::failureReply($agentCfg, $customer, $history, $text);
        }

        $replyText = PromptBuilder::applyResponseLimits($replyText, $responseRules);

        // Step 12: save AI reply
        $replyId = Util::id('msg');
        $saveOutcome = Database::transaction(static function () use ($tenantId, $conversation, $replyId, $identity, $replyText, $agentCfg, $confidence, $decision, $processingMessageIds, $processingToken): string {
            $stateQuery = 'SELECT handoff, ai_status, ai_processing_token, ai_processing_buffer FROM conversations WHERE id = :id AND tenant_id = :t';
            if (Database::driver() === 'mysql') $stateQuery .= ' FOR UPDATE';
            $state = Database::fetchOne($stateQuery, ['id' => $conversation['id'], 't' => $tenantId]);
            if (!$state || !empty($state['handoff']) || $state['ai_status'] !== 'active' || ($processingToken !== '' && ($state['ai_processing_token'] ?? '') !== $processingToken)) return 'suppressed';
            $buffered = Database::decodeJson($state['ai_processing_buffer'] ?? null) ?: [];
            if (self::bufferContainsUnprocessedMessages($buffered, $processingMessageIds)) return 'pending';

            Database::insert('messages', [
                'id' => $replyId,
                'tenant_id' => $tenantId,
                'conversation_id' => $conversation['id'],
                'sender' => 'ai',
                'sender_name' => (string) ($identity['agentName'] ?? 'AI Assistant'),
                'text' => $replyText,
                'delivery_state' => ($agentCfg['mode'] ?? 'automatic') === 'suggestion' ? null : 'sent',
                'ai_confidence' => $confidence,
                'ai_status_decision' => ($agentCfg['mode'] ?? 'automatic') === 'suggestion' ? 'suggestion' : ($decision === 'handoff' ? 'handoff' : ($decision === 'clarify' ? 'clarify' : 'send')),
            ]);
            Database::update(
                'conversations',
                ['ai_processing_buffer' => Database::json([['_finalizing' => true, 'replyMessageId' => $replyId]])],
                'id = :id AND tenant_id = :t AND ai_processing_token = :token',
                ['id' => $conversation['id'], 't' => $tenantId, 'token' => $processingToken],
            );
            return 'saved';
        });
        if ($saveOutcome === 'pending') return ['pendingMessages' => true];
        if ($saveOutcome !== 'saved') return ['suppressed' => true];

        // Persist retrieved sources for the UI
        foreach ($sources as $s) {
            Database::insert('message_sources', [
                'id' => Util::id('msc'),
                'message_id' => $replyId,
                'source_id' => $s['id'] ?? null,
                'source_type' => $s['sourceType'] ?? 'knowledge',
                'title' => $s['title'],
                'snippet' => mb_substr($s['text'], 0, 300),
                'score' => $s['score'],
            ]);
        }

        if ($mod['failedCase']) {
            Database::insert('failed_cases', [
                'id' => Util::id('fc'),
                'tenant_id' => $tenantId,
                'conversation_id' => $conversation['id'],
                'customer_name' => $customer['name'],
                'channel' => $conversation['channel'],
                'snippet' => mb_substr($text, 0, 200),
                'reason' => $mod['failedReason'],
                'confidence' => $confidence,
                'status' => $mod['failedCaseStatus'],
            ]);
        }

        return [
            'replyMessageId' => $replyId,
            'replyText' => $replyText,
            'suggestionMode' => ($agentCfg['mode'] ?? 'automatic') === 'suggestion',
            'confidence' => $confidence,
            'handoff' => $decision === 'handoff',
            'clarify' => $decision === 'clarify',
            'handoffReason' => $mod['handoffReason'],
            'sources' => $sources,
            'inputTokens' => $completion['inputTokens'],
            'outputTokens' => $completion['outputTokens'],
            'modelId' => $completion['model'],
            'provider' => $completion['provider'],
        ];
    }

    /**
     * Test Agent (Overview) â€” run a sandbox exchange. Workflow writes are opt-in
     * and are enabled only for a persisted playground conversation turn.
     */
    public static function dryRun(string $tenantId, string $question, ?string $channel = 'whatsapp', array $priorMessages = [], ?string $customerId = null, ?callable $onActivity = null, ?string $priorSummary = null, array $verifiedState = [], ?string $playgroundConversationId = null, ?string $playgroundMessageId = null, bool $allowWorkflowWrites = false, array $attachmentIds = []): array
    {
        $agentCfg = AgentConfigService::liveConfig($tenantId);
        $fakeCustomer = [
            // Playground identity is intentionally unknown. A fixture name here
            // was being mistaken for verified customer data and persisted.
            'id' => 'dry', 'name' => '', 'phone' => '', 'city' => '', 'language' => 'English',
            'memory_notes' => null, 'total_orders' => 0, 'total_spent' => 0, 'external_id' => 'test',
        ];
        if ($customerId !== null && $customerId !== '') {
            $savedCustomer = Database::fetchOne('SELECT * FROM customers WHERE tenant_id = :t AND id = :c', ['t' => $tenantId, 'c' => $customerId]);
            if ($savedCustomer) $fakeCustomer = $savedCustomer;
        }
        $canWrite = $allowWorkflowWrites && is_string($playgroundConversationId) && preg_match('/^[a-f0-9-]{36}$/i', $playgroundConversationId) && is_string($playgroundMessageId) && preg_match('/^[a-f0-9-]{36}$/i', $playgroundMessageId);
        // A persisted Playground conversation is safe context for read-only
        // attachment inspection even when this turn is not authorized to write.
        // Write access is controlled separately by $canWrite and the execution mode.
        $conversationId = is_string($playgroundConversationId) && preg_match('/^[a-f0-9-]{36}$/i', $playgroundConversationId)
            ? $playgroundConversationId
            : 'dry';
        $fakeConv = ['id' => $conversationId, 'channel' => in_array($channel, ['messenger', 'instagram'], true) ? $channel : 'whatsapp'];
        self::activity($onActivity, ['stage' => 'orchestration', 'status' => 'started', 'message' => $canWrite ? 'Starting a playground turn; validated customer and order writes will be saved for this tenant.' : 'Starting a sandbox turn using the configured orchestration.']);
        $primaryHistory = [];
        foreach (array_slice($priorMessages, -5) as $priorMessage) {
            if (!is_array($priorMessage) || !isset($priorMessage['text'])) continue;
            $role = ($priorMessage['role'] ?? '') === 'assistant' ? 'assistant' : 'user';
            $primaryHistory[] = ['role' => $role, 'text' => mb_substr((string) $priorMessage['text'], 0, 3000)];
        }
        $agentRunId = Util::id('run');
        self::activity($onActivity, ['stage' => 'orchestration', 'status' => 'started', 'message' => 'The Primary Agent will choose and call registered tools through the configured provider.']);
        try {
            $agentResult = AgentPlaygroundToolAgent::run(
                $tenantId,
                (string) $fakeConv['id'],
                $agentRunId,
                (string) $fakeCustomer['id'],
                $question,
                $primaryHistory,
                (string) ($priorSummary ?? ''),
                $attachmentIds,
                $onActivity,
                $canWrite ? 'automatic' : 'suggestion',
                $canWrite,
                $playgroundMessageId ?: hash('sha256', $question),
            );
        } catch (Throwable $error) {
            self::activity($onActivity, ['stage' => 'orchestration', 'status' => 'failed', 'message' => 'The Primary Agent tool loop could not complete.', 'error' => mb_substr($error->getMessage(), 0, 240)]);
            throw $error;
        }
        $sources = (array) ($agentResult['sources'] ?? []);
        $calls = (array) ($agentResult['toolCalls'] ?? []);
        $handoverReason = is_string($agentResult['handover'] ?? null) ? $agentResult['handover'] : null;
        $moderation = ModerationService::evaluate($tenantId, $question, (string) $agentResult['reply'], $sources, $agentCfg, [], $handoverReason !== null);
        $decision = (string) ($moderation['decision'] ?? 'send');
        $reply = PromptBuilder::applyResponseLimits((string) $agentResult['reply'], $agentCfg['responseRules'] ?? []);
        $result = [
            'reply' => $reply,
            'confidence' => (float) ($moderation['confidence'] ?? 0.7),
            'decision' => $decision,
            'sources' => AgentTrace::redact($sources),
            'model' => (string) ($agentResult['model'] ?? ''),
            'provider' => (string) ($agentResult['provider'] ?? ''),
            'systemPrompt' => (string) ($agentResult['systemPrompt'] ?? ''),
            'conversationSummary' => (string) ($priorSummary ?? ''),
            'summaryError' => null,
            'toolCalls' => AgentTrace::redact($calls),
            'specialistOutputs' => [],
            'orchestration' => [
                'planner' => 'provider-native-tool-loop',
                'toolCalls' => count($calls),
                'iterations' => (int) ($agentResult['iterations'] ?? 0),
                'errors' => array_values(array_filter(array_map(static fn($call) => !empty($call['ok']) ? null : ['tool' => $call['name'] ?? null, 'error' => $call['result']['message'] ?? $call['result']['error'] ?? 'Tool failed'], $calls))),
                'models' => [['agentId' => 'primary_conversation_agent', 'modelId' => $agentResult['model'] ?? null, 'provider' => $agentResult['provider'] ?? null]],
                'calls' => AgentTrace::redact($calls),
            ],
        ];
        self::activity($onActivity, ['stage' => 'reply', 'status' => 'completed', 'message' => 'The Primary Agent completed its provider-native tool loop.', 'decision' => $decision]);
        if ($onActivity) $onActivity(['type' => 'result', 'result' => $result, 'at' => gmdate('c')]);
        return $result;
    }

    private static function failureReply(array $agentConfig, array $customer, array $history, string $currentMessage): string
    {
        $instructions = (array) ($agentConfig['instructions'] ?? []);
        $language = null;
        $containsBangla = static fn(string $text): bool => preg_match('/[\x{0980}-\x{09FF}]/u', $text) === 1;
        foreach (array_reverse($history) as $message) {
            if (($message['sender'] ?? $message['role'] ?? '') !== 'ai' && ($message['role'] ?? '') !== 'assistant') continue;
            $previousReply = (string) ($message['text'] ?? '');
            if (trim($previousReply) === '') continue;
            $language = $containsBangla($previousReply) ? 'bangla' : 'english';
            break;
        }
        if ($containsBangla($currentMessage)) $language = 'bangla';
        if ($language === null) {
            $profileLanguage = strtolower(trim((string) ($customer['language'] ?? '')));
            if (str_contains($profileLanguage, 'bang') || str_contains($profileLanguage, 'beng') || $profileLanguage === 'bn') $language = 'bangla';
            elseif ($profileLanguage === 'english' || $profileLanguage === 'en') $language = 'english';
        }
        if ($language === null) {
            $configuredLanguage = strtolower(trim((string) ($agentConfig['identity']['primaryLanguage'] ?? '')));
            $language = str_contains($configuredLanguage, 'bang') || str_contains($configuredLanguage, 'beng') ? 'bangla' : 'english';
        }
        $configured = $language === 'bangla' ? ($instructions['failureResponseBangla'] ?? '') : ($instructions['failureResponseEnglish'] ?? '');
        if (is_string($configured) && trim($configured) !== '') return trim($configured);
        return $language === 'bangla' ? 'à¦¯à¦¾à¦šà¦¾à¦‡ à¦•à¦°à¦›à¦¿, à¦…à¦¨à§à¦—à§à¦°à¦¹ à¦•à¦°à§‡ à¦à¦•à¦Ÿà§ à¦…à¦ªà§‡à¦•à§à¦·à¦¾ à¦•à¦°à§à¦¨à¥¤' : 'Checking, please wait a while.';
    }

    /** Block any generated success claim unless Order Handling returned a real order ID. */
    private static function orderWriteGuard(array $agentWork): array
    {
        $graph = (array) ($agentWork['plan']['taskGraph'] ?? []);
        if (empty($graph['response_requirements']['order_authorized'])) return ['blocked' => false, 'reply' => ''];
        $operation = null;
        foreach ((array) ($graph['tasks'] ?? []) as $task) {
            if (($task['specialist'] ?? '') !== 'order_handling') continue;
            $operation = (string) ($task['inputs']['operation'] ?? 'create');
            break;
        }
        if ($operation === null) return ['blocked' => false, 'reply' => ''];
        $results = array_values(array_filter((array) ($agentWork['specialistOutputs'] ?? []), static fn($item) => is_array($item) && ($item['agentId'] ?? '') === 'order_handling'));
        foreach ($results as $result) {
            $output = (array) ($result['output'] ?? []);
            $data = (array) ($output['data'] ?? []);
            if (!empty($data['simulated'])) return ['blocked' => false, 'reply' => ''];
            if (($output['status'] ?? '') !== 'completed' || empty($data['order_id'])) continue;
            if ($operation === 'update' && empty($data['updated'])) continue;
            if (empty($data['customer_confirmation']['recordVerified']) || empty($data['customer_confirmation']['writeCompleted'])) continue;
            return ['blocked' => false, 'reply' => ''];
        }
        foreach ($results as $result) {
            $output = (array) ($result['output'] ?? []);
            if (($output['status'] ?? '') !== 'needs_clarification') continue;
            $question = trim((string) ($output['suggested_question'] ?? ''));
            if ($question !== '') return ['blocked' => true, 'reply' => $question];
        }
        $action = $operation === 'update' ? 'updated' : 'created';
        return ['blocked' => true, 'reply' => "I could not confirm that the order was {$action}, so I have not marked it as done. Please try again or contact support."];
    }

    private static function activity(?callable $callback, array $event): void
    {
        if ($callback) $callback($event + ['type' => 'activity', 'at' => gmdate('c')]);
    }

    private static function tagModelActivity(?callable $callback, string $role): ?callable
    {
        if ($callback === null) return null;
        return static function (array $event) use ($callback, $role): void {
            $event['modelRole'] = $role;
            $callback($event);
        };
    }

}
