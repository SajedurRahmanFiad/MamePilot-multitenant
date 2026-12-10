<?php
declare(strict_types=1);

/** Deterministic structural and capability validation for model-authored task graphs. */
final class AgentPlanValidator
{
    /** Normalize common schema-shaped model mistakes using only registered contracts. */
    public static function normalizeModelOutput(array $plan, array $catalog, int $maxTasks = 6): array
    {
        $changes = [];
        if (array_key_exists('missing_info', $plan) || array_key_exists('handover', $plan)) {
            $compactTasks = is_array($plan['tasks'] ?? null) ? $plan['tasks'] : [];
            $mappedTasks = [];
            $taskWriteAuthorization = [];
            $authorizedOrder = false;
            foreach ($compactTasks as $task) {
                if (!is_array($task)) continue;
                $id = (string) ($task['id'] ?? '');
                $specialist = (string) ($task['specialist'] ?? '');
                $inputs = is_array($task['inputs'] ?? null) ? $task['inputs'] : [];
                $bindings = [];
                $resolve = static function (mixed $value) use (&$resolve, &$bindings): mixed {
                    if (is_string($value) && preg_match('/^\$([A-Za-z0-9_-]+)\.([A-Za-z0-9_-]+)$/', trim($value), $match)) {
                        $key = 'input_' . count($bindings);
                        $bindings[$key] = $match[1] . '.' . $match[2];
                        return ['__task_output_binding' => $key];
                    }
                    if (!is_array($value)) return $value;
                    foreach ($value as $key => $item) $value[$key] = $resolve($item);
                    return $value;
                };
                $inputs = $resolve($inputs);
                $restore = static function (mixed $value) use (&$restore, &$bindings): mixed {
                    if (!is_array($value)) return $value;
                    if (isset($value['__task_output_binding']) && is_string($value['__task_output_binding'])) {
                        $reference = $bindings[$value['__task_output_binding']] ?? '';
                        return $reference !== '' ? ['__binding_reference' => $reference] : null;
                    }
                    foreach ($value as $key => $item) $value[$key] = $restore($item);
                    return $value;
                };
                $inputs = $restore($inputs);
                $extract = static function (mixed $value) use (&$extract, &$bindings, &$taskBindings): mixed {
                    if (!is_array($value)) return $value;
                    if (isset($value['__binding_reference']) && is_string($value['__binding_reference'])) {
                        $taskBindings[] = $value['__binding_reference'];
                        return null;
                    }
                    foreach ($value as $key => $item) {
                        if (is_array($item) && isset($item['__binding_reference'])) {
                            $reference = (string) $item['__binding_reference'];
                            $parts = explode('.', $reference, 2);
                            $bindings[$key] = $reference;
                            $taskBindings[] = $reference;
                            unset($value[$key]);
                        } else $value[$key] = $extract($item);
                    }
                    return $value;
                };
                $taskBindings = [];
                $inputs = $extract($inputs);
                $after = array_values(array_unique(array_filter((array) ($task['after'] ?? []), static fn($v) => is_string($v) && $v !== $id)));
                foreach ($taskBindings as $reference) if (preg_match('/^([A-Za-z0-9_-]+)\./', $reference, $match) && $match[1] !== $id) $after[] = $match[1];
                $after = array_values(array_unique($after));
                $writeAuthorized = ($catalog[$specialist]['access'] ?? 'read') === 'write' && ($task['write_authorized'] ?? false) === true;
                if (($task['write_authorized'] ?? false) && ($catalog[$specialist]['access'] ?? 'read') !== 'write') $changes[] = ['task_id' => $id, 'code' => 'REMOVED_WRITE_AUTHORIZATION_FROM_READ_TASK'];
                if ($specialist === 'order_handling' && $writeAuthorized) $authorizedOrder = true;
                $taskWriteAuthorization[$id] = $writeAuthorized;
                $mappedTasks[] = [
                    'id' => $id, 'specialist' => $specialist, 'objective' => (string) ($task['goal'] ?? ''),
                    'depends_on' => $after, 'inputs' => $inputs, 'inputs_from_tasks' => $bindings,
                    'required_outputs' => array_values((array) ($catalog[$specialist]['outputs'] ?? [])),
                ];
            }
            $keptIds = array_fill_keys(array_column(array_slice($mappedTasks, 0, max(1, $maxTasks)), 'id'), true);
            $droppedCount = count($mappedTasks) - count($keptIds);
            if ($droppedCount > 0) $changes[] = ['code' => 'CLAMPED_TASK_LIMIT', 'dropped' => $droppedCount];
            $dropped = [];
            $unauthorizedWriteIds = [];
            foreach ($mappedTasks as $task) {
                if (!isset($keptIds[$task['id']])) $dropped[$task['id']] = true;
                elseif (($catalog[$task['specialist']]['access'] ?? 'read') === 'write' && empty($taskWriteAuthorization[$task['id']])) {
                    $dropped[$task['id']] = true;
                    $unauthorizedWriteIds[] = $task['id'];
                }
            }
            do {
                $changed = false;
                foreach ($mappedTasks as $task) {
                    if (isset($dropped[$task['id']])) continue;
                    foreach ((array) $task['depends_on'] as $dependency) if (isset($dropped[$dependency])) {
                        $dropped[$task['id']] = true;
                        $changed = true;
                        break;
                    }
                }
            } while ($changed);
            if ($dropped) {
                $mappedTasks = array_values(array_filter($mappedTasks, static fn($task) => !isset($dropped[$task['id']])));
                $changes[] = ['code' => 'DROPPED_TASKS_AND_DEPENDANTS', 'task_ids' => array_keys($dropped)];
            }
            $missingInfo = array_values(array_filter((array) ($plan['missing_info'] ?? []), 'is_string'));
            if ($unauthorizedWriteIds) $missingInfo[] = 'A proposed write was omitted because it was not authorized for this turn; do not claim that it occurred.';
            $authorizedOrder = false;
            foreach ($mappedTasks as $task) if ($task['specialist'] === 'order_handling' && !empty($taskWriteAuthorization[$task['id']])) $authorizedOrder = true;
            $plan = [
                'intents' => [],
                'requirements' => ['hard' => [], 'preferences' => [], 'unknown' => array_values(array_unique($missingInfo))],
                'tasks' => $mappedTasks,
                'response_requirements' => ['needs_customer_reply' => true, 'needs_human_handover' => !empty($plan['handover']), 'order_authorized' => $authorizedOrder],
            ];
            $changes[] = ['code' => 'COMPACT_PLAN_MAPPED_TO_EXECUTION_GRAPH'];
        }
        $tasks = is_array($plan['tasks'] ?? null) ? $plan['tasks'] : [];
        $byId = [];
        $bySpecialist = [];
        foreach ($tasks as $task) if (is_array($task) && is_string($task['id'] ?? null)) {
            $byId[$task['id']] = $task;
            if (is_string($task['specialist'] ?? null)) $bySpecialist[$task['specialist']][] = $task['id'];
        }
        $snake = static fn(string $value): string => strtolower((string) preg_replace('/([a-z0-9])([A-Z])/', '$1_$2', $value));

        foreach ($tasks as $index => &$task) {
            if (!is_array($task)) continue;
            $specialist = (string) ($task['specialist'] ?? '');
            if (is_array($task['depends_on'] ?? null)) {
                foreach ($task['depends_on'] as &$dependency) {
                    if (is_string($dependency) && !isset($byId[$dependency]) && count($bySpecialist[$dependency] ?? []) === 1) {
                        $dependency = $bySpecialist[$dependency][0];
                        $changes[] = ['task_id' => $task['id'] ?? null, 'code' => 'NORMALIZED_SPECIALIST_DEPENDENCY', 'dependency' => $dependency];
                    }
                }
                unset($dependency);
            }
            $contract = $catalog[$specialist] ?? [];
            $allowedInputs = array_values(array_unique(array_merge((array) ($contract['requiredInputs'] ?? []), (array) ($contract['optionalInputs'] ?? []))));
            $inputs = is_array($task['inputs'] ?? null) ? $task['inputs'] : [];
            foreach (array_keys($inputs) as $key) {
                $canonical = $snake((string) $key);
                if ($canonical !== $key && in_array($canonical, $allowedInputs, true) && !array_key_exists($canonical, $inputs)) {
                    $inputs[$canonical] = $inputs[$key]; unset($inputs[$key]);
                    $changes[] = ['task_id' => $task['id'] ?? null, 'code' => 'NORMALIZED_INPUT_NAME', 'field' => $key, 'to' => $canonical];
                }
            }
            if ($specialist === 'order_handling' && is_string($inputs['product_id'] ?? null) && !isset($inputs['product_ids'])) {
                $inputs['product_ids'] = [$inputs['product_id']]; unset($inputs['product_id']);
                $changes[] = ['task_id' => $task['id'] ?? null, 'code' => 'NORMALIZED_PRODUCT_ID', 'field' => 'product_id', 'to' => 'product_ids'];
            }
            $referenceInput = static function (string $target, mixed $reference) use ($byId, $bySpecialist, $catalog, $contract, $allowedInputs, $snake): array {
                if (is_array($reference) && array_is_list($reference) && count($reference) === 1) $reference = $reference[0];
                if (is_string($reference) && preg_match('/^([A-Za-z0-9_-]+)\.([A-Za-z0-9_-]+)(?:\[[^\]]+\]|\.[A-Za-z0-9_-]+)*$/', $reference, $match)) {
                    $sourceId = $match[1];
                    if (!isset($byId[$sourceId]) && count($bySpecialist[$sourceId] ?? []) === 1) $sourceId = $bySpecialist[$sourceId][0];
                    $source = $byId[$sourceId] ?? null;
                    $sourceSpecialist = (string) ($source['specialist'] ?? '');
                    $sourceContract = $catalog[$sourceSpecialist] ?? [];
                    $output = $snake($match[2]);
                    $binding = ($contract['upstreamInputBindings'][$sourceSpecialist . ':' . $output] ?? null);
                    if (is_string($binding) && in_array($binding, $allowedInputs, true)) {
                        $sourceType = $sourceContract['outputTypes'][$output] ?? null;
                        $bindingType = $contract['inputTypes'][$binding] ?? null;
                        if (self::typesCompatible($sourceType, $bindingType)) return [$binding, $sourceId . '.' . $output];
                    }
                }
                return [$target, $reference];
            };
            $from = is_array($task['inputs_from_tasks'] ?? null) ? $task['inputs_from_tasks'] : [];
            $canonicalFrom = [];
            foreach ($from as $key => $reference) {
                $key = (string) $key;
                if (is_string($reference) && preg_match('/^([A-Za-z0-9_-]+):([A-Za-z0-9_-]+)$/', trim($reference), $colonMatch)) {
                    $sourceId = $colonMatch[1];
                    if (!isset($byId[$sourceId]) && count($bySpecialist[$sourceId] ?? []) === 1) $sourceId = $bySpecialist[$sourceId][0];
                    $sourceSpecialist = (string) ($byId[$sourceId]['specialist'] ?? '');
                    $sourceContract = $catalog[$sourceSpecialist] ?? [];
                    $output = $snake($colonMatch[2]);
                    if (isset($byId[$sourceId]) && in_array($output, (array) ($sourceContract['outputs'] ?? []), true)) {
                        $reference = $sourceId . '.' . $output;
                        $changes[] = ['task_id' => $task['id'] ?? null, 'code' => 'NORMALIZED_COLON_OUTPUT_REFERENCE', 'field' => $key, 'to' => $reference];
                    }
                }
                if (is_string($reference) && preg_match('/^([A-Za-z0-9_-]+)\.(?:declared_output|output_field|output|field)$/i', trim($reference), $placeholderMatch)) {
                    $sourceId = $placeholderMatch[1];
                    $sourceSpecialist = (string) ($byId[$sourceId]['specialist'] ?? '');
                    $sourceContract = $catalog[$sourceSpecialist] ?? [];
                    $destination = $snake($key);
                    $candidates = [];
                    foreach ((array) ($sourceContract['outputs'] ?? []) as $output) {
                        $binding = $contract['upstreamInputBindings'][$sourceSpecialist . ':' . $output] ?? null;
                        $boundInput = is_string($binding) ? $binding : $snake((string) $output);
                        if ($boundInput === $destination && in_array($destination, $allowedInputs, true) && self::typesCompatible($sourceContract['outputTypes'][$output] ?? null, $contract['inputTypes'][$destination] ?? null)) $candidates[] = $output;
                    }
                    if (count($candidates) === 1) $reference = $sourceId . '.' . $candidates[0];
                }
                // Some model responses copy the schema's generic output placeholder.
                // Resolve it only when the declared upstream specialist exposes one
                // unambiguous, type-compatible output for this registered input.
                if (is_string($reference) && isset($byId[$key]) && preg_match('/^(?:declared_output|output_field|output|field)$/i', trim($reference))) {
                    $sourceSpecialist = (string) ($byId[$key]['specialist'] ?? '');
                    $sourceContract = $catalog[$sourceSpecialist] ?? [];
                    $candidates = [];
                    foreach ((array) ($sourceContract['outputs'] ?? []) as $output) {
                        $binding = $contract['upstreamInputBindings'][$sourceSpecialist . ':' . $output] ?? null;
                        $destination = is_string($binding) ? $binding : $snake((string) $output);
                        if ($destination === $snake($key) && in_array($destination, $allowedInputs, true) && self::typesCompatible($sourceContract['outputTypes'][$output] ?? null, $contract['inputTypes'][$destination] ?? null)) $candidates[] = $output;
                    }
                    if (count($candidates) === 1) $reference = $key . '.' . $candidates[0];
                }
                $sourceKey = $key;
                if (!isset($byId[$sourceKey]) && count($bySpecialist[$sourceKey] ?? []) === 1) $sourceKey = $bySpecialist[$sourceKey][0];
                if (isset($byId[$sourceKey]) && is_string($reference)) {
                    $output = preg_match('/^([A-Za-z0-9_-]+)(?:\[[^\]]+\]|\.[A-Za-z0-9_-]+)*$/', $reference, $outputMatch) ? $snake($outputMatch[1]) : $snake($reference);
                    $sourceSpecialist = (string) ($byId[$sourceKey]['specialist'] ?? '');
                    $sourceContract = $catalog[$sourceSpecialist] ?? [];
                    $binding = $contract['upstreamInputBindings'][$sourceSpecialist . ':' . $output] ?? null;
                    $target = is_string($binding) && in_array($binding, $allowedInputs, true) ? $binding : $output;
                    if (in_array($output, (array) ($sourceContract['outputs'] ?? []), true) && in_array($target, $allowedInputs, true) && self::typesCompatible($sourceContract['outputTypes'][$output] ?? null, $contract['inputTypes'][$target] ?? null)) {
                        $canonicalFrom[$target] = $sourceKey . '.' . $output;
                        $changes[] = ['task_id' => $task['id'] ?? null, 'code' => 'NORMALIZED_OUTPUT_REFERENCE', 'field' => $key, 'to' => $target];
                        continue;
                    }
                }
                $target = $snake($key);
                [$destination, $canonicalReference] = $referenceInput($target, $reference);
                $canonicalFrom[$destination] = $canonicalReference;
                if ($destination !== $key) $changes[] = ['task_id' => $task['id'] ?? null, 'code' => 'NORMALIZED_REFERENCE_INPUT', 'field' => $key, 'to' => $destination];
            }
            foreach ($inputs as $key => $value) {
                $referenceValue = is_string($value) ? $value : (is_array($value) && array_is_list($value) && count($value) === 1 && is_string($value[0]) ? $value[0] : null);
                if (!is_string($referenceValue) || !preg_match('/^\{\{\s*([A-Za-z0-9_-]+)\.([A-Za-z0-9_-]+)(?:\[[^\]]+\]|\.[A-Za-z0-9_-]+)*\s*\}\}$/', $referenceValue, $match)) continue;
                $source = $byId[$match[1]] ?? null;
                $sourceContract = $catalog[(string) ($source['specialist'] ?? '')] ?? [];
                $output = $snake($match[2]); $target = $snake((string) $key);
                if (!$source || !in_array($output, (array) ($sourceContract['outputs'] ?? []), true)) continue;
                [$target, $canonicalReference] = $referenceInput($target, $match[1] . '.' . $output);
                if (!in_array($target, $allowedInputs, true) || !self::typesCompatible($sourceContract['outputTypes'][$output] ?? null, $contract['inputTypes'][$target] ?? null)) continue;
                if (!isset($canonicalFrom[$target])) $canonicalFrom[$target] = $canonicalReference;
                unset($inputs[$key]);
                $changes[] = ['task_id' => $task['id'] ?? null, 'code' => 'NORMALIZED_TEMPLATE_REFERENCE', 'field' => $target, 'to' => $match[1] . '.' . $output];
            }
            $queryType = $contract['inputTypes']['query'] ?? null;
            $queryAcceptsString = $queryType === 'string' || (is_array($queryType) && in_array('string', $queryType, true));
            $taskObjective = trim((string) ($task['objective'] ?? ''));
            if ($queryAcceptsString
                && in_array('query', (array) ($contract['requiredInputs'] ?? []), true)
                && !array_key_exists('query', $inputs)
                && !array_key_exists('query', $canonicalFrom)
                && $taskObjective !== '') {
                $inputs['query'] = mb_substr($taskObjective, 0, 500);
                $changes[] = ['task_id' => $task['id'] ?? null, 'code' => 'DERIVED_REQUIRED_QUERY_FROM_TASK_OBJECTIVE'];
            }
            if ($specialist === 'product_facts' && (!is_array($inputs['requested_fields'] ?? null) || $inputs['requested_fields'] === []) && (array) ($contract['fieldOptions'] ?? []) !== []) {
                $inputs['requested_fields'] = array_values((array) $contract['fieldOptions']);
                $changes[] = ['task_id' => $task['id'] ?? null, 'code' => 'DEFAULTED_REQUESTED_FIELDS_FROM_REGISTERED_CONTRACT'];
            }
            $declaredOutputs = array_values((array) ($contract['outputs'] ?? []));
            $requestedOutputs = array_values(array_filter((array) ($task['required_outputs'] ?? []), 'is_string'));
            $validOutputs = array_values(array_intersect(array_map($snake, $requestedOutputs), $declaredOutputs));
            if ($requestedOutputs !== [] && $validOutputs === [] && $declaredOutputs !== []) {
                $validOutputs = $declaredOutputs;
                $changes[] = ['task_id' => $task['id'] ?? null, 'code' => 'USED_DECLARED_OUTPUT_CONTRACT', 'fields' => $validOutputs];
            } elseif ($validOutputs !== $requestedOutputs) {
                $changes[] = ['task_id' => $task['id'] ?? null, 'code' => 'FILTERED_UNDECLARED_OUTPUTS', 'fields' => $validOutputs];
            }
            $task['inputs'] = $inputs;
            $task['inputs_from_tasks'] = $canonicalFrom;
            $task['required_outputs'] = $validOutputs;
            $dependencies = array_values(array_filter((array) ($task['depends_on'] ?? []), 'is_string'));
            foreach ($canonicalFrom as $reference) {
                if (!is_string($reference) || !preg_match('/^([A-Za-z0-9_-]+)\.[A-Za-z0-9_-]+$/', $reference, $match)) continue;
                if (isset($byId[$match[1]]) && $match[1] !== ($task['id'] ?? null) && !in_array($match[1], $dependencies, true)) {
                    $dependencies[] = $match[1];
                    $changes[] = ['task_id' => $task['id'] ?? null, 'code' => 'ADDED_OUTPUT_DEPENDENCY', 'dependency' => $match[1]];
                }
            }
            $task['depends_on'] = array_values(array_unique($dependencies));
            $tasks[$index] = $task;
        }
        unset($task);
        $orderTaskIds = [];
        foreach ($tasks as $task) if (($task['specialist'] ?? '') === 'customer_orders' && is_string($task['id'] ?? null)) $orderTaskIds[] = $task['id'];
        // Delivery can only map an order-specific ETA to a location after the
        // tenant-scoped order lookup completes. Add that data edge when the
        // planner selected both capabilities but supplied no location itself.
        if (count($orderTaskIds) === 1) foreach ($tasks as &$task) {
            if (($task['specialist'] ?? '') !== 'delivery') continue;
            $inputs = (array) ($task['inputs'] ?? []);
            $bindings = (array) ($task['inputs_from_tasks'] ?? []);
            $hasLocation = is_string($inputs['location'] ?? null) && trim($inputs['location']) !== '';
            if ($hasLocation || array_key_exists('location', $bindings)) continue;
            $orderTaskId = $orderTaskIds[0];
            $task['inputs_from_tasks'] = $bindings + ['order_context' => $orderTaskId . '.orders'];
            $task['depends_on'] = array_values(array_unique(array_merge((array) ($task['depends_on'] ?? []), [$orderTaskId])));
            $changes[] = ['task_id' => $task['id'] ?? null, 'code' => 'BOUND_DELIVERY_TO_ORDER_CONTEXT', 'source_task' => $orderTaskId, 'field' => 'order_context'];
        }
        unset($task);
        $plan['tasks'] = $tasks;
        return ['plan' => $plan, 'changes' => $changes];
    }

