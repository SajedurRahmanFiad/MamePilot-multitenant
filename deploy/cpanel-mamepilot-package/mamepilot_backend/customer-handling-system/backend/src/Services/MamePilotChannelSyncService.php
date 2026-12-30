<?php
declare(strict_types=1);

final class MamePilotChannelSyncService
{
    private const CHANNELS = ['messenger', 'instagram', 'whatsapp'];

    public static function notifyAgentProcessingStarted(string $channel, string $contactId): void
    {
        if ($contactId === '') return;

        try {
            $database = $GLOBALS['mamepilot_database'];
            $config = $GLOBALS['mamepilot_config'];
            $userId = self::systemUserId($database);
            $auth = $GLOBALS['mamepilot_auth']->forUserId($userId);

            if (in_array($channel, ['messenger', 'instagram'], true)) {
                $api = new \App\MessengerApi($database, $auth, $config);
                try {
                    $api->markMessengerConversationRead(['contactId' => $contactId]);
                } catch (Throwable $e) {
                    error_log('[Inbox channel] Could not mark Meta conversation seen: ' . $e->getMessage());
                }
                if ($channel === 'messenger') {
                    try {
                        $api->sendMessengerSenderAction(['contactId' => $contactId, 'senderAction' => 'typing_on']);
                    } catch (Throwable $e) {
                        error_log('[Inbox channel] Could not start Messenger typing indicator: ' . $e->getMessage());
                    }
                }
                return;
            }

            if ($channel === 'whatsapp') {
                $api = new \App\WhatsAppApi($database, $auth, $config);
                try {
                    $api->markWhatsAppConversationRead(['contactId' => $contactId]);
                } catch (Throwable $e) {
                    error_log('[Inbox channel] Could not mark WhatsApp conversation seen: ' . $e->getMessage());
                }
                try {
                    $result = $api->sendWhatsAppTypingIndicator(['contactId' => $contactId]);
                    if (empty($result['ok'])) {
                        error_log('[Inbox channel] WhatsApp typing indicator was not started: ' . (string) ($result['reason'] ?? 'unknown reason'));
                    }
                } catch (Throwable $e) {
                    error_log('[Inbox channel] Could not start WhatsApp typing indicator: ' . $e->getMessage());
                }
            }
        } catch (Throwable $e) {
            error_log('[Inbox channel] Could not initialize channel presence: ' . $e->getMessage());
        }
    }

    public static function notifyAgentProcessingFinished(string $channel, string $contactId): void
    {
        // WhatsApp has no separate typing-off action; sending the reply ends its indicator.
        if ($channel !== 'messenger' || $contactId === '') return;

        try {
            $database = $GLOBALS['mamepilot_database'];
            $config = $GLOBALS['mamepilot_config'];
            $userId = self::systemUserId($database);
            $auth = $GLOBALS['mamepilot_auth']->forUserId($userId);
            (new \App\MessengerApi($database, $auth, $config))->sendMessengerSenderAction([
                'contactId' => $contactId,
                'senderAction' => 'typing_off',
            ]);
        } catch (Throwable $e) {
            error_log('[Inbox channel] Could not stop Messenger typing indicator: ' . $e->getMessage());
        }
    }

    public static function refreshAgentTypingIndicator(string $channel, string $contactId): void
    {
        if ($contactId === '') return;

        try {
            $database = $GLOBALS['mamepilot_database'];
            $config = $GLOBALS['mamepilot_config'];
            $userId = self::systemUserId($database);
            $auth = $GLOBALS['mamepilot_auth']->forUserId($userId);

            if ($channel === 'messenger') {
                (new \App\MessengerApi($database, $auth, $config))->sendMessengerSenderAction([
                    'contactId' => $contactId,
                    'senderAction' => 'typing_on',
                ]);
                return;
            }

            if ($channel === 'whatsapp') {
                $result = (new \App\WhatsAppApi($database, $auth, $config))->sendWhatsAppTypingIndicator([
                    'contactId' => $contactId,
                ]);
                if (empty($result['ok'])) {
                    error_log('[Inbox channel] WhatsApp typing indicator refresh failed: ' . (string) ($result['reason'] ?? 'unknown reason'));
                }
            }
        } catch (Throwable $e) {
            error_log('[Inbox channel] Could not refresh channel typing indicator: ' . $e->getMessage());
        }
    }

