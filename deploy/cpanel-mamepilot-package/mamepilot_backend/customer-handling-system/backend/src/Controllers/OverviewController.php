<?php
declare(strict_types=1);

/**
 * OverviewPage aggregate: top status, metric cards, charts, common questions,
 * handover reasons, failed cases, activities — all computed live from tables.
 */
final class OverviewController
{
    public static function dashboard(Request $req): void
    {
        $ctx = $req->auth;
        $tenantId = $ctx->requireTenantId($req);
        $period = (string) $req->q('period', '7d');
        $since = self::periodStart($period);

        $tenant = Database::fetchOne('SELECT * FROM tenants WHERE id = :id', ['id' => $tenantId]);
        $agentCfg = AgentConfigService::liveConfig($tenantId);

        // ---- top status
        $agentMode = $agentCfg['mode'] ?? 'automatic';
        $channelStatuses = MamePilotService::channelStatuses($tenantId);
        $knowledgeReady = (int) Database::scalar("SELECT COUNT(*) FROM knowledge_sources WHERE tenant_id = :t AND status = 'ready'", ['t' => $tenantId]);
        $knowledgeFailed = (int) Database::scalar("SELECT COUNT(*) FROM knowledge_sources WHERE tenant_id = :t AND status = 'failed'", ['t' => $tenantId]);
        $indexedDocs = (int) Database::scalar('SELECT COALESCE(SUM(chunks_count),0) FROM knowledge_sources WHERE tenant_id = :t', ['t' => $tenantId]);
        $provider = Database::fetchOne('SELECT * FROM ai_provider_models WHERE is_default = 1 LIMIT 1');
        $unanswered = (int) Database::scalar(
            "SELECT COUNT(*) FROM conversations WHERE tenant_id = :t AND status = 'needs_human'", ['t' => $tenantId]);
        $quotaUsed = self::quotaUsedPercent($tenantId);

        $statusMap = [
            'connected' => 'Connected', 'degraded' => 'Degraded', 'disconnected' => 'Disconnected',
            'needs_reauth' => 'Reconnecting', 'pending' => 'Reconnecting',
        ];
        $agentStatus = match ($agentMode) {
            'disabled' => 'Paused',
            'automatic', 'restricted_automatic' => $knowledgeFailed > 0 ? 'Degraded' : 'Active',
            'suggestion' => 'Degraded',
        };

        $topStatus = [
            'agentStatus' => $agentStatus,
            'messengerStatus' => $statusMap[$channelStatuses['messenger']] ?? 'Disconnected',
            'whatsAppStatus' => $statusMap[$channelStatuses['whatsapp']] ?? 'Disconnected',
            'knowledgeStatus' => $knowledgeFailed > 0 ? 'Failed' : ($knowledgeReady > 0 ? 'Ready' : 'Indexing'),
            'indexedDocsCount' => $indexedDocs,
            'aiProvider' => $provider['display_name'] ?? 'Mock LLM',
            'aiProviderStatus' => $quotaUsed > 90 ? 'Approaching Quota' : 'Normal',
            'quotaUsedPercent' => $quotaUsed,
            'unansweredCount' => $unanswered,
        ];

        // ---- metric cards + chart
        $metrics = self::metrics($tenantId, $since, $period);
        $chart = self::chart($tenantId, $since);
        $channelCounts = self::channelCounts($tenantId, $since);

        // ---- common questions (clustered keywords from customer messages)
        $questions = self::commonQuestions($tenantId, $since);
        $handoverReasons = self::handoverReasons($tenantId, $since);
        $failedCases = self::failedCases($tenantId);
        $activities = self::activities($tenantId);

        Response::json([
            'status' => $topStatus,
            'metrics' => $metrics,
            'chart' => $chart,
            'channelCounts' => $channelCounts,
            'commonQuestions' => $questions,
            'handoverReasons' => $handoverReasons,
            'failedOrUnresolved' => $failedCases,
            'activities' => $activities,
            'businessName' => $tenant['business_name'],
        ]);
    }

    public static function testAgent(Request $req): void
    {
        $ctx = $req->auth;
        $tenantId = $ctx->requireTenantId($req);
        $questionInput = $req->input('question', '');
        if (!is_string($questionInput)) Response::error('question must be a string', 422);
        $question = trim($questionInput);
        if ($question === '') Response::error('Test question is required', 422);
        if (mb_strlen($question) > 1500) Response::error('Test question must be 1,500 characters or fewer', 422);
        $channel = (string) $req->input('channel', 'whatsapp');
        $history = $req->input('history', []);
        if (!is_array($history)) Response::error('history must be an array', 422);
        $safeHistory = [];
        foreach (array_slice($history, -5) as $message) {
            if (!is_array($message) || !in_array($message['role'] ?? '', ['user', 'assistant'], true) || !is_string($message['text'] ?? null)) continue;
            $safeHistory[] = ['role' => $message['role'], 'text' => mb_substr($message['text'], 0, 500)];
        }
        $customerInput = $req->input('customerId', '');
        if (!is_string($customerInput)) Response::error('customerId must be a string', 422);
        $customerId = trim($customerInput);
        if ($customerId !== '' && !Database::fetchOne('SELECT id FROM customers WHERE tenant_id = :t AND id = :c', ['t' => $tenantId, 'c' => $customerId])) Response::error('Test customer not found', 404);
        $summary = $req->input('conversationSummary', '');
        if (!is_string($summary)) Response::error('conversationSummary must be a string', 422);
        $summary = mb_substr(trim($summary), 0, 2000);
        try { $dry = Orchestrator::dryRun($tenantId, $question, $channel, $safeHistory, $customerId !== '' ? $customerId : null, null, $summary); }
        catch (Throwable $e) {
            $message = $e->getMessage();
            if (str_contains($message, 'model') || str_contains($message, 'Model') || str_contains($message, 'disabled in global agent settings') || str_contains($message, 'structured output') || str_contains($message, 'JSON object') || str_contains($message, 'output field')) Response::error($message, 422);
            error_log('[playground] ' . $message . ' @ ' . $e->getFile() . ':' . $e->getLine());
            $safeMessage = Config::get('APP_ENV', 'local') === 'local'
                ? ($message !== '' ? $message : 'The playground request failed.')
                : 'The AI playground request failed. Check model and provider configuration.';
            Response::error($safeMessage, 502);
        }
        Response::json($dry);
    }

