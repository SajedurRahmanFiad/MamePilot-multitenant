<?php
declare(strict_types=1);

/** Gemini (Google AI Studio REST). */
final class GeminiProvider implements ConcurrentLLMProvider
{
    public function __construct(private string $apiKey, private string $endpointUrl = 'https://generativelanguage.googleapis.com') {}

    public function complete(array $messages, array $opts = []): array
    {
        $request = $this->batchRequest($messages, $opts);
        $response = Http::postJson($request['url'], $request['body'], $request['headers'], $request['timeout']);
        return $this->parseBatchResponse($response, $messages, $opts);
    }

    public function batchRequest(array $messages, array $opts = []): array
    {
        $model = $opts['model'] ?? 'gemini-2.0-flash';
        $system = '';
        $contents = [];
        $providerCallIds = [];
        foreach ($messages as $m) {
            if (($m['role'] ?? '') === 'system') {
                $system .= (string) ($m['content'] ?? '') . "\n";
            } elseif (($m['role'] ?? '') === 'tool') {
                $response = json_decode((string) ($m['content'] ?? ''), true);
                $functionResponse = [
                    'name' => (string) ($m['toolName'] ?? ''),
                    'response' => is_array($response) ? $response : ['content' => (string) ($m['content'] ?? '')],
                ];
                $callId = $providerCallIds[(string) ($m['toolCallId'] ?? '')] ?? null;
                if (is_string($callId) && $callId !== '') $functionResponse['id'] = $callId;
                $lastIndex = array_key_last($contents);
                if ($lastIndex !== null && ($contents[$lastIndex]['role'] ?? '') === 'user'
                    && is_array($contents[$lastIndex]['parts'] ?? null)
                    && isset($contents[$lastIndex]['parts'][0]['functionResponse'])) {
                    $contents[$lastIndex]['parts'][] = ['functionResponse' => $functionResponse];
                } else {
                    $contents[] = ['role' => 'user', 'parts' => [['functionResponse' => $functionResponse]]];
                }
            } elseif (($m['role'] ?? '') === 'assistant' && is_array($m['toolCalls'] ?? null)) {
                $parts = [];
                if (trim((string) ($m['content'] ?? '')) !== '') $parts[] = ['text' => (string) $m['content']];
                foreach ($m['toolCalls'] as $call) {
                    if (!is_array($call)) continue;
                    $arguments = is_array($call['arguments'] ?? null) ? $call['arguments'] : [];
                    if ($arguments !== [] && array_is_list($arguments)) {
                        throw new InvalidArgumentException('Gemini function-call arguments must be an object.');
                    }
                    $functionCall = [
                        'name' => (string) ($call['name'] ?? ''),
                        // Gemini's FunctionCall.args is a Struct. Casting the
                        // empty PHP array to object is essential: [] is a JSON
                        // list and Gemini rejects it where it expects {}.
                        'args' => (object) $arguments,
                    ];
                    $providerCallId = $call['providerCallId'] ?? null;
                    if (is_string($providerCallId) && $providerCallId !== '') $functionCall['id'] = $providerCallId;
                    $callId = (string) ($call['id'] ?? '');
                    if ($callId !== '') $providerCallIds[$callId] = $providerCallId;
                    $part = ['functionCall' => $functionCall];
                    if (is_string($call['thoughtSignature'] ?? null) && $call['thoughtSignature'] !== '') {
                        $part['thoughtSignature'] = $call['thoughtSignature'];
                    }
                    $parts[] = $part;
                }
                $contents[] = ['role' => 'model', 'parts' => $parts];
            } else {
                $contents[] = [
                    'role' => ($m['role'] ?? 'user') === 'assistant' ? 'model' : 'user',
                    'parts' => $this->contentParts($m['content'] ?? ''),
                ];
            }
        }
        $body = [
            'contents' => $contents,
            'generationConfig' => [
                'temperature' => (float) ($opts['temperature'] ?? 0.3),
                'maxOutputTokens' => max(64, min(8192, (int) ($opts['maxTokens'] ?? 1024))),
            ],
        ];
        if (is_array($opts['tools'] ?? null) && $opts['tools'] !== []) {
            $body['tools'] = [[
                'functionDeclarations' => array_map(fn(array $tool): array => [
                    'name' => (string) ($tool['name'] ?? ''),
                    'description' => (string) ($tool['description'] ?? ''),
                    'parameters' => $this->responseSchema((array) ($tool['parameters'] ?? ['type' => 'object', 'properties' => []])),
                ], $opts['tools']),
            ]];
        } elseif (is_array($opts['responseSchema'] ?? null)) {
            $body['generationConfig']['responseMimeType'] = 'application/json';
            $body['generationConfig']['responseSchema'] = $this->responseSchema($opts['responseSchema']);
        }
        if ($system !== '') $body['systemInstruction'] = ['parts' => [['text' => $system]]];

        return ['url' => rtrim($this->endpointUrl, '/') . "/v1beta/models/{$model}:generateContent?key=" . urlencode($this->apiKey), 'body' => $body, 'headers' => [], 'timeout' => max(3, min(45, (int) ($opts['timeoutSeconds'] ?? 45)))];
    }

