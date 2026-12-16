<?php
declare(strict_types=1);

namespace App {
    final class Database
    {
        public static string $lastQuery = '';
        public function fetchAll(string $sql, array $params = []): array
        {
            self::$lastQuery = $sql;
            return $GLOBALS['channel_test_rows'];
        }
    }
}

namespace {
    final class Database
    {
        public static array $conversation;
        public static array $queries = [];
        public static array $states = [];

        public static function fetchOne(string $sql, array $params = []): ?array
        {
            if (str_contains($sql, 'FROM conversations')) return self::$conversation;
            if (str_contains($sql, 'FROM channel_message_states')) {
                $state = self::$states[$params['source_id'] ?? ''] ?? null;
                return $state === null ? null : ['status' => $state];
            }
            return null;
        }

        public static function decodeJson(?string $value): mixed
        {
            return $value === null ? null : json_decode($value, true);
        }

        public static function run(string $sql, array $params = []): object
        {
            self::$queries[] = [$sql, $params];
            if (str_contains($sql, 'INSERT IGNORE INTO channel_message_states')) self::$states[$params['source_id']] = 'pending';
            return new class { public function rowCount(): int { return 1; } };
        }
    }

    final class Orchestrator
    {
        public static array $received = [];
        public static function processInbound(string $tenantId, array $payload): array
        {
            self::$received[] = $payload;
            return ['queued' => true, 'processing' => true, 'combined' => true];
        }
    }

    $GLOBALS['channel_test_rows'] = [
        ['source_row_id' => 'row-2', 'source_message_id' => 'source-2', 'contact_id' => 'contact-1', 'message_text' => 'already buffered', 'message_type' => 'text', 'attachment_url' => '', 'attachments_json' => null, 'media_mime_type' => null, 'file_name' => null, 'message_at' => '2026-12-16 10:00:01', 'reply_to_id' => null, 'external_contact_id' => 'psid-1', 'sender_name' => 'Customer', 'customer_phone' => null],
        ['source_row_id' => 'row-3', 'source_message_id' => 'source-3', 'contact_id' => 'contact-1', 'message_text' => 'second part', 'message_type' => 'text', 'attachment_url' => '', 'attachments_json' => null, 'media_mime_type' => null, 'file_name' => null, 'message_at' => '2026-12-16 10:00:02', 'reply_to_id' => null, 'external_contact_id' => 'psid-1', 'sender_name' => 'Customer', 'customer_phone' => null],
        ['source_row_id' => 'row-4', 'source_message_id' => 'source-4', 'contact_id' => 'contact-1', 'message_text' => 'include the blue one', 'message_type' => 'text', 'attachment_url' => '', 'attachments_json' => null, 'media_mime_type' => null, 'file_name' => null, 'message_at' => '2026-12-16 10:00:03', 'reply_to_id' => null, 'external_contact_id' => 'psid-1', 'sender_name' => 'Customer', 'customer_phone' => null],
        ['source_row_id' => 'row-5', 'source_message_id' => 'source-5', 'contact_id' => 'contact-1', 'message_text' => 'already answered', 'message_type' => 'text', 'attachment_url' => '', 'attachments_json' => null, 'media_mime_type' => null, 'file_name' => null, 'message_at' => '2026-12-16 10:00:04', 'reply_to_id' => null, 'external_contact_id' => 'psid-1', 'sender_name' => 'Customer', 'customer_phone' => null],
    ];
    Database::$conversation = [
        'ai_processing_token' => 'active-token',
        'ai_processing_buffer' => json_encode([['_channelSourceMessageId' => 'source-2']]),
    ];
    Database::$states = ['source-2' => 'pending', 'source-3' => 'pending', 'source-4' => 'pending', 'source-5' => 'sent'];
    $GLOBALS['mamepilot_database'] = new \App\Database();

    require_once __DIR__ . '/../src/Services/MamePilotChannelSyncService.php';
    $queued = MamePilotChannelSyncService::queuePendingMessagesForActiveTurn(
        'tenant-1',
        'conversation-1',
        [
            'channel' => 'messenger',
            'channelContactId' => 'contact-1',
            '_channelSourceMessageId' => 'source-1',
            '_channelSourceMessageAt' => '2026-12-16 10:00:00',
        ],
    );

    if ($queued !== 2 || count(Orchestrator::$received) !== 2) {
        throw new RuntimeException('Every new unhandled message from the active channel contact must join the current AI turn.');
    }
    $ids = array_column(Orchestrator::$received, '_channelSourceMessageId');
    if ($ids !== ['source-3', 'source-4']) {
        throw new RuntimeException('The sync poll must skip already-buffered and already-answered source messages.');
    }
    if (str_contains(\App\Database::$lastQuery, 'channel_message_states')) {
        throw new RuntimeException('Channel source messages and tenant processing state must be queried through their separate database connections.');
    }
    if (count(Database::$queries) !== 2) {
        throw new RuntimeException('Each appended channel message must be returned to the pending sync queue without replacing a completed state.');
    }

    echo "Channel message coalescing checks passed.\n";
}
