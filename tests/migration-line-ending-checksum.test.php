<?php
declare(strict_types=1);

require_once __DIR__ . '/../backend/src/MigrationManager.php';

use App\MigrationManager;

$sqlLf = "CREATE TABLE example (\n  id INT NOT NULL\n);\n";
$sqlCrlf = str_replace("\n", "\r\n", $sqlLf);
$lfChecksum = hash('sha256', $sqlLf);
$crlfChecksum = hash('sha256', $sqlCrlf);

if (!MigrationManager::matchesChecksum($sqlLf, $crlfChecksum)) {
    throw new RuntimeException('An applied migration checksum must remain valid across LF/CRLF checkout changes.');
}
if (!MigrationManager::matchesChecksum($sqlCrlf, $lfChecksum)) {
    throw new RuntimeException('An applied migration checksum must accept the inverse LF/CRLF checkout change.');
}
if (MigrationManager::matchesChecksum($sqlLf . '-- changed SQL', $crlfChecksum)) {
    throw new RuntimeException('A substantive applied migration edit must still fail checksum verification.');
}

echo "Migration line-ending checksum checks passed.\n";
