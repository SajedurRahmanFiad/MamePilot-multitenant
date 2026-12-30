<?php
declare(strict_types=1);

/**
 * InboxPage: conversations, thread, staff replies, notes, takeover/pause,
 * assignment, transfer-to-team, priority/tags, canned replies, customer
 * context sidebar, AI reply correction.
 */
final class InboxController
{
    // ------------------------------------------------------------------ list
    public static function conversations(Request $req): void
    {
        $ctx = $req->auth;
        $tenantId = $ctx->requireTenantId($req);
        $status = (string) $req->q('status', 'all');
        $channel = (string) $req->q('channel', '');
        $q = trim((string) $req->q('q', ''));
        $priority = (string) $req->q('priority', '');
        $limit = min($status === 'handoff' ? 500 : 200, Validator::int($req->q('limit'), 100));

        $where = ['c.tenant_id = :t'];
        $params = ['t' => $tenantId];
        if (in_array($status, ['unassigned', 'needs_human', 'ai_handling', 'waiting', 'resolved'], true)) {
            if ($status === 'unassigned') $where[] = 'c.assigned_staff_id IS NULL AND c.status != :rs';
            else $where[] = 'c.status = :st';
            $params['st'] = $status;
            $params['rs'] = 'resolved';
        }
        if ($status === 'handoff') $where[] = 'c.handoff = 1';
        if ($status === 'unread') $where[] = 'c.unread_count > 0';
        if (in_array($channel, ['whatsapp', 'messenger', 'instagram'], true)) {
            $where[] = 'c.channel = :ch';
            $params['ch'] = $channel;
        }
        if (in_array($priority, ['urgent', 'high', 'medium', 'low'], true)) {
            $where[] = 'c.priority = :pr';
            $params['pr'] = $priority;
        }
        if ($q !== '') {
            $where[] = '(cu.name LIKE :q OR cu.phone LIKE :q OR c.last_message_preview LIKE :q)';
            $params['q'] = '%' . $q . '%';
        }

        $rows = Database::fetchAll(
            'SELECT c.*, cu.name AS customer_name, cu.phone AS customer_phone, cu.external_id AS customer_external_id,
                    u.name AS staff_name
             FROM conversations c
             JOIN customers cu ON cu.id = c.customer_id
             LEFT JOIN users u ON u.id = c.assigned_staff_id
             WHERE ' . implode(' AND ', $where) . '
             ORDER BY c.last_message_at DESC, c.created_at DESC LIMIT ' . $limit,
            $params
        );

        Response::json(['conversations' => array_map([self::class, 'shapeConversation'], $rows)]);
    }

    public static function conversation(Request $req): void
    {
        $ctx = $req->auth;
        $tenantId = $ctx->requireTenantId($req);
        $row = self::findConversation($tenantId, $req->params['id']);
        $out = self::shapeConversation($row);
        $out['customer'] = self::customerProfile($tenantId, $row['customer_id']);
        $sources = Database::fetchAll(
            'SELECT ms.* FROM message_sources ms
             JOIN messages m ON m.id = ms.message_id
             WHERE m.conversation_id = :c ORDER BY ms.score DESC LIMIT 6',
            ['c' => $row['id']]
        );
        $out['retrievedSources'] = array_map(fn($s) => [
            'id' => $s['id'], 'sourceId' => $s['source_id'], 'sourceType' => $s['source_type'], 'title' => $s['title'], 'score' => (float) $s['score'],
            'snippet' => (string) $s['snippet'],
        ], $sources);
        Response::json(['conversation' => $out]);
    }

    public static function debug(Request $req): void
    {
        $ctx = $req->auth;
        $tenantId = $ctx->requireTenantId($req);
        $resolved = self::resolveChannelConversation($tenantId, $req);
        if (!$resolved) Response::json(['entries' => [], 'conversationId' => null, 'handoff' => false]);
        Response::json([
            'entries' => self::conversationTrace($tenantId, (string) $resolved['conversation']['id']),
            'conversationId' => (string) $resolved['conversation']['id'],
            'handoff' => !empty($resolved['conversation']['handoff']),
        ]);
    }

    /** Resolve the inbox contact query (channel + external contact id) to its rows. */
    private static function resolveChannelConversation(string $tenantId, Request $req): ?array
    {
        $channel = (string) $req->q('channel', '');
        $externalContactId = trim((string) $req->q('externalContactId', ''));
        if (!in_array($channel, ['messenger', 'instagram', 'whatsapp'], true) || $externalContactId === '') {
            Response::error('channel and externalContactId are required', 422);
        }
        $externalId = ($channel === 'messenger' ? 'fb_' : ($channel === 'instagram' ? 'ig_' : 'wa_')) . $externalContactId;
        $customer = Database::fetchOne(
            'SELECT id FROM customers WHERE tenant_id = :t AND external_id = :e LIMIT 1',
            ['t' => $tenantId, 'e' => $externalId]
        );
        if (!$customer) return null;
        $conversation = Database::fetchOne(
            'SELECT id, handoff FROM conversations WHERE tenant_id = :t AND customer_id = :c AND channel = :ch ORDER BY last_message_at DESC LIMIT 1',
            ['t' => $tenantId, 'c' => $customer['id'], 'ch' => $channel]
        );
        if (!$conversation) return null;
        return ['customer' => $customer, 'conversation' => $conversation];
    }

    /** Inbox contacts whose conversation has been handed off to a human. */
    public static function attention(Request $req): void
    {
        $ctx = $req->auth;
        $tenantId = $ctx->requireTenantId($req);
        $contacts = [];
        foreach (Database::fetchAll(
            'SELECT c.channel, cu.external_id
             FROM conversations c
             JOIN customers cu ON cu.id = c.customer_id
             WHERE c.tenant_id = :t AND c.handoff = 1',
            ['t' => $tenantId]
        ) as $row) {
            $channel = (string) ($row['channel'] ?? '');
            if (!in_array($channel, ['messenger', 'instagram', 'whatsapp'], true)) continue;
            $externalId = (string) ($row['external_id'] ?? '');
            if ($externalId === '') continue;
            $prefix = $channel === 'messenger' ? 'fb_' : ($channel === 'instagram' ? 'ig_' : 'wa_');
            $externalContactId = str_starts_with($externalId, $prefix) ? substr($externalId, strlen($prefix)) : $externalId;
            if ($externalContactId === '') continue;
            $contacts[] = ['channel' => $channel, 'externalContactId' => $externalContactId];
        }
        Response::json(['contacts' => $contacts]);
    }