    private function contentParts(mixed $content): array
    {
        if (!is_array($content)) return [['text' => (string) $content]];
        $parts = [];
        foreach ($content as $part) {
            if (!is_array($part) || ($part['type'] ?? '') !== 'media') {
                if (is_array($part) && is_string($part['text'] ?? null)) $parts[] = ['text' => $part['text']];
                continue;
            }
            $mime = (string) ($part['mimeType'] ?? 'application/octet-stream');
            if (str_starts_with(strtolower($mime), 'text/') || in_array(strtolower($mime), ['application/json', 'application/xml', 'application/yaml'], true)) {
                $decoded = base64_decode((string) ($part['base64'] ?? ''), true);
                $parts[] = ['text' => 'Attachment text (' . (string) ($part['fileName'] ?? 'file') . "):\n" . ($decoded === false ? '[Unable to decode text file]' : $decoded)];
                continue;
            }
            if (!preg_match('#^(image/|audio/|video/|application/pdf)#i', $mime)) {
                $parts[] = ['text' => 'Attachment ' . (string) ($part['fileName'] ?? 'file') . ' has unsupported media type ' . $mime . '; its contents were not analyzed.'];
                continue;
            }
            $parts[] = ['inlineData' => ['mimeType' => $mime, 'data' => (string) ($part['base64'] ?? '')]];
        }
        return $parts;
    }

    private function responseSchema(array $schema): array
    {
        $out = [];
        $type = $schema['type'] ?? null;
        if (is_array($type)) {
            $out['nullable'] = in_array('null', $type, true);
            $type = current(array_values(array_filter($type, static fn($item) => $item !== 'null')));
        }
        if (is_string($type)) $out['type'] = strtoupper($type);
        foreach (['description', 'enum', 'required'] as $key) if (isset($schema[$key])) $out[$key] = $schema[$key];
        if (isset($schema['properties']) && is_array($schema['properties'])) {
            foreach ($schema['properties'] as $key => $value) if (is_array($value)) $out['properties'][$key] = $this->responseSchema($value);
        }
        if (isset($schema['items']) && is_array($schema['items'])) $out['items'] = $this->responseSchema($schema['items']);
        return $out;
    }

    public function parseBatchResponse(array $res, array $messages, array $opts = []): array
    {
        $model = $opts['model'] ?? 'gemini-2.0-flash';
        $parts = (array) ($res['candidates'][0]['content']['parts'] ?? []);
        $text = '';
        $toolCalls = [];
        foreach ($parts as $index => $part) {
            if (!is_array($part)) continue;
            if (is_string($part['text'] ?? null)) $text .= $part['text'];
            if (is_array($part['functionCall'] ?? null)) {
                $function = $part['functionCall'];
                $providerCallId = is_string($function['id'] ?? null) ? $function['id'] : null;
                $toolCalls[] = [
                    'id' => $providerCallId ?? 'gemini-' . $index,
                    'providerCallId' => $providerCallId,
                    'name' => (string) ($function['name'] ?? ''),
                    'arguments' => is_array($function['args'] ?? null) ? $function['args'] : [],
                    'thoughtSignature' => $part['thoughtSignature'] ?? null,
                    'argumentsError' => null,
                ];
            }
        }
        $usage = $res['usageMetadata'] ?? [];
        $hasInputUsage = isset($usage['promptTokenCount']);
        $hasOutputUsage = isset($usage['candidatesTokenCount']);
        $cachedInputTokens = $usage['cachedContentTokenCount']
            ?? $usage['cached_content_token_count']
            ?? $usage['prompt_tokens_details']['cached_tokens']
            ?? $usage['cache_read_input_tokens']
            ?? null;
        return [
            'text' => trim((string) $text),
            'toolCalls' => $toolCalls,
            'inputTokens' => (int) ($hasInputUsage ? $usage['promptTokenCount'] : MockProvider::estimateTokens((string) json_encode(AgentTrace::redact($messages)))),
            'outputTokens' => (int) ($hasOutputUsage ? $usage['candidatesTokenCount'] : MockProvider::estimateTokens((string) $text)),
            'inputTokenSource' => $hasInputUsage ? 'reported' : 'estimated',
            'outputTokenSource' => $hasOutputUsage ? 'reported' : 'estimated',
            'cachedInputTokens' => is_numeric($cachedInputTokens) ? (int) $cachedInputTokens : null,
            'cachedInputTokenSource' => is_numeric($cachedInputTokens) ? 'reported' : 'unavailable',
            'cacheWriteInputTokens' => null,
            'cacheWriteInputTokenSource' => 'unavailable',
            'provider' => 'Google Gemini',
            'model' => $model,
            'finish' => $toolCalls ? 'tool_calls' : (string) ($res['candidates'][0]['finishReason'] ?? 'stop'),
        ];
    }

    public function embed(string $text): array
    {
        return Util::pseudoEmbedding($text); // upgrade: text-embedding-004 call
    }

    public function name(): string
    {
        return 'Google Gemini';
    }
}