    public static function validate(array $plan, array $catalog, int $maxTasks = 6, ?string $tenantId = null, array $knownProductIds = [], array $knownAttachmentIds = [], array $completedSpecialistResults = []): array
    {
        $errors = [];
        foreach (array_diff(array_keys($plan), ['intents', 'requirements', 'tasks', 'response_requirements']) as $extra) $errors[] = ['task_id' => null, 'code' => 'UNDECLARED_PLAN_FIELD', 'message' => "Plan contains undeclared field {$extra}."];
        foreach (['intents', 'requirements', 'tasks', 'response_requirements'] as $key) {
            if (!array_key_exists($key, $plan)) $errors[] = ['task_id' => null, 'code' => 'MISSING_FIELD', 'message' => "Plan is missing {$key}."];
        }
        if (!is_array($plan['intents'] ?? null) || !array_is_list($plan['intents'])) $errors[] = ['task_id' => null, 'code' => 'INVALID_INTENTS', 'message' => 'intents must be an array.'];
        elseif (array_filter($plan['intents'], static fn($v) => !is_string($v)) !== []) $errors[] = ['task_id' => null, 'code' => 'INVALID_INTENT', 'message' => 'Every intent must be a string.'];
        if (!is_array($plan['requirements'] ?? null) || ($plan['requirements'] !== [] && array_is_list($plan['requirements']))) $errors[] = ['task_id' => null, 'code' => 'INVALID_REQUIREMENTS', 'message' => 'requirements must be an object.'];
        if (!is_array($plan['response_requirements'] ?? null) || ($plan['response_requirements'] !== [] && array_is_list($plan['response_requirements']))) $errors[] = ['task_id' => null, 'code' => 'INVALID_RESPONSE_REQUIREMENTS', 'message' => 'response_requirements must be an object.'];
        $requirements = is_array($plan['requirements'] ?? null) ? $plan['requirements'] : [];
        $responseRequirements = is_array($plan['response_requirements'] ?? null) ? $plan['response_requirements'] : [];
        $completedCustomerId = null;
        foreach ($completedSpecialistResults as $completedResult) {
            if (!is_array($completedResult) || ($completedResult['agentId'] ?? '') !== 'customer_management') continue;
            $output = (array) ($completedResult['output'] ?? []);
            $id = $output['data']['customer_id'] ?? null;
            if (($output['status'] ?? '') === 'completed' && is_string($id) && trim($id) !== '') { $completedCustomerId = $id; break; }
        }
        foreach (['hard', 'preferences'] as $field) {
            if (!array_key_exists($field, $requirements)) $errors[] = ['task_id' => null, 'code' => 'MISSING_REQUIREMENT_GROUP', 'message' => "requirements.{$field} is required."];
            elseif (!is_array($requirements[$field]) || ($requirements[$field] !== [] && array_is_list($requirements[$field]))) $errors[] = ['task_id' => null, 'code' => 'INVALID_REQUIREMENT_GROUP', 'message' => "requirements.{$field} must be an object."];
        }
        if (!array_key_exists('unknown', $requirements) || !is_array($requirements['unknown']) || !array_is_list($requirements['unknown']) || array_filter($requirements['unknown'] ?? [], static fn($v) => !is_string($v)) !== []) $errors[] = ['task_id' => null, 'code' => 'INVALID_UNKNOWN_REQUIREMENTS', 'message' => 'requirements.unknown must be an array of strings.'];
        foreach (['needs_customer_reply', 'needs_human_handover', 'order_authorized'] as $field) if (!array_key_exists($field, $responseRequirements) || !is_bool($responseRequirements[$field])) $errors[] = ['task_id' => null, 'code' => 'INVALID_RESPONSE_REQUIREMENT', 'message' => "response_requirements.{$field} must be boolean."];
        $tasks = $plan['tasks'] ?? null;
        if (!is_array($tasks) || !array_is_list($tasks)) return ['valid' => false, 'errors' => array_merge($errors, [['task_id' => null, 'code' => 'INVALID_TASKS', 'message' => 'tasks must be an array.']])];
        if (count($tasks) > $maxTasks) $errors[] = ['task_id' => null, 'code' => 'TASK_LIMIT_EXCEEDED', 'message' => "Plan exceeds the {$maxTasks} task limit."];
        $byId = [];
        foreach ($tasks as $task) {
            if (!is_array($task) || !is_string($task['id'] ?? null) || trim($task['id']) === '') {
                $errors[] = ['task_id' => null, 'code' => 'INVALID_TASK_ID', 'message' => 'Every task must have a non-empty string id.'];
                continue;
            }
            $id = $task['id'];
            if (!preg_match('/^[A-Za-z0-9_-]{1,64}$/', $id)) $errors[] = ['task_id' => $id, 'code' => 'INVALID_TASK_ID', 'message' => 'Task IDs may contain only letters, numbers, underscores, and hyphens.'];
            foreach (array_diff(array_keys($task), ['id', 'specialist', 'objective', 'depends_on', 'inputs', 'inputs_from_tasks', 'required_outputs']) as $extra) $errors[] = ['task_id' => $id, 'code' => 'UNDECLARED_TASK_FIELD', 'message' => "Task contains undeclared field {$extra}."];
            if (isset($byId[$id])) $errors[] = ['task_id' => $id, 'code' => 'DUPLICATE_TASK_ID', 'message' => 'Task IDs must be unique.'];
            $byId[$id] = $task;
        }
        foreach ($byId as $id => $task) {
            $specialist = $task['specialist'] ?? null;
            if (!is_string($specialist) || !isset($catalog[$specialist])) {
                $errors[] = ['task_id' => $id, 'code' => 'UNKNOWN_OR_DISABLED_SPECIALIST', 'message' => 'Task references an unknown or disabled specialist.'];
                continue;
            }
            $deps = $task['depends_on'] ?? null;
            if (!is_array($deps) || !array_is_list($deps)) { $errors[] = ['task_id' => $id, 'code' => 'INVALID_DEPENDENCIES', 'message' => 'depends_on must be an array.']; $deps = []; }
            foreach ($deps as $dep) {
                if ($dep === $id) $errors[] = ['task_id' => $id, 'code' => 'SELF_DEPENDENCY', 'message' => 'A task cannot depend on itself.'];
                elseif (!is_string($dep) || !isset($byId[$dep])) $errors[] = ['task_id' => $id, 'code' => 'UNKNOWN_DEPENDENCY', 'message' => 'Dependency must reference an existing task.'];
            }
            foreach (['inputs', 'inputs_from_tasks'] as $field) if (!is_array($task[$field] ?? null) || ($task[$field] !== [] && array_is_list($task[$field]))) $errors[] = ['task_id' => $id, 'code' => 'INVALID_INPUTS', 'message' => "{$field} must be an object."];
            if (!is_array($task['required_outputs'] ?? null) || !array_is_list($task['required_outputs'])) $errors[] = ['task_id' => $id, 'code' => 'INVALID_REQUIRED_OUTPUTS', 'message' => 'required_outputs must be an array.'];
            elseif (array_filter($task['required_outputs'], static fn($v) => !is_string($v)) !== []) $errors[] = ['task_id' => $id, 'code' => 'INVALID_REQUIRED_OUTPUT', 'message' => 'required_outputs must contain only strings.'];
            $contract = $catalog[$specialist];
            if ($specialist === 'order_handling') {
                $operation = (string) ($task['inputs']['operation'] ?? 'create');
                if (!in_array($operation, ['create', 'update'], true)) $errors[] = ['task_id' => $id, 'code' => 'INVALID_ORDER_OPERATION', 'message' => 'Order Handling operation must be create or update.'];
                if ($operation === 'update') {
                    if (!is_string($task['inputs']['order_reference'] ?? null) || trim($task['inputs']['order_reference']) === '') $errors[] = ['task_id' => $id, 'code' => 'MISSING_ORDER_REFERENCE', 'message' => 'Order updates require an order reference belonging to the current customer.'];
                    $changeFields = ['customer_name', 'customer_phone', 'customer_email', 'delivery_address', 'items_to_add', 'product_ids'];
                    $taskInputs = (array) ($task['inputs'] ?? []);
                    $taskBindings = (array) ($task['inputs_from_tasks'] ?? []);
                    $addsResolvedProducts = array_key_exists('product_ids', $taskBindings) || !empty($taskInputs['product_ids']);
                    if (!array_intersect(array_keys($taskInputs), $changeFields) && !$addsResolvedProducts) $errors[] = ['task_id' => $id, 'code' => 'MISSING_ORDER_CHANGES', 'message' => 'Order update must specify at least one explicit change.'];
                    if ($addsResolvedProducts && (!is_int($taskInputs['quantity'] ?? null) || $taskInputs['quantity'] < 1) && empty($taskInputs['items_to_add'])) $errors[] = ['task_id' => $id, 'code' => 'MISSING_ORDER_QUANTITY', 'message' => 'Adding a resolved product requires a positive quantity.'];
                    if (!empty($task['inputs']['items_to_add']) && empty($task['inputs']['product_ids']) && !array_key_exists('product_ids', (array) ($task['inputs_from_tasks'] ?? [])) && empty($task['inputs']['items_to_add'][0]['product_id'])) $errors[] = ['task_id' => $id, 'code' => 'MISSING_RESOLVED_PRODUCT_IDS', 'message' => 'Added products must use IDs resolved by Product Discovery.'];
                }
                $customerDependencyId = null;
                $discoveryDependency = false;
                foreach ((array) ($task['depends_on'] ?? []) as $depId) {
                    $depSpecialist = $byId[$depId]['specialist'] ?? null;
                    if ($depSpecialist === 'customer_management') $customerDependencyId = $depId;
                    if ($depSpecialist === 'product_discovery') $discoveryDependency = true;
                }
                $staticCustomerId = $task['inputs']['customer_id'] ?? null;
                $customerResolvedFromCompleted = !$customerDependencyId && $completedCustomerId !== null && is_string($staticCustomerId) && hash_equals($completedCustomerId, $staticCustomerId);
                if ($operation !== 'update' && !$customerDependencyId && !$customerResolvedFromCompleted) $errors[] = ['task_id' => $id, 'code' => 'MISSING_CUSTOMER_RESOLUTION', 'message' => 'Order Handling must depend on Customer Management or use its verified customer ID from completed work.'];
                $customerRef = $task['inputs_from_tasks']['customer_id'] ?? null;
                if ($operation !== 'update' && $customerDependencyId && (!is_string($customerRef) || $customerRef !== $customerDependencyId . '.customer_id')) $errors[] = ['task_id' => $id, 'code' => 'MISSING_CUSTOMER_ID_REFERENCE', 'message' => 'Order Handling must receive customer_id from its Customer Management dependency.'];
                elseif ($operation !== 'update' && !$customerDependencyId && !$customerResolvedFromCompleted) $errors[] = ['task_id' => $id, 'code' => 'MISSING_CUSTOMER_ID_REFERENCE', 'message' => 'Order Handling must receive a verified customer ID from completed Customer Management work.'];
                if ($operation !== 'update' && !$discoveryDependency && empty($task['inputs']['product_ids']) && !empty($knownProductIds)) $errors[] = ['task_id' => $id, 'code' => 'MISSING_PRODUCT_RESOLUTION', 'message' => 'Order Handling requires a Product Discovery dependency or a verified product ID from conversation state.'];
            }
            foreach ((array) ($task['required_outputs'] ?? []) as $output) if (!in_array($output, (array) ($contract['outputs'] ?? []), true)) $errors[] = ['task_id' => $id, 'code' => 'UNDECLARED_OUTPUT', 'message' => 'Task requests an output not declared by its specialist.'];
            $inputs = (array) ($task['inputs'] ?? []);
            $from = (array) ($task['inputs_from_tasks'] ?? []);
            $allowedInputs = array_unique(array_merge((array) ($contract['requiredInputs'] ?? []), (array) ($contract['optionalInputs'] ?? [])));
            foreach (array_merge(array_keys($inputs), array_keys($from)) as $inputName) if (!in_array($inputName, $allowedInputs, true)) $errors[] = ['task_id' => $id, 'code' => 'UNDECLARED_INPUT', 'message' => "Input {$inputName} is not declared by this specialist."];
            foreach ($inputs as $inputName => $inputValue) if (!self::matchesType($inputValue, $contract['inputTypes'][$inputName] ?? null)) $errors[] = ['task_id' => $id, 'code' => 'INVALID_INPUT_TYPE', 'message' => "Input {$inputName} has the wrong type."];
            if ($specialist === 'attachment_understanding') {
                $selected = $inputs['attachment_ids'] ?? [];
                if (!is_array($selected) || !$selected || array_filter($selected, static fn($value) => !is_string($value) || $value === '') !== []) $errors[] = ['task_id' => $id, 'code' => 'MISSING_ATTACHMENT_IDS', 'message' => 'Attachment Understanding requires selected attachment IDs from the current turn.'];
                elseif (array_diff($selected, $knownAttachmentIds) !== []) $errors[] = ['task_id' => $id, 'code' => 'UNAVAILABLE_ATTACHMENT_ID', 'message' => 'Attachment IDs must refer to files supplied with the current customer turn.'];
            }
            foreach ((array) ($inputs['requested_fields'] ?? []) as $field) if (!is_string($field) || !in_array($field, (array) ($contract['fieldOptions'] ?? []), true)) $errors[] = ['task_id' => $id, 'code' => 'UNKNOWN_REQUESTED_FIELD', 'message' => 'Product Facts requested a field that the catalog tool does not expose.'];
            if ($specialist === 'product_facts' && (!is_array($inputs['requested_fields'] ?? null) || !$inputs['requested_fields'])) $errors[] = ['task_id' => $id, 'code' => 'MISSING_REQUESTED_FIELDS', 'message' => 'Product Facts must identify the catalog fields needed to answer the request.'];
            foreach ((array) ($contract['requiredInputs'] ?? []) as $required) {
                if (array_key_exists($required, $inputs)) continue;
                if (!array_key_exists($required, $from)) $errors[] = ['task_id' => $id, 'code' => 'MISSING_REQUIRED_INPUT', 'message' => "Required input {$required} is missing or not supplied by a dependency."];
            }
            foreach ((array) ($contract['requiredInputs'] ?? []) as $required) if (array_key_exists($required, $inputs) && ((is_string($inputs[$required]) && trim($inputs[$required]) === '') || (is_array($inputs[$required]) && $inputs[$required] === []))) $errors[] = ['task_id' => $id, 'code' => 'INVALID_REQUIRED_INPUT', 'message' => "Required input {$required} must be non-empty."];
            foreach ($from as $inputName => $reference) {
                if (!is_string($reference) || !preg_match('/^([A-Za-z0-9_-]+)\.([A-Za-z0-9_-]+)$/', $reference, $m)) {
                    $errors[] = ['task_id' => $id, 'code' => 'INVALID_OUTPUT_REFERENCE', 'message' => "Input reference for {$inputName} must use task_id.output_field format."];
                    continue;
                }
                $source = $byId[$m[1]] ?? null;
                if (!$source || !in_array($m[1], $deps, true)) { $errors[] = ['task_id' => $id, 'code' => 'MISSING_REQUIRED_DEPENDENCY', 'message' => "Input {$inputName} must reference a declared dependency."]; continue; }
                $sourceContract = $catalog[$source['specialist'] ?? ''] ?? [];
                if (!in_array($m[2], (array) ($sourceContract['outputs'] ?? []), true)) $errors[] = ['task_id' => $id, 'code' => 'UNDECLARED_UPSTREAM_OUTPUT', 'message' => "Upstream task does not declare output {$m[2]}."];
                $sourceType = $sourceContract['outputTypes'][$m[2]] ?? null;
                $targetType = $contract['inputTypes'][$inputName] ?? null;
                if (!self::typesCompatible($sourceType, $targetType)) $errors[] = ['task_id' => $id, 'code' => 'INCOMPATIBLE_OUTPUT_TYPE', 'message' => "Upstream output {$m[2]} cannot supply input {$inputName}."];
            }
            $needsIds = in_array($specialist, ['product_facts', 'inventory', 'pricing'], true);
            if ($needsIds && empty($inputs['product_ids']) && !array_key_exists('product_ids', $from)) {
                $errors[] = ['task_id' => $id, 'code' => 'MISSING_RESOLVED_PRODUCT_IDS', 'message' => 'This specialist requires resolved product IDs.'];
            }
            if ($needsIds && isset($inputs['product_ids']) && (!is_array($inputs['product_ids']) || !array_is_list($inputs['product_ids']) || !$inputs['product_ids'] || count($inputs['product_ids']) > (int) ($contract['maxProductIds'] ?? 5) || array_filter($inputs['product_ids'], static fn($v) => !is_string($v) || trim($v) === '') !== [])) $errors[] = ['task_id' => $id, 'code' => 'INVALID_RESOLVED_PRODUCT_IDS', 'message' => 'product_ids must contain a non-empty, bounded list of IDs.'];
            if ($needsIds && is_array($inputs['product_ids'] ?? null) && $inputs['product_ids'] !== [] && $tenantId !== null) {
                $ids = array_values(array_unique($inputs['product_ids']));
                if (array_diff($ids, $knownProductIds) !== []) $errors[] = ['task_id' => $id, 'code' => 'UNVERIFIED_PRODUCT_ID', 'message' => 'Direct product IDs must come from verified conversation state.'];
                if ($ids) {
                    $available = array_column(MamePilotService::catalogueProducts($tenantId, $ids), 'id');
                    if (array_diff($ids, $available) !== []) $errors[] = ['task_id' => $id, 'code' => 'PRODUCT_ID_NOT_AVAILABLE', 'message' => 'A direct product ID is not available in the current tenant catalog.'];
                }
            }
            if ($specialist === 'order_handling' && ($inputs['operation'] ?? 'create') !== 'update' && empty($inputs['product_ids']) && !array_key_exists('product_ids', $from)) $errors[] = ['task_id' => $id, 'code' => 'MISSING_RESOLVED_PRODUCT_IDS', 'message' => 'Order Handling requires product IDs from Product Discovery or verified conversation state.'];
            if ($specialist === 'order_handling' && !empty($inputs['product_ids']) && (!is_array($inputs['product_ids']) || array_filter($inputs['product_ids'], static fn($v) => !is_string($v) || trim($v) === '') !== [])) $errors[] = ['task_id' => $id, 'code' => 'INVALID_RESOLVED_PRODUCT_IDS', 'message' => 'Order Handling product_ids must be an array of verified IDs.'];
            if ($specialist === 'order_handling' && isset($inputs['product_ids']) && is_array($inputs['product_ids']) && $inputs['product_ids'] !== [] && $tenantId !== null) {
                if (array_diff($inputs['product_ids'], $knownProductIds) !== []) $errors[] = ['task_id' => $id, 'code' => 'UNVERIFIED_PRODUCT_ID', 'message' => 'Order product IDs must come from verified conversation state or Product Discovery.'];
                $available = array_column(MamePilotService::catalogueProducts($tenantId, array_values(array_unique($inputs['product_ids']))), 'id');
                if (array_diff($inputs['product_ids'], $available) !== []) $errors[] = ['task_id' => $id, 'code' => 'PRODUCT_ID_NOT_AVAILABLE', 'message' => 'An order product ID is not active in the current tenant catalog.'];
            }
            if (in_array($specialist, ['customer_management', 'order_handling'], true) && ($contract['access'] ?? 'read') !== 'write') $errors[] = ['task_id' => $id, 'code' => 'WRITE_CAPABILITY_NOT_DECLARED', 'message' => 'This task requires a registered write-capable specialist.'];
            if (!is_string($task['objective'] ?? null) || trim($task['objective']) === '') $errors[] = ['task_id' => $id, 'code' => 'MISSING_OBJECTIVE', 'message' => 'Every task requires a narrow objective.'];
            if (array_key_exists('operation', $task) && ($contract['access'] ?? 'read') === 'read' && !in_array($task['operation'], (array) ($contract['operations'] ?? []), true)) $errors[] = ['task_id' => $id, 'code' => 'UNDECLARED_OPERATION', 'message' => 'Read-only specialists cannot perform undeclared operations.'];
        }
        $customerTaskIds = [];
        $orderTaskIds = [];
        foreach ($byId as $id => $task) {
            if (($task['specialist'] ?? '') === 'customer_management') $customerTaskIds[] = $id;
            if (($task['specialist'] ?? '') === 'order_handling') $orderTaskIds[] = $id;
        }
        if (($responseRequirements['order_authorized'] ?? false) === true) {
            $update = count($orderTaskIds) === 1 && (($byId[$orderTaskIds[0]]['inputs']['operation'] ?? 'create') === 'update');
            if (count($orderTaskIds) !== 1 || (!$update && count($customerTaskIds) !== 1 && $completedCustomerId === null)) $errors[] = ['task_id' => null, 'code' => 'AUTHORIZED_ORDER_TASKS_REQUIRED', 'message' => 'An authorized order requires one Order Handling task and customer resolution for new orders.'];
            elseif (!$update && count($customerTaskIds) === 1 && !in_array($customerTaskIds[0], (array) ($byId[$orderTaskIds[0]]['depends_on'] ?? []), true)) $errors[] = ['task_id' => $orderTaskIds[0], 'code' => 'ORDER_CUSTOMER_DEPENDENCY_REQUIRED', 'message' => 'Order Handling must wait for Customer Management to return the customer ID.'];
        } elseif ($orderTaskIds !== []) {
            $errors[] = ['task_id' => $orderTaskIds[0], 'code' => 'ORDER_NOT_AUTHORIZED', 'message' => 'Order Handling cannot run until the customer has authorized placing the order.'];
        }
        $visiting = []; $visited = [];
        $visit = static function (string $id) use (&$visit, &$visiting, &$visited, &$errors, $byId): void {
            if (isset($visiting[$id])) { $errors[] = ['task_id' => $id, 'code' => 'CIRCULAR_DEPENDENCY', 'message' => 'Task dependencies must form an acyclic graph.']; return; }
            if (isset($visited[$id]) || !isset($byId[$id])) return;
            $visiting[$id] = true;
            foreach ((array) ($byId[$id]['depends_on'] ?? []) as $dep) if (is_string($dep)) $visit($dep);
            unset($visiting[$id]); $visited[$id] = true;
        };
        foreach (array_keys($byId) as $id) $visit($id);
        return ['valid' => $errors === [], 'errors' => $errors];
    }