    /**
     * Clear the agent debug trace and the conversation history so the worker
     * treats the next inbound message as a brand-new conversation.
     */
    public static function clearDebug(Request $req): void
    {
        $ctx = $req->auth;
        $tenantId = $ctx->requireTenantId($req);
        $ctx->require('takeover_ai');
        $conversation = self::findConversation($tenantId, $req->params['id']);
        $conversationId = (string) $conversation['id'];

        Database::transaction(static function () use ($tenantId, $conversationId): void {
            $lockQuery = 'SELECT id FROM conversations WHERE tenant_id = :t AND id = :c';
            if (Database::driver() === 'mysql') $lockQuery .= ' FOR UPDATE';
            if (!Database::fetchOne($lockQuery, ['t' => $tenantId, 'c' => $conversationId])) {
                throw new RuntimeException('Conversation could not be locked before clearing its history.');
            }
            $runIds = array_column(Database::fetchAll(
                'SELECT id FROM orchestration_runs WHERE tenant_id = :t AND conversation_id = :c',
                ['t' => $tenantId, 'c' => $conversationId]
            ), 'id');
            if ($runIds !== []) {
                $marks = [];
                $params = ['t' => $tenantId];
                foreach ($runIds as $index => $runId) {
                    $marks[] = ':run' . $index;
                    $params['run' . $index] = $runId;
                }
                $in = implode(',', $marks);
                Database::run('DELETE FROM agent_runs WHERE tenant_id = :t AND orchestration_run_id IN (' . $in . ')', $params);
                Database::run('DELETE FROM orchestration_runs WHERE tenant_id = :t AND id IN (' . $in . ')', $params);
            }
            Database::run('DELETE FROM failed_cases WHERE tenant_id = :t AND conversation_id = :c', ['t' => $tenantId, 'c' => $conversationId]);
            Database::run('DELETE FROM messages WHERE tenant_id = :t AND conversation_id = :c', ['t' => $tenantId, 'c' => $conversationId]);
            Database::update('conversations', [
                'summary' => null,
                'ai_processing_token' => null,
                'ai_processing_started_at' => null,
                'ai_processing_buffer' => null,
                'unread_count' => 0,
                'last_message_preview' => null,
                'last_message_at' => null,
                'first_response_at' => null,
            ], 'tenant_id = :t AND id = :c', ['t' => $tenantId, 'c' => $conversationId]);
        });

        Response::json(['cleared' => true, 'entries' => []]);
    }

    public static function conversationDebug(Request $req): void
    {
        $ctx = $req->auth;
        $tenantId = $ctx->requireTenantId($req);
        $conversation = self::findConversation($tenantId, $req->params['id']);
        Response::json(['entries' => self::conversationTrace($tenantId, (string) $conversation['id'])]);
    }

    /**
     * Per-step agent activity for a conversation: orchestration runs, the tool
     * calls inside each plan, and every agent-run event (model calls, tool
     * executions, token usage). This is the same detail the Playground shows.
     */
    private static function conversationTrace(string $tenantId, string $conversationId): array
    {
        $runs = Database::fetchAll(
            'SELECT id, status, decision, confidence, latency_ms, error_message, plan, created_at
             FROM orchestration_runs
             WHERE tenant_id = :t AND conversation_id = :c
             ORDER BY created_at DESC LIMIT 25',
            ['t' => $tenantId, 'c' => $conversationId],
        );

        $entries = [];
        $runIds = array_column($runs, 'id');
        foreach ($runs as $run) {
            $plan = AgentTrace::redact(Database::decodeJson($run['plan'] ?? null) ?: []);
            $entries[] = [
                '_sortAt' => (string) $run['created_at'],
                'id' => 'run-' . $run['id'],
                'at' => Util::ts($run['created_at']),
                'runId' => (string) $run['id'],
                'stage' => 'orchestration',
                'status' => (string) ($run['status'] ?? 'running'),
                'decision' => (string) ($run['decision'] ?? ''),
                'confidence' => isset($run['confidence']) ? (float) $run['confidence'] : null,
                'message' => trim((string) ($run['error_message'] ?? '')) !== '' ? 'Orchestration failed.' : 'Orchestration run.',
                'error' => (string) ($run['error_message'] ?? ''),
                'latencyMs' => (int) ($run['latency_ms'] ?? 0),
                'plan' => $plan,
            ];
            foreach ((array) ($plan['toolCalls'] ?? []) as $index => $call) {
                if (!is_array($call)) continue;
                $entries[] = [
                    '_sortAt' => (string) $run['created_at'],
                    'id' => 'run-call-' . $run['id'] . '-' . $index,
                    'at' => Util::ts($run['created_at']),
                    'runId' => (string) $run['id'],
                    'stage' => 'tool_call',
                    'status' => !empty($call['ok']) ? 'completed' : 'failed',
                    'agentId' => 'primary_conversation_agent',
                    'toolName' => (string) ($call['name'] ?? ''),
                    'message' => (string) ($call['result']['message'] ?? ''),
                    'error' => (string) ($call['result']['error'] ?? ''),
                    'input' => $call['arguments'] ?? null,
                    'output' => $call['result'] ?? null,
                ];
            }
        }

        if ($runIds) {
            $marks = [];
            $params = ['t' => $tenantId];
            foreach ($runIds as $index => $runId) {
                $marks[] = ':run' . $index;
                $params['run' . $index] = $runId;
            }
            $events = Database::fetchAll(
                'SELECT id, orchestration_run_id, agent_id, tool_name, status, input, output, latency_ms, created_at
                 FROM agent_runs
                 WHERE tenant_id = :t AND orchestration_run_id IN (' . implode(',', $marks) . ')
                 ORDER BY created_at DESC LIMIT 500',
                $params,
            );
            foreach ($events as $event) {
                $input = AgentTrace::redact(Database::decodeJson($event['input'] ?? null) ?: []);
                $output = AgentTrace::redact(Database::decodeJson($event['output'] ?? null) ?: []);
                $entries[] = [
                    '_sortAt' => (string) $event['created_at'],
                    'id' => 'event-' . $event['id'],
                    'at' => Util::ts($event['created_at']),
                    'runId' => (string) $event['orchestration_run_id'],
                    'stage' => (string) ($input['stage'] ?? 'agent'),
                    'status' => (string) ($event['status'] ?? 'completed'),
                    'agentId' => (string) ($event['agent_id'] ?? ''),
                    'toolName' => (string) ($event['tool_name'] ?? ''),
                    'message' => (string) ($input['message'] ?? $output['message'] ?? ''),
                    'error' => (string) ($output['error'] ?? ''),
                    'latencyMs' => (int) ($event['latency_ms'] ?? 0),
                    'iteration' => $input['iteration'] ?? null,
                    'attempt' => $input['attempt'] ?? null,
                    'maxAttempts' => $input['maxAttempts'] ?? null,
                    'availableTools' => $input['availableTools'] ?? [],
                    'inputKeys' => $input['inputKeys'] ?? [],
                    'toolResults' => $input['toolResults'] ?? null,
                    'evidenceGaps' => $input['evidenceGaps'] ?? [],
                    'decision' => $input['decision'] ?? null,
                    'systemPrompt' => $input['systemPrompt'] ?? null,
                    'productQuery' => $input['productQuery'] ?? null,
                    'location' => $input['location'] ?? null,
                    'tokenUsageSummary' => $input['tokenUsageSummary'] ?? null,
                    'input' => $input['input'] ?? null,
                    'request' => $input['request'] ?? null,
                    'provider' => $output['provider'] ?? null,
                    'modelId' => $output['modelId'] ?? null,
                    'tokenUsage' => $output['tokenUsage'] ?? [],
                    'resultSummary' => $output['resultSummary'] ?? null,
                    'output' => $output['output'] ?? null,
                ];
            }
        }

        usort($entries, static fn(array $a, array $b): int => strcmp((string) ($a['_sortAt'] ?? ''), (string) ($b['_sortAt'] ?? '')));
        foreach ($entries as &$entry) unset($entry['_sortAt']);
        unset($entry);
        Response::json(['entries' => array_values($entries)]);
    }

