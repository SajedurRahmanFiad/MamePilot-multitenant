<?php
declare(strict_types=1);

/** Native Anthropic Messages API with an explicit stable-system cache breakpoint. */
final class AnthropicProvider implements ConcurrentLLMProvider
{
    public function __construct(private string $apiKey, private string $endpointUrl = 'https://api.anthropic.com/v1') {}

    public function complete(array $messages, array $opts = []): array
    {
        $request = $this->batchRequest($messages, $opts);
        $response = Http::postJson($request['url'], $request['body'], $request['headers'], $request['timeout']);
        return $this->parseBatchResponse($response, $messages, $opts);
    }

    public function batchRequest(array $messages, array $opts = []): array
    {
        $systemParts = [];
        $contents = [];
        foreach ($messages as $message) {
            $role = (string) ($message['role'] ?? 'user');
            $content = $this->content($message['content'] ?? '');
            if ($role === 'system' || $role === 'developer') {
                foreach ($content as $part) if (($part['type'] ?? '') === 'text') $systemParts[] = ['type' => 'text', 'text' => (string) ($part['text'] ?? '')];
                continue;
            }
            if ($role === 'tool') {
                $toolResult = [
                    'type' => 'tool_result',
                    'tool_use_id' => (string) ($message['toolCallId'] ?? ''),
                    'content' => (string) ($message['content'] ?? ''),
                ];
                if (!empty($message['isError'])) $toolResult['is_error'] = true;
                $lastIndex = array_key_last($contents);
                if ($lastIndex !== null && ($contents[$lastIndex]['role'] ?? '') === 'user'
                    && is_array($contents[$lastIndex]['content'] ?? null)
                    && (($contents[$lastIndex]['content'][0]['type'] ?? '') === 'tool_result')) {
                    $contents[$lastIndex]['content'][] = $toolResult;
                } else {
                    $contents[] = ['role' => 'user', 'content' => [$toolResult]];
                }
                continue;
            }
            if ($role === 'assistant' && is_array($message['toolCalls'] ?? null)) {
                foreach ($message['toolCalls'] as $call) {
                    if (!is_array($call)) continue;
                    $content[] = [
                        'type' => 'tool_use',
                        'id' => (string) ($call['id'] ?? ''),
                        'name' => (string) ($call['name'] ?? ''),
                        'input' => (array) ($call['arguments'] ?? []),
                    ];
                }
            }
            $contents[] = ['role' => $role === 'assistant' ? 'assistant' : 'user', 'content' => $content ?: [['type' => 'text', 'text' => ' ']]];
        }
        if ($systemParts) $systemParts[array_key_last($systemParts)]['cache_control'] = ['type' => 'ephemeral'];
        $body = [
            'model' => $opts['model'] ?? '',
            'max_tokens' => max(64, min(8192, (int) ($opts['maxTokens'] ?? 1024))),
            'messages' => $contents,
            'temperature' => (float) ($opts['temperature'] ?? 0.3),
        ];
        if ($systemParts) $body['system'] = $systemParts;
        if (is_array($opts['tools'] ?? null) && $opts['tools'] !== []) {
            $body['tools'] = array_map(static fn(array $tool): array => [
                'name' => (string) ($tool['name'] ?? ''),
                'description' => (string) ($tool['description'] ?? ''),
                'input_schema' => (array) ($tool['parameters'] ?? ['type' => 'object', 'properties' => []]),
            ], $opts['tools']);
        }
        $base = rtrim($this->endpointUrl, '/');
        $url = str_ends_with($base, '/v1') ? $base . '/messages' : $base . '/v1/messages';
        return ['url' => $url, 'body' => $body, 'headers' => ['x-api-key: ' . $this->apiKey, 'anthropic-version: 2023-06-01'], 'timeout' => max(3, min(60, (int) ($opts['timeoutSeconds'] ?? 60)))];
    }

