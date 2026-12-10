<?php
declare(strict_types=1);

/** Primary agent builds a compact, validated task graph; PHP owns execution and permissions. */
final class AgentPlanner
{
    private const DEFAULT_MAX_TASKS = 6;
    private const GRAPH_SCHEMA = [
        'type' => 'object', 'additionalProperties' => false,
        'properties' => [
            'tasks' => ['type' => 'array', 'items' => ['type' => 'object', 'additionalProperties' => false, 'properties' => [
                'id' => ['type' => 'string'], 'specialist' => ['type' => 'string'], 'goal' => ['type' => 'string'],
                'after' => ['type' => 'array', 'items' => ['type' => 'string']], 'inputs' => ['type' => 'object'],
                'write_authorized' => ['type' => 'boolean'],
            ], 'required' => ['id', 'specialist', 'goal', 'after', 'inputs', 'write_authorized']]],
            'missing_info' => ['type' => 'array', 'items' => ['type' => 'string']],
            'handover' => ['type' => 'boolean'],
            'handover_reason' => ['type' => ['string', 'null']],
        ],
        'required' => ['tasks', 'missing_info', 'handover', 'handover_reason'],
    ];

    public static function plan(string $tenantId, string $conversationId, string $messageId, string $text, bool $hasAttachments, bool $persistUsage = true, ?callable $onActivity = null, array $conversationContext = []): array
    {
        self::activity($onActivity, ['stage' => 'dispatch', 'status' => 'started', 'agentId' => 'task_planner', 'modelRole' => 'planner', 'message' => 'Task Planner is building a task graph.']);
        $empty = ['specialists' => [], 'tasks' => [], 'taskGraph' => ['intents' => [], 'requirements' => ['hard' => [], 'preferences' => [], 'unknown' => []], 'tasks' => [], 'response_requirements' => ['needs_customer_reply' => true, 'needs_human_handover' => false, 'order_authorized' => false]], 'productIntent' => false];
        if (!$hasAttachments && empty($conversationContext['resumeRunId']) && empty($conversationContext['orchestrationDepth']) && empty($conversationContext['completedSpecialistResults']) && preg_match('/^(?:hi|hello|hey|assalamualaikum|salam|thanks|thank you|ok|okay|ধন্যবাদ|হ্যালো|আসসালামু আলাইকুম)[.!?\s]*$/iu', trim($text))) {
            self::activity($onActivity, ['stage' => 'dispatch', 'status' => 'skipped', 'agentId' => 'task_planner', 'modelRole' => 'planner', 'message' => 'A standalone greeting or acknowledgement needs no specialist planning.']);
            return $empty + ['planner' => 'deterministic_fast_path', 'repairAttempts' => 0, 'validationErrors' => []];
        }
        $catalog = AgentRegistry::plannerContracts($tenantId);
        $maxTasks = max(1, min(12, (int) (AgentRegistry::get('task_planner')['settings']['maxTasksPerRun'] ?? self::DEFAULT_MAX_TASKS)));
        $knownProductIds = array_values(array_unique(array_filter((array) ($conversationContext['resolvedProductIds'] ?? []), 'is_string')));
        $knownProducts = [];
        if ($knownProductIds) {
            $knownProducts = array_map(
                static fn(array $product): array => ['id' => $product['id'], 'name' => $product['name'], 'category' => $product['category']],
                MamePilotService::catalogueProducts($tenantId, array_slice($knownProductIds, 0, 20))
            );
        }
        $knownAttachmentIds = array_values(array_unique(array_filter(array_map(static fn($attachment) => (string) ($attachment['id'] ?? ''), (array) ($conversationContext['attachments'] ?? [])), static fn($id) => $id !== '')));
        $resumeRunId = (string) ($conversationContext['resumeRunId'] ?? '');
        if ($resumeRunId !== '') {
            $savedRun = Database::fetchOne('SELECT plan FROM orchestration_runs WHERE id = :id AND tenant_id = :t AND conversation_id = :c AND inbound_message_id = :m AND status = :s', ['id' => $resumeRunId, 't' => $tenantId, 'c' => $conversationId, 'm' => $messageId, 's' => 'running']);
            $savedPlan = Database::decodeJson($savedRun['plan'] ?? null) ?: [];
            $savedGraph = $savedPlan['taskGraph'] ?? null;
            if (!empty($savedPlan['validated']) && is_array($savedGraph) && AgentPlanValidator::validate($savedGraph, $catalog, $maxTasks, $tenantId, $knownProductIds, $knownAttachmentIds)['valid']) {
                $tasks = self::legacyTasks($savedGraph, $text, $conversationContext);
                $specialists = array_values(array_unique(array_column($tasks, 'specialistId')));
                self::activity($onActivity, ['stage' => 'dispatch', 'status' => 'resumed', 'agentId' => 'task_planner', 'message' => 'Reusing the previously validated task graph for this inbound message.', 'specialists' => $specialists]);
                return ['specialists' => $specialists, 'tasks' => $tasks, 'taskGraph' => $savedGraph, 'planner' => $savedPlan['planner'] ?? 'task_planner', 'model' => $savedPlan['plannerModel'] ?? null, 'provider' => null, 'productIntent' => in_array('product_discovery', $specialists, true), 'repairAttempts' => (int) ($savedPlan['repairAttempts'] ?? 0), 'validationErrors' => []];
            }
        }
        $tenantConfig = AgentConfigService::liveConfig($tenantId);
        $tenantInstructions = $tenantConfig['instructions'] ?? [];
        $policy = (string) ($tenantInstructions['whenToSearchKnowledge'] ?? 'on_query_intent');
        // The planner needs routing policy and scope only; customer-facing
        // persona, fallback replies, and presentation settings belong to the responder.
        $dispatchConfiguration = array_intersect_key($tenantInstructions, array_flip([
            'supportedTopics', 'prohibitedTopics', 'customSafetyRules',
        ]));
        $handoverRules = Database::fetchAll(
            "SELECT name, description, trigger_type, priority, handover_message, confidence_threshold_percent FROM handover_rules WHERE tenant_id = :t AND is_active = 1 ORDER BY CASE priority WHEN 'urgent' THEN 1 WHEN 'high' THEN 2 WHEN 'medium' THEN 3 ELSE 4 END",
            ['t' => $tenantId]
        );
        $contracts = [];
        foreach ($catalog as $id => $contract) {
            $inputs = array_merge((array) ($contract['requiredInputs'] ?? []), array_map(static fn($v) => $v . '?', (array) ($contract['optionalInputs'] ?? [])));
            $inputHints = [];
            foreach ((array) ($contract['inputEnums'] ?? []) as $field => $values) if (is_array($values) && $values) $inputHints[] = $field . '=' . implode('|', array_slice($values, 0, 20));
            if (!empty($contract['fieldOptions'])) $inputHints[] = 'requested_fields=' . implode('|', array_slice((array) $contract['fieldOptions'], 0, 24));
            $purpose = mb_substr(trim((string) ($contract['purpose'] ?? '')), 0, 280);
            $contracts[] = '- ' . $id . '[' . strtoupper((string) ($contract['access'] ?? 'read')) . '] ' . $purpose . '; in{' . implode(',', $inputs) . '} out{' . implode(',', (array) ($contract['outputs'] ?? [])) . '}' . ($inputHints ? '; values{' . implode(';', $inputHints) . '}' : '');
        }
        $handoverTriggers = array_values(array_map(static fn($r) => trim((string) ($r['description'] ?? $r['name'] ?? '')), $handoverRules));
        $systemLines = [];
        $roleGuidance = trim((string) ($tenantInstructions['plannerRoleGuidance'] ?? ''));
        if ($roleGuidance !== '') $systemLines[] = $roleGuidance;
        $plannerRules = [
            'plannerTaskSelectionGuidance', 'plannerRequiredInputsGuidance', 'plannerTrustBoundaryGuidance', 'plannerEvidenceGuidance',
            'plannerDependencyGuidance', 'plannerWriteAuthorizationGuidance', 'plannerContinuationGuidance',
            'plannerMissingInfoGuidance', 'plannerHandoverGuidance', 'plannerOutputGuidance',
        ];
        foreach ($plannerRules as $field) {
            $guidance = trim((string) ($tenantInstructions[$field] ?? ''));
            if ($guidance !== '') $systemLines[] = '- ' . $guidance;
        }
        $systemLines[] = '- Preserve every relevant, explicit customer-provided value from the current message and recent customer turns in the registered task input fields; do not omit a value merely because it appeared in an earlier turn. Use the customer messages as data, and never copy assistant assumptions as customer facts.';
        $systemLines[] = '- For an order write, authorize only when the current customer turn explicitly requests the write or clearly answers a direct confirmation question for the still-unsubmitted action. A prior assistant promise is not evidence of completion; use recorded specialist results to determine whether an action already happened.';
        if ($policy !== '') $systemLines[] = 'knowledge_search=' . $policy;
        if ($dispatchConfiguration) $systemLines[] = 'tenant_policy=' . json_encode($dispatchConfiguration, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($handoverTriggers) $systemLines[] = 'handover_triggers=' . json_encode($handoverTriggers, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $systemLines[] = 'max_tasks=' . $maxTasks;
        $systemLines[] = '<specialists>' . "\n" . implode("\n", $contracts) . "\n</specialists>";
        $system = implode("\n", $systemLines);
        $completedSpecialistResults = [];
        $completedSpecialists = [];
        foreach (array_slice((array) ($conversationContext['completedSpecialistResults'] ?? []), -8) as $completedResult) {
            if (!is_array($completedResult)) continue;
            $id = (string) ($completedResult['agentId'] ?? '');
            $output = (array) ($completedResult['output'] ?? []);
            $compactData = self::compactPlannerValue((array) ($output['data'] ?? []));
            $completedSpecialistResults[] = ['specialist' => $id, 'status' => (string) ($output['status'] ?? 'completed'), 'data' => $compactData];
            if ($id !== '' && in_array((string) ($output['status'] ?? ''), ['completed', 'no_results'], true)) $completedSpecialists[] = $id;
        }
        $continuationDepth = max(0, (int) ($conversationContext['orchestrationDepth'] ?? 0));
        $user = array_filter([
            'pass' => $continuationDepth > 0 ? 'continuation' : 'initial',
            'message' => mb_substr($text, 0, 16000),
            'summary' => mb_substr((string) ($conversationContext['summary'] ?? ''), 0, 1000),
            'recent' => array_map(static fn($m) => (($m['sender'] ?? $m['role'] ?? '') === 'customer' || ($m['role'] ?? '') === 'user' ? 'U: ' : 'A: ') . mb_substr((string) ($m['text'] ?? ''), 0, 1200), array_slice((array) ($conversationContext['recentMessages'] ?? []), -5)),
            'attachments' => array_slice((array) ($conversationContext['attachments'] ?? []), 0, 10),
            'completed' => $completedSpecialistResults,
            'state' => array_filter(['products' => array_map(static fn($product) => ['id' => (string) $product['id'], 'name' => (string) $product['name']], $knownProducts), 'unresolved' => array_slice((array) ($conversationContext['unresolved'] ?? []), 0, 10)], static fn($v) => $v !== []),
        ], static fn($v) => $v !== null && $v !== [] && $v !== '');
        $messages = [['role' => 'system', 'content' => $system], ['role' => 'user', 'content' => json_encode($user, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]];
        try { [$provider, $modelId] = AgentRegistry::providerFor('task_planner'); }
        catch (Throwable $e) { return $empty + ['planner' => 'primary_dispatch_unavailable', 'plannerError' => 'dispatch_model_unavailable']; }
        $started = microtime(true);
        try {
            $plannerConfig = AgentRegistry::get('task_planner') ?? [];
            $options = ['model' => $modelId, 'temperature' => (float) ($plannerConfig['temperature'] ?? 0.1), 'cacheSessionId' => (string) ($conversationContext['cacheSessionId'] ?? LLMFactory::cacheSessionId($tenantId, $conversationId))];
            $attempts = AgentRegistry::structuredAttempts('task_planner');
            $retry = AgentRegistry::completeStructuredWithRetry('task_planner', $provider, $messages, $options, self::tagModelActivity($onActivity, 'planner'), $attempts, self::GRAPH_SCHEMA);
            $completion = $retry['completion'];
            if ($persistUsage) self::recordUsage($tenantId, $conversationId, $messageId, $completion, (int) round((microtime(true) - $started) * 1000));
            $normalized = AgentPlanValidator::normalizeModelOutput($retry['output'], $catalog, $maxTasks);
            $plan = $normalized['plan'];
            if ($normalized['changes']) self::activity($onActivity, ['stage' => 'plan_normalization', 'status' => 'completed', 'agentId' => 'task_planner', 'message' => 'Normalized task references and requested outputs against registered specialist contracts.', 'changes' => $normalized['changes']]);
            if ($continuationDepth > 0 && $completedSpecialists) {
                $before = count((array) ($plan['tasks'] ?? []));
                $plan['tasks'] = array_values(array_filter((array) ($plan['tasks'] ?? []), static fn($task) => !in_array((string) ($task['specialist'] ?? ''), $completedSpecialists, true)));
                if (count($plan['tasks']) !== $before) self::activity($onActivity, ['stage' => 'plan_normalization', 'status' => 'completed', 'agentId' => 'task_planner', 'message' => 'Removed repeated requests for specialists that already completed this turn.', 'completedSpecialists' => $completedSpecialists]);
            }
            if ($continuationDepth > 0) $plan = self::normalizeContinuationPlan($plan, (array) ($conversationContext['completedSpecialistResults'] ?? []), $completedSpecialists, $catalog, $knownProductIds, $onActivity);
            $completedResults = (array) ($conversationContext['completedSpecialistResults'] ?? []);
            $validation = AgentPlanValidator::validate($plan, $catalog, $maxTasks, $tenantId, $knownProductIds, $knownAttachmentIds, $completedResults);
            $writeTasksDropped = false;
            $normalizedPlan = AgentPlanValidator::dropIncompleteWrites($plan, $validation, $catalog);
            if ($normalizedPlan !== $plan) {
                $writeTasksDropped = count(array_filter((array) ($plan['tasks'] ?? []), static fn($task) => is_array($task) && ($catalog[(string) ($task['specialist'] ?? '')]['access'] ?? 'read') === 'write')) > count(array_filter((array) ($normalizedPlan['tasks'] ?? []), static fn($task) => is_array($task) && ($catalog[(string) ($task['specialist'] ?? '')]['access'] ?? 'read') === 'write'));
                $plan = $normalizedPlan;
                self::activity($onActivity, ['stage' => 'plan_normalization', 'status' => 'completed', 'agentId' => 'task_planner', 'message' => 'Removed write tasks missing required information so the responder can ask only for the necessary details.']);
                $validation = AgentPlanValidator::validate($plan, $catalog, $maxTasks, $tenantId, $knownProductIds, $knownAttachmentIds, $completedResults);
            }
            $repairCount = 0;
            $readOnlyRecovery = false;
            $recoveryErrors = [];
            if (!$validation['valid']) {
                $repairCount++;
                self::activity($onActivity, ['stage' => 'plan_validation', 'status' => 'repairing', 'agentId' => 'task_planner', 'message' => 'The task graph needs a structural repair.', 'errors' => $validation['errors']]);
                $repairMessages = $messages;
                $repairMessages[] = ['role' => 'assistant', 'content' => (string) ($completion['text'] ?? json_encode($retry['output'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES))];
                $repairMessages[] = ['role' => 'user', 'content' => "Validation failed. Fix only these errors and return the corrected JSON graph. Do not add write authorization or unrelated tasks to bypass an error.\n" . json_encode($validation['errors'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)];
                $repairStarted = microtime(true);
                $repaired = AgentRegistry::completeStructuredWithRetry('task_planner', $provider, $repairMessages, $options, self::tagModelActivity($onActivity, 'planner_repair'), $attempts, self::GRAPH_SCHEMA);
                $normalized = AgentPlanValidator::normalizeModelOutput($repaired['output'], $catalog, $maxTasks);
                $plan = $normalized['plan']; $completion = $repaired['completion'];
                if ($continuationDepth > 0 && $completedSpecialists) $plan['tasks'] = array_values(array_filter((array) ($plan['tasks'] ?? []), static fn($task) => !in_array((string) ($task['specialist'] ?? ''), $completedSpecialists, true)));
                if ($normalized['changes']) self::activity($onActivity, ['stage' => 'plan_normalization', 'status' => 'completed', 'agentId' => 'task_planner', 'message' => 'Normalized repaired task references and requested outputs against registered specialist contracts.', 'changes' => $normalized['changes']]);
                if ($persistUsage) self::recordUsage($tenantId, $conversationId, $messageId, $completion, (int) round((microtime(true) - $repairStarted) * 1000));
                if ($continuationDepth > 0) $plan = self::normalizeContinuationPlan($plan, $completedResults, $completedSpecialists, $catalog, $knownProductIds, $onActivity);
                $validation = AgentPlanValidator::validate($plan, $catalog, $maxTasks, $tenantId, $knownProductIds, $knownAttachmentIds, $completedResults);
                $normalizedPlan = AgentPlanValidator::dropIncompleteWrites($plan, $validation, $catalog);
                if ($normalizedPlan !== $plan) {
                    $writeTasksDropped = $writeTasksDropped || count(array_filter((array) ($plan['tasks'] ?? []), static fn($task) => is_array($task) && ($catalog[(string) ($task['specialist'] ?? '')]['access'] ?? 'read') === 'write')) > count(array_filter((array) ($normalizedPlan['tasks'] ?? []), static fn($task) => is_array($task) && ($catalog[(string) ($task['specialist'] ?? '')]['access'] ?? 'read') === 'write'));
                    $plan = $normalizedPlan;
                    $validation = AgentPlanValidator::validate($plan, $catalog, $maxTasks, $tenantId, $knownProductIds, $knownAttachmentIds, $completedResults);
                }
            }
            if (!$validation['valid']) {
                $recoveryErrors = $validation['errors'];
                $readOnlyPlan = self::readOnlyRecoveryPlan($plan, $catalog);
                if ($readOnlyPlan !== null) {
                    $readOnlyValidation = AgentPlanValidator::validate($readOnlyPlan, $catalog, $maxTasks, $tenantId, $knownProductIds, $knownAttachmentIds, $completedResults);
                    if ($readOnlyValidation['valid']) {
                        $plan = $readOnlyPlan;
                        $validation = $readOnlyValidation;
                        $readOnlyRecovery = true;
                        self::activity($onActivity, ['stage' => 'plan_validation', 'status' => 'recovered', 'agentId' => 'task_planner', 'message' => 'The repaired graph was invalid, so only its independent validated read capabilities will run; all write work was removed.', 'errors' => $recoveryErrors, 'taskCount' => count($plan['tasks'])]);
                    }
                }
                if (!$validation['valid']) {
                    self::activity($onActivity, ['stage' => 'plan_validation', 'status' => 'failed', 'agentId' => 'task_planner', 'message' => 'No valid read-only task set could be recovered from the repaired graph; nothing was dispatched. See the validation errors for the failed contracts.', 'errors' => $validation['errors']]);
                    $failed = $empty;
                    $failed['taskGraph'] = $plan;
                    return $failed + ['planner' => 'primary_dispatch_unavailable', 'plannerError' => 'invalid_task_graph', 'validationErrors' => $validation['errors'], 'repairAttempts' => $repairCount];
                }
            }
            $tasks = self::legacyTasks($plan, $text, $conversationContext);
            $specialists = array_values(array_unique(array_column($tasks, 'specialistId')));
            self::activity($onActivity, ['stage' => 'plan_validation', 'status' => 'completed', 'agentId' => 'task_planner', 'message' => 'Task graph passed structural, dependency, and capability validation.', 'taskCount' => count($plan['tasks']), 'repairAttempts' => $repairCount]);
            self::activity($onActivity, ['stage' => 'dispatch', 'status' => 'completed', 'agentId' => 'task_planner', 'modelId' => $completion['model'], 'provider' => $completion['provider'], 'specialists' => $specialists, 'output' => AgentTrace::redact($plan)]);
            return ['specialists' => $specialists, 'tasks' => $tasks, 'taskGraph' => $plan, 'planner' => 'task_planner', 'model' => $completion['model'], 'provider' => $completion['provider'], 'productIntent' => in_array('product_discovery', $specialists, true), 'repairAttempts' => $repairCount, 'validationErrors' => [], 'readOnlyRecovery' => $readOnlyRecovery, 'writeTasksDropped' => $writeTasksDropped, 'recoveryErrors' => $recoveryErrors];
        } catch (Throwable $e) {
            self::activity($onActivity, ['stage' => 'dispatch', 'status' => 'failed', 'agentId' => 'task_planner', 'modelId' => $modelId, 'message' => 'Task planning or repair could not complete; the failure detail is attached and no unvalidated work was dispatched.', 'error' => mb_substr($e->getMessage(), 0, 180)]);
            return $empty + ['planner' => 'primary_dispatch_unavailable', 'plannerError' => 'dispatch_failed'];
        }
    }

    /** Keep independent, validated read capabilities useful when a repaired graph is still invalid. */
    private static function readOnlyRecoveryPlan(array $plan, array $catalog): ?array
    {
        $tasks = (array) ($plan['tasks'] ?? []);
        if (!$tasks) return null;
        $hasWriteAuthorization = !empty($plan['response_requirements']['order_authorized']);
        $byId = [];
        foreach ($tasks as $task) if (is_array($task) && is_string($task['id'] ?? null)) $byId[$task['id']] = $task;
        $removed = [];
        foreach ($byId as $id => $task) {
            $access = $catalog[(string) ($task['specialist'] ?? '')]['access'] ?? 'write';
            if ($access !== 'read') $removed[$id] = true;
        }
        if (!$removed && !$hasWriteAuthorization) return null;
        do {
            $changed = false;
            foreach ($byId as $id => $task) {
                if (isset($removed[$id])) continue;
                foreach ((array) ($task['depends_on'] ?? []) as $dependency) if (is_string($dependency) && isset($removed[$dependency])) {
                    $removed[$id] = true;
                    $changed = true;
                    break;
                }
            }
        } while ($changed);
        $plan['tasks'] = array_values(array_filter($tasks, static fn($task) => is_array($task) && is_string($task['id'] ?? null) && !isset($removed[$task['id']])));
        if (!$plan['tasks']) return null;
        if (is_array($plan['response_requirements'] ?? null) && array_key_exists('order_authorized', $plan['response_requirements'])) $plan['response_requirements']['order_authorized'] = false;
        return $plan;
    }

    /** The primary agent arbitrates a specialist's information request using customer context. */
    public static function resolveSpecialistQuestion(string $tenantId, string $customerRequest, array $conversationContext, array $task, array $specialistResult, ?callable $onActivity = null): array
    {
        $schema = [
            'type' => 'object', 'properties' => [
                'action' => ['type' => 'string', 'enum' => ['retry_specialist', 'ask_customer', 'continue']],
                'revisedPrompt' => ['type' => ['string', 'null']],
                'customerQuestion' => ['type' => ['string', 'null']],
            ], 'required' => ['action', 'revisedPrompt', 'customerQuestion'],
        ];
        self::activity($onActivity, ['stage' => 'specialist_feedback', 'status' => 'started', 'agentId' => 'task_planner', 'modelRole' => 'planner', 'message' => 'Task Planner is checking whether conversation context can answer the specialist’s clarification.']);
        try { [$provider, $modelId] = AgentRegistry::providerFor('task_planner'); }
        catch (Throwable $e) { return ['action' => 'continue', 'revisedPrompt' => null, 'customerQuestion' => null, 'error' => 'planner_model_unavailable']; }
        $planner = AgentRegistry::get('task_planner') ?? [];
        $specialistId = (string) ($task['specialistId'] ?? '');
        $threshold = (float) (AgentRegistry::get($specialistId)['settings']['clarificationConfidenceThreshold'] ?? 0.15);
        $system = "You review a specialist's request for missing information. Inspect its tenant-scoped results and the supplied conversation context. If those results contain a reasonable match or answer, ask the specialist to retry using that evidence. Ask the customer only when an essential detail is absent, changes the correct answer, and specialist confidence is at or below " . $threshold . ". If the evidence answers the task, continue. Never invent business facts or write the customer-facing response. Return only the required JSON object.";
        $input = [
            'latestCustomerMessage' => mb_substr($customerRequest, 0, 16000),
            'conversationSummary' => mb_substr((string) ($conversationContext['summary'] ?? ''), 0, 700),
            'recentMessages' => array_slice((array) ($conversationContext['recentMessages'] ?? []), -5),
            'clarificationConfidenceThreshold' => $threshold,
            'taskPrompt' => (string) ($task['task'] ?? ''),
            'specialistResult' => $specialistResult,
        ];
        try {
            $retry = AgentRegistry::completeStructuredWithRetry('task_planner', $provider, [
                ['role' => 'system', 'content' => $system],
                ['role' => 'user', 'content' => json_encode($input, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)],
            ], ['model' => $modelId, 'temperature' => (float) ($planner['temperature'] ?? 0.1), 'cacheSessionId' => (string) ($conversationContext['cacheSessionId'] ?? '')], self::tagModelActivity($onActivity, 'specialist_feedback'), AgentRegistry::structuredAttempts('task_planner'), $schema);
            $decision = $retry['output'];
            if (!in_array($decision['action'] ?? '', ['retry_specialist', 'ask_customer', 'continue'], true)) throw new RuntimeException('Primary feedback action is invalid.');
            if ($decision['action'] === 'retry_specialist' && (!is_string($decision['revisedPrompt'] ?? null) || trim($decision['revisedPrompt']) === '')) throw new RuntimeException('Primary feedback retry needs a revised task prompt.');
            if ($decision['action'] === 'ask_customer' && (!is_string($decision['customerQuestion'] ?? null) || trim($decision['customerQuestion']) === '')) $decision['action'] = 'continue';
            self::activity($onActivity, ['stage' => 'specialist_feedback', 'status' => 'completed', 'agentId' => 'task_planner', 'modelId' => $modelId, 'modelRole' => 'planner', 'message' => 'Task Planner selected the next step for the specialist request.', 'output' => AgentTrace::redact($decision)]);
            return $decision;
        } catch (Throwable $e) {
            self::activity($onActivity, ['stage' => 'specialist_feedback', 'status' => 'failed', 'agentId' => 'task_planner', 'modelId' => $modelId, 'modelRole' => 'planner', 'message' => 'Task Planner could not resolve the specialist request; the customer question will be passed to the final reply.', 'error' => mb_substr($e->getMessage(), 0, 180)]);
            return ['action' => 'continue', 'revisedPrompt' => null, 'customerQuestion' => null];
        }
    }

    private static function legacyTasks(array $plan, string $text, array $context): array
    {
        $graph = $plan['tasks'];
        $legacy = [];
        foreach (AgentPlanValidator::readyBatches($graph) as $batch) foreach ($batch as $task) {
            $inputs = (array) ($task['inputs'] ?? []);
            if (isset($task['inputs_from_tasks'])) foreach ((array) $task['inputs_from_tasks'] as $key => $reference) {
                if (is_string($reference) && preg_match('/^([A-Za-z0-9_-]+)\.([A-Za-z0-9_.-]+)$/', $reference, $m)) $inputs[$key] = ['taskId' => $m[1], 'output' => $m[2]];
            }
            if ($task['specialist'] === 'product_facts') {
                if (empty($inputs['product_ids']) && empty($inputs['variant_ids']) && !empty($context['resolvedProductIds'])) $inputs['product_ids'] = array_slice(array_values(array_filter($context['resolvedProductIds'], 'is_string')), 0, (int) (AgentRegistry::get('product_facts')['settings']['maxProducts'] ?? 5));
                $inputs['requested_fields'] = array_values(array_unique(array_merge((array) ($inputs['requested_fields'] ?? []), ['description', 'image_description'])));
            }
            $query = (string) ($inputs['query'] ?? $text);
            $legacy[] = ['taskId' => $task['id'], 'specialistId' => $task['specialist'], 'task' => mb_substr((string) $task['objective'], 0, 500), 'input' => self::legacyInput($task['specialist'], $inputs, $query), 'context' => '', 'dependsOn' => array_values((array) ($task['depends_on'] ?? [])), 'requiredOutputs' => array_values((array) ($task['required_outputs'] ?? []))];
        }
        return $legacy;
    }

    /** Carry verified results across planner cycles after completed tasks are pruned. */
    private static function normalizeContinuationPlan(array $plan, array $completedResults, array $completedSpecialists, array $catalog, array $knownProductIds, ?callable $onActivity): array
    {
        $resultsByTask = []; $resultsBySpecialist = [];
        foreach ($completedResults as $result) {
            if (!is_array($result)) continue;
            $output = (array) ($result['output'] ?? []);
            if (!in_array((string) ($output['status'] ?? ''), ['completed', 'no_results'], true)) continue;
            $specialist = (string) ($result['agentId'] ?? $output['specialist'] ?? '');
            $taskId = (string) ($output['task_id'] ?? '');
            $entry = ['specialist' => $specialist, 'data' => (array) ($output['data'] ?? [])];
            if ($taskId !== '') $resultsByTask[$taskId] = $entry;
            if ($specialist !== '') $resultsBySpecialist[$specialist] = $entry;
        }
        $verifiedProductIds = array_values(array_unique(array_filter($knownProductIds, static fn($id) => is_string($id) && trim($id) !== '')));
        $discoveryData = (array) ($resultsBySpecialist['product_discovery']['data'] ?? []);
        foreach ((array) ($discoveryData['product_ids'] ?? []) as $productId) if (is_string($productId) && trim($productId) !== '') $verifiedProductIds[] = trim($productId);
        foreach (array_merge((array) ($discoveryData['matches'] ?? []), (array) ($discoveryData['products'] ?? [])) as $match) {
            $productId = is_array($match) ? ($match['productId'] ?? $match['product_id'] ?? $match['id'] ?? null) : null;
            if (is_string($productId) && trim($productId) !== '') $verifiedProductIds[] = trim($productId);
        }
        $verifiedProductIds = array_values(array_unique($verifiedProductIds));
        $retained = [];
        foreach ((array) ($plan['tasks'] ?? []) as $task) if (is_array($task) && is_string($task['id'] ?? null)) $retained[$task['id']] = $task;
        $changes = [];
        foreach ($retained as $id => &$task) {
            $specialist = (string) ($task['specialist'] ?? '');
            $inputs = is_array($task['inputs'] ?? null) ? $task['inputs'] : [];
            $from = is_array($task['inputs_from_tasks'] ?? null) ? $task['inputs_from_tasks'] : [];
            foreach ($from as $input => $reference) {
                if (!is_string($reference) || !preg_match('/^([A-Za-z0-9_-]+)\.([A-Za-z0-9_-]+)$/', $reference, $m)) continue;
                if (isset($retained[$m[1]])) continue;
                $source = $resultsByTask[$m[1]] ?? $resultsBySpecialist[$m[1]] ?? null;
                if (!$source) continue;
                $field = $m[2];
                if (!array_key_exists($field, $source['data'])) continue;
                $inputs[$input] = $source['data'][$field]; unset($from[$input]);
                $changes[] = ['task_id' => $id, 'code' => 'MATERIALIZED_COMPLETED_OUTPUT', 'field' => $input, 'source' => $m[1] . '.' . $field];
            }
            if ($specialist === 'order_handling' && empty($inputs['customer_id'])) {
                $customer = $resultsBySpecialist['customer_management'] ?? null;
                if (is_string($customer['data']['customer_id'] ?? null) && $customer['data']['customer_id'] !== '') {
                    $inputs['customer_id'] = $customer['data']['customer_id'];
                    $changes[] = ['task_id' => $id, 'code' => 'MATERIALIZED_COMPLETED_CUSTOMER_ID', 'field' => 'customer_id'];
                }
            }
            if (in_array($specialist, ['product_facts', 'order_handling'], true)
                && empty($inputs['product_ids']) && count($verifiedProductIds) === 1
                && in_array('product_ids', (array) ($catalog[$specialist]['requiredInputs'] ?? [])) === false
                && in_array('product_ids', array_merge((array) ($catalog[$specialist]['requiredInputs'] ?? []), (array) ($catalog[$specialist]['optionalInputs'] ?? [])), true)) {
                $inputs['product_ids'] = $verifiedProductIds;
                $changes[] = ['task_id' => $id, 'code' => 'MATERIALIZED_UNAMBIGUOUS_COMPLETED_PRODUCT_ID', 'field' => 'product_ids'];
            }
            $deps = [];
            foreach ((array) ($task['depends_on'] ?? []) as $dep) {
                if (isset($retained[$dep])) { $deps[] = $dep; continue; }
                if (isset($resultsByTask[$dep]) || isset($resultsBySpecialist[$dep]) || in_array($dep, $completedSpecialists, true)) {
                    $changes[] = ['task_id' => $id, 'code' => 'REMOVED_COMPLETED_DEPENDENCY', 'dependency' => $dep];
                    continue;
                }
                $deps[] = $dep;
            }
            $task['inputs'] = $inputs; $task['inputs_from_tasks'] = $from; $task['depends_on'] = array_values(array_unique($deps));
        }
        unset($task);
        $plan['tasks'] = array_values($retained);
        if ($changes) self::activity($onActivity, ['stage' => 'plan_normalization', 'status' => 'completed', 'agentId' => 'task_planner', 'message' => 'Resolved continuation inputs from verified completed specialist results.', 'changes' => $changes]);
        return $plan;
    }

    private static function legacyInput(string $specialist, array $inputs, string $query): array
    {
        $preserveReference = static fn($value) => is_array($value) && isset($value['taskId'], $value['output']) ? $value : null;
        return match ($specialist) {
            'product_discovery', 'business_knowledge' => ['query' => $preserveReference($inputs['query'] ?? null) ?? mb_substr(trim((string) ($inputs['query'] ?? $query)), 0, 300)],
            'delivery' => array_filter(['location' => $preserveReference($inputs['location'] ?? null) ?? mb_substr(trim((string) ($inputs['location'] ?? '')), 0, 120), 'orderContext' => $preserveReference($inputs['order_context'] ?? null) ?? (is_array($inputs['order_context'] ?? null) ? $inputs['order_context'] : null)], static fn($value) => $value !== null && $value !== ''),
            'product_facts' => ['productIds' => array_slice(array_values(array_filter((array) ($inputs['product_ids'] ?? []), 'is_string')), 0, (int) (AgentRegistry::get('product_facts')['settings']['maxProducts'] ?? 5)), 'requestedFields' => array_values(array_filter((array) ($inputs['requested_fields'] ?? []), 'is_string'))],
            'customer_orders' => array_filter(['phone' => isset($inputs['phone']) && is_string($inputs['phone']) ? mb_substr(trim($inputs['phone']), 0, 32) : null], static fn($value) => $value !== null && $value !== ''),
            'attachment_understanding' => ['attachmentIds' => array_slice(array_values(array_filter((array) ($inputs['attachment_ids'] ?? []), 'is_string')), 0, (int) (AgentRegistry::get('attachment_understanding')['settings']['maxAttachments'] ?? 10))],
            'customer_management', 'order_handling' => array_filter($inputs, static fn($value) => $value !== null),
            default => [],
        };
    }

    private static function tagModelActivity(?callable $callback, string $role): ?callable
    {
        if ($callback === null) return null;
        return static function (array $event) use ($callback, $role): void {
            $event['modelRole'] = $role;
            $callback($event);
        };
    }

    private static function activity(?callable $callback, array $event): void { if ($callback) $callback($event + ['type' => 'activity', 'at' => gmdate('c')]); }

    private static function compactPlannerValue(mixed $value, int $depth = 0): mixed
    {
        if (is_string($value)) return mb_substr($value, 0, 900);
        if (!is_array($value) || $depth >= 5) return $value;
        $items = array_is_list($value) ? array_slice($value, 0, 8) : array_slice($value, 0, 24, true);
        foreach ($items as $key => $item) $items[$key] = self::compactPlannerValue($item, $depth + 1);
        return $items;
    }

    private static function recordUsage(string $tenantId, string $conversationId, string $messageId, array $completion, int $latencyMs): void
    {
        Database::insert('usage_logs', ['id' => Util::id('use'), 'tenant_id' => $tenantId, 'conversation_id' => $conversationId, 'message_id' => $messageId, 'model_id' => $completion['model'], 'provider' => $completion['provider'], 'input_tokens' => (int) $completion['inputTokens'], 'output_tokens' => (int) $completion['outputTokens'], 'cost_usd' => round(LLMFactory::costUsd($completion['model'], (int) $completion['inputTokens'], (int) $completion['outputTokens']), 6), 'cost_tenant' => 0, 'latency_ms' => $latencyMs]);
    }
}