    /** Enqueue a Playground turn and return immediately; the worker owns the model calls. */
    public static function enqueueTestAgentJob(Request $req): void
    {
        $tenantId = $req->auth->requireTenantId($req);
        $conversationId = $req->input('playgroundConversationId', '');
        $question = $req->input('question', '');
        $userMessageId = $req->input('userMessageId', '');
        $customerId = $req->input('customerId', '');
        $attachmentIds = $req->input('attachmentIds', []);
        if (!is_string($conversationId) || !preg_match('/^[a-f0-9-]{36}$/i', $conversationId)) Response::error('A valid playground conversation ID is required', 422);
        if (!is_string($question)) Response::error('question must be a string', 422);
        $question = trim($question);
        if (mb_strlen($question) > 1500) Response::error('Test question must be 1,500 characters or fewer', 422);
        if (!is_string($userMessageId) || !preg_match('/^[a-f0-9-]{36}$/i', $userMessageId)) Response::error('userMessageId must be a valid ID', 422);
        if (!is_string($customerId)) Response::error('customerId must be a string', 422);
        $customerId = trim($customerId);
        if ($customerId !== '' && !Database::fetchOne('SELECT id FROM customers WHERE tenant_id = :t AND id = :c', ['t' => $tenantId, 'c' => $customerId])) Response::error('Test customer not found', 404);
        if (!is_array($attachmentIds) || array_filter($attachmentIds, static fn($id) => !is_string($id) || $id === '') !== []) Response::error('attachmentIds must be an array of attachment IDs', 422);
        $attachmentIds = array_slice(array_values(array_unique($attachmentIds)), 0, 10);
        if ($question === '' && !$attachmentIds) Response::error('A message or attachment is required', 422);
        if ($question === '') $question = 'Please review the attached file(s) in detail.';
        $attachments = [];
        if ($attachmentIds) {
            $marks = []; $params = ['t' => $tenantId, 'c' => $conversationId];
            foreach ($attachmentIds as $i => $id) { $key = 'id' . $i; $marks[] = ':' . $key; $params[$key] = $id; }
            $attachments = Database::fetchAll('SELECT id, type, file_name AS name, mime_type AS mimeType, file_size AS size, file_url AS url FROM agent_playground_attachments WHERE tenant_id = :t AND conversation_id = :c AND id IN (' . implode(',', $marks) . ') ORDER BY created_at', $params);
            if (count($attachments) !== count($attachmentIds)) Response::error('One or more attachments are unavailable for this conversation', 404);
        }
        try {
            $run = AgentPlaygroundJobService::enqueue($tenantId, $conversationId, $customerId !== '' ? $customerId : null, $question, $attachments, $userMessageId, 'whatsapp');
            Response::json(['job' => $run], 202);
        } catch (Throwable $e) {
            $status = str_contains($e->getMessage(), 'not found') ? 404 : (str_contains($e->getMessage(), 'Wait for it') || str_contains($e->getMessage(), 'limit') || str_contains($e->getMessage(), 'up to 10 attachments') ? 409 : 500);
            Response::error($status === 500 && Config::get('APP_ENV', 'local') !== 'local' ? 'Could not queue this Playground message.' : $e->getMessage(), $status);
        }
    }

    public static function testAgentJobStatus(Request $req): void
    {
        $tenantId = $req->auth->requireTenantId($req);
        try { Response::json(AgentPlaygroundJobService::status($tenantId, (string) ($req->params['id'] ?? ''))); }
        catch (Throwable $e) { Response::notFound($e->getMessage()); }
    }

    public static function cancelTestAgentJob(Request $req): void
    {
        $tenantId = $req->auth->requireTenantId($req);
        try { Response::json(['job' => AgentPlaygroundJobService::cancel($tenantId, (string) ($req->params['id'] ?? ''))]); }
        catch (Throwable $e) { Response::notFound($e->getMessage()); }
    }