    public static function profile(Request $req): void
    {
        $ctx = $req->auth;
        $tenantId = $ctx->requireTenantId($req);
        $resolved = self::resolveProfileConversation($tenantId, $req);
        if (!$resolved) {
            Response::json(['profile' => ['name' => '', 'phone' => '', 'address' => '', 'interested_products' => [], 'profile_summary' => ''], 'lastOrderUrl' => null]);
        }

        AgentToolExecutor::ensureCatalog($tenantId);
        $result = AgentToolExecutor::execute(
            $tenantId,
            (string) $resolved['conversation']['id'],
            (string) $resolved['customer']['id'],
            'get_conversation_profile',
            [],
            Util::correlationId(),
            Util::id('profile'),
            false,
            false,
            false
        );
        if (empty($result['ok'])) {
            throw new RuntimeException((string) ($result['data']['message'] ?? 'Could not load conversation profile.'));
        }
        Response::json(self::profileResponse($tenantId, (string) $resolved['customer']['id'], (array) $result['data']));
    }

    public static function updateProfile(Request $req): void
    {
        $ctx = $req->auth;
        $tenantId = $ctx->requireTenantId($req);
        $resolved = self::resolveProfileConversation($tenantId, $req);
        if (!$resolved) {
            Response::error('Conversation profile is unavailable for this customer', 404);
        }

        $data = Validator::sanitizePayload($req->all());
        $input = array_intersect_key($data, array_fill_keys(['name', 'phone', 'address', 'interested_products', 'profile_summary'], true));
        $result = AgentToolExecutor::saveInboxConversationProfile(
            $tenantId,
            (string) $resolved['conversation']['id'],
            $input
        );
        Response::json(self::profileResponse($tenantId, (string) $resolved['customer']['id'], (array) $result['profile']));
    }

    /** Recent orders for the conversation sidebar, with their live MamePilot status. */
    public static function orders(Request $req): void
    {
        $ctx = $req->auth;
        $tenantId = $ctx->requireTenantId($req);
        $resolved = self::resolveProfileConversation($tenantId, $req);
        if (!$resolved) {
            Response::json(['orders' => []]);
        }

        $rows = Database::fetchAll(
            'SELECT id, order_number, external_order_id, status, ordered_at FROM customer_orders
             WHERE tenant_id = :t AND customer_id = :c
             ORDER BY ordered_at DESC, id DESC LIMIT 6',
            ['t' => $tenantId, 'c' => (string) $resolved['customer']['id']]
        );
        $orders = [];
        foreach ($rows as $row) {
            $snapshot = MamePilotService::orderActivitySnapshot($tenantId, (string) $row['id']);
            $rootId = trim((string) ($snapshot['root_order_id'] ?? ''));
            $status = trim((string) ($snapshot['status'] ?? ''));
            if ($status === '') $status = trim((string) ($row['status'] ?? ''));
            $number = trim((string) ($snapshot['root_order_number'] ?? ''));
            if ($number === '') $number = trim((string) ($snapshot['order_number'] ?? ''));
            if ($number === '') $number = trim((string) ($row['order_number'] ?? '')) ?: trim((string) ($row['external_order_id'] ?? ''));
            $orders[] = [
                'id' => (string) $row['id'],
                'orderNumber' => $number,
                'status' => $status,
                'url' => $rootId !== '' ? '/#/orders/' . rawurlencode($rootId) : null,
                'orderedAt' => (string) ($row['ordered_at'] ?? ''),
            ];
        }
        Response::json(['orders' => $orders]);
    }

    private static function resolveProfileConversation(string $tenantId, Request $req): ?array
    {
        $channel = (string) $req->q('channel', '');
        $externalContactId = trim((string) $req->q('externalContactId', ''));
        if (!in_array($channel, ['messenger', 'instagram', 'whatsapp'], true) || $externalContactId === '') {
            Response::error('channel and externalContactId are required', 422);
        }
        $externalId = ($channel === 'messenger' ? 'fb_' : ($channel === 'instagram' ? 'ig_' : 'wa_')) . $externalContactId;
        $customer = Database::fetchOne(
            'SELECT id FROM customers WHERE tenant_id = :t AND external_id = :e LIMIT 1',
            ['t' => $tenantId, 'e' => $externalId]
        );
        if (!$customer) return null;
        $conversation = Database::fetchOne(
            'SELECT id FROM conversations WHERE tenant_id = :t AND customer_id = :c AND channel = :ch ORDER BY last_message_at DESC LIMIT 1',
            ['t' => $tenantId, 'c' => $customer['id'], 'ch' => $channel]
        );
        if (!$conversation) return null;
        return ['customer' => $customer, 'conversation' => $conversation];
    }

    private static function profileResponse(string $tenantId, string $customerId, array $profile): array
    {
        $lastOrder = Database::fetchOne(
            'SELECT id, external_order_id FROM customer_orders WHERE tenant_id = :t AND customer_id = :c AND external_order_id IS NOT NULL ORDER BY ordered_at DESC LIMIT 1',
            ['t' => $tenantId, 'c' => $customerId]
        );
        $externalOrderId = trim((string) ($lastOrder['external_order_id'] ?? ''));
        $lastOrderUrl = null;
        if ($lastOrder) {
            $snapshot = MamePilotService::orderActivitySnapshot($tenantId, (string) $lastOrder['id']);
            $rootId = trim((string) ($snapshot['root_order_id'] ?? ''));
            if ($rootId === '') $rootId = $externalOrderId;
            if ($rootId !== '') $lastOrderUrl = '/#/orders/' . rawurlencode($rootId);
        }
        return [
            'profile' => [
                'name' => (string) ($profile['name'] ?? ''),
                'phone' => (string) ($profile['phone'] ?? ''),
                'address' => (string) ($profile['address'] ?? ''),
                'interested_products' => array_values((array) ($profile['interested_products'] ?? [])),
                'profile_summary' => (string) ($profile['profile_summary'] ?? ''),
            ],
            'lastOrderUrl' => $lastOrderUrl,
        ];
    }