    public static function syncPending(int $limit = 25): int
    {
        if (!isset($GLOBALS['mamepilot_database'])) {
            throw new RuntimeException('Live channel sync requires the MamePilot tenant database.');
        }

        $limit = max(1, min(100, $limit));
        $completed = 0;

        foreach (self::CHANNELS as $channel) {
            Database::run(
                'INSERT IGNORE INTO channel_sync_cursors (channel, cursor_at) VALUES (:channel, UTC_TIMESTAMP())',
                ['channel' => $channel]
            );
            $cursor = Database::fetchOne(
                'SELECT cursor_at FROM channel_sync_cursors WHERE channel = :channel',
                ['channel' => $channel]
            );
            if ($cursor === null) {
                throw new RuntimeException("Could not initialize the {$channel} sync cursor.");
            }

            foreach (self::inboundMessages($channel, (string) $cursor['cursor_at'], $limit) as $message) {
                $outcome = self::handleMessage($channel, $message);
                if ($outcome === 'waiting') break;
                self::advanceCursor($channel, (string) $message['message_at']);
                $completed++;
            }
        }

        return $completed;
    }

    /** Queue newly ingested messages from the same contact into the active AI turn. */
    public static function queuePendingMessagesForActiveTurn(string $tenantId, string $conversationId, array $activePayload): int
    {
        $requestedChannel = (string) ($activePayload['channel'] ?? '');
        $channel = in_array($requestedChannel, ['messenger', 'instagram', 'whatsapp'], true) ? $requestedChannel : 'whatsapp';
        $contactId = trim((string) ($activePayload['channelContactId'] ?? ''));
        $startedAt = trim((string) ($activePayload['_channelSourceMessageAt'] ?? ''));
        $primarySourceId = trim((string) ($activePayload['_channelSourceMessageId'] ?? ''));
        if ($contactId === '' || $startedAt === '' || $primarySourceId === '') return 0;

        $root = $GLOBALS['mamepilot_database'] ?? null;
        if (!$root instanceof \App\Database) return 0;
        $conversation = Database::fetchOne(
            'SELECT ai_processing_buffer, ai_processing_token FROM conversations WHERE id = :id AND tenant_id = :t',
            ['id' => $conversationId, 't' => $tenantId],
        );
        if (!$conversation || empty($conversation['ai_processing_token'])) return 0;
        $buffer = Database::decodeJson($conversation['ai_processing_buffer'] ?? null) ?: [];
        $alreadyQueued = [$primarySourceId => true];
        foreach ($buffer as $entry) {
            if (is_array($entry) && !empty($entry['_channelSourceMessageId'])) {
                $alreadyQueued[(string) $entry['_channelSourceMessageId']] = true;
            }
        }

        if (in_array($channel, ['messenger', 'instagram'], true)) {
            $messages = $root->fetchAll(
                "SELECT m.id AS source_row_id, m.mid AS source_message_id, m.contact_id,
                        m.message_text, m.message_type, m.attachment_url, m.attachments_json,
                        m.media_mime_type, m.file_name, m.message_at, m.reply_to_mid AS reply_to_id,
                        c.psid AS external_contact_id, c.name AS sender_name, c.channel AS contact_channel,
                        c.channel_account_id AS source_account_id, c.channel_account_name AS source_account_name,
                        NULL AS customer_phone
                 FROM messenger_messages m
                 JOIN messenger_contacts c ON c.id = m.contact_id
                 WHERE m.direction = 'inbound' AND m.mid IS NOT NULL AND m.mid <> ''
                   AND m.message_type NOT IN ('reaction','unsent') AND m.contact_id = :contact_id
                   AND c.channel = :channel
                   AND m.message_at >= :started_at AND m.mid <> :primary_id
                 ORDER BY m.message_at ASC, m.id ASC LIMIT 30",
                ['contact_id' => $contactId, 'channel' => $channel, 'started_at' => $startedAt, 'primary_id' => $primarySourceId],
            );
        } else {
            $messages = $root->fetchAll(
                "SELECT m.id AS source_row_id, m.wa_message_id AS source_message_id, m.contact_id,
                        COALESCE(NULLIF(m.message_text, ''), m.caption) AS message_text,
                        m.message_type, m.media_url AS attachment_url, NULL AS attachments_json,
                        m.media_mime_type, m.file_name, m.message_at, m.reply_to_message_id AS reply_to_id,
                        c.wa_id AS external_contact_id, c.name AS sender_name, c.phone_number AS customer_phone,
                        c.phone_number_id AS source_account_id, c.channel_account_name AS source_account_name
                 FROM whatsapp_messages m
                 JOIN whatsapp_contacts c ON c.id = m.contact_id
                 WHERE m.direction = 'inbound' AND m.wa_message_id IS NOT NULL AND m.wa_message_id <> ''
                   AND m.message_type <> 'reaction' AND m.contact_id = :contact_id
                   AND m.message_at >= :started_at AND m.wa_message_id <> :primary_id
                 ORDER BY m.message_at ASC, m.id ASC LIMIT 30",
                ['contact_id' => $contactId, 'started_at' => $startedAt, 'primary_id' => $primarySourceId],
            );
        }

        $queued = 0;
        foreach ($messages as $message) {
            $sourceId = (string) ($message['source_message_id'] ?? '');
            if ($sourceId === '' || isset($alreadyQueued[$sourceId])) continue;
            $state = Database::fetchOne(
                'SELECT status FROM channel_message_states WHERE channel = :channel AND source_message_id = :source_id LIMIT 1',
                ['channel' => $channel, 'source_id' => $sourceId],
            );
            $processingStatus = (string) ($state['status'] ?? '');
            if (in_array($processingStatus, ['sent', 'skipped', 'handoff', 'ready', 'sending'], true)) continue;
            if ($processingStatus === '') {
                Database::run(
                    "INSERT IGNORE INTO channel_message_states (channel, source_message_id, source_row_id, contact_id, status)
                     VALUES (:channel, :source_id, :row_id, :contact_id, 'pending')",
                    ['channel' => $channel, 'source_id' => $sourceId, 'row_id' => (string) $message['source_row_id'], 'contact_id' => $contactId],
                );
            }
            $candidate = self::orchestratorPayload($channel, $message);
            $candidate['_channelSourceMessageId'] = $sourceId;
            $candidate['_channelSourceMessageAt'] = (string) $message['message_at'];
            $result = Orchestrator::processInbound($tenantId, $candidate);
            if (!empty($result['queued']) || !empty($result['processing'])) {
                Database::run(
                    "UPDATE channel_message_states SET status = 'pending', updated_at = UTC_TIMESTAMP()
                     WHERE channel = :channel AND source_message_id = :source_id AND status = 'processing'",
                    ['channel' => $channel, 'source_id' => $sourceId],
                );
                $alreadyQueued[$sourceId] = true;
                $queued++;
            }
        }
        return $queued;
    }