    /** Stream sandbox orchestration while persisting its transcript and trace for audit. */
    public static function streamTestAgent(Request $req): void
    {
        $tenantId = $req->auth->requireTenantId($req);
        $question = $req->input('question', '');
        if (!is_string($question)) Response::error('question must be a string', 422);
        $question = trim($question);
        if (mb_strlen($question) > 1500) Response::error('Test question must be 1,500 characters or fewer', 422);
        $channel = (string) $req->input('channel', 'whatsapp');
        $history = $req->input('history', []);
        if (!is_array($history)) Response::error('history must be an array', 422);
        $safeHistory = [];
        foreach (array_slice($history, -5) as $message) {
            if (!is_array($message) || !in_array($message['role'] ?? '', ['user', 'assistant'], true) || !is_string($message['text'] ?? null)) continue;
            $safeHistory[] = ['role' => $message['role'], 'text' => mb_substr($message['text'], 0, 500)];
        }
        $customerId = $req->input('customerId', '');
        if (!is_string($customerId)) Response::error('customerId must be a string', 422);
        $customerId = trim($customerId);
        if ($customerId !== '' && !Database::fetchOne('SELECT id FROM customers WHERE tenant_id = :t AND id = :c', ['t' => $tenantId, 'c' => $customerId])) Response::error('Test customer not found', 404);
        $summary = $req->input('conversationSummary', '');
        if (!is_string($summary)) Response::error('conversationSummary must be a string', 422);
        $summary = mb_substr(trim($summary), 0, 2000);

        $conversationId = $req->input('playgroundConversationId', '');
        if (!is_string($conversationId) || !preg_match('/^[a-f0-9-]{36}$/i', $conversationId)) Response::error('A valid playground conversation ID is required', 422);
        $attachmentIds = $req->input('attachmentIds', []);
        if (!is_array($attachmentIds) || array_filter($attachmentIds, static fn($id) => !is_string($id) || $id === '') !== []) Response::error('attachmentIds must be an array of attachment IDs', 422);
        $attachmentIds = array_slice(array_values(array_unique($attachmentIds)), 0, 10);
        if ($question === '' && !$attachmentIds) Response::error('A message or attachment is required', 422);
        if ($question === '') $question = 'Please review the attached file(s) in detail.';
        $safeAttachments = [];
        if ($attachmentIds) {
            $marks = []; $params = ['t' => $tenantId, 'c' => $conversationId];
            foreach ($attachmentIds as $i => $id) { $key = 'id' . $i; $marks[] = ':' . $key; $params[$key] = $id; }
            $safeAttachments = Database::fetchAll('SELECT id, type, file_name AS name, mime_type AS mimeType, file_size AS size, file_url AS url FROM agent_playground_attachments WHERE tenant_id = :t AND conversation_id = :c AND id IN (' . implode(',', $marks) . ') ORDER BY created_at', $params);
            if (count($safeAttachments) !== count($attachmentIds)) Response::error('One or more attachments are unavailable for this conversation', 404);
        }
        $userMessageId = $req->input('userMessageId', '');
        $assistantMessageId = $req->input('assistantMessageId', '');
        foreach (['userMessageId' => $userMessageId, 'assistantMessageId' => $assistantMessageId] as $field => $id) if (!is_string($id) || !preg_match('/^[a-f0-9-]{36}$/i', $id)) Response::error("$field must be a valid ID", 422);

        $saved = Database::fetchOne('SELECT * FROM agent_playground_conversations WHERE id = :id AND tenant_id = :t', ['id' => $conversationId, 't' => $tenantId]);
        $messages = $saved ? (Database::decodeJson($saved['messages']) ?: []) : [];
        $resolvedProductIds = [];
        foreach (array_reverse($messages) as $priorMessage) {
            if (($priorMessage['role'] ?? '') !== 'assistant') continue;
            $outputs = $priorMessage['result']['orchestration']['specialistOutputs'] ?? [];
            foreach ((array) $outputs as $specialistOutput) {
                $data = $specialistOutput['output']['data'] ?? [];
                foreach ((array) ($data['products'] ?? []) as $product) if (is_string($product['id'] ?? null)) $resolvedProductIds[] = $product['id'];
                foreach ((array) ($data['matches'] ?? []) as $match) if (is_string($match['productId'] ?? null)) $resolvedProductIds[] = $match['productId'];
            }
            break;
        }
        $resolvedProductIds = array_slice(array_values(array_unique($resolvedProductIds)), 0, 10);
        $messages[] = ['id' => $userMessageId, 'role' => 'user', 'text' => $question, 'attachments' => array_map(static fn($att) => ['id' => $att['id'], 'name' => $att['name'], 'mimeType' => $att['mimeType'], 'size' => (int) $att['size']], $safeAttachments)];
        $messages[] = ['id' => $assistantMessageId, 'role' => 'assistant', 'text' => '', 'activity' => [], 'activityOpen' => true, 'pending' => true];
        self::savePlaygroundConversation($conversationId, $tenantId, $customerId, $question, $messages, $summary);

        http_response_code(200);
        header('Content-Type: text/event-stream; charset=utf-8');
        header('Cache-Control: no-cache, no-transform');
        header('X-Accel-Buffering: no');
        header('X-Content-Type-Options: nosniff');
        @ini_set('zlib.output_compression', '0');
        while (ob_get_level() > 0) @ob_end_flush();
        ob_implicit_flush(true);
        $emit = static function (array $event) use (&$messages, $conversationId, $tenantId, $customerId, $question, &$summary, $assistantMessageId): void {
            foreach ($messages as &$message) {
                if (($message['id'] ?? null) !== $assistantMessageId) continue;
                if (($event['type'] ?? '') === 'activity') {
                    $message['activity'][] = $event;
                    if (isset($event['systemPrompt'])) $message['systemPrompt'] = $event['systemPrompt'];
                    $activityOutput = is_array($event['output'] ?? null) ? $event['output'] : [];
                    if (($event['agentId'] ?? '') === 'conversation_summarizer' && ($event['status'] ?? '') === 'completed' && is_string($activityOutput['summary'] ?? null)) $summary = $activityOutput['summary'];
                } elseif (($event['type'] ?? '') === 'result' && is_array($event['result'] ?? null)) {
                    $message['text'] = (string) ($event['result']['reply'] ?? '');
                    $message['result'] = $event['result'];
                    $summary = (string) ($event['result']['conversationSummary'] ?? $summary);
                } elseif (($event['type'] ?? '') === 'error') $message['text'] = (string) ($event['message'] ?? 'The AI request failed.');
                elseif (($event['type'] ?? '') === 'done') $message['pending'] = false;
                break;
            }
            unset($message);
            self::savePlaygroundConversation($conversationId, $tenantId, $customerId, $question, $messages, $summary);
            echo 'data: ' . json_encode($event, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR) . "\n\n";
            @ob_flush();
            flush();
        };
        try {
            $dry = Orchestrator::dryRun($tenantId, $question, $channel, $safeHistory, $customerId !== '' ? $customerId : null, $emit, $summary, ['resolvedProductIds' => $resolvedProductIds], $conversationId, $userMessageId, true, $attachmentIds);
        } catch (Throwable $e) {
            $message = $e->getMessage();
            error_log('[playground stream] ' . $message . ' @ ' . $e->getFile() . ':' . $e->getLine());
            $safeMessage = Config::get('APP_ENV', 'local') === 'local'
                ? ($message !== '' ? $message : 'The playground request failed.')
                : 'The AI playground request failed. Check model and provider configuration.';
            $emit(['type' => 'error', 'message' => $safeMessage, 'at' => gmdate('c')]);
        }
        $emit(['type' => 'done', 'at' => gmdate('c')]);
        exit;
    }

