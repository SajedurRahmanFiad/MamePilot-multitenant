<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/backend/bootstrap.php';

use App\Auth;
use App\Config;
use App\Database;
use App\MessengerApi;
use App\WhatsAppApi;

function inboxReplyTargetsAssert(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$root = dirname(__DIR__);
$config = Config::load($root);
$database = new Database($config);
$auth = new Auth($config, $database);
$actor = $database->fetchOne(
    "SELECT id, name, phone, role
     FROM users
     WHERE role IN ('Admin', 'Developer') AND deleted_at IS NULL
     ORDER BY CASE WHEN role = 'Admin' THEN 0 ELSE 1 END, created_at ASC
     LIMIT 1"
);
if ($actor === null) {
    throw new RuntimeException('Local Admin or Developer test actor is unavailable.');
}
$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $auth->issueToken($actor);

$whatsApp = new WhatsAppApi($database, $auth, $config);
$messenger = new MessengerApi($database, $auth, $config);
$whatsApp->fetchWhatsAppContacts(['page' => 1, 'pageSize' => 1, 'search' => '__reply_target_preflight__']);
$messenger->fetchMessengerContacts(['page' => 1, 'pageSize' => 1, 'search' => '__reply_target_preflight__']);

$pdo = $database->connect();
$pdo->beginTransaction();
try {
    $stamp = strtolower(str_replace('.', '', uniqid('reply-target-', true)));
    $oldAt = '2038-02-01 10:00:00';
    $newAt = '2038-02-02 10:00:00';
    $waContactId = substr('reply-wa-' . $stamp, 0, 64);
    $messengerContactId = substr('reply-messenger-' . $stamp, 0, 64);
    $waOldId = 'wamid-old-' . $stamp;
    $waNewId = 'wamid-new-' . $stamp;
    $messengerOldId = 'mid-old-' . $stamp;
    $messengerNewId = 'mid-new-' . $stamp;

    $database->execute(
        'INSERT INTO whatsapp_contacts (
            id, wa_id, phone_number, name, profile_name, unread_count,
            last_message_preview, last_message_type, last_message_at, created_at, updated_at
         ) VALUES (
            :id, :wa_id, :phone, :name, :profile_name, 0,
            :preview, \'text\', :last_message_at, :created_at, :updated_at
         )',
        [
            ':id' => $waContactId,
            ':wa_id' => '880' . substr(hash('sha1', $stamp), 0, 10),
            ':phone' => '880' . substr(hash('sha1', $stamp), 0, 10),
            ':name' => 'Reply target WhatsApp contact ' . $stamp,
            ':profile_name' => 'Reply target WhatsApp contact ' . $stamp,
            ':preview' => 'New WhatsApp reply',
            ':last_message_at' => $newAt,
            ':created_at' => $oldAt,
            ':updated_at' => $newAt,
        ]
    );
    $database->execute(
        'INSERT INTO messenger_contacts (
            id, psid, name, first_name, last_name, unread_count,
            last_message_preview, last_message_type, last_message_at,
            last_user_message_at, created_at, updated_at
         ) VALUES (
            :id, :psid, :name, \'Reply target\', \'Messenger\', 0,
            :preview, \'text\', :last_message_at, :last_user_message_at, :created_at, :updated_at
         )',
        [
            ':id' => $messengerContactId,
            ':psid' => 'reply-psid-' . $stamp,
            ':name' => 'Reply target Messenger contact ' . $stamp,
            ':preview' => 'New Messenger reply',
            ':last_message_at' => $newAt,
            ':last_user_message_at' => $newAt,
            ':created_at' => $oldAt,
            ':updated_at' => $newAt,
        ]
    );

    $database->execute(
        'INSERT INTO whatsapp_messages (
            id, contact_id, wa_message_id, direction, message_type, message_text,
            status, reply_to_message_id, message_at, created_by, created_at, updated_at
         ) VALUES (
            :id, :contact_id, :message_id, \'inbound\', \'text\', :text,
            \'received\', NULL, :message_at, :created_by, :created_at, :updated_at
         )',
        [
            ':id' => substr('wa-old-' . $stamp, 0, 64),
            ':contact_id' => $waContactId,
            ':message_id' => $waOldId,
            ':text' => 'Older WhatsApp message',
            ':message_at' => $oldAt,
            ':created_by' => $actor['id'],
            ':created_at' => $oldAt,
            ':updated_at' => $oldAt,
        ]
    );
    $database->execute(
        'INSERT INTO whatsapp_messages (
            id, contact_id, wa_message_id, direction, message_type, message_text,
            status, reply_to_message_id, message_at, created_by, created_at, updated_at
         ) VALUES (
            :id, :contact_id, :message_id, \'outbound\', \'text\', :text,
            \'sent\', :reply_to, :message_at, :created_by, :created_at, :updated_at
         )',
        [
            ':id' => substr('wa-new-' . $stamp, 0, 64),
            ':contact_id' => $waContactId,
            ':message_id' => $waNewId,
            ':text' => 'New WhatsApp reply',
            ':reply_to' => $waOldId,
            ':message_at' => $newAt,
            ':created_by' => $actor['id'],
            ':created_at' => $newAt,
            ':updated_at' => $newAt,
        ]
    );
    $database->execute(
        'INSERT INTO messenger_messages (
            id, contact_id, mid, direction, message_type, message_text,
            status, reply_to_mid, message_at, created_by, created_at, updated_at
         ) VALUES (
            :id, :contact_id, :message_id, \'inbound\', \'text\', :text,
            \'received\', NULL, :message_at, :created_by, :created_at, :updated_at
         )',
        [
            ':id' => substr('messenger-old-' . $stamp, 0, 64),
            ':contact_id' => $messengerContactId,
            ':message_id' => $messengerOldId,
            ':text' => 'Older Messenger message',
            ':message_at' => $oldAt,
            ':created_by' => $actor['id'],
            ':created_at' => $oldAt,
            ':updated_at' => $oldAt,
        ]
    );
    $database->execute(
        'INSERT INTO messenger_messages (
            id, contact_id, mid, direction, message_type, message_text,
            status, reply_to_mid, message_at, created_by, created_at, updated_at
         ) VALUES (
            :id, :contact_id, :message_id, \'outbound\', \'text\', :text,
            \'sent\', :reply_to, :message_at, :created_by, :created_at, :updated_at
         )',
        [
            ':id' => substr('messenger-new-' . $stamp, 0, 64),
            ':contact_id' => $messengerContactId,
            ':message_id' => $messengerNewId,
            ':text' => 'New Messenger reply',
            ':reply_to' => $messengerOldId,
            ':message_at' => $newAt,
            ':created_by' => $actor['id'],
            ':created_at' => $newAt,
            ':updated_at' => $newAt,
        ]
    );

    $waContacts = $whatsApp->fetchWhatsAppContacts(['page' => 1, 'pageSize' => 10, 'search' => $stamp]);
    $messengerContacts = $messenger->fetchMessengerContacts(['page' => 1, 'pageSize' => 10, 'search' => $stamp]);
    inboxReplyTargetsAssert(count($waContacts['data'] ?? []) === 1 && ($waContacts['data'][0]['id'] ?? '') === $waContactId, 'WhatsApp contact listing resolves Customer Handling handoff state.');
    inboxReplyTargetsAssert(count($messengerContacts['data'] ?? []) === 1 && ($messengerContacts['data'][0]['id'] ?? '') === $messengerContactId, 'Messenger contact listing resolves Customer Handling handoff state.');
    $whatsApp->fetchWhatsAppContacts(['page' => 1, 'pageSize' => 10, 'search' => $stamp, 'filter' => 'handoff']);
    $messenger->fetchMessengerContacts(['page' => 1, 'pageSize' => 10, 'search' => $stamp, 'filter' => 'handoff']);

    $waLatest = $whatsApp->fetchWhatsAppMessages(['contactId' => $waContactId, 'limit' => 1]);
    $messengerLatest = $messenger->fetchMessengerMessages(['contactId' => $messengerContactId, 'limit' => 1]);
    inboxReplyTargetsAssert(count($waLatest['data'] ?? []) === 1 && ($waLatest['data'][0]['replyToMessageId'] ?? '') === $waOldId, 'WhatsApp latest message retains its older reply reference.');
    inboxReplyTargetsAssert(count($messengerLatest['data'] ?? []) === 1 && ($messengerLatest['data'][0]['replyToMid'] ?? '') === $messengerOldId, 'Messenger latest message retains its older reply reference.');
    inboxReplyTargetsAssert(!in_array($waOldId, array_column($waLatest['data'], 'waMessageId'), true), 'WhatsApp older target is outside the latest page.');
    inboxReplyTargetsAssert(!in_array($messengerOldId, array_column($messengerLatest['data'], 'mid'), true), 'Messenger older target is outside the latest page.');

    $waTarget = $whatsApp->fetchWhatsAppMessages(['contactId' => $waContactId, 'messageIds' => [$waOldId]]);
    $messengerTarget = $messenger->fetchMessengerMessages(['contactId' => $messengerContactId, 'messageIds' => [$messengerOldId]]);
    inboxReplyTargetsAssert(count($waTarget['data'] ?? []) === 1 && ($waTarget['data'][0]['text'] ?? '') === 'Older WhatsApp message', 'WhatsApp loads the referenced message directly by platform ID.');
    inboxReplyTargetsAssert(count($messengerTarget['data'] ?? []) === 1 && ($messengerTarget['data'][0]['text'] ?? '') === 'Older Messenger message', 'Messenger loads the referenced message directly by platform ID.');

    $pdo->rollBack();
    echo "Inbox reply target runtime checks passed.\n";
} catch (Throwable $exception) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    throw $exception;
}
