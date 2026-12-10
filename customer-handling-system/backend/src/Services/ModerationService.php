<?php
declare(strict_types=1);

/**
 * Moderation + business rules + handover decisioning.
 * Returns {confidence, decision, rewriteTo?, handoffReason?, failedCase?...}
 */
final class ModerationService
{
    public static function evaluate(string $tenantId, string $question, string $reply, array $sources, array $agentCfg, array $evidenceGaps = [], bool $primaryHandoverRequested = false): array
    {
        $groundedSources = array_values(array_filter($sources, fn($source) => ($source['sourceType'] ?? '') !== 'lookup_gap' && (float) ($source['score'] ?? 0) >= 0.15));
        $confBase = 0.45 + min(0.35, count($groundedSources) * 0.09);
        if (mb_strlen($question) > 12) $confBase += 0.03;
        $confidence = round(min(0.97, $confBase), 2);

        $decision = 'send';
        $handoffReason = null;
        $rewriteTo = null;
        $failedCase = null;
        $failedReason = null;
        $failedCaseStatus = null;

        if ($primaryHandoverRequested) {
            $decision = 'handoff';
            $handoffReason = 'The primary agent requested a handover under the configured conversation policies.';
            $failedCase = true;
            $failedReason = $handoffReason;
            $failedCaseStatus = 'needs_attention';
        }

        if ($decision !== 'handoff' && $evidenceGaps !== []) {
            $confidence = min($confidence, 0.45);
            $clarifyAllowed = $agentCfg['instructions']['askClarifyingQuestions'] ?? true;
            $mustEscalate = ($agentCfg['instructions']['missingInfoStrategy'] ?? '') === 'escalate_immediately'
                || ($agentCfg['instructions']['ambiguousQuestionsStrategy'] ?? '') === 'handover';
            if ($clarifyAllowed && !$mustEscalate) {
                $decision = 'clarify';
            } else {
                $decision = 'handoff';
                $handoffReason = 'Required information could not be verified and clarifying questions are disabled';
            }
        }

        if ($decision !== 'handoff' && $groundedSources === [] && $evidenceGaps === [] && mb_strlen($question) > 6) {
            // Missing knowledge but no explicit rule — clarify rather than hallucinate.
            $strategy = $agentCfg['instructions']['missingInfoStrategy'] ?? 'honest_admission';
            if ($strategy === 'clarify') {
                $decision = 'clarify';
                $confidence = min($confidence, 0.55);
            } elseif ($strategy === 'escalate_immediately') {
                $decision = 'handoff';
                $handoffReason = 'No matching knowledge found';
                $failedCase = true;
                $failedReason = 'Missing knowledge';
                $failedCaseStatus = 'unresolved';
                $confidence = 0.42;
            } else {
                $confidence = 0.45;
                $failedCase = true;
                $failedReason = 'Missing knowledge';
                $failedCaseStatus = 'unresolved';
            }
        }

        return [
            'confidence' => $confidence,
            'decision' => $decision,
            'rewriteTo' => $rewriteTo,
            'handoffReason' => $handoffReason,
            'failedCase' => $failedCase,
            'failedReason' => $failedReason,
            'failedCaseStatus' => $failedCaseStatus ?? 'needs_attention',
        ];
    }
}
