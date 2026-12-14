<?php
declare(strict_types=1);

require_once __DIR__ . '/../src/Services/MamePilotChannelSyncService.php';
require_once __DIR__ . '/../src/Services/AgentPlaygroundToolAgent.php';
require_once __DIR__ . '/../src/Services/Orchestrator.php';

$check = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};

$withReplyContext = new ReflectionMethod(AgentPlaygroundToolAgent::class, 'withReplyContext');
$withReplyContext->setAccessible(true);

$check($withReplyContext->invoke(null, 'Where is my order?', []) === 'Where is my order?', 'Without a reply target the inbound text must stay untouched.');
$check($withReplyContext->invoke(null, 'Where is my order?', ['text' => '   ']) === 'Where is my order?', 'A blank quoted message must not change the inbound text.');
$withQuoted = (string) $withReplyContext->invoke(null, 'Where is my order?', ['text' => 'Your order left the warehouse', 'senderName' => 'the business']);
$check(
    str_contains($withQuoted, 'Where is my order?')
    && str_contains($withQuoted, 'Your order left the warehouse')
    && str_contains($withQuoted, 'the business'),
    'The quoted message and its sender must be passed to the primary agent alongside the reply.'
);
$withoutSender = (string) $withReplyContext->invoke(null, 'ok', ['text' => 'Shipped today']);
$check(str_contains($withoutSender, 'ok') && str_contains($withoutSender, 'Shipped today') && !str_contains($withoutSender, 'from'), 'Reply context without a known sender must still be passed through.');

$replyContext = new ReflectionMethod(Orchestrator::class, 'replyContext');
$replyContext->setAccessible(true);

$check($replyContext->invoke(null, 'messenger', ['text' => 'hi']) === null, 'A message without a reply target has no reply context.');
$check($replyContext->invoke(null, 'messenger', ['replyToMessageId' => 'unknown-mid']) === null, 'An unresolvable quoted message must not invent reply context.');
$check(
    $replyContext->invoke(null, 'whatsapp', ['replyToMessageId' => 'wamid.1', 'quotedText' => 'Is this still available?', 'quotedSenderName' => 'Rahim'])
        === ['messageId' => 'wamid.1', 'text' => 'Is this still available?', 'senderName' => 'Rahim'],
    'Reply metadata supplied by the channel sync must reach the primary agent.'
);
$truncated = $replyContext->invoke(null, 'whatsapp', ['quotedText' => str_repeat('x', 5000)]);
$check($truncated['text'] !== '' && mb_strlen((string) $truncated['text']) <= 1200, 'Quoted message text must stay bounded.');

$check(MamePilotChannelSyncService::quotedMessage('messenger', '   ') === null, 'An empty reply target must not query the channel tables.');
$check(MamePilotChannelSyncService::quotedMessage('whatsapp', 'wamid.unknown') === null, 'An unknown reply target must return no quoted message.');

echo "Reply context checks passed.\n";