    public static function messages(Request $req): void
    {
        $ctx = $req->auth;
        $tenantId = $ctx->requireTenantId($req);
        $conv = self::findConversation($tenantId, $req->params['id']);
        $rows = Database::fetchAll(
            'SELECT * FROM messages WHERE conversation_id = :c ORDER BY created_at ASC, id ASC',
            ['c' => $conv['id']]
        );
        $aiReplyIds = array_values(array_map(static fn($message) => $message['id'], array_filter($rows, static fn($message) => ($message['sender'] ?? '') === 'ai')));
        $orchestrationByReply = [];
        if ($aiReplyIds) {
            $marks = []; $params = ['t' => $tenantId, 'c' => $conv['id']];
            foreach ($aiReplyIds as $index => $replyId) { $marks[] = ':reply' . $index; $params['reply' . $index] = $replyId; }
            $runs = Database::fetchAll('SELECT id, reply_message_id, plan, status FROM orchestration_runs WHERE tenant_id = :t AND conversation_id = :c AND reply_message_id IN (' . implode(',', $marks) . ')', $params);
            $runIds = [];
            foreach ($runs as $run) { $orchestrationByReply[$run['reply_message_id']] = ['run' => $run, 'calls' => []]; $runIds[] = $run['id']; }
            if ($runIds) {
                $runMarks = []; $runParams = ['t' => $tenantId];
                foreach ($runIds as $index => $runId) { $runMarks[] = ':run' . $index; $runParams['run' . $index] = $runId; }
                foreach (Database::fetchAll('SELECT orchestration_run_id, agent_id, tool_name, status, latency_ms FROM agent_runs WHERE tenant_id = :t AND orchestration_run_id IN (' . implode(',', $runMarks) . ') ORDER BY created_at', $runParams) as $call) {
                    foreach ($orchestrationByReply as &$trace) if ($trace['run']['id'] === $call['orchestration_run_id']) {
                        $trace['calls'][] = ['specialist' => $call['agent_id'], 'tool' => $call['tool_name'], 'status' => $call['status'], 'latencyMs' => (int) $call['latency_ms']];
                        break;
                    }
                    unset($trace);
                }
            }
        }
        $out = [];
        foreach ($rows as $m) {
            $item = self::shapeMessage($m);
            if ($m['sender'] === 'ai' && isset($orchestrationByReply[$m['id']])) {
                $trace = $orchestrationByReply[$m['id']];
                $plan = Database::decodeJson($trace['run']['plan'] ?? null) ?: [];
                $item['aiMetadata']['orchestration'] = [
                    'status' => $trace['run']['status'],
                    'specialists' => array_values((array) ($plan['requestedSpecialists'] ?? [])),
                    'tasks' => array_values(array_map(static fn($task) => [
                        'taskId' => $task['taskId'] ?? '', 'specialist' => $task['specialist'] ?? '',
                        'dependsOn' => array_values((array) ($task['dependsOn'] ?? [])), 'status' => $task['status'] ?? 'planned',
                    ], (array) ($plan['taskStates'] ?? []))),
                    'calls' => $trace['calls'],
                ];
            }
            $atts = Database::fetchAll('SELECT * FROM message_attachments WHERE message_id = :m ORDER BY created_at', ['m' => $m['id']]);
            $item['attachments'] = array_map(fn($a) => [
                'type' => $a['type'], 'url' => $a['url'], 'name' => $a['name'],
                'size' => $a['size'], 'duration' => $a['duration'], 'thumbnail' => $a['thumbnail'],
            ], $atts);
            $srcs = Database::fetchAll('SELECT id, source_id, source_type, title, snippet, score FROM message_sources WHERE message_id = :m ORDER BY score DESC', ['m' => $m['id']]);
            if ($srcs) {
                $item['aiMetadata']['usedSources'] = array_map(fn($s) => [
                    'id' => $s['id'], 'sourceId' => $s['source_id'], 'sourceType' => $s['source_type'], 'title' => $s['title'], 'score' => (float) $s['score'], 'snippet' => (string) $s['snippet'],
                ], $srcs);
            }
            if ($m['ai_confidence'] !== null) {
                $item['aiMetadata']['confidence'] = (float) $m['ai_confidence'];
                $item['aiMetadata']['status'] = $m['ai_status_decision'] ?? 'send';
                $item['aiMetadata']['isLowConfidence'] = (float) $m['ai_confidence'] < 0.55;
                $item['aiMetadata']['preventedBecauseHumanControl'] = false;
                $item['aiMetadata']['correctionNote'] = $m['ai_correction_note'];
            }
            $out[] = $item;
        }
        Response::json(['messages' => $out]);
    }

