<?php
declare(strict_types=1);

/** Shared bounded model/tool loop. Provider calls and tool policy stay with the caller. */
final class AgentExecutionEngine
{
    public static function run(array $messages, array $tools, callable $complete, callable $execute, array $limits = []): array
    {
        $maxIterations = max(1, min(20, (int) ($limits['maxIterations'] ?? 8)));
        $maxToolCalls = max(1, min(50, (int) ($limits['maxToolCalls'] ?? 12)));
        $deadline = microtime(true) + max(1, min(300, (int) ($limits['timeoutSeconds'] ?? 60)));
        $maxTotalTokens = max(256, min(200000, (int) ($limits['maxTotalTokens'] ?? 32000)));
        $maxCostUsd = is_numeric($limits['maxEstimatedCostUsd'] ?? null) ? max(0.001, (float) $limits['maxEstimatedCostUsd']) : null;
        $callsMade = 0;
        $tokensUsed = 0;
        $estimatedCostUsd = 0.0;
        $costKnown = true;
        $toolTokensUsed = 0;
        $toolEstimatedCostUsd = 0.0;
        $toolCostKnown = true;
        $history = $messages;
        $failedTools = [];

        $recordToolUsage = static function (array $event) use (&$toolTokensUsed, &$toolEstimatedCostUsd, &$toolCostKnown, &$tokensUsed, &$estimatedCostUsd, &$costKnown, $maxTotalTokens, $maxCostUsd): void {
            $usage = (array) ($event['tokenUsage'] ?? []);
            $inputTokens = is_numeric($usage['inputTokens'] ?? null) ? (int) $usage['inputTokens'] : (int) ceil(strlen(json_encode($event['request'] ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '') / 4);
            $outputTokens = is_numeric($usage['outputTokens'] ?? null) ? (int) $usage['outputTokens'] : (int) ceil(strlen(json_encode($event['output'] ?? '', JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '') / 4);
            $toolTokensUsed += max(0, $inputTokens) + max(0, $outputTokens);
            if ($tokensUsed + $toolTokensUsed > $maxTotalTokens) throw new RuntimeException('Agent execution exceeded its token limit.');
            if (class_exists('LLMFactory') && method_exists('LLMFactory', 'costUsd')) {
                $cost = LLMFactory::costUsd(is_string($event['modelId'] ?? null) ? $event['modelId'] : null, max(0, $inputTokens), max(0, $outputTokens));
                if ($cost > 0) $toolEstimatedCostUsd += $cost;
                else $toolCostKnown = false;
            } else $toolCostKnown = false;
            if ($maxCostUsd !== null && $costKnown && $toolCostKnown && $estimatedCostUsd + $toolEstimatedCostUsd > $maxCostUsd) throw new RuntimeException('Agent execution exceeded its estimated cost limit.');
        };

        for ($iteration = 1; $iteration <= $maxIterations; $iteration++) {
            if (microtime(true) >= $deadline) throw new RuntimeException('Agent execution exceeded its time limit.');
            $availableTools = array_values(array_filter($tools, static fn(array $tool): bool => !isset($failedTools[(string) ($tool['name'] ?? '')])));
            $response = $complete($history, $availableTools, $iteration, max(1, (int) floor($deadline - microtime(true))));
            $inputTokens = is_numeric($response['inputTokens'] ?? null) ? (int) $response['inputTokens'] : (int) ceil(strlen(json_encode($history, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '') / 4);
            $outputTokens = is_numeric($response['outputTokens'] ?? null) ? (int) $response['outputTokens'] : (int) ceil(strlen((string) ($response['text'] ?? '')) / 4);
            $tokensUsed += max(0, $inputTokens) + max(0, $outputTokens);
            if ($tokensUsed > $maxTotalTokens) throw new RuntimeException('Agent execution exceeded its token limit.');
            if (class_exists('LLMFactory') && method_exists('LLMFactory', 'costUsd')) {
                $model = is_string($response['model'] ?? null) ? $response['model'] : null;
                $cost = LLMFactory::costUsd($model, max(0, $inputTokens), max(0, $outputTokens));
                if ($cost > 0) $estimatedCostUsd += $cost;
                else $costKnown = false;
            } else $costKnown = false;
            if ($maxCostUsd !== null && $costKnown && $estimatedCostUsd > $maxCostUsd) throw new RuntimeException('Agent execution exceeded its estimated cost limit.');
            $calls = array_values(array_filter((array) ($response['toolCalls'] ?? []), 'is_array'));
            if ($calls === []) {
                $text = trim((string) ($response['text'] ?? ''));
                if ($text === '') throw new RuntimeException('The model returned neither a final response nor tool calls.');
                // A legacy planner-style answer is an internal dispatch artifact, not a
                // customer reply. Keep the same model/history and ask it to use the
                // provider-native tools on the next bounded iteration.
                if (self::isLeakedTaskGraph($text)) {
                    $history[] = ['role' => 'assistant', 'content' => $text];
                    $history[] = ['role' => 'user', 'content' => 'That was an internal task graph, not a customer reply. Do not print plans or tool-call JSON. Use the available native tools to perform the requested check, then answer the customer in natural language.'];
                    continue;
                }
                $allTokens = $tokensUsed + $toolTokensUsed;
                $allCostKnown = $costKnown && $toolCostKnown;
                return ['text' => $text, 'completion' => $response, 'messages' => $history, 'iterations' => $iteration, 'toolCalls' => $callsMade, 'totalTokens' => $allTokens, 'estimatedCostUsd' => $allCostKnown ? $estimatedCostUsd + $toolEstimatedCostUsd : null];
            }
            if ($callsMade + count($calls) > $maxToolCalls) throw new RuntimeException('Agent execution exceeded its tool-call limit.');
            $history[] = ['role' => 'assistant', 'content' => (string) ($response['text'] ?? ''), 'toolCalls' => $calls];
            foreach ($calls as $index => $call) {
                if (microtime(true) >= $deadline) throw new RuntimeException('Agent execution exceeded its time limit.');
                $id = trim((string) ($call['id'] ?? '')) ?: 'tool-' . $iteration . '-' . $index;
                $name = (string) ($call['name'] ?? '');
                $arguments = is_array($call['arguments'] ?? null) ? $call['arguments'] : [];
                try {
                    $result = isset($failedTools[$name])
                        ? ['ok' => false, 'data' => ['error' => 'This tool already failed during this run. Do not retry it; continue using the available evidence or explain the limitation.']]
                        : (!empty($call['argumentsError'])
                        ? ['ok' => false, 'data' => ['error' => 'Tool arguments were invalid.', 'code' => 'invalid_tool_arguments']]
                        : $execute($name, $arguments, $id, $iteration, $index, $recordToolUsage));
                } catch (InvalidArgumentException $error) {
                    $result = ['ok' => false, 'data' => ['error' => mb_substr($error->getMessage(), 0, 180), 'code' => 'invalid_tool_arguments']];
                } catch (Throwable $error) {
                    $result = ['ok' => false, 'data' => ['error' => 'Tool execution failed.', 'code' => 'tool_execution_failed']];
                }
                if ($tokensUsed + $toolTokensUsed > $maxTotalTokens) throw new RuntimeException('Agent execution exceeded its token limit.');
                if ($maxCostUsd !== null && $costKnown && $toolCostKnown && $estimatedCostUsd + $toolEstimatedCostUsd > $maxCostUsd) throw new RuntimeException('Agent execution exceeded its estimated cost limit.');
                if (!is_array($result) || !array_key_exists('ok', $result)) $result = ['ok' => false, 'data' => ['error' => 'Tool returned an invalid result.']];
                $recoverableInputError = in_array((string) ($result['data']['code'] ?? ''), ['invalid_tool_arguments', 'missing_tool_input'], true);
                if (empty($result['ok']) && empty($call['argumentsError']) && !$recoverableInputError) {
                    $failedTools[$name] = true;
                    if (($result['data']['code'] ?? '') === 'profile_context_unavailable') {
                        $failedTools['get_conversation_profile'] = true;
                        $failedTools['update_conversation_profile'] = true;
                    }
                }
                $stopAfterTool = !empty($result['stopAfterTool']);
                unset($result['stopAfterTool']);
                $encoded = json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                $history[] = ['role' => 'tool', 'toolCallId' => $id, 'toolName' => $name, 'isError' => empty($result['ok']), 'content' => $encoded === false ? '{"ok":false,"data":{"error":"Tool result could not be encoded."}}' : $encoded];
                if (empty($result['ok'])) $history[] = ['role' => 'user', 'content' => $recoverableInputError
                    ? 'The tool rejected its input. Correct the arguments using the tool schema and available conversation or attachment context, then continue. Do not repeat the same invalid arguments.'
                    : 'A tool call failed. Do not call that tool again during this run, even with different arguments. Continue with other available evidence, ask only for information still needed, or explain the limitation briefly.'];
                $callsMade++;
                if ($stopAfterTool) {
                    return [
                        'text' => '',
                        'completion' => $response,
                        'messages' => $history,
                        'iterations' => $iteration,
                        'toolCalls' => $callsMade,
                        'totalTokens' => $tokensUsed + $toolTokensUsed,
                        'estimatedCostUsd' => $costKnown && $toolCostKnown ? $estimatedCostUsd + $toolEstimatedCostUsd : null,
                        'terminated' => true,
                    ];
                }
            }
        }
        throw new RuntimeException('Agent execution reached its model-iteration limit without a final response.');
    }

    private static function isLeakedTaskGraph(string $text): bool
    {
        $candidate = trim($text);
        if (preg_match('/^```(?:json)?\s*([\s\S]*?)\s*```$/i', $candidate, $matches)) $candidate = trim($matches[1]);
        if (!str_starts_with($candidate, '{')) return false;
        $decoded = json_decode($candidate, true);
        return is_array($decoded)
            && is_array($decoded['tasks'] ?? null)
            && (array_key_exists('missing_info', $decoded) || array_key_exists('handover', $decoded) || array_key_exists('handover_reason', $decoded));
    }
}
