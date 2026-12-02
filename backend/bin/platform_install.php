<?php

declare(strict_types=1);

use App\Config;
use App\PlatformDatabase;

require_once dirname(__DIR__) . '/bootstrap.php';

$config = Config::load(dirname(__DIR__, 2));
$name = getOption('--name', 'Platform Administrator');
$email = strtolower(trim((string) getOption('--email', '')));
$password = (string) getOption('--password', '');

try {
    $server = new PDO(
        sprintf(
            'mysql:host=%s;port=%s;charset=utf8mb4',
            $config->get('CENTRAL_DB_HOST', $config->get('DB_HOST', '127.0.0.1')),
            $config->get('CENTRAL_DB_PORT', $config->get('DB_PORT', '3306'))
        ),
        $config->get('CENTRAL_DB_USER', $config->get('DB_USER', 'root')) ?? 'root',
        $config->get('CENTRAL_DB_PASS', $config->get('DB_PASS', '')) ?? '',
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    );
    $centralName = (string) $config->get('CENTRAL_DB_NAME', 'mamepilot_platform');
    if (!preg_match('/^[A-Za-z0-9_]{1,64}$/', $centralName)) throw new RuntimeException('Invalid central database name.');
    $server->exec("CREATE DATABASE IF NOT EXISTS `{$centralName}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");

    $platform = new PlatformDatabase($config);
    $sql = file_get_contents(dirname(__DIR__, 2) . '/deploy/central-platform-schema.sql');
    if (!is_string($sql)) throw new RuntimeException('Central platform schema could not be read.');
    foreach (splitStatements($sql) as $statement) {
        if (trim($statement) !== '') $platform->connect()->exec($statement);
    }

    if ($email !== '' || $password !== '') {
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) throw new RuntimeException('--email must be a valid email address.');
        if (strlen($password) < 12) throw new RuntimeException('--password must contain at least 12 characters.');
        $id = bin2hex(random_bytes(16));
        $platform->execute(
            'INSERT INTO platform_administrators (id, name, email, password_hash, role, status)
             VALUES (:id, :name, :email, :password_hash, :role, :status)
             ON DUPLICATE KEY UPDATE name = VALUES(name), password_hash = VALUES(password_hash), status = VALUES(status), updated_at = UTC_TIMESTAMP()',
            [
                ':id' => $id,
                ':name' => $name,
                ':email' => $email,
                ':password_hash' => password_hash($password, PASSWORD_DEFAULT),
                ':role' => 'super_admin',
                ':status' => 'active',
            ]
        );
        echo "Platform administrator created: {$email}\n";
    }

    $planCount = (int) ($platform->fetchOne('SELECT COUNT(*) AS count FROM subscription_plans')['count'] ?? 0);
    if ($planCount === 0) {
        $platform->execute(
            "INSERT INTO subscription_plans (id, plan_key, name, billing_cycle, monthly_price, yearly_price, features_json, status)
             VALUES
             (:p1, 'pilot', 'Pilot', 'monthly', 599, 6800, '[]', 'active'),
             (:p2, 'captain', 'Captain', 'monthly', 999, 11500, '[]', 'active'),
             (:p3, 'autopilot', 'Autopilot', 'monthly', 1799, 20800, '[]', 'active')",
            [
                ':p1' => bin2hex(random_bytes(16)),
                ':p2' => bin2hex(random_bytes(16)),
                ':p3' => bin2hex(random_bytes(16)),
            ]
        );
    }

    echo "Central platform database installed: {$centralName}\n";
    exit(0);
} catch (Throwable $exception) {
    fwrite(STDERR, $exception->getMessage() . PHP_EOL);
    exit(1);
}

function getOption(string $name, ?string $default = null): ?string
{
    global $argv;
    foreach ($argv as $index => $arg) {
        if ($arg === $name && isset($argv[$index + 1])) return $argv[$index + 1];
        if (str_starts_with($arg, $name . '=')) return substr($arg, strlen($name) + 1);
    }
    return $default;
}

function splitStatements(string $sql): array
{
    $sql = preg_replace('/^\xEF\xBB\xBF/', '', $sql) ?? $sql;
    $parts = explode(';', $sql);
    $statements = [];
    foreach ($parts as $part) {
        $statement = trim($part);
        if ($statement !== '') $statements[] = $statement;
    }
    return $statements;
}
