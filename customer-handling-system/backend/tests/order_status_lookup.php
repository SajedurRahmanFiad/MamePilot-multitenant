<?php
declare(strict_types=1);

require_once __DIR__ . '/../src/Services/MamePilotService.php';
require_once __DIR__ . '/../src/Services/AgentToolExecutor.php';

$check = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};

// Item edits: append before a courier, handoff while a courier holds the order, new order afterwards.
foreach (['Draft', 'Processing', 'Created', 'On Hold', 'Cutting and Sewing', 'Ready', 'confirmed', ''] as $status) {
    $check(MamePilotService::orderEditDisposition($status) === 'append', "Pre-courier status '{$status}' must append items to the existing order.");
}
foreach (['Courier assigned', 'Repair Courier Assigned'] as $status) {
    $check(MamePilotService::orderEditDisposition($status) === 'handoff', "Courier status '{$status}' must hand the edit back to staff.");
}
foreach (['Picked', 'Completed', 'pending_delivered', 'partially_delivered', 'Exchange delivered', 'Returned', 'Cancelled'] as $status) {
    $check(MamePilotService::orderEditDisposition($status) === 'new_order', "Later status '{$status}' must leave the existing order untouched.");
}

$periodOfDayText = new ReflectionMethod(AgentToolExecutor::class, 'periodOfDayText');
$periodOfDayText->setAccessible(true);

$rewrite = static fn(string $text): string => (string) $periodOfDayText->invoke(null, $text, 'Asia/Dhaka');

$check($rewrite('Created by MamePilot on 13 Dec 2026, at 10:45 PM') === 'Created by MamePilot on 13 Dec 2026, at night', 'Night clock times must be reported as night.');
$check($rewrite('Created by MamePilot on 13 Dec 2026, at 10:45 AM') === 'Created by MamePilot on 13 Dec 2026, at morning', 'Morning clock times must be reported as morning.');
$check($rewrite('Marked as delivered by Rahim on 13 Dec 2026 at 12:05 PM.') === 'Marked as delivered by Rahim on 13 Dec 2026 at noon.', 'Midday clock times must be reported as noon.');
$check($rewrite('Picked by Rahim on 13 Dec 2026 at 03:30 PM.') === 'Picked by Rahim on 13 Dec 2026 at afternoon.', 'Afternoon clock times must be reported as afternoon.');
$check($rewrite('Ready by Rahim on 13 Dec 2026 at 07:15 PM.') === 'Ready by Rahim on 13 Dec 2026 at evening.', 'Evening clock times must be reported as evening.');
$check($rewrite('Courier assigned on 13 Dec 2026 at 11:45 PM.') === 'Courier assigned on 13 Dec 2026 at night.', 'Late clock times must be reported as night.');
$check($rewrite('Imported automatically on 2026-12-13T10:00:00+00:00.') === 'Imported automatically on 13 Dec 2026 at afternoon.', 'ISO timestamps must be converted to the tenant period of day.');
$check(!preg_match('/\d{1,2}:\d{2}\s*(AM|PM)?/i', $rewrite('Courier assigned on 2026-12-13T22:45:00Z and on 13 Dec 2026, at 10:45 PM')), 'No clock time may survive in a rewritten timeline entry.');
$check($rewrite('Courier assigned on 2026-12-13T22:45:00Z.') === 'Courier assigned on 14 Dec 2026 at night.', 'UTC stamps must be converted into tenant-local time before rewriting.');

$orderTimeline = new ReflectionMethod(AgentToolExecutor::class, 'orderTimeline');
$orderTimeline->setAccessible(true);
$timeline = $orderTimeline->invoke(null, [
    'history' => [
        'created' => 'Created by MamePilot on 13 Dec 2026, at 10:45 PM',
        'completed' => 'Marked as delivered by Rahim on 12 Dec 2026 at 09:30 AM.',
    ],
    'order_number' => 'ORD-7',
    'status' => 'Completed',
    'created_at' => '',
], 'Asia/Dhaka');
$check($timeline === [
    'Marked as delivered by Rahim on 12 Dec 2026 at morning.',
    'Created by MamePilot on 13 Dec 2026, at night',
], 'The timeline must be chronological and free of exact clock times.');

$lookupValidator = new ReflectionMethod(AgentToolExecutor::class, 'validateOrderStatusLookupInput');
$lookupValidator->setAccessible(true);
$check($lookupValidator->invoke(null, []) === [], 'Order status lookup must accept an empty read request.');
$check($lookupValidator->invoke(null, ['order_reference' => ' ORD-7 ', 'phone' => ' 01712345678 ']) === ['order_reference' => 'ORD-7', 'phone' => '01712345678'], 'Order status lookup must trim an order reference and phone.');
$invalidReferenceRejected = false;
try { $lookupValidator->invoke(null, ['order_reference' => str_repeat('x', 101)]); }
catch (InvalidArgumentException) { $invalidReferenceRejected = true; }
$check($invalidReferenceRejected, 'Order status lookup must reject an oversized order reference.');
$check(!AgentToolExecutor::isWriteTool('order_status_lookup'), 'Order status lookup must stay read-only.');
$check(AgentToolExecutor::isWriteTool('place_order'), 'place_order must remain a write tool.');

echo "Order status lookup contract passed.\n";
