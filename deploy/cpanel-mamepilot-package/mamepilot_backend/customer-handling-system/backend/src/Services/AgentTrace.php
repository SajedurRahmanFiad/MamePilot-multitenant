<?php
declare(strict_types=1);

/** Redacts common customer credentials/contact details from Playground traces. */
final class AgentTrace
{
    public static function redact(mixed $value, ?string $key = null): mixed
    {
        // Token accounting is operational metadata, not an authentication
        // credential. Preserve the explicit usage schema while continuing to
        // redact API keys, bearer tokens, and other secret-bearing fields.
        if ($key !== null && preg_match('/^(?:tokenUsage(?:Summary)?|(?:input|output)(?:Tokens|TokenSource)|cachedInput(?:Tokens|Source)|cacheWriteInput(?:Tokens|Source)|uncachedInput(?:Tokens|Source)|estimatedReusablePrefixTokens|cacheEstimate(?:Method|Confidence)|(?:reported|estimated)(?:Input|Output|CachedInput|CacheWriteInput)Tokens|cachedInputUnknownCalls|cacheWriteUnknownCalls|apiCalls|inputUnknownCalls|outputUnknownCalls|unit)$/i', $key)) {
            if (is_array($value)) {
                $out = [];
                foreach ($value as $childKey => $child) $out[$childKey] = self::redact($child, (string) $childKey);
                return $out;
            }
            return $value;
        }
        if ($key !== null && preg_match('/(?:phone|mobile|email|address|token|secret|password|credential|api.?key|base64|binary|file.?data)/i', $key)) {
            return $value === null || $value === '' ? $value : '[redacted]';
        }
        if (is_array($value)) {
            $out = [];
            foreach ($value as $childKey => $child) $out[$childKey] = self::redact($child, (string) $childKey);
            return $out;
        }
        if (!is_string($value)) return $value;
        $value = preg_replace('/[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/i', '[email redacted]', $value) ?? $value;
        return preg_replace('/(?<!\w)(?:\+?\d[\d\s().-]{7,}\d)(?!\w)/', '[phone redacted]', $value) ?? $value;
    }
}
