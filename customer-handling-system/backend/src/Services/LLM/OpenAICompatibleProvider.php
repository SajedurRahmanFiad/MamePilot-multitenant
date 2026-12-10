<?php
declare(strict_types=1);

/** OpenAI-compatible Chat Completions (also covers Groq/Ollama endpoints). */
final class OpenAICompatibleProvider implements ConcurrentLLMProvider
{
    public function __construct(private string $apiKey, private string $endpointUrl = 'https://api.openai.com/v1', private string $label = 'OpenAI', private bool $reasoningEnabled = false) {}

    public function complete(array $messages, array $opts = []): array
    {
        $request = $this->batchRequest($messages, $opts);
        $response = Http::postJson($request['url'], $request['body'], $request['headers'], $request['timeout']);
        return $this->parseBatchResponse($response, $messages, $opts);
    }

    public function batchRequest(array $messages, array $opts = []): array
    {
        $model = $opts['model'] ?? 'gpt-4o-mini';
        $body = [
            'model' => $model,
            'messages' => array_map(fn($m) => $this->message($m), $messages),
            'temperature' => (float) ($opts['temperature'] ?? 0.3),
        ];
        if (is_numeric($opts['maxTokens'] ?? null)) $body['max_tokens'] = max(64, min(8192, (int) $opts['maxTokens']));
        if (is_array($opts['tools'] ?? null) && $opts['tools'] !== []) {
            $body['tools'] = array_map(static fn(array $tool): array => [
                'type' => 'function',
                'function' => [
                    'name' => (string) ($tool['name'] ?? ''),
                    'description' => (string) ($tool['description'] ?? ''),
                    'parameters' => (array) ($tool['parameters'] ?? ['type' => 'object', 'properties' => []]),
                ],
            ], $opts['tools']);
            $body['tool_choice'] = 'auto';
        }
        if ($this->label === 'OpenAI' && is_array($opts['responseSchema'] ?? null) && preg_match('/^(?:gpt-4o|gpt-4\.1|gpt-5|o[1-4])/', strtolower((string) $model))) {
            $body['response_format'] = ['type' => 'json_schema', 'json_schema' => ['name' => 'structured_response', 'strict' => false, 'schema' => $opts['responseSchema']]];
        }
        if (is_string($opts['cacheSessionId'] ?? null) && $opts['cacheSessionId'] !== '') {
            if ($this->label === 'OpenRouter') $body['session_id'] = $opts['cacheSessionId'];
            elseif ($this->label === 'OpenAI') $body['prompt_cache_key'] = $opts['cacheSessionId'];
        }
        if ($this->label === 'OpenRouter' && $this->reasoningEnabled) $body['reasoning'] = ['enabled' => true];
        if ($this->label === 'OpenRouter' && str_starts_with(strtolower((string) $model), 'anthropic/')) $body['cache_control'] = ['type' => 'ephemeral'];
        return ['url' => rtrim($this->endpointUrl, '/') . '/chat/completions', 'body' => $body, 'headers' => ['Authorization: Bearer ' . $this->apiKey], 'timeout' => max(3, min(45, (int) ($opts['timeoutSeconds'] ?? 45)))];
    }

    private function message(array $message): array
    {
        $role = (string) ($message['role'] ?? 'user');
        $formatted = [
            'role' => $role,
            'content' => $this->content($message['content'] ?? ''),
        ];
        if ($role === 'tool') {
            $formatted['tool_call_id'] = (string) ($message['toolCallId'] ?? '');
            $formatted['name'] = (string) ($message['toolName'] ?? '');
            return $formatted;
        }
        if ($role === 'assistant' && is_array($message['toolCalls'] ?? null)) {
            $formatted['tool_calls'] = array_map(static fn(array $call): array => [
                'id' => (string) ($call['id'] ?? ''),
                'type' => 'function',
                'function' => [
                    'name' => (string) ($call['name'] ?? ''),
                    'arguments' => json_encode($call['arguments'] ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}',
                ],
            ], $message['toolCalls']);
        }
        return $formatted;
    }