    private static function inboundMessages(string $channel, string $cursorAt, int $limit): array
    {
        if (in_array($channel, ['messenger', 'instagram'], true)) {
            return $GLOBALS['mamepilot_database']->fetchAll(
                "SELECT m.id AS source_row_id, m.mid AS source_message_id, m.contact_id,
                        m.message_text, m.message_type, m.attachment_url, m.attachments_json,
                        m.media_mime_type, m.file_name, m.message_at, m.reply_to_mid AS reply_to_id,
                        c.psid AS external_contact_id, c.name AS sender_name, c.channel AS contact_channel,
                        NULL AS customer_phone
                 FROM messenger_messages m
                 JOIN messenger_contacts c ON c.id = m.contact_id
                 WHERE m.direction = 'inbound' AND m.mid IS NOT NULL AND m.mid <> ''
                   AND m.message_type NOT IN ('reaction', 'unsent')
                   AND c.channel = :channel
                   AND m.message_at >= :cursor_at
                 ORDER BY m.message_at ASC, m.id ASC
                 LIMIT {$limit}",
                ['cursor_at' => $cursorAt, 'channel' => $channel]
            );
        }

        return $GLOBALS['mamepilot_database']->fetchAll(
            "SELECT m.id AS source_row_id, m.wa_message_id AS source_message_id, m.contact_id,
                    COALESCE(NULLIF(m.message_text, ''), m.caption) AS message_text,
                    m.message_type, m.media_url AS attachment_url, NULL AS attachments_json,
                    m.media_mime_type, m.file_name, m.message_at, m.reply_to_message_id AS reply_to_id,
                    c.wa_id AS external_contact_id, c.name AS sender_name, c.phone_number AS customer_phone
             FROM whatsapp_messages m
             JOIN whatsapp_contacts c ON c.id = m.contact_id
             WHERE m.direction = 'inbound' AND m.wa_message_id IS NOT NULL AND m.wa_message_id <> ''
               AND m.message_type <> 'reaction'
               AND m.message_at >= :cursor_at
             ORDER BY m.message_at ASC, m.id ASC
             LIMIT {$limit}",
            ['cursor_at' => $cursorAt]
        );
    }

