<?php

declare(strict_types=1);

namespace App;

use RuntimeException;

/**
 * Meta WhatsApp Cloud API integration.
 *
 * Meta is the source of truth for transport. Webhook events are mirrored into
 * the local tables so the app can provide a searchable, durable inbox.
 */
final class WhatsAppApi extends BaseService
{
    private const SETTINGS_ID = 'whatsapp-default';
    private const DEFAULT_GRAPH_VERSION = 'v26.0';
    private const MAX_MEDIA_BYTES = 16 * 1024 * 1024;
    private const STATUS_RANK = [
        'received' => 1,
        'sent' => 2,
        'delivered' => 3,
        'read' => 4,
        'failed' => 99,
    ];

    public function fetchWhatsAppSettings(array $params = []): array
    {
        $user = $this->requireAdmin();
        $this->ensureTables();
        return $this->settingsResponse($this->settingsRow(), trim((string) ($user['role'] ?? '')) === 'Developer');
    }

    public function disconnectWhatsAppIntegration(array $params = []): array
    {
        $this->requireAdmin();
        $this->ensureTables();
        $existing = $this->settingsRow() ?? [];
        $phoneId = trim((string) ($params['accountId'] ?? $params['phoneNumberId'] ?? $existing['phone_number_id'] ?? ''));
        if ($phoneId !== '') {
            $this->database->execute(
                'UPDATE meta_channel_accounts
                 SET active = 0, access_token = NULL, connection_status = :status, updated_at = :updated
                 WHERE channel = :channel AND external_account_id = :external_id',
                [':status' => 'disconnected', ':updated' => $this->database->nowUtc(), ':channel' => 'whatsapp', ':external_id' => $phoneId]
            );
            $this->registerCentralMetaAsset('whatsapp', $phoneId, false);
        }
        $this->syncLegacyWhatsAppAccount();
        return $this->settingsResponse($this->settingsRow());
    }

    public function updateWhatsAppSettings(array $params): array
    {
        $this->requireDeveloperUser();
        $this->ensureTables();
        $existing = $this->settingsRow() ?? [];
        $preserveBlank = static function (array $source, string $key, $fallback) {
            if (!array_key_exists($key, $source)) return $fallback;
            $value = trim((string) ($source[$key] ?? ''));
            return $value === '' ? $fallback : $value;
        };
        $updates = [
            'access_token' => $this->stringOrNull($preserveBlank($params, 'accessToken', $existing['access_token'] ?? null)),
            'phone_number_id' => $this->stringOrNull($preserveBlank($params, 'phoneNumberId', $existing['phone_number_id'] ?? null)),
            'business_account_id' => $this->stringOrNull($preserveBlank($params, 'businessAccountId', $existing['business_account_id'] ?? null)),
            'verify_token' => $this->stringOrNull($preserveBlank($params, 'verifyToken', $existing['verify_token'] ?? null)),
            'app_secret' => $this->stringOrNull($preserveBlank($params, 'appSecret', $existing['app_secret'] ?? null)),
            'graph_version' => $this->normalizeGraphVersion($params['graphVersion'] ?? ($existing['graph_version'] ?? self::DEFAULT_GRAPH_VERSION)),
        ];

        $this->upsertSettings($updates);
        return $this->settingsResponse($this->settingsRow());
    }

    public function fetchWhatsAppPushSettings(array $params = []): array
    {
        $user = $this->currentUser();
        return (new ChatPushService($this->database, $this->config))->settingsForDevice(
            (string) $user['id'], 'whatsapp', trim((string) ($params['endpoint'] ?? ''))
        );
    }

    public function updateWhatsAppPushPreference(array $params): array
    {
        $user = $this->currentUser();
        $subscription = is_array($params['subscription'] ?? null) ? $params['subscription'] : [];
        return (new ChatPushService($this->database, $this->config))->updateDevicePreference(
            (string) $user['id'], 'whatsapp', $subscription, !empty($params['enabled'])
        );
    }

    /**
    * Saves the developer-owned Meta application configuration used to launch
    * Embedded Signup. Blank secrets preserve the server value; saved secrets
    * are returned only to Developer settings requests.
     */
    public function updateWhatsAppEmbeddedSignupConfiguration(array $params): array
    {
        $this->requireDeveloperUser();
        $this->ensureTables();

        $stored = $this->database->fetchOne(
            'SELECT * FROM whatsapp_settings WHERE id = :id LIMIT 1',
            [':id' => self::SETTINGS_ID]
        ) ?? [];
        $effective = $this->settingsRow() ?? [];

        $appId = trim((string) ($params['embeddedSignupAppId'] ?? ''));
        $configId = trim((string) ($params['embeddedSignupConfigId'] ?? ''));
        $webhookUrl = trim((string) ($params['webhookUrl'] ?? ''));
        $graphVersion = trim((string) ($params['graphVersion'] ?? ''));
        $submittedAppSecret = trim((string) ($params['appSecret'] ?? ''));
        $submittedVerifyToken = trim((string) ($params['verifyToken'] ?? ''));
        $appSecret = $submittedAppSecret !== ''
            ? $submittedAppSecret
            : trim((string) ($effective['app_secret'] ?? ($stored['app_secret'] ?? '')));
        $verifyToken = $submittedVerifyToken !== ''
            ? $submittedVerifyToken
            : trim((string) ($effective['verify_token'] ?? ($stored['verify_token'] ?? '')));

        if (preg_match('/^\d{5,32}$/', $appId) !== 1) {
            throw new RuntimeException('Enter a valid numeric Meta app ID.');
        }
        if (preg_match('/^\d{5,64}$/', $configId) !== 1) {
            throw new RuntimeException('Enter a valid numeric Embedded Signup v4 configuration ID.');
        }
        if ($appSecret === '' || strlen($appSecret) > 500) {
            throw new RuntimeException('Enter the Meta app secret.');
        }
        if ($verifyToken === '' || strlen($verifyToken) > 255) {
            throw new RuntimeException('Enter the webhook verify token configured in Meta.');
        }
        if (!$this->isValidWebhookUrl($webhookUrl)) {
            throw new RuntimeException('Enter the public HTTPS URL for this deployment\'s WhatsApp webhook.');
        }
        if (preg_match('/^v\d+(?:\.\d+)?$/i', $graphVersion) !== 1) {
            throw new RuntimeException('Enter a valid Meta Graph API version, such as v26.0.');
        }

        $updates = [
            'embedded_signup_app_id' => $appId,
            'embedded_signup_config_id' => $configId,
            'webhook_url' => $webhookUrl,
            'graph_version' => $graphVersion,
        ];
        if ($submittedAppSecret !== '') $updates['app_secret'] = $submittedAppSecret;
        if ($submittedVerifyToken !== '') $updates['verify_token'] = $submittedVerifyToken;
        $this->upsertSettings($updates);

        return $this->settingsResponse($this->settingsRow(), true);
    }

    /**
     * Completes Meta Embedded Signup for a WhatsApp Business app number.
     *
     * The browser only supplies Meta's one-time code and the asset IDs emitted
     * by the signed-in popup. App credentials are read from server config and
     * the code exchange is deliberately server-to-server.
     */
    public function connectWhatsAppEmbeddedSignup(array $params): array
    {
        $this->requireAdmin();
        $this->ensureTables();

        $code = trim((string) ($params['code'] ?? ''));
        $wabaId = trim((string) ($params['wabaId'] ?? ''));
        $phoneNumberId = trim((string) ($params['phoneNumberId'] ?? ''));
        if ($code === '' || strlen($code) > 4096) {
            throw new RuntimeException('WhatsApp did not return a usable login code. Please open the login window again.');
        }
        if (preg_match('/^\d{5,32}$/', $wabaId) !== 1) {
            throw new RuntimeException('WhatsApp did not return the business account. Please open the login window again.');
        }
        if ($phoneNumberId !== '' && preg_match('/^\d{5,32}$/', $phoneNumberId) !== 1) {
            throw new RuntimeException('WhatsApp returned an invalid phone connection. Please open the login window again.');
        }

        $existing = $this->settingsRow() ?? [];
        $appId = trim((string) ($existing['embedded_signup_app_id'] ?? ''));
        $configId = trim((string) ($existing['embedded_signup_config_id'] ?? ''));
        $appSecret = trim((string) ($existing['app_secret'] ?? ''));
        if ($appId === '' || $configId === '' || $appSecret === '') {
            throw new RuntimeException('WhatsApp login is not enabled on this server yet. Ask the developer to finish the Meta app configuration.');
        }

        $verifyToken = trim((string) ($existing['verify_token'] ?? ''));
        $webhookUrl = $this->webhookUrl($existing);
        if ($verifyToken === '' || !$this->isValidWebhookUrl($webhookUrl)) {
            throw new RuntimeException('WhatsApp login requires a public HTTPS webhook and verify token. Ask the developer to finish the server configuration.');
        }

        $graphVersion = $this->normalizeGraphVersion($existing['graph_version'] ?? self::DEFAULT_GRAPH_VERSION);
        $tokenResponse = $this->graphRequestWithToken('GET', '/oauth/access_token', null, null, $graphVersion, [
            'client_id' => $appId,
            'client_secret' => $appSecret,
            'code' => $code,
        ]);
        $businessToken = trim((string) ($tokenResponse['access_token'] ?? ''));
        if ($businessToken === '') {
            throw new RuntimeException('WhatsApp login could not be completed. Please open the login window again.');
        }

        $phone = null;
        if ($phoneNumberId !== '') {
            $phone = $this->graphRequestWithToken('GET', '/' . rawurlencode($phoneNumberId), null, $businessToken, $graphVersion, [
                'fields' => 'id,display_phone_number,verified_name,quality_rating,platform_type,is_on_biz_app',
            ]);
        } else {
            $phoneList = $this->graphRequestWithToken('GET', '/' . rawurlencode($wabaId) . '/phone_numbers', null, $businessToken, $graphVersion, [
                'fields' => 'id,display_phone_number,verified_name,quality_rating,platform_type,is_on_biz_app',
                'limit' => 100,
            ]);
            $phones = array_values(array_filter($phoneList['data'] ?? [], 'is_array'));
            $coexistencePhones = array_values(array_filter($phones, static fn(array $candidate): bool => !empty($candidate['is_on_biz_app'])));
            if (count($coexistencePhones) === 1) {
                $phone = $coexistencePhones[0];
            } elseif (count($phones) === 1) {
                $phone = $phones[0];
            } elseif ($phones === []) {
                throw new RuntimeException('No WhatsApp phone number was returned for this business account.');
            } else {
                throw new RuntimeException('More than one WhatsApp phone number was returned. Please choose the intended number in the login window and try again.');
            }
            $phoneNumberId = trim((string) ($phone['id'] ?? ''));
        }
        if (!is_array($phone) || preg_match('/^\d{5,32}$/', $phoneNumberId) !== 1) {
            throw new RuntimeException('WhatsApp did not return a usable phone connection.');
        }

        $account = [
            'channel' => 'whatsapp',
            'external_account_id' => $phoneNumberId,
            'business_account_id' => $wabaId,
            'access_token' => $businessToken,
            'display_name' => $this->stringOrNull($phone['verified_name'] ?? null) ?: $this->stringOrNull($phone['display_phone_number'] ?? null),
            'username' => $this->stringOrNull($phone['display_phone_number'] ?? null),
            'graph_version' => $graphVersion,
            'connection_status' => 'connecting',
            'platform_type' => $this->stringOrNull($phone['platform_type'] ?? null),
            'is_on_biz_app' => !empty($phone['is_on_biz_app']),
            'quality_rating' => $this->stringOrNull($phone['quality_rating'] ?? null),
            'active' => true,
        ];
        $this->saveMetaChannelAccount($account);

        $this->upsertSettings([
            'access_token' => $businessToken,
            'phone_number_id' => $phoneNumberId,
            'business_account_id' => $wabaId,
            'graph_version' => $graphVersion,
            'display_phone_number' => $this->stringOrNull($phone['display_phone_number'] ?? null),
            'verified_name' => $this->stringOrNull($phone['verified_name'] ?? null),
            'quality_rating' => $this->stringOrNull($phone['quality_rating'] ?? null),
            'platform_type' => $this->stringOrNull($phone['platform_type'] ?? null),
            'is_on_biz_app' => !empty($phone['is_on_biz_app']) ? 1 : 0,
            'connection_status' => 'connecting',
        ]);

        $settings = $this->settingsForWhatsAppAccount($this->metaChannelAccount('whatsapp', $phoneNumberId) ?? []);
        $this->graphRequest('POST', '/' . rawurlencode($wabaId) . '/subscribed_apps', [
            'override_callback_uri' => $webhookUrl,
            'verify_token' => $verifyToken,
        ], $settings);

        $verifiedPhone = $this->graphRequest('GET', '/' . rawurlencode($phoneNumberId), null, $settings, [
            'fields' => 'id,display_phone_number,verified_name,quality_rating,platform_type,is_on_biz_app',
        ]);
        $isOnBusinessApp = !empty($verifiedPhone['is_on_biz_app']);
        $platformType = strtoupper(trim((string) ($verifiedPhone['platform_type'] ?? '')));
        $connectionStatus = ($isOnBusinessApp && $platformType === 'CLOUD_API') ? 'connected' : 'verification_failed';
        $account['display_name'] = $this->stringOrNull($verifiedPhone['verified_name'] ?? null) ?: $this->stringOrNull($verifiedPhone['display_phone_number'] ?? null);
        $account['username'] = $this->stringOrNull($verifiedPhone['display_phone_number'] ?? null);
        $account['quality_rating'] = $this->stringOrNull($verifiedPhone['quality_rating'] ?? null);
        $account['platform_type'] = $this->stringOrNull($platformType);
        $account['is_on_biz_app'] = $isOnBusinessApp;
        $account['connection_status'] = $connectionStatus;
        $this->saveMetaChannelAccount($account);
        $this->upsertSettings([
            'display_phone_number' => $this->stringOrNull($verifiedPhone['display_phone_number'] ?? null),
            'verified_name' => $this->stringOrNull($verifiedPhone['verified_name'] ?? null),
            'quality_rating' => $this->stringOrNull($verifiedPhone['quality_rating'] ?? null),
            'platform_type' => $this->stringOrNull($platformType),
            'is_on_biz_app' => $isOnBusinessApp ? 1 : 0,
            'connection_status' => $connectionStatus,
        ]);
        if (!$isOnBusinessApp || $platformType !== 'CLOUD_API') {
            throw new RuntimeException('This number connected to Cloud API, but Meta did not confirm WhatsApp Business app coexistence. Please confirm that you chose the existing Business app option.');
        }
        $this->registerCentralMetaAsset('whatsapp', $phoneNumberId, true);

        // Meta permits each synchronization request only once and requires both
        // requests within 24 hours of onboarding. Failures are surfaced without
        // discarding the otherwise valid connection.
        $warnings = [];
        foreach (['smb_app_state_sync', 'history'] as $syncType) {
            try {
                $this->requestBusinessAppSync($syncType);
            } catch (\Throwable $exception) {
                $warnings[] = $syncType === 'history'
                    ? 'Message history synchronization could not be started automatically.'
                    : 'WhatsApp contact synchronization could not be started automatically.';
            }
        }

        $response = $this->settingsResponse($this->settingsRow());
        $response['warnings'] = $warnings;
        return $response;
    }