    /** Store an upload as a tenant-scoped playground attachment for the selected test conversation. */
    public static function uploadTestAgentAttachment(Request $req): void
    {
        $tenantId = $req->auth->requireTenantId($req);
        $conversationId = $req->input('playgroundConversationId', '');
        if (!is_string($conversationId) || !preg_match('/^[a-f0-9-]{36}$/i', $conversationId)) Response::error('A valid playground conversation ID is required', 422);
        $conversation = Database::fetchOne('SELECT id FROM agent_playground_conversations WHERE id = :id AND tenant_id = :t', ['id' => $conversationId, 't' => $tenantId]);
        if (!$conversation) Database::insert('agent_playground_conversations', ['id' => $conversationId, 'tenant_id' => $tenantId, 'customer_id' => null, 'title' => '', 'messages' => Database::json([]) ?? '[]', 'conversation_summary' => '']);
        self::organizePlaygroundAttachments($tenantId);
        $file = $req->file('file');
        if (!$file) Response::error('Choose a file to upload', 422);
        // Isolate physical playground uploads by tenant while retaining the
        // database's tenant and conversation ownership checks.
        $tenantStorageKey = hash('sha256', $tenantId);
        $url = Uploads::store($file, 'playground/tenants/' . $tenantStorageKey);
        $local = (string) Config::get('APP_BASE_PATH') . $url;
        $name = mb_substr(basename((string) ($file['name'] ?? 'attachment')), 0, 255);
        $mime = Uploads::mimeType($local, $name);
        $type = Uploads::mediaType($mime);
        $id = Util::id('patt');
        try {
            Database::insert('agent_playground_attachments', ['id' => $id, 'tenant_id' => $tenantId, 'conversation_id' => $conversationId, 'type' => $type, 'file_url' => $url, 'file_name' => $name, 'mime_type' => $mime, 'file_size' => (int) ($file['size'] ?? 0)]);
        } catch (Throwable $e) {
            if (is_file($local)) @unlink($local);
            throw $e;
        }
        Response::json(['attachment' => ['id' => $id, 'name' => $name, 'mimeType' => $mime, 'type' => $type, 'size' => (int) ($file['size'] ?? 0), 'url' => $url]]);
    }

    public static function playgroundConversation(Request $req): void
    {
        $tenantId = $req->auth->requireTenantId($req);
        $id = (string) ($req->params['id'] ?? '');
        self::organizePlaygroundAttachments($tenantId);
        $row = Database::fetchOne('SELECT * FROM agent_playground_conversations WHERE id = :id AND tenant_id = :t', ['id' => $id, 't' => $tenantId]);
        if (!$row) Response::notFound('Playground conversation not found');
        $messages = Database::decodeJson($row['messages']) ?: [];
        $attachmentRows = Database::fetchAll('SELECT id, type, file_name, mime_type, file_size, file_url FROM agent_playground_attachments WHERE tenant_id = :t AND conversation_id = :c', ['t' => $tenantId, 'c' => $id]);
        $attachmentById = [];
        foreach ($attachmentRows as $attachmentRow) $attachmentById[(string) $attachmentRow['id']] = $attachmentRow;
        foreach ($messages as &$savedMessage) {
            if (!is_array($savedMessage['attachments'] ?? null)) continue;
            foreach ($savedMessage['attachments'] as &$savedAttachment) {
                $currentAttachment = $attachmentById[(string) ($savedAttachment['id'] ?? '')] ?? null;
                if (!$currentAttachment) continue;
                $savedAttachment['name'] = (string) $currentAttachment['file_name'];
                $savedAttachment['mimeType'] = (string) $currentAttachment['mime_type'];
                $savedAttachment['type'] = (string) $currentAttachment['type'];
                $savedAttachment['size'] = (int) $currentAttachment['file_size'];
                $savedAttachment['url'] = (string) $currentAttachment['file_url'];
            }
            unset($savedAttachment);
        }
        unset($savedMessage);
        $usedIds = [];
        foreach ($messages as $message) foreach ((array) ($message['attachments'] ?? []) as $attachment) if (is_string($attachment['id'] ?? null)) $usedIds[] = $attachment['id'];
        $pending = Database::fetchAll('SELECT id, file_name AS name, mime_type AS mimeType, type, file_size AS size, file_url AS url FROM agent_playground_attachments WHERE tenant_id = :t AND conversation_id = :c ORDER BY created_at', ['t' => $tenantId, 'c' => $id]);
        $pending = array_values(array_filter($pending, static fn($attachment) => !in_array($attachment['id'], $usedIds, true)));
        foreach ($pending as &$attachment) $attachment['size'] = (int) $attachment['size'];
        unset($attachment);
        Response::json(['conversation' => ['id' => $row['id'], 'customerId' => $row['customer_id'], 'title' => $row['title'], 'messages' => $messages, 'pendingAttachments' => $pending, 'conversationSummary' => $row['conversation_summary'], 'updatedAt' => $row['updated_at']]]);
    }