    private static function handleMessage(string $channel, array $message): string
    {
        $sourceId = (string) $message['source_message_id'];
        $state = Database::fetchOne(
            'SELECT * FROM channel_message_states WHERE channel = :channel AND source_message_id = :source_id',
            ['channel' => $channel, 'source_id' => $sourceId]
        );

        if ($state === null) {
            Database::run(
                "INSERT IGNORE INTO channel_message_states
                    (channel, source_message_id, source_row_id, contact_id, status)
                 VALUES (:channel, :source_id, :row_id, :contact_id, 'pending')",
                [
                    'channel' => $channel,
                    'source_id' => $sourceId,
                    'row_id' => (string) $message['source_row_id'],
                    'contact_id' => (string) $message['contact_id'],
                ]
            );
            $state = Database::fetchOne(
                'SELECT * FROM channel_message_states WHERE channel = :channel AND source_message_id = :source_id',
                ['channel' => $channel, 'source_id' => $sourceId]
            );
            if ($state === null) {
                throw new RuntimeException("Could not create sync state for {$channel} message {$sourceId}.");
            }
        }

        if ($state['status'] === 'sent') {
            self::finishReplyDelivery($channel, $message, $sourceId);
            return 'done';
        }
        if (in_array($state['status'], ['handoff', 'skipped'], true)) return 'done';

        if ($state['status'] === 'sending') {
            if (!self::claimStaleSending($channel, $sourceId)) return 'waiting';
            $existing = self::findExistingOutbound($channel, (string) $message['contact_id'], $sourceId);
            if ($existing !== null) {
                self::markSent($channel, $sourceId, $existing);
                self::finishReplyDelivery($channel, $message, $sourceId);
                return 'done';
            }
            Database::run(
                "UPDATE channel_message_states SET status = 'ready', updated_at = UTC_TIMESTAMP()
                 WHERE channel = :channel AND source_message_id = :source_id AND status = 'sending'",
                ['channel' => $channel, 'source_id' => $sourceId]
            );
            $state['status'] = 'ready';
        }

        if ($state['status'] === 'processing') {
            $claimed = Database::run(
                "UPDATE channel_message_states SET updated_at = UTC_TIMESTAMP(), attempts = attempts + 1
                 WHERE channel = :channel AND source_message_id = :source_id AND status = 'processing'
                   AND updated_at < UTC_TIMESTAMP() - INTERVAL 30 MINUTE",
                ['channel' => $channel, 'source_id' => $sourceId]
            )->rowCount();
            if ($claimed !== 1) return 'waiting';
            $state['status'] = 'processing';
        }

        if ($state['status'] === 'failed' && trim((string) ($state['reply_text'] ?? '')) !== '') {
            Database::run(
                "UPDATE channel_message_states SET status = 'ready', updated_at = UTC_TIMESTAMP()
                 WHERE channel = :channel AND source_message_id = :source_id AND status = 'failed'",
                ['channel' => $channel, 'source_id' => $sourceId]
            );
            $state['status'] = 'ready';
        }

        if ($state['status'] === 'ready') {
            return self::publishReply($channel, $message, $state) ? 'done' : 'waiting';
        }

        $claim = Database::run(
            "UPDATE channel_message_states SET status = 'processing', attempts = attempts + 1,
                    error_message = NULL, updated_at = UTC_TIMESTAMP()
             WHERE channel = :channel AND source_message_id = :source_id AND status IN ('pending','failed')",
            ['channel' => $channel, 'source_id' => $sourceId]
        );
        if ($claim->rowCount() !== 1) return 'waiting';

        try {
            $result = Orchestrator::processInbound(
                MamePilotTenantContext::tenantId(),
                self::orchestratorPayload($channel, $message)
            );
        } catch (Throwable $e) {
            self::markFailed($channel, $sourceId, $e->getMessage());
            throw $e;
        }

        if (!empty($result['queued']) || !empty($result['processing'])) {
            Database::run(
                "UPDATE channel_message_states SET status = 'pending', updated_at = UTC_TIMESTAMP()
                 WHERE channel = :channel AND source_message_id = :source_id AND status = 'processing'",
                ['channel' => $channel, 'source_id' => $sourceId]
            );
            return 'waiting';
        }

        $duplicate = !empty($result['duplicate'])
            ? self::duplicateOutcome($channel, $sourceId)
            : ['reply' => null, 'replyMessageId' => null, 'handoff' => false];
        $coalescedSourceIds = array_values(array_unique(array_filter(array_map('strval', (array) ($result['coalescedSourceMessageIds'] ?? [])))));
        $reply = trim((string) ($duplicate['reply'] ?? $result['reply'] ?? ''));
        $replyMessageId = $duplicate['replyMessageId'] ?? $result['replyMessageId'] ?? null;
        $handoff = !empty($result['handoff']) || !empty($duplicate['handoff']);
        if ($handoff) {
            self::markCoalescedMessages($channel, $coalescedSourceIds, 'handoff', $replyMessageId, null);
            Database::run(
                "UPDATE channel_message_states SET status = :status, reply_message_id = :reply_id,
                        reply_text = :reply_text, updated_at = UTC_TIMESTAMP()
                 WHERE channel = :channel AND source_message_id = :source_id",
                [
                    'status' => $reply !== '' ? 'ready' : 'handoff',
                    'reply_id' => $replyMessageId,
                    'reply_text' => $reply !== '' ? $reply : null,
                    'channel' => $channel,
                    'source_id' => $sourceId,
                ]
            );
            if ($reply === '') return 'done';
            $state['status'] = 'ready';
            $state['reply_text'] = $reply;
            return self::publishReply($channel, $message, $state) ? 'done' : 'waiting';
        }

        if ($reply === '') {
            self::markCoalescedMessages($channel, $coalescedSourceIds, 'skipped', null, null);
            Database::run(
                "UPDATE channel_message_states SET status = 'skipped', updated_at = UTC_TIMESTAMP()
                 WHERE channel = :channel AND source_message_id = :source_id",
                ['channel' => $channel, 'source_id' => $sourceId]
            );
            return 'done';
        }

        self::markCoalescedMessages($channel, $coalescedSourceIds, 'skipped', $replyMessageId, $reply);
        Database::run(
            "UPDATE channel_message_states SET status = 'ready', reply_message_id = :reply_id,
                    reply_text = :reply_text, updated_at = UTC_TIMESTAMP()
             WHERE channel = :channel AND source_message_id = :source_id",
            [
                'reply_id' => $replyMessageId,
                'reply_text' => $reply,
                'channel' => $channel,
                'source_id' => $sourceId,
            ]
        );
        $state['status'] = 'ready';
        $state['reply_text'] = $reply;
        return self::publishReply($channel, $message, $state) ? 'done' : 'waiting';
    }