    private function content(mixed $content): array
    {
        if (!is_array($content)) return [['type' => 'text', 'text' => (string) $content]];
        $parts = [];
        foreach ($content as $part) {
            if (!is_array($part)) continue;
            if (($part['type'] ?? '') !== 'media') {
                if (is_string($part['text'] ?? null)) $parts[] = ['type' => 'text', 'text' => $part['text']];
                continue;
            }
            $mime = strtolower((string) ($part['mimeType'] ?? 'application/octet-stream'));
            $data = (string) ($part['base64'] ?? '');
            if (str_starts_with($mime, 'image/')) {
                $parts[] = ['type' => 'image', 'source' => ['type' => 'base64', 'media_type' => $mime, 'data' => $data]];
            } elseif ($mime === 'application/pdf') {
                $parts[] = ['type' => 'document', 'source' => ['type' => 'base64', 'media_type' => $mime, 'data' => $data]];
            } elseif (str_starts_with($mime, 'text/') || in_array($mime, ['application/json', 'application/xml', 'application/yaml'], true)) {
                $decoded = base64_decode($data, true);
                $parts[] = ['type' => 'text', 'text' => 'Attachment text (' . (string) ($part['fileName'] ?? 'file') . "):\n" . ($decoded === false ? '[Unable to decode text file]' : $decoded)];
            } else {
                $parts[] = ['type' => 'text', 'text' => 'Attachment ' . (string) ($part['fileName'] ?? 'file') . ' has media type ' . $mime . '; its contents were not analyzed by this provider adapter.'];
            }
        }
        return $parts;
    }

    public function parseBatchResponse(array $res, array $messages, array $opts = []): array
    {
        $usage = (array) ($res['usage'] ?? []);
        $uncachedInput = is_numeric($usage['input_tokens'] ?? null) ? (int) $usage['input_tokens'] : null;
        $cacheRead = is_numeric($usage['cache_read_input_tokens'] ?? null) ? (int) $usage['cache_read_input_tokens'] : null;
        $cacheWrite = is_numeric($usage['cache_creation_input_tokens'] ?? null) ? (int) $usage['cache_creation_input_tokens'] : null;
        $totalInput = $uncachedInput === null ? null : $uncachedInput + (int) ($cacheRead ?? 0) + (int) ($cacheWrite ?? 0);
        $text = '';
        $toolCalls = [];
        foreach ((array) ($res['content'] ?? []) as $index => $block) {
            if (!is_array($block)) continue;
            if (($block['type'] ?? '') === 'text') $text .= (string) ($block['text'] ?? '');
            if (($block['type'] ?? '') === 'tool_use') {
                $toolCalls[] = [
                    'id' => (string) ($block['id'] ?? 'anthropic-' . $index),
                    'name' => (string) ($block['name'] ?? ''),
                    'arguments' => is_array($block['input'] ?? null) ? $block['input'] : [],
                    'argumentsError' => null,
                ];
            }
        }
        $outputTokens = $usage['output_tokens'] ?? null;
        return [
            'text' => trim($text), 'toolCalls' => $toolCalls, 'inputTokens' => $totalInput,
            'outputTokens' => is_numeric($outputTokens) ? (int) $outputTokens : MockProvider::estimateTokens($text),
            'inputTokenSource' => $totalInput === null ? 'estimated' : 'reported',
            'outputTokenSource' => is_numeric($outputTokens) ? 'reported' : 'estimated',
            'cachedInputTokens' => $cacheRead, 'cachedInputTokenSource' => is_numeric($cacheRead) ? 'reported' : 'unavailable',
            'cacheWriteInputTokens' => $cacheWrite, 'cacheWriteInputTokenSource' => is_numeric($cacheWrite) ? 'reported' : 'unavailable',
            'uncachedInputTokens' => $uncachedInput, 'uncachedInputTokenSource' => $uncachedInput === null ? 'unavailable' : 'reported',
            'cacheCreation5mTokens' => is_numeric($usage['cache_creation']['ephemeral_5m_input_tokens'] ?? null) ? (int) $usage['cache_creation']['ephemeral_5m_input_tokens'] : null,
            'cacheCreation1hTokens' => is_numeric($usage['cache_creation']['ephemeral_1h_input_tokens'] ?? null) ? (int) $usage['cache_creation']['ephemeral_1h_input_tokens'] : null,
            'provider' => 'Anthropic', 'model' => $opts['model'] ?? ($res['model'] ?? ''), 'finish' => $toolCalls ? 'tool_calls' : (string) ($res['stop_reason'] ?? 'stop'),
        ];
    }

    public function embed(string $text): array { return Util::pseudoEmbedding($text); }
    public function name(): string { return 'Anthropic'; }
}
