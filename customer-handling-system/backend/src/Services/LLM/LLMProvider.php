<?php
declare(strict_types=1);

/** Provider-agnostic LLM contract. */
interface LLMProvider
{
    /**
     * @param array $messages Provider-neutral messages; tool calls/results and multimodal content are normalized by adapters.
     * @param array $opts {model, temperature, tools?}; providers choose their native output allowance.
     * @return array{text:string,toolCalls?:array,inputTokens:int,outputTokens:int,inputTokenSource?:string,outputTokenSource?:string,provider:string,model:string,finish:string}
     */
    public function complete(array $messages, array $opts = []): array;

    public function embed(string $text): array;

    public function name(): string;
}

/** Provider adapter that can expose independent requests to the cURL multi executor. */
interface ConcurrentLLMProvider extends LLMProvider
{
    public function batchRequest(array $messages, array $opts = []): array;
    public function parseBatchResponse(array $response, array $messages, array $opts = []): array;
}
