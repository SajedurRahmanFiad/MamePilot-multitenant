<?php
declare(strict_types=1);

/**
 * Inbox sidebar contract: the conversation sidebar must expose recent orders
 * with live status through GET /inbox/orders, and must no longer render the
 * removed Reply status / Reply window / Last activity rows.
 */

$root = dirname(__DIR__, 3);

$check = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};

$read = static function (string $relative) use ($root): string {
    $path = $root . '/' . $relative;
    if (!is_file($path)) throw new RuntimeException('Missing file: ' . $relative);
    return (string) file_get_contents($path);
};

// 1. The route is registered for the authenticated inbox API group.
$routes = $read('customer-handling-system/backend/routes/api.php');
$check(
    str_contains($routes, "\$r->get('/inbox/orders', [InboxController::class, 'orders'])"),
    'GET /inbox/orders must be routed to InboxController::orders.'
);

// 2. The controller action exists and returns live root status plus a link.
$controller = $read('customer-handling-system/backend/src/Controllers/InboxController.php');
$check(str_contains($controller, 'public static function orders(Request $req): void'), 'InboxController::orders must exist.');
$check(str_contains($controller, 'MamePilotService::orderActivitySnapshot'), 'The orders payload must read the live MamePilot status snapshot.');
$check(str_contains($controller, "'/#/orders/' . rawurlencode(\$rootId)"), 'Each order link must target the order details route /#/orders/<id>.');

// 3. The snapshot carries the root order number used as the displayed label.
$snapshot = $read('customer-handling-system/backend/src/Services/MamePilotService.php');
$check(str_contains($snapshot, "'root_order_number' =>"), 'orderActivitySnapshot must expose the root order number.');

// 4. The sidebar renders the Orders section with linked numbers and status.
$inbox = $read('pages/Inbox.tsx');
$check(str_contains($inbox, '>Orders</h4>'), 'The sidebar must render an Orders section.');
$check(str_contains($inbox, 'href={order.url}'), 'Order numbers must be clickable links.');
$check(str_contains($inbox, '{order.status ||'), 'Each order must show its status below the number.');
$check(str_contains($inbox, 'fetchInboxOrders('), 'The sidebar must fetch orders from the API.');
$check(str_contains($inbox, 'window.setInterval(() => void load(), 5000)'), 'Order statuses must refresh on the existing 5 second poll.');

// 5. The removed rows are gone from the sidebar.
foreach (['Reply status', 'Reply window', '>Last activity<'] as $removed) {
    $check(!str_contains($inbox, $removed), 'The sidebar must not render the removed row: ' . $removed);
}

// 6. The Messenger PSID / WhatsApp waId renders directly under the channel label.
$check(
    str_contains($inbox, '{channelLabel(selected.channel)}</p>{channelId && <p'),
    'The channel ID must render immediately below the channel label under the customer name.'
);

// 7. The Special note stays wired to the conversation profile summary.
$check(str_contains($inbox, 'profile?.profile.profile_summary'), 'The Special note must bind to profile_summary.');

echo "Inbox sidebar orders contract passed.\n";