    private static function markCoalescedMessages(string $channel, array $sourceIds, string $status, ?string $replyMessageId, ?string $replyText): void
    {
        foreach ($sourceIds as $sourceId) {
            $sourceId = (string) $sourceId;
            if ($sourceId === '') continue;
            Database::run(
                'UPDATE channel_message_states SET status = :status, reply_message_id = :reply_id,
                        reply_text = :reply_text, error_message = :note, updated_at = UTC_TIMESTAMP()
                 WHERE channel = :channel AND source_message_id = :source_id
                   AND status IN (:pending, :processing, :failed)',
                [
                    'status' => $status,
                    'reply_id' => $replyMessageId,
                    'reply_text' => $replyText,
                    'note' => null,
                    'channel' => $channel,
                    'source_id' => $sourceId,
                    'pending' => 'pending',
                    'processing' => 'processing',
                    'failed' => 'failed',
                ],
            );
        }
    }

    private static function orchestratorPayload(string $channel, array $message): array
    {
        $rawText = trim((string) ($message['message_text'] ?? ''));
        $attachments = self::attachments($message);
        $text = $rawText !== '' ? $rawText : '[Customer sent a ' . ($attachments[0]['type'] ?? 'message') . ' attachment]';
        $replyToId = trim((string) ($message['reply_to_id'] ?? ''));
        $quoted = self::quotedMessage($channel, $replyToId);
        $sourceChannel = $channel === 'whatsapp'
            ? 'whatsapp'
            : (($message['contact_channel'] ?? 'messenger') === 'instagram' ? 'instagram' : 'facebook');
        $customerPrefix = match ($sourceChannel) {
            'instagram' => 'ig_',
            'whatsapp' => 'wa_',
            default => 'fb_',
        };

        return [
            'channel' => $channel,
            'sourceChannel' => $sourceChannel,
            'sourceAccountId' => (string) ($message['source_account_id'] ?? ''),
            'sourceAccountName' => trim((string) ($message['source_account_name'] ?? '')),
            'text' => $text,
            'channelContactId' => (string) $message['contact_id'],
            'externalMessageId' => self::externalMessageId($channel, (string) $message['source_message_id']),
            'replyToMessageId' => $replyToId !== '' ? $replyToId : null,
            'quotedText' => $quoted['text'] ?? null,
            'quotedSenderName' => $quoted['senderName'] ?? null,
            'customerExternalId' => $customerPrefix . (string) $message['external_contact_id'],
            'customerPhone' => (string) ($message['customer_phone'] ?? ''),
            'senderName' => trim((string) ($message['sender_name'] ?? '')) ?: 'Customer',
            'attachments' => $attachments,
            '_channelSourceMessageId' => (string) $message['source_message_id'],
            '_channelSourceMessageAt' => (string) ($message['message_at'] ?? ''),
        ];
    }

