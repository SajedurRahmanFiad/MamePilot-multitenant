<?php

declare(strict_types=1);

namespace App;

use RuntimeException;

final class OperationsApi extends BaseService
{
    private function isSofaCoverBusinessMode(): bool
    {
        if (!$this->tableExists('app_capability_settings')) return false;
        $row = $this->database->fetchOne('SELECT business_mode FROM app_capability_settings LIMIT 1');
        return trim((string) ($row['business_mode'] ?? '')) === 'sofa_cover';
    }

    private function assertDeliveryPayrollAccess(bool $canPay = false): array
    {
        if (!$this->isSofaCoverBusinessMode()) {
            throw new RuntimeException('Delivery person payroll is available only in Sofa Cover mode.');
        }
        $user = $this->currentUser();
        $role = (string) ($user['role'] ?? '');
        $permission = $canPay ? 'payroll.pay' : 'payroll.view';
        if (!$this->hasAdminAccess($role) && !$this->currentUserHasPermission($permission)) {
            throw new RuntimeException('You do not have permission to manage delivery person payroll.');
        }
        return $user;
    }

    private function pageSize(array $params): int
    {
        return max(1, min(200, (int) ($params['pageSize'] ?? self::DEFAULT_PAGE_SIZE)));
    }

    private function pageOffset(array $params): int
    {
        $page = max(1, (int) ($params['page'] ?? 1));
        return ($page - 1) * $this->pageSize($params);
    }

    /**
     * MariaDB 10.2+ set-based projection support for the legacy JSON order-items
     * column. Sequence tables are built into MariaDB and avoid loading every
     * matching order into PHP on the MariaDB 10.4 versions common on cPanel.
     */
    private function orderItemsSequenceJoin(string $orderAlias = 'o', string $sequenceAlias = 'item_seq'): string
    {
        return "seq_0_to_10000 {$sequenceAlias}
            ON {$sequenceAlias}.seq < CASE
                WHEN JSON_VALID({$orderAlias}.items) THEN JSON_LENGTH({$orderAlias}.items)
                ELSE 0
            END";
    }

    private function orderItemJsonValue(
        string $orderAlias,
        string $sequenceAlias,
        string $field
    ): string {
        if (!in_array($field, ['productId', 'productName', 'quantity', 'amount'], true)) {
            throw new RuntimeException('Unsupported order-item JSON field.');
        }

        return "NULLIF(JSON_UNQUOTE(JSON_EXTRACT(
            {$orderAlias}.items,
            CONCAT('$[', {$sequenceAlias}.seq, '].{$field}')
        )), 'null')";
    }

    private function updateAccountBalanceByDelta(?string $accountId, float $delta): void
    {
        $normalizedAccountId = trim((string) ($accountId ?? ''));
        if ($normalizedAccountId === '' || $delta === 0.0) {
            return;
        }
        $this->database->execute(
            'UPDATE accounts
             SET current_balance = current_balance + :delta, updated_at = :updated_at
             WHERE id = :id',
            [
                ':delta' => $this->formatMoney($delta),
                ':updated_at' => $this->database->nowUtc(),
                ':id' => $normalizedAccountId,
            ]
        );
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     */
    private function applyTransactionAccountEffect(array $rows, string $effect): void
    {
        $deltas = [];

        foreach ($rows as $row) {
            $accountEffectApplied = (int) ($row['account_effect_applied'] ?? $row['accountEffectApplied'] ?? 1);
            if ($accountEffectApplied !== 1) {
                continue;
            }

            $amount = (float) ($row['amount'] ?? 0);
            if ($amount === 0.0) {
                continue;
            }

            $type = (string) ($row['type'] ?? '');
            $accountId = $this->nullableString($row['account_id'] ?? null);
            $toAccountId = $this->nullableString($row['to_account_id'] ?? null);

            if ($type === 'Income') {
                $deltas[(string) $accountId] = ($deltas[(string) $accountId] ?? 0.0) + ($effect === 'apply' ? $amount : -$amount);
                continue;
            }

            if ($type === 'Expense') {
                $deltas[(string) $accountId] = ($deltas[(string) $accountId] ?? 0.0) + ($effect === 'apply' ? -$amount : $amount);
                continue;
            }

            if ($type === 'Transfer') {
                $deltas[(string) $accountId] = ($deltas[(string) $accountId] ?? 0.0) + ($effect === 'apply' ? -$amount : $amount);
                if ($toAccountId !== null) {
                    $deltas[$toAccountId] = ($deltas[$toAccountId] ?? 0.0) + ($effect === 'apply' ? $amount : -$amount);
                }
            }
        }

        foreach ($deltas as $accountId => $delta) {
            $this->updateAccountBalanceByDelta($accountId, (float) $delta);
        }
    }

    private function accountBalanceAdjustmentFromRevertingTransaction(array $row, string $accountId): float
    {
        $normalizedAccountId = trim($accountId);
        if (
            $normalizedAccountId === ''
            || (int) ($row['account_effect_applied'] ?? $row['accountEffectApplied'] ?? 1) !== 1
        ) {
            return 0.0;
        }

        $amount = (float) ($row['amount'] ?? 0);
        if ($amount === 0.0) {
            return 0.0;
        }

        $type = trim((string) ($row['type'] ?? ''));
        $accountRowId = trim((string) ($row['account_id'] ?? $row['accountId'] ?? ''));
        $toAccountRowId = trim((string) ($row['to_account_id'] ?? $row['toAccountId'] ?? ''));

        if ($type === 'Income' && $accountRowId === $normalizedAccountId) {
            return -$amount;
        }

        if ($type === 'Expense' && $accountRowId === $normalizedAccountId) {
            return $amount;
        }

        if ($type === 'Transfer') {
            if ($accountRowId === $normalizedAccountId) {
                return $amount;
            }
            if ($toAccountRowId === $normalizedAccountId) {
                return -$amount;
            }
        }

        return 0.0;
    }

    private function assertAccountHasAvailableBalance(string $accountId, float $amount, float $balanceAdjustment = 0.0): void
    {
        $normalizedAccountId = trim($accountId);
        if ($normalizedAccountId === '' || $amount <= 0) {
            return;
        }

        $accountRow = $this->database->fetchOne(
            'SELECT id, name, current_balance
             FROM accounts
             WHERE id = :id
             LIMIT 1 FOR UPDATE',
            [':id' => $normalizedAccountId]
        );

        if ($accountRow === null) {
            throw new RuntimeException('Selected payment account was not found.');
        }

        $availableBalance = (float) ($accountRow['current_balance'] ?? 0) + $balanceAdjustment;
        if ($availableBalance + 0.00001 < $amount) {
            $accountName = trim((string) ($accountRow['name'] ?? 'Selected account')) ?: 'Selected account';
            throw new RuntimeException(sprintf(
                '%s does not have enough balance for this transaction. Available: %s, required: %s.',
                $accountName,
                $this->formatMoney($availableBalance),
                $this->formatMoney($amount)
            ));
        }
    }

    /**
     * @param array<string, mixed> $transaction
     */
    private function assertTransactionHasAvailableBalance(array $transaction, float $balanceAdjustment = 0.0): void
    {
        $type = trim((string) ($transaction['type'] ?? ''));
        if (!in_array($type, ['Expense', 'Transfer'], true)) {
            return;
        }

        $this->assertAccountHasAvailableBalance(
            trim((string) ($transaction['account_id'] ?? $transaction['accountId'] ?? '')),
            (float) ($transaction['amount'] ?? 0),
            $balanceAdjustment
        );
    }

    private function transactionApprovalThreshold(): float
    {
        if (!$this->tableExists('system_defaults') || !$this->columnExists('system_defaults', 'max_transaction_amount')) {
            return 0.0;
        }

        $row = $this->database->fetchOne('SELECT max_transaction_amount FROM system_defaults LIMIT 1');
        return max(0.0, (float) ($row['max_transaction_amount'] ?? 0));
    }

    /**
     * @param array<string, mixed> $actor
     * @param array<string, mixed> $transaction
     */
    private function shouldRequireTransactionApproval(array $actor, array $transaction): bool
    {
        if ($this->hasAdminAccess((string) ($actor['role'] ?? ''))) {
            return false;
        }

        $threshold = $this->transactionApprovalThreshold();
        if ($threshold <= 0) {
            return false;
        }

        return (float) ($transaction['amount'] ?? 0) > $threshold;
    }

    /**
     * @param array<string, mixed> $actor
     * @param array<string, mixed> $transaction
     * @return array<string, mixed>
     */
    private function buildTransactionApprovalState(array $actor, array $transaction): array
    {
        $now = $this->database->nowUtc();
        if ($this->shouldRequireTransactionApproval($actor, $transaction)) {
            return [
                'approval_status' => 'pending',
                'account_effect_applied' => 0,
                'approval_requested_by' => (string) ($actor['id'] ?? ''),
                'approval_requested_at' => $now,
                'approved_by' => null,
                'approved_at' => null,
                'declined_by' => null,
                'declined_at' => null,
                'approval_note' => 'Awaiting admin approval because the transaction amount exceeds the configured limit.',
            ];
        }

        return [
            'approval_status' => 'approved',
            'account_effect_applied' => 1,
            'approval_requested_by' => (string) ($actor['id'] ?? ''),
            'approval_requested_at' => $now,
            'approved_by' => (string) ($actor['id'] ?? ''),
            'approved_at' => $now,
            'declined_by' => null,
            'declined_at' => null,
            'approval_note' => null,
        ];
    }

    /**
     * @param array<string, mixed> $actor
     * @param array<string, mixed> $transaction
     */
    private function upsertTransactionApprovalNotification(array $actor, array $transaction): void
    {
        if (
            !$this->tableExists('notifications')
            || !$this->columnExists('notifications', 'system_key')
            || !$this->columnExists('notifications', 'action_config')
        ) {
            return;
        }

        $transactionId = trim((string) ($transaction['id'] ?? ''));
        if ($transactionId === '') {
            return;
        }

        $transactionType = trim((string) ($transaction['type'] ?? 'Transaction')) ?: 'Transaction';
        $amount = $this->formatMoney($transaction['amount'] ?? 0);
        $description = trim((string) ($transaction['description'] ?? '')) ?: 'No description';
        $subject = sprintf('%s approval needed for %s', $transactionType, $amount);
        $contentHtml = sprintf(
            '<p><strong>%s</strong> created a pending %s transaction of <strong>%s</strong>.</p><p>%s</p><p><a href="/banking/transactions?highlightTx=%s&search=%s">Click Here</a> to review it.</p>',
            htmlspecialchars(trim((string) ($actor['name'] ?? 'A user')), ENT_QUOTES, 'UTF-8'),
            htmlspecialchars(strtolower($transactionType), ENT_QUOTES, 'UTF-8'),
            htmlspecialchars($amount, ENT_QUOTES, 'UTF-8'),
            htmlspecialchars($description, ENT_QUOTES, 'UTF-8'),
            htmlspecialchars($transactionId, ENT_QUOTES, 'UTF-8'),
            htmlspecialchars($transactionId, ENT_QUOTES, 'UTF-8')
        );
        $actionConfig = [
            'kind' => 'link_and_decision',
            'linkLabel' => 'View transaction',
            'linkUrl' => '/banking/transactions?highlightTx=' . $transactionId . '&search=' . $transactionId,
            'acceptLabel' => 'Accept',
            'declineLabel' => 'Decline',
            'decisionMode' => 'transaction_approval',
            'decisionScope' => 'single_user',
            'decisionContext' => [
                'transactionId' => $transactionId,
            ],
        ];
        $targetRoles = ['Admin', 'Developer'];
        $now = $this->database->nowUtc();
        $notificationId = 'transaction-approval-' . $transactionId;

        $this->database->execute(
            'INSERT INTO notifications (
                id, system_key, subject, content_html, target_roles, starts_at, ends_at,
                action_config, metadata, created_by, is_active, is_system_generated, created_at, updated_at
             ) VALUES (
                :id, :system_key, :subject, :content_html, :target_roles, :starts_at, :ends_at,
                :action_config, :metadata, :created_by, 1, 1, :created_at, :updated_at
             )
             ON DUPLICATE KEY UPDATE
                subject = VALUES(subject),
                content_html = VALUES(content_html),
                target_roles = VALUES(target_roles),
                starts_at = VALUES(starts_at),
                ends_at = VALUES(ends_at),
                action_config = VALUES(action_config),
                metadata = VALUES(metadata),
                is_active = VALUES(is_active),
                updated_at = VALUES(updated_at)',
            [
                ':id' => $notificationId,
                ':system_key' => $notificationId,
                ':subject' => $subject,
                ':content_html' => $contentHtml,
                ':target_roles' => $this->jsonEncode($targetRoles),
                ':starts_at' => $now,
                ':ends_at' => null,
                ':action_config' => $this->jsonEncode($actionConfig),
                ':metadata' => $this->jsonEncode([
                    'transactionId' => $transactionId,
                    'approvalStatus' => 'pending',
                ]),
                ':created_by' => (string) ($actor['id'] ?? ''),
                ':created_at' => $now,
                ':updated_at' => $now,
            ]
        );
    }

    private function resolveTransactionApprovalNotification(string $transactionId, string $approvalStatus, ?string $decision = null): void
    {
        if (
            !$this->tableExists('notifications')
            || !$this->columnExists('notifications', 'system_key')
            || !$this->columnExists('notifications', 'metadata')
        ) {
            return;
        }

        $notificationKey = 'transaction-approval-' . trim($transactionId);
        if ($notificationKey === 'transaction-approval-') {
            return;
        }

        $metadata = [
            'transactionId' => trim($transactionId),
            'approvalStatus' => $approvalStatus,
        ];
        if ($decision !== null) {
            $metadata['decision'] = $decision;
        }

        $now = $this->database->nowUtc();
        $this->database->execute(
            'UPDATE notifications
             SET is_active = 0,
                 ends_at = COALESCE(ends_at, :ends_at),
                 metadata = :metadata,
                 updated_at = :updated_at
             WHERE system_key = :system_key',
            [
                ':ends_at' => $now,
                ':metadata' => $this->jsonEncode($metadata),
                ':updated_at' => $now,
                ':system_key' => $notificationKey,
            ]
        );
    }

    private function syncCustomerOrderSummary(?string $customerId): void
    {
        $normalizedCustomerId = trim((string) ($customerId ?? ''));
        if ($normalizedCustomerId === '') {
            return;
        }

        $summary = $this->database->fetchOne(
            "SELECT
                COUNT(*) AS total_orders,
                COALESCE(SUM(CASE WHEN status NOT IN ('Cancelled', 'Returned') THEN GREATEST(total - paid_amount, 0) ELSE 0 END), 0) AS due_amount
             FROM orders
             WHERE customer_id = :customer_id AND deleted_at IS NULL",
            [':customer_id' => $normalizedCustomerId]
        );

        $this->database->execute(
            'UPDATE customers SET total_orders = :total_orders, due_amount = :due_amount WHERE id = :id',
            [
                ':total_orders' => (int) ($summary['total_orders'] ?? 0),
                ':due_amount' => $this->formatMoney($summary['due_amount'] ?? 0),
                ':id' => $normalizedCustomerId,
            ]
        );
    }

    /**
     * @param array<int, string|null> $customerIds
     */
    private function syncCustomerOrderSummaries(array $customerIds): void
    {
        $normalizedIds = array_values(array_unique(array_filter(
            array_map(static fn($id): string => trim((string) ($id ?? '')), $customerIds),
            static fn(string $id): bool => $id !== ''
        )));

        foreach ($normalizedIds as $customerId) {
            $this->syncCustomerOrderSummary($customerId);
        }
    }

    private function syncVendorPurchaseSummary(?string $vendorId): void
    {
        $normalizedVendorId = trim((string) ($vendorId ?? ''));
        if ($normalizedVendorId === '') {
            return;
        }

        $summary = $this->database->fetchOne(
            "SELECT
                COUNT(*) AS total_purchases,
                COALESCE(SUM(CASE WHEN status <> 'Cancelled' THEN GREATEST(total - paid_amount, 0) ELSE 0 END), 0) AS due_amount
             FROM bills
             WHERE vendor_id = :vendor_id AND deleted_at IS NULL",
            [':vendor_id' => $normalizedVendorId]
        );

        $this->database->execute(
            'UPDATE vendors SET total_purchases = :total_purchases, due_amount = :due_amount WHERE id = :id',
            [
                ':total_purchases' => (int) ($summary['total_purchases'] ?? 0),
                ':due_amount' => $this->formatMoney($summary['due_amount'] ?? 0),
                ':id' => $normalizedVendorId,
            ]
        );
    }

    /**
     * @param array<int, string|null> $vendorIds
     */
    private function syncVendorPurchaseSummaries(array $vendorIds): void
    {
        $normalizedIds = array_values(array_unique(array_filter(
            array_map(static fn($id): string => trim((string) ($id ?? '')), $vendorIds),
            static fn(string $id): bool => $id !== ''
        )));

        foreach ($normalizedIds as $vendorId) {
            $this->syncVendorPurchaseSummary($vendorId);
        }
    }

    /**
     * @param array<int, array<string, mixed>> $items
     * @return array<string, float>
     */
    private function aggregateItemQuantities(array $items): array
    {
        $quantities = [];
        foreach ($items as $item) {
            $productId = trim((string) ($item['productId'] ?? ''));
            $quantity = $this->isSofaCoverBusinessMode() && array_key_exists('fabricStockUsed', $item)
                ? (float) $item['fabricStockUsed']
                : (float) ($item['quantity'] ?? 0);
            if ($productId === '' || $quantity <= 0) {
                continue;
            }
            $quantities[$productId] = round(($quantities[$productId] ?? 0) + $quantity, 3);
        }

        return $quantities;
    }

    /**
     * @param array<int, array<string, mixed>> $previousItems
     * @param array<int, array<string, mixed>> $nextItems
      * @return array<string, float>
     */
    private function buildStockDeltas(array $previousItems, array $nextItems, int $previousCoeff, int $nextCoeff): array
    {
        $deltas = [];
        foreach ($this->aggregateItemQuantities($previousItems) as $productId => $quantity) {
            $deltas[$productId] = ($deltas[$productId] ?? 0) + ($quantity * $previousCoeff);
        }
        foreach ($this->aggregateItemQuantities($nextItems) as $productId => $quantity) {
            $deltas[$productId] = ($deltas[$productId] ?? 0) + ($quantity * $nextCoeff);
        }

        return array_filter($deltas, static fn(float $delta): bool => abs($delta) > 0.000001);
    }

    /**
        * @param array<string, float> $deltas
     * @return array<int, array<string, mixed>>
     */
    private function resolveProductStockUpdates(array $deltas, string $context): array
    {
        if ($deltas === []) {
            return [];
        }

        $productIds = array_keys($deltas);
        [$placeholders, $bindings] = $this->inClause($productIds, 'product');
        $rows = $this->database->fetchAll(
            'SELECT id, name, stock FROM products WHERE id IN (' . implode(', ', $placeholders) . ') FOR UPDATE',
            $bindings
        );

        $byId = $this->keyBy($rows, 'id');
        $updates = [];
        $insufficient = [];

        foreach ($productIds as $productId) {
            $row = $byId[$productId] ?? null;
            if ($row === null) {
                throw new RuntimeException("Stock update failed in {$context}: product {$productId} was not found.");
            }

            $currentStock = (float) ($row['stock'] ?? 0);
            $delta = round((float) $deltas[$productId], 3);
            $nextStock = round($currentStock + $delta, 3);
            if ($nextStock < 0) {
                $insufficient[] = sprintf('%s (need %s, have %s)', $row['name'] ?? $productId, rtrim(rtrim(number_format(abs($delta), 3, '.', ''), '0'), '.'), rtrim(rtrim(number_format($currentStock, 3, '.', ''), '0'), '.'));
                continue;
            }

            $updates[] = [
                'id' => $productId,
                'stock' => $nextStock,
                'previousStock' => $currentStock,
                'delta' => $delta,
            ];
        }

        if ($insufficient !== []) {
            throw new RuntimeException('Insufficient stock: ' . implode('; ', $insufficient));
        }

        return $updates;
    }

    /**
     * @param array<int, array<string, mixed>> $updates
     */
    private function applyResolvedProductStockUpdates(array $updates): void
    {
        foreach ($updates as $update) {
            $this->database->execute(
                'UPDATE products SET stock = :stock, updated_at = :updated_at WHERE id = :id',
                [
                    ':stock' => round((float) $update['stock'], 3),
                    ':updated_at' => $this->database->nowUtc(),
                    ':id' => (string) $update['id'],
                ]
            );
            $this->syncLowStockNotification((string) $update['id']);
        }
    }

    private function isOrderStockApplied(?string $status): bool
    {
        $normalizedStatus = (string) $status;
        if (
            $this->isSofaCoverBusinessMode()
            && in_array($normalizedStatus, ['Processing', 'Cutting and Sewing'], true)
        ) {
            return false;
        }
        return in_array($normalizedStatus, self::ORDER_STOCK_STATUSES, true);
    }

    /** @param array<int, array<string, mixed>> $items */
    private function validateFabricStockUsage(array &$items): void
    {
        if ($items === []) {
            throw new RuntimeException('This order has no fabric lines to deduct stock from.');
        }

        $productIds = [];
        foreach ($items as $index => $item) {
            $productId = trim((string) ($item['productId'] ?? ''));
            $rawQuantity = trim((string) ($item['fabricStockUsed'] ?? ''));
            if ($productId === '' || !preg_match('/^(?:\d+(?:\.\d{0,3})?|\.\d{1,3})$/', $rawQuantity)) {
                throw new RuntimeException('Enter the stock used for every fabric as a non-negative quantity with at most three decimal places.');
            }
            $items[$index]['fabricStockUsed'] = round((float) $rawQuantity, 3);
            $productIds[] = $productId;
        }

        [$placeholders, $bindings] = $this->inClause(array_values(array_unique($productIds)), 'fabric_product');
        $rows = $this->database->fetchAll(
            'SELECT p.id, COALESCE(u.is_fraction, 0) AS is_fraction
             FROM products p
             LEFT JOIN units u ON u.id = p.unit_id
             WHERE p.id IN (' . implode(', ', $placeholders) . ')',
            $bindings
        );
        $fractionalUnits = [];
        foreach ($rows as $row) {
            $fractionalUnits[(string) $row['id']] = (bool) ($row['is_fraction'] ?? false);
        }

        foreach ($items as $item) {
            $productId = trim((string) ($item['productId'] ?? ''));
            $quantity = (float) ($item['fabricStockUsed'] ?? 0);
            if (empty($fractionalUnits[$productId]) && floor($quantity) !== $quantity) {
                throw new RuntimeException('Fabric stock usage must be a whole number for products using integer units.');
            }
        }
    }

    private function isBillStockApplied(?string $status): bool
    {
        return in_array((string) $status, self::BILL_STOCK_STATUSES, true);
    }

    /**
     * @param array<int, array<string, mixed>> $previousItems
     * @param array<int, array<string, mixed>> $nextItems
     * @return array<int, array<string, mixed>>
     */
    private function applyOrderStockTransition(string $previousStatus, string $nextStatus, array $previousItems, array $nextItems): array
    {
        $deltas = $this->buildStockDeltas(
            $previousItems,
            $nextItems,
            $this->isOrderStockApplied($previousStatus) ? 1 : 0,
            $this->isOrderStockApplied($nextStatus) ? -1 : 0
        );

        return $this->resolveProductStockUpdates($deltas, 'order');
    }

    /**
     * @param array<int, array<string, mixed>> $previousItems
     * @param array<int, array<string, mixed>> $nextItems
     * @return array<int, array<string, mixed>>
     */
    private function applyBillStockTransition(string $previousStatus, string $nextStatus, array $previousItems, array $nextItems): array
    {
        $deltas = $this->buildStockDeltas(
            $previousItems,
            $nextItems,
            $this->isBillStockApplied($previousStatus) ? -1 : 0,
            $this->isBillStockApplied($nextStatus) ? 1 : 0
        );

        return $this->resolveProductStockUpdates($deltas, 'bill');
    }

    /**
     * @return array{remainingExistingSubtotal: float, newSubtotal: float, newDiscount: float, newTotal: float, maxRefund: float, maxCollection: float}
     */
    private function calculateReturnAdjustment(
        float $subtotal,
        float $discount,
        float $shipping,
        float $paidAmount,
        float $returnValue,
        float $replacementValue = 0.0,
        ?float $discountEligibleSubtotal = null,
        ?float $discountEligibleReturnValue = null
    ): array {
        $safeSubtotal = max(0.0, $subtotal);
        $safeReturnValue = min($safeSubtotal, max(0.0, $returnValue));
        $safeDiscountEligibleSubtotal = min(
            $safeSubtotal,
            max(0.0, $discountEligibleSubtotal ?? $safeSubtotal)
        );
        $safeDiscountEligibleReturnValue = min(
            $safeDiscountEligibleSubtotal,
            max(0.0, $discountEligibleReturnValue ?? $safeReturnValue)
        );
        $remainingExistingSubtotal = max(0.0, $safeSubtotal - $safeReturnValue);
        $remainingDiscountEligibleSubtotal = max(0.0, $safeDiscountEligibleSubtotal - $safeDiscountEligibleReturnValue);
        $remainingRatio = $safeDiscountEligibleSubtotal > 0
            ? $remainingDiscountEligibleSubtotal / $safeDiscountEligibleSubtotal
            : 0.0;
        $newDiscount = round(max(0.0, $discount) * $remainingRatio, 2);
        $newSubtotal = round($remainingExistingSubtotal + max(0.0, $replacementValue), 2);
        $newTotal = round(max(0.0, $newSubtotal - $newDiscount + max(0.0, $shipping)), 2);

        return [
            'remainingExistingSubtotal' => round($remainingExistingSubtotal, 2),
            'newSubtotal' => $newSubtotal,
            'newDiscount' => $newDiscount,
            'newTotal' => $newTotal,
            'maxRefund' => round(max(0.0, max(0.0, $paidAmount) - $newTotal), 2),
            'maxCollection' => round(max(0.0, $newTotal - max(0.0, $paidAmount)), 2),
        ];
    }

    private function appendHistoryText(string $existing, string $event): string
    {
        $existing = trim($existing);
        $event = trim($event);
        if ($existing === '') return $event;
        if ($event === '') return $existing;
        return $existing . "\n" . $event;
    }

    /**
     * Populate the dedicated bill status-timestamp columns from history text.
     * History values are successfully/time-aware and may be multi-line; the LAST
     * parseable line wins so the most recent recorded moment is authoritative.
     * Mirrors the Orders read-model so the Bills page can filter in SQL.
     *
     * @param array<string, mixed> $payload
     */
    private function applyBillStatusTimestampColumns(array &$payload, mixed $history): void
    {
        $historyData = $this->jsonDecodeAssoc($history);
        if ($historyData === []) {
            return;
        }

        $columnByHistoryKey = [
            'processing' => 'processed_at',
            'received' => 'received_at',
            'paid' => 'paid_at',
            'returned' => 'returned_at',
            'cancelled' => 'cancelled_at',
        ];

        foreach ($columnByHistoryKey as $key => $column) {
            $value = $historyData[$key] ?? null;
            if (!is_string($value) || trim($value) === '') {
                continue;
            }
            $lines = preg_split('/\r?\n/', $value) ?: [];
            $parsed = null;
            foreach (array_reverse($lines) as $line) {
                $candidate = $this->parseHistoryTimestampValue(trim($line));
                if ($candidate !== null) {
                    $parsed = $candidate;
                    break;
                }
            }
            if ($parsed !== null) {
                $payload[$column] = $parsed->format('Y-m-d H:i:s');
            }
        }
    }

    /** @return array{0: string, 1: bool} */
    private function decodeEncodedTextFilterValue(string $value): array
    {
        $prefix = '__mp_filter_v1__:';
        if (str_starts_with($value, $prefix)) {
            $payload = substr($value, strlen($prefix));
            $separator = strpos($payload, ':');
            $mode = $separator === false ? '' : substr($payload, 0, $separator);
            if ($separator !== false && in_array($mode, ['equals', 'contains'], true)) {
                return [rawurldecode(substr($payload, $separator + 1)), $mode === 'contains'];
            }
        }

        // Backward compatibility for navigation state created before tagged filters.
        $contains = strlen($value) >= 2 && str_starts_with($value, '%') && str_ends_with($value, '%');
        return [$contains ? substr($value, 1, -1) : $value, $contains];
    }

    private function appendEncodedTextFilter(
        string &$where,
        array &$bindings,
        string $column,
        string $value,
        string $bindingName,
        bool $negative = false
    ): void {
        if ($value === '') return;

        [$value, $contains] = $this->decodeEncodedTextFilterValue($value);
        if (!$contains) {
            $where .= " AND COALESCE({$column}, '') " . ($negative ? '<>' : '=') . " :{$bindingName}";
            $bindings[':' . $bindingName] = $value;
            return;
        }

        $escaped = str_replace(['=', '%', '_'], ['==', '=%', '=_'], $value);
        $where .= " AND COALESCE({$column}, '') " . ($negative ? 'NOT LIKE' : 'LIKE') . " :{$bindingName} ESCAPE '='";
        $bindings[':' . $bindingName] = '%' . $escaped . '%';
    }

    private function appendNumericFilter(
        string &$where,
        array &$bindings,
        string $filterKey,
        ?array $filter,
        string $column,
    ): void {
        if (!is_array($filter) || empty($filter['operator']) || !isset($filter['value'])) {
            return;
        }
        $operator = trim((string) $filter['operator']);
        $value = (float) $filter['value'];
        $validOps = ['=', '≠', '<', '>', '<=', '>='];
        if (!in_array($operator, $validOps, true)) {
            return;
        }
        $sqlOp = $operator === '≠' ? '<>' : $operator;
        $bindingKey = ':' . $filterKey . '_num';
        $where .= " AND {$column} {$sqlOp} {$bindingKey}";
        $bindings[$bindingKey] = $value;
    }

    /** @param array<int, array<string, mixed>> $items */
    private function validateDocumentAmounts(array $params, array $items, string $documentLabel): void
    {
        if ($items === []) {
            throw new RuntimeException("{$documentLabel} must contain at least one item.");
        }
        $calculatedSubtotal = 0.0;
        foreach ($items as $item) {
            $productId = trim((string) ($item['productId'] ?? ''));
            $quantity = (int) ($item['quantity'] ?? 0);
            $rate = round((float) ($item['rate'] ?? 0), 2);
            $amount = round((float) ($item['amount'] ?? ($rate * $quantity)), 2);
            if ($productId === '' || $quantity <= 0 || $rate < 0) {
                throw new RuntimeException("{$documentLabel} items require a product, a positive quantity, and a non-negative rate.");
            }
            if (abs($amount - round($rate * $quantity, 2)) > 0.01) {
                throw new RuntimeException("{$documentLabel} item amount does not match rate × quantity.");
            }
            $calculatedSubtotal += $amount;
        }
        $calculatedSubtotal = round($calculatedSubtotal, 2);
        $submittedSubtotal = round((float) ($params['subtotal'] ?? 0), 2);
        $discount = round((float) ($params['discount'] ?? 0), 2);
        $shipping = round((float) ($params['shipping'] ?? 0), 2);
        $submittedTotal = round((float) ($params['total'] ?? 0), 2);
        $maximumDiscount = $documentLabel === 'Order'
            ? round($calculatedSubtotal + max(0.0, $shipping), 2)
            : $calculatedSubtotal;
        $expectedTotal = round(max(0.0, $calculatedSubtotal - $discount + $shipping), 2);
        if (abs($submittedSubtotal - $calculatedSubtotal) > 0.01) {
            throw new RuntimeException("{$documentLabel} subtotal does not match its items.");
        }
        if ($discount < 0 || $discount > $maximumDiscount) {
            $discountLimitLabel = $documentLabel === 'Order' ? 'calculated total' : 'subtotal';
            throw new RuntimeException("{$documentLabel} discount must be between zero and the {$discountLimitLabel}.");
        }
        if ($shipping < 0 || abs($submittedTotal - $expectedTotal) > 0.01) {
            throw new RuntimeException("{$documentLabel} total is invalid.");
        }
    }

    /**
     * @param array<int, array<string, mixed>> $items
     */
    private function canonicalizeOrderItemProductSnapshots(array $items, string $documentLabel = 'Order'): array
    {
        $productIds = [];
        foreach ($items as $item) {
            $productId = trim((string) ($item['productId'] ?? ''));
            if ($productId === '') {
                continue;
            }
            $productIds[] = $productId;
        }

        $productIds = array_values(array_unique($productIds));
        if ($productIds === []) {
            return $items;
        }

        [$idPlaceholders, $idBindings] = $this->inClause($productIds, 'product');
        $rows = $this->database->fetchAll(
            'SELECT id, name FROM products WHERE id IN (' . implode(', ', $idPlaceholders) . ')',
            $idBindings
        );
        $productsById = $this->keyBy($rows, 'id');

        $missingIds = [];
        foreach ($productIds as $pid) {
            if (!isset($productsById[$pid])) {
                $missingIds[] = $pid;
            }
        }

        if ($missingIds !== []) {
            [$batchPlaceholders, $batchBindings] = $this->inClause($missingIds, 'batch');
            $batchRows = $this->database->fetchAll(
                'SELECT id, name FROM batches WHERE id IN (' . implode(', ', $batchPlaceholders) . ')',
                $batchBindings
            );
            foreach ($batchRows as $batchRow) {
                $productsById[$batchRow['id']] = $batchRow;
            }
        }

        foreach ($items as $itemIndex => $item) {
            $productId = trim((string) ($item['productId'] ?? ''));
            if ($productId === '') {
                continue;
            }
            $productRow = $productsById[$productId] ?? null;
            if ($productRow === null) {
                throw new RuntimeException("{$documentLabel} item references a missing product ID {$productId}.");
            }

            $items[$itemIndex]['productName'] = trim((string) ($productRow['name'] ?? ''));
        }

        return $items;
    }

    private function deletedStateSql(string $deletedState): string
    {
        if ($deletedState === 'deleted') {
            return 'deleted_at IS NOT NULL';
        }
        if ($deletedState === 'any') {
            return '1=1';
        }

        return 'deleted_at IS NULL';
    }

    /**
     * @param array<int, string> $ids
     */
    private function softDeleteTransactionRowsByIds(array $ids, string $deletedAt, string $deletedBy): void
    {
        $ids = array_values(array_filter(array_map('strval', $ids), static fn(string $id): bool => trim($id) !== ''));
        if ($ids === []) {
            return;
        }

        [$placeholders, $bindings] = $this->inClause($ids, 'tx');
        $bindings[':deleted_at'] = $deletedAt;
        $bindings[':deleted_by'] = $deletedBy;
        $bindings[':updated_at'] = $deletedAt;

        $this->database->execute(
            'UPDATE transactions
             SET deleted_at = :deleted_at, deleted_by = :deleted_by, updated_at = :updated_at
             WHERE id IN (' . implode(', ', $placeholders) . ') AND deleted_at IS NULL',
            $bindings
        );
    }

    /**
     * @param array<int, string> $ids
     */
    private function restoreTransactionRowsByIds(array $ids): void
    {
        $ids = array_values(array_filter(array_map('strval', $ids), static fn(string $id): bool => trim($id) !== ''));
        if ($ids === []) {
            return;
        }

        [$placeholders, $bindings] = $this->inClause($ids, 'tx');
        $bindings[':updated_at'] = $this->database->nowUtc();
        $this->database->execute(
            'UPDATE transactions
             SET deleted_at = NULL, deleted_by = NULL, updated_at = :updated_at
             WHERE id IN (' . implode(', ', $placeholders) . ') AND deleted_at IS NOT NULL',
            $bindings
        );
    }

    /**
     * @param array<int, string> $ids
     */
    private function permanentlyDeleteTransactionRowsByIds(array $ids): void
    {
        $ids = array_values(array_filter(array_map('strval', $ids), static fn(string $id): bool => trim($id) !== ''));
        if ($ids === []) {
            return;
        }

        [$placeholders, $bindings] = $this->inClause($ids, 'tx');
        $this->database->execute(
            'DELETE FROM transactions WHERE id IN (' . implode(', ', $placeholders) . ') AND deleted_at IS NOT NULL',
            $bindings
        );
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function fetchOrderLinkedTransactionRows(string $orderId, string $orderNumber, string $deletedState): array
    {
        $stateSql = $this->deletedStateSql($deletedState);
        $shippingDescription = "Shipping costs for Order #{$orderNumber}";
        $shippingCat = $this->database->fetchOne(
            "SELECT id FROM categories WHERE name = 'Shipping Costs' AND type = 'Expense' LIMIT 1"
        );
        $shippingCategoryId = trim((string) ($shippingCat['id'] ?? '')) ?: 'expense_shipping';

        $rows = $this->database->fetchAll(
            "SELECT id, date, type, category, account_id, to_account_id, amount, description,
                    payment_method, approval_status, account_effect_applied
             FROM transactions
             WHERE {$stateSql}
               AND (reference_id = :reference_id OR (type = 'Expense' AND category = :shipping_category AND description = :shipping_description))",
            [
                ':reference_id' => $orderId,
                ':shipping_category' => $shippingCategoryId,
                ':shipping_description' => $shippingDescription,
            ]
        );

        return array_values($this->keyBy($rows, 'id'));
    }

    /**
     * Capture only order fields that status workflows are allowed to restore.
     * Customer notes and other ordinary edits are deliberately excluded so an
     * undo cannot overwrite unrelated work performed later.
     *
     * @return array<string, mixed>
     */
    private function orderUndoSnapshot(array $row): array
    {
        $columns = [
            'status', 'items', 'subtotal', 'discount', 'shipping', 'total', 'paid_amount', 'history',
            'carrybee_consignment_id', 'steadfast_consignment_id', 'steadfast_invoice', 'steadfast_tracking_link', 'paperfly_tracking_number',
            'pathao_consignment_id', 'exchange_courier', 'exchange_steadfast_consignment_id',
            'exchange_carrybee_consignment_id', 'exchange_paperfly_tracking_number',
            'exchange_pathao_consignment_id', 'exchange_courier_history',
            'processed_at', 'courier_assigned_at', 'picked_at', 'completed_at', 'returned_at', 'cancelled_at',
            'partial_delivered_at', 'exchange_processing_at', 'exchange_picked_at', 'exchange_delivered_at', 'exchange_returned_at', 'exchange_cancelled_at',
            'delivery_person_id', 'delivery_person_name', 'delivery_person_shipping_cost',
            'delivery_person_shipping_expense_recorded', 'delivery_person_shipping_expense_transaction_id', 'collage_urls',
            'repair_processing_at', 'repair_picked_at', 'repair_delivered_at', 'repair_cancelled_at', 'repair_returned_at',
        ];
        $snapshot = [];
        foreach ($columns as $column) {
            $snapshot[$column] = $row[$column] ?? null;
        }
        $snapshot['status'] = $this->canonicalOrderStatus(
            (string) ($snapshot['status'] ?? ''),
            $this->jsonDecodeAssoc($snapshot['history'] ?? [])
        );
        return $snapshot;
    }

    /** @return array<string, mixed> */
    private function canonicalizeOrderUndoSnapshot(array $snapshot): array
    {
        $snapshot['status'] = $this->canonicalOrderStatus(
            (string) ($snapshot['status'] ?? ''),
            $this->jsonDecodeAssoc($snapshot['history'] ?? [])
        );
        return $snapshot;
    }

    /** @return array{transactions: array<int, string>, wallet: array<int, string>} */
    private function orderUndoEffectIds(string $orderId, string $orderNumber): array
    {
        $transactionIds = array_map(
            static fn(array $row): string => (string) ($row['id'] ?? ''),
            $this->fetchOrderLinkedTransactionRows($orderId, $orderNumber, 'active')
        );
        $walletIds = [];
        if ($this->tableExists('wallet_entries')) {
            $walletIds = array_map(
                static fn(array $row): string => (string) ($row['id'] ?? ''),
                $this->database->fetchAll(
                    "SELECT id FROM wallet_entries WHERE source_order_id = :order_id AND entry_type IN ('order_credit', 'order_reversal')",
                    [':order_id' => $orderId]
                )
            );
        }
        sort($transactionIds);
        sort($walletIds);
        return ['transactions' => $transactionIds, 'wallet' => $walletIds];
    }

    /** @return array<string, int> */
    private function orderUndoStockDeltas(array $stockUpdates): array
    {
        $deltas = [];
        foreach ($stockUpdates as $update) {
            $productId = trim((string) ($update['id'] ?? ''));
            $delta = (float) ($update['delta'] ?? 0);
            if ($productId !== '' && abs($delta) > 0.000001) {
                $deltas[$productId] = round(($deltas[$productId] ?? 0) + $delta, 3);
            }
        }
        return $deltas;
    }

    /**
     * Persist an immutable restore point after the surrounding order
     * transaction has applied every financial, wallet and stock side effect.
     * Older deployments without the migration continue to work, but their
     * Undoer previews are explicitly marked as inferred.
     *
     * @param array{transactions: array<int, string>, wallet: array<int, string>} $beforeEffects
     */
    private function recordOrderUndoEvent(
        array $beforeRow,
        array $afterRow,
        string $sourceAction,
        string $actorId,
        array $stockUpdates,
        array $beforeEffects
    ): void {
        if (!$this->tableExists('order_status_undo_events')) {
            return;
        }
        $beforeSnapshot = $this->orderUndoSnapshot($beforeRow);
        $afterSnapshot = $this->orderUndoSnapshot($afterRow);
        if ($this->encodeComparableJson($beforeSnapshot) === $this->encodeComparableJson($afterSnapshot)) {
            return;
        }
        $orderId = trim((string) ($afterRow['id'] ?? $beforeRow['id'] ?? ''));
        $orderNumber = trim((string) ($afterRow['order_number'] ?? $beforeRow['order_number'] ?? ''));
        $afterEffects = $this->orderUndoEffectIds($orderId, $orderNumber);
        $transactionIds = array_values(array_diff($afterEffects['transactions'], $beforeEffects['transactions']));
        $walletEntryIds = array_values(array_diff($afterEffects['wallet'], $beforeEffects['wallet']));
        $now = $this->database->nowUtc();
        $this->database->execute(
            'INSERT INTO order_status_undo_events (
                id, order_id, order_number, from_status, to_status, source_action,
                before_snapshot, after_snapshot, transaction_ids, wallet_entry_ids,
                stock_deltas, created_by, created_at
             ) VALUES (
                :id, :order_id, :order_number, :from_status, :to_status, :source_action,
                :before_snapshot, :after_snapshot, :transaction_ids, :wallet_entry_ids,
                :stock_deltas, :created_by, :created_at
             )',
            [
                ':id' => $this->uuid4(),
                ':order_id' => $orderId,
                ':order_number' => $orderNumber,
                ':from_status' => (string) ($beforeSnapshot['status'] ?? ''),
                ':to_status' => (string) ($afterSnapshot['status'] ?? ''),
                ':source_action' => $sourceAction,
                ':before_snapshot' => $this->jsonEncode($beforeSnapshot),
                ':after_snapshot' => $this->jsonEncode($afterSnapshot),
                ':transaction_ids' => $this->jsonEncode($transactionIds),
                ':wallet_entry_ids' => $this->jsonEncode($walletEntryIds),
                ':stock_deltas' => $this->jsonEncode($this->orderUndoStockDeltas($stockUpdates)),
                ':created_by' => $actorId !== '' ? $actorId : null,
                ':created_at' => $now,
            ]
        );
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function fetchBillLinkedTransactionRows(string $billId, string $deletedState): array
    {
        $stateSql = $this->deletedStateSql($deletedState);
        return $this->database->fetchAll(
            "SELECT id, type, account_id, to_account_id, amount, account_effect_applied
             FROM transactions
             WHERE {$stateSql} AND reference_id = :reference_id AND type = 'Expense'",
            [':reference_id' => $billId]
        );
    }

    /**
     * @param mixed $value
     */
    private function encodeComparableJson($value): string
    {
        return (string) ($this->jsonEncode($value) ?? 'null');
    }

    /**
     * @param array<string, mixed> $history
     * @param array<int, string> $excludedKeys
     * @return array<string, mixed>
     */
    private function filteredHistoryForComparison(array $history, array $excludedKeys): array
    {
        foreach ($excludedKeys as $key) {
            unset($history[$key]);
        }

        ksort($history);
        return $history;
    }

    private function historyValue(array $history, string $key): string
    {
        return trim((string) ($history[$key] ?? ''));
    }

    /**
     * Extract timestamp from history text and return as UTC 'Y-m-d H:i:s'.
     *
     * Handles:
     *   - "DD Mon YYYY at HH:MM AM/PM"   (backend & frontend, local time)
     *   - "DD Mon YYYY, at HH:MM AM/PM"  (frontend variant, local time)
     *   - "YYYY-MM-DD HH:MM:SS"          (courier webhooks, already UTC)
     *   - "YYYY-MM-DDTHH:MM:SSZ"         (ISO-8601, already UTC)
     */
    private function extractTimestampFromHistoryText(string $text): ?string
    {
        $utcTz = new \DateTimeZone('UTC');

        // 1) "15 Jan 2025 at 02:30 PM" or "15 Jan 2025, at 02:30 PM"  (local time)
        $localPattern = '/(\d{1,2}\s+\w{3}\s+\d{4})\s*,?\s+at\s+(\d{1,2}:\d{2}\s*[AP]M)\s*\.?\s*$/i';
        if (preg_match($localPattern, $text, $m)) {
            try {
                $localTz = new \DateTimeZone($this->config->timezone());
                $dt = new \DateTimeImmutable(trim($m[1]) . ' ' . trim($m[2]), $localTz);
                return $dt->setTimezone($utcTz)->format('Y-m-d H:i:s');
            } catch (\Exception $e) {
                // fall through
            }
        }

        // 2) "YYYY-MM-DD HH:MM:SS" or "YYYY-MM-DDTHH:MM:SSZ"  (already UTC)
        $utcPattern = '/(\d{4}-\d{2}-\d{2})[T ](\d{2}:\d{2}:\d{2})Z?/';
        if (preg_match($utcPattern, $text, $m)) {
            return $m[1] . ' ' . $m[2];
        }

        return null;
    }

    /**
     * Check if any action in the history occurred within the given date range.
     */
    private function hasAnyActionInDateRange(array $history, ?string $fromDateTime, ?string $toDateTime): bool
    {
        if ($fromDateTime === null && $toDateTime === null) {
            return true;
        }

        $actionKeys = [
            'processing', 'picked', 'courier', 'completed',
            'returned', 'cancelled', 'exchangeProcessing', 'exchangePicked',
            'exchangeDelivered', 'exchangeReturned', 'exchangeCancelled',
        ];

        foreach ($actionKeys as $key) {
            $historyText = $this->historyValue($history, $key);
            if ($historyText !== '') {
                $timestamp = $this->extractTimestampFromHistoryText($historyText);
                if ($timestamp !== null) {
                    if (($fromDateTime === null || $timestamp >= $fromDateTime) &&
                        ($toDateTime === null || $timestamp <= $toDateTime)) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    private function assertUserCanManageOrderRecord(array $user, array $row, string $ownPermission, string $anyPermission, string $message): void
    {
        $createdBy = (string) ($row['created_by'] ?? $row['createdBy'] ?? '');
        if ($this->userHasScopedPermissionForRecord($user, $createdBy, $ownPermission, $anyPermission)) {
            return;
        }

        throw new RuntimeException($message);
    }

    /**
     * @param array<string, mixed> $user
     * @param array<string, mixed> $row
     */
    private function assertUserCanManageBillRecord(array $user, array $row, string $ownPermission, string $anyPermission, string $message): void
    {
        $createdBy = (string) ($row['created_by'] ?? $row['createdBy'] ?? '');
        if ($this->userHasScopedPermissionForRecord($user, $createdBy, $ownPermission, $anyPermission)) {
            return;
        }

        throw new RuntimeException($message);
    }

    /**
     * @param array<string, mixed> $user
     * @param array<string, mixed> $row
     */
    private function assertUserCanEditOrder(array $user, array $row): void
    {
        $role = (string) ($user['role'] ?? '');
        $createdBy = (string) ($row['created_by'] ?? '');
        $status = (string) ($row['status'] ?? '');
        $editableStatus = $this->isSofaCoverBusinessMode()
            ? !in_array($status, ['Completed', 'Returned', 'Cancelled', 'partially_delivered', 'Exchange delivered'], true)
            : in_array($status, ['Draft', 'On Hold', 'Processing', 'Exchange processing'], true);
        if ($editableStatus && $this->userHasScopedPermissionForRecord($user, $createdBy, 'orders.editOwn', 'orders.editAny')) {
            return;
        }

        if ($status === 'Picked' && $this->hasAdminAccess($role)) {
            return;
        }

        throw new RuntimeException('This order can no longer be edited in its current status.');
    }

    /**
     * @param array<string, mixed> $user
     * @param array<string, mixed> $existingRow
     * @param array<string, mixed> $updates
     */
    private function assertUserCanUpdateOrder(array $user, array $existingRow, array $updates): void
    {
        $previousStatus = trim((string) ($existingRow['status'] ?? ''));
        $nextStatus = array_key_exists('status', $updates) ? trim((string) $updates['status']) : $previousStatus;
        $existingHistory = $this->jsonDecodeAssoc($existingRow['history'] ?? []);
        $nextHistory = array_key_exists('history', $updates)
            ? (is_array($updates['history']) ? $updates['history'] : $this->jsonDecodeAssoc($updates['history']))
            : $existingHistory;

        $courierChanged =
            (
                (array_key_exists('carrybeeConsignmentId', $updates) || array_key_exists('carrybee_consignment_id', $updates))
                && $this->nullableString($updates['carrybeeConsignmentId'] ?? $updates['carrybee_consignment_id'] ?? null)
                !== $this->nullableString($existingRow['carrybee_consignment_id'] ?? null)
            )
            || (
                (array_key_exists('steadfastConsignmentId', $updates) || array_key_exists('steadfast_consignment_id', $updates))
                && $this->nullableString($updates['steadfastConsignmentId'] ?? $updates['steadfast_consignment_id'] ?? null)
                !== $this->nullableString($existingRow['steadfast_consignment_id'] ?? null)
            )
            || (
                (array_key_exists('steadfastTrackingLink', $updates) || array_key_exists('steadfast_tracking_link', $updates))
                && $this->nullableString($updates['steadfastTrackingLink'] ?? $updates['steadfast_tracking_link'] ?? null)
                !== $this->nullableString($existingRow['steadfast_tracking_link'] ?? null)
            )
            || (
                (array_key_exists('steadfastInvoice', $updates) || array_key_exists('steadfast_invoice', $updates))
                && $this->nullableString($updates['steadfastInvoice'] ?? $updates['steadfast_invoice'] ?? null)
                !== $this->nullableString($existingRow['steadfast_invoice'] ?? null)
            )
            || (
                (array_key_exists('paperflyTrackingNumber', $updates) || array_key_exists('paperfly_tracking_number', $updates))
                && $this->nullableString($updates['paperflyTrackingNumber'] ?? $updates['paperfly_tracking_number'] ?? null)
                !== $this->nullableString($existingRow['paperfly_tracking_number'] ?? null)
            )
            || (
                (array_key_exists('pathaoConsignmentId', $updates) || array_key_exists('pathao_consignment_id', $updates))
                && $this->nullableString($updates['pathaoConsignmentId'] ?? $updates['pathao_consignment_id'] ?? null)
                !== $this->nullableString($existingRow['pathao_consignment_id'] ?? null)
            )
            || $this->historyValue($nextHistory, 'courier') !== $this->historyValue($existingHistory, 'courier');

        $processingChanged = $this->historyValue($nextHistory, 'processing') !== $this->historyValue($existingHistory, 'processing');
        $cuttingAndSewingChanged = $this->historyValue($nextHistory, 'cuttingAndSewing') !== $this->historyValue($existingHistory, 'cuttingAndSewing');
        $pickedChanged = $this->historyValue($nextHistory, 'picked') !== $this->historyValue($existingHistory, 'picked');
        $completedChanged = $this->historyValue($nextHistory, 'completed') !== $this->historyValue($existingHistory, 'completed');
        $returnedChanged = $this->historyValue($nextHistory, 'returned') !== $this->historyValue($existingHistory, 'returned');
        $paymentChanged = $this->historyValue($nextHistory, 'payment') !== $this->historyValue($existingHistory, 'payment');
        $paymentAmount = round((float) ($updates['paymentAmount'] ?? 0), 2);
        $refundAmount = round((float) ($updates['refundAmount'] ?? 0), 2);
        $repairCourierChanged = $this->historyValue($nextHistory, 'repairCourier') !== $this->historyValue($existingHistory, 'repairCourier');
        $repairStatuses = ['Repair processing', 'Repair Courier Assigned', 'Repair picked', 'Repair delivered', 'Repair canceled', 'Repair returned'];
        $repairTransitions = [
            'Repair processing' => ['Repair Courier Assigned', 'Repair canceled'],
            'Repair Courier Assigned' => ['Repair picked', 'Repair canceled'],
            'Repair picked' => ['Repair delivered', 'Repair canceled'],
        ];
        if (in_array($previousStatus, $repairStatuses, true) || in_array($nextStatus, $repairStatuses, true)) {
            $this->assertUserCanManageOrderRecord(
                $user,
                $existingRow,
                'orders.processReturnExchangeOwn',
                'orders.processReturnExchangeAny',
                'You do not have permission to process repairs on this order.'
            );
            if ($nextStatus === 'Repair processing' && !in_array($previousStatus, ['Picked', 'Completed'], true)) {
                throw new RuntimeException('Repairs can only be started on picked or delivered orders.');
            }
            if ($previousStatus === 'Repair delivered' && $nextStatus !== $previousStatus) {
                throw new RuntimeException('A delivered repair is final and cannot be changed.');
            }
            $isLegacyRepairCourierPickup = $previousStatus === 'Repair processing'
                && $nextStatus === 'Repair picked'
                && trim((string) ($existingHistory['repairCourier'] ?? '')) !== '';
            $isRepairCourierReassignment = $previousStatus === 'Repair Courier Assigned'
                && $nextStatus === $previousStatus
                && $repairCourierChanged;
            if (isset($repairTransitions[$previousStatus]) && !in_array($nextStatus, $repairTransitions[$previousStatus], true) && !$isLegacyRepairCourierPickup && !$isRepairCourierReassignment) {
                throw new RuntimeException('Invalid repair status transition.');
            }
            if (in_array($previousStatus, ['Repair canceled', 'Repair returned'], true)) {
                throw new RuntimeException('A canceled or returned repair cannot be changed.');
            }
        }

        if ($nextStatus !== $previousStatus && $nextStatus === 'Cancelled') {
            $this->assertUserCanManageOrderRecord($user, $existingRow, 'orders.cancelOwn', 'orders.cancelAny', 'You do not have permission to cancel this order.');
        }

        $isEnteringCuttingAndSewing = $nextStatus !== $previousStatus && $nextStatus === 'Cutting and Sewing';
        if ($isEnteringCuttingAndSewing && !$this->isSofaCoverBusinessMode()) {
            throw new RuntimeException('Cutting and Sewing status is only available in sofa cover mode.');
        }
        if ($isEnteringCuttingAndSewing && $previousStatus !== 'Processing') {
            throw new RuntimeException('Orders must be Printed before moving to Cutting and Sewing.');
        }

        $isEnteringReady = $nextStatus !== $previousStatus && $nextStatus === 'Ready';
        if ($isEnteringReady && !$this->isSofaCoverBusinessMode()) {
            throw new RuntimeException('Ready status is only available in sofa cover mode.');
        }
        if ($isEnteringReady && $previousStatus !== 'Cutting and Sewing') {
            throw new RuntimeException('Orders must be in Cutting and Sewing before moving to Ready.');
        }

        if (($nextStatus !== $previousStatus && $nextStatus === 'Processing') || $processingChanged) {
            $this->assertUserCanManageOrderRecord(
                $user,
                $existingRow,
                $this->isSofaCoverBusinessMode() ? 'orders.moveToPrintedOwn' : 'orders.moveOnHoldToProcessingOwn',
                $this->isSofaCoverBusinessMode() ? 'orders.moveToPrintedAny' : 'orders.moveOnHoldToProcessingAny',
                'You do not have permission to move this order to processing.'
            );
        }
        if ($nextStatus !== $previousStatus && $nextStatus === 'On Hold' && in_array($previousStatus, ['Created', 'Draft'], true)) {
            $this->assertUserCanManageOrderRecord(
                $user,
                $existingRow,
                'orders.moveOnHoldToProcessingOwn',
                'orders.moveOnHoldToProcessingAny',
                'You do not have permission to move this order to On Hold.'
            );
        }
        if (($nextStatus !== $previousStatus && $nextStatus === 'Cutting and Sewing') || $cuttingAndSewingChanged) {
            $this->assertUserCanManageOrderRecord(
                $user,
                $existingRow,
                'orders.moveToCuttingAndSewingOwn',
                'orders.moveToCuttingAndSewingAny',
                'You do not have permission to move this order to cutting and sewing.'
            );
        }
        if ($nextStatus !== $previousStatus && $nextStatus === 'Ready') {
            $this->assertUserCanManageOrderRecord(
                $user,
                $existingRow,
                'orders.moveToReadyOwn',
                'orders.moveToReadyAny',
                'You do not have permission to move this order to ready.'
            );
        }

        if ($courierChanged) {
            $this->assertUserCanManageOrderRecord(
                $user,
                $existingRow,
                'orders.sendToCourierOwn',
                'orders.sendToCourierAny',
                'You do not have permission to send this order to a courier.'
            );
        }

        if ((($nextStatus !== $previousStatus && $nextStatus === 'Picked') || $pickedChanged) && !$courierChanged) {
            $this->assertUserCanManageOrderRecord(
                $user,
                $existingRow,
                'orders.moveToPickedOwn',
                'orders.moveToPickedAny',
                'You do not have permission to mark this order as picked.'
            );
        }

        if (($nextStatus !== $previousStatus && ($nextStatus === 'Completed' || $nextStatus === 'Exchange delivered')) || $completedChanged || $paymentChanged) {
            $this->assertUserCanManageOrderRecord(
                $user,
                $existingRow,
                'orders.markCompletedOwn',
                'orders.markCompletedAny',
                'You do not have permission to mark this order as completed.'
            );
        }
        if ($paymentAmount > 0) {
            $this->assertUserCanManageOrderRecord(
                $user,
                $existingRow,
                'orders.recordPaymentOwn',
                'orders.recordPaymentAny',
                'You do not have permission to record order payments.'
            );
        }
        if ($refundAmount > 0) {
            $this->assertUserCanManageOrderRecord(
                $user,
                $existingRow,
                'orders.recordRefundOwn',
                'orders.recordRefundAny',
                'You do not have permission to record order refunds.'
            );
        }

        if (($nextStatus !== $previousStatus && $nextStatus === 'Returned') || $returnedChanged) {
            $this->assertUserCanManageOrderRecord(
                $user,
                $existingRow,
                'orders.markReturnedOwn',
                'orders.markReturnedAny',
                'You do not have permission to mark this order as returned.'
            );
        }

        $businessChanged = false;

        if (array_key_exists('customerId', $updates) && trim((string) $updates['customerId']) !== (string) ($existingRow['customer_id'] ?? '')) {
            $businessChanged = true;
        }
        if (
            (array_key_exists('pageId', $updates) || array_key_exists('page_id', $updates))
            && trim((string) ($updates['pageId'] ?? $updates['page_id'] ?? '')) !== (string) ($existingRow['page_id'] ?? '')
        ) {
            $businessChanged = true;
        }
        if (array_key_exists('pageSnapshot', $updates) || array_key_exists('page_snapshot', $updates)) {
            $nextPageSnapshot = $updates['pageSnapshot'] ?? $updates['page_snapshot'] ?? null;
            $decodedPageSnapshot = is_array($nextPageSnapshot) ? $nextPageSnapshot : $this->jsonDecodeAssoc($nextPageSnapshot);
            if ($this->encodeComparableJson($decodedPageSnapshot) !== $this->encodeComparableJson($this->jsonDecodeAssoc($existingRow['page_snapshot'] ?? []))) {
                $businessChanged = true;
            }
        }
        if (
            array_key_exists('orderDate', $updates)
            && ($this->normalizeDateOnly((string) $updates['orderDate']) ?: (string) ($existingRow['order_date'] ?? '')) !== (string) ($existingRow['order_date'] ?? '')
        ) {
            $businessChanged = true;
        }
        if (array_key_exists('orderNumber', $updates) && trim((string) $updates['orderNumber']) !== (string) ($existingRow['order_number'] ?? '')) {
            $businessChanged = true;
        }
        if (array_key_exists('notes', $updates) && $this->nullableString($updates['notes']) !== $this->nullableString($existingRow['notes'] ?? null)) {
            $businessChanged = true;
        }
        $isReadyFabricUsageUpdate = false;
        if (
            $this->isSofaCoverBusinessMode()
            && $previousStatus === 'Cutting and Sewing'
            && $nextStatus === 'Ready'
            && array_key_exists('items', $updates)
            && is_array($updates['items'])
        ) {
            $previousStockNeutralItems = $this->jsonDecodeList($existingRow['items'] ?? []);
            $nextStockNeutralItems = $updates['items'];
            foreach ($previousStockNeutralItems as &$item) unset($item['fabricStockUsed']);
            unset($item);
            foreach ($nextStockNeutralItems as &$item) unset($item['fabricStockUsed']);
            unset($item);
            $isReadyFabricUsageUpdate = $this->encodeComparableJson($previousStockNeutralItems)
                === $this->encodeComparableJson($nextStockNeutralItems);
        }
        if (
            array_key_exists('items', $updates)
            && is_array($updates['items'])
            && $this->encodeComparableJson($updates['items']) !== $this->encodeComparableJson($this->jsonDecodeList($existingRow['items'] ?? []))
            && !$isReadyFabricUsageUpdate
        ) {
            $businessChanged = true;
        }
        if (
            array_key_exists('subtotal', $updates)
            && $this->formatMoney($updates['subtotal']) !== $this->formatMoney($existingRow['subtotal'] ?? 0)
        ) {
            $businessChanged = true;
        }
        if (
            array_key_exists('discount', $updates)
            && $this->formatMoney($updates['discount']) !== $this->formatMoney($existingRow['discount'] ?? 0)
        ) {
            $businessChanged = true;
        }
        if (
            array_key_exists('shipping', $updates)
            && $this->formatMoney($updates['shipping']) !== $this->formatMoney($existingRow['shipping'] ?? 0)
        ) {
            $businessChanged = true;
        }
        if (
            array_key_exists('total', $updates)
            && $this->formatMoney($updates['total']) !== $this->formatMoney($existingRow['total'] ?? 0)
        ) {
            $businessChanged = true;
        }

        if (
            array_key_exists('history', $updates)
            && $this->encodeComparableJson($this->filteredHistoryForComparison($nextHistory, ['processing', 'cuttingAndSewing', 'ready', 'picked', 'courier', 'completed', 'returned', 'payment', 'repairProcessing', 'repairCourier', 'repairPicked', 'repairDelivered', 'repairReturned', 'repairCancelled']))
            !== $this->encodeComparableJson($this->filteredHistoryForComparison($existingHistory, ['processing', 'cuttingAndSewing', 'ready', 'picked', 'courier', 'completed', 'returned', 'payment', 'repairProcessing', 'repairCourier', 'repairPicked', 'repairDelivered', 'repairReturned', 'repairCancelled']))
        ) {
            $businessChanged = true;
        }

        if ($businessChanged) {
            $this->assertUserCanEditOrder($user, $existingRow);
        }
    }

    /**
     * @param array<string, mixed> $user
     * @param array<string, mixed> $existingRow
     * @param array<string, mixed> $updates
     */
    private function assertUserCanUpdateBill(array $user, array $existingRow, array $updates): void
    {
        $previousStatus = trim((string) ($existingRow['status'] ?? ''));
        $nextStatus = array_key_exists('status', $updates) ? trim((string) $updates['status']) : $previousStatus;
        $existingHistory = $this->jsonDecodeAssoc($existingRow['history'] ?? []);
        $nextHistory = array_key_exists('history', $updates)
            ? (is_array($updates['history']) ? $updates['history'] : $this->jsonDecodeAssoc($updates['history']))
            : $existingHistory;

        $processingChanged = $this->historyValue($nextHistory, 'processing') !== $this->historyValue($existingHistory, 'processing');
        $receivedChanged = $this->historyValue($nextHistory, 'received') !== $this->historyValue($existingHistory, 'received');
        $returnedChanged = $this->historyValue($nextHistory, 'returned') !== $this->historyValue($existingHistory, 'returned');
        $cancelledChanged = $this->historyValue($nextHistory, 'cancelled') !== $this->historyValue($existingHistory, 'cancelled');
        $paidChanged = $this->historyValue($nextHistory, 'paid') !== $this->historyValue($existingHistory, 'paid');
        $refundChanged = $this->historyValue($nextHistory, 'refund') !== $this->historyValue($existingHistory, 'refund');

        if (($nextStatus !== $previousStatus && $nextStatus === 'Processing') || $processingChanged) {
            $this->assertUserCanManageBillRecord(
                $user,
                $existingRow,
                'bills.moveOnHoldToProcessingOwn',
                'bills.moveOnHoldToProcessingAny',
                'You do not have permission to move this bill to processing.'
            );
        }

        if (($nextStatus !== $previousStatus && $nextStatus === 'Received') || $receivedChanged) {
            $this->assertUserCanManageBillRecord(
                $user,
                $existingRow,
                'bills.markReceivedOwn',
                'bills.markReceivedAny',
                'You do not have permission to mark this bill as received.'
            );
        }

        if (($nextStatus !== $previousStatus && $nextStatus === 'Returned') || $returnedChanged) {
            $this->assertUserCanManageBillRecord(
                $user,
                $existingRow,
                'bills.markReceivedOwn',
                'bills.markReceivedAny',
                'You do not have permission to mark this bill as returned.'
            );
        }

        if (($nextStatus !== $previousStatus && $nextStatus === 'Cancelled') || $cancelledChanged) {
            $this->assertUserCanManageBillRecord(
                $user,
                $existingRow,
                'bills.cancelOwn',
                'bills.cancelAny',
                'You do not have permission to cancel this bill.'
            );
        }

        if (
            $paidChanged
            || $refundChanged
            || (array_key_exists('paidAmount', $updates) && $this->formatMoney($updates['paidAmount']) !== $this->formatMoney($existingRow['paid_amount'] ?? 0))
            || (array_key_exists('paidAt', $updates) && trim((string) $updates['paidAt']) !== '')
            || ($nextStatus !== $previousStatus && $nextStatus === 'Paid')
        ) {
            $this->assertUserCanManageBillRecord(
                $user,
                $existingRow,
                'bills.markPaidOwn',
                'bills.markPaidAny',
                'You do not have permission to record payment for this bill.'
            );
        }

        $businessChanged = false;
        if (array_key_exists('vendorId', $updates) && trim((string) $updates['vendorId']) !== (string) ($existingRow['vendor_id'] ?? '')) {
            $businessChanged = true;
        }
        if (
            array_key_exists('billDate', $updates)
            && ($this->normalizeDateOnly((string) $updates['billDate']) ?: (string) ($existingRow['bill_date'] ?? '')) !== (string) ($existingRow['bill_date'] ?? '')
        ) {
            $businessChanged = true;
        }
        if (array_key_exists('billNumber', $updates) && trim((string) $updates['billNumber']) !== (string) ($existingRow['bill_number'] ?? '')) {
            $businessChanged = true;
        }
        if (array_key_exists('notes', $updates) && $this->nullableString($updates['notes']) !== $this->nullableString($existingRow['notes'] ?? null)) {
            $businessChanged = true;
        }
        if (
            array_key_exists('items', $updates)
            && is_array($updates['items'])
            && $this->encodeComparableJson($updates['items']) !== $this->encodeComparableJson($this->jsonDecodeList($existingRow['items'] ?? []))
        ) {
            $businessChanged = true;
        }
        if (
            array_key_exists('subtotal', $updates)
            && $this->formatMoney($updates['subtotal']) !== $this->formatMoney($existingRow['subtotal'] ?? 0)
        ) {
            $businessChanged = true;
        }
        if (
            array_key_exists('discount', $updates)
            && $this->formatMoney($updates['discount']) !== $this->formatMoney($existingRow['discount'] ?? 0)
        ) {
            $businessChanged = true;
        }
        if (
            array_key_exists('shipping', $updates)
            && $this->formatMoney($updates['shipping']) !== $this->formatMoney($existingRow['shipping'] ?? 0)
        ) {
            $businessChanged = true;
        }
        if (
            array_key_exists('total', $updates)
            && $this->formatMoney($updates['total']) !== $this->formatMoney($existingRow['total'] ?? 0)
        ) {
            $businessChanged = true;
        }
        if (
            array_key_exists('history', $updates)
            && $this->encodeComparableJson($this->filteredHistoryForComparison($nextHistory, ['processing', 'received', 'returned', 'cancelled', 'paid', 'refund']))
            !== $this->encodeComparableJson($this->filteredHistoryForComparison($existingHistory, ['processing', 'received', 'returned', 'cancelled', 'paid', 'refund']))
        ) {
            $businessChanged = true;
        }

        if ($businessChanged) {
            $this->assertUserCanManageBillRecord($user, $existingRow, 'bills.editOwn', 'bills.editAny', 'You do not have permission to edit this bill.');
        }
    }

    private function nextOrderNumberPreview(): string
    {
        $settings = $this->database->fetchOne('SELECT prefix, next_number FROM order_settings LIMIT 1');
        $prefix = (string) ($settings['prefix'] ?? 'ORD-');
        $nextNumber = (int) ($settings['next_number'] ?? 1);
        $maxSeqRow = $this->database->fetchOne('SELECT COALESCE(MAX(order_seq), 0) AS max_seq FROM orders');
        $maxSeq = (int) ($maxSeqRow['max_seq'] ?? 0);
        $next = $this->nextAvailableOrderSequence($prefix, max($nextNumber, $maxSeq + 1));
        return $prefix . $next;
    }

    private function nextBillNumberPreview(): string
    {
        $maxSeqRow = $this->database->fetchOne('SELECT COALESCE(MAX(bill_seq), 0) AS max_seq FROM bills');
        $next = $this->nextAvailableBillSequence(((int) ($maxSeqRow['max_seq'] ?? 0)) + 1);
        return 'Bill-' . $next;
    }

    private function nextAvailableOrderSequence(string $prefix, int $candidate): int
    {
        $next = max(1, $candidate);
        while ($this->database->fetchOne(
            'SELECT id FROM orders WHERE order_number = :order_number LIMIT 1',
            [':order_number' => $prefix . $next]
        ) !== null) {
            $next++;
        }

        return $next;
    }

    private function nextAvailableBillSequence(int $candidate): int
    {
        $next = max(1, $candidate);
        while ($this->database->fetchOne(
            'SELECT id FROM bills WHERE bill_number = :bill_number LIMIT 1',
            [':bill_number' => 'Bill-' . $next]
        ) !== null) {
            $next++;
        }

        return $next;
    }

    /**
     * @return array{id: string, prefix: string, next: int, orderNumber: string}
     */
    private function allocateOrderNumber(): array
    {
        $settings = $this->database->fetchOne('SELECT id, prefix, next_number FROM order_settings LIMIT 1 FOR UPDATE');
        if ($settings === null) {
            throw new RuntimeException('Order settings row is missing.');
        }

        $maxSeqRow = $this->database->fetchOne('SELECT COALESCE(MAX(order_seq), 0) AS max_seq FROM orders FOR UPDATE');
        $maxSeq = (int) ($maxSeqRow['max_seq'] ?? 0);
        $prefix = (string) ($settings['prefix'] ?? 'ORD-');
        $next = $this->nextAvailableOrderSequence($prefix, max((int) ($settings['next_number'] ?? 1), $maxSeq + 1));
        $orderNumber = $prefix . $next;

        $this->database->execute(
            'UPDATE order_settings SET next_number = :next_number, updated_at = :updated_at WHERE id = :id',
            [
                ':next_number' => $next + 1,
                ':updated_at' => $this->database->nowUtc(),
                ':id' => (string) $settings['id'],
            ]
        );

        return [
            'id' => (string) $settings['id'],
            'prefix' => $prefix,
            'next' => $next,
            'orderNumber' => $orderNumber,
        ];
    }

    /**
     * @return array{next: int, billNumber: string}
     */
    private function allocateBillNumber(): array
    {
        $maxSeqRow = $this->database->fetchOne('SELECT COALESCE(MAX(bill_seq), 0) AS max_seq FROM bills FOR UPDATE');
        $next = $this->nextAvailableBillSequence(((int) ($maxSeqRow['max_seq'] ?? 0)) + 1);
        return ['next' => $next, 'billNumber' => 'Bill-' . $next];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function fetchCompanyPages(): array
    {
        $row = $this->database->fetchOne('SELECT * FROM company_settings LIMIT 1');
        return $this->normalizeCompanyPages($row['pages'] ?? [], $row ?? []);
    }

    /**
     * @return array{pageId: string|null, pageSnapshot: array<string, mixed>|null}
     */
    private function resolveOrderPageSelection(array $payload): array
    {
        $pages = $this->fetchCompanyPages();
        $requestedPageId = trim((string) ($payload['pageId'] ?? $payload['page_id'] ?? ''));
        $rawSnapshot = $payload['pageSnapshot'] ?? $payload['page_snapshot'] ?? null;
        $requestedSnapshot = is_array($rawSnapshot) ? $rawSnapshot : $this->jsonDecodeAssoc($rawSnapshot);
        $matchedPage = null;

        if ($requestedPageId !== '') {
            foreach ($pages as $index => $page) {
                if ((string) ($page['id'] ?? '') === $requestedPageId) {
                    $matchedPage = $this->normalizeCompanyPage($page, $index);
                    break;
                }
            }
        }

        if ($matchedPage === null && $requestedSnapshot !== []) {
            $matchedPage = $this->normalizeCompanyPage(
                $requestedSnapshot,
                0,
                ['id' => $requestedPageId !== '' ? $requestedPageId : ($requestedSnapshot['id'] ?? 'company-default-page')]
            );
        }

        if ($matchedPage === null) {
            $matchedPage = $this->getGlobalCompanyPage($pages);
        }

        $resolvedId = trim((string) ($matchedPage['id'] ?? ''));

        return [
            'pageId' => $resolvedId !== '' ? $resolvedId : null,
            'pageSnapshot' => $matchedPage !== [] ? $matchedPage : null,
        ];
    }

    private function fetchOrderRowById(string $id): ?array
    {
        return $this->database->fetchOne(
            'SELECT o.*, c.name AS customer_name, c.phone AS customer_phone, c.address AS customer_address,
                    CASE WHEN u.id = \'woocommerce-system\' THEN COALESCE(
                        (SELECT CONCAT(\'WooCommerce (\', wcs.store_name, \')\')
                         FROM woocommerce_order_links wcl
                         JOIN woocommerce_stores wcs ON wcs.id = wcl.store_id
                         WHERE wcl.order_id = o.id
                           AND TRIM(COALESCE(wcs.store_name, \'\')) <> \'\'
                         ORDER BY wcl.created_at ASC
                         LIMIT 1),
                        u.name
                    ) ELSE u.name END AS creator_name
             FROM orders o
             LEFT JOIN customers c ON c.id = o.customer_id
             LEFT JOIN users u ON u.id = o.created_by
             WHERE o.id = :id AND o.deleted_at IS NULL
             LIMIT 1',
            [':id' => $id]
        );
    }

    private function fetchBillRowById(string $id): ?array
    {
        return $this->database->fetchOne('SELECT * FROM bills_with_vendor_creator WHERE id = :id LIMIT 1', [':id' => $id]);
    }

    public function fetchOrders(array $params = []): array
    {
        $isPos = !empty($params['pos']);
        $isPosCol = '(SELECT is_pos FROM orders WHERE id = orders_with_customer_creator.id)';
        $rows = $this->database->fetchAll(
            'SELECT * FROM orders_with_customer_creator '
            . ($isPos ? "WHERE {$isPosCol} = 1" : "WHERE {$isPosCol} = 0")
            . ' ORDER BY createdAt DESC, id DESC'
        );

        return array_map(fn(array $row): array => $this->mapOrder($row), $rows);
    }

    public function fetchOrderSearchPreview(array $params): array
    {
        $search = trim((string) ($params['search'] ?? ''));
        $limit = max(1, min(20, (int) ($params['limit'] ?? 10)));

        if ($search === '') {
            return [];
        }

        $isPos = !empty($params['pos']);
        $scope = $isPos ? 'AND (SELECT is_pos FROM orders WHERE id = orders_with_customer_creator.id) = 1' : 'AND (SELECT is_pos FROM orders WHERE id = orders_with_customer_creator.id) = 0';

        $bindings = [
            ':search_order' => '%' . $search . '%',
            ':search_customer' => '%' . $search . '%',
            ':search_phone' => '%' . $search . '%',
        ];

        $rows = $this->database->fetchAll(
            "SELECT id, orderNumber, customerName, customerPhone
             FROM orders_with_customer_creator
             WHERE (orderNumber LIKE :search_order
                OR customerName LIKE :search_customer
                OR customerPhone LIKE :search_phone)
               {$scope}
             ORDER BY createdAt DESC, id DESC
             LIMIT {$limit}",
            $bindings
        );

        return array_map(static fn(array $row): array => [
            'id' => (string) ($row['id'] ?? ''),
            'orderNumber' => (string) ($row['orderNumber'] ?? ''),
            'customerName' => $row['customerName'] !== null ? (string) $row['customerName'] : null,
            'customerPhone' => $row['customerPhone'] !== null ? (string) $row['customerPhone'] : null,
        ], $rows);
    }

    public function fetchOrdersPage(array $params): array
    {
        $pageSize = $this->pageSize($params);
        $offset = $this->pageOffset($params);
        $filters = is_array($params['filters'] ?? null) ? $params['filters'] : $params;
        $where = 'WHERE 1=1';
        $bindings = [];

        // Scope: 'pos' lists only point-of-sale orders; any other listing
        // keeps POS sales off the Orders page.
        $isPos = !empty($filters['pos']);
        $where .= $isPos ? ' AND (SELECT is_pos FROM orders WHERE id = orders_with_customer_creator.id) = 1' : ' AND (SELECT is_pos FROM orders WHERE id = orders_with_customer_creator.id) = 0';

        $exchangeDeliveredItemExistsSql = "(
            COALESCE(items, '') LIKE '%\"isExchangeReplacement\":true%'
            OR COALESCE(items, '') REGEXP '\"exchangedQty\"[[:space:]]*:[[:space:]]*(0\.[0-9]*[1-9][0-9]*|[1-9][0-9]*([.][0-9]+)?)'
        )";
        $buildStatusCondition = function (string $statusValue, string $bindingKey) use ($exchangeDeliveredItemExistsSql, &$bindings): string {
            if ($statusValue === 'Completed') {
                $bindings[$bindingKey] = $statusValue;
                return "(status = {$bindingKey} AND NOT {$exchangeDeliveredItemExistsSql})";
            }
            if ($statusValue === 'Exchange delivered') {
                $bindings[$bindingKey] = $statusValue;
                $completedBindingKey = $bindingKey . '_completed';
                $bindings[$completedBindingKey] = 'Completed';
                return "(status = {$bindingKey} OR (status = {$completedBindingKey} AND {$exchangeDeliveredItemExistsSql}))";
            }
            $bindings[$bindingKey] = $statusValue;
            return "status = {$bindingKey}";
        };

        $status = trim((string) ($filters['status'] ?? ''));
        if ($status !== '' && $status !== 'All') {
            $statusValues = array_map('trim', explode(',', $status));
            if (count($statusValues) === 1) {
                $where .= ' AND ' . $buildStatusCondition($statusValues[0], ':status');
            } else {
                $statusConditions = [];
                foreach ($statusValues as $i => $sv) {
                    $statusConditions[] = $buildStatusCondition($sv, ':status_' . $i);
                }
                $where .= ' AND (' . implode(' OR ', $statusConditions) . ')';
            }
        }

        // Support exclusion filter from frontend: statusNot (comma-separated)
        $statusNot = trim((string) ($filters['statusNot'] ?? ''));
        if ($statusNot !== '') {
            $statusNotValues = array_map('trim', explode(',', $statusNot));
            if (count($statusNotValues) === 1) {
                $where .= ' AND NOT (' . $buildStatusCondition($statusNotValues[0], ':status_not') . ')';
            } else {
                $notConditions = [];
                foreach ($statusNotValues as $i => $sv) {
                    $key = ':status_not_' . $i;
                    $notConditions[] = 'NOT (' . $buildStatusCondition($sv, $key) . ')';
                }
                $where .= ' AND ' . implode(' AND ', $notConditions);
            }
        }
        // Keep the server-side filter mutually exclusive and aligned with the
        // payment badges used by the list and detail screens.
        $orderSettlementTotalSql = "(CASE WHEN status = 'Cancelled' THEN 0 ELSE total END)";
        $paymentStatusSql = "(CASE
            WHEN paidAmount > {$orderSettlementTotalSql} THEN 'Overpaid'
            WHEN paidAmount <= 0 AND LOWER(COALESCE(history, '')) LIKE '%refund%' THEN 'Refunded'
            WHEN {$orderSettlementTotalSql} <= 0 THEN 'Paid'
            WHEN paidAmount <= 0 THEN 'Unpaid'
            WHEN paidAmount < {$orderSettlementTotalSql} THEN 'Partially Paid'
            ELSE 'Paid'
        END)";
        $paymentStatus = trim((string) ($filters['paymentStatus'] ?? ''));
        if ($paymentStatus !== '') {
            $paymentStatusValues = array_map('trim', explode(',', $paymentStatus));
            if (count($paymentStatusValues) === 1) {
                $where .= " AND {$paymentStatusSql} = :payment_status";
                $bindings[':payment_status'] = $paymentStatusValues[0];
            } else {
                $psOrClauses = [];
                foreach ($paymentStatusValues as $i => $psv) {
                    $psOrClauses[] = "{$paymentStatusSql} = :payment_status_{$i}";
                    $bindings[":payment_status_{$i}"] = $psv;
                }
                $where .= ' AND (' . implode(' OR ', $psOrClauses) . ')';
            }
        }
        $paymentStatusNot = trim((string) ($filters['paymentStatusNot'] ?? ''));
        if ($paymentStatusNot !== '') {
            $paymentStatusNotValues = array_map('trim', explode(',', $paymentStatusNot));
            if (count($paymentStatusNotValues) === 1) {
                $where .= " AND {$paymentStatusSql} <> :payment_status_not";
                $bindings[':payment_status_not'] = $paymentStatusNotValues[0];
            } else {
                $psnAndClauses = [];
                foreach ($paymentStatusNotValues as $i => $psnv) {
                    $psnAndClauses[] = "{$paymentStatusSql} <> :payment_status_not_{$i}";
                    $bindings[":payment_status_not_{$i}"] = $psnv;
                }
                $where .= ' AND (' . implode(' AND ', $psnAndClauses) . ')';
            }
        }

        $sourceAd = trim((string) ($filters['sourceAd'] ?? ''));
        if ($sourceAd !== '') {
            $where .= ' AND sourceAd = :source_ad';
            $bindings[':source_ad'] = $sourceAd;
        }
        $sourceAdNot = trim((string) ($filters['sourceAdNot'] ?? ''));
        if ($sourceAdNot !== '') {
            $where .= " AND COALESCE(sourceAd, '') <> :source_ad_not";
            $bindings[':source_ad_not'] = $sourceAdNot;
        }

        $orderNumber = trim((string) ($filters['orderNumber'] ?? ''));
        $this->appendEncodedTextFilter($where, $bindings, 'orderNumber', $orderNumber, 'order_number');
        $orderNumberNot = trim((string) ($filters['orderNumberNot'] ?? ''));
        $this->appendEncodedTextFilter($where, $bindings, 'orderNumber', $orderNumberNot, 'order_number_not', true);

        $customerName = trim((string) ($filters['customerName'] ?? ''));
        $this->appendEncodedTextFilter($where, $bindings, 'customerName', $customerName, 'customer_name');
        $customerNameNot = trim((string) ($filters['customerNameNot'] ?? ''));
        $this->appendEncodedTextFilter($where, $bindings, 'customerName', $customerNameNot, 'customer_name_not', true);

        $customerPhone = trim((string) ($filters['customerPhone'] ?? ''));
        $this->appendEncodedTextFilter($where, $bindings, 'customerPhone', $customerPhone, 'customer_phone');
        $customerPhoneNot = trim((string) ($filters['customerPhoneNot'] ?? ''));
        $this->appendEncodedTextFilter($where, $bindings, 'customerPhone', $customerPhoneNot, 'customer_phone_not', true);

        $company = trim((string) ($filters['company'] ?? ''));
        $this->appendEncodedTextFilter($where, $bindings, 'JSON_UNQUOTE(JSON_EXTRACT(pageSnapshot, "$.name"))', $company, 'company');
        $companyNot = trim((string) ($filters['companyNot'] ?? ''));
        $this->appendEncodedTextFilter($where, $bindings, 'JSON_UNQUOTE(JSON_EXTRACT(pageSnapshot, "$.name"))', $companyNot, 'company_not', true);

        $courier = trim((string) ($filters['courier'] ?? ''));
        if ($courier !== '') {
            $normalizedCourier = strtolower($courier);
            switch ($normalizedCourier) {
                case 'steadfast':
                    $where .= ' AND (
                        LOWER(COALESCE(JSON_UNQUOTE(JSON_EXTRACT(history, "$.courier")), "")) LIKE :courier_like
                        OR TRIM(COALESCE(steadfastConsignmentId, "")) <> ""
                    )';
                    $bindings[':courier_like'] = '%steadfast%';
                    break;
                case 'carrybee':
                    $where .= ' AND (
                        LOWER(COALESCE(JSON_UNQUOTE(JSON_EXTRACT(history, "$.courier")), "")) LIKE :courier_like
                        OR TRIM(COALESCE(carrybeeConsignmentId, "")) <> ""
                    )';
                    $bindings[':courier_like'] = '%carrybee%';
                    break;
                case 'paperfly':
                    $where .= ' AND (
                        LOWER(COALESCE(JSON_UNQUOTE(JSON_EXTRACT(history, "$.courier")), "")) LIKE :courier_like
                        OR TRIM(COALESCE(paperflyTrackingNumber, "")) <> ""
                    )';
                    $bindings[':courier_like'] = '%paperfly%';
                    break;
                case 'pathao':
                    $where .= ' AND (
                        LOWER(COALESCE(JSON_UNQUOTE(JSON_EXTRACT(history, "$.courier")), "")) LIKE :courier_like
                        OR TRIM(COALESCE(pathaoConsignmentId, "")) <> ""
                    )';
                    $bindings[':courier_like'] = '%pathao%';
                    break;
                case 'manual':
                case 'manual/other':
                case 'manual-other':
                    $where .= ' AND TRIM(COALESCE(JSON_UNQUOTE(JSON_EXTRACT(history, "$.courier")), "")) <> ""'
                        . ' AND LOWER(COALESCE(JSON_UNQUOTE(JSON_EXTRACT(history, "$.courier")), "")) NOT LIKE :manual_avoid_steadfast'
                        . ' AND LOWER(COALESCE(JSON_UNQUOTE(JSON_EXTRACT(history, "$.courier")), "")) NOT LIKE :manual_avoid_carrybee'
                        . ' AND LOWER(COALESCE(JSON_UNQUOTE(JSON_EXTRACT(history, "$.courier")), "")) NOT LIKE :manual_avoid_paperfly'
                        . ' AND LOWER(COALESCE(JSON_UNQUOTE(JSON_EXTRACT(history, "$.courier")), "")) NOT LIKE :manual_avoid_pathao'
                        . ' AND TRIM(COALESCE(steadfastConsignmentId, "")) = ""'
                        . ' AND TRIM(COALESCE(carrybeeConsignmentId, "")) = ""'
                        . ' AND TRIM(COALESCE(paperflyTrackingNumber, "")) = ""'
                        . ' AND TRIM(COALESCE(pathaoConsignmentId, "")) = ""';
                    $bindings[':manual_avoid_steadfast'] = '%steadfast%';
                    $bindings[':manual_avoid_carrybee'] = '%carrybee%';
                    $bindings[':manual_avoid_paperfly'] = '%paperfly%';
                    $bindings[':manual_avoid_pathao'] = '%pathao%';
                    break;
                default:
                    $where .= ' AND LOWER(COALESCE(JSON_UNQUOTE(JSON_EXTRACT(history, "$.courier")), "")) LIKE :courier_like';
                    $bindings[':courier_like'] = '%' . strtolower($courier) . '%';
                    break;
            }
        }
        $courierNot = trim((string) ($filters['courierNot'] ?? ''));
        if ($courierNot !== '') {
            $normalizedCourierNot = strtolower($courierNot);
            switch ($normalizedCourierNot) {
                case 'steadfast':
                    $where .= ' AND NOT (
                        LOWER(COALESCE(JSON_UNQUOTE(JSON_EXTRACT(history, "$.courier")), "")) LIKE :courier_not_like
                        OR TRIM(COALESCE(steadfastConsignmentId, "")) <> ""
                    )';
                    $bindings[':courier_not_like'] = '%steadfast%';
                    break;
                case 'carrybee':
                    $where .= ' AND NOT (
                        LOWER(COALESCE(JSON_UNQUOTE(JSON_EXTRACT(history, "$.courier")), "")) LIKE :courier_not_like
                        OR TRIM(COALESCE(carrybeeConsignmentId, "")) <> ""
                    )';
                    $bindings[':courier_not_like'] = '%carrybee%';
                    break;
                case 'paperfly':
                    $where .= ' AND NOT (
                        LOWER(COALESCE(JSON_UNQUOTE(JSON_EXTRACT(history, "$.courier")), "")) LIKE :courier_not_like
                        OR TRIM(COALESCE(paperflyTrackingNumber, "")) <> ""
                    )';
                    $bindings[':courier_not_like'] = '%paperfly%';
                    break;
                case 'pathao':
                    $where .= ' AND NOT (
                        LOWER(COALESCE(JSON_UNQUOTE(JSON_EXTRACT(history, "$.courier")), "")) LIKE :courier_not_like
                        OR TRIM(COALESCE(pathaoConsignmentId, "")) <> ""
                    )';
                    $bindings[':courier_not_like'] = '%pathao%';
                    break;
                case 'manual':
                case 'manual/other':
                case 'manual-other':
                    $where .= ' AND (
                        LOWER(COALESCE(JSON_UNQUOTE(JSON_EXTRACT(history, "$.courier")), "")) LIKE :manual_not_match_steadfast
                        OR LOWER(COALESCE(JSON_UNQUOTE(JSON_EXTRACT(history, "$.courier")), "")) LIKE :manual_not_match_carrybee
                        OR LOWER(COALESCE(JSON_UNQUOTE(JSON_EXTRACT(history, "$.courier")), "")) LIKE :manual_not_match_paperfly
                        OR LOWER(COALESCE(JSON_UNQUOTE(JSON_EXTRACT(history, "$.courier")), "")) LIKE :manual_not_match_pathao
                        OR TRIM(COALESCE(JSON_UNQUOTE(JSON_EXTRACT(history, "$.courier")), "")) = ""
                        OR TRIM(COALESCE(steadfastConsignmentId, "")) <> ""
                        OR TRIM(COALESCE(carrybeeConsignmentId, "")) <> ""
                        OR TRIM(COALESCE(paperflyTrackingNumber, "")) <> ""
                        OR TRIM(COALESCE(pathaoConsignmentId, "")) <> ""
                    )';
                    $bindings[':manual_not_match_steadfast'] = '%steadfast%';
                    $bindings[':manual_not_match_carrybee'] = '%carrybee%';
                    $bindings[':manual_not_match_paperfly'] = '%paperfly%';
                    $bindings[':manual_not_match_pathao'] = '%pathao%';
                    break;
                default:
                    $where .= ' AND NOT LOWER(COALESCE(JSON_UNQUOTE(JSON_EXTRACT(history, "$.courier")), "")) LIKE :courier_not_like';
                    $bindings[':courier_not_like'] = '%' . strtolower($courierNot) . '%';
                    break;
            }
        }

        // Handle datetime filtering - either by createdAt or by status change datetime column
        $statusHistoryField = $filters['statusHistoryField'] ?? null;
        $filterByStatusChange = !empty($filters['filterByStatusChange']);
        $statusAtColumn = null;

        if ($filterByStatusChange && $statusHistoryField && $statusHistoryField !== 'created') {
            $statusAtColumnMap = [
                'processing' => 'processedAt',
                'courier' => 'courierAssignedAt',
                'picked' => 'pickedAt',
                'completed' => 'completedAt',
                'returned' => 'returnedAt',
                'cancelled' => 'cancelledAt',
            'partiallyDelivered' => 'partialDeliveredAt',
                'exchangeProcessing' => 'exchangeProcessingAt',
                'exchangePicked' => 'exchangePickedAt',
                'exchangeDelivered' => 'exchangeDeliveredAt',
                'exchangeReturned' => 'exchangeReturnedAt',
                'exchangeCancelled' => 'exchangeCancelledAt',
            ];
            $statusAtColumn = $statusAtColumnMap[$statusHistoryField] ?? null;
        }

        if (!empty($filters['from'])) {
            $fromFilter = $this->normalizeDateTimeInput((string) $filters['from']);
            if ($statusAtColumn) {
                $where .= " AND {$statusAtColumn} >= :from";
            } else {
                $where .= ' AND createdAt >= :from';
            }
            $bindings[':from'] = $fromFilter;
        }
        if (!empty($filters['to'])) {
            $toFilter = $this->normalizeDateTimeInput((string) $filters['to']);
            if ($statusAtColumn) {
                $where .= " AND {$statusAtColumn} <= :to";
            } else {
                $where .= ' AND createdAt <= :to';
            }
            $bindings[':to'] = $toFilter;
        }

        if (!empty($filters['createdFrom'])) {
            $where .= ' AND createdAt >= :created_from';
            $bindings[':created_from'] = $this->normalizeDateTimeInput((string) $filters['createdFrom']);
        }
        if (!empty($filters['createdTo'])) {
            $where .= ' AND createdAt <= :created_to';
            $bindings[':created_to'] = $this->normalizeDateTimeInput((string) $filters['createdTo']);
        }

        $createdByIds = is_array($filters['createdByIds'] ?? null) ? $filters['createdByIds'] : [];
        $createdByIds = array_values(array_filter(array_map('strval', $createdByIds), static fn(string $id): bool => trim($id) !== ''));
        if ($createdByIds !== []) {
            [$placeholders, $inBindings] = $this->inClause($createdByIds, 'created_by');
            $where .= ' AND createdBy IN (' . implode(', ', $placeholders) . ')';
            $bindings += $inBindings;
        }

        $createdByNotIds = is_array($filters['createdByNotIds'] ?? null) ? $filters['createdByNotIds'] : [];
        $createdByNotIds = array_values(array_filter(array_map('strval', $createdByNotIds), static fn(string $id): bool => trim($id) !== ''));
        if ($createdByNotIds !== []) {
            [$placeholders, $notBindings] = $this->inClause($createdByNotIds, 'created_by_not');
            $where .= ' AND createdBy NOT IN (' . implode(', ', $placeholders) . ')';
            $bindings += $notBindings;
        }

        $search = trim((string) ($filters['search'] ?? ''));
        if ($search !== '') {
            $where .= " AND CONVERT(CONCAT_WS(' ',
                id, orderNumber, orderDate, customerId, customerName, customerPhone, customerAddress,
                createdBy, creatorName, status, items, CAST(subtotal AS CHAR), CAST(discount AS CHAR),
                CAST(shipping AS CHAR), CAST(total AS CHAR), CAST(paidAmount AS CHAR), notes, history,
                JSON_UNQUOTE(JSON_EXTRACT(pageSnapshot, '$.name')), carrybeeConsignmentId, steadfastConsignmentId, paperflyTrackingNumber,
                pathaoConsignmentId, exchangeCourier, exchangeSteadfastConsignmentId,
                exchangeCarrybeeConsignmentId, exchangePaperflyTrackingNumber,
                exchangePathaoConsignmentId, exchangeCourierHistory, sourceAd, createdAt
            ) USING utf8mb4) COLLATE utf8mb4_unicode_ci LIKE :raw_order_search ESCAPE '='";
            $bindings[':raw_order_search'] = '%' . str_replace(['=', '%', '_'], ['==', '=%', '=_'], $search) . '%';
        }

        $countRow = $this->database->fetchOne("SELECT COUNT(*) AS count FROM orders_with_customer_creator {$where}", $bindings);

        $selectColumns = "id,
                orderNumber,
                orderDate,
                customerId,
                pageId,
                customerName,
                customerPhone,
                customerAddress,
                createdBy,
                creatorName,
                status,
                items,
                subtotal,
                discount,
                (SELECT is_pos FROM orders WHERE id = orders_with_customer_creator.id) AS isPos,
                shipping,
                total,
                paidAmount,
                notes,
                history,
                createdAt,
                deletedAt,
                deletedBy,
                carrybeeConsignmentId,
                steadfastConsignmentId,
                steadfastInvoice,
                steadfastTrackingLink,
                paperflyTrackingNumber,
                pathaoConsignmentId,
                exchangeCourier,
                exchangeSteadfastConsignmentId,
                exchangeCarrybeeConsignmentId,
                exchangePaperflyTrackingNumber,
                exchangePathaoConsignmentId,
                exchangeCourierHistory,
                sourceAd,
                processedAt,
                courierAssignedAt,
                pickedAt,
                completedAt,
                returnedAt,
                cancelledAt,
                partialDeliveredAt,
                exchangeProcessingAt,
                exchangePickedAt,
                exchangeDeliveredAt,
                exchangeReturnedAt,
                exchangeCancelledAt,
                (SELECT partial_delivery_action_required FROM orders WHERE id = orders_with_customer_creator.id) AS partialDeliveryActionRequired,
                (SELECT courier_return_action_required FROM orders WHERE id = orders_with_customer_creator.id) AS courierReturnActionRequired,
                (SELECT survey_response FROM orders WHERE id = orders_with_customer_creator.id) AS surveyResponse,
                (SELECT survey_response_translation FROM orders WHERE id = orders_with_customer_creator.id) AS surveyResponseTranslation";

        $rows = $this->database->fetchAll(
            "SELECT {$selectColumns}
             FROM orders_with_customer_creator
             {$where}
             ORDER BY createdAt DESC, id DESC
             LIMIT {$pageSize} OFFSET {$offset}",
            $bindings
        );

        return [
            'data' => array_map(fn(array $row): array => $this->mapOrder($row), $rows),
            'count' => (int) ($countRow['count'] ?? 0),
        ];
    }

    /**
     * Return distinct values for order filter dropdowns.
     * Optionally filtered by a search query for search-as-you-type.
     */
    public function fetchOrderFilterOptions(array $params = []): array
    {
        $search = trim((string) ($params['search'] ?? ''));
        $field = trim((string) ($params['field'] ?? ''));
        $limit = 50;
        $like = $search !== '' ? '%' . $search . '%' : null;

        // Scope: 'pos' returns options seen on POS sales; anything else
        // excludes POS sales so the Orders page never suggests them.
        $isPos = !empty($params['pos']);
        $isPosSql = $isPos
            ? '(SELECT is_pos FROM orders WHERE id = orders_with_customer_creator.id) = 1'
            : '(SELECT is_pos FROM orders WHERE id = orders_with_customer_creator.id) = 0';

        $result = [];

        if ($field === '' || $field === 'customerNames') {
            $sql = 'SELECT DISTINCT customerName FROM orders_with_customer_creator WHERE deletedAt IS NULL AND ' . $isPosSql . ' AND TRIM(COALESCE(customerName, "")) <> ""';
            $bindings = [];
            if ($like && $field === 'customerNames') { $sql .= ' AND customerName LIKE :q'; $bindings[':q'] = $like; }
            $sql .= ' ORDER BY customerName LIMIT ' . $limit;
            $result['customerNames'] = array_column($this->database->fetchAll($sql, $bindings), 'customerName');
        }

        if ($field === '' || $field === 'customerPhones') {
            $sql = 'SELECT DISTINCT customerPhone FROM orders_with_customer_creator WHERE deletedAt IS NULL AND ' . $isPosSql . ' AND TRIM(COALESCE(customerPhone, "")) <> ""';
            $bindings = [];
            if ($like && $field === 'customerPhones') { $sql .= ' AND customerPhone LIKE :q'; $bindings[':q'] = $like; }
            $sql .= ' ORDER BY customerPhone LIMIT ' . $limit;
            $result['customerPhones'] = array_column($this->database->fetchAll($sql, $bindings), 'customerPhone');
        }

        if ($field === '' || $field === 'orderNumbers') {
            $sql = 'SELECT DISTINCT orderNumber FROM orders_with_customer_creator WHERE deletedAt IS NULL AND ' . $isPosSql . ' AND TRIM(COALESCE(orderNumber, "")) <> ""';
            $bindings = [];
            if ($like && $field === 'orderNumbers') { $sql .= ' AND orderNumber LIKE :q'; $bindings[':q'] = $like; }
            $sql .= ' ORDER BY orderNumber LIMIT ' . $limit;
            $result['orderNumbers'] = array_column($this->database->fetchAll($sql, $bindings), 'orderNumber');
        }

        if ($field === '' || $field === 'companyNames') {
            $sql = 'SELECT DISTINCT JSON_UNQUOTE(JSON_EXTRACT(pageSnapshot, "$.name")) AS companyName FROM orders_with_customer_creator WHERE deletedAt IS NULL AND ' . $isPosSql . ' AND TRIM(COALESCE(JSON_UNQUOTE(JSON_EXTRACT(pageSnapshot, "$.name")), "")) <> ""';
            $bindings = [];
            if ($like && $field === 'companyNames') { $sql .= ' AND JSON_UNQUOTE(JSON_EXTRACT(pageSnapshot, "$.name")) LIKE :q'; $bindings[':q'] = $like; }
            $sql .= ' ORDER BY companyName LIMIT ' . $limit;
            $result['companyNames'] = array_column($this->database->fetchAll($sql, $bindings), 'companyName');
        }

        if ($field === '' || $field === 'courierNames') {
            $result['courierNames'] = ['SteadFast', 'CarryBee', 'Paperfly', 'Pathao', 'Manual/Other'];
        }

        return $result;
    }

    /**
     * Return distinct values for customer filter dropdowns.
     */
    public function fetchCustomerFilterOptions(array $params = []): array
    {
        $search = trim((string) ($params['search'] ?? ''));
        $field = trim((string) ($params['field'] ?? ''));
        $limit = 50;
        $like = $search !== '' ? '%' . $search . '%' : null;

        $result = [];

        if ($field === '' || $field === 'names') {
            $sql = 'SELECT DISTINCT name FROM customers WHERE deleted_at IS NULL AND is_walkin = 0 AND TRIM(COALESCE(name, "")) <> ""';
            $bindings = [];
            if ($like && $field === 'names') { $sql .= ' AND name LIKE :q'; $bindings[':q'] = $like; }
            $sql .= ' ORDER BY name LIMIT ' . $limit;
            $result['names'] = array_column($this->database->fetchAll($sql, $bindings), 'name');
        }

        if ($field === '' || $field === 'phones') {
            $sql = 'SELECT DISTINCT phone FROM customers WHERE deleted_at IS NULL AND is_walkin = 0 AND TRIM(COALESCE(phone, "")) <> ""';
            $bindings = [];
            if ($like && $field === 'phones') { $sql .= ' AND phone LIKE :q'; $bindings[':q'] = $like; }
            $sql .= ' ORDER BY phone LIMIT ' . $limit;
            $result['phones'] = array_column($this->database->fetchAll($sql, $bindings), 'phone');
        }

        if ($field === '' || $field === 'addresses') {
            $sql = 'SELECT DISTINCT address FROM customers WHERE deleted_at IS NULL AND is_walkin = 0 AND TRIM(COALESCE(address, "")) <> ""';
            $bindings = [];
            if ($like && $field === 'addresses') { $sql .= ' AND address LIKE :q'; $bindings[':q'] = $like; }
            $sql .= ' ORDER BY address LIMIT ' . $limit;
            $result['addresses'] = array_column($this->database->fetchAll($sql, $bindings), 'address');
        }

        return $result;
    }

    /**
     * Return distinct values for product filter dropdowns.
     */
    public function fetchProductFilterOptions(array $params = []): array
    {
        $search = trim((string) ($params['search'] ?? ''));
        $field = trim((string) ($params['field'] ?? ''));
        $limit = 50;
        // Normalize the search string for consistent Unicode matching
        $normalizedSearch = $this->normalizeUnicodeString($search);
        $escapedSearch = str_replace(['=', '%', '_'], ['==', '=%', '=_'], $normalizedSearch);
        $like = $search !== '' ? '%' . $escapedSearch . '%' : null;

        $result = [];

        if ($field === '' || $field === 'names') {
            $sql = 'SELECT DISTINCT name FROM products WHERE deleted_at IS NULL AND TRIM(COALESCE(name, "")) <> ""';
            $bindings = [];
            if ($like && $field === 'names') { $sql .= ' AND name LIKE :q'; $bindings[':q'] = $like; }
            $sql .= ' ORDER BY name LIMIT ' . $limit;
            $result['names'] = array_column($this->database->fetchAll($sql, $bindings), 'name');
        }

        if ($field === '' || $field === 'categories') {
            $sql = 'SELECT DISTINCT category FROM products WHERE deleted_at IS NULL AND TRIM(COALESCE(category, "")) <> ""';
            $bindings = [];
            if ($like && $field === 'categories') { $sql .= ' AND category LIKE :q'; $bindings[':q'] = $like; }
            $sql .= ' ORDER BY category LIMIT ' . $limit;
            $result['categories'] = array_column($this->database->fetchAll($sql, $bindings), 'category');
        }

        if ($field === '' || $field === 'skus') {
            $sql = 'SELECT DISTINCT sku FROM products WHERE deleted_at IS NULL AND TRIM(COALESCE(sku, "")) <> ""';
            $bindings = [];
            if ($like && $field === 'skus') { $sql .= ' AND sku LIKE :q'; $bindings[':q'] = $like; }
            $sql .= ' ORDER BY sku LIMIT ' . $limit;
            $result['skus'] = array_column($this->database->fetchAll($sql, $bindings), 'sku');
        }

        return $result;
    }

    /**
     * Return distinct values for transaction filter dropdowns.
     */
    public function fetchTransactionFilterOptions(array $params = []): array
    {
        $search = trim((string) ($params['search'] ?? ''));
        $field = trim((string) ($params['field'] ?? ''));
        $limit = 50;
        $like = $search !== '' ? '%' . $search . '%' : null;

        $result = [];

        if ($field === '' || $field === 'accounts') {
            $sql = 'SELECT DISTINCT accountName FROM transactions_with_relations WHERE deletedAt IS NULL AND TRIM(COALESCE(accountName, "")) <> ""';
            $bindings = [];
            if ($like && $field === 'accounts') { $sql .= ' AND accountName LIKE :q'; $bindings[':q'] = $like; }
            $sql .= ' ORDER BY accountName LIMIT ' . $limit;
            $result['accounts'] = array_column($this->database->fetchAll($sql, $bindings), 'accountName');
        }

        if ($field === '' || $field === 'contacts') {
            $sql = 'SELECT DISTINCT contactName FROM transactions_with_relations WHERE deletedAt IS NULL AND TRIM(COALESCE(contactName, "")) <> ""';
            $bindings = [];
            if ($like && $field === 'contacts') { $sql .= ' AND contactName LIKE :q'; $bindings[':q'] = $like; }
            $sql .= ' ORDER BY contactName LIMIT ' . $limit;
            $result['contacts'] = array_column($this->database->fetchAll($sql, $bindings), 'contactName');
        }

        if ($field === '' || $field === 'paymentMethods') {
            $sql = 'SELECT DISTINCT paymentMethod FROM transactions_with_relations WHERE deletedAt IS NULL AND TRIM(COALESCE(paymentMethod, "")) <> ""';
            $bindings = [];
            if ($like && $field === 'paymentMethods') { $sql .= ' AND paymentMethod LIKE :q'; $bindings[':q'] = $like; }
            $sql .= ' ORDER BY paymentMethod LIMIT ' . $limit;
            $result['paymentMethods'] = array_column($this->database->fetchAll($sql, $bindings), 'paymentMethod');
        }

        return $result;
    }

    /**
     * Return distinct values for bill filter dropdowns.
     */
    public function fetchBillFilterOptions(array $params = []): array
    {
        $search = trim((string) ($params['search'] ?? ''));
        $field = trim((string) ($params['field'] ?? ''));
        $limit = 50;
        $like = $search !== '' ? '%' . $search . '%' : null;

        $result = [];

        if ($field === '' || $field === 'billNumbers') {
            $sql = 'SELECT DISTINCT bill_number FROM bills WHERE deleted_at IS NULL AND TRIM(COALESCE(bill_number, "")) <> ""';
            $bindings = [];
            if ($like && $field === 'billNumbers') { $sql .= ' AND bill_number LIKE :q'; $bindings[':q'] = $like; }
            $sql .= ' ORDER BY bill_number LIMIT ' . $limit;
            $result['billNumbers'] = array_column($this->database->fetchAll($sql, $bindings), 'bill_number');
        }

        if ($field === '' || $field === 'vendorNames') {
            $sql = "SELECT DISTINCT v.name FROM bills b JOIN vendors v ON b.vendor_id = v.id WHERE b.deleted_at IS NULL AND v.deleted_at IS NULL AND TRIM(COALESCE(v.name, '')) <> ''";
            $bindings = [];
            if ($like && $field === 'vendorNames') { $sql .= ' AND v.name LIKE :q'; $bindings[':q'] = $like; }
            $sql .= ' ORDER BY v.name LIMIT ' . $limit;
            $result['vendorNames'] = array_column($this->database->fetchAll($sql, $bindings), 'name');
        }

        if ($field === '' || $field === 'vendorPhones') {
            $sql = "SELECT DISTINCT v.phone FROM bills b JOIN vendors v ON b.vendor_id = v.id WHERE b.deleted_at IS NULL AND v.deleted_at IS NULL AND TRIM(COALESCE(v.phone, '')) <> ''";
            $bindings = [];
            if ($like && $field === 'vendorPhones') { $sql .= ' AND v.phone LIKE :q'; $bindings[':q'] = $like; }
            $sql .= ' ORDER BY v.phone LIMIT ' . $limit;
            $result['vendorPhones'] = array_column($this->database->fetchAll($sql, $bindings), 'phone');
        }

        return $result;
    }

    /**
     * Return distinct values for vendor filter dropdowns.
     */
    public function fetchVendorFilterOptions(array $params = []): array
    {
        $search = trim((string) ($params['search'] ?? ''));
        $field = trim((string) ($params['field'] ?? ''));
        $limit = 50;
        $like = $search !== '' ? '%' . $search . '%' : null;

        $result = [];

        if ($field === '' || $field === 'names') {
            $sql = 'SELECT DISTINCT name FROM vendors WHERE deleted_at IS NULL AND TRIM(COALESCE(name, "")) <> ""';
            $bindings = [];
            if ($like && $field === 'names') { $sql .= ' AND name LIKE :q'; $bindings[':q'] = $like; }
            $sql .= ' ORDER BY name LIMIT ' . $limit;
            $result['names'] = array_column($this->database->fetchAll($sql, $bindings), 'name');
        }

        if ($field === '' || $field === 'phones') {
            $sql = 'SELECT DISTINCT phone FROM vendors WHERE deleted_at IS NULL AND TRIM(COALESCE(phone, "")) <> ""';
            $bindings = [];
            if ($like && $field === 'phones') { $sql .= ' AND phone LIKE :q'; $bindings[':q'] = $like; }
            $sql .= ' ORDER BY phone LIMIT ' . $limit;
            $result['phones'] = array_column($this->database->fetchAll($sql, $bindings), 'phone');
        }

        if ($field === '' || $field === 'addresses') {
            $sql = 'SELECT DISTINCT address FROM vendors WHERE deleted_at IS NULL AND TRIM(COALESCE(address, "")) <> ""';
            $bindings = [];
            if ($like && $field === 'addresses') { $sql .= ' AND address LIKE :q'; $bindings[':q'] = $like; }
            $sql .= ' ORDER BY address LIMIT ' . $limit;
            $result['addresses'] = array_column($this->database->fetchAll($sql, $bindings), 'address');
        }

        return $result;
    }

    /**
     * Return distinct values for recycle bin filter dropdowns.
     */
    public function fetchRecycleBinFilterOptions(array $params = []): array
    {
        $search = trim((string) ($params['search'] ?? ''));
        $field = trim((string) ($params['field'] ?? ''));
        $limit = 50;
        $like = $search !== '' ? '%' . $search . '%' : null;

        $result = [];

        $tables = [
            'orders' => 'order_number',
            'customers' => 'name',
            'products' => 'name',
            'vendors' => 'name',
            'bills' => 'bill_number',
            'transactions' => 'description',
            'users' => 'name',
            'accounts' => 'name',
        ];

        $deletedByNames = [];
        $titles = [];

        foreach ($tables as $table => $titleCol) {
            // Recycle-bin support is intentionally schema-driven. Older
            // deployments can contain non-recyclable tables (such as accounts)
            // without deleted_at/deleted_by columns. Those tables must not make
            // the entire filter-options request fail.
            if (
                !$this->tableExists($table)
                || !$this->columnExists($table, 'deleted_at')
                || !$this->columnExists($table, $titleCol)
            ) {
                continue;
            }

            if (($field === '' || $field === 'deletedByNames') && $this->columnExists($table, 'deleted_by')) {
                $sql = "SELECT DISTINCT u.name AS deletedByName FROM `{$table}` t LEFT JOIN users u ON t.deleted_by = u.id WHERE t.deleted_at IS NOT NULL AND t.deleted_by IS NOT NULL AND t.deleted_by <> ''";
                $bindings = [];
                if ($like) { $sql .= ' AND u.name LIKE :q'; $bindings[':q'] = $like; }
                $sql .= ' LIMIT ' . $limit;
                $rows = $this->database->fetchAll($sql, $bindings);
                foreach ($rows as $row) {
                    $name = trim((string) ($row['deletedByName'] ?? ''));
                    if ($name !== '') $deletedByNames[$name] = true;
                }
            }

            if ($field === '' || $field === 'titles') {
                $sql = "SELECT DISTINCT `{$titleCol}` AS title FROM `{$table}` WHERE deleted_at IS NOT NULL";
                $bindings = [];
                if ($like) { $sql .= " AND `{$titleCol}` LIKE :q"; $bindings[':q'] = $like; }
                $sql .= ' LIMIT ' . $limit;
                $rows = $this->database->fetchAll($sql, $bindings);
                foreach ($rows as $row) {
                    $title = trim((string) ($row['title'] ?? ''));
                    if ($title !== '') $titles[$title] = true;
                }
            }
        }

        if ($field === '' || $field === 'deletedByNames') {
            $result['deletedByNames'] = array_values(array_keys($deletedByNames));
            sort($result['deletedByNames']);
        }
        if ($field === '' || $field === 'titles') {
            $result['titles'] = array_values(array_keys($titles));
            sort($result['titles']);
        }

        return $result;
    }

    public function fetchOrderById(array $params): ?array
    {
        $row = $this->fetchOrderRowById(trim((string) ($params['id'] ?? '')));
        if ($row === null) {
            return null;
        }

        $order = $this->mapOrder($row);
        $order['statusTimestamps'] = [];
        if ($this->tableExists('order_status_undo_events')) {
            $statusEvents = $this->database->fetchAll(
                'SELECT to_status, created_at
                 FROM order_status_undo_events
                 WHERE order_id = :order_id AND undone_at IS NULL
                 ORDER BY created_at ASC, id ASC',
                [':order_id' => (string) $row['id']]
            );
            $timestampKeys = [
                'Processing' => 'processing',
                'Cutting and Sewing' => 'cuttingAndSewing',
                'Ready' => 'ready',
                'Courier assigned' => 'courier',
                'Picked' => 'picked',
                'Completed' => 'completed',
                'Returned' => 'returned',
                'Cancelled' => 'cancelled',
                'Exchange processing' => 'exchangeProcessing',
                'Exchange picked' => 'exchangePicked',
                'Exchange delivered' => 'exchangeDelivered',
                'Exchange returned' => 'exchangeReturned',
                'Exchange cancelled' => 'exchangeCancelled',
            ];
            foreach ($statusEvents as $statusEvent) {
                $key = $timestampKeys[trim((string) ($statusEvent['to_status'] ?? ''))] ?? null;
                $timestamp = $this->toIso($statusEvent['created_at'] ?? null);
                if ($key !== null && $timestamp !== null) {
                    $order['statusTimestamps'][$key] = $timestamp;
                }
            }
        }
        $order['surveyEvents'] = [];
        if ($this->tableExists('voice_survey_events')) {
            $events = $this->database->fetchAll(
                'SELECT id, survey_id, event_type, call_status, response, details, created_at
                 FROM voice_survey_events
                 WHERE order_id = :order_id
                 ORDER BY created_at ASC, id ASC',
                [':order_id' => (string) $row['id']]
            );
            $order['surveyEvents'] = array_map(fn (array $event): array => [
                'id' => (string) $event['id'],
                'surveyId' => $this->nullableString($event['survey_id'] ?? null),
                'eventType' => (string) ($event['event_type'] ?? ''),
                'callStatus' => $this->nullableString($event['call_status'] ?? null),
                'response' => $this->nullableString($event['response'] ?? null),
                'details' => $this->nullableString($event['details'] ?? null),
                'createdAt' => $this->toIso($event['created_at'] ?? null) ?? '',
            ], $events);
        }

        $order['smsHistory'] = [];
        if ($this->tableExists('sms_history')) {
            $smsRows = $this->database->fetchAll(
                'SELECT id, recipients, message, status, response, created_at
                 FROM sms_history
                 WHERE JSON_CONTAINS(customer_ids, JSON_QUOTE(:customer_id))
                 ORDER BY created_at ASC, id ASC',
                [':customer_id' => (string) $row['customer_id']]
            );
            $order['smsHistory'] = array_map(function (array $sms): array {
                $decodedResponse = json_decode((string) ($sms['response'] ?? ''), true);
                return [
                    'id' => (string) ($sms['id'] ?? ''),
                    'recipients' => (string) ($sms['recipients'] ?? ''),
                    'message' => (string) ($sms['message'] ?? ''),
                    'status' => (string) ($sms['status'] ?? ''),
                    'response' => is_array($decodedResponse) ? $decodedResponse : null,
                    'createdAt' => $this->toIso($sms['created_at'] ?? null) ?? '',
                ];
            }, $smsRows);
        }

        $order['additionalExpenses'] = [];
        $additionalExpenseRows = $this->database->fetchAll(
            "SELECT COALESCE(NULLIF(c.name, ''), NULLIF(t.category, ''), 'Uncategorized') AS category_name,
                    COALESCE(SUM(t.amount), 0) AS amount
             FROM transactions t
             LEFT JOIN categories c ON c.id = t.category
             WHERE t.deleted_at IS NULL
               AND t.type = 'Expense'
               AND t.reference_id = :order_id
               AND t.description LIKE :description_prefix
             GROUP BY category_name
             ORDER BY category_name ASC",
            [
                ':order_id' => (string) $row['id'],
                ':description_prefix' => 'Additional delivery expense for Order #%',
            ]
        );
        $order['additionalExpenses'] = array_values(array_map(
            static fn(array $expense): array => [
                'categoryName' => (string) ($expense['category_name'] ?? 'Uncategorized'),
                'amount' => (float) ($expense['amount'] ?? 0),
            ],
            $additionalExpenseRows
        ));

        $order['courierAutomaticExpenseRecorded'] = false;
        if ($this->tableExists('courier_order_charges')) {
            $autoCharge = $this->database->fetchOne(
                "SELECT 1 FROM courier_order_charges
                 WHERE order_id = :order_id AND expense_status = 'recorded'
                 LIMIT 1",
                [':order_id' => (string) $row['id']]
            );
            $order['courierAutomaticExpenseRecorded'] = $autoCharge !== null;
        }

        return $order;
    }

    /**
     * Recheck the scoped courier permission before any provider request is
     * sent. This is shared by normal HTTP dispatch and durable agent runs so
     * an "own orders" permission can never be used on another user's order.
     */
    public function assertCanSendOrderToCourier(array $params): void
    {
        $user = $this->currentUser();
        $orderId = trim((string) ($params['orderId'] ?? $params['id'] ?? ''));
        if ($orderId === '') {
            throw new RuntimeException('Select an order to send to the courier.');
        }

        $order = $this->database->fetchOne(
            'SELECT id, created_by FROM orders WHERE id = :id AND deleted_at IS NULL LIMIT 1',
            [':id' => $orderId]
        );
        if ($order === null) {
            throw new RuntimeException('The selected order no longer exists.');
        }

        $this->assertUserCanManageOrderRecord(
            $user,
            $order,
            'orders.sendToCourierOwn',
            'orders.sendToCourierAny',
            'You do not have permission to send this order to a courier.'
        );
    }

    public function fetchOrdersByCustomerId(array $params): array
    {
        $customerId = trim((string) ($params['customerId'] ?? ''));
        if ($customerId === '') {
            return [];
        }

        $rows = $this->database->fetchAll(
            'SELECT * FROM orders_with_customer_creator WHERE customerId = :customer_id ORDER BY orderDate DESC, createdAt DESC',
            [':customer_id' => $customerId]
        );

        return array_map(fn(array $row): array => $this->mapOrder($row), $rows);
    }

    public function fetchEmployeeOrderCounts(array $params): array
    {
        $createdByIds = is_array($params['createdByIds'] ?? null) ? $params['createdByIds'] : [];
        $filters = is_array($params['filters'] ?? null) ? $params['filters'] : $params;
        $results = [];

        foreach ($createdByIds as $userIdRaw) {
            $userId = trim((string) $userIdRaw);
            if ($userId === '') {
                continue;
            }

            $sql = 'SELECT COUNT(*) AS count FROM orders WHERE created_by = :created_by AND deleted_at IS NULL';
            $bindings = [':created_by' => $userId];
            if (!empty($filters['from'])) {
                $sql .= ' AND created_at >= :from';
                $bindings[':from'] = $this->normalizeDateTimeInput((string) $filters['from']);
            }
            if (!empty($filters['to'])) {
                $sql .= ' AND created_at <= :to';
                $bindings[':to'] = $this->normalizeDateTimeInput((string) $filters['to']);
            }

            $row = $this->database->fetchOne($sql, $bindings);
            $results[] = ['userId' => $userId, 'orderCount' => (int) ($row['count'] ?? 0)];
        }

        return $results;
    }

    public function fetchUserActivityPerformanceReportPage(array $params): array
    {
        $this->requireAdmin();

        $page = max(1, (int) ($params['page'] ?? 1));
        $pageSize = max(1, min(25, (int) ($params['pageSize'] ?? 10)));
        $offset = ($page - 1) * $pageSize;
        $filters = $this->buildDashboardDateFilters($params);
        $search = trim((string) ($params['search'] ?? ''));
        $searchOperator = trim((string) ($params['searchOperator'] ?? 'contains'));
        $roleFilter = trim((string) ($params['roleFilter'] ?? 'All Users'));
        $roleOperator = trim((string) ($params['roleOperator'] ?? '='));
        $activityFilter = trim((string) ($params['activityFilter'] ?? 'all'));
        $activityOperator = trim((string) ($params['activityOperator'] ?? '='));
        $onlyActive = filter_var($params['onlyActive'] ?? false, FILTER_VALIDATE_BOOL);

        [$userWhereSql, $bindings] = $this->buildUserActivityPerformanceUserWhere($search, $searchOperator, $roleFilter, $roleOperator);
        $activityExpression = '(COALESCE(oa.ordersCreated, 0) + COALESCE(ba.billsCreated, 0) + COALESCE(ta.transactionsCreated, 0))';
        $ordersDateSql = $this->buildUserActivityPerformanceDateBoundsSql('o.created_at', $filters, $bindings, 'report_orders');
        $billsDateSql = $this->buildUserActivityPerformanceDateBoundsSql('b.created_at', $filters, $bindings, 'report_bills');
        $transactionsDateSql = $this->buildUserActivityPerformanceDateBoundsSql('t.created_at', $filters, $bindings, 'report_transactions');

        $baseSql = "
            FROM users u
            LEFT JOIN (
                SELECT
                    o.created_by AS user_id,
                    COUNT(*) AS ordersCreated,
                    SUM(CASE WHEN o.status IN ('Completed', 'Exchange delivered') THEN 1 ELSE 0 END) AS completedOrders,
                    SUM(CASE WHEN o.status IN ('Processing', 'Courier assigned', 'Exchange processing') THEN 1 ELSE 0 END) AS processingOrders,
                    SUM(CASE WHEN o.status IN ('Picked', 'Exchange picked') THEN 1 ELSE 0 END) AS pickedOrders,
                    SUM(CASE WHEN o.status IN ('Draft', 'On Hold', 'Created') THEN 1 ELSE 0 END) AS onHoldOrders,
                    SUM(CASE WHEN o.status IN ('Returned', 'Exchange returned') THEN 1 ELSE 0 END) AS returnedOrders,
                    SUM(CASE WHEN o.status IN ('Cancelled', 'Exchange cancelled') THEN 1 ELSE 0 END) AS cancelledOrders,
                    COALESCE(SUM(o.total), 0) AS orderValue,
                    COALESCE(SUM(CASE WHEN o.status IN ('Completed', 'Exchange delivered') THEN o.total ELSE 0 END), 0) AS completedOrderValue,
                    COALESCE(SUM(o.paid_amount), 0) AS orderPaidAmount,
                    COUNT(DISTINCT CASE WHEN o.customer_id IS NULL OR o.customer_id = '' THEN NULL ELSE o.customer_id END) AS uniqueCustomers
                FROM orders o
                WHERE o.deleted_at IS NULL{$ordersDateSql}
                GROUP BY o.created_by
            ) oa ON oa.user_id = u.id
            LEFT JOIN (
                SELECT
                    b.created_by AS user_id,
                    COUNT(*) AS billsCreated,
                    COALESCE(SUM(b.total), 0) AS billValue,
                    COALESCE(SUM(b.paid_amount), 0) AS billPaidAmount,
                    COUNT(DISTINCT CASE WHEN b.vendor_id IS NULL OR b.vendor_id = '' THEN NULL ELSE b.vendor_id END) AS uniqueVendors
                FROM bills b
                WHERE b.deleted_at IS NULL{$billsDateSql}
                GROUP BY b.created_by
            ) ba ON ba.user_id = u.id
            LEFT JOIN (
                SELECT
                    t.created_by AS user_id,
                    COUNT(*) AS transactionsCreated,
                    SUM(CASE WHEN t.type = 'Income' THEN 1 ELSE 0 END) AS incomeTransactions,
                    COALESCE(SUM(CASE WHEN t.type = 'Income' THEN t.amount ELSE 0 END), 0) AS incomeAmount,
                    SUM(CASE WHEN t.type = 'Expense' THEN 1 ELSE 0 END) AS expenseTransactions,
                    COALESCE(SUM(CASE WHEN t.type = 'Expense' THEN t.amount ELSE 0 END), 0) AS expenseAmount,
                    SUM(CASE WHEN t.type = 'Transfer' THEN 1 ELSE 0 END) AS transferTransactions,
                    COALESCE(SUM(CASE WHEN t.type = 'Transfer' THEN t.amount ELSE 0 END), 0) AS transferAmount
                FROM transactions t
                WHERE t.deleted_at IS NULL{$transactionsDateSql}
                GROUP BY t.created_by
            ) ta ON ta.user_id = u.id
            {$userWhereSql}
        ";

        $baseSql .= " AND (u.deleted_at IS NULL OR {$activityExpression} > 0)";

        if ($activityFilter === 'all' && $onlyActive) {
            $activityFilter = 'active';
        }
        if (in_array($activityOperator, ['≠', '!=', '<>'], true)) {
            $activityFilter = $activityFilter === 'active' ? 'inactive' : ($activityFilter === 'inactive' ? 'active' : 'all');
        }
        if ($activityFilter === 'active') {
            $baseSql .= " AND {$activityExpression} > 0";
        } elseif ($activityFilter === 'inactive') {
            $baseSql .= " AND {$activityExpression} = 0";
        }

        $countRow = $this->database->fetchOne(
            "SELECT COUNT(*) AS count {$baseSql}",
            $bindings
        );

        $totalsRow = $this->database->fetchOne(
            "SELECT
                COUNT(*) AS users,
                COALESCE(SUM(CASE WHEN {$activityExpression} > 0 THEN 1 ELSE 0 END), 0) AS activeUsers,
                COALESCE(SUM(COALESCE(oa.ordersCreated, 0)), 0) AS orders,
                COALESCE(SUM(COALESCE(ba.billsCreated, 0)), 0) AS bills,
                COALESCE(SUM(COALESCE(ta.transactionsCreated, 0)), 0) AS transactions,
                COALESCE(SUM(COALESCE(oa.orderValue, 0)), 0) AS orderValue
             {$baseSql}",
            $bindings
        );

        $rows = $this->database->fetchAll(
            "SELECT
                u.id,
                u.name,
                u.phone,
                u.role,
                u.image,
                u.created_at,
                u.deleted_at,
                u.deleted_by,
                COALESCE(oa.ordersCreated, 0) AS ordersCreated,
                COALESCE(oa.completedOrders, 0) AS completedOrders,
                COALESCE(oa.processingOrders, 0) AS processingOrders,
                COALESCE(oa.pickedOrders, 0) AS pickedOrders,
                COALESCE(oa.onHoldOrders, 0) AS onHoldOrders,
                COALESCE(oa.returnedOrders, 0) AS returnedOrders,
                COALESCE(oa.cancelledOrders, 0) AS cancelledOrders,
                COALESCE(oa.orderValue, 0) AS orderValue,
                COALESCE(oa.completedOrderValue, 0) AS completedOrderValue,
                COALESCE(oa.orderPaidAmount, 0) AS orderPaidAmount,
                COALESCE(oa.uniqueCustomers, 0) AS uniqueCustomers,
                COALESCE(ba.billsCreated, 0) AS billsCreated,
                COALESCE(ba.billValue, 0) AS billValue,
                COALESCE(ba.billPaidAmount, 0) AS billPaidAmount,
                COALESCE(ba.uniqueVendors, 0) AS uniqueVendors,
                COALESCE(ta.transactionsCreated, 0) AS transactionsCreated,
                COALESCE(ta.incomeTransactions, 0) AS incomeTransactions,
                COALESCE(ta.incomeAmount, 0) AS incomeAmount,
                COALESCE(ta.expenseTransactions, 0) AS expenseTransactions,
                COALESCE(ta.expenseAmount, 0) AS expenseAmount,
                COALESCE(ta.transferTransactions, 0) AS transferTransactions,
                COALESCE(ta.transferAmount, 0) AS transferAmount,
                {$activityExpression} AS totalActivities
             {$baseSql}
             ORDER BY totalActivities DESC, COALESCE(oa.orderValue, 0) DESC, u.name ASC
             LIMIT {$pageSize} OFFSET {$offset}",
            $bindings
        );

        $derivedMetrics = $this->fetchUserActivityPerformanceDerivedMetrics(
            array_map(static fn(array $row): string => (string) ($row['id'] ?? ''), $rows),
            $filters
        );

        return [
            'data' => array_map(fn(array $row): array => $this->mapUserActivityPerformanceSummary($row, $derivedMetrics[(string) ($row['id'] ?? '')] ?? []), $rows),
            'count' => (int) ($countRow['count'] ?? 0),
            'totals' => [
                'users' => (int) ($totalsRow['users'] ?? 0),
                'activeUsers' => (int) ($totalsRow['activeUsers'] ?? 0),
                'orders' => (int) ($totalsRow['orders'] ?? 0),
                'bills' => (int) ($totalsRow['bills'] ?? 0),
                'transactions' => (int) ($totalsRow['transactions'] ?? 0),
                'orderValue' => (float) ($totalsRow['orderValue'] ?? 0),
            ],
        ];
    }

    public function fetchUserActivityPerformanceLog(array $params): array
    {
        $this->requireAdmin();

        $userId = trim((string) ($params['userId'] ?? $params['id'] ?? ''));
        if ($userId === '') {
            return [];
        }

        $filters = $this->buildDashboardDateFilters($params);
        $entries = [];

        $orderBindings = [':user_id' => $userId];
        $orderDateSql = $this->buildUserActivityPerformanceDateBoundsSql('o.created_at', $filters, $orderBindings, 'log_orders');
        $orderRows = $this->database->fetchAll(
            "SELECT
                o.id,
                o.order_number,
                c.name AS customer_name,
                o.status,
                o.items,
                o.total,
                o.paid_amount,
                o.created_at
             FROM orders o
             LEFT JOIN customers c ON c.id = o.customer_id
             WHERE o.deleted_at IS NULL
               AND o.created_by = :user_id{$orderDateSql}
             ORDER BY o.created_at DESC",
            $orderBindings
        );

        foreach ($orderRows as $row) {
            $items = $this->jsonDecodeList($row['items'] ?? []);
            $entries[] = [
                'id' => 'order-' . (string) ($row['id'] ?? ''),
                'type' => 'Order',
                'rawDate' => $this->toIso($row['created_at'] ?? null) ?? (string) ($row['created_at'] ?? ''),
                'reference' => (string) ($row['order_number'] ?? $row['id'] ?? ''),
                'counterparty' => $this->nullableString($row['customer_name'] ?? null) ?? 'Unknown customer',
                'details' => $this->summarizeUserActivityItems($items) . ' | Paid ' . $this->formatMoney($row['paid_amount'] ?? 0),
                'quantity' => $this->sumUserActivityItemsQuantity($items),
                'amount' => (float) ($row['total'] ?? 0),
                'status' => (string) ($row['status'] ?? ''),
            ];
        }

        $billBindings = [':user_id' => $userId];
        $billDateSql = $this->buildUserActivityPerformanceDateBoundsSql('b.created_at', $filters, $billBindings, 'log_bills');
        $billRows = $this->database->fetchAll(
            "SELECT
                b.id,
                b.bill_number,
                v.name AS vendor_name,
                b.status,
                b.items,
                b.total,
                b.paid_amount,
                b.created_at
             FROM bills b
             LEFT JOIN vendors v ON v.id = b.vendor_id
             WHERE b.deleted_at IS NULL
               AND b.created_by = :user_id{$billDateSql}
             ORDER BY b.created_at DESC",
            $billBindings
        );

        foreach ($billRows as $row) {
            $items = $this->jsonDecodeList($row['items'] ?? []);
            $entries[] = [
                'id' => 'bill-' . (string) ($row['id'] ?? ''),
                'type' => 'Bill',
                'rawDate' => $this->toIso($row['created_at'] ?? null) ?? (string) ($row['created_at'] ?? ''),
                'reference' => (string) ($row['bill_number'] ?? $row['id'] ?? ''),
                'counterparty' => $this->nullableString($row['vendor_name'] ?? null) ?? 'Unknown vendor',
                'details' => $this->summarizeUserActivityItems($items) . ' | Paid ' . $this->formatMoney($row['paid_amount'] ?? 0),
                'quantity' => $this->sumUserActivityItemsQuantity($items),
                'amount' => (float) ($row['total'] ?? 0),
                'status' => (string) ($row['status'] ?? ''),
            ];
        }

        $transactionBindings = [':user_id' => $userId];
        $transactionDateSql = $this->buildUserActivityPerformanceDateBoundsSql('t.created_at', $filters, $transactionBindings, 'log_transactions');
        $transactionRows = $this->database->fetchAll(
            "SELECT
                t.id,
                t.type,
                t.amount,
                t.reference_id,
                t.description,
                t.category,
                t.created_at,
                a.name AS account_name,
                COALESCE(c.name, v.name) AS contact_name,
                cat.name AS category_name
             FROM transactions t
             LEFT JOIN accounts a ON a.id = t.account_id
             LEFT JOIN customers c ON c.id = t.contact_id
                LEFT JOIN vendors v ON v.id = t.contact_id
                LEFT JOIN categories cat ON cat.id = t.category
             WHERE t.deleted_at IS NULL
               AND t.created_by = :user_id{$transactionDateSql}
             ORDER BY t.created_at DESC",
            $transactionBindings
        );

        foreach ($transactionRows as $row) {
            $parts = array_values(array_filter([
                $this->nullableString($row['category_name'] ?? null) ?? $this->nullableString($row['category'] ?? null) ?? 'Uncategorized',
                $this->nullableString($row['account_name'] ?? null) ? 'Account: ' . (string) $row['account_name'] : '',
                $this->nullableString($row['description'] ?? null) ?? '',
            ]));

            $entries[] = [
                'id' => 'transaction-' . (string) ($row['id'] ?? ''),
                'type' => 'Transaction',
                'rawDate' => $this->toIso($row['created_at'] ?? null) ?? (string) ($row['created_at'] ?? ''),
                'reference' => $this->nullableString($row['reference_id'] ?? null) ?? substr((string) ($row['id'] ?? ''), 0, 8),
                'counterparty' => $this->nullableString($row['contact_name'] ?? null) ?? 'Internal entry',
                'details' => implode(' | ', $parts),
                'quantity' => null,
                'amount' => (float) ($row['amount'] ?? 0),
                'status' => (string) ($row['type'] ?? ''),
            ];
        }

        usort($entries, static function (array $left, array $right): int {
            return strcmp((string) ($right['rawDate'] ?? ''), (string) ($left['rawDate'] ?? ''));
        });

        return $entries;
    }

    /**
     * @return array{0: string, 1: array<string, mixed>}
     */
    private function buildUserActivityPerformanceUserWhere(
        string $search,
        string $searchOperator,
        string $roleFilter,
        string $roleOperator
    ): array
    {
        $conditions = ['WHERE COALESCE(u.is_system, 0) = 0'];
        $bindings = [];
        $negativeRole = in_array($roleOperator, ['≠', '!=', '<>'], true);

        if ($roleFilter === 'Admins') {
            $conditions[] = $negativeRole ? "u.role NOT IN ('Admin', 'Developer')" : "u.role IN ('Admin', 'Developer')";
        } elseif ($roleFilter === 'Employees') {
            $conditions[] = $negativeRole ? "u.role NOT IN ('Employee')" : "u.role IN ('Employee')";
        }

        if ($search !== '') {
            $contains = in_array($searchOperator, ['contains', 'does not contain'], true);
            $negativeSearch = in_array($searchOperator, ['≠', '!=', '<>', 'does not contain'], true);
            $comparison = $contains
                ? ($negativeSearch ? 'NOT LIKE' : 'LIKE')
                : ($negativeSearch ? '<>' : '=');
            $bindingValue = $contains ? '%' . $search . '%' : $search;
            $bindings[':user_activity_search_name'] = $bindingValue;
            $bindings[':user_activity_search_phone'] = $bindingValue;
            $bindings[':user_activity_search_role'] = $bindingValue;
            $bindings[':user_activity_search_id'] = $bindingValue;
            $bindings[':user_activity_search_email'] = $bindingValue;
            $bindings[':user_activity_search_address'] = $bindingValue;
            $bindings[':user_activity_search_gender'] = $bindingValue;
            $bindings[':user_activity_search_blood_group'] = $bindingValue;
            $bindings[':user_activity_search_nationality'] = $bindingValue;
            $joiner = $negativeSearch ? ' AND ' : ' OR ';
            $conditions[] = '(' . implode($joiner, [
                "u.id {$comparison} :user_activity_search_id",
                "u.name {$comparison} :user_activity_search_name",
                "u.phone {$comparison} :user_activity_search_phone",
                "u.role {$comparison} :user_activity_search_role",
                "COALESCE(u.email, '') {$comparison} :user_activity_search_email",
                "COALESCE(u.address, '') {$comparison} :user_activity_search_address",
                "COALESCE(u.gender, '') {$comparison} :user_activity_search_gender",
                "COALESCE(u.blood_group, '') {$comparison} :user_activity_search_blood_group",
                "COALESCE(u.nationality, '') {$comparison} :user_activity_search_nationality",
            ]) . ')';
        }

        return [implode(' AND ', $conditions), $bindings];
    }

    /**
     * @param array<string, string|null> $filters
     * @param array<string, mixed> $bindings
     */
    private function buildUserActivityPerformanceDateBoundsSql(
        string $column,
        array $filters,
        array &$bindings,
        string $bindingPrefix
    ): string {
        $conditions = [];
        $this->applyDashboardDateTimeBounds($column, $filters, $conditions, $bindings, $bindingPrefix);
        return $conditions === [] ? '' : ' AND ' . implode(' AND ', $conditions);
    }

    /**
     * @param list<string> $userIds
     * @param array<string, string|null> $filters
     * @return array<string, array<string, mixed>>
     */
    private function fetchUserActivityPerformanceDerivedMetrics(array $userIds, array $filters): array
    {
        $normalizedIds = array_values(array_unique(array_filter(
            array_map(static fn($id): string => trim((string) $id), $userIds),
            static fn(string $id): bool => $id !== ''
        )));

        if ($normalizedIds === []) {
            return [];
        }

        $derived = [];
        foreach ($normalizedIds as $userId) {
            $derived[$userId] = [
                'orderQuantity' => 0,
                'activityDays' => [],
                'firstActivityRaw' => null,
                'lastActivityRaw' => null,
            ];
        }

        [$orderPlaceholders, $orderBindings] = $this->inClause($normalizedIds, 'report_detail_order_user');
        $orderSql = "SELECT created_by, created_at, items
            FROM orders
            WHERE deleted_at IS NULL
              AND created_by IN (" . implode(', ', $orderPlaceholders) . ')';
        $orderSql .= $this->buildUserActivityPerformanceDateBoundsSql('created_at', $filters, $orderBindings, 'report_detail_orders');

        foreach ($this->database->fetchAll($orderSql, $orderBindings) as $row) {
            $userId = trim((string) ($row['created_by'] ?? ''));
            if ($userId === '' || !isset($derived[$userId])) {
                continue;
            }

            $items = $this->jsonDecodeList($row['items'] ?? []);
            $derived[$userId]['orderQuantity'] += $this->sumUserActivityItemsQuantity($items);
            $this->trackUserActivityPerformanceMoment($derived[$userId], $row['created_at'] ?? null);
        }

        [$billPlaceholders, $billBindings] = $this->inClause($normalizedIds, 'report_detail_bill_user');
        $billSql = "SELECT created_by, created_at
            FROM bills
            WHERE deleted_at IS NULL
              AND created_by IN (" . implode(', ', $billPlaceholders) . ')';
        $billSql .= $this->buildUserActivityPerformanceDateBoundsSql('created_at', $filters, $billBindings, 'report_detail_bills');

        foreach ($this->database->fetchAll($billSql, $billBindings) as $row) {
            $userId = trim((string) ($row['created_by'] ?? ''));
            if ($userId === '' || !isset($derived[$userId])) {
                continue;
            }

            $this->trackUserActivityPerformanceMoment($derived[$userId], $row['created_at'] ?? null);
        }

        [$transactionPlaceholders, $transactionBindings] = $this->inClause($normalizedIds, 'report_detail_transaction_user');
        $transactionSql = "SELECT created_by, created_at
            FROM transactions
            WHERE deleted_at IS NULL
              AND created_by IN (" . implode(', ', $transactionPlaceholders) . ')';
        $transactionSql .= $this->buildUserActivityPerformanceDateBoundsSql('created_at', $filters, $transactionBindings, 'report_detail_transactions');

        foreach ($this->database->fetchAll($transactionSql, $transactionBindings) as $row) {
            $userId = trim((string) ($row['created_by'] ?? ''));
            if ($userId === '' || !isset($derived[$userId])) {
                continue;
            }

            $this->trackUserActivityPerformanceMoment($derived[$userId], $row['created_at'] ?? null);
        }

        foreach ($derived as $userId => $metrics) {
            $derived[$userId] = [
                'orderQuantity' => (float) ($metrics['orderQuantity'] ?? 0),
                'activeDays' => count((array) ($metrics['activityDays'] ?? [])),
                'firstActivity' => $this->toIso($metrics['firstActivityRaw'] ?? null),
                'lastActivity' => $this->toIso($metrics['lastActivityRaw'] ?? null),
            ];
        }

        return $derived;
    }

    /**
     * @param array<string, mixed> $bucket
     * @param mixed $createdAt
     */
    private function trackUserActivityPerformanceMoment(array &$bucket, $createdAt): void
    {
        $raw = trim((string) ($createdAt ?? ''));
        if ($raw === '') {
            return;
        }

        $localDay = $this->localDateFromUtc($raw);
        if ($localDay !== '') {
            if (!is_array($bucket['activityDays'] ?? null)) {
                $bucket['activityDays'] = [];
            }
            $bucket['activityDays'][$localDay] = true;
        }

        if (!isset($bucket['firstActivityRaw']) || $bucket['firstActivityRaw'] === null || $raw < (string) $bucket['firstActivityRaw']) {
            $bucket['firstActivityRaw'] = $raw;
        }
        if (!isset($bucket['lastActivityRaw']) || $bucket['lastActivityRaw'] === null || $raw > (string) $bucket['lastActivityRaw']) {
            $bucket['lastActivityRaw'] = $raw;
        }
    }

    /**
     * @param array<int, array<string, mixed>> $items
     */
    private function sumUserActivityItemsQuantity(array $items): float
    {
        $sum = 0.0;
        foreach ($items as $item) {
            $quantity = $item['quantity'] ?? 0;
            if (is_numeric($quantity)) {
                $sum += (float) $quantity;
            }
        }

        return round($sum, 4);
    }

    /**
     * @param array<int, array<string, mixed>> $items
     */
    private function summarizeUserActivityItems(array $items): string
    {
        if ($items === []) {
            return 'No line items';
        }

        $parts = [];
        foreach (array_slice($items, 0, 3) as $item) {
            $name = trim((string) ($item['productName'] ?? $item['name'] ?? 'Item'));
            $parts[] = $name . ' x' . (int) ($item['quantity'] ?? 0);
        }

        $summary = implode(', ', $parts);
        if (count($items) > 3) {
            $summary .= ' +' . (count($items) - 3) . ' more';
        }

        return $summary;
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, mixed> $derived
     * @return array<string, mixed>
     */
    private function mapUserActivityPerformanceSummary(array $row, array $derived = []): array
    {
        $ordersCreated = (int) ($row['ordersCreated'] ?? 0);
        $orderValue = (float) ($row['orderValue'] ?? 0);
        $orderPaidAmount = (float) ($row['orderPaidAmount'] ?? 0);
        $billValue = (float) ($row['billValue'] ?? 0);
        $billPaidAmount = (float) ($row['billPaidAmount'] ?? 0);
        $totalActivities = (int) ($row['totalActivities'] ?? 0);

        return [
            'user' => $this->mapUser($row),
            'metrics' => [
                'totalActivities' => $totalActivities,
                'activeDays' => (int) ($derived['activeDays'] ?? 0),
                'ordersCreated' => $ordersCreated,
                'completedOrders' => (int) ($row['completedOrders'] ?? 0),
                'processingOrders' => (int) ($row['processingOrders'] ?? 0),
                'pickedOrders' => (int) ($row['pickedOrders'] ?? 0),
                'onHoldOrders' => (int) ($row['onHoldOrders'] ?? 0),
                'returnedOrders' => (int) ($row['returnedOrders'] ?? 0),
                'cancelledOrders' => (int) ($row['cancelledOrders'] ?? 0),
                'orderValue' => $orderValue,
                'completedOrderValue' => (float) ($row['completedOrderValue'] ?? 0),
                'orderPaidAmount' => $orderPaidAmount,
                'orderQuantity' => (float) ($derived['orderQuantity'] ?? 0),
                'uniqueCustomers' => (int) ($row['uniqueCustomers'] ?? 0),
                'averageOrderValue' => $ordersCreated > 0 ? $orderValue / $ordersCreated : 0,
                'completionRate' => $ordersCreated > 0 ? (((int) ($row['completedOrders'] ?? 0)) / $ordersCreated) * 100 : 0,
                'collectionRate' => $orderValue > 0 ? ($orderPaidAmount / $orderValue) * 100 : 0,
                'billsCreated' => (int) ($row['billsCreated'] ?? 0),
                'billValue' => $billValue,
                'billPaidAmount' => $billPaidAmount,
                'uniqueVendors' => (int) ($row['uniqueVendors'] ?? 0),
                'billSettlementRate' => $billValue > 0 ? ($billPaidAmount / $billValue) * 100 : 0,
                'transactionsCreated' => (int) ($row['transactionsCreated'] ?? 0),
                'incomeTransactions' => (int) ($row['incomeTransactions'] ?? 0),
                'incomeAmount' => (float) ($row['incomeAmount'] ?? 0),
                'expenseTransactions' => (int) ($row['expenseTransactions'] ?? 0),
                'expenseAmount' => (float) ($row['expenseAmount'] ?? 0),
                'transferTransactions' => (int) ($row['transferTransactions'] ?? 0),
                'transferAmount' => (float) ($row['transferAmount'] ?? 0),
                'firstActivity' => $this->nullableString($derived['firstActivity'] ?? null),
                'lastActivity' => $this->nullableString($derived['lastActivity'] ?? null),
            ],
        ];
    }

    /**
     * @return array<string, string|null>
     */
    private function parseCustomDateBoundary(string $value, \DateTimeZone $localTimezone, bool $endOfRange): ?\DateTimeImmutable
    {
        $trimmed = trim($value);
        if ($trimmed === '') {
            return null;
        }

        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $trimmed) === 1) {
            $candidate = \DateTimeImmutable::createFromFormat('!Y-m-d', $trimmed, $localTimezone);
            if ($candidate instanceof \DateTimeImmutable) {
                return $endOfRange ? $candidate->setTime(23, 59, 59) : $candidate->setTime(0, 0, 0);
            }
        }

        $normalized = str_replace('T', ' ', $trimmed);
        if (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$/', $normalized) === 1) {
            $candidate = \DateTimeImmutable::createFromFormat('Y-m-d H:i', $normalized, $localTimezone);
            if ($candidate instanceof \DateTimeImmutable) {
                $hour = (int) $candidate->format('H');
                $minute = (int) $candidate->format('i');
                return $endOfRange ? $candidate->setTime($hour, $minute, 59) : $candidate->setTime($hour, $minute, 0);
            }
        }

        try {
            return new \DateTimeImmutable($trimmed, $localTimezone);
        } catch (\Exception) {
            return null;
        }
    }

    /**
     * @return array<string, string|null>
     */
    private function buildDashboardDateFilters(array $params): array
    {
        $filterRange = trim((string) ($params['filterRange'] ?? 'All Time'));
        $customDates = is_array($params['customDates'] ?? null) ? $params['customDates'] : [];
        $localTimezone = new \DateTimeZone($this->config->timezone());
        $utcTimezone = new \DateTimeZone('UTC');
        $nowLocal = new \DateTimeImmutable('now', $localTimezone);

        $fromLocal = null;
        $toLocal = null;

        if ($filterRange === 'Today') {
            $fromLocal = $nowLocal->setTime(0, 0, 0);
            $toLocal = $nowLocal->setTime(23, 59, 59);
        } elseif ($filterRange === 'This Week') {
            $dayOfWeek = (int) $nowLocal->format('w');
            $fromLocal = $nowLocal->modify("-{$dayOfWeek} days")->setTime(0, 0, 0);
            $toLocal = $nowLocal->setTime(23, 59, 59);
        } elseif ($filterRange === 'This Month') {
            $fromLocal = $nowLocal->modify('first day of this month')->setTime(0, 0, 0);
            $toLocal = $nowLocal->setTime(23, 59, 59);
        } elseif ($filterRange === 'This Year') {
            $fromLocal = $nowLocal->setDate((int) $nowLocal->format('Y'), 1, 1)->setTime(0, 0, 0);
            $toLocal = $nowLocal->setTime(23, 59, 59);
        } elseif ($filterRange === 'Custom') {
            $fromValue = trim((string) ($customDates['from'] ?? ''));
            $toValue = trim((string) ($customDates['to'] ?? ''));

            $fromLocal = $this->parseCustomDateBoundary($fromValue, $localTimezone, false);
            $toLocal = $this->parseCustomDateBoundary($toValue, $localTimezone, true);
        }

        if ($fromLocal instanceof \DateTimeImmutable && $toLocal instanceof \DateTimeImmutable && $fromLocal > $toLocal) {
            [$fromLocal, $toLocal] = [$toLocal, $fromLocal];
        }

        $currentYear = (int) $nowLocal->format('Y');
        $currentYearStartLocal = $nowLocal->setDate($currentYear, 1, 1)->setTime(0, 0, 0);
        $nextYearStartLocal = $nowLocal->setDate($currentYear + 1, 1, 1)->setTime(0, 0, 0);

        return [
            'filterRange' => $filterRange,
            'fromDateTime' => $fromLocal instanceof \DateTimeImmutable ? $fromLocal->setTimezone($utcTimezone)->format('Y-m-d H:i:s') : null,
            'toDateTime' => $toLocal instanceof \DateTimeImmutable ? $toLocal->setTimezone($utcTimezone)->format('Y-m-d H:i:s') : null,
            'fromDate' => $fromLocal instanceof \DateTimeImmutable ? $fromLocal->format('Y-m-d') : null,
            'toDate' => $toLocal instanceof \DateTimeImmutable ? $toLocal->format('Y-m-d') : null,
            'todayStartUtc' => $nowLocal->setTime(0, 0, 0)->setTimezone($utcTimezone)->format('Y-m-d H:i:s'),
            'todayEndUtc' => $nowLocal->setTime(23, 59, 59)->setTimezone($utcTimezone)->format('Y-m-d H:i:s'),
            'currentYearStartUtc' => $currentYearStartLocal->setTimezone($utcTimezone)->format('Y-m-d H:i:s'),
            'nextYearStartUtc' => $nextYearStartLocal->setTimezone($utcTimezone)->format('Y-m-d H:i:s'),
        ];
    }

    /**
     * @param array<string, string|null> $filters
     * @param array<int, string> $conditions
     * @param array<string, mixed> $bindings
     */
    private function applyDashboardDateTimeBounds(
        string $column,
        array $filters,
        array &$conditions,
        array &$bindings,
        string $bindingPrefix
    ): void {
        if (!empty($filters['fromDateTime'])) {
            $conditions[] = "{$column} >= :{$bindingPrefix}_from";
            $bindings[":{$bindingPrefix}_from"] = $filters['fromDateTime'];
        }

        if (!empty($filters['toDateTime'])) {
            $conditions[] = "{$column} <= :{$bindingPrefix}_to";
            $bindings[":{$bindingPrefix}_to"] = $filters['toDateTime'];
        }
    }

    /**
     * @param array<string, string|null> $filters
     * @param array<int, string> $conditions
     * @param array<string, mixed> $bindings
     */
    private function applyDashboardDateBounds(
        string $column,
        array $filters,
        array &$conditions,
        array &$bindings,
        string $bindingPrefix
    ): void {
        if (!empty($filters['fromDate'])) {
            $conditions[] = "{$column} >= :{$bindingPrefix}_from_date";
            $bindings[":{$bindingPrefix}_from_date"] = $filters['fromDate'];
        }

        if (!empty($filters['toDate'])) {
            $conditions[] = "{$column} <= :{$bindingPrefix}_to_date";
            $bindings[":{$bindingPrefix}_to_date"] = $filters['toDate'];
        }
    }

    /**
     * Bounds orders by the timestamp of their status action, mirroring the
     * orders page "Order Status" filter: each status compares against its
     * dedicated status_at column. Statuses without a dedicated timestamp
     * (On Hold/Created) fall back to created_at, matching the orders page.
     *
     * @param array<string, string|null> $filters
     * @param array<int, string> $conditions
     * @param array<string, mixed> $bindings
     */
    private function applyDashboardStatusActionBounds(
        array $filters,
        array &$conditions,
        array &$bindings,
        string $bindingPrefix
    ): void {
        if (empty($filters['fromDateTime']) && empty($filters['toDateTime'])) {
            return;
        }

        $statusColumnByStatus = [
            'Draft' => 'created_at',
            'On Hold' => 'created_at',
            'Processing' => 'processed_at',
            'Courier assigned' => 'courier_assigned_at',
            'Picked' => 'picked_at',
            'Completed' => 'completed_at',
            'Returned' => 'returned_at',
            'Cancelled' => 'cancelled_at',
            'partially_delivered' => 'partial_delivered_at',
            'pending_partial' => 'partial_delivered_at',
            'Exchange processing' => 'exchange_processing_at',
            'Exchange picked' => 'exchange_picked_at',
            'Exchange delivered' => 'exchange_delivered_at',
            'Exchange returned' => 'exchange_returned_at',
            'Exchange cancelled' => 'exchange_cancelled_at',
        ];

        $groups = [];
        foreach ($statusColumnByStatus as $statusValue => $statusColumn) {
            $key = $bindingPrefix . '_' . strtolower(str_replace(' ', '_', $statusValue));
            $parts = ["status = :{$key}"];
            $bindings[":{$key}"] = $statusValue;
            if (!empty($filters['fromDateTime'])) {
                $fromKey = "{$key}_from";
                $parts[] = "{$statusColumn} >= :{$fromKey}";
                $bindings[":{$fromKey}"] = $filters['fromDateTime'];
            }
            if (!empty($filters['toDateTime'])) {
                $toKey = "{$key}_to";
                $parts[] = "{$statusColumn} <= :{$toKey}";
                $bindings[":{$toKey}"] = $filters['toDateTime'];
            }
            $groups[] = '(' . implode(' AND ', $parts) . ')';
        }

        if ($groups !== []) {
            $conditions[] = '(' . implode(' OR ', $groups) . ')';
        }
    }

    /**
     * Bounds orders by the timestamp of the payment action matching their
     * computed payment status: paid buckets use payment_received_at, refunded
     * uses refund_issued_at, and unpaid (which has no payment action) falls
     * back to created_at.
     *
     * @param array<string, string|null> $filters
     * @param array<int, string> $conditions
     * @param array<string, mixed> $bindings
     */
    private function applyDashboardPaymentActionBounds(
        array $filters,
        string $paymentStatusSql,
        array &$conditions,
        array &$bindings,
        string $bindingPrefix
    ): void {
        if (empty($filters['fromDateTime']) && empty($filters['toDateTime'])) {
            return;
        }

        $timestampColumnByPaymentStatus = [
            'Refunded' => 'refund_issued_at',
            'Paid' => 'payment_received_at',
            'Partially Paid' => 'payment_received_at',
            'Overpaid' => 'payment_received_at',
            'Unpaid' => 'created_at',
        ];

        $groups = [];
        $groupIndex = 0;
        foreach ($timestampColumnByPaymentStatus as $paymentStatus => $timestampColumn) {
            $statusKey = "{$bindingPrefix}_status_{$groupIndex}";
            $parts = ["{$paymentStatusSql} = :{$statusKey}"];
            $bindings[":{$statusKey}"] = $paymentStatus;
            if (!empty($filters['fromDateTime'])) {
                $fromKey = "{$statusKey}_from";
                $parts[] = "{$timestampColumn} >= :{$fromKey}";
                $bindings[":{$fromKey}"] = $filters['fromDateTime'];
            }
            if (!empty($filters['toDateTime'])) {
                $toKey = "{$statusKey}_to";
                $parts[] = "{$timestampColumn} <= :{$toKey}";
                $bindings[":{$toKey}"] = $filters['toDateTime'];
            }
            $groups[] = '(' . implode(' AND ', $parts) . ')';
            $groupIndex++;
        }

        if ($groups !== []) {
            $conditions[] = '(' . implode(' OR ', $groups) . ')';
        }
    }

    private function ensureReportsViewPermission(): void
    {
        if (!$this->currentUserHasPermission('reports.view')) {
            throw new RuntimeException('You do not have permission to view reports.');
        }
    }

    private function normalizeReportSearchTerm(string $value): string
    {
        $trimmed = trim($value);
        if ($trimmed === '') {
            return '';
        }

        return function_exists('mb_strtolower')
            ? mb_strtolower($trimmed, 'UTF-8')
            : strtolower($trimmed);
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private function normalizeProfitLossFilterParams(array $params): array
    {
        $filterRange = trim((string) ($params['filterRange'] ?? ''));
        $dateRange = trim((string) ($params['dateRange'] ?? ''));
        $customDates = is_array($params['customDates'] ?? null) ? $params['customDates'] : [];

        if ($dateRange !== '' && $filterRange === '') {
            if ($dateRange === 'currentMonth') {
                $filterRange = 'This Month';
            } elseif ($dateRange === 'custom') {
                $filterRange = 'Custom';
                $customDates = [
                    'from' => trim((string) ($params['customFrom'] ?? ($customDates['from'] ?? ''))),
                    'to' => trim((string) ($params['customTo'] ?? ($customDates['to'] ?? ''))),
                ];
            } else {
                $filterRange = 'This Year';
            }
        }

        if ($filterRange === '') {
            $filterRange = 'This Year';
        }

        $rawCompanyIds = $params['companyPageIds'] ?? $params['companyPageId'] ?? $params['company_page_id'] ?? '';
        if (is_string($rawCompanyIds)) {
            $rawCompanyIds = $rawCompanyIds !== '' ? array_map('trim', explode(',', $rawCompanyIds)) : [];
        }
        if (!is_array($rawCompanyIds)) {
            $rawCompanyIds = [];
        }
        $companyPageIds = array_values(array_filter(array_map(
            static fn($id) => trim((string) $id),
            $rawCompanyIds,
        ), static fn($id) => $id !== ''));

        return [
            'filterRange' => $filterRange,
            'customDates' => $customDates,
            'companyPageIds' => $companyPageIds,
        ];
    }

    /**
     * @param array<string, string|null> $filters
     * @return array<string, mixed>
     */
    private function buildDashboardAdminSnapshot(array $filters, string $orderKpiTimeBasis = 'created_at'): array
    {
        $featureAccess = new FeatureAccess($this->database, $this->auth);
        $capabilities = $featureAccess->fetchCapabilities();
        $hasPurchases = !empty($capabilities['purchases']);
        $hasBanking = !empty($capabilities['banking']);
        $cogsDefaults = $this->database->fetchOne('SELECT calculate_cogs_from_purchase_price FROM system_defaults LIMIT 1') ?? [];
        $hasDirectPurchasePriceCogs = !$hasPurchases && (bool) ($cogsDefaults['calculate_cogs_from_purchase_price'] ?? false);

        $statusKeyMap = [
            'Draft' => 'draft',
            'On Hold' => 'onHold',
            'Processing' => 'processing',
            'Cutting and Sewing' => 'cuttingAndSewing',
            'Ready' => 'ready',
            'Courier assigned' => 'courierAssigned',
            'Picked' => 'picked',
            'Completed' => 'completed',
            'partially_delivered' => 'partiallyDelivered',
            'pending_partial' => 'partiallyDelivered',
            'Exchange processing' => 'exchangeProcessing',
            'Exchange picked' => 'exchangePicked',
            'Exchange delivered' => 'exchangeDelivered',
            'Exchange returned' => 'exchangeReturned',
            'Exchange cancelled' => 'exchangeCancelled',
            'Returned' => 'returned',
            'Cancelled' => 'cancelled',
        ];

        $baseMetrics = [
            'total' => 0,
            'draft' => 0,
            'onHold' => 0,
            'processing' => 0,
            'cuttingAndSewing' => 0,
            'ready' => 0,
            'courierAssigned' => 0,
            'picked' => 0,
            'completed' => 0,
            'partiallyDelivered' => 0,
            'exchangeTotal' => 0,
            'exchangeProcessing' => 0,
            'exchangePicked' => 0,
            'exchangeDelivered' => 0,
            'exchangeReturned' => 0,
            'exchangeCancelled' => 0,
            'returned' => 0,
            'cancelled' => 0,
        ];

        $basePaymentMetrics = [
            'paid' => 0,
            'partiallyPaid' => 0,
            'unpaid' => 0,
            'overpaid' => 0,
            'refunded' => 0,
        ];

        $statusAtBasis = $orderKpiTimeBasis === 'status_at';

        $orderConditions = ['deleted_at IS NULL'];
        $orderBindings = [];
        if ($statusAtBasis) {
            $this->applyDashboardStatusActionBounds($filters, $orderConditions, $orderBindings, 'dashboard_status');
        } else {
            $this->applyDashboardDateTimeBounds('created_at', $filters, $orderConditions, $orderBindings, 'dashboard_order');
        }

        $totalOrderConditions = ['deleted_at IS NULL'];
        $totalOrderBindings = [];
        $this->applyDashboardDateTimeBounds('created_at', $filters, $totalOrderConditions, $totalOrderBindings, 'dashboard_total_order');

        $transactionConditions = ['deleted_at IS NULL'];
        $transactionBindings = [];
        $this->applyDashboardDateTimeBounds('created_at', $filters, $transactionConditions, $transactionBindings, 'dashboard_txn');

        $billConditions = ['deleted_at IS NULL'];
        $billBindings = [];
        $this->applyDashboardDateTimeBounds('created_at', $filters, $billConditions, $billBindings, 'dashboard_bill');

        // Only consider bills that are finalized/received or effectively paid.
        // Exclude bills that are in 'On Hold' or 'Processing' statuses from purchase totals.
        $billConditions[] = "(COALESCE(status, '') = 'Received' OR COALESCE(status, '') = 'Paid' OR paid_amount >= total)";

        $orderRows = $this->database->fetchAll(
            'SELECT status, COUNT(*) AS count, COALESCE(SUM(total), 0) AS total
             FROM orders
             WHERE ' . implode(' AND ', $orderConditions) . '
             GROUP BY status',
            $orderBindings
        );

        $orderCounts = $baseMetrics;
        $orderTotals = $baseMetrics;
        foreach ($orderRows as $row) {
            $status = trim((string) ($row['status'] ?? ''));
            $key = $statusKeyMap[$status] ?? null;
            if ($key === null) {
                continue;
            }

            $count = (int) ($row['count'] ?? 0);
            $total = (float) ($row['total'] ?? 0);

            $orderCounts[$key] += $count;
            $orderTotals[$key] += $total;
            if (str_starts_with($key, 'exchange')) {
                $orderCounts['exchangeTotal'] += $count;
                $orderTotals['exchangeTotal'] += $total;
            }
        }

        $orderProgressConditions = ['deleted_at IS NULL'];
        $orderProgressBindings = [];
        $this->applyDashboardDateTimeBounds(
            'status_changed_at',
            $filters,
            $orderProgressConditions,
            $orderProgressBindings,
            'dashboard_order_progress'
        );
        $orderProgressRows = $this->database->fetchAll(
            'SELECT status, COUNT(*) AS count
             FROM orders
             WHERE ' . implode(' AND ', $orderProgressConditions) . '
             GROUP BY status',
            $orderProgressBindings
        );
        $orderProgressCounts = $baseMetrics;
        foreach ($orderProgressRows as $row) {
            $status = trim((string) ($row['status'] ?? ''));
            $key = $statusKeyMap[$status] ?? null;
            if ($key === null) {
                continue;
            }

            $count = (int) ($row['count'] ?? 0);
            $orderProgressCounts[$key] += $count;
            $orderProgressCounts['total'] += $count;
            if (str_starts_with($key, 'exchange')) {
                $orderProgressCounts['exchangeTotal'] += $count;
            }
        }

        // Total Orders includes every status, including business-mode-specific statuses.
        $totalOrderRow = $this->database->fetchOne(
            'SELECT COUNT(*) AS count, COALESCE(SUM(total), 0) AS total
             FROM orders
             WHERE ' . implode(' AND ', $totalOrderConditions),
            $totalOrderBindings
        ) ?? [];
        $orderCounts['total'] = (int) ($totalOrderRow['count'] ?? 0);
        $orderTotals['total'] = (float) ($totalOrderRow['total'] ?? 0);

        $orderSettlementTotalSql = "(CASE WHEN status = 'Cancelled' THEN 0 ELSE total END)";
        $paymentStatusSql = "(CASE
            WHEN paid_amount > {$orderSettlementTotalSql} THEN 'Overpaid'
            WHEN paid_amount <= 0 AND LOWER(COALESCE(history, '')) LIKE '%refund%' THEN 'Refunded'
            WHEN {$orderSettlementTotalSql} <= 0 THEN 'Paid'
            WHEN paid_amount <= 0 THEN 'Unpaid'
            WHEN paid_amount < {$orderSettlementTotalSql} THEN 'Partially Paid'
            ELSE 'Paid'
        END)";
        $paymentStatusKeyMap = [
            'Paid' => 'paid',
            'Partially Paid' => 'partiallyPaid',
            'Unpaid' => 'unpaid',
            'Overpaid' => 'overpaid',
            'Refunded' => 'refunded',
        ];
        $paymentConditions = ['deleted_at IS NULL'];
        $paymentBindings = [];
        if ($statusAtBasis) {
            $this->applyDashboardPaymentActionBounds($filters, $paymentStatusSql, $paymentConditions, $paymentBindings, 'dashboard_payment');
        } else {
            $paymentConditions = $orderConditions;
            $paymentBindings = $orderBindings;
        }
        $paymentRows = $this->database->fetchAll(
            'SELECT ' . $paymentStatusSql . ' AS paymentStatus,
                    COUNT(*) AS count,
                    COALESCE(SUM(total), 0) AS total
             FROM orders
             WHERE ' . implode(' AND ', $paymentConditions) . '
             GROUP BY paymentStatus',
            $paymentBindings
        );
        $paymentCounts = $basePaymentMetrics;
        $paymentTotals = $basePaymentMetrics;
        foreach ($paymentRows as $row) {
            $key = $paymentStatusKeyMap[(string) ($row['paymentStatus'] ?? '')] ?? null;
            if ($key === null) continue;
            $paymentCounts[$key] = (int) ($row['count'] ?? 0);
            $paymentTotals[$key] = (float) ($row['total'] ?? 0);
        }

        $salesFromTransactions = 0.0;
        $purchasesFromTransactions = 0.0;
        $purchaseTransactionCount = 0;
        $otherExpenses = 0.0;

        if ($hasBanking || $hasDirectPurchasePriceCogs) {
            $transactionSummary = $this->database->fetchOne(
                'SELECT
                    COALESCE(SUM(CASE WHEN type = \'Income\' AND reference_id IS NOT NULL THEN amount ELSE 0 END), 0) AS salesFromTransactions,
                    COALESCE(SUM(CASE WHEN type = \'Expense\' AND category = \'expense_purchases\' THEN amount ELSE 0 END), 0) AS purchasesFromTransactions,
                    COALESCE(SUM(CASE WHEN type = \'Expense\' AND category = \'expense_purchases\' THEN 1 ELSE 0 END), 0) AS purchaseTransactionCount,
                    COALESCE(SUM(CASE WHEN type = \'Expense\' AND COALESCE(category, \'\') <> \'expense_purchases\' THEN amount ELSE 0 END), 0) AS otherExpenses
                 FROM transactions
                 WHERE ' . implode(' AND ', $transactionConditions),
                $transactionBindings
            ) ?? [];

            $salesFromTransactions = (float) ($transactionSummary['salesFromTransactions'] ?? 0);
            $purchasesFromTransactions = (float) ($transactionSummary['purchasesFromTransactions'] ?? 0);
            $purchaseTransactionCount = (int) ($transactionSummary['purchaseTransactionCount'] ?? 0);
            $otherExpenses = (float) ($transactionSummary['otherExpenses'] ?? 0);
        }

        $billPurchases = 0.0;
        if ($hasPurchases) {
            $billSummary = $this->database->fetchOne(
                'SELECT COALESCE(SUM(total), 0) AS totalPurchases
                 FROM bills
                 WHERE ' . implode(' AND ', $billConditions),
                $billBindings
            ) ?? [];

            $billPurchases = (float) ($billSummary['totalPurchases'] ?? 0);
        }

        $completedOrderSales = (float) ($orderTotals['completed'] ?? 0)
            + (float) ($orderTotals['exchangeDelivered'] ?? 0);

        $totalSales = $salesFromTransactions > 0 ? $salesFromTransactions : $completedOrderSales;
        $hasRecordedPurchaseCosts = $purchaseTransactionCount > 0;
        $hasProfitCostBasis = $hasPurchases || $hasDirectPurchasePriceCogs || $hasRecordedPurchaseCosts;
        $totalPurchases = $hasRecordedPurchaseCosts ? $purchasesFromTransactions : ($hasProfitCostBasis ? $billPurchases : 0);
        $totalProfit = $hasProfitCostBasis ? ($totalSales - $totalPurchases - $otherExpenses) : 0;

        $expenseByCategory = [];
        $monthlyData = [];

        if ($hasBanking) {
            $expenseConditions = [
                't.deleted_at IS NULL',
                "t.type = 'Expense'",
                "COALESCE(t.category, '') <> 'expense_purchases'",
            ];
            $expenseBindings = [];
            $this->applyDashboardDateTimeBounds('t.created_at', $filters, $expenseConditions, $expenseBindings, 'dashboard_expense');

            $expenseRows = $this->database->fetchAll(
                'SELECT
                    COALESCE(NULLIF(c.name, \'\'), NULLIF(t.category, \'\'), \'Uncategorized\') AS name,
                    COALESCE(SUM(t.amount), 0) AS value
                 FROM transactions t
                 LEFT JOIN categories c ON c.id = t.category
                 WHERE ' . implode(' AND ', $expenseConditions) . '
                 GROUP BY name
                 ORDER BY value DESC',
                $expenseBindings
            );

            if ($totalPurchases > 0) {
                $expenseByCategory[] = [
                    'name' => 'Purchases',
                    'value' => $totalPurchases,
                ];
            }

            foreach ($expenseRows as $row) {
                $expenseByCategory[] = [
                    'name' => (string) ($row['name'] ?? 'Uncategorized'),
                    'value' => (float) ($row['value'] ?? 0),
                ];
            }

            if ($expenseByCategory === []) {
                $expenseByCategory[] = [
                    'name' => 'No Data',
                    'value' => 1,
                ];
            }
        } elseif ($expenseByCategory === []) {
            $expenseByCategory[] = [
                'name' => 'No Data',
                'value' => 1,
            ];
        }

        $localTimezone = new \DateTimeZone($this->config->timezone());
        $monthLabels = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
        if ($hasBanking) {
            foreach ($monthLabels as $label) {
                $monthlyData[$label] = [
                    'name' => $label,
                    'income' => 0,
                    'expense' => 0,
                    'profit' => 0,
                ];
            }

            $monthlyRows = $this->database->fetchAll(
                'SELECT date, type, amount
                 FROM transactions
                 WHERE deleted_at IS NULL
                   AND date >= :year_start
                   AND date < :next_year_start',
                [
                    ':year_start' => $filters['currentYearStartUtc'],
                    ':next_year_start' => $filters['nextYearStartUtc'],
                ]
            );

            foreach ($monthlyRows as $row) {
                $date = $this->parseDateTimeValue((string) ($row['date'] ?? ''), $this->utcTimezone());
                if (!$date instanceof \DateTimeImmutable) {
                    continue;
                }

                $monthIndex = (int) $date->setTimezone($localTimezone)->format('n') - 1;
                if (!isset($monthLabels[$monthIndex])) {
                    continue;
                }

                $label = $monthLabels[$monthIndex];
                $amount = (float) ($row['amount'] ?? 0);
                $type = (string) ($row['type'] ?? '');

                if ($type === 'Income') {
                    $monthlyData[$label]['income'] += $amount;
                    $monthlyData[$label]['profit'] += $amount;
                } elseif ($type === 'Expense') {
                    $monthlyData[$label]['expense'] -= $amount;
                    $monthlyData[$label]['profit'] -= $amount;
                }
            }
        }

        $topCustomerConditions = ['o.deleted_at IS NULL', 'o.status = :dashboard_completed_status'];
        $topCustomerBindings = [':dashboard_completed_status' => 'Completed'];
        $this->applyDashboardDateBounds('o.order_date', $filters, $topCustomerConditions, $topCustomerBindings, 'dashboard_top_customer');

        try {
            $topCustomerRows = $this->database->fetchAll(
                'SELECT
                    o.customer_id AS customerId,
                    COALESCE(NULLIF(c.name, \'\'), \'Unknown Customer\') AS customerName,
                    c.profile_image AS profileImage,
                    COUNT(*) AS orderCount,
                    COALESCE(SUM(o.total), 0) AS totalAmount
                 FROM orders o
                 LEFT JOIN customers c ON c.id = o.customer_id
                 WHERE ' . implode(' AND ', $topCustomerConditions) . '
                 GROUP BY o.customer_id, c.name, c.profile_image
                 ORDER BY totalAmount DESC
                 LIMIT 5',
                $topCustomerBindings
            );
            $hasProfileImage = true;
        } catch (\Throwable $e) {
            $topCustomerRows = $this->database->fetchAll(
                'SELECT
                    o.customer_id AS customerId,
                    COALESCE(NULLIF(c.name, \'\'), \'Unknown Customer\') AS customerName,
                    COUNT(*) AS orderCount,
                    COALESCE(SUM(o.total), 0) AS totalAmount
                 FROM orders o
                 LEFT JOIN customers c ON c.id = o.customer_id
                 WHERE ' . implode(' AND ', $topCustomerConditions) . '
                 GROUP BY o.customer_id, c.name
                 ORDER BY totalAmount DESC
                 LIMIT 5',
                $topCustomerBindings
            );
            $hasProfileImage = false;
        }

        $topCustomers = array_map(
            static fn(array $row): array => [
                'name' => (string) ($row['customerName'] ?? 'Unknown Customer'),
                'image' => $hasProfileImage ? (string) ($row['profileImage'] ?? '') : '',
                'orders' => (int) ($row['orderCount'] ?? 0),
                'amount' => (float) ($row['totalAmount'] ?? 0),
            ],
            $topCustomerRows
        );

        $topProductConditions = ['deleted_at IS NULL', 'status = :dashboard_top_product_status'];
        $topProductBindings = [':dashboard_top_product_status' => 'Completed'];
        $this->applyDashboardDateBounds('order_date', $filters, $topProductConditions, $topProductBindings, 'dashboard_top_product');
        $usePhpOrderItemAggregation = empty($filters['fromDate']) && empty($filters['toDate']);

        try {
            if ($usePhpOrderItemAggregation) {
                throw new RuntimeException('Use PHP order-item aggregation for all-time dashboard data.');
            }
            $topProductIdSql = $this->orderItemJsonValue('o', 'top_product_seq', 'productId');
            $topProductNameSql = $this->orderItemJsonValue('o', 'top_product_seq', 'productName');
            $topProductQuantitySql = $this->orderItemJsonValue('o', 'top_product_seq', 'quantity');
            $topSoldProducts = array_map(
                static fn(array $row): array => [
                    'productId' => (string) ($row['productId'] ?? ''),
                    'name' => (string) ($row['name'] ?? 'Unnamed Product'),
                    'qty' => (int) ($row['qty'] ?? 0),
                ],
                $this->database->fetchAll(
                    'SELECT
                        MIN(NULLIF(' . $topProductIdSql . ', \'\')) AS productId,
                        COALESCE(NULLIF(' . $topProductNameSql . ', \'\'), \'Unnamed Product\') AS name,
                        SUM(CAST(COALESCE(NULLIF(' . $topProductQuantitySql . ', \'\'), \'0\') AS DECIMAL(18,4))) AS qty
                     FROM orders o
                     INNER JOIN ' . $this->orderItemsSequenceJoin('o', 'top_product_seq') . '
                     WHERE ' . implode(' AND ', array_map(static fn(string $condition): string => 'o.' . $condition, $topProductConditions)) . '
                       AND COALESCE(NULLIF(' . $topProductIdSql . ', \'\'), NULLIF(' . $topProductNameSql . ', \'\')) IS NOT NULL
                     GROUP BY COALESCE(NULLIF(' . $topProductIdSql . ', \'\'), NULLIF(' . $topProductNameSql . ', \'\')), COALESCE(NULLIF(' . $topProductNameSql . ', \'\'), \'Unnamed Product\')
                     HAVING qty > 0
                     ORDER BY qty DESC, name ASC
                     LIMIT 5',
                    $topProductBindings
                )
            );
        } catch (\Throwable) {
            // Retain a compatibility path for non-MariaDB engines or hosts where
            // the built-in sequence engine is unavailable.
            $topProductRows = $this->database->fetchAll(
                'SELECT items FROM orders WHERE ' . implode(' AND ', $topProductConditions),
                $topProductBindings
            );
            $productMap = [];
            foreach ($topProductRows as $row) {
                foreach ($this->jsonDecodeList($row['items'] ?? null) as $item) {
                    if (!is_array($item)) continue;
                    $key = trim((string) ($item['productId'] ?? $item['productName'] ?? ''));
                    $quantity = (int) ($item['quantity'] ?? 0);
                    if ($key === '' || $quantity <= 0) continue;
                    if (!isset($productMap[$key])) {
                        $productMap[$key] = [
                            'productId' => trim((string) ($item['productId'] ?? '')),
                            'name' => trim((string) ($item['productName'] ?? '')) ?: 'Unnamed Product',
                            'qty' => 0,
                        ];
                    }
                    $productMap[$key]['qty'] += $quantity;
                }
            }
            $topSoldProducts = array_values($productMap);
            usort($topSoldProducts, static fn(array $left, array $right): int =>
                (int) $right['qty'] !== (int) $left['qty']
                    ? (int) $right['qty'] <=> (int) $left['qty']
                    : strcmp((string) $left['name'], (string) $right['name'])
            );
            $topSoldProducts = array_slice($topSoldProducts, 0, 5);
        }

        $productIds = array_filter(array_column($topSoldProducts, 'productId'));
        if ($productIds) {
            [$placeholders, $bindings] = $this->inClause($productIds, 'top_product_image');
            $imageRows = $this->database->fetchAll(
                'SELECT id, image FROM products WHERE id IN (' . implode(', ', $placeholders) . ')',
                $bindings
            );
            $imageMap = [];
            foreach ($imageRows as $imgRow) {
                $imageMap[(string) $imgRow['id']] = (string) ($imgRow['image'] ?? '');
            }
            foreach ($topSoldProducts as &$product) {
                $pid = $product['productId'] ?? '';
                $product['image'] = ($pid !== '' && isset($imageMap[$pid])) ? $imageMap[$pid] : '';
                unset($product['productId']);
            }
            unset($product);
        } else {
            foreach ($topSoldProducts as &$product) {
                $product['image'] = '';
                unset($product['productId']);
            }
            unset($product);
        }

        $topSoldBatches = [];
        if ($this->tableExists('batches')) {
            $batchIdRows = $this->database->fetchAll('SELECT id FROM batches WHERE deleted_at IS NULL');
            $batchIds = array_values(array_filter(array_map(
                static fn(array $row): string => trim((string) ($row['id'] ?? '')),
                $batchIdRows
            )));
            if ($batchIds !== []) {
                [$batchIdPlaceholders, $batchIdBindings] = $this->inClause($batchIds, 'top_batch_filter');
                $topBatchConditions = ['deleted_at IS NULL', 'status = :dashboard_top_batch_status'];
                $topBatchBindings = [':dashboard_top_batch_status' => 'Completed'];
                $this->applyDashboardDateBounds('order_date', $filters, $topBatchConditions, $topBatchBindings, 'dashboard_top_batch');

                try {
                    if ($usePhpOrderItemAggregation) {
                        throw new RuntimeException('Use PHP order-item aggregation for all-time dashboard data.');
                    }
                    $topBatchIdSql = $this->orderItemJsonValue('o', 'top_batch_seq', 'productId');
                    $topBatchNameSql = $this->orderItemJsonValue('o', 'top_batch_seq', 'productName');
                    $topBatchQuantitySql = $this->orderItemJsonValue('o', 'top_batch_seq', 'quantity');
                    $topSoldBatches = array_map(
                        static fn(array $row): array => [
                            'batchId' => (string) ($row['batchId'] ?? ''),
                            'name' => (string) ($row['name'] ?? 'Unnamed Batch'),
                            'qty' => (int) ($row['qty'] ?? 0),
                        ],
                        $this->database->fetchAll(
                            'SELECT
                                MIN(NULLIF(' . $topBatchIdSql . ', \'\')) AS batchId,
                                COALESCE(NULLIF(' . $topBatchNameSql . ', \'\'), \'Unnamed Batch\') AS name,
                                SUM(CAST(COALESCE(NULLIF(' . $topBatchQuantitySql . ', \'\'), \'0\') AS DECIMAL(18,4))) AS qty
                             FROM orders o
                             INNER JOIN ' . $this->orderItemsSequenceJoin('o', 'top_batch_seq') . '
                             WHERE ' . implode(' AND ', array_map(static fn(string $condition): string => 'o.' . $condition, $topBatchConditions)) . '
                               AND COALESCE(NULLIF(' . $topBatchIdSql . ', \'\'), NULLIF(' . $topBatchNameSql . ', \'\')) IN (' . implode(', ', $batchIdPlaceholders) . ')
                             GROUP BY COALESCE(NULLIF(' . $topBatchIdSql . ', \'\'), NULLIF(' . $topBatchNameSql . ', \'\')), COALESCE(NULLIF(' . $topBatchNameSql . ', \'\'), \'Unnamed Batch\')
                             HAVING qty > 0
                             ORDER BY qty DESC, name ASC
                             LIMIT 5',
                            array_merge($topBatchBindings, $batchIdBindings)
                        )
                    );
                } catch (\Throwable) {
                    $batchIdSet = array_fill_keys($batchIds, true);
                    $topBatchRows = $this->database->fetchAll(
                        'SELECT items FROM orders WHERE ' . implode(' AND ', $topBatchConditions),
                        $topBatchBindings
                    );
                    $batchMap = [];
                    foreach ($topBatchRows as $row) {
                        foreach ($this->jsonDecodeList($row['items'] ?? null) as $item) {
                            if (!is_array($item)) continue;
                            $key = trim((string) ($item['productId'] ?? $item['productName'] ?? ''));
                            $quantity = (int) ($item['quantity'] ?? 0);
                            if ($key === '' || $quantity <= 0 || !isset($batchIdSet[$key])) continue;
                            if (!isset($batchMap[$key])) {
                                $batchMap[$key] = [
                                    'batchId' => trim((string) ($item['productId'] ?? '')),
                                    'name' => trim((string) ($item['productName'] ?? '')) ?: 'Unnamed Batch',
                                    'qty' => 0,
                                ];
                            }
                            $batchMap[$key]['qty'] += $quantity;
                        }
                    }
                    $topSoldBatches = array_values($batchMap);
                    usort($topSoldBatches, static fn(array $left, array $right): int =>
                        (int) $right['qty'] !== (int) $left['qty']
                            ? (int) $right['qty'] <=> (int) $left['qty']
                            : strcmp((string) $left['name'], (string) $right['name'])
                    );
                    $topSoldBatches = array_slice($topSoldBatches, 0, 5);
                }

                $soldBatchIds = array_filter(array_column($topSoldBatches, 'batchId'));
                if ($soldBatchIds) {
                    [$batchImagePlaceholders, $batchImageBindings] = $this->inClause($soldBatchIds, 'top_batch_image');
                    $batchImageRows = $this->database->fetchAll(
                        'SELECT id, image FROM batches WHERE id IN (' . implode(', ', $batchImagePlaceholders) . ')',
                        $batchImageBindings
                    );
                    $batchImageMap = [];
                    foreach ($batchImageRows as $imgRow) {
                        $batchImageMap[(string) $imgRow['id']] = (string) ($imgRow['image'] ?? '');
                    }
                    foreach ($topSoldBatches as &$batch) {
                        $bid = $batch['batchId'] ?? '';
                        $batch['image'] = ($bid !== '' && isset($batchImageMap[$bid])) ? $batchImageMap[$bid] : '';
                        unset($batch['batchId']);
                    }
                    unset($batch);
                } else {
                    foreach ($topSoldBatches as &$batch) {
                        $batch['image'] = '';
                        unset($batch['batchId']);
                    }
                    unset($batch);
                }
            }
        }

        $lowStockThreshold = 10;
        if ($this->columnExists('system_defaults', 'low_stock_threshold')) {
            $thresholdRow = $this->database->fetchOne('SELECT low_stock_threshold FROM system_defaults LIMIT 1') ?? [];
            $lowStockThreshold = max(1, (int) ($thresholdRow['low_stock_threshold'] ?? 10));
        }
        $lowStockProducts = [];
        if ($lowStockThreshold >= 1) {
            $lowStockRows = $this->database->fetchAll(
                "SELECT id, name, image, stock, 'product' AS item_type
                 FROM products
                 WHERE deleted_at IS NULL AND stock <= :low_stock
                 ORDER BY stock ASC, name ASC",
                [':low_stock' => $lowStockThreshold]
            );
            usort($lowStockRows, static function (array $left, array $right): int {
                $stockOrder = (int) $left['stock'] <=> (int) $right['stock'];
                if ($stockOrder !== 0) return $stockOrder;
                return strcmp((string) ($left['name'] ?? ''), (string) ($right['name'] ?? ''));
            });
            $lowStockProducts = array_slice(array_map(
                static fn(array $row): array => [
                    'name' => trim((string) ($row['name'] ?? '')) ?: 'Unnamed Item',
                    'image' => (string) ($row['image'] ?? ''),
                    'stock' => (int) ($row['stock'] ?? 0),
                    'itemType' => (string) ($row['item_type'] ?? 'product'),
                ],
                $lowStockRows
            ), 0, 5);
        }

        $actionRequiredOrders = [];
        try {
            $hasPartialCod = $this->columnExists('orders', 'partial_cod_amount');
            $hasDeliveryAction = $this->columnExists('orders', 'delivery_action_required');
            $partialCodSelect = $hasPartialCod ? 'o.partial_cod_amount' : '0';
            $deliveryActionFilter = $hasDeliveryAction
                ? " UNION ALL
                    SELECT o.id, o.order_number, c.name AS customer_name, o.total, 0 AS partial_cod_amount, o.created_at
                    FROM orders o
                    LEFT JOIN customers c ON c.id = o.customer_id
                    WHERE o.deleted_at IS NULL
                      AND o.status = 'pending_delivered'
                      AND o.delivery_action_required = 1"
                : '';
            $actionRequiredRows = $this->database->fetchAll(
                "SELECT o.id, o.order_number, c.name AS customer_name, o.total, {$partialCodSelect} AS partial_cod_amount, o.created_at
                 FROM orders o
                 LEFT JOIN customers c ON c.id = o.customer_id
                 WHERE o.deleted_at IS NULL
                    AND o.status IN ('partially_delivered', 'pending_partial')
                    AND o.partial_delivery_action_required = 1
                 {$deliveryActionFilter}
                 ORDER BY created_at DESC
                 LIMIT 10"
            );
            $actionRequiredOrders = array_map(
                static fn(array $row): array => [
                    'id' => (string) ($row['id'] ?? ''),
                    'orderNumber' => (string) ($row['order_number'] ?? ''),
                    'customerName' => (string) ($row['customer_name'] ?? ''),
                    'total' => (float) ($row['total'] ?? 0),
                    'partialCodAmount' => (float) ($row['partial_cod_amount'] ?? 0),
                    'createdAt' => (string) ($row['created_at'] ?? ''),
                ],
                $actionRequiredRows
            );
        } catch (\Throwable) {
            // Gracefully degrade if column or query fails
        }

        return [
            'totalSales' => $totalSales,
            'totalPurchases' => $totalPurchases,
            'otherExpenses' => $otherExpenses,
            'totalProfit' => $totalProfit,
            'orderCounts' => $orderCounts,
            'orderProgressCounts' => $orderProgressCounts,
            'orderTotals' => $orderTotals,
            'paymentCounts' => $paymentCounts,
            'paymentTotals' => $paymentTotals,
            'monthlyData' => array_values($monthlyData),
            'expenseByCategory' => $expenseByCategory,
            'topSoldProducts' => $topSoldProducts,
            'topSoldBatches' => $topSoldBatches,
            'lowStockProducts' => $lowStockProducts,
            'lowStockThreshold' => $lowStockThreshold,
            'topCustomers' => $topCustomers,
            'actionRequiredOrders' => $actionRequiredOrders,
        ];
    }

    /**
     * @param array<string, string|null> $filters
     * @return array<string, mixed>
     */
    private function buildDashboardEmployeeSnapshot(array $filters): array
    {
        $currentUser = $this->currentUser();
        $currentUserId = (string) ($currentUser['id'] ?? '');

        $summary = $this->database->fetchOne(
            'SELECT
                COUNT(*) AS totalCreated,
                COALESCE(SUM(CASE WHEN created_at >= :today_start AND created_at <= :today_end THEN 1 ELSE 0 END), 0) AS createdToday,
                COALESCE(SUM(CASE WHEN status IN (\'Draft\', \'On Hold\') THEN 1 ELSE 0 END), 0) AS pendingOrders
             FROM orders
             WHERE deleted_at IS NULL
               AND created_by = :created_by',
            [
                ':today_start' => $filters['todayStartUtc'],
                ':today_end' => $filters['todayEndUtc'],
                ':created_by' => $currentUserId,
            ]
        ) ?? [];

        $statusConditions = ['deleted_at IS NULL', 'created_by = :employee_status_created_by'];
        $statusBindings = [':employee_status_created_by' => $currentUserId];
        $this->applyDashboardDateTimeBounds('created_at', $filters, $statusConditions, $statusBindings, 'employee_status');

        $statusRows = $this->database->fetchAll(
            'SELECT status, COUNT(*) AS count
             FROM orders
             WHERE ' . implode(' AND ', $statusConditions) . '
             GROUP BY status',
            $statusBindings
        );

        $statusCounts = [
            'Draft' => 0,
            'On Hold' => 0,
            'Processing' => 0,
            'Picked' => 0,
            'Completed' => 0,
            'Returned' => 0,
            'Cancelled' => 0,
        ];

        foreach ($statusRows as $row) {
            $status = trim((string) ($row['status'] ?? ''));
            // Map sub-statuses to their parent buckets
            if ($status === 'Courier assigned' || $status === 'Exchange processing') {
                $status = 'Processing';
            } elseif ($status === 'Exchange picked') {
                $status = 'Picked';
            } elseif ($status === 'Exchange delivered') {
                $status = 'Completed';
            } elseif ($status === 'Exchange returned') {
                $status = 'Returned';
            } elseif ($status === 'Exchange cancelled') {
                $status = 'Cancelled';
            }
            if (!array_key_exists($status, $statusCounts)) {
                continue;
            }

            $statusCounts[$status] = (int) ($row['count'] ?? 0);
        }

        $comparisonConditions = ['o.deleted_at IS NULL'];
        $comparisonBindings = [];
        $this->applyDashboardDateTimeBounds('o.created_at', $filters, $comparisonConditions, $comparisonBindings, 'employee_compare');

        $comparisonRows = $this->database->fetchAll(
            'SELECT
                u.id AS userId,
                u.name,
                u.role,
                COALESCE(COUNT(o.id), 0) AS orderCount
             FROM users u
             LEFT JOIN orders o
               ON o.created_by = u.id
              AND ' . implode(' AND ', $comparisonConditions) . '
             WHERE u.deleted_at IS NULL
               AND u.role IN (\'Employee\')
             GROUP BY u.id, u.name, u.role',
            $comparisonBindings
        );

        $employeeComparisonRows = array_map(
            static fn(array $row): array => [
                'userId' => (string) ($row['userId'] ?? ''),
                'name' => (string) ($row['name'] ?? 'Unknown Employee'),
                'role' => (string) ($row['role'] ?? 'Employee'),
                'orderCount' => (int) ($row['orderCount'] ?? 0),
                'isCurrentUser' => (string) ($row['userId'] ?? '') === $currentUserId,
            ],
            $comparisonRows
        );

        // Show all employees, not just those with orders in the period
        $employeeComparisonRows = array_values($employeeComparisonRows);

        usort($employeeComparisonRows, static function (array $left, array $right): int {
            if ((int) ($right['orderCount'] ?? 0) !== (int) ($left['orderCount'] ?? 0)) {
                return (int) ($right['orderCount'] ?? 0) <=> (int) ($left['orderCount'] ?? 0);
            }

            if (!empty($left['isCurrentUser']) && empty($right['isCurrentUser'])) {
                return -1;
            }

            if (empty($left['isCurrentUser']) && !empty($right['isCurrentUser'])) {
                return 1;
            }

            return strcmp((string) ($left['name'] ?? ''), (string) ($right['name'] ?? ''));
        });

        $featureAccess = new FeatureAccess($this->database, $this->auth);
        $capabilities = $featureAccess->fetchCapabilities();
        $hasHR = !empty($capabilities['human_resources']);
        $subCapabilities = is_array($capabilities['subCapabilities'] ?? null) ? $capabilities['subCapabilities'] : [];
        $hasPayroll = $hasHR && (($subCapabilities['payroll'] ?? true) !== false);
        $walletBalance = 0.0;
        if ($hasPayroll && $this->roleHasPermission((string) ($currentUser['role'] ?? ''), 'wallet.view')) {
            $wallet = $this->fetchMyWallet();
            $walletBalance = (float) ($wallet['currentBalance'] ?? 0);
        }

        return [
            'myTotalCreated' => (int) ($summary['totalCreated'] ?? 0),
            'myCreatedToday' => (int) ($summary['createdToday'] ?? 0),
            'myPendingOrders' => (int) ($summary['pendingOrders'] ?? 0),
            'walletBalance' => $walletBalance,
            'employeeStatusSnapshot' => [
                ['status' => 'Draft', 'label' => 'Draft', 'value' => $statusCounts['Draft']],
                ['status' => 'On Hold', 'label' => 'On Hold', 'value' => $statusCounts['On Hold']],
                ['status' => 'Processing', 'label' => 'Processing', 'value' => $statusCounts['Processing']],
                ['status' => 'Picked', 'label' => 'Picked', 'value' => $statusCounts['Picked']],
                ['status' => 'Completed', 'label' => 'Completed', 'value' => $statusCounts['Completed']],
                ['status' => 'Returned', 'label' => 'Returned', 'value' => $statusCounts['Returned']],
                ['status' => 'Cancelled', 'label' => 'Cancelled', 'value' => $statusCounts['Cancelled']],
            ],
            'employeeComparisonRows' => $employeeComparisonRows,
        ];
    }

    public function fetchDashboardSnapshot(array $params = []): array
    {
        $currentUser = $this->currentUser();
        $filters = $this->buildDashboardDateFilters($params);
        $role = (string) ($currentUser['role'] ?? '');
        $canViewAdminDashboard = $this->roleHasPermission($role, 'dashboard.viewAdmin');
        $canViewEmployeeDashboard = $this->roleHasPermission($role, 'dashboard.viewEmployee');
        $dashboardRole = $canViewAdminDashboard && $canViewEmployeeDashboard
            ? 'mixed'
            : ($canViewAdminDashboard ? 'admin' : 'employee');
        $dashboardId = $this->dashboardIdForRole($role);
        $dashboard = $this->dashboardConfigurationById($dashboardId);
        $orderKpiTimeBasis = is_array($dashboard)
            ? $this->normalizeOrderKpiTimeBasis($dashboard['orderKpiTimeBasis'] ?? null)
            : 'created_at';

        return [
            'role' => $dashboardRole,
            'dashboardId' => $dashboardId,
            'admin' => $canViewAdminDashboard ? $this->buildDashboardAdminSnapshot($filters, $orderKpiTimeBasis) : null,
            'employee' => $canViewEmployeeDashboard ? $this->buildDashboardEmployeeSnapshot($filters) : null,
            'refreshedAt' => gmdate('c'),
        ];
    }

    public function fetchIncomeSummaryReport(array $params = []): array
    {
        $this->ensureReportsViewPermission();

        $filters = $this->buildDashboardDateFilters($params);
        $conditions = [
            't.deleted_at IS NULL',
            "t.type = 'Income'",
        ];
        $bindings = [];
        $this->applyDashboardDateTimeBounds('t.date', $filters, $conditions, $bindings, 'income_summary');

        $summary = $this->database->fetchOne(
            'SELECT
                COALESCE(SUM(t.amount), 0) AS totalRevenue,
                COUNT(*) AS transactionCount
             FROM transactions t
             WHERE ' . implode(' AND ', $conditions),
            $bindings
        ) ?? [];

        $revenueMixRows = $this->database->fetchAll(
            'SELECT
                COALESCE(NULLIF(c.name, \'\'), NULLIF(t.category, \'\'), \'Uncategorized\') AS name,
                COALESCE(SUM(t.amount), 0) AS value
             FROM transactions t
             LEFT JOIN categories c ON c.id = t.category
             WHERE ' . implode(' AND ', $conditions) . '
             GROUP BY name
             ORDER BY value DESC',
            $bindings
        );

        $topCustomerConditions = [
            'o.deleted_at IS NULL',
            'o.status = :income_summary_completed_status',
        ];
        $topCustomerBindings = [':income_summary_completed_status' => 'Completed'];
        $this->applyDashboardDateBounds('o.order_date', $filters, $topCustomerConditions, $topCustomerBindings, 'income_summary_customer');

        $topCustomerRows = $this->database->fetchAll(
            'SELECT
                o.customer_id AS customerId,
                COALESCE(NULLIF(c.name, \'\'), \'Unknown Customer\') AS customerName,
                COALESCE(SUM(o.total), 0) AS revenue
             FROM orders o
             LEFT JOIN customers c ON c.id = o.customer_id
             WHERE ' . implode(' AND ', $topCustomerConditions) . '
             GROUP BY o.customer_id, c.name
             ORDER BY revenue DESC
             LIMIT 3',
            $topCustomerBindings
        );

        $totalRevenue = (float) ($summary['totalRevenue'] ?? 0);
        $transactionCount = (int) ($summary['transactionCount'] ?? 0);

        return [
            'totalRevenue' => $totalRevenue,
            'averageTransactionSize' => $transactionCount > 0 ? $totalRevenue / $transactionCount : 0,
            'revenueMix' => array_map(
                static fn(array $row): array => [
                    'name' => (string) ($row['name'] ?? 'Uncategorized'),
                    'value' => (float) ($row['value'] ?? 0),
                ],
                $revenueMixRows
            ),
            'topCustomers' => array_map(
                static fn(array $row): array => [
                    'id' => (string) ($row['customerId'] ?? ''),
                    'name' => (string) ($row['customerName'] ?? 'Unknown Customer'),
                    'revenue' => (float) ($row['revenue'] ?? 0),
                ],
                $topCustomerRows
            ),
        ];
    }

    public function fetchExpenseSummaryReport(array $params = []): array
    {
        $this->ensureReportsViewPermission();

        $filters = $this->buildDashboardDateFilters($params);
        $conditions = [
            't.deleted_at IS NULL',
            "t.type = 'Expense'",
        ];
        $bindings = [];
        $this->applyDashboardDateTimeBounds('t.date', $filters, $conditions, $bindings, 'expense_summary');

        $summary = $this->database->fetchOne(
            'SELECT COALESCE(SUM(t.amount), 0) AS totalOutflow
             FROM transactions t
             WHERE ' . implode(' AND ', $conditions),
            $bindings
        ) ?? [];

        $categoryRows = $this->database->fetchAll(
            'SELECT
                COALESCE(NULLIF(c.name, \'\'), NULLIF(t.category, \'\'), \'Uncategorized\') AS name,
                COALESCE(SUM(t.amount), 0) AS value
             FROM transactions t
             LEFT JOIN categories c ON c.id = t.category
             WHERE ' . implode(' AND ', $conditions) . '
             GROUP BY name
             ORDER BY value DESC',
            $bindings
        );

        $recentRows = $this->database->fetchAll(
            'SELECT
                t.id,
                t.date,
                COALESCE(NULLIF(c.name, \'\'), NULLIF(t.category, \'\'), \'Uncategorized\') AS categoryName,
                t.amount
             FROM transactions t
             LEFT JOIN categories c ON c.id = t.category
             WHERE ' . implode(' AND ', $conditions) . '
             ORDER BY t.date DESC, t.created_at DESC
             LIMIT 10',
            $bindings
        );

        $paymentMethodRows = $this->database->fetchAll(
            'SELECT
                COALESCE(NULLIF(t.payment_method, \'\'), \'N/A\') AS name,
                COALESCE(SUM(t.amount), 0) AS value
             FROM transactions t
             WHERE ' . implode(' AND ', $conditions) . '
             GROUP BY name
             ORDER BY value DESC',
            $bindings
        );

        return [
            'totalOutflow' => (float) ($summary['totalOutflow'] ?? 0),
            'byCategory' => array_map(
                static fn(array $row): array => [
                    'name' => (string) ($row['name'] ?? 'Uncategorized'),
                    'value' => (float) ($row['value'] ?? 0),
                ],
                $categoryRows
            ),
            'byPaymentMethod' => array_map(
                static fn(array $row): array => [
                    'name' => (string) ($row['name'] ?? 'N/A'),
                    'value' => (float) ($row['value'] ?? 0),
                ],
                $paymentMethodRows
            ),
            'recentExpenses' => array_map(
                fn(array $row): array => [
                    'id' => (string) ($row['id'] ?? ''),
                    'date' => $this->toIso($row['date'] ?? null) ?? (string) ($row['date'] ?? ''),
                    'categoryName' => (string) ($row['categoryName'] ?? 'Uncategorized'),
                    'amount' => (float) ($row['amount'] ?? 0),
                ],
                $recentRows
            ),
        ];
    }

    public function fetchExpenseSummaryCsv(array $params = []): array
    {
        $this->ensureReportsViewPermission();

        $filters = $this->buildDashboardDateFilters($params);
        $conditions = [
            't.deleted_at IS NULL',
            "t.type = 'Expense'",
        ];
        $bindings = [];
        $this->applyDashboardDateTimeBounds('t.date', $filters, $conditions, $bindings, 'expense_summary_csv');

        $rows = $this->database->fetchAll(
            'SELECT
                t.date,
                COALESCE(NULLIF(cat.name, \'\'), NULLIF(t.category, \'\'), \'Uncategorized\') AS categoryName,
                COALESCE(NULLIF(v.name, \'\'), NULLIF(cu.name, \'\'), \'N/A\') AS contactName,
                COALESCE(NULLIF(a.name, \'\'), \'N/A\') AS accountName,
                t.amount,
                t.description
             FROM transactions t
             LEFT JOIN categories cat ON cat.id = t.category
             LEFT JOIN vendors v ON v.id = t.contact_id
             LEFT JOIN customers cu ON cu.id = t.contact_id
             LEFT JOIN accounts a ON a.id = t.account_id
             WHERE ' . implode(' AND ', $conditions) . '
             ORDER BY t.date DESC, t.created_at DESC',
            $bindings
        );

        return array_map(
            fn(array $row): array => [
                'date' => $this->toIso($row['date'] ?? null) ?? (string) ($row['date'] ?? ''),
                'categoryName' => (string) ($row['categoryName'] ?? 'Uncategorized'),
                'contactName' => (string) ($row['contactName'] ?? 'N/A'),
                'accountName' => (string) ($row['accountName'] ?? 'N/A'),
                'amount' => (float) ($row['amount'] ?? 0),
                'description' => (string) ($row['description'] ?? ''),
            ],
            $rows
        );
    }

    public function fetchIncomeVsExpenseReport(array $params = []): array
    {
        $this->ensureReportsViewPermission();

        $localTimezone = new \DateTimeZone($this->config->timezone());
        $utcTimezone = $this->utcTimezone();
        $nowLocal = new \DateTimeImmutable('now', $localTimezone);
        $startLocal = $nowLocal->modify('first day of this month')->setTime(0, 0, 0)->modify('-5 months');
        $endLocal = $nowLocal->modify('first day of next month')->setTime(0, 0, 0);

        $buckets = [];
        $bucketOrder = [];
        for ($offset = 0; $offset < 6; $offset += 1) {
            $month = $startLocal->modify('+' . $offset . ' months');
            $key = $month->format('Y-n');
            $buckets[$key] = [
                'name' => $month->format('M'),
                'label' => $month->format('M Y'),
                'income' => 0.0,
                'expense' => 0.0,
                'profit' => 0.0,
            ];
            $bucketOrder[] = $key;
        }

        $rows = $this->database->fetchAll(
            'SELECT date, type, amount
             FROM transactions
             WHERE deleted_at IS NULL
                               AND type IN (\'Income\', \'Expense\')
               AND date >= :income_vs_expense_from
               AND date < :income_vs_expense_to',
            [
                ':income_vs_expense_from' => $startLocal->setTimezone($utcTimezone)->format('Y-m-d H:i:s'),
                ':income_vs_expense_to' => $endLocal->setTimezone($utcTimezone)->format('Y-m-d H:i:s'),
            ]
        );

        foreach ($rows as $row) {
            $date = $this->parseDateTimeValue((string) ($row['date'] ?? ''), $utcTimezone);
            if (!$date instanceof \DateTimeImmutable) {
                continue;
            }

            $bucketKey = $date->setTimezone($localTimezone)->format('Y-n');
            if (!isset($buckets[$bucketKey])) {
                continue;
            }

            $amount = (float) ($row['amount'] ?? 0);
            $type = (string) ($row['type'] ?? '');
            if ($type === 'Income') {
                $buckets[$bucketKey]['income'] += $amount;
                $buckets[$bucketKey]['profit'] += $amount;
            } elseif ($type === 'Expense') {
                $buckets[$bucketKey]['expense'] += $amount;
                $buckets[$bucketKey]['profit'] -= $amount;
            }
        }

        $chartData = array_map(
            static fn(string $key): array => $buckets[$key],
            $bucketOrder
        );

        $totalIncome = 0.0;
        $totalExpense = 0.0;
        $highestRevenueMonth = null;
        $lowestExpenseMonth = null;

        foreach ($chartData as $entry) {
            $totalIncome += (float) ($entry['income'] ?? 0);
            $totalExpense += (float) ($entry['expense'] ?? 0);

            $hasActivity = (float) ($entry['income'] ?? 0) > 0 || (float) ($entry['expense'] ?? 0) > 0;
            if (!$hasActivity) {
                continue;
            }

            if ($highestRevenueMonth === null || (float) $entry['income'] > (float) $highestRevenueMonth['amount']) {
                $highestRevenueMonth = [
                    'label' => (string) ($entry['label'] ?? ''),
                    'amount' => (float) ($entry['income'] ?? 0),
                ];
            }

            if ($lowestExpenseMonth === null || (float) $entry['expense'] < (float) $lowestExpenseMonth['amount']) {
                $lowestExpenseMonth = [
                    'label' => (string) ($entry['label'] ?? ''),
                    'amount' => (float) ($entry['expense'] ?? 0),
                ];
            }
        }

        return [
            'chartData' => $chartData,
            'totalIncome' => $totalIncome,
            'totalExpense' => $totalExpense,
            'averageProfit' => count($chartData) > 0 ? ($totalIncome - $totalExpense) / count($chartData) : 0,
            'highestRevenueMonth' => $highestRevenueMonth,
            'lowestExpenseMonth' => $lowestExpenseMonth,
        ];
    }

    public function fetchProfitLossReport(array $params = []): array
    {
        $this->ensureReportsViewPermission();

        $normalizedParams = $this->normalizeProfitLossFilterParams($params);
        $companyPageIds = $normalizedParams['companyPageIds'] ?? [];
        if (!empty($companyPageIds)) {
            $validPages = [];
            foreach ($this->fetchCompanyPages() as $companyPage) {
                $validPages[(string) ($companyPage['id'] ?? '')] = true;
            }
            foreach ($companyPageIds as $cid) {
                if (!isset($validPages[$cid])) {
                    throw new RuntimeException('Select a valid company for the Profit and Loss statement.');
                }
            }
        }

        // --- Cache lookup ---
        $cacheKey = $this->buildProfitLossCacheKey($normalizedParams);
        $cached = $this->getProfitLossCache($cacheKey);
        if ($cached !== null) {
            return $cached;
        }

        $filters = $this->buildDashboardDateFilters($normalizedParams);
        $hasCompanyFilter = !empty($companyPageIds);

        $companyBindings = [];
        $txnSalesOrderWhere = $this->buildProfitLossCompanyFilter('o', 'pl_txn_sales', $companyPageIds, $companyBindings);
        $txnNonDeliveredOrderWhere = $this->buildProfitLossCompanyFilter('o', 'pl_txn_non_delivered', $companyPageIds, $companyBindings);
        $txnSalesOrderPredicate = $hasCompanyFilter ? substr($txnSalesOrderWhere, 5) : '1 = 1';
        $txnNonDeliveredOrderPredicate = $hasCompanyFilter ? substr($txnNonDeliveredOrderWhere, 5) : '1 = 1';
        $txnCompanyConditionForExpenses = '1 = 1';
        $txnCompanyConditionForIncome = '1 = 1';
        if ($hasCompanyFilter) {
            $expOrClauses = [];
            $incOrClauses = [];
            foreach ($companyPageIds as $i => $cid) {
                $expOrClauses[] = '(t_co_exp.page_id = :pl_exp_page_' . $i . ' OR (
                    NULLIF(TRIM(t_co_exp.page_id), \'\') IS NULL
                    AND JSON_UNQUOTE(JSON_EXTRACT(t_co_exp.page_snapshot, \'$.id\')) = :pl_exp_snap_' . $i . '
                ))';
                $incOrClauses[] = '(t_co_inc.page_id = :pl_inc_page_' . $i . ' OR (
                    NULLIF(TRIM(t_co_inc.page_id), \'\') IS NULL
                    AND JSON_UNQUOTE(JSON_EXTRACT(t_co_inc.page_snapshot, \'$.id\')) = :pl_inc_snap_' . $i . '
                ))';
            }
            $txnCompanyConditionForExpenses = '(
                t.reference_id IS NULL
                OR NOT EXISTS (SELECT 1 FROM orders t_no_link WHERE t_no_link.id = t.reference_id)
                OR EXISTS (
                    SELECT 1 FROM orders t_co_exp
                    WHERE t_co_exp.id = t.reference_id AND t_co_exp.deleted_at IS NULL
                    AND (' . implode(' OR ', $expOrClauses) . ')
                )
            )';
            $txnCompanyConditionForIncome = '(
                t.reference_id IS NULL
                OR NOT EXISTS (SELECT 1 FROM orders t_no_link2 WHERE t_no_link2.id = t.reference_id)
                OR EXISTS (
                    SELECT 1 FROM orders t_co_inc
                    WHERE t_co_inc.id = t.reference_id AND t_co_inc.deleted_at IS NULL
                    AND (' . implode(' OR ', $incOrClauses) . ')
                )
            )';
        }

        $txnDateWhere = '';
        if (!empty($filters['fromDateTime'])) {
            $txnDateWhere .= ' AND t.date >= :pl_txn_from';
            $companyBindings[':pl_txn_from'] = $filters['fromDateTime'];
        }
        if (!empty($filters['toDateTime'])) {
            $txnDateWhere .= ' AND t.date <= :pl_txn_to';
            $companyBindings[':pl_txn_to'] = $filters['toDateTime'];
        }

        $billDateFrom = '';
        $billDateTo = '';
        $billBindings = [];
        if (!empty($filters['fromDate'])) {
            $billDateFrom = ' AND bill_date >= :pl_bill_from';
            $billBindings[':pl_bill_from'] = $filters['fromDate'];
        }
        if (!empty($filters['toDate'])) {
            $billDateTo = ' AND bill_date <= :pl_bill_to';
            $billBindings[':pl_bill_to'] = $filters['toDate'];
        }

        $metrics = $this->database->fetchOne(
            'SELECT
                COALESCE(SUM(CASE
                    WHEN t.type = \'Income\' AND t.reference_id IS NOT NULL AND ' . $txnSalesOrderPredicate . ' THEN t.amount
                    ELSE 0
                END), 0) AS salesFromTransactions,
                COALESCE(SUM(CASE
                    WHEN t.type = \'Expense\' AND t.category = \'expense_purchases\' THEN t.amount
                    ELSE 0
                END), 0) AS purchasesFromTransactions,
                COALESCE(SUM(CASE
                    WHEN t.type = \'Expense\' AND COALESCE(t.category, \'\') <> \'expense_purchases\' THEN t.amount
                    ELSE 0
                END), 0) AS otherExpenses,
                COALESCE(SUM(CASE
                    WHEN t.type = \'Income\' AND t.reference_id IS NOT NULL AND t.amount > 0
                      AND o.id IS NOT NULL AND o.status NOT IN (\'Completed\', \'Exchange delivered\')
                      AND ' . $txnNonDeliveredOrderPredicate . ' THEN t.amount
                    ELSE 0
                END), 0) AS nonDeliveredIncome
             FROM transactions t
             LEFT JOIN orders o ON o.id = t.reference_id AND o.deleted_at IS NULL
             WHERE t.deleted_at IS NULL' . $txnDateWhere,
            $companyBindings
        ) ?? [];

        $orderMetrics = $this->computeProfitLossOrderMetrics($filters, $companyPageIds);
        $billMetrics = $this->database->fetchOne(
            'SELECT COALESCE(SUM(CASE WHEN COALESCE(paid_amount, 0) > 0 THEN paid_amount ELSE 0 END), 0) AS totalPurchases
             FROM bills
             WHERE deleted_at IS NULL' . $billDateFrom . $billDateTo,
            $billBindings
        ) ?? [];

        $salesFromTransactions = (float) ($metrics['salesFromTransactions'] ?? 0);
        $purchasesFromTransactions = (float) ($metrics['purchasesFromTransactions'] ?? 0);
        $nonDeliveredIncome = (float) ($metrics['nonDeliveredIncome'] ?? 0);
        $grossSales = $salesFromTransactions > 0
            ? $salesFromTransactions
            : (float) $orderMetrics['grossSales'];
        $costOfPurchases = $purchasesFromTransactions > 0
            ? $purchasesFromTransactions
            : (float) ($billMetrics['totalPurchases'] ?? 0);
        $productsSold = (float) $orderMetrics['productsSold'];

        // --- Expense rows (separate query - needs GROUP BY) ---
        $expenseConditions = ['t.deleted_at IS NULL', "t.type = 'Expense'", "COALESCE(t.category, '') <> 'expense_purchases'"];
        $expenseBindings = [];
        $this->applyDashboardDateTimeBounds('t.date', $filters, $expenseConditions, $expenseBindings, 'profit_loss_expense');
        if ($hasCompanyFilter) {
            $expenseConditions[] = $txnCompanyConditionForExpenses;
            // Add expense-specific company bindings (separate from unified query bindings)
            foreach ($companyPageIds as $i => $cid) {
                $expenseBindings[':pl_exp_page_' . $i] = $cid;
                $expenseBindings[':pl_exp_snap_' . $i] = $cid;
            }
        }

        $expenseRows = $this->database->fetchAll(
            'SELECT
                COALESCE(NULLIF(c.name, \'\'), NULLIF(t.category, \'\'), \'Uncategorized\') AS categoryName,
                COALESCE(SUM(t.amount), 0) AS amount
             FROM transactions t
             LEFT JOIN categories c ON c.id = t.category
             WHERE ' . implode(' AND ', $expenseConditions) . '
             GROUP BY categoryName
             ORDER BY amount DESC',
            $expenseBindings
        );

        // --- Income rows (separate query - needs GROUP BY) ---
        $incomeConditions = ['t.deleted_at IS NULL', "t.type = 'Income'"];
        $incomeBindings = [];
        $this->applyDashboardDateTimeBounds('t.date', $filters, $incomeConditions, $incomeBindings, 'profit_loss_income');
        if ($hasCompanyFilter) {
            $incomeConditions[] = $txnCompanyConditionForIncome;
            // Add income-specific company bindings (separate from unified query bindings)
            foreach ($companyPageIds as $i => $cid) {
                $incomeBindings[':pl_inc_page_' . $i] = $cid;
                $incomeBindings[':pl_inc_snap_' . $i] = $cid;
            }
        }

        $incomeRows = $this->database->fetchAll(
            'SELECT
                COALESCE(NULLIF(c.name, \'\'), NULLIF(t.category, \'\'), \'Uncategorized\') AS categoryName,
                COALESCE(SUM(t.amount), 0) AS amount
             FROM transactions t
             LEFT JOIN categories c ON c.id = t.category
             WHERE ' . implode(' AND ', $incomeConditions) . '
             GROUP BY categoryName
             ORDER BY amount DESC',
            $incomeBindings
        );

        $grossProfit = $grossSales - $costOfPurchases;
        $expenses = array_map(
            static fn(array $row): array => [
                'categoryName' => (string) ($row['categoryName'] ?? 'Uncategorized'),
                'amount' => (float) ($row['amount'] ?? 0),
            ],
            $expenseRows
        );
        $totalOperatingExpenses = array_reduce(
            $expenses,
            static fn(float $carry, array $row): float => $carry + (float) ($row['amount'] ?? 0),
            0.0
        );

        $incomeCategories = array_map(
            static fn(array $row): array => [
                'categoryName' => (string) ($row['categoryName'] ?? 'Uncategorized'),
                'amount' => (float) ($row['amount'] ?? 0),
            ],
            $incomeRows
        );

        $result = [
            'companyPageIds' => $companyPageIds,
            'sharedCostsConsolidated' => $hasCompanyFilter,
            'orderCount' => (int) $orderMetrics['orderCount'],
            'productsSold' => $productsSold,
            'grossSales' => $grossSales,
            'costOfPurchases' => $costOfPurchases,
            'grossProfit' => $grossProfit,
            'incomeCategories' => $incomeCategories,
            'expenses' => $expenses,
            'totalOperatingExpenses' => $totalOperatingExpenses,
            'netProfit' => $grossProfit - $totalOperatingExpenses,
            'nonDeliveredIncome' => $nonDeliveredIncome,
        ];

        // --- Cache store ---
        $this->setProfitLossCache($cacheKey, $result);

        return $result;
    }

    public function fetchCompanywisePerformanceReport(array $params = []): array
    {
        $this->ensureReportsViewPermission();

        $normalizedParams = $this->normalizeProfitLossFilterParams($params);
        $companyPageIds = $normalizedParams['companyPageIds'] ?? [];
        if (!empty($companyPageIds)) {
            $validPages = [];
            foreach ($this->fetchCompanyPages() as $companyPage) {
                $validPages[(string) ($companyPage['id'] ?? '')] = true;
            }
            foreach ($companyPageIds as $cid) {
                if (!isset($validPages[$cid])) {
                    throw new RuntimeException('Select a valid company for the Companywise Performance report.');
                }
            }
        }

        $filters = $this->buildDashboardDateFilters($normalizedParams);
        $hasCompanyFilter = !empty($companyPageIds);

        $orderMetrics = $this->computeCompanywiseDeliveredOrderMetrics($filters, $companyPageIds);
        $deliveredOrders = (int) $orderMetrics['deliveredOrders'];
        $exchangeDeliveredOrders = (int) $orderMetrics['exchangeDeliveredOrders'];
        $productsSold = (float) $orderMetrics['productsSold'];
        $income = (float) $orderMetrics['income'];
        $cogs = (float) $orderMetrics['cogs'];

        // --- Income from other (non-delivered, non-exchange-delivered) orders ---
        $nonDelBindings = [];
        $nonDelCompanyWhere = $this->buildProfitLossCompanyFilter('o', 'cw_nd', $companyPageIds, $nonDelBindings);
        $nonDelDateCond = '';
        if (!empty($filters['fromDate'])) {
            $nonDelDateCond .= ' AND o.order_date >= :cw_nd_from';
            $nonDelBindings[':cw_nd_from'] = $filters['fromDate'];
        }
        if (!empty($filters['toDate'])) {
            $nonDelDateCond .= ' AND o.order_date <= :cw_nd_to';
            $nonDelBindings[':cw_nd_to'] = $filters['toDate'];
        }
        $nonDeliveredIncome = (float) ($this->database->fetchOne(
            'SELECT COALESCE(SUM(CASE WHEN COALESCE(o.paid_amount, 0) > 0 THEN o.paid_amount ELSE 0 END), 0) AS total
             FROM orders o
             WHERE o.deleted_at IS NULL AND o.status NOT IN (\'Completed\', \'Exchange delivered\')' . $nonDelDateCond . $nonDelCompanyWhere,
            $nonDelBindings
        )['total'] ?? 0);

        // --- Shipping costs for all orders created in the selected period ---
        $shippingCategory = $this->database->fetchOne(
            "SELECT id FROM categories WHERE name = 'Shipping Costs' AND type = 'Expense' LIMIT 1"
        );
        $shippingOrderConditions = ['shipping_order.deleted_at IS NULL'];
        $shippingOrderBindings = [];
        if (!empty($filters['fromDate'])) {
            $shippingOrderConditions[] = 'shipping_order.order_date >= :cw_ship_order_from';
            $shippingOrderBindings[':cw_ship_order_from'] = $filters['fromDate'];
        }
        if (!empty($filters['toDate'])) {
            $shippingOrderConditions[] = 'shipping_order.order_date <= :cw_ship_order_to';
            $shippingOrderBindings[':cw_ship_order_to'] = $filters['toDate'];
        }
        $shippingOrderCompanyWhere = $this->buildProfitLossCompanyFilter(
            'shipping_order',
            'cw_ship_order',
            $companyPageIds,
            $shippingOrderBindings
        );
        $shippingConditions = [
            't.deleted_at IS NULL',
            "t.type = 'Expense'",
            't.category = :cw_ship_category',
            'EXISTS (
                SELECT 1
                FROM orders shipping_order
                WHERE shipping_order.id = t.reference_id
                  AND ' . implode(' AND ', $shippingOrderConditions) . $shippingOrderCompanyWhere . '
            )',
        ];
        $shippingBindings = array_merge(
            [':cw_ship_category' => trim((string) ($shippingCategory['id'] ?? '')) ?: 'expense_shipping'],
            $shippingOrderBindings
        );
        $shippingCost = (float) ($this->database->fetchOne(
            'SELECT COALESCE(SUM(t.amount), 0) AS total FROM transactions t WHERE ' . implode(' AND ', $shippingConditions),
            $shippingBindings
        )['total'] ?? 0);

        $profit = $income - $shippingCost - $cogs;

        return [
            'deliveredOrders' => $deliveredOrders,
            'exchangeDeliveredOrders' => $exchangeDeliveredOrders,
            'productsSold' => $productsSold,
            'income' => $income,
            'nonDeliveredIncome' => $nonDeliveredIncome,
            'shippingCost' => $shippingCost,
            'cogs' => $cogs,
            'profit' => $profit,
        ];
    }

    private function computeCompanywiseDeliveredOrderMetrics(array $filters, array $companyPageIds): array
    {
        $orderConditions = ['o.deleted_at IS NULL', "o.status IN ('Completed', 'Exchange delivered')"];
        $bindings = [];
        $companyWhere = $this->buildProfitLossCompanyFilter('o', 'cw_metrics', $companyPageIds, $bindings);
        if (!empty($filters['fromDate'])) {
            $orderConditions[] = 'o.order_date >= :cw_metrics_from';
            $bindings[':cw_metrics_from'] = $filters['fromDate'];
        }
        if (!empty($filters['toDate'])) {
            $orderConditions[] = 'o.order_date <= :cw_metrics_to';
            $bindings[':cw_metrics_to'] = $filters['toDate'];
        }

        $metrics = [
            'deliveredOrders' => 0,
            'exchangeDeliveredOrders' => 0,
            'productsSold' => 0.0,
            'income' => 0.0,
            'cogs' => 0.0,
        ];
        $cogsItems = [];
        $productIds = [];
        $lastOrderId = '';
        do {
            $batchConditions = $orderConditions;
            $batchBindings = $bindings;
            if ($lastOrderId !== '') {
                $batchConditions[] = 'o.id > :cw_metrics_after_id';
                $batchBindings[':cw_metrics_after_id'] = $lastOrderId;
            }
            $rows = $this->database->fetchAll(
                'SELECT o.id, o.status, o.items, o.paid_amount
                 FROM orders o
                 WHERE ' . implode(' AND ', $batchConditions) . $companyWhere . '
                 ORDER BY o.id ASC
                 LIMIT 500',
                $batchBindings
            );
            foreach ($rows as $row) {
                $status = trim((string) ($row['status'] ?? ''));
                $items = $this->jsonDecodeList($row['items'] ?? null);
                $hasExchangeItems = false;
                foreach ($items as $item) {
                    if (!is_array($item)) {
                        continue;
                    }
                    $isReplacement = filter_var($item['isExchangeReplacement'] ?? false, FILTER_VALIDATE_BOOL);
                    $exchangedQuantity = (float) ($item['exchangedQty'] ?? 0);
                    if ($isReplacement || $exchangedQuantity > 0) {
                        $hasExchangeItems = true;
                    }
                }

                if ($status === 'Completed' && !$hasExchangeItems) {
                    $metrics['deliveredOrders']++;
                }
                if ($status === 'Exchange delivered' || ($status === 'Completed' && $hasExchangeItems)) {
                    $metrics['exchangeDeliveredOrders']++;
                }
                if ((float) ($row['paid_amount'] ?? 0) > 0) {
                    $metrics['income'] += (float) $row['paid_amount'];
                }

                foreach ($items as $item) {
                    if (!is_array($item)) {
                        continue;
                    }
                    $metrics['productsSold'] += (float) ($item['quantity'] ?? 0);
                    $isReplacement = filter_var($item['isExchangeReplacement'] ?? false, FILTER_VALIDATE_BOOL);
                    if ($isReplacement && $status !== 'Exchange delivered') {
                        continue;
                    }
                    $quantity = max(0.0, (float) ($item['quantity'] ?? 0));
                    if (!$isReplacement) {
                        $quantity = max(0.0, $quantity - (float) ($item['returnedQty'] ?? 0) - (float) ($item['exchangedQty'] ?? 0));
                    }
                    $productId = trim((string) ($item['productId'] ?? ''));
                    if ($quantity > 0 && $productId !== '') {
                        $productIds[$productId] = true;
                        $cogsItems[] = [$productId, $quantity];
                    }
                }
            }
            if (count($rows) < 500) {
                break;
            }
            $lastOrderId = (string) ($rows[count($rows) - 1]['id'] ?? '');
        } while ($lastOrderId !== '');

        $purchasePrices = [];
        $productIndex = 0;
        foreach (array_chunk(array_keys($productIds), 500) as $productIdChunk) {
            $placeholders = [];
            $productBindings = [];
            foreach ($productIdChunk as $productId) {
                $placeholder = ':cw_cogs_product_' . $productIndex++;
                $placeholders[] = $placeholder;
                $productBindings[$placeholder] = $productId;
            }
            foreach ($this->database->fetchAll(
                'SELECT id, purchase_price FROM products WHERE id IN (' . implode(', ', $placeholders) . ')',
                $productBindings
            ) as $product) {
                $purchasePrices[(string) ($product['id'] ?? '')] = max(0.0, (float) ($product['purchase_price'] ?? 0));
            }
        }

        foreach ($cogsItems as [$productId, $quantity]) {
            $metrics['cogs'] += ($purchasePrices[$productId] ?? 0.0) * $quantity;
        }
        $metrics['cogs'] = round($metrics['cogs'], 2);
        return $metrics;
    }

    private function buildProfitLossCacheKey(array $normalizedParams): string
    {
        $filterRange = $normalizedParams['filterRange'] ?? 'All Time';
        $customDates = $normalizedParams['customDates'] ?? [];
        $from = $customDates['from'] ?? '';
        $to = $customDates['to'] ?? '';
        $companyIds = $normalizedParams['companyPageIds'] ?? [];
        sort($companyIds);
        $raw = $filterRange . '|' . $from . '|' . $to . '|' . implode(',', $companyIds);
        return hash('sha256', $raw);
    }

    private function ensureProfitLossCacheTable(): void
    {
        if ($this->tableExists('profit_loss_cache')) {
            return;
        }
        $this->database->execute(
            'CREATE TABLE IF NOT EXISTS profit_loss_cache (
                cache_key VARCHAR(64) NOT NULL,
                report_data LONGTEXT NOT NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (cache_key),
                KEY idx_pl_cache_created (created_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );
    }

    private function getProfitLossCache(string $cacheKey): ?array
    {
        try {
            $this->ensureProfitLossCacheTable();
            $ttlMinutes = 5;
            $row = $this->database->fetchOne(
                'SELECT report_data FROM profit_loss_cache
                 WHERE cache_key = :key AND created_at >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL :ttl MINUTE)',
                [':key' => $cacheKey, ':ttl' => $ttlMinutes]
            );
            if ($row !== null) {
                $decoded = json_decode((string) ($row['report_data'] ?? ''), true);
                if (is_array($decoded)) {
                    return $decoded;
                }
            }
        } catch (\Throwable) {
            // Cache table may not exist yet; proceed without cache
        }
        return null;
    }

    private function setProfitLossCache(string $cacheKey, array $data): void
    {
        try {
            $this->ensureProfitLossCacheTable();
            $json = json_encode($data, JSON_THROW_ON_ERROR);
            $existing = $this->database->fetchOne(
                'SELECT cache_key FROM profit_loss_cache WHERE cache_key = :key',
                [':key' => $cacheKey]
            );
            if ($existing !== null) {
                $this->database->execute(
                    'UPDATE profit_loss_cache SET report_data = :data, created_at = UTC_TIMESTAMP() WHERE cache_key = :key',
                    [':data' => $json, ':key' => $cacheKey]
                );
            } else {
                $this->database->execute(
                    'INSERT INTO profit_loss_cache (cache_key, report_data, created_at) VALUES (:key, :data, UTC_TIMESTAMP())',
                    [':key' => $cacheKey, ':data' => $json]
                );
            }
            // Purge stale entries
            $this->database->execute(
                'DELETE FROM profit_loss_cache WHERE created_at < DATE_SUB(UTC_TIMESTAMP(), INTERVAL 30 MINUTE)'
            );
        } catch (\Throwable) {
            // Cache write failure is non-fatal
        }
    }

    public function invalidateProfitLossCache(): void
    {
        try {
            if ($this->tableExists('profit_loss_cache')) {
                $this->database->execute('DELETE FROM profit_loss_cache');
            }
        } catch (\Throwable) {
            // Non-fatal
        }
    }

    private function computeProfitLossOrderMetrics(array $filters, array $companyPageIds): array
    {
        $conditions = ['o.deleted_at IS NULL'];
        $bindings = [];
        $this->applyDashboardDateBounds('o.order_date', $filters, $conditions, $bindings, 'pl_orders');
        $companyWhere = $this->buildProfitLossCompanyFilter('o', 'pl_order_metrics', $companyPageIds, $bindings);
        $metrics = ['grossSales' => 0.0, 'orderCount' => 0, 'productsSold' => 0.0];
        $lastOrderId = '';

        do {
            $batchConditions = $conditions;
            $batchBindings = $bindings;
            if ($lastOrderId !== '') {
                $batchConditions[] = 'o.id > :pl_orders_after_id';
                $batchBindings[':pl_orders_after_id'] = $lastOrderId;
            }
            $rows = $this->database->fetchAll(
                'SELECT o.id, o.status, o.paid_amount, o.items
                 FROM orders o
                 WHERE ' . implode(' AND ', $batchConditions) . $companyWhere . '
                 ORDER BY o.id ASC
                 LIMIT 500',
                $batchBindings
            );

            foreach ($rows as $row) {
                if ((float) ($row['paid_amount'] ?? 0) > 0) {
                    $metrics['grossSales'] += (float) $row['paid_amount'];
                }
                if (!in_array((string) ($row['status'] ?? ''), ['Completed', 'Exchange delivered'], true)) {
                    continue;
                }

                $metrics['orderCount']++;
                foreach ($this->jsonDecodeList($row['items'] ?? null) as $item) {
                    if (is_array($item)) {
                        $metrics['productsSold'] += (float) ($item['quantity'] ?? 0);
                    }
                }
            }

            if (count($rows) < 500) {
                break;
            }
            $lastOrderId = (string) ($rows[count($rows) - 1]['id'] ?? '');
        } while ($lastOrderId !== '');

        return $metrics;
    }

    private function buildProfitLossCompanyFilter(string $tableAlias, string $prefix, array $companyPageIds, array &$bindings): string
    {
        if (empty($companyPageIds)) {
            return '';
        }
        $companyNamesById = [];
        foreach ($this->fetchCompanyPages() as $companyPage) {
            $pageId = trim((string) ($companyPage['id'] ?? ''));
            $pageName = trim((string) ($companyPage['name'] ?? ''));
            if ($pageId !== '' && $pageName !== '') {
                $companyNamesById[$pageId] = $pageName;
            }
        }
        $orClauses = [];
        foreach ($companyPageIds as $i => $cid) {
            $pageKey = ":{$prefix}_page_{$i}";
            $snapKey = ":{$prefix}_snap_{$i}";
            $companyMatch = "{$tableAlias}.page_id = {$pageKey} OR (
                NULLIF(TRIM({$tableAlias}.page_id), '') IS NULL
                AND JSON_UNQUOTE(JSON_EXTRACT({$tableAlias}.page_snapshot, '$.id')) = {$snapKey}
            )";
            $bindings[$pageKey] = $cid;
            $bindings[$snapKey] = $cid;
            $companyName = $companyNamesById[(string) $cid] ?? '';
            if ($companyName !== '') {
                $nameKey = ":{$prefix}_name_{$i}";
                $companyMatch .= " OR JSON_UNQUOTE(JSON_EXTRACT({$tableAlias}.page_snapshot, '$.name')) = {$nameKey}";
                $bindings[$nameKey] = $companyName;
            }
            $orClauses[] = "({$companyMatch})";
        }
        return ' AND (' . implode(' OR ', $orClauses) . ')';
    }

    public function fetchOrderReport(array $params = []): array
    {
        $this->ensureReportsViewPermission();

        $normalizedParams = $this->normalizeProfitLossFilterParams($params);
        $companyPageIds = $normalizedParams['companyPageIds'] ?? [];
        if (!empty($companyPageIds)) {
            $validPages = [];
            foreach ($this->fetchCompanyPages() as $companyPage) {
                $validPages[(string) ($companyPage['id'] ?? '')] = true;
            }
            foreach ($companyPageIds as $cid) {
                if (!isset($validPages[$cid])) {
                    throw new RuntimeException('Select a valid company for the Order report.');
                }
            }
        }

        $dateMode = trim((string) ($params['dateMode'] ?? 'created'));
        // Mirrors fetchOrdersPage: each status mode bounds a dedicated status
        // timestamp column (On Hold falls back to createdAt, like the list page).
        $statusDateColumnMap = [
            'created' => 'orderDate',
            'on_hold' => 'createdAt',
            'processing' => 'processedAt',
            'courier' => 'courierAssignedAt',
            'picked' => 'pickedAt',
            'completed' => 'completedAt',
            'partiallyDelivered' => 'partialDeliveredAt',
            'exchangeProcessing' => 'exchangeProcessingAt',
            'exchangePicked' => 'exchangePickedAt',
            'exchangeDelivered' => 'exchangeDeliveredAt',
            'exchangeReturned' => 'exchangeReturnedAt',
            'exchangeCancelled' => 'exchangeCancelledAt',
            'returned' => 'returnedAt',
            'cancelled' => 'cancelledAt',
        ];
        if (!isset($statusDateColumnMap[$dateMode])) {
            $dateMode = 'created';
        }
        $dateColumn = $statusDateColumnMap[$dateMode];

        $filters = $this->buildDashboardDateFilters($normalizedParams);
        $hasCompanyFilter = !empty($companyPageIds);

        $conditions = ['1 = 1'];
        $bindings = [];

        if ($dateMode === 'created') {
            $this->applyDashboardDateBounds('o.' . $dateColumn, $filters, $conditions, $bindings, 'order_rpt');
        } else {
            $this->applyDashboardDateTimeBounds('o.' . $dateColumn, $filters, $conditions, $bindings, 'order_rpt');
        }

        if ($hasCompanyFilter) {
            $orClauses = [];
            foreach ($companyPageIds as $i => $cid) {
                $orClauses[] = '(o.pageId = :order_rpt_page_' . $i . ' OR (
                    NULLIF(TRIM(o.pageId), \'\') IS NULL
                    AND JSON_UNQUOTE(JSON_EXTRACT(o.pageSnapshot, \'$.id\')) = :order_rpt_snap_' . $i . '
                ))';
                $bindings[':order_rpt_page_' . $i] = $cid;
                $bindings[':order_rpt_snap_' . $i] = $cid;
            }
            $conditions[] = '(' . implode(' OR ', $orClauses) . ')';
        }

        $orders = $this->database->fetchAll(
            'SELECT o.id, o.orderNumber, o.orderDate, o.status,
                    o.subtotal, o.discount, o.shipping, o.total, o.paidAmount,
                    o.history, o.createdAt,
                    o.customerName, o.customerPhone, o.customerAddress,
                    o.creatorName,
                    COALESCE(JSON_LENGTH(o.items), 0) AS itemCount
             FROM orders_with_customer_creator o
             WHERE ' . implode(' AND ', $conditions) . '
             ORDER BY o.orderDate DESC',
            $bindings
        );

        $orderIds = array_map(static fn(array $o) => (string) ($o['id'] ?? ''), $orders);
        $cogsMap = [];
        if (!empty($orderIds)) {
            $cogsPlaceholders = [];
            $cogsBindings = [];
            foreach ($orderIds as $i => $oid) {
                $cogsPlaceholders[] = ':cogs_oid_' . $i;
                $cogsBindings[':cogs_oid_' . $i] = $oid;
            }
            $cogsRows = $this->database->fetchAll(
                'SELECT order_id, COALESCE(SUM(amount), 0) AS cogsAmount
                 FROM order_cogs_expenses
                 WHERE order_id IN (' . implode(', ', $cogsPlaceholders) . ') AND status = \'recorded\'
                 GROUP BY order_id',
                $cogsBindings
            );
            foreach ($cogsRows as $cogsRow) {
                $cogsMap[(string) $cogsRow['order_id']] = (float) $cogsRow['cogsAmount'];
            }
        }

        $totalOrders = count($orders);
        $completedCount = 0;
        $returnedCount = 0;
        $cancelledCount = 0;
        $exchangeCount = 0;
        $processingCount = 0;
        $pickedCount = 0;
        $courierAssignedCount = 0;
        $onHoldCount = 0;
        $partialDeliveredCount = 0;
        $totalRevenue = 0.0;
        $totalPaid = 0.0;
        $totalCogs = 0.0;

        $enrichedOrders = [];
        foreach ($orders as $order) {
            $status = (string) ($order['status'] ?? '');
            $total = (float) ($order['total'] ?? 0);
            $paidAmount = (float) ($order['paidAmount'] ?? 0);
            $orderId = (string) ($order['id'] ?? '');
            $cogs = $cogsMap[$orderId] ?? 0.0;

            if ($status === 'Completed' || $status === 'Exchange delivered') {
                $completedCount++;
            } elseif ($status === 'Returned' || $status === 'Exchange returned') {
                $returnedCount++;
            } elseif ($status === 'Cancelled' || $status === 'Exchange cancelled') {
                $cancelledCount++;
            } elseif (in_array($status, ['Exchange processing', 'Exchange picked'], true)) {
                $exchangeCount++;
            }

            if ($status === 'Processing' || $status === 'Exchange processing') {
                $processingCount++;
            }
            if ($status === 'Picked' || $status === 'Exchange picked') {
                $pickedCount++;
            }
            if ($status === 'Courier assigned') {
                $courierAssignedCount++;
            }
            if ($status === 'Draft' || $status === 'On Hold') {
                $onHoldCount++;
            }
            if ($status === 'partially_delivered' || $status === 'pending_partial') {
                $partialDeliveredCount++;
            }

            $totalRevenue += $total;
            $totalPaid += $paidAmount;
            $totalCogs += $cogs;

            $enrichedOrders[] = [
                'id' => $orderId,
                'orderNumber' => (string) ($order['orderNumber'] ?? ''),
                'orderDate' => (string) ($order['orderDate'] ?? ''),
                'status' => $status,
                'customerName' => (string) ($order['customerName'] ?? 'Walk-in'),
                'customerPhone' => (string) ($order['customerPhone'] ?? ''),
                'creatorName' => (string) ($order['creatorName'] ?? ''),
                'itemCount' => (int) ($order['itemCount'] ?? 0),
                'subtotal' => $total,
                'discount' => (float) ($order['discount'] ?? 0),
                'shipping' => (float) ($order['shipping'] ?? 0),
                'total' => $total,
                'paidAmount' => $paidAmount,
                'dueAmount' => max(0, $total - $paidAmount),
                'cogs' => $cogs,
                'profit' => $total - $cogs,
                'createdAt' => (string) ($order['createdAt'] ?? ''),
                'updatedAt' => '',
            ];
        }

        return [
            'companyPageIds' => $companyPageIds,
            'dateMode' => $dateMode,
            'totalOrders' => $totalOrders,
            'completedCount' => $completedCount,
            'returnedCount' => $returnedCount,
            'cancelledCount' => $cancelledCount,
            'exchangeCount' => $exchangeCount,
            'processingCount' => $processingCount,
            'pickedCount' => $pickedCount,
            'courierAssignedCount' => $courierAssignedCount,
            'onHoldCount' => $onHoldCount,
            'partialDeliveredCount' => $partialDeliveredCount,
            'totalRevenue' => $totalRevenue,
            'totalPaid' => $totalPaid,
            'totalDue' => max(0, $totalRevenue - $totalPaid),
            'totalCogs' => $totalCogs,
            'totalProfit' => $totalRevenue - $totalCogs,
            'orders' => $enrichedOrders,
        ];
    }

    public function fetchProductQuantitySoldReport(array $params = []): array
    {
        $this->ensureReportsViewPermission();

        $filters = $this->buildDashboardDateFilters($params);
        $search = $this->normalizeReportSearchTerm((string) ($params['search'] ?? ''));
        $conditions = [
            'deleted_at IS NULL',
            'status = :product_quantity_completed_status',
        ];
        $bindings = [':product_quantity_completed_status' => 'Completed'];
        $this->applyDashboardDateBounds('order_date', $filters, $conditions, $bindings, 'product_quantity');

        $productMap = [];
        $lastOrderId = '';
        do {
            $batchConditions = $conditions;
            $batchBindings = $bindings;
            if ($lastOrderId !== '') {
                $batchConditions[] = 'id > :product_quantity_after_id';
                $batchBindings[':product_quantity_after_id'] = $lastOrderId;
            }
            $rows = $this->database->fetchAll(
                'SELECT o.id, o.items, o.discount
                 FROM orders o
                 WHERE ' . implode(' AND ', array_map(static fn(string $condition): string => 'o.' . $condition, $batchConditions)) . '
                 ORDER BY o.id ASC
                 LIMIT 500',
                $batchBindings
            );
            foreach ($rows as $row) {
                $orderDiscount = max(0.0, (float) ($row['discount'] ?? 0));
                $decodedItems = $this->jsonDecodeList($row['items'] ?? null);
                $subtotal = array_reduce($decodedItems, static fn(float $sum, $item): float =>
                    $sum + (is_array($item) ? (float) ($item['amount'] ?? 0) : 0.0), 0.0);
                $discountRatio = $subtotal > 0 ? min(1.0, $orderDiscount / $subtotal) : 0.0;
                foreach ($decodedItems as $item) {
                    if (!is_array($item)) continue;
                    $productName = trim((string) ($item['productName'] ?? '')) ?: 'Unnamed Product';
                    $key = trim((string) ($item['productId'] ?? '')) ?: $productName;
                    if (!isset($productMap[$key])) $productMap[$key] = ['productName' => $productName, 'quantity' => 0.0, 'revenue' => 0.0];
                    $productMap[$key]['quantity'] += (float) ($item['quantity'] ?? 0);
                    $productMap[$key]['revenue'] += (float) ($item['amount'] ?? 0) * (1.0 - $discountRatio);
                }
            }
            if (count($rows) < 500) {
                break;
            }
            $lastOrderId = (string) ($rows[count($rows) - 1]['id'] ?? '');
        } while ($lastOrderId !== '');
        $reportRows = array_values($productMap);
        usort($reportRows, static function (array $left, array $right): int {
            if ((float) $right['quantity'] !== (float) $left['quantity']) {
                return (float) $right['quantity'] <=> (float) $left['quantity'];
            }

            if ((float) $right['revenue'] !== (float) $left['revenue']) {
                return (float) $right['revenue'] <=> (float) $left['revenue'];
            }

            return strcmp((string) ($left['productName'] ?? ''), (string) ($right['productName'] ?? ''));
        });

        if ($search !== '') {
            $reportRows = array_values(array_filter(
                $reportRows,
                fn(array $row): bool => str_contains(
                    $this->normalizeReportSearchTerm((string) ($row['productName'] ?? '')),
                    $search
                )
            ));
        }

        $mappedRows = array_map(
            static fn(array $row): array => [
                'productName' => (string) ($row['productName'] ?? 'Unnamed Product'),
                'quantity' => (float) ($row['quantity'] ?? 0),
                'revenue' => (float) ($row['revenue'] ?? 0),
            ],
            $reportRows
        );

        return [
            'rows' => $mappedRows,
            'totalQty' => array_reduce(
                $mappedRows,
                static fn(float $carry, array $row): float => $carry + (float) ($row['quantity'] ?? 0),
                0.0
            ),
        ];
    }

    public function fetchCustomerSalesReport(array $params = []): array
    {
        $this->ensureReportsViewPermission();

        $filters = $this->buildDashboardDateFilters($params);
        $search = $this->normalizeReportSearchTerm((string) ($params['search'] ?? ''));
        $conditions = [
            'o.deleted_at IS NULL',
            'o.status = :customer_sales_completed_status',
        ];
        $bindings = [':customer_sales_completed_status' => 'Completed'];
        $this->applyDashboardDateBounds('o.order_date', $filters, $conditions, $bindings, 'customer_sales');

        $customerMap = [];
        $lastOrderId = '';
        do {
            $batchConditions = $conditions;
            $batchBindings = $bindings;
            if ($lastOrderId !== '') {
                $batchConditions[] = 'o.id > :customer_sales_after_id';
                $batchBindings[':customer_sales_after_id'] = $lastOrderId;
            }
            $rows = $this->database->fetchAll(
                'SELECT o.id, o.customer_id AS customerId, COALESCE(NULLIF(c.name, \'\'), \'Unknown Customer\') AS customerName, o.total, o.items
                 FROM orders o LEFT JOIN customers c ON c.id = o.customer_id
                 WHERE ' . implode(' AND ', $batchConditions) . '
                 ORDER BY o.id ASC
                 LIMIT 500',
                $batchBindings
            );
            foreach ($rows as $row) {
                $customerId = trim((string) ($row['customerId'] ?? ''));
                $customerName = trim((string) ($row['customerName'] ?? '')) ?: 'Unknown Customer';
                $key = $customerId !== '' ? $customerId : $customerName;
                if (!isset($customerMap[$key])) $customerMap[$key] = ['name' => $customerName, 'orders' => 0, 'quantity' => 0.0, 'amount' => 0.0];
                $customerMap[$key]['orders']++;
                $customerMap[$key]['amount'] += (float) ($row['total'] ?? 0);
                foreach ($this->jsonDecodeList($row['items'] ?? null) as $item) {
                    if (is_array($item)) $customerMap[$key]['quantity'] += (float) ($item['quantity'] ?? 0);
                }
            }
            if (count($rows) < 500) {
                break;
            }
            $lastOrderId = (string) ($rows[count($rows) - 1]['id'] ?? '');
        } while ($lastOrderId !== '');
        $reportRows = array_values($customerMap);
        usort($reportRows, static function (array $left, array $right): int {
            if ((float) $right['amount'] !== (float) $left['amount']) {
                return (float) $right['amount'] <=> (float) $left['amount'];
            }

            if ((int) $right['orders'] !== (int) $left['orders']) {
                return (int) $right['orders'] <=> (int) $left['orders'];
            }

            return strcmp((string) ($left['name'] ?? ''), (string) ($right['name'] ?? ''));
        });

        if ($search !== '') {
            $reportRows = array_values(array_filter(
                $reportRows,
                fn(array $row): bool => str_contains(
                    $this->normalizeReportSearchTerm((string) ($row['name'] ?? '')),
                    $search
                )
            ));
        }

        $mappedRows = array_map(
            static fn(array $row): array => [
                'name' => (string) ($row['name'] ?? 'Unknown Customer'),
                'orders' => (int) ($row['orders'] ?? 0),
                'quantity' => (float) ($row['quantity'] ?? 0),
                'amount' => (float) ($row['amount'] ?? 0),
            ],
            $reportRows
        );

        return [
            'rows' => $mappedRows,
            'totalAmount' => array_reduce(
                $mappedRows,
                static fn(float $carry, array $row): float => $carry + (float) ($row['amount'] ?? 0),
                0.0
            ),
            'totalOrders' => array_reduce(
                $mappedRows,
                static fn(int $carry, array $row): int => $carry + (int) ($row['orders'] ?? 0),
                0
            ),
            'totalQuantity' => array_reduce(
                $mappedRows,
                static fn(float $carry, array $row): float => $carry + (float) ($row['quantity'] ?? 0),
                0.0
            ),
        ];
    }

    public function getNextOrderNumber(array $params = []): string
    {
        return $this->nextOrderNumberPreview();
    }

    public function getNextBillNumber(array $params = []): string
    {
        return $this->nextBillNumberPreview();
    }

    public function createOrder(array $params): array
    {
        $actor = $this->currentUser();
        if (!$this->currentUserHasPermission('orders.create')) {
            throw new RuntimeException('You do not have permission to create orders.');
        }
        $id = $this->stringId($params['id'] ?? null);

        return $this->database->transaction(function () use ($actor, $id, $params): array {
            $allocation = $this->allocateOrderNumber();
            $orderDate = $this->normalizeDateOnly((string) ($params['orderDate'] ?? '')) ?: gmdate('Y-m-d');
            $status = $this->canonicalOrderStatus(
                (string) ($params['status'] ?? 'Draft'),
                $this->jsonDecodeAssoc($params['history'] ?? [])
            );
            $items = is_array($params['items'] ?? null) ? $params['items'] : [];
            $this->validateDocumentAmounts($params, $items, 'Order');
            $items = $this->canonicalizeOrderItemProductSnapshots($items, 'Order');
            $collageUrls = array_values(array_filter(array_map(
                fn($url): ?string => is_string($url) ? $this->normalizeUploadedFileValue($url, 'order-collages') : null,
                is_array($params['collageUrls'] ?? null) ? $params['collageUrls'] : []
            )));
            if ($this->isSofaCoverBusinessMode() && $collageUrls === []) {
                throw new RuntimeException('Upload at least one order collage before creating a Sofa Cover order.');
            }
            $pageSelection = $this->resolveOrderPageSelection($params);
            $stockUpdates = $this->applyOrderStockTransition('', $status, [], $items);
            $now = $this->database->nowUtc();

            $initialStatusColumnMap = [
                'Processing' => 'processed_at',
                'Courier assigned' => 'courier_assigned_at',
                'Picked' => 'picked_at',
                'Completed' => 'completed_at',
                'Returned' => 'returned_at',
                'Cancelled' => 'cancelled_at',
            ];
            $initialStatusColumn = $initialStatusColumnMap[$status] ?? null;

            $this->database->execute(
                'INSERT INTO orders (
                    id, order_number, order_seq, order_date, customer_id, page_id, created_by, status, status_changed_at, items,
                    subtotal, discount, shipping, total, paid_amount, notes, history, page_snapshot, collage_urls,
                    carrybee_consignment_id, steadfast_consignment_id, steadfast_invoice, steadfast_tracking_link, paperfly_tracking_number, pathao_consignment_id, source_ad,
                    processed_at, courier_assigned_at, picked_at, completed_at, returned_at, cancelled_at,
                    created_at, updated_at
                ) VALUES (
                    :id, :order_number, :order_seq, :order_date, :customer_id, :page_id, :created_by, :status, :status_changed_at, :items,
                    :subtotal, :discount, :shipping, :total, :paid_amount, :notes, :history, :page_snapshot, :collage_urls,
                    :carrybee_consignment_id, :steadfast_consignment_id, :steadfast_invoice, :steadfast_tracking_link, :paperfly_tracking_number, :pathao_consignment_id, :source_ad,
                    :processed_at, :courier_assigned_at, :picked_at, :completed_at, :returned_at, :cancelled_at,
                    :created_at, :updated_at
                )',
                [
                    ':id' => $id,
                    ':order_number' => $allocation['orderNumber'],
                    ':order_seq' => $allocation['next'],
                    ':order_date' => $orderDate,
                    ':customer_id' => trim((string) ($params['customerId'] ?? '')),
                    ':page_id' => $pageSelection['pageId'],
                    ':created_by' => (string) $actor['id'],
                    ':status' => $status,
                    ':status_changed_at' => $now,
                    ':items' => $this->jsonEncode($items),
                    ':subtotal' => $this->formatMoney($params['subtotal'] ?? 0),
                    ':discount' => $this->formatMoney($params['discount'] ?? 0),
                    ':shipping' => $this->formatMoney($params['shipping'] ?? 0),
                    ':total' => $this->formatMoney($params['total'] ?? 0),
                    ':paid_amount' => $this->formatMoney($params['paidAmount'] ?? 0),
                    ':notes' => $this->nullableString($params['notes'] ?? null),
                    ':history' => $this->jsonEncode($params['history'] ?? []),
                    ':page_snapshot' => $this->jsonEncode($pageSelection['pageSnapshot']),
                    ':collage_urls' => $this->jsonEncode($collageUrls),
                    ':carrybee_consignment_id' => $this->nullableString($params['carrybeeConsignmentId'] ?? $params['carrybee_consignment_id'] ?? null),
                    ':steadfast_consignment_id' => $this->nullableString($params['steadfastConsignmentId'] ?? $params['steadfast_consignment_id'] ?? null),
                    ':steadfast_invoice' => $this->nullableString($params['steadfastInvoice'] ?? $params['steadfast_invoice'] ?? null),
                    ':steadfast_tracking_link' => $this->normalizeSteadfastTrackingLink($params['steadfastTrackingLink'] ?? $params['steadfast_tracking_link'] ?? null),
                    ':paperfly_tracking_number' => $this->nullableString($params['paperflyTrackingNumber'] ?? $params['paperfly_tracking_number'] ?? null),
                    ':pathao_consignment_id' => $this->nullableString($params['pathaoConsignmentId'] ?? $params['pathao_consignment_id'] ?? null),
                    ':source_ad' => $this->nullableString($params['sourceAd'] ?? $params['source_ad'] ?? null),
                    ':processed_at' => $initialStatusColumn === 'processed_at' ? $now : null,
                    ':courier_assigned_at' => $initialStatusColumn === 'courier_assigned_at' ? $now : null,
                    ':picked_at' => $initialStatusColumn === 'picked_at' ? $now : null,
                    ':completed_at' => $initialStatusColumn === 'completed_at' ? $now : null,
                    ':returned_at' => $initialStatusColumn === 'returned_at' ? $now : null,
                    ':cancelled_at' => $initialStatusColumn === 'cancelled_at' ? $now : null,
                    ':created_at' => $now,
                    ':updated_at' => $now,
                ]
            );

            $this->applyResolvedProductStockUpdates($stockUpdates);
            $this->syncCustomerOrderSummaries([trim((string) ($params['customerId'] ?? ''))]);
            $this->syncWalletCreditForOrder([
                'id' => $id,
                'createdBy' => (string) $actor['id'],
                'status' => $status,
                'orderNumber' => $allocation['orderNumber'],
                'orderDate' => $orderDate,
                'createdAt' => $this->toIso($now),
            ]);

            if (in_array($status, ['Completed', 'Exchange delivered'], true)) {
                $freshForCogs = $this->database->fetchOne('SELECT * FROM orders WHERE id = :id LIMIT 1 FOR UPDATE', [':id' => $id]);
                if ($freshForCogs !== null) $this->syncOrderPurchasePriceCogs($actor, $freshForCogs);
            }

            $row = $this->fetchOrderRowById($id);
            if ($row === null) {
                throw new RuntimeException('Created order could not be loaded.');
            }

            $this->invalidateProfitLossCache();

            return $this->mapOrder($row);
        });
    }

    /**
     * Payment methods accepted at the point of sale. POS tenders are
     * restricted to this whitelist so registered methods that need invoicing
     * or gateway handling never appear at the register.
     */
    private const POS_LEGAL_TENDER = ['cash', 'bank_transfer', 'bkash', 'nagad', 'rocket', 'upay'];

    private function ensureWalkinCustomer(): void
    {
        $row = $this->database->fetchOne(
            'SELECT id FROM customers WHERE id = :id LIMIT 1',
            [':id' => 'walkin-customer']
        );
        if ($row === null) {
            $now = $this->database->nowUtc();
            $this->database->execute(
                'INSERT INTO customers (id, name, phone, is_walkin, created_at, updated_at)
                 VALUES (:id, :name, :phone, 1, :created_at, :updated_at)',
                [':id' => 'walkin-customer', ':name' => 'Walk-in Customer', ':phone' => '', ':created_at' => $now, ':updated_at' => $now]
            );
        }
    }

    /**
     * @return array<int, array{id: string, name: string, label: string}>
     */
    private function posPaymentMethods(): array
    {
        $whitelist = array_values(self::POS_LEGAL_TENDER);
        $placeholders = implode(', ', array_fill(0, count($whitelist), '?'));
        $rows = $this->database->fetchAll(
            'SELECT id, name FROM payment_methods
             WHERE is_active = 1 AND id IN (' . $placeholders . ')',
            [...$whitelist]
        );
        $byId = $this->keyBy($rows, 'id');

        $methods = [];
        foreach ($whitelist as $id) {
            $name = trim((string) ($byId[$id]['name'] ?? ''));
            if ($name === '') {
                continue;
            }
            $methods[] = ['id' => $id, 'name' => $name, 'label' => $name];
        }
        if ($methods === []) {
            $methods[] = ['id' => 'cash', 'name' => 'Cash', 'label' => 'Cash'];
        }
        return $methods;
    }

    public function fetchPosInit(array $params = []): array
    {
        $this->ensureWalkinCustomer();

        return [
            'paymentMethods' => $this->posPaymentMethods(),
            'walkinCustomerId' => 'walkin-customer',
            'legalTender' => array_values(self::POS_LEGAL_TENDER),
        ];
    }

    /**
     * Point-of-sale quick sale. Creates an order against the shared walk-in
     * customer (or an explicitly chosen customer), captures VAT separately,
     * and records each accepted tender as an Income transaction against the
     * default income account. Tenders must cover the exact total unless the
     * sale is explicitly held for later completion.
     */
    public function createPosOrder(array $params): array
    {
        $actor = $this->currentUser();
        if (!$this->currentUserHasPermission('orders.create')) {
            throw new RuntimeException('You do not have permission to create orders.');
        }
        $id = $this->stringId($params['id'] ?? null);

        return $this->database->transaction(function () use ($actor, $id, $params): array {
            $this->ensureWalkinCustomer();

            $rawItems = is_array($params['items'] ?? null) ? $params['items'] : [];
            $items = [];
            foreach ($rawItems as $rawItem) {
                if (!is_array($rawItem)) {
                    throw new RuntimeException('Invalid sale item.');
                }
                $productId = trim((string) ($rawItem['productId'] ?? ''));
                $productName = trim((string) ($rawItem['productName'] ?? $rawItem['name'] ?? ''));
                $quantity = (float) ($rawItem['quantity'] ?? 0);
                $rate = round((float) ($rawItem['rate'] ?? 0), 2);
                if (!is_finite($quantity) || $quantity <= 0) {
                    throw new RuntimeException('Every sale item needs a positive quantity.');
                }
                if (!is_finite($rate) || $rate <= 0) {
                    throw new RuntimeException('Every sale item needs a positive rate.');
                }
                $amount = round($rate * $quantity, 2);
                if (isset($rawItem['amount']) && abs(round((float) $rawItem['amount'], 2) - $amount) > 0.01) {
                    throw new RuntimeException('Sale item amount does not match rate × quantity.');
                }
                $items[] = [
                    'productId' => $productId,
                    'productName' => $productName,
                    'rate' => $rate,
                    'quantity' => $quantity,
                    'amount' => $amount,
                ];
            }
            if ($items === []) {
                throw new RuntimeException('Add at least one item to the sale.');
            }

            $items = $this->canonicalizeOrderItemProductSnapshots($items, 'Sale');
            foreach ($items as $item) {
                if (trim((string) ($item['productName'] ?? '')) === '') {
                    throw new RuntimeException('Every sale item needs a product name.');
                }
            }

            $subtotal = round(array_sum(array_map(static fn(array $item): float => (float) ($item['amount'] ?? 0), $items)), 2);
            $discount = round((float) ($params['discount'] ?? 0), 2);
            if ($discount < 0 || $discount > $subtotal) {
                throw new RuntimeException('Discount must be between zero and the sale subtotal.');
            }
            $vatRate = round((float) ($params['vatRate'] ?? 0), 2);
            if ($vatRate < 0 || $vatRate > 100) {
                throw new RuntimeException('VAT rate must be between 0 and 100.');
            }
            $vatAmount = round(($subtotal - $discount) * $vatRate / 100, 2);
            $total = round($subtotal - $discount + $vatAmount, 2);

            $hold = !empty($params['hold']);
            $tenderRows = [];
            $tendered = 0.0;
            if (!$hold) {
                $legalTenderByName = [];
                foreach ($this->posPaymentMethods() as $method) {
                    $legalTenderByName[$method['id']] = $method['name'];
                }
                $tenders = is_array($params['tenders'] ?? null) ? $params['tenders'] : [];
                foreach ($tenders as $tender) {
                    if (!is_array($tender)) {
                        throw new RuntimeException('Invalid tender.');
                    }
                    $method = trim((string) ($tender['method'] ?? $tender['methodId'] ?? ''));
                    $amount = round((float) ($tender['amount'] ?? 0), 2);
                    if ($method === '' || !isset($legalTenderByName[$method])) {
                        throw new RuntimeException('The selected payment method is not accepted at the point of sale.');
                    }
                    if (!is_finite($amount) || $amount <= 0) {
                        throw new RuntimeException('Tender amounts must be greater than zero.');
                    }
                    $tendered += $amount;
                    $tenderRows[] = ['method' => $method, 'methodName' => $legalTenderByName[$method], 'amount' => $amount];
                }

                if ($tendered + 0.005 < $total) {
                    throw new RuntimeException(
                        'The sale is not fully paid: ' . number_format($tendered, 2, '.', '') . ' of '
                        . number_format($total, 2, '.', '') . ' received.'
                    );
                }
            }

            $status = $hold ? 'Draft' : 'Completed';
            $paidAmount = $hold ? 0.0 : $total;
            $changeAmount = $tendered > $total ? round($tendered - $total, 2) : 0.0;

            $productIds = array_values(array_unique(array_filter(
                array_map(static fn(array $item): string => trim((string) ($item['productId'] ?? '')), $items),
                static fn(string $productId): bool => $productId !== ''
            )));
            if ($status === 'Completed' && $productIds !== []) {
                [$productPlaceholders, $productBindings] = $this->inClause($productIds, 'pos');
                $stockRows = $this->database->fetchAll(
                    'SELECT id, name, stock FROM products WHERE deleted_at IS NULL AND id IN ('
                    . implode(', ', $productPlaceholders) . ')',
                    $productBindings
                );
                $stockByProduct = $this->keyBy($stockRows, 'id');
                foreach ($items as $item) {
                    $productId = trim((string) ($item['productId'] ?? ''));
                    if ($productId === '') {
                        continue;
                    }
                    $product = $stockByProduct[$productId] ?? null;
                    $available = $product === null ? 0 : (int) ($product['stock'] ?? 0);
                    $quantity = (float) ($item['quantity'] ?? 0);
                    if ($product === null || $quantity > $available) {
                        $productName = trim((string) ($item['productName'] ?? $productId));
                        throw new RuntimeException(
                            'Not enough stock for ' . $productName . ': ' . $available . ' left.'
                        );
                    }
                }
            }

            $allocation = $this->allocateOrderNumber();
            $orderDate = $this->normalizeDateOnly((string) ($params['orderDate'] ?? '')) ?: gmdate('Y-m-d');
            $pageSelection = $this->resolveOrderPageSelection($params);
            $stockUpdates = $this->applyOrderStockTransition('', $status, [], $items);
            $customerId = trim((string) ($params['customerId'] ?? '')) ?: 'walkin-customer';
            $notes = $this->nullableString($params['notes'] ?? null);
            $now = $this->database->nowUtc();

            $history = ['created' => $this->toIso($now)];
            if (!$hold) {
                $paymentLines = [];
                foreach ($tenderRows as $tender) {
                    $paymentLines[] = sprintf(
                        'Payment of %s received by %s via %s on %s',
                        number_format($tender['amount'], 2, '.', ''),
                        trim((string) ($actor['name'] ?? 'Unknown user')),
                        $tender['methodName'],
                        $this->toIso($this->database->nowUtc())
                    );
                }
                $history['payment'] = implode("\n", $paymentLines);
            }

            $this->database->execute(
                'INSERT INTO orders (
                    id, order_number, order_seq, order_date, customer_id, page_id, created_by, status, status_changed_at, items,
                    subtotal, discount, vat_rate, vat_amount, is_pos, shipping, total, paid_amount, notes, history, page_snapshot,
                    payment_received_at,
                    processed_at, courier_assigned_at, picked_at, completed_at, returned_at, cancelled_at,
                    created_at, updated_at
                ) VALUES (
                    :id, :order_number, :order_seq, :order_date, :customer_id, :page_id, :created_by, :status, :status_changed_at, :items,
                    :subtotal, :discount, :vat_rate, :vat_amount, :is_pos, :shipping, :total, :paid_amount, :notes, :history, :page_snapshot,
                    :payment_received_at,
                    :processed_at, :courier_assigned_at, :picked_at, :completed_at, :returned_at, :cancelled_at,
                    :created_at, :updated_at
                )',
                [
                    ':id' => $id,
                    ':order_number' => $allocation['orderNumber'],
                    ':order_seq' => $allocation['next'],
                    ':order_date' => $orderDate,
                    ':customer_id' => $customerId,
                    ':page_id' => $pageSelection['pageId'],
                    ':created_by' => (string) $actor['id'],
                    ':status' => $status,
                    ':status_changed_at' => $now,
                    ':items' => $this->jsonEncode($items),
                    ':subtotal' => $this->formatMoney($subtotal),
                    ':discount' => $this->formatMoney($discount),
                    ':vat_rate' => $this->formatMoney($vatRate),
                    ':vat_amount' => $this->formatMoney($vatAmount),
                    ':is_pos' => 1,
                    ':shipping' => $this->formatMoney(0),
                    ':total' => $this->formatMoney($total),
                    ':paid_amount' => $this->formatMoney($paidAmount),
                    ':notes' => $notes,
                    ':history' => $this->jsonEncode($history),
                    ':page_snapshot' => $this->jsonEncode($pageSelection['pageSnapshot']),
                    ':payment_received_at' => $status === 'Completed' ? $now : null,
                    ':processed_at' => null,
                    ':courier_assigned_at' => null,
                    ':picked_at' => null,
                    ':completed_at' => $status === 'Completed' ? $now : null,
                    ':returned_at' => null,
                    ':cancelled_at' => null,
                    ':created_at' => $now,
                    ':updated_at' => $now,
                ]
            );

            $this->applyResolvedProductStockUpdates($stockUpdates);
            $this->syncCustomerOrderSummaries([$customerId]);
            $this->syncWalletCreditForOrder([
                'id' => $id,
                'createdBy' => (string) $actor['id'],
                'status' => $status,
                'orderNumber' => $allocation['orderNumber'],
                'orderDate' => $orderDate,
                'createdAt' => $this->toIso($now),
            ]);

            if ($status === 'Completed') {
                $freshForCogs = $this->database->fetchOne('SELECT * FROM orders WHERE id = :id LIMIT 1 FOR UPDATE', [':id' => $id]);
                if ($freshForCogs !== null) {
                    $this->syncOrderPurchasePriceCogs($actor, $freshForCogs);
                }

                $defaults = $this->database->fetchOne(
                    'SELECT default_account_id, income_category_id FROM system_defaults LIMIT 1'
                ) ?? [];
                $accountId = trim((string) ($params['accountId'] ?? ''))
                    ?: trim((string) ($defaults['default_account_id'] ?? ''));
                if ($accountId === '') {
                    $fallbackAccount = $this->database->fetchOne(
                        'SELECT id FROM accounts ORDER BY created_at ASC, id ASC LIMIT 1'
                    );
                    $accountId = $fallbackAccount === null ? '' : (string) $fallbackAccount['id'];
                }
                if ($accountId === '') {
                    throw new RuntimeException('No income account is set. Set a default account in Settings to accept point-of-sale payments.');
                }
                $categoryId = trim((string) ($defaults['income_category_id'] ?? '')) ?: 'income_sales';

                $remainingToBook = $total;
                foreach ($tenderRows as $tender) {
                    $booking = round(min($tender['amount'], $remainingToBook), 2);
                    if ($booking <= 0) {
                        continue;
                    }
                    $this->createTransactionRecord([
                        'date' => $now,
                        'type' => 'Income',
                        'category' => $categoryId,
                        'accountId' => $accountId,
                        'amount' => $booking,
                        'description' => 'Payment for Order #' . $allocation['orderNumber'],
                        'referenceId' => $id,
                        'contactId' => $customerId,
                        'paymentMethod' => $tender['methodName'],
                        'history' => [],
                    ], (string) $actor['id'], $actor);
                    $remainingToBook = round($remainingToBook - $booking, 2);
                }
            }

            $row = $this->fetchOrderRowById($id);
            if ($row === null) {
                throw new RuntimeException('Created order could not be loaded.');
            }

            $order = $this->mapOrder($row);
            $order['vatRate'] = $vatRate;
            $order['vatAmount'] = $vatAmount;
            $order['tenders'] = $tenderRows;
            $order['change'] = $changeAmount;
            return $order;
        });
    }

    /** Pending Draft / On Hold POS sales against the walk-in customer, newest first. */
    public function fetchPosPendingSales(array $params = []): array
    {
        $rows = $this->database->fetchAll(
            'SELECT o.*, c.name AS customer_name, c.phone AS customer_phone, c.address AS customer_address,
                    CASE WHEN u.id = \'woocommerce-system\' THEN COALESCE(
                        (SELECT CONCAT(\'WooCommerce (\', wcs.store_name, \')\')
                         FROM woocommerce_order_links wcl
                         JOIN woocommerce_stores wcs ON wcs.id = wcl.store_id
                         WHERE wcl.order_id = o.id
                           AND TRIM(COALESCE(wcs.store_name, \'\')) <> \'\'
                         ORDER BY wcl.created_at ASC
                         LIMIT 1),
                        u.name
                    ) ELSE u.name END AS creator_name
             FROM orders o
             LEFT JOIN customers c ON c.id = o.customer_id
             LEFT JOIN users u ON u.id = o.created_by
             WHERE o.deleted_at IS NULL
               AND o.customer_id = :customer_id
               AND o.status IN (\'Draft\', \'On Hold\')
             ORDER BY o.created_at DESC
             LIMIT 50',
            [':customer_id' => 'walkin-customer']
        );
        return array_values(array_map(fn(array $row): array => $this->mapOrder($row), $rows));
    }

    /** Cancel a pending POS sale so it can be rebuilt or abandoned. */
    public function cancelPosPendingSale(array $params): ?array
    {
        $actor = $this->currentUser();
        $id = trim((string) ($params['id'] ?? ''));
        $extraHistory = is_array($params['history'] ?? null) ? $params['history'] : null;

        return $this->database->transaction(function () use ($actor, $id, $extraHistory): ?array {
            $row = $this->database->fetchOne(
                'SELECT * FROM orders WHERE id = :id AND deleted_at IS NULL LIMIT 1 FOR UPDATE',
                [':id' => $id]
            );
            if ($row === null) {
                throw new RuntimeException('Order not found.');
            }
            if (trim((string) ($row['customer_id'] ?? '')) !== 'walkin-customer'
                || !in_array(trim((string) ($row['status'] ?? '')), ['Draft', 'On Hold'], true)) {
                throw new RuntimeException('Only pending point-of-sale orders can be cancelled here.');
            }

            $nextHistory = $this->jsonDecodeAssoc($row['history'] ?? []);
            if (is_array($extraHistory)) {
                $nextHistory = array_merge($nextHistory, $extraHistory);
            }
            if (trim((string) ($nextHistory['cancelled'] ?? '')) === '') {
                $nextHistory['cancelled'] = 'POS sale cancelled by '
                    . trim((string) ($actor['name'] ?? 'Unknown user'))
                    . ' on ' . $this->toIso($this->database->nowUtc());
            }

            return $this->updateOrder(['id' => $id, 'updates' => ['status' => 'Cancelled', 'history' => $nextHistory]]);
        });
    }

    private function posDraftId(string $userId): string
    {
        return 'pos-draft-' . md5($userId);
    }

    /** Persist (or overwrite) the current user's unfinished POS cart. */
    public function savePosDraft(array $params): array
    {
        $actor = $this->currentUser();
        $userId = (string) ($actor['id'] ?? '');
        $looseItems = is_array($params['items'] ?? null) ? $params['items'] : [];
        $items = [];
        foreach ($looseItems as $rawItem) {
            if (!is_array($rawItem)) {
                continue;
            }
            $quantity = (float) ($rawItem['quantity'] ?? 0);
            $rate = (float) ($rawItem['rate'] ?? 0);
            if (!is_finite($quantity) || $quantity <= 0 || !is_finite($rate) || $rate < 0) {
                continue;
            }
            $items[] = [
                'productId' => trim((string) ($rawItem['productId'] ?? '')),
                'productName' => trim((string) ($rawItem['productName'] ?? '')),
                'originalRate' => round((float) ($rawItem['originalRate'] ?? $rate), 2),
                'rate' => round($rate, 2),
                'quantity' => round($quantity, 2),
            ];
        }
        $data = [
            'customerId' => trim((string) ($params['customerId'] ?? '')),
            'items' => $items,
            'vatRate' => round((float) ($params['vatRate'] ?? 0), 2),
            'discountMode' => ($params['discountMode'] ?? null) === 'percent' ? 'percent' : 'fixed',
            'discountValue' => round((float) ($params['discountValue'] ?? 0), 2),
            'note' => $this->nullableString($params['note'] ?? null),
            'allocations' => is_array($params['allocations'] ?? null) ? $params['allocations'] : [],
            'received' => round((float) ($params['received'] ?? 0), 2),
        ];
        $this->database->execute(
            'INSERT INTO pos_drafts (id, user_id, items, data, updated_at)
             VALUES (:id, :user_id, :items, :data, :updated_at)
             ON DUPLICATE KEY UPDATE
               items = VALUES(items),
               data = VALUES(data),
               updated_at = VALUES(updated_at)',
            [
                ':id' => $this->posDraftId($userId),
                ':user_id' => $userId,
                ':items' => $this->jsonEncode($items),
                ':data' => $this->jsonEncode($data),
                ':updated_at' => $this->database->nowUtc(),
            ]
        );
        return ['saved' => true];
    }

    public function fetchPosDraft(array $params = []): ?array
    {
        $actor = $this->currentUser();
        $userId = (string) ($actor['id'] ?? '');
        $row = $this->database->fetchOne(
            'SELECT id, data, note, updated_at FROM pos_drafts WHERE user_id = :user_id LIMIT 1',
            [':user_id' => $userId]
        );
        if ($row === null) {
            return null;
        }
        $envelope = $this->jsonDecodeAssoc($row['data'] ?? []);
        if ($envelope === []) {
            return [
                'draftId' => (string) $row['id'],
                'items' => $this->jsonDecodeList($row['data'] ?? []),
                'note' => $this->nullableString($row['note'] ?? null),
                'updatedAt' => $this->toIso($row['updated_at'] ?? null),
            ];
        }
        return [
            'draftId' => (string) $row['id'],
            'customerId' => (string) ($envelope['customerId'] ?? ''),
            'items' => is_array($envelope['items'] ?? null) ? $envelope['items'] : [],
            'vatRate' => (float) ($envelope['vatRate'] ?? 0),
            'discountMode' => ($envelope['discountMode'] ?? null) === 'percent' ? 'percent' : 'fixed',
            'discountValue' => (float) ($envelope['discountValue'] ?? 0),
            'note' => $this->nullableString($envelope['note'] ?? $row['note'] ?? null),
            'allocations' => is_array($envelope['allocations'] ?? null) ? $envelope['allocations'] : [],
            'received' => (float) ($envelope['received'] ?? 0),
            'updatedAt' => $this->toIso($row['updated_at'] ?? null),
        ];
    }

    public function clearPosDraft(array $params = []): array
    {
        $actor = $this->currentUser();
        $userId = (string) ($actor['id'] ?? '');
        $this->database->execute('DELETE FROM pos_drafts WHERE user_id = :user_id', [':user_id' => $userId]);
        return ['cleared' => true];
    }

    private function normalizeSteadfastTrackingLink(mixed $value): ?string
    {
        $url = trim((string) ($value ?? ''));
        if ($url === '') {
            return null;
        }
        if (strlen($url) > 1000 || filter_var($url, FILTER_VALIDATE_URL) === false) {
            throw new RuntimeException('Steadfast returned an invalid tracking link.');
        }
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        if (!in_array($scheme, ['http', 'https'], true)) {
            throw new RuntimeException('Steadfast tracking links must use HTTP or HTTPS.');
        }
        return $url;
    }

    /** @return array{paidAmount:float, historyText:string, transaction:array<string, mixed>}|null */
    private function recordAutomaticCourierDeliveryPayment(
        array $actor,
        array $orderRow,
        string $previousStatus,
        string $nextStatus,
        array $history,
        float $orderTotal,
        float $paidAmount,
        string $triggerChargeId = ''
    ): ?array {
        // Fire for terminal statuses triggered by courier webhooks/syncs.
        // Only Completed (delivered) generates income: the courier collected COD.
        // Returned and Cancelled are excluded: a returned parcel collects nothing,
        // so no income may be booked — only the shipping cost expense is recorded.
        $terminalStatuses = ['Completed'];
        if (!in_array($nextStatus, $terminalStatuses, true) || $previousStatus === $nextStatus) {
            return null;
        }

        // Detect courier webhook origin from history for the corresponding status
        $historyKey = match ($nextStatus) {
            'Completed' => 'completed',
            'Returned' => 'returned',
            'Cancelled' => 'cancelled',
            default => '',
        };
        $historyText = strtolower(trim((string) ($history[$historyKey] ?? '')));
        if (!str_contains($historyText, 'automatically from')) {
            return null;
        }
        $provider = '';
        foreach (['carrybee', 'paperfly', 'steadfast', 'pathao'] as $courier) {
            if (str_contains($historyText, $courier)) {
                $provider = $courier;
                break;
            }
        }
        if ($provider === '') {
            return null;
        }

        $settings = $this->database->fetchOne(
            'SELECT automatically_mark_paid_after_delivery FROM courier_settings LIMIT 1'
        ) ?? [];
        if (!(bool) ($settings['automatically_mark_paid_after_delivery'] ?? false)) {
            return null;
        }

        // Use the collected amount reported by the courier (cod_amount for
        // Steadfast, collected_amount for others). Prefer the charge row of the
        // event that triggered this status change so a later-updated exchange
        // consignment charge cannot bleed its amount into the main delivery.
        $orderId = trim((string) ($orderRow['id'] ?? ''));
        $collectedAmount = 0.0;
        $triggerChargeId = trim($triggerChargeId);
        if ($triggerChargeId !== '' && $this->tableExists('courier_order_charges')) {
            $triggerCharge = $this->database->fetchOne(
                'SELECT provider, order_id, collected_amount FROM courier_order_charges WHERE id = :id LIMIT 1',
                [':id' => $triggerChargeId]
            );
            if (
                $triggerCharge !== null
                && trim((string) ($triggerCharge['provider'] ?? '')) === $provider
                && trim((string) ($triggerCharge['order_id'] ?? '')) === $orderId
            ) {
                $collectedAmount = round((float) ($triggerCharge['collected_amount'] ?? 0), 2);
            }
        }
        if ($collectedAmount <= 0 && $orderId !== '' && $this->tableExists('courier_order_charges')) {
            $charge = $this->database->fetchOne(
                'SELECT collected_amount FROM courier_order_charges
                 WHERE order_id = :order_id AND provider = :provider
                 ORDER BY updated_at DESC, created_at DESC LIMIT 1',
                [':order_id' => $orderId, ':provider' => $provider]
            );
            $collectedAmount = round((float) ($charge['collected_amount'] ?? 0), 2);
        }

        // Never let an automatic courier collection exceed the remaining order
        // balance: the order may already carry manual payments or refunds.
        $remainingDue = round(max(0.0, $orderTotal - $paidAmount), 2);
        if ($remainingDue <= 0.001) {
            return null;
        }
        // When the courier status API (e.g. Steadfast /status_by_cid/) does not
        // return cod_amount, the charge stores collected_amount = 0.  Fall back
        // to the remaining order due: a delivered COD order means the courier
        // collected the full amount from the customer.
        if ($collectedAmount <= 0) {
            $collectedAmount = $remainingDue;
        }
        $paymentAmount = min($collectedAmount, $remainingDue);
        if ($paymentAmount <= 0.001) {
            return null;
        }

        $prefix = $provider;
        $courierSettings = $this->database->fetchOne(
            "SELECT {$prefix}_default_account_id, {$prefix}_default_income_category_id, {$prefix}_default_payment_method
             FROM courier_settings LIMIT 1"
        ) ?? [];
        $systemDefaults = $this->database->fetchOne(
            'SELECT default_account_id, default_payment_method, income_category_id FROM system_defaults LIMIT 1'
        ) ?? [];
        $accountId = trim((string) ($courierSettings["{$prefix}_default_account_id"] ?? ''));
        if ($accountId === '') {
            $accountId = trim((string) ($systemDefaults['default_account_id'] ?? ''));
        }
        if ($accountId === '' || $this->database->fetchOne('SELECT id FROM accounts WHERE id = :id LIMIT 1', [':id' => $accountId]) === null) {
            $fallbackAccount = $this->database->fetchOne('SELECT id FROM accounts ORDER BY created_at ASC, id ASC LIMIT 1');
            $accountId = trim((string) ($fallbackAccount['id'] ?? ''));
        }
        if ($accountId === '') {
            throw new RuntimeException('Configure an account before automatic courier delivery payments can be recorded.');
        }

        $paymentMethod = trim((string) ($courierSettings["{$prefix}_default_payment_method"] ?? ''))
            ?: (trim((string) ($systemDefaults['default_payment_method'] ?? '')) ?: 'Cash');
        $incomeCategory = trim((string) ($courierSettings["{$prefix}_default_income_category_id"] ?? ''))
            ?: (trim((string) ($systemDefaults['income_category_id'] ?? '')) ?: 'income_sales');
        $orderNumber = trim((string) ($orderRow['order_number'] ?? $orderId));
        $statusLabel = match ($nextStatus) {
            'Completed' => 'delivery',
            'Returned' => 'return delivery',
            default => 'delivery',
        };
        $transaction = $this->createTransactionRecord([
            'date' => $this->database->nowUtc(),
            'type' => 'Income',
            'category' => $incomeCategory,
            'accountId' => $accountId,
            'amount' => $paymentAmount,
            'description' => "Automatic courier {$statusLabel} payment for Order #{$orderNumber}",
            'referenceId' => $orderId,
            'contactId' => (string) ($orderRow['customer_id'] ?? ''),
            'paymentMethod' => $paymentMethod,
            'history' => [],
        ], (string) ($actor['id'] ?? ''), $actor);

        return [
            'paidAmount' => $paidAmount + $paymentAmount,
            'historyText' => "Automatically marked paid after courier {$statusLabel}: " . $this->formatMoney($paymentAmount) . '.',
            'transaction' => $transaction,
        ];
    }

    public function updateOrder(array $params): ?array
    {
        $actor = $this->currentUser();
        $id = trim((string) ($params['id'] ?? ''));
        $updates = is_array($params['updates'] ?? null) ? $params['updates'] : [];
        $automaticCourierExpense = is_array($updates['courierAutomaticExpense'] ?? null)
            ? $updates['courierAutomaticExpense']
            : null;
        $onHoldNote = trim((string) ($updates['onHoldNote'] ?? ''));
        $onHoldNote = preg_replace('/\s+/u', ' ', $onHoldNote) ?? $onHoldNote;
        if (function_exists('mb_substr')) {
            $onHoldNote = mb_substr($onHoldNote, 0, 1000);
        } else {
            $onHoldNote = substr($onHoldNote, 0, 1000);
        }
        unset($updates['courierAutomaticExpense'], $updates['onHoldNote']);

        $sendCourierAssignedSms = false;
        $queueAutomaticCall = false;
        $result = $this->database->transaction(function () use ($actor, $id, $updates, $automaticCourierExpense, $onHoldNote, &$sendCourierAssignedSms, &$queueAutomaticCall): ?array {
            $existingRow = $this->database->fetchOne(
                'SELECT * FROM orders WHERE id = :id AND deleted_at IS NULL LIMIT 1 FOR UPDATE',
                [':id' => $id]
            );

            if ($existingRow === null) {
                throw new RuntimeException('Order not found.');
            }

            $this->assertUserCanUpdateOrder($actor, $existingRow, $updates);

            $previousHistory = $this->jsonDecodeAssoc($existingRow['history'] ?? []);
            $previousStatus = $this->canonicalOrderStatus((string) ($existingRow['status'] ?? ''), $previousHistory);
            $previousItems = $this->jsonDecodeList($existingRow['items'] ?? []);
            $previousCustomerId = (string) ($existingRow['customer_id'] ?? '');
            $previousPaidAmount = (float) ($existingRow['paid_amount'] ?? 0);
            $orderTotal = (float) ($existingRow['total'] ?? 0);
            $orderNumber = trim((string) ($existingRow['order_number'] ?? ''));
            $nextHistory = array_key_exists('history', $updates)
                ? $this->jsonDecodeAssoc($updates['history'])
                : $previousHistory;
            $nextStatus = array_key_exists('status', $updates)
                ? $this->canonicalOrderStatus((string) $updates['status'], $nextHistory)
                : $previousStatus;
            $statusHistoryFieldMap = [
                'On Hold' => 'onHold',
                'Processing' => 'processing',
                'Cutting and Sewing' => 'cuttingAndSewing',
                'Ready' => 'ready',
                'Courier assigned' => 'courier',
                'Picked' => 'picked',
                'Completed' => 'completed',
                'pending_delivered' => 'completed',
                'partially_delivered' => 'partiallyDelivered',
                'pending_partial' => 'partiallyDelivered',
                'Returned' => 'returned',
                'Cancelled' => 'cancelled',
                'Exchange processing' => 'exchangeProcessing',
                'Exchange picked' => 'exchangePicked',
                'Exchange delivered' => 'exchangeDelivered',
                'Exchange returned' => 'exchangeReturned',
                'Exchange cancelled' => 'exchangeCancelled',
                'Repair processing' => 'repairProcessing',
                'Repair Courier Assigned' => 'repairCourier',
                'Repair picked' => 'repairPicked',
                'Repair delivered' => 'repairDelivered',
                'Repair returned' => 'repairReturned',
                'Repair canceled' => 'repairCancelled',
            ];
            $statusHistoryField = $statusHistoryFieldMap[$nextStatus] ?? null;
            if ($nextStatus !== $previousStatus && $statusHistoryField !== null) {
                $previousStatusHistory = trim((string) ($previousHistory[$statusHistoryField] ?? ''));
                $nextStatusHistory = trim((string) ($nextHistory[$statusHistoryField] ?? ''));
                if ($nextStatusHistory === '' || $nextStatusHistory === $previousStatusHistory) {
                    $actorName = trim((string) ($actor['name'] ?? '')) ?: trim((string) ($actor['id'] ?? '')) ?: 'System';
                    $localStatusChangedAt = (new \DateTimeImmutable($this->database->nowUtc(), new \DateTimeZone('UTC')))
                        ->setTimezone(new \DateTimeZone($this->config->timezone()));
                    $statusLabel = ucfirst(str_replace('_', ' ', $nextStatus));
                    $historyText = $nextStatus === 'On Hold'
                        ? sprintf('Marked as On Hold by %s, on %s.%s', $actorName, $localStatusChangedAt->format('j M Y, h:i A'), $onHoldNote !== '' ? ' Note: ' . $onHoldNote : '')
                        : sprintf(
                            'Status changed to %s by %s, on %s.',
                            $statusLabel,
                            $actorName,
                            $localStatusChangedAt->format('j M Y, h:i A')
                        );
                    $nextHistory[$statusHistoryField] = $this->appendHistoryText($previousStatusHistory, $historyText);
                    $updates['history'] = $nextHistory;
                }
            }
            $collageUrlsForValidation = array_key_exists('collageUrls', $updates)
                ? (is_array($updates['collageUrls']) ? $updates['collageUrls'] : [])
                : $this->jsonDecodeList($existingRow['collage_urls'] ?? []);
            if ($this->isSofaCoverBusinessMode() && $nextStatus === 'Processing' && $collageUrlsForValidation === []) {
                throw new RuntimeException('Upload at least one order collage before starting processing.');
            }
            $nextItems = array_key_exists('items', $updates) && is_array($updates['items']) ? $updates['items'] : $previousItems;
            if (array_key_exists('items', $updates)) {
                $nextItems = $this->canonicalizeOrderItemProductSnapshots($nextItems, 'Order');
                $updates['items'] = $nextItems;
            }
            if ($this->isSofaCoverBusinessMode() && $nextStatus === 'Ready' && $previousStatus !== 'Ready') {
                $this->validateFabricStockUsage($nextItems);
                $updates['items'] = $nextItems;
            }
            $stockUpdates = [];
            $beforeUndoEffects = $nextStatus !== $previousStatus
                ? $this->orderUndoEffectIds($id, $orderNumber)
                : ['transactions' => [], 'wallet' => []];

            if (array_key_exists('status', $updates) || array_key_exists('items', $updates)) {
                $stockUpdates = $this->applyOrderStockTransition($previousStatus, $nextStatus, $previousItems, $nextItems);
            }

            $payload = [];
            if (array_key_exists('customerId', $updates)) {
                $payload['customer_id'] = trim((string) $updates['customerId']);
            }
            if (
                array_key_exists('pageId', $updates) ||
                array_key_exists('page_id', $updates) ||
                array_key_exists('pageSnapshot', $updates) ||
                array_key_exists('page_snapshot', $updates)
            ) {
                $pageSelection = $this->resolveOrderPageSelection($updates);
                $payload['page_id'] = $pageSelection['pageId'];
                $payload['page_snapshot'] = $this->jsonEncode($pageSelection['pageSnapshot']);
            }
            if (array_key_exists('orderDate', $updates)) {
                $payload['order_date'] = $this->normalizeDateOnly((string) $updates['orderDate']) ?: (string) $existingRow['order_date'];
            }
            if (array_key_exists('orderNumber', $updates)) {
                $payload['order_number'] = trim((string) $updates['orderNumber']);
            }
            if (array_key_exists('notes', $updates)) {
                $payload['notes'] = $this->nullableString($updates['notes']);
            }
            if (array_key_exists('status', $updates)) {
                $payload['status'] = $nextStatus;
                // Any status change (manual or webhook) resolves a pending
                // Steadfast return notice unless the update explicitly re-sets
                // the flag.
                if (!array_key_exists('courier_return_action_required', $updates)) {
                    $payload['courier_return_action_required'] = 0;
                }
            }
            if (array_key_exists('items', $updates)) {
                $payload['items'] = $this->jsonEncode($nextItems);
            }
            if (array_key_exists('subtotal', $updates)) {
                $payload['subtotal'] = $this->formatMoney($updates['subtotal']);
            }
            if (array_key_exists('discount', $updates)) {
                $payload['discount'] = $this->formatMoney($updates['discount']);
            }
            if (array_key_exists('shipping', $updates)) {
                $payload['shipping'] = $this->formatMoney($updates['shipping']);
            }
            if (array_key_exists('total', $updates)) {
                $payload['total'] = $this->formatMoney($updates['total']);
            }
            if (array_key_exists('paidAmount', $updates)) {
                $payload['paid_amount'] = $this->formatMoney($updates['paidAmount']);
            }
            if (array_key_exists('history', $updates)) {
                $payload['history'] = $this->jsonEncode($updates['history']);
            }
            if (array_key_exists('collageUrls', $updates)) {
                $collageUrls = is_array($updates['collageUrls']) ? $updates['collageUrls'] : [];
                $payload['collage_urls'] = $this->jsonEncode(array_values(array_filter(array_map(
                    fn($url): ?string => is_string($url) ? $this->normalizeUploadedFileValue($url, 'order-collages') : null,
                    $collageUrls
                ))));
            }
            if (array_key_exists('deliveryPersonId', $updates)) {
                $deliveryPersonId = trim((string) ($updates['deliveryPersonId'] ?? ''));
                $deliveryPerson = $deliveryPersonId === '' ? null : $this->database->fetchOne(
                    'SELECT id, name FROM delivery_persons WHERE id = :id AND deleted_at IS NULL LIMIT 1',
                    [':id' => $deliveryPersonId]
                );
                if ($deliveryPersonId !== '' && $deliveryPerson === null) {
                    throw new RuntimeException('Select an active delivery person.');
                }
                $payload['delivery_person_id'] = $deliveryPersonId !== '' ? $deliveryPersonId : null;
                $payload['delivery_person_name'] = $deliveryPerson ? (string) $deliveryPerson['name'] : null;
            }
            if (array_key_exists('deliveryPersonShippingCost', $updates)) {
                $deliveryShippingCost = round((float) $updates['deliveryPersonShippingCost'], 2);
                if ($deliveryShippingCost < 0) throw new RuntimeException('Shipping cost cannot be negative.');
                $payload['delivery_person_shipping_cost'] = $this->formatMoney($deliveryShippingCost);
            }

            if ($nextStatus !== $previousStatus) {
                $statusTimestampColumnMap = [
                    'Processing' => 'processed_at',
                    'Courier assigned' => 'courier_assigned_at',
                    'Picked' => 'picked_at',
                    'Completed' => 'completed_at',
                    'Returned' => 'returned_at',
                    'Cancelled' => 'cancelled_at',
                    'partially_delivered' => 'partial_delivered_at',
                    'pending_partial' => 'partial_delivered_at',
                    'pending_delivered' => 'partial_delivered_at',
                    'Exchange processing' => 'exchange_processing_at',
                    'Exchange picked' => 'exchange_picked_at',
                    'Exchange delivered' => 'exchange_delivered_at',
                    'Exchange returned' => 'exchange_returned_at',
                    'Exchange cancelled' => 'exchange_cancelled_at',
                    'Repair processing' => 'repair_processing_at',
                    'Repair picked' => 'repair_picked_at',
                    'Repair delivered' => 'repair_delivered_at',
                    'Repair canceled' => 'repair_cancelled_at',
                    'Repair returned' => 'repair_returned_at',
                ];
                $statusCol = $statusTimestampColumnMap[$nextStatus] ?? null;
                if ($statusCol) {
                    $payload[$statusCol] = $this->database->nowUtc();
                }
            }

            $paymentAmount = round((float) ($updates['paymentAmount'] ?? 0), 2);
            if ($paymentAmount > 0) {
                if ($previousStatus === 'Cancelled') {
                    throw new RuntimeException('Payments cannot be added to a cancelled order.');
                }
                $paymentAccountId = trim((string) ($updates['paymentAccountId'] ?? ''));
                if ($paymentAccountId === '') {
                    throw new RuntimeException('Select an account for the order payment.');
                }
                $remainingDue = max(0.0, $orderTotal - $previousPaidAmount);
                if ($paymentAmount > $remainingDue) {
                    throw new RuntimeException('Order payment cannot exceed the remaining due amount.');
                }
                $systemDefaults = $this->database->fetchOne(
                    'SELECT default_payment_method, income_category_id FROM system_defaults LIMIT 1'
                ) ?? [];
                $paymentMethod = trim((string) ($updates['paymentMethod'] ?? ''))
                    ?: (trim((string) ($systemDefaults['default_payment_method'] ?? '')) ?: 'Cash');
                $paymentCategory = trim((string) ($systemDefaults['income_category_id'] ?? '')) ?: 'income_sales';
                $paymentDate = trim((string) ($updates['paymentDate'] ?? '')) ?: $this->database->nowUtc();
                $this->createTransactionRecord([
                    'date' => $paymentDate,
                    'type' => 'Income',
                    'category' => $paymentCategory,
                    'accountId' => $paymentAccountId,
                    'amount' => $paymentAmount,
                    'description' => "Payment for Order #{$orderNumber}",
                    'referenceId' => $id,
                    'contactId' => $previousCustomerId,
                    'paymentMethod' => $paymentMethod,
                    'history' => [],
                ], (string) $actor['id'], $actor);
                $payload['paid_amount'] = $this->formatMoney($previousPaidAmount + $paymentAmount);
                if (trim((string) ($existingRow['payment_received_at'] ?? '')) === '') {
                    $payload['payment_received_at'] = $this->normalizeDateTimeInput($paymentDate);
                }
            }

            $refundAmount = round((float) ($updates['refundAmount'] ?? 0), 2);
            $refundAccountId = trim((string) ($updates['refundAccountId'] ?? ''));
            $refundPaymentMethod = trim((string) ($updates['refundPaymentMethod'] ?? ''));
            $refundCategoryId = trim((string) ($updates['refundCategoryId'] ?? ''));
            if ($paymentAmount > 0 && $refundAmount > 0) {
                throw new RuntimeException('Record either an order payment or a refund, not both.');
            }

            if ($refundAmount > 0) {
                if ($refundAccountId === '') {
                    throw new RuntimeException('Refund account is required when recording a refund transaction.');
                }
                if ($refundAmount > $previousPaidAmount) {
                    throw new RuntimeException('Refund amount cannot exceed the amount received for this order.');
                }

                $systemDefaults = $this->database->fetchOne(
                    'SELECT expense_category_id FROM system_defaults LIMIT 1'
                ) ?? [];
                $defaultRefundCategoryId = trim((string) ($systemDefaults['expense_category_id'] ?? '')) ?: 'expense_other';
                $refundCategory = $refundCategoryId !== '' ? $refundCategoryId : $defaultRefundCategoryId;

                $refundDate = trim((string) ($updates['paidAt'] ?? '')) ?: $this->database->nowUtc();
                $this->createTransactionRecord([
                    'date' => $refundDate,
                    'type' => 'Expense',
                    'category' => $refundCategory,
                    'accountId' => $refundAccountId,
                    'amount' => $refundAmount,
                    'description' => "Refund for Order #{$orderNumber}",
                    'referenceId' => $id,
                    'contactId' => $previousCustomerId,
                    'paymentMethod' => $refundPaymentMethod,
                    'history' => [],
                ], (string) $actor['id'], $actor);
                $payload['paid_amount'] = $this->formatMoney(max(0.0, $previousPaidAmount - $refundAmount));
                if (trim((string) ($existingRow['refund_issued_at'] ?? '')) === '') {
                    $payload['refund_issued_at'] = $this->normalizeDateTimeInput($refundDate);
                }
            }

            $automaticCourierPayment = $this->recordAutomaticCourierDeliveryPayment(
                $actor,
                $existingRow,
                $previousStatus,
                $nextStatus,
                $nextHistory,
                (float) ($payload['total'] ?? $orderTotal),
                (float) ($payload['paid_amount'] ?? $previousPaidAmount),
                $automaticCourierExpense !== null ? trim((string) ($automaticCourierExpense['chargeId'] ?? '')) : ''
            );
            if ($automaticCourierPayment !== null) {
                $payload['paid_amount'] = $this->formatMoney($automaticCourierPayment['paidAmount']);
                $nextHistory['payment'] = $this->appendHistoryText(
                    (string) ($nextHistory['payment'] ?? ''),
                    $automaticCourierPayment['historyText']
                );
                $payload['history'] = $this->jsonEncode($nextHistory);
                if (trim((string) ($existingRow['payment_received_at'] ?? '')) === '') {
                    $payload['payment_received_at'] = $this->database->nowUtc();
                }
            }

            if (array_key_exists('carrybeeConsignmentId', $updates) || array_key_exists('carrybee_consignment_id', $updates)) {
                $payload['carrybee_consignment_id'] = $this->nullableString($updates['carrybeeConsignmentId'] ?? $updates['carrybee_consignment_id'] ?? null);
            }
            if (array_key_exists('steadfastConsignmentId', $updates) || array_key_exists('steadfast_consignment_id', $updates)) {
                $payload['steadfast_consignment_id'] = $this->nullableString($updates['steadfastConsignmentId'] ?? $updates['steadfast_consignment_id'] ?? null);
            }
            if (array_key_exists('steadfastTrackingLink', $updates) || array_key_exists('steadfast_tracking_link', $updates)) {
                $payload['steadfast_tracking_link'] = $this->normalizeSteadfastTrackingLink($updates['steadfastTrackingLink'] ?? $updates['steadfast_tracking_link'] ?? null);
            }
            if (array_key_exists('steadfastInvoice', $updates) || array_key_exists('steadfast_invoice', $updates)) {
                $invoice = $this->nullableString($updates['steadfastInvoice'] ?? $updates['steadfast_invoice'] ?? null);
                if ($invoice !== null && preg_match('/^[A-Za-z0-9_-]+$/', $invoice) !== 1) {
                    throw new RuntimeException('Steadfast invoice can only contain letters, numbers, hyphens, and underscores.');
                }
                $payload['steadfast_invoice'] = $invoice;
            }
            if (array_key_exists('paperflyTrackingNumber', $updates) || array_key_exists('paperfly_tracking_number', $updates)) {
                $payload['paperfly_tracking_number'] = $this->nullableString($updates['paperflyTrackingNumber'] ?? $updates['paperfly_tracking_number'] ?? null);
            }
            if (array_key_exists('pathaoConsignmentId', $updates) || array_key_exists('pathao_consignment_id', $updates)) {
                $payload['pathao_consignment_id'] = $this->nullableString($updates['pathaoConsignmentId'] ?? $updates['pathao_consignment_id'] ?? null);
            }
            if (array_key_exists('exchangeCourier', $updates) || array_key_exists('exchange_courier', $updates)) {
                $payload['exchange_courier'] = $this->nullableString($updates['exchangeCourier'] ?? $updates['exchange_courier'] ?? null);
            }
            if (array_key_exists('exchangeSteadfastConsignmentId', $updates) || array_key_exists('exchange_steadfast_consignment_id', $updates)) {
                $payload['exchange_steadfast_consignment_id'] = $this->nullableString($updates['exchangeSteadfastConsignmentId'] ?? $updates['exchange_steadfast_consignment_id'] ?? null);
            }
            if (array_key_exists('exchangeCarrybeeConsignmentId', $updates) || array_key_exists('exchange_carrybee_consignment_id', $updates)) {
                $payload['exchange_carrybee_consignment_id'] = $this->nullableString($updates['exchangeCarrybeeConsignmentId'] ?? $updates['exchange_carrybee_consignment_id'] ?? null);
            }
            if (array_key_exists('exchangePaperflyTrackingNumber', $updates) || array_key_exists('exchange_paperfly_tracking_number', $updates)) {
                $payload['exchange_paperfly_tracking_number'] = $this->nullableString($updates['exchangePaperflyTrackingNumber'] ?? $updates['exchange_paperfly_tracking_number'] ?? null);
            }
            if (array_key_exists('exchangePathaoConsignmentId', $updates) || array_key_exists('exchange_pathao_consignment_id', $updates)) {
                $payload['exchange_pathao_consignment_id'] = $this->nullableString($updates['exchangePathaoConsignmentId'] ?? $updates['exchange_pathao_consignment_id'] ?? null);
            }
            if (array_key_exists('exchangeCourierHistory', $updates) || array_key_exists('exchange_courier_history', $updates)) {
                $payload['exchange_courier_history'] = $this->nullableString($updates['exchangeCourierHistory'] ?? $updates['exchange_courier_history'] ?? null);
            }
            if (array_key_exists('sourceAd', $updates) || array_key_exists('source_ad', $updates)) {
                $payload['source_ad'] = $this->nullableString($updates['sourceAd'] ?? $updates['source_ad'] ?? null);
            }
            if (array_key_exists('partial_delivery_action_required', $updates)) {
                $payload['partial_delivery_action_required'] = (int) ($updates['partial_delivery_action_required'] ?? 0);
            }
            if (array_key_exists('delivery_action_required', $updates)) {
                $payload['delivery_action_required'] = (int) ($updates['delivery_action_required'] ?? 0);
            }
            if (array_key_exists('courier_return_action_required', $updates)) {
                $payload['courier_return_action_required'] = (int) ($updates['courier_return_action_required'] ?? 0);
            }
            if (array_key_exists('partial_cogs_amount', $updates)) {
                $payload['partial_cogs_amount'] = $this->formatMoney($updates['partial_cogs_amount'] ?? 0);
            }
            if (array_key_exists('partial_shipping_amount', $updates)) {
                $payload['partial_shipping_amount'] = $this->formatMoney($updates['partial_shipping_amount'] ?? 0);
            }
            if (array_key_exists('partial_cod_amount', $updates)) {
                $payload['partial_cod_amount'] = $this->formatMoney($updates['partial_cod_amount'] ?? 0);
            }
            if (array_key_exists('partial_delivered_at', $updates)) {
                $payload['partial_delivered_at'] = $this->nullableString($updates['partial_delivered_at'] ?? null);
            }

            $deliveryPersonId = trim((string) ($payload['delivery_person_id'] ?? $existingRow['delivery_person_id'] ?? ''));
            $deliveryPersonShippingCost = (float) ($payload['delivery_person_shipping_cost'] ?? $existingRow['delivery_person_shipping_cost'] ?? 0);
            if (
                $nextStatus === 'Picked'
                && $previousStatus !== 'Picked'
                && $deliveryPersonId !== ''
                && empty($existingRow['delivery_person_shipping_expense_recorded'])
                && !$this->isSofaCoverBusinessMode()
            ) {
                $payload['delivery_person_shipping_expense_recorded'] = 1;
                if ($deliveryPersonShippingCost > 0) {
                    $systemDefaults = $this->database->fetchOne(
                        'SELECT default_payment_method FROM system_defaults LIMIT 1'
                    ) ?? [];
                    $accountId = trim((string) ($updates['deliveryShippingExpenseAccountId'] ?? ''));
                    if ($accountId === '' || $this->database->fetchOne(
                        'SELECT id FROM accounts WHERE id = :id LIMIT 1',
                        [':id' => $accountId]
                    ) === null) {
                        throw new RuntimeException('Select a valid account before marking this order as picked.');
                    }
                    $expenseCategoryId = trim((string) ($updates['deliveryShippingExpenseCategoryId'] ?? ''));
                    $expenseCategory = $expenseCategoryId === '' ? null : $this->database->fetchOne(
                        "SELECT id FROM categories WHERE id = :id AND type = 'Expense' LIMIT 1",
                        [':id' => $expenseCategoryId]
                    );
                    if ($expenseCategory === null) {
                        throw new RuntimeException('Select a valid expense category before marking this order as picked.');
                    }
                    $deliveryPersonName = (string) ($payload['delivery_person_name'] ?? $existingRow['delivery_person_name'] ?? 'Delivery person');
                    $shippingExpenseTransactionId = 'delivery-person-expense-' . substr(hash('sha256', $id), 0, 40);
                    $this->createTransactionRecord([
                        'id' => $shippingExpenseTransactionId,
                        'date' => $this->database->nowUtc(),
                        'type' => 'Expense',
                        'category' => $expenseCategoryId,
                        'accountId' => $accountId,
                        'amount' => $deliveryPersonShippingCost,
                        'description' => "Delivery shipping cost for Order #{$orderNumber} ({$deliveryPersonName})",
                        'referenceId' => $id,
                        'contactId' => $previousCustomerId,
                        'paymentMethod' => trim((string) ($systemDefaults['default_payment_method'] ?? '')) ?: 'Cash',
                        'history' => [],
                    ], (string) $actor['id'], $actor);
                    $payload['delivery_person_shipping_expense_transaction_id'] = $shippingExpenseTransactionId;
                    $nextHistory['expense'] = $this->appendHistoryText(
                        (string) ($nextHistory['expense'] ?? ''),
                        sprintf('Delivery shipping cost recorded on pickup: %s.', $this->formatMoney($deliveryPersonShippingCost))
                    );
                    $payload['history'] = $this->jsonEncode($nextHistory);
                }
            }

            if (
                $nextStatus === 'Repair picked'
                && ($previousStatus === 'Repair Courier Assigned' || ($previousStatus === 'Repair processing' && trim((string) ($previousHistory['repairCourier'] ?? '')) !== ''))
                && $deliveryPersonId !== ''
                && $deliveryPersonShippingCost > 0
            ) {
                $systemDefaults = $this->database->fetchOne(
                    'SELECT default_payment_method FROM system_defaults LIMIT 1'
                ) ?? [];
                $accountId = trim((string) ($updates['deliveryShippingExpenseAccountId'] ?? ''));
                if ($accountId === '' || $this->database->fetchOne(
                    'SELECT id FROM accounts WHERE id = :id LIMIT 1',
                    [':id' => $accountId]
                ) === null) {
                    throw new RuntimeException('Select a valid account before marking this repair as picked.');
                }
                $expenseCategoryId = trim((string) ($updates['deliveryShippingExpenseCategoryId'] ?? ''));
                $expenseCategory = $expenseCategoryId === '' ? null : $this->database->fetchOne(
                    "SELECT id FROM categories WHERE id = :id AND type = 'Expense' LIMIT 1",
                    [':id' => $expenseCategoryId]
                );
                if ($expenseCategory === null) {
                    throw new RuntimeException('Select a valid expense category before marking this repair as picked.');
                }
                $deliveryPersonName = (string) ($payload['delivery_person_name'] ?? $existingRow['delivery_person_name'] ?? 'Delivery person');
                $repairCourierHistory = (string) ($nextHistory['repairCourier'] ?? '');
                $repairShippingExpenseTransactionId = 'repair-delivery-person-expense-' . substr(hash('sha256', $id . "\0" . $repairCourierHistory), 0, 32);
                $this->createTransactionRecord([
                    'id' => $repairShippingExpenseTransactionId,
                    'date' => $this->database->nowUtc(),
                    'type' => 'Expense',
                    'category' => $expenseCategoryId,
                    'accountId' => $accountId,
                    'amount' => $deliveryPersonShippingCost,
                    'description' => "Repair shipping cost for Order #{$orderNumber} ({$deliveryPersonName})",
                    'referenceId' => $id,
                    'contactId' => $previousCustomerId,
                    'paymentMethod' => trim((string) ($systemDefaults['default_payment_method'] ?? '')) ?: 'Cash',
                    'history' => [],
                ], (string) $actor['id'], $actor);
                $nextHistory['expense'] = $this->appendHistoryText(
                    (string) ($nextHistory['expense'] ?? ''),
                    sprintf('Repair shipping cost recorded on pickup: %s.', $this->formatMoney($deliveryPersonShippingCost))
                );
                $payload['history'] = $this->jsonEncode($nextHistory);
            }

            $affectsCustomerSummary =
                array_key_exists('customerId', $updates) ||
                array_key_exists('status', $updates) ||
                array_key_exists('total', $updates) ||
                array_key_exists('paidAmount', $updates) ||
                $paymentAmount > 0 ||
                $refundAmount > 0 ||
                $automaticCourierPayment !== null;

            $this->touchUpdate('orders', $id, $payload);
            $this->applyResolvedProductStockUpdates($stockUpdates);
            $automaticExpenseTransactionId = '';
            // The provider fee is only booked as a shipping-cost expense once
            // the order reaches a terminal courier outcome; while the order is
            // still in transit the charge amount is merely kept on the
            // courier_order_charges row. Webhook-triggered updates carry the
            // triggering charge row; manual terminal transitions resolve the
            // stored charge for the order.
            $expenseEligibleStatuses = ['Completed', 'Cancelled', 'Returned', 'partially_delivered', 'pending_partial', 'pending_delivered', 'Exchange delivered'];
            $terminalExpenseTransition = $nextStatus !== $previousStatus
                && in_array($nextStatus, $expenseEligibleStatuses, true);
            if (
                $automaticCourierExpense !== null
                || ($terminalExpenseTransition && $this->tableExists('courier_order_charges'))
            ) {
                if ($automaticCourierExpense === null) {
                    $storedCharge = $this->database->fetchOne(
                        "SELECT * FROM courier_order_charges
                         WHERE order_id = :order_id AND expense_status <> 'recorded'
                         ORDER BY updated_at DESC, created_at DESC
                         LIMIT 1 FOR UPDATE",
                        [':order_id' => $id]
                    );
                    if ($storedCharge !== null && trim((string) ($storedCharge['id'] ?? '')) !== '') {
                        $automaticCourierExpense = [
                            'chargeId' => (string) $storedCharge['id'],
                            'provider' => (string) $storedCharge['provider'],
                            'recordedAt' => $this->database->nowUtc(),
                        ];
                    }
                }
                if ($automaticCourierExpense !== null && in_array($nextStatus, $expenseEligibleStatuses, true)) {
                    $automaticExpense = $this->recordAutomaticCourierExpenseForOrder(
                        $actor,
                        $id,
                        trim((string) ($automaticCourierExpense['chargeId'] ?? '')),
                        trim((string) ($automaticCourierExpense['provider'] ?? '')),
                        (string) ($automaticCourierExpense['recordedAt'] ?? '')
                    );
                    $automaticExpenseTransactionId = trim((string) ($automaticExpense['id'] ?? ''));
                }
            }
            if ($nextStatus !== $previousStatus || array_key_exists('items', $updates)) {
                $freshForCogs = $this->database->fetchOne('SELECT * FROM orders WHERE id = :id LIMIT 1 FOR UPDATE', [':id' => $id]);
                if ($freshForCogs !== null) {
                    $this->syncOrderPurchasePriceCogs($actor, $freshForCogs);
                }
            }
            if ($affectsCustomerSummary) {
                $this->syncCustomerOrderSummaries([
                    $previousCustomerId,
                    (string) ($payload['customer_id'] ?? $previousCustomerId),
                ]);
            }

            $row = $this->fetchOrderRowById($id);
            if ($row === null) {
                return null;
            }

            if (array_key_exists('status', $updates)) {
                $this->syncWalletCreditForOrder([
                    'id' => $id,
                    'createdBy' => (string) ($row['created_by'] ?? $existingRow['created_by'] ?? ''),
                    'status' => (string) ($row['status'] ?? $nextStatus),
                    'orderNumber' => (string) ($row['order_number'] ?? $existingRow['order_number'] ?? ''),
                    'orderDate' => (string) ($row['order_date'] ?? $existingRow['order_date'] ?? ''),
                    'createdAt' => $this->toIso($row['created_at'] ?? $existingRow['created_at'] ?? null),
                ]);
            }

            if ($nextStatus !== $previousStatus) {
                $afterOrderRow = $this->database->fetchOne(
                    'SELECT * FROM orders WHERE id = :id LIMIT 1',
                    [':id' => $id]
                );
                if ($afterOrderRow !== null) {
                    $this->recordOrderUndoEvent(
                        $existingRow,
                        $afterOrderRow,
                        'update_order_status',
                        (string) ($actor['id'] ?? ''),
                        $stockUpdates,
                        $beforeUndoEffects
                    );
                }
                if ($automaticExpenseTransactionId !== '') {
                    // The provider fee may have been stored and expensed by an
                    // earlier event (e.g. CarryBee order.created) before this
                    // status-changing event. Attach that pre-existing courier
                    // expense to the new restore point so its undo covers it.
                    $this->attachAutomaticCourierExpenseToLatestUndoEvent(
                        $id,
                        $nextStatus,
                        $automaticExpenseTransactionId
                    );
                }
            } elseif ($automaticExpenseTransactionId !== '') {
                $this->attachAutomaticCourierExpenseToLatestUndoEvent(
                    $id,
                    $nextStatus,
                    $automaticExpenseTransactionId
                );
            }

            $this->invalidateProfitLossCache();

            $courierBookingAdded = false;
            foreach (['carrybee_consignment_id', 'steadfast_consignment_id', 'paperfly_tracking_number', 'pathao_consignment_id'] as $courierColumn) {
                $newCourierReference = trim((string) ($payload[$courierColumn] ?? ''));
                $oldCourierReference = trim((string) ($existingRow[$courierColumn] ?? ''));
                if ($newCourierReference !== '' && $newCourierReference !== $oldCourierReference) {
                    $courierBookingAdded = true;
                    break;
                }
            }
            $sendCourierAssignedSms = ($nextStatus === 'Courier assigned' && $previousStatus !== $nextStatus)
                || $courierBookingAdded;
            $queueAutomaticCall = $nextStatus !== $previousStatus;
            return $this->mapOrder($row);
        });
        if ($queueAutomaticCall && $result !== null) {
            try {
                $autoCall = new AutoCallApi($this->database, $this->auth, $this->config);
                if ($autoCall->queueOrderIfEligible($id, (string) ($result['status'] ?? ''))) {
                    $autoCall->triggerSurveyBackgroundProcess();
                }
            } catch (\Throwable $exception) {
                error_log('Could not queue automatic calling after order status change for order ' . $id . ': ' . $exception->getMessage());
            }
        }
        if ($sendCourierAssignedSms) {
            try {
                $smsOutcome = (new SmsApi($this->database, $this->auth, $this->config))->sendOrderIfEligible($id, 'after_courier_assigned');
                if ($smsOutcome['status'] !== 'sent' && $smsOutcome['reason'] !== 'no_matching_rule') {
                    error_log('Courier-assigned SMS skipped for order ' . $id . ': ' . $smsOutcome['reason']);
                }
            } catch (\Throwable $exception) {
                error_log('Could not send courier-assigned SMS for order ' . $id . ': ' . $exception->getMessage());
            }
        }
        return $result;
    }

    public function completePickedOrder(array $params): array
    {
        $actor = $this->currentUser();
        $orderId = trim((string) ($params['orderId'] ?? ''));
        $outcome = trim((string) ($params['outcome'] ?? 'Delivered'));
        if ($orderId === '') {
            throw new RuntimeException('Order id is required.');
        }
        if (!in_array($outcome, ['Delivered', 'Returned'], true)) {
            throw new RuntimeException('Unsupported completion outcome.');
        }

        $recordedAt = $this->normalizeDateTimeInput((string) ($params['date'] ?? $this->database->nowUtc()));
        $accountId = trim((string) ($params['accountId'] ?? ''));
        $amount = (float) ($params['amount'] ?? 0);
        $paymentMethod = trim((string) ($params['paymentMethod'] ?? ''));
        $categoryId = trim((string) ($params['categoryId'] ?? ''));
        $additionalExpenseAmount = round((float) ($params['additionalExpenseAmount'] ?? 0), 2);
        $additionalExpenseCategoryId = trim((string) ($params['additionalExpenseCategoryId'] ?? ''));

        if ($outcome === 'Returned') {
            if ($amount < 0) {
                throw new RuntimeException('Return expense amount cannot be negative.');
            }
            if ($amount > 0 && ($accountId === '' || $paymentMethod === '' || $categoryId === '')) {
                throw new RuntimeException('Account, payment method, and expense category are required when a return expense is recorded.');
            }
        }
        if ($additionalExpenseAmount < 0) {
            throw new RuntimeException('Additional expense amount cannot be negative.');
        }
        if ($additionalExpenseAmount > 0 && $additionalExpenseCategoryId === '') {
            throw new RuntimeException('An expense category is required when an additional delivery expense is recorded.');
        }

        $refundAmount = (float) ($params['refundAmount'] ?? 0);
        $refundAccountId = trim((string) ($params['refundAccountId'] ?? ''));
        $refundPaymentMethod = trim((string) ($params['refundPaymentMethod'] ?? ''));

        return $this->database->transaction(function () use (
            $actor,
            $orderId,
            $outcome,
            $recordedAt,
            $accountId,
            $amount,
            $paymentMethod,
            $categoryId,
            $refundAmount,
            $refundAccountId,
            $refundPaymentMethod,
            $additionalExpenseAmount,
            $additionalExpenseCategoryId,
            $params
        ): array {
            $orderRow = $this->database->fetchOne(
                'SELECT * FROM orders WHERE id = :id AND deleted_at IS NULL LIMIT 1 FOR UPDATE',
                [':id' => $orderId]
            );

            if ($orderRow === null) {
                throw new RuntimeException('Order not found.');
            }

            if ($outcome === 'Returned') {
                $this->assertUserCanManageOrderRecord(
                    $actor,
                    $orderRow,
                    'orders.markReturnedOwn',
                    'orders.markReturnedAny',
                    'You do not have permission to mark this order as returned.'
                );
            } else {
                $this->assertUserCanManageOrderRecord(
                    $actor,
                    $orderRow,
                    'orders.markCompletedOwn',
                    'orders.markCompletedAny',
                    'You do not have permission to mark this order as completed.'
                );
            }
            if ($refundAmount > 0) {
                $this->assertUserCanManageOrderRecord(
                    $actor,
                    $orderRow,
                    'orders.recordRefundOwn',
                    'orders.recordRefundAny',
                    'You do not have permission to record order refunds.'
                );
            }

            $previousStatus = trim((string) ($orderRow['status'] ?? ''));
            $terminalStatuses = ['Completed', 'Cancelled', 'Returned', 'Exchange delivered', 'Exchange returned', 'Exchange cancelled', 'partially_delivered', 'pending_partial', 'pending_delivered'];
            $isTerminal = in_array($previousStatus, $terminalStatuses, true);
            $isConfirmingPendingDelivered = $previousStatus === 'pending_delivered' && $outcome === 'Delivered';
            $expenseOnlyForTerminal = $isTerminal
                && $additionalExpenseAmount > 0
                && round(max(0.0, $amount), 2) <= 0
                && round(max(0.0, $refundAmount), 2) <= 0
                && !$isConfirmingPendingDelivered;
            if (!$isTerminal && $previousStatus !== 'Picked' && $previousStatus !== 'Exchange picked') {
                throw new RuntimeException('Only picked orders can be finalized from this modal.');
            }
            if ($isTerminal && !$expenseOnlyForTerminal && !$isConfirmingPendingDelivered) {
                throw new RuntimeException('This order is already in a terminal status. Use the expense-only action to add expenses.');
            }

            $orderNumber = trim((string) ($orderRow['order_number'] ?? ''));
            $customerId = trim((string) ($orderRow['customer_id'] ?? ''));
            $orderTotal = (float) ($orderRow['total'] ?? 0);
            $paidAmount = (float) ($orderRow['paid_amount'] ?? 0);
            $previousItems = $this->jsonDecodeList($orderRow['items'] ?? []);
            $systemDefaults = $this->database->fetchOne(
                'SELECT default_account_id, default_payment_method, income_category_id, expense_category_id FROM system_defaults LIMIT 1'
            ) ?? [];
            $defaultPaymentMethod = trim((string) ($systemDefaults['default_payment_method'] ?? 'Cash')) ?: 'Cash';
            $incomeCategoryId = trim((string) ($systemDefaults['income_category_id'] ?? 'income_sales')) ?: 'income_sales';
            $defaultAccountId = trim((string) ($systemDefaults['default_account_id'] ?? ''));
            if ($additionalExpenseAmount > 0 && $defaultAccountId === '') {
                $fallbackAccount = $this->database->fetchOne('SELECT id FROM accounts ORDER BY created_at ASC, id ASC LIMIT 1');
                $defaultAccountId = trim((string) ($fallbackAccount['id'] ?? ''));
            }

            // Expense-only mode for terminal orders: skip status change and stock transitions.
            if ($expenseOnlyForTerminal) {
                $localRecordedAt = (new \DateTimeImmutable($recordedAt, new \DateTimeZone('UTC')))
                    ->setTimezone(new \DateTimeZone($this->config->timezone()));
                $dateLabel = $localRecordedAt->format('j M Y');
                $timeLabel = $localRecordedAt->format('h:i A');
                $history = $this->jsonDecodeAssoc($orderRow['history'] ?? []);
                $payload = [];
                $createdTransactions = [];

                if ($additionalExpenseAmount > 0) {
                    if ($defaultAccountId === '') {
                        throw new RuntimeException('Configure a default account before recording additional delivery expenses.');
                    }
                    $createdTransactions[] = $this->createTransactionRecord([
                        'date' => $recordedAt,
                        'type' => 'Expense',
                        'category' => $additionalExpenseCategoryId,
                        'accountId' => $defaultAccountId,
                        'amount' => $additionalExpenseAmount,
                        'description' => "Additional delivery expense for Order #{$orderNumber}",
                        'referenceId' => $orderId,
                        'contactId' => $customerId,
                        'paymentMethod' => $defaultPaymentMethod,
                        'history' => [],
                    ], (string) $actor['id'], $actor);
                    $history['expense'] = $this->appendHistoryText(
                        (string) ($history['expense'] ?? ''),
                        sprintf('Additional delivery expense recorded by %s on %s at %s: %s.',
                            trim((string) ($actor['name'] ?? 'System')),
                            $dateLabel,
                            $timeLabel,
                            $this->formatMoney($additionalExpenseAmount)
                        )
                    );
                    $payload['history'] = $this->jsonEncode($history);
                }

                $this->touchUpdate('orders', $orderId, $payload);
                $row = $this->fetchOrderRowById($orderId);
                if ($row === null) {
                    throw new RuntimeException('Updated order could not be loaded.');
                }
                $this->syncCustomerOrderSummaries([$customerId]);
                return $this->mapOrder($row);
            }

            $beforeUndoEffects = $this->orderUndoEffectIds($orderId, $orderNumber);
            $autoDeductShipping = (bool) ((
                $this->database->fetchOne('SELECT automatically_deduct_shipping_costs FROM courier_settings LIMIT 1')
                ?? []
            )['automatically_deduct_shipping_costs'] ?? false);
            if ($outcome === 'Returned') {
                $nextStatus = 'Returned';
            } elseif ($previousStatus === 'Exchange picked') {
                $nextStatus = 'Exchange delivered';
            } elseif ($previousStatus === 'pending_delivered') {
                $nextStatus = 'Completed';
            } elseif ($outcome === 'Delivered' && $autoDeductShipping && $previousStatus === 'Picked') {
                $nextStatus = 'pending_delivered';
            } else {
                $nextStatus = 'Completed';
            }
            $stockUpdates = $this->applyOrderStockTransition($previousStatus, $nextStatus, $previousItems, $previousItems);
            $linkedTransactions = $this->fetchOrderLinkedTransactionRows($orderId, $orderNumber, 'active');
            $existingIncome = 0.0;
            $existingExpense = 0.0;
            foreach ($linkedTransactions as $transactionRow) {
                if (($transactionRow['type'] ?? '') === 'Income') {
                    $existingIncome += (float) ($transactionRow['amount'] ?? 0);
                    continue;
                }
                if (($transactionRow['type'] ?? '') === 'Expense') {
                    $existingExpense += (float) ($transactionRow['amount'] ?? 0);
                }
            }

            $localRecordedAt = (new \DateTimeImmutable($recordedAt, new \DateTimeZone('UTC')))
                ->setTimezone(new \DateTimeZone($this->config->timezone()));
            $dateLabel = $localRecordedAt->format('j M Y');
            $timeLabel = $localRecordedAt->format('h:i A');

            $history = $this->jsonDecodeAssoc($orderRow['history'] ?? []);
            $payload = [
                'status' => $nextStatus,
            ];
            if ($nextStatus !== $previousStatus) {
                $payload['status_changed_at'] = $recordedAt;
            }
            if ($nextStatus === 'pending_delivered') {
                $payload['delivery_action_required'] = 1;
                $payload['partial_delivered_at'] = $recordedAt;
            } elseif ($previousStatus === 'pending_delivered' && $nextStatus === 'Completed') {
                $payload['delivery_action_required'] = 0;
            }
            $statusTimestampColumnMap = [
                'Completed' => 'completed_at',
                'Returned' => 'returned_at',
                'Exchange delivered' => 'exchange_delivered_at',
            ];
            $statusCol = $statusTimestampColumnMap[$nextStatus] ?? null;
            if ($statusCol) {
                $payload[$statusCol] = $recordedAt;
            }
            $createdTransactions = [];

            // When transitioning to pending_delivered, skip all financial record creation.
            // Income (COD), COGS, and shipping expenses will be created when confirming delivery.
            if ($outcome === 'Delivered' && $nextStatus !== 'pending_delivered') {
                $effectivePayment = round(max(0.0, $amount), 2);
                $remainingDue = max(0.0, $orderTotal - $paidAmount);
                if ($effectivePayment > $remainingDue) {
                    throw new RuntimeException('Delivery payment cannot exceed the remaining order due.');
                }
                if ($effectivePayment > 0) {
                    if ($accountId === '') {
                        throw new RuntimeException('Select the account that received the delivery payment.');
                    }
                    $effectiveMethod = $paymentMethod !== '' ? $paymentMethod : $defaultPaymentMethod;
                    $effectiveCategory = $categoryId !== '' ? $categoryId : $incomeCategoryId;
                    $createdTransactions[] = $this->createTransactionRecord([
                        'date' => $recordedAt,
                        'type' => 'Income',
                        'category' => $effectiveCategory,
                        'accountId' => $accountId,
                        'amount' => $effectivePayment,
                        'description' => "Delivery payment for Order #{$orderNumber}",
                        'referenceId' => $orderId,
                        'contactId' => $customerId,
                        'paymentMethod' => $effectiveMethod,
                        'history' => [],
                    ], (string) $actor['id'], $actor);
                    $payload['paid_amount'] = $this->formatMoney($paidAmount + $effectivePayment);
                    $history['payment'] = $this->appendHistoryText(
                        (string) ($history['payment'] ?? ''),
                        'Delivery payment recorded: ' . $this->formatMoney($effectivePayment) . '.'
                    );
                }
                if ($additionalExpenseAmount > 0) {
                    if ($defaultAccountId === '') {
                        throw new RuntimeException('Configure a default account before recording additional delivery expenses.');
                    }
                    $createdTransactions[] = $this->createTransactionRecord([
                        'date' => $recordedAt,
                        'type' => 'Expense',
                        'category' => $additionalExpenseCategoryId,
                        'accountId' => $defaultAccountId,
                        'amount' => $additionalExpenseAmount,
                        'description' => "Additional delivery expense for Order #{$orderNumber}",
                        'referenceId' => $orderId,
                        'contactId' => $customerId,
                        'paymentMethod' => $defaultPaymentMethod,
                        'history' => [],
                    ], (string) $actor['id'], $actor);
                    $history['expense'] = $this->appendHistoryText(
                        (string) ($history['expense'] ?? ''),
                        'Additional delivery expense recorded: ' . $this->formatMoney($additionalExpenseAmount) . '.'
                    );
                }
                // When completing from exchange picked, set exchange delivered history
                // but preserve the original delivery history
                if ($previousStatus === 'Exchange picked') {
                    if (!isset($history['exchangeDelivered'])) {
                        $history['exchangeDelivered'] = sprintf(
                            'Exchange delivered by %s on %s at %s.',
                            trim((string) ($actor['name'] ?? 'System')),
                            $dateLabel,
                            $timeLabel
                        );
                    }
                } else {
                    $history['completed'] = sprintf(
                        'Marked as delivered by %s on %s at %s.',
                        trim((string) ($actor['name'] ?? 'System')),
                        $dateLabel,
                        $timeLabel
                    );
                }
                $payload['history'] = $this->jsonEncode($history);
            } elseif ($nextStatus === 'pending_delivered') {
                $history['pendingDelivered'] = sprintf(
                    'Delivery pending — awaiting confirmation by %s on %s at %s.',
                    trim((string) ($actor['name'] ?? 'System')),
                    $dateLabel,
                    $timeLabel
                );
                $payload['history'] = $this->jsonEncode($history);
            } else {
                if ($amount > 0) {
                    $createdTransactions[] = $this->createTransactionRecord([
                        'date' => $recordedAt,
                        'type' => 'Expense',
                        'category' => $categoryId,
                        'accountId' => $accountId,
                        'amount' => $amount,
                        'description' => "Return expense for Order #{$orderNumber}",
                        'referenceId' => $orderId,
                        'contactId' => $customerId,
                        'paymentMethod' => $paymentMethod,
                        'history' => [],
                    ], (string) $actor['id'], $actor);
                }

                // Refund transaction for partially paid orders
                if ($refundAmount > 0 && $refundAccountId !== '' && $paidAmount > 0) {
                    $effectiveRefund = min($refundAmount, $paidAmount);
                    $createdTransactions[] = $this->createTransactionRecord([
                        'date' => $recordedAt,
                        'type' => 'Expense',
                        'category' => $categoryId,
                        'accountId' => $refundAccountId,
                        'amount' => $effectiveRefund,
                        'description' => "Refund for Order #{$orderNumber}",
                        'referenceId' => $orderId,
                        'contactId' => $customerId,
                        'paymentMethod' => $refundPaymentMethod ?: $paymentMethod,
                        'history' => [],
                    ], (string) $actor['id'], $actor);
                    $payload['paid_amount'] = $this->formatMoney(max(0, $paidAmount - $effectiveRefund));
                }

                $refundNote = '';
                if ($refundAmount > 0 && $refundAccountId !== '' && $paidAmount > 0) {
                    $effectiveRefund = min($refundAmount, $paidAmount);
                    $refundNote = sprintf(' Refund: %s.', $this->formatMoney($effectiveRefund));
                }

                $history['returned'] = sprintf(
                    'Marked as returned by %s on %s at %s. Expense recorded: %s.%s%s',
                    trim((string) ($actor['name'] ?? 'System')),
                    $dateLabel,
                    $timeLabel,
                    $this->formatMoney($amount),
                    $refundNote,
                    trim((string) ($params['note'] ?? '')) !== '' ? ' Note: ' . trim((string) $params['note']) : ''
                );
                $payload['history'] = $this->jsonEncode($history);
            }

            $this->touchUpdate('orders', $orderId, $payload);
            $this->applyResolvedProductStockUpdates($stockUpdates);

            // Resolve any stored courier charge and record the shipping cost
            // expense, mirroring the webhook-triggered expense recording in
            // updateOrder(). This ensures manual completions through the modal
            // also create the shipping cost expense when the setting is enabled.
            // Skip when setting pending_delivered — expenses created on confirmation.
            if ($nextStatus !== 'pending_delivered' && $this->tableExists('courier_order_charges')) {
                $storedCharge = $this->database->fetchOne(
                    "SELECT * FROM courier_order_charges
                     WHERE order_id = :order_id AND expense_status <> 'recorded'
                     ORDER BY updated_at DESC, created_at DESC
                     LIMIT 1 FOR UPDATE",
                    [':order_id' => $orderId]
                );
                if ($storedCharge !== null && trim((string) ($storedCharge['id'] ?? '')) !== '') {
                    $automaticExpense = $this->recordAutomaticCourierExpenseForOrder(
                        $actor,
                        $orderId,
                        (string) $storedCharge['id'],
                        (string) $storedCharge['provider'],
                        $this->database->nowUtc()
                    );
                    if ($automaticExpense !== null) {
                        $createdTransactions[] = $automaticExpense;
                    }
                }
            }

            if ($outcome === 'Delivered' && $nextStatus !== 'pending_delivered') {
                $freshForCogs = $this->database->fetchOne('SELECT * FROM orders WHERE id = :id LIMIT 1 FOR UPDATE', [':id' => $orderId]);
                if ($freshForCogs !== null) {
                    $cogsTransaction = $this->syncOrderPurchasePriceCogs($actor, $freshForCogs);
                    if ($cogsTransaction !== null) $createdTransactions[] = $cogsTransaction;
                }
            }

            $row = $this->fetchOrderRowById($orderId);
            if ($row === null) {
                throw new RuntimeException('Updated order could not be loaded.');
            }

            $this->syncCustomerOrderSummaries([$customerId]);
            $this->syncWalletCreditForOrder([
                'id' => $orderId,
                'createdBy' => (string) ($row['created_by'] ?? $orderRow['created_by'] ?? ''),
                'status' => (string) ($row['status'] ?? $nextStatus),
                'orderNumber' => $orderNumber,
                'orderDate' => (string) ($orderRow['order_date'] ?? ''),
                'createdAt' => $this->toIso($orderRow['created_at'] ?? null),
            ]);

            $afterOrderRow = $this->database->fetchOne(
                'SELECT * FROM orders WHERE id = :id LIMIT 1',
                [':id' => $orderId]
            );
            if ($afterOrderRow !== null) {
                $this->recordOrderUndoEvent(
                    $orderRow,
                    $afterOrderRow,
                    'complete_picked_order',
                    (string) ($actor['id'] ?? ''),
                    $stockUpdates,
                    $beforeUndoEffects
                );
            }

            $order = $this->mapOrder($row);
            $pendingTransactionIds = array_values(array_map(
                static fn(array $transaction): string => (string) ($transaction['id'] ?? ''),
                array_filter(
                    $createdTransactions,
                    static fn(array $transaction): bool => (string) ($transaction['approvalStatus'] ?? 'approved') === 'pending'
                )
            ));
            $order['pendingTransactionCount'] = count($pendingTransactionIds);
            $order['pendingTransactionIds'] = $pendingTransactionIds;

            return $order;
        });
    }

    /**
     * Process partial return, exchange, or partial refund on a completed/picked order.
     *
     * Handles:
     * - partialReturn: return some items, refund their value
     * - exchange: return some items and replace with new ones (price difference settled)
     *
     */
    public function processOrderReturnExchange(array $params): array
    {
        $actor = $this->currentUser();
        $orderId = trim((string) ($params['orderId'] ?? ''));
        $action = trim((string) ($params['returnAction'] ?? $params['action'] ?? ''));
        $items = is_array($params['items'] ?? null) ? $params['items'] : [];

        if ($orderId === '') {
            throw new RuntimeException('Order id is required.');
        }
        if (!in_array($action, ['partialReturn', 'exchange'], true)) {
            throw new RuntimeException('Invalid action. Must be partialReturn or exchange.');
        }
        if ($items === []) {
            throw new RuntimeException('At least one item must be selected.');
        }

        $refundAmount = (float) ($params['refundAmount'] ?? 0);
        $extraCollectionAmount = (float) ($params['extraCollectionAmount'] ?? 0);
        $accountId = trim((string) ($params['accountId'] ?? ''));
        $paymentMethod = trim((string) ($params['paymentMethod'] ?? ''));
        $categoryId = trim((string) ($params['categoryId'] ?? ''));
        $note = trim((string) ($params['note'] ?? ''));
        $recordedAt = $this->normalizeDateTimeInput((string) ($params['date'] ?? $this->database->nowUtc()));

        return $this->database->transaction(function () use ($actor, $orderId, $action, $items, $refundAmount, $extraCollectionAmount, $accountId, $paymentMethod, $categoryId, $note, $recordedAt): array {
            $orderRow = $this->database->fetchOne(
                'SELECT * FROM orders WHERE id = :id AND deleted_at IS NULL LIMIT 1 FOR UPDATE',
                [':id' => $orderId]
            );

            if ($orderRow === null) {
                throw new RuntimeException('Order not found.');
            }

            $createdBy = (string) ($orderRow['created_by'] ?? '');
            $actorRole = (string) ($actor['role'] ?? '');
            $hasPermission = $this->hasAdminAccess($actorRole)
                || $this->userHasScopedPermissionForRecord(
                    $actor, $createdBy,
                    'orders.processReturnExchangeOwn',
                    'orders.processReturnExchangeAny'
                );
            if (!$hasPermission) {
                throw new RuntimeException('You do not have permission to process returns/exchanges. Enable "Orders: Process Return/Exchange" in Settings → Permissions.');
            }
            if ($extraCollectionAmount > 0) {
                $this->assertUserCanManageOrderRecord($actor, $orderRow, 'orders.recordPaymentOwn', 'orders.recordPaymentAny', 'You do not have permission to record order payments.');
            }
            if ($refundAmount > 0) {
                $this->assertUserCanManageOrderRecord($actor, $orderRow, 'orders.recordRefundOwn', 'orders.recordRefundAny', 'You do not have permission to record order refunds.');
            }

            $currentStatus = trim((string) ($orderRow['status'] ?? ''));
            if (!in_array($currentStatus, ['Completed', 'Picked', 'Returned', 'Exchange delivered', 'Exchange picked'], true)) {
                throw new RuntimeException('Returns/exchanges can only be processed on Completed, Picked, Returned, Exchange delivered, or Exchange picked orders.');
            }

            $orderNumber = trim((string) ($orderRow['order_number'] ?? ''));
            $customerId = trim((string) ($orderRow['customer_id'] ?? ''));
            $beforeUndoEffects = $this->orderUndoEffectIds($orderId, $orderNumber);
            $previousItems = $this->jsonDecodeList($orderRow['items'] ?? []);
            $previousPaidAmount = (float) ($orderRow['paid_amount'] ?? 0);
            $previousTotal = (float) ($orderRow['total'] ?? 0);

            // Refund is only possible if customer has paid something
            if ($refundAmount > 0 && $previousPaidAmount <= 0) {
                $refundAmount = 0;
            }

            // Account is required when money moves
            if (($refundAmount > 0 || $extraCollectionAmount > 0) && $accountId === '') {
                throw new RuntimeException('Account is required when a refund or collection is involved.');
            }

            $localRecordedAt = (new \DateTimeImmutable($recordedAt, new \DateTimeZone('UTC')))
                ->setTimezone(new \DateTimeZone($this->config->timezone()));
            $dateLabel = $localRecordedAt->format('j M Y');
            $timeLabel = $localRecordedAt->format('h:i A');
            $actorName = trim((string) ($actor['name'] ?? 'System'));

            // Build updated items with return/exchange tracking
            $updatedItems = $previousItems;
            $returnedItemDescriptions = [];
            $exchangedItemDescriptions = [];
            $totalReturnValue = 0.0;
            $discountEligibleReturnValue = 0.0;
            $replacementValue = 0.0;
            $stockDeltas = [];
            $processedSelections = 0;
            $discountEligibleSubtotal = 0.0;
            foreach ($previousItems as $previousItem) {
                $isDiscountEligible = !array_key_exists('discountEligible', $previousItem)
                    || (bool) $previousItem['discountEligible'];
                if (!$isDiscountEligible) continue;
                $activeQty = max(
                    0,
                    (int) ($previousItem['quantity'] ?? 0)
                    - (int) ($previousItem['returnedQty'] ?? 0)
                    - (int) ($previousItem['exchangedQty'] ?? 0)
                );
                $discountEligibleSubtotal += max(0.0, (float) ($previousItem['rate'] ?? 0)) * $activeQty;
            }

            foreach ($items as $itemSelection) {
                $productId = trim((string) ($itemSelection['productId'] ?? ''));
                $itemAction = trim((string) ($itemSelection['action'] ?? 'keep'));
                $returnQty = (int) ($itemSelection['returnQty'] ?? 0);
                $replacementItems = is_array($itemSelection['replacementItems'] ?? null) ? $itemSelection['replacementItems'] : [];

                if ($itemAction === 'keep' || $returnQty <= 0) {
                    continue;
                }
                if ($action === 'partialReturn' && $itemAction !== 'return') {
                    throw new RuntimeException('Partial returns may only contain return items.');
                }
                if ($action === 'exchange' && $itemAction !== 'exchange') {
                    throw new RuntimeException('Exchanges may only contain exchange items.');
                }

                // A product can appear on more than one line. Prefer the stable
                // source line supplied by the UI and retain a safe legacy fallback.
                $itemIndex = array_key_exists('lineIndex', $itemSelection) ? (int) $itemSelection['lineIndex'] : -1;
                if (!isset($updatedItems[$itemIndex]) || trim((string) ($updatedItems[$itemIndex]['productId'] ?? '')) !== $productId) {
                    $itemIndex = -1;
                    foreach ($updatedItems as $idx => $item) {
                        $activeQty = max(0, (int) ($item['quantity'] ?? 0) - (int) ($item['returnedQty'] ?? 0) - (int) ($item['exchangedQty'] ?? 0));
                        if (trim((string) ($item['productId'] ?? '')) === $productId && $activeQty > 0) {
                            $itemIndex = $idx;
                            break;
                        }
                    }
                }
                if ($itemIndex < 0) {
                    throw new RuntimeException('A selected order item is no longer available. Refresh and try again.');
                }

                $originalItem = $updatedItems[$itemIndex];
                $originalQty = (int) ($originalItem['quantity'] ?? 0);
                $currentReturnedQty = (int) ($originalItem['returnedQty'] ?? 0);
                $currentExchangedQty = (int) ($originalItem['exchangedQty'] ?? 0);
                $activeQty = max(0, $originalQty - $currentReturnedQty - $currentExchangedQty);
                $rate = (float) ($originalItem['rate'] ?? 0);
                $productName = trim((string) ($originalItem['productName'] ?? 'Unknown'));

                if ($returnQty > $activeQty) {
                    throw new RuntimeException("Only {$activeQty} unit(s) of {$productName} remain available to return or exchange.");
                }
                $effectiveReturnQty = $returnQty;
                $returnValue = $rate * $effectiveReturnQty;
                $totalReturnValue += $returnValue;
                $isDiscountEligible = !array_key_exists('discountEligible', $originalItem)
                    || (bool) $originalItem['discountEligible'];
                if ($isDiscountEligible) {
                    $discountEligibleReturnValue += $returnValue;
                }
                $stockDeltas[$productId] = ($stockDeltas[$productId] ?? 0) + $effectiveReturnQty;
                $processedSelections++;

                // Update the item with return/exchange tracking
                if ($itemAction === 'return') {
                    $updatedItems[$itemIndex]['returnedQty'] = $currentReturnedQty + $effectiveReturnQty;
                    $returnedItemDescriptions[] = "{$productName} ×{$effectiveReturnQty}";
                } elseif ($itemAction === 'exchange') {
                    $updatedItems[$itemIndex]['exchangedQty'] = $currentExchangedQty + $effectiveReturnQty;

                    if ($replacementItems === []) {
                        throw new RuntimeException("Choose at least one replacement item for {$productName}.");
                    }

                    $existingExchanges = is_array($originalItem['exchangedWith'] ?? null) ? $originalItem['exchangedWith'] : [];
                    foreach ($replacementItems as $rep) {
                        $repProductId = trim((string) ($rep['productId'] ?? ''));
                        $repQty = (int) ($rep['quantity'] ?? 0);
                        $repRate = round((float) ($rep['rate'] ?? 0), 2);
                        if ($repProductId === '' || $repQty <= 0 || $repRate < 0) {
                            throw new RuntimeException('Replacement items must have a valid product, quantity, and rate.');
                        }
                        $productRow = $this->database->fetchOne(
                            'SELECT id, name FROM products WHERE id = :id AND deleted_at IS NULL LIMIT 1',
                            [':id' => $repProductId]
                        );
                        if ($productRow === null) {
                            throw new RuntimeException('A selected replacement product is no longer available.');
                        }
                        $repAmount = round($repRate * $repQty, 2);
                        $normalizedReplacement = [
                            'productId' => $repProductId,
                            'productName' => trim((string) ($productRow['name'] ?? $repProductId)),
                            'quantity' => $repQty,
                            'rate' => $repRate,
                            'amount' => $repAmount,
                            'discountEligible' => false,
                            'isExchangeReplacement' => true,
                        ];
                        $existingExchanges[] = $normalizedReplacement;
                        $updatedItems[] = $normalizedReplacement;
                        $replacementValue += $repAmount;
                        $stockDeltas[$repProductId] = ($stockDeltas[$repProductId] ?? 0) - $repQty;
                    }
                    $updatedItems[$itemIndex]['exchangedWith'] = $existingExchanges;

                    $repNames = array_map(function ($r) {
                        return trim((string) ($r['productName'] ?? '')) . ' ×' . (int) ($r['quantity'] ?? 1);
                    }, $replacementItems);
                    $exchangedItemDescriptions[] = "{$productName} ×{$effectiveReturnQty} → " . implode(', ', $repNames);
                }
            }

            if ($processedSelections === 0) {
                throw new RuntimeException('No valid return or exchange quantity was selected.');
            }

            // Resolve the net stock change atomically. Missing products and
            // insufficient replacement stock are explicit errors.
            $stockUpdates = $this->resolveProductStockUpdates(
                array_filter($stockDeltas, static fn(int $delta): bool => $delta !== 0),
                'order return/exchange'
            );
            $this->applyResolvedProductStockUpdates($stockUpdates);

            $originalSubtotal = (float) ($orderRow['subtotal'] ?? 0);
            $originalDiscount = (float) ($orderRow['discount'] ?? 0);
            $shipping = (float) ($orderRow['shipping'] ?? 0);

            $adjustment = $this->calculateReturnAdjustment(
                $originalSubtotal,
                $originalDiscount,
                $shipping,
                $previousPaidAmount,
                $totalReturnValue,
                $replacementValue,
                $discountEligibleSubtotal,
                $discountEligibleReturnValue
            );
            $newSubtotal = $adjustment['newSubtotal'];
            $newDiscount = $adjustment['newDiscount'];
            $newTotal = $adjustment['newTotal'];

            $effectiveRefund = min(max(0.0, $refundAmount), $adjustment['maxRefund']);
            $effectiveCollection = min(max(0.0, $extraCollectionAmount), $adjustment['maxCollection']);
            if ($effectiveRefund > 0 && $effectiveCollection > 0) {
                throw new RuntimeException('A return/exchange cannot record a refund and an extra collection at the same time.');
            }
            $newPaidAmount = max(0.0, $previousPaidAmount - $effectiveRefund + $effectiveCollection);
            $createdTransactions = [];

            $systemDefaults = $this->database->fetchOne(
                'SELECT default_payment_method, income_category_id, expense_category_id FROM system_defaults LIMIT 1'
            ) ?? [];
            $effectivePaymentMethod = $paymentMethod !== ''
                ? $paymentMethod
                : (trim((string) ($systemDefaults['default_payment_method'] ?? '')) ?: 'Cash');
            if ($effectiveRefund > 0) {
                $refundCategory = $categoryId !== ''
                    ? $categoryId
                    : (trim((string) ($systemDefaults['expense_category_id'] ?? '')) ?: 'expense_other');
                $createdTransactions[] = $this->createTransactionRecord([
                    'date' => $recordedAt,
                    'type' => 'Expense',
                    'category' => $refundCategory,
                    'accountId' => $accountId,
                    'amount' => $effectiveRefund,
                    'description' => "Return/exchange refund for Order #{$orderNumber}",
                    'referenceId' => $orderId,
                    'contactId' => $customerId,
                    'paymentMethod' => $effectivePaymentMethod,
                    'history' => [],
                ], (string) $actor['id'], $actor);
            }
            if ($effectiveCollection > 0) {
                $collectionCategory = $categoryId !== ''
                    ? $categoryId
                    : (trim((string) ($systemDefaults['income_category_id'] ?? '')) ?: 'income_sales');
                $createdTransactions[] = $this->createTransactionRecord([
                    'date' => $recordedAt,
                    'type' => 'Income',
                    'category' => $collectionCategory,
                    'accountId' => $accountId,
                    'amount' => $effectiveCollection,
                    'description' => "Exchange collection for Order #{$orderNumber}",
                    'referenceId' => $orderId,
                    'contactId' => $customerId,
                    'paymentMethod' => $effectivePaymentMethod,
                    'history' => [],
                ], (string) $actor['id'], $actor);
            }

            // Build history entry
            $history = $this->jsonDecodeAssoc($orderRow['history'] ?? []);
            $historyLines = [];
            if ($returnedItemDescriptions !== []) {
                $historyLines[] = 'Returned: ' . implode(', ', $returnedItemDescriptions);
            }
            if ($exchangedItemDescriptions !== []) {
                $historyLines[] = 'Exchanged: ' . implode(', ', $exchangedItemDescriptions);
            }
            if ($effectiveRefund > 0) {
                $historyLines[] = 'Refunded: ' . $this->formatMoney($effectiveRefund);
            }
            if ($effectiveCollection > 0) {
                $historyLines[] = 'Collected: ' . $this->formatMoney($effectiveCollection);
            }
            if ($note !== '') {
                $historyLines[] = 'Note: ' . $note;
            }

            $actionLabel = match ($action) {
                'partialReturn' => 'Partial return',
                'exchange' => 'Exchange',
                default => 'Return/Exchange',
            };
            $history['returnExchange'] = $this->appendHistoryText(
                (string) ($history['returnExchange'] ?? ''),
                trim(
                "{$actionLabel} processed by {$actorName} on {$dateLabel} at {$timeLabel}. "
                . implode('. ', $historyLines)
                )
            );

            if ($action === 'exchange') {
                $history['exchangeProcessing'] = $this->appendHistoryText(
                    (string) ($history['exchangeProcessing'] ?? ''),
                    "Exchange processing started by {$actorName} on {$dateLabel} at {$timeLabel}."
                );
            }

            // Update the order — set status based on action and current status
            $isExchangeOrder = str_starts_with($currentStatus, 'Exchange ');
            $hasActiveItems = false;
            foreach ($updatedItems as $updatedItem) {
                $activeQty = max(
                    0,
                    (int) ($updatedItem['quantity'] ?? 0)
                    - (int) ($updatedItem['returnedQty'] ?? 0)
                    - (int) ($updatedItem['exchangedQty'] ?? 0)
                );
                if ($activeQty > 0) {
                    $hasActiveItems = true;
                    break;
                }
            }
            if ($action === 'exchange') {
                $nextStatus = 'Exchange processing';
            } elseif (!$hasActiveItems) {
                $nextStatus = $isExchangeOrder ? 'Exchange returned' : 'Returned';
                $history[$isExchangeOrder ? 'exchangeReturned' : 'returned'] =
                    "Fully returned by {$actorName} on {$dateLabel} at {$timeLabel}.";
            } elseif ($action === 'partialReturn' && $isExchangeOrder) {
                $nextStatus = 'Exchange returned';
                $history['exchangeReturned'] = "Exchange returned by {$actorName} on {$dateLabel} at {$timeLabel}.";
            } else {
                $nextStatus = null;
            }
            $payload = [
                'items' => $this->jsonEncode($updatedItems),
                'subtotal' => $this->formatMoney($newSubtotal),
                'discount' => $this->formatMoney($newDiscount),
                'total' => $this->formatMoney($newTotal),
                'paid_amount' => $this->formatMoney($newPaidAmount),
                'history' => $this->jsonEncode($history),
            ];
            if ($nextStatus !== null) {
                $payload['status'] = $nextStatus;
                if ($nextStatus !== $currentStatus) {
                    $payload['status_changed_at'] = $recordedAt;
                }
                $statusTimestampColumnMap = [
                    'Returned' => 'returned_at',
                    'Exchange returned' => 'exchange_returned_at',
                    'Exchange processing' => 'exchange_processing_at',
                ];
                $statusCol = $statusTimestampColumnMap[$nextStatus] ?? null;
                if ($statusCol) {
                    $payload[$statusCol] = $recordedAt;
                }
            }
            $this->touchUpdate('orders', $orderId, $payload);
            $freshForCogs = $this->database->fetchOne('SELECT * FROM orders WHERE id = :id LIMIT 1 FOR UPDATE', [':id' => $orderId]);
            if ($freshForCogs !== null) $this->syncOrderPurchasePriceCogs($actor, $freshForCogs);

            // Sync customer summary
            $this->syncCustomerOrderSummaries([$customerId]);

            // Reload and return
            $row = $this->fetchOrderRowById($orderId);
            if ($row === null) {
                throw new RuntimeException('Updated order could not be loaded.');
            }

            if ($nextStatus !== null && $nextStatus !== $currentStatus) {
                $this->syncWalletCreditForOrder([
                    'id' => $orderId,
                    'createdBy' => (string) ($row['created_by'] ?? $orderRow['created_by'] ?? ''),
                    'status' => (string) ($row['status'] ?? $nextStatus),
                    'orderNumber' => $orderNumber,
                    'orderDate' => (string) ($orderRow['order_date'] ?? ''),
                    'createdAt' => $this->toIso($orderRow['created_at'] ?? null),
                ]);
            }

            $afterOrderRow = $this->database->fetchOne(
                'SELECT * FROM orders WHERE id = :id LIMIT 1',
                [':id' => $orderId]
            );
            if ($afterOrderRow !== null) {
                $this->recordOrderUndoEvent(
                    $orderRow,
                    $afterOrderRow,
                    $action === 'exchange' ? 'process_order_exchange' : 'process_order_return',
                    (string) ($actor['id'] ?? ''),
                    $stockUpdates,
                    $beforeUndoEffects
                );
            }

            $order = $this->mapOrder($row);
            $pendingTransactionIds = array_values(array_map(
                static fn(array $t): string => (string) ($t['id'] ?? ''),
                array_filter($createdTransactions, static fn(array $t): bool => (string) ($t['approvalStatus'] ?? 'approved') === 'pending')
            ));
            $order['pendingTransactionCount'] = count($pendingTransactionIds);
            $order['pendingTransactionIds'] = $pendingTransactionIds;

            return $order;
        });
    }

    /**
     * Confirm a partially delivered order. The user selects which items were
     * returned and this finalizes the financial transactions:
     * - COGS expense for delivered items (total COGS minus returned items COGS)
     * - Shipping cost expense
     * - COD income (collected amount)
     */
    public function confirmPartialDelivery(array $params): array
    {
        $actor = $this->currentUser();
        $orderId = trim((string) ($params['orderId'] ?? ''));
        $returnedItems = is_array($params['returnedItems'] ?? null) ? $params['returnedItems'] : [];

        if ($orderId === '') {
            throw new RuntimeException('Order id is required.');
        }

        $accountId = trim((string) ($params['accountId'] ?? ''));
        $paymentMethod = trim((string) ($params['paymentMethod'] ?? ''));
        $categoryId = trim((string) ($params['categoryId'] ?? ''));
        $note = trim((string) ($params['note'] ?? ''));
        $recordedAt = $this->normalizeDateTimeInput((string) ($params['date'] ?? $this->database->nowUtc()));
        $receivedAmount = (float) ($params['receivedAmount'] ?? 0);

        return $this->database->transaction(function () use (
            $actor,
            $orderId,
            $returnedItems,
            $accountId,
            $paymentMethod,
            $categoryId,
            $note,
            $recordedAt,
            $receivedAmount
        ): array {
            $orderRow = $this->database->fetchOne(
                'SELECT * FROM orders WHERE id = :id AND deleted_at IS NULL LIMIT 1 FOR UPDATE',
                [':id' => $orderId]
            );

            if ($orderRow === null) {
                throw new RuntimeException('Order not found.');
            }

            $currentStatus = trim((string) ($orderRow['status'] ?? ''));
            if (!in_array($currentStatus, ['partially_delivered', 'pending_partial'], true)) {
                throw new RuntimeException('Only partially delivered orders can be confirmed.');
            }

            $this->assertUserCanManageOrderRecord(
                $actor,
                $orderRow,
                'orders.markCompletedOwn',
                'orders.markCompletedAny',
                'You do not have permission to confirm partial delivery.'
            );

            $orderNumber = trim((string) ($orderRow['order_number'] ?? ''));
            $customerId = trim((string) ($orderRow['customer_id'] ?? ''));
            $previousItems = $this->jsonDecodeList($orderRow['items'] ?? []);
            $totalCogsDeferred = (float) ($orderRow['partial_cogs_amount'] ?? 0);
            $totalShippingDeferred = (float) ($orderRow['partial_shipping_amount'] ?? 0);
            $totalCodDeferred = (float) ($orderRow['partial_cod_amount'] ?? 0);
            $orderTotal = (float) ($orderRow['total'] ?? 0);
            $paidAmount = (float) ($orderRow['paid_amount'] ?? 0);
            $beforeUndoEffects = $this->orderUndoEffectIds($orderId, $orderNumber);

            $systemDefaults = $this->database->fetchOne(
                'SELECT default_account_id, default_payment_method, income_category_id, expense_category_id FROM system_defaults LIMIT 1'
            ) ?? [];
            $defaultPaymentMethod = trim((string) ($systemDefaults['default_payment_method'] ?? 'Cash')) ?: 'Cash';
            $incomeCategoryId = trim((string) ($systemDefaults['income_category_id'] ?? 'income_sales')) ?: 'income_sales';
            $defaultAccountId = trim((string) ($systemDefaults['default_account_id'] ?? ''));
            if ($defaultAccountId === '') {
                $fallbackAccount = $this->database->fetchOne('SELECT id FROM accounts ORDER BY created_at ASC, id ASC LIMIT 1');
                $defaultAccountId = trim((string) ($fallbackAccount['id'] ?? ''));
            }

            $effectiveAccountId = $accountId !== '' ? $accountId : $defaultAccountId;
            $effectivePaymentMethod = $paymentMethod !== '' ? $paymentMethod : $defaultPaymentMethod;
            $effectiveCategoryId = $categoryId !== '' ? $categoryId : $incomeCategoryId;

            $localRecordedAt = (new \DateTimeImmutable($recordedAt, new \DateTimeZone('UTC')))
                ->setTimezone(new \DateTimeZone($this->config->timezone()));
            $dateLabel = $localRecordedAt->format('j M Y');
            $timeLabel = $localRecordedAt->format('h:i A');
            $actorName = trim((string) ($actor['name'] ?? 'System'));

            // Calculate COGS for returned items to deduct from the deferred total
            $returnedCogsDeduction = 0.0;
            foreach ($returnedItems as $returnedItem) {
                $productId = trim((string) ($returnedItem['productId'] ?? ''));
                $returnQty = (int) ($returnedItem['returnQty'] ?? 0);
                if ($productId === '' || $returnQty <= 0) continue;

                $product = $this->database->fetchOne(
                    'SELECT purchase_price FROM products WHERE id = :id LIMIT 1',
                    [':id' => $productId]
                );
                $purchasePrice = max(0.0, (float) ($product['purchase_price'] ?? 0));
                $returnedCogsDeduction += round($purchasePrice * $returnQty, 2);
            }

            $deliveredCogs = max(0.0, round($totalCogsDeferred - $returnedCogsDeduction, 2));

            // Calculate delivered item value (for COD/collection proportion)
            $totalItemValue = 0.0;
            $returnedItemValue = 0.0;
            foreach ($previousItems as $item) {
                $rate = max(0.0, (float) ($item['rate'] ?? 0));
                $qty = (int) ($item['quantity'] ?? 0);
                $totalItemValue += $rate * $qty;
                foreach ($returnedItems as $ri) {
                    if (trim((string) ($ri['productId'] ?? '')) === trim((string) ($item['productId'] ?? ''))) {
                        $returnedItemValue += $rate * (int) ($ri['returnQty'] ?? 0);
                    }
                }
            }
            $deliveredItemValue = max(0.0, $totalItemValue - $returnedItemValue);
            $codIncome = $receivedAmount > 0
                ? $receivedAmount
                : ($totalItemValue > 0
                    ? round($totalCodDeferred * ($deliveredItemValue / $totalItemValue), 2)
                    : 0.0);

            $createdTransactions = [];

            // 1. COGS expense for delivered items (only when purchase-price COGS is enabled)
            if ($this->purchasePriceCogsEnabled() && $deliveredCogs > 0 && $effectiveAccountId !== '') {
                $createdTransactions[] = $this->createTransactionRecord([
                    'date' => $recordedAt,
                    'type' => 'Expense',
                    'category' => 'expense_purchases',
                    'accountId' => $effectiveAccountId,
                    'amount' => $deliveredCogs,
                    'description' => "COGS for partially delivered Order #{$orderNumber}",
                    'referenceId' => $orderId,
                    'contactId' => $customerId,
                    'paymentMethod' => $effectivePaymentMethod,
                    'history' => [],
                ], (string) $actor['id'], $actor);
            }

            // 2. Shipping cost expense. When the automatic courier shipping
            // expense for the webhook charge already exists
            // (automatically_deduct_shipping_costs enabled), the fee was booked
            // when the partial-delivery webhook arrived; skip the duplicate.
            $automaticShippingExpenseRecorded = $this->tableExists('courier_order_charges')
                && $this->database->fetchOne(
                    'SELECT id FROM courier_order_charges
                     WHERE order_id = :order_id AND expense_transaction_id IS NOT NULL AND expense_transaction_id <> \'\'
                     LIMIT 1',
                    [':order_id' => $orderId]
                ) !== null;
            if (!$automaticShippingExpenseRecorded && $this->tableExists('courier_order_charges')) {
                $storedCharge = $this->database->fetchOne(
                    "SELECT * FROM courier_order_charges
                     WHERE order_id = :order_id AND expense_status <> 'recorded'
                     ORDER BY updated_at DESC, created_at DESC
                     LIMIT 1 FOR UPDATE",
                    [':order_id' => $orderId]
                );
                if ($storedCharge !== null && trim((string) ($storedCharge['id'] ?? '')) !== '') {
                    $automaticExpense = $this->recordAutomaticCourierExpenseForOrder(
                        $actor,
                        $orderId,
                        (string) $storedCharge['id'],
                        (string) $storedCharge['provider'],
                        $recordedAt
                    );
                    if ($automaticExpense !== null) {
                        $createdTransactions[] = $automaticExpense;
                    }
                }
            }
            $autoDeductEnabled = (bool) ((
                $this->database->fetchOne('SELECT automatically_deduct_shipping_costs FROM courier_settings LIMIT 1')
                ?? []
            )['automatically_deduct_shipping_costs'] ?? false);
            if ($autoDeductEnabled && $totalShippingDeferred > 0 && $effectiveAccountId !== '' && !$automaticShippingExpenseRecorded) {
                $alreadyRecordedShipping = !empty(array_filter(
                    $createdTransactions,
                    fn(array $t): bool => ($t['type'] ?? '') === 'Expense'
                        && ($t['category'] ?? '') === 'Courier Shipping Cost'
                        && ($t['referenceId'] ?? '') === $orderId
                ));
                if (!$alreadyRecordedShipping) {
                    $createdTransactions[] = $this->createTransactionRecord([
                        'date' => $recordedAt,
                        'type' => 'Expense',
                        'category' => 'Courier Shipping Cost',
                        'accountId' => $effectiveAccountId,
                        'amount' => $totalShippingDeferred,
                        'description' => "Courier shipping cost for partially delivered Order #{$orderNumber}",
                        'referenceId' => $orderId,
                        'contactId' => $customerId,
                        'paymentMethod' => $defaultPaymentMethod,
                        'history' => [],
                    ], (string) $actor['id'], $actor);
                }
            }

            // 3. COD income (collected amount proportional to delivered items)
            if ($codIncome > 0 && $effectiveAccountId !== '') {
                $createdTransactions[] = $this->createTransactionRecord([
                    'date' => $recordedAt,
                    'type' => 'Income',
                    'category' => $effectiveCategoryId,
                    'accountId' => $effectiveAccountId,
                    'amount' => $codIncome,
                    'description' => "COD collection for partially delivered Order #{$orderNumber}",
                    'referenceId' => $orderId,
                    'contactId' => $customerId,
                    'paymentMethod' => $effectivePaymentMethod,
                    'history' => [],
                ], (string) $actor['id'], $actor);
                $paidAmount += $codIncome;
            }

            // Update items with returned quantities
            $updatedItems = $previousItems;
            foreach ($returnedItems as $ri) {
                $productId = trim((string) ($ri['productId'] ?? ''));
                $returnQty = (int) ($ri['returnQty'] ?? 0);
                if ($productId === '' || $returnQty <= 0) continue;
                foreach ($updatedItems as &$item) {
                    if (trim((string) ($item['productId'] ?? '')) === $productId) {
                        $item['returnedQty'] = (int) ($item['returnedQty'] ?? 0) + $returnQty;
                        break;
                    }
                }
                unset($item);
            }

            $history = $this->jsonDecodeAssoc($orderRow['history'] ?? []);
            $returnedDescriptions = [];
            foreach ($returnedItems as $ri) {
                $productId = trim((string) ($ri['productId'] ?? ''));
                $returnQty = (int) ($ri['returnQty'] ?? 0);
                if ($productId === '' || $returnQty <= 0) continue;
                foreach ($previousItems as $item) {
                    if (trim((string) ($item['productId'] ?? '')) === $productId) {
                        $returnedDescriptions[] = trim((string) ($item['productName'] ?? 'Unknown')) . " x{$returnQty}";
                        break;
                    }
                }
            }

            $history['partialDeliveryConfirmed'] = sprintf(
                'Partial delivery confirmed by %s on %s at %s. Delivered COGS: %s. Shipping: %s. COD: %s.%s%s',
                $actorName,
                $dateLabel,
                $timeLabel,
                $this->formatMoney($deliveredCogs),
                $this->formatMoney($totalShippingDeferred),
                $this->formatMoney($codIncome),
                $returnedDescriptions !== [] ? ' Returned: ' . implode(', ', $returnedDescriptions) . '.' : '',
                $note !== '' ? ' Note: ' . $note : ''
            );

            if ($codIncome > 0) {
                $history['payment'] = $this->appendHistoryText(
                    (string) ($history['payment'] ?? ''),
                    'COD collection recorded: ' . $this->formatMoney($codIncome) . '.'
                );
            }
            if ($deliveredCogs > 0 || $totalShippingDeferred > 0) {
                $expenseParts = [];
                if ($deliveredCogs > 0) $expenseParts[] = 'COGS: ' . $this->formatMoney($deliveredCogs);
                if ($totalShippingDeferred > 0) $expenseParts[] = 'Shipping: ' . $this->formatMoney($totalShippingDeferred);
                $history['expense'] = $this->appendHistoryText(
                    (string) ($history['expense'] ?? ''),
                    'Partial delivery expenses recorded (' . implode(', ', $expenseParts) . ').'
                );
            }

            $payload = [
                'status' => 'partially_delivered',
                'status_changed_at' => $recordedAt,
                'items' => $this->jsonEncode($updatedItems),
                'paid_amount' => $this->formatMoney($paidAmount),
                'partial_delivery_action_required' => 0,
                'partial_cogs_amount' => 0,
                'partial_shipping_amount' => 0,
                'partial_cod_amount' => 0,
                'partial_delivered_at' => $recordedAt,
                'history' => $this->jsonEncode($history),
            ];

            $this->touchUpdate('orders', $orderId, $payload);

            $afterOrderRow = $this->database->fetchOne(
                'SELECT * FROM orders WHERE id = :id LIMIT 1',
                [':id' => $orderId]
            );
            if ($afterOrderRow !== null) {
                $this->recordOrderUndoEvent(
                    $orderRow,
                    $afterOrderRow,
                    'confirm_partial_delivery',
                    (string) ($actor['id'] ?? ''),
                    [],
                    $beforeUndoEffects
                );
            }

            $this->syncCustomerOrderSummaries([$customerId]);
            $this->syncWalletCreditForOrder([
                'id' => $orderId,
                'createdBy' => (string) ($orderRow['created_by'] ?? ''),
                'status' => 'partially_delivered',
                'orderNumber' => $orderNumber,
                'orderDate' => (string) ($orderRow['order_date'] ?? ''),
                'createdAt' => $this->toIso($orderRow['created_at'] ?? null),
            ]);

            $row = $this->fetchOrderRowById($orderId);
            if ($row === null) {
                throw new RuntimeException('Updated order could not be loaded.');
            }

            $order = $this->mapOrder($row);
            $pendingTransactionIds = array_values(array_map(
                static fn(array $t): string => (string) ($t['id'] ?? ''),
                array_filter($createdTransactions, static fn(array $t): bool => (string) ($t['approvalStatus'] ?? 'approved') === 'pending')
            ));
            $order['pendingTransactionCount'] = count($pendingTransactionIds);
            $order['pendingTransactionIds'] = $pendingTransactionIds;

            return $order;
        });
    }

    public function deleteOrder(array $params): array
    {
        $actor = $this->currentUser();
        $id = trim((string) ($params['id'] ?? ''));

        return $this->database->transaction(function () use ($actor, $id): array {
            $existingRow = $this->database->fetchOne(
                'SELECT * FROM orders WHERE id = :id AND deleted_at IS NULL LIMIT 1 FOR UPDATE',
                [':id' => $id]
            );

            if ($existingRow === null) {
                throw new RuntimeException('Order was not found or is already deleted.');
            }

            $this->assertUserCanManageOrderRecord(
                $actor,
                $existingRow,
                'orders.deleteOwn',
                'orders.deleteAny',
                'You do not have permission to delete this order.'
            );
            $deletedAt = $this->database->nowUtc();
            $relatedTransactions = $this->fetchOrderLinkedTransactionRows(
                $id,
                (string) ($existingRow['order_number'] ?? ''),
                'active'
            );

            $this->applyTransactionAccountEffect($relatedTransactions, 'revert');
            $this->softDeleteTransactionRowsByIds(
                array_map(static fn(array $row): string => (string) $row['id'], $relatedTransactions),
                $deletedAt,
                (string) $actor['id']
            );

            $this->ensureDeletedOrderWalletReversal([
                'id' => $id,
                'createdBy' => (string) ($existingRow['created_by'] ?? ''),
                'orderNumber' => (string) ($existingRow['order_number'] ?? ''),
                'orderDate' => (string) ($existingRow['order_date'] ?? ''),
                'createdAt' => $this->toIso($existingRow['created_at'] ?? null),
                'deletedBy' => (string) $actor['id'],
            ]);

            $this->database->execute(
                'UPDATE orders
                 SET deleted_at = :deleted_at, deleted_by = :deleted_by, updated_at = :updated_at
                 WHERE id = :id AND deleted_at IS NULL',
                [
                    ':deleted_at' => $deletedAt,
                    ':deleted_by' => (string) $actor['id'],
                    ':updated_at' => $deletedAt,
                    ':id' => $id,
                ]
            );
            $this->syncCustomerOrderSummaries([(string) ($existingRow['customer_id'] ?? '')]);

            return ['success' => true];
        });
    }

    public function fetchBillsPage(array $params): array
    {
        $pageSize = $this->pageSize($params);
        $offset = $this->pageOffset($params);
        $filters = is_array($params['filters'] ?? null) ? $params['filters'] : $params;
        $where = 'WHERE 1=1';
        $bindings = [];

        // Handle datetime filtering - either by createdAt or by status change datetime from history
        $statusHistoryField = $filters['statusHistoryField'] ?? null;
        $filterByStatusChange = !empty($filters['filterByStatusChange']);
        $fromFilter = null;
        $toFilter = null;

        // Bills have dedicated status-timestamp columns (processed/received/paid/
        // returned/cancelled in the bills_with_vendor_creator view), so status-change
        // filters compare directly against that column instead of re-parsing history
        // text on every request. The 'created' field maps to createdAt (no dedicated
        // column exists), which keeps On Hold / All Time filtering by createdAt.
        $billStatusHistoryColumnMap = [
            'processing' => 'processedAt',
            'received' => 'receivedAt',
            'paid' => 'paidAt',
            'returned' => 'returnedAt',
            'cancelled' => 'cancelledAt',
        ];
        $statusColumn = null;
        if ($filterByStatusChange && $statusHistoryField && $statusHistoryField !== 'created') {
            $statusColumn = $billStatusHistoryColumnMap[$statusHistoryField] ?? null;
        }

        $status = trim((string) ($filters['status'] ?? ''));
        if ($status !== '' && $status !== 'All') {
            $where .= ' AND status = :status';
            $bindings[':status'] = $status;
        }
        $this->appendEncodedTextFilter($where, $bindings, 'billNumber', trim((string) ($filters['billNumber'] ?? '')), 'bill_number');
        $this->appendEncodedTextFilter($where, $bindings, 'billNumber', trim((string) ($filters['billNumberNot'] ?? '')), 'bill_number_not', true);
        $this->appendEncodedTextFilter($where, $bindings, 'vendorName', trim((string) ($filters['vendorName'] ?? '')), 'vendor_name');
        $this->appendEncodedTextFilter($where, $bindings, 'vendorName', trim((string) ($filters['vendorNameNot'] ?? '')), 'vendor_name_not', true);
        $this->appendEncodedTextFilter($where, $bindings, 'vendorPhone', trim((string) ($filters['vendorPhone'] ?? '')), 'vendor_phone');
        $this->appendEncodedTextFilter($where, $bindings, 'vendorPhone', trim((string) ($filters['vendorPhoneNot'] ?? '')), 'vendor_phone_not', true);

        $finalStatusSql = "(CASE
            WHEN status = 'Returned' OR TRIM(COALESCE(JSON_UNQUOTE(JSON_EXTRACT(history, '$.returned')), '')) <> '' THEN 'Returned'
            WHEN status = 'Cancelled' OR TRIM(COALESCE(JSON_UNQUOTE(JSON_EXTRACT(history, '$.cancelled')), '')) <> '' THEN 'Cancelled'
            WHEN status IN ('Received', 'Paid') THEN 'Received'
            ELSE status
        END)";
        $billSettlementTotalSql = "(CASE
            WHEN {$finalStatusSql} = 'Cancelled' THEN 0
            WHEN {$finalStatusSql} = 'Returned'
                AND TRIM(COALESCE(JSON_UNQUOTE(JSON_EXTRACT(history, '$.return')), '')) = '' THEN 0
            ELSE total
        END)";
        $billStatus = trim((string) ($filters['billStatus'] ?? ''));
        if ($billStatus !== '') {
            $where .= " AND {$finalStatusSql} = :bill_status";
            $bindings[':bill_status'] = $billStatus;
        }
        $billStatusNot = trim((string) ($filters['billStatusNot'] ?? ''));
        if ($billStatusNot !== '') {
            $where .= " AND {$finalStatusSql} <> :bill_status_not";
            $bindings[':bill_status_not'] = $billStatusNot;
        }

        $paymentStatusSql = "(CASE
            WHEN paidAmount > {$billSettlementTotalSql} THEN 'Overpaid'
            WHEN paidAmount <= 0 AND LOWER(COALESCE(history, '')) LIKE '%refund%' THEN 'Refunded'
            WHEN {$billSettlementTotalSql} <= 0 THEN 'Paid'
            WHEN paidAmount <= 0 THEN 'Unpaid'
            WHEN paidAmount < {$billSettlementTotalSql} THEN 'Partially Paid'
            ELSE 'Paid'
        END)";
        $billPaymentStatus = trim((string) ($filters['paymentStatus'] ?? ''));
        if ($billPaymentStatus !== '') {
            $where .= " AND {$paymentStatusSql} = :bill_payment_status";
            $bindings[':bill_payment_status'] = $billPaymentStatus;
        }
        $billPaymentStatusNot = trim((string) ($filters['paymentStatusNot'] ?? ''));
        if ($billPaymentStatusNot !== '') {
            $where .= " AND {$paymentStatusSql} <> :bill_payment_status_not";
            $bindings[':bill_payment_status_not'] = $billPaymentStatusNot;
        }
        if (!empty($filters['from'])) {
            $fromFilter = $this->normalizeDateTimeInput((string) $filters['from']);
            if ($statusColumn) {
                // Filter by the status's own timestamp column (legacy rows without a
                // parseable history event keep a NULL column and are not matched).
                $where .= " AND {$statusColumn} IS NOT NULL AND {$statusColumn} >= :from";
                $bindings[':from'] = $fromFilter;
            } elseif (!$filterByStatusChange || !$statusHistoryField || $statusHistoryField === 'created') {
                $where .= ' AND createdAt >= :from';
                $bindings[':from'] = $fromFilter;
            }
        }
        if (!empty($filters['to'])) {
            $toFilter = $this->normalizeDateTimeInput((string) $filters['to']);
            if ($statusColumn) {
                $where .= " AND {$statusColumn} IS NOT NULL AND {$statusColumn} <= :to";
                $bindings[':to'] = $toFilter;
            } elseif (!$filterByStatusChange || !$statusHistoryField || $statusHistoryField === 'created') {
                $where .= ' AND createdAt <= :to';
                $bindings[':to'] = $toFilter;
            }
        }

        $search = trim((string) ($filters['search'] ?? ''));
        if ($search !== '') {
            $where .= " AND CONVERT(CONCAT_WS(' ',
                id, billNumber, billDate, vendorId, vendorName, vendorPhone, vendorAddress,
                createdBy, creatorName, status, items, CAST(subtotal AS CHAR), CAST(discount AS CHAR),
                CAST(shipping AS CHAR), CAST(total AS CHAR), CAST(paidAmount AS CHAR), notes, history, createdAt
            ) USING utf8mb4) COLLATE utf8mb4_unicode_ci LIKE :raw_bill_search ESCAPE '='";
            $bindings[':raw_bill_search'] = '%' . str_replace(['=', '%', '_'], ['==', '=%', '=_'], $search) . '%';
        }

        $createdByIds = is_array($filters['createdByIds'] ?? null) ? $filters['createdByIds'] : [];
        $createdByIds = array_values(array_filter(array_map('strval', $createdByIds), static fn(string $id): bool => trim($id) !== ''));
        if ($createdByIds !== []) {
            [$placeholders, $inBindings] = $this->inClause($createdByIds, 'created_by');
            $where .= ' AND createdBy IN (' . implode(', ', $placeholders) . ')';
            $bindings += $inBindings;
        }

        $createdByNotIds = is_array($filters['createdByNotIds'] ?? null) ? $filters['createdByNotIds'] : [];
        $createdByNotIds = array_values(array_filter(array_map('strval', $createdByNotIds), static fn(string $id): bool => trim($id) !== ''));
        if ($createdByNotIds !== []) {
            [$placeholders, $notBindings] = $this->inClause($createdByNotIds, 'bill_created_by_not');
            $where .= ' AND createdBy NOT IN (' . implode(', ', $placeholders) . ')';
            $bindings += $notBindings;
        }

        $countRow = $this->database->fetchOne("SELECT COUNT(*) AS count FROM bills_with_vendor_creator {$where}", $bindings);

        $rows = $this->database->fetchAll(
            "SELECT
                id,
                billNumber,
                billDate,
                vendorId,
                vendorName,
                vendorPhone,
                vendorAddress,
                createdBy,
                creatorName,
                status,
                total,
                history,
                paidAmount,
                createdAt,
                deletedAt,
                deletedBy
             FROM bills_with_vendor_creator
             {$where}
             ORDER BY createdAt DESC, id DESC
             LIMIT {$pageSize} OFFSET {$offset}",
            $bindings
        );

        return [
            'data' => array_map(fn(array $row): array => $this->mapBill($row), $rows),
            'count' => (int) ($countRow['count'] ?? 0),
        ];
    }

    public function fetchBills(array $params = []): array
    {
        $rows = $this->database->fetchAll('SELECT * FROM bills_with_vendor_creator ORDER BY createdAt DESC');
        return array_map(fn(array $row): array => $this->mapBill($row), $rows);
    }

    public function fetchBillsByVendorId(array $params): array
    {
        $vendorId = trim((string) ($params['vendorId'] ?? ''));
        if ($vendorId === '') {
            return [];
        }

        $rows = $this->database->fetchAll(
            'SELECT * FROM bills_with_vendor_creator WHERE vendorId = :vendor_id ORDER BY createdAt DESC',
            [':vendor_id' => $vendorId]
        );

        return array_map(fn(array $row): array => $this->mapBill($row), $rows);
    }

    public function fetchBillById(array $params): ?array
    {
        $row = $this->fetchBillRowById(trim((string) ($params['id'] ?? '')));
        return $row ? $this->mapBill($row) : null;
    }

    public function createBill(array $params): array
    {
        $actor = $this->currentUser();
        if (!$this->currentUserHasPermission('bills.create')) {
            throw new RuntimeException('You do not have permission to create bills.');
        }
        $id = $this->stringId($params['id'] ?? null);

        return $this->database->transaction(function () use ($actor, $id, $params): array {
            $allocation = $this->allocateBillNumber();
            $billDate = $this->normalizeDateOnly((string) ($params['billDate'] ?? '')) ?: gmdate('Y-m-d');
            $status = trim((string) ($params['status'] ?? 'On Hold'));
            $items = is_array($params['items'] ?? null) ? $params['items'] : [];
            $this->validateDocumentAmounts($params, $items, 'Bill');
            $stockUpdates = $this->applyBillStockTransition('', $status, [], $items);
            $now = $this->database->nowUtc();

            $initialStatusColumnMap = [
                'Processing' => 'processed_at',
                'Received' => 'received_at',
                'Paid' => 'paid_at',
                'Returned' => 'returned_at',
                'Cancelled' => 'cancelled_at',
            ];
            $initialStatusColumn = $initialStatusColumnMap[$status] ?? null;

            $this->database->execute(
                'INSERT INTO bills (
                    id, bill_number, bill_seq, bill_date, vendor_id, created_by, status, items,
                    subtotal, discount, shipping, total, paid_amount, notes, history,
                    processed_at, received_at, paid_at, returned_at, cancelled_at,
                    created_at, updated_at
                ) VALUES (
                    :id, :bill_number, :bill_seq, :bill_date, :vendor_id, :created_by, :status, :items,
                    :subtotal, :discount, :shipping, :total, :paid_amount, :notes, :history,
                    :processed_at, :received_at, :paid_at, :returned_at, :cancelled_at,
                    :created_at, :updated_at
                )',
                [
                    ':id' => $id,
                    ':bill_number' => $allocation['billNumber'],
                    ':bill_seq' => $allocation['next'],
                    ':bill_date' => $billDate,
                    ':vendor_id' => trim((string) ($params['vendorId'] ?? '')),
                    ':created_by' => (string) $actor['id'],
                    ':status' => $status,
                    ':items' => $this->jsonEncode($items),
                    ':subtotal' => $this->formatMoney($params['subtotal'] ?? 0),
                    ':discount' => $this->formatMoney($params['discount'] ?? 0),
                    ':shipping' => $this->formatMoney($params['shipping'] ?? 0),
                    ':total' => $this->formatMoney($params['total'] ?? 0),
                    ':paid_amount' => $this->formatMoney($params['paidAmount'] ?? 0),
                    ':notes' => $this->nullableString($params['notes'] ?? null),
                    ':history' => $this->jsonEncode($params['history'] ?? []),
                    ':processed_at' => $initialStatusColumn === 'processed_at' ? $now : null,
                    ':received_at' => $initialStatusColumn === 'received_at' ? $now : null,
                    ':paid_at' => $initialStatusColumn === 'paid_at' ? $now : null,
                    ':returned_at' => $initialStatusColumn === 'returned_at' ? $now : null,
                    ':cancelled_at' => $initialStatusColumn === 'cancelled_at' ? $now : null,
                    ':created_at' => $now,
                    ':updated_at' => $now,
                ]
            );

            $this->applyResolvedProductStockUpdates($stockUpdates);
            $this->syncVendorPurchaseSummaries([trim((string) ($params['vendorId'] ?? ''))]);
            $row = $this->fetchBillRowById($id);
            if ($row === null) {
                throw new RuntimeException('Created bill could not be loaded.');
            }

            $this->invalidateProfitLossCache();

            return $this->mapBill($row);
        });
    }

    public function updateBill(array $params): array
    {
        $actor = $this->currentUser();
        $id = trim((string) ($params['id'] ?? ''));
        $updates = is_array($params['updates'] ?? null) ? $params['updates'] : [];

        return $this->database->transaction(function () use ($actor, $id, $updates): array {
            $existingRow = $this->database->fetchOne(
                'SELECT * FROM bills WHERE id = :id AND deleted_at IS NULL LIMIT 1 FOR UPDATE',
                [':id' => $id]
            );

            if ($existingRow === null) {
                throw new RuntimeException('Bill not found.');
            }

            $this->assertUserCanUpdateBill($actor, $existingRow, $updates);

            $previousStatus = (string) ($existingRow['status'] ?? '');
            $previousItems = $this->jsonDecodeList($existingRow['items'] ?? []);
            $previousVendorId = (string) ($existingRow['vendor_id'] ?? '');
            $previousPaidAmount = (float) ($existingRow['paid_amount'] ?? 0);
            $billTotal = (float) ($existingRow['total'] ?? 0);
            $existingHistory = $this->jsonDecodeAssoc($existingRow['history'] ?? []);
            $isVoidedBeforeReceipt = $previousStatus === 'Cancelled'
                || ($previousStatus === 'Returned' && trim((string) ($existingHistory['return'] ?? '')) === '');
            $billSettlementTotal = $isVoidedBeforeReceipt ? 0.0 : $billTotal;
            $nextStatus = array_key_exists('status', $updates) ? trim((string) $updates['status']) : $previousStatus;
            $nextItems = array_key_exists('items', $updates) && is_array($updates['items']) ? $updates['items'] : $previousItems;
            $stockUpdates = [];

            if (array_key_exists('status', $updates) || array_key_exists('items', $updates)) {
                $stockUpdates = $this->applyBillStockTransition($previousStatus, $nextStatus, $previousItems, $nextItems);
            }

            $payload = [];
            if (array_key_exists('vendorId', $updates)) {
                $payload['vendor_id'] = trim((string) $updates['vendorId']);
            }
            if (array_key_exists('billDate', $updates)) {
                $payload['bill_date'] = $this->normalizeDateOnly((string) $updates['billDate']) ?: (string) $existingRow['bill_date'];
            }
            if (array_key_exists('billNumber', $updates)) {
                $payload['bill_number'] = trim((string) $updates['billNumber']);
            }
            if (array_key_exists('notes', $updates)) {
                $payload['notes'] = $this->nullableString($updates['notes']);
            }
            if (array_key_exists('status', $updates)) {
                $payload['status'] = $nextStatus;
            }
            if (array_key_exists('items', $updates)) {
                $payload['items'] = $this->jsonEncode($nextItems);
            }
            if (array_key_exists('subtotal', $updates)) {
                $payload['subtotal'] = $this->formatMoney($updates['subtotal']);
            }
            if (array_key_exists('discount', $updates)) {
                $payload['discount'] = $this->formatMoney($updates['discount']);
            }
            if (array_key_exists('shipping', $updates)) {
                $payload['shipping'] = $this->formatMoney($updates['shipping']);
            }
            if (array_key_exists('total', $updates)) {
                $payload['total'] = $this->formatMoney($updates['total']);
            }
            if (array_key_exists('paidAmount', $updates)) {
                $payload['paid_amount'] = $this->formatMoney($updates['paidAmount']);
            }
            if (array_key_exists('history', $updates)) {
                $payload['history'] = $this->jsonEncode($updates['history']);
                $this->applyBillStatusTimestampColumns($payload, $updates['history']);
            }

            $additionalExpenseAmount = round((float) ($updates['additionalExpenseAmount'] ?? 0), 2);
            $additionalExpenseCategoryId = trim((string) ($updates['additionalExpenseCategoryId'] ?? ''));
            if ($additionalExpenseAmount < 0) {
                throw new RuntimeException('Additional expense amount cannot be negative.');
            }
            if ($additionalExpenseAmount > 0) {
                if ($nextStatus !== 'Received') {
                    throw new RuntimeException('Additional delivery expenses can only be recorded while receiving a bill.');
                }
                if ($previousStatus === 'Received') {
                    throw new RuntimeException('This bill has already been received.');
                }
                if ($additionalExpenseCategoryId === '') {
                    throw new RuntimeException('An expense category is required when an additional delivery expense is recorded.');
                }
            }

            $createdTransactions = [];
            $paymentAmount = round((float) ($updates['paymentAmount'] ?? 0), 2);
            $refundAmount = round((float) ($updates['refundAmount'] ?? 0), 2);
            if ($paymentAmount > 0 && $refundAmount > 0) {
                throw new RuntimeException('Record either a bill payment or a vendor refund, not both.');
            }
            if ($paymentAmount > 0 || $refundAmount > 0) {
                $this->assertUserCanManageBillRecord(
                    $actor,
                    $existingRow,
                    $paymentAmount > 0 ? 'bills.recordPaymentOwn' : 'bills.recordRefundOwn',
                    $paymentAmount > 0 ? 'bills.recordPaymentAny' : 'bills.recordRefundAny',
                    $paymentAmount > 0 ? 'You do not have permission to record bill payments.' : 'You do not have permission to record bill refunds.'
                );
                $accountId = trim((string) ($updates['accountId'] ?? ''));
                if ($accountId === '') {
                    throw new RuntimeException('Select an account for this bill transaction.');
                }
                $recordedAt = $this->normalizeDateTimeInput((string) ($updates['transactionDate'] ?? $this->database->nowUtc()));
                $systemDefaults = $this->database->fetchOne(
                    'SELECT default_payment_method, expense_category_id, income_category_id FROM system_defaults LIMIT 1'
                ) ?? [];
                $paymentMethod = trim((string) ($updates['paymentMethod'] ?? ''))
                    ?: (trim((string) ($systemDefaults['default_payment_method'] ?? '')) ?: 'Cash');
                $billNumber = trim((string) ($existingRow['bill_number'] ?? ''));

                if ($paymentAmount > 0) {
                    if (in_array($previousStatus, ['Returned', 'Cancelled'], true)) {
                        throw new RuntimeException('Payments cannot be added to a returned or cancelled bill.');
                    }
                    $remainingDue = max(0.0, $billSettlementTotal - $previousPaidAmount);
                    if ($paymentAmount > $remainingDue) {
                        throw new RuntimeException('Bill payment cannot exceed the remaining due amount.');
                    }
                    $createdTransactions[] = $this->createTransactionRecord([
                        'date' => $recordedAt,
                        'type' => 'Expense',
                        'category' => trim((string) ($systemDefaults['expense_category_id'] ?? '')) ?: 'expense_purchases',
                        'accountId' => $accountId,
                        'amount' => $paymentAmount,
                        'description' => "Payment for Bill #{$billNumber}",
                        'referenceId' => $id,
                        'contactId' => $previousVendorId,
                        'paymentMethod' => $paymentMethod,
                        'history' => [],
                    ], (string) $actor['id'], $actor);
                    $payload['paid_amount'] = $this->formatMoney($previousPaidAmount + $paymentAmount);
                    if (trim((string) ($existingRow['payment_received_at'] ?? '')) === '') {
                        $payload['payment_received_at'] = $recordedAt;
                    }
                } else {
                    $maxRefund = max(0.0, $previousPaidAmount - $billSettlementTotal);
                    if ($refundAmount > $maxRefund) {
                        throw new RuntimeException('Vendor refund cannot exceed the bill overpayment.');
                    }
                    $createdTransactions[] = $this->createTransactionRecord([
                        'date' => $recordedAt,
                        'type' => 'Income',
                        'category' => trim((string) ($systemDefaults['income_category_id'] ?? '')) ?: 'income_other',
                        'accountId' => $accountId,
                        'amount' => $refundAmount,
                        'description' => "Vendor refund for Bill #{$billNumber}",
                        'referenceId' => $id,
                        'contactId' => $previousVendorId,
                        'paymentMethod' => $paymentMethod,
                        'history' => [],
                    ], (string) $actor['id'], $actor);
                    $payload['paid_amount'] = $this->formatMoney(max(0.0, $previousPaidAmount - $refundAmount));
                    if (trim((string) ($existingRow['refund_issued_at'] ?? '')) === '') {
                        $payload['refund_issued_at'] = $recordedAt;
                    }
                }
            }

            if ($additionalExpenseAmount > 0) {
                $systemDefaults = $this->database->fetchOne(
                    'SELECT default_account_id, default_payment_method FROM system_defaults LIMIT 1'
                ) ?? [];
                $additionalExpenseAccountId = trim((string) ($systemDefaults['default_account_id'] ?? ''));
                if ($additionalExpenseAccountId === '') {
                    $fallbackAccount = $this->database->fetchOne('SELECT id FROM accounts ORDER BY created_at ASC, id ASC LIMIT 1');
                    $additionalExpenseAccountId = trim((string) ($fallbackAccount['id'] ?? ''));
                }
                if ($additionalExpenseAccountId === '') {
                    throw new RuntimeException('Configure a default account before recording additional delivery expenses.');
                }
                $additionalExpensePaymentMethod = trim((string) ($systemDefaults['default_payment_method'] ?? '')) ?: 'Cash';
                $billNumber = trim((string) ($existingRow['bill_number'] ?? ''));
                $createdTransactions[] = $this->createTransactionRecord([
                    'date' => $this->database->nowUtc(),
                    'type' => 'Expense',
                    'category' => $additionalExpenseCategoryId,
                    'accountId' => $additionalExpenseAccountId,
                    'amount' => $additionalExpenseAmount,
                    'description' => "Additional delivery expense for Bill #{$billNumber}",
                    'referenceId' => $id,
                    'contactId' => $previousVendorId,
                    'paymentMethod' => $additionalExpensePaymentMethod,
                    'history' => [],
                ], (string) $actor['id'], $actor);
            }

            $this->touchUpdate('bills', $id, $payload);
            $this->applyResolvedProductStockUpdates($stockUpdates);
            $this->syncVendorPurchaseSummaries([
                $previousVendorId,
                (string) ($payload['vendor_id'] ?? $previousVendorId),
            ]);

            $row = $this->fetchBillRowById($id);
            if ($row === null) {
                throw new RuntimeException('Updated bill could not be loaded.');
            }

            $bill = $this->mapBill($row);
            $bill['pendingTransactionCount'] = count(array_filter(
                $createdTransactions,
                static fn(array $transaction): bool => (string) ($transaction['approvalStatus'] ?? 'approved') === 'pending'
            ));

            $this->invalidateProfitLossCache();

            return $bill;
        });
    }

    public function deleteBill(array $params): array
    {
        $actor = $this->currentUser();
        $id = trim((string) ($params['id'] ?? ''));

        return $this->database->transaction(function () use ($actor, $id): array {
            $existingRow = $this->database->fetchOne(
                'SELECT * FROM bills WHERE id = :id AND deleted_at IS NULL LIMIT 1 FOR UPDATE',
                [':id' => $id]
            );

            if ($existingRow === null) {
                throw new RuntimeException('Bill was not found or is already deleted.');
            }

            $this->assertUserCanManageBillRecord(
                $actor,
                $existingRow,
                'bills.deleteOwn',
                'bills.deleteAny',
                'You do not have permission to delete this bill.'
            );
            $deletedAt = $this->database->nowUtc();
            $relatedTransactions = $this->fetchBillLinkedTransactionRows($id, 'active');
            $this->applyTransactionAccountEffect($relatedTransactions, 'revert');
            $this->softDeleteTransactionRowsByIds(
                array_map(static fn(array $row): string => (string) $row['id'], $relatedTransactions),
                $deletedAt,
                (string) $actor['id']
            );

            $this->database->execute(
                'UPDATE bills
                 SET deleted_at = :deleted_at, deleted_by = :deleted_by, updated_at = :updated_at
                 WHERE id = :id AND deleted_at IS NULL',
                [
                    ':deleted_at' => $deletedAt,
                    ':deleted_by' => (string) $actor['id'],
                    ':updated_at' => $deletedAt,
                    ':id' => $id,
                ]
            );
            $this->syncVendorPurchaseSummaries([(string) ($existingRow['vendor_id'] ?? '')]);

            return ['success' => true];
        });
    }

    /**
     * Process partial return on a bill (return goods to vendor).
     */
    public function processBillReturn(array $params): array
    {
        $actor = $this->currentUser();
        $billId = trim((string) ($params['billId'] ?? ''));
        $items = is_array($params['items'] ?? null) ? $params['items'] : [];

        if ($billId === '') {
            throw new RuntimeException('Bill id is required.');
        }
        if ($items === []) {
            throw new RuntimeException('At least one item must be selected for return.');
        }

        $refundAmount = (float) ($params['refundAmount'] ?? 0);
        $accountId = trim((string) ($params['accountId'] ?? ''));
        $paymentMethod = trim((string) ($params['paymentMethod'] ?? ''));
        $categoryId = trim((string) ($params['categoryId'] ?? ''));
        $note = trim((string) ($params['note'] ?? ''));
        $recordedAt = $this->normalizeDateTimeInput((string) ($params['date'] ?? $this->database->nowUtc()));

        return $this->database->transaction(function () use ($actor, $billId, $items, $refundAmount, $accountId, $paymentMethod, $categoryId, $note, $recordedAt): array {
            $billRow = $this->database->fetchOne(
                'SELECT * FROM bills WHERE id = :id AND deleted_at IS NULL LIMIT 1 FOR UPDATE',
                [':id' => $billId]
            );

            if ($billRow === null) {
                throw new RuntimeException('Bill not found.');
            }

            $createdBy = (string) ($billRow['created_by'] ?? '');
            $actorRole = (string) ($actor['role'] ?? '');
            $hasPermission = $this->hasAdminAccess($actorRole)
                || $this->userHasScopedPermissionForRecord(
                    $actor, $createdBy,
                    'bills.processReturnOwn',
                    'bills.processReturnAny'
                );
            if (!$hasPermission) {
                throw new RuntimeException('You do not have permission to process bill returns. Enable "Bills: Process Return" in Settings → Permissions.');
            }
            if ($refundAmount > 0) {
                $this->assertUserCanManageBillRecord($actor, $billRow, 'bills.recordRefundOwn', 'bills.recordRefundAny', 'You do not have permission to record bill refunds.');
            }

            $currentStatus = trim((string) ($billRow['status'] ?? ''));
            if (!in_array($currentStatus, ['Received', 'Paid'], true)) {
                throw new RuntimeException('Receive the bill before returning stocked items to the vendor.');
            }

            $billNumber = trim((string) ($billRow['bill_number'] ?? ''));
            $vendorId = trim((string) ($billRow['vendor_id'] ?? ''));
            $previousItems = $this->jsonDecodeList($billRow['items'] ?? []);
            $previousPaidAmount = (float) ($billRow['paid_amount'] ?? 0);
            $previousTotal = (float) ($billRow['total'] ?? 0);

            $localRecordedAt = (new \DateTimeImmutable($recordedAt, new \DateTimeZone('UTC')))
                ->setTimezone(new \DateTimeZone($this->config->timezone()));
            $dateLabel = $localRecordedAt->format('j M Y');
            $timeLabel = $localRecordedAt->format('h:i A');
            $actorName = trim((string) ($actor['name'] ?? 'System'));

            // Build updated items with return tracking
            $updatedItems = $previousItems;
            $returnedItemDescriptions = [];
            $totalReturnValue = 0.0;
            $stockDeltas = [];
            $processedSelections = 0;

            foreach ($items as $itemSelection) {
                $productId = trim((string) ($itemSelection['productId'] ?? ''));
                $returnQty = (int) ($itemSelection['returnQty'] ?? 0);
                if ($returnQty <= 0) continue;

                $itemIndex = array_key_exists('lineIndex', $itemSelection) ? (int) $itemSelection['lineIndex'] : -1;
                if (!isset($updatedItems[$itemIndex]) || trim((string) ($updatedItems[$itemIndex]['productId'] ?? '')) !== $productId) {
                    $itemIndex = -1;
                    foreach ($updatedItems as $idx => $item) {
                        $activeQty = max(0, (int) ($item['quantity'] ?? 0) - (int) ($item['returnedQty'] ?? 0));
                        if (trim((string) ($item['productId'] ?? '')) === $productId && $activeQty > 0) {
                            $itemIndex = $idx;
                            break;
                        }
                    }
                }
                if ($itemIndex < 0) {
                    throw new RuntimeException('A selected bill item is no longer available. Refresh and try again.');
                }

                $originalItem = $updatedItems[$itemIndex];
                $originalQty = (int) ($originalItem['quantity'] ?? 0);
                $currentReturnedQty = (int) ($originalItem['returnedQty'] ?? 0);
                $activeQty = max(0, $originalQty - $currentReturnedQty);
                $rate = (float) ($originalItem['rate'] ?? 0);
                $productName = trim((string) ($originalItem['productName'] ?? 'Unknown'));

                if ($returnQty > $activeQty) {
                    throw new RuntimeException("Only {$activeQty} unit(s) of {$productName} remain available to return.");
                }
                $effectiveReturnQty = $returnQty;

                // Update item with return tracking
                $updatedItems[$itemIndex]['returnedQty'] = $currentReturnedQty + $effectiveReturnQty;

                $returnedItemDescriptions[] = "{$productName} ×{$effectiveReturnQty}";
                $totalReturnValue += $rate * $effectiveReturnQty;
                $stockDeltas[$productId] = ($stockDeltas[$productId] ?? 0) - $effectiveReturnQty;
                $processedSelections++;
            }

            if ($processedSelections === 0) {
                throw new RuntimeException('No valid return quantity was selected.');
            }
            $stockUpdates = $this->resolveProductStockUpdates($stockDeltas, 'bill return');
            $this->applyResolvedProductStockUpdates($stockUpdates);

            $originalSubtotal = (float) ($billRow['subtotal'] ?? 0);
            $originalDiscount = (float) ($billRow['discount'] ?? 0);
            $shipping = (float) ($billRow['shipping'] ?? 0);
            $adjustment = $this->calculateReturnAdjustment(
                $originalSubtotal,
                $originalDiscount,
                $shipping,
                $previousPaidAmount,
                $totalReturnValue
            );
            $newSubtotal = $adjustment['newSubtotal'];
            $newDiscount = $adjustment['newDiscount'];
            $newTotal = $adjustment['newTotal'];
            $effectiveRefund = min(max(0.0, $refundAmount), $adjustment['maxRefund']);
            if ($effectiveRefund > 0 && $accountId === '') {
                throw new RuntimeException('Select the account that received the vendor refund.');
            }
            $newPaidAmount = max(0.0, $previousPaidAmount - $effectiveRefund);

            // Create refund transaction (income - vendor refunding us)
            $systemDefaults = $this->database->fetchOne(
                'SELECT default_payment_method, income_category_id FROM system_defaults LIMIT 1'
            ) ?? [];
            $defaultPaymentMethod = trim((string) ($systemDefaults['default_payment_method'] ?? 'Cash')) ?: 'Cash';
            $incomeCategoryId = trim((string) ($systemDefaults['income_category_id'] ?? 'income_sales')) ?: 'income_sales';
            $effectivePaymentMethod = $paymentMethod ?: $defaultPaymentMethod;

            if ($effectiveRefund > 0) {
                    $this->createTransactionRecord([
                        'date' => $recordedAt,
                        'type' => 'Income',
                        'category' => $incomeCategoryId,
                        'accountId' => $accountId,
                        'amount' => $effectiveRefund,
                        'description' => "Vendor return refund for Bill #{$billNumber}",
                        'referenceId' => $billId,
                        'contactId' => $vendorId,
                        'paymentMethod' => $effectivePaymentMethod,
                        'history' => [],
                    ], (string) $actor['id'], $actor);
            }

            // Build history
            $history = $this->jsonDecodeAssoc($billRow['history'] ?? []);
            $historyLines = [];
            if ($returnedItemDescriptions !== []) {
                $historyLines[] = 'Returned: ' . implode(', ', $returnedItemDescriptions);
            }
            if ($effectiveRefund > 0) {
                $historyLines[] = 'Refunded: ' . $this->formatMoney($effectiveRefund);
            }
            if ($note !== '') {
                $historyLines[] = 'Note: ' . $note;
            }
            $history['return'] = $this->appendHistoryText(
                (string) ($history['return'] ?? ''),
                trim(
                    "Return processed by {$actorName} on {$dateLabel} at {$timeLabel}. "
                    . implode('. ', $historyLines)
                )
            );

            // Update bill
            $payload = [
                'items' => $this->jsonEncode($updatedItems),
                'subtotal' => $this->formatMoney($newSubtotal),
                'discount' => $this->formatMoney($newDiscount),
                'total' => $this->formatMoney($newTotal),
                'paid_amount' => $this->formatMoney($newPaidAmount),
                'history' => $this->jsonEncode($history),
            ];
            $hasActiveItems = false;
            foreach ($updatedItems as $updatedItem) {
                if ((int) ($updatedItem['quantity'] ?? 0) - (int) ($updatedItem['returnedQty'] ?? 0) > 0) {
                    $hasActiveItems = true;
                    break;
                }
            }
            if (!$hasActiveItems) {
                $payload['status'] = 'Returned';
                $history['returned'] = "Fully returned to vendor by {$actorName} on {$dateLabel} at {$timeLabel}.";
                $payload['history'] = $this->jsonEncode($history);
                $payload['returned_at'] = $recordedAt;
            }
            $this->touchUpdate('bills', $billId, $payload);

            // Sync vendor summary
            $this->syncVendorPurchaseSummaries([$vendorId]);

            // Reload and return
            $row = $this->fetchBillRowById($billId);
            if ($row === null) {
                throw new RuntimeException('Updated bill could not be loaded.');
            }
            return $this->mapBill($row);
        });
    }

    public function fetchTransactions(array $params = []): array
    {
        $rows = $this->database->fetchAll('SELECT * FROM transactions_with_relations ORDER BY createdAt DESC');
        return array_map(fn(array $row): array => $this->mapTransaction($row), $rows);
    }

    public function fetchTransactionsPage(array $params): array
    {
        $pageSize = $this->pageSize($params);
        $offset = $this->pageOffset($params);
        $filters = is_array($params['filters'] ?? null) ? $params['filters'] : $params;
        $where = 'WHERE 1=1';
        $bindings = [];

        if (!empty($filters['type'])) {
            $where .= ' AND twr.type = :type';
            $bindings[':type'] = trim((string) $filters['type']);
        }
        if (!empty($filters['typeNot'])) {
            $where .= ' AND twr.type <> :type_not';
            $bindings[':type_not'] = trim((string) $filters['typeNot']);
        }
        $categoryIds = array_values(array_filter(
            array_map('trim', explode(',', (string) ($filters['category'] ?? ''))),
            static fn(string $id): bool => $id !== ''
        ));
        if ($categoryIds !== []) {
            [$placeholders, $categoryBindings] = $this->inClause($categoryIds, 'transaction_category');
            $where .= ' AND twr.category IN (' . implode(', ', $placeholders) . ')';
            $bindings += $categoryBindings;
        }
        $excludedCategoryIds = array_values(array_filter(
            array_map('trim', explode(',', (string) ($filters['categoryNot'] ?? ''))),
            static fn(string $id): bool => $id !== ''
        ));
        if ($excludedCategoryIds !== []) {
            [$placeholders, $categoryNotBindings] = $this->inClause($excludedCategoryIds, 'transaction_category_not');
            $where .= ' AND twr.category NOT IN (' . implode(', ', $placeholders) . ')';
            $bindings += $categoryNotBindings;
        }
        $this->appendEncodedTextFilter($where, $bindings, 'twr.accountName', trim((string) ($filters['account'] ?? '')), 'transaction_account');
        $this->appendEncodedTextFilter($where, $bindings, 'twr.accountName', trim((string) ($filters['accountNot'] ?? '')), 'transaction_account_not', true);
        $this->appendEncodedTextFilter($where, $bindings, 'twr.contactName', trim((string) ($filters['contact'] ?? '')), 'transaction_contact');
        $this->appendEncodedTextFilter($where, $bindings, 'twr.contactName', trim((string) ($filters['contactNot'] ?? '')), 'transaction_contact_not', true);
        $this->appendEncodedTextFilter($where, $bindings, 'twr.paymentMethod', trim((string) ($filters['paymentMethod'] ?? '')), 'transaction_method');
        $this->appendEncodedTextFilter($where, $bindings, 'twr.paymentMethod', trim((string) ($filters['paymentMethodNot'] ?? '')), 'transaction_method_not', true);
        $approvalStatus = trim((string) ($filters['approvalStatus'] ?? ''));
        if ($approvalStatus !== '') {
            $where .= ' AND COALESCE(twr.approvalStatus, "approved") = :approval_status';
            $bindings[':approval_status'] = $approvalStatus;
        }
        $approvalStatusNot = trim((string) ($filters['approvalStatusNot'] ?? ''));
        if ($approvalStatusNot !== '') {
            $where .= ' AND COALESCE(twr.approvalStatus, "approved") <> :approval_status_not';
            $bindings[':approval_status_not'] = $approvalStatusNot;
        }
        if (!empty($filters['from'])) {
            $where .= ' AND twr.date >= :from';
            $bindings[':from'] = $this->normalizeDateTimeInput((string) $filters['from']);
        }
        if (!empty($filters['to'])) {
            $where .= ' AND twr.date <= :to';
            $bindings[':to'] = $this->normalizeDateTimeInput((string) $filters['to']);
        }
        if (!empty($filters['search'])) {
            $searchValue = '%' . str_replace(['=', '%', '_'], ['==', '=%', '=_'], trim((string) $filters['search'])) . '%';
            $bindings[':raw_transaction_search'] = $searchValue;
            $bindings[':raw_transaction_category'] = $searchValue;
            $bindings[':raw_transaction_to_account'] = $searchValue;

            $where .= " AND (
                CONVERT(CONCAT_WS(' ',
                    twr.id, twr.date, twr.type, twr.category, twr.accountId, twr.accountName,
                    twr.toAccountId, CAST(twr.amount AS CHAR), twr.description, twr.referenceId,
                    twr.contactId, twr.contactName, twr.contactType, twr.paymentMethod,
                    twr.attachmentName, twr.createdBy, twr.creatorName, twr.approvalStatus,
                    twr.approvalNote, twr.createdAt
                ) USING utf8mb4) COLLATE utf8mb4_unicode_ci LIKE :raw_transaction_search ESCAPE '='
                OR EXISTS (
                    SELECT 1
                    FROM categories cat
                    WHERE cat.id = twr.category
                      AND cat.name LIKE :raw_transaction_category ESCAPE '='
                )
                OR EXISTS (
                    SELECT 1
                    FROM accounts raw_to_account
                    WHERE raw_to_account.id = twr.toAccountId
                      AND raw_to_account.name LIKE :raw_transaction_to_account ESCAPE '='
                )
            )";
        }

        $createdByIds = is_array($filters['createdByIds'] ?? null) ? $filters['createdByIds'] : [];
        $createdByIds = array_values(array_filter(array_map('strval', $createdByIds), static fn(string $id): bool => trim($id) !== ''));
        if ($createdByIds !== []) {
            [$placeholders, $inBindings] = $this->inClause($createdByIds, 'created_by');
            $where .= ' AND twr.createdBy IN (' . implode(', ', $placeholders) . ')';
            $bindings += $inBindings;
        }
        $createdByNotIds = is_array($filters['createdByNotIds'] ?? null) ? array_values(array_filter(array_map('strval', $filters['createdByNotIds']))) : [];
        if ($createdByNotIds !== []) {
            [$placeholders, $notBindings] = $this->inClause($createdByNotIds, 'transaction_created_by_not');
            $where .= ' AND twr.createdBy NOT IN (' . implode(', ', $placeholders) . ')';
            $bindings += $notBindings;
        }

        $aggregateRow = $this->database->fetchOne(
            "SELECT
                COUNT(*) AS count,
                COALESCE(SUM(CASE WHEN twr.type = 'Income' THEN twr.amount ELSE 0 END), 0) AS income,
                COALESCE(SUM(CASE WHEN twr.type = 'Expense' THEN twr.amount ELSE 0 END), 0) AS expense,
                COALESCE(SUM(CASE WHEN twr.type = 'Transfer' THEN twr.amount ELSE 0 END), 0) AS transfer
             FROM transactions_with_relations twr {$where}",
            $bindings
        ) ?? [];
        $rows = $this->database->fetchAll(
            "SELECT
                twr.id,
                twr.date,
                twr.type,
                twr.category,
                twr.accountId,
                twr.accountName,
                twr.toAccountId,
                twr.amount,
                twr.description,
                twr.referenceId,
                twr.contactId,
                twr.contactName,
                twr.contactType,
                twr.paymentMethod,
                twr.attachmentName,
                twr.attachmentUrl,
                twr.createdBy,
                twr.creatorName,
                twr.approvalStatus,
                twr.accountEffectApplied,
                twr.approvalRequestedAt,
                twr.approvedAt,
                twr.declinedAt,
                twr.approvalNote,
                twr.createdAt,
                twr.deletedAt,
                twr.deletedBy
             FROM transactions_with_relations twr
             {$where}
             ORDER BY twr.createdAt DESC, twr.id DESC
             LIMIT {$pageSize} OFFSET {$offset}",
            $bindings
        );

        return [
            'data' => array_map(fn(array $row): array => $this->mapTransaction($row), $rows),
            'count' => (int) ($aggregateRow['count'] ?? 0),
            'summary' => [
                'income' => (float) ($aggregateRow['income'] ?? 0),
                'expense' => (float) ($aggregateRow['expense'] ?? 0),
                'transfer' => (float) ($aggregateRow['transfer'] ?? 0),
            ],
        ];
    }

    public function fetchTransactionById(array $params): ?array
    {
        $row = $this->database->fetchOne(
            'SELECT * FROM transactions_with_relations WHERE id = :id LIMIT 1',
            [':id' => trim((string) ($params['id'] ?? ''))]
        );

        return $row ? $this->mapTransaction($row) : null;
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private function createTransactionRecord(array $params, string $actorId, ?array $actor = null, bool $applyAccountEffect = true): array
    {
        $id = $this->stringId($params['id'] ?? null);
        $now = $this->database->nowUtc();
        $type = trim((string) ($params['type'] ?? 'Income'));
        $accountId = trim((string) ($params['accountId'] ?? ''));
        $toAccountId = $this->nullableString($params['toAccountId'] ?? null);
        $amount = (float) ($params['amount'] ?? 0);
        if (!is_finite($amount) || $amount <= 0.0) {
            throw new RuntimeException('Transaction amount must be greater than zero.');
        }
        $actorRow = is_array($actor) ? $actor : $this->currentUser();
        $transactionDraft = [
            'id' => $id,
            'type' => $type,
            'account_id' => $accountId,
            'to_account_id' => $toAccountId,
            'amount' => $amount,
            'description' => trim((string) ($params['description'] ?? '')),
        ];
        $approvalState = $this->buildTransactionApprovalState($actorRow, $transactionDraft);
        if (!$applyAccountEffect) {
            $approvalState['account_effect_applied'] = 0;
        }

        if ($applyAccountEffect) {
            $this->assertTransactionHasAvailableBalance($transactionDraft);
        }

        $this->database->execute(
            'INSERT INTO transactions (
                id, date, type, category, account_id, to_account_id, amount, description,
                reference_id, recurring_transaction_id, recurring_scheduled_for, contact_id, payment_method, attachment_name, attachment_url,
                created_by, history, approval_status, account_effect_applied,
                approval_requested_by, approval_requested_at, approved_by, approved_at,
                declined_by, declined_at, approval_note, created_at, updated_at
            ) VALUES (
                :id, :date, :type, :category, :account_id, :to_account_id, :amount, :description,
                :reference_id, :recurring_transaction_id, :recurring_scheduled_for, :contact_id, :payment_method, :attachment_name, :attachment_url,
                :created_by, :history, :approval_status, :account_effect_applied,
                :approval_requested_by, :approval_requested_at, :approved_by, :approved_at,
                :declined_by, :declined_at, :approval_note, :created_at, :updated_at
            )',
            [
                ':id' => $id,
                ':date' => $this->normalizeDateTimeInput((string) ($params['date'] ?? $now)),
                ':type' => $type,
                ':category' => trim((string) ($params['category'] ?? '')),
                ':account_id' => $accountId,
                ':to_account_id' => $toAccountId,
                ':amount' => $this->formatMoney($amount),
                ':description' => trim((string) ($params['description'] ?? '')),
                ':reference_id' => $this->nullableString($params['referenceId'] ?? null),
                ':recurring_transaction_id' => $this->nullableString($params['recurringTransactionId'] ?? null),
                ':recurring_scheduled_for' => isset($params['recurringScheduledFor'])
                    ? $this->normalizeDateTimeInput((string) $params['recurringScheduledFor'])
                    : null,
                ':contact_id' => $this->nullableString($params['contactId'] ?? null),
                ':payment_method' => trim((string) ($params['paymentMethod'] ?? '')),
                ':attachment_name' => $this->nullableString($params['attachmentName'] ?? null),
                ':attachment_url' => $this->normalizeUploadedFileValue($params['attachmentUrl'] ?? null, 'attachments', $params['attachmentName'] ?? null),
                ':created_by' => $actorId,
                ':history' => $this->jsonEncode($params['history'] ?? []),
                ':approval_status' => (string) ($approvalState['approval_status'] ?? 'approved'),
                ':account_effect_applied' => (int) ($approvalState['account_effect_applied'] ?? 1),
                ':approval_requested_by' => $this->nullableString($approvalState['approval_requested_by'] ?? null),
                ':approval_requested_at' => $this->nullableString($approvalState['approval_requested_at'] ?? null),
                ':approved_by' => $this->nullableString($approvalState['approved_by'] ?? null),
                ':approved_at' => $this->nullableString($approvalState['approved_at'] ?? null),
                ':declined_by' => $this->nullableString($approvalState['declined_by'] ?? null),
                ':declined_at' => $this->nullableString($approvalState['declined_at'] ?? null),
                ':approval_note' => $this->nullableString($approvalState['approval_note'] ?? null),
                ':created_at' => $now,
                ':updated_at' => $now,
            ]
        );

        $this->applyTransactionAccountEffect([array_merge($transactionDraft, $approvalState)], 'apply');

        $record = $this->fetchTransactionById(['id' => $id]) ?? throw new RuntimeException('Failed to create transaction.');
        if (($record['approvalStatus'] ?? 'approved') === 'pending') {
            $this->upsertTransactionApprovalNotification($actorRow, $record);
        }

        return $record;
    }

    private function purchasePriceCogsEnabled(): bool
    {
        if (!$this->tableExists('order_cogs_expenses')) {
            return false;
        }
        $capabilities = (new FeatureAccess($this->database, $this->auth))->fetchCapabilities();
        if (!empty($capabilities['purchases'])) {
            return false;
        }
        $row = $this->database->fetchOne('SELECT calculate_cogs_from_purchase_price FROM system_defaults LIMIT 1') ?? [];
        return (bool) ($row['calculate_cogs_from_purchase_price'] ?? false);
    }

    /** @return array{amount:float, breakdown:array<int, array<string,mixed>>} */
    private function calculateOrderPurchasePriceCogs(array $orderRow): array
    {
        $status = trim((string) ($orderRow['status'] ?? ''));
        $items = $this->jsonDecodeList($orderRow['items'] ?? []);
        $amount = 0.0;
        $breakdown = [];
        foreach ($items as $item) {
            if (!is_array($item)) continue;
            if (!empty($item['isExchangeReplacement']) && $status !== 'Exchange delivered') continue;
            $quantity = max(0.0, (float) ($item['quantity'] ?? 0));
            if (empty($item['isExchangeReplacement'])) {
                $quantity = max(0.0, $quantity - (float) ($item['returnedQty'] ?? 0) - (float) ($item['exchangedQty'] ?? 0));
            }
            if ($quantity <= 0) continue;
            $productId = trim((string) ($item['productId'] ?? ''));
            $product = $productId === '' ? null : $this->database->fetchOne(
                'SELECT purchase_price FROM products WHERE id = :id LIMIT 1',
                [':id' => $productId]
            );
            $purchasePrice = max(0.0, (float) ($product['purchase_price'] ?? 0));
            $lineAmount = round($purchasePrice * $quantity, 2);
            $amount += $lineAmount;
            $breakdown[] = [
                'productId' => $productId,
                'productName' => trim((string) ($item['productName'] ?? '')),
                'quantity' => $quantity,
                'purchasePrice' => $purchasePrice,
                'amount' => $lineAmount,
            ];
        }
        return ['amount' => round($amount, 2), 'breakdown' => $breakdown];
    }

    /** Create or reconcile the single purchase-price COGS record for an order. */
    private function syncOrderPurchasePriceCogs(array $actor, array $orderRow, string $source = 'automatic'): ?array
    {
        if (!$this->purchasePriceCogsEnabled()) return null;
        $orderId = trim((string) ($orderRow['id'] ?? ''));
        $status = trim((string) ($orderRow['status'] ?? ''));
        if ($orderId === '') return null;
        $record = $this->database->fetchOne(
            'SELECT * FROM order_cogs_expenses WHERE order_id = :order_id LIMIT 1 FOR UPDATE',
            [':order_id' => $orderId]
        );
        if ($record === null && !in_array($status, ['Completed', 'Exchange delivered'], true)) return null;

        $calculated = in_array($status, ['Returned', 'Exchange returned', 'Cancelled', 'Exchange cancelled'], true)
            ? ['amount' => 0.0, 'breakdown' => []]
            : $this->calculateOrderPurchasePriceCogs($orderRow);
        $amount = (float) $calculated['amount'];
        $transactionId = trim((string) ($record['transaction_id'] ?? ''));
        $transaction = $transactionId !== ''
            ? $this->database->fetchOne('SELECT * FROM transactions WHERE id = :id LIMIT 1 FOR UPDATE', [':id' => $transactionId])
            : null;
        $orderNumber = trim((string) ($orderRow['order_number'] ?? $orderId));
        $systemDefaults = $this->database->fetchOne('SELECT default_account_id, default_payment_method FROM system_defaults LIMIT 1') ?? [];
        $accountId = trim((string) ($systemDefaults['default_account_id'] ?? ''));
        if ($accountId === '') {
            $fallback = $this->database->fetchOne('SELECT id FROM accounts ORDER BY created_at ASC, id ASC LIMIT 1');
            $accountId = trim((string) ($fallback['id'] ?? ''));
        }
        $paymentMethod = trim((string) ($systemDefaults['default_payment_method'] ?? '')) ?: 'Cash';
        if ($amount > 0 && $accountId === '') throw new RuntimeException('Configure a default account before purchase-price COGS can be recorded.');

        if ($transaction !== null) {
            $wasDeleted = ($transaction['deleted_at'] ?? null) !== null;
            $amountChanged = abs((float) ($transaction['amount'] ?? 0) - $amount) > 0.001;
            if ($amount <= 0) {
                if (!$wasDeleted) {
                    $this->applyTransactionAccountEffect([$transaction], 'reverse');
                    $this->softDeleteTransactionRowsByIds([$transactionId], $this->database->nowUtc(), (string) ($actor['id'] ?? ''));
                }
            } else {
                if (!$wasDeleted && $amountChanged) $this->applyTransactionAccountEffect([$transaction], 'reverse');
                if ($amountChanged) {
                    $this->database->execute(
                        'UPDATE transactions SET amount = :amount, description = :description, updated_at = :updated_at WHERE id = :id',
                        [':amount' => $this->formatMoney($amount), ':description' => "Purchase-price COGS for Order #{$orderNumber}", ':updated_at' => $this->database->nowUtc(), ':id' => $transactionId]
                    );
                    $transaction['amount'] = $amount;
                }
                if ($wasDeleted) {
                    $this->database->execute('UPDATE transactions SET deleted_at = NULL, deleted_by = NULL, updated_at = :updated_at WHERE id = :id', [':updated_at' => $this->database->nowUtc(), ':id' => $transactionId]);
                }
                if ($wasDeleted || $amountChanged) $this->applyTransactionAccountEffect([$transaction], 'apply');
            }
        }

        if ($record === null) {
            $recordId = 'order-cogs-' . substr(hash('sha256', $orderId), 0, 48);
            if ($amount > 0) {
                $newTransactionId = 'order-cogs-tx-' . substr(hash('sha256', $orderId), 0, 46);
                $transaction = $this->createTransactionRecord([
                    'id' => $newTransactionId, 'date' => $this->database->nowUtc(), 'type' => 'Expense', 'category' => 'expense_purchases',
                    'accountId' => $accountId, 'amount' => $amount, 'description' => "Purchase-price COGS for Order #{$orderNumber}",
                    'referenceId' => $orderId, 'contactId' => (string) ($orderRow['customer_id'] ?? ''), 'paymentMethod' => $paymentMethod, 'history' => [],
                ], (string) ($actor['id'] ?? ''), $actor, false);
                $transactionId = (string) ($transaction['id'] ?? $newTransactionId);
            }
            $this->database->execute(
                'INSERT INTO order_cogs_expenses (id, order_id, transaction_id, amount, status, breakdown, source, created_by, created_at, updated_at)
                 VALUES (:id, :order_id, :transaction_id, :amount, :status, :breakdown, :source, :created_by, :created_at, :updated_at)',
                [':id' => $recordId, ':order_id' => $orderId, ':transaction_id' => $transactionId !== '' ? $transactionId : null, ':amount' => $this->formatMoney($amount), ':status' => $amount > 0 ? 'recorded' : 'zero_cost', ':breakdown' => $this->jsonEncode($calculated['breakdown']), ':source' => $source, ':created_by' => $actor['id'] ?? null, ':created_at' => $this->database->nowUtc(), ':updated_at' => $this->database->nowUtc()]
            );
        } else {
            $this->database->execute(
                'UPDATE order_cogs_expenses SET amount = :amount, status = :status, breakdown = :breakdown, source = :source, updated_at = :updated_at WHERE order_id = :order_id',
                [':amount' => $this->formatMoney($amount), ':status' => $amount > 0 ? 'recorded' : ($transactionId !== '' ? 'reversed' : 'zero_cost'), ':breakdown' => $this->jsonEncode($calculated['breakdown']), ':source' => $source, ':updated_at' => $this->database->nowUtc(), ':order_id' => $orderId]
            );
        }
        return $transaction;
    }

    public function fetchOrderCogsBackfillStatus(array $params = []): array
    {
        $this->requireAdmin();
        $available = $this->tableExists('order_cogs_expenses');
        $enabled = $this->purchasePriceCogsEnabled();
        if (!$available) return ['enabled' => $enabled, 'available' => false, 'missingOrders' => 0, 'processedOrders' => 0];
        $counts = $this->database->fetchOne(
            "SELECT
                COALESCE(SUM(CASE WHEN c.order_id IS NULL THEN 1 ELSE 0 END), 0) AS missing_orders,
                COUNT(c.order_id) AS processed_orders
             FROM orders o LEFT JOIN order_cogs_expenses c ON c.order_id = o.id
             WHERE o.deleted_at IS NULL AND o.status IN ('Completed', 'Exchange delivered')"
        ) ?? [];
        return ['enabled' => $enabled, 'available' => true, 'missingOrders' => (int) ($counts['missing_orders'] ?? 0), 'processedOrders' => (int) ($counts['processed_orders'] ?? 0)];
    }

    public function backfillOrderCogsExpenses(array $params = []): array
    {
        $this->requireAdmin();
        $actor = $this->currentUser();
        if (!$this->purchasePriceCogsEnabled()) throw new RuntimeException('Enable purchase-price COGS first, and keep Bills & Purchases inactive.');
        $limit = max(1, min(500, (int) ($params['limit'] ?? 200)));
        return $this->database->transaction(function () use ($actor, $limit): array {
            $rows = $this->database->fetchAll(
                "SELECT o.* FROM orders o LEFT JOIN order_cogs_expenses c ON c.order_id = o.id
                 WHERE o.deleted_at IS NULL AND o.status IN ('Completed', 'Exchange delivered') AND c.order_id IS NULL
                 ORDER BY o.order_date ASC, o.created_at ASC, o.id ASC LIMIT {$limit} FOR UPDATE"
            );
            $generated = 0; $zero = 0;
            foreach ($rows as $row) {
                $transaction = $this->syncOrderPurchasePriceCogs($actor, $row, 'backfill');
                if ($transaction !== null) $generated++; else $zero++;
            }
            $status = $this->fetchOrderCogsBackfillStatus();
            return [...$status, 'generatedTransactions' => $generated, 'zeroCostOrders' => $zero];
        });
    }

    public function createTransaction(array $params): array
    {
        $actor = $this->currentUser();

        $result = $this->database->transaction(fn() => $this->createTransactionRecord($params, (string) $actor['id'], $actor));
        $this->invalidateProfitLossCache();
        return $result;
    }

    public function updateTransaction(array $params): array
    {
        $actor = $this->currentUser();
        $id = trim((string) ($params['id'] ?? ''));
        $updates = is_array($params['updates'] ?? null) ? $params['updates'] : [];

        return $this->database->transaction(function () use ($actor, $id, $updates): array {
            $existingRow = $this->database->fetchOne(
                'SELECT * FROM transactions WHERE id = :id AND deleted_at IS NULL LIMIT 1 FOR UPDATE',
                [':id' => $id]
            );

            if ($existingRow === null) {
                throw new RuntimeException('Transaction not found.');
            }
            if ($this->database->fetchOne(
                'SELECT id FROM wallet_payouts WHERE transaction_id = :transaction_id LIMIT 1',
                [':transaction_id' => $id]
            ) !== null) {
                throw new RuntimeException('Payroll transactions must be changed or removed from the payroll page.');
            }

            $payload = [];
            if (array_key_exists('date', $updates)) {
                $payload['date'] = $this->normalizeDateTimeInput((string) $updates['date']);
            }
            if (array_key_exists('type', $updates)) {
                $payload['type'] = trim((string) $updates['type']);
            }
            if (array_key_exists('category', $updates)) {
                $payload['category'] = trim((string) $updates['category']);
            }
            if (array_key_exists('accountId', $updates)) {
                $payload['account_id'] = trim((string) $updates['accountId']);
            }
            if (array_key_exists('toAccountId', $updates)) {
                $payload['to_account_id'] = $this->nullableString($updates['toAccountId']);
            }
            if (array_key_exists('amount', $updates)) {
                $payload['amount'] = $this->formatMoney($updates['amount']);
            }
            if (array_key_exists('description', $updates)) {
                $payload['description'] = trim((string) $updates['description']);
            }
            if (array_key_exists('referenceId', $updates)) {
                $payload['reference_id'] = $this->nullableString($updates['referenceId']);
            }
            if (array_key_exists('contactId', $updates)) {
                $payload['contact_id'] = $this->nullableString($updates['contactId']);
            }
            if (array_key_exists('paymentMethod', $updates)) {
                $payload['payment_method'] = trim((string) $updates['paymentMethod']);
            }
            if (array_key_exists('attachmentName', $updates)) {
                $payload['attachment_name'] = $this->nullableString($updates['attachmentName']);
            }
            if (array_key_exists('attachmentUrl', $updates)) {
                $payload['attachment_url'] = $this->normalizeUploadedFileValue($updates['attachmentUrl'] ?? null, 'attachments', $updates['attachmentName'] ?? null);
            }
            if (array_key_exists('history', $updates)) {
                $payload['history'] = $this->jsonEncode($updates['history']);
            }

            $nextRow = array_merge($existingRow, $payload);
            $currentApprovalStatus = trim((string) ($existingRow['approval_status'] ?? 'approved')) ?: 'approved';
            $calculatedApprovalState = $this->buildTransactionApprovalState($actor, $nextRow);
            $nextApprovalStatus = trim((string) ($calculatedApprovalState['approval_status'] ?? 'approved')) ?: 'approved';
            $approvalState = $calculatedApprovalState;

            if ($nextApprovalStatus === $currentApprovalStatus) {
                if ($nextApprovalStatus === 'approved') {
                    $approvalState = [
                        'approval_status' => 'approved',
                        'account_effect_applied' => 1,
                        'approval_requested_by' => $this->nullableString($existingRow['approval_requested_by'] ?? (string) ($actor['id'] ?? '')),
                        'approval_requested_at' => $this->nullableString($existingRow['approval_requested_at'] ?? $calculatedApprovalState['approval_requested_at'] ?? null),
                        'approved_by' => $this->nullableString($existingRow['approved_by'] ?? (string) ($actor['id'] ?? '')),
                        'approved_at' => $this->nullableString($existingRow['approved_at'] ?? $calculatedApprovalState['approved_at'] ?? null),
                        'declined_by' => null,
                        'declined_at' => null,
                        'approval_note' => null,
                    ];
                } elseif ($nextApprovalStatus === 'pending') {
                    $approvalState = [
                        'approval_status' => 'pending',
                        'account_effect_applied' => 0,
                        'approval_requested_by' => $this->nullableString($existingRow['approval_requested_by'] ?? (string) ($actor['id'] ?? '')),
                        'approval_requested_at' => $this->nullableString($existingRow['approval_requested_at'] ?? $calculatedApprovalState['approval_requested_at'] ?? null),
                        'approved_by' => null,
                        'approved_at' => null,
                        'declined_by' => null,
                        'declined_at' => null,
                        'approval_note' => $this->nullableString($existingRow['approval_note'] ?? $calculatedApprovalState['approval_note'] ?? null),
                    ];
                } elseif ($nextApprovalStatus === 'declined') {
                    $approvalState = [
                        'approval_status' => 'declined',
                        'account_effect_applied' => 0,
                        'approval_requested_by' => $this->nullableString($existingRow['approval_requested_by'] ?? null),
                        'approval_requested_at' => $this->nullableString($existingRow['approval_requested_at'] ?? null),
                        'approved_by' => null,
                        'approved_at' => null,
                        'declined_by' => $this->nullableString($existingRow['declined_by'] ?? null),
                        'declined_at' => $this->nullableString($existingRow['declined_at'] ?? null),
                        'approval_note' => $this->nullableString($existingRow['approval_note'] ?? null),
                    ];
                }
            }

            $financialFieldsChanged =
                array_key_exists('type', $payload) ||
                array_key_exists('account_id', $payload) ||
                array_key_exists('to_account_id', $payload) ||
                array_key_exists('amount', $payload);

            if ($financialFieldsChanged || ($currentApprovalStatus !== 'approved' && $nextApprovalStatus === 'approved')) {
                $this->assertTransactionHasAvailableBalance(
                    $nextRow,
                    $this->accountBalanceAdjustmentFromRevertingTransaction(
                        $existingRow,
                        trim((string) ($nextRow['account_id'] ?? ''))
                    )
                );
            }
            $payload = array_merge($payload, $approvalState);

            if ($payload !== []) {
                $shouldResyncAccountEffect =
                    $financialFieldsChanged ||
                    (int) ($existingRow['account_effect_applied'] ?? 1) !== (int) ($approvalState['account_effect_applied'] ?? 1);

                $this->touchUpdate('transactions', $id, $payload);

                if ($shouldResyncAccountEffect) {
                    $nextRow = array_merge($existingRow, $payload);
                    $this->applyTransactionAccountEffect([$existingRow], 'revert');
                    $this->applyTransactionAccountEffect([$nextRow], 'apply');
                }
            }

            $record = $this->fetchTransactionById(['id' => $id]) ?? throw new RuntimeException('Transaction not found.');
            if (($record['approvalStatus'] ?? 'approved') === 'pending') {
                $this->upsertTransactionApprovalNotification($actor, $record);
            } else {
                $this->resolveTransactionApprovalNotification(
                    (string) ($record['id'] ?? $id),
                    (string) ($record['approvalStatus'] ?? 'approved')
                );
            }

            $this->invalidateProfitLossCache();

            return $record;
        });
    }

    public function reviewTransactionApproval(array $params): array
    {
        $actor = $this->requireAdmin();
        $transactionId = trim((string) ($params['transactionId'] ?? ''));
        $decision = trim((string) ($params['decision'] ?? ''));

        if ($transactionId === '') {
            throw new RuntimeException('Transaction id is required.');
        }
        if (!in_array($decision, ['approve', 'decline'], true)) {
            throw new RuntimeException('A valid approval decision is required.');
        }

        return $this->database->transaction(function () use ($actor, $transactionId, $decision): array {
            $row = $this->database->fetchOne(
                'SELECT * FROM transactions WHERE id = :id AND deleted_at IS NULL LIMIT 1 FOR UPDATE',
                [':id' => $transactionId]
            );

            if ($row === null) {
                throw new RuntimeException('Transaction not found.');
            }

            $currentStatus = trim((string) ($row['approval_status'] ?? 'approved')) ?: 'approved';
            if ($currentStatus === 'approved') {
                if ($decision === 'approve') {
                    $this->resolveTransactionApprovalNotification($transactionId, 'approved', 'approve');
                    return [
                        'transactionId' => $transactionId,
                        'decision' => $decision,
                        'success' => true,
                    ];
                }

                throw new RuntimeException('This transaction has already been approved.');
            }

            if ($currentStatus === 'declined') {
                if ($decision === 'decline') {
                    $this->resolveTransactionApprovalNotification($transactionId, 'declined', 'decline');
                    return [
                        'transactionId' => $transactionId,
                        'decision' => $decision,
                        'success' => true,
                    ];
                }

                throw new RuntimeException('This transaction has already been declined.');
            }

            if ($currentStatus !== 'pending') {
                throw new RuntimeException('Only pending transactions can be reviewed.');
            }

            $now = $this->database->nowUtc();
            if ($decision === 'approve') {
                $approvalRow = $row;
                $approvalRow['account_effect_applied'] = 1;
                $this->assertTransactionHasAvailableBalance($approvalRow);
                $this->applyTransactionAccountEffect([$approvalRow], 'apply');
                $this->touchUpdate('transactions', $transactionId, [
                    'approval_status' => 'approved',
                    'account_effect_applied' => 1,
                    'approved_by' => (string) ($actor['id'] ?? ''),
                    'approved_at' => $now,
                    'declined_by' => null,
                    'declined_at' => null,
                    'approval_note' => null,
                ]);
            } else {
                if ((int) ($row['account_effect_applied'] ?? 0) === 1) {
                    $this->applyTransactionAccountEffect([$row], 'revert');
                }

                $this->touchUpdate('transactions', $transactionId, [
                    'approval_status' => 'declined',
                    'account_effect_applied' => 0,
                    'approved_by' => null,
                    'approved_at' => null,
                    'declined_by' => (string) ($actor['id'] ?? ''),
                    'declined_at' => $now,
                    'approval_note' => 'Declined by admin review.',
                ]);
            }

            $this->resolveTransactionApprovalNotification(
                $transactionId,
                $decision === 'approve' ? 'approved' : 'declined',
                $decision
            );

            return [
                'transactionId' => $transactionId,
                'decision' => $decision,
                'success' => true,
            ];
        });
    }

    public function deleteTransaction(array $params): array
    {
        $actor = $this->currentUser();
        $id = trim((string) ($params['id'] ?? ''));
        if (str_starts_with($id, 'temp-')) {
            throw new RuntimeException('Cannot delete unsaved transactions. Please refresh and try again.');
        }

        return $this->database->transaction(function () use ($actor, $id): array {
            $row = $this->database->fetchOne(
                'SELECT id, type, account_id, to_account_id, amount, account_effect_applied
                 FROM transactions
                 WHERE id = :id AND deleted_at IS NULL
                 LIMIT 1 FOR UPDATE',
                [':id' => $id]
            );

            if ($row === null) {
                throw new RuntimeException('Transaction was not found or is already deleted.');
            }
            if ($this->database->fetchOne(
                'SELECT id FROM wallet_payouts WHERE transaction_id = :transaction_id LIMIT 1',
                [':transaction_id' => $id]
            ) !== null) {
                throw new RuntimeException('Payroll transactions must be removed from the payroll page so wallet and ledger balances stay synchronized.');
            }

            $deletedAt = $this->database->nowUtc();
            $this->applyTransactionAccountEffect([$row], 'revert');
            $this->softDeleteTransactionRowsByIds([$id], $deletedAt, (string) $actor['id']);
            return ['success' => true];
        });
    }

    private function fetchPayrollSettingsInternal(): array
    {
        $row = $this->database->fetchOne('SELECT * FROM payroll_settings LIMIT 1');
        if ($row === null) {
            return $this->defaultPayrollSettings();
        }

        return $this->mapPayrollSettings($row);
    }

    private function isWalletStatusPayable(string $status, array $countedStatuses): bool
    {
        return in_array($status, $countedStatuses, true);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function fetchWalletEntriesForOrder(string $orderId): array
    {
        return $this->database->fetchAll(
            "SELECT id, employee_id, entry_type, amount_delta, unit_amount_snapshot, source_order_id, source_order_number
             FROM wallet_entries
             WHERE source_order_id = :source_order_id
               AND entry_type IN ('order_credit', 'order_reversal')
             ORDER BY created_at ASC",
            [':source_order_id' => $orderId]
        );
    }

    /**
     * @param array<int, string> $entryIds
     */
    private function deleteWalletEntryRows(array $entryIds): void
    {
        $entryIds = array_values(array_filter(array_map('strval', $entryIds), static fn(string $id): bool => trim($id) !== ''));
        if ($entryIds === []) {
            return;
        }

        [$placeholders, $bindings] = $this->inClause($entryIds, 'wallet');
        $this->database->execute(
            'DELETE FROM wallet_entries WHERE id IN (' . implode(', ', $placeholders) . ')',
            $bindings
        );
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     */
    private function insertWalletEntryRows(array $rows): void
    {
        foreach ($rows as $row) {
            $id = $this->stringId($row['id'] ?? null);
            $this->database->execute(
                'INSERT INTO wallet_entries (
                    id, employee_id, entry_type, amount_delta, unit_amount_snapshot, source_order_id,
                    source_order_number, wallet_payout_id, payroll_payment_id, note, created_at, created_by
                ) VALUES (
                    :id, :employee_id, :entry_type, :amount_delta, :unit_amount_snapshot, :source_order_id,
                    :source_order_number, :wallet_payout_id, :payroll_payment_id, :note, :created_at, :created_by
                )',
                [
                    ':id' => $id,
                    ':employee_id' => trim((string) ($row['employee_id'] ?? '')),
                    ':entry_type' => trim((string) ($row['entry_type'] ?? 'order_credit')),
                    ':amount_delta' => $this->formatMoney($row['amount_delta'] ?? 0),
                    ':unit_amount_snapshot' => ($row['unit_amount_snapshot'] ?? null) !== null
                        ? $this->formatMoney($row['unit_amount_snapshot'])
                        : null,
                    ':source_order_id' => $this->nullableString($row['source_order_id'] ?? null),
                    ':source_order_number' => $this->nullableString($row['source_order_number'] ?? null),
                    ':wallet_payout_id' => $this->nullableString($row['wallet_payout_id'] ?? null),
                    ':payroll_payment_id' => $this->nullableString($row['payroll_payment_id'] ?? null),
                    ':note' => $this->nullableString($row['note'] ?? null),
                    ':created_at' => $this->normalizeDateTimeInput((string) ($row['created_at'] ?? $this->database->nowUtc())),
                    ':created_by' => $this->nullableString($row['created_by'] ?? null),
                ]
            );
        }
    }

    /** @return array{entryType: string, amountDelta: float}|null */
    private function walletOrderTransition(float $activeAmount, bool $isPayable, float $unitAmount): ?array
    {
        $activeAmount = round($activeAmount, 2);
        $unitAmount = round(max(0.0, $unitAmount), 2);
        if ($isPayable) {
            if ($unitAmount <= 0 || $activeAmount > 0) {
                return null;
            }
            return ['entryType' => 'order_credit', 'amountDelta' => round($unitAmount - $activeAmount, 2)];
        }
        if ($activeAmount <= 0) {
            return null;
        }
        return ['entryType' => 'order_reversal', 'amountDelta' => -$activeAmount];
    }

    /**
     * @param array<string, mixed> $order
     * @param array<string, mixed>|null $walletSettings
     */
    private function syncWalletCreditForOrder(array $order, ?array $walletSettings = null): void
    {
        $orderId = trim((string) ($order['id'] ?? ''));
        $createdBy = trim((string) ($order['createdBy'] ?? ''));
        if ($orderId === '' || $createdBy === '') {
            return;
        }

        // Serialize status transitions and credit/reversal evaluation for one
        // order. This is especially important now that re-eligibility appends
        // a new credit event instead of deleting reversal history.
        $lockedOrder = $this->database->fetchOne(
            'SELECT id, total FROM orders WHERE id = :id LIMIT 1 FOR UPDATE',
            [':id' => $orderId]
        );
        if ($lockedOrder === null) {
            return;
        }

        if (!$this->isWalletEligibleOrderDate((string) ($order['orderDate'] ?? ''), (string) ($order['createdAt'] ?? ''))) {
            return;
        }

        $creator = $this->database->fetchOne(
            'SELECT id, role, is_commission_based, fixed_salary FROM users WHERE id = :id AND deleted_at IS NULL LIMIT 1',
            [':id' => $createdBy]
        );
        if ($creator === null || !$this->isEmployeeRole((string) ($creator['role'] ?? ''))) {
            return;
        }

        // Attach per-user unit_amount when the column exists
        try {
            $unitRow = $this->database->fetchOne(
                'SELECT unit_amount, unit_amount_type FROM users WHERE id = :id AND deleted_at IS NULL LIMIT 1',
                [':id' => $createdBy]
            );
            $creator['unit_amount'] = $unitRow['unit_amount'] ?? null;
            $creator['unit_amount_type'] = $unitRow['unit_amount_type'] ?? null;
        } catch (\Throwable $e) {
            $creator['unit_amount'] = null;
        }

        // Legacy employee rows have false + no salary. They remain commission
        // based until a positive fixed salary is deliberately configured.
        $fixedSalary = ($creator['fixed_salary'] ?? null) !== null ? (float) $creator['fixed_salary'] : null;
        $isCommissionBased = !empty($creator['is_commission_based'] ?? false)
            || $fixedSalary === null
            || $fixedSalary <= 0;
        if (!$isCommissionBased) {
            return;
        }

        $effectiveSettings = $walletSettings ?? $this->fetchWalletSettings();
        $countedStatuses = is_array($effectiveSettings['countedStatuses'] ?? null)
            ? $effectiveSettings['countedStatuses']
            : [];
        $status = trim((string) ($order['status'] ?? ''));
        $now = $this->database->nowUtc();
        $actor = $this->auth->userFromToken(Http::bearerToken());
        $actorId = trim((string) (($actor['id'] ?? null) ?? $createdBy));

        $entries = $this->fetchWalletEntriesForOrder($orderId);
        $activeAmount = 0.0;
        $lastUnitSnapshot = null;
        foreach ($entries as $entry) {
            $activeAmount += (float) ($entry['amount_delta'] ?? 0);
            if (($entry['entry_type'] ?? '') === 'order_credit' && ($entry['unit_amount_snapshot'] ?? null) !== null) {
                $lastUnitSnapshot = (float) $entry['unit_amount_snapshot'];
            }
        }
        $activeAmount = round($activeAmount, 2);
        $isPayable = $this->isWalletStatusPayable($status, $countedStatuses);
        // Use per-user unit amount if set, otherwise fall back to global payroll settings
        $userUnitAmount = ($creator['unit_amount'] ?? null) !== null ? (float) $creator['unit_amount'] : null;
        $configuredUnitAmount = round($userUnitAmount ?? (float) ($effectiveSettings['unitAmount'] ?? 0), 2);
        $unitAmountType = ($userUnitAmount !== null ? ($creator['unit_amount_type'] ?? 'amount') : ($effectiveSettings['unitAmountType'] ?? 'amount')) === 'percentage' ? 'percentage' : 'amount';
        $unitAmount = $unitAmountType === 'percentage'
            ? round(max(0.0, (float) ($lockedOrder['total'] ?? 0)) * $configuredUnitAmount / 100, 2)
            : $configuredUnitAmount;
        $transition = $this->walletOrderTransition($activeAmount, $isPayable, $unitAmount);
        if ($transition === null) {
            return;
        }

        if ($transition['entryType'] === 'order_credit') {
                // Append a new event instead of deleting reversal history. This
                // gives late/re-eligible work a new accrual date and preserves
                // the exact credit -> reversal -> re-credit audit trail.
                $this->insertWalletEntryRows([
                    [
                        'employee_id' => $createdBy,
                        'entry_type' => 'order_credit',
                        'amount_delta' => $transition['amountDelta'],
                        'unit_amount_snapshot' => $unitAmount,
                        'source_order_id' => $orderId,
                        'source_order_number' => $order['orderNumber'] ?? null,
                        'note' => $entries === []
                            ? 'Wallet credit added because the order entered a payable status.'
                            : 'Wallet credit re-accrued because the order returned to a payable status.',
                        'created_at' => $now,
                        'created_by' => $actorId !== '' ? $actorId : $createdBy,
                    ]
                ]);
            return;
        }

        $this->insertWalletEntryRows([
                [
                    'employee_id' => $createdBy,
                    'entry_type' => 'order_reversal',
                    'amount_delta' => $transition['amountDelta'],
                    'unit_amount_snapshot' => $lastUnitSnapshot ?? $activeAmount,
                    'source_order_id' => $orderId,
                    'source_order_number' => $order['orderNumber'] ?? null,
                    'note' => 'Wallet credit reversed because the order is not in a payable status.',
                    'created_at' => $now,
                    'created_by' => $actorId !== '' ? $actorId : $createdBy,
                ]
            ]);
    }

    /**
     * @param array<string, mixed> $params
     */
    private function ensureDeletedOrderWalletReversal(array $params): void
    {
        if (!$this->isWalletEligibleOrderDate((string) ($params['orderDate'] ?? ''), (string) ($params['createdAt'] ?? ''))) {
            return;
        }

        $walletState = $this->database->fetchOne(
            "SELECT COALESCE(SUM(amount_delta), 0) AS active_amount,
                    MAX(CASE WHEN entry_type = 'order_credit' THEN unit_amount_snapshot ELSE NULL END) AS unit_snapshot
             FROM wallet_entries
             WHERE source_order_id = :source_order_id
               AND entry_type IN ('order_credit', 'order_reversal')",
            [':source_order_id' => trim((string) ($params['id'] ?? ''))]
        );

        $activeAmount = round((float) ($walletState['active_amount'] ?? 0), 2);
        if ($activeAmount <= 0) {
            return;
        }
        $this->insertWalletEntryRows([
            [
                'employee_id' => (string) ($params['createdBy'] ?? ''),
                'entry_type' => 'order_reversal',
                'amount_delta' => -$activeAmount,
                'unit_amount_snapshot' => $walletState['unit_snapshot'] ?? $activeAmount,
                'source_order_id' => (string) ($params['id'] ?? ''),
                'source_order_number' => $params['orderNumber'] ?? null,
                'note' => 'Wallet credit reversed because the order was moved to the recycle bin.',
                'created_at' => $this->database->nowUtc(),
                'created_by' => $params['deletedBy'] ?? null,
            ]
        ]);
    }

    /**
     * @param array<int, string> $employeeIds
     * @param array<string, mixed>|null $walletSettings
     */
    private function syncWalletCreditsForEmployees(array $employeeIds, ?array $walletSettings = null): void
    {
        $employeeIds = array_values(array_unique(array_filter(
            array_map(static fn($id): string => trim((string) $id), $employeeIds),
            static fn(string $id): bool => $id !== ''
        )));
        if ($employeeIds === []) {
            return;
        }

        $effectiveSettings = $walletSettings ?? $this->fetchWalletSettings();
        [$placeholders, $bindings] = $this->inClause($employeeIds, 'employee');
        $orders = $this->database->fetchAll(
            'SELECT id, created_by, status, order_number, order_date, created_at
             FROM orders
             WHERE deleted_at IS NULL
               AND created_at >= :wallet_cutoff_at
               AND created_by IN (' . implode(', ', $placeholders) . ')',
            $bindings + [':wallet_cutoff_at' => $this->walletCutoffAtUtc()]
        );

        foreach ($orders as $order) {
            $this->syncWalletCreditForOrder([
                'id' => (string) $order['id'],
                'createdBy' => (string) ($order['created_by'] ?? ''),
                'status' => (string) ($order['status'] ?? 'Draft'),
                'orderNumber' => (string) ($order['order_number'] ?? ''),
                'orderDate' => (string) ($order['order_date'] ?? ''),
                'createdAt' => $this->toIso($order['created_at'] ?? null),
            ], $effectiveSettings);
        }
    }

    /**
     * @param array<int, string> $employeeIds
     * @param array<int, string> $countedStatuses
     * @return array<string, int>
     */
    private function fetchEligibleOrderCountsByEmployeeIds(
        array $employeeIds,
        array $countedStatuses,
        ?string $periodStart = null,
        ?string $periodEnd = null
    ): array {
        $employeeIds = array_values(array_unique(array_filter(
            array_map(static fn($id): string => trim((string) $id), $employeeIds),
            static fn(string $id): bool => $id !== ''
        )));
        if ($employeeIds === [] || $countedStatuses === []) {
            return [];
        }

        [$placeholders, $bindings] = $this->inClause($employeeIds, 'count_employee');
        $orderRows = $this->database->fetchAll(
            'SELECT created_by, status, order_date, created_at
             FROM orders
             WHERE deleted_at IS NULL AND created_by IN (' . implode(', ', $placeholders) . ')',
            $bindings
        );

        $orderCounts = [];
        foreach ($orderRows as $row) {
            $createdBy = trim((string) ($row['created_by'] ?? ''));
            $status = trim((string) ($row['status'] ?? ''));
            if ($createdBy === '' || !in_array($status, $countedStatuses, true)) {
                continue;
            }

            $activityDate = $this->walletEligibleLocalDate(
                (string) ($row['order_date'] ?? ''),
                $this->toIso($row['created_at'] ?? null) ?? (string) ($row['created_at'] ?? '')
            );
            if ($activityDate === '' || $activityDate < $this->walletCutoffDate()) {
                continue;
            }
            if ($periodStart !== null && $periodStart !== '' && $activityDate < $periodStart) {
                continue;
            }
            if ($periodEnd !== null && $periodEnd !== '' && $activityDate > $periodEnd) {
                continue;
            }

            $orderCounts[$createdBy] = ($orderCounts[$createdBy] ?? 0) + 1;
        }

        return $orderCounts;
    }

    /**
     * @param array<string, mixed> $params
     * @return array{0: string, 1: string}
     */
    private function requirePayrollPeriod(array $params): array
    {
        $periodStart = $this->normalizeDateOnly((string) ($params['periodStart'] ?? ''));
        $periodEnd = $this->normalizeDateOnly((string) ($params['periodEnd'] ?? ''));
        foreach ([$periodStart, $periodEnd] as $date) {
            $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $date, new \DateTimeZone('UTC'));
            if (!$parsed instanceof \DateTimeImmutable || $parsed->format('Y-m-d') !== $date) {
                throw new RuntimeException('A valid payroll start and end date are required.');
            }
        }
        if ($periodStart > $periodEnd) {
            throw new RuntimeException('Payroll period start cannot be after its end date.');
        }

        return [$periodStart, $periodEnd];
    }

    private function calculateFixedSalaryForPeriod(float $monthlySalary, string $periodStart, string $periodEnd): float
    {
        if ($monthlySalary <= 0 || $periodStart === '' || $periodEnd === '' || $periodStart > $periodEnd) {
            return 0.0;
        }

        $timezone = new \DateTimeZone('UTC');
        $cursor = new \DateTimeImmutable($periodStart . ' 00:00:00', $timezone);
        $end = new \DateTimeImmutable($periodEnd . ' 00:00:00', $timezone);
        $amount = 0.0;

        while ($cursor <= $end) {
            $monthEnd = $cursor->modify('last day of this month');
            $segmentEnd = $monthEnd < $end ? $monthEnd : $end;
            $coveredDays = (int) $cursor->diff($segmentEnd)->format('%a') + 1;
            $amount += $monthlySalary * ($coveredDays / (int) $cursor->format('t'));
            $cursor = $segmentEnd->modify('+1 day');
        }

        return round($amount, 2);
    }

    /**
     * @param array<int, array{accrualDate: string, grossAmount: float, remainingAmount: float}> $buckets
     * @param array<int, array{amount: float, periodStart: string, periodEnd: string}> $periodSettlements
     * @param array<int, float> $fifoSettlements
     * @return array{buckets: array<int, array{accrualDate: string, grossAmount: float, remainingAmount: float}>, carry: float}
     */
    private function allocateCommissionSettlementBuckets(
        array $buckets,
        array $periodSettlements,
        array $fifoSettlements
    ): array {
        $allocate = static function (array &$targetBuckets, float $amount, ?callable $accept = null): float {
            $remaining = round(max(0.0, $amount), 2);
            foreach ($targetBuckets as &$bucket) {
                if ($remaining <= 0) {
                    break;
                }
                if ($accept !== null && !$accept($bucket)) {
                    continue;
                }
                $available = max(0.0, (float) ($bucket['remainingAmount'] ?? 0));
                if ($available <= 0) {
                    continue;
                }
                $applied = min($available, $remaining);
                $bucket['remainingAmount'] = round($available - $applied, 2);
                $remaining = round($remaining - $applied, 2);
            }
            unset($bucket);
            return $remaining;
        };

        $carry = 0.0;
        foreach ($periodSettlements as $settlement) {
            $periodStart = (string) ($settlement['periodStart'] ?? '');
            $periodEnd = (string) ($settlement['periodEnd'] ?? '');
            $carry += $allocate(
                $buckets,
                (float) ($settlement['amount'] ?? 0),
                static fn(array $bucket): bool =>
                    (string) $bucket['accrualDate'] >= $periodStart && (string) $bucket['accrualDate'] <= $periodEnd
            );
        }
        foreach ($fifoSettlements as $amount) {
            $carry += max(0.0, (float) $amount);
        }
        $carry = $allocate($buckets, $carry);

        return ['buckets' => $buckets, 'carry' => round($carry, 2)];
    }

    /**
     * Commission payroll must use immutable wallet credit snapshots, not the
     * current global rate, otherwise changing settings rewrites old earnings.
     *
     * @param array<int, string> $employeeIds
     * @return array<string, array{orderCount: int, baseAmount: float}>
     */
    private function fetchCommissionPayrollMetricsByEmployeeIds(
        array $employeeIds,
        string $periodStart,
        string $periodEnd
    ): array {
        $employeeIds = array_values(array_unique(array_filter(
            array_map(static fn($id): string => trim((string) $id), $employeeIds),
            static fn(string $id): bool => $id !== ''
        )));
        if ($employeeIds === []) {
            return [];
        }

        [$placeholders, $bindings] = $this->inClause($employeeIds, 'commission_employee');
        $rows = $this->database->fetchAll(
            "SELECT we.employee_id, we.source_order_id,
                    SUM(we.amount_delta) AS amount_delta,
                    MAX(CASE WHEN we.entry_type = 'order_credit' THEN we.created_at ELSE NULL END) AS credit_created_at,
                    o.deleted_at AS order_deleted_at
             FROM wallet_entries we
             INNER JOIN orders o ON o.id = we.source_order_id
             WHERE we.employee_id IN (" . implode(', ', $placeholders) . ")
               AND we.entry_type IN ('order_credit', 'order_reversal')
             GROUP BY we.employee_id, we.source_order_id, o.deleted_at",
            $bindings
        );

        $orders = [];
        foreach ($rows as $row) {
            $employeeId = trim((string) ($row['employee_id'] ?? ''));
            $orderId = trim((string) ($row['source_order_id'] ?? ''));
            if ($employeeId === '' || $orderId === '' || ($row['order_deleted_at'] ?? null) !== null) {
                continue;
            }
            $key = $employeeId . "\0" . $orderId;
            $entryAt = $this->toIso($row['credit_created_at'] ?? null) ?? (string) ($row['credit_created_at'] ?? '');
            $orders[$key] = [
                'employeeId' => $employeeId,
                'amount' => (float) ($row['amount_delta'] ?? 0),
                'accrualDate' => $this->localDateFromUtc($entryAt),
            ];
        }

        $buckets = [];
        foreach ($orders as $order) {
            $amount = round((float) ($order['amount'] ?? 0), 2);
            if ($amount <= 0) {
                continue;
            }
            $accrualDate = (string) ($order['accrualDate'] ?? '');
            if ($accrualDate === '') {
                continue;
            }
            $employeeId = (string) $order['employeeId'];
            $buckets[$employeeId][] = [
                'accrualDate' => $accrualDate,
                'grossAmount' => $amount,
                'remainingAmount' => $amount,
            ];
        }
        foreach ($buckets as &$employeeBuckets) {
            usort($employeeBuckets, static fn(array $left, array $right): int =>
                strcmp((string) $left['accrualDate'], (string) $right['accrualDate'])
            );
        }
        unset($employeeBuckets);

        $paymentRows = $this->database->fetchAll(
            "SELECT employee_id, period_start, period_end, base_amount_snapshot,
                    bonus_amount, deduction_amount, amount_snapshot,
                    wallet_payout_id, transaction_id, paid_at
             FROM payroll_payments
             WHERE compensation_type = 'commission'
               AND employee_id IN (" . implode(', ', $placeholders) . ")
             ORDER BY paid_at ASC",
            $bindings
        );
        $legacyPayoutRows = $this->database->fetchAll(
            "SELECT employee_id, amount, paid_at
             FROM wallet_payouts
             WHERE payroll_payment_id IS NULL
               AND employee_id IN (" . implode(', ', $placeholders) . ")
             ORDER BY paid_at ASC",
            $bindings
        );

        $settlementCarry = [];
        $basePaid = [];
        $unlinkedPayrollPaid = [];
        $unlinkedPayrollBonuses = [];
        $unlinkedPayrollDeductions = [];
        $periodSettlements = [];
        $fifoSettlements = [];

        // Period-linked payroll settlements take precedence over legacy FIFO
        // payouts. Any excess becomes carry and offsets later outstanding work.
        foreach ($paymentRows as $payment) {
            $employeeId = (string) ($payment['employee_id'] ?? '');
            $base = max(0.0, (float) ($payment['base_amount_snapshot'] ?? 0));
            $isLegacySnapshot = $base === 0.0
                && (float) ($payment['amount_snapshot'] ?? 0) > 0
                && (float) ($payment['bonus_amount'] ?? 0) === 0.0
                && (float) ($payment['deduction_amount'] ?? 0) === 0.0
                && trim((string) ($payment['wallet_payout_id'] ?? '')) === ''
                && trim((string) ($payment['transaction_id'] ?? '')) === '';
            if ($isLegacySnapshot) {
                $base = (float) $payment['amount_snapshot'];
            }
            if ($employeeId === '' || $base <= 0) {
                continue;
            }
            $basePaid[$employeeId] = ($basePaid[$employeeId] ?? 0.0) + $base;
            $rowStart = (string) ($payment['period_start'] ?? '');
            $rowEnd = (string) ($payment['period_end'] ?? '');
            $periodSettlements[$employeeId][] = [
                'amount' => $base,
                'periodStart' => $rowStart,
                'periodEnd' => $rowEnd,
            ];
            if (trim((string) ($payment['wallet_payout_id'] ?? '')) === '') {
                $unlinkedPayrollPaid[$employeeId] = ($unlinkedPayrollPaid[$employeeId] ?? 0.0)
                    + max(0.0, (float) ($payment['amount_snapshot'] ?? 0));
                $unlinkedPayrollBonuses[$employeeId] = ($unlinkedPayrollBonuses[$employeeId] ?? 0.0)
                    + max(0.0, (float) ($payment['bonus_amount'] ?? 0));
                $unlinkedPayrollDeductions[$employeeId] = ($unlinkedPayrollDeductions[$employeeId] ?? 0.0)
                    + max(0.0, (float) ($payment['deduction_amount'] ?? 0));
            }
        }
        foreach ($legacyPayoutRows as $payout) {
            $employeeId = (string) ($payout['employee_id'] ?? '');
            $amount = max(0.0, (float) ($payout['amount'] ?? 0));
            if ($employeeId === '' || $amount <= 0) {
                continue;
            }
            $basePaid[$employeeId] = ($basePaid[$employeeId] ?? 0.0) + $amount;
            $fifoSettlements[$employeeId][] = $amount;
        }

        foreach ($employeeIds as $employeeId) {
            $allocation = $this->allocateCommissionSettlementBuckets(
                $buckets[$employeeId] ?? [],
                $periodSettlements[$employeeId] ?? [],
                $fifoSettlements[$employeeId] ?? []
            );
            $buckets[$employeeId] = $allocation['buckets'];
            $settlementCarry[$employeeId] = (float) $allocation['carry'];
        }

        $metrics = [];
        foreach ($employeeIds as $employeeId) {
            $employeeBuckets = $buckets[$employeeId] ?? [];
            $selectedCount = 0;
            $selectedGross = 0.0;
            $selectedOutstanding = 0.0;
            $totalGross = 0.0;
            $totalOutstanding = 0.0;
            foreach ($employeeBuckets as $bucket) {
                $gross = max(0.0, (float) ($bucket['grossAmount'] ?? 0));
                $remaining = max(0.0, (float) ($bucket['remainingAmount'] ?? 0));
                $totalGross += $gross;
                $totalOutstanding += $remaining;
                $date = (string) ($bucket['accrualDate'] ?? '');
                if ($date >= $periodStart && $date <= $periodEnd) {
                    $selectedCount++;
                    $selectedGross += $gross;
                    $selectedOutstanding += $remaining;
                }
            }
            $carry = max(0.0, (float) ($settlementCarry[$employeeId] ?? 0));
            $metrics[$employeeId] = [
                'orderCount' => $selectedCount,
                'baseAmount' => round($selectedOutstanding, 2),
                'grossBaseAmount' => round($selectedGross, 2),
                'baseEarned' => round($totalGross, 2),
                'basePaid' => round((float) ($basePaid[$employeeId] ?? 0), 2),
                'totalOutstanding' => round($totalOutstanding - $carry, 2),
                'settlementCarry' => round($carry, 2),
                'unlinkedPayrollPaid' => round((float) ($unlinkedPayrollPaid[$employeeId] ?? 0), 2),
                'unlinkedPayrollBonuses' => round((float) ($unlinkedPayrollBonuses[$employeeId] ?? 0), 2),
                'unlinkedPayrollDeductions' => round((float) ($unlinkedPayrollDeductions[$employeeId] ?? 0), 2),
            ];
        }

        return $metrics;
    }

    /**
     * @param array<int, string> $employeeIds
     * @return array<string, array<string, mixed>>
     */
    private function fetchLiveWalletAmountsByEmployeeIds(array $employeeIds): array
    {
        $employeeIds = array_values(array_unique(array_filter(
            array_map(static fn($id): string => trim((string) $id), $employeeIds),
            static fn(string $id): bool => $id !== ''
        )));
        if ($employeeIds === []) {
            return [];
        }

        [$placeholders, $bindings] = $this->inClause($employeeIds, 'wallet_employee');
        $rows = $this->database->fetchAll(
            "SELECT
                we.employee_id,
                COALESCE(SUM(we.amount_delta), 0) AS current_balance,
                COALESCE(SUM(CASE WHEN we.entry_type IN ('order_credit', 'order_reversal') THEN we.amount_delta ELSE 0 END), 0) AS base_earned,
                COALESCE(SUM(CASE WHEN we.entry_type = 'payroll_bonus' THEN GREATEST(we.amount_delta, 0) ELSE 0 END), 0) AS total_bonuses,
                COALESCE(SUM(CASE WHEN we.entry_type = 'payroll_deduction' THEN ABS(we.amount_delta) ELSE 0 END), 0) AS total_deductions,
                COALESCE(SUM(CASE WHEN we.entry_type = 'payout' THEN ABS(we.amount_delta) ELSE 0 END), 0) AS total_paid,
                MAX(we.created_at) AS last_activity_at
             FROM wallet_entries we
             LEFT JOIN orders o ON o.id = we.source_order_id
             WHERE we.employee_id IN (" . implode(', ', $placeholders) . ")
               AND (
                    (we.entry_type IN ('order_credit', 'order_reversal') AND o.created_at >= :wallet_live_order_cutoff)
                    OR
                    (we.entry_type NOT IN ('order_credit', 'order_reversal') AND we.created_at >= :wallet_live_entry_cutoff)
               )
             GROUP BY we.employee_id",
            $bindings + [
                ':wallet_live_order_cutoff' => $this->walletCutoffAtUtc(),
                ':wallet_live_entry_cutoff' => $this->walletCutoffAtUtc(),
            ]
        );

        $aggregates = [];
        foreach ($rows as $row) {
            $employeeId = trim((string) ($row['employee_id'] ?? ''));
            if ($employeeId === '') {
                continue;
            }
            $baseEarned = round((float) ($row['base_earned'] ?? 0), 2);
            $bonuses = round((float) ($row['total_bonuses'] ?? 0), 2);
            $aggregates[$employeeId] = [
                'currentBalance' => round((float) ($row['current_balance'] ?? 0), 2),
                'baseEarned' => $baseEarned,
                'totalEarned' => round($baseEarned + $bonuses, 2),
                'totalPaid' => round((float) ($row['total_paid'] ?? 0), 2),
                'totalBonuses' => $bonuses,
                'totalDeductions' => round((float) ($row['total_deductions'] ?? 0), 2),
                'lastActivityAt' => $this->toIso($row['last_activity_at'] ?? null),
            ];
        }

        return $aggregates;
    }

    /**
     * @param array<int, string> $employeeIds
     * @return array<string, float>
     */
    private function fetchCommissionBasePaidByEmployeeIds(array $employeeIds): array
    {
        if ($employeeIds === []) {
            return [];
        }
        [$placeholders, $bindings] = $this->inClause($employeeIds, 'commission_paid_employee');
        $rows = $this->database->fetchAll(
            "SELECT employee_id,
                    COALESCE(SUM(CASE
                        WHEN base_amount_snapshot = 0
                         AND amount_snapshot > 0
                         AND bonus_amount = 0
                         AND deduction_amount = 0
                         AND wallet_payout_id IS NULL
                         AND transaction_id IS NULL
                        THEN amount_snapshot
                        ELSE base_amount_snapshot
                    END), 0) AS base_paid
             FROM payroll_payments
             WHERE compensation_type = 'commission'
               AND employee_id IN (" . implode(', ', $placeholders) . ")
             GROUP BY employee_id",
            $bindings
        );

        $result = [];
        foreach ($rows as $row) {
            $result[(string) $row['employee_id']] = round((float) ($row['base_paid'] ?? 0), 2);
        }
        return $result;
    }

    /**
     * @param array<int, string> $employeeIds
     * @return array<string, array{basePaid: float, totalBonuses: float, totalDeductions: float, totalPaid: float, lastActivityAt: ?string}>
     */
    private function fetchFixedPayrollWalletMetricsByEmployeeIds(
        array $employeeIds,
        string $periodStart,
        string $periodEnd
    ): array {
        if ($employeeIds === []) {
            return [];
        }
        [$placeholders, $bindings] = $this->inClause($employeeIds, 'fixed_metric_employee');
        $bindings[':fixed_period_start'] = $periodStart;
        $bindings[':fixed_period_end'] = $periodEnd;
        $rows = $this->database->fetchAll(
            "SELECT employee_id, period_start, period_end, fixed_salary_snapshot,
                    base_amount_snapshot, bonus_amount, deduction_amount, amount_snapshot, paid_at
             FROM payroll_payments
             WHERE compensation_type = 'fixed'
               AND employee_id IN (" . implode(', ', $placeholders) . ")
               AND period_start <= :fixed_period_end
               AND period_end >= :fixed_period_start",
            $bindings
        );

        $metrics = [];
        $ensure = static function (array &$target, string $employeeId): void {
            if (!isset($target[$employeeId])) {
                $target[$employeeId] = [
                    'basePaid' => 0.0,
                    'totalBonuses' => 0.0,
                    'totalDeductions' => 0.0,
                    'totalPaid' => 0.0,
                    'lastActivityAt' => null,
                ];
            }
        };

        foreach ($rows as $row) {
            $employeeId = trim((string) ($row['employee_id'] ?? ''));
            if ($employeeId === '') {
                continue;
            }
            $rowStart = (string) ($row['period_start'] ?? '');
            $rowEnd = (string) ($row['period_end'] ?? '');
            $intersectionStart = max($periodStart, $rowStart);
            $intersectionEnd = min($periodEnd, $rowEnd);
            if ($intersectionStart > $intersectionEnd) {
                continue;
            }

            $fullBase = max(0.0, (float) ($row['base_amount_snapshot'] ?? 0));
            $salarySnapshot = max(0.0, (float) ($row['fixed_salary_snapshot'] ?? 0));
            if ($salarySnapshot > 0) {
                $calculatedFullBase = $this->calculateFixedSalaryForPeriod($salarySnapshot, $rowStart, $rowEnd);
                $calculatedIntersection = $this->calculateFixedSalaryForPeriod($salarySnapshot, $intersectionStart, $intersectionEnd);
                $ratio = $calculatedFullBase > 0 ? min(1.0, $calculatedIntersection / $calculatedFullBase) : 0.0;
            } else {
                $fullDays = (new \DateTimeImmutable($rowStart))->diff(new \DateTimeImmutable($rowEnd))->days + 1;
                $intersectionDays = (new \DateTimeImmutable($intersectionStart))->diff(new \DateTimeImmutable($intersectionEnd))->days + 1;
                $ratio = $fullDays > 0 ? min(1.0, $intersectionDays / $fullDays) : 0.0;
            }

            $ensure($metrics, $employeeId);
            $metrics[$employeeId]['basePaid'] += $fullBase * $ratio;
            $metrics[$employeeId]['totalBonuses'] += max(0.0, (float) ($row['bonus_amount'] ?? 0)) * $ratio;
            $metrics[$employeeId]['totalDeductions'] += max(0.0, (float) ($row['deduction_amount'] ?? 0)) * $ratio;
            $metrics[$employeeId]['totalPaid'] += max(0.0, (float) ($row['amount_snapshot'] ?? 0)) * $ratio;
            $paidAt = $this->toIso($row['paid_at'] ?? null);
            if ($paidAt !== null && ($metrics[$employeeId]['lastActivityAt'] === null || $paidAt > $metrics[$employeeId]['lastActivityAt'])) {
                $metrics[$employeeId]['lastActivityAt'] = $paidAt;
            }
        }

        // Legacy wallet payouts had no payroll period. Assign them to the local
        // month in which they were paid so upgrades do not resurrect salary due.
        $legacyRows = $this->database->fetchAll(
            "SELECT employee_id, amount, paid_at
             FROM wallet_payouts
             WHERE payroll_payment_id IS NULL
               AND employee_id IN (" . implode(', ', $placeholders) . ")",
            array_filter($bindings, static fn($key): bool => !in_array($key, [':fixed_period_start', ':fixed_period_end'], true), ARRAY_FILTER_USE_KEY)
        );
        foreach ($legacyRows as $row) {
            $employeeId = trim((string) ($row['employee_id'] ?? ''));
            $paidAt = $this->toIso($row['paid_at'] ?? null);
            $localPaidDate = $this->localDateFromUtc($paidAt);
            if ($employeeId === '' || $localPaidDate < $periodStart || $localPaidDate > $periodEnd) {
                continue;
            }
            $ensure($metrics, $employeeId);
            $legacyAmount = max(0.0, (float) ($row['amount'] ?? 0));
            $metrics[$employeeId]['basePaid'] += $legacyAmount;
            $metrics[$employeeId]['totalPaid'] += $legacyAmount;
            if ($paidAt !== null && ($metrics[$employeeId]['lastActivityAt'] === null || $paidAt > $metrics[$employeeId]['lastActivityAt'])) {
                $metrics[$employeeId]['lastActivityAt'] = $paidAt;
            }
        }

        foreach ($metrics as &$metric) {
            foreach (['basePaid', 'totalBonuses', 'totalDeductions', 'totalPaid'] as $key) {
                $metric[$key] = round((float) $metric[$key], 2);
            }
        }
        unset($metric);
        return $metrics;
    }

    /**
     * @param array<int, array<string, mixed>> $employees
     * @param array<string, mixed>|null $walletSettings
     * @return array<int, array<string, mixed>>
     */
    private function buildWalletCardsForEmployees(array $employees, ?array $walletSettings = null): array
    {
        if ($employees === []) {
            return [];
        }

        $effectiveSettings = $walletSettings ?? $this->fetchWalletSettings();
        $employeeIds = array_map(static fn(array $employee): string => (string) ($employee['id'] ?? ''), $employees);
        $walletAmounts = $this->fetchLiveWalletAmountsByEmployeeIds($employeeIds);
        $localNow = new \DateTimeImmutable('now', new \DateTimeZone($this->config->timezone()));
        $currentLocalDate = $localNow->format('Y-m-d');
        $monthStart = $localNow->modify('first day of this month')->format('Y-m-d');
        $monthEnd = $localNow->modify('last day of this month')->format('Y-m-d');
        $commissionMetrics = $this->fetchCommissionPayrollMetricsByEmployeeIds(
            $employeeIds,
            $this->walletCutoffDate(),
            $currentLocalDate
        );
        $fixedMetrics = $this->fetchFixedPayrollWalletMetricsByEmployeeIds($employeeIds, $monthStart, $monthEnd);

        $cards = [];
        foreach ($employees as $employee) {
            $employeeId = (string) ($employee['id'] ?? '');
            if ($employeeId === '') {
                continue;
            }

            $isCommissionBased = !empty($employee['isCommissionBased'] ?? false);
            $fixedSalary = isset($employee['fixedSalary']) ? (float) $employee['fixedSalary'] : null;
            $userUnitAmount = isset($employee['unitAmount']) ? (float) $employee['unitAmount'] : null;

            // Hybrid: commission-based with a positive fixed salary
            if ($isCommissionBased && $fixedSalary !== null && $fixedSalary > 0) {
                $compensationType = 'hybrid';
            } elseif ($isCommissionBased) {
                $compensationType = 'commission';
            } else {
                $compensationType = 'fixed';
            }

            $walletAmount = $walletAmounts[$employeeId] ?? [];

            if ($compensationType === 'fixed') {
                $periodMetrics = $fixedMetrics[$employeeId] ?? [];
                $baseEarned = max(0.0, (float) ($fixedSalary ?? 0));
                $basePaid = max(0.0, (float) ($periodMetrics['basePaid'] ?? 0));
                $totalBonuses = max(0.0, (float) ($periodMetrics['totalBonuses'] ?? 0));
                $totalDeductions = max(0.0, (float) ($periodMetrics['totalDeductions'] ?? 0));
                $totalPaid = max(0.0, (float) ($periodMetrics['totalPaid'] ?? 0));
                $totalEarned = $baseEarned + $totalBonuses;
                $currentBalance = max(0.0, $baseEarned + $totalBonuses - $totalDeductions - $totalPaid);
                $creditedOrders = 0;
                $balancePeriodStart = $monthStart;
                $balancePeriodEnd = $monthEnd;
                $lastActivityAt = $periodMetrics['lastActivityAt'] ?? ($walletAmount['lastActivityAt'] ?? null);
            } else {
                $periodMetrics = $commissionMetrics[$employeeId] ?? [];
                $baseEarned = max(0.0, (float) ($periodMetrics['baseEarned'] ?? 0));
                $basePaid = max(0.0, (float) ($periodMetrics['basePaid'] ?? 0));
                $totalBonuses = max(0.0, (float) ($walletAmount['totalBonuses'] ?? 0))
                    + max(0.0, (float) ($periodMetrics['unlinkedPayrollBonuses'] ?? 0));
                $totalDeductions = max(0.0, (float) ($walletAmount['totalDeductions'] ?? 0))
                    + max(0.0, (float) ($periodMetrics['unlinkedPayrollDeductions'] ?? 0));
                $currentBalance = (float) ($periodMetrics['totalOutstanding'] ?? 0);
                $totalEarned = $baseEarned + $totalBonuses;
                $totalPaid = (float) ($walletAmount['totalPaid'] ?? 0)
                    + max(0.0, (float) ($periodMetrics['unlinkedPayrollPaid'] ?? 0));
                $creditedOrders = (int) ($commissionMetrics[$employeeId]['orderCount'] ?? 0);
                $balancePeriodStart = $this->walletCutoffDate();
                $balancePeriodEnd = $currentLocalDate;
                $lastActivityAt = $walletAmount['lastActivityAt'] ?? null;
            }

            $cards[] = [
                'employeeId' => $employeeId,
                'employeeName' => (string) ($employee['name'] ?? 'Unknown Employee'),
                'employeeRole' => (string) ($employee['role'] ?? 'Employee'),
                'isCommissionBased' => $isCommissionBased,
                'compensationType' => $compensationType,
                'fixedSalary' => $fixedSalary,
                'unitAmount' => $userUnitAmount ?? $effectiveSettings['unitAmount'] ?? 0,
                'balancePeriodStart' => $balancePeriodStart,
                'balancePeriodEnd' => $balancePeriodEnd,
                'baseEarned' => round($baseEarned, 2),
                'basePaid' => round($basePaid, 2),
                'totalBonuses' => round($totalBonuses, 2),
                'totalDeductions' => round($totalDeductions, 2),
                'carryAdjustment' => round(min(0.0, $currentBalance), 2),
                'currentBalance' => round($currentBalance, 2),
                'totalEarned' => round($totalEarned, 2),
                'totalPaid' => round($totalPaid, 2),
                'creditedOrders' => $creditedOrders,
                'lastActivityAt' => $lastActivityAt,
            ];
        }

        usort($cards, static function (array $left, array $right): int {
            if ((float) $right['currentBalance'] !== (float) $left['currentBalance']) {
                return (float) $right['currentBalance'] <=> (float) $left['currentBalance'];
            }

            return strcmp((string) $left['employeeName'], (string) $right['employeeName']);
        });

        return $cards;
    }

    /**
     * Find an employee by ID from an array of employees.
     */
    private function findEmployeeById(array $employees, string $id): ?array
    {
        foreach ($employees as $employee) {
            if ((string) ($employee['id'] ?? '') === $id) {
                return $employee;
            }
        }
        return null;
    }

    /**
     * @param array<int, array<string, mixed>> $cards
     * @return array<string, float|int>
     */
    private function summarizeWalletCards(array $cards): array
    {
        return array_reduce(
            $cards,
            static function (array $summary, array $card): array {
                $summary['totalBalance'] += max(0.0, (float) ($card['currentBalance'] ?? 0));
                $summary['totalCarryAdjustments'] += min(0.0, (float) ($card['currentBalance'] ?? 0));
                $summary['totalEarned'] += (float) ($card['totalEarned'] ?? 0);
                $summary['totalPaid'] += (float) ($card['totalPaid'] ?? 0);
                $summary['totalBaseEarned'] += (float) ($card['baseEarned'] ?? 0);
                $summary['totalBasePaid'] += (float) ($card['basePaid'] ?? 0);
                $summary['totalBonuses'] += (float) ($card['totalBonuses'] ?? 0);
                $summary['totalDeductions'] += (float) ($card['totalDeductions'] ?? 0);
                if ((float) ($card['currentBalance'] ?? 0) > 0) {
                    $summary['employeesDue'] += 1;
                }
                $compensationType = (string) ($card['compensationType'] ?? 'commission');
                if ($compensationType === 'fixed') {
                    $summary['fixedSalaryEmployees'] += 1;
                    $summary['totalFixedSalaryDue'] += (float) ($card['currentBalance'] ?? 0);
                } elseif ($compensationType === 'hybrid') {
                    $summary['hybridEmployees'] += 1;
                }

                return $summary;
            },
            [
                'totalBalance' => 0.0,
                'totalEarned' => 0.0,
                'totalPaid' => 0.0,
                'totalBaseEarned' => 0.0,
                'totalBasePaid' => 0.0,
                'totalBonuses' => 0.0,
                'totalDeductions' => 0.0,
                'totalCarryAdjustments' => 0.0,
                'employeesDue' => 0,
                'fixedSalaryEmployees' => 0,
                'hybridEmployees' => 0,
                'totalFixedSalaryDue' => 0.0,
            ]
        );
    }

    /**
     * @param array<string, mixed> $walletSettings
     */
    private function syncWalletCreditsForPayableStatuses(array $walletSettings): void
    {
        $employees = $this->database->fetchAll(
            "SELECT id FROM users WHERE deleted_at IS NULL AND role IN ('Employee')"
        );

        if ($employees === []) {
            return;
        }

        $employeeIds = array_map(static fn(array $row): string => (string) $row['id'], $employees);
        $this->syncWalletCreditsForEmployees($employeeIds, $walletSettings);
    }

    public function fetchPayrollSettings(array $params = []): array
    {
        return $this->fetchPayrollSettingsInternal();
    }

    public function updatePayrollSettings(array $params): array
    {
        $currentUser = $this->currentUser();
        if (!$this->hasAdminAccess((string) ($currentUser['role'] ?? '')) && !$this->currentUserHasPermission('settings.editWallet')) {
            throw new RuntimeException('You do not have permission to update payroll settings.');
        }
        $current = $this->fetchPayrollSettingsInternal();
        if (array_key_exists('unitAmount', $params)) {
            $unitAmount = (float) $params['unitAmount'];
            if (!is_finite($unitAmount) || $unitAmount < 0) {
                throw new RuntimeException('Commission amount per eligible order must be a valid non-negative value.');
            }
        }
        $unitAmountType = ($params['unitAmountType'] ?? $current['unitAmountType'] ?? 'amount') === 'percentage' ? 'percentage' : 'amount';
        if ($unitAmountType === 'percentage' && (float) ($params['unitAmount'] ?? $current['unitAmount']) > 100) {
            throw new RuntimeException('Commission percentage must be between 0 and 100.');
        }
        if (array_key_exists('countedStatuses', $params)) {
            $submittedStatuses = is_array($params['countedStatuses']) ? $params['countedStatuses'] : [];
            if ($this->normalizePayrollStatuses($submittedStatuses, false) === []) {
                throw new RuntimeException('Select at least one valid order status for commission payroll.');
            }
        }
        $updated = $this->saveSingleton(
            'payroll_settings',
            'payroll-default',
            [
                'singleton' => 1,
                'unit_amount' => array_key_exists('unitAmount', $params) ? $this->formatMoney($params['unitAmount']) : $current['unitAmount'],
                'unit_amount_type' => $unitAmountType,
                'counted_statuses' => $this->jsonEncode(
                    $this->normalizePayrollStatuses(
                        is_array($params['countedStatuses'] ?? null) ? $params['countedStatuses'] : $current['countedStatuses'],
                        true
                    )
                ),
            ],
            fn(): array => $this->fetchPayrollSettingsInternal()
        );
        if (
            json_encode($current['countedStatuses']) !== json_encode($updated['countedStatuses'])
            || $current['unitAmount'] !== $updated['unitAmount']
            || $current['unitAmountType'] !== $updated['unitAmountType']
        ) {
            $this->database->transaction(fn() => $this->syncWalletCreditsForPayableStatuses([
                'unitAmount' => (float) $updated['unitAmount'],
                'unitAmountType' => $updated['unitAmountType'],
                'countedStatuses' => $updated['countedStatuses'],
            ]));
        }
        return $updated;
    }

    public function fetchPayrollEmployees(array $params = []): array
    {
        $currentUser = $this->currentUser();
        $rows = $this->database->fetchAll(
            "SELECT id, name, phone, role, image, email, address, birthday, gender, blood_group, nationality,
                    is_commission_based, fixed_salary, created_at, deleted_at, deleted_by
             FROM users
             WHERE deleted_at IS NULL AND role IN ('Employee')
             ORDER BY name ASC"
        );
        $employees = array_map(fn(array $row): array => $this->mapUser($row), $rows);

        // Attach per-user unit_amount when the column exists; fall back silently on older schemas
        try {
            $unitRows = $this->database->fetchAll(
                "SELECT id, unit_amount FROM users WHERE role IN ('Employee') AND deleted_at IS NULL"
            );
            $unitMap = [];
            foreach ($unitRows as $ur) {
                $unitMap[(string) $ur['id']] = ($ur['unit_amount'] ?? null) !== null ? (float) $ur['unit_amount'] : null;
            }
            foreach ($employees as &$emp) {
                $emp['unitAmount'] = $unitMap[$emp['id']] ?? null;
            }
            unset($emp);
        } catch (\Throwable $e) {
            // Column unit_amount does not exist yet – leave unitAmount unset
        }

        if ($this->hasAdminAccess((string) ($currentUser['role'] ?? ''))) {
            return $employees;
        }

        if ($this->isEmployeeRole((string) ($currentUser['role'] ?? ''))) {
            if (!$this->roleHasPermission((string) ($currentUser['role'] ?? ''), 'wallet.view')) {
                throw new RuntimeException('You do not have permission to view wallet or payroll information.');
            }
            return array_values(array_filter($employees, fn(array $employee): bool => $employee['id'] === (string) $currentUser['id']));
        }

        if ($this->currentUserHasPermission('payroll.view') || $this->currentUserHasPermission('payroll.pay')) {
            return $employees;
        }

        return [];
    }

    public function fetchPayrollHistory(array $params = []): array
    {
        $currentUser = $this->currentUser();
        $isEmployee = $this->isEmployeeRole((string) ($currentUser['role'] ?? ''));
        if ($isEmployee && !$this->roleHasPermission((string) ($currentUser['role'] ?? ''), 'wallet.view')) {
            throw new RuntimeException('You do not have permission to view wallet or payroll information.');
        }
        if (
            !$isEmployee
            && !$this->hasAdminAccess((string) ($currentUser['role'] ?? ''))
            && !$this->currentUserHasPermission('payroll.view')
            && !$this->currentUserHasPermission('payroll.pay')
        ) {
            throw new RuntimeException('You do not have permission to view payroll history.');
        }

        $sql = 'SELECT pp.*, a.name AS account_name, c.name AS category_name
                FROM payroll_payments pp
                LEFT JOIN accounts a ON a.id = pp.account_id
                LEFT JOIN categories c ON c.id = pp.category_id
                WHERE 1=1';
        $bindings = [];
        if ($isEmployee) {
            $sql .= ' AND pp.employee_id = :employee_id';
            $bindings[':employee_id'] = (string) $currentUser['id'];
        } elseif (!empty($params['employeeId'])) {
            $sql .= ' AND pp.employee_id = :employee_id';
            $bindings[':employee_id'] = trim((string) $params['employeeId']);
        }
        if (!empty($params['paidAtFrom'])) {
            $sql .= ' AND pp.paid_at >= :paid_at_from';
            $bindings[':paid_at_from'] = $this->normalizeDateTimeInput((string) $params['paidAtFrom']);
        }
        if (!empty($params['paidAtTo'])) {
            $sql .= ' AND pp.paid_at <= :paid_at_to';
            $bindings[':paid_at_to'] = $this->normalizeDateTimeInput((string) $params['paidAtTo']);
        }
        if (!empty($params['periodStart']) || !empty($params['periodEnd'])) {
            // Keep accepting the old period parameters for non-UI callers.
            if (!empty($params['periodStart']) && !empty($params['periodEnd'])) {
                $sql .= ' AND pp.period_start <= :period_end AND pp.period_end >= :period_start';
                $bindings[':period_start'] = $this->normalizeDateOnly((string) $params['periodStart']);
                $bindings[':period_end'] = $this->normalizeDateOnly((string) $params['periodEnd']);
            } elseif (!empty($params['periodStart'])) {
                $sql .= ' AND pp.period_end >= :period_start';
                $bindings[':period_start'] = $this->normalizeDateOnly((string) $params['periodStart']);
            } elseif (!empty($params['periodEnd'])) {
                $sql .= ' AND pp.period_start <= :period_end';
                $bindings[':period_end'] = $this->normalizeDateOnly((string) $params['periodEnd']);
            }
        }
        $sql .= ' ORDER BY pp.paid_at DESC';

        $rows = $this->database->fetchAll($sql, $bindings);
        $userMap = [];
        try {
            $users = $this->database->fetchAll('SELECT id, name, role, is_commission_based, fixed_salary FROM users WHERE deleted_at IS NULL');
            $userMap = $this->keyBy($users, 'id');
        } catch (\Throwable $e) {
            // Fallback: map names/roles from the payroll_payments rows themselves
            foreach ($rows as $row) {
                $empId = (string) ($row['employee_id'] ?? '');
                if ($empId !== '' && !isset($userMap[$empId])) {
                    $userMap[$empId] = ['id' => $empId, 'name' => $row['employee_name'] ?? null, 'role' => $row['employee_role'] ?? null];
                }
                $payerId = (string) ($row['paid_by'] ?? '');
                if ($payerId !== '' && !isset($userMap[$payerId])) {
                    $userMap[$payerId] = ['id' => $payerId, 'name' => null, 'role' => null];
                }
            }
        }
        $history = array_map(fn(array $row): array => $this->mapPayrollPayment($row, $userMap), $rows);

        try {
            $legacySql = 'SELECT wp.*, a.name AS account_name, c.name AS category_name
                          FROM wallet_payouts wp
                          LEFT JOIN accounts a ON a.id = wp.account_id
                          LEFT JOIN categories c ON c.id = wp.category_id
                          WHERE wp.payroll_payment_id IS NULL';
            $legacyBindings = [];
            $legacyEmployeeId = $isEmployee
                ? (string) $currentUser['id']
                : trim((string) ($params['employeeId'] ?? ''));
            if ($legacyEmployeeId !== '') {
                $legacySql .= ' AND wp.employee_id = :employee_id';
                $legacyBindings[':employee_id'] = $legacyEmployeeId;
            }
            foreach ($this->database->fetchAll($legacySql . ' ORDER BY wp.paid_at DESC', $legacyBindings) as $legacy) {
                $paidAtIso = $this->toIso($legacy['paid_at'] ?? null);
                $localPaidDate = $this->localDateFromUtc($paidAtIso);
                $filterStart = !empty($params['paidAtFrom'])
                    ? $this->normalizeDateTimeInput((string) $params['paidAtFrom'])
                    : '';
                $filterEnd = !empty($params['paidAtTo'])
                    ? $this->normalizeDateTimeInput((string) $params['paidAtTo'])
                    : '';
                $legacyPaidAt = $paidAtIso ? (string) $paidAtIso : ((string) ($legacy['paid_at'] ?? ''));
                if (($filterStart !== '' && $legacyPaidAt < $filterStart) || ($filterEnd !== '' && $legacyPaidAt > $filterEnd)) {
                    continue;
                }
                $history[] = $this->mapPayrollPayment(array_merge($legacy, [
                    'employee_name' => $userMap[(string) ($legacy['employee_id'] ?? '')]['name'] ?? null,
                    'employee_role' => $userMap[(string) ($legacy['employee_id'] ?? '')]['role'] ?? null,
                    'period_start' => $localPaidDate,
                    'period_end' => $localPaidDate,
                    'period_kind' => 'legacy',
                    'period_label' => 'Legacy wallet payout',
                    'unit_amount_snapshot' => 0,
                    'counted_statuses_snapshot' => '[]',
                    'order_count_snapshot' => 0,
                    'base_amount_snapshot' => (float) ($legacy['amount'] ?? 0),
                    'bonus_amount' => 0,
                    'deduction_amount' => 0,
                    'amount_snapshot' => (float) ($legacy['amount'] ?? 0),
                    'wallet_payout_id' => (string) ($legacy['id'] ?? ''),
                    'transaction_id' => $legacy['transaction_id'] ?? null,
                    'account_id' => $legacy['account_id'] ?? null,
                    'payment_method' => $legacy['payment_method'] ?? null,
                    'category_id' => $legacy['category_id'] ?? null,
                    'paid_by_name' => $userMap[(string) ($legacy['paid_by'] ?? '')]['name'] ?? null,
                    'created_at' => $legacy['created_at'] ?? $legacy['paid_at'] ?? null,
                ]), $userMap);
            }
        } catch (\Throwable $e) {
            // Legacy payout query failed (e.g. table or column missing) – skip legacy entries
        }
        usort($history, static fn(array $left, array $right): int => strcmp(
            (string) ($right['paidAt'] ?? ''),
            (string) ($left['paidAt'] ?? '')
        ));
        return $history;
    }

    public function fetchDeliveryPersonPayrollSummaries(array $params): array
    {
        $this->assertDeliveryPayrollAccess();
        [$periodStart, $periodEnd] = $this->requirePayrollPeriod($params);
        $people = $this->database->fetchAll(
            "SELECT dp.id, dp.name, dp.phone,
                    COUNT(o.id) AS order_count,
                    COALESCE(SUM(o.delivery_person_shipping_cost), 0) AS base_amount
             FROM delivery_persons dp
             LEFT JOIN orders o
               ON o.delivery_person_id = dp.id
              AND o.deleted_at IS NULL
              AND o.status = 'Completed'
              AND COALESCE(DATE(o.completed_at), o.order_date) BETWEEN :period_start AND :period_end
             WHERE dp.deleted_at IS NULL
             GROUP BY dp.id, dp.name, dp.phone
             ORDER BY dp.name ASC",
            [':period_start' => $periodStart, ':period_end' => $periodEnd]
        );
        $payments = $this->database->fetchAll(
            'SELECT delivery_person_id,
                SUBSTRING_INDEX(GROUP_CONCAT(id ORDER BY paid_at DESC, id DESC), ",", 1) AS last_payment_id,
                    COUNT(*) AS payment_count,
                    COALESCE(SUM(base_amount_snapshot - credit_amount_snapshot), 0) AS base_paid,
                    COALESCE(SUM(bonus_amount), 0) AS bonus_paid,
                    COALESCE(SUM(deduction_amount), 0) AS deduction_paid,
                    COALESCE(SUM(amount_snapshot), 0) AS net_paid,
                    MAX(paid_at) AS last_paid_at
             FROM delivery_person_payments
             WHERE period_start = :period_start AND period_end = :period_end
             GROUP BY delivery_person_id',
            [':period_start' => $periodStart, ':period_end' => $periodEnd]
        );
        $paymentMap = [];
        foreach ($payments as $payment) {
            $paymentMap[(string) $payment['delivery_person_id']] = $payment;
        }

        $credits = $this->database->fetchAll(
            'SELECT delivery_person_id, COALESCE(SUM(amount), 0) AS credit_total
             FROM delivery_person_payroll_credits
             GROUP BY delivery_person_id'
        );
        $creditMap = [];
        foreach ($credits as $credit) {
            $creditMap[(string) $credit['delivery_person_id']] = (float) ($credit['credit_total'] ?? 0);
        }
        $creditPayments = $this->database->fetchAll(
            'SELECT delivery_person_id, COALESCE(SUM(credit_amount_snapshot), 0) AS credit_paid
             FROM delivery_person_payments
             GROUP BY delivery_person_id'
        );
        $creditPaidMap = [];
        foreach ($creditPayments as $creditPayment) {
            $creditPaidMap[(string) $creditPayment['delivery_person_id']] = (float) ($creditPayment['credit_paid'] ?? 0);
        }

        return array_map(function (array $person) use ($paymentMap, $creditMap, $creditPaidMap, $periodStart, $periodEnd): array {
            $id = (string) $person['id'];
            $payment = $paymentMap[$id] ?? [];
            $orderBaseAmount = round((float) ($person['base_amount'] ?? 0), 2);
            $basePaid = round((float) ($payment['base_paid'] ?? 0), 2);
            $creditTotal = max(0.0, (float) ($creditMap[$id] ?? 0));
            $creditPaid = max(0.0, (float) ($creditPaidMap[$id] ?? 0));
            $creditBalance = round(max(0.0, $creditTotal - $creditPaid), 2);
            $baseAmount = round($orderBaseAmount + $creditBalance, 2);
            $remaining = round(max(0.0, $orderBaseAmount - $basePaid) + $creditBalance, 2);
            return [
                'deliveryPersonId' => $id,
                'deliveryPersonName' => (string) ($person['name'] ?? 'Delivery person'),
                'deliveryPersonPhone' => (string) ($person['phone'] ?? ''),
                'periodStart' => $periodStart,
                'periodEnd' => $periodEnd,
                'orderCount' => (int) ($person['order_count'] ?? 0),
                'baseAmount' => $baseAmount,
                'basePaid' => $basePaid,
                'additionalCreditBalance' => $creditBalance,
                'bonusPaid' => round((float) ($payment['bonus_paid'] ?? 0), 2),
                'deductionPaid' => round((float) ($payment['deduction_paid'] ?? 0), 2),
                'netPaid' => round((float) ($payment['net_paid'] ?? 0), 2),
                'remainingAmount' => $remaining,
                'paymentCount' => (int) ($payment['payment_count'] ?? 0),
                'paymentStatus' => $payment === [] ? 'unpaid' : ($remaining > 0.01 ? 'partial' : 'paid'),
                'lastPaymentId' => $payment['last_payment_id'] ?? null,
                'lastPaidAt' => $payment['last_paid_at'] ?? null,
            ];
        }, $people);
    }

    public function fetchDeliveryPersonPayrollCreditsPage(array $params): array
    {
        $this->assertDeliveryPayrollAccess();
        $pageSize = $this->pageSize($params);
        $offset = $this->pageOffset($params);
        $count = (int) (($this->database->fetchOne(
            'SELECT COUNT(*) AS total FROM delivery_person_payroll_credits'
        ) ?? [])['total'] ?? 0);
        $rows = $this->database->fetchAll(
            'SELECT c.id, c.delivery_person_id, dp.name AS delivery_person_name,
                    c.amount, c.note, c.created_at, c.created_by,
                    u.name AS credited_by_name
             FROM delivery_person_payroll_credits c
             INNER JOIN delivery_persons dp ON dp.id = c.delivery_person_id
             LEFT JOIN users u ON u.id = c.created_by
             ORDER BY c.created_at DESC, c.id DESC
             LIMIT ' . $pageSize . ' OFFSET ' . $offset
        );
        $data = array_map(fn(array $row): array => [
            'id' => (string) $row['id'],
            'deliveryPersonId' => (string) $row['delivery_person_id'],
            'deliveryPersonName' => (string) ($row['delivery_person_name'] ?? 'Delivery person'),
            'amount' => round((float) ($row['amount'] ?? 0), 2),
            'note' => $row['note'] ?? null,
            'createdAt' => $this->toIso($row['created_at'] ?? null),
            'createdBy' => (string) ($row['created_by'] ?? ''),
            'creditedByName' => (string) ($row['credited_by_name'] ?? 'Unknown'),
        ], $rows);

        return ['data' => $data, 'count' => $count];
    }

    public function fetchDeliveryPersonPayrollPaymentsPage(array $params): array
    {
        $this->assertDeliveryPayrollAccess();
        $pageSize = $this->pageSize($params);
        $offset = $this->pageOffset($params);
        $count = (int) (($this->database->fetchOne(
            'SELECT COUNT(*) AS total FROM delivery_person_payments'
        ) ?? [])['total'] ?? 0);
        $rows = $this->database->fetchAll(
            'SELECT p.*, dp.name AS delivery_person_name,
                    a.name AS account_name, u.name AS paid_by_name
             FROM delivery_person_payments p
             INNER JOIN delivery_persons dp ON dp.id = p.delivery_person_id
             LEFT JOIN accounts a ON a.id = p.account_id
             LEFT JOIN users u ON u.id = p.paid_by
             ORDER BY p.paid_at DESC, p.id DESC
             LIMIT ' . $pageSize . ' OFFSET ' . $offset
        );
        $data = array_map(fn(array $row): array => [
            'id' => (string) $row['id'],
            'deliveryPersonId' => (string) $row['delivery_person_id'],
            'deliveryPersonName' => (string) ($row['delivery_person_name'] ?? 'Delivery person'),
            'periodStart' => (string) $row['period_start'],
            'periodEnd' => (string) $row['period_end'],
            'periodKind' => (string) $row['period_kind'],
            'periodLabel' => (string) $row['period_label'],
            'orderCountSnapshot' => (int) ($row['order_count_snapshot'] ?? 0),
            'baseAmountSnapshot' => round((float) ($row['base_amount_snapshot'] ?? 0), 2),
            'creditAmountSnapshot' => round((float) ($row['credit_amount_snapshot'] ?? 0), 2),
            'bonusAmount' => round((float) ($row['bonus_amount'] ?? 0), 2),
            'deductionAmount' => round((float) ($row['deduction_amount'] ?? 0), 2),
            'amountSnapshot' => round((float) ($row['amount_snapshot'] ?? 0), 2),
            'isPartial' => (bool) ($row['is_partial'] ?? false),
            'transactionId' => $row['transaction_id'] ?? null,
            'accountId' => $row['account_id'] ?? null,
            'accountName' => $row['account_name'] ?? null,
            'paymentMethod' => $row['payment_method'] ?? null,
            'categoryId' => $row['category_id'] ?? null,
            'paidAt' => $this->toIso($row['paid_at'] ?? null),
            'paidBy' => (string) ($row['paid_by'] ?? ''),
            'paidByName' => (string) ($row['paid_by_name'] ?? 'Unknown'),
            'note' => $row['note'] ?? null,
        ], $rows);

        return ['data' => $data, 'count' => $count];
    }

    public function createDeliveryPersonPayrollCredit(array $params): array
    {
        $currentUser = $this->assertDeliveryPayrollAccess(true);
        $deliveryPersonId = trim((string) ($params['deliveryPersonId'] ?? ''));
        if ($deliveryPersonId === '') {
            throw new RuntimeException('Select a delivery person to credit.');
        }
        if (!is_numeric($params['amount'] ?? null)) {
            throw new RuntimeException('Enter a valid credit amount.');
        }
        $amount = round((float) $params['amount'], 2);
        if (!is_finite($amount) || $amount <= 0 || $amount > 9999999999.99) {
            throw new RuntimeException('Credit amount must be greater than zero and within the supported limit.');
        }
        $note = $this->nullableString($params['note'] ?? null);
        if ($note !== null && strlen($note) > 4000) {
            throw new RuntimeException('Credit note cannot exceed 4000 characters.');
        }

        return $this->database->transaction(function () use ($currentUser, $deliveryPersonId, $amount, $note): array {
            $person = $this->database->fetchOne(
                'SELECT id, name FROM delivery_persons WHERE id = :id AND deleted_at IS NULL LIMIT 1 FOR UPDATE',
                [':id' => $deliveryPersonId]
            );
            if ($person === null) {
                throw new RuntimeException('Delivery person not found.');
            }

            $id = $this->uuid4();
            $createdAt = $this->database->nowUtc();
            $this->database->execute(
                'INSERT INTO delivery_person_payroll_credits (
                    id, delivery_person_id, amount, note, created_by, created_at, updated_at
                ) VALUES (
                    :id, :delivery_person_id, :amount, :note, :created_by, :created_at, :updated_at
                )',
                [
                    ':id' => $id,
                    ':delivery_person_id' => $deliveryPersonId,
                    ':amount' => $this->formatMoney($amount),
                    ':note' => $note,
                    ':created_by' => (string) $currentUser['id'],
                    ':created_at' => $createdAt,
                    ':updated_at' => $createdAt,
                ]
            );

            return [
                'id' => $id,
                'deliveryPersonId' => $deliveryPersonId,
                'deliveryPersonName' => (string) $person['name'],
                'amount' => $amount,
                'note' => $note,
                'createdAt' => $this->toIso($createdAt),
                'createdBy' => (string) $currentUser['id'],
                'creditedByName' => (string) ($currentUser['name'] ?? ''),
            ];
        });
    }

    public function payDeliveryPersonPayroll(array $params): array
    {
        $currentUser = $this->assertDeliveryPayrollAccess(true);
        $deliveryPersonId = trim((string) ($params['deliveryPersonId'] ?? ''));
        if ($deliveryPersonId === '') throw new RuntimeException('Select a delivery person to pay.');
        [$periodStart, $periodEnd] = $this->requirePayrollPeriod($params);
        $bonusAmount = round((float) ($params['bonusAmount'] ?? 0), 2);
        $deductionAmount = round((float) ($params['deductionAmount'] ?? 0), 2);
        if ($bonusAmount < 0 || $deductionAmount < 0 || !is_finite($bonusAmount) || !is_finite($deductionAmount)) {
            throw new RuntimeException('Bonus and deduction amounts must be valid non-negative values.');
        }

        return $this->database->transaction(function () use ($currentUser, $deliveryPersonId, $periodStart, $periodEnd, $bonusAmount, $deductionAmount, $params): array {
            $person = $this->database->fetchOne(
                'SELECT * FROM delivery_persons WHERE id = :id AND deleted_at IS NULL LIMIT 1 FOR UPDATE',
                [':id' => $deliveryPersonId]
            );
            if ($person === null) throw new RuntimeException('Delivery person not found.');

            $baseRow = $this->database->fetchOne(
                "SELECT COUNT(*) AS order_count, COALESCE(SUM(delivery_person_shipping_cost), 0) AS base_amount
                 FROM orders
                 WHERE delivery_person_id = :delivery_person_id
                   AND deleted_at IS NULL
                   AND status = 'Completed'
                   AND COALESCE(DATE(completed_at), order_date) BETWEEN :period_start AND :period_end",
                [':delivery_person_id' => $deliveryPersonId, ':period_start' => $periodStart, ':period_end' => $periodEnd]
            ) ?? [];
            $paidRow = $this->database->fetchOne(
                'SELECT COALESCE(SUM(base_amount_snapshot - credit_amount_snapshot), 0) AS order_base_paid
                 FROM delivery_person_payments
                 WHERE delivery_person_id = :delivery_person_id AND period_start = :period_start AND period_end = :period_end',
                [':delivery_person_id' => $deliveryPersonId, ':period_start' => $periodStart, ':period_end' => $periodEnd]
            ) ?? [];
            $creditRow = $this->database->fetchOne(
                'SELECT
                    (SELECT COALESCE(SUM(amount), 0) FROM delivery_person_payroll_credits WHERE delivery_person_id = :credit_person_id)
                    - (SELECT COALESCE(SUM(credit_amount_snapshot), 0) FROM delivery_person_payments WHERE delivery_person_id = :paid_credit_person_id)
                    AS credit_balance',
                [':credit_person_id' => $deliveryPersonId, ':paid_credit_person_id' => $deliveryPersonId]
            ) ?? [];
            $orderBaseAmount = round((float) ($baseRow['base_amount'] ?? 0), 2);
            $remainingOrderBase = round(max(0.0, $orderBaseAmount - (float) ($paidRow['order_base_paid'] ?? 0)), 2);
            $creditBalance = round(max(0.0, (float) ($creditRow['credit_balance'] ?? 0)), 2);
            $remainingBase = round($remainingOrderBase + $creditBalance, 2);
            $requestedAmount = round((float) ($params['requestedAmount'] ?? 0), 2);
            $baseToPay = $requestedAmount > 0 ? min($remainingBase, $requestedAmount) : $remainingBase;
            $creditAmountToPay = round(min($creditBalance, max(0.0, $baseToPay - $remainingOrderBase)), 2);
            if ($baseToPay <= 0 && $bonusAmount <= 0) throw new RuntimeException('There is no unpaid delivery person amount for this period.');
            if ($deductionAmount > round($baseToPay + $bonusAmount, 2)) throw new RuntimeException('Deduction cannot exceed base pay plus bonus.');
            $netAmount = round($baseToPay + $bonusAmount - $deductionAmount, 2);
            if ($netAmount <= 0) throw new RuntimeException('Net payroll payment must be greater than zero.');

            $accountId = trim((string) ($params['accountId'] ?? ''));
            $paymentMethod = trim((string) ($params['paymentMethod'] ?? ''));
            $categoryId = trim((string) ($params['categoryId'] ?? ''));
            if ($accountId === '' || $paymentMethod === '' || $categoryId === '') throw new RuntimeException('Payment account, method, and expense category are required.');
            $account = $this->database->fetchOne('SELECT id, current_balance FROM accounts WHERE id = :id LIMIT 1 FOR UPDATE', [':id' => $accountId]);
            if ($account === null) throw new RuntimeException('Selected payment account was not found.');
            if ($netAmount > (float) ($account['current_balance'] ?? 0)) throw new RuntimeException('Selected account does not have enough balance.');
            if ($this->database->fetchOne("SELECT id FROM categories WHERE id = :id AND LOWER(type) = 'expense' LIMIT 1", [':id' => $categoryId]) === null) throw new RuntimeException('Select a valid expense category.');
            if ($this->database->fetchOne('SELECT id FROM payment_methods WHERE name = :name AND is_active = 1 LIMIT 1', [':name' => $paymentMethod]) === null) throw new RuntimeException('Select an active payment method.');

            $paymentId = $this->uuid4();
            $transactionId = $this->uuid4();
            $paidAt = $this->normalizeDateTimeInputWithCurrentLocalTime((string) ($params['paidAt'] ?? $this->database->nowUtc()));
            $createdAt = $this->database->nowUtc();
            $periodLabel = trim((string) ($params['periodLabel'] ?? '')) ?: ($periodStart . ' - ' . $periodEnd);
            $note = $this->nullableString($params['note'] ?? null);
            $isPartial = $baseToPay < $remainingBase - 0.01;
            $description = 'Delivery person payroll for ' . (string) ($person['name'] ?? 'Delivery person') . ' (' . $periodLabel . ')';
            $transaction = $this->createTransactionRecord([
                'id' => $transactionId,
                'date' => $paidAt,
                'type' => 'Expense',
                'category' => $categoryId,
                'accountId' => $accountId,
                'amount' => $netAmount,
                'description' => $description,
                'referenceId' => $paymentId,
                'paymentMethod' => $paymentMethod,
                'history' => [],
            ], (string) $currentUser['id'], $currentUser);
            if ((string) ($transaction['approvalStatus'] ?? 'approved') !== 'approved') throw new RuntimeException('Delivery payroll payments require an immediately approved expense transaction.');

            $this->database->execute(
                'INSERT INTO delivery_person_payments (
                    id, delivery_person_id, period_start, period_end, period_kind, period_label,
                    order_count_snapshot, base_amount_snapshot, credit_amount_snapshot, bonus_amount, deduction_amount,
                    amount_snapshot, is_partial, transaction_id, account_id, payment_method,
                    category_id, paid_at, paid_by, note, created_at, updated_at
                ) VALUES (
                    :id, :delivery_person_id, :period_start, :period_end, :period_kind, :period_label,
                    :order_count_snapshot, :base_amount_snapshot, :credit_amount_snapshot, :bonus_amount, :deduction_amount,
                    :amount_snapshot, :is_partial, :transaction_id, :account_id, :payment_method,
                    :category_id, :paid_at, :paid_by, :note, :created_at, :updated_at
                )',
                [
                    ':id' => $paymentId, ':delivery_person_id' => $deliveryPersonId, ':period_start' => $periodStart, ':period_end' => $periodEnd,
                    ':period_kind' => in_array((string) ($params['periodKind'] ?? ''), ['month', 'custom'], true) ? $params['periodKind'] : 'custom',
                    ':period_label' => $periodLabel, ':order_count_snapshot' => (int) ($baseRow['order_count'] ?? 0),
                    ':base_amount_snapshot' => $this->formatMoney($baseToPay), ':credit_amount_snapshot' => $this->formatMoney($creditAmountToPay),
                    ':bonus_amount' => $this->formatMoney($bonusAmount),
                    ':deduction_amount' => $this->formatMoney($deductionAmount), ':amount_snapshot' => $this->formatMoney($netAmount),
                    ':is_partial' => $isPartial ? 1 : 0, ':transaction_id' => $transactionId, ':account_id' => $accountId,
                    ':payment_method' => $paymentMethod, ':category_id' => $categoryId, ':paid_at' => $paidAt,
                    ':paid_by' => (string) $currentUser['id'], ':note' => $note, ':created_at' => $createdAt, ':updated_at' => $createdAt,
                ]
            );
            return $this->database->fetchOne('SELECT * FROM delivery_person_payments WHERE id = :id LIMIT 1', [':id' => $paymentId]) ?: [];
        });
    }

    public function deleteDeliveryPersonPayrollPayment(array $params): array
    {
        $actor = $this->assertDeliveryPayrollAccess(true);
        $paymentId = trim((string) ($params['id'] ?? ''));
        if ($paymentId === '') throw new RuntimeException('Missing delivery person payroll payment ID.');
        return $this->database->transaction(function () use ($actor, $paymentId): array {
            $payment = $this->database->fetchOne('SELECT * FROM delivery_person_payments WHERE id = :id LIMIT 1 FOR UPDATE', [':id' => $paymentId]);
            if ($payment === null) throw new RuntimeException('Delivery person payroll payment was not found.');
            $transactionId = trim((string) ($payment['transaction_id'] ?? ''));
            if ($transactionId !== '') {
                $transaction = $this->database->fetchOne('SELECT id, account_id, amount, account_effect_applied FROM transactions WHERE id = :id AND deleted_at IS NULL LIMIT 1 FOR UPDATE', [':id' => $transactionId]);
                if ($transaction !== null) {
                    $this->applyTransactionAccountEffect([$transaction], 'revert');
                    $this->softDeleteTransactionRowsByIds([$transactionId], $this->database->nowUtc(), (string) $actor['id']);
                }
            }
            $this->database->execute('DELETE FROM delivery_person_payments WHERE id = :id', [':id' => $paymentId]);
            return ['success' => true];
        });
    }

    public function fetchPayrollSummaries(array $params): array
    {
        $currentUser = $this->currentUser();
        if (
            $this->isEmployeeRole((string) ($currentUser['role'] ?? ''))
            && !$this->roleHasPermission((string) ($currentUser['role'] ?? ''), 'wallet.view')
        ) {
            throw new RuntimeException('You do not have permission to view wallet or payroll information.');
        }
        if (trim((string) ($params['periodStart'] ?? '')) === '' || trim((string) ($params['periodEnd'] ?? '')) === '') {
            return [];
        }
        [$periodStart, $periodEnd] = $this->requirePayrollPeriod($params);

        $settings = $this->fetchPayrollSettingsInternal();
        $targetEmployeeId = $this->isEmployeeRole((string) ($currentUser['role'] ?? ''))
            ? (string) $currentUser['id']
            : (($this->hasAdminAccess((string) ($currentUser['role'] ?? '')) || $this->currentUserHasPermission('payroll.view') || $this->currentUserHasPermission('payroll.pay'))
                ? trim((string) ($params['employeeId'] ?? ''))
                : (string) $currentUser['id']);

        $employees = $this->fetchPayrollEmployees();
        if ($targetEmployeeId !== '') {
            $employees = array_values(array_filter($employees, fn(array $employee): bool => $employee['id'] === $targetEmployeeId));
        }
        if ($employees === []) {
            return [];
        }

        $employeeIds = array_map(static fn(array $employee): string => (string) $employee['id'], $employees);
        $commissionEmployeeIds = array_values(array_filter($employeeIds, function (string $employeeId) use ($employees): bool {
            $employee = $this->findEmployeeById($employees, $employeeId);
            return !empty($employee['isCommissionBased'] ?? false);
        }));
        $fixedEmployeeIds = array_values(array_diff($employeeIds, $commissionEmployeeIds));
        $commissionMetrics = $this->fetchCommissionPayrollMetricsByEmployeeIds($commissionEmployeeIds, $periodStart, $periodEnd);
        $fixedMetrics = $this->fetchFixedPayrollWalletMetricsByEmployeeIds($fixedEmployeeIds, $periodStart, $periodEnd);

        $paymentBindings = [
            ':period_start' => $periodStart,
            ':period_end' => $periodEnd,
        ];
        $paymentSql = 'SELECT * FROM payroll_payments WHERE period_start <= :period_end AND period_end >= :period_start';
        if ($targetEmployeeId !== '') {
            $paymentSql .= ' AND employee_id = :employee_id';
            $paymentBindings[':employee_id'] = $targetEmployeeId;
        } else {
            [$paymentPlaceholders, $paymentInBindings] = $this->inClause($employeeIds, 'summary_employee');
            $paymentSql .= ' AND employee_id IN (' . implode(', ', $paymentPlaceholders) . ')';
            $paymentBindings += $paymentInBindings;
        }
        $paymentSql .= ' ORDER BY paid_at DESC';
        $paymentRows = $this->database->fetchAll($paymentSql, $paymentBindings);
        $employeeMap = $this->keyBy($employees, 'id');
        $paymentByEmployee = [];
        $paymentTotalsByEmployee = [];
        $nonExactOverlapByEmployee = [];
        foreach ($paymentRows as $row) {
            $employeeId = (string) $row['employee_id'];
            $isExactSelectedPeriod = (string) ($row['period_start'] ?? '') === $periodStart
                && (string) ($row['period_end'] ?? '') === $periodEnd;
            if (!$isExactSelectedPeriod) {
                $nonExactOverlapByEmployee[$employeeId] = true;
                continue;
            }
            $mappedPayment = $this->mapPayrollPayment($row, $employeeMap);
            // A period should normally have one payment. Keep the latest row
            // as the detail snapshot while aggregating every exact-period
            // commission top-up for the period KPIs and payment card.
            if (!isset($paymentByEmployee[$employeeId])) {
                $paymentByEmployee[$employeeId] = $mappedPayment;
            }
            if (!isset($paymentTotalsByEmployee[$employeeId])) {
                $paymentTotalsByEmployee[$employeeId] = [
                    'paymentCount' => 0,
                    'paidBaseAmount' => 0.0,
                    'paidNetAmount' => 0.0,
                    'paidBonusAmount' => 0.0,
                    'paidDeductionAmount' => 0.0,
                ];
            }
            $paymentTotalsByEmployee[$employeeId]['paymentCount']++;
            $paymentTotalsByEmployee[$employeeId]['paidBaseAmount'] += (float) ($mappedPayment['baseAmountSnapshot'] ?? 0);
            $paymentTotalsByEmployee[$employeeId]['paidNetAmount'] += (float) ($mappedPayment['netAmount'] ?? $mappedPayment['amountSnapshot'] ?? 0);
            $paymentTotalsByEmployee[$employeeId]['paidBonusAmount'] += (float) ($mappedPayment['bonusAmount'] ?? 0);
            $paymentTotalsByEmployee[$employeeId]['paidDeductionAmount'] += (float) ($mappedPayment['deductionAmount'] ?? 0);
        }

        $summaries = [];
        foreach ($employees as $employee) {
            $employeeId = (string) $employee['id'];
            $isCommissionBased = !empty($employee['isCommissionBased'] ?? false);
            $fixedSalary = isset($employee['fixedSalary']) ? (float) $employee['fixedSalary'] : null;
            $userUnitAmount = isset($employee['unitAmount']) ? (float) $employee['unitAmount'] : null;

            // Hybrid: commission-based with a positive fixed salary
            if ($isCommissionBased && $fixedSalary !== null && $fixedSalary > 0) {
                $compensationType = 'hybrid';
            } elseif ($isCommissionBased) {
                $compensationType = 'commission';
            } else {
                $compensationType = 'fixed';
            }

            if ($compensationType === 'fixed') {
                $count = 0;
                $grossBaseAmount = $this->calculateFixedSalaryForPeriod(max(0.0, (float) ($fixedSalary ?? 0)), $periodStart, $periodEnd);
                $paidMetrics = $fixedMetrics[$employeeId] ?? [];
                $estimatedAmount = max(0.0, $grossBaseAmount - (float) ($paidMetrics['basePaid'] ?? 0));
                $balancePeriodStart = $periodStart;
                $balancePeriodEnd = $periodEnd;
            } elseif ($compensationType === 'hybrid') {
                $count = (int) ($commissionMetrics[$employeeId]['orderCount'] ?? 0);
                $commissionBase = max(0.0, (float) ($commissionMetrics[$employeeId]['baseAmount'] ?? 0));
                $commissionGrossBase = (float) ($commissionMetrics[$employeeId]['grossBaseAmount'] ?? 0);
                $fixedBase = $this->calculateFixedSalaryForPeriod(max(0.0, (float) ($fixedSalary ?? 0)), $periodStart, $periodEnd);
                $grossBaseAmount = $commissionGrossBase + $fixedBase;
                $paidMetrics = $fixedMetrics[$employeeId] ?? [];
                $fixedPaid = (float) ($paidMetrics['basePaid'] ?? 0);
                $commissionPaid = max(0.0, $commissionBase - max(0.0, $commissionBase - $fixedPaid));
                $estimatedAmount = max(0.0, $fixedBase - $fixedPaid) + $commissionBase;
                $balancePeriodStart = $this->walletCutoffDate();
                $balancePeriodEnd = (new \DateTimeImmutable('now', new \DateTimeZone($this->config->timezone())))->format('Y-m-d');
            } else {
                $count = (int) ($commissionMetrics[$employeeId]['orderCount'] ?? 0);
                $grossBaseAmount = (float) ($commissionMetrics[$employeeId]['grossBaseAmount'] ?? 0);
                $estimatedAmount = max(0.0, (float) ($commissionMetrics[$employeeId]['baseAmount'] ?? 0));
                $balancePeriodStart = $this->walletCutoffDate();
                $balancePeriodEnd = (new \DateTimeImmutable('now', new \DateTimeZone($this->config->timezone())))->format('Y-m-d');
            }
            $paymentSnapshot = $paymentByEmployee[$employeeId] ?? null;
            $paymentTotals = $paymentTotalsByEmployee[$employeeId] ?? [
                'paymentCount' => 0,
                'paidBaseAmount' => 0.0,
                'paidNetAmount' => 0.0,
                'paidBonusAmount' => 0.0,
                'paidDeductionAmount' => 0.0,
            ];
            foreach (['paidBaseAmount', 'paidNetAmount', 'paidBonusAmount', 'paidDeductionAmount'] as $moneyKey) {
                $paymentTotals[$moneyKey] = round((float) $paymentTotals[$moneyKey], 2);
            }
            $hasOutstandingTopUp = $isCommissionBased && $paymentSnapshot !== null && $estimatedAmount > 0;
            $hasBlockingPeriodOverlap = !empty($nonExactOverlapByEmployee[$employeeId]);
            $remainingAmount = max(0.0, round((float) $estimatedAmount, 2));
            $paymentStatus = 'unpaid';
            if ($paymentTotals['paymentCount'] > 0) {
                $paymentStatus = $remainingAmount > 0.01 ? 'partial' : 'paid';
            }
            $summaries[] = [
                'employeeId' => $employeeId,
                'employeeName' => $employee['name'],
                'employeeRole' => $employee['role'],
                'isCommissionBased' => $isCommissionBased,
                'compensationType' => $compensationType,
                'fixedSalary' => $fixedSalary,
                'countedOrderCount' => $count,
                'unitAmount' => $userUnitAmount ?? (float) $settings['unitAmount'],
                'estimatedAmount' => $estimatedAmount,
                'baseAmount' => $estimatedAmount,
                'grossBaseAmount' => $grossBaseAmount,
                'balancePeriodStart' => $balancePeriodStart,
                'balancePeriodEnd' => $balancePeriodEnd,
                'paymentStatus' => $paymentStatus,
                'paymentSnapshot' => $paymentSnapshot,
                'paymentCount' => (int) $paymentTotals['paymentCount'],
                'paidBaseAmount' => $paymentTotals['paidBaseAmount'],
                'paidNetAmount' => $paymentTotals['paidNetAmount'],
                'paidBonusAmount' => $paymentTotals['paidBonusAmount'],
                'paidDeductionAmount' => $paymentTotals['paidDeductionAmount'],
                'periodBaseAmount' => round((float) $paymentTotals['paidBaseAmount'] + $estimatedAmount, 2),
                'remainingAmount' => $remainingAmount,
                'hasOutstandingTopUp' => $hasOutstandingTopUp,
                'hasBlockingPeriodOverlap' => $hasBlockingPeriodOverlap,
                'liveAmountDelta' => $paymentSnapshot ? $estimatedAmount : 0,
                'liveOrderCountDelta' => $paymentSnapshot ? $count - (int) ($paymentSnapshot['orderCountSnapshot'] ?? 0) : 0,
            ];
        }

        usort($summaries, static function (array $left, array $right): int {
            if ($left['paymentStatus'] !== $right['paymentStatus']) {
                return $left['paymentStatus'] === 'unpaid' ? -1 : 1;
            }
            if ((float) $right['estimatedAmount'] !== (float) $left['estimatedAmount']) {
                return (float) $right['estimatedAmount'] <=> (float) $left['estimatedAmount'];
            }
            return strcmp((string) $left['employeeName'], (string) $right['employeeName']);
        });

        return $summaries;
    }

    public function markPayrollPaid(array $params): array
    {
        // Retained as a compatibility alias, but there is only one canonical
        // payment path. It requires account details and atomically updates the
        // payroll ledger, wallet, expense transaction, and account balance.
        $payout = $this->payEmployeeWallet($params);
        $payment = $payout['payrollPayment'] ?? null;
        if (!is_array($payment)) {
            throw new RuntimeException('Payroll payment could not be recorded.');
        }
        return $payment;
    }

    public function fetchWalletSettings(array $params = []): array
    {
        $payroll = $this->fetchPayrollSettingsInternal();
        return [
            'unitAmount' => (float) $payroll['unitAmount'],
            'unitAmountType' => $payroll['unitAmountType'],
            'countedStatuses' => $payroll['countedStatuses'],
        ];
    }

    public function updateWalletSettings(array $params): array
    {
        $currentUser = $this->currentUser();
        if (!$this->hasAdminAccess((string) ($currentUser['role'] ?? '')) && !$this->currentUserHasPermission('settings.editWallet')) {
            throw new RuntimeException('You do not have permission to update wallet settings.');
        }
        $current = $this->fetchWalletSettings();
        $nextStatuses = array_key_exists('countedStatuses', $params)
            ? $this->normalizePayrollStatuses(is_array($params['countedStatuses']) ? $params['countedStatuses'] : [], true)
            : $current['countedStatuses'];
        $updated = $this->updatePayrollSettings([
            'unitAmount' => $params['unitAmount'] ?? $current['unitAmount'],
            'unitAmountType' => $params['unitAmountType'] ?? $current['unitAmountType'],
            'countedStatuses' => $nextStatuses,
        ]);

        $wallet = [
            'unitAmount' => (float) $updated['unitAmount'],
            'unitAmountType' => $updated['unitAmountType'],
            'countedStatuses' => $updated['countedStatuses'],
        ];

        return $wallet;
    }

    public function fetchEmployeeWalletCards(array $params = []): array
    {
        $employees = $this->fetchPayrollEmployees();
        if ($employees === []) {
            return [];
        }

        $walletSettings = $this->fetchWalletSettings();
        return $this->buildWalletCardsForEmployees($employees, $walletSettings);
    }

    public function fetchEmployeeWalletCardsPage(array $params = []): array
    {
        $employees = $this->fetchPayrollEmployees();
        $search = $this->normalizeReportSearchTerm((string) ($params['search'] ?? ''));
        $pageSize = $this->pageSize($params);
        $offset = $this->pageOffset($params);

        if ($search !== '') {
            $employees = array_values(array_filter($employees, function (array $employee) use ($search): bool {
                $haystack = implode(' ', array_filter([
                    (string) ($employee['name'] ?? ''),
                    (string) ($employee['phone'] ?? ''),
                    (string) ($employee['role'] ?? ''),
                ]));

                return str_contains($this->normalizeReportSearchTerm($haystack), $search);
            }));
        }

        if ($employees === []) {
            return [
                'data' => [],
                'count' => 0,
                'summary' => $this->summarizeWalletCards([]),
            ];
        }

        $walletSettings = $this->fetchWalletSettings();
        $cards = $this->buildWalletCardsForEmployees($employees, $walletSettings);

        return [
            'data' => array_slice($cards, $offset, $pageSize),
            'count' => count($cards),
            'summary' => $this->summarizeWalletCards($cards),
        ];
    }

    public function fetchMyWallet(array $params = []): ?array
    {
        $currentUser = $this->currentUser();
        if (
            $this->isEmployeeRole((string) ($currentUser['role'] ?? ''))
            && !$this->roleHasPermission((string) ($currentUser['role'] ?? ''), 'wallet.view')
        ) {
            throw new RuntimeException('You do not have permission to view your wallet.');
        }
        if (!$this->isEmployeeRole((string) ($currentUser['role'] ?? ''))) {
            return [
                'employeeId' => (string) $currentUser['id'],
                'employeeName' => (string) ($currentUser['name'] ?? 'Unknown Employee'),
                'employeeRole' => (string) ($currentUser['role'] ?? 'Employee'),
                'isCommissionBased' => true,
                'fixedSalary' => null,
                'currentBalance' => 0,
                'totalEarned' => 0,
                'totalPaid' => 0,
                'creditedOrders' => 0,
            ];
        }

        $walletSettings = $this->fetchWalletSettings();
        $employee = $this->database->fetchOne(
            'SELECT id, name, role, is_commission_based, fixed_salary FROM users WHERE id = :id AND deleted_at IS NULL LIMIT 1',
            [':id' => (string) $currentUser['id']]
        );
        // Attach per-user unit_amount when the column exists
        if ($employee !== null) {
            try {
                $unitRow = $this->database->fetchOne(
                    'SELECT unit_amount FROM users WHERE id = :id AND deleted_at IS NULL LIMIT 1',
                    [':id' => (string) $currentUser['id']]
                );
                $employee['unit_amount'] = $unitRow['unit_amount'] ?? null;
            } catch (\Throwable $e) {
                // Column unit_amount does not exist yet
            }
        }
        if ($employee === null) {
            return [
                'employeeId' => (string) $currentUser['id'],
                'employeeName' => (string) ($currentUser['name'] ?? 'Unknown Employee'),
                'employeeRole' => (string) ($currentUser['role'] ?? 'Employee'),
                'isCommissionBased' => true,
                'fixedSalary' => null,
                'currentBalance' => 0,
                'totalEarned' => 0,
                'totalPaid' => 0,
                'creditedOrders' => 0,
            ];
        }

        $mappedEmployee = $this->mapUser($employee);
        $cards = $this->buildWalletCardsForEmployees([$mappedEmployee], $walletSettings);

        return $cards[0] ?? [
            'employeeId' => (string) $currentUser['id'],
            'employeeName' => (string) ($currentUser['name'] ?? 'Unknown Employee'),
            'employeeRole' => (string) ($currentUser['role'] ?? 'Employee'),
            'isCommissionBased' => $mappedEmployee['isCommissionBased'] ?? true,
            'fixedSalary' => $mappedEmployee['fixedSalary'] ?? null,
            'currentBalance' => 0,
            'totalEarned' => 0,
            'totalPaid' => 0,
            'creditedOrders' => 0,
        ];
    }

    public function fetchWalletActivity(array $params = []): array
    {
        $currentUser = $this->currentUser();
        $isEmployee = $this->isEmployeeRole((string) ($currentUser['role'] ?? ''));
        if ($isEmployee && !$this->roleHasPermission((string) ($currentUser['role'] ?? ''), 'wallet.view')) {
            throw new RuntimeException('You do not have permission to view your wallet.');
        }
        if (
            !$isEmployee
            && !$this->hasAdminAccess((string) ($currentUser['role'] ?? ''))
            && !$this->currentUserHasPermission('payroll.view')
            && !$this->currentUserHasPermission('payroll.pay')
        ) {
            throw new RuntimeException('You do not have permission to view wallet activity.');
        }
        $targetEmployeeId = $isEmployee
            ? (string) $currentUser['id']
            : (($this->hasAdminAccess((string) ($currentUser['role'] ?? '')) || $this->currentUserHasPermission('payroll.view') || $this->currentUserHasPermission('payroll.pay'))
                ? trim((string) ($params['employeeId'] ?? ''))
                : (string) $currentUser['id']);
        $entryTypes = is_array($params['entryTypes'] ?? null) ? $params['entryTypes'] : [];
        $where = 'WHERE 1=1';
        $bindings = [];
        if ($targetEmployeeId !== '') {
            $where .= ' AND employeeId = :employee_id';
            $bindings[':employee_id'] = $targetEmployeeId;
        }
        if ($entryTypes !== []) {
            [$placeholders, $inBindings] = $this->inClause(array_map('strval', $entryTypes), 'entry_type');
            $where .= ' AND entryType IN (' . implode(', ', $placeholders) . ')';
            $bindings += $inBindings;
        }

        $rows = $this->database->fetchAll(
            "SELECT * FROM wallet_activity_with_relations {$where} ORDER BY createdAt DESC",
            $bindings
        );
        return array_map(fn(array $row): array => $this->mapWalletActivityEntry($row), $rows);
    }

    public function fetchWalletActivityPage(array $params): array
    {
        $currentUser = $this->currentUser();
        $isEmployee = $this->isEmployeeRole((string) ($currentUser['role'] ?? ''));
        if ($isEmployee && !$this->roleHasPermission((string) ($currentUser['role'] ?? ''), 'wallet.view')) {
            throw new RuntimeException('You do not have permission to view your wallet.');
        }
        if (
            !$isEmployee
            && !$this->hasAdminAccess((string) ($currentUser['role'] ?? ''))
            && !$this->currentUserHasPermission('payroll.view')
            && !$this->currentUserHasPermission('payroll.pay')
        ) {
            throw new RuntimeException('You do not have permission to view wallet activity.');
        }
        $pageSize = $this->pageSize($params);
        $offset = $this->pageOffset($params);
        $targetEmployeeId = $isEmployee
            ? (string) $currentUser['id']
            : (($this->hasAdminAccess((string) ($currentUser['role'] ?? '')) || $this->currentUserHasPermission('payroll.view') || $this->currentUserHasPermission('payroll.pay'))
                ? trim((string) ($params['employeeId'] ?? ''))
                : (string) $currentUser['id']);
        $entryTypes = is_array($params['entryTypes'] ?? null) ? $params['entryTypes'] : [];
        $where = 'WHERE 1=1';
        $bindings = [];
        if ($targetEmployeeId !== '') {
            $where .= ' AND employeeId = :employee_id';
            $bindings[':employee_id'] = $targetEmployeeId;
        }
        if ($entryTypes !== []) {
            [$placeholders, $inBindings] = $this->inClause(array_map('strval', $entryTypes), 'entry_type');
            $where .= ' AND entryType IN (' . implode(', ', $placeholders) . ')';
            $bindings += $inBindings;
        }

        $countRow = $this->database->fetchOne("SELECT COUNT(*) AS count FROM wallet_activity_with_relations {$where}", $bindings);
        $rows = $this->database->fetchAll(
            "SELECT * FROM wallet_activity_with_relations {$where} ORDER BY createdAt DESC LIMIT {$pageSize} OFFSET {$offset}",
            $bindings
        );

        return [
            'data' => array_map(fn(array $row): array => $this->mapWalletActivityEntry($row), $rows),
            'count' => (int) ($countRow['count'] ?? 0),
        ];
    }

    /** @param array<string, mixed> $payment */
    private function buildPayrollPayoutResponse(array $payment): array
    {
        $payoutId = trim((string) ($payment['wallet_payout_id'] ?? ''));
        if ($payoutId === '') {
            throw new RuntimeException('The overlapping payroll record is not linked to a payout.');
        }
        $payout = $this->database->fetchOne(
            'SELECT wp.*, a.name AS account_name, c.name AS category_name
             FROM wallet_payouts wp
             LEFT JOIN accounts a ON a.id = wp.account_id
             LEFT JOIN categories c ON c.id = wp.category_id
             WHERE wp.id = :id LIMIT 1',
            [':id' => $payoutId]
        );
        if ($payout === null) {
            throw new RuntimeException('The payroll payout record could not be found.');
        }
        $users = $this->keyBy($this->database->fetchAll(
            'SELECT id, name, role, is_commission_based, fixed_salary FROM users
             WHERE id IN (:employee_id, :paid_by)',
            [
                ':employee_id' => (string) ($payment['employee_id'] ?? ''),
                ':paid_by' => (string) ($payment['paid_by'] ?? ''),
            ]
        ), 'id');
        $mappedPayment = $this->mapPayrollPayment(array_merge($payment, [
            'account_name' => $payout['account_name'] ?? null,
            'category_name' => $payout['category_name'] ?? null,
        ]), $users);
        $response = $this->mapWalletPayout(array_merge($payout, [
            'payroll_payment_id' => $payment['id'] ?? null,
            'compensation_type' => $payment['compensation_type'] ?? null,
            'base_amount' => $payment['base_amount_snapshot'] ?? 0,
            'bonus_amount' => $payment['bonus_amount'] ?? 0,
            'deduction_amount' => $payment['deduction_amount'] ?? 0,
            'net_amount' => $payment['amount_snapshot'] ?? $payout['amount'] ?? 0,
            'period_start' => $payment['period_start'] ?? null,
            'period_end' => $payment['period_end'] ?? null,
            'paid_by_name' => $users[(string) ($payment['paid_by'] ?? '')]['name'] ?? null,
        ]));
        $response['payrollPayment'] = $mappedPayment;
        return $response;
    }

    public function payEmployeeWallet(array $params): array
    {
        $currentUser = $this->currentUser();
        if (!$this->hasAdminAccess((string) ($currentUser['role'] ?? '')) && !$this->currentUserHasPermission('payroll.pay')) {
            throw new RuntimeException('You do not have permission to pay employee payroll.');
        }

        $employeeId = trim((string) ($params['employeeId'] ?? ''));
        if ($employeeId === '') {
            throw new RuntimeException('Select an employee to pay.');
        }
        [$periodStart, $periodEnd] = $this->requirePayrollPeriod($params);
        $bonusAmount = round((float) ($params['bonusAmount'] ?? 0), 2);
        $deductionAmount = round((float) ($params['deductionAmount'] ?? 0), 2);
        if (!is_finite($bonusAmount) || !is_finite($deductionAmount) || $bonusAmount < 0 || $deductionAmount < 0) {
            throw new RuntimeException('Bonus and deduction amounts must be valid non-negative values.');
        }

        return $this->database->transaction(function () use (
            $currentUser,
            $employeeId,
            $periodStart,
            $periodEnd,
            $bonusAmount,
            $deductionAmount,
            $params
        ): array {
            // This row lock serializes overlap/balance checks for one employee,
            // preventing two concurrent requests from paying the same period.
            $employee = $this->database->fetchOne(
                'SELECT * FROM users WHERE id = :id AND deleted_at IS NULL LIMIT 1 FOR UPDATE',
                [':id' => $employeeId]
            );
            if ($employee === null || !$this->isEmployeeRole((string) ($employee['role'] ?? ''))) {
                throw new RuntimeException('A valid employee account is required for payroll.');
            }

            $overlap = $this->database->fetchOne(
                'SELECT * FROM payroll_payments
                 WHERE employee_id = :employee_id AND period_start <= :period_end AND period_end >= :period_start
                 ORDER BY paid_at DESC LIMIT 1 FOR UPDATE',
                [
                    ':employee_id' => $employeeId,
                    ':period_start' => $periodStart,
                    ':period_end' => $periodEnd,
                ]
            );
            $isExactPeriod = $overlap !== null
                && (string) ($overlap['period_start'] ?? '') === $periodStart
                && (string) ($overlap['period_end'] ?? '') === $periodEnd;
            $isMatchingRetry = false;
            if ($overlap !== null && $isExactPeriod) {
                $isMatchingRetry = abs((float) ($overlap['bonus_amount'] ?? 0) - $bonusAmount) < 0.005
                    && abs((float) ($overlap['deduction_amount'] ?? 0) - $deductionAmount) < 0.005
                    && trim((string) ($overlap['account_id'] ?? '')) === trim((string) ($params['accountId'] ?? ''))
                    && trim((string) ($overlap['payment_method'] ?? '')) === trim((string) ($params['paymentMethod'] ?? ''))
                    && trim((string) ($overlap['category_id'] ?? '')) === trim((string) ($params['categoryId'] ?? ''));
            }
            $hasExistingExactPayment = $overlap !== null && $isExactPeriod;

            $mappedEmployee = $this->mapUser($employee);
            $isCommissionBased = !empty($mappedEmployee['isCommissionBased'] ?? false);
            $fixedSalary = isset($mappedEmployee['fixedSalary']) ? (float) $mappedEmployee['fixedSalary'] : null;
            $userUnitAmount = isset($mappedEmployee['unitAmount']) ? (float) $mappedEmployee['unitAmount'] : null;

            // Hybrid: commission-based with a positive fixed salary
            if ($isCommissionBased && $fixedSalary !== null && $fixedSalary > 0) {
                $compensationType = 'hybrid';
            } elseif ($isCommissionBased) {
                $compensationType = 'commission';
            } else {
                $compensationType = 'fixed';
            }

            $walletSettings = $this->fetchWalletSettings();
            if ($compensationType === 'fixed') {
                $grossBaseAmount = $this->calculateFixedSalaryForPeriod(max(0.0, (float) ($fixedSalary ?? 0)), $periodStart, $periodEnd);
                $legacyMetrics = $this->fetchFixedPayrollWalletMetricsByEmployeeIds([$employeeId], $periodStart, $periodEnd);
                $baseAmount = max(0.0, $grossBaseAmount - (float) ($legacyMetrics[$employeeId]['basePaid'] ?? 0));
                $orderCount = 0;
            } elseif ($compensationType === 'hybrid') {
                $this->syncWalletCreditsForEmployees([$employeeId], $walletSettings);
                $commissionMetrics = $this->fetchCommissionPayrollMetricsByEmployeeIds([$employeeId], $periodStart, $periodEnd);
                $commissionBase = max(0.0, (float) ($commissionMetrics[$employeeId]['baseAmount'] ?? 0));
                $commissionGrossBase = (float) ($commissionMetrics[$employeeId]['grossBaseAmount'] ?? 0);
                $orderCount = (int) ($commissionMetrics[$employeeId]['orderCount'] ?? 0);
                $fixedBase = $this->calculateFixedSalaryForPeriod(max(0.0, (float) ($fixedSalary ?? 0)), $periodStart, $periodEnd);
                $grossBaseAmount = $commissionGrossBase + $fixedBase;
                $legacyMetrics = $this->fetchFixedPayrollWalletMetricsByEmployeeIds([$employeeId], $periodStart, $periodEnd);
                $fixedPaid = (float) ($legacyMetrics[$employeeId]['basePaid'] ?? 0);
                $baseAmount = max(0.0, $fixedBase - $fixedPaid) + $commissionBase;
            } else {
                $this->syncWalletCreditsForEmployees([$employeeId], $walletSettings);
                $commissionMetrics = $this->fetchCommissionPayrollMetricsByEmployeeIds([$employeeId], $periodStart, $periodEnd);
                $grossBaseAmount = max(0.0, (float) ($commissionMetrics[$employeeId]['grossBaseAmount'] ?? 0));
                $orderCount = (int) ($commissionMetrics[$employeeId]['orderCount'] ?? 0);
                $baseAmount = max(0.0, (float) ($commissionMetrics[$employeeId]['baseAmount'] ?? 0));
            }
            $baseAmount = round($baseAmount, 2);
            if ($overlap !== null) {
                if ($baseAmount <= 0 && $isMatchingRetry && trim((string) ($overlap['wallet_payout_id'] ?? '')) !== '') {
                    return $this->buildPayrollPayoutResponse($overlap);
                }
                if (!$isExactPeriod) {
                    throw new RuntimeException('This employee already has payroll recorded for an overlapping period.');
                }
                if ($baseAmount <= 0 && $bonusAmount <= 0) {
                    throw new RuntimeException('There is no unpaid base amount or bonus for this employee in the selected period.');
                }
            }
            if ($baseAmount <= 0 && $bonusAmount <= 0) {
                throw new RuntimeException('There is no unpaid base amount or bonus for this employee in the selected period.');
            }
            if ($deductionAmount > round($baseAmount + $bonusAmount, 2)) {
                throw new RuntimeException('Deduction cannot exceed base pay plus bonus.');
            }
            $netAmount = round($baseAmount + $bonusAmount - $deductionAmount, 2);
            $maxNet = $netAmount;
            $requestedAmount = round((float) ($params['requestedAmount'] ?? 0), 2);
            $isPartial = false;
            if ($requestedAmount > 0 && $requestedAmount < $maxNet) {
                $netAmount = round($requestedAmount, 2);
                $isPartial = true;
            }
            if ($netAmount <= 0) {
                throw new RuntimeException('Net payroll payout must be greater than zero.');
            }
            if (!$isPartial && array_key_exists('amount', $params) && abs((float) $params['amount'] - $netAmount) > 0.01) {
                throw new RuntimeException('Payroll changed while this form was open. Refresh and review the recalculated net amount.');
            }

            $accountId = trim((string) ($params['accountId'] ?? ''));
            $paymentMethod = trim((string) ($params['paymentMethod'] ?? ''));
            $categoryId = trim((string) ($params['categoryId'] ?? ''));
            if ($accountId === '' || $paymentMethod === '' || $categoryId === '') {
                throw new RuntimeException('Payment account, method, and payroll expense category are required.');
            }
            $account = $this->database->fetchOne(
                'SELECT id, current_balance FROM accounts WHERE id = :id LIMIT 1 FOR UPDATE',
                [':id' => $accountId]
            );
            if ($account === null) {
                throw new RuntimeException('Selected payment account was not found.');
            }
            if ($netAmount > (float) ($account['current_balance'] ?? 0)) {
                throw new RuntimeException('Selected account does not have enough balance.');
            }
            if ($this->database->fetchOne(
                "SELECT id FROM categories WHERE id = :id AND LOWER(type) = 'expense' LIMIT 1",
                [':id' => $categoryId]
            ) === null) {
                throw new RuntimeException('Select a valid expense category for payroll.');
            }
            if ($this->database->fetchOne(
                'SELECT id FROM payment_methods WHERE name = :name AND is_active = 1 LIMIT 1',
                [':name' => $paymentMethod]
            ) === null) {
                throw new RuntimeException('Select an active payment method.');
            }

            $payrollPaymentId = $this->uuid4();
            $payoutId = $this->uuid4();
            $transactionId = $this->uuid4();
            $createdAt = $this->database->nowUtc();
            $paidAt = $this->normalizeDateTimeInputWithCurrentLocalTime((string) ($params['paidAt'] ?? $createdAt));
            $periodKind = in_array((string) ($params['periodKind'] ?? ''), ['month', 'custom'], true)
                ? (string) $params['periodKind']
                : 'custom';
            $periodLabel = trim((string) ($params['periodLabel'] ?? '')) ?: ($periodStart . ' - ' . $periodEnd);
            $note = $this->nullableString($params['note'] ?? null);
            $partialSuffix = $isPartial ? ' (partial payment of ' . $this->formatMoney($netAmount) . ')' : '';
            $description = 'Payroll payout to ' . (string) ($employee['name'] ?? 'Employee')
                . ' (' . $periodLabel . $partialSuffix . '; base ' . $this->formatMoney($baseAmount)
                . ', bonus ' . $this->formatMoney($bonusAmount)
                . ', deduction ' . $this->formatMoney($deductionAmount) . ')';

            $transactionRecord = $this->createTransactionRecord([
                'id' => $transactionId,
                'date' => $paidAt,
                'type' => 'Expense',
                'category' => $categoryId,
                'accountId' => $accountId,
                'amount' => $netAmount,
                'description' => $description,
                'referenceId' => $payoutId,
                'paymentMethod' => $paymentMethod,
                'history' => [],
            ], (string) $currentUser['id'], $currentUser);
            if ((string) ($transactionRecord['approvalStatus'] ?? 'approved') !== 'approved') {
                throw new RuntimeException('Payroll payouts require an immediately approved expense transaction.');
            }

            $this->database->execute(
                'INSERT INTO payroll_payments (
                    id, employee_id, period_start, period_end, period_kind, period_label,
                    unit_amount_snapshot, counted_statuses_snapshot, order_count_snapshot,
                    compensation_type, fixed_salary_snapshot, base_amount_snapshot,
                    bonus_amount, deduction_amount, amount_snapshot, is_partial, wallet_payout_id,
                    transaction_id, account_id, payment_method, category_id,
                    paid_at, paid_by, note, created_at, updated_at
                ) VALUES (
                    :id, :employee_id, :period_start, :period_end, :period_kind, :period_label,
                    :unit_amount_snapshot, :counted_statuses_snapshot, :order_count_snapshot,
                    :compensation_type, :fixed_salary_snapshot, :base_amount_snapshot,
                    :bonus_amount, :deduction_amount, :amount_snapshot, :is_partial, :wallet_payout_id,
                    :transaction_id, :account_id, :payment_method, :category_id,
                    :paid_at, :paid_by, :note, :created_at, :updated_at
                )',
                [
                    ':id' => $payrollPaymentId,
                    ':employee_id' => $employeeId,
                    ':period_start' => $periodStart,
                    ':period_end' => $periodEnd,
                    ':period_kind' => $periodKind,
                    ':period_label' => $periodLabel,
                    ':unit_amount_snapshot' => $userUnitAmount ?? $this->formatMoney($walletSettings['unitAmount'] ?? 0),
                    ':counted_statuses_snapshot' => $this->jsonEncode($walletSettings['countedStatuses'] ?? []),
                    ':order_count_snapshot' => $orderCount,
                    ':compensation_type' => $compensationType,
                    ':fixed_salary_snapshot' => in_array($compensationType, ['fixed', 'hybrid'], true) ? $this->formatMoney($fixedSalary ?? 0) : null,
                    ':base_amount_snapshot' => $this->formatMoney(
                        $isPartial
                            ? max(0.0, min($baseAmount, $netAmount - $bonusAmount + $deductionAmount))
                            : $baseAmount
                    ),
                    ':bonus_amount' => $this->formatMoney($bonusAmount),
                    ':deduction_amount' => $this->formatMoney($deductionAmount),
                    ':amount_snapshot' => $this->formatMoney($netAmount),
                    ':is_partial' => $isPartial ? 1 : 0,
                    ':wallet_payout_id' => $payoutId,
                    ':transaction_id' => $transactionId,
                    ':account_id' => $accountId,
                    ':payment_method' => $paymentMethod,
                    ':category_id' => $categoryId,
                    ':paid_at' => $paidAt,
                    ':paid_by' => (string) $currentUser['id'],
                    ':note' => $note,
                    ':created_at' => $createdAt,
                    ':updated_at' => $createdAt,
                ]
            );

            $this->database->execute(
                'INSERT INTO wallet_payouts (
                    id, employee_id, amount, account_id, payment_method, category_id, transaction_id,
                    payroll_payment_id, paid_at, paid_by, note, created_at, updated_at
                ) VALUES (
                    :id, :employee_id, :amount, :account_id, :payment_method, :category_id, :transaction_id,
                    :payroll_payment_id, :paid_at, :paid_by, :note, :created_at, :updated_at
                )',
                [
                    ':id' => $payoutId,
                    ':employee_id' => $employeeId,
                    ':amount' => $this->formatMoney($netAmount),
                    ':account_id' => $accountId,
                    ':payment_method' => $paymentMethod,
                    ':category_id' => $categoryId,
                    ':transaction_id' => $transactionId,
                    ':payroll_payment_id' => $payrollPaymentId,
                    ':paid_at' => $paidAt,
                    ':paid_by' => (string) $currentUser['id'],
                    ':note' => $note,
                    ':created_at' => $createdAt,
                    ':updated_at' => $createdAt,
                ]
            );

            $walletEntries = [];
            if ($bonusAmount > 0) {
                $walletEntries[] = [
                    'employee_id' => $employeeId,
                    'entry_type' => 'payroll_bonus',
                    'amount_delta' => $bonusAmount,
                    'payroll_payment_id' => $payrollPaymentId,
                    'note' => 'Payroll bonus for ' . $periodLabel . '.',
                    'created_at' => $createdAt,
                    'created_by' => (string) $currentUser['id'],
                ];
            }
            if ($deductionAmount > 0) {
                $walletEntries[] = [
                    'employee_id' => $employeeId,
                    'entry_type' => 'payroll_deduction',
                    'amount_delta' => -$deductionAmount,
                    'payroll_payment_id' => $payrollPaymentId,
                    'note' => 'Payroll deduction for ' . $periodLabel . '.',
                    'created_at' => $createdAt,
                    'created_by' => (string) $currentUser['id'],
                ];
            }
            $walletEntries[] = [
                'employee_id' => $employeeId,
                'entry_type' => 'payout',
                'amount_delta' => -$netAmount,
                'wallet_payout_id' => $payoutId,
                'payroll_payment_id' => $payrollPaymentId,
                'note' => $note ?? $description,
                'created_at' => $createdAt,
                'created_by' => (string) $currentUser['id'],
            ];
            $this->insertWalletEntryRows($walletEntries);

            $payment = $this->database->fetchOne(
                'SELECT * FROM payroll_payments WHERE id = :id LIMIT 1',
                [':id' => $payrollPaymentId]
            );
            return $this->buildPayrollPayoutResponse($payment ?? throw new RuntimeException('Payroll payment was not saved.'));
        });
    }

    public function deleteEmployeeWalletPayout(array $params): array
    {
        $currentUser = $this->currentUser();
        if (!$this->hasAdminAccess((string) ($currentUser['role'] ?? '')) && !$this->currentUserHasPermission('payroll.deletePayments')) {
            throw new RuntimeException('You do not have permission to delete payroll payments.');
        }

        $requestedId = trim((string) ($params['id'] ?? ''));
        if ($requestedId === '') {
            throw new RuntimeException('Missing payout or payroll payment ID.');
        }

        return $this->database->transaction(function () use ($requestedId): array {
            // The UI historically sent either wallet-entry ID or payout ID;
            // payroll history now sends payroll-payment ID. Resolve all three.
            $payout = $this->database->fetchOne(
                'SELECT * FROM wallet_payouts
                 WHERE id = :payout_id OR payroll_payment_id = :payroll_payment_id
                 LIMIT 1 FOR UPDATE',
                [':payout_id' => $requestedId, ':payroll_payment_id' => $requestedId]
            );
            $entry = null;
            if ($payout === null) {
                $entry = $this->database->fetchOne(
                    'SELECT * FROM wallet_entries
                      WHERE (id = :entry_id OR wallet_payout_id = :entry_payout_id OR payroll_payment_id = :entry_payroll_id)
                        AND entry_type = \'payout\'
                      ORDER BY CASE WHEN id = :preferred_entry_id THEN 0 ELSE 1 END
                      LIMIT 1 FOR UPDATE',
                    [
                        ':entry_id' => $requestedId,
                        ':entry_payout_id' => $requestedId,
                        ':entry_payroll_id' => $requestedId,
                        ':preferred_entry_id' => $requestedId,
                    ]
                );
                $resolvedPayoutId = trim((string) ($entry['wallet_payout_id'] ?? ''));
                if ($resolvedPayoutId !== '') {
                    $payout = $this->database->fetchOne(
                        'SELECT * FROM wallet_payouts WHERE id = :id LIMIT 1 FOR UPDATE',
                        [':id' => $resolvedPayoutId]
                    );
                }
            }
            $payrollPaymentId = trim((string) ($payout['payroll_payment_id'] ?? $entry['payroll_payment_id'] ?? ''));
            $payment = null;
            if ($payrollPaymentId !== '') {
                $payment = $this->database->fetchOne(
                    'SELECT * FROM payroll_payments WHERE id = :id LIMIT 1 FOR UPDATE',
                    [':id' => $payrollPaymentId]
                );
            } elseif ($payout !== null) {
                $payment = $this->database->fetchOne(
                    'SELECT * FROM payroll_payments WHERE wallet_payout_id = :id LIMIT 1 FOR UPDATE',
                    [':id' => (string) $payout['id']]
                );
                $payrollPaymentId = trim((string) ($payment['id'] ?? ''));
            } else {
                $payment = $this->database->fetchOne(
                    'SELECT * FROM payroll_payments WHERE id = :id LIMIT 1 FOR UPDATE',
                    [':id' => $requestedId]
                );
                $payrollPaymentId = trim((string) ($payment['id'] ?? ''));
                $resolvedPayoutId = trim((string) ($payment['wallet_payout_id'] ?? ''));
                if ($resolvedPayoutId !== '') {
                    $payout = $this->database->fetchOne(
                        'SELECT * FROM wallet_payouts WHERE id = :id LIMIT 1 FOR UPDATE',
                        [':id' => $resolvedPayoutId]
                    );
                }
            }
            if ($payout === null && $payment !== null) {
                $resolvedPayoutId = trim((string) ($payment['wallet_payout_id'] ?? ''));
                if ($resolvedPayoutId !== '') {
                    $payout = $this->database->fetchOne(
                        'SELECT * FROM wallet_payouts WHERE id = :id LIMIT 1 FOR UPDATE',
                        [':id' => $resolvedPayoutId]
                    );
                }
            }
            if ($payout === null && $payment === null && $entry === null) {
                $nonPayoutEntry = $this->database->fetchOne(
                    'SELECT entry_type FROM wallet_entries WHERE id = :id LIMIT 1 FOR UPDATE',
                    [':id' => $requestedId]
                );
                if ($nonPayoutEntry !== null) {
                    throw new RuntimeException('Only payroll payout entries can be deleted from the payroll page.');
                }
                return ['success' => true];
            }

            $payoutId = trim((string) ($payout['id'] ?? ''));
            $transactionId = trim((string) ($payout['transaction_id'] ?? $payment['transaction_id'] ?? ''));
            $transaction = null;
            if ($transactionId !== '') {
                $transaction = $this->database->fetchOne(
                    'SELECT id, type, account_id, to_account_id, amount, account_effect_applied
                     FROM transactions WHERE id = :id LIMIT 1 FOR UPDATE',
                    [':id' => $transactionId]
                );
            }

            if ($payoutId !== '' || $payrollPaymentId !== '') {
                $whereParts = [];
                $bindings = [];
                if ($payoutId !== '') {
                    $whereParts[] = 'wallet_payout_id = :wallet_payout_id';
                    $bindings[':wallet_payout_id'] = $payoutId;
                }
                if ($payrollPaymentId !== '') {
                    $whereParts[] = 'payroll_payment_id = :payroll_payment_id';
                    $bindings[':payroll_payment_id'] = $payrollPaymentId;
                }
                $this->database->execute('DELETE FROM wallet_entries WHERE ' . implode(' OR ', $whereParts), $bindings);
            } elseif ($entry !== null) {
                $this->database->execute('DELETE FROM wallet_entries WHERE id = :id', [':id' => (string) $entry['id']]);
            }

            if ($payrollPaymentId !== '') {
                $this->database->execute('DELETE FROM payroll_payments WHERE id = :id', [':id' => $payrollPaymentId]);
            }
            // wallet_payouts has a restrictive FK to transactions, so delete it
            // before reverting/removing the linked transaction.
            if ($payoutId !== '') {
                $this->database->execute('DELETE FROM wallet_payouts WHERE id = :id', [':id' => $payoutId]);
            }
            if ($transaction !== null) {
                $this->applyTransactionAccountEffect([$transaction], 'revert');
                $this->database->execute('DELETE FROM transactions WHERE id = :id', [':id' => $transactionId]);
            }

            return ['success' => true];
        });
    }

    private function buildRecycleBinItems(): array
    {
        $users = $this->keyBy($this->database->fetchAll('SELECT id, name, phone, role FROM users'), 'id');
        $customers = $this->keyBy($this->database->fetchAll('SELECT id, name, phone FROM customers'), 'id');
        $vendors = $this->keyBy($this->database->fetchAll('SELECT id, name, phone FROM vendors'), 'id');
        $accounts = $this->keyBy($this->database->fetchAll('SELECT id, name FROM accounts'), 'id');

        $deletedCustomers = $this->database->fetchAll(
            'SELECT id, name, phone, address, total_orders, due_amount, created_at, created_by, deleted_at, deleted_by
             FROM customers WHERE deleted_at IS NOT NULL ORDER BY deleted_at DESC'
        );
        $deletedOrders = $this->database->fetchAll(
            'SELECT id, order_number, order_date, customer_id, created_by, status, total, created_at, deleted_at, deleted_by
             FROM orders WHERE deleted_at IS NOT NULL ORDER BY deleted_at DESC'
        );
        $deletedBills = $this->database->fetchAll(
            'SELECT id, bill_number, bill_date, vendor_id, created_by, status, total, created_at, deleted_at, deleted_by
             FROM bills WHERE deleted_at IS NOT NULL ORDER BY deleted_at DESC'
        );
        $deletedTransactions = $this->database->fetchAll(
            'SELECT id, date, type, category, account_id, to_account_id, amount, description, reference_id, contact_id, payment_method, created_by, deleted_at, deleted_by, created_at
             FROM transactions WHERE deleted_at IS NOT NULL ORDER BY deleted_at DESC'
        );
        $deletedUsers = $this->database->fetchAll(
            'SELECT id, name, phone, role, created_at, deleted_at, deleted_by FROM users WHERE deleted_at IS NOT NULL ORDER BY deleted_at DESC'
        );
        $deletedVendors = $this->database->fetchAll(
            'SELECT id, name, phone, address, total_purchases, due_amount, created_at, created_by, deleted_at, deleted_by
             FROM vendors WHERE deleted_at IS NOT NULL ORDER BY deleted_at DESC'
        );
        $deletedProducts = $this->database->fetchAll(
            'SELECT id, name, category, stock, created_at, created_by, deleted_at, deleted_by
             FROM products WHERE deleted_at IS NOT NULL ORDER BY deleted_at DESC'
        );

        $items = [];

        foreach ($deletedCustomers as $row) {
            $items[] = [
                'id' => (string) $row['id'],
                'entityType' => 'customer',
                'title' => (string) ($row['name'] ?? 'Unnamed Customer'),
                'description' => implode(' • ', array_values(array_filter([(string) ($row['phone'] ?? ''), (string) ($row['address'] ?? '')]))),
                'details' => [
                    'Orders: ' . (int) ($row['total_orders'] ?? 0),
                    'Due: ' . (float) ($row['due_amount'] ?? 0),
                ],
                'deletedAt' => $this->toIso($row['deleted_at'] ?? null) ?? (string) ($row['deleted_at'] ?? ''),
                'deletedBy' => $this->nullableString($row['deleted_by'] ?? null),
                'deletedByName' => $users[(string) ($row['deleted_by'] ?? '')]['name'] ?? null,
                'createdAt' => $this->toIso($row['created_at'] ?? null),
                'createdBy' => $this->nullableString($row['created_by'] ?? null),
                'createdByName' => $users[(string) ($row['created_by'] ?? '')]['name'] ?? null,
                'amount' => (float) ($row['due_amount'] ?? 0),
            ];
        }

        foreach ($deletedOrders as $row) {
            $customer = $customers[(string) ($row['customer_id'] ?? '')] ?? null;
            $items[] = [
                'id' => (string) $row['id'],
                'entityType' => 'order',
                'title' => (string) ($row['order_number'] ?? $row['id']),
                'description' => implode(' • ', array_values(array_filter([(string) ($customer['name'] ?? ''), (string) ($customer['phone'] ?? '')]))),
                'details' => array_values(array_filter([
                    !empty($row['order_date']) ? 'Order Date: ' . (string) $row['order_date'] : '',
                    !empty($row['status']) ? 'Status: ' . (string) $row['status'] : '',
                ])),
                'deletedAt' => $this->toIso($row['deleted_at'] ?? null) ?? (string) ($row['deleted_at'] ?? ''),
                'deletedBy' => $this->nullableString($row['deleted_by'] ?? null),
                'deletedByName' => $users[(string) ($row['deleted_by'] ?? '')]['name'] ?? null,
                'createdAt' => $this->toIso($row['created_at'] ?? null),
                'createdBy' => $this->nullableString($row['created_by'] ?? null),
                'createdByName' => $users[(string) ($row['created_by'] ?? '')]['name'] ?? null,
                'status' => $this->nullableString($row['status'] ?? null),
                'amount' => (float) ($row['total'] ?? 0),
            ];
        }

        foreach ($deletedBills as $row) {
            $vendor = $vendors[(string) ($row['vendor_id'] ?? '')] ?? null;
            $items[] = [
                'id' => (string) $row['id'],
                'entityType' => 'bill',
                'title' => (string) ($row['bill_number'] ?? $row['id']),
                'description' => implode(' • ', array_values(array_filter([(string) ($vendor['name'] ?? ''), (string) ($vendor['phone'] ?? '')]))),
                'details' => array_values(array_filter([
                    !empty($row['bill_date']) ? 'Bill Date: ' . (string) $row['bill_date'] : '',
                    !empty($row['status']) ? 'Status: ' . (string) $row['status'] : '',
                ])),
                'deletedAt' => $this->toIso($row['deleted_at'] ?? null) ?? (string) ($row['deleted_at'] ?? ''),
                'deletedBy' => $this->nullableString($row['deleted_by'] ?? null),
                'deletedByName' => $users[(string) ($row['deleted_by'] ?? '')]['name'] ?? null,
                'createdAt' => $this->toIso($row['created_at'] ?? null),
                'createdBy' => $this->nullableString($row['created_by'] ?? null),
                'createdByName' => $users[(string) ($row['created_by'] ?? '')]['name'] ?? null,
                'status' => $this->nullableString($row['status'] ?? null),
                'amount' => (float) ($row['total'] ?? 0),
            ];
        }

        foreach ($deletedTransactions as $row) {
            $contact = $customers[(string) ($row['contact_id'] ?? '')] ?? $vendors[(string) ($row['contact_id'] ?? '')] ?? null;
            $account = $accounts[(string) ($row['account_id'] ?? '')] ?? null;
            $toAccount = $accounts[(string) ($row['to_account_id'] ?? '')] ?? null;
            $items[] = [
                'id' => (string) $row['id'],
                'entityType' => 'transaction',
                'title' => (string) ($row['description'] ?? (($row['type'] ?? 'Transaction') . ' Transaction')),
                'description' => implode(' • ', array_values(array_filter([(string) ($row['type'] ?? ''), (string) ($row['category'] ?? ''), (string) ($account['name'] ?? '')]))),
                'details' => array_values(array_filter([
                    (string) ($contact['name'] ?? ''),
                    !empty($toAccount['name']) ? 'To: ' . (string) $toAccount['name'] : '',
                    !empty($row['date']) ? 'Date: ' . (string) $row['date'] : '',
                    !empty($row['payment_method']) ? 'Method: ' . (string) $row['payment_method'] : '',
                ])),
                'deletedAt' => $this->toIso($row['deleted_at'] ?? null) ?? (string) ($row['deleted_at'] ?? ''),
                'deletedBy' => $this->nullableString($row['deleted_by'] ?? null),
                'deletedByName' => $users[(string) ($row['deleted_by'] ?? '')]['name'] ?? null,
                'createdAt' => $this->toIso($row['date'] ?? $row['created_at'] ?? null),
                'createdBy' => $this->nullableString($row['created_by'] ?? null),
                'createdByName' => $users[(string) ($row['created_by'] ?? '')]['name'] ?? null,
                'status' => $this->nullableString($row['type'] ?? null),
                'amount' => (float) ($row['amount'] ?? 0),
            ];
        }

        foreach ($deletedUsers as $row) {
            $items[] = [
                'id' => (string) $row['id'],
                'entityType' => 'user',
                'title' => (string) ($row['name'] ?? 'Unnamed User'),
                'description' => implode(' • ', array_values(array_filter([(string) ($row['role'] ?? ''), (string) ($row['phone'] ?? '')]))),
                'details' => array_values(array_filter([
                    !empty($row['created_at']) ? 'Created: ' . substr((string) $row['created_at'], 0, 10) : '',
                ])),
                'deletedAt' => $this->toIso($row['deleted_at'] ?? null) ?? (string) ($row['deleted_at'] ?? ''),
                'deletedBy' => $this->nullableString($row['deleted_by'] ?? null),
                'deletedByName' => $users[(string) ($row['deleted_by'] ?? '')]['name'] ?? null,
                'createdAt' => $this->toIso($row['created_at'] ?? null),
                'status' => $this->nullableString($row['role'] ?? null),
            ];
        }

        foreach ($deletedVendors as $row) {
            $items[] = [
                'id' => (string) $row['id'],
                'entityType' => 'vendor',
                'title' => (string) ($row['name'] ?? 'Unnamed Vendor'),
                'description' => implode(' • ', array_values(array_filter([(string) ($row['phone'] ?? ''), (string) ($row['address'] ?? '')]))),
                'details' => [
                    'Purchases: ' . (int) ($row['total_purchases'] ?? 0),
                    'Due: ' . (float) ($row['due_amount'] ?? 0),
                ],
                'deletedAt' => $this->toIso($row['deleted_at'] ?? null) ?? (string) ($row['deleted_at'] ?? ''),
                'deletedBy' => $this->nullableString($row['deleted_by'] ?? null),
                'deletedByName' => $users[(string) ($row['deleted_by'] ?? '')]['name'] ?? null,
                'createdAt' => $this->toIso($row['created_at'] ?? null),
                'createdBy' => $this->nullableString($row['created_by'] ?? null),
                'createdByName' => $users[(string) ($row['created_by'] ?? '')]['name'] ?? null,
                'amount' => (float) ($row['due_amount'] ?? 0),
            ];
        }

        foreach ($deletedProducts as $row) {
            $items[] = [
                'id' => (string) $row['id'],
                'entityType' => 'product',
                'title' => (string) ($row['name'] ?? 'Unnamed Product'),
                'description' => (string) ($row['category'] ?? 'Uncategorized'),
                'details' => ['Stock: ' . (int) ($row['stock'] ?? 0)],
                'deletedAt' => $this->toIso($row['deleted_at'] ?? null) ?? (string) ($row['deleted_at'] ?? ''),
                'deletedBy' => $this->nullableString($row['deleted_by'] ?? null),
                'deletedByName' => $users[(string) ($row['deleted_by'] ?? '')]['name'] ?? null,
                'createdAt' => $this->toIso($row['created_at'] ?? null),
                'createdBy' => $this->nullableString($row['created_by'] ?? null),
                'createdByName' => $users[(string) ($row['created_by'] ?? '')]['name'] ?? null,
            ];
        }

        usort($items, static function (array $left, array $right): int {
            return strtotime((string) ($right['deletedAt'] ?? '')) <=> strtotime((string) ($left['deletedAt'] ?? ''));
        });

        return $items;
    }

    /**
     * @param array<int, array<string, mixed>> $items
     * @return array<int, array<string, mixed>>
     */
    private function filterRecycleBinItems(array $items, string $search, string $entityType): array
    {
        if ($search === '' && ($entityType === '' || $entityType === 'all')) {
            return $items;
        }

        return array_values(array_filter($items, function (array $item) use ($search, $entityType): bool {
            if ($entityType !== '' && $entityType !== 'all' && (string) ($item['entityType'] ?? '') !== $entityType) {
                return false;
            }

            if ($search === '') {
                return true;
            }

            $haystack = implode(' ', array_filter([
                (string) ($item['id'] ?? ''),
                (string) ($item['entityType'] ?? ''),
                (string) ($item['title'] ?? ''),
                (string) ($item['description'] ?? ''),
                (string) ($item['deletedByName'] ?? ''),
                (string) ($item['createdByName'] ?? ''),
                (string) ($item['status'] ?? ''),
                (string) ($item['amount'] ?? ''),
                (string) ($item['deletedAt'] ?? ''),
                (string) ($item['createdAt'] ?? ''),
                implode(' ', is_array($item['details'] ?? null) ? $item['details'] : []),
            ]));

            return str_contains($this->normalizeReportSearchTerm($haystack), $search);
        }));
    }

    public function fetchRecycleBinItems(array $params = []): array
    {
        $this->requireAdmin();
        return $this->buildRecycleBinItems();
    }

    /**
     * Canonical, compact recycle-bin projection used for true SQL pagination.
     * The legacy unpaginated endpoint remains untouched for compatibility.
     */
    private function recycleBinUnionSql(): string
    {
        return <<<'SQL'
SELECT
    c.id,
    'customer' AS entity_type,
    COALESCE(NULLIF(c.name, ''), 'Unnamed Customer') AS title,
    CONCAT_WS(' • ', NULLIF(c.phone, ''), NULLIF(c.address, '')) AS description,
    JSON_ARRAY(CONCAT('Orders: ', COALESCE(c.total_orders, 0)), CONCAT('Due: ', COALESCE(c.due_amount, 0))) AS details_json,
    c.deleted_at,
    c.deleted_by,
    deleter.name AS deleted_by_name,
    c.created_at,
    c.created_by,
    creator.name AS created_by_name,
    CAST(NULL AS CHAR(64) CHARACTER SET utf8mb4) COLLATE utf8mb4_unicode_ci AS status,
    c.due_amount AS amount
FROM customers c
LEFT JOIN users deleter ON deleter.id = c.deleted_by
LEFT JOIN users creator ON creator.id = c.created_by
WHERE c.deleted_at IS NOT NULL

UNION ALL

SELECT
    o.id,
    'order' AS entity_type,
    COALESCE(NULLIF(o.order_number, ''), o.id) AS title,
    CONCAT_WS(' • ', NULLIF(customer.name, ''), NULLIF(customer.phone, '')) AS description,
    JSON_ARRAY(
        IF(o.order_date IS NULL OR o.order_date = '', '', CONCAT('Order Date: ', o.order_date)),
        IF(o.status IS NULL OR o.status = '', '', CONCAT('Status: ', o.status))
    ) AS details_json,
    o.deleted_at,
    o.deleted_by,
    deleter.name AS deleted_by_name,
    o.created_at,
    o.created_by,
    creator.name AS created_by_name,
    o.status,
    o.total AS amount
FROM orders o
LEFT JOIN customers customer ON customer.id = o.customer_id
LEFT JOIN users deleter ON deleter.id = o.deleted_by
LEFT JOIN users creator ON creator.id = o.created_by
WHERE o.deleted_at IS NOT NULL

UNION ALL

SELECT
    b.id,
    'bill' AS entity_type,
    COALESCE(NULLIF(b.bill_number, ''), b.id) AS title,
    CONCAT_WS(' • ', NULLIF(vendor.name, ''), NULLIF(vendor.phone, '')) AS description,
    JSON_ARRAY(
        IF(b.bill_date IS NULL OR b.bill_date = '', '', CONCAT('Bill Date: ', b.bill_date)),
        IF(b.status IS NULL OR b.status = '', '', CONCAT('Status: ', b.status))
    ) AS details_json,
    b.deleted_at,
    b.deleted_by,
    deleter.name AS deleted_by_name,
    b.created_at,
    b.created_by,
    creator.name AS created_by_name,
    b.status,
    b.total AS amount
FROM bills b
LEFT JOIN vendors vendor ON vendor.id = b.vendor_id
LEFT JOIN users deleter ON deleter.id = b.deleted_by
LEFT JOIN users creator ON creator.id = b.created_by
WHERE b.deleted_at IS NOT NULL

UNION ALL

SELECT
    t.id,
    'transaction' AS entity_type,
    COALESCE(NULLIF(t.description, ''), CONCAT(COALESCE(NULLIF(t.type, ''), 'Transaction'), ' Transaction')) AS title,
    CONCAT_WS(' • ', NULLIF(t.type, ''), NULLIF(t.category, ''), NULLIF(account.name, '')) AS description,
    JSON_ARRAY(
        COALESCE(NULLIF(customer.name, ''), NULLIF(vendor.name, ''), ''),
        IF(to_account.name IS NULL OR to_account.name = '', '', CONCAT('To: ', to_account.name)),
        IF(t.date IS NULL OR t.date = '', '', CONCAT('Date: ', t.date)),
        IF(t.payment_method IS NULL OR t.payment_method = '', '', CONCAT('Method: ', t.payment_method))
    ) AS details_json,
    t.deleted_at,
    t.deleted_by,
    deleter.name AS deleted_by_name,
    COALESCE(t.date, t.created_at) AS created_at,
    t.created_by,
    creator.name AS created_by_name,
    t.type AS status,
    t.amount
FROM transactions t
LEFT JOIN accounts account ON account.id = t.account_id
LEFT JOIN accounts to_account ON to_account.id = t.to_account_id
LEFT JOIN customers customer ON customer.id = t.contact_id
LEFT JOIN vendors vendor ON vendor.id = t.contact_id
LEFT JOIN users deleter ON deleter.id = t.deleted_by
LEFT JOIN users creator ON creator.id = t.created_by
WHERE t.deleted_at IS NOT NULL

UNION ALL

SELECT
    u.id,
    'user' AS entity_type,
    COALESCE(NULLIF(u.name, ''), 'Unnamed User') AS title,
    CONCAT_WS(' • ', NULLIF(u.role, ''), NULLIF(u.phone, '')) AS description,
    JSON_ARRAY(IF(u.created_at IS NULL, '', CONCAT('Created: ', DATE(u.created_at)))) AS details_json,
    u.deleted_at,
    u.deleted_by,
    deleter.name AS deleted_by_name,
    u.created_at,
    CAST(NULL AS CHAR(64) CHARACTER SET utf8mb4) COLLATE utf8mb4_unicode_ci AS created_by,
    CAST(NULL AS CHAR(255) CHARACTER SET utf8mb4) COLLATE utf8mb4_unicode_ci AS created_by_name,
    u.role AS status,
    CAST(NULL AS DECIMAL(18,2)) AS amount
FROM users u
LEFT JOIN users deleter ON deleter.id = u.deleted_by
WHERE u.deleted_at IS NOT NULL

UNION ALL

SELECT
    v.id,
    'vendor' AS entity_type,
    COALESCE(NULLIF(v.name, ''), 'Unnamed Vendor') AS title,
    CONCAT_WS(' • ', NULLIF(v.phone, ''), NULLIF(v.address, '')) AS description,
    JSON_ARRAY(CONCAT('Purchases: ', COALESCE(v.total_purchases, 0)), CONCAT('Due: ', COALESCE(v.due_amount, 0))) AS details_json,
    v.deleted_at,
    v.deleted_by,
    deleter.name AS deleted_by_name,
    v.created_at,
    v.created_by,
    creator.name AS created_by_name,
    CAST(NULL AS CHAR(64) CHARACTER SET utf8mb4) COLLATE utf8mb4_unicode_ci AS status,
    v.due_amount AS amount
FROM vendors v
LEFT JOIN users deleter ON deleter.id = v.deleted_by
LEFT JOIN users creator ON creator.id = v.created_by
WHERE v.deleted_at IS NOT NULL

UNION ALL

SELECT
    p.id,
    'product' AS entity_type,
    COALESCE(NULLIF(p.name, ''), 'Unnamed Product') AS title,
    COALESCE(NULLIF(p.category, ''), 'Uncategorized') AS description,
    JSON_ARRAY(CONCAT('Stock: ', COALESCE(p.stock, 0))) AS details_json,
    p.deleted_at,
    p.deleted_by,
    deleter.name AS deleted_by_name,
    p.created_at,
    p.created_by,
    creator.name AS created_by_name,
    CAST(NULL AS CHAR(64) CHARACTER SET utf8mb4) COLLATE utf8mb4_unicode_ci AS status,
    CAST(NULL AS DECIMAL(18,2)) AS amount
FROM products p
LEFT JOIN users deleter ON deleter.id = p.deleted_by
LEFT JOIN users creator ON creator.id = p.created_by
WHERE p.deleted_at IS NOT NULL
SQL;
    }

    private function mapRecycleBinSqlRow(array $row): array
    {
        $item = [
            'id' => (string) ($row['id'] ?? ''),
            'entityType' => (string) ($row['entity_type'] ?? ''),
            'title' => (string) ($row['title'] ?? ''),
            'description' => (string) ($row['description'] ?? ''),
            'details' => array_values(array_filter(
                array_map('strval', $this->jsonDecodeList($row['details_json'] ?? [])),
                static fn(string $value): bool => trim($value) !== ''
            )),
            'deletedAt' => $this->toIso($row['deleted_at'] ?? null) ?? (string) ($row['deleted_at'] ?? ''),
        ];
        foreach ([
            'deletedBy' => 'deleted_by',
            'deletedByName' => 'deleted_by_name',
            'createdBy' => 'created_by',
            'createdByName' => 'created_by_name',
            'status' => 'status',
        ] as $target => $source) {
            $value = $this->nullableString($row[$source] ?? null);
            if ($value !== null) $item[$target] = $value;
        }
        $createdAt = $this->toIso($row['created_at'] ?? null);
        if ($createdAt !== null) $item['createdAt'] = $createdAt;
        if (($row['amount'] ?? null) !== null) $item['amount'] = (float) $row['amount'];
        return $item;
    }

    public function fetchRecycleBinPage(array $params = []): array
    {
        $this->requireAdmin();

        $pageSize = $this->pageSize($params);
        $offset = $this->pageOffset($params);
        $search = $this->normalizeReportSearchTerm((string) ($params['search'] ?? ''));
        $entityType = trim((string) ($params['entityType'] ?? 'all'));
        $entityTypeNot = trim((string) ($params['entityTypeNot'] ?? ''));
        $deletedBy = trim((string) ($params['deletedBy'] ?? ''));
        $deletedByNot = trim((string) ($params['deletedByNot'] ?? ''));
        $title = trim((string) ($params['title'] ?? ''));
        $titleNot = trim((string) ($params['titleNot'] ?? ''));
        $deletedDate = is_array($params['deletedDate'] ?? null) ? $params['deletedDate'] : [];
        $where = 'WHERE 1=1';
        $bindings = [];

        if ($entityType !== '' && $entityType !== 'all') {
            $where .= ' AND recycle.entity_type = :recycle_entity_type';
            $bindings[':recycle_entity_type'] = $entityType;
        }
        if ($entityTypeNot !== '') {
            $where .= ' AND recycle.entity_type <> :recycle_entity_type_not';
            $bindings[':recycle_entity_type_not'] = $entityTypeNot;
        }
        if ($deletedBy !== '') {
            $where .= " AND LOWER(COALESCE(recycle.deleted_by_name, '')) = :recycle_deleted_by";
            $bindings[':recycle_deleted_by'] = mb_strtolower($deletedBy);
        }
        if ($deletedByNot !== '') {
            $where .= " AND LOWER(COALESCE(recycle.deleted_by_name, '')) <> :recycle_deleted_by_not";
            $bindings[':recycle_deleted_by_not'] = mb_strtolower($deletedByNot);
        }
        $this->appendEncodedTextFilter($where, $bindings, 'recycle.title', $title, 'recycle_title');
        $this->appendEncodedTextFilter($where, $bindings, 'recycle.title', $titleNot, 'recycle_title_not', true);

        $dateValue = trim((string) ($deletedDate['value'] ?? ''));
        $dateOperator = (string) ($deletedDate['operator'] ?? '');
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateValue) && in_array($dateOperator, ['on', 'before', 'after'], true)) {
            $dateStart = $dateValue . ' 00:00:00';
            $dateEnd = gmdate('Y-m-d H:i:s', strtotime($dateStart . ' UTC +1 day'));
            if ($dateOperator === 'on') {
                $where .= ' AND recycle.deleted_at >= :recycle_deleted_start AND recycle.deleted_at < :recycle_deleted_end';
                $bindings[':recycle_deleted_start'] = $dateStart;
                $bindings[':recycle_deleted_end'] = $dateEnd;
            } elseif ($dateOperator === 'before') {
                $where .= ' AND recycle.deleted_at < :recycle_deleted_start';
                $bindings[':recycle_deleted_start'] = $dateStart;
            } else {
                $where .= ' AND recycle.deleted_at >= :recycle_deleted_end';
                $bindings[':recycle_deleted_end'] = $dateEnd;
            }
        }
        if ($search !== '') {
            $where .= " AND CONVERT(CONCAT_WS(' ',
                recycle.id, recycle.entity_type, recycle.title, recycle.description,
                recycle.details_json, recycle.deleted_by_name, recycle.created_by_name,
                recycle.status, CAST(recycle.amount AS CHAR), recycle.deleted_at, recycle.created_at
            ) USING utf8mb4) COLLATE utf8mb4_unicode_ci LIKE :recycle_search ESCAPE '='";
            $bindings[':recycle_search'] = '%' . str_replace(['=', '%', '_'], ['==', '=%', '=_'], $search) . '%';
        }

        $unionSql = $this->recycleBinUnionSql();
        $countRow = $this->database->fetchOne(
            "SELECT COUNT(*) AS count FROM ({$unionSql}) recycle {$where}",
            $bindings
        );
        $rows = $this->database->fetchAll(
            "SELECT recycle.*
             FROM ({$unionSql}) recycle
             {$where}
             ORDER BY recycle.deleted_at DESC, recycle.id DESC
             LIMIT {$pageSize} OFFSET {$offset}",
            $bindings
        );

        return [
            'data' => array_map(fn(array $row): array => $this->mapRecycleBinSqlRow($row), $rows),
            'count' => (int) ($countRow['count'] ?? 0),
        ];
    }

    public function restoreDeletedItem(array $params): array
    {
        $this->requireAdmin();
        $entityType = trim((string) ($params['entityType'] ?? ''));
        $id = trim((string) ($params['id'] ?? ''));

        return $this->database->transaction(function () use ($entityType, $id): array {
            if ($entityType === 'customer') {
                $this->restoreSoftDeletedRow('customers', $id);
                return ['success' => true];
            }

            if ($entityType === 'order') {
                $orderRow = $this->database->fetchOne(
                    'SELECT * FROM orders WHERE id = :id AND deleted_at IS NOT NULL LIMIT 1 FOR UPDATE',
                    [':id' => $id]
                );
                if ($orderRow === null) {
                    throw new RuntimeException('Deleted order not found.');
                }
                $relatedTransactions = $this->fetchOrderLinkedTransactionRows($id, (string) ($orderRow['order_number'] ?? ''), 'deleted');
                $this->restoreSoftDeletedRow('orders', $id);
                $this->restoreTransactionRowsByIds(array_map(static fn(array $row): string => (string) $row['id'], $relatedTransactions));
                $this->applyTransactionAccountEffect($relatedTransactions, 'apply');
                $this->syncWalletCreditForOrder([
                    'id' => $id,
                    'createdBy' => (string) ($orderRow['created_by'] ?? ''),
                    'status' => (string) ($orderRow['status'] ?? 'Draft'),
                    'orderNumber' => (string) ($orderRow['order_number'] ?? ''),
                    'orderDate' => (string) ($orderRow['order_date'] ?? ''),
                    'createdAt' => $this->toIso($orderRow['created_at'] ?? null),
                ]);
                $this->syncCustomerOrderSummaries([(string) ($orderRow['customer_id'] ?? '')]);
                return ['success' => true];
            }

            if ($entityType === 'bill') {
                $billRow = $this->database->fetchOne(
                    'SELECT * FROM bills WHERE id = :id AND deleted_at IS NOT NULL LIMIT 1 FOR UPDATE',
                    [':id' => $id]
                );
                if ($billRow === null) {
                    throw new RuntimeException('Deleted bill not found.');
                }
                $relatedTransactions = $this->fetchBillLinkedTransactionRows($id, 'deleted');
                $this->restoreSoftDeletedRow('bills', $id);
                $this->restoreTransactionRowsByIds(array_map(static fn(array $row): string => (string) $row['id'], $relatedTransactions));
                $this->applyTransactionAccountEffect($relatedTransactions, 'apply');
                $this->syncVendorPurchaseSummaries([(string) ($billRow['vendor_id'] ?? '')]);
                return ['success' => true];
            }

            if ($entityType === 'transaction') {
                $row = $this->database->fetchOne(
                    'SELECT id, type, account_id, to_account_id, amount, account_effect_applied
                     FROM transactions
                     WHERE id = :id AND deleted_at IS NOT NULL
                     LIMIT 1 FOR UPDATE',
                    [':id' => $id]
                );
                if ($row === null) {
                    throw new RuntimeException('Deleted transaction not found.');
                }
                $this->restoreTransactionRowsByIds([$id]);
                $this->applyTransactionAccountEffect([$row], 'apply');
                return ['success' => true];
            }

            if ($entityType === 'user') {
                $this->restoreSoftDeletedRow('users', $id);
                return ['success' => true];
            }

            if ($entityType === 'vendor') {
                $this->restoreSoftDeletedRow('vendors', $id);
                return ['success' => true];
            }

            if ($entityType === 'product') {
                $this->restoreSoftDeletedRow('products', $id);
                return ['success' => true];
            }

            throw new RuntimeException('Unsupported recycle bin item type.');
        });
    }

    public function permanentlyDeleteDeletedItem(array $params): array
    {
        $this->requireAdmin();
        $entityType = trim((string) ($params['entityType'] ?? ''));
        $id = trim((string) ($params['id'] ?? ''));

        return $this->database->transaction(function () use ($entityType, $id): array {
            if ($entityType === 'customer') {
                $this->permanentlyDeleteSoftDeletedRow('customers', $id);
                return ['success' => true];
            }

            if ($entityType === 'order') {
                $orderRow = $this->database->fetchOne(
                    'SELECT * FROM orders WHERE id = :id AND deleted_at IS NOT NULL LIMIT 1 FOR UPDATE',
                    [':id' => $id]
                );
                if ($orderRow === null) {
                    throw new RuntimeException('Deleted order not found.');
                }
                $relatedTransactions = $this->fetchOrderLinkedTransactionRows($id, (string) ($orderRow['order_number'] ?? ''), 'deleted');
                $this->permanentlyDeleteTransactionRowsByIds(array_map(static fn(array $row): string => (string) $row['id'], $relatedTransactions));
                $this->permanentlyDeleteSoftDeletedRow('orders', $id);
                $this->syncCustomerOrderSummaries([(string) ($orderRow['customer_id'] ?? '')]);
                return ['success' => true];
            }

            if ($entityType === 'bill') {
                $billRow = $this->database->fetchOne(
                    'SELECT * FROM bills WHERE id = :id AND deleted_at IS NOT NULL LIMIT 1 FOR UPDATE',
                    [':id' => $id]
                );
                if ($billRow === null) {
                    throw new RuntimeException('Deleted bill not found.');
                }
                $relatedTransactions = $this->fetchBillLinkedTransactionRows($id, 'deleted');
                $this->permanentlyDeleteTransactionRowsByIds(array_map(static fn(array $row): string => (string) $row['id'], $relatedTransactions));
                $this->permanentlyDeleteSoftDeletedRow('bills', $id);
                $this->syncVendorPurchaseSummaries([(string) ($billRow['vendor_id'] ?? '')]);
                return ['success' => true];
            }

            if ($entityType === 'transaction') {
                $this->permanentlyDeleteTransactionRowsByIds([$id]);
                return ['success' => true];
            }

            if ($entityType === 'user') {
                $this->permanentlyDeleteSoftDeletedRow('users', $id);
                return ['success' => true];
            }

            if ($entityType === 'vendor') {
                $this->permanentlyDeleteSoftDeletedRow('vendors', $id);
                return ['success' => true];
            }

            if ($entityType === 'product') {
                $this->permanentlyDeleteSoftDeletedRow('products', $id);
                return ['success' => true];
            }

            throw new RuntimeException('Unsupported recycle bin item type.');
        });
    }

    /**
     * Look up a single order by its full order_number (e.g. "ORD-123").
     */
    public function fetchOrderByNumber(array $params): ?array
    {
        $orderNumber = trim((string) ($params['orderNumber'] ?? ''));
        if ($orderNumber === '') {
            return null;
        }

        $row = $this->database->fetchOne(
            'SELECT * FROM orders_with_customer_creator WHERE orderNumber = :order_number AND deletedAt IS NULL LIMIT 1',
            [':order_number' => $orderNumber]
        );

        return $row !== null ? $this->mapOrder($row) : null;
    }

    /**
     * Create the provider shipping-cost transaction once the order reaches a
     * terminal courier outcome (delivered, cancelled, returned, partially
     * delivered, or exchange delivered). Until then the fee amount is only
     * kept on the courier_order_charges row. This is deliberately called
     * inside updateOrder's transaction so the status, account effect, order
     * history, charge row, and undo journal either all commit or all roll
     * back together.
     *
     * @param array<string, mixed> $actor
     * @return array<string, mixed>|null
     */
    private function recordAutomaticCourierExpenseForOrder(
        array $actor,
        string $orderId,
        string $chargeId,
        string $provider,
        string $recordedAt
    ): ?array {
        if ($chargeId === '' || $provider === '' || !$this->tableExists('courier_order_charges')) {
            return null;
        }

        $settings = $this->database->fetchOne('SELECT automatically_deduct_shipping_costs FROM courier_settings LIMIT 1') ?? [];
        if (!(bool) ($settings['automatically_deduct_shipping_costs'] ?? false)) {
            return null;
        }

        $charge = $this->database->fetchOne(
            'SELECT * FROM courier_order_charges WHERE id = :id LIMIT 1 FOR UPDATE',
            [':id' => $chargeId]
        );
        if ($charge === null || trim((string) ($charge['provider'] ?? '')) !== $provider) {
            return null;
        }
        if (($charge['order_id'] ?? null) !== null && trim((string) $charge['order_id']) !== $orderId) {
            return null;
        }

        $amount = round((float) ($charge['total_charge'] ?? 0), 2);
        if ($amount <= 0) {
            $this->database->execute(
                "UPDATE courier_order_charges SET expense_status = 'not_recorded', expense_error = NULL WHERE id = :id",
                [':id' => $chargeId]
            );
            return null;
        }

        $orderRow = $this->database->fetchOne(
            'SELECT id, order_number, customer_id, status, history FROM orders WHERE id = :id AND deleted_at IS NULL LIMIT 1 FOR UPDATE',
            [':id' => $orderId]
        );
        if ($orderRow === null) {
            return null;
        }
        $orderNumber = trim((string) ($orderRow['order_number'] ?? $orderId));
        $description = sprintf('Courier shipping cost (%s) for Order #%s', ucfirst($provider), $orderNumber);

        $existingTransactionId = trim((string) ($charge['expense_transaction_id'] ?? ''));
        if ($existingTransactionId !== '') {
            // The provider total may have been corrected by a later fee event
            // (e.g. CarryBee order.updated or Pathao fee.updated). Keep the
            // already-recorded expense in sync with the final charge.
            $transaction = $this->fetchTransactionById(['id' => $existingTransactionId]);
            if ($transaction === null) {
                return null;
            }
            if (abs((float) ($transaction['amount'] ?? 0) - $amount) >= 0.001) {
                $previousAmount = (float) ($transaction['amount'] ?? 0);
                $this->database->execute(
                    'UPDATE transactions SET amount = :amount, description = :description, updated_at = :updated_at WHERE id = :id',
                    [
                        ':amount' => $this->formatMoney($amount),
                        ':description' => $description,
                        ':updated_at' => $this->database->nowUtc(),
                        ':id' => $existingTransactionId,
                    ]
                );
                $accountId = trim((string) ($transaction['accountId'] ?? ''));
                if ($accountId !== '' && (bool) ($transaction['accountEffectApplied'] ?? false)) {
                    // An Expense reduces the available balance. Apply the delta
                    // so the account balance stays in sync with the new amount.
                    $this->database->execute(
                        "UPDATE accounts SET current_balance = current_balance - :delta, updated_at = :updated_at WHERE id = :id",
                        [
                            ':delta' => $this->formatMoney($amount - $previousAmount),
                            ':updated_at' => $this->database->nowUtc(),
                            ':id' => $accountId,
                        ]
                    );
                }
                $transaction['amount'] = $this->formatMoney($amount);
                $transaction['description'] = $description;
            }
            return $transaction;
        }

        // Use per-courier defaults; fall back to system defaults, then to the oldest account.
        $prefix = $provider;
        $courierSettings = $this->database->fetchOne(
            "SELECT {$prefix}_default_account_id, {$prefix}_default_expense_category_id, {$prefix}_default_payment_method,
                    automatically_deduct_shipping_costs
             FROM courier_settings LIMIT 1"
        ) ?? [];
        $systemDefaults = $this->database->fetchOne(
            'SELECT default_account_id, default_payment_method FROM system_defaults LIMIT 1'
        ) ?? [];
        $accountId = trim((string) ($courierSettings["{$prefix}_default_account_id"] ?? ''));
        if ($accountId === '') {
            $accountId = trim((string) ($systemDefaults['default_account_id'] ?? ''));
        }
        if ($accountId === '') {
            $fallback = $this->database->fetchOne('SELECT id FROM accounts ORDER BY created_at ASC, id ASC LIMIT 1');
            $accountId = trim((string) ($fallback['id'] ?? ''));
        }
        if ($accountId === '') {
            throw new RuntimeException('Configure an account before automatic courier expenses can be recorded.');
        }
        $paymentMethod = trim((string) ($courierSettings["{$prefix}_default_payment_method"] ?? ''))
            ?: (trim((string) ($systemDefaults['default_payment_method'] ?? '')) ?: 'Cash');
        $expenseCategory = trim((string) ($courierSettings["{$prefix}_default_expense_category_id"] ?? ''));
        if ($expenseCategory === '') {
            $shippingCat = $this->database->fetchOne(
                "SELECT id FROM categories WHERE name = 'Shipping Costs' AND type = 'Expense' LIMIT 1"
            );
            $expenseCategory = trim((string) ($shippingCat['id'] ?? '')) ?: 'expense_shipping';
        }
        $transactionId = 'courier-expense-' . substr(hash('sha256', $chargeId), 0, 48);
        $transaction = $this->createTransactionRecord([
            'id' => $transactionId,
            'date' => $recordedAt !== '' ? $recordedAt : $this->database->nowUtc(),
            'type' => 'Expense',
            'category' => $expenseCategory,
            'accountId' => $accountId,
            'amount' => $amount,
            'description' => $description,
            'referenceId' => $orderId,
            'contactId' => (string) ($orderRow['customer_id'] ?? ''),
            'paymentMethod' => $paymentMethod,
            'history' => [],
        ], (string) ($actor['id'] ?? ''), $actor);

        $history = $this->jsonDecodeAssoc($orderRow['history'] ?? []);
        $history['expense'] = $this->appendHistoryText(
            (string) ($history['expense'] ?? ''),
            sprintf('Automatic %s courier shipping expense recorded: %s.', ucfirst($provider), $this->formatMoney($amount))
        );
        $this->touchUpdate('orders', $orderId, ['history' => $this->jsonEncode($history)]);
        $this->database->execute(
            "UPDATE courier_order_charges
             SET order_id = :order_id, expense_transaction_id = :transaction_id,
                 expense_status = 'recorded', expense_error = NULL, expense_recorded_at = :recorded_at
             WHERE id = :id",
            [
                ':order_id' => $orderId,
                ':transaction_id' => $transactionId,
                ':recorded_at' => $this->database->nowUtc(),
                ':id' => $chargeId,
            ]
        );

        return $transaction;
    }

    /**
     * A provider can send its fee after the delivery event. In that case the
     * status is already terminal, so updateOrder does not create a new Undoer
     * restore point. Keep the late expense attached to the restore point that
     * originally completed the order.
     */
    private function attachAutomaticCourierExpenseToLatestUndoEvent(
        string $orderId,
        string $status,
        string $transactionId
    ): void {
        if (
            $transactionId === ''
            || !in_array($status, ['Completed', 'Exchange delivered'], true)
            || !$this->tableExists('order_status_undo_events')
        ) {
            return;
        }

        $event = $this->database->fetchOne(
            'SELECT id, transaction_ids
             FROM order_status_undo_events
             WHERE order_id = :order_id AND to_status = :to_status AND undone_at IS NULL
             ORDER BY created_at DESC, id DESC
             LIMIT 1 FOR UPDATE',
            [':order_id' => $orderId, ':to_status' => $status]
        );
        if ($event === null) {
            return;
        }

        $transactionIds = array_values(array_unique(array_filter(array_map(
            static fn($value): string => trim((string) $value),
            $this->jsonDecodeList($event['transaction_ids'] ?? [])
        ))));
        if (in_array($transactionId, $transactionIds, true)) {
            return;
        }
        $transactionIds[] = $transactionId;
        sort($transactionIds);
        $this->database->execute(
            'UPDATE order_status_undo_events SET transaction_ids = :transaction_ids WHERE id = :id',
            [
                ':transaction_ids' => $this->jsonEncode($transactionIds),
                ':id' => (string) $event['id'],
            ]
        );
    }

    /**
     * Return server-authoritative restore points and their exact impact. The UI
     * never guesses a status path or promises effects the backend cannot prove.
     */
    public function fetchOrderUndoPlan(array $params): array
    {
        if (!$this->currentUserHasPermission('undoer.view')) {
            throw new RuntimeException('You do not have permission to view order undo plans.');
        }
        $orderId = trim((string) ($params['orderId'] ?? ''));
        if ($orderId === '') {
            throw new RuntimeException('Order id is required.');
        }
        $orderRow = $this->database->fetchOne(
            'SELECT * FROM orders WHERE id = :id AND deleted_at IS NULL LIMIT 1',
            [':id' => $orderId]
        );
        if ($orderRow === null) {
            throw new RuntimeException('Order not found.');
        }

        $events = [];
        if ($this->tableExists('order_status_undo_events')) {
            $events = $this->database->fetchAll(
                'SELECT * FROM order_status_undo_events
                 WHERE order_id = :order_id AND undone_at IS NULL
                 ORDER BY created_at ASC, id ASC',
                [':order_id' => $orderId]
            );
        }

        $journalBlockedReason = null;
        if ($events !== []) {
            $latestAfter = $this->canonicalizeOrderUndoSnapshot(
                $this->jsonDecodeAssoc($events[count($events) - 1]['after_snapshot'] ?? [])
            );
            $currentSnapshot = $this->orderUndoSnapshot($orderRow);
            $changedFields = [];
            foreach ($latestAfter as $field => $value) {
                if (
                    array_key_exists($field, $currentSnapshot)
                    && $this->encodeComparableJson($currentSnapshot[$field]) !== $this->encodeComparableJson($value)
                ) {
                    $changedFields[] = (string) $field;
                }
            }
            if ($changedFields !== []) {
                $journalBlockedReason = 'The order changed after its latest restore point (' . implode(', ', $changedFields) . '). Create or reach a new recorded status before undoing.';
            }
        }

        $restorePoints = [];
        $runningTransactionIds = [];
        $runningWalletEntryIds = [];
        $runningStockDeltas = [];
        for ($index = count($events) - 1; $index >= 0; $index--) {
            $event = $events[$index];
            foreach ($this->jsonDecodeList($event['transaction_ids'] ?? []) as $transactionId) {
                $runningTransactionIds[] = trim((string) $transactionId);
            }
            foreach ($this->jsonDecodeList($event['wallet_entry_ids'] ?? []) as $walletEntryId) {
                $runningWalletEntryIds[] = trim((string) $walletEntryId);
            }
            foreach ($this->jsonDecodeAssoc($event['stock_deltas'] ?? []) as $productId => $delta) {
                $runningStockDeltas[(string) $productId] = round(($runningStockDeltas[(string) $productId] ?? 0) + (float) $delta, 3);
            }
            $beforeSnapshot = $this->canonicalizeOrderUndoSnapshot(
                $this->jsonDecodeAssoc($event['before_snapshot'] ?? [])
            );
            $impact = $this->buildOrderUndoImpact(
                $orderRow,
                $beforeSnapshot,
                array_values(array_unique(array_filter($runningTransactionIds))),
                array_values(array_unique(array_filter($runningWalletEntryIds))),
                $runningStockDeltas
            );
            $blockedReason = $journalBlockedReason ?? $this->undoImpactStockBlockReason($impact);
            $restorePoints[] = [
                'id' => (string) $event['id'],
                'targetStatus' => (string) ($beforeSnapshot['status'] ?? $event['from_status'] ?? ''),
                'sourceAction' => (string) ($event['source_action'] ?? 'order_status_change'),
                'occurredAt' => $this->toIso($event['created_at'] ?? null),
                'exact' => true,
                'blockedReason' => $blockedReason,
                'impact' => $impact,
            ];
        }

        if ($restorePoints === []) {
            $orderHistory = $this->jsonDecodeAssoc($orderRow['history'] ?? []);
            $currentStatus = $this->canonicalOrderStatus((string) ($orderRow['status'] ?? ''), $orderHistory);
            $legacyTargets = $this->legacyOrderUndoTargets($currentStatus, $orderHistory);
            $hasItemAdjustments = $this->orderHasReturnExchangeAdjustments($this->jsonDecodeList($orderRow['items'] ?? []));
            foreach ($legacyTargets as $targetStatus) {
                $impact = $this->buildLegacyOrderUndoImpact($orderRow, $targetStatus);
                $blockedReason = $hasItemAdjustments
                    ? 'This older order has return/exchange item adjustments but no exact restore point. It cannot be safely auto-reverted.'
                    : $this->undoImpactStockBlockReason($impact);
                $restorePoints[] = [
                    'id' => 'legacy:' . $targetStatus,
                    'targetStatus' => $targetStatus,
                    'sourceAction' => 'legacy_inferred_status',
                    'occurredAt' => null,
                    'exact' => false,
                    'blockedReason' => $blockedReason,
                    'impact' => $impact,
                ];
            }
        }

        return [
            'order' => $this->mapOrder($this->fetchOrderRowById($orderId) ?? $orderRow),
            'restorePoints' => $restorePoints,
            'hasExactHistory' => $events !== [],
        ];
    }

    private function undoImpactStockBlockReason(array $impact): ?string
    {
        foreach ((array) ($impact['stockAdjustments'] ?? []) as $stock) {
            if ((float) ($stock['projectedStock'] ?? 0) < 0) {
                return sprintf(
                    'Undo would make %s stock negative (%s). Correct the available stock before restoring this point.',
                    (string) ($stock['productName'] ?? 'a product'),
                    rtrim(rtrim(number_format((float) ($stock['projectedStock'] ?? 0), 3, '.', ''), '0'), '.')
                );
            }
        }
        return null;
    }

    /** @return array<int, string> */
    private function legacyOrderUndoTargets(string $currentStatus, array $history): array
    {
        $paths = [
            'Draft' => [],
            'On Hold' => [],
            'Processing' => ['Draft', 'On Hold'],
            'Courier assigned' => ['Processing', 'Draft', 'On Hold'],
            'Picked' => ['Courier assigned', 'Processing', 'Draft', 'On Hold'],
            'Completed' => ['Picked', 'Courier assigned', 'Processing', 'Draft', 'On Hold'],
            'Exchange processing' => ['Completed', 'Picked', 'Processing', 'Draft', 'On Hold'],
            'Exchange picked' => ['Exchange processing', 'Completed', 'Picked', 'Processing', 'Draft', 'On Hold'],
            'Exchange delivered' => ['Exchange picked', 'Exchange processing', 'Completed', 'Picked', 'Processing', 'Draft', 'On Hold'],
            'Exchange returned' => ['Exchange delivered', 'Exchange picked', 'Exchange processing', 'Completed', 'Picked', 'Processing', 'Draft', 'On Hold'],
            'Exchange cancelled' => ['Exchange picked', 'Exchange processing', 'Completed', 'Picked', 'Processing', 'Draft', 'On Hold'],
            'Returned' => ['Completed', 'Picked', 'Courier assigned', 'Processing', 'Draft', 'On Hold'],
            'Cancelled' => ['Picked', 'Courier assigned', 'Processing', 'Draft', 'On Hold'],
        ];
        $targets = $paths[$currentStatus] ?? [];
        if (trim((string) ($history['completed'] ?? '')) === '') {
            $targets = array_values(array_filter($targets, static fn(string $status): bool => $status !== 'Completed'));
        }
        return $targets;
    }

    private function orderHasReturnExchangeAdjustments(array $items): bool
    {
        foreach ($items as $item) {
            if ((int) ($item['returnedQty'] ?? 0) > 0 || (int) ($item['exchangedQty'] ?? 0) > 0 || !empty($item['isExchangeReplacement'])) {
                return true;
            }
        }
        return false;
    }

    private function buildLegacyOrderUndoImpact(array $orderRow, string $targetStatus): array
    {
        $orderId = (string) ($orderRow['id'] ?? '');
        $orderNumber = (string) ($orderRow['order_number'] ?? '');
        $linkedTransactions = $this->fetchOrderLinkedTransactionRows($orderId, $orderNumber, 'active');
        $transitionIds = [];
        foreach ($linkedTransactions as $transaction) {
            if ($this->shouldLegacyUndoOrderTransaction($transaction, $targetStatus)) {
                $transitionIds[] = (string) $transaction['id'];
            }
        }
        $items = $this->jsonDecodeList($orderRow['items'] ?? []);
        $currentStatus = $this->canonicalOrderStatus(
            (string) ($orderRow['status'] ?? ''),
            $this->jsonDecodeAssoc($orderRow['history'] ?? [])
        );
        $legacyUndoDeltas = $this->buildStockDeltas(
            $items,
            $items,
            $this->isOrderStockApplied($currentStatus) ? 1 : 0,
            $this->isOrderStockApplied($targetStatus) ? -1 : 0
        );
        $stockDeltas = [];
        foreach ($legacyUndoDeltas as $productId => $delta) {
            $stockDeltas[(string) $productId] = round(-(float) $delta, 3);
        }
        $targetSnapshot = ['status' => $targetStatus, 'history' => null];
        if (in_array((string) ($orderRow['status'] ?? ''), ['Completed', 'Returned', 'Exchange returned'], true)) {
            $targetSnapshot['paid_amount'] = null;
        }
        if (in_array($targetStatus, ['Created', 'Draft', 'On Hold', 'Processing'], true)) {
            $targetSnapshot['carrybee_consignment_id'] = null;
            $targetSnapshot['steadfast_consignment_id'] = null;
            $targetSnapshot['steadfast_invoice'] = null;
            $targetSnapshot['steadfast_tracking_link'] = null;
            $targetSnapshot['paperfly_tracking_number'] = null;
            $targetSnapshot['pathao_consignment_id'] = null;
        }
        if (!str_starts_with($targetStatus, 'Exchange ')) {
            $targetSnapshot['exchange_courier'] = null;
            $targetSnapshot['exchange_steadfast_consignment_id'] = null;
            $targetSnapshot['exchange_carrybee_consignment_id'] = null;
            $targetSnapshot['exchange_paperfly_tracking_number'] = null;
            $targetSnapshot['exchange_pathao_consignment_id'] = null;
            $targetSnapshot['exchange_courier_history'] = null;
        }
        return $this->buildOrderUndoImpact(
            $orderRow,
            $targetSnapshot,
            $transitionIds,
            [],
            $stockDeltas
        );
    }

    private function shouldLegacyUndoOrderTransaction(array $transaction, string $targetStatus): bool
    {
        $description = strtolower(trim((string) ($transaction['description'] ?? '')));
        if (str_starts_with($description, 'delivery payment for order #')) {
            return !in_array($targetStatus, ['Completed', 'Exchange processing', 'Exchange picked', 'Exchange delivered', 'Exchange returned', 'Exchange cancelled'], true);
        }
        if (str_starts_with($description, 'return/exchange refund for order #') || str_starts_with($description, 'exchange collection for order #')) {
            return !str_starts_with($targetStatus, 'Exchange ');
        }
        return str_starts_with($description, 'return expense for order #')
            || str_starts_with($description, 'refund for order #');
    }

    private function buildOrderUndoImpact(
        array $orderRow,
        array $targetSnapshot,
        array $transactionIds,
        array $walletEntryIds,
        array $stockDeltas
    ): array {
        $transactions = [];
        if ($transactionIds !== []) {
            [$placeholders, $bindings] = $this->inClause($transactionIds, 'undo_preview_tx');
            $transactions = $this->database->fetchAll(
                'SELECT t.id, t.type, t.amount, t.description, t.account_id, t.to_account_id,
                        t.account_effect_applied, a.name AS account_name, ta.name AS to_account_name
                 FROM transactions t
                 LEFT JOIN accounts a ON a.id = t.account_id
                 LEFT JOIN accounts ta ON ta.id = t.to_account_id
                 WHERE t.id IN (' . implode(', ', $placeholders) . ') AND t.deleted_at IS NULL',
                $bindings
            );
        }
        $transactionPreview = array_map(function (array $row): array {
            return [
                'id' => (string) $row['id'],
                'type' => (string) ($row['type'] ?? ''),
                'amount' => (float) ($row['amount'] ?? 0),
                'description' => (string) ($row['description'] ?? ''),
                'accountName' => $this->nullableString($row['account_name'] ?? null),
                'toAccountName' => $this->nullableString($row['to_account_name'] ?? null),
            ];
        }, $transactions);
        $accountDeltas = [];
        foreach ($transactions as $transaction) {
            foreach (['account_id', 'to_account_id'] as $accountField) {
                $accountId = trim((string) ($transaction[$accountField] ?? ''));
                if ($accountId === '') {
                    continue;
                }
                $accountDeltas[$accountId] = ($accountDeltas[$accountId] ?? 0.0)
                    + $this->accountBalanceAdjustmentFromRevertingTransaction($transaction, $accountId);
            }
        }
        $accountAdjustments = [];
        if ($accountDeltas !== []) {
            [$placeholders, $bindings] = $this->inClause(array_keys($accountDeltas), 'undo_preview_account');
            $accountRows = $this->database->fetchAll(
                'SELECT id, name, current_balance FROM accounts WHERE id IN (' . implode(', ', $placeholders) . ')',
                $bindings
            );
            foreach ($accountRows as $account) {
                $accountId = (string) $account['id'];
                $currentBalance = (float) ($account['current_balance'] ?? 0);
                $adjustment = round((float) ($accountDeltas[$accountId] ?? 0), 2);
                $accountAdjustments[] = [
                    'accountId' => $accountId,
                    'accountName' => (string) ($account['name'] ?? $accountId),
                    'currentBalance' => $currentBalance,
                    'adjustment' => $adjustment,
                    'projectedBalance' => round($currentBalance + $adjustment, 2),
                ];
            }
        }

        $stockPreview = [];
        if ($stockDeltas !== []) {
            [$placeholders, $bindings] = $this->inClause(array_keys($stockDeltas), 'undo_preview_product');
            $products = $this->database->fetchAll(
                'SELECT id, name, stock FROM products WHERE id IN (' . implode(', ', $placeholders) . ')',
                $bindings
            );
            foreach ($products as $product) {
                $productId = (string) $product['id'];
                $reversalDelta = round(-(float) ($stockDeltas[$productId] ?? 0), 3);
                $stockPreview[] = [
                    'productId' => $productId,
                    'productName' => (string) ($product['name'] ?? $productId),
                    'currentStock' => (float) ($product['stock'] ?? 0),
                    'adjustment' => $reversalDelta,
                    'projectedStock' => round((float) ($product['stock'] ?? 0) + $reversalDelta, 3),
                ];
            }
        }
        $currentSnapshot = $this->orderUndoSnapshot($orderRow);
        $restoredFields = [];
        foreach ($targetSnapshot as $field => $value) {
            if (array_key_exists($field, $currentSnapshot) && $this->encodeComparableJson($currentSnapshot[$field]) !== $this->encodeComparableJson($value)) {
                $restoredFields[] = (string) $field;
            }
        }
        $externalEffects = [];
        $courierReferenceFields = [
            'carrybee_consignment_id' => 'CarryBee',
            'steadfast_consignment_id' => 'Steadfast',
            'paperfly_tracking_number' => 'Paperfly',
            'pathao_consignment_id' => 'Pathao',
            'exchange_carrybee_consignment_id' => 'CarryBee exchange',
            'exchange_steadfast_consignment_id' => 'Steadfast exchange',
            'exchange_paperfly_tracking_number' => 'Paperfly exchange',
            'exchange_pathao_consignment_id' => 'Pathao exchange',
        ];
        foreach ($courierReferenceFields as $field => $provider) {
            $currentValue = trim((string) ($currentSnapshot[$field] ?? ''));
            $targetValue = trim((string) ($targetSnapshot[$field] ?? ''));
            if ($currentValue !== '' && $currentValue !== $targetValue) {
                $externalEffects[] = [
                    'type' => 'courier_submission',
                    'provider' => $provider,
                    'message' => $provider . ' already received this consignment. Undo restores the local order reference but cannot retract the provider-side shipment automatically.',
                ];
            }
        }
        return [
            'transactions' => $transactionPreview,
            'transactionCount' => count($transactionPreview),
            'accountAdjustments' => $accountAdjustments,
            'walletEntriesCreatedByStatus' => count($walletEntryIds),
            'walletTreatment' => 'append_compensating_entry',
            'stockAdjustments' => $stockPreview,
            'restoredFields' => $restoredFields,
            'externalEffects' => $externalEffects,
            'transactionsMoveToRecycleBin' => true,
        ];
    }

    public function revertOrderStatus(array $params): array
    {
        if (!$this->currentUserHasPermission('undoer.execute')) {
            throw new RuntimeException('You do not have permission to execute order undo operations.');
        }
        $restorePointId = trim((string) ($params['restorePointId'] ?? ''));
        if ($restorePointId !== '' && !str_starts_with($restorePointId, 'legacy:')) {
            return $this->revertOrderStatusFromEvent($params, $restorePointId);
        }
        if (str_starts_with($restorePointId, 'legacy:') && trim((string) ($params['targetStatus'] ?? '')) === '') {
            $params['targetStatus'] = substr($restorePointId, strlen('legacy:'));
        }
        $order = $this->revertOrderStatusLegacy($params);
        return [
            'order' => $order,
            'result' => [
                'exact' => false,
                'message' => 'Legacy order reverted using inferred status effects.',
            ],
        ];
    }

    private function revertOrderStatusFromEvent(array $params, string $restorePointId): array
    {
        $actor = $this->currentUser();
        $orderId = trim((string) ($params['orderId'] ?? ''));
        if ($orderId === '') {
            throw new RuntimeException('Order id is required.');
        }
        return $this->database->transaction(function () use ($actor, $orderId, $restorePointId): array {
            $orderRow = $this->database->fetchOne(
                'SELECT * FROM orders WHERE id = :id AND deleted_at IS NULL LIMIT 1 FOR UPDATE',
                [':id' => $orderId]
            );
            if ($orderRow === null) {
                throw new RuntimeException('Order not found.');
            }
            $events = $this->database->fetchAll(
                'SELECT * FROM order_status_undo_events
                 WHERE order_id = :order_id AND undone_at IS NULL
                 ORDER BY created_at ASC, id ASC FOR UPDATE',
                [':order_id' => $orderId]
            );
            $selectedIndex = null;
            foreach ($events as $index => $event) {
                if ((string) $event['id'] === $restorePointId) {
                    $selectedIndex = $index;
                    break;
                }
            }
            if ($selectedIndex === null) {
                throw new RuntimeException('This restore point is no longer available. Refresh the undo plan.');
            }
            $latestAfter = $this->canonicalizeOrderUndoSnapshot(
                $this->jsonDecodeAssoc($events[count($events) - 1]['after_snapshot'] ?? [])
            );
            $currentSnapshot = $this->orderUndoSnapshot($orderRow);
            $changedAfterRestorePoint = [];
            foreach ($latestAfter as $field => $value) {
                if (
                    array_key_exists($field, $currentSnapshot)
                    && $this->encodeComparableJson($currentSnapshot[$field]) !== $this->encodeComparableJson($value)
                ) {
                    $changedAfterRestorePoint[] = (string) $field;
                }
            }
            if ($changedAfterRestorePoint !== []) {
                throw new RuntimeException(
                    'The order changed after its latest restore point (' . implode(', ', $changedAfterRestorePoint) . '). Refresh and review or create a new status event before undoing.'
                );
            }
            $eventsToUndo = array_slice($events, $selectedIndex);
            $targetSnapshot = $this->canonicalizeOrderUndoSnapshot(
                $this->jsonDecodeAssoc($events[$selectedIndex]['before_snapshot'] ?? [])
            );
            $transactionIds = [];
            $stockReversalDeltas = [];
            foreach ($eventsToUndo as $event) {
                foreach ($this->jsonDecodeList($event['transaction_ids'] ?? []) as $id) {
                    $transactionIds[] = trim((string) $id);
                }
                foreach ($this->jsonDecodeAssoc($event['stock_deltas'] ?? []) as $productId => $delta) {
                    $stockReversalDeltas[(string) $productId] = ($stockReversalDeltas[(string) $productId] ?? 0) - (int) $delta;
                }
            }
            $transactionIds = array_values(array_unique(array_filter($transactionIds)));
            $transactions = [];
            if ($transactionIds !== []) {
                [$placeholders, $bindings] = $this->inClause($transactionIds, 'undo_tx');
                $transactions = $this->database->fetchAll(
                    'SELECT * FROM transactions WHERE id IN (' . implode(', ', $placeholders) . ') AND deleted_at IS NULL FOR UPDATE',
                    $bindings
                );
                $this->applyTransactionAccountEffect($transactions, 'revert');
                $this->softDeleteTransactionRowsByIds(
                    array_map(static fn(array $row): string => (string) $row['id'], $transactions),
                    $this->database->nowUtc(),
                    (string) $actor['id']
                );
                foreach ($transactions as $transaction) {
                    $this->resolveTransactionApprovalNotification((string) $transaction['id'], 'cancelled', 'order_status_undo');
                }
            }
            $stockUpdates = $this->resolveProductStockUpdates(
                array_filter($stockReversalDeltas, static fn(int $delta): bool => $delta !== 0),
                'order undo'
            );
            $this->applyResolvedProductStockUpdates($stockUpdates);

            $history = $this->jsonDecodeAssoc($targetSnapshot['history'] ?? []);
            $history['undone'] = $this->appendHistoryText(
                (string) ($history['undone'] ?? ''),
                sprintf(
                    'Restored from %s to %s by %s on %s.',
                    (string) ($orderRow['status'] ?? ''),
                    (string) ($targetSnapshot['status'] ?? ''),
                    trim((string) ($actor['name'] ?? 'System')),
                    $this->database->nowUtc()
                )
            );
            $targetSnapshot['history'] = $this->jsonEncode($history);
            $this->touchUpdate('orders', $orderId, $targetSnapshot);

            $eventIds = array_map(static fn(array $event): string => (string) $event['id'], $eventsToUndo);
            [$eventPlaceholders, $eventBindings] = $this->inClause($eventIds, 'undo_event');
            $undoBatchId = $this->uuid4();
            $eventBindings[':undone_at'] = $this->database->nowUtc();
            $eventBindings[':undone_by'] = (string) $actor['id'];
            $eventBindings[':undo_batch_id'] = $undoBatchId;
            $this->database->execute(
                'UPDATE order_status_undo_events
                 SET undone_at = :undone_at, undone_by = :undone_by, undo_batch_id = :undo_batch_id
                 WHERE id IN (' . implode(', ', $eventPlaceholders) . ') AND undone_at IS NULL',
                $eventBindings
            );

            $restoredRow = $this->database->fetchOne('SELECT * FROM orders WHERE id = :id LIMIT 1', [':id' => $orderId]);
            if ($restoredRow === null) {
                throw new RuntimeException('Restored order could not be loaded.');
            }
            $this->syncCustomerOrderSummaries([(string) ($restoredRow['customer_id'] ?? '')]);
            $this->syncWalletCreditForOrder([
                'id' => $orderId,
                'createdBy' => (string) ($restoredRow['created_by'] ?? ''),
                'status' => (string) ($restoredRow['status'] ?? ''),
                'orderNumber' => (string) ($restoredRow['order_number'] ?? ''),
                'orderDate' => (string) ($restoredRow['order_date'] ?? ''),
                'createdAt' => $this->toIso($restoredRow['created_at'] ?? null),
            ]);
            $mappedRow = $this->fetchOrderRowById($orderId);
            return [
                'order' => $this->mapOrder($mappedRow ?? $restoredRow),
                'result' => [
                    'exact' => true,
                    'undoBatchId' => $undoBatchId,
                    'eventsReverted' => count($eventsToUndo),
                    'transactionsMovedToRecycleBin' => count($transactions),
                    'stockProductsAdjusted' => count($stockUpdates),
                    'walletTreatment' => 'append_compensating_entry',
                ],
            ];
        });
    }

    public function addCourierCompletionExpense(array $params): array
    {
        $actor = $this->currentUser();
        $orderId = trim((string) ($params['orderId'] ?? ''));
        $outcome = trim((string) ($params['outcome'] ?? ''));
        if ($orderId === '') {
            throw new RuntimeException('Order id is required.');
        }
        if (!in_array($outcome, ['Delivered', 'Returned'], true)) {
            throw new RuntimeException('Unsupported completion expense outcome.');
        }

        $recordedAt = $this->normalizeDateTimeInput((string) ($params['date'] ?? $this->database->nowUtc()));
        $amount = round((float) ($outcome === 'Delivered'
            ? ($params['additionalExpenseAmount'] ?? 0)
            : ($params['amount'] ?? 0)), 2);
        $categoryId = trim((string) ($outcome === 'Delivered'
            ? ($params['additionalExpenseCategoryId'] ?? '')
            : ($params['categoryId'] ?? '')));
        $accountId = trim((string) ($params['accountId'] ?? ''));
        $paymentMethod = trim((string) ($params['paymentMethod'] ?? ''));
        $note = trim((string) ($params['note'] ?? ''));

        if ($amount <= 0) {
            throw new RuntimeException($outcome === 'Delivered'
                ? 'Enter an additional delivery expense amount greater than zero.'
                : 'Enter a return expense amount greater than zero.');
        }
        if ($categoryId === '') {
            throw new RuntimeException('An expense category is required.');
        }

        return $this->database->transaction(function () use (
            $actor,
            $orderId,
            $outcome,
            $recordedAt,
            $amount,
            $categoryId,
            $accountId,
            $paymentMethod,
            $note
        ): array {
            $orderRow = $this->database->fetchOne(
                'SELECT * FROM orders WHERE id = :id AND deleted_at IS NULL LIMIT 1 FOR UPDATE',
                [':id' => $orderId]
            );
            if ($orderRow === null) {
                throw new RuntimeException('Order not found.');
            }

            $history = $this->jsonDecodeAssoc($orderRow['history'] ?? []);
            $status = trim((string) ($orderRow['status'] ?? ''));
            $validStatuses = $outcome === 'Delivered'
                ? ['Completed', 'Cancelled', 'Exchange delivered', 'Exchange cancelled']
                : ['Returned', 'Exchange returned'];
            if (!in_array($status, $validStatuses, true)) {
                throw new RuntimeException('Completion expenses can only be added to orders with a matching terminal status.');
            }

            if ($outcome === 'Delivered') {
                $this->assertUserCanManageOrderRecord(
                    $actor,
                    $orderRow,
                    'orders.markCompletedOwn',
                    'orders.markCompletedAny',
                    'You do not have permission to add expenses to this completed order.'
                );
            } else {
                $this->assertUserCanManageOrderRecord(
                    $actor,
                    $orderRow,
                    'orders.markReturnedOwn',
                    'orders.markReturnedAny',
                    'You do not have permission to add expenses to this returned order.'
                );
            }

            $systemDefaults = $this->database->fetchOne(
                'SELECT default_account_id, default_payment_method FROM system_defaults LIMIT 1'
            ) ?? [];
            if ($outcome === 'Delivered') {
                $accountId = trim((string) ($systemDefaults['default_account_id'] ?? ''));
                if ($accountId === '') {
                    $fallbackAccount = $this->database->fetchOne('SELECT id FROM accounts ORDER BY created_at ASC, id ASC LIMIT 1');
                    $accountId = trim((string) ($fallbackAccount['id'] ?? ''));
                }
                $paymentMethod = trim((string) ($systemDefaults['default_payment_method'] ?? '')) ?: 'Cash';
            }
            if ($accountId === '' || $paymentMethod === '') {
                throw new RuntimeException('Account and payment method are required when recording this expense.');
            }

            $orderNumber = trim((string) ($orderRow['order_number'] ?? ''));
            $customerId = trim((string) ($orderRow['customer_id'] ?? ''));
            $description = $outcome === 'Delivered'
                ? "Additional delivery expense for Order #{$orderNumber}"
                : "Return expense for Order #{$orderNumber}";
            $transaction = $this->createTransactionRecord([
                'date' => $recordedAt,
                'type' => 'Expense',
                'category' => $categoryId,
                'accountId' => $accountId,
                'amount' => $amount,
                'description' => $description,
                'referenceId' => $orderId,
                'contactId' => $customerId,
                'paymentMethod' => $paymentMethod,
                'history' => [],
            ], (string) $actor['id'], $actor);

            $expenseLabel = $outcome === 'Delivered' ? 'Additional delivery expense' : 'Return expense';
            $actorName = trim((string) ($actor['name'] ?? 'A user'));
            $actorDisplay = $actorName !== '' ? $actorName : 'A user';
            $auditTime = $recordedAt;
            try {
                $recordedUtc = new \DateTimeImmutable($recordedAt, new \DateTimeZone('UTC'));
                $recordedLocal = $recordedUtc->setTimezone(new \DateTimeZone($this->config->timezone()));
                $auditTime = $recordedLocal->format('j M Y \a\t g:i A');
            } catch (\Throwable $ignored) {
                $auditTime = $recordedAt;
            }
            $history['expense'] = $this->appendHistoryText(
                (string) ($history['expense'] ?? ''),
                $expenseLabel . ' recorded manually by ' . $actorDisplay . ' on ' . $auditTime . ': ' . $this->formatMoney($amount) . '.'
                    . ($note !== '' ? ' Note: ' . $note : '')
            );
            $this->touchUpdate('orders', $orderId, ['history' => $this->jsonEncode($history)]);

            $row = $this->fetchOrderRowById($orderId);
            if ($row === null) {
                throw new RuntimeException('Updated order could not be loaded.');
            }

            $order = $this->mapOrder($row);
            $isPending = (string) ($transaction['approvalStatus'] ?? 'approved') === 'pending';
            $order['pendingTransactionCount'] = $isPending ? 1 : 0;
            $order['pendingTransactionIds'] = $isPending ? [(string) ($transaction['id'] ?? '')] : [];
            return $order;
        });
    }

    /**
     * Atomically revert an order from its current status to a prior status,
     * undoing every side-effect produced by the forward transition(s).
     *
     * Side-effects reversed:
     *  1. Linked transactions  → soft-deleted + account balances reverted
     *  2. Wallet entries       → credit/reversal rows cleaned up
     *  3. Product stock        → re-computed via applyOrderStockTransition
     *  4. Order paid_amount    → reset to 0 (pre-completion value)
     *  5. History keys         → completion/return/payment stamps removed
     *  6. Customer summaries   → re-synced
     */
    private function revertOrderStatusLegacy(array $params): array
    {
        $actor = $this->currentUser();
        $orderId = trim((string) ($params['orderId'] ?? ''));
        $targetStatus = trim((string) ($params['targetStatus'] ?? ''));
        if ($orderId === '') {
            throw new RuntimeException('Order id is required.');
        }
        if ($targetStatus === '') {
            throw new RuntimeException('Target status is required.');
        }

        $statusOrder = self::ALL_ORDER_STATUSES;

        if (!in_array($targetStatus, $statusOrder, true)) {
            throw new RuntimeException('Invalid target status.');
        }

        return $this->database->transaction(function () use ($actor, $orderId, $targetStatus, $statusOrder): array {
            $orderRow = $this->database->fetchOne(
                'SELECT * FROM orders WHERE id = :id AND deleted_at IS NULL LIMIT 1 FOR UPDATE',
                [':id' => $orderId]
            );

            if ($orderRow === null) {
                throw new RuntimeException('Order not found.');
            }

            $currentStatus = $this->canonicalOrderStatus(
                (string) ($orderRow['status'] ?? ''),
                $this->jsonDecodeAssoc($orderRow['history'] ?? [])
            );
            $currentIndex = array_search($currentStatus, $statusOrder, true);
            $targetIndex = array_search($targetStatus, $statusOrder, true);

            if ($currentIndex === false) {
                throw new RuntimeException('Current order status is unrecognised: ' . $currentStatus);
            }
            if ($targetIndex === false) {
                throw new RuntimeException('Target status is unrecognised.');
            }
            $allowedTargets = $this->legacyOrderUndoTargets(
                $currentStatus,
                $this->jsonDecodeAssoc($orderRow['history'] ?? [])
            );
            if (!in_array($targetStatus, $allowedTargets, true)) {
                throw new RuntimeException('The selected status is not a recorded or safe predecessor of the current status.');
            }

            $orderNumber = trim((string) ($orderRow['order_number'] ?? ''));
            $customerId = trim((string) ($orderRow['customer_id'] ?? ''));
            $previousItems = $this->jsonDecodeList($orderRow['items'] ?? []);
            $hasReturnExchangeAdjustments = array_reduce(
                $previousItems,
                static fn(bool $found, array $item): bool => $found
                    || (int) ($item['returnedQty'] ?? 0) > 0
                    || (int) ($item['exchangedQty'] ?? 0) > 0,
                false
            );
            if ($hasReturnExchangeAdjustments) {
                throw new RuntimeException('This order contains item-level return/exchange adjustments and cannot be safely reverted with the status undo tool.');
            }

            // ─── 1. Reverse linked transactions (soft-delete + revert account balances) ───
            $linkedTransactions = $this->fetchOrderLinkedTransactionRows($orderId, $orderNumber, 'active');
            $transitionTransactions = array_values(array_filter(
                $linkedTransactions,
                fn(array $transaction): bool => $this->shouldLegacyUndoOrderTransaction($transaction, $targetStatus)
            ));
            if ($transitionTransactions !== []) {
                $this->applyTransactionAccountEffect($transitionTransactions, 'revert');
                $deletedAt = $this->database->nowUtc();
                $this->softDeleteTransactionRowsByIds(
                    array_map(static fn(array $row): string => (string) $row['id'], $transitionTransactions),
                    $deletedAt,
                    (string) $actor['id']
                );
                foreach ($transitionTransactions as $transaction) {
                    $this->resolveTransactionApprovalNotification((string) $transaction['id'], 'cancelled', 'order_status_undo');
                }
            }

            // ─── 2. Reverse wallet entries ───
            // Wallet entries are append-only audit records. The sync at the end
            // writes a compensating reversal only when the target requires it.

            // ─── 3. Reverse product stock ───
            $stockUpdates = $this->applyOrderStockTransition($currentStatus, $targetStatus, $previousItems, $previousItems);
            $this->applyResolvedProductStockUpdates($stockUpdates);

            // ─── 4. Build updated order payload ───
            $history = $this->jsonDecodeAssoc($orderRow['history'] ?? []);

            // Remove history keys that were set during completion/return
            $keysToRemove = [];
            if (in_array($currentStatus, ['Completed', 'Returned', 'Exchange returned'], true)) {
                $keysToRemove = array_merge($keysToRemove, ['completed', 'returned', 'exchangeReturned']);
            }
            if (in_array($currentStatus, ['Exchange delivered', 'Exchange returned'], true)) {
                $keysToRemove = array_merge($keysToRemove, ['exchangeDelivered']);
            }

            // If reverting before Picked, remove picked key
            if (in_array($targetStatus, ['Created', 'Draft', 'On Hold', 'Processing', 'Courier assigned'], true)) {
                // Reverting to On Hold, Processing, or Courier assigned – remove picked
                $keysToRemove[] = 'picked';
            }
            if (in_array($targetStatus, ['Created', 'Draft', 'On Hold'], true)) {
                // Reverting to On Hold – remove processing
                $keysToRemove[] = 'processing';
            }

            foreach (array_unique($keysToRemove) as $key) {
                unset($history[$key]);
            }

            // Add an undo audit trail entry
            $localNow = (new \DateTimeImmutable($this->database->nowUtc(), new \DateTimeZone('UTC')))
                ->setTimezone(new \DateTimeZone($this->config->timezone()));
            $history['undone'] = sprintf(
                'Status reverted from %s to %s by %s on %s at %s.',
                $currentStatus,
                $targetStatus,
                trim((string) ($actor['name'] ?? 'System')),
                $localNow->format('j M Y'),
                $localNow->format('h:i A')
            );

            $payload = [
                'status' => $targetStatus,
                'history' => $this->jsonEncode($history),
            ];
            if (in_array($targetStatus, ['Created', 'Draft', 'On Hold', 'Processing'], true)) {
                $payload['carrybee_consignment_id'] = null;
                $payload['steadfast_consignment_id'] = null;
                $payload['steadfast_invoice'] = null;
                $payload['steadfast_tracking_link'] = null;
                $payload['paperfly_tracking_number'] = null;
                $payload['pathao_consignment_id'] = null;
            }
            if (!str_starts_with($targetStatus, 'Exchange ')) {
                $payload['exchange_courier'] = null;
                $payload['exchange_steadfast_consignment_id'] = null;
                $payload['exchange_carrybee_consignment_id'] = null;
                $payload['exchange_paperfly_tracking_number'] = null;
                $payload['exchange_pathao_consignment_id'] = null;
                $payload['exchange_courier_history'] = null;
            }

            // Reverse only payment/refund amounts created by the status
            // transition; ordinary advance payments remain intact.
            if (in_array($currentStatus, ['Completed', 'Returned', 'Exchange returned'], true)) {
                $revertedPaidAmount = (float) ($orderRow['paid_amount'] ?? 0);
                foreach ($transitionTransactions as $transaction) {
                    $amount = (float) ($transaction['amount'] ?? 0);
                    if ((string) ($transaction['type'] ?? '') === 'Income') {
                        $revertedPaidAmount -= $amount;
                    } elseif (
                        (string) ($transaction['type'] ?? '') === 'Expense'
                        && str_contains(strtolower((string) ($transaction['description'] ?? '')), 'refund')
                    ) {
                        $revertedPaidAmount += $amount;
                    }
                }
                $payload['paid_amount'] = $this->formatMoney(max(0.0, $revertedPaidAmount));
            }

            $this->touchUpdate('orders', $orderId, $payload);

            // ─── 5. Re-sync customer summaries ───
            $this->syncCustomerOrderSummaries([$customerId]);

            // ─── 6. Re-sync wallet credit for order (target status) ───
            $updatedRow = $this->database->fetchOne(
                'SELECT * FROM orders WHERE id = :id LIMIT 1',
                [':id' => $orderId]
            );
            if ($updatedRow !== null) {
                $this->syncWalletCreditForOrder([
                    'id' => $orderId,
                    'createdBy' => (string) ($updatedRow['created_by'] ?? ''),
                    'status' => $targetStatus,
                    'orderNumber' => $orderNumber,
                    'orderDate' => (string) ($updatedRow['order_date'] ?? ''),
                    'createdAt' => $this->toIso($updatedRow['created_at'] ?? null),
                ]);
            }

            // ─── 7. Return the refreshed mapped order ───
            $finalRow = $this->fetchOrderRowById($orderId);
            if ($finalRow === null) {
                throw new RuntimeException('Reverted order could not be loaded.');
            }

            return $this->mapOrder($finalRow);
        });
    }

    // ─── Batch Management ────────────────────────────────────────────

    private function mapBatch(array $row): array
    {
        $batchImage = (string) ($row['image'] ?? '/uploads/Empty_product.png');
        if (preg_match('~^data:[^;]+;base64,~i', $batchImage) === 1) {
            try {
                $migratedImage = $this->normalizeUploadedFileValue($batchImage, 'batch-images', (string) ($row['name'] ?? 'batch-image')) ?? '';
                if ($migratedImage !== '') {
                    $this->database->execute('UPDATE batches SET image = :image WHERE id = :id AND image = :legacy_image', [
                        ':image' => $migratedImage,
                        ':id' => (string) ($row['id'] ?? ''),
                        ':legacy_image' => $batchImage,
                    ]);
                    $batchImage = $migratedImage;
                }
            } catch (\Throwable) {
                // A malformed legacy value is never returned as a large data URL.
                $batchImage = '';
            }
        }
        return [
            'id' => (string) $row['id'],
            'name' => (string) ($row['name'] ?? ''),
            'slug' => $this->nullableString($row['slug'] ?? null),
            'sku' => $this->nullableString($row['sku'] ?? null),
            'categoryId' => (string) ($row['category_id'] ?? ''),
            'categoryName' => $this->nullableString($row['category_name'] ?? null),
            'image' => $this->ensurePublicUploadedFileValue($batchImage),
            'population' => (int) ($row['population'] ?? 0),
            'averageAgeDays' => (int) ($row['average_age_days'] ?? 0),
            'salePrice' => (float) ($row['sale_price'] ?? 0),
            'purchasePrice' => (float) ($row['purchase_price'] ?? 0),
            'description' => $this->nullableString($row['description'] ?? null),
            'createdBy' => $this->nullableString($row['created_by'] ?? null),
            'createdAt' => $this->toIso($row['created_at'] ?? null),
            'updatedAt' => $this->toIso($row['updated_at'] ?? null),
            'deletedAt' => $this->toIso($row['deleted_at'] ?? null),
            'deletedBy' => $this->nullableString($row['deleted_by'] ?? null),
        ];
    }

    private function mapBatchCategory(array $row): array
    {
        return [
            'id' => (string) $row['id'],
            'name' => (string) ($row['name'] ?? ''),
            'description' => $this->nullableString($row['description'] ?? null),
            'color' => (string) ($row['color'] ?? '#ebf4ff'),
            'parentId' => $this->nullableString($row['parent_id'] ?? null),
            'isSystem' => (bool) ($row['is_system'] ?? false),
            'createdAt' => $this->toIso($row['created_at'] ?? null),
            'updatedAt' => $this->toIso($row['updated_at'] ?? null),
            'deletedAt' => $this->toIso($row['deleted_at'] ?? null),
            'deletedBy' => $this->nullableString($row['deleted_by'] ?? null),
        ];
    }

    private function mapBatchEventType(array $row): array
    {
        return [
            'id' => (string) $row['id'],
            'name' => (string) ($row['name'] ?? ''),
            'description' => $this->nullableString($row['description'] ?? null),
            'isSystem' => (bool) ($row['is_system'] ?? true),
            'requiresPopulationChange' => (bool) ($row['requires_population_change'] ?? false),
            'requiresExpenseAmount' => (bool) ($row['requires_expense_amount'] ?? false),
            'requiresAccountId' => (bool) ($row['requires_account_id'] ?? false),
            'requiresPaymentMethod' => (bool) ($row['requires_payment_method'] ?? false),
            'requiresNotes' => (bool) ($row['requires_notes'] ?? false),
            'stockAdjustmentDirection' => (string) ($row['stock_adjustment_direction'] ?? 'none'),
            'createdAt' => $this->toIso($row['created_at'] ?? null),
        ];
    }

    private function mapBatchEvent(array $row): array
    {
        return [
            'id' => (string) $row['id'],
            'batchId' => (string) ($row['batch_id'] ?? ''),
            'batchName' => $this->nullableString($row['batch_name'] ?? null),
            'eventTypeId' => (string) ($row['event_type_id'] ?? ''),
            'eventTypeName' => $this->nullableString($row['event_type_name'] ?? null),
            'eventDate' => (string) ($row['event_date'] ?? ''),
            'populationChange' => (int) ($row['population_change'] ?? 0),
            'populationAfter' => (int) ($row['population_after'] ?? 0),
            'expenseAmount' => (float) ($row['expense_amount'] ?? 0),
            'accountId' => $this->nullableString($row['account_id'] ?? null),
            'accountName' => $this->nullableString($row['account_name'] ?? null),
            'paymentMethod' => $this->nullableString($row['payment_method'] ?? null),
            'paymentMethodName' => $this->nullableString($row['payment_method_name'] ?? null),
            'notes' => $this->nullableString($row['notes'] ?? null),
            'createdBy' => $this->nullableString($row['created_by'] ?? null),
            'createdByName' => $this->nullableString($row['created_by_name'] ?? null),
            'createdAt' => $this->toIso($row['created_at'] ?? null),
        ];
    }

    public function fetchBatchesPage(array $params): array
    {
        $pageSize = $this->pageSize($params);
        $offset = $this->pageOffset($params);
        $searchQuery = trim((string) ($params['searchQuery'] ?? ''));
        $categoryId = trim((string) ($params['categoryId'] ?? ''));
        $filters = is_array($params['filters'] ?? null) ? $params['filters'] : [];

        $where = 'WHERE b.deleted_at IS NULL';
        $bindings = [];

        if ($searchQuery !== '') {
            $where .= ' AND (b.name LIKE :search OR b.sku LIKE :search_sku OR b.description LIKE :search_desc)';
            $searchPattern = '%' . $searchQuery . '%';
            $bindings[':search'] = $searchPattern;
            $bindings[':search_sku'] = $searchPattern;
            $bindings[':search_desc'] = $searchPattern;
        }

        if ($categoryId !== '') {
            $where .= ' AND b.category_id = :category_id';
            $bindings[':category_id'] = $categoryId;
        }

        // Dynamic filters
        $createdByIds = $filters['createdByIds'] ?? null;
        if (is_array($createdByIds) && count($createdByIds) > 0) {
            [$placeholders, $idBindings] = $this->inClause($createdByIds, 'cid');
            $where .= ' AND b.created_by IN (' . implode(',', $placeholders) . ')';
            $bindings = array_merge($bindings, $idBindings);
        }
        $createdByNotIds = $filters['createdByNotIds'] ?? null;
        if (is_array($createdByNotIds) && count($createdByNotIds) > 0) {
            [$placeholders, $idBindings] = $this->inClause($createdByNotIds, 'cni');
            $where .= ' AND (b.created_by IS NULL OR b.created_by NOT IN (' . implode(',', $placeholders) . '))';
            $bindings = array_merge($bindings, $idBindings);
        }
        $nameFilter = trim((string) ($filters['name'] ?? ''));
        if ($nameFilter !== '') {
            $this->appendEncodedTextFilter($where, $bindings, 'name', $nameFilter, 'b.name');
        }
        $nameNot = trim((string) ($filters['nameNot'] ?? ''));
        if ($nameNot !== '') {
            $this->appendEncodedTextFilter($where, $bindings, 'nameNot', $nameNot, 'b.name_not', true);
        }
        $skuFilter = trim((string) ($filters['sku'] ?? ''));
        if ($skuFilter !== '') {
            $this->appendEncodedTextFilter($where, $bindings, 'sku', $skuFilter, 'b.sku');
        }
        $skuNot = trim((string) ($filters['skuNot'] ?? ''));
        if ($skuNot !== '') {
            $this->appendEncodedTextFilter($where, $bindings, 'skuNot', $skuNot, 'b.sku_not', true);
        }
        $categoryNot = trim((string) ($filters['categoryNot'] ?? ''));
        if ($categoryNot !== '') {
            $this->appendEncodedTextFilter($where, $bindings, 'categoryNot', $categoryNot, 'cat_name_not', true);
        }
        $this->appendNumericFilter($where, $bindings, 'population', $filters['population'] ?? null, 'b.population');
        $this->appendNumericFilter($where, $bindings, 'salePrice', $filters['salePrice'] ?? null, 'b.sale_price');
        $this->appendNumericFilter($where, $bindings, 'purchasePrice', $filters['purchasePrice'] ?? null, 'b.purchase_price');
        $this->appendNumericFilter($where, $bindings, 'averageAge', $filters['averageAge'] ?? null, 'b.average_age_days');

        $sql = "SELECT b.*, c.name AS category_name
                FROM batches b
                LEFT JOIN categories c ON c.id = b.category_id AND c.type = 'Batch'
                {$where}
                ORDER BY b.created_at DESC
                LIMIT {$pageSize} OFFSET {$offset}";
        $rows = $this->database->fetchAll($sql, $bindings);

        $countSql = "SELECT COUNT(*) AS cnt FROM batches b LEFT JOIN categories c ON c.id = b.category_id AND c.type = 'Batch' {$where}";
        $countRow = $this->database->fetchOne($countSql, $bindings);
        $count = (int) ($countRow['cnt'] ?? 0);

        return [
            'data' => array_map(fn(array $row): array => $this->mapBatch($row), $rows),
            'count' => $count,
        ];
    }

    public function fetchBatchById(array $params): ?array
    {
        $id = trim((string) ($params['id'] ?? ''));
        if ($id === '') {
            return null;
        }
        $row = $this->database->fetchOne(
            "SELECT b.*, c.name AS category_name
             FROM batches b
             LEFT JOIN categories c ON c.id = b.category_id AND c.type = 'Batch'
             WHERE b.id = :id AND b.deleted_at IS NULL LIMIT 1",
            [':id' => $id]
        );
        return $row ? $this->mapBatch($row) : null;
    }

    public function createBatch(array $params): array
    {
        $actor = $this->currentUser();
        $id = $this->stringId($params['id'] ?? null);
        $slug = trim((string) ($params['slug'] ?? ''));
        if ($slug === '') {
            $slug = preg_replace('/[^a-z0-9]+/', '-', strtolower(trim((string) ($params['name'] ?? ''))));
            $slug = trim($slug, '-');
        }

        $this->database->execute(
            "INSERT INTO batches (id, name, slug, sku, category_id, image, population, average_age_days, sale_price, purchase_price, description, created_by, created_at, updated_at)
             VALUES (:id, :name, :slug, :sku, :category_id, :image, :population, :average_age_days, :sale_price, :purchase_price, :description, :created_by, :created_at, :updated_at)",
            [
                ':id' => $id,
                ':name' => trim((string) ($params['name'] ?? '')),
                ':slug' => $slug !== '' ? $slug : null,
                ':sku' => $this->nullableString($params['sku'] ?? null),
                ':category_id' => trim((string) ($params['categoryId'] ?? '')),
                ':image' => $this->normalizeUploadedFileValue($params['image'] ?? '/uploads/Empty_product.png', 'batch-images', isset($params['imageName']) ? trim((string) $params['imageName']) : null),
                ':population' => max(0, (int) ($params['population'] ?? 0)),
                ':average_age_days' => max(0, (int) ($params['averageAgeDays'] ?? 0)),
                ':sale_price' => max(0, (float) ($params['salePrice'] ?? 0)),
                ':purchase_price' => max(0, (float) ($params['purchasePrice'] ?? 0)),
                ':description' => $this->nullableString($params['description'] ?? null),
                ':created_by' => (string) $actor['id'],
                ':created_at' => $this->database->nowUtc(),
                ':updated_at' => $this->database->nowUtc(),
            ]
        );

        return $this->fetchBatchById(['id' => $id]) ?? throw new RuntimeException('Failed to create batch.');
    }

    public function updateBatch(array $params): array
    {
        $id = trim((string) ($params['id'] ?? ''));
        $updates = is_array($params['updates'] ?? null) ? $params['updates'] : $params;
        $payload = [];

        if (array_key_exists('name', $updates)) $payload['name'] = trim((string) $updates['name']);
        if (array_key_exists('slug', $updates)) $payload['slug'] = trim((string) $updates['slug']);
        if (array_key_exists('sku', $updates)) $payload['sku'] = $this->nullableString($updates['sku']);
        if (array_key_exists('categoryId', $updates)) $payload['category_id'] = trim((string) $updates['categoryId']);
        if (array_key_exists('image', $updates)) $payload['image'] = $this->normalizeUploadedFileValue($updates['image'] ?? null, 'batch-images', isset($updates['imageName']) ? trim((string) $updates['imageName']) : null);
        if (array_key_exists('population', $updates)) $payload['population'] = max(0, (int) $updates['population']);
        if (array_key_exists('averageAgeDays', $updates)) $payload['average_age_days'] = max(0, (int) $updates['averageAgeDays']);
        if (array_key_exists('salePrice', $updates)) $payload['sale_price'] = max(0, (float) $updates['salePrice']);
        if (array_key_exists('purchasePrice', $updates)) $payload['purchase_price'] = max(0, (float) $updates['purchasePrice']);
        if (array_key_exists('description', $updates)) $payload['description'] = $this->nullableString($updates['description']);

        $this->touchUpdate('batches', $id, $payload);
        return $this->fetchBatchById(['id' => $id]) ?? throw new RuntimeException('Batch not found.');
    }

    public function deleteBatch(array $params): array
    {
        $id = trim((string) ($params['id'] ?? ''));
        $this->softDelete('batches', $id);
        return ['success' => true];
    }

    public function fetchBatchCategories(array $params = []): array
    {
        $rows = $this->database->fetchAll(
            "SELECT * FROM batch_categories WHERE deleted_at IS NULL ORDER BY name ASC"
        );
        return array_map(fn(array $row): array => $this->mapBatchCategory($row), $rows);
    }

    public function createBatchCategory(array $params): array
    {
        $this->requireAdmin();
        $id = $this->stringId($params['id'] ?? null);
        $this->database->execute(
            "INSERT INTO batch_categories (id, name, description, color, parent_id, created_at, updated_at)
             VALUES (:id, :name, :description, :color, :parent_id, :created_at, :updated_at)",
            [
                ':id' => $id,
                ':name' => trim((string) ($params['name'] ?? '')),
                ':description' => $this->nullableString($params['description'] ?? null),
                ':color' => trim((string) ($params['color'] ?? '#ebf4ff')),
                ':parent_id' => $this->nullableString($params['parentId'] ?? null),
                ':created_at' => $this->database->nowUtc(),
                ':updated_at' => $this->database->nowUtc(),
            ]
        );
        $row = $this->database->fetchOne('SELECT * FROM batch_categories WHERE id = :id LIMIT 1', [':id' => $id]);
        return $row ? $this->mapBatchCategory($row) : throw new RuntimeException('Failed to create batch category.');
    }

    public function updateBatchCategory(array $params): array
    {
        $this->requireAdmin();
        $id = trim((string) ($params['id'] ?? ''));
        $updates = is_array($params['updates'] ?? null) ? $params['updates'] : $params;
        $existing = $this->database->fetchOne('SELECT is_system FROM batch_categories WHERE id = :id LIMIT 1', [':id' => $id]);
        if ($existing && $existing['is_system']) {
            throw new RuntimeException('System categories cannot be edited.');
        }
        $payload = [];
        if (array_key_exists('name', $updates)) $payload['name'] = trim((string) $updates['name']);
        if (array_key_exists('description', $updates)) $payload['description'] = $this->nullableString($updates['description']);
        if (array_key_exists('color', $updates)) $payload['color'] = trim((string) $updates['color']);
        if (array_key_exists('parentId', $updates)) $payload['parent_id'] = $this->nullableString($updates['parentId']);
        $this->touchUpdate('batch_categories', $id, $payload);
        $row = $this->database->fetchOne('SELECT * FROM batch_categories WHERE id = :id LIMIT 1', [':id' => $id]);
        return $row ? $this->mapBatchCategory($row) : throw new RuntimeException('Batch category not found.');
    }

    public function deleteBatchCategory(array $params): array
    {
        $this->requireAdmin();
        $id = trim((string) ($params['id'] ?? ''));
        $existing = $this->database->fetchOne('SELECT is_system FROM batch_categories WHERE id = :id LIMIT 1', [':id' => $id]);
        if ($existing && $existing['is_system']) {
            throw new RuntimeException('System categories cannot be deleted.');
        }
        $this->softDelete('batch_categories', $id);
        return ['success' => true];
    }

    public function fetchBatchEventTypes(array $params = []): array
    {
        $rows = $this->database->fetchAll(
            "SELECT * FROM batch_event_types ORDER BY name ASC"
        );
        return array_map(fn(array $row): array => $this->mapBatchEventType($row), $rows);
    }

    public function fetchBatchEventsPage(array $params): array
    {
        $pageSize = $this->pageSize($params);
        $offset = $this->pageOffset($params);
        $filters = is_array($params['filters'] ?? null) ? $params['filters'] : [];
        $dynamicFilters = is_array($params['dynamicFilters'] ?? null) ? $params['dynamicFilters'] : [];

        $where = 'WHERE 1=1';
        $bindings = [];

        $batchId = trim((string) ($filters['batchId'] ?? ''));
        if ($batchId !== '') {
            $where .= ' AND be.batch_id = :batch_id';
            $bindings[':batch_id'] = $batchId;
        }
        $eventTypeId = trim((string) ($filters['eventTypeId'] ?? ''));
        if ($eventTypeId !== '') {
            $where .= ' AND be.event_type_id = :event_type_id';
            $bindings[':event_type_id'] = $eventTypeId;
        }
        $dateFrom = trim((string) ($filters['dateFrom'] ?? ''));
        if ($dateFrom !== '') {
            $where .= ' AND be.event_date >= :date_from';
            $bindings[':date_from'] = $dateFrom;
        }
        $dateTo = trim((string) ($filters['dateTo'] ?? ''));
        if ($dateTo !== '') {
            $where .= ' AND be.event_date <= :date_to';
            $bindings[':date_to'] = $dateTo;
        }

        // Dynamic filters
        $batchNotIds = $dynamicFilters['batchNotIds'] ?? null;
        if (is_array($batchNotIds) && count($batchNotIds) > 0) {
            [$placeholders, $idBindings] = $this->inClause($batchNotIds, 'bni');
            $where .= ' AND be.batch_id NOT IN (' . implode(',', $placeholders) . ')';
            $bindings = array_merge($bindings, $idBindings);
        }
        $eventTypeNotIds = $dynamicFilters['eventTypeNotIds'] ?? null;
        if (is_array($eventTypeNotIds) && count($eventTypeNotIds) > 0) {
            [$placeholders, $idBindings] = $this->inClause($eventTypeNotIds, 'etni');
            $where .= ' AND be.event_type_id NOT IN (' . implode(',', $placeholders) . ')';
            $bindings = array_merge($bindings, $idBindings);
        }
        $createdByIds = $dynamicFilters['createdByIds'] ?? null;
        if (is_array($createdByIds) && count($createdByIds) > 0) {
            [$placeholders, $idBindings] = $this->inClause($createdByIds, 'ecid');
            $where .= ' AND be.created_by IN (' . implode(',', $placeholders) . ')';
            $bindings = array_merge($bindings, $idBindings);
        }
        $createdByNotIds = $dynamicFilters['createdByNotIds'] ?? null;
        if (is_array($createdByNotIds) && count($createdByNotIds) > 0) {
            [$placeholders, $idBindings] = $this->inClause($createdByNotIds, 'ecni');
            $where .= ' AND (be.created_by IS NULL OR be.created_by NOT IN (' . implode(',', $placeholders) . '))';
            $bindings = array_merge($bindings, $idBindings);
        }
        $this->appendNumericFilter($where, $bindings, 'populationChange', $dynamicFilters['populationChange'] ?? null, 'be.population_change');
        $this->appendNumericFilter($where, $bindings, 'expenseAmount', $dynamicFilters['expenseAmount'] ?? null, 'be.expense_amount');

        $sql = "SELECT be.*,
                       b.name AS batch_name,
                       bet.name AS event_type_name,
                       u.name AS created_by_name,
                       a.name AS account_name,
                       pm.name AS payment_method_name
                FROM batch_events be
                LEFT JOIN batches b ON b.id = be.batch_id
                LEFT JOIN batch_event_types bet ON bet.id = be.event_type_id
                LEFT JOIN users u ON u.id = be.created_by
                LEFT JOIN accounts a ON a.id = be.account_id
                LEFT JOIN payment_methods pm ON pm.id = be.payment_method
                {$where}
                ORDER BY be.event_date DESC, be.created_at DESC
                LIMIT {$pageSize} OFFSET {$offset}";
        $rows = $this->database->fetchAll($sql, $bindings);

        $countSql = "SELECT COUNT(*) AS cnt FROM batch_events be {$where}";
        $countRow = $this->database->fetchOne($countSql, $bindings);
        $count = (int) ($countRow['cnt'] ?? 0);

        return [
            'data' => array_map(fn(array $row): array => $this->mapBatchEvent($row), $rows),
            'count' => $count,
        ];
    }

    public function createBatchEvent(array $params): array
    {
        $actor = $this->currentUser();
        $batchId = trim((string) ($params['batchId'] ?? ''));
        $eventTypeId = trim((string) ($params['eventTypeId'] ?? ''));
        $eventDate = $this->normalizeDateOnly(trim((string) ($params['eventDate'] ?? '')));

        if ($batchId === '' || $eventTypeId === '') {
            throw new RuntimeException('Batch and event type are required.');
        }

        $batch = $this->database->fetchOne('SELECT * FROM batches WHERE id = :id AND deleted_at IS NULL LIMIT 1', [':id' => $batchId]);
        if ($batch === null) {
            throw new RuntimeException('Batch not found.');
        }

        $eventType = $this->database->fetchOne('SELECT * FROM batch_event_types WHERE id = :id LIMIT 1', [':id' => $eventTypeId]);
        if ($eventType === null) {
            throw new RuntimeException('Event type not found.');
        }

        $populationChange = (int) ($params['populationChange'] ?? 0);
        $currentPopulation = (int) ($batch['population'] ?? 0);
        $newPopulation = $currentPopulation + $populationChange;

        if ($newPopulation < 0) {
            throw new RuntimeException('Population cannot go below zero.');
        }

        $expenseAmount = max(0, (float) ($params['expenseAmount'] ?? 0));
        $accountId = $this->nullableString($params['accountId'] ?? null);
        $paymentMethod = $this->nullableString($params['paymentMethod'] ?? null);
        $notes = $this->nullableString($params['notes'] ?? null);
        $id = $this->stringId($params['id'] ?? null);

        $this->database->transaction(function () use ($id, $batchId, $eventTypeId, $eventDate, $populationChange, $newPopulation, $expenseAmount, $accountId, $paymentMethod, $notes, $actor, $currentPopulation): void {
            $this->database->execute(
                "INSERT INTO batch_events (id, batch_id, event_type_id, event_date, population_change, population_after, expense_amount, account_id, payment_method, notes, created_by, created_at)
                 VALUES (:id, :batch_id, :event_type_id, :event_date, :population_change, :population_after, :expense_amount, :account_id, :payment_method, :notes, :created_by, :created_at)",
                [
                    ':id' => $id,
                    ':batch_id' => $batchId,
                    ':event_type_id' => $eventTypeId,
                    ':event_date' => $eventDate !== '' ? $eventDate : gmdate('Y-m-d'),
                    ':population_change' => $populationChange,
                    ':population_after' => $newPopulation,
                    ':expense_amount' => $expenseAmount,
                    ':account_id' => $accountId,
                    ':payment_method' => $paymentMethod,
                    ':notes' => $notes,
                    ':created_by' => (string) $actor['id'],
                    ':created_at' => $this->database->nowUtc(),
                ]
            );

            $this->database->execute(
                "UPDATE batches SET population = :population, updated_at = :updated_at WHERE id = :id",
                [':population' => $newPopulation, ':updated_at' => $this->database->nowUtc(), ':id' => $batchId]
            );

            if ($populationChange !== 0) {
                $this->database->execute(
                    "INSERT INTO batch_stock_adjustments (id, batch_id, change_amount, direction, created_by, event_id, created_at)
                     VALUES (:id, :batch_id, :change_amount, :direction, :created_by, :event_id, :created_at)",
                    [
                        ':id' => $this->uuid4(),
                        ':batch_id' => $batchId,
                        ':change_amount' => abs($populationChange),
                        ':direction' => $populationChange > 0 ? 'increase' : 'decrease',
                        ':created_by' => (string) $actor['id'],
                        ':event_id' => $id,
                        ':created_at' => $this->database->nowUtc(),
                    ]
                );
            }

            if ($expenseAmount > 0 && $accountId !== null) {
                $this->database->execute(
                    "UPDATE accounts SET current_balance = current_balance - :amount, updated_at = :updated_at WHERE id = :id",
                    [':amount' => $expenseAmount, ':updated_at' => $this->database->nowUtc(), ':id' => $accountId]
                );
            }
        });

        return ['id' => $id, 'success' => true, 'newPopulation' => $newPopulation];
    }

    public function deleteBatchEvent(array $params): array
    {
        $actor = $this->currentUser();
        $id = trim((string) ($params['id'] ?? ''));
        if ($id === '') {
            throw new RuntimeException('Event ID is required.');
        }

        $event = $this->database->fetchOne('SELECT * FROM batch_events WHERE id = :id LIMIT 1', [':id' => $id]);
        if ($event === null) {
            throw new RuntimeException('Batch event not found.');
        }

        $this->database->transaction(function () use ($event, $actor): void {
            $batchId = (string) $event['batch_id'];
            $populationChange = (int) $event['population_change'];

            if ($populationChange !== 0) {
                $batch = $this->database->fetchOne('SELECT population FROM batches WHERE id = :id LIMIT 1', [':id' => $batchId]);
                $currentPopulation = $batch ? (int) $batch['population'] : 0;
                $revertedPopulation = $currentPopulation - $populationChange;
                if ($revertedPopulation < 0) {
                    $revertedPopulation = 0;
                }
                $this->database->execute(
                    "UPDATE batches SET population = :population, updated_at = :updated_at WHERE id = :id",
                    [':population' => $revertedPopulation, ':updated_at' => $this->database->nowUtc(), ':id' => $batchId]
                );
            }

            $expenseAmount = (float) $event['expense_amount'];
            $accountId = $this->nullableString($event['account_id'] ?? null);
            if ($expenseAmount > 0 && $accountId !== null) {
                $this->database->execute(
                    "UPDATE accounts SET current_balance = current_balance + :amount, updated_at = :updated_at WHERE id = :id",
                    [':amount' => $expenseAmount, ':updated_at' => $this->database->nowUtc(), ':id' => $accountId]
                );
            }

            $this->database->execute('DELETE FROM batch_stock_adjustments WHERE event_id = :event_id', [':event_id' => (string) $event['id']]);
            $this->database->execute('DELETE FROM batch_events WHERE id = :id', [':id' => (string) $event['id']]);
        });

        return ['success' => true];
    }

}