    // ----------------------------------------------------------------- reply
    public static function sendMessage(Request $req): void
    {
        $ctx = $req->auth;
        $ctx->require('send_messages');
        $tenantId = $ctx->requireTenantId($req);
        $conv = self::findConversation($tenantId, $req->params['id']);
        $data = $req->all();
        $text = trim((string) ($data['text'] ?? ''));
        if ($text === '' && empty($data['attachments'])) Response::error('Message text is required', 422);

        $isNote = Validator::bool($data, 'isInternalNote');
        $msgId = Util::id('msg');
        Database::insert('messages', [
            'id' => $msgId,
            'tenant_id' => $tenantId,
            'conversation_id' => $conv['id'],
            'sender' => 'staff',
            'sender_name' => $ctx->user['name'],
            'sender_user_id' => $ctx->userId(),
            'text' => $text,
            'delivery_state' => 'sent',
            'is_internal_note' => $isNote ? 1 : 0,
        ]);

        foreach ((array) ($data['attachments'] ?? []) as $att) {
            if (!is_array($att)) continue;
            Database::insert('message_attachments', [
                'id' => Util::id('att'),
                'message_id' => $msgId,
                'tenant_id' => $tenantId,
                'type' => in_array(($typeVal = $att['type'] ?? ''), ['image', 'audio', 'file'], true) ? $typeVal : 'file',
                'url' => (string) ($att['url'] ?? ''),
                'name' => (string) ($att['name'] ?? 'attachment'),
                'size' => $att['size'] ?? null,
                'duration' => $att['duration'] ?? null,
            ]);
        }

        if (!$isNote) {
            // Sending a manual reply implies the agent is under human control now.
            Database::update('conversations', [
                'ai_status' => 'human_controlled',
                'handoff' => 1,
                'status' => 'needs_human',
                'handover_reason' => $conv['handover_reason'] ?: 'Staff takeover',
                'last_message_preview' => mb_substr($text, 0, 250),
                'last_message_at' => Database::now(),
                'unread_count' => 0,
            ], 'id = :id', ['id' => $conv['id']]);
            if ($conv['assigned_staff_id'] === null) {
                Database::update('conversations', ['assigned_staff_id' => $ctx->userId()], 'id = :id', ['id' => $conv['id']]);
            }
        } else {
            Database::update('conversations', ['last_message_at' => Database::now()], 'id = :id', ['id' => $conv['id']]);
        }

        AuditService::log($tenantId, $isNote ? 'tool_call_executed' : 'agent_takeover',
            $isNote ? 'Internal note added' : 'Staff reply sent',
            ($isNote ? 'Added internal note in ' : 'Replied to ') . $conv['id'], 'success',
            ['target' => $conv['id']], $ctx->userId(), $req);

        if (!$isNote) {
            $recentMessages = Database::fetchAll("SELECT sender, text FROM messages WHERE conversation_id = :c AND is_internal_note = 0 ORDER BY created_at DESC LIMIT 5", ['c' => $conv['id']]);
            $summary = ConversationSummarizer::summarize($tenantId, array_reverse($recentMessages), (string) ($conv['summary'] ?? ''), null, $conv['id'], $msgId, true);
            if ($summary['summary'] !== '') Database::update('conversations', ['summary' => $summary['summary']], 'id = :id', ['id' => $conv['id']]);
        }

        $m = Database::fetchOne('SELECT * FROM messages WHERE id = :id', ['id' => $msgId]);
        Response::json(['message' => self::shapeMessage($m)], 201);
    }

    /** CorrectReplyModal: regenerate the AI reply using a correction note. */
    public static function correctReply(Request $req): void
    {
        $ctx = $req->auth;
        $tenantId = $ctx->requireTenantId($req);
        $msgId = $req->params['messageId'];
        $msg = Database::fetchOne(
            'SELECT * FROM messages WHERE id = :id AND tenant_id = :t',
            ['id' => $msgId, 't' => $tenantId]
        );
        if (!$msg) Response::notFound('Message not found');
        if ($msg['sender'] !== 'ai') Response::error('Only AI messages can be corrected', 422);

        $note = trim((string) $req->input('correctionNote', ''));
        if ($note === '') Response::error('Correction note is required', 422);

        $conv = self::findConversation($tenantId, $msg['conversation_id']);
        $customer = Database::fetchOne('SELECT * FROM customers WHERE id = :id', ['id' => $conv['customer_id']]);
        $prevInbound = Database::fetchOne(
            "SELECT * FROM messages WHERE conversation_id = :c AND sender = 'customer' AND created_at <= :t ORDER BY created_at DESC LIMIT 1",
            ['c' => $conv['id'], 't' => $msg['created_at']]
        );
        $history = $prevInbound ? Database::fetchAll(
            "SELECT sender, text FROM messages WHERE conversation_id = :c AND is_internal_note = 0 AND created_at < :t ORDER BY created_at DESC LIMIT 5",
            ['c' => $conv['id'], 't' => $prevInbound['created_at']]
        ) : [];
        $history = array_reverse($history);
        $sources = KnowledgeService::retrieve($tenantId, (string) ($prevInbound['text'] ?? ''), 4);
        $agentCfg = AgentConfigService::liveConfig($tenantId);

        $tenant = Database::fetchOne('SELECT * FROM tenants WHERE id = :id', ['id' => $tenantId]);
        $primaryAgent = AgentRegistry::get('primary_conversation_agent') ?? [];
        $runtimeContext = Orchestrator::promptRuntimeContext($tenantId, $tenant, $agentCfg);
        $prompt = PromptBuilder::build(
            $tenant, $customer, $conv,
            $agentCfg['identity'] ?? [], $agentCfg['instructions'] ?? [], $agentCfg['behavior'] ?? [], $agentCfg['responseRules'] ?? [],
            Database::fetchOne('SELECT * FROM brand_identity WHERE tenant_id = :t', ['t' => $tenantId]),
            $sources, $history, (string) ($prevInbound['text'] ?? ''), [], [], $primaryAgent, $runtimeContext, (string) ($conv['summary'] ?? '')
        );
        $prompt['messages'][] = ['role' => 'assistant', 'content' => $msg['text']];
        $prompt['messages'][] = ['role' => 'user', 'content' => 'A supervisor reviewed your reply and asked: ' . $note . "\nRewrite the reply accordingly."];

        try {
            [$provider, $modelId] = AgentRegistry::providerFor('primary_conversation_agent');
            $retry = AgentRegistry::completeStructuredWithRetry('primary_conversation_agent', $provider, $prompt['messages'], [
                'model' => $modelId,
                'temperature' => (float) ($primaryAgent['temperature'] ?? 0.2),
                'cacheSessionId' => LLMFactory::cacheSessionId($tenantId, (string) $conv['id']),
            ]);
            $reply = $retry['output']['reply'];
        } catch (Throwable) {
            // A correction should never erase a previously valid customer reply.
            $reply = (string) $msg['text'];
        }
        $reply = PromptBuilder::applyResponseLimits($reply, $agentCfg['responseRules'] ?? []);

        Database::update('messages', [
            'text' => $reply,
            'ai_correction_note' => $note,
            'ai_confidence' => min(1.0, (float) $msg['ai_confidence'] + 0.1),
        ], 'id = :id', ['id' => $msgId]);

        $recentMessages = Database::fetchAll("SELECT sender, text FROM messages WHERE conversation_id = :c AND is_internal_note = 0 ORDER BY created_at DESC LIMIT 5", ['c' => $conv['id']]);
        $summary = ConversationSummarizer::summarize($tenantId, array_reverse($recentMessages), (string) ($conv['summary'] ?? ''), null, $conv['id'], $msgId, true);
        if ($summary['summary'] !== '') Database::update('conversations', ['summary' => $summary['summary']], 'id = :id', ['id' => $conv['id']]);

        AuditService::log($tenantId, 'tool_call_executed', 'AI reply corrected', 'Reply corrected per staff instruction', 'success', ['target' => $msgId], $ctx->userId(), $req);
        $m = Database::fetchOne('SELECT * FROM messages WHERE id = :id', ['id' => $msgId]);
        Response::json(['message' => self::shapeMessage($m), 'text' => $reply]);
    }