    /** Omit writes whose required inputs are missing and any work that depends on them. */
    public static function dropIncompleteWrites(array $plan, array $validation, array $catalog): array
    {
        $tasks = (array) ($plan['tasks'] ?? []);
        $byId = [];
        foreach ($tasks as $task) if (is_array($task) && is_string($task['id'] ?? null)) $byId[$task['id']] = $task;
        $incompleteCodes = ['MISSING_REQUIRED_INPUT', 'INVALID_REQUIRED_INPUT', 'MISSING_ORDER_REFERENCE', 'MISSING_ORDER_CHANGES', 'MISSING_ORDER_QUANTITY', 'MISSING_RESOLVED_PRODUCT_IDS', 'MISSING_CUSTOMER_RESOLUTION', 'MISSING_CUSTOMER_ID_REFERENCE', 'MISSING_PRODUCT_RESOLUTION'];
        $dropped = [];
        foreach ((array) ($validation['errors'] ?? []) as $error) {
            $id = $error['task_id'] ?? null;
            if (!is_string($id) || !isset($byId[$id])) continue;
            $specialist = (string) ($byId[$id]['specialist'] ?? '');
            if (($catalog[$specialist]['access'] ?? 'read') === 'write' && in_array($error['code'] ?? '', $incompleteCodes, true)) $dropped[$id] = true;
        }
        if (!$dropped) return $plan;
        do {
            $changed = false;
            foreach ($byId as $id => $task) {
                if (isset($dropped[$id])) continue;
                if (array_intersect((array) ($task['depends_on'] ?? []), array_keys($dropped))) { $dropped[$id] = true; $changed = true; }
            }
        } while ($changed);
        $plan['tasks'] = array_values(array_filter($tasks, static fn($task) => !is_array($task) || !isset($dropped[$task['id'] ?? ''])));
        $plan['requirements']['unknown'] = array_values(array_unique(array_merge((array) ($plan['requirements']['unknown'] ?? []), ['A requested write needs required information that is not available; ask only for those missing details.'])));
        if (isset($plan['response_requirements'])) {
            $plan['response_requirements']['order_authorized'] = false;
            foreach ($plan['tasks'] as $task) if (($task['specialist'] ?? '') === 'order_handling') $plan['response_requirements']['order_authorized'] = true;
        }
        return $plan;
    }