    /** Move legacy flat playground uploads into a stable tenant-specific folder. */
    private static function organizePlaygroundAttachments(string $tenantId): void
    {
        $uploadsRoot = (string) Config::get('APP_BASE_PATH') . '/storage/uploads';
        $playgroundRoot = realpath($uploadsRoot . '/playground');
        if (!$playgroundRoot) return;
        $tenantStorageKey = hash('sha256', $tenantId);
        $tenantDirectory = $playgroundRoot . DIRECTORY_SEPARATOR . 'tenants' . DIRECTORY_SEPARATOR . $tenantStorageKey;
        $tenantPrefix = '/storage/uploads/playground/tenants/' . $tenantStorageKey . '/';
        if (!is_dir($tenantDirectory) && !@mkdir($tenantDirectory, 0775, true) && !is_dir($tenantDirectory)) return;
        $rows = Database::fetchAll('SELECT id, file_url, file_name, mime_type, type FROM agent_playground_attachments WHERE tenant_id = :t AND file_url LIKE :prefix', ['t' => $tenantId, 'prefix' => '/storage/uploads/playground/%']);
        foreach ($rows as $row) {
            $url = (string) ($row['file_url'] ?? '');
            $path = parse_url($url, PHP_URL_PATH);
            if (!is_string($path) || !str_starts_with($path, '/storage/uploads/playground/')) continue;
            $source = realpath((string) Config::get('APP_BASE_PATH') . $path);
            if (!$source || !str_starts_with($source, $playgroundRoot . DIRECTORY_SEPARATOR) || !is_file($source)) continue;
            $updates = [];
            if (!str_starts_with($url, $tenantPrefix)) {
                $target = $tenantDirectory . DIRECTORY_SEPARATOR . basename($source);
                if (is_file($target)) {
                    if (@hash_file('sha256', $source) !== @hash_file('sha256', $target)) continue;
                    @unlink($source);
                } elseif (!@rename($source, $target)) continue;
                $updates['file_url'] = str_replace(DIRECTORY_SEPARATOR, '/', substr($target, strlen((string) Config::get('APP_BASE_PATH'))));
                $source = $target;
            }
            $mime = Uploads::mimeType($source, (string) $row['file_name']);
            $type = Uploads::mediaType($mime);
            if ($mime !== (string) $row['mime_type']) $updates['mime_type'] = $mime;
            if ($type !== (string) $row['type']) $updates['type'] = $type;
            if ($updates) Database::update('agent_playground_attachments', $updates, 'id = :id AND tenant_id = :t', ['id' => $row['id'], 't' => $tenantId]);
        }
    }

    public static function deleteTestAgentAttachment(Request $req): void
    {
        $tenantId = $req->auth->requireTenantId($req);
        $id = (string) ($req->params['id'] ?? '');
        $row = Database::fetchOne('SELECT file_url FROM agent_playground_attachments WHERE id = :id AND tenant_id = :t', ['id' => $id, 't' => $tenantId]);
        if (!$row) Response::notFound('Playground attachment not found');
        $path = parse_url((string) $row['file_url'], PHP_URL_PATH);
        if (is_string($path) && str_starts_with($path, '/storage/uploads/playground/')) {
            $base = realpath((string) Config::get('APP_BASE_PATH') . '/storage/uploads/playground');
            $file = realpath((string) Config::get('APP_BASE_PATH') . $path);
            if ($base && $file && str_starts_with($file, $base . DIRECTORY_SEPARATOR) && is_file($file)) @unlink($file);
        }
        Database::delete('agent_playground_attachments', 'id = :id AND tenant_id = :t', ['id' => $id, 't' => $tenantId]);
        Response::json(['deleted' => true]);
    }

    public static function deletePlaygroundConversation(Request $req): void
    {
        $tenantId = $req->auth->requireTenantId($req);
        $id = (string) ($req->params['id'] ?? '');
        $uploads = Database::fetchAll('SELECT file_url FROM agent_playground_attachments WHERE conversation_id = :c AND tenant_id = :t', ['c' => $id, 't' => $tenantId]);
        foreach ($uploads as $upload) {
            $path = parse_url((string) $upload['file_url'], PHP_URL_PATH);
            if (!is_string($path) || !str_starts_with($path, '/storage/uploads/playground/')) continue;
            $base = realpath((string) Config::get('APP_BASE_PATH') . '/storage/uploads/playground');
            $file = realpath((string) Config::get('APP_BASE_PATH') . $path);
            if ($base && $file && str_starts_with($file, $base . DIRECTORY_SEPARATOR) && is_file($file)) @unlink($file);
        }
        Database::delete('agent_playground_conversations', 'id = :id AND tenant_id = :t', ['id' => $id, 't' => $tenantId]);
        Response::json(['deleted' => true]);
    }

    private static function savePlaygroundConversation(string $id, string $tenantId, string $customerId, string $question, array $messages, string $summary): void
    {
        $row = Database::fetchOne('SELECT id FROM agent_playground_conversations WHERE id = :id AND tenant_id = :t', ['id' => $id, 't' => $tenantId]);
        $data = ['customer_id' => $customerId !== '' ? $customerId : null, 'title' => mb_substr($question, 0, 255), 'messages' => Database::json($messages) ?? '[]', 'conversation_summary' => mb_substr($summary, 0, 2000)];
        if ($row) Database::update('agent_playground_conversations', $data + ['updated_at' => Database::now()], 'id = :id AND tenant_id = :t', ['id' => $id, 't' => $tenantId]);
        else Database::insert('agent_playground_conversations', ['id' => $id, 'tenant_id' => $tenantId] + $data);
    }

    public static function sandboxCustomers(Request $req): void
    {
        $tenantId = $req->auth->requireTenantId($req);
        $rows = Database::fetchAll(
            'SELECT c.id, c.name, c.city, COUNT(o.id) AS order_count
             FROM customers c LEFT JOIN customer_orders o ON o.customer_id = c.id AND o.tenant_id = c.tenant_id
             WHERE c.tenant_id = :t GROUP BY c.id, c.name, c.city, c.last_active_at ORDER BY c.last_active_at DESC LIMIT 100',
            ['t' => $tenantId]
        );
        foreach ($rows as &$row) $row['orderCount'] = (int) $row['order_count'];
        unset($row);
        Response::json(['customers' => $rows]);
    }