    /** Regenerate an AI reply (front-end "generate" while processing). */
    public static function generateReply(Request $req): void
    {
        $ctx = $req->auth;
        $tenantId = $ctx->requireTenantId($req);
        $conv = self::findConversation($tenantId, $req->params['id']);
        $lastInbound = Database::fetchOne(
            "SELECT * FROM messages WHERE conversation_id = :c AND sender = 'customer' ORDER BY created_at DESC LIMIT 1",
            ['c' => $conv['id']]
        );
        if (!$lastInbound) Response::error('No customer message to reply to', 422);
        $result = Orchestrator::processInbound($tenantId, [
            'channel' => $conv['channel'],
            'text' => $lastInbound['text'],
            'externalMessageId' => 'regen_' . Util::correlationId(),
            'customerExternalId' => Database::scalar('SELECT external_id FROM customers WHERE id = :id', ['id' => $conv['customer_id']]),
            'customerName' => Database::scalar('SELECT name FROM customers WHERE id = :id', ['id' => $conv['customer_id']]),
        ]);
        Response::json($result);
    }

    // ------------------------------------------------------------ ai control
    public static function aiControl(Request $req): void
    {
        $ctx = $req->auth;
        $ctx->require('takeover_ai');
        $tenantId = $ctx->requireTenantId($req);
        $conv = self::findConversation($tenantId, $req->params['id']);
        $action = (string) $req->input('action', '');   // takeover | pause | resume | release
        $valid = ['takeover' => 'human_controlled', 'pause' => 'paused', 'resume' => 'active', 'release' => 'active'];
        if (!isset($valid[$action])) Response::error('action must be one of takeover|pause|resume|release', 422);

        $sysEvent = $action === 'takeover' ? 'takeover' : ($action === 'release' ? 'release' : 'pause');
        $noteText = match ($action) {
            'takeover' => $ctx->user['name'] . ' took over the conversation from AI.',
            'pause' => $ctx->user['name'] . ' paused AI responses.',
            'resume' => 'AI responses resumed.',
            'release' => $ctx->user['name'] . ' handed the conversation back to AI.',
        };
        $msgId = Util::id('msg');
        Database::transaction(static function () use ($msgId, $tenantId, $conv, $ctx, $action, $valid, $sysEvent, $noteText): void {
            Database::insert('messages', [
                'id' => $msgId, 'tenant_id' => $tenantId, 'conversation_id' => $conv['id'],
                'sender' => 'system', 'sender_name' => 'System', 'text' => $noteText,
                'system_event_type' => $sysEvent,
            ]);
            Database::update('conversations', [
                'ai_status' => $valid[$action],
                'status' => $action === 'takeover' ? 'needs_human' : ($action === 'release' ? 'ai_handling' : $conv['status']),
                'assigned_staff_id' => $action === 'takeover' ? $ctx->userId() : ($action === 'release' ? null : $conv['assigned_staff_id']),
                'handoff' => $action === 'takeover' ? 1 : ($action === 'release' ? 0 : (int) ($conv['handoff'] ?? 0)),
                'handover_reason' => $action === 'takeover' ? 'Staff takeover' : ($action === 'release' ? null : $conv['handover_reason']),
                'last_message_at' => Database::now(),
            ], 'id = :id', ['id' => $conv['id']]);
        });

        AuditService::log($tenantId, 'agent_takeover', ucfirst($action) . ' AI', $noteText, 'success', ['target' => $conv['id']], $ctx->userId(), $req);
        AuditService::activity($tenantId, 'staff_takeover', ucfirst($action) . ' AI', $noteText, $ctx->user['name']);
        $m = Database::fetchOne('SELECT * FROM messages WHERE id = :id', ['id' => $msgId]);
        Response::json(['ok' => true, 'message' => self::shapeMessage($m)]);
    }

    public static function resolveOrderAction(Request $req): void
    {
        $ctx = $req->auth;
        $ctx->require('send_messages');
        $tenantId = $ctx->requireTenantId($req);
        $conv = self::findConversation($tenantId, $req->params['id']);
        $pending = Database::decodeJson((string) ($conv['order_action_request'] ?? ''));
        if (!is_array($pending) || empty($pending['items'])) Response::error('There is no pending order request.', 409);
        $action = (string) $req->input('action', '');
        if (!in_array($action, ['create_new', 'append_last'], true)) Response::error('action must be create_new or append_last', 422);
        $input = (array) ($pending['order'] ?? []);
        $input['items'] = (array) $pending['items'];
        $input['name'] = (string) ($pending['customer']['name'] ?? $conv['profile_name'] ?? $conv['customer_name'] ?? '');
        $input['phone'] = (string) ($pending['customer']['phone'] ?? $conv['profile_phone'] ?? '');
        $input['delivery_address'] = (string) ($pending['customer']['address'] ?? $conv['profile_address'] ?? '');
        $input['customer_id'] = (string) $conv['customer_id'];
        $input['idempotency_key'] = 'staff-' . substr(hash('sha256', $tenantId . ':' . $conv['id'] . ':' . ($pending['request_id'] ?? '') . ':' . $action), 0, 48);
        if ($action === 'append_last') {
            $input['order_reference'] = (string) ($pending['order_reference'] ?? '');
            if ($input['order_reference'] === '') Response::error('The order to append to is missing.', 409);
            $tool = 'place_order';
        } else {
            unset($input['order_reference']);
            $tool = 'create_order';
        }
        $result = AgentToolExecutor::execute($tenantId, $conv['id'], $conv['customer_id'], $tool, $input, Util::correlationId(), 'staff_order_action', false, true, false, null, false, '', false, $action === 'append_last');
        if (empty($result['ok']) || !empty($result['data']['clarification_needed'])) Response::error((string) ($result['data']['error'] ?? 'Order action could not be completed.'), 422);
        Database::update('conversations', ['order_action_request' => null, 'handoff' => 0, 'handover_reason' => null, 'ai_status' => 'active', 'status' => 'ai_handling'], 'id = :id AND tenant_id = :t', ['id' => $conv['id'], 't' => $tenantId]);
        self::systemEvent($tenantId, $conv['id'], 'order_action_resolved', $action === 'create_new' ? 'Staff created a new order from the customer request.' : 'Staff appended the requested items to the last order.');
        Response::json(['ok' => true, 'result' => $result['data']]);
    }