    /**
     * Read the message another message replies to, so the primary agent sees the
     * quoted text alongside the customer's reply. Returns null when it is unknown.
     */
    public static function quotedMessage(string $channel, string $replyToId): ?array
    {
        $replyToId = trim($replyToId);
        if ($replyToId === '') return null;
        $root = $GLOBALS['mamepilot_database'] ?? null;
        if (!$root instanceof \App\Database) return null;

        if (in_array($channel, ['messenger', 'instagram'], true)) {
            $row = $root->fetchOne(
                "SELECT m.message_text AS text, m.direction, c.name AS sender_name
                 FROM messenger_messages m
                 JOIN messenger_contacts c ON c.id = m.contact_id
                 WHERE m.mid = :id AND c.channel = :channel LIMIT 1",
                [':id' => $replyToId, ':channel' => $channel]
            );
        } else {
            $row = $root->fetchOne(
                "SELECT COALESCE(NULLIF(m.message_text, ''), m.caption) AS text, m.direction, c.name AS sender_name
                 FROM whatsapp_messages m
                 LEFT JOIN whatsapp_contacts c ON c.id = m.contact_id
                 WHERE m.wa_message_id = :id LIMIT 1",
                [':id' => $replyToId]
            );
        }
        if (!is_array($row)) return null;
        $quotedText = trim((string) ($row['text'] ?? ''));
        if ($quotedText === '') return null;
        $outbound = (string) ($row['direction'] ?? '') === 'outbound';
        $senderName = $outbound ? '' : trim((string) ($row['sender_name'] ?? ''));

        return [
            'text' => $quotedText,
            'senderName' => $senderName !== '' ? $senderName : ($outbound ? 'the business' : 'the customer'),
            'fromAgent' => $outbound,
        ];
    }

    private static function externalMessageId(string $channel, string $sourceId): string
    {
        $prefix = $channel === 'messenger' ? 'm:' : ($channel === 'instagram' ? 'i:' : 'w:');
        return $prefix . substr(hash('sha256', $sourceId), 0, 62);
    }

    private static function attachments(array $message): array
    {
        $items = Database::decodeJson(isset($message['attachments_json']) ? (string) $message['attachments_json'] : null);
        if (!is_array($items)) $items = [];

        if ($items === [] && trim((string) ($message['attachment_url'] ?? '')) !== '') {
            $items[] = [
                'type' => $message['message_type'] ?? 'file',
                'url' => $message['attachment_url'],
                'name' => $message['file_name'] ?? 'attachment',
                'mimeType' => $message['media_mime_type'] ?? null,
            ];
        }

        $attachments = [];
        foreach ($items as $item) {
            if (!is_array($item)) continue;
            $payload = is_array($item['payload'] ?? null) ? $item['payload'] : [];
            $url = trim((string) ($item['url'] ?? $payload['url'] ?? ''));
            if ($url === '') continue;
            $type = strtolower((string) ($item['type'] ?? 'file'));
            $type = in_array($type, ['image', 'audio'], true) ? $type : 'file';
            $attachments[] = [
                'type' => $type,
                'url' => $url,
                'name' => (string) ($item['name'] ?? $item['title'] ?? $message['file_name'] ?? 'attachment'),
                'insights' => ['mimeType' => $item['mimeType'] ?? $message['media_mime_type'] ?? null],
            ];
        }
        return $attachments;
    }