    public static function quickActions(Request $req): void
    {
        $ctx = $req->auth;
        $tenantId = $ctx->requireTenantId($req);
        $counts = [
            'conversations' => (int) Database::scalar("SELECT COUNT(*) FROM conversations WHERE tenant_id = :t AND status = 'needs_human'", ['t' => $tenantId]),
            'failedKnowledge' => (int) Database::scalar("SELECT COUNT(*) FROM knowledge_sources WHERE tenant_id = :t AND status = 'failed'", ['t' => $tenantId]),
            'policiesPending' => (int) Database::scalar("SELECT COUNT(*) FROM business_policies WHERE tenant_id = :t AND approval_status = 'Pending Approval'", ['t' => $tenantId]),
            'unanswered' => (int) Database::scalar("SELECT COUNT(*) FROM conversations WHERE tenant_id = :t AND status = 'needs_human'", ['t' => $tenantId]),
        ];
        Response::json(['actions' => [
            ['id' => 'test_agent', 'label' => 'Test the AI Agent', 'href' => '/overview?modal=test'],
            ['id' => 'add_knowledge', 'label' => 'Add Knowledge', 'href' => '/knowledge'],
            ['id' => 'invite_teammate', 'label' => 'Invite a teammate', 'href' => '/#/users'],
            ['id' => 'review_handovers', 'label' => 'Review AI handovers', 'href' => '/#/inbox', 'count' => $counts['unanswered']],
            ['id' => 'review_policies', 'label' => 'Approve pending policies', 'href' => '/knowledge', 'count' => $counts['policiesPending']],
        ]]);
    }

    // -------------------------------------------------------------- helpers
    private static function periodStart(string $period): int
    {
        return match ($period) {
            '24h' => strtotime('-24 hours'),
            '30d' => strtotime('-30 days'),
            default => strtotime('-7 days'),
        };
    }

    private static function metrics(string $tenantId, int $since, string $period): array
    {
        $sinceTs = date('Y-m-d H:i:s', $since);
        $prevSince = date('Y-m-d H:i:s', $since - (time() - $since));
        $prevEnd = date('Y-m-d H:i:s', $since);

        $cur = [
            'conversations' => (int) Database::scalar('SELECT COUNT(*) FROM conversations WHERE tenant_id = :t AND created_at >= :s', ['t' => $tenantId, 's' => $sinceTs]),
            'messages' => (int) Database::scalar("SELECT COUNT(*) FROM messages WHERE tenant_id = :t AND created_at >= :s AND sender != 'system'", ['t' => $tenantId, 's' => $sinceTs]),
            'aiHandled' => (int) Database::scalar("SELECT COUNT(*) FROM messages WHERE tenant_id = :t AND created_at >= :s AND sender = 'ai'", ['t' => $tenantId, 's' => $sinceTs]),
            'handoffs' => (int) Database::scalar("SELECT COUNT(*) FROM messages WHERE tenant_id = :t AND created_at >= :s AND ai_status_decision = 'handoff'", ['t' => $tenantId, 's' => $sinceTs]),
            'resolved' => (int) Database::scalar("SELECT COUNT(*) FROM conversations WHERE tenant_id = :t AND status = 'resolved' AND resolved_at >= :s", ['t' => $tenantId, 's' => $sinceTs]),
        ];
        $prev = [
            'conversations' => (int) Database::scalar('SELECT COUNT(*) FROM conversations WHERE tenant_id = :t AND created_at >= :s AND created_at < :e', ['t' => $tenantId, 's' => $prevSince, 'e' => $prevEnd]),
            'messages' => (int) Database::scalar("SELECT COUNT(*) FROM messages WHERE tenant_id = :t AND created_at >= :s AND created_at < :e AND sender != 'system'", ['t' => $tenantId, 's' => $prevSince, 'e' => $prevEnd]),
            'aiHandled' => (int) Database::scalar("SELECT COUNT(*) FROM messages WHERE tenant_id = :t AND created_at >= :s AND created_at < :e AND sender = 'ai'", ['t' => $tenantId, 's' => $prevSince, 'e' => $prevEnd]),
            'handoffs' => (int) Database::scalar("SELECT COUNT(*) FROM messages WHERE tenant_id = :t AND created_at >= :s AND created_at < :e AND ai_status_decision = 'handoff'", ['t' => $tenantId, 's' => $prevSince, 'e' => $prevEnd]),
            'resolved' => 0,
        ];

        $aiPct = $cur['messages'] > 0 ? round($cur['aiHandled'] / $cur['messages'] * 100, 1) : 0.0;
        $deflection = $cur['conversations'] > 0 ? round(max(0, $cur['conversations'] - $cur['handoffs']) / $cur['conversations'] * 100, 1) : 0.0;
        $firstRows = Database::fetchAll(
            'SELECT created_at, first_response_at FROM conversations
             WHERE tenant_id = :t AND first_response_at IS NOT NULL AND created_at >= :s LIMIT 500',
            ['t' => $tenantId, 's' => $sinceTs]);
        $mins = [];
        foreach ($firstRows as $r) {
            $diff = strtotime($r['first_response_at']) - strtotime($r['created_at']);
            if ($diff >= 0) $mins[] = $diff / 60;
        }
        $avgFirst = $mins ? array_sum($mins) / count($mins) : 0.0;
        $cards = [
            ['id' => 'conversations', 'label' => 'Conversations', 'value' => (string) $cur['conversations'], 'numericValue' => $cur['conversations'], 'explanation' => 'New conversations opened in this period.', 'changePercent' => self::pctChange($cur['conversations'], $prev['conversations'])],
            ['id' => 'aiHandled', 'label' => 'AI-handled messages', 'value' => $aiPct . '%', 'numericValue' => $aiPct, 'unit' => '%', 'explanation' => 'Share of messages answered fully by AI.', 'changePercent' => self::pctChange($cur['aiHandled'], $prev['aiHandled'])],
            ['id' => 'deflection', 'label' => 'Deflection rate', 'value' => $deflection . '%', 'numericValue' => $deflection, 'unit' => '%', 'explanation' => 'Conversations resolved without human handoff.', 'changePercent' => 0],
            ['id' => 'handoffs', 'label' => 'Handoffs to humans', 'value' => (string) $cur['handoffs'], 'numericValue' => $cur['handoffs'], 'explanation' => 'Escalations to staff.', 'changePercent' => self::pctChange($cur['handoffs'], $prev['handoffs']), 'urgent' => $cur['handoffs'] > $cur['conversations'] * 0.5],
            ['id' => 'resolved', 'label' => 'Resolved', 'value' => (string) $cur['resolved'], 'numericValue' => $cur['resolved'], 'explanation' => 'Conversations closed as resolved.', 'changePercent' => 0],
            ['id' => 'responseTime', 'label' => 'Avg first response', 'value' => ($avgFirst > 0 ? round($avgFirst, 1) . ' min' : '—'), 'numericValue' => $avgFirst, 'unit' => 'min', 'explanation' => 'Average time until first agent/AI reply.', 'changePercent' => 0],
        ];
        return array_map(fn($m) => array_merge($m, ['changeType' => ($m['changePercent'] ?? 0) > 0 ? 'positive' : (($m['changePercent'] ?? 0) < 0 ? 'negative' : 'neutral')]), $cards);
    }