    public static function assign(Request $req): void
    {
        $ctx = $req->auth;
        $tenantId = $ctx->requireTenantId($req);
        $conv = self::findConversation($tenantId, $req->params['id']);
        $staffId = (string) $req->input('staffId', '');
        if ($staffId === '') {
            Database::update('conversations', ['assigned_staff_id' => null], 'id = :id', ['id' => $conv['id']]);
        } else {
            $staff = Database::fetchOne('SELECT * FROM users WHERE id = :id AND tenant_id = :t', ['id' => $staffId, 't' => $tenantId]);
            if (!$staff) Response::notFound('Staff member not found');
            Database::update('conversations', ['assigned_staff_id' => $staffId], 'id = :id', ['id' => $conv['id']]);
            self::systemEvent($tenantId, $conv['id'], 'assigned', 'Assigned to ' . $staff['name']);
        }
        $row = self::findConversation($tenantId, $conv['id']);
        Response::json(['conversation' => self::shapeConversation($row)]);
    }

    public static function transferTeam(Request $req): void
    {
        $ctx = $req->auth;
        $ctx->require('send_messages');
        $tenantId = $ctx->requireTenantId($req);
        $conv = self::findConversation($tenantId, $req->params['id']);
        $teamId = (string) $req->input('teamId', '');
        $team = Database::fetchOne('SELECT * FROM teams WHERE id = :id AND tenant_id = :t', ['id' => $teamId, 't' => $tenantId]);
        if (!$team) Response::notFound('Team not found');
        $note = trim((string) $req->input('note', ''));
        Database::update('conversations', ['assigned_team_id' => $teamId, 'status' => 'waiting'], 'id = :id', ['id' => $conv['id']]);
        self::systemEvent($tenantId, $conv['id'], 'assigned', 'Transferred to team ' . $team['name'] . ($note !== '' ? ' — ' . $note : ''));
        AuditService::log($tenantId, 'agent_takeover', 'Conversation transferred', 'Transferred to ' . $team['name'], 'success', ['target' => $conv['id']], $ctx->userId(), $req);
        Response::json(['ok' => true, 'team' => ['id' => $team['id'], 'name' => $team['name']]]);
    }

    public static function status(Request $req): void
    {
        $ctx = $req->auth;
        $ctx->require('send_messages');
        $tenantId = $ctx->requireTenantId($req);
        $conv = self::findConversation($tenantId, $req->params['id']);
        $status = (string) $req->input('status', '');
        if (!in_array($status, ['needs_human', 'ai_handling', 'waiting', 'resolved'], true)) {
            Response::error('Invalid status', 422);
        }
        Database::update('conversations', [
            'status' => $status,
            'resolved_at' => $status === 'resolved' ? Database::now() : null,
            'ai_status' => $status === 'resolved' ? 'active' : $conv['ai_status'],
            'handoff' => $status === 'resolved' ? 0 : (int) ($conv['handoff'] ?? 0),
            'handover_reason' => $status === 'resolved' ? null : $conv['handover_reason'],
        ], 'id = :id', ['id' => $conv['id']]);
        AuditService::log($tenantId, 'agent_takeover', 'Status changed', "Status set to $status", 'success', ['target' => $conv['id']], $ctx->userId(), $req);
        $row = self::findConversation($tenantId, $conv['id']);
        Response::json(['conversation' => self::shapeConversation($row)]);
    }

    public static function priority(Request $req): void
    {
        $ctx = $req->auth;
        $tenantId = $ctx->requireTenantId($req);
        $conv = self::findConversation($tenantId, $req->params['id']);
        $p = (string) $req->input('priority', '');
        if (!in_array($p, ['urgent', 'high', 'medium', 'low'], true)) Response::error('Invalid priority', 422);
        Database::update('conversations', ['priority' => $p], 'id = :id', ['id' => $conv['id']]);
        self::systemEvent($tenantId, $conv['id'], 'priority_change', "Priority changed to $p");
        $row = self::findConversation($tenantId, $conv['id']);
        Response::json(['conversation' => self::shapeConversation($row)]);
    }

    public static function tags(Request $req): void
    {
        $ctx = $req->auth;
        $tenantId = $ctx->requireTenantId($req);
        $conv = self::findConversation($tenantId, $req->params['id']);
        $tags = (array) $req->input('tags', []);
        $tags = array_values(array_filter(array_map('strval', $tags)));
        Database::update('conversations', ['tags' => Database::json($tags)], 'id = :id', ['id' => $conv['id']]);
        self::systemEvent($tenantId, $conv['id'], 'tag_added', 'Tags updated: ' . implode(', ', $tags));
        $row = self::findConversation($tenantId, $conv['id']);
        Response::json(['conversation' => self::shapeConversation($row)]);
    }

    public static function markRead(Request $req): void
    {
        $ctx = $req->auth;
        $tenantId = $ctx->requireTenantId($req);
        $conv = self::findConversation($tenantId, $req->params['id']);
        Database::update('conversations', ['unread_count' => 0], 'id = :id', ['id' => $conv['id']]);
        Response::json(['ok' => true]);
    }

    // -------------------------------------------------------- canned replies
    public static function cannedReplies(Request $req): void
    {
        $ctx = $req->auth;
        $tenantId = $ctx->requireTenantId($req);
        $rows = Database::fetchAll(
            'SELECT * FROM canned_replies WHERE tenant_id = :t AND is_approved = 1 ORDER BY title',
            ['t' => $tenantId]
        );
        Response::json(['replies' => array_map(fn($r) => [
            'id' => $r['id'], 'title' => $r['title'], 'text' => $r['text'], 'channel' => $r['channel'],
        ], $rows)]);
    }

    public static function createCannedReply(Request $req): void
    {
        $ctx = $req->auth;
        $tenantId = $ctx->requireTenantId($req);
        $data = $req->all();
        Validator::validateOrFail($data, ['title' => 'required', 'text' => 'required']);
        $id = Util::id('cnd');
        Database::insert('canned_replies', [
            'id' => $id, 'tenant_id' => $tenantId,
            'title' => $data['title'], 'text' => $data['text'],
            'is_approved' => 1,
            'channel' => (string) ($data['channel'] ?? 'all'),
        ]);
        Response::json(['reply' => ['id' => $id] + Validator::sanitizePayload($data)], 201);
    }

    // ----------------------------------------------------------- customer UI
    public static function customer(Request $req): void
    {
        $ctx = $req->auth;
        $tenantId = $ctx->requireTenantId($req);
        $customer = Database::fetchOne('SELECT * FROM customers WHERE id = :id AND tenant_id = :t', ['id' => $req->params['id'], 't' => $tenantId]);
        if (!$customer) Response::notFound('Customer not found');
        Response::json(['customer' => self::customerProfile($tenantId, $customer['id'])]);
    }

