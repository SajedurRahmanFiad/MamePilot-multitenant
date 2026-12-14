<?php
declare(strict_types=1);

/** Direct adapters to the active MamePilot tenant database and services. */
final class MamePilotService
{
    public static function listProducts(string $tenantId): array
    {
        return array_map(static function (array $product): array {
            return [
                'id' => $product['id'],
                'mamepilotProductId' => $product['id'],
                'sku' => $product['sku'],
                'name' => $product['name'],
                'description' => $product['description'],
                'category' => $product['category'],
                'variants' => $product['variants'],
                'price' => $product['price'],
                'salePrice' => $product['price'],
                'currency' => $product['currency'],
                'discountedPrice' => null,
                'inventoryStatus' => $product['inventory_status'],
                'stockCount' => $product['stock_count'],
                'imageUrl' => $product['image_url'],
                'imageUrls' => $product['gallery'] ?? [],
                'imageDescription' => null,
                'shippingRestrictions' => null,
                'warrantyInfo' => null,
                'productUrl' => null,
                'isActive' => true,
                'updatedAt' => $product['updated_at'],
            ];
        }, self::catalogueProducts($tenantId));
    }

    /**
     * Read active inventory from the MamePilot tenant database.
     * Child app tables store AI configuration, not a second product catalogue.
     */
    public static function catalogueProducts(string $tenantId, array $productIds = []): array
    {
        self::assertTenant($tenantId);
        $params = [];
        $filter = '';
        if ($productIds !== []) {
            $marks = [];
            foreach (array_values(array_unique(array_filter($productIds, 'is_string'))) as $index => $productId) {
                if ($productId === '') continue;
                $key = 'product_' . $index;
                $marks[] = ':' . $key;
                $params[':' . $key] = $productId;
            }
            if ($marks === []) return [];
            $filter = ' AND id IN (' . implode(',', $marks) . ')';
        }

        $rows = self::rootDatabase()->fetchAll(
            'SELECT id, name, sku, image, description, gallery, category, sale_price, stock, notes, dynamic_pricing, updated_at
             FROM products WHERE deleted_at IS NULL' . $filter
                . ($productIds === [] ? ' ORDER BY updated_at DESC, name ASC LIMIT 500' : ' ORDER BY name ASC'),
            $params
        );
        $currency = (string) (Database::scalar(
            'SELECT currency_code FROM tenants WHERE id = :id',
            ['id' => $tenantId]
        ) ?: 'BDT');

        return array_map(static function (array $row) use ($currency): array {
            $stock = (float) ($row['stock'] ?? 0);
            return [
                'id' => (string) $row['id'],
                'sku' => (string) ($row['sku'] ?? ''),
                'name' => (string) $row['name'],
                'description' => (string) ($row['description'] ?? ''),
                'image_description' => null,
                'category' => (string) ($row['category'] ?? ''),
                'variants' => Database::decodeJson(isset($row['dynamic_pricing']) ? (string) $row['dynamic_pricing'] : null) ?? [],
                'price' => (float) ($row['sale_price'] ?? 0),
                'discounted_price' => null,
                'currency' => $currency,
                'inventory_status' => $stock > 0 ? 'In Stock' : 'Out of Stock',
                'stock_count' => (int) max(0, $stock),
                'image_url' => (string) ($row['image'] ?? ''),
                'image_urls' => array_values(array_filter((array) (json_decode((string) ($row['gallery'] ?? '[]'), true) ?: []))),
                'warranty_info' => null,
                'shipping_restrictions' => null,
                'product_url' => null,
                'is_active' => true,
                'mamepilot_product_id' => (string) $row['id'],
                'updated_at' => (string) ($row['updated_at'] ?? ''),
            ];
        }, $rows);
    }

    public static function importOrMergeProducts(string $tenantId, bool $mergeDuplicates): array
    {
        throw new LogicException('Product catalogue changes must be made in MamePilot.');
    }

    public static function searchCustomerCandidates(string $tenantId, string $query): array
    {
        self::assertTenant($tenantId);
        $query = trim(mb_substr($query, 0, 500));
        if ($query === '') return [];

        $digits = preg_replace('/\D+/', '', $query) ?? '';
        $email = filter_var($query, FILTER_VALIDATE_EMAIL) ? strtolower($query) : '';
        $conditions = [];
        $localConditions = [];
        $params = [':tenant_id' => $tenantId];
        if (strlen($digits) >= 7 && strlen($digits) <= 15) {
            $conditions[] = '(c.phone LIKE :phone_suffix OR c.id LIKE :customer_id)';
            $localConditions[] = '(ch.phone LIKE :phone_suffix OR ch.id LIKE :customer_id)';
            $params[':phone_suffix'] = '%' . substr($digits, -8);
            $params[':customer_id'] = '%' . $query . '%';
        } elseif ($email !== '') {
            $conditions[] = 'LOWER(ch.email) = :email';
            $localConditions[] = 'LOWER(ch.email) = :email';
            $params[':email'] = $email;
        } else {
            $terms = preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($query), -1, PREG_SPLIT_NO_EMPTY) ?: [];
            $terms = array_slice(array_values(array_unique(array_filter($terms, static fn(string $term): bool => mb_strlen($term) >= 2))), 0, 8);
            foreach ($terms as $index => $term) {
                $key = ':term_' . $index;
                $conditions[] = 'CONVERT(CONCAT_WS(\' \', c.id, c.name, c.phone, c.address, ch.customer_number, ch.city, ch.email) USING utf8mb4) COLLATE utf8mb4_unicode_ci LIKE ' . $key;
                $localConditions[] = 'CONVERT(CONCAT_WS(\' \', ch.id, ch.name, ch.phone, ch.delivery_address, ch.customer_number, ch.city, ch.email) USING utf8mb4) COLLATE utf8mb4_unicode_ci LIKE ' . $key;
                $params[$key] = '%' . $term . '%';
            }
        }
        if ($conditions === []) return [];