    private function content(mixed $content): string|array
    {
        if (!is_array($content)) return (string) $content;
        $parts = [];
        foreach ($content as $part) {
            if (!is_array($part) || ($part['type'] ?? '') !== 'media') {
                if (is_array($part) && is_string($part['text'] ?? null)) $parts[] = ['type' => 'text', 'text' => $part['text']];
                continue;
            }
            $mime = strtolower((string) ($part['mimeType'] ?? 'application/octet-stream'));
            $data = (string) ($part['base64'] ?? '');
            $filename = (string) ($part['fileName'] ?? 'attachment');
            if (str_starts_with($mime, 'image/')) {
                $parts[] = ['type' => 'image_url', 'image_url' => ['url' => 'data:' . $mime . ';base64,' . $data, 'detail' => 'auto']];
            } elseif ($mime === 'application/pdf' && $this->label === 'OpenRouter') {
                $parts[] = ['type' => 'file', 'file' => ['filename' => $filename, 'file_data' => 'data:application/pdf;base64,' . $data]];
            } elseif (str_starts_with($mime, 'audio/') && $this->label === 'OpenRouter') {
                $format = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
                $format = match ($format) { 'oga', 'opus' => 'ogg', 'weba' => 'webm', default => $format };
                if (!in_array($format, ['mp3', 'wav', 'flac', 'm4a', 'ogg', 'webm', 'aac'], true)) {
                    $parts[] = ['type' => 'text', 'text' => "Attachment {$filename} has audio format {$mime} that this OpenRouter audio adapter cannot transmit. Its audio was not analyzed."];
                    continue;
                }
                $parts[] = ['type' => 'input_audio', 'input_audio' => ['data' => $data, 'format' => $format]];
            } elseif (str_starts_with($mime, 'video/') && $this->label === 'OpenRouter') {
                $parts[] = ['type' => 'video_url', 'video_url' => ['url' => 'data:' . $mime . ';base64,' . $data]];
            } elseif (str_starts_with($mime, 'text/') || in_array($mime, ['application/json', 'application/xml', 'application/yaml', 'text/csv'], true)) {
                $decoded = base64_decode($data, true);
                $parts[] = ['type' => 'text', 'text' => "Attachment text ({$filename}):\n" . ($decoded === false ? '[Unable to decode text file]' : $decoded)];
            } else {
                $parts[] = ['type' => 'text', 'text' => "Attachment {$filename} has media type {$mime}, which this configured provider adapter cannot transmit. No content was analyzed."];
            }
        }
        return $parts;
    }

    public function parseBatchResponse(array $res, array $messages, array $opts = []): array
    {
        $model = $opts['model'] ?? 'gpt-4o-mini';
        $responseMessage = (array) ($res['choices'][0]['message'] ?? []);
        $text = $responseMessage['content'] ?? '';
        $toolCalls = [];
        foreach ((array) ($responseMessage['tool_calls'] ?? []) as $call) {
            if (!is_array($call)) continue;
            $function = (array) ($call['function'] ?? []);
            $rawArguments = (string) ($function['arguments'] ?? '{}');
            $arguments = json_decode($rawArguments, true);
            $validArguments = is_array($arguments) && (json_last_error() === JSON_ERROR_NONE);
            $toolCalls[] = [
                'id' => (string) ($call['id'] ?? ''),
                'name' => (string) ($function['name'] ?? ''),
                'arguments' => $validArguments ? $arguments : [],
                'argumentsError' => $validArguments ? null : 'Tool arguments were not valid JSON.',
            ];
        }
        $usage = $res['usage'] ?? [];
        $hasInputUsage = isset($usage['prompt_tokens']);
        $hasOutputUsage = isset($usage['completion_tokens']);
        $cachedInputTokens = $usage['prompt_tokens_details']['cached_tokens']
            ?? $usage['input_tokens_details']['cached_tokens']
            ?? $usage['cache_read_input_tokens']
            ?? $usage['cached_tokens']
            ?? null;
        $cacheWriteTokens = $usage['prompt_tokens_details']['cache_write_tokens']
            ?? $usage['input_tokens_details']['cache_write_tokens']
            ?? $usage['cache_creation_input_tokens']
            ?? $usage['cache_write_input_tokens']
            ?? null;
        return [
            'text' => trim((string) $text),
            'toolCalls' => $toolCalls,
            'inputTokens' => (int) ($hasInputUsage ? $usage['prompt_tokens'] : MockProvider::estimateTokens((string) json_encode(AgentTrace::redact($messages)))),
            'outputTokens' => (int) ($hasOutputUsage ? $usage['completion_tokens'] : MockProvider::estimateTokens((string) $text)),
            'inputTokenSource' => $hasInputUsage ? 'reported' : 'estimated',
            'outputTokenSource' => $hasOutputUsage ? 'reported' : 'estimated',
            'cachedInputTokens' => is_numeric($cachedInputTokens) ? (int) $cachedInputTokens : null,
            'cachedInputTokenSource' => is_numeric($cachedInputTokens) ? 'reported' : 'unavailable',
            'cacheWriteInputTokens' => is_numeric($cacheWriteTokens) ? (int) $cacheWriteTokens : null,
            'cacheWriteInputTokenSource' => is_numeric($cacheWriteTokens) ? 'reported' : 'unavailable',
            'provider' => $this->label,
            'model' => $model,
            'finish' => $toolCalls ? 'tool_calls' : (string) ($res['choices'][0]['finish_reason'] ?? 'stop'),
        ];
    }

    public function embed(string $text): array
    {
        return Util::pseudoEmbedding($text);
    }

    public function name(): string
    {
        return $this->label;
    }
}