    /** Stable topological batches; each batch is independently executable. */
    public static function readyBatches(array $tasks): array
    {
        $remaining = [];
        foreach ($tasks as $task) $remaining[(string) ($task['id'] ?? '')] = $task;
        $done = []; $batches = [];
        while ($remaining) {
            $batch = [];
            foreach ($remaining as $id => $task) if (array_diff((array) ($task['depends_on'] ?? []), array_keys($done)) === []) $batch[$id] = $task;
            if (!$batch) throw new RuntimeException('Task graph contains an unresolved dependency cycle.');
            $batches[] = array_values($batch);
            foreach ($batch as $id => $_) { $done[$id] = true; unset($remaining[$id]); }
        }
        return $batches;
    }

    private static function matchesType(mixed $value, mixed $declared): bool
    {
        if ($declared === null) return true;
        foreach (is_array($declared) ? $declared : [$declared] as $type) {
            $ok = match ($type) {
                'object' => is_array($value) && ($value === [] || !array_is_list($value)),
                'array' => is_array($value) && ($value === [] || array_is_list($value)),
                'string' => is_string($value), 'number' => is_numeric($value),
                'integer' => is_int($value), 'boolean' => is_bool($value), 'null' => $value === null,
                default => true,
            };
            if ($ok) return true;
        }
        return false;
    }

    private static function typesCompatible(mixed $source, mixed $target): bool
    {
        if ($source === null || $target === null) return true;
        $sourceTypes = is_array($source) ? $source : [$source];
        $targetTypes = is_array($target) ? $target : [$target];
        foreach ($sourceTypes as $sourceType) if (in_array($sourceType, $targetTypes, true)) return true;
        return false;
    }
}