    private static function pctChange(int|float $cur, int|float $prev): float
    {
        if ($prev <= 0) return $cur > 0 ? 100.0 : 0.0;
        return round(($cur - $prev) / $prev * 100, 1);
    }

    private static function chart(string $tenantId, int $since): array
    {
        $rows = Database::fetchAll(
            "SELECT DATE(m.created_at) AS bucket,
                    SUM(CASE WHEN m.sender = 'ai' THEN 1 ELSE 0 END) AS ai,
                    SUM(CASE WHEN m.sender = 'staff' THEN 1 ELSE 0 END) AS agent
             FROM messages m
             WHERE m.tenant_id = :t AND m.created_at >= :s AND m.is_internal_note = 0
               AND m.sender IN ('ai', 'staff')
             GROUP BY bucket ORDER BY bucket",
            ['t' => $tenantId, 's' => date('Y-m-d H:i:s', $since)]);
        $messagesByBucket = [];
        foreach ($rows as $r) {
            $messagesByBucket[$r['bucket']] = [
                'aiMessages' => (int) $r['ai'],
                'agentMessages' => (int) $r['agent'],
            ];
        }

        $start = strtotime(date('Y-m-d', $since));
        $end = strtotime(date('Y-m-d'));
        $out = [];
        for ($bucket = $start; $bucket <= $end; $bucket = strtotime('+1 day', $bucket)) {
            $key = date('Y-m-d', $bucket);
            $counts = $messagesByBucket[$key] ?? ['aiMessages' => 0, 'agentMessages' => 0];
            $out[] = [
                'timeLabel' => date('M j', $bucket),
                'detailLabel' => date('d/m/Y', $bucket),
                'dayOfWeek' => date('l', $bucket),
                'aiMessages' => $counts['aiMessages'],
                'agentMessages' => $counts['agentMessages'],
            ];
        }
        return $out;
    }

    private static function channelCounts(string $tenantId, int $since): array
    {
        $resolvedChannel = "CASE
            WHEN m.source_channel IN ('whatsapp', 'facebook', 'instagram') THEN m.source_channel
            WHEN c.channel = 'whatsapp' THEN 'whatsapp'
            ELSE 'unattributed'
        END";
        $rows = Database::fetchAll(
            "SELECT $resolvedChannel AS source_channel, m.source_account_id, m.source_account_name, COUNT(*) AS total
             FROM messages m
             JOIN conversations c ON c.id = m.conversation_id AND c.tenant_id = m.tenant_id
             WHERE m.tenant_id = :t AND m.created_at >= :s
               AND m.sender = 'customer' AND m.is_internal_note = 0
             GROUP BY $resolvedChannel, m.source_account_id, m.source_account_name",
            ['t' => $tenantId, 's' => date('Y-m-d H:i:s', $since)]
        );
        $channels = ['whatsapp', 'facebook', 'instagram'];
        $counts = array_fill_keys(array_merge($channels, ['unattributed']), 0);
        $accountCounts = [];
        foreach ($rows as $row) {
            $channel = (string) $row['source_channel'];
            if (!array_key_exists($channel, $counts)) continue;
            $count = (int) $row['total'];
            $counts[$channel] += $count;
            $accountId = trim((string) ($row['source_account_id'] ?? ''));
            if ($channel === 'unattributed' || $accountId === '') continue;
            $key = $channel . ':' . $accountId;
            $accountCounts[$key] = [
               'id' => $accountId,
               'name' => trim((string) ($row['source_account_name'] ?? '')) ?: $accountId,
               'count' => ($accountCounts[$key]['count'] ?? 0) + $count,
            ];
        }

        $rootDatabase = $GLOBALS['mamepilot_database'] ?? null;
        if (is_object($rootDatabase) && method_exists($rootDatabase, 'fetchAll')) {
            $connectedAccounts = $rootDatabase->fetchAll(
               'SELECT channel, external_account_id, display_name
                FROM meta_channel_accounts
                WHERE active = 1 AND channel IN (:messenger, :instagram, :whatsapp)',
               ['messenger' => 'messenger', 'instagram' => 'instagram', 'whatsapp' => 'whatsapp']
            );
            foreach ($connectedAccounts as $account) {
               $channel = (string) ($account['channel'] ?? '');
               $channel = $channel === 'messenger' ? 'facebook' : $channel;
               if (!in_array($channel, $channels, true)) continue;
               $accountId = trim((string) ($account['external_account_id'] ?? ''));
               if ($accountId === '') continue;
               $key = $channel . ':' . $accountId;
               if (!isset($accountCounts[$key])) {
                   $accountCounts[$key] = [
                       'id' => $accountId,
                       'name' => trim((string) ($account['display_name'] ?? '')) ?: $accountId,
                       'count' => 0,
                   ];
               } elseif ($accountCounts[$key]['name'] === $accountId && trim((string) ($account['display_name'] ?? '')) !== '') {
                   $accountCounts[$key]['name'] = trim((string) $account['display_name']);
               }
            }
        }

        $result = [];
        foreach ($channels as $channel) {
            $accounts = array_values(array_filter(
               $accountCounts,
               static fn(array $account, string $key): bool => str_starts_with($key, $channel . ':'),
               ARRAY_FILTER_USE_BOTH
            ));
            usort($accounts, static fn(array $left, array $right): int => strcasecmp($left['name'], $right['name']));
            $result[] = ['channel' => $channel, 'count' => $counts[$channel], 'accounts' => $accounts];
        }
        if ($counts['unattributed'] > 0) {
            $result[] = ['channel' => 'unattributed', 'count' => $counts['unattributed'], 'accounts' => []];
        }
        return $result;
    }