    private static function duplicateOutcome(string $channel, string $sourceId): array
    {
        $externalId = $channel . ':' . $sourceId;
        $run = Database::fetchOne(
            'SELECT r.decision, r.reply_message_id, m.sender, m.text
             FROM messages inbound
             JOIN orchestration_runs r
               ON r.tenant_id = inbound.tenant_id AND r.inbound_message_id = inbound.id
             LEFT JOIN messages m
               ON m.tenant_id = r.tenant_id AND m.id = r.reply_message_id
             WHERE inbound.tenant_id = :tenant_id AND inbound.external_message_id = :external_id
             ORDER BY r.created_at DESC LIMIT 1',
            ['tenant_id' => MamePilotTenantContext::tenantId(), 'external_id' => $externalId]
        );
        if (($run['decision'] ?? null) === 'handoff') {
            return ['reply' => null, 'replyMessageId' => $run['reply_message_id'] ?? null, 'handoff' => true];
        }
        if (in_array($run['decision'] ?? null, ['send', 'clarify'], true)
            && ($run['sender'] ?? null) === 'ai'
            && trim((string) ($run['text'] ?? '')) !== '') {
            return [
                'reply' => (string) $run['text'],
                'replyMessageId' => $run['reply_message_id'] ?? null,
                'handoff' => false,
            ];
        }
        return ['reply' => null, 'replyMessageId' => null, 'handoff' => false];
    }

    private static function publishReply(string $channel, array $message, array $state): bool
    {
        $sourceId = (string) $message['source_message_id'];
        $existing = self::findExistingOutbound($channel, (string) $message['contact_id'], $sourceId);
        if ($existing !== null) {
            self::markSent($channel, $sourceId, $existing);
            self::finishReplyDelivery($channel, $message, $sourceId);
            return true;
        }

        $claim = Database::run(
            "UPDATE channel_message_states SET status = 'sending', updated_at = UTC_TIMESTAMP()
             WHERE channel = :channel AND source_message_id = :source_id AND status = 'ready'",
            ['channel' => $channel, 'source_id' => $sourceId]
        );
        if ($claim->rowCount() !== 1) return false;

        try {
            $database = $GLOBALS['mamepilot_database'];
            $config = $GLOBALS['mamepilot_config'];
            $userId = self::systemUserId($database);
            $auth = $GLOBALS['mamepilot_auth']->forUserId($userId);
            $params = [
                'contactId' => (string) $message['contact_id'],
                'text' => (string) $state['reply_text'],
            ];
            if ($channel === 'messenger') {
                $params['replyToMid'] = $sourceId;
                $outbound = (new \App\MessengerApi($database, $auth, $config))->sendMessengerMessage($params);
            } elseif ($channel === 'instagram') {
                $params['replyToMid'] = $sourceId;
                $outbound = (new \App\MessengerApi($database, $auth, $config))->sendMessengerMessage($params);
            } else {
                $params['replyToMessageId'] = $sourceId;
                $outbound = (new \App\WhatsAppApi($database, $auth, $config))->sendWhatsAppMessage($params);
            }
            $outboundId = (string) ($outbound['id'] ?? $outbound['messageId'] ?? '');
            Database::run(
                "UPDATE channel_message_states SET status = 'sent', outbound_message_id = :outbound_id,
                        error_message = NULL, updated_at = UTC_TIMESTAMP()
                 WHERE channel = :channel AND source_message_id = :source_id AND status = 'sending'",
                [
                    'outbound_id' => $outboundId !== '' ? $outboundId : null,
                    'channel' => $channel,
                    'source_id' => $sourceId,
                ]
            );
            self::finishReplyDelivery($channel, $message, $sourceId);
            return true;
        } catch (Throwable $e) {
            self::notifyAgentProcessingFinished($channel, (string) $message['contact_id']);
            self::markFailed($channel, $sourceId, $e->getMessage());
            throw $e;
        }
    }

