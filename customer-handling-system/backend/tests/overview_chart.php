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
    Database::run('CREATE TABLE messages (tenant_id TEXT, created_at TEXT, sender TEXT)');
    $now = time();
    $currentHour = date('Y-m-d H:00:00', $now);
    $previousHour = date('Y-m-d H:00:00', $now - 3600);

    foreach ([
        ['tenant-a', date('Y-m-d H:i:s', $now), 'ai'],
        ['tenant-a', date('Y-m-d H:i:s', $now - 60), 'ai'],
        ['tenant-a', date('Y-m-d H:i:s', $now - 120), 'staff'],
        ['tenant-a', date('Y-m-d H:i:s', $now - 180), 'customer'],
        ['tenant-a', date('Y-m-d H:i:s', $now - 240), 'system'],
        ['tenant-a', date('Y-m-d H:i:s', $now - 172800), 'ai'],
        ['tenant-b', date('Y-m-d H:i:s', $now - 60), 'ai'],
    ] as [$tenantId, $createdAt, $sender]) {
        Database::run(
            'INSERT INTO messages (tenant_id, created_at, sender) VALUES (:tenant, :created, :sender)',
            ['tenant' => $tenantId, 'created' => $createdAt, 'sender' => $sender]
        );
    }

    $chartMethod = new ReflectionMethod(OverviewController::class, 'chart');
    $chartMethod->setAccessible(true);

    $hourly = $chartMethod->invoke(null, 'tenant-a', $now - 86400, '24h');
    $currentPoint = array_values(array_filter(
        $hourly,
        static fn(array $point): bool => $point['detailLabel'] === date('d/m/Y g A', $now)
    ));
    if (count($currentPoint) !== 1 || $currentPoint[0]['aiMessages'] !== 2 || $currentPoint[0]['agentMessages'] !== 1) {
        throw new RuntimeException('Hourly chart did not separate AI and agent messages for the selected tenant.');
    }

    $daily = $chartMethod->invoke(null, 'tenant-a', $now - 604800, '7d');
    $totals = array_reduce($daily, static function (array $sum, array $point): array {
        $sum['ai'] += $point['aiMessages'];
        $sum['agent'] += $point['agentMessages'];
        return $sum;
    }, ['ai' => 0, 'agent' => 0]);
    if ($totals !== ['ai' => 3, 'agent' => 1]) {
        throw new RuntimeException('Daily chart totals included customer, system, or another tenant messages.');
    }

    echo "Overview chart aggregation checks passed.\n";
} finally {
    $connection = new ReflectionProperty(Database::class, 'pdo');
    $connection->setAccessible(true);
    $connection->setValue(null, null);
    if (is_file($databaseFile)) unlink($databaseFile);
    foreach ([$databaseFile . '-wal', $databaseFile . '-shm'] as $sidecar) {
        if (is_file($sidecar)) unlink($sidecar);
    }
}
