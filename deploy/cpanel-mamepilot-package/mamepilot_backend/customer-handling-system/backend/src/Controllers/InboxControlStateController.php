<?php

declare(strict_types=1);

final class InboxControlStateController
{
    public static function show(Request $req): void
    {
        $ctx = $req->auth;
        $tenantId = $ctx->requireTenantId($req);
        $channel = strtolower(trim((string) $req->q('channel', '')));
        $externalContactId = trim((string) $req->q('externalContactId', ''));
        if (!in_array($channel, ['messenger', 'instagram', 'whatsapp'], true) || $externalContactId === '') {
            Response::error('channel and externalContactId are required', 422);
        }

        $externalId = ($channel === 'messenger' ? 'fb_' : ($channel === 'instagram' ? 'ig_' : 'wa_')) . $externalContactId;
        $customer = Database::fetchOne(
            'SELECT id FROM customers WHERE tenant_id = :t AND external_id = :e LIMIT 1',
            ['t' => $tenantId, 'e' => $externalId]
        );
        if (!$customer) Response::json(['conversationId' => null, 'handoff' => false, 'status' => null]);

        $conversation = Database::fetchOne(
            'SELECT id, handoff, status FROM conversations WHERE tenant_id = :t AND customer_id = :c AND channel = :ch ORDER BY last_message_at DESC LIMIT 1',
            ['t' => $tenantId, 'c' => $customer['id'], 'ch' => $channel]
        );

        Response::json([
            'conversationId' => $conversation ? (string) $conversation['id'] : null,
            'handoff' => !empty($conversation['handoff']),
            'status' => $conversation ? (string) $conversation['status'] : null,
        ]);
    }
}