    /** @return array<string, mixed> */
    public function syncWhatsAppBusinessAppData(array $params = []): array
    {
        $this->requireAdmin();
        $this->ensureTables();
        $type = trim((string) ($params['type'] ?? 'all'));
        if (!in_array($type, ['all', 'contacts', 'history'], true)) {
            throw new RuntimeException('Choose contacts, message history, or both.');
        }
        $results = [];
        $warnings = [];
        foreach ([
            'contacts' => 'smb_app_state_sync',
            'history' => 'history',
        ] as $label => $syncType) {
            if ($type !== 'all' && $type !== $label) continue;
            try {
                $results[$label] = $this->requestBusinessAppSync($syncType);
            } catch (\Throwable $exception) {
                if ($type !== 'all') throw $exception;
                $warnings[] = $label === 'history'
                    ? 'Message history synchronization could not be started.'
                    : 'WhatsApp contact synchronization could not be started.';
            }
        }
        if ($results === [] && $warnings !== []) {
            throw new RuntimeException(implode(' ', $warnings));
        }
        return ['ok' => true, 'results' => $results, 'warnings' => $warnings, 'settings' => $this->settingsResponse($this->settingsRow())];
    }

    public function updateWhatsAppWelcomeExperience(array $params): array
    {
        $this->requireAdmin();
        $this->ensureTables();
        $this->requireConfiguredSettings();
        $message = trim((string) ($params['welcomeMessage'] ?? ''));
        if ($message === '') throw new RuntimeException('Add a welcome message first.');
        if (mb_strlen($message) > 1024) throw new RuntimeException('The welcome message can be up to 1,024 characters.');
        $getStarted = !empty($params['getStartedEnabled']);
        $availableChoices = $getStarted ? 2 : 3;
        $iceBreakers = [];
        foreach ((array) ($params['iceBreakers'] ?? []) as $value) {
            $title = trim((string) $value);
            if ($title === '') continue;
            if (mb_strlen($title) > 20) throw new RuntimeException('Each conversation starter can be up to 20 characters.');
            $iceBreakers[] = $title;
        }
        if (count($iceBreakers) > $availableChoices) {
            throw new RuntimeException($getStarted ? 'You can add up to two conversation starters when Get Started is shown.' : 'You can add up to three conversation starters.');
        }
        $this->upsertSettings([
            'welcome_message' => $message,
            'get_started_enabled' => $getStarted ? 1 : 0,
            'ice_breakers_json' => $this->jsonEncode($iceBreakers),
        ]);
        return $this->settingsResponse($this->settingsRow());
    }

    public function testWhatsAppConnection(array $params = []): array
    {
        $this->requireAdmin();
        $this->ensureTables();
        $settings = $this->requireConfiguredSettings();
        $phoneId = (string) $settings['phone_number_id'];
        $response = $this->graphRequest('GET', '/' . rawurlencode($phoneId), null, $settings, [
            'fields' => 'id,display_phone_number,verified_name,quality_rating,platform_type,is_on_biz_app',
        ]);

        $this->database->execute(
            'UPDATE whatsapp_settings
             SET display_phone_number = :phone, verified_name = :name, quality_rating = :quality,
                 platform_type = :platform, is_on_biz_app = :is_on_biz_app,
                 connection_status = :connection_status, updated_at = :updated
             WHERE id = :id',
            [
                ':phone' => $this->stringOrNull($response['display_phone_number'] ?? null),
                ':name' => $this->stringOrNull($response['verified_name'] ?? null),
                ':quality' => $this->stringOrNull($response['quality_rating'] ?? null),
                ':platform' => $this->stringOrNull($response['platform_type'] ?? null),
                ':is_on_biz_app' => !empty($response['is_on_biz_app']) ? 1 : 0,
                ':connection_status' => (!empty($response['is_on_biz_app']) && strtoupper((string) ($response['platform_type'] ?? '')) === 'CLOUD_API') ? 'connected' : 'cloud_api_only',
                ':updated' => $this->database->nowUtc(),
                ':id' => self::SETTINGS_ID,
            ]
        );
        $this->registerCentralMetaAsset('whatsapp', $phoneId, true);

        return [
            'ok' => true,
            'phoneNumberId' => (string) ($response['id'] ?? $phoneId),
            'displayPhoneNumber' => (string) ($response['display_phone_number'] ?? ''),
            'verifiedName' => (string) ($response['verified_name'] ?? ''),
            'qualityRating' => (string) ($response['quality_rating'] ?? ''),
            'platformType' => (string) ($response['platform_type'] ?? ''),
            'isOnBizApp' => !empty($response['is_on_biz_app']),
        ];
    }

