<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/backend/bootstrap.php';

use App\Auth;
use App\Config;
use App\Database;
use App\MessengerApi;

function blockedPsidAssert(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

$root = dirname(__DIR__);
$config = Config::load($root);
$database = new Database($config);
$auth = new Auth($config, $database);
$actor = $database->fetchOne(
    "SELECT id FROM users WHERE role IN ('Admin', 'Developer') AND deleted_at IS NULL ORDER BY CASE WHEN role = 'Admin' THEN 0 ELSE 1 END, created_at ASC LIMIT 1"
);
if ($actor === null) throw new RuntimeException('Local Admin or Developer test actor is unavailable.');
$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $auth->issueToken($actor);

$messenger = new MessengerApi($database, $auth, $config);
$messenger->fetchMessengerContacts(['page' => 1, 'pageSize' => 1, 'search' => '__blocked_psid_preflight__']);

$psid = 'blocked-test-' . substr(hash('sha256', uniqid('', true)), 0, 24);
$pdo = $database->connect();
$pdo->beginTransaction();
try {
    $database->execute(
        'INSERT INTO messenger_blocked_psids (psid, reason) VALUES (:psid, :reason)',
        [':psid' => $psid, ':reason' => 'Focused Messenger webhook regression test']
    );

    $reflection = new ReflectionClass($messenger);
    $method = $reflection->getMethod('isMessengerPsidBlocked');
    $method->setAccessible(true);
    blockedPsidAssert((bool) $method->invoke($messenger, $psid), 'Blocked PSID was not detected.');

    $find = $reflection->getMethod('findOrCreateContact');
    $find->setAccessible(true);
    $threw = false;
    try {
        $find->invoke($messenger, $psid, null);
    } catch (Throwable $exception) {
        $threw = str_contains($exception->getMessage(), 'blocked');
    }
    blockedPsidAssert($threw, 'Blocked PSID reached contact creation.');

    $existing = $database->fetchOne('SELECT id FROM messenger_contacts WHERE psid = :psid', [':psid' => $psid]);
    blockedPsidAssert($existing === null, 'Blocked PSID created a Messenger contact.');

    $pdo->rollBack();
    echo "PASS messenger blocked PSID webhook guard\n";
} catch (Throwable $exception) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    throw $exception;
}
