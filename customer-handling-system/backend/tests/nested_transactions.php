<?php
declare(strict_types=1);

$databaseFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'mamepilot-nested-tx-' . bin2hex(random_bytes(6)) . '.sqlite';
putenv('DB_DRIVER=sqlite');
putenv('DB_SQLITE_PATH=' . $databaseFile);
require_once __DIR__ . '/../config/config.php';
Config::load(sys_get_temp_dir());
require_once __DIR__ . '/../src/Core/Database.php';

try {
    Database::run('CREATE TABLE tx_probe (id INTEGER PRIMARY KEY, value TEXT NOT NULL)');
    Database::transaction(static function (): void {
        Database::run('INSERT INTO tx_probe (id, value) VALUES (1, :v)', ['v' => 'outer']);
        try {
            Database::transaction(static function (): void {
                Database::run('INSERT INTO tx_probe (id, value) VALUES (2, :v)', ['v' => 'rolled back savepoint']);
                throw new RuntimeException('rollback nested work');
            });
        } catch (RuntimeException) {
        }
        Database::transaction(static function (): void {
            Database::run('INSERT INTO tx_probe (id, value) VALUES (3, :v)', ['v' => 'committed savepoint']);
        });
    });
    $rows = Database::fetchAll('SELECT id FROM tx_probe ORDER BY id');
    if (array_column($rows, 'id') !== [1, 3]) throw new RuntimeException('Nested rollback did not preserve only committed transaction work.');

    try {
        Database::transaction(static function (): void {
            Database::transaction(static function (): void {
                Database::run('INSERT INTO tx_probe (id, value) VALUES (4, :v)', ['v' => 'rolled back outer']);
            });
            throw new RuntimeException('rollback outer work');
        });
    } catch (RuntimeException) {
    }
    if ((int) Database::scalar('SELECT COUNT(*) FROM tx_probe WHERE id = 4') !== 0) throw new RuntimeException('Outer rollback did not roll back nested committed work.');
    echo "Nested transaction savepoint checks passed.\n";
} finally {
    $connection = new ReflectionProperty(Database::class, 'pdo');
    $connection->setAccessible(true);
    $connection->setValue(null, null);
    if (is_file($databaseFile)) unlink($databaseFile);
    foreach ([$databaseFile . '-wal', $databaseFile . '-shm'] as $sidecar) if (is_file($sidecar)) unlink($sidecar);
}