    /** @return array<string, mixed> */
    public function fetchWhatsAppContacts(array $params = []): array
    {
        $this->currentUser();
        $this->ensureTables();
        $page = max(1, (int) ($params['page'] ?? 1));
        $pageSize = min(100, max(10, (int) ($params['pageSize'] ?? 50)));
        $search = trim((string) ($params['search'] ?? ''));
        $filter = trim((string) ($params['filter'] ?? 'all'));
        $where = [];
        $bindings = [];
        if ($search !== '') {
            $where[] = '(name LIKE :search OR profile_name LIKE :search_profile OR wa_id LIKE :search_wa OR last_message_preview LIKE :search_preview)';
            $bindings[':search'] = '%' . $search . '%';
            $bindings[':search_profile'] = '%' . $search . '%';
            $bindings[':search_wa'] = '%' . $search . '%';
            $bindings[':search_preview'] = '%' . $search . '%';
        }
        if ($filter === 'handoff') $where[] = "EXISTS (SELECT 1 FROM ch_customers ch_customer JOIN ch_conversations ch_conversation ON ch_conversation.customer_id = ch_customer.id AND ch_conversation.channel = 'whatsapp' WHERE ch_customer.external_id = CONCAT('wa_', whatsapp_contacts.wa_id) AND (ch_conversation.handoff = 1 OR ch_conversation.status = 'needs_human' OR ch_conversation.ai_status = 'human_controlled'))";
        if ($filter === 'unread') {
            $where[] = "EXISTS (SELECT 1 FROM whatsapp_messages WHERE whatsapp_messages.contact_id = whatsapp_contacts.id AND whatsapp_messages.direction = 'inbound' AND whatsapp_messages.status <> 'read')";
        }
        $whereSql = $where === [] ? '' : 'WHERE ' . implode(' AND ', $where);
        $countRow = $this->database->fetchOne('SELECT COUNT(*) AS total FROM whatsapp_contacts ' . $whereSql, $bindings);
        $offset = ($page - 1) * $pageSize;
        $rows = $this->database->fetchAll(
                'SELECT id, wa_id, phone_number, name, profile_name, unread_count, last_message_preview,
                    last_message_type, last_message_at, created_at, updated_at,
                    (SELECT direction FROM whatsapp_messages
                     WHERE whatsapp_messages.contact_id = whatsapp_contacts.id
                     ORDER BY message_at DESC, created_at DESC, id DESC LIMIT 1) AS last_message_direction,
                    (SELECT COUNT(*) FROM whatsapp_messages
                     WHERE whatsapp_messages.contact_id = whatsapp_contacts.id
                       AND whatsapp_messages.direction = \'inbound\'
                       AND whatsapp_messages.status <> \'read\') AS actual_unread_count
             FROM whatsapp_contacts ' . $whereSql . ' ORDER BY last_message_at DESC, updated_at DESC, id DESC LIMIT ' . $pageSize . ' OFFSET ' . $offset,
            $bindings
        );

        return [
            'data' => array_map(function (array $row): array {
                $row['unread_count'] = $row['actual_unread_count'] ?? $row['unread_count'] ?? 0;
                return $this->mapContact($row);
            }, $rows),
            'count' => (int) ($countRow['total'] ?? 0),
            'configured' => $this->isConfigured($this->settingsRow()),
        ];
    }

    /** @return array<string, mixed> */
    public function fetchWhatsAppMessages(array $params): array
    {
        $this->currentUser();
        $this->ensureTables();
        $contactId = trim((string) ($params['contactId'] ?? ''));
        if ($contactId === '') {
            throw new RuntimeException('A WhatsApp contact is required.');
        }
        $contact = $this->database->fetchOne('SELECT * FROM whatsapp_contacts WHERE id = :id LIMIT 1', [':id' => $contactId]);
        if ($contact === null) {
            throw new RuntimeException('WhatsApp contact not found.');
        }
        $messageIds = $params['messageIds'] ?? [];
        if (!is_array($messageIds)) {
            throw new RuntimeException('Message references must be a list.');
        }
        if (count($messageIds) > 100) {
            throw new RuntimeException('A message reference lookup is limited to 100 messages.');
        }
        $messageIds = array_values(array_unique(array_map(static function ($messageId): string {
            if (!is_string($messageId) || trim($messageId) === '' || strlen(trim($messageId)) > 255) {
                throw new RuntimeException('A message reference is invalid.');
            }
            return trim($messageId);
        }, $messageIds)));
        if ($messageIds !== []) {
            $bindings = [':contact_id' => $contactId];
            $placeholders = [];
            foreach ($messageIds as $index => $messageId) {
                $placeholder = ':message_id_' . $index;
                $placeholders[] = $placeholder;
                $bindings[$placeholder] = $messageId;
            }
            $rows = $this->database->fetchAll(
                'SELECT m.*, u.name AS created_by_name FROM whatsapp_messages m LEFT JOIN users u ON u.id = m.created_by
                 WHERE m.contact_id = :contact_id AND m.wa_message_id IN (' . implode(', ', $placeholders) . ')
                 ORDER BY m.message_at ASC, m.id ASC',
                $bindings
            );
            $rows = $this->hydrateMissingImages($rows);
            return [
                'contact' => $this->mapContact($contact),
                'data' => array_map(fn(array $row): array => $this->mapMessage($row), $rows),
                'incremental' => false,
                'hasOlder' => false,
                'olderCursor' => null,
                'cursor' => ['updatedAt' => '', 'id' => ''],
            ];
        }
        $limit = min(100, max(1, (int) ($params['limit'] ?? 15)));
        $updatedAfter = trim((string) ($params['updatedAfter'] ?? ''));
        $updatedAfterId = trim((string) ($params['updatedAfterId'] ?? ''));
        $beforeMessageAt = trim((string) ($params['beforeMessageAt'] ?? ''));
        $beforeId = trim((string) ($params['beforeId'] ?? ''));
        $incremental = $updatedAfter !== '';
        $hasOlder = false;
        $olderCursor = null;
        if ($incremental) {
            $updatedAfter = $this->normalizeDateTimeInput($updatedAfter);
            $rows = $this->database->fetchAll(
                'SELECT m.*, u.name AS created_by_name FROM whatsapp_messages m LEFT JOIN users u ON u.id = m.created_by
                 WHERE m.contact_id = :contact_id
                   AND (m.updated_at > :updated_after_gt OR (m.updated_at = :updated_after_eq AND m.id > :updated_after_id))
                 ORDER BY m.updated_at ASC, m.id ASC
                 LIMIT ' . $limit,
                [
                    ':contact_id' => $contactId,
                    ':updated_after_gt' => $updatedAfter,
                    ':updated_after_eq' => $updatedAfter,
                    ':updated_after_id' => $updatedAfterId,
                ]
            );
        } else {
            $bindings = [':contact_id' => $contactId];
            $beforeSql = '';
            if ($beforeMessageAt !== '') {
                $beforeMessageAt = $this->normalizeDateTimeInput($beforeMessageAt);
                $beforeSql = ' AND (m.message_at < :before_at_lt OR (m.message_at = :before_at_eq AND m.id < :before_id))';
                $bindings[':before_at_lt'] = $beforeMessageAt;
                $bindings[':before_at_eq'] = $beforeMessageAt;
                $bindings[':before_id'] = $beforeId;
            }
            $rows = $this->database->fetchAll(
                'SELECT m.*, u.name AS created_by_name FROM whatsapp_messages m LEFT JOIN users u ON u.id = m.created_by WHERE m.contact_id = :contact_id' . $beforeSql . ' ORDER BY m.message_at DESC, m.id DESC LIMIT ' . ($limit + 1),
                $bindings
            );
            $hasOlder = count($rows) > $limit;
            $rows = array_slice($rows, 0, $limit);
            if ($rows !== []) {
                $oldest = $rows[array_key_last($rows)];
                $olderCursor = ['messageAt' => $this->toIso($oldest['message_at'] ?? null), 'id' => (string) ($oldest['id'] ?? '')];
            }
            $rows = array_reverse($rows);
        }
        if ($rows !== []) $rows = $this->hydrateMissingImages($rows);
        $cursorAt = $updatedAfter;
        $cursorId = $updatedAfterId;
        foreach ($rows as $row) {
            $candidateAt = (string) ($row['updated_at'] ?? $row['created_at'] ?? '');
            $candidateId = (string) ($row['id'] ?? '');
            if ($candidateAt > $cursorAt || ($candidateAt === $cursorAt && $candidateId > $cursorId)) {
                $cursorAt = $candidateAt;
                $cursorId = $candidateId;
            }
        }
        return [
            'contact' => $this->mapContact($contact),
            'data' => array_map(fn(array $row): array => $this->mapMessage($row), $rows),
            'incremental' => $incremental,
            'hasOlder' => $incremental ? null : $hasOlder,
            'olderCursor' => $incremental ? null : $olderCursor,
            'cursor' => [
                'updatedAt' => $this->toIso($cursorAt) ?? $updatedAfter,
                'id' => $cursorId,
            ],
        ];
    }

    /** @return array<string, mixed> */
    public function createWhatsAppConversation(array $params): array
    {
        $this->currentUser();
        $this->ensureTables();
        $phone = $this->normalizePhone($params['phoneNumber'] ?? $params['to'] ?? '');
        if (strlen($phone) < 7 || strlen($phone) > 15) {
            throw new RuntimeException('Enter a WhatsApp number with country code, for example 8801XXXXXXXXX.');
        }
        $name = trim((string) ($params['name'] ?? ''));
        $existing = $this->database->fetchOne('SELECT * FROM whatsapp_contacts WHERE wa_id = :wa_id LIMIT 1', [':wa_id' => $phone]);
        if ($existing === null) {
            $now = $this->database->nowUtc();
            $this->database->execute(
                'INSERT INTO whatsapp_contacts (id, wa_id, phone_number, name, profile_name, created_at, updated_at)
                 VALUES (:id, :wa_id, :phone, :name, :profile, :created, :updated)',
                [
                    ':id' => $this->uuid4(), ':wa_id' => $phone, ':phone' => $phone,
                    ':name' => $name !== '' ? $name : null, ':profile' => $name !== '' ? $name : null,
                    ':created' => $now, ':updated' => $now,
                ]
            );
            $existing = $this->database->fetchOne('SELECT * FROM whatsapp_contacts WHERE wa_id = :wa_id LIMIT 1', [':wa_id' => $phone]);
        } elseif ($name !== '' && trim((string) ($existing['name'] ?? '')) === '') {
            $this->database->execute('UPDATE whatsapp_contacts SET name = :name, profile_name = :profile, updated_at = :updated WHERE id = :id', [
                ':name' => $name, ':profile' => $name, ':updated' => $this->database->nowUtc(), ':id' => $existing['id'],
            ]);
            $existing['name'] = $name;
            $existing['profile_name'] = $name;
        }
        return $this->mapContact($existing ?: []);
    }

    /** @return array<string, mixed> */
    public function markWhatsAppConversationRead(array $params): array
    {
        $this->currentUser();
        $this->ensureTables();
        $contactId = trim((string) ($params['contactId'] ?? ''));
        $contact = $this->database->fetchOne('SELECT * FROM whatsapp_contacts WHERE id = :id LIMIT 1', [':id' => $contactId]);
        if ($contact === null) {
            throw new RuntimeException('WhatsApp contact not found.');
        }
        $unread = $this->database->fetchAll(
            "SELECT wa_message_id FROM whatsapp_messages WHERE contact_id = :contact_id AND direction = 'inbound' AND status <> 'read' AND wa_message_id IS NOT NULL ORDER BY message_at ASC LIMIT 50",
            [':contact_id' => $contactId]
        );
        $phoneNumberId = trim((string) ($contact['phone_number_id'] ?? ''));
        $account = $phoneNumberId !== '' ? $this->metaChannelAccount('whatsapp', $phoneNumberId, false) : null;
        $settings = $phoneNumberId === ''
            ? $this->settingsRow()
            : ($account !== null && !empty($account['active']) ? $this->settingsForWhatsAppAccount($account) : []);
        foreach ($unread as $row) {
            try {
                if ($this->isConfigured($settings)) {
                    $this->graphRequest('POST', '/' . rawurlencode((string) $settings['phone_number_id']) . '/messages', [
                        'messaging_product' => 'whatsapp', 'status' => 'read', 'message_id' => (string) $row['wa_message_id'],
                    ], $settings);
                }
                $this->database->execute('UPDATE whatsapp_messages SET status = \'read\', updated_at = :updated WHERE wa_message_id = :message_id', [
                    ':updated' => $this->database->nowUtc(), ':message_id' => $row['wa_message_id'],
                ]);
            } catch (\Throwable $exception) {
                // Local read state remains usable even if an old Meta message has expired.
            }
        }
        $this->database->execute('UPDATE whatsapp_contacts SET unread_count = 0, updated_at = :updated WHERE id = :id', [
            ':updated' => $this->database->nowUtc(), ':id' => $contactId,
        ]);
        return ['ok' => true, 'contactId' => $contactId];
    }

    /** @return array<string, mixed> */
    public function sendWhatsAppTypingIndicator(array $params): array
    {
        $this->currentUser();
        $this->ensureTables();
        $contact = $this->resolveContact($params);
        $settings = $this->requireConfiguredSettingsForContact($contact);
        $latest = $this->database->fetchOne(
            "SELECT wa_message_id FROM whatsapp_messages WHERE contact_id = :contact_id AND direction = 'inbound' AND wa_message_id IS NOT NULL ORDER BY message_at DESC LIMIT 1",
            [':contact_id' => $contact['id']]
        );
        if ($latest === null || trim((string) $latest['wa_message_id']) === '') return ['ok' => false, 'reason' => 'no_inbound_message'];
        $this->graphRequest('POST', '/' . rawurlencode((string) $settings['phone_number_id']) . '/messages', [
            'messaging_product' => 'whatsapp',
            'status' => 'read',
            'message_id' => (string) $latest['wa_message_id'],
            'typing_indicator' => ['type' => 'text'],
        ], $settings);
        return ['ok' => true, 'contactId' => (string) $contact['id']];
    }

    /** @return array<string, mixed> */
    public function sendWhatsAppMessage(array $params): array
    {
        $user = $this->currentUser();
        $this->ensureTables();
        $contact = $this->resolveContact($params);
        $text = trim((string) ($params['text'] ?? ''));
        if ($text === '') {
            throw new RuntimeException('Message text cannot be empty.');
        }
        if (mb_strlen($text) > 4096) {
            throw new RuntimeException('WhatsApp text messages are limited to 4,096 characters.');
        }
        $replyToMessageId = $this->validatedReplyMessageId($contact, $params['replyToMessageId'] ?? null);
        $settings = $this->requireConfiguredSettingsForContact($contact);
        $body = [
            'messaging_product' => 'whatsapp',
            'recipient_type' => 'individual',
            'to' => $this->whatsAppRecipient($contact),
            'type' => 'text',
            'text' => ['preview_url' => false, 'body' => $text],
        ];
        if ($replyToMessageId !== null) $body['context'] = ['message_id' => $replyToMessageId];
        $response = $this->graphRequest('POST', '/' . rawurlencode((string) $settings['phone_number_id']) . '/messages', $body, $settings);
        $messageId = (string) (($response['messages'][0]['id'] ?? '') ?: $this->uuid4());
        $row = $this->storeOutboundMessage($contact, $messageId, 'text', $text, null, null, null, 'accepted', $user['id'] ?? null, null, null, ['replyToMessageId' => $replyToMessageId]);
        return $this->mapMessage($row);
    }

    /** @return array<string, mixed> */
    public function sendWhatsAppMediaMessage(array $params): array
    {
        $user = $this->currentUser();
        $this->ensureTables();
        $contact = $this->resolveContact($params);
        $dataUrl = trim((string) ($params['dataUrl'] ?? ''));
        $fileName = trim((string) ($params['fileName'] ?? 'attachment'));
        $mime = strtolower(trim((string) ($params['mimeType'] ?? 'application/octet-stream')));
        $mime = trim(explode(';', $mime, 2)[0]);
        $asDocument = filter_var($params['asDocument'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $decoded = $this->decodeDataUrl($dataUrl);
        if ($decoded === null) {
            throw new RuntimeException('The selected WhatsApp file could not be read.');
        }
        [$decodedMime, $bytes] = $decoded;
        if ($mime === 'application/octet-stream' || $mime === '') {
            $mime = $decodedMime;
        }
        if (strlen($bytes) > self::MAX_MEDIA_BYTES) {
            throw new RuntimeException('WhatsApp media is limited to 16 MB in this inbox.');
        }
        $messageType = $asDocument ? 'document' : $this->mediaMessageType($mime);
        $replyToMessageId = $this->validatedReplyMessageId($contact, $params['replyToMessageId'] ?? null);
        $settings = $this->requireConfiguredSettingsForContact($contact);
        $mediaId = $this->uploadMedia($bytes, $mime, $fileName, $settings);
        $body = [
            'messaging_product' => 'whatsapp',
            'recipient_type' => 'individual',
            'to' => $this->whatsAppRecipient($contact),
            'type' => $messageType,
            $messageType => array_filter([
                'id' => $mediaId,
                'caption' => trim((string) ($params['caption'] ?? '')) ?: null,
                'filename' => $messageType === 'document' ? $fileName : null,
            ], static fn($value): bool => $value !== null && $value !== ''),
        ];
        if ($replyToMessageId !== null) $body['context'] = ['message_id' => $replyToMessageId];
        $response = $this->graphRequest('POST', '/' . rawurlencode((string) $settings['phone_number_id']) . '/messages', $body, $settings);
        $messageId = (string) (($response['messages'][0]['id'] ?? '') ?: $this->uuid4());
        $localUrl = $this->saveUploadedFileFromDataUrl('data:' . $mime . ';base64,' . base64_encode($bytes), 'whatsapp', $fileName, $asDocument);
        $storedMime = !$asDocument && str_starts_with($mime, 'image/') && preg_match('/\.webp(?:[?#]|$)/i', $localUrl) === 1 ? 'image/webp' : $mime;
        $caption = trim((string) ($params['caption'] ?? ''));
        $row = $this->storeOutboundMessage($contact, $messageId, $messageType, $caption, $caption, $mediaId, $localUrl, 'accepted', $user['id'] ?? null, $storedMime, $fileName, ['replyToMessageId' => $replyToMessageId, 'fileSize' => strlen($bytes), 'isDocument' => $asDocument]);
        return $this->mapMessage($row);
    }

    /** @return array<string, mixed> */
    public function sendWhatsAppReaction(array $params): array
    {
        $this->currentUser();
        $this->ensureTables();
        $contact = $this->resolveContact($params);
        $message = $this->database->fetchOne(
            'SELECT * FROM whatsapp_messages WHERE id = :id AND contact_id = :contact_id LIMIT 1',
            [':id' => trim((string) ($params['messageId'] ?? '')), ':contact_id' => $contact['id']]
        );
        if (!is_array($message) || trim((string) ($message['wa_message_id'] ?? '')) === '') {
            throw new RuntimeException('This WhatsApp message cannot be reacted to.');
        }
        $reaction = trim((string) ($params['reaction'] ?? ''));
        if ($reaction !== '' && mb_strlen($reaction) > 16) throw new RuntimeException('Choose a single emoji reaction.');
        $settings = $this->requireConfiguredSettingsForContact($contact);
        $this->graphRequest('POST', '/' . rawurlencode((string) $settings['phone_number_id']) . '/messages', [
            'messaging_product' => 'whatsapp',
            'recipient_type' => 'individual',
            'to' => $this->whatsAppRecipient($contact),
            'type' => 'reaction',
            'reaction' => ['message_id' => (string) $message['wa_message_id'], 'emoji' => $reaction],
        ], $settings);
        $payload = json_decode((string) ($message['payload_json'] ?? ''), true);
        if (!is_array($payload)) $payload = [];
        $payload['pageReaction'] = $reaction;
        $this->database->execute('UPDATE whatsapp_messages SET payload_json = :payload, updated_at = :updated WHERE id = :id', [
            ':payload' => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ':updated' => $this->database->nowUtc(), ':id' => $message['id'],
        ]);
        $message['payload_json'] = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        return $this->mapMessage($message);
    }

    /** @return array<string, mixed> */
    public function fetchWhatsAppTemplates(array $params = []): array
    {
        $this->currentUser();
        $this->ensureTables();
        $settings = $this->requireConfiguredSettings();
        $wabaId = trim((string) ($settings['business_account_id'] ?? ''));
        if ($wabaId === '') {
            throw new RuntimeException('Saved WhatsApp messages are not available yet. Ask an administrator to finish the setup.');
        }
        $response = $this->graphRequest('GET', '/' . rawurlencode($wabaId) . '/message_templates', null, $settings, [
            'fields' => 'id,name,language,status,category,components', 'status' => 'APPROVED', 'limit' => 100,
        ]);
        return ['data' => array_values(array_filter($response['data'] ?? [], 'is_array'))];
    }

    /** @return array<string, mixed> */
    public function sendWhatsAppTemplate(array $params): array
    {
        $user = $this->currentUser();
        $this->ensureTables();
        $contact = $this->resolveContact($params);
        $name = trim((string) ($params['templateName'] ?? ''));
        $language = trim((string) ($params['languageCode'] ?? 'en_US')) ?: 'en_US';
        if ($name === '') {
            throw new RuntimeException('Choose an approved WhatsApp template.');
        }
        $settings = $this->requireConfiguredSettingsForContact($contact);
        $components = is_array($params['components'] ?? null) ? $params['components'] : [];
        $response = $this->graphRequest('POST', '/' . rawurlencode((string) $settings['phone_number_id']) . '/messages', [
            'messaging_product' => 'whatsapp', 'recipient_type' => 'individual', 'to' => $this->whatsAppRecipient($contact),
            'type' => 'template', 'template' => ['name' => $name, 'language' => ['code' => $language], 'components' => $components],
        ], $settings);
        $messageId = (string) (($response['messages'][0]['id'] ?? '') ?: $this->uuid4());
        $row = $this->storeOutboundMessage($contact, $messageId, 'template', 'Template: ' . $name, null, null, null, 'accepted', $user['id'] ?? null, null, null, ['templateName' => $name, 'languageCode' => $language, 'components' => $components]);
        return $this->mapMessage($row);
    }

    /** Called only by the public Meta webhook endpoint. */
    public function webhookVerification(string $mode, string $token, string $challenge): ?string
    {
        $this->ensureTables();
        $settings = $this->settingsRow();
        if ($mode !== 'subscribe' || $token === '' || $challenge === '' || $settings === null) {
            return null;
        }
        $expected = trim((string) ($settings['verify_token'] ?? ''));
        return $expected !== '' && hash_equals($expected, $token) ? $challenge : null;
    }

    /** @return array<string, mixed> */
    public function handleWebhook(string $rawBody, ?string $signature, bool $centralSignatureVerified = false): array
    {
        $this->ensureTables();
        $settings = $this->settingsRow();
        $secret = trim((string) ($settings['app_secret'] ?? ''));
        if (!$centralSignatureVerified && ($secret === '' || $signature === null || !hash_equals('sha256=' . hash_hmac('sha256', $rawBody, $secret), trim($signature)))) {
            throw new RuntimeException('Invalid WhatsApp webhook signature.');
        }
        $payload = json_decode($rawBody, true);
        if (!is_array($payload)) {
            throw new RuntimeException('Invalid WhatsApp webhook JSON.');
        }
        $processed = 0;
        foreach (($payload['entry'] ?? []) as $entry) {
            if (!is_array($entry)) continue;
            foreach (($entry['changes'] ?? []) as $change) {
                if (!is_array($change)) continue;
                $field = trim((string) ($change['field'] ?? ''));
                $value = is_array($change['value'] ?? null) ? $change['value'] : [];
                $entryWabaId = trim((string) ($entry['id'] ?? ''));
                if ($field === 'account_update') {
                    $event = strtoupper(trim((string) ($value['event'] ?? $value['status'] ?? '')));
                    $now = $this->database->nowUtc();
                    if (str_contains($event, 'PARTNER_REMOVED') || str_contains($event, 'DISCONNECT') || $event === 'ACCOUNT_OFFBOARDED') {
                        if ($entryWabaId !== '') {
                            $this->database->execute(
                                'UPDATE meta_channel_accounts SET connection_status = :status, is_on_biz_app = 0, active = 0, access_token = NULL, updated_at = :updated
                                 WHERE channel = :channel AND business_account_id = :business_id',
                                [':status' => 'disconnected', ':updated' => $now, ':channel' => 'whatsapp', ':business_id' => $entryWabaId]
                            );
                        }
                        if ((string) ($settings['business_account_id'] ?? '') === $entryWabaId) {
                            $this->database->execute('UPDATE whatsapp_settings SET connection_status = \'disconnected\', is_on_biz_app = 0, last_webhook_at = :webhook_at, updated_at = :updated_at WHERE id = :id', [':webhook_at' => $now, ':updated_at' => $now, ':id' => self::SETTINGS_ID]);
                        }
                    } elseif ($event === 'ACCOUNT_RECONNECTED') {
                        if ($entryWabaId !== '') {
                            $this->database->execute(
                                'UPDATE meta_channel_accounts SET connection_status = :status, is_on_biz_app = 1, active = 1, updated_at = :updated
                                 WHERE channel = :channel AND business_account_id = :business_id',
                                [':status' => 'connected', ':updated' => $now, ':channel' => 'whatsapp', ':business_id' => $entryWabaId]
                            );
                        }
                        if ((string) ($settings['business_account_id'] ?? '') === $entryWabaId) {
                            $this->database->execute('UPDATE whatsapp_settings SET connection_status = \'connected\', is_on_biz_app = 1, last_webhook_at = :webhook_at, updated_at = :updated_at WHERE id = :id', [':webhook_at' => $now, ':updated_at' => $now, ':id' => self::SETTINGS_ID]);
                        }
                    } else {
                        if ((string) ($settings['business_account_id'] ?? '') === $entryWabaId) {
                            $this->database->execute('UPDATE whatsapp_settings SET last_webhook_at = :webhook_at, updated_at = :updated_at WHERE id = :id', [':webhook_at' => $now, ':updated_at' => $now, ':id' => self::SETTINGS_ID]);
                        }
                    }
                    continue;
                }
                if (!in_array($field, ['messages', 'history', 'smb_message_echoes', 'message_echoes', 'smb_app_state_sync'], true)) continue;
                $now = $this->database->nowUtc();
                $phoneNumberId = trim((string) ($value['metadata']['phone_number_id'] ?? ''));
                $account = $phoneNumberId !== '' ? $this->metaChannelAccount('whatsapp', $phoneNumberId) : null;
                $entrySettings = $account !== null
                    ? $this->settingsForWhatsAppAccount($account)
                    : (($phoneNumberId === '' || $phoneNumberId === (string) ($settings['phone_number_id'] ?? '')) ? $settings : null);
                if ($entrySettings === null) continue;
                if ($phoneNumberId === (string) ($settings['phone_number_id'] ?? '')) {
                    $this->database->execute('UPDATE whatsapp_settings SET last_webhook_at = :webhook_at, updated_at = :updated_at WHERE id = :id', [':webhook_at' => $now, ':updated_at' => $now, ':id' => self::SETTINGS_ID]);
                }

                $profiles = $this->extractWebhookProfiles($value);
                foreach ($profiles['contacts'] as $waId => $profile) {
                    $this->upsertInboundContact(
                        (string) $waId,
                        $profile['name'],
                        $profile['phoneNumber'],
                        $phoneNumberId,
                        (string) ($entrySettings['channel_account_name'] ?? '')
                    );
                }
                if ($field === 'smb_app_state_sync') continue;

                foreach (($value['statuses'] ?? []) as $status) {
                    if (is_array($status)) $this->handleStatus($status);
                }
                $messages = $this->extractWebhookMessages($value);
                foreach ($messages as $message) {
                    $isEcho = in_array($field, ['smb_message_echoes', 'message_echoes'], true);
                    $direction = $isEcho ? 'outbound' : ($field === 'history' ? $this->historyMessageDirection($message, $entrySettings) : 'inbound');
                    $peerFields = $direction === 'outbound'
                        ? ['to', 'to_user_id', 'to_parent_user_id', 'recipient_id', 'recipient_user_id', 'recipient_parent_user_id']
                        : ['from', 'from_user_id', 'from_parent_user_id'];
                    $contactWaId = '';
                    $contactPhoneNumber = null;
                    foreach ($peerFields as $peerField) {
                        $rawPeer = (string) ($message[$peerField] ?? '');
                        $candidate = $this->normalizeWhatsAppUserId($rawPeer);
                        if ($candidate !== '' && $candidate !== (string) ($entrySettings['phone_number_id'] ?? '')) {
                            $contactWaId = $candidate;
                            if (in_array($peerField, ['from', 'to', 'recipient_id'], true)) {
                                $contactPhoneNumber = $this->normalizeWhatsAppPhoneNumber($rawPeer) ?: null;
                            }
                            break;
                        }
                    }
                    if ($contactWaId === '') {
                        foreach (['from', 'from_user_id', 'from_parent_user_id', 'to', 'to_user_id', 'to_parent_user_id', 'recipient_id', 'recipient_user_id', 'recipient_parent_user_id'] as $peerField) {
                            $rawPeer = (string) ($message[$peerField] ?? '');
                            $candidate = $this->normalizeWhatsAppUserId($rawPeer);
                            if ($candidate !== '' && $candidate !== (string) ($entrySettings['phone_number_id'] ?? '')) {
                                $contactWaId = $candidate;
                                if (in_array($peerField, ['from', 'to', 'recipient_id'], true)) {
                                    $contactPhoneNumber = $this->normalizeWhatsAppPhoneNumber($rawPeer) ?: null;
                                }
                                break;
                            }
                        }
                    }
                    $peerId = $contactWaId;
                    $contactPhoneNumber = $profiles['phoneNumbers'][$peerId] ?? $contactPhoneNumber;
                    $contactWaId = $profiles['canonicalIds'][$peerId] ?? $peerId;
                    $contactPhoneNumber = $profiles['phoneNumbers'][$contactWaId] ?? $contactPhoneNumber;
                    $profileName = $profiles['names'][$peerId] ?? $profiles['names'][$contactWaId] ?? null;
                    $this->handleWebhookMessage($message, $contactWaId, $profileName, $entrySettings, $direction, $field === 'messages', $contactPhoneNumber);
                    $processed++;
                }
            }
        }
        return ['ok' => true, 'processed' => $processed];
    }

    /** @return array<string, mixed>|null */
    private function settingsRow(): ?array
    {
        $row = $this->database->fetchOne('SELECT * FROM whatsapp_settings WHERE id = :id LIMIT 1', [':id' => self::SETTINGS_ID]);
        $envValues = [
            'access_token' => $this->config->get('WHATSAPP_ACCESS_TOKEN'),
            'phone_number_id' => $this->config->get('WHATSAPP_PHONE_NUMBER_ID'),
            'business_account_id' => $this->config->get('WHATSAPP_BUSINESS_ACCOUNT_ID'),
            'embedded_signup_app_id' => $this->config->get('WHATSAPP_EMBEDDED_SIGNUP_APP_ID'),
            'embedded_signup_config_id' => $this->config->get('WHATSAPP_EMBEDDED_SIGNUP_CONFIG_ID'),
            'verify_token' => $this->config->get('WHATSAPP_VERIFY_TOKEN'),
            'app_secret' => $this->config->get('WHATSAPP_APP_SECRET'),
            'webhook_url' => $this->config->get('WHATSAPP_WEBHOOK_URL'),
            'graph_version' => $this->config->get('WHATSAPP_GRAPH_VERSION'),
        ];
        $row ??= [];
        foreach ($envValues as $key => $value) {
            if ($value === null || trim((string) $value) === '') continue;
            if (in_array($key, ['embedded_signup_app_id', 'embedded_signup_config_id', 'verify_token', 'app_secret', 'webhook_url', 'graph_version'], true)
                || trim((string) ($row[$key] ?? '')) === '') {
                $row[$key] = $value;
            }
        }
        $shared = $this->centralSharedSetting('metaMessaging');
        if (is_array($shared)) {
            foreach ([
                'whatsappAppId' => 'embedded_signup_app_id',
                'whatsappConfigId' => 'embedded_signup_config_id',
                'whatsappAppSecret' => 'app_secret',
                'verifyToken' => 'verify_token',
                'graphVersion' => 'graph_version',
            ] as $source => $column) {
                if ($source === 'whatsappAppId' && trim((string) ($shared[$source] ?? '')) === '') {
                    $row[$column] = trim((string) ($shared['appId'] ?? $shared['messengerAppId'] ?? ''));
                    if (trim((string) $row[$column]) !== '') continue;
                }
                if ($source === 'whatsappAppSecret' && trim((string) ($shared[$source] ?? '')) === '') {
                    $row[$column] = trim((string) ($shared['appSecret'] ?? $shared['messengerAppSecret'] ?? ''));
                    if (trim((string) $row[$column]) !== '') continue;
                }
                if (trim((string) ($shared[$source] ?? '')) !== '') $row[$column] = $shared[$source];
            }
        }
        return $row === [] ? null : $row;
    }

    /** @return array<string, mixed> */
    private function settingsResponse(?array $row, bool $includeSecrets = false): array
    {
        $row = $row ?? [];
        $appId = trim((string) ($row['embedded_signup_app_id'] ?? ''));
        $configId = trim((string) ($row['embedded_signup_config_id'] ?? ''));
        $appSecret = trim((string) ($row['app_secret'] ?? ''));
        $verifyToken = trim((string) ($row['verify_token'] ?? ''));
        $centralMetaConfig = $this->centralSharedSetting('metaMessaging') !== null;
        $webhookUrl = $this->webhookUrl($row);
        $webhookReady = $verifyToken !== '' && $appSecret !== '' && $this->isValidWebhookUrl($webhookUrl);
        $embeddedSignupMissing = [];
        if ($appId === '') $embeddedSignupMissing[] = 'Meta app ID';
        if ($configId === '') $embeddedSignupMissing[] = 'Embedded Signup v4 configuration ID';
        if ($appSecret === '') $embeddedSignupMissing[] = 'Meta app secret';
        if ($verifyToken === '') $embeddedSignupMissing[] = 'webhook verify token';
        if (!$this->isValidWebhookUrl($webhookUrl)) $embeddedSignupMissing[] = 'public HTTPS webhook URL';
        $configured = $this->isConfigured($row);
        $isCoexistence = $configured
            && !empty($row['is_on_biz_app'])
            && strtoupper(trim((string) ($row['platform_type'] ?? ''))) === 'CLOUD_API';
        return [
            // Business access tokens remain server-only; provider secrets are Developer-only.
            'accessToken' => '',
            'phoneNumberId' => (string) ($row['phone_number_id'] ?? ''),
            'businessAccountId' => (string) ($row['business_account_id'] ?? ''),
            'connections' => $this->metaChannelAccounts('whatsapp'),
            'verifyToken' => '',
            'appSecret' => '',
            'hasAccessToken' => trim((string) ($row['access_token'] ?? '')) !== '',
            'hasAppSecret' => $appSecret !== '',
            'hasVerifyToken' => $verifyToken !== '',
            'graphVersion' => $this->normalizeGraphVersion($row['graph_version'] ?? self::DEFAULT_GRAPH_VERSION),
            'displayPhoneNumber' => (string) ($row['display_phone_number'] ?? ''),
            'verifiedName' => (string) ($row['verified_name'] ?? ''),
            'qualityRating' => (string) ($row['quality_rating'] ?? ''),
            'platformType' => (string) ($row['platform_type'] ?? ''),
            'isOnBizApp' => !empty($row['is_on_biz_app']),
            'connectionStatus' => (string) ($row['connection_status'] ?? ($this->isConfigured($row) ? 'cloud_api_only' : 'disconnected')),
            'embeddedSignupAvailable' => $embeddedSignupMissing === [],
            'embeddedSignupMissing' => $embeddedSignupMissing,
            'embeddedSignupAppId' => $appId,
            'embeddedSignupConfigId' => $configId,
            'embeddedSignupEnvironmentFields' => $this->embeddedSignupEnvironmentFields(),
            'embeddedSignupConfigurationUpdatedAt' => $this->toIso($row['updated_at'] ?? null),
            'contactsSyncRequested' => trim((string) ($row['contacts_sync_request_id'] ?? '')) !== '' || !empty($row['contacts_sync_requested_at']),
            'historySyncRequested' => trim((string) ($row['history_sync_request_id'] ?? '')) !== '' || !empty($row['history_sync_requested_at']),
            'lastWebhookAt' => $this->toIso($row['last_webhook_at'] ?? null),
            'webhookUrl' => $webhookUrl,
            'configured' => $configured,
            'connectionMode' => $isCoexistence ? 'coexistence' : ($configured ? 'cloud_api' : 'none'),
            'webhookConfigured' => $webhookReady,
            'welcomeMessage' => (string) ($row['welcome_message'] ?? ''),
            'getStartedEnabled' => !empty($row['get_started_enabled']),
            'iceBreakers' => array_values(array_filter(array_map('strval', $this->jsonDecodeList($row['ice_breakers_json'] ?? null)))),
            'welcomeActive' => trim((string) ($row['welcome_message'] ?? '')) !== '',
        ];
    }

    /** @param array<string, mixed>|null $settings */
    private function webhookUrl(?array $settings = null): string
    {
        if (filter_var($this->config->get('CENTRAL_MODE_ENABLED', 'false'), FILTER_VALIDATE_BOOLEAN)) {
            $frontendUrl = rtrim(trim((string) ($this->config->get('APP_FRONTEND_URL', '') ?? '')), '/');
            $centralUrl = trim((string) $this->config->get('CENTRAL_WHATSAPP_WEBHOOK_URL', ''));
            if ($centralUrl !== '') return $centralUrl;
            if ($frontendUrl !== '') return $frontendUrl . '/api/whatsapp-webhook.php';
        }
        $environmentUrl = trim((string) ($this->config->get('WHATSAPP_WEBHOOK_URL', '') ?? ''));
        if ($environmentUrl !== '') return $environmentUrl;
        $savedUrl = trim((string) (($settings ?? $this->settingsRow())['webhook_url'] ?? ''));
        return $savedUrl !== '' ? $savedUrl : $this->inferredWebhookUrl();
    }

    private function inferredWebhookUrl(): string
    {
        $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
        $host = (string) ($_SERVER['HTTP_HOST'] ?? 'localhost');
        $script = strtok((string) ($_SERVER['SCRIPT_NAME'] ?? '/api/index.php'), '?') ?: '/api/index.php';
        $directory = trim(str_replace('\\', '/', dirname($script)), '/.');
        return $scheme . '://' . $host . ($directory !== '' ? '/' . $directory : '') . '/whatsapp-webhook.php';
    }

    private function isValidWebhookUrl(string $url): bool
    {
        return strlen($url) <= 500
            && filter_var($url, FILTER_VALIDATE_URL) !== false
            && strtolower((string) parse_url($url, PHP_URL_SCHEME)) === 'https';
    }

    /** @return array<int, string> */
    private function embeddedSignupEnvironmentFields(): array
    {
        $fields = [];
        foreach ([
            'embeddedSignupAppId' => 'WHATSAPP_EMBEDDED_SIGNUP_APP_ID',
            'embeddedSignupConfigId' => 'WHATSAPP_EMBEDDED_SIGNUP_CONFIG_ID',
            'appSecret' => 'WHATSAPP_APP_SECRET',
            'webhookUrl' => 'WHATSAPP_WEBHOOK_URL',
            'verifyToken' => 'WHATSAPP_VERIFY_TOKEN',
            'graphVersion' => 'WHATSAPP_GRAPH_VERSION',
        ] as $field => $configKey) {
            if (trim((string) ($this->config->get($configKey, '') ?? '')) !== '') $fields[] = $field;
        }
        return $fields;
    }

    private function normalizeGraphVersion($value): string
    {
        $value = trim((string) ($value ?? ''));
        return preg_match('/^v\d+(?:\.\d+)?$/i', $value) === 1 ? $value : self::DEFAULT_GRAPH_VERSION;
    }

    private function isConfigured(?array $settings): bool
    {
        return $settings !== null && trim((string) ($settings['access_token'] ?? '')) !== '' && trim((string) ($settings['phone_number_id'] ?? '')) !== '';
    }

    /** @return array<string, mixed> */
    private function requireConfiguredSettings(): array
    {
        $settings = $this->settingsRow();
        if (!$this->isConfigured($settings)) {
            throw new RuntimeException('WhatsApp is not ready yet. Ask an administrator to finish the setup in Settings.');
        }
        return $settings;
    }

    private function settingsForWhatsAppAccount(array $account): array
    {
        $settings = $this->settingsRow() ?? [];
        $settings['channel_account_id'] = (string) ($account['external_account_id'] ?? '');
        $settings['channel_account_name'] = (string) ($account['display_name'] ?? '');
        $settings['access_token'] = (string) ($account['access_token'] ?? '');
        $settings['phone_number_id'] = (string) ($account['external_account_id'] ?? '');
        $settings['business_account_id'] = (string) ($account['business_account_id'] ?? '');
        $settings['display_phone_number'] = (string) ($account['username'] ?? '');
        $settings['verified_name'] = (string) ($account['display_name'] ?? '');
        $settings['graph_version'] = $account['graph_version'] ?? $settings['graph_version'] ?? self::DEFAULT_GRAPH_VERSION;
        $settings['connection_status'] = (string) ($account['connection_status'] ?? 'connected');
        $settings['platform_type'] = $account['platform_type'] ?? null;
        $settings['is_on_biz_app'] = $account['is_on_biz_app'] ?? 0;
        $settings['quality_rating'] = $account['quality_rating'] ?? null;
        return $settings;
    }

    private function requireConfiguredSettingsForContact(array $contact): array
    {
        $phoneId = trim((string) ($contact['phone_number_id'] ?? ''));
        if ($phoneId === '') return $this->requireConfiguredSettings();
        $account = $this->metaChannelAccount('whatsapp', $phoneId, false);
        if ($account === null || empty($account['active'])) {
            throw new RuntimeException('This WhatsApp account is disconnected. Reconnect it in Settings before replying.');
        }
        $settings = $this->settingsForWhatsAppAccount($account);
        if (!$this->isConfigured($settings)) throw new RuntimeException('This WhatsApp account is not ready to send messages.');
        return $settings;
    }

    private function syncLegacyWhatsAppAccount(): void
    {
        $account = $this->database->fetchOne(
            'SELECT * FROM meta_channel_accounts WHERE channel = :channel AND active = 1
             ORDER BY updated_at DESC, external_account_id ASC LIMIT 1',
            [':channel' => 'whatsapp']
        );
        $this->upsertSettings([
            'access_token' => $account['access_token'] ?? null,
            'phone_number_id' => $account['external_account_id'] ?? null,
            'business_account_id' => $account['business_account_id'] ?? null,
            'display_phone_number' => $account['username'] ?? null,
            'verified_name' => $account['display_name'] ?? null,
            'quality_rating' => $account['quality_rating'] ?? null,
            'platform_type' => $account['platform_type'] ?? null,
            'is_on_biz_app' => !empty($account['is_on_biz_app']) ? 1 : 0,
            'connection_status' => $account['connection_status'] ?? 'disconnected',
        ]);
    }

    /** @return array<string, mixed> */
    private function requestBusinessAppSync(string $syncType): array
    {
        $settings = $this->requireConfiguredSettings();
        if (empty($settings['is_on_biz_app']) || strtoupper((string) ($settings['platform_type'] ?? '')) !== 'CLOUD_API') {
            throw new RuntimeException('WhatsApp Business app coexistence must be verified before data can be synchronized.');
        }
        $isHistory = $syncType === 'history';
        if (!$isHistory && $syncType !== 'smb_app_state_sync') {
            throw new RuntimeException('Unsupported WhatsApp synchronization type.');
        }
        $idColumn = $isHistory ? 'history_sync_request_id' : 'contacts_sync_request_id';
        $timeColumn = $isHistory ? 'history_sync_requested_at' : 'contacts_sync_requested_at';
        if (trim((string) ($settings[$idColumn] ?? '')) !== '' || !empty($settings[$timeColumn])) {
            return ['requested' => true, 'alreadyRequested' => true];
        }

        $phoneId = trim((string) ($settings['phone_number_id'] ?? ''));
        $response = $this->graphRequest('POST', '/' . rawurlencode($phoneId) . '/smb_app_data', [
            'messaging_product' => 'whatsapp',
            'sync_type' => $syncType,
        ], $settings);
        $requestId = trim((string) ($response['request_id'] ?? ''));
        $this->database->execute(
            'UPDATE whatsapp_settings SET ' . $idColumn . ' = :request_id, ' . $timeColumn . ' = :requested_at, updated_at = :updated WHERE id = :id',
            [
                ':request_id' => $requestId !== '' ? $requestId : null,
                ':requested_at' => $this->database->nowUtc(),
                ':updated' => $this->database->nowUtc(),
                ':id' => self::SETTINGS_ID,
            ]
        );
        return ['requested' => true, 'alreadyRequested' => false];
    }

    private function upsertSettings(array $updates): void
    {
        $now = $this->database->nowUtc();
        $row = $this->settingsRow();
        if ($row !== null && isset($row['id']) && (string) $row['id'] === self::SETTINGS_ID) {
            $sets = [];
            $bindings = [':id' => self::SETTINGS_ID, ':updated' => $now];
            foreach ($updates as $column => $value) {
                $sets[] = $column . ' = :' . $column;
                $bindings[':' . $column] = $value;
            }
            $sets[] = 'updated_at = :updated';
            $this->database->execute('UPDATE whatsapp_settings SET ' . implode(', ', $sets) . ' WHERE id = :id', $bindings);
            return;
        }
        $columns = ['id', 'created_at', 'updated_at'];
        $values = [':id', ':created', ':updated'];
        $bindings = [':id' => self::SETTINGS_ID, ':created' => $now, ':updated' => $now];
        foreach ($updates as $column => $value) {
            $columns[] = $column; $values[] = ':' . $column; $bindings[':' . $column] = $value;
        }
        $this->database->execute('INSERT INTO whatsapp_settings (' . implode(', ', $columns) . ') VALUES (' . implode(', ', $values) . ')', $bindings);
    }

    private function resolveContact(array $params): array
    {
        $contactId = trim((string) ($params['contactId'] ?? ''));
        if ($contactId !== '') {
            $contact = $this->database->fetchOne('SELECT * FROM whatsapp_contacts WHERE id = :id LIMIT 1', [':id' => $contactId]);
            if ($contact !== null) return $contact;
        }
        $phone = $this->normalizePhone($params['to'] ?? $params['phoneNumber'] ?? '');
        if ($phone !== '') {
            $contact = $this->database->fetchOne('SELECT * FROM whatsapp_contacts WHERE wa_id = :wa_id LIMIT 1', [':wa_id' => $phone]);
            if ($contact !== null) return $contact;
        }
        throw new RuntimeException('WhatsApp contact not found. Start a conversation first.');
    }

    private function normalizePhone($value): string
    {
        return preg_replace('/[^0-9]/', '', (string) ($value ?? '')) ?: '';
    }

    private function validatedReplyMessageId(array $contact, $value): ?string
    {
        $messageId = trim((string) ($value ?? ''));
        if ($messageId === '') return null;
        $message = $this->database->fetchOne(
            'SELECT wa_message_id FROM whatsapp_messages WHERE contact_id = :contact_id AND wa_message_id = :message_id LIMIT 1',
            [':contact_id' => $contact['id'], ':message_id' => $messageId]
        );
        if (!is_array($message)) throw new RuntimeException('The message you are replying to is no longer available.');
        return (string) $message['wa_message_id'];
    }

    private function mediaMessageType(string $mime): string
    {
        if (str_starts_with($mime, 'image/')) return 'image';
        if (str_starts_with($mime, 'video/')) return 'video';
        if (str_starts_with($mime, 'audio/')) return 'audio';
        return 'document';
    }

    /** @return array<string, mixed> */
    private function storeOutboundMessage(array $contact, string $messageId, string $type, ?string $text, ?string $caption, ?string $mediaId, ?string $mediaUrl, string $status, $createdBy, ?string $mime = null, ?string $fileName = null, ?array $payload = null): array
    {
        $now = $this->database->nowUtc();
        $this->database->execute(
            'INSERT INTO whatsapp_messages (id, contact_id, wa_message_id, direction, message_type, message_text, caption, media_id, media_url, media_mime_type, file_name, status, reply_to_message_id, payload_json, message_at, created_by, created_at, updated_at)
             VALUES (:id, :contact_id, :wa_id, \'outbound\', :type, :text, :caption, :media_id, :media_url, :mime, :file_name, :status, :reply_to_message_id, :payload, :message_at, :created_by, :created_at, :updated_at)',
            [
                ':id' => $this->uuid4(), ':contact_id' => $contact['id'], ':wa_id' => $messageId, ':type' => $type,
                ':text' => $text, ':caption' => $caption, ':media_id' => $mediaId, ':media_url' => $mediaUrl,
                ':mime' => $mime, ':file_name' => $fileName, ':status' => $status, ':reply_to_message_id' => $payload['replyToMessageId'] ?? null, ':payload' => $payload === null ? null : json_encode($payload),
                ':message_at' => $now, ':created_by' => $createdBy, ':created_at' => $now, ':updated_at' => $now,
            ]
        );
        $this->database->execute('UPDATE whatsapp_contacts SET last_message_preview = :preview, last_message_type = :type, last_message_at = :at, updated_at = :updated WHERE id = :id', [
            ':preview' => $this->preview($text ?: $caption ?: ucfirst($type)), ':type' => $type, ':at' => $now, ':updated' => $now, ':id' => $contact['id'],
        ]);
        return $this->database->fetchOne('SELECT * FROM whatsapp_messages WHERE wa_message_id = :id LIMIT 1', [':id' => $messageId]) ?: [];
    }

    private function uploadMedia(string $bytes, string $mime, string $fileName, array $settings): string
    {
        if (!function_exists('curl_init')) {
            throw new RuntimeException('PHP cURL is required for WhatsApp media uploads.');
        }
        $temporary = tempnam(sys_get_temp_dir(), 'mamepilot-wa-');
        if ($temporary === false || file_put_contents($temporary, $bytes) === false) {
            throw new RuntimeException('Could not prepare the WhatsApp attachment.');
        }
        try {
            $handle = curl_init($this->graphBaseUrl($settings) . '/' . rawurlencode((string) $settings['phone_number_id']) . '/media');
            curl_setopt_array($handle, [
                CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 15, CURLOPT_TIMEOUT => 90,
                CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . (string) $settings['access_token']],
                CURLOPT_POSTFIELDS => [
                    'messaging_product' => 'whatsapp', 'type' => $mime,
                    'file' => new \CURLFile($temporary, $mime, $fileName),
                ],
            ]);
            $raw = curl_exec($handle);
            $status = (int) curl_getinfo($handle, CURLINFO_HTTP_CODE);
            $error = curl_error($handle);
            curl_close($handle);
            if ($raw === false || $error !== '') throw new RuntimeException('WhatsApp media upload failed: ' . $error);
            $decoded = json_decode((string) $raw, true);
            if ($status < 200 || $status >= 300 || !is_array($decoded) || empty($decoded['id'])) {
                throw new RuntimeException($this->metaError($decoded, 'WhatsApp media upload failed.'));
            }
            return (string) $decoded['id'];
        } finally {
            @unlink($temporary);
        }
    }

    /** @return array<string, mixed> */
    private function graphRequest(string $method, string $path, ?array $body, array $settings, array $query = []): array
    {
        return $this->graphRequestWithToken(
            $method,
            $path,
            $body,
            (string) ($settings['access_token'] ?? ''),
            $this->normalizeGraphVersion($settings['graph_version'] ?? self::DEFAULT_GRAPH_VERSION),
            $query
        );
    }

    /** @return array<string, mixed> */
    private function graphRequestWithToken(string $method, string $path, ?array $body, ?string $accessToken, string $graphVersion, array $query = []): array
    {
        $url = 'https://graph.facebook.com/' . $this->normalizeGraphVersion($graphVersion) . $path;
        if ($query !== []) $url .= '?' . http_build_query($query);
        $headers = ['Content-Type: application/json'];
        if ($accessToken !== null && trim($accessToken) !== '') $headers[] = 'Authorization: Bearer ' . trim($accessToken);
        if (!function_exists('curl_init')) {
            $contextOptions = ['http' => ['method' => $method, 'timeout' => 30, 'ignore_errors' => true, 'header' => implode("\r\n", $headers) . "\r\n"]];
            if ($body !== null) $contextOptions['http']['content'] = json_encode($body);
            $raw = file_get_contents($url, false, stream_context_create($contextOptions));
            $decoded = json_decode((string) $raw, true);
            if (!is_array($decoded) || isset($decoded['error'])) throw new RuntimeException($this->metaError($decoded, 'Meta WhatsApp API request failed.'));
            return $decoded;
        }
        $handle = curl_init($url);
        $options = [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 15, CURLOPT_TIMEOUT => 45, CURLOPT_HTTPHEADER => $headers];
        if ($body !== null) $options[CURLOPT_POSTFIELDS] = json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        curl_setopt_array($handle, $options);
        $raw = curl_exec($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_HTTP_CODE);
        $error = curl_error($handle);
        curl_close($handle);
        $decoded = json_decode((string) $raw, true);
        if ($raw === false || $error !== '' || $status < 200 || $status >= 300 || !is_array($decoded) || isset($decoded['error'])) {
            throw new RuntimeException($this->metaError($decoded, 'Meta WhatsApp API request failed.') . ($status > 0 ? ' (HTTP ' . $status . ')' : ''));
        }
        return $decoded;
    }

    private function metaError($decoded, string $fallback): string
    {
        if (is_array($decoded) && is_array($decoded['error'] ?? null)) {
            $error = $decoded['error'];
            $message = trim((string) ($error['message'] ?? ''));
            $code = trim((string) ($error['code'] ?? ''));
            return $message !== '' ? $message . ($code !== '' ? ' [' . $code . ']' : '') : $fallback;
        }
        return $fallback;
    }

    private function handleStatus(array $status): void
    {
        $waId = trim((string) ($status['id'] ?? ''));
        if ($waId === '') return;
        $next = strtolower(trim((string) ($status['status'] ?? '')));
        if ($next === '') return;
        $row = $this->database->fetchOne('SELECT status FROM whatsapp_messages WHERE wa_message_id = :id LIMIT 1', [':id' => $waId]);
        if ($row === null) return;
        $current = strtolower((string) ($row['status'] ?? ''));
        if (($next !== 'failed') && ((self::STATUS_RANK[$next] ?? 0) < (self::STATUS_RANK[$current] ?? 0))) return;
        $error = is_array($status['errors'][0] ?? null) ? $status['errors'][0] : [];
        $this->database->execute('UPDATE whatsapp_messages SET status = :status, error_code = :code, error_message = :message, updated_at = :updated WHERE wa_message_id = :id', [
            ':status' => $next, ':code' => $this->stringOrNull($error['code'] ?? null), ':message' => $this->stringOrNull($error['title'] ?? ($error['message'] ?? null)), ':updated' => $this->database->nowUtc(), ':id' => $waId,
        ]);
    }

    /**
     * @return array{
     *   contacts: array<string, array{name: string|null, phoneNumber: string|null}>,
     *   names: array<string, string|null>,
     *   canonicalIds: array<string, string>,
     *   phoneNumbers: array<string, string|null>
     * }
     */
    private function extractWebhookProfiles(array $value): array
    {
        $profiles = ['contacts' => [], 'names' => [], 'canonicalIds' => [], 'phoneNumbers' => []];
        $walk = function ($node) use (&$walk, &$profiles): void {
            if (!is_array($node)) return;
            $waId = $this->normalizeWhatsAppUserId((string) ($node['wa_id'] ?? ''));
            $phoneNumber = $this->normalizeWhatsAppPhoneNumber((string) ($node['phone_number'] ?? ''));
            if ($phoneNumber === '') $phoneNumber = $this->normalizeWhatsAppPhoneNumber((string) ($node['wa_id'] ?? ''));
            if ($waId === '' && $phoneNumber !== '') $waId = $phoneNumber;
            $userId = $this->normalizeWhatsAppUserId((string) ($node['user_id'] ?? ''));
            $parentUserId = $this->normalizeWhatsAppUserId((string) ($node['parent_user_id'] ?? ''));
            $profile = is_array($node['profile'] ?? null) ? $node['profile'] : [];
            $name = trim((string) ($profile['name'] ?? ''));
            if ($name === '') $name = trim((string) ($node['username'] ?? $profile['username'] ?? $node['name'] ?? $node['contact_name'] ?? ''));
            $canonicalId = $phoneNumber !== '' ? $phoneNumber : ($waId !== '' ? $waId : ($parentUserId !== '' ? $parentUserId : $userId));
            if ($canonicalId !== '') {
                $profiles['contacts'][$canonicalId] = ['name' => $name !== '' ? $name : null, 'phoneNumber' => $phoneNumber !== '' ? $phoneNumber : null];
                foreach (array_unique(array_filter([$waId, $userId, $parentUserId, $phoneNumber])) as $alias) {
                    $profiles['names'][$alias] = $name !== '' ? $name : null;
                    $profiles['canonicalIds'][$alias] = $canonicalId;
                    $profiles['phoneNumbers'][$alias] = $phoneNumber !== '' ? $phoneNumber : null;
                }
            }
            foreach ($node as $child) if (is_array($child)) $walk($child);
        };
        $walk($value);
        return $profiles;
    }

    private function normalizeWhatsAppUserId(string $value): string
    {
        $value = trim($value);
        if ($value === '') return '';
        if (preg_match('/^\d{7,20}$/', $value) === 1) return $value;

        $digits = preg_replace('/\D+/', '', $value) ?: '';
        if ($digits !== '' && preg_match('/^\d{7,20}$/', $digits) === 1) return $digits;
        if (preg_match('/^[A-Za-z]{2}\.(?:ENT\.)?[A-Za-z0-9]{1,128}$/', $value) === 1) return $value;

        return '';
    }

    private function normalizeWhatsAppPhoneNumber(string $value): string
    {
        $digits = preg_replace('/\D+/', '', trim($value)) ?: '';
        return preg_match('/^\d{7,15}$/', $digits) === 1 ? $digits : '';
    }

    private function whatsAppRecipient(array $contact): string
    {
        return $this->normalizeWhatsAppPhoneNumber((string) ($contact['phone_number'] ?? ''))
            ?: trim((string) ($contact['wa_id'] ?? ''));
    }

    /** @return array<int, array<string, mixed>> */
    private function extractWebhookMessages(array $value): array
    {
        $messages = [];
        $walk = function ($node) use (&$walk, &$messages): void {
            if (!is_array($node)) return;
            $messageId = trim((string) ($node['id'] ?? $node['message_id'] ?? ''));
            $hasPeer = trim((string) ($node['from'] ?? $node['from_user_id'] ?? $node['from_parent_user_id'] ?? $node['to'] ?? $node['to_user_id'] ?? $node['to_parent_user_id'] ?? $node['recipient_id'] ?? $node['recipient_user_id'] ?? $node['recipient_parent_user_id'] ?? '')) !== '';
            $type = trim((string) ($node['type'] ?? ''));
            if ($messageId !== '' && $hasPeer && $type !== '') {
                if (!isset($node['id'])) $node['id'] = $messageId;
                $messages[$messageId] = $node;
                return;
            }
            foreach ($node as $child) if (is_array($child)) $walk($child);
        };
        $walk($value);
        return array_values($messages);
    }

    private function historyMessageDirection(array $message, ?array $settings): string
    {
        $direction = strtolower(trim((string) ($message['direction'] ?? '')));
        if (in_array($direction, ['inbound', 'incoming'], true)) return 'inbound';
        if (in_array($direction, ['outbound', 'outgoing'], true) || !empty($message['from_me'])) return 'outbound';
        $businessNumber = preg_replace('/\D+/', '', (string) ($settings['display_phone_number'] ?? '')) ?: '';
        $from = preg_replace('/\D+/', '', (string) ($message['from'] ?? '')) ?: '';
        $to = preg_replace('/\D+/', '', (string) ($message['to'] ?? '')) ?: '';
        if ($businessNumber !== '' && $from === $businessNumber) return 'outbound';
        if ($businessNumber !== '' && $to === $businessNumber) return 'inbound';
        return 'inbound';
    }

    private function handleWebhookMessage(array $message, string $contactWaId, ?string $profileName, ?array $settings, string $direction, bool $isLiveInbound, ?string $contactPhoneNumber): void
    {
        $contactWaId = $this->normalizeWhatsAppUserId($contactWaId);
        $messageId = trim((string) ($message['id'] ?? $message['message_id'] ?? ''));
        if ($contactWaId === '' || $messageId === '') return;
        $type = trim((string) ($message['type'] ?? 'text')) ?: 'text';
        if ($type === 'reaction') {
            $targetMessageId = trim((string) ($message['reaction']['message_id'] ?? ''));
            if ($targetMessageId !== '') {
                $target = $this->database->fetchOne(
                    'SELECT m.id, m.payload_json FROM whatsapp_messages m INNER JOIN whatsapp_contacts c ON c.id = m.contact_id WHERE m.wa_message_id = :message_id AND c.wa_id = :wa_id LIMIT 1',
                    [':message_id' => $targetMessageId, ':wa_id' => $contactWaId]
                );
                if (is_array($target)) {
                    $payload = json_decode((string) ($target['payload_json'] ?? ''), true);
                    if (!is_array($payload)) $payload = [];
                    $payload['contactReaction'] = trim((string) ($message['reaction']['emoji'] ?? ''));
                    $this->database->execute('UPDATE whatsapp_messages SET payload_json = :payload, updated_at = :updated WHERE id = :id', [
                        ':payload' => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                        ':updated' => $this->database->nowUtc(), ':id' => $target['id'],
                    ]);
                }
            }
            return;
        }
        if ($this->database->fetchOne('SELECT id FROM whatsapp_messages WHERE wa_message_id = :id LIMIT 1', [':id' => $messageId]) !== null) return;
        $contact = $this->upsertInboundContact(
            $contactWaId,
            $profileName,
            $contactPhoneNumber,
            (string) ($settings['phone_number_id'] ?? ''),
            (string) ($settings['channel_account_name'] ?? '')
        );
        $text = null; $caption = null; $mediaId = null; $mime = null; $fileName = null; $localUrl = null;
        if ($type === 'text') $text = (string) ($message['text']['body'] ?? $message['body'] ?? '');
        elseif (in_array($type, ['image', 'video', 'audio', 'document', 'sticker'], true)) {
            $media = is_array($message[$type] ?? null) ? $message[$type] : [];
            $mediaId = $this->stringOrNull($media['id'] ?? null); $mime = $this->stringOrNull($media['mime_type'] ?? null); $caption = $this->stringOrNull($media['caption'] ?? null); $fileName = $this->stringOrNull($media['filename'] ?? null);
            if ($isLiveInbound && $mediaId !== null) $localUrl = $this->downloadMedia($mediaId, $mime ?? 'application/octet-stream', $fileName ?? ($type . '-' . $messageId), $settings);
            $text = $caption;
        } elseif ($type === 'interactive') {
            $interactive = is_array($message['interactive'] ?? null) ? $message['interactive'] : [];
            $reply = $interactive['button_reply']['title'] ?? $interactive['list_reply']['title'] ?? null;
            $text = $reply !== null ? (string) $reply : json_encode($interactive, JSON_UNESCAPED_UNICODE);
        } elseif ($type === 'button') $text = (string) ($message['button']['text'] ?? '');
        elseif ($type === 'reaction') $text = 'Reaction ' . (string) ($message['reaction']['emoji'] ?? '');
        elseif ($type === 'location') $text = trim((string) (($message['location']['name'] ?? '') . ' ' . ($message['location']['address'] ?? '') . ' (' . ($message['location']['latitude'] ?? '') . ', ' . ($message['location']['longitude'] ?? '') . ')'));
        else $text = json_encode($message[$type] ?? $message, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $timestamp = (int) ($message['timestamp'] ?? $message['message_timestamp'] ?? time());
        $messageAt = gmdate('Y-m-d H:i:s', $timestamp > 0 ? $timestamp : time());
        $now = $this->database->nowUtc();
        $status = $direction === 'outbound' ? 'sent' : 'received';
        $this->database->execute(
            'INSERT INTO whatsapp_messages (id, contact_id, wa_message_id, direction, message_type, message_text, caption, media_id, media_url, media_mime_type, file_name, status, reply_to_message_id, payload_json, message_at, created_at, updated_at)
             VALUES (:id, :contact_id, :wa_id, :direction, :type, :text, :caption, :media_id, :media_url, :mime, :file_name, :status, :reply_to_message_id, :payload, :message_at, :created_at, :updated_at)',
            [':id' => $this->uuid4(), ':contact_id' => $contact['id'], ':wa_id' => $messageId, ':direction' => $direction, ':type' => $type, ':text' => $text, ':caption' => $caption, ':media_id' => $mediaId, ':media_url' => $localUrl, ':mime' => $mime, ':file_name' => $fileName, ':status' => $status, ':reply_to_message_id' => $message['context']['id'] ?? $message['context']['message_id'] ?? null, ':payload' => json_encode($message, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), ':message_at' => $messageAt, ':created_at' => $now, ':updated_at' => $now]
        );
        if ($isLiveInbound && $direction === 'inbound') {
            $this->database->execute('UPDATE whatsapp_contacts SET unread_count = unread_count + 1, updated_at = :updated WHERE id = :id', [':updated' => $now, ':id' => $contact['id']]);
            (new ChatPushService($this->database, $this->config))->notifyInboundMessage(
                'whatsapp', $messageId, (string) $contact['id'],
                (string) ($profileName ?: ($contact['name'] ?? $contact['profile_name'] ?? $contact['phone_number'] ?? '')),
                (string) ($text ?: $caption ?: ('New ' . $type . ' message'))
            );
        }
        $lastMessageAt = trim((string) ($contact['last_message_at'] ?? ''));
        if ($lastMessageAt === '' || $lastMessageAt <= $messageAt) {
            $this->database->execute('UPDATE whatsapp_contacts SET last_message_preview = :preview, last_message_type = :type, last_message_at = :at, updated_at = :updated WHERE id = :id', [
                ':preview' => $this->preview($text ?: ucfirst($type)), ':type' => $type, ':at' => $messageAt, ':updated' => $now, ':id' => $contact['id'],
            ]);
        }
        if ($isLiveInbound && $direction === 'inbound') $this->sendAutomaticWelcomeIfNeeded($contact, $message, $settings);
    }

    private function sendAutomaticWelcomeIfNeeded(array $contact, array $incomingMessage, ?array $settings): void
    {
        $welcome = trim((string) ($settings['welcome_message'] ?? ''));
        $type = trim((string) ($incomingMessage['type'] ?? ''));
        if ($welcome === '' || !$this->isConfigured($settings) || $type === 'reaction') return;
        $claimed = $this->database->execute(
            'UPDATE whatsapp_contacts SET welcome_sent_at = :sent, updated_at = :updated WHERE id = :id AND welcome_sent_at IS NULL',
            [':sent' => $this->database->nowUtc(), ':updated' => $this->database->nowUtc(), ':id' => $contact['id']]
        );
        if ($claimed < 1) return;
        try {
            $buttons = [];
            if (!empty($settings['get_started_enabled'])) $buttons[] = 'Get Started';
            foreach ($this->jsonDecodeList($settings['ice_breakers_json'] ?? null) as $title) {
                $title = trim((string) $title);
                if ($title === '' || count($buttons) >= 3) continue;
                $buttons[] = mb_substr($title, 0, 20);
            }
            $body = [
                'messaging_product' => 'whatsapp',
                'recipient_type' => 'individual',
                'to' => $this->whatsAppRecipient($contact),
            ];
            $messageType = 'text';
            if ($buttons === []) {
                $body['type'] = 'text';
                $body['text'] = ['preview_url' => false, 'body' => $welcome];
            } else {
                $messageType = 'interactive';
                $body['type'] = 'interactive';
                $body['interactive'] = [
                    'type' => 'button',
                    'body' => ['text' => $welcome],
                    'action' => ['buttons' => array_map(static fn(string $title, int $index): array => [
                        'type' => 'reply',
                        'reply' => ['id' => 'mamepilot_welcome_' . ($index + 1), 'title' => $title],
                    ], $buttons, array_keys($buttons))],
                ];
            }
            $response = $this->graphRequest('POST', '/' . rawurlencode((string) $settings['phone_number_id']) . '/messages', $body, $settings);
            $messageId = (string) (($response['messages'][0]['id'] ?? '') ?: $this->uuid4());
            $this->storeOutboundMessage($contact, $messageId, $messageType, $welcome, null, null, null, 'accepted', null, null, null, ['automaticWelcome' => true, 'buttons' => $buttons]);
        } catch (\Throwable $exception) {
            $this->database->execute('UPDATE whatsapp_contacts SET welcome_sent_at = NULL WHERE id = :id', [':id' => $contact['id']]);
            error_log('WhatsApp welcome could not be sent: ' . $exception->getMessage());
        }
    }

    private function upsertInboundContact(string $waId, ?string $profileName, ?string $phoneNumber = null, string $phoneNumberId = '', string $accountName = ''): array
    {
        $waId = $this->normalizeWhatsAppUserId($waId);
        if ($waId === '') throw new RuntimeException('WhatsApp contact identifier is invalid.');
        $phoneNumber = $phoneNumber !== null ? $this->normalizeWhatsAppPhoneNumber($phoneNumber) : null;
        $phoneNumberId = trim($phoneNumberId);
        $existing = $phoneNumberId !== ''
            ? $this->database->fetchOne('SELECT * FROM whatsapp_contacts WHERE wa_id = :wa_id AND phone_number_id = :phone_id LIMIT 1', [':wa_id' => $waId, ':phone_id' => $phoneNumberId])
            : $this->database->fetchOne('SELECT * FROM whatsapp_contacts WHERE wa_id = :wa_id AND phone_number_id IS NULL LIMIT 1', [':wa_id' => $waId]);
        if ($existing !== null) {
            $existingPhoneNumber = trim((string) ($existing['phone_number'] ?? ''));
            $nextPhoneNumber = $phoneNumber ?? ($existingPhoneNumber === $waId ? '' : $existingPhoneNumber);
            $profileName = trim((string) ($profileName ?? ''));
            if ($nextPhoneNumber !== $existingPhoneNumber || $profileName !== '') {
                $sets = ['phone_number = :phone', 'phone_number_id = :phone_id', 'channel_account_name = :account_name', 'updated_at = :updated'];
                $bindings = [
                    ':phone' => $nextPhoneNumber,
                    ':phone_id' => $phoneNumberId !== '' ? $phoneNumberId : ($existing['phone_number_id'] ?? null),
                    ':account_name' => $accountName !== '' ? $accountName : ($existing['channel_account_name'] ?? null),
                    ':updated' => $this->database->nowUtc(),
                    ':id' => $existing['id'],
                ];
                if ($profileName !== '') {
                    $sets[] = 'profile_name = :profile';
                    $sets[] = 'name = IF(name IS NULL OR name = \'\', :name, name)';
                    $bindings[':profile'] = $profileName;
                    $bindings[':name'] = $profileName;
                }
                $this->database->execute('UPDATE whatsapp_contacts SET ' . implode(', ', $sets) . ' WHERE id = :id', $bindings);
                $existing = $this->database->fetchOne('SELECT * FROM whatsapp_contacts WHERE id = :id LIMIT 1', [':id' => $existing['id']]) ?: $existing;
            }
            return $existing;
        }
        $now = $this->database->nowUtc(); $id = $this->uuid4();
        $storedPhoneNumber = $phoneNumber ?? '';
        $this->database->execute(
            'INSERT INTO whatsapp_contacts (id, wa_id, phone_number_id, channel_account_name, phone_number, name, profile_name, created_at, updated_at)
             VALUES (:id, :wa_id, :phone_id, :account_name, :phone, :name, :profile, :created, :updated)',
            [
                ':id' => $id, ':wa_id' => $waId, ':phone_id' => $phoneNumberId !== '' ? $phoneNumberId : null,
                ':account_name' => $accountName !== '' ? $accountName : null, ':phone' => $storedPhoneNumber,
                ':name' => $profileName, ':profile' => $profileName, ':created' => $now, ':updated' => $now,
            ]
        );
        return $this->database->fetchOne('SELECT * FROM whatsapp_contacts WHERE id = :id LIMIT 1', [':id' => $id]) ?: [
            'id' => $id, 'wa_id' => $waId, 'phone_number_id' => $phoneNumberId, 'phone_number' => $storedPhoneNumber, 'name' => $profileName,
        ];
    }

    private function downloadMedia(string $mediaId, string $mime, string $fileName, ?array $settings = null): ?string
    {
        try {
            $settings ??= $this->requireConfiguredSettings();
            $metadata = $this->graphRequest('GET', '/' . rawurlencode($mediaId), null, $settings);
            $url = trim((string) ($metadata['url'] ?? ''));
            if ($url === '' || !function_exists('curl_init')) {
                error_log('[WhatsAppApi] Could not download media: the media URL or cURL support is unavailable.');
                return null;
            }
            $handle = curl_init($url); curl_setopt_array($handle, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $settings['access_token']]]); $bytes = curl_exec($handle); $status = (int) curl_getinfo($handle, CURLINFO_HTTP_CODE); curl_close($handle);
            if ($bytes === false || $status < 200 || $status >= 300 || !is_string($bytes)) {
                error_log('[WhatsAppApi] Could not download media bytes; Graph API returned HTTP ' . $status . '.');
                return null;
            }
            $urlPath = $this->uploadPublicPath('whatsapp'); if (!is_dir($urlPath) && !mkdir($urlPath, 0755, true) && !is_dir($urlPath)) throw new RuntimeException('Could not create the WhatsApp media upload directory.');
            $file = $urlPath . DIRECTORY_SEPARATOR . $this->uniqueUploadFilename($this->extensionFromMimeType($mime, $fileName), $fileName);
            if (file_put_contents($file, $bytes) === false) throw new RuntimeException('Could not save the downloaded WhatsApp media.');
            return '/uploads/' . $this->uploadRelativePath('whatsapp') . '/' . basename($file);
        } catch (\Throwable $exception) {
            error_log('[WhatsAppApi] Could not download media: ' . $exception->getMessage());
            return null;
        }
    }

    /** @param array<int, array<string, mixed>> $rows
     *  @return array<int, array<string, mixed>>
     */
    private function hydrateMissingImages(array $rows): array
    {
        foreach ($rows as $index => $row) {
            $mediaId = trim((string) ($row['media_id'] ?? ''));
            $mediaUrl = trim((string) ($row['media_url'] ?? ''));
            $mime = strtolower(trim((string) ($row['media_mime_type'] ?? '')));
            if ($mediaId === '' || $mediaUrl !== '' || (($row['message_type'] ?? '') !== 'image' && !str_starts_with($mime, 'image/'))) continue;

            $mime = str_starts_with($mime, 'image/') ? $mime : 'image/jpeg';
            $fileName = trim((string) ($row['file_name'] ?? '')) ?: 'whatsapp-image.jpg';
            $localUrl = $this->downloadMedia($mediaId, $mime, $fileName);
            if ($localUrl === null) continue;

            $this->database->execute(
                'UPDATE whatsapp_messages SET media_url = :media_url, media_mime_type = :mime WHERE id = :id AND (media_url IS NULL OR media_url = \'\')',
                [':media_url' => $localUrl, ':mime' => $mime, ':id' => (string) ($row['id'] ?? '')]
            );
            $rows[$index]['media_url'] = $localUrl;
            $rows[$index]['media_mime_type'] = $mime;
        }
        return $rows;
    }

    /** @return array<string, mixed> */
    private function mapContact(array $row): array
    {
        $name = trim((string) ($row['name'] ?? '')) ?: trim((string) ($row['profile_name'] ?? '')) ?: (string) ($row['wa_id'] ?? 'Unknown contact');
        $preview = (string) ($row['last_message_preview'] ?? '');
        if (($row['last_message_direction'] ?? '') === 'outbound' && $preview !== '') $preview = 'You: ' . $preview;
        $handoff = false;
        $waId = (string) ($row['wa_id'] ?? '');
        if ($waId !== '') {
            $handoffRow = $this->database->fetchOne(
                "SELECT 1 AS matched FROM ch_customers c JOIN ch_conversations v ON v.customer_id = c.id AND v.channel = 'whatsapp' WHERE c.external_id = :external_id AND (v.handoff = 1 OR v.status = 'needs_human' OR v.ai_status = 'human_controlled') LIMIT 1",
                ['external_id' => 'wa_' . $waId]
            );
            $handoff = $handoffRow !== null;
        }
        return ['id' => (string) ($row['id'] ?? ''), 'waId' => (string) ($row['wa_id'] ?? ''), 'phoneNumber' => (string) ($row['phone_number'] ?? ''), 'name' => $name, 'profileName' => (string) ($row['profile_name'] ?? ''), 'unreadCount' => (int) ($row['unread_count'] ?? 0), 'handoff' => $handoff, 'lastMessagePreview' => $preview, 'lastMessageType' => (string) ($row['last_message_type'] ?? ''), 'lastMessageDirection' => (string) ($row['last_message_direction'] ?? ''), 'lastMessageAt' => $this->toIso($row['last_message_at'] ?? null), 'createdAt' => $this->toIso($row['created_at'] ?? null), 'updatedAt' => $this->toIso($row['updated_at'] ?? null)];
    }

    /** @return array<string, mixed> */
    private function mapMessage(array $row): array
    {
        $payload = json_decode((string) ($row['payload_json'] ?? ''), true);
        $createdBy = (string) ($row['created_by'] ?? '');
        $createdByName = trim((string) ($row['created_by_name'] ?? ''));
        if ($createdBy !== '' && $createdByName === '') {
            $user = $this->database->fetchOne('SELECT name FROM users WHERE id = :id LIMIT 1', [':id' => $createdBy]);
            $createdByName = trim((string) ($user['name'] ?? ''));
        }
        $type = (string) ($row['message_type'] ?? 'text');
        $legacyReaction = is_array($payload) ? $payload['reaction'] ?? '' : '';
        if (is_array($legacyReaction)) $legacyReaction = $legacyReaction['emoji'] ?? '';
        $pageReaction = is_array($payload) && $type !== 'reaction' ? (string) ($payload['pageReaction'] ?? (is_string($legacyReaction) ? $legacyReaction : '')) : '';
        $contactReaction = is_array($payload) ? (string) ($payload['contactReaction'] ?? ($type === 'reaction' ? ($payload['reaction']['emoji'] ?? '') : '')) : '';
        $reactionTargetId = is_array($payload) && is_array($payload['reaction'] ?? null) ? (string) ($payload['reaction']['message_id'] ?? '') : '';
        return ['id' => (string) ($row['id'] ?? ''), 'waMessageId' => (string) ($row['wa_message_id'] ?? ''), 'contactId' => (string) ($row['contact_id'] ?? ''), 'direction' => (string) ($row['direction'] ?? ''), 'type' => $type, 'text' => (string) ($row['message_text'] ?? ''), 'caption' => (string) ($row['caption'] ?? ''), 'mediaId' => (string) ($row['media_id'] ?? ''), 'mediaUrl' => (string) ($row['media_url'] ?? ''), 'mimeType' => (string) ($row['media_mime_type'] ?? ''), 'fileName' => (string) ($row['file_name'] ?? ''), 'fileSize' => (int) (is_array($payload) ? ($payload['fileSize'] ?? 0) : 0), 'isDocument' => (bool) (is_array($payload) && ($payload['isDocument'] ?? $type === 'document')), 'status' => (string) ($row['status'] ?? ''), 'errorCode' => (string) ($row['error_code'] ?? ''), 'errorMessage' => (string) ($row['error_message'] ?? ''), 'reaction' => (string) ($type === 'reaction' ? $contactReaction : $pageReaction), 'reactionTargetId' => $reactionTargetId, 'reactions' => array_values(array_filter([$pageReaction !== '' ? ['emoji' => $pageReaction, 'actor' => 'page'] : null, $contactReaction !== '' ? ['emoji' => $contactReaction, 'actor' => 'contact'] : null])), 'replyToMessageId' => (string) ($row['reply_to_message_id'] ?? ''), 'createdBy' => $createdBy !== '' ? $createdBy : null, 'createdByName' => $createdByName, 'messageAt' => $this->toIso($row['message_at'] ?? null), 'createdAt' => $this->toIso($row['created_at'] ?? null), 'updatedAt' => $this->toIso($row['updated_at'] ?? null)];
    }

    private function preview(string $text): string
    {
        $text = trim(preg_replace('/\s+/', ' ', $text) ?: '');
        return mb_strlen($text) > 500 ? mb_substr($text, 0, 497) . '...' : $text;
    }

    private function stringOrNull($value): ?string
    {
        $value = trim((string) ($value ?? ''));
        return $value === '' ? null : $value;
    }

    private function ensureTables(): void
    {
        static $ensuredForRequest = false;
        if ($ensuredForRequest) return;
        $databaseName = trim((string) ($this->config->get('DB_NAME', 'mamepilot') ?? 'mamepilot'));
        $marker = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR
            . 'mamepilot-whatsapp-schema-' . TenantContext::scopeKey($databaseName) . '.lock';
        $interval = max(60, (int) ($this->config->get('MESSAGING_SCHEMA_CHECK_SECONDS', '300') ?? '300'));
        if (is_file($marker) && (int) @filemtime($marker) >= time() - $interval) {
            $ensuredForRequest = true;
            return;
        }
        $ensuredForRequest = true;
        if (!$this->tableExists('whatsapp_settings')) $this->database->execute("CREATE TABLE IF NOT EXISTS whatsapp_settings (id VARCHAR(64) NOT NULL, access_token TEXT NULL, phone_number_id VARCHAR(64) NULL, business_account_id VARCHAR(64) NULL, embedded_signup_app_id VARCHAR(64) NULL, embedded_signup_config_id VARCHAR(64) NULL, verify_token VARCHAR(255) NULL, app_secret VARCHAR(500) NULL, webhook_url VARCHAR(500) NULL, graph_version VARCHAR(16) NOT NULL DEFAULT 'v26.0', display_phone_number VARCHAR(64) NULL, verified_name VARCHAR(191) NULL, quality_rating VARCHAR(32) NULL, platform_type VARCHAR(32) NULL, is_on_biz_app TINYINT(1) NULL, connection_status VARCHAR(32) NOT NULL DEFAULT 'disconnected', contacts_sync_request_id VARCHAR(255) NULL, contacts_sync_requested_at DATETIME NULL, history_sync_request_id VARCHAR(255) NULL, history_sync_requested_at DATETIME NULL, last_webhook_at DATETIME NULL, welcome_message TEXT NULL, get_started_enabled TINYINT(1) NOT NULL DEFAULT 0, ice_breakers_json LONGTEXT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP, PRIMARY KEY (id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        if (!$this->tableExists('whatsapp_contacts')) $this->database->execute("CREATE TABLE IF NOT EXISTS whatsapp_contacts (id VARCHAR(64) NOT NULL, wa_id VARCHAR(191) NOT NULL, phone_number VARCHAR(191) NOT NULL, name VARCHAR(191) NULL, profile_name VARCHAR(191) NULL, unread_count INT NOT NULL DEFAULT 0, last_message_preview VARCHAR(500) NULL, last_message_type VARCHAR(32) NULL, last_message_at DATETIME NULL, welcome_sent_at DATETIME NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP, PRIMARY KEY (id), UNIQUE KEY uq_whatsapp_contacts_wa_id (wa_id), KEY idx_whatsapp_contacts_last_message_at (last_message_at), KEY idx_whatsapp_contacts_unread (unread_count), KEY idx_whatsapp_contacts_welcome_sent (welcome_sent_at)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        if (!$this->tableExists('whatsapp_messages')) $this->database->execute("CREATE TABLE IF NOT EXISTS whatsapp_messages (id VARCHAR(64) NOT NULL, contact_id VARCHAR(64) NOT NULL, wa_message_id VARCHAR(255) NULL, direction VARCHAR(16) NOT NULL, message_type VARCHAR(32) NOT NULL DEFAULT 'text', message_text LONGTEXT NULL, caption TEXT NULL, media_id VARCHAR(255) NULL, media_url VARCHAR(500) NULL, media_mime_type VARCHAR(127) NULL, file_name VARCHAR(255) NULL, status VARCHAR(32) NOT NULL DEFAULT 'received', error_code VARCHAR(64) NULL, error_message TEXT NULL, reply_to_message_id VARCHAR(255) NULL, payload_json LONGTEXT NULL, message_at DATETIME NOT NULL, created_by VARCHAR(64) NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP, PRIMARY KEY (id), UNIQUE KEY uq_whatsapp_messages_wa_message_id (wa_message_id), KEY idx_whatsapp_messages_contact_time (contact_id, message_at), KEY idx_whatsapp_messages_status (status)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        if (!$this->columnExists('whatsapp_settings', 'welcome_message')) $this->database->execute('ALTER TABLE whatsapp_settings ADD COLUMN welcome_message TEXT NULL AFTER quality_rating');
        if (!$this->columnExists('whatsapp_settings', 'get_started_enabled')) $this->database->execute('ALTER TABLE whatsapp_settings ADD COLUMN get_started_enabled TINYINT(1) NOT NULL DEFAULT 0 AFTER welcome_message');
        if (!$this->columnExists('whatsapp_settings', 'ice_breakers_json')) $this->database->execute('ALTER TABLE whatsapp_settings ADD COLUMN ice_breakers_json LONGTEXT NULL AFTER get_started_enabled');
        if (!$this->columnExists('whatsapp_settings', 'platform_type')) $this->database->execute('ALTER TABLE whatsapp_settings ADD COLUMN platform_type VARCHAR(32) NULL AFTER quality_rating');
        if (!$this->columnExists('whatsapp_settings', 'is_on_biz_app')) $this->database->execute('ALTER TABLE whatsapp_settings ADD COLUMN is_on_biz_app TINYINT(1) NULL AFTER platform_type');
        if (!$this->columnExists('whatsapp_settings', 'connection_status')) $this->database->execute("ALTER TABLE whatsapp_settings ADD COLUMN connection_status VARCHAR(32) NOT NULL DEFAULT 'disconnected' AFTER is_on_biz_app");
        if (!$this->columnExists('whatsapp_settings', 'contacts_sync_request_id')) $this->database->execute('ALTER TABLE whatsapp_settings ADD COLUMN contacts_sync_request_id VARCHAR(255) NULL AFTER connection_status');
        if (!$this->columnExists('whatsapp_settings', 'contacts_sync_requested_at')) $this->database->execute('ALTER TABLE whatsapp_settings ADD COLUMN contacts_sync_requested_at DATETIME NULL AFTER contacts_sync_request_id');
        if (!$this->columnExists('whatsapp_settings', 'history_sync_request_id')) $this->database->execute('ALTER TABLE whatsapp_settings ADD COLUMN history_sync_request_id VARCHAR(255) NULL AFTER contacts_sync_requested_at');
        if (!$this->columnExists('whatsapp_settings', 'history_sync_requested_at')) $this->database->execute('ALTER TABLE whatsapp_settings ADD COLUMN history_sync_requested_at DATETIME NULL AFTER history_sync_request_id');
        if (!$this->columnExists('whatsapp_settings', 'last_webhook_at')) $this->database->execute('ALTER TABLE whatsapp_settings ADD COLUMN last_webhook_at DATETIME NULL AFTER history_sync_requested_at');
        if (!$this->columnExists('whatsapp_settings', 'embedded_signup_app_id')) $this->database->execute('ALTER TABLE whatsapp_settings ADD COLUMN embedded_signup_app_id VARCHAR(64) NULL AFTER business_account_id');
        if (!$this->columnExists('whatsapp_settings', 'embedded_signup_config_id')) $this->database->execute('ALTER TABLE whatsapp_settings ADD COLUMN embedded_signup_config_id VARCHAR(64) NULL AFTER embedded_signup_app_id');
        if (!$this->columnExists('whatsapp_settings', 'webhook_url')) $this->database->execute('ALTER TABLE whatsapp_settings ADD COLUMN webhook_url VARCHAR(500) NULL AFTER app_secret');
        if (!$this->columnExists('whatsapp_contacts', 'welcome_sent_at')) $this->database->execute('ALTER TABLE whatsapp_contacts ADD COLUMN welcome_sent_at DATETIME NULL AFTER last_message_at');
        @touch($marker);
    }

    /** @return array<string, mixed> */
    private function requireDeveloperUser(): array
    {
        $user = $this->currentUser();
        if (trim((string) ($user['role'] ?? '')) !== 'Developer') {
            throw new ApiException('Developer access required.', 403, 'DEVELOPER_ACCESS_REQUIRED');
        }
        return $user;
    }
}
