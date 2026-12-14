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

// 8. Every customer_orders query must run against the real schema.
//    That table has no created_at column in either the customer-handling
//    mirror or the production ch_customer_orders migration; referencing it
//    fails with an SQL error while the frontend silently keeps an empty list.
$schemaSql = $read('customer-handling-system/backend/database/schema.sqlite.sql');
$executor = $read('customer-handling-system/backend/src/Services/AgentToolExecutor.php');
$service = $read('customer-handling-system/backend/src/Services/MamePilotService.php');
preg_match('/CREATE TABLE customer_orders \((.*?)\n\);/s', $schemaSql, $tableMatch);
$check(isset($tableMatch[1]), 'The customer_orders table definition could not be located in the schema.');
$check(!str_contains($tableMatch[1], 'created_at'), 'customer_orders has no created_at column; queries must not reference one.');

// The production table is ch_customer_orders, created by the MamePilot
// migration rather than by the customer-handling schema mirror.
$migration = $read('migrations/2026-12-10_customer_handling_ai_workspace.sql');
preg_match('/CREATE TABLE IF NOT EXISTS ch_customer_orders \((.*?)\n\)/s', $migration, $prodMatch);
$check(isset($prodMatch[1]), 'The production ch_customer_orders definition could not be located.');
$notesMigration = $read('migrations/2026-12-12_customer_handling_order_notes.sql');

$columnsOf = static function (string $body, string $notesSql): array {
    $columns = [];
    foreach (preg_split('/\r?\n/', $body) as $line) {
        if (preg_match('/^\s*([a-z_]+)\s+(VARCHAR|DECIMAL|INT|TEXT|DATETIME)\b/i', $line, $m)) $columns[strtolower($m[1])] = true;
    }
    // A later migration adds notes to the production table only.
    if (preg_match_all("/sp_add_col\('ch_customer_orders', '([a-z_]+)'/i", $notesSql, $added)) {
        foreach ($added[1] as $col) $columns[strtolower($col)] = true;
    }
    return $columns;
};
$mirrorColumns = $columnsOf($tableMatch[1], '');
$prodColumns = $columnsOf($prodMatch[1], $notesMigration);
$check($mirrorColumns !== [] && $prodColumns !== [], 'Column parsing produced no columns.');

$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->exec($schemaSql);
$pdo->exec('PRAGMA foreign_keys = OFF');

preg_match("/'(SELECT id, order_number, external_order_id, status, ordered_at\s+FROM customer_orders[^']+)'/s", $controller, $sidebarMatch);
$check(isset($sidebarMatch[1]), 'The sidebar orders query could not be located in InboxController.');
$sidebarSql = $sidebarMatch[1];

preg_match("/'(SELECT id FROM customer_orders WHERE tenant_id = :t AND customer_id = :c ORDER BY [^']+)'/", $executor, $lookupMatch);
$check(isset($lookupMatch[1]), 'The order-status fallback query could not be located in AgentToolExecutor.');
$lookupSql = $lookupMatch[1];

preg_match("/'(SELECT id, order_number, external_order_id, status, ordered_at\s+FROM customer_orders[^']+)'/s", $service, $snapshotMatch);
$check(isset($snapshotMatch[1]), 'The orderActivitySnapshot query could not be located in MamePilotService.');
$snapshotSql = $snapshotMatch[1];

$queries = ['sidebar' => $sidebarSql, 'order-status fallback' => $lookupSql, 'snapshot' => $snapshotSql];
foreach ($queries as $label => $sql) {
    $check(!str_contains($sql, 'created_at'), "The {$label} query must not reference the nonexistent customer_orders.created_at column.");
    // Every selected column must exist in BOTH the mirror and the production table.
    preg_match('/^SELECT\s+(.+?)\s+FROM\s/is', $sql, $selectMatch);
    $check(isset($selectMatch[1]), "The {$label} query has no parseable column list.");
    foreach (explode(',', $selectMatch[1]) as $col) {
        $col = strtolower(trim($col));
        $check(isset($mirrorColumns[$col]), "The {$label} query references customer_orders.{$col}, missing from the customer-handling schema mirror.");
        $check(isset($prodColumns[$col]), "The {$label} query references customer_orders.{$col}, missing from the production ch_customer_orders migration.");
    }
}

$run = static function (string $sql, array $params) use ($pdo): array {
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
};
$check($run($sidebarSql, ['t' => 'tenant-1', 'c' => 'customer-1']) === [], 'The sidebar query must run against the real schema with no orders present.');

// Simulate the row place_order inserts, then require it to come back.
$pdo->exec("INSERT INTO customer_orders (id, order_number, tenant_id, customer_id, external_order_id, items, amount, product_id, quantity, subtotal, shipping_cost, total_amount, delivery_address, notes, timezone, currency_code, idempotency_key, status, ordered_at)
            VALUES ('ord_1', 'ORD-100', 'tenant-1', 'customer-1', 'ORD-100', '1 x Shirt', 25.00, 'prod_1', 1, 25.00, 0.00, 25.00, NULL, NULL, 'Asia/Dhaka', 'BDT', 'key-1', 'confirmed', '2026-12-14 12:00:00')");

$sidebarRows = $run($sidebarSql, ['t' => 'tenant-1', 'c' => 'customer-1']);
$check(count($sidebarRows) === 1, 'A freshly placed order must be returned by the sidebar query.');
$check($sidebarRows[0]['order_number'] === 'ORD-100', 'The sidebar query must expose the placed order number.');
$check($sidebarRows[0]['status'] === 'confirmed', 'The sidebar query must expose the placed order status.');

$lookupRows = $run($lookupSql, ['t' => 'tenant-1', 'c' => 'customer-1']);
$check(count($lookupRows) === 1 && $lookupRows[0]['id'] === 'ord_1', 'The order-status fallback must resolve the same placed order.');

$snapshotRows = $run($snapshotSql, ['tenant_id' => 'tenant-1', 'id' => 'ord_1']);
$check(count($snapshotRows) === 1 && $snapshotRows[0]['ordered_at'] === '2026-12-14 12:00:00', 'orderActivitySnapshot must read the placed order (it feeds the sidebar status, the profile last-order link, the place_order edit disposition and order_status_lookup).');

echo "Inbox sidebar orders contract passed.\n";