    public static function updateCustomer(Request $req): void
    {
        $ctx = $req->auth;
        $tenantId = $ctx->requireTenantId($req);
        $customer = Database::fetchOne('SELECT * FROM customers WHERE id = :id AND tenant_id = :t', ['id' => $req->params['id'], 't' => $tenantId]);
        if (!$customer) Response::notFound('Customer not found');
        $data = Validator::sanitizePayload($req->all());
        $update = [];
        foreach (['name', 'phone', 'email', 'city', 'language'] as $f) {
            if (isset($data[$f])) $update[$f] = $data[$f];
        }
        if (isset($data['memoryNotes'])) $update['memory_notes'] = $data['memoryNotes'];
        Database::update('customers', $update, 'id = :id', ['id' => $customer['id']]);
        Response::json(['customer' => self::customerProfile($tenantId, $customer['id'])]);
    }

    public static function exportCustomer(Request $req): void
    {
        $ctx = $req->auth;
        $ctx->require('export_customer_data');
        $tenantId = $ctx->requireTenantId($req);
        $rows = Database::fetchAll(
            'SELECT cu.*, c.id AS conv_id, c.status FROM customers cu
             LEFT JOIN conversations c ON c.customer_id = cu.id
             WHERE cu.tenant_id = :t', ['t' => $tenantId]);
        $csv = "customer_id,name,phone,email,city,external_id,language,total_orders,conversation_id\n";
        foreach ($rows as $r) {
            $csv .= implode(',', [$r['id'], $r['name'], $r['phone'], $r['email'], $r['city'], $r['external_id'], $r['language'], $r['total_orders'], $r['conv_id']]) . "\n";
        }
        AuditService::log($tenantId, 'customer_data_exported', 'Customer data exported', 'Exported customer list to CSV', 'success', [], $ctx->userId(), $req);
        Response::download('customers-' . $tenantId . '.csv', $csv);
    }

    // ------------------------------------------------------------- helpers
    private static function findConversation(string $tenantId, string $id): array
    {
        $row = Database::fetchOne(
            'SELECT c.*, cu.name AS customer_name FROM conversations c JOIN customers cu ON cu.id = c.customer_id
             WHERE c.id = :id AND c.tenant_id = :t', ['id' => $id, 't' => $tenantId]);
        if (!$row) Response::notFound('Conversation not found');
        return $row;
    }

    private static function systemEvent(string $tenantId, string $conversationId, string $eventType, string $text): void
    {
        Database::insert('messages', [
            'id' => Util::id('msg'), 'tenant_id' => $tenantId, 'conversation_id' => $conversationId,
            'sender' => 'system', 'sender_name' => 'System', 'text' => $text, 'system_event_type' => $eventType,
        ]);
    }

    public static function shapeConversation(array $c): array
    {
        return [
            'id' => $c['id'],
            'channel' => $c['channel'],
            'status' => $c['status'],
            'priority' => $c['priority'],
            'aiStatus' => $c['ai_status'],
            'handoff' => !empty($c['handoff']),
            'isAiProcessing' => !empty($c['ai_processing_token']),
            'handoverReason' => $c['handover_reason'],
            'orderActionRequest' => Database::decodeJson((string) ($c['order_action_request'] ?? '')),
            'unreadCount' => (int) $c['unread_count'],
            'assignedStaff' => $c['staff_name'] ?? ($c['assigned_staff_id'] ? Database::scalar('SELECT name FROM users WHERE id = :id', ['id' => $c['assigned_staff_id']]) : null),
            'assignedStaffId' => $c['assigned_staff_id'],
            'assignedTeam' => $c['assigned_team_id'] ? Database::scalar('SELECT name FROM teams WHERE id = :id', ['id' => $c['assigned_team_id']]) : null,
            'assignedTeamId' => $c['assigned_team_id'],
            'tags' => Database::decodeJson($c['tags'] ?? null) ?: [],
            'lastMessage' => (string) ($c['last_message_preview'] ?? ''),
            'lastMessageTime' => Util::ts($c['last_message_at'] ?? $c['created_at']),
            'createdAt' => Util::ts($c['created_at']),
            'profileName' => (string) ($c['profile_name'] ?? ''),
            'profilePhone' => (string) ($c['profile_phone'] ?? ''),
            'profileAddress' => (string) ($c['profile_address'] ?? ''),
            'interestedProducts' => Database::decodeJson($c['interested_products'] ?? null) ?: [],
            'profileSummary' => (string) ($c['profile_summary'] ?? ''),
            'customerId' => $c['customer_id'],
            'customer' => ['id' => $c['customer_id'], 'name' => $c['customer_name'] ?? '', 'phone' => $c['customer_phone'] ?? '', 'externalId' => $c['customer_external_id'] ?? ''],
        ];
    }

    public static function shapeMessage(array $m): array
    {
        return [
            'id' => $m['id'],
            'conversationId' => $m['conversation_id'],
            'sender' => $m['sender'],
            'senderName' => $m['sender_name'],
            'text' => $m['text'],
            'timestamp' => Util::ts($m['created_at']),
            'deliveryState' => $m['delivery_state'],
            'isInternalNote' => (bool) $m['is_internal_note'],
            'systemEventType' => $m['system_event_type'],
        ];
    }

    public static function customerProfile(string $tenantId, string $customerId): array
    {
        $cu = Database::fetchOne('SELECT * FROM customers WHERE id = :id AND tenant_id = :t', ['id' => $customerId, 't' => $tenantId]);
        $lastOrder = Database::fetchOne(
            'SELECT * FROM customer_orders WHERE customer_id = :c AND tenant_id = :t ORDER BY ordered_at DESC LIMIT 1',
            ['c' => $customerId, 't' => $tenantId]);
        $prevCount = (int) Database::scalar(
            'SELECT COUNT(*) FROM conversations WHERE customer_id = :c AND tenant_id = :t',
            ['c' => $customerId, 't' => $tenantId]);
        return [
            'id' => $cu['id'],
            'name' => $cu['name'],
            'phone' => (string) $cu['phone'],
            'email' => (string) $cu['email'],
            'city' => (string) $cu['city'],
            'externalId' => $cu['external_id'],
            'language' => $cu['language'],
            'memoryNotes' => (string) ($cu['memory_notes'] ?? ''),
            'totalOrders' => (int) $cu['total_orders'],
            'totalSpent' => (string) ($cu['total_spent'] + 0),
            'lastOrder' => $lastOrder ? [
                'id' => $lastOrder['external_order_id'],
                'items' => $lastOrder['items'],
                'amount' => (string) ($lastOrder['amount'] + 0),
                'status' => $lastOrder['status'],
                'date' => Util::ts($lastOrder['ordered_at']),
            ] : null,
            'previousConversationsCount' => max(0, $prevCount - 1),
            'tags' => Database::decodeJson($cu['tags'] ?? null) ?: [],
            'lastActive' => Util::relativeTime($cu['last_active_at']),
        ];
    }
}
