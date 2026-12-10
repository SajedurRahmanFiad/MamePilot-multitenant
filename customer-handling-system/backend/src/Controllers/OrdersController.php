<?php
declare(strict_types=1);

/** Tenant-scoped order listing for the Orders workspace. */
final class OrdersController
{
    public static function index(Request $req): void
    {
        $ctx = $req->auth;
        $ctx->require('read_conversations');
        $tenantId = $ctx->requireTenantId($req);
        $limit = max(1, min(100, Validator::int($req->q('limit'), 50)));
        $offset = max(0, Validator::int($req->q('offset'), 0));
        $status = trim((string) $req->q('status', ''));
        $query = trim((string) $req->q('q', ''));
        $where = ['o.tenant_id = :tenant'];
        $params = ['tenant' => $tenantId];
        if ($status !== '') { $where[] = 'o.status = :status'; $params['status'] = mb_substr($status, 0, 40); }
        if ($query !== '') {
            $where[] = '(o.order_number LIKE :q OR o.external_order_id LIKE :q OR c.name LIKE :q OR c.phone LIKE :q OR p.name LIKE :q OR o.items LIKE :q OR EXISTS (SELECT 1 FROM customer_order_items oi JOIN products ip ON ip.id = oi.product_id AND ip.tenant_id = oi.tenant_id WHERE oi.tenant_id = o.tenant_id AND oi.order_id = o.id AND ip.name LIKE :q))';
            $params['q'] = '%' . mb_substr($query, 0, 100) . '%';
        }
        $clause = implode(' AND ', $where);
        $total = (int) Database::scalar('SELECT COUNT(*) FROM customer_orders o LEFT JOIN customers c ON c.id = o.customer_id AND c.tenant_id = o.tenant_id LEFT JOIN products p ON p.id = o.product_id AND p.tenant_id = o.tenant_id WHERE ' . $clause, $params);
        $rows = Database::fetchAll(
            'SELECT o.id, COALESCE(o.order_number, o.external_order_id) AS order_number, o.customer_id, c.customer_number, c.name AS customer_name, c.phone AS customer_phone,
                    o.product_id, p.name AS product_name, o.items, o.quantity, o.subtotal,
                    o.shipping_cost, COALESCE(o.total_amount, o.amount) AS total_amount,
                    o.currency_code, o.delivery_address, o.timezone, o.status, o.ordered_at
             FROM customer_orders o
             LEFT JOIN customers c ON c.id = o.customer_id AND c.tenant_id = o.tenant_id
             LEFT JOIN products p ON p.id = o.product_id AND p.tenant_id = o.tenant_id
             WHERE ' . $clause . ' ORDER BY o.ordered_at DESC, o.id DESC LIMIT ' . $limit . ' OFFSET ' . $offset,
            $params
        );
        foreach ($rows as &$row) {
            foreach (['subtotal', 'shipping_cost', 'total_amount'] as $field) $row[$field] = $row[$field] === null ? null : (float) $row[$field];
            $row['quantity'] = $row['quantity'] === null ? null : (int) $row['quantity'];
            // DATETIME is intentionally stored in the tenant's selected zone.
            // Returning the local wall time unchanged avoids converting it to
            // the web server's timezone and displaying a false order time.
        }
        unset($row);
        if ($rows) {
            $marks = []; $lineParams = ['tenant' => $tenantId];
            foreach ($rows as $i => $row) { $marks[] = ':o' . $i; $lineParams['o' . $i] = $row['id']; }
            $lines = Database::fetchAll('SELECT oi.order_id, oi.product_id, oi.product_name_snapshot AS product_name, oi.quantity, oi.unit_price, oi.line_total, oi.currency_code FROM customer_order_items oi WHERE oi.tenant_id = :tenant AND oi.order_id IN (' . implode(',', $marks) . ') ORDER BY oi.created_at, oi.id', $lineParams);
            $grouped = [];
            foreach ($lines as $line) { $line['quantity'] = (int) $line['quantity']; $line['unit_price'] = (float) $line['unit_price']; $line['line_total'] = (float) $line['line_total']; $grouped[$line['order_id']][] = $line; }
            foreach ($rows as &$row) $row['line_items'] = $grouped[$row['id']] ?? [];
            unset($row);
        }
        Response::json(['orders' => $rows, 'pagination' => ['total' => $total, 'limit' => $limit, 'offset' => $offset]]);
    }
}