        $database = self::rootDatabase();
        $rows = $database->fetchAll(
            'SELECT c.id AS id, c.id AS mamepilot_customer_id,
                    COALESCE(ch.customer_number, \'\') AS customer_number,
                    c.name, c.phone, COALESCE(ch.email, \'\') AS email,
                    COALESCE(ch.city, \'\') AS city,
                    COALESCE(ch.delivery_address, c.address, \'\') AS address
             FROM customers c
             LEFT JOIN ch_mamepilot_record_links link
               ON link.tenant_id = :tenant_id AND link.resource_type = \'customer\' AND link.external_id = c.id
             LEFT JOIN ch_customers ch
               ON ch.tenant_id = link.tenant_id AND ch.id = link.local_id
             WHERE c.deleted_at IS NULL AND (' . implode(' OR ', $conditions) . ')
             ORDER BY c.created_at DESC, c.id ASC
             LIMIT 100',
            $params
        );
        $localRows = $database->fetchAll(
            'SELECT ch.id AS id, \'\' AS mamepilot_customer_id, ch.customer_number,
                    ch.name, ch.phone, ch.email, ch.city, ch.delivery_address AS address
             FROM ch_customers ch
             LEFT JOIN ch_mamepilot_record_links link
               ON link.tenant_id = ch.tenant_id AND link.resource_type = \'customer\' AND link.local_id = ch.id
             WHERE ch.tenant_id = :tenant_id AND link.local_id IS NULL
               AND (' . implode(' OR ', $localConditions) . ')
             ORDER BY ch.created_at DESC, ch.id ASC
             LIMIT 100',
            $params
        );
        $rows = array_merge($rows, $localRows);

        $candidates = [];
        foreach ($rows as $row) {
            $id = trim((string) ($row['id'] ?? ''));
            if ($id === '') continue;
            $candidates[$id] = [
                'id' => $id,
                'mamepilot_customer_id' => (string) ($row['mamepilot_customer_id'] ?? ''),
                'customer_number' => (string) ($row['customer_number'] ?? ''),
                'name' => (string) ($row['name'] ?? ''),
                'phone' => (string) ($row['phone'] ?? ''),
                'email' => (string) ($row['email'] ?? ''),
                'city' => (string) ($row['city'] ?? ''),
                'address' => (string) ($row['address'] ?? ''),
            ];
        }
        return array_values($candidates);
    }

    public static function findCustomerByPhone(string $tenantId, string $phone): ?array
    {
        self::assertTenant($tenantId);
        $digits = preg_replace('/\D+/', '', $phone) ?? '';
        if (strlen($digits) < 7 || strlen($digits) > 15) return null;

        $rows = self::rootDatabase()->fetchAll(
            'SELECT id, name, phone FROM customers
             WHERE deleted_at IS NULL AND phone LIKE :suffix
             ORDER BY created_at DESC
             LIMIT 100',
            [':suffix' => '%' . substr($digits, -8)]
        );
        foreach ($rows as $row) {
            $storedDigits = preg_replace('/\D+/', '', (string) ($row['phone'] ?? '')) ?? '';
            if ($storedDigits === $digits) {
                return ['id' => (string) $row['id'], 'name' => (string) ($row['name'] ?? '')];
            }
        }
        return null;
    }

    public static function ensureLocalCustomer(string $tenantId, string $mamePilotCustomerId, bool $dryRun = false): string
    {
        self::assertTenant($tenantId);
        $rootCustomer = self::rootDatabase()->fetchOne(
            'SELECT id, name, phone, address FROM customers WHERE id = :id AND deleted_at IS NULL LIMIT 1',
            [':id' => $mamePilotCustomerId]
        );
        if ($rootCustomer === null) {
            throw new RuntimeException('Customer is not available in this tenant.');
        }
        $phoneDigits = preg_replace('/\D+/', '', (string) ($rootCustomer['phone'] ?? '')) ?? '';

        $link = Database::fetchOne(
            'SELECT local_id FROM mamepilot_record_links
             WHERE tenant_id = :tenant_id AND resource_type = \'customer\' AND external_id = :external_id
             LIMIT 1',
            ['tenant_id' => $tenantId, 'external_id' => $mamePilotCustomerId]
        );
        if ($link !== null) {
            $localId = (string) $link['local_id'];
            $localCustomer = Database::fetchOne(
                'SELECT id FROM customers WHERE tenant_id = :tenant_id AND id = :id',
                ['tenant_id' => $tenantId, 'id' => $localId]
            );
            if ($localCustomer !== null) {
                if (!$dryRun) {
                    $updates = ['name' => mb_substr((string) $rootCustomer['name'], 0, 160)];
                    if ($phoneDigits !== '' && strlen($phoneDigits) <= 32) $updates['phone'] = $phoneDigits;
                    if (trim((string) ($rootCustomer['address'] ?? '')) !== '') $updates['delivery_address'] = $rootCustomer['address'];
                    Database::update('customers', $updates, 'tenant_id = :tenant_id AND id = :id', ['tenant_id' => $tenantId, 'id' => $localId]);
                }
                return $localId;
            }
        }
        if ($dryRun) {
            return 'preview_cus_' . substr(hash('sha256', $tenantId . ':' . $mamePilotCustomerId), 0, 16);
        }

        $externalId = 'mamepilot_' . substr(hash('sha256', $mamePilotCustomerId), 0, 64);
        $existingByExternalId = Database::fetchOne(
            'SELECT id FROM customers WHERE tenant_id = :tenant_id AND external_id = :external_id',
            ['tenant_id' => $tenantId, 'external_id' => $externalId]
        );
        $localId = $existingByExternalId !== null
            ? (string) $existingByExternalId['id']
            : ($link !== null ? (string) $link['local_id'] : Util::id('cus'));
        Database::transaction(static function () use ($tenantId, $localId, $externalId, $rootCustomer, $phoneDigits, $mamePilotCustomerId): void {
            $existing = Database::fetchOne(
                'SELECT id FROM customers WHERE tenant_id = :tenant_id AND external_id = :external_id',
                ['tenant_id' => $tenantId, 'external_id' => $externalId]
            );
            if ($existing === null) {
                Database::insert('customers', [
                    'id' => $localId,
                    'tenant_id' => $tenantId,
                    'customer_number' => null,
                    'name' => mb_substr((string) $rootCustomer['name'], 0, 160),
                    'phone' => $phoneDigits !== '' && strlen($phoneDigits) <= 32 ? $phoneDigits : null,
                    'email' => null,
                    'city' => null,
                    'delivery_address' => $rootCustomer['address'] ?? null,
                    'external_id' => $externalId,
                    'channel' => 'whatsapp',
                    'language' => 'Bangla',
                    'total_orders' => 0,
                    'total_spent' => 0,
                    'created_at' => Database::now(),
                ]);
            }
            self::saveRecordLink($tenantId, 'customer', $localId, $mamePilotCustomerId);
        });

        $localCustomer = Database::fetchOne(
            'SELECT id FROM customers WHERE tenant_id = :tenant_id AND id = :id',
            ['tenant_id' => $tenantId, 'id' => $localId]
        );
        if ($localCustomer === null) {
            $linked = Database::fetchOne(
                'SELECT local_id FROM mamepilot_record_links
                 WHERE tenant_id = :tenant_id AND resource_type = \'customer\' AND external_id = :external_id
                 LIMIT 1',
                ['tenant_id' => $tenantId, 'external_id' => $mamePilotCustomerId]
            );
            if ($linked === null) throw new RuntimeException('Customer could not be linked to the tenant workspace.');
            return (string) $linked['local_id'];
        }
        return (string) $localCustomer['id'];
    }

    public static function mergeSelectedProducts(string $tenantId, array $pairs): array
    {
        throw new LogicException('Product catalogue changes must be made in MamePilot.');
    }

    public static function channelStatuses(string $tenantId): array
    {
        self::assertTenant($tenantId);

        $database = self::rootDatabase();
        $auth = self::rootAuth();
        $config = self::rootConfig();
        $messenger = (new \App\MessengerApi($database, $auth, $config))->fetchMessengerSettings();
        $whatsapp = (new \App\WhatsAppApi($database, $auth, $config))->fetchWhatsAppSettings();
        $whatsappStatus = (string) ($whatsapp['connectionStatus'] ?? 'disconnected');

        return [
            'messenger' => !empty($messenger['configured']) ? 'connected' : 'disconnected',
            'whatsapp' => $whatsappStatus === 'cloud_api_only' ? 'connected' : $whatsappStatus,
        ];
    }

    public static function syncCustomer(string $tenantId, string $customerId): ?string
    {
        self::assertTenant($tenantId);
        $customer = Database::fetchOne(
            'SELECT id, name, phone, delivery_address FROM customers WHERE tenant_id = :tenant_id AND id = :id',
            ['tenant_id' => $tenantId, 'id' => $customerId]
        );
        if ($customer === null) {
            throw new RuntimeException('Customer could not be loaded for MamePilot.');
        }

        $link = self::recordLink($tenantId, 'customer', $customerId);
        $params = ['name' => (string) $customer['name']];
        if (trim((string) ($customer['phone'] ?? '')) !== '') $params['phone'] = (string) $customer['phone'];
        if (trim((string) ($customer['delivery_address'] ?? '')) !== '') $params['address'] = (string) $customer['delivery_address'];
        $rootCustomerId = 'chcus_' . substr(hash('sha256', $tenantId . ':customer:' . $customerId), 0, 56);
        $rootDatabase = self::rootDatabase();
        // A stored record link can outlive the MamePilot row it points at: the
        // customer may be soft-deleted in MamePilot, or the tenant database may
        // have been re-provisioned. MasterDataApi::updateCustomer() throws
        // "Customer not found." for a missing/deleted row, which failed both
        // upsert_customer and place_order. Only trust a target that still exists.
        $liveRootId = static function (string $id) use ($rootDatabase): ?string {
            $id = trim($id);
            if ($id === '' || str_starts_with($id, 'temp-')) return null;
            $row = $rootDatabase->fetchOne(
                'SELECT id FROM customers WHERE id = :id AND deleted_at IS NULL LIMIT 1',
                [':id' => $id]
            );
            return $row ? (string) $row['id'] : null;
        };
        $linkId = $link !== null ? $liveRootId($link) : null;
        $deterministicId = $liveRootId($rootCustomerId);
        $api = self::masterDataApi();

        $result = null;
        $updateId = $linkId ?? $deterministicId;
        if ($updateId !== null) {
            try {
                $result = $api->updateCustomer(['id' => $updateId, 'updates' => $params]);
            } catch (Throwable $error) {
                // The row vanished between the existence check and the write.
                if (!str_contains($error->getMessage(), 'Customer not found.')) throw $error;
            }
        }
        if ($result === null) {
            // A soft-deleted row can still occupy the deterministic ID, so only
            // reuse it when it is genuinely free; otherwise let MamePilot mint one.
            $createId = $rootCustomerId;
            if ($deterministicId === null && $rootDatabase->fetchOne(
                'SELECT id FROM customers WHERE id = :id LIMIT 1',
                [':id' => $rootCustomerId]
            ) !== null) {
                $createId = null;
            }
            $result = $api->createCustomer($params + ['id' => $createId]);
        }
        $rootId = trim((string) ($result['id'] ?? ''));
        if ($rootId === '') {
            throw new RuntimeException('MamePilot customer service did not return a customer ID.');
        }
        self::saveRecordLink($tenantId, 'customer', $customerId, $rootId);
        return $rootId;
    }

    public static function isAppendableOrderStatus(string $status): bool
    {
        return in_array(trim($status), ['Draft', 'Processing'], true);
    }

    public static function selectAppendableOrder(array $orders): ?array
    {
        foreach ($orders as $order) {
            if (!is_array($order) || !self::isAppendableOrderStatus((string) ($order['status'] ?? ''))) continue;
            return $order;
        }
        return null;
    }

    public static function statusForExistingOrder(?array $existingOrder): string
    {
        $status = trim((string) ($existingOrder['status'] ?? ''));
        return $status !== '' ? $status : 'Draft';
    }

    /**
     * How an item edit must treat an order that already exists in MamePilot:
     *  - append    : the order is still being prepared (before a courier holds it), so requested items are added in place;
     *  - handoff   : a courier already holds the order, so nothing may change without staff;
     *  - new_order : the order moved past the courier stage, so it stays untouched and a new order is created.
     */
    public static function orderEditDisposition(string $status): string
    {
        $status = trim($status);
        if ($status === '') return 'append';
        if (stripos($status, 'courier') !== false) return 'handoff';
        $normalized = strtolower($status);
        if (in_array($normalized, ['draft', 'processing', 'created', 'on hold', 'cutting and sewing', 'ready', 'confirmed', 'pending'], true)) {
            return 'append';
        }
        return 'new_order';
    }

    /**
     * Root MamePilot status plus activity history for one local order.
     * Returns null only when the local order itself is unknown.
     */
    public static function orderActivitySnapshot(string $tenantId, string $localOrderId): ?array
    {
        self::assertTenant($tenantId);
        $order = Database::fetchOne(
            'SELECT id, order_number, external_order_id, status, ordered_at, created_at
             FROM customer_orders WHERE tenant_id = :tenant_id AND id = :id',
            ['tenant_id' => $tenantId, 'id' => $localOrderId]
        );
        if ($order === null) return null;

        $rootOrderId = self::recordLink($tenantId, 'order', (string) $order['id'])
            ?: trim((string) ($order['external_order_id'] ?? ''));
        $root = null;
        if ($rootOrderId !== '') {
            try {
                $fetched = self::operationsApiForAgentPersona($tenantId)->fetchOrderById(['id' => $rootOrderId]);
                $root = is_array($fetched) ? $fetched : null;
            } catch (Throwable) {
                $root = null;
            }
        }
        $rootStatus = trim((string) ($root['status'] ?? ''));
        $orderNumber = trim((string) ($order['order_number'] ?? ''));

        return [
            'order_id' => (string) $order['id'],
            'order_number' => $orderNumber !== '' ? $orderNumber : (string) ($order['external_order_id'] ?? ''),
            'root_order_number' => trim((string) ($root['orderNumber'] ?? '')),
            'root_order_id' => $root !== null ? (string) $root['id'] : $rootOrderId,
            'status' => $rootStatus !== '' ? $rootStatus : trim((string) ($order['status'] ?? '')),
            'history' => is_array($root['history'] ?? null) ? $root['history'] : [],
            'created_at' => (string) ($root['createdAt'] ?? $order['ordered_at'] ?? $order['created_at'] ?? ''),
            'created_by' => trim((string) ($root['creatorName'] ?? '')) !== ''
                ? (string) $root['creatorName']
                : (string) ($root['createdBy'] ?? ''),
            'root_order_found' => $root !== null,
        ];
    }

    public static function findAppendableOrder(string $tenantId, string $customerId): ?array
    {
        self::assertTenant($tenantId);
        $rootCustomerId = self::syncCustomer($tenantId, $customerId);
        if ($rootCustomerId === null) return null;
        $orders = self::operationsApiForAgentPersona($tenantId)->fetchOrdersByCustomerId(['customerId' => $rootCustomerId]);
        $selected = self::selectAppendableOrder($orders);
        if ($selected === null) return null;
        $rootOrderId = trim((string) ($selected['id'] ?? ''));
        if ($rootOrderId === '') return null;
        $localOrderId = self::ensureLocalOrder($tenantId, $customerId, $rootOrderId, $selected);
        return [
            'order_id' => $localOrderId,
            'mamepilot_order_id' => $rootOrderId,
            'status' => (string) ($selected['status'] ?? ''),
        ];
    }

    public static function syncOrder(string $tenantId, string $orderId): ?string
    {
        self::assertTenant($tenantId);
        $order = Database::fetchOne(
            'SELECT * FROM customer_orders WHERE tenant_id = :tenant_id AND id = :id',
            ['tenant_id' => $tenantId, 'id' => $orderId]
        );
        if ($order === null) {
            throw new RuntimeException('Order could not be loaded for MamePilot.');
        }

        $customerId = self::syncCustomer($tenantId, (string) $order['customer_id']);
        if ($customerId === null) {
            throw new RuntimeException('Customer could not be linked to MamePilot.');
        }

        $lines = Database::fetchAll(
            'SELECT oi.quantity, oi.unit_price, oi.product_id AS mamepilot_product_id
             FROM customer_order_items oi
             WHERE oi.tenant_id = :tenant_id AND oi.order_id = :order_id',
            ['tenant_id' => $tenantId, 'order_id' => $orderId]
        );
        if ($lines === []) {
            throw new RuntimeException('Order has no product lines to send to MamePilot.');
        }

        $items = [];
        foreach ($lines as $line) {
            $productId = trim((string) ($line['mamepilot_product_id'] ?? ''));
            if ($productId === '') {
                throw new RuntimeException('An order product is not linked to the MamePilot catalogue.');
            }
            $quantity = (int) $line['quantity'];
            $rate = round((float) $line['unit_price'], 2);
            $items[] = [
                'productId' => $productId,
                'quantity' => $quantity,
                'rate' => $rate,
                'amount' => round($quantity * $rate, 2),
            ];
        }

        $subtotal = round((float) ($order['subtotal'] ?? $order['amount']), 2);
        $shipping = round((float) ($order['shipping_cost'] ?? 0), 2);
        $payload = [
            'id' => 'chord_' . substr(hash('sha256', $tenantId . ':order:' . $orderId), 0, 56),
            'customerId' => $customerId,
            'status' => 'Draft',
            'orderDate' => substr((string) $order['ordered_at'], 0, 10),
            'items' => $items,
            'subtotal' => $subtotal,
            'discount' => 0,
            'shipping' => $shipping,
            'total' => round((float) ($order['total_amount'] ?? $order['amount']), 2),
            'notes' => self::syncOrderNotes($order),
        ];

        $link = self::recordLink($tenantId, 'order', $orderId);
        $api = self::operationsApiForAgentPersona($tenantId);
        $rootOrderId = $link ?? (string) $payload['id'];
        $rootOrderExists = self::rootDatabase()->fetchOne(
            'SELECT id FROM orders WHERE id = :id LIMIT 1',
            [':id' => $rootOrderId]
        );
        if ($link !== null || $rootOrderExists !== null) {
            $payload['id'] = $rootOrderId;
            $existingRoot = $api->fetchOrderById(['id' => $rootOrderId]);
            $payload['status'] = self::statusForExistingOrder(is_array($existingRoot) ? $existingRoot : null);
            $api->updateOrder(['id' => $rootOrderId, 'updates' => $payload]);
            self::saveRecordLink($tenantId, 'order', $orderId, $rootOrderId);
            return $rootOrderId;
        }

        $created = $api->createOrder($payload);
        $rootId = trim((string) ($created['id'] ?? ''));
        if ($rootId === '') {
            throw new RuntimeException('MamePilot order service did not return an order ID.');
        }
        self::saveRecordLink($tenantId, 'order', $orderId, $rootId);
        return $rootId;
    }

    public static function cancelOrder(string $tenantId, string $orderId, string $idempotencyKey, bool $dryRun = false): array
    {
        self::assertTenant($tenantId);
        $order = Database::fetchOne(
            'SELECT id, external_order_id FROM customer_orders WHERE tenant_id = :t AND id = :id',
            ['t' => $tenantId, 'id' => $orderId]
        );
        if (!$order) throw new RuntimeException('Order was not found in this tenant');

        $prior = Database::fetchOne(
            'SELECT changes FROM customer_order_updates WHERE tenant_id = :t AND idempotency_key = :k',
            ['t' => $tenantId, 'k' => $idempotencyKey]
        );
        if ($prior) {
            return [
                'cancelled' => true,
                'replayed' => true,
                'action' => 'replayed',
                'message' => 'This order cancellation was already recorded.',
                'handoff' => false,
                'handoff_text' => '',
                'changes' => Database::decodeJson($prior['changes']) ?? [],
            ];
        }

        $rootOrderId = self::recordLink($tenantId, 'order', $orderId)
            ?: trim((string) ($order['external_order_id'] ?? ''));
        if ($rootOrderId === '') throw new RuntimeException('The order does not have a linked MamePilot order');

        $api = self::operationsApiForAgentPersona($tenantId);
        $rootOrder = $api->fetchOrderById(['id' => $rootOrderId]);
        if (!is_array($rootOrder)) throw new RuntimeException('The linked MamePilot order was not found');
        $status = trim((string) ($rootOrder['status'] ?? ''));
        if ($status === 'Cancelled') {
            Database::update('customer_orders', ['status' => 'cancelled'], 'id = :id AND tenant_id = :t', ['id' => $orderId, 't' => $tenantId]);
            return [
                'cancelled' => true,
                'replayed' => true,
                'action' => 'replayed',
                'message' => 'This order is already cancelled.',
                'handoff' => false,
                'handoff_text' => '',
            ];
        }

        if (!self::isCancellableOrderStatus($status)) {
            $handoffText = "This order has already reached {$status}. Cancellation now requires staff review; a team member will review it and contact you.";
            return [
                'cancelled' => false,
                'replayed' => false,
                'action' => 'handoff',
                'message' => $handoffText,
                'handoff' => true,
                'handoff_text' => $handoffText,
            ];
        }

        if ($dryRun) {
            return [
                'cancelled' => false,
                'replayed' => false,
                'action' => 'simulated',
                'message' => 'Order cancellation preview completed without writing data.',
                'handoff' => false,
                'handoff_text' => '',
            ];
        }

        $api->updateOrder(['id' => $rootOrderId, 'updates' => ['status' => 'Cancelled']]);
        Database::transaction(static function () use ($tenantId, $orderId, $idempotencyKey): void {
            Database::update('customer_orders', ['status' => 'cancelled'], 'id = :id AND tenant_id = :t', ['id' => $orderId, 't' => $tenantId]);
            Database::insert('customer_order_updates', [
                'id' => Util::id('ou'),
                'tenant_id' => $tenantId,
                'order_id' => $orderId,
                'idempotency_key' => $idempotencyKey,
                'changes' => Database::json(['status' => 'cancelled']),
                'created_at' => Database::now(),
            ]);
        });
        return [
            'cancelled' => true,
            'replayed' => false,
            'action' => 'cancelled',
            'message' => 'The order was cancelled successfully.',
            'handoff' => false,
            'handoff_text' => '',
        ];
    }

    private static function isCancellableOrderStatus(string $status): bool
    {
        return in_array(trim($status), ['Created', 'Draft', 'On Hold', 'Processing'], true);
    }

    private static function syncOrderNotes(array $order): ?string
    {
        $notes = trim((string) ($order['notes'] ?? ''));
        return $notes !== '' ? $notes : null;
    }

    private static function assertTenant(string $tenantId): void
    {
        if ($tenantId === '' || !hash_equals(MamePilotTenantContext::tenantId(), $tenantId)) {
            throw new RuntimeException('The requested tenant does not match the active MamePilot database.');
        }
    }

    private static function rootDatabase(): \App\Database
    {
        $database = $GLOBALS['mamepilot_database'] ?? null;
        if (!$database instanceof \App\Database) {
            throw new RuntimeException('MamePilot database is not initialized.');
        }
        return $database;
    }

    private static function rootAuth(): \App\Auth
    {
        $auth = $GLOBALS['mamepilot_auth'] ?? null;
        if (!$auth instanceof \App\Auth) {
            throw new RuntimeException('MamePilot authentication is not initialized.');
        }
        $user = self::rootDatabase()->fetchOne(
            "SELECT id FROM users
             WHERE deleted_at IS NULL AND role IN ('Admin', 'Developer')
             ORDER BY CASE WHEN role = 'Admin' THEN 0 ELSE 1 END, is_system DESC, created_at ASC, id ASC
             LIMIT 1"
        );
        if ($user === null) {
            throw new RuntimeException('A MamePilot administrator is required for automated customer and order updates.');
        }
        return $auth->forUserId((string) $user['id']);
    }

    private static function masterDataApi(): \App\MasterDataApi
    {
        return new \App\MasterDataApi(self::rootDatabase(), self::rootAuth(), self::rootConfig());
    }

    private static function operationsApi(): \App\OperationsApi
    {
        return new \App\OperationsApi(self::rootDatabase(), self::rootAuth(), self::rootConfig());
    }

    private static function operationsApiForAgentPersona(string $tenantId): \App\OperationsApi
    {
        $identity = AgentConfigService::liveConfig($tenantId)['identity'] ?? [];
        $personaName = trim((string) ($identity['agentName'] ?? ''));
        if ($personaName === '') $personaName = AgentConfigService::defaultIdentity()['agentName'];

        $db = self::rootDatabase();
        $personaId = 'ch_agent_' . substr(hash('sha256', $tenantId), 0, 32);
        $personaPhone = 'ch-agent-' . substr(hash('sha256', $tenantId), 0, 32);
        $persona = $db->fetchOne('SELECT id, name, is_system FROM users WHERE id = :id LIMIT 1', [':id' => $personaId]);
        $now = $db->nowUtc();
        if ($persona === null) {
            $db->execute(
                'INSERT INTO users (id, name, phone, role, is_system, password_hash, created_at, updated_at)
                 VALUES (:id, :name, :phone, :role, 1, :password_hash, :created_at, :updated_at)',
                [':id' => $personaId, ':name' => $personaName, ':phone' => $personaPhone, ':role' => 'Admin', ':password_hash' => password_hash(bin2hex(random_bytes(32)), PASSWORD_BCRYPT), ':created_at' => $now, ':updated_at' => $now]
            );
        } elseif ((string) $persona['name'] !== $personaName || (int) $persona['is_system'] !== 1) {
            $db->execute(
                'UPDATE users SET name = :name, role = :role, is_system = 1, deleted_at = NULL, deleted_by = NULL, updated_at = :updated_at WHERE id = :id',
                [':name' => $personaName, ':role' => 'Admin', ':updated_at' => $now, ':id' => $personaId]
            );
        }

        $auth = $GLOBALS['mamepilot_auth'] ?? null;
        if (!$auth instanceof \App\Auth) throw new RuntimeException('MamePilot authentication is not initialized.');
        return new \App\OperationsApi($db, $auth->forUserId($personaId), self::rootConfig());
    }

    private static function rootConfig(): \App\Config
    {
        $config = $GLOBALS['mamepilot_config'] ?? null;
        if (!$config instanceof \App\Config) {
            throw new RuntimeException('MamePilot configuration is not initialized.');
        }
        return $config;
    }

    private static function ensureLocalOrder(string $tenantId, string $customerId, string $rootOrderId, array $rootOrder): string
    {
        $existingLink = Database::fetchOne(
            'SELECT local_id FROM mamepilot_record_links
             WHERE tenant_id = :tenant_id AND resource_type = :type AND external_id = :external_id',
            ['tenant_id' => $tenantId, 'type' => 'order', 'external_id' => $rootOrderId]
        );
        if ($existingLink !== null) {
            $local = Database::fetchOne(
                'SELECT id, customer_id FROM customer_orders WHERE tenant_id = :tenant_id AND id = :id',
                ['tenant_id' => $tenantId, 'id' => (string) $existingLink['local_id']]
            );
            if ($local !== null && (string) $local['customer_id'] === $customerId) return (string) $local['id'];
            throw new RuntimeException('The linked MamePilot order belongs to a different customer.');
        }

        $items = array_values(array_filter((array) ($rootOrder['items'] ?? []), 'is_array'));
        if ($items === []) throw new RuntimeException('The appendable MamePilot order has no product lines.');
        $currency = (string) (Database::scalar('SELECT currency_code FROM tenants WHERE id = :id', ['id' => $tenantId]) ?: 'BDT');
        $profile = Database::fetchOne('SELECT time_zone FROM business_profiles WHERE tenant_id = :tenant_id', ['tenant_id' => $tenantId]);
        $timezone = trim((string) ($profile['time_zone'] ?? '')) ?: (string) (Database::scalar('SELECT timezone FROM tenants WHERE id = :id', ['id' => $tenantId]) ?: 'UTC');
        try { $zone = new DateTimeZone($timezone); } catch (Throwable) { $zone = new DateTimeZone('UTC'); $timezone = 'UTC'; }
        $orderDate = trim((string) ($rootOrder['orderDate'] ?? ''));
        $parsedDate = DateTimeImmutable::createFromFormat('!Y-m-d', $orderDate, $zone);
        $orderedAt = $parsedDate ? $parsedDate->format('Y-m-d H:i:s') : (new DateTimeImmutable('now', $zone))->format('Y-m-d H:i:s');
        $rootNumber = trim((string) ($rootOrder['orderNumber'] ?? ''));
        $existingNumber = $rootNumber !== '' ? Database::fetchOne('SELECT id FROM customer_orders WHERE tenant_id = :tenant_id AND order_number = :number', ['tenant_id' => $tenantId, 'number' => $rootNumber]) : null;
        $number = $existingNumber === null && $rootNumber !== '' ? $rootNumber : self::nextLocalOrderNumber($tenantId);
        $localId = Util::id('ord');
        $key = 'mamepilot-' . substr(hash('sha256', $tenantId . ':' . $rootOrderId), 0, 48);
        $subtotal = round((float) ($rootOrder['subtotal'] ?? 0), 2);
        $shipping = round((float) ($rootOrder['shipping'] ?? 0), 2);
        $total = round((float) ($rootOrder['total'] ?? $rootOrder['subtotal'] ?? 0), 2);
        $summary = implode(', ', array_map(static function (array $item): string {
            $name = trim((string) ($item['productName'] ?? $item['name'] ?? 'Product'));
            return (int) ($item['quantity'] ?? 0) . ' x ' . $name;
        }, $items));
        $first = reset($items);
        $firstProductId = trim((string) ($first['productId'] ?? ''));
        $firstQuantity = (int) ($first['quantity'] ?? 0);

        Database::transaction(static function () use ($tenantId, $customerId, $rootOrderId, $rootOrder, $items, $localId, $number, $key, $subtotal, $shipping, $total, $currency, $timezone, $orderedAt, $summary, $firstProductId, $firstQuantity): void {
            if (Database::driver() === 'mysql') Database::fetchOne('SELECT id FROM tenants WHERE id = :tenant_id FOR UPDATE', ['tenant_id' => $tenantId]);
            Database::insert('customer_orders', [
                'id' => $localId,
                'tenant_id' => $tenantId,
                'customer_id' => $customerId,
                'order_number' => $number,
                'external_order_id' => $rootOrderId,
                'items' => mb_substr($summary, 0, 255),
                'amount' => $total,
                'product_id' => $firstProductId !== '' ? $firstProductId : null,
                'quantity' => $firstQuantity > 0 ? $firstQuantity : null,
                'subtotal' => $subtotal,
                'shipping_cost' => $shipping,
                'total_amount' => $total,
                'delivery_address' => trim((string) ($rootOrder['customerAddress'] ?? '')),
                'timezone' => $timezone,
                'currency_code' => $currency,
                'idempotency_key' => $key,
                'status' => 'confirmed',
                'ordered_at' => $orderedAt,
            ]);
            foreach ($items as $item) {
                $productId = trim((string) ($item['productId'] ?? ''));
                if ($productId === '') continue;
                $quantity = max(1, (int) ($item['quantity'] ?? 1));
                $unit = round((float) ($item['rate'] ?? 0), 2);
                $lineTotal = round((float) ($item['amount'] ?? ($unit * $quantity)), 2);
                Database::insert('customer_order_items', [
                    'id' => Util::id('oi'),
                    'tenant_id' => $tenantId,
                    'order_id' => $localId,
                    'product_id' => $productId,
                    'product_name_snapshot' => mb_substr((string) ($item['productName'] ?? $item['name'] ?? 'Product'), 0, 255),
                    'quantity' => $quantity,
                    'unit_price' => $unit,
                    'line_total' => $lineTotal,
                    'currency_code' => $currency,
                    'created_at' => Database::now(),
                ]);
            }
            Database::run('UPDATE customers SET total_orders = total_orders + 1, total_spent = total_spent + :amount WHERE tenant_id = :tenant_id AND id = :id', ['amount' => $total, 'tenant_id' => $tenantId, 'id' => $customerId]);
            self::saveRecordLink($tenantId, 'order', $localId, $rootOrderId);
        });
        return $localId;
    }

    private static function nextLocalOrderNumber(string $tenantId): string
    {
        $max = 0;
        foreach (Database::fetchAll('SELECT order_number FROM customer_orders WHERE tenant_id = :tenant_id', ['tenant_id' => $tenantId]) as $row) {
            if (preg_match('/^ORD-(\d+)$/', (string) ($row['order_number'] ?? ''), $match)) $max = max($max, (int) $match[1]);
        }
        return 'ORD-' . ($max + 1);
    }

    private static function recordLink(string $tenantId, string $type, string $localId): ?string
    {
        $row = Database::fetchOne(
            'SELECT external_id FROM mamepilot_record_links
             WHERE tenant_id = :tenant_id AND resource_type = :type AND local_id = :local_id',
            ['tenant_id' => $tenantId, 'type' => $type, 'local_id' => $localId]
        );
        return $row ? (string) $row['external_id'] : null;
    }

    private static function saveRecordLink(string $tenantId, string $type, string $localId, string $rootId): void
    {
        Database::run(
            'INSERT INTO mamepilot_record_links (tenant_id, resource_type, local_id, external_id)
             VALUES (:tenant_id, :type, :local_id, :root_id)
             ON DUPLICATE KEY UPDATE external_id = VALUES(external_id)',
            ['tenant_id' => $tenantId, 'type' => $type, 'local_id' => $localId, 'root_id' => $rootId]
        );
    }
}