    private static function commonQuestions(string $tenantId, int $since): array
    {
        $rows = Database::fetchAll(
            "SELECT m.text, COUNT(*) AS cnt,
                    SUM(CASE WHEN m2.id IS NOT NULL THEN 1 ELSE 0 END) AS answered
             FROM messages m
             JOIN conversations c ON c.id = m.conversation_id
             LEFT JOIN messages m2 ON m2.conversation_id = c.id AND m2.sender = 'ai'
                  AND m2.created_at >= m.created_at
             WHERE m.tenant_id = :t AND m.sender = 'customer' AND m.created_at >= :s
             GROUP BY LOWER(SUBSTR(m.text, 1, 60))
             ORDER BY cnt DESC LIMIT 6",
            ['t' => $tenantId, 's' => date('Y-m-d H:i:s', $since)]);
        $out = [];
        $i = 0;
        foreach ($rows as $r) {
            $i++;
            $out[] = [
                'id' => 'q' . $i,
                'question' => mb_substr($r['text'], 0, 90),
                'count' => (int) $r['cnt'],
                'category' => 'Unclassified',
                'resolvedByAiPercent' => (int) $r['cnt'] > 0 ? round((int) $r['answered'] / (int) $r['cnt'] * 100) : 0,
                'channel' => 'Both',
            ];
        }
        return $out;
    }

    private static function handoverReasons(string $tenantId, int $since): array
    {
        $rows = Database::fetchAll(
            "SELECT handover_reason AS reason, COUNT(*) AS cnt FROM conversations
             WHERE tenant_id = :t AND handover_reason IS NOT NULL AND created_at >= :s
             GROUP BY handover_reason ORDER BY cnt DESC LIMIT 6",
            ['t' => $tenantId, 's' => date('Y-m-d H:i:s', $since)]);
        $total = array_sum(array_map(fn($r) => (int) $r['cnt'], $rows)) ?: 1;
        $out = [];
        $i = 0;
        foreach ($rows as $r) {
            $i++;
            $out[] = [
                'id' => 'hr' . $i,
                'reason' => $r['reason'],
                'count' => (int) $r['cnt'],
                'percentage' => round((int) $r['cnt'] / $total * 100, 1),
                'trend' => 'steady',
            ];
        }
        return $out;
    }

    private static function failedCases(string $tenantId): array
    {
        $rows = Database::fetchAll(
            'SELECT f.*, c.id AS conv_id FROM failed_cases f
             LEFT JOIN conversations c ON c.id = f.conversation_id
             WHERE f.tenant_id = :t ORDER BY f.created_at DESC LIMIT 8', ['t' => $tenantId]);
        return array_map(fn($f) => [
            'id' => $f['id'],
            'customerName' => $f['customer_name'],
            'channel' => $f['channel'],
            'snippet' => $f['snippet'],
            'reason' => $f['reason'],
            'timestamp' => Util::ts($f['created_at']),
            'confidence' => (float) $f['confidence'],
            'status' => $f['status'],
            'conversationId' => $f['conv_id'],
        ], $rows);
    }

    private static function activities(string $tenantId): array
    {
        $rows = Database::fetchAll(
            'SELECT * FROM activity_logs WHERE tenant_id = :t ORDER BY created_at DESC LIMIT 10', ['t' => $tenantId]);
        return array_map(fn($a) => [
            'id' => $a['id'],
            'type' => $a['type'],
            'title' => $a['title'],
            'description' => $a['description'],
            'timestamp' => Util::ts($a['created_at']),
            'actor' => $a['actor'],
        ], $rows);
    }

    private static function quotaUsedPercent(string $tenantId): int
    {
        $plan = Database::fetchOne(
            'SELECT p.* FROM plans p JOIN tenant_plans tp ON tp.tier = p.tier WHERE tp.tenant_id = :t', ['t' => $tenantId]);
        if (!$plan) return 0;
        $usage = UsageService::monthCounters($tenantId);
        $limit = (int) $plan['messages_allowance'];
        if ($limit <= 0) return 0;
        return (int) min(100, round($usage['messages'] / $limit * 100));
    }
}
