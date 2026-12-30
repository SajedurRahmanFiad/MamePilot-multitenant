<?php
declare(strict_types=1);

$databaseFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'mamepilot-overview-chart-' . bin2hex(random_bytes(6)) . '.sqlite';
putenv('DB_DRIVER=sqlite');
putenv('DB_SQLITE_PATH=' . $databaseFile);
require_once __DIR__ . '/../config/config.php';
Config::load(sys_get_temp_dir());
require_once __DIR__ . '/../src/Core/Database.php';
require_once __DIR__ . '/../src/Controllers/OverviewController.php';

try {
    Database::run('CREATE TABLE conversations (id TEXT PRIMARY KEY, tenant_id TEXT, channel TEXT)');
    Database::run(
        'CREATE TABLE messages (
            id TEXT PRIMARY KEY,
            tenant_id TEXT,
            conversation_id TEXT,
            created_at TEXT,
            sender TEXT,
            source_channel TEXT,
            source_account_id TEXT,
            source_account_name TEXT,
            sender_name TEXT,
            text TEXT,
            is_internal_note INTEGER NOT NULL DEFAULT 0
        )'
    );
    Database::run(
        'CREATE INDEX idx_msg_tenant_sender_created_source
         ON messages(tenant_id, sender, created_at, source_channel)'
    );

    $now = time();
    $insertConversation = static function (string $id, string $tenantId, string $channel): void {
        Database::run(
            'INSERT INTO conversations (id, tenant_id, channel) VALUES (:id, :tenant, :channel)',
            ['id' => $id, 'tenant' => $tenantId, 'channel' => $channel]
        );
    };
    $insertMessage = static function (
        string $id,
        string $tenantId,
        string $conversationId,
        int $createdAt,
        string $sender,
        ?string $sourceChannel = null,
        int $isInternalNote = 0,
        ?string $sourceAccountId = null,
        ?string $sourceAccountName = null
    ): void {
        Database::run(
            'INSERT INTO messages
                (id, tenant_id, conversation_id, created_at, sender, sender_name, text, source_channel, source_account_id, source_account_name, is_internal_note)
             VALUES (:id, :tenant, :conversation, :created, :sender, :sender_name, :text, :source_channel, :source_account_id, :source_account_name, :is_internal_note)',
            [
                'id' => $id,
                'tenant' => $tenantId,
                'conversation' => $conversationId,
                'created' => date('Y-m-d H:i:s', $createdAt),
                'sender' => $sender,
                'sender_name' => $sender === 'customer' ? 'Customer' : 'Agent',
                'text' => 'Test message',
                'source_channel' => $sourceChannel,
                'source_account_id' => $sourceAccountId,
                'source_account_name' => $sourceAccountName,
                'is_internal_note' => $isInternalNote,
            ]
        );
    };

    $insertConversation('wa-current', 'tenant-a', 'whatsapp');
    $insertConversation('fb-current', 'tenant-a', 'messenger');
    $insertConversation('ig-current', 'tenant-a', 'messenger');
    $insertConversation('legacy-messenger', 'tenant-a', 'messenger');
    $insertConversation('legacy-whatsapp', 'tenant-a', 'whatsapp');
    $insertConversation('tenant-b', 'tenant-b', 'messenger');

    foreach ([
        ['ai-now-1', 'tenant-a', 'wa-current', $now, 'ai', null, 0],
        ['ai-now-2', 'tenant-a', 'wa-current', $now - 60, 'ai', null, 0],
        ['staff-now', 'tenant-a', 'wa-current', $now - 120, 'staff', null, 0],
        ['staff-internal', 'tenant-a', 'wa-current', $now - 130, 'staff', null, 1],
        ['customer-wa', 'tenant-a', 'wa-current', $now - 180, 'customer', 'whatsapp', 0],
        ['customer-fb', 'tenant-a', 'fb-current', $now - 190, 'customer', 'facebook', 0, 'page-one', 'Store Page'],
        ['customer-fb-second', 'tenant-a', 'fb-current', $now - 191, 'customer', 'facebook', 0, 'page-two', 'Support Page'],
        ['customer-ig', 'tenant-a', 'ig-current', $now - 200, 'customer', 'instagram', 0],
        ['customer-legacy-messenger', 'tenant-a', 'legacy-messenger', $now - 210, 'customer', null, 0],
        ['customer-legacy-whatsapp', 'tenant-a', 'legacy-whatsapp', $now - 220, 'customer', null, 0],
        ['customer-internal', 'tenant-a', 'fb-current', $now - 230, 'customer', 'facebook', 1],
        ['customer-other-tenant', 'tenant-b', 'tenant-b', $now - 240, 'customer', 'facebook', 0],
        ['customer-yesterday', 'tenant-a', 'wa-current', $now - 86400, 'customer', 'whatsapp', 0],
        ['ai-yesterday', 'tenant-a', 'wa-current', $now - 86400, 'ai', null, 0],
        ['ai-older', 'tenant-a', 'wa-current', $now - 172800, 'ai', null, 0],
        ['ai-outside-period', 'tenant-a', 'wa-current', $now - 691200, 'ai', null, 0],
    ] as $message) {
        [$id, $tenantId, $conversationId, $createdAt, $sender, $sourceChannel, $isInternalNote] = $message;
        $insertMessage($id, $tenantId, $conversationId, $createdAt, $sender, $sourceChannel, $isInternalNote, $message[7] ?? null, $message[8] ?? null);
    }

    $chartMethod = new ReflectionMethod(OverviewController::class, 'chart');
    $chartMethod->setAccessible(true);

    $dailyWithin24Hours = $chartMethod->invoke(null, 'tenant-a', $now - 86400);
    $currentPoint = array_values(array_filter(
        $dailyWithin24Hours,
        static fn(array $point): bool => $point['detailLabel'] === date('d/m/Y', $now)
    ));
    if (count($dailyWithin24Hours) !== 2
        || count($currentPoint) !== 1
        || $currentPoint[0]['aiMessages'] !== 2
        || $currentPoint[0]['agentMessages'] !== 1) {
        throw new RuntimeException('The 24-hour chart must aggregate by calendar date and separate AI from agent messages.');
    }

    $daily = $chartMethod->invoke(null, 'tenant-a', $now - 604800);
    $totals = array_reduce($daily, static function (array $sum, array $point): array {
        $sum['ai'] += $point['aiMessages'];
        $sum['agent'] += $point['agentMessages'];
        return $sum;
    }, ['ai' => 0, 'agent' => 0]);
    if ($totals !== ['ai' => 4, 'agent' => 1]) {
        throw new RuntimeException('Daily chart totals included customer, internal, or another tenant messages.');
    }

    $channelCountsMethod = new ReflectionMethod(OverviewController::class, 'channelCounts');
    $channelCountsMethod->setAccessible(true);
    $counts = array_column(
        $channelCountsMethod->invoke(null, 'tenant-a', $now - 604800),
        'count',
        'channel'
    );
    ksort($counts);
    $expectedCounts = ['whatsapp' => 3, 'facebook' => 2, 'instagram' => 1, 'unattributed' => 1];
    ksort($expectedCounts);
    if ($counts !== $expectedCounts) {
        throw new RuntimeException('Channel message totals did not preserve source attribution, legacy totals, and tenant isolation.');
    }
    $facebookChannel = array_values(array_filter(
        $channelCountsMethod->invoke(null, 'tenant-a', $now - 604800),
        static fn(array $item): bool => $item['channel'] === 'facebook'
    ))[0] ?? null;
    $accountCounts = array_column($facebookChannel['accounts'] ?? [], 'count', 'id');
    if ($accountCounts !== ['page-one' => 1, 'page-two' => 1]) {
        throw new RuntimeException('Messenger message totals were not separated by connected Page.');
    }

    echo "Overview chart and channel aggregation checks passed.\n";
} finally {
    $connection = new ReflectionProperty(Database::class, 'pdo');
    $connection->setAccessible(true);
    $connection->setValue(null, null);
    if (is_file($databaseFile)) unlink($databaseFile);
    foreach ([$databaseFile . '-wal', $databaseFile . '-shm'] as $sidecar) {
        if (is_file($sidecar)) unlink($sidecar);
    }
}