    private static function finishReplyDelivery(string $channel, array $message, string $sourceId): void
    {
        self::notifyAgentProcessingFinished($channel, (string) $message['contact_id']);

        try {
            $tenantId = MamePilotTenantContext::tenantId();
            Database::run(
                "UPDATE conversations
                 SET unread_count = 0
                 WHERE tenant_id = :tenant_id
                   AND id IN (
                       SELECT conversation_id FROM messages
                       WHERE tenant_id = :message_tenant_id
                         AND sender = 'customer'
                         AND external_message_id = :external_id
                   )",
                [
                    'tenant_id' => $tenantId,
                    'message_tenant_id' => $tenantId,
                    'external_id' => self::externalMessageId($channel, $sourceId),
                ]
            );
        } catch (Throwable $e) {
            error_log('[Inbox channel] Could not mark the replied-to conversation as seen: ' . $e->getMessage());
        }
    }

    private static function systemUserId(\App\Database $database): string
    {
        $user = $database->fetchOne(
            "SELECT id FROM users
             WHERE deleted_at IS NULL
             ORDER BY is_system DESC, CASE WHEN role IN ('Admin','Developer') THEN 0 ELSE 1 END,
                      created_at ASC, id ASC
             LIMIT 1"
        );
        if ($user === null) {
            throw new RuntimeException('A MamePilot user is required to send automated channel replies.');
        }
        return (string) $user['id'];
    }

    private static function findExistingOutbound(string $channel, string $contactId, string $sourceId): ?string
    {
        if (in_array($channel, ['messenger', 'instagram'], true)) {
            $row = $GLOBALS['mamepilot_database']->fetchOne(
                "SELECT mid FROM messenger_messages
                 WHERE contact_id = :contact_id AND direction = 'outbound' AND reply_to_mid = :source_id
                 ORDER BY message_at DESC, id DESC LIMIT 1",
                ['contact_id' => $contactId, 'source_id' => $sourceId]
            );
            $id = $row['mid'] ?? null;
        } else {
            $row = $GLOBALS['mamepilot_database']->fetchOne(
                "SELECT wa_message_id FROM whatsapp_messages
                 WHERE contact_id = :contact_id AND direction = 'outbound' AND reply_to_message_id = :source_id
                 ORDER BY message_at DESC, id DESC LIMIT 1",
                ['contact_id' => $contactId, 'source_id' => $sourceId]
            );
            $id = $row['wa_message_id'] ?? null;
        }
        return is_string($id) && $id !== '' ? $id : null;
    }

    private static function claimStaleSending(string $channel, string $sourceId): bool
    {
        return Database::run(
            "UPDATE channel_message_states SET updated_at = UTC_TIMESTAMP()
             WHERE channel = :channel AND source_message_id = :source_id AND status = 'sending'
               AND updated_at < UTC_TIMESTAMP() - INTERVAL 10 MINUTE",
            ['channel' => $channel, 'source_id' => $sourceId]
        )->rowCount() === 1;
    }

    private static function markSent(string $channel, string $sourceId, string $outboundId): void
    {
        Database::run(
            "UPDATE channel_message_states SET status = 'sent', outbound_message_id = :outbound_id,
                    error_message = NULL, updated_at = UTC_TIMESTAMP()
             WHERE channel = :channel AND source_message_id = :source_id",
            ['outbound_id' => $outboundId, 'channel' => $channel, 'source_id' => $sourceId]
        );
    }

    private static function markFailed(string $channel, string $sourceId, string $error): void
    {
        Database::run(
            "UPDATE channel_message_states SET status = 'failed', error_message = :error,
                    updated_at = UTC_TIMESTAMP()
             WHERE channel = :channel AND source_message_id = :source_id",
            [
                'error' => mb_substr($error, 0, 2000),
                'channel' => $channel,
                'source_id' => $sourceId,
            ]
        );
    }

    private static function advanceCursor(string $channel, string $messageAt): void
    {
        Database::run(
            'UPDATE channel_sync_cursors SET cursor_at = GREATEST(cursor_at, :message_at),
                    updated_at = UTC_TIMESTAMP() WHERE channel = :channel',
            ['message_at' => $messageAt, 'channel' => $channel]
        );
    }
}
