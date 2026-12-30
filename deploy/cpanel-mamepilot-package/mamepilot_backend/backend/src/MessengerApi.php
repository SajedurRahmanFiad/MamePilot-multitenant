<?php

declare(strict_types=1);

namespace App;

use RuntimeException;

/**
 * Facebook Page Messenger Platform integration.
 *
 * Meta remains the transport source of truth. Webhooks are mirrored locally
 * so MamePilot can provide a durable shared inbox without exposing Graph API
 * concepts to day-to-day operators.
 */
final class MessengerApi extends BaseService
{
    private const SETTINGS_ID = 'messenger-default';
    private const DEFAULT_GRAPH_VERSION = 'v25.0';
    private const MAX_MEDIA_BYTES = 25 * 1024 * 1024;
    private const SUBSCRIBED_FIELDS = [
        'messages',
        'messaging_postbacks',
        'message_deliveries',
        'message_reads',
        'message_echoes',
        'message_edits',
        'message_reactions',
        'messaging_referrals',
        'messaging_optins',
    ];
    private const INSTAGRAM_SUBSCRIBED_FIELDS = [
        'messages',
    ];

    public function fetchMessengerSettings(array $params = []): array
    {
        $this->requireAdmin();
        $this->ensureTables();
        return $this->settingsResponse($this->settingsRow());
    }

    public function updateMessengerSettings(array $params): array
    {
        $this->requireAdmin();
        $this->ensureTables();
        $existing = $this->settingsRow() ?? [];
        $this->upsertSettings([
            'page_access_token' => $this->stringOrNull($params['pageAccessToken'] ?? ($existing['page_access_token'] ?? null)),
            'page_id' => $this->stringOrNull($params['pageId'] ?? ($existing['page_id'] ?? null)),
            'verify_token' => $this->stringOrNull($params['verifyToken'] ?? ($existing['verify_token'] ?? null)),
            'app_secret' => $this->stringOrNull($params['appSecret'] ?? ($existing['app_secret'] ?? null)),
            'graph_version' => $this->normalizeGraphVersion($params['graphVersion'] ?? ($existing['graph_version'] ?? self::DEFAULT_GRAPH_VERSION)),
            'human_agent_enabled' => !empty($params['humanAgentEnabled'] ?? ($existing['human_agent_enabled'] ?? false)) ? 1 : 0,
        ]);
        return $this->settingsResponse($this->settingsRow());
    }

    public function completeMessengerBusinessLogin(array $params): array
    {
        $this->requireAdmin();
        $this->ensureTables();
        $code = trim((string) ($params['code'] ?? ''));
        if ($code === '' || strlen($code) > 4096) throw new RuntimeException('Meta did not return a valid login code. Try connecting again.');
        $shared = $this->centralSharedSetting('metaMessaging') ?? [];
        $channel = strtolower(trim((string) ($params['channel'] ?? 'messenger')));
        if (!in_array($channel, ['messenger', 'instagram'], true)) $channel = 'messenger';
        $graphVersion = $this->normalizeGraphVersion($shared['graphVersion'] ?? self::DEFAULT_GRAPH_VERSION);
        $platformUrl = rtrim(trim((string) $this->config->get('APP_FRONTEND_URL', '')), '/');
        $redirectUri = $platformUrl . '/';
        if (filter_var($platformUrl, FILTER_VALIDATE_URL) === false || strtolower((string) parse_url($platformUrl, PHP_URL_SCHEME)) !== 'https' || trim((string) parse_url($platformUrl, PHP_URL_HOST)) === '') {
            throw new RuntimeException('The platform address is not ready for Meta login. Ask an administrator to check the platform URL setting.');
        }
        if ($channel === 'instagram') {
            $appId = trim((string) ($shared['appId'] ?? $shared['messengerAppId'] ?? ''));
            $appSecret = trim((string) ($shared['appSecret'] ?? $shared['messengerAppSecret'] ?? ''));
            $configId = trim((string) ($shared['instagramConfigId'] ?? ''));
            if ($appId === '' || $appSecret === '' || $configId === '') {
                throw new RuntimeException('Instagram Unified Login is not configured. Ask the platform administrator to add the shared Meta app credentials and Instagram Unified Login configuration ID.');
            }
            return $this->completeInstagramUnifiedLogin($code, $appId, $appSecret, $configId, $graphVersion, $redirectUri);
        }
        $appId = trim((string) ($shared['appId'] ?? $shared['messengerAppId'] ?? ''));
        $appSecret = trim((string) ($shared['appSecret'] ?? $shared['messengerAppSecret'] ?? ''));
        $configId = trim((string) ($shared['messengerConfigId'] ?? ''));
        if ($appId === '' || $appSecret === '' || $configId === '') {
            throw new RuntimeException('Messenger Login for Business is not configured by the platform administrator yet.');
        }
        try {
            $tokenResponse = $this->graphRequestWithToken('GET', '/oauth/access_token', null, null, $graphVersion, [
                'client_id' => $appId, 'client_secret' => $appSecret, 'code' => $code, 'redirect_uri' => $redirectUri,
            ]);
        } catch (\Throwable $exception) {
            error_log('[Messenger connect] Meta login confirmation failed: ' . $exception->getMessage());
            if (preg_match('/redirect_uri|verification code|36008/i', $exception->getMessage()) === 1) {
                try {
                    $tokenResponse = $this->graphRequestWithToken('GET', '/oauth/access_token', null, null, $graphVersion, [
                        'client_id' => $appId, 'client_secret' => $appSecret, 'code' => $code,
                    ]);
                } catch (\Throwable $fallbackException) {
                    error_log('[Messenger connect] Meta login confirmation without redirect address failed: ' . $fallbackException->getMessage());
                    throw new RuntimeException('Meta could not confirm this login. Check that ' . $redirectUri . ' is saved under Valid OAuth Redirect URIs in the Meta app, then try again.');
                }
            } else {
                throw new RuntimeException('Meta could not confirm this login. Please check the Messenger app setup and try connecting again.');
            }
        }
        $userToken = trim((string) ($tokenResponse['access_token'] ?? ''));
        if ($userToken === '') throw new RuntimeException('Meta could not exchange the Messenger login code. Try connecting again.');
        try {
            $pages = $this->graphRequestWithToken('GET', '/me/accounts', null, $userToken, $graphVersion, [
                'fields' => 'id,name,access_token,instagram_business_account{id,username}',
                'limit' => 100,
            ]);
        } catch (\Throwable $exception) {
            error_log('[Messenger connect] Meta Page sharing failed: ' . $exception->getMessage());
            try {
                $pages = $this->graphRequestWithToken('GET', '/me/accounts', null, $userToken, $graphVersion, ['fields' => 'id,name,access_token', 'limit' => 100]);
            } catch (\Throwable $fallbackException) {
                error_log('[Messenger connect] Meta Page sharing failed: ' . $fallbackException->getMessage());
                throw new RuntimeException('Meta could not share a Facebook Page. Reconnect and allow access to the Page and its messages.');
            }
        }
        $items = array_values(array_filter($pages['data'] ?? [], static fn($page) => is_array($page) && trim((string) ($page['id'] ?? '')) !== '' && trim((string) ($page['access_token'] ?? '')) !== ''));
        if ($items === []) {
            throw new RuntimeException('Meta did not return a Facebook Page with Messenger access. Check the Login for Business asset configuration and permissions.');
        }
        $previous = $this->settingsRow() ?? [];
        $connectionWarnings = [];
        $firstPageSubscription = ['subscribed' => false, 'fields' => []];
        foreach ($items as $index => $page) {
            $pageId = trim((string) $page['id']);
            $pageSettings = $this->settingsWithEnvironment(array_merge($previous, [
                'page_access_token' => (string) $page['access_token'],
                'page_id' => $pageId,
                'page_name' => trim((string) ($page['name'] ?? '')),
                'graph_version' => $graphVersion,
            ]));
            $subscription = ['subscribed' => false, 'fields' => []];
            $this->saveMetaChannelAccount([
                'channel' => 'messenger',
                'external_account_id' => $pageId,
                'access_token' => (string) $page['access_token'],
                'display_name' => trim((string) ($page['name'] ?? '')),
                'graph_version' => $graphVersion,
                'connection_status' => 'connected',
                'active' => true,
            ]);
            try {
                $this->graphRequest('POST', '/' . rawurlencode($pageId) . '/subscribed_apps', null, $pageSettings, ['subscribed_fields' => implode(',', self::SUBSCRIBED_FIELDS)]);
                $subscription = $this->subscriptionState($pageSettings);
                if (!$subscription['subscribed']) $connectionWarnings[] = ($page['name'] ?? 'A Page') . ' is connected, but Meta has not confirmed message delivery. Retry message setup from Settings.';
            } catch (\Throwable $exception) {
                error_log('[Messenger connect] Page message delivery setup failed: ' . $exception->getMessage());
                $connectionWarnings[] = ($page['name'] ?? 'A Page') . ' is connected, but message delivery could not be enabled. Retry message setup from Settings.';
            }
            $this->saveMetaChannelAccount([
                'channel' => 'messenger',
                'external_account_id' => $pageId,
                'access_token' => (string) $page['access_token'],
                'display_name' => trim((string) ($page['name'] ?? '')),
                'graph_version' => $graphVersion,
                'subscribed' => $subscription['subscribed'],
                'subscription_fields' => $this->jsonEncode($subscription['fields']),
                'connection_status' => 'connected',
                'active' => true,
            ]);
            $this->registerCentralMetaAsset('messenger', $pageId, true);
            if ($index === 0) $firstPageSubscription = $subscription;
        }

        $page = $items[0];
        $this->upsertSettings([
            'page_access_token' => (string) $page['access_token'],
            'page_id' => (string) $page['id'],
            'graph_version' => $graphVersion,
            'page_name' => trim((string) ($page['name'] ?? '')),
        ]);
        $this->database->execute('UPDATE messenger_settings SET subscribed = :subscribed, subscribed_fields = :fields, updated_at = :updated WHERE id = :id', [
            ':subscribed' => $firstPageSubscription['subscribed'] ? 1 : 0,
            ':fields' => $this->jsonEncode($firstPageSubscription['fields']),
            ':updated' => $this->database->nowUtc(), ':id' => self::SETTINGS_ID,
        ]);
        return $this->settingsResponse($this->settingsRow()) + [
            'connectionWarning' => $connectionWarnings !== [] ? implode(' ', array_unique($connectionWarnings)) : null,
        ];
    }

    private function completeInstagramUnifiedLogin(string $code, string $appId, string $appSecret, string $configId, string $graphVersion, string $redirectUri): array
    {
        try {
            $tokenResponse = $this->graphRequestWithToken('GET', '/oauth/access_token', null, null, $graphVersion, [
                'client_id' => $appId,
                'client_secret' => $appSecret,
                'code' => $code,
                'redirect_uri' => $redirectUri,
            ]);
        } catch (\Throwable $exception) {
            error_log('[Instagram connect] Unified Login code exchange failed: ' . $exception->getMessage());
            throw new RuntimeException('Meta could not finish the Instagram connection. Check the Unified Login configuration and try connecting again.');
        }

        $instagramToken = trim((string) ($tokenResponse['access_token'] ?? ''));
        if ($instagramToken === '') throw new RuntimeException('Meta did not return an Instagram access token. Try connecting the account again.');

        try {
            $businessResponse = $this->graphRequestWithToken('GET', '/me', null, $instagramToken, $graphVersion, [
                'fields' => 'client_business_id',
            ]);
            $accountsResponse = $this->graphRequestWithToken('GET', '/me/assigned_instagram_accounts', null, $instagramToken, $graphVersion, [
                'fields' => 'id,username',
                'limit' => 100,
            ]);
        } catch (\Throwable $exception) {
            error_log('[Instagram connect] Unified Login assets could not be read: ' . $exception->getMessage());
            throw new RuntimeException('Instagram authorized MamePilot, but Meta did not share the selected business or Instagram account. Check the configuration permissions and reconnect.');
        }

        $businessData = is_array($businessResponse['data'][0] ?? null) ? $businessResponse['data'][0] : $businessResponse;
        $businessId = trim((string) ($businessData['client_business_id'] ?? ''));
        if ($businessId === '') {
            throw new RuntimeException('Meta did not identify the business portfolio for this Instagram connection. Reconnect and choose the portfolio that owns the account.');
        }

        $accounts = array_values(array_filter(
            (array) ($accountsResponse['data'] ?? []),
            static fn($account): bool => is_array($account) && trim((string) ($account['id'] ?? '')) !== ''
        ));
        if ($accounts === []) {
            throw new RuntimeException('Meta did not share an Instagram professional account. Reconnect and select a Business or Creator account owned by the chosen business portfolio.');
        }
        $expiresIn = max(0, (int) ($tokenResponse['expires_in'] ?? 0));
        $expiresAt = $expiresIn > 0 ? gmdate('Y-m-d H:i:s', time() + $expiresIn) : null;
        $previous = $this->settingsRow() ?? [];
        $warnings = [];
        $firstSubscribed = false;
        foreach ($accounts as $index => $account) {
            $instagramAccountId = trim((string) $account['id']);
            $accountSettings = $this->settingsWithEnvironment(array_merge($previous, [
                'instagram_access_token' => $instagramToken,
                'instagram_business_account_id' => $instagramAccountId,
                'instagram_client_business_id' => $businessId,
                'instagram_config_id' => $configId,
                'instagram_username' => $this->stringOrNull($account['username'] ?? null),
                'instagram_auth_type' => 'unified_login',
                'instagram_token_expires_at' => $expiresAt,
                'graph_version' => $graphVersion,
            ]));
            $this->saveMetaChannelAccount([
                'channel' => 'instagram',
                'external_account_id' => $instagramAccountId,
                'business_account_id' => $businessId,
                'access_token' => $instagramToken,
                'display_name' => $this->stringOrNull($account['username'] ?? null) ?: 'Instagram account',
                'username' => $this->stringOrNull($account['username'] ?? null),
                'auth_type' => 'unified_login',
                'token_expires_at' => $expiresAt,
                'config_id' => $configId,
                'graph_version' => $graphVersion,
                'connection_status' => 'connected',
                'active' => true,
            ]);
            $subscribed = false;
            try {
                $this->graphRequest('POST', '/' . rawurlencode($instagramAccountId) . '/subscribed_apps', null, $accountSettings, [
                    'subscribed_fields' => implode(',', self::INSTAGRAM_SUBSCRIBED_FIELDS),
                ]);
                $subscribed = true;
            } catch (\Throwable $exception) {
                error_log('[Instagram connect] Unified Login webhook subscription failed: ' . $exception->getMessage());
                $warnings[] = '@' . (string) ($account['username'] ?? $instagramAccountId) . ' is connected, but message delivery could not be enabled. Check the Instagram webhook setup and retry message delivery.';
            }
            $this->saveMetaChannelAccount([
                'channel' => 'instagram',
                'external_account_id' => $instagramAccountId,
                'business_account_id' => $businessId,
                'access_token' => $instagramToken,
                'display_name' => $this->stringOrNull($account['username'] ?? null) ?: 'Instagram account',
                'username' => $this->stringOrNull($account['username'] ?? null),
                'auth_type' => 'unified_login',
                'token_expires_at' => $expiresAt,
                'config_id' => $configId,
                'graph_version' => $graphVersion,
                'subscribed' => $subscribed,
                'connection_status' => 'connected',
                'active' => true,
            ]);
            $this->registerCentralMetaAsset('instagram', $instagramAccountId, true);
            if ($index === 0) $firstSubscribed = $subscribed;
        }

        $account = $accounts[0];
        $instagramAccountId = trim((string) $account['id']);
        $this->upsertSettings([
            'instagram_access_token' => $instagramToken,
            'instagram_business_account_id' => $instagramAccountId,
            'instagram_client_business_id' => $businessId,
            'instagram_config_id' => $configId,
            'instagram_username' => $this->stringOrNull($account['username'] ?? null),
            'instagram_auth_type' => 'unified_login',
            'instagram_token_expires_at' => $expiresAt,
            'instagram_subscribed' => 0,
            'graph_version' => $graphVersion,
        ]);

        $this->database->execute(
            'UPDATE messenger_settings SET instagram_subscribed = :subscribed, updated_at = :updated WHERE id = :id',
            [':subscribed' => $firstSubscribed ? 1 : 0, ':updated' => $this->database->nowUtc(), ':id' => self::SETTINGS_ID]
        );
        return $this->settingsResponse($this->settingsRow()) + [
            'instagramWarning' => $warnings !== [] ? implode(' ', array_unique($warnings)) : null,
        ];
    }

    private function completeInstagramBusinessLogin(string $code, string $appId, string $appSecret, string $graphVersion, string $redirectUri): array
    {
        try {
            $shortTokenResponse = $this->instagramHttpRequest('POST', 'https://api.instagram.com/oauth/access_token', [
                'client_id' => $appId,
                'client_secret' => $appSecret,
                'grant_type' => 'authorization_code',
                'redirect_uri' => $redirectUri,
                'code' => $code,
            ]);
        } catch (\Throwable $exception) {
            error_log('[Instagram connect] Authorization code exchange failed: ' . $exception->getMessage());
            throw new RuntimeException('Instagram could not complete authorization. Check the Instagram app credentials and confirm that ' . $redirectUri . ' is saved as an Instagram OAuth redirect URI, then try again.');
        }

        $shortTokenData = is_array($shortTokenResponse['data'][0] ?? null)
            ? $shortTokenResponse['data'][0]
            : $shortTokenResponse;
        $shortToken = trim((string) ($shortTokenData['access_token'] ?? ''));
        if ($shortToken === '') throw new RuntimeException('Instagram did not return an access token. Reconnect the Instagram account and try again.');

        try {
            $longTokenResponse = $this->instagramHttpRequest('GET', 'https://graph.instagram.com/access_token', [
                'grant_type' => 'ig_exchange_token',
                'client_secret' => $appSecret,
                'access_token' => $shortToken,
            ]);
        } catch (\Throwable $exception) {
            error_log('[Instagram connect] Long-lived token exchange failed: ' . $exception->getMessage());
            throw new RuntimeException('Instagram authorized the account, but MamePilot could not finish securing its connection. Confirm the Instagram app secret and reconnect.');
        }

        $instagramToken = trim((string) ($longTokenResponse['access_token'] ?? ''));
        $expiresIn = max(0, (int) ($longTokenResponse['expires_in'] ?? 0));
        if ($instagramToken === '' || $expiresIn < 86400) {
            throw new RuntimeException('Instagram did not return a usable long-lived account token. Reconnect the Instagram account and try again.');
        }

        $profileSettings = $this->settingsForChannel([
            'instagram_access_token' => $instagramToken,
            'instagram_auth_type' => 'instagram_login',
            'instagram_token_expires_at' => gmdate('Y-m-d H:i:s', time() + $expiresIn),
            'graph_version' => $graphVersion,
        ], 'instagram');
        $profile = $this->graphRequest('GET', '/me', null, $profileSettings, ['fields' => 'user_id,username']);
        $profileData = is_array($profile['data'][0] ?? null) ? $profile['data'][0] : $profile;
        $instagramAccountId = trim((string) ($profileData['user_id'] ?? $profileData['id'] ?? ''));
        if ($instagramAccountId === '') {
            throw new RuntimeException('Instagram authorized the account but did not return its professional account ID. Confirm Instagram Business Login permissions and reconnect.');
        }

        $previous = $this->settingsRow() ?? [];
        $account = [
            'channel' => 'instagram',
            'external_account_id' => $instagramAccountId,
            'access_token' => $instagramToken,
            'display_name' => $this->stringOrNull($profileData['username'] ?? null) ?: 'Instagram account',
            'username' => $this->stringOrNull($profileData['username'] ?? null),
            'auth_type' => 'instagram_login',
            'token_expires_at' => gmdate('Y-m-d H:i:s', time() + $expiresIn),
            'graph_version' => $graphVersion,
            'connection_status' => 'connected',
            'active' => true,
        ];
        $this->saveMetaChannelAccount($account);
        $this->upsertSettings([
            'instagram_access_token' => $instagramToken,
            'instagram_business_account_id' => $instagramAccountId,
            'instagram_username' => $this->stringOrNull($profileData['username'] ?? null),
            'instagram_auth_type' => 'instagram_login',
            'instagram_token_expires_at' => gmdate('Y-m-d H:i:s', time() + $expiresIn),
            'instagram_subscribed' => 0,
            'graph_version' => $graphVersion,
        ]);

        $settings = $this->settingsForMetaAccount($this->metaChannelAccount('instagram', $instagramAccountId) ?? [], 'instagram');
        $warning = null;
        $subscribed = false;
        try {
            $this->graphRequest('POST', '/' . rawurlencode($instagramAccountId) . '/subscribed_apps', null, $settings, [
                'subscribed_fields' => implode(',', self::INSTAGRAM_SUBSCRIBED_FIELDS),
            ]);
            $subscribed = true;
        } catch (\Throwable $exception) {
            error_log('[Instagram connect] Message webhook subscription failed: ' . $exception->getMessage());
            $warning = 'The Instagram account is connected, but message delivery could not be enabled. Check Instagram message permissions and use Retry message setup.';
        }
        $account['subscribed'] = $subscribed;
        $this->saveMetaChannelAccount($account);
        $this->database->execute(
            'UPDATE messenger_settings SET instagram_subscribed = :subscribed, updated_at = :updated WHERE id = :id',
            [':subscribed' => $subscribed ? 1 : 0, ':updated' => $this->database->nowUtc(), ':id' => self::SETTINGS_ID]
        );
        $this->registerCentralMetaAsset('instagram', $instagramAccountId, true);
        return $this->settingsResponse($this->settingsRow()) + [
            'instagramWarning' => $warning,
        ];
    }

    private function instagramHttpRequest(string $method, string $url, array $parameters): array
    {
        if (!function_exists('curl_init')) throw new RuntimeException('PHP cURL is required for Instagram Business Login.');
        $method = strtoupper($method);
        if ($method === 'GET' && $parameters !== []) {
            $url .= (str_contains($url, '?') ? '&' : '?') . http_build_query($parameters, '', '&', PHP_QUERY_RFC3986);
        }
        $handle = curl_init($url);
        $options = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_TIMEOUT => 45,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => ['Accept: application/json'],
        ];
        if ($method === 'POST') {
            $options[CURLOPT_POSTFIELDS] = $parameters;
        }
        curl_setopt_array($handle, $options);
        $raw = curl_exec($handle);
        $error = curl_error($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_HTTP_CODE);
        curl_close($handle);
        if ($raw === false || $error !== '') throw new RuntimeException('Instagram API request failed: ' . $error);
        $decoded = json_decode((string) $raw, true);
        if ($status < 200 || $status >= 300 || !is_array($decoded) || isset($decoded['error']) || isset($decoded['error_message'])) {
            throw new RuntimeException($this->metaError($decoded, 'Instagram API request failed.') . ($status > 0 ? ' (HTTP ' . $status . ')' : ''));
        }
        return $decoded;
    }

    private function connectInstagramAccount(array $page, string $graphVersion): array
    {
        $instagramAccount = is_array($page['instagram_business_account'] ?? null) ? $page['instagram_business_account'] : [];
        $instagramAccountId = trim((string) ($instagramAccount['id'] ?? ''));
        if ($instagramAccountId === '') {
            throw new RuntimeException('Meta did not return an Instagram professional account for the selected Page. Link the Instagram account to a Facebook Page and allow Instagram message access, then try again.');
        }

        $previous = $this->settingsRow() ?? [];
        $account = [
            'channel' => 'instagram',
            'external_account_id' => $instagramAccountId,
            'business_account_id' => $page['id'] ?? null,
            'access_token' => (string) $page['access_token'],
            'display_name' => $this->stringOrNull($instagramAccount['username'] ?? null) ?: 'Instagram account',
            'username' => $this->stringOrNull($instagramAccount['username'] ?? null),
            'auth_type' => 'facebook',
            'graph_version' => $graphVersion,
            'connection_status' => 'connected',
            'active' => true,
        ];
        $this->saveMetaChannelAccount($account);
        $this->upsertSettings([
            'instagram_access_token' => (string) $page['access_token'],
            'instagram_business_account_id' => $instagramAccountId,
            'instagram_username' => $this->stringOrNull($instagramAccount['username'] ?? null),
            'instagram_auth_type' => 'facebook',
            'instagram_token_expires_at' => null,
            'instagram_subscribed' => 0,
            'graph_version' => $graphVersion,
        ]);
        $settings = $this->settingsForMetaAccount($this->metaChannelAccount('instagram', $instagramAccountId) ?? [], 'instagram');
        $warning = null;
        $subscribed = false;
        try {
            $this->graphRequest('POST', '/' . rawurlencode($instagramAccountId) . '/subscribed_apps', null, $settings, [
                'subscribed_fields' => implode(',', self::INSTAGRAM_SUBSCRIBED_FIELDS),
            ]);
            $subscribed = true;
        } catch (\Throwable $exception) {
            error_log('[Messenger connect] Instagram message delivery setup failed: ' . $exception->getMessage());
            $warning = 'The Instagram account is connected, but message delivery could not be enabled. Use Retry message setup after checking Meta permissions.';
        }
        $account['subscribed'] = $subscribed;
        $this->saveMetaChannelAccount($account);
        $this->database->execute(
            'UPDATE messenger_settings SET instagram_subscribed = :subscribed, updated_at = :updated WHERE id = :id',
            [':subscribed' => $subscribed ? 1 : 0, ':updated' => $this->database->nowUtc(), ':id' => self::SETTINGS_ID]
        );
        $this->registerCentralMetaAsset('instagram', $instagramAccountId, true);
        return $this->settingsResponse($this->settingsRow()) + [
            'instagramWarning' => $warning,
        ];
    }

    public function disconnectMessengerAccount(array $params = []): array
    {
        $this->requireAdmin();
        $this->ensureTables();
        $previous = $this->settingsRow() ?? [];
        $channel = strtolower(trim((string) ($params['channel'] ?? 'messenger')));
        if (!in_array($channel, ['messenger', 'instagram'], true)) $channel = 'messenger';
        $legacyId = trim((string) ($channel === 'instagram'
            ? ($previous['instagram_business_account_id'] ?? '')
            : ($previous['page_id'] ?? '')));
        $accountId = trim((string) ($params['accountId'] ?? $legacyId));
        if ($accountId !== '') {
            $account = $this->metaChannelAccount($channel, $accountId, false);
            if ($account !== null) {
                $this->database->execute(
                    'UPDATE meta_channel_accounts SET active = 0, access_token = NULL, connection_status = :status, updated_at = :updated
                     WHERE channel = :channel AND external_account_id = :external_id',
                    [':status' => 'disconnected', ':updated' => $this->database->nowUtc(), ':channel' => $channel, ':external_id' => $accountId]
                );
            }
            $this->registerCentralMetaAsset($channel, $accountId, false);
        }
        $this->syncLegacyMetaAccount($channel);
        return $this->settingsResponse($this->settingsRow());
    }

    private function syncLegacyMetaAccount(string $channel): void
    {
        $account = $this->database->fetchOne(
            'SELECT * FROM meta_channel_accounts WHERE channel = :channel AND active = 1
             ORDER BY updated_at DESC, external_account_id ASC LIMIT 1',
            [':channel' => $channel]
        );
        if ($channel === 'instagram') {
            $this->upsertSettings([
                'instagram_access_token' => $account['access_token'] ?? null,
                'instagram_business_account_id' => $account['external_account_id'] ?? null,
                'instagram_client_business_id' => $account['business_account_id'] ?? null,
                'instagram_config_id' => $account['config_id'] ?? null,
                'instagram_username' => $account['username'] ?? null,
                'instagram_auth_type' => $account['auth_type'] ?? null,
                'instagram_token_expires_at' => $account['token_expires_at'] ?? null,
                'instagram_subscribed' => !empty($account['subscribed']) ? 1 : 0,
            ]);
            return;
        }
        $this->upsertSettings([
            'page_access_token' => $account['access_token'] ?? null,
            'page_id' => $account['external_account_id'] ?? null,
            'page_name' => $account['display_name'] ?? null,
            'page_username' => $account['username'] ?? null,
            'page_picture_url' => $account['picture_url'] ?? null,
            'subscribed' => !empty($account['subscribed']) ? 1 : 0,
            'subscribed_fields' => $account['subscription_fields'] ?? null,
        ]);
    }

    public function fetchMessengerPushSettings(array $params = []): array
    {
        $user = $this->currentUser();
        return (new ChatPushService($this->database, $this->config))->settingsForDevice(
            (string) $user['id'], 'messenger', trim((string) ($params['endpoint'] ?? ''))
        );
    }

    public function updateMessengerPushPreference(array $params): array
    {
        $user = $this->currentUser();
        $subscription = is_array($params['subscription'] ?? null) ? $params['subscription'] : [];
        return (new ChatPushService($this->database, $this->config))->updateDevicePreference(
            (string) $user['id'], 'messenger', $subscription, !empty($params['enabled'])
        );
    }

    public function testMessengerConnection(array $params = []): array
    {
        $this->requireAdmin();
        $this->ensureTables();
        $settings = $this->requireConfiguredSettings();
        $pageId = (string) $settings['page_id'];
        $page = $this->graphRequest('GET', '/' . rawurlencode($pageId), null, $settings, [
            'fields' => 'id,name,username,picture.type(large)',
        ]);
        $subscription = ['subscribed' => false, 'fields' => []];
        $warning = null;
        try {
            $subscription = $this->subscriptionState($settings);
        } catch (\Throwable $exception) {
            $warning = trim((string) preg_replace('/\s+/', ' ', $exception->getMessage()));
            if ($warning === '') $warning = 'Meta could not verify the page subscription.';
        }
        $picture = (string) ($page['picture']['data']['url'] ?? '');
        $this->database->execute(
            'UPDATE messenger_settings
             SET page_name = :name, page_username = :username, page_picture_url = :picture,
                 subscribed = :subscribed, subscribed_fields = :fields, updated_at = :updated
             WHERE id = :id',
            [
                ':name' => $this->stringOrNull($page['name'] ?? null),
                ':username' => $this->stringOrNull($page['username'] ?? null),
                ':picture' => $this->stringOrNull($picture),
                ':subscribed' => $subscription['subscribed'] ? 1 : 0,
                ':fields' => $this->jsonEncode($subscription['fields']),
                ':updated' => $this->database->nowUtc(),
                ':id' => self::SETTINGS_ID,
            ]
        );
        return [
            'ok' => true,
            'pageId' => (string) ($page['id'] ?? $pageId),
            'pageName' => (string) ($page['name'] ?? ''),
            'pageUsername' => (string) ($page['username'] ?? ''),
            'pagePictureUrl' => $picture,
            'subscribed' => $subscription['subscribed'],
            'subscribedFields' => $subscription['fields'],
            'warning' => $warning,
        ];
    }

    public function subscribeMessengerPage(array $params = []): array
    {
        $this->requireAdmin();
        $this->ensureTables();
        $channel = strtolower(trim((string) ($params['channel'] ?? 'messenger')));
        if ($channel === 'instagram') {
            $defaultId = trim((string) (($this->settingsRow() ?? [])['instagram_business_account_id'] ?? ''));
            $instagramAccountId = trim((string) ($params['accountId'] ?? $defaultId));
            $account = $instagramAccountId !== '' ? $this->metaChannelAccount('instagram', $instagramAccountId) : null;
            $settings = $account !== null
                ? $this->settingsForMetaAccount($account, 'instagram')
                : $this->requireConfiguredInstagramSettings(true);
            $this->graphRequest('POST', '/' . rawurlencode($instagramAccountId) . '/subscribed_apps', null, $settings, [
                'subscribed_fields' => implode(',', self::INSTAGRAM_SUBSCRIBED_FIELDS),
            ]);
            if ($account !== null) {
                $account['subscribed'] = 1;
                $account['connection_status'] = 'connected';
                $this->saveMetaChannelAccount($account);
            }
            if ($instagramAccountId === $defaultId) {
                $this->database->execute(
                    'UPDATE messenger_settings SET instagram_subscribed = 1, updated_at = :updated WHERE id = :id',
                    [':updated' => $this->database->nowUtc(), ':id' => self::SETTINGS_ID]
                );
            }
            $this->registerCentralMetaAsset('instagram', $instagramAccountId, true);
            return ['ok' => true, 'subscribed' => false, 'subscribedFields' => [], 'instagramSubscribed' => true];
        }
        $defaultId = trim((string) (($this->settingsRow() ?? [])['page_id'] ?? ''));
        $pageId = trim((string) ($params['accountId'] ?? $defaultId));
        $account = $pageId !== '' ? $this->metaChannelAccount('messenger', $pageId) : null;
        $settings = $account !== null
            ? $this->settingsForMetaAccount($account, 'messenger')
            : $this->requireConfiguredSettings(true);
        $this->graphRequest('POST', '/' . rawurlencode($pageId) . '/subscribed_apps', null, $settings, [
            'subscribed_fields' => implode(',', self::SUBSCRIBED_FIELDS),
        ]);
        $subscription = $this->subscriptionState($settings);
        if ($account !== null) {
            $account['subscribed'] = $subscription['subscribed'] ? 1 : 0;
            $account['subscription_fields'] = $this->jsonEncode($subscription['fields']);
            $this->saveMetaChannelAccount($account);
        }
        if ($pageId === $defaultId) {
            $this->database->execute(
                'UPDATE messenger_settings SET subscribed = :subscribed, subscribed_fields = :fields, updated_at = :updated WHERE id = :id',
                [
                    ':subscribed' => $subscription['subscribed'] ? 1 : 0,
                    ':fields' => $this->jsonEncode($subscription['fields']),
                    ':updated' => $this->database->nowUtc(),
                    ':id' => self::SETTINGS_ID,
                ]
            );
        }
        $this->registerCentralMetaAsset('messenger', $pageId, true);
        return [
            'ok' => true,
            'subscribed' => $subscription['subscribed'],
            'subscribedFields' => $subscription['fields'],
            'instagramSubscribed' => false,
        ];
    }

    public function fetchMessengerProfile(array $params = []): array
    {
        $this->requireAdmin();
        $this->ensureTables();
        $row = $this->settingsRow() ?? [];
        return $this->profileResponse($row);
    }

    public function updateMessengerProfile(array $params): array
    {
        $this->requireAdmin();
        $this->ensureTables();
        $settings = $this->requireConfiguredSettings();
        $greeting = trim((string) ($params['greeting'] ?? ''));
        if (mb_strlen($greeting) > 160) {
            throw new RuntimeException('The Messenger greeting can be up to 160 characters.');
        }
        $iceBreakers = [];
        foreach ((array) ($params['iceBreakers'] ?? []) as $question) {
            $question = trim((string) $question);
            if ($question === '') continue;
            if (mb_strlen($question) > 80) throw new RuntimeException('Each conversation starter can be up to 80 characters.');
            $iceBreakers[] = $question;
            if (count($iceBreakers) === 4) break;
        }
        $getStarted = !empty($params['getStartedEnabled']);
        $profile = [];
        if ($greeting !== '') {
            $profile['greeting'] = [['locale' => 'default', 'text' => $greeting]];
        }
        if ($getStarted) {
            $profile['get_started'] = ['payload' => 'MAMEPILOT_GET_STARTED'];
        }
        if ($iceBreakers !== []) {
            $profile['ice_breakers'] = array_map(static fn(string $question, int $index): array => [
                'question' => $question,
                'payload' => 'MAMEPILOT_ICE_BREAKER_' . ($index + 1),
            ], $iceBreakers, array_keys($iceBreakers));
        }
        if ($profile !== []) {
            $this->graphRequest('POST', '/' . rawurlencode((string) $settings['page_id']) . '/messenger_profile', $profile, $settings);
        }
        $deleteFields = [];
        if ($greeting === '') $deleteFields[] = 'greeting';
        if (!$getStarted) $deleteFields[] = 'get_started';
        if ($iceBreakers === []) $deleteFields[] = 'ice_breakers';
        if ($deleteFields !== []) {
            $this->graphRequest('DELETE', '/' . rawurlencode((string) $settings['page_id']) . '/messenger_profile', ['fields' => $deleteFields], $settings);
        }
        $this->database->execute(
            'UPDATE messenger_settings SET greeting = :greeting, get_started_enabled = :started, ice_breakers_json = :ice, updated_at = :updated WHERE id = :id',
            [
                ':greeting' => $this->stringOrNull($greeting),
                ':started' => $getStarted ? 1 : 0,
                ':ice' => $this->jsonEncode($iceBreakers),
                ':updated' => $this->database->nowUtc(),
                ':id' => self::SETTINGS_ID,
            ]
        );
        return $this->profileResponse($this->settingsRow() ?? []);
    }

    public function fetchMessengerContacts(array $params = []): array
    {
        $this->currentUser();
        $this->ensureTables();
        $page = max(1, (int) ($params['page'] ?? 1));
        $pageSize = min(100, max(10, (int) ($params['pageSize'] ?? 50)));
        $search = trim((string) ($params['search'] ?? ''));
        $filter = trim((string) ($params['filter'] ?? 'all'));
        $channel = trim((string) ($params['channel'] ?? 'messenger'));
        if (!in_array($channel, ['all', 'messenger', 'instagram'], true)) $channel = 'messenger';
        $where = [];
        $bindings = [];
        if ($channel !== 'all') {
            $where[] = 'messenger_contacts.channel = :channel';
            $bindings[':channel'] = $channel;
        }
        if ($search !== '') {
            $where[] = '(name LIKE :name OR username LIKE :username OR first_name LIKE :first OR last_name LIKE :last OR psid LIKE :psid OR last_message_preview LIKE :preview)';
            foreach ([':name', ':username', ':first', ':last', ':psid', ':preview'] as $key) $bindings[$key] = '%' . $search . '%';
        }
        if ($filter === 'unread') $where[] = "EXISTS (SELECT 1 FROM messenger_messages WHERE messenger_messages.contact_id = messenger_contacts.id AND messenger_messages.direction = 'inbound' AND messenger_messages.status <> 'read')";
        if ($filter === 'handoff') $where[] = "EXISTS (SELECT 1 FROM ch_customers ch_customer JOIN ch_conversations ch_conversation ON ch_conversation.customer_id = ch_customer.id AND ch_conversation.channel = 'messenger' WHERE ch_customer.external_id = CONCAT('fb_', messenger_contacts.psid) AND (ch_conversation.handoff = 1 OR ch_conversation.status = 'needs_human' OR ch_conversation.ai_status = 'human_controlled'))";
        $whereSql = $where === [] ? '' : 'WHERE ' . implode(' AND ', $where);
        $count = $this->database->fetchOne('SELECT COUNT(*) AS total FROM messenger_contacts ' . $whereSql, $bindings);
        $offset = ($page - 1) * $pageSize;
        $rows = $this->database->fetchAll(
                        "SELECT messenger_contacts.*, COALESCE(unread_counts.actual_unread_count, 0) AS actual_unread_count
                         FROM messenger_contacts
                         LEFT JOIN (
                             SELECT contact_id, COUNT(*) AS actual_unread_count
                             FROM messenger_messages
                             WHERE direction = 'inbound' AND status <> 'read'
                             GROUP BY contact_id
                         ) AS unread_counts ON unread_counts.contact_id = messenger_contacts.id " . $whereSql . ' ORDER BY last_message_at DESC, updated_at DESC, id DESC LIMIT ' . $pageSize . ' OFFSET ' . $offset,
            $bindings
        );
        $settings = $this->settingsRow();
        return [
            'data' => array_map(function (array $row) use ($settings): array {
                $row['unread_count'] = $row['actual_unread_count'] ?? $row['unread_count'] ?? 0;
                return $this->mapContact($row, $settings);
            }, $rows),
            'count' => (int) ($count['total'] ?? 0),
            'configured' => $this->isConfigured($settings),
            'instagramLinked' => $this->isInstagramConfigured($settings),
        ];
    }

    public function refreshMessengerContactProfile(array $params): array
    {
        $this->currentUser();
        $this->ensureTables();
        $contactId = trim((string) ($params['contactId'] ?? ''));
        if ($contactId === '') throw new RuntimeException('Choose a Messenger conversation.');
        $contact = $this->database->fetchOne('SELECT * FROM messenger_contacts WHERE id = :id LIMIT 1', [':id' => $contactId]);
        if ($contact === null) throw new RuntimeException('Messenger conversation not found.');
        $settings = $this->settingsRow();
        if ($settings !== null) $settings = $this->settingsForChannel($this->settingsWithEnvironment($settings), (string) ($contact['channel'] ?? 'messenger'));
        $refreshed = $this->findOrCreateContact(
            (string) $contact['psid'],
            $settings,
            true,
            (string) ($contact['channel'] ?? 'messenger')
        );
        return $this->mapContact($refreshed, $settings);
    }

    public function fetchMessengerMessages(array $params): array
    {
        $this->currentUser();
        $this->ensureTables();
        $contactId = trim((string) ($params['contactId'] ?? ''));
        $contact = $this->database->fetchOne('SELECT * FROM messenger_contacts WHERE id = :id LIMIT 1', [':id' => $contactId]);
        if ($contact === null) throw new RuntimeException('Messenger conversation not found.');
        $messageIds = $params['messageIds'] ?? [];
        if (!is_array($messageIds)) throw new RuntimeException('Message references must be a list.');
        if (count($messageIds) > 100) throw new RuntimeException('A message reference lookup is limited to 100 messages.');
        $messageIds = array_values(array_unique(array_map(static function ($messageId): string {
            if (!is_string($messageId) || trim($messageId) === '' || strlen(trim($messageId)) > 255) {
                throw new RuntimeException('A message reference is invalid.');
            }
            return trim($messageId);
        }, $messageIds)));
        if ($messageIds !== []) {
            $bindings = [':contact' => $contactId];
            $placeholders = [];
            foreach ($messageIds as $index => $messageId) {
                $placeholder = ':message_id_' . $index;
                $placeholders[] = $placeholder;
                $bindings[$placeholder] = $messageId;
            }
            $rows = $this->database->fetchAll(
                'SELECT m.*, u.name AS created_by_name FROM messenger_messages m LEFT JOIN users u ON u.id = m.created_by
                 WHERE m.contact_id = :contact AND m.mid IN (' . implode(', ', $placeholders) . ')
                 ORDER BY m.message_at ASC, m.id ASC',
                $bindings
            );
            $settings = $this->settingsRow();
            if ($settings !== null) $settings = $this->settingsForChannel($this->settingsWithEnvironment($settings), (string) ($contact['channel'] ?? 'messenger'));
            foreach ($rows as &$row) {
                $row = $this->resolveMissingAudioAttachment($row, $settings);
                $row = $this->resolveMissingImageAttachment($row, $settings);
            }
            unset($row);
            return [
                'contact' => $this->mapContact($contact, $settings),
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
                'SELECT m.*, u.name AS created_by_name FROM messenger_messages m LEFT JOIN users u ON u.id = m.created_by
                 WHERE m.contact_id = :contact
                   AND (m.updated_at > :updated_after_gt OR (m.updated_at = :updated_after_eq AND m.id > :updated_after_id))
                 ORDER BY m.updated_at ASC, m.id ASC
                 LIMIT ' . $limit,
                [
                    ':contact' => $contactId,
                    ':updated_after_gt' => $updatedAfter,
                    ':updated_after_eq' => $updatedAfter,
                    ':updated_after_id' => $updatedAfterId,
                ]
            );
        } else {
            $bindings = [':contact' => $contactId];
            $beforeSql = '';
            if ($beforeMessageAt !== '') {
                $beforeMessageAt = $this->normalizeDateTimeInput($beforeMessageAt);
                $beforeSql = ' AND (m.message_at < :before_at_lt OR (m.message_at = :before_at_eq AND m.id < :before_id))';
                $bindings[':before_at_lt'] = $beforeMessageAt;
                $bindings[':before_at_eq'] = $beforeMessageAt;
                $bindings[':before_id'] = $beforeId;
            }
            $rows = $this->database->fetchAll(
                'SELECT m.*, u.name AS created_by_name FROM messenger_messages m LEFT JOIN users u ON u.id = m.created_by WHERE m.contact_id = :contact' . $beforeSql . ' ORDER BY m.message_at DESC, m.id DESC LIMIT ' . ($limit + 1),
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
        $settings = $this->settingsRow();
        if ($settings !== null) $settings = $this->settingsForChannel($this->settingsWithEnvironment($settings), (string) ($contact['channel'] ?? 'messenger'));
        foreach ($rows as &$row) {
            $row = $this->resolveMissingAudioAttachment($row, $settings);
            $row = $this->resolveMissingImageAttachment($row, $settings);
        }
        unset($row);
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
            'contact' => $this->mapContact($contact, $settings),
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

    public function markMessengerConversationRead(array $params): array
    {
        $this->currentUser();
        $this->ensureTables();
        $contact = $this->resolveContact($params);
        try {
            if (($contact['channel'] ?? 'messenger') === 'messenger') $this->sendSenderAction($contact, 'mark_seen');
        } catch (\Throwable $exception) {
            error_log('[MessengerApi] Could not send mark-seen action: ' . $exception->getMessage());
            // Local read state is still valuable if Meta no longer accepts an old action.
        }
        $now = $this->database->nowUtc();
        $this->database->execute("UPDATE messenger_messages SET status = 'read', updated_at = :updated WHERE contact_id = :contact AND direction = 'inbound' AND status <> 'read'", [':updated' => $now, ':contact' => $contact['id']]);
        $this->database->execute('UPDATE messenger_contacts SET unread_count = 0, updated_at = :updated WHERE id = :id', [':updated' => $now, ':id' => $contact['id']]);
        return ['ok' => true, 'contactId' => (string) $contact['id']];
    }

    public function sendMessengerSenderAction(array $params): array
    {
        $this->currentUser();
        $this->ensureTables();
        $contact = $this->resolveContact($params);
        $action = trim((string) ($params['senderAction'] ?? ''));
        if (!in_array($action, ['typing_on', 'typing_off', 'mark_seen'], true)) {
            throw new RuntimeException('Unsupported Messenger action.');
        }
        if (($contact['channel'] ?? 'messenger') !== 'messenger') throw new RuntimeException('Typing indicators are not available for Instagram conversations.');
        $this->sendSenderAction($contact, $action);
        return ['ok' => true, 'contactId' => (string) $contact['id'], 'senderAction' => $action];
    }

    public function sendMessengerMessage(array $params): array
    {
        $user = $this->currentUser();
        $this->ensureTables();
        $contact = $this->resolveContact($params);
        $text = trim((string) ($params['text'] ?? ''));
        if ($text === '') throw new RuntimeException('Message text cannot be empty.');
        if (mb_strlen($text) > 2000) throw new RuntimeException('Messenger messages can be up to 2,000 characters.');
        $replyToMid = $this->validReplyMid($contact, $params['replyToMid'] ?? null);
        $response = $this->sendMessagePayload($contact, ['text' => $text], $replyToMid);
        $mid = (string) (($response['message_id'] ?? '') ?: $this->uuid4());
        return $this->mapMessage($this->storeOutboundMessage($contact, $mid, 'text', $text, null, null, null, 'sent', $user['id'] ?? null, $replyToMid));
    }

    public function sendMessengerMediaMessage(array $params): array
    {
        $user = $this->currentUser();
        $this->ensureTables();
        $contact = $this->resolveContact($params);
        $dataUrl = trim((string) ($params['dataUrl'] ?? ''));
        $fileName = trim((string) ($params['fileName'] ?? 'attachment')) ?: 'attachment';
        $requestedMime = strtolower(trim((string) ($params['mimeType'] ?? 'application/octet-stream')));
        $requestedMime = trim(explode(';', $requestedMime, 2)[0]);
        $asDocument = filter_var($params['asDocument'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $decoded = $this->decodeDataUrl($dataUrl);
        if ($decoded === null) throw new RuntimeException('The selected Messenger file could not be read.');
        [$decodedMime, $bytes] = $decoded;
        $mime = $requestedMime === '' || $requestedMime === 'application/octet-stream' ? $decodedMime : $requestedMime;
        if (strlen($bytes) > self::MAX_MEDIA_BYTES) throw new RuntimeException('Messenger attachments in this inbox are limited to 25 MB.');
        $uploadMime = $mime;
        $type = $asDocument ? 'file' : $this->mediaMessageType($mime);
        $channel = (string) ($contact['channel'] ?? 'messenger');
        $settings = $this->requireConfiguredSettingsForContact($contact);
        $attachmentId = null;
        $localUrl = '';
        if ($channel === 'instagram') {
            $localUrl = $this->saveUploadedFileFromDataUrl('data:' . $uploadMime . ';base64,' . base64_encode($bytes), 'instagram', $fileName, true);
            $attachmentUrl = $this->absolutePublicUploadUrl($localUrl);
            $payload = ['attachment' => ['type' => $type, 'payload' => ['url' => $attachmentUrl, 'is_reusable' => true]]];
        } else {
            $attachmentId = $this->uploadAttachment($bytes, $mime, $fileName, $type, $settings, $channel);
            $payload = ['attachment' => ['type' => $type, 'payload' => ['attachment_id' => $attachmentId]]];
        }
        $replyToMid = $this->validReplyMid($contact, $params['replyToMid'] ?? null);
        $response = $this->sendMessagePayload($contact, $payload, $replyToMid);
        $mid = (string) (($response['message_id'] ?? '') ?: $this->uuid4());
        if ($channel !== 'instagram') {
            $attachmentUrl = '';
            try {
                $attachmentResponse = $this->graphRequest('GET', '/' . rawurlencode($mid) . '/attachments', null, $settings, ['fields' => 'id,mime_type,file_url,name']);
                $firstAttachment = is_array($attachmentResponse['data'][0] ?? null) ? $attachmentResponse['data'][0] : [];
                $attachmentUrl = trim((string) ($firstAttachment['file_url'] ?? ''));
                if ($attachmentUrl !== '' && trim((string) ($firstAttachment['mime_type'] ?? '')) !== '') $mime = (string) $firstAttachment['mime_type'];
            } catch (\Throwable $exception) {
                // Meta has already accepted the message, so a metadata lookup failure
                // must not turn a successful send into a duplicate-prone API error.
                error_log('[MessengerApi] Could not resolve accepted media attachment URL: ' . $exception->getMessage());
            }
        }
        if ($localUrl === '') {
            try {
                $localUrl = $this->saveUploadedFileFromDataUrl('data:' . $uploadMime . ';base64,' . base64_encode($bytes), 'messenger', $fileName, $asDocument);
            } catch (\Throwable $exception) {
                error_log('[MessengerApi] Meta accepted outbound media but local file storage failed: ' . $exception->getMessage());
            }
        }
        $storedUrl = $localUrl !== '' ? $localUrl : $attachmentUrl;
        $storedMime = $localUrl !== '' ? $uploadMime : $mime;
        if (!$asDocument && $localUrl !== '' && str_starts_with($uploadMime, 'image/') && preg_match('/\.webp(?:[?#]|$)/i', $localUrl) === 1) $storedMime = 'image/webp';
        try {
            $row = $this->storeOutboundMessage($contact, $mid, $type, '', $storedUrl !== '' ? $storedUrl : null, $attachmentId, $storedMime, 'sent', $user['id'] ?? null, $replyToMid, $fileName, ['fileSize' => strlen($bytes), 'isDocument' => $asDocument]);
            if ($storedUrl !== '') {
                $attachments = $type === 'image' ? [[
                    'type' => 'image',
                    'payload' => [
                        'url' => $storedUrl,
                        'attachment_id' => $attachmentId,
                        'mime_type' => $storedMime,
                    ],
                ]] : null;
                $this->database->execute(
                    'UPDATE messenger_messages SET attachment_url = :url, attachment_id = :attachment_id, media_mime_type = :mime, file_name = :file_name, attachments_json = COALESCE(:attachments, attachments_json), updated_at = :updated WHERE mid = :mid AND contact_id = :contact_id AND direction = :direction',
                    [
                        ':url' => $storedUrl,
                        ':attachment_id' => $attachmentId,
                        ':mime' => $storedMime,
                        ':file_name' => $fileName,
                        ':attachments' => $attachments === null ? null : $this->jsonEncode($attachments),
                        ':updated' => $this->database->nowUtc(),
                        ':mid' => $mid,
                        ':contact_id' => $contact['id'],
                        ':direction' => 'outbound',
                    ]
                );
                $row = $this->database->fetchOne(
                    'SELECT * FROM messenger_messages WHERE mid = :mid AND contact_id = :contact_id AND direction = :direction LIMIT 1',
                    [':mid' => $mid, ':contact_id' => $contact['id'], ':direction' => 'outbound']
                ) ?? $row;
                if (trim((string) ($row['attachment_url'] ?? '')) !== $storedUrl) {
                    throw new RuntimeException('The media was sent, but its local attachment URL could not be saved.');
                }
            }
            return $this->mapMessage($row);
        } catch (\Throwable $exception) {
            error_log('[MessengerApi] Meta accepted outbound media message but local persistence failed: ' . $exception->getMessage());
            $now = $this->database->nowUtc();
            return $this->mapMessage([
                'id' => $this->uuid4(), 'mid' => $mid, 'contact_id' => (string) $contact['id'], 'direction' => 'outbound',
                'message_type' => $type, 'message_text' => '', 'attachment_url' => $storedUrl, 'attachment_id' => $attachmentId,
                'media_mime_type' => $storedMime, 'file_name' => $fileName, 'status' => 'sent', 'reply_to_mid' => $replyToMid, 'payload_json' => $this->jsonEncode(['fileSize' => strlen($bytes), 'isDocument' => $asDocument]),
                'message_at' => $now, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }
    }

    public function sendMessengerQuickReplies(array $params): array
    {
        $user = $this->currentUser();
        $this->ensureTables();
        $contact = $this->resolveContact($params);
        if (($contact['channel'] ?? 'messenger') !== 'messenger') throw new RuntimeException('Quick replies are available only for Messenger conversations.');
        $text = trim((string) ($params['text'] ?? ''));
        if ($text === '' || mb_strlen($text) > 2000) throw new RuntimeException('Add a prompt up to 2,000 characters.');
        $options = [];
        foreach ((array) ($params['options'] ?? []) as $index => $option) {
            $title = trim((string) (is_array($option) ? ($option['title'] ?? '') : $option));
            if ($title === '') continue;
            if (mb_strlen($title) > 20) throw new RuntimeException('Each quick reply can be up to 20 characters.');
            $options[] = ['content_type' => 'text', 'title' => $title, 'payload' => 'MAMEPILOT_QUICK_' . ($index + 1) . '_' . substr(hash('sha256', $title), 0, 12)];
            if (count($options) === 13) break;
        }
        if ($options === []) throw new RuntimeException('Add at least one quick reply.');
        $replyToMid = $this->validReplyMid($contact, $params['replyToMid'] ?? null);
        $response = $this->sendMessagePayload($contact, ['text' => $text, 'quick_replies' => $options], $replyToMid);
        $mid = (string) (($response['message_id'] ?? '') ?: $this->uuid4());
        return $this->mapMessage($this->storeOutboundMessage($contact, $mid, 'quick_replies', $text, null, null, null, 'sent', $user['id'] ?? null, $replyToMid, null, ['quickReplies' => $options]));
    }

    public function sendMessengerCard(array $params): array
    {
        $user = $this->currentUser();
        $this->ensureTables();
        $contact = $this->resolveContact($params);
        if (($contact['channel'] ?? 'messenger') !== 'messenger') throw new RuntimeException('Cards are available only for Messenger conversations.');
        $title = trim((string) ($params['title'] ?? ''));
        $subtitle = trim((string) ($params['subtitle'] ?? ''));
        $imageUrl = trim((string) ($params['imageUrl'] ?? ''));
        if ($title === '') throw new RuntimeException('Add a title for the Messenger card.');
        if (mb_strlen($title) > 80 || mb_strlen($subtitle) > 80) throw new RuntimeException('Card titles and descriptions can be up to 80 characters.');
        if ($imageUrl !== '' && !filter_var($imageUrl, FILTER_VALIDATE_URL)) throw new RuntimeException('Enter a valid image URL.');
        $buttons = [];
        foreach ((array) ($params['buttons'] ?? []) as $index => $button) {
            if (!is_array($button)) continue;
            $label = trim((string) ($button['title'] ?? ''));
            $value = trim((string) ($button['value'] ?? ''));
            $kind = (string) ($button['type'] ?? 'web_url');
            if ($label === '' || $value === '') continue;
            if (mb_strlen($label) > 20) throw new RuntimeException('Card button labels can be up to 20 characters.');
            if ($kind === 'web_url') {
                if (!filter_var($value, FILTER_VALIDATE_URL)) throw new RuntimeException('Enter a valid URL for each link button.');
                $buttons[] = ['type' => 'web_url', 'title' => $label, 'url' => $value];
            } else {
                $buttons[] = ['type' => 'postback', 'title' => $label, 'payload' => 'MAMEPILOT_CARD_' . ($index + 1) . '_' . substr(hash('sha256', $value), 0, 16)];
            }
            if (count($buttons) === 3) break;
        }
        $element = array_filter(['title' => $title, 'subtitle' => $subtitle ?: null, 'image_url' => $imageUrl ?: null, 'buttons' => $buttons ?: null], static fn($value): bool => $value !== null);
        $message = ['attachment' => ['type' => 'template', 'payload' => ['template_type' => 'generic', 'elements' => [$element]]]];
        $replyToMid = $this->validReplyMid($contact, $params['replyToMid'] ?? null);
        $response = $this->sendMessagePayload($contact, $message, $replyToMid);
        $mid = (string) (($response['message_id'] ?? '') ?: $this->uuid4());
        return $this->mapMessage($this->storeOutboundMessage($contact, $mid, 'template', $title, $imageUrl ?: null, null, null, 'sent', $user['id'] ?? null, $replyToMid, null, ['card' => $element]));
    }

    public function sendMessengerReaction(array $params): array
    {
        $this->currentUser();
        $this->ensureTables();
        $contact = $this->resolveContact($params);
        $messageId = trim((string) ($params['messageId'] ?? ''));
        $message = $this->database->fetchOne('SELECT * FROM messenger_messages WHERE id = :id AND contact_id = :contact LIMIT 1', [':id' => $messageId, ':contact' => $contact['id']]);
        if ($message === null || trim((string) ($message['mid'] ?? '')) === '' || ($contact['channel'] ?? 'messenger') !== 'messenger') throw new RuntimeException('This message cannot be reacted to.');
        $reaction = trim((string) ($params['reaction'] ?? ''));
        $settings = $this->requireConfiguredSettingsForContact($contact);
        $payload = ['recipient' => ['id' => (string) $contact['psid']], 'sender_action' => $reaction === '' ? 'unreact' : 'react', 'payload' => ['message_id' => (string) $message['mid']]];
        if ($reaction !== '') $payload['payload']['reaction'] = $reaction;
        $this->graphRequest('POST', '/' . rawurlencode((string) $settings['page_id']) . '/messages', $payload, $settings);
        $this->database->execute("UPDATE messenger_messages SET page_reaction = :reaction, reaction = CASE WHEN reaction_actor = 'page' THEN NULL ELSE reaction END, reaction_actor = CASE WHEN reaction_actor = 'page' THEN NULL ELSE reaction_actor END, updated_at = :updated WHERE id = :id", [
            ':reaction' => $this->stringOrNull($reaction), ':updated' => $this->database->nowUtc(), ':id' => $messageId,
        ]);
        return $this->mapMessage($this->database->fetchOne('SELECT * FROM messenger_messages WHERE id = :id', [':id' => $messageId]) ?: $message);
    }

    /** Called only by the public Meta webhook endpoint. */
    public function webhookVerification(string $mode, string $token, string $challenge): ?string
    {
        $this->ensureTables();
        $settings = $this->settingsRow();
        if ($mode !== 'subscribe' || $token === '' || $challenge === '' || $settings === null) return null;
        $expected = trim((string) ($settings['verify_token'] ?? ''));
        return $expected !== '' && hash_equals($expected, $token) ? $challenge : null;
    }

    public function handleWebhook(string $rawBody, ?string $signature, bool $centralSignatureVerified = false): array
    {
        $this->ensureTables();
        $settings = $this->settingsRow();
        $secret = trim((string) ($settings['app_secret'] ?? ''));
        if (!$centralSignatureVerified && ($secret === '' || $signature === null || !hash_equals('sha256=' . hash_hmac('sha256', $rawBody, $secret), trim($signature)))) {
            $this->recordWebhookDiagnostics(null, null, 'Signature mismatch - event rejected');
            throw new RuntimeException('Invalid Messenger webhook signature.');
        }
        $payload = json_decode($rawBody, true);
        if (!is_array($payload) || !in_array((string) ($payload['object'] ?? ''), ['page', 'instagram'], true)) throw new RuntimeException('Invalid Meta messaging webhook JSON.');
        $channel = (string) $payload['object'] === 'instagram' ? 'instagram' : 'messenger';
        $received = 0;
        $processed = 0;
        $skipped = 0;
        $mismatch = '';
        $configuredPageId = trim((string) ($channel === 'instagram' ? ($settings['instagram_business_account_id'] ?? '') : ($settings['page_id'] ?? '')));
        foreach ((array) ($payload['entry'] ?? []) as $entry) {
            if (!is_array($entry)) continue;
            $entryPageId = trim((string) ($entry['id'] ?? ''));
            $events = [];
            foreach (['messaging', 'standby'] as $eventKey) {
                $events = array_merge($events, array_values(array_filter((array) ($entry[$eventKey] ?? []), 'is_array')));
            }
            $received += count($events);
            $account = $entryPageId !== '' ? $this->metaChannelAccount($channel, $entryPageId) : null;
            $entrySettings = $account !== null
                ? $this->settingsForMetaAccount($account, $channel)
                : (($entryPageId === '' || ($configuredPageId !== '' && hash_equals($configuredPageId, $entryPageId))) ? $settings : null);
            if ($entrySettings === null) {
                $skipped += count($events);
                $mismatch = $entryPageId;
                continue;
            }
            foreach ($events as $event) {
                $processed += $this->handleMessagingEvent($event, $entrySettings, $channel) ? 1 : 0;
            }
        }
        $status = $received . ' event(s) received, ' . $processed . ' processed';
        if ($skipped > 0) $status .= ', ' . $skipped . ' skipped: webhook page id (' . $mismatch . ') does not match configured page (' . $configuredPageId . ')';
        $this->recordWebhookDiagnostics($received, $processed, $status);
        return ['ok' => true, 'received' => $received, 'processed' => $processed, 'skipped' => $skipped];
    }

    private function recordWebhookDiagnostics(?int $received, ?int $processed, string $status): void
    {
        if ($this->settingsRow() === null) return;
        $now = $this->database->nowUtc();
        $bindings = [':status' => mb_substr($status, 0, 500), ':at' => $now, ':updated' => $now, ':id' => self::SETTINGS_ID];
        $sets = ['last_webhook_status = :status', 'last_webhook_at = :at', 'updated_at = :updated'];
        if ($received !== null) {
            $sets[] = 'webhook_events_received = webhook_events_received + ' . max(0, $received);
            $sets[] = 'webhook_events_processed = webhook_events_processed + ' . max(0, (int) $processed);
        }
        $this->database->execute('UPDATE messenger_settings SET ' . implode(', ', $sets) . ' WHERE id = :id', $bindings);
    }

    private function handleMessagingEvent(array $event, ?array $settings, string $channel = 'messenger'): bool
    {
        if ($settings !== null) $settings = $this->settingsForChannel($settings, $channel);
        $pageId = trim((string) ($channel === 'instagram'
            ? ($settings['instagram_business_account_id'] ?? '')
            : ($settings['page_id'] ?? '')));
        $senderId = trim((string) ($event['sender']['id'] ?? ''));
        $recipientId = trim((string) ($event['recipient']['id'] ?? ''));
        $isEcho = !empty($event['message']['is_echo']);
        $psid = $isEcho || ($pageId !== '' && $senderId === $pageId) ? $recipientId : $senderId;
        if ($psid === '' || ($pageId !== '' && $psid === $pageId)) return false;
        if ($this->isMessengerPsidBlocked($psid)) return false;
        $contact = $this->findOrCreateContact($psid, $settings, false, $channel);
        $at = $this->timestampToDatabase($event['timestamp'] ?? null);

        if (is_array($event['message'] ?? null)) {
            $message = $event['message'];
            $mid = trim((string) ($message['mid'] ?? ''));
            if ($mid === '') $mid = 'event_' . hash('sha256', $this->jsonEncode($event) ?? serialize($event));
            $attachments = array_values(array_filter((array) ($message['attachments'] ?? []), 'is_array'));
            $existing = $this->database->fetchOne('SELECT * FROM messenger_messages WHERE mid = :mid LIMIT 1', [':mid' => $mid]);
            if ($existing !== null) {
                return $this->enrichExistingImageMessage($existing, $attachments, $isEcho ? 'outbound' : 'inbound');
            }
            $primary = $attachments[0] ?? [];
            $type = trim((string) ($primary['type'] ?? '')) ?: (!empty($message['sticker_id']) ? 'sticker' : (!empty($message['quick_reply']) ? 'quick_reply' : 'text'));
            $attachmentUrl = (string) ($primary['payload']['url'] ?? '');
            $attachmentId = (string) ($primary['payload']['attachment_id'] ?? '');
            $mediaMimeType = trim((string) ($primary['payload']['mime_type'] ?? ''));
            $text = trim((string) ($message['text'] ?? ''));
            if ($text === '' && $attachments !== []) $text = $this->attachmentPreview($type);
            $direction = $isEcho ? 'outbound' : 'inbound';
            $this->insertMessage([
                'id' => $this->uuid4(), 'contact_id' => $contact['id'], 'mid' => $mid, 'direction' => $direction,
                'message_type' => $type, 'message_text' => $text, 'attachment_url' => $attachmentUrl ?: null,
                'attachment_id' => $attachmentId ?: null, 'attachments_json' => $this->jsonEncode($attachments), 'media_mime_type' => $mediaMimeType ?: null,
                'status' => $direction === 'inbound' ? 'received' : 'sent',
                'reply_to_mid' => $this->stringOrNull($message['reply_to']['mid'] ?? null),
                'quick_reply_payload' => $this->stringOrNull($message['quick_reply']['payload'] ?? null),
                'payload_json' => $this->jsonEncode($event), 'message_at' => $at,
            ]);
            $this->touchConversation($contact, $text ?: $this->attachmentPreview($type), $type, $at, $direction === 'inbound');
            if ($direction === 'inbound') {
                (new ChatPushService($this->database, $this->config))->notifyInboundMessage(
                    $channel, $mid, (string) $contact['id'], (string) ($contact['name'] ?? ''), $text ?: $this->attachmentPreview($type)
                );
            }
            return true;
        }

        if (is_array($event['delivery'] ?? null)) {
            $delivery = $event['delivery'];
            $mids = array_values(array_filter(array_map('strval', (array) ($delivery['mids'] ?? []))));
            foreach ($mids as $mid) $this->updateMessageStatus($mid, 'delivered');
            if ($mids === []) $this->updateStatusByWatermark((string) $contact['id'], (int) ($delivery['watermark'] ?? $event['timestamp'] ?? 0), 'delivered');
            return true;
        }
        if (is_array($event['read'] ?? null)) {
            $this->updateStatusByWatermark((string) $contact['id'], (int) ($event['read']['watermark'] ?? $event['timestamp'] ?? 0), 'read');
            return true;
        }
        if (is_array($event['reaction'] ?? null)) {
            $reaction = $event['reaction'];
            $mid = trim((string) ($reaction['mid'] ?? ''));
            if ($mid !== '') {
                $value = (string) ($reaction['emoji'] ?? $reaction['reaction'] ?? '');
                if ((string) ($reaction['action'] ?? 'react') === 'unreact') $value = '';
                $this->database->execute('UPDATE messenger_messages SET reaction = :reaction, reaction_actor = :actor, updated_at = :updated WHERE mid = :mid', [
                    ':reaction' => $this->stringOrNull($value), ':actor' => $value === '' ? null : 'contact', ':updated' => $this->database->nowUtc(), ':mid' => $mid,
                ]);
                $this->touchUserWindow($contact, $at);
            }
            return true;
        }
        if (is_array($event['message_edit'] ?? null)) {
            $edit = $event['message_edit'];
            $mid = trim((string) ($edit['mid'] ?? ''));
            if ($mid !== '') $this->database->execute('UPDATE messenger_messages SET message_text = :text, payload_json = :payload, updated_at = :updated WHERE mid = :mid', [':text' => (string) ($edit['text'] ?? ''), ':payload' => $this->jsonEncode($event), ':updated' => $this->database->nowUtc(), ':mid' => $mid]);
            return true;
        }
        if (is_array($event['message_unsend'] ?? null)) {
            $mid = trim((string) ($event['message_unsend']['mid'] ?? ''));
            if ($mid !== '') $this->database->execute("UPDATE messenger_messages SET message_type = 'unsent', message_text = 'Message was removed', attachment_url = NULL, attachments_json = NULL, updated_at = :updated WHERE mid = :mid", [':updated' => $this->database->nowUtc(), ':mid' => $mid]);
            return true;
        }
        if (isset($event['referral']) && is_array($event['referral'])) {
            return true;
        }
        foreach (['postback' => 'postback', 'optin' => 'optin'] as $eventKey => $type) {
            if (!is_array($event[$eventKey] ?? null)) continue;
            $data = $event[$eventKey];
            $text = trim((string) ($data['title'] ?? $data['ref'] ?? $data['payload'] ?? ucfirst($type)));
            $mid = 'event_' . hash('sha256', $this->jsonEncode($event) ?? serialize($event));
            if ($this->database->fetchOne('SELECT id FROM messenger_messages WHERE mid = :mid LIMIT 1', [':mid' => $mid]) !== null) return false;
            $this->insertMessage(['id' => $this->uuid4(), 'contact_id' => $contact['id'], 'mid' => $mid, 'direction' => 'inbound', 'message_type' => $type, 'message_text' => $text, 'status' => 'received', 'payload_json' => $this->jsonEncode($event), 'message_at' => $at]);
            $this->touchConversation($contact, $text, $type, $at, true);
            return true;
        }
        return false;
    }

    private function enrichExistingImageMessage(array $existing, array $attachments, string $direction): bool
    {
        if (($existing['direction'] ?? '') !== $direction || trim((string) ($existing['attachment_url'] ?? '')) !== '') return false;

        foreach ($attachments as $attachment) {
            if (strtolower((string) ($attachment['type'] ?? '')) !== 'image') continue;
            $payload = is_array($attachment['payload'] ?? null) ? $attachment['payload'] : [];
            $url = trim((string) ($payload['url'] ?? ''));
            if ($url === '') continue;

            $storedAttachments = (string) ($existing['attachments_json'] ?? '');
            $hasStoredAttachments = $storedAttachments !== '' && $storedAttachments !== '[]';
            $this->database->execute(
                'UPDATE messenger_messages
                 SET attachment_url = :url,
                     attachment_id = COALESCE(NULLIF(attachment_id, \'\'), :attachment_id),
                     media_mime_type = COALESCE(NULLIF(media_mime_type, \'\'), :mime),
                     attachments_json = :attachments,
                     updated_at = :updated
                 WHERE id = :id AND (attachment_url IS NULL OR attachment_url = \'\')',
                [
                    ':url' => $url,
                    ':attachment_id' => trim((string) ($payload['attachment_id'] ?? '')) ?: null,
                    ':mime' => trim((string) ($payload['mime_type'] ?? '')) ?: null,
                    ':attachments' => $hasStoredAttachments ? $storedAttachments : $this->jsonEncode($attachments),
                    ':updated' => $this->database->nowUtc(),
                    ':id' => $existing['id'],
                ]
            );
            return true;
        }

        return false;
    }

    private function isRemoteMessengerMediaUrl(string $url): bool
    {
        $parts = parse_url($url);
        $host = strtolower((string) ($parts['host'] ?? ''));
        if (($parts['scheme'] ?? '') !== 'https') return false;
        return $host === 'fbsbx.com' || str_ends_with($host, '.fbsbx.com')
            || $host === 'fbcdn.net' || str_ends_with($host, '.fbcdn.net');
    }

    /** @return array{0:string,1:string} */
    private function cacheMessengerAudioUrl(string $url, string $fileName): array
    {
        $sourceUrl = $url;
        if (!$this->isRemoteMessengerMediaUrl($sourceUrl) || !function_exists('curl_init')) return [$sourceUrl, ''];
        $bytes = '';
        for ($redirect = 0; $redirect <= 3; $redirect++) {
            if (!$this->isRemoteMessengerMediaUrl($url)) return [$sourceUrl, ''];
            $bytes = '';
            $location = '';
            $handle = curl_init($url);
            curl_setopt_array($handle, [
                CURLOPT_RETURNTRANSFER => false,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_CONNECTTIMEOUT => 5,
                CURLOPT_TIMEOUT => 20,
                CURLOPT_HTTPHEADER => ['Accept: audio/*, video/mp4, application/octet-stream'],
                CURLOPT_HEADERFUNCTION => static function ($curl, string $line) use (&$location): int {
                    if (stripos($line, 'Location:') === 0) $location = trim(substr($line, 9));
                    return strlen($line);
                },
                CURLOPT_WRITEFUNCTION => static function ($curl, string $chunk) use (&$bytes): int {
                    if (strlen($bytes) + strlen($chunk) > self::MAX_MEDIA_BYTES) return 0;
                    $bytes .= $chunk;
                    return strlen($chunk);
                },
            ]);
            $ok = curl_exec($handle);
            $status = (int) curl_getinfo($handle, CURLINFO_HTTP_CODE);
            curl_close($handle);
            if ($status >= 300 && $status < 400 && $location !== '') {
                $url = $this->resolveMessengerMediaLocation($url, $location);
                continue;
            }
            if ($ok === false || $status < 200 || $status >= 300 || $bytes === '') return [$sourceUrl, ''];
            break;
        }
        if ($bytes === '') return [$sourceUrl, ''];
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
        if (!is_string($mime) || !in_array($mime, ['audio/aac', 'audio/mp4', 'audio/mpeg', 'audio/ogg', 'audio/wav', 'audio/webm', 'video/mp4', 'video/webm'], true)) return [$sourceUrl, ''];
        try {
            $localUrl = $this->saveUploadedFileFromDataUrl('data:' . $mime . ';base64,' . base64_encode($bytes), 'messenger', $fileName);
            return [$localUrl, $mime];
        } catch (\Throwable $exception) {
            error_log('[MessengerApi] Could not cache inbound audio attachment: ' . $exception->getMessage());
            return [$sourceUrl, ''];
        }
    }

    private function resolveMessengerMediaLocation(string $base, string $location): string
    {
        if (str_starts_with($location, 'https://')) return $location;
        $parts = parse_url($base);
        $origin = 'https://' . (string) ($parts['host'] ?? '');
        if (str_starts_with($location, '//')) return 'https:' . $location;
        if (str_starts_with($location, '/')) return $origin . $location;
        $path = (string) ($parts['path'] ?? '/');
        return $origin . substr($path, 0, (int) strrpos($path, '/') + 1) . $location;
    }

    private function cacheMessengerAudioRow(array $row, ?array $settings): array
    {
        $storedUrl = trim((string) ($row['attachment_url'] ?? ''));
        if (!$this->isRemoteMessengerMediaUrl($storedUrl)) return $row;
        $url = $storedUrl;
        $fileName = trim((string) ($row['file_name'] ?? '')) ?: 'voice-' . (string) ($row['mid'] ?? 'message');
        [$localUrl, $mime] = $this->cacheMessengerAudioUrl($url, $fileName);

        if ($localUrl === $url && $settings !== null && trim((string) ($row['mid'] ?? '')) !== '') {
            try {
                $response = $this->graphRequest('GET', '/' . rawurlencode((string) $row['mid']) . '/attachments', null, $settings, ['fields' => 'id,mime_type,file_url,name']);
                $first = is_array($response['data'][0] ?? null) ? $response['data'][0] : [];
                $freshUrl = trim((string) ($first['file_url'] ?? $first['url'] ?? ''));
                $freshMime = trim((string) ($first['mime_type'] ?? ''));
                if ($this->isRemoteMessengerMediaUrl($freshUrl) && $freshUrl !== $url) {
                    $url = $freshUrl;
                    if ($freshMime !== '') $mime = $freshMime;
                    [$localUrl, $cachedMime] = $this->cacheMessengerAudioUrl($url, $fileName);
                    if ($cachedMime !== '') $mime = $cachedMime;
                }
            } catch (\Throwable $exception) {
                error_log('[MessengerApi] Could not refresh audio attachment URL for ' . (string) ($row['mid'] ?? '') . ': ' . $exception->getMessage());
            }
        }

        $resolvedUrl = $localUrl !== $url ? $localUrl : $url;
        $attachments = $this->jsonDecodeList($row['attachments_json'] ?? null);
        foreach ($attachments as &$attachment) {
            if (!is_array($attachment) || !is_array($attachment['payload'] ?? null)) continue;
            if (strtolower((string) ($attachment['type'] ?? '')) !== 'audio') continue;
            $attachment['payload']['url'] = $resolvedUrl;
            if ($mime !== '') $attachment['payload']['mime_type'] = $mime;
        }
        unset($attachment);
        $encodedAttachments = $this->jsonEncode($attachments);
        $storedMime = trim((string) ($row['media_mime_type'] ?? ''));
        if ($resolvedUrl === $storedUrl && $mime === $storedMime && $encodedAttachments === (string) ($row['attachments_json'] ?? '')) return $row;
        $now = $this->database->nowUtc();
        $this->database->execute(
            'UPDATE messenger_messages SET attachment_url = :url, media_mime_type = :mime, file_name = :file_name, attachments_json = :attachments, updated_at = :updated WHERE id = :id',
            [':url' => $resolvedUrl, ':mime' => $mime ?: null, ':file_name' => $fileName, ':attachments' => $encodedAttachments, ':updated' => $now, ':id' => $row['id']]
        );
        $row['attachment_url'] = $resolvedUrl;
        $row['media_mime_type'] = $mime;
        $row['file_name'] = $fileName;
        $row['attachments_json'] = $encodedAttachments;
        $row['updated_at'] = $now;
        return $row;
    }

    private function cacheMessengerImageUrl(string $url, string $fileName): array
    {
        if (!$this->isRemoteMessengerMediaUrl($url) || !function_exists('curl_init')) return [$url, ''];
        $bytes = '';
        $handle = curl_init($url);
        curl_setopt_array($handle, [
            CURLOPT_RETURNTRANSFER => false,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_HTTPHEADER => ['Accept: image/*'],
            CURLOPT_WRITEFUNCTION => static function ($curl, string $chunk) use (&$bytes): int {
                if (strlen($bytes) + strlen($chunk) > self::MAX_MEDIA_BYTES) return 0;
                $bytes .= $chunk;
                return strlen($chunk);
            },
        ]);
        $ok = curl_exec($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_HTTP_CODE);
        curl_close($handle);
        if ($ok === false || $status < 200 || $status >= 300 || $bytes === '') return [$url, ''];
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
        if (!is_string($mime) || !str_starts_with($mime, 'image/')) return [$url, ''];
        try {
            return [$this->saveUploadedFileFromDataUrl('data:' . $mime . ';base64,' . base64_encode($bytes), 'messenger', $fileName), $mime];
        } catch (\Throwable $exception) {
            error_log('[MessengerApi] Could not cache inbound image attachment: ' . $exception->getMessage());
            return [$url, ''];
        }
    }

    private function findLocalMessengerImage(array $row): array
    {
        $fileName = trim((string) ($row['file_name'] ?? ''));
        $messageAt = strtotime((string) ($row['message_at'] ?? '') . ' UTC');
        $baseName = $this->sanitizeFileName(pathinfo($fileName, PATHINFO_FILENAME));
        if ($fileName === '' || $messageAt === false || $baseName === '') return ['', ''];

        $directories = [$this->uploadPublicPath('messenger')];
        $projectRoot = dirname(dirname(__DIR__));
        $deploymentPublicRoot = dirname($projectRoot) . DIRECTORY_SEPARATOR . 'public';
        $directories[] = $deploymentPublicRoot . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR
            . str_replace('/', DIRECTORY_SEPARATOR, $this->uploadRelativePath('messenger'));
        $directories = array_values(array_unique($directories));
        $bestPath = '';
        $bestDifference = 601;
        foreach ($directories as $directory) {
            if (!is_dir($directory)) continue;
            foreach (new \DirectoryIterator($directory) as $entry) {
                if (!$entry->isFile() || !str_starts_with($entry->getFilename(), $baseName . '-')) continue;
                if (!in_array(strtolower($entry->getExtension()), ['gif', 'jpeg', 'jpg', 'png', 'webp'], true)) continue;
                $difference = abs($entry->getMTime() - $messageAt);
                if ($difference < $bestDifference) {
                    $bestPath = $entry->getPathname();
                    $bestDifference = $difference;
                }
            }
        }
        if ($bestPath === '') return ['', ''];

        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($bestPath);
        if (!is_string($mime) || !str_starts_with($mime, 'image/')) return ['', ''];
        return [
            '/uploads/' . $this->uploadRelativePath('messenger') . '/' . rawurlencode(basename($bestPath)),
            $mime,
        ];
    }

    private function resolveMissingImageAttachment(array $row, ?array $settings): array
    {
        $attachments = $this->jsonDecodeList($row['attachments_json'] ?? null);
        $imageIndex = null;
        foreach ($attachments as $index => $attachment) {
            if (is_array($attachment) && strtolower((string) ($attachment['type'] ?? '')) === 'image') {
                $imageIndex = $index;
                break;
            }
        }
        $type = strtolower(trim((string) ($row['message_type'] ?? '')));
        $mime = trim((string) ($row['media_mime_type'] ?? ''));
        if ($type !== 'image' && $imageIndex === null && !str_starts_with(strtolower($mime), 'image/')) return $row;

        $attachmentId = trim((string) ($row['attachment_id'] ?? ''));
        $storedType = $type;
        $storedUrl = trim((string) ($row['attachment_url'] ?? ''));
        $storedMime = $mime;
        $storedAttachments = (string) ($row['attachments_json'] ?? '');
        $attachment = $imageIndex !== null ? $attachments[$imageIndex] : ['type' => 'image', 'payload' => []];
        $payload = is_array($attachment['payload'] ?? null) ? $attachment['payload'] : [];
        $url = trim((string) ($row['attachment_url'] ?? '')) ?: trim((string) ($payload['url'] ?? ''));
        $mime = $mime ?: trim((string) ($payload['mime_type'] ?? ''));

        if ($url === '' && $type === 'image' && ($row['direction'] ?? '') === 'outbound') {
            [$url, $localMime] = $this->findLocalMessengerImage($row);
            $mime = $mime ?: $localMime;
            if ($url !== '' && $imageIndex === null) {
                $attachments[] = ['type' => 'image', 'payload' => []];
                $imageIndex = array_key_last($attachments);
            }
        }

        $eventPayload = json_decode((string) ($row['payload_json'] ?? ''), true);
        $eventMessage = is_array($eventPayload['message'] ?? null) ? $eventPayload['message'] : [];
        $eventAttachments = is_array($eventMessage['attachments'] ?? null) ? $eventMessage['attachments'] : [];
        foreach ($eventAttachments as $eventAttachment) {
            if (!is_array($eventAttachment) || strtolower((string) ($eventAttachment['type'] ?? '')) !== 'image') continue;
            $eventAttachmentPayload = is_array($eventAttachment['payload'] ?? null) ? $eventAttachment['payload'] : [];
            $url = $url ?: trim((string) ($eventAttachmentPayload['url'] ?? ''));
            $mime = $mime ?: trim((string) ($eventAttachmentPayload['mime_type'] ?? ''));
            $attachmentId = $attachmentId ?: trim((string) ($eventAttachmentPayload['attachment_id'] ?? ''));
            if ($imageIndex === null) {
                $attachments[] = $eventAttachment;
                $imageIndex = array_key_last($attachments);
                $payload = $eventAttachmentPayload;
            } else {
                $payload = array_merge($eventAttachmentPayload, $payload);
                $attachments[$imageIndex]['payload'] = $payload;
            }
            break;
        }

        if ($url === '' && trim((string) ($row['mid'] ?? '')) !== '' && $settings !== null) {
            try {
                $response = $this->graphRequest('GET', '/' . rawurlencode((string) $row['mid']) . '/attachments', null, $settings, ['fields' => 'id,mime_type,file_url,name']);
                $first = is_array($response['data'][0] ?? null) ? $response['data'][0] : [];
                $url = trim((string) ($first['file_url'] ?? $first['url'] ?? ''));
                $mime = $mime ?: trim((string) ($first['mime_type'] ?? ''));
                if ($url !== '') {
                    $payload['url'] = $url;
                    if ($mime !== '') $payload['mime_type'] = $mime;
                    if ($imageIndex === null) {
                        $attachments[] = ['type' => 'image', 'payload' => $payload];
                        $imageIndex = array_key_last($attachments);
                    } else {
                        $attachments[$imageIndex]['payload'] = $payload;
                    }
                }
            } catch (\Throwable $exception) {
                error_log('[MessengerApi] Could not resolve image attachment for ' . (string) ($row['mid'] ?? '') . ': ' . $exception->getMessage());
            }
        }
        if ($url === '' && $attachmentId !== '' && $settings !== null) {
            try {
                $response = $this->graphRequest('GET', '/' . rawurlencode($attachmentId), null, $settings, ['fields' => 'id,mime_type,file_url,name']);
                $url = trim((string) ($response['file_url'] ?? $response['url'] ?? ''));
                $mime = $mime ?: trim((string) ($response['mime_type'] ?? ''));
                if ($url !== '') {
                    $payload['url'] = $url;
                    if ($mime !== '') $payload['mime_type'] = $mime;
                    if ($imageIndex === null) {
                        $attachments[] = ['type' => 'image', 'payload' => $payload];
                        $imageIndex = array_key_last($attachments);
                    } else {
                        $attachments[$imageIndex]['payload'] = $payload;
                    }
                }
            } catch (\Throwable $exception) {
                error_log('[MessengerApi] Could not resolve image attachment by ID: ' . $exception->getMessage());
            }
        }
        if ($url === '') return $row;

        $fileName = trim((string) ($row['file_name'] ?? '')) ?: 'messenger-image-' . ((string) ($row['mid'] ?? 'message'));
        [$localUrl, $cachedMime] = $this->cacheMessengerImageUrl($url, $fileName);
        if ($cachedMime !== '') {
            $url = $localUrl;
            $mime = $cachedMime;
        }
        if ($imageIndex !== null) $attachments[$imageIndex]['payload']['url'] = $url;

        $encodedAttachments = $this->jsonEncode($attachments);
        $needsPersist = $storedType !== 'image' || $storedUrl !== $url || $storedMime !== $mime || $storedAttachments !== $encodedAttachments;
        if ($needsPersist) {
            $now = $this->database->nowUtc();
            $this->database->execute(
                'UPDATE messenger_messages SET message_type = :type, attachment_url = :url, media_mime_type = :mime, attachments_json = :attachments, updated_at = :updated WHERE id = :id',
                [':type' => 'image', ':url' => $url, ':mime' => $mime ?: null, ':attachments' => $encodedAttachments, ':updated' => $now, ':id' => $row['id']]
            );
            $row['updated_at'] = $now;
        }
        $row['message_type'] = 'image';
        $row['attachment_url'] = $url;
        $row['media_mime_type'] = $mime;
        $row['attachments_json'] = $encodedAttachments;
        return $row;
    }

    private function sendMessagePayload(array $contact, array $message, ?string $replyToMid): array
    {
        $instagram = ($contact['channel'] ?? 'messenger') === 'instagram';
        $settings = $this->requireConfiguredSettingsForContact($contact);
        $policy = $this->messagingPolicy($contact, $settings);
        $payload = ['recipient' => ['id' => (string) $contact['psid']], 'message' => $message];
        if (!$instagram) {
            $payload['messaging_type'] = $policy['type'];
            if ($policy['tag'] !== null) $payload['tag'] = $policy['tag'];
            if ($replyToMid !== null) $payload['reply_to'] = ['mid' => $replyToMid];
        }
        $assetId = $instagram
            ? trim((string) ($settings['instagram_business_account_id'] ?? ''))
            : trim((string) ($settings['page_id'] ?? ''));
        if ($assetId === '') throw new RuntimeException('This Meta messaging channel is not connected.');
        return $this->graphRequest('POST', '/' . rawurlencode($assetId) . '/messages', $payload, $settings);
    }

    private function messagingPolicy(array $contact, array $settings): array
    {
        $last = $this->resolveLastUserMessageAt($contact, $settings);
        if ($last === null) throw new RuntimeException('You can reply after this customer sends a new message.');
        $timestamp = strtotime($last . ' UTC');
        $age = $timestamp === false ? PHP_INT_MAX : max(0, time() - $timestamp);
        if ($age <= 86400) return ['type' => 'RESPONSE', 'tag' => null];
        if (($contact['channel'] ?? 'messenger') === 'instagram') throw new RuntimeException("You can reply to Instagram conversations within 24 hours of the customer's last message.");
        if (!empty($settings['human_agent_enabled']) && $age <= 604800) return ['type' => 'MESSAGE_TAG', 'tag' => 'HUMAN_AGENT'];
        throw new RuntimeException('You can reply after this customer sends a new message.');
    }

    private function resolveLastUserMessageAt(array $contact, ?array $settings): ?string
    {
        $last = trim((string) ($contact['last_user_message_at'] ?? ''));
        if ($last !== '') return $last;
        $channel = (string) ($contact['channel'] ?? 'messenger');
        if ($channel === 'instagram' ? !$this->isInstagramConfigured($settings) : !$this->isConfigured($settings)) return null;
        $row = $this->database->fetchOne('SELECT MAX(message_at) AS at FROM messenger_messages WHERE contact_id = :contact AND direction = :direction AND message_at IS NOT NULL', [':contact' => $contact['id'], ':direction' => 'inbound']);
        $last = trim((string) ($row['at'] ?? ''));
        return $last === '' ? null : $last;
    }

    private function sendSenderAction(array $contact, string $action): void
    {
        $settings = $this->requireConfiguredSettingsForContact($contact);
        $this->graphRequest('POST', '/' . rawurlencode((string) $settings['page_id']) . '/messages', [
            'recipient' => ['id' => (string) $contact['psid']],
            'sender_action' => $action,
        ], $settings);
    }

    private function validReplyMid(array $contact, $value): ?string
    {
        $mid = trim((string) ($value ?? ''));
        if ($mid === '') return null;
        $row = $this->database->fetchOne('SELECT mid FROM messenger_messages WHERE contact_id = :contact AND mid = :mid LIMIT 1', [':contact' => $contact['id'], ':mid' => $mid]);
        return $row === null ? null : $mid;
    }

    private function settingsRow(): ?array
    {
        return $this->database->fetchOne('SELECT * FROM messenger_settings WHERE id = :id LIMIT 1', [':id' => self::SETTINGS_ID]);
    }

    private function settingsWithEnvironment(?array $row): array
    {
        $row = $row ?? [];
        $fallbacks = [
            'page_access_token' => $this->config->get('MESSENGER_PAGE_ACCESS_TOKEN'),
            'page_id' => $this->config->get('MESSENGER_PAGE_ID'),
            'verify_token' => $this->config->get('MESSENGER_VERIFY_TOKEN'),
            'app_secret' => $this->config->get('MESSENGER_APP_SECRET'),
            'graph_version' => $this->config->get('MESSENGER_GRAPH_VERSION', self::DEFAULT_GRAPH_VERSION),
        ];
        foreach ($fallbacks as $key => $value) {
            if (trim((string) ($row[$key] ?? '')) === '' && trim((string) ($value ?? '')) !== '') $row[$key] = $value;
        }
        $shared = $this->centralSharedSetting('metaMessaging');
        if (is_array($shared)) {
            foreach (['appSecret' => 'app_secret', 'verifyToken' => 'verify_token', 'graphVersion' => 'graph_version'] as $source => $column) {
                if ($source === 'appSecret' && trim((string) ($shared[$source] ?? '')) === '') $source = 'messengerAppSecret';
                if (trim((string) ($shared[$source] ?? '')) !== '') $row[$column] = $shared[$source];
            }
        }
        return $row;
    }

    private function settingsForChannel(array $settings, string $channel): array
    {
        if ($channel === 'instagram') {
            $instagramToken = trim((string) ($settings['instagram_access_token'] ?? ''));
            if ($instagramToken !== '') $settings['page_access_token'] = $instagramToken;
            $settings['instagram_api_host'] = ($settings['instagram_auth_type'] ?? '') === 'instagram_login' ? 'instagram' : 'facebook';
        }
        return $settings;
    }

    private function settingsForMetaAccount(array $account, string $channel): array
    {
        $settings = $this->settingsWithEnvironment($this->settingsRow());
        $settings['channel_account_id'] = (string) ($account['external_account_id'] ?? '');
        $settings['channel_account_name'] = (string) ($account['display_name'] ?? '');
        $settings['graph_version'] = $account['graph_version'] ?? $settings['graph_version'] ?? self::DEFAULT_GRAPH_VERSION;
        if ($channel === 'instagram') {
            $settings['instagram_business_account_id'] = (string) ($account['external_account_id'] ?? '');
            $settings['instagram_access_token'] = (string) ($account['access_token'] ?? '');
            $settings['instagram_username'] = (string) ($account['username'] ?? '');
            $settings['instagram_auth_type'] = (string) ($account['auth_type'] ?? '');
            $settings['instagram_token_expires_at'] = $account['token_expires_at'] ?? null;
            $settings['instagram_subscribed'] = (int) ($account['subscribed'] ?? 0);
            $settings['instagram_config_id'] = $account['config_id'] ?? null;
            if (!empty($account['business_account_id'])) $settings['instagram_client_business_id'] = $account['business_account_id'];
            return $this->settingsForChannel($settings, 'instagram');
        }

        $settings['page_id'] = (string) ($account['external_account_id'] ?? '');
        $settings['page_access_token'] = (string) ($account['access_token'] ?? '');
        $settings['page_name'] = (string) ($account['display_name'] ?? '');
        $settings['page_username'] = (string) ($account['username'] ?? '');
        $settings['page_picture_url'] = (string) ($account['picture_url'] ?? '');
        $settings['subscribed'] = (int) ($account['subscribed'] ?? 0);
        $settings['subscribed_fields'] = $account['subscription_fields'] ?? null;
        return $settings;
    }

    private function settingsResponse(?array $row): array
    {
        $settings = $this->settingsWithEnvironment($row);
        $sharedMeta = $this->centralSharedSetting('metaMessaging') ?? [];
        $central = filter_var($this->config->get('CENTRAL_MODE_ENABLED', 'false'), FILTER_VALIDATE_BOOLEAN);
        $frontendUrl = rtrim(trim((string) ($this->config->get('APP_FRONTEND_URL', '') ?? '')), '/');
        $appId = trim((string) ($sharedMeta['appId'] ?? $sharedMeta['messengerAppId'] ?? ''));
        $appSecret = trim((string) ($sharedMeta['appSecret'] ?? $sharedMeta['messengerAppSecret'] ?? ''));
        $instagramConfigId = trim((string) ($sharedMeta['instagramConfigId'] ?? ''));
        $tokenExpiresAt = trim((string) ($settings['instagram_token_expires_at'] ?? ''));
        $expiresTimestamp = $tokenExpiresAt !== '' ? strtotime($tokenExpiresAt . ' UTC') : false;
        $instagramNeedsReconnect = trim((string) ($settings['instagram_access_token'] ?? '')) !== ''
            && $expiresTimestamp !== false
            && $expiresTimestamp <= time();
        $webhookUrl = $central && $frontendUrl !== ''
            ? (trim((string) $this->config->get('CENTRAL_MESSENGER_WEBHOOK_URL', '')) ?: $frontendUrl . '/api/messenger-webhook.php')
            : (trim((string) ($this->config->get('MESSENGER_WEBHOOK_URL', '') ?? '')) ?: $this->inferredWebhookUrl());
        return [
            'pageAccessToken' => '',
            'pageId' => (string) ($settings['page_id'] ?? ''),
            'messengerConnections' => $this->metaChannelAccounts('messenger'),
            'instagramBusinessAccountId' => (string) ($settings['instagram_business_account_id'] ?? ''),
            'instagramUsername' => (string) ($settings['instagram_username'] ?? ''),
            'instagramConnections' => $this->metaChannelAccounts('instagram'),
            'instagramLinked' => $this->isInstagramConfigured($settings),
            'instagramSubscribed' => !empty($settings['instagram_subscribed']),
            'instagramNeedsReconnect' => $instagramNeedsReconnect,
            'verifyToken' => '',
            'appSecret' => '',
            'hasPageAccessToken' => trim((string) ($settings['page_access_token'] ?? '')) !== '',
            'hasMetaSecrets' => trim((string) ($settings['verify_token'] ?? '')) !== '' && trim((string) ($settings['app_secret'] ?? '')) !== '',
            'graphVersion' => $this->normalizeGraphVersion($settings['graph_version'] ?? self::DEFAULT_GRAPH_VERSION),
            'loginAppId' => $appId,
            'instagramUnifiedConfigId' => $instagramConfigId,
            'instagramUnifiedConfigured' => $appId !== '' && $appSecret !== '' && $instagramConfigId !== '',
            'loginConfigId' => (string) (($sharedMeta['messengerConfigId'] ?? '') ?: ''),
            'pageName' => (string) ($settings['page_name'] ?? ''),
            'pageUsername' => (string) ($settings['page_username'] ?? ''),
            'pagePictureUrl' => (string) ($settings['page_picture_url'] ?? ''),
            'humanAgentEnabled' => !empty($settings['human_agent_enabled']),
            'webhookUrl' => $webhookUrl,
            'configured' => $this->isConfigured($settings),
            'webhookConfigured' => trim((string) ($settings['verify_token'] ?? '')) !== '' && trim((string) ($settings['app_secret'] ?? '')) !== '',
            'subscribed' => !empty($settings['subscribed']),
            'subscribedFields' => array_values(array_filter(array_map('strval', $this->jsonDecodeList($settings['subscribed_fields'] ?? null)))),
            'webhookEventsReceived' => (int) ($settings['webhook_events_received'] ?? 0),
            'webhookEventsProcessed' => (int) ($settings['webhook_events_processed'] ?? 0),
            'lastWebhookAt' => $this->toIso($settings['last_webhook_at'] ?? null),
            'lastWebhookStatus' => (string) ($settings['last_webhook_status'] ?? ''),
        ];
    }

    private function profileResponse(array $row): array
    {
        return [
            'greeting' => (string) ($row['greeting'] ?? ''),
            'getStartedEnabled' => !empty($row['get_started_enabled']),
            'iceBreakers' => array_values(array_slice(array_filter(array_map('strval', $this->jsonDecodeList($row['ice_breakers_json'] ?? null))), 0, 4)),
        ];
    }

    private function inferredWebhookUrl(): string
    {
        $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : (string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? 'http');
        $host = trim((string) ($_SERVER['HTTP_HOST'] ?? ''));
        if ($host === '') return '';
        $script = str_replace('\\', '/', (string) ($_SERVER['SCRIPT_NAME'] ?? '/api/index.php'));
        $directory = trim(str_replace('\\', '/', dirname($script)), '/.');
        return $scheme . '://' . $host . ($directory !== '' ? '/' . $directory : '') . '/messenger-webhook.php';
    }

    private function absolutePublicUploadUrl(string $path): string
    {
        $host = trim((string) (TenantContext::domain()['hostname'] ?? ''));
        if ($host === '') {
            $frontendUrl = trim((string) ($this->config->get('APP_FRONTEND_URL', '') ?? ''));
            $frontendHost = parse_url($frontendUrl, PHP_URL_HOST);
            $frontendPort = parse_url($frontendUrl, PHP_URL_PORT);
            if (is_string($frontendHost) && $frontendHost !== '') {
                $host = $frontendHost . (is_int($frontendPort) ? ':' . $frontendPort : '');
            }
        }
        if ($host === '') throw new RuntimeException('A public tenant domain is required to send Instagram attachments.');

        $url = 'https://' . $host . '/' . ltrim($path, '/');
        if (filter_var($url, FILTER_VALIDATE_URL) === false) throw new RuntimeException('The tenant upload URL is invalid.');
        return $url;
    }

    private function requireConfiguredSettings(bool $requireWebhook = false): array
    {
        $settings = $this->settingsWithEnvironment($this->settingsRow());
        if (!$this->isConfigured($settings)) throw new RuntimeException('Messenger is not ready yet. Ask an administrator to finish the setup in Settings.');
        if ($requireWebhook && (trim((string) ($settings['verify_token'] ?? '')) === '' || trim((string) ($settings['app_secret'] ?? '')) === '')) throw new RuntimeException('Add the Verify Token and Meta App Secret before subscribing the Page.');
        return $settings;
    }

    private function requireConfiguredInstagramSettings(bool $requireWebhook = false): array
    {
        $settings = $this->settingsWithEnvironment($this->settingsRow());
        if (!$this->isInstagramConfigured($settings)) throw new RuntimeException('Instagram is not ready yet. Connect an Instagram professional account in Settings.');
        if ($requireWebhook && (trim((string) ($settings['verify_token'] ?? '')) === '' || trim((string) ($settings['app_secret'] ?? '')) === '')) throw new RuntimeException('Add the Verify Token and Meta App Secret before subscribing the Instagram account.');
        if (($settings['instagram_auth_type'] ?? '') === 'instagram_login') $settings = $this->refreshInstagramLoginToken($settings);
        $expiresAt = trim((string) ($settings['instagram_token_expires_at'] ?? ''));
        $expiresTimestamp = $expiresAt !== '' ? strtotime($expiresAt . ' UTC') : false;
        if ($expiresTimestamp !== false && $expiresTimestamp <= time()) {
            throw new RuntimeException('The Instagram connection has expired. Reconnect the Instagram account in Settings.');
        }
        return $this->settingsForChannel($settings, 'instagram');
    }

    private function requireConfiguredSettingsForContact(array $contact): array
    {
        $channel = (string) ($contact['channel'] ?? 'messenger');
        $accountId = trim((string) ($contact['channel_account_id'] ?? ''));
        if ($accountId === '') {
            return $channel === 'instagram'
                ? $this->requireConfiguredInstagramSettings()
                : $this->requireConfiguredSettings();
        }

        $account = $this->metaChannelAccount($channel, $accountId, false);
        if ($account === null || empty($account['active'])) {
            throw new RuntimeException('This connected account is disconnected. Reconnect it in Settings before replying.');
        }
        $settings = $this->settingsForMetaAccount($account, $channel);
        if ($channel === 'instagram') {
            if (!$this->isInstagramConfigured($settings)) throw new RuntimeException('Instagram is not ready yet. Reconnect the account in Settings.');
            if (($settings['instagram_auth_type'] ?? '') === 'instagram_login') $settings = $this->refreshInstagramLoginToken($settings);
            $expiresAt = trim((string) ($settings['instagram_token_expires_at'] ?? ''));
            $expiresTimestamp = $expiresAt !== '' ? strtotime($expiresAt . ' UTC') : false;
            if ($expiresTimestamp !== false && $expiresTimestamp <= time()) {
                throw new RuntimeException('The Instagram connection has expired. Reconnect the account in Settings.');
            }
            return $this->settingsForChannel($settings, 'instagram');
        }
        if (!$this->isConfigured($settings)) throw new RuntimeException('Messenger is not ready yet. Reconnect the Page in Settings.');
        return $settings;
    }

    private function refreshInstagramLoginToken(array $settings): array
    {
        $token = trim((string) ($settings['instagram_access_token'] ?? ''));
        $expiresAt = strtotime(trim((string) ($settings['instagram_token_expires_at'] ?? '')) . ' UTC');
        if ($token === '' || $expiresAt === false) {
            throw new RuntimeException('The Instagram connection is missing its token expiry details. Disconnect Instagram and connect it again.');
        }
        if ($expiresAt <= time()) {
            throw new RuntimeException('The Instagram authorization has expired. Disconnect Instagram and connect it again.');
        }
        if ($expiresAt > time() + 7 * 86400) return $settings;

        try {
            $response = $this->instagramHttpRequest('GET', 'https://graph.instagram.com/refresh_access_token', [
                'grant_type' => 'ig_refresh_token',
                'access_token' => $token,
            ]);
        } catch (\Throwable $exception) {
            error_log('[Instagram connect] Long-lived token refresh failed: ' . $exception->getMessage());
            throw new RuntimeException('MamePilot could not refresh the Instagram connection. Reconnect the Instagram account and try again.');
        }
        $refreshedToken = trim((string) ($response['access_token'] ?? ''));
        $expiresIn = max(0, (int) ($response['expires_in'] ?? 0));
        if ($refreshedToken === '' || $expiresIn < 86400) {
            throw new RuntimeException('Instagram did not return a usable refreshed token. Reconnect the Instagram account.');
        }
        $newExpiry = gmdate('Y-m-d H:i:s', time() + $expiresIn);
        $accountId = trim((string) ($settings['channel_account_id'] ?? ''));
        if ($accountId !== '') {
            $this->database->execute(
                'UPDATE meta_channel_accounts SET access_token = :token, token_expires_at = :expires, updated_at = :updated
                 WHERE channel = :channel AND external_account_id = :external_id',
                [':token' => $refreshedToken, ':expires' => $newExpiry, ':updated' => $this->database->nowUtc(), ':channel' => 'instagram', ':external_id' => $accountId]
            );
        } else {
            $this->database->execute(
                'UPDATE messenger_settings SET instagram_access_token = :token, instagram_token_expires_at = :expires, updated_at = :updated WHERE id = :id',
                [':token' => $refreshedToken, ':expires' => $newExpiry, ':updated' => $this->database->nowUtc(), ':id' => self::SETTINGS_ID]
            );
        }
        $settings['instagram_access_token'] = $refreshedToken;
        $settings['instagram_token_expires_at'] = $newExpiry;
        return $settings;
    }

    private function isConfigured(?array $settings): bool
    {
        $settings = $this->settingsWithEnvironment($settings);
        return trim((string) ($settings['page_access_token'] ?? '')) !== '' && trim((string) ($settings['page_id'] ?? '')) !== '';
    }

    private function isInstagramConfigured(?array $settings): bool
    {
        $settings = $this->settingsWithEnvironment($settings);
        $channelSettings = $this->settingsForChannel($settings, 'instagram');
        return trim((string) ($settings['instagram_business_account_id'] ?? '')) !== ''
            && trim((string) ($channelSettings['page_access_token'] ?? '')) !== '';
    }

    private function upsertSettings(array $updates): void
    {
        $existing = $this->settingsRow();
        $now = $this->database->nowUtc();
        if ($existing !== null) {
            $sets = [];
            $bindings = [':id' => self::SETTINGS_ID, ':updated' => $now];
            foreach ($updates as $column => $value) { $sets[] = $column . ' = :' . $column; $bindings[':' . $column] = $value; }
            $sets[] = 'updated_at = :updated';
            $this->database->execute('UPDATE messenger_settings SET ' . implode(', ', $sets) . ' WHERE id = :id', $bindings);
            return;
        }
        $columns = array_merge(['id'], array_keys($updates), ['created_at', 'updated_at']);
        $bindings = [':id' => self::SETTINGS_ID, ':created_at' => $now, ':updated_at' => $now];
        foreach ($updates as $column => $value) $bindings[':' . $column] = $value;
        $this->database->execute('INSERT INTO messenger_settings (' . implode(', ', $columns) . ') VALUES (' . implode(', ', array_map(static fn(string $column): string => ':' . $column, $columns)) . ')', $bindings);
    }

    private function resolveContact(array $params): array
    {
        $contactId = trim((string) ($params['contactId'] ?? ''));
        if ($contactId === '') throw new RuntimeException('Choose a Messenger conversation.');
        $contact = $this->database->fetchOne('SELECT * FROM messenger_contacts WHERE id = :id LIMIT 1', [':id' => $contactId]);
        if ($contact === null) throw new RuntimeException('Messenger conversation not found.');
        return $contact;
    }

    private function isMessengerPsidBlocked(string $psid): bool
    {
        try {
            return $this->database->fetchOne(
                'SELECT psid FROM messenger_blocked_psids WHERE psid = :psid LIMIT 1',
                [':psid' => $psid]
            ) !== null;
        } catch (Throwable $exception) {
            return false;
        }
    }

    private function findOrCreateContact(string $psid, ?array $settings, bool $throwOnProfileError = false, string $channel = 'messenger'): array
    {
        if (!in_array($channel, ['messenger', 'instagram'], true)) throw new RuntimeException('Unsupported Meta messaging channel.');
        if ($this->isMessengerPsidBlocked($psid)) {
            throw new RuntimeException('This Messenger conversation is blocked.');
        }
        $accountId = trim((string) ($settings['channel_account_id'] ?? ($channel === 'instagram'
            ? ($settings['instagram_business_account_id'] ?? '')
            : ($settings['page_id'] ?? ''))));
        $accountName = trim((string) ($settings['channel_account_name'] ?? ($channel === 'instagram'
            ? ($settings['instagram_username'] ?? '')
            : ($settings['page_name'] ?? ''))));
        $existing = $accountId !== ''
            ? $this->database->fetchOne('SELECT * FROM messenger_contacts WHERE psid = :psid AND channel = :channel AND channel_account_id = :account_id LIMIT 1', [
                ':psid' => $psid, ':channel' => $channel, ':account_id' => $accountId,
            ])
            : $this->database->fetchOne('SELECT * FROM messenger_contacts WHERE psid = :psid AND channel = :channel AND channel_account_id IS NULL LIMIT 1', [
                ':psid' => $psid, ':channel' => $channel,
            ]);
        $existingName = trim((string) ($existing['name'] ?? ''));
        $existingUsername = trim((string) ($existing['username'] ?? ''));
        $existingNameIsUsername = $existingUsername !== ''
            && strtolower(ltrim($existingName, '@')) === strtolower(ltrim($existingUsername, '@'));
        $profileReady = $channel === 'instagram'
            ? $existingUsername !== '' && $existingName !== '' && $existingName !== 'Instagram customer' && !$existingNameIsUsername
            : $existingName !== '' && $existingName !== 'Messenger customer';
        if ($existing !== null && $profileReady) return $existing;
        if ($existing !== null && $channel === 'instagram' && !$throwOnProfileError && $existingName !== '') return $existing;
        $profile = [];
        $channelSettings = $this->settingsForChannel($this->settingsWithEnvironment($settings), $channel);
        $channelConfigured = $channel === 'instagram' ? $this->isInstagramConfigured($settings) : $this->isConfigured($settings);
        if (!$channelConfigured) {
            if ($throwOnProfileError) throw new RuntimeException($channel === 'instagram' ? 'Instagram account ID and access token are not configured.' : 'Meta Page ID and Page access token are not configured.');
        } else {
            try {
                $fields = $channel === 'instagram' ? 'name,username,profile_pic' : 'first_name,last_name,profile_pic';
                $profile = $this->graphRequest('GET', '/' . rawurlencode($psid), null, $channelSettings, ['fields' => $fields], 5);
            } catch (\Throwable $exception) {
                if ($throwOnProfileError) throw new RuntimeException('Meta profile lookup failed: ' . $exception->getMessage(), 0, $exception);
                $profile = [];
            }
        }
        $first = trim((string) ($profile['first_name'] ?? ''));
        $last = trim((string) ($profile['last_name'] ?? ''));
        $username = trim((string) ($profile['username'] ?? ''));
        $name = trim((string) ($profile['name'] ?? '')) ?: trim($first . ' ' . $last);
        if ($name === '') {
            if ($channel === 'instagram') {
                $name = $existingName !== '' && $existingName !== $username && $existingName !== $existingUsername
                    ? $existingName
                    : 'Instagram customer';
            } else {
                $name = $existingName !== '' ? $existingName : 'Messenger customer';
            }
        }
        if ($existing !== null) {
            $this->database->execute(
                'UPDATE messenger_contacts SET name = :name, username = :username, first_name = :first, last_name = :last,
                 profile_picture_url = :picture, locale = :locale, channel_account_id = :account_id,
                 channel_account_name = :account_name, updated_at = :updated WHERE id = :id',
                [
                    ':name' => $name,
                    ':username' => $username !== '' ? $username : ($existing['username'] ?? null),
                    ':first' => $first !== '' ? $first : ($existing['first_name'] ?? null),
                    ':last' => $last !== '' ? $last : ($existing['last_name'] ?? null),
                    ':picture' => !empty($profile['profile_pic']) ? $profile['profile_pic'] : ($existing['profile_picture_url'] ?? null),
                    ':locale' => !empty($profile['locale']) ? $profile['locale'] : ($existing['locale'] ?? null),
                    ':account_id' => $accountId !== '' ? $accountId : ($existing['channel_account_id'] ?? null),
                    ':account_name' => $accountName !== '' ? $accountName : ($existing['channel_account_name'] ?? null),
                    ':updated' => $this->database->nowUtc(), ':id' => $existing['id'],
                ]
            );
            return $this->database->fetchOne('SELECT * FROM messenger_contacts WHERE id = :id', [':id' => $existing['id']]) ?: $existing;
        }
        $now = $this->database->nowUtc();
        $id = $this->uuid4();
        $this->database->execute(
            'INSERT INTO messenger_contacts
                (id, psid, channel, channel_account_id, channel_account_name, name, username, first_name, last_name, profile_picture_url, locale, created_at, updated_at)
             VALUES (:id, :psid, :channel, :account_id, :account_name, :name, :username, :first, :last, :picture, :locale, :created, :updated)',
            [
                ':id' => $id, ':psid' => $psid, ':channel' => $channel, ':account_id' => $accountId ?: null, ':account_name' => $accountName ?: null,
                ':name' => $name, ':username' => $this->stringOrNull($username), ':first' => $this->stringOrNull($first), ':last' => $this->stringOrNull($last),
                ':picture' => $this->stringOrNull($profile['profile_pic'] ?? null), ':locale' => $this->stringOrNull($profile['locale'] ?? null), ':created' => $now, ':updated' => $now,
            ]
        );
        return $this->database->fetchOne('SELECT * FROM messenger_contacts WHERE id = :id', [':id' => $id]) ?: ['id' => $id, 'psid' => $psid, 'channel' => $channel, 'name' => $name, 'username' => $username];
    }

    private function touchConversation(array $contact, string $preview, string $type, string $at, bool $inbound): void
    {
        $lastMessage = $this->database->fetchOne('SELECT last_message_at FROM messenger_contacts WHERE id = ? LIMIT 1', [$contact['id']]);
        $isLatest = trim((string) ($lastMessage['last_message_at'] ?? '')) === '' || (string) $lastMessage['last_message_at'] <= $at;
        $updated = $this->database->nowUtc();
        if ($isLatest) {
            $this->database->execute(
                'UPDATE messenger_contacts SET last_message_preview = ?, last_message_type = ?, last_message_at = ?, last_message_direction = ?, updated_at = ? WHERE id = ?',
                [$this->preview($preview), $type, $at, $inbound ? 'inbound' : 'outbound', $updated, $contact['id']]
            );
        }
        if ($inbound) {
            $this->database->execute(
                'UPDATE messenger_contacts SET unread_count = unread_count + 1, last_user_message_at = ?, updated_at = ? WHERE id = ?',
                [$at, $updated, $contact['id']]
            );
        }
    }

    private function touchUserWindow(array $contact, string $at): void
    {
        $this->database->execute('UPDATE messenger_contacts SET last_user_message_at = :at, updated_at = :updated WHERE id = :id', [':at' => $at, ':updated' => $this->database->nowUtc(), ':id' => $contact['id']]);
    }

    private function insertMessage(array $values): array
    {
        $defaults = ['attachment_url' => null, 'attachment_id' => null, 'attachments_json' => null, 'media_mime_type' => null, 'file_name' => null, 'error_code' => null, 'error_message' => null, 'reply_to_mid' => null, 'reaction' => null, 'reaction_actor' => null, 'quick_reply_payload' => null, 'quick_replies_json' => null, 'payload_json' => null, 'created_by' => null];
        $values = array_merge($defaults, $values);
        $values['created_at'] = $values['created_at'] ?? $this->database->nowUtc();
        $values['updated_at'] = $values['updated_at'] ?? $values['created_at'];
        $columns = array_keys($values);
        $bindings = [];
        foreach ($values as $column => $value) $bindings[':' . $column] = $value;
        $this->database->execute('INSERT INTO messenger_messages (' . implode(', ', $columns) . ') VALUES (' . implode(', ', array_keys($bindings)) . ')', $bindings);
        return $this->database->fetchOne('SELECT * FROM messenger_messages WHERE id = :id', [':id' => $values['id']]) ?: $values;
    }

    private function storeOutboundMessage(array $contact, string $mid, string $type, string $text, ?string $url, ?string $attachmentId, ?string $mime, string $status, ?string $createdBy, ?string $replyToMid = null, ?string $fileName = null, array $metadata = []): array
    {
        $now = $this->database->nowUtc();
        $existing = $this->database->fetchOne('SELECT * FROM messenger_messages WHERE mid = :mid LIMIT 1', [':mid' => $mid]);
        if ($existing !== null) {
            $enrichment = [];
            foreach ([
                'attachment_url' => $url,
                'attachment_id' => $attachmentId,
                'media_mime_type' => $mime,
                'file_name' => $fileName,
            ] as $column => $value) {
                if (trim((string) ($existing[$column] ?? '')) === '' && trim((string) ($value ?? '')) !== '') {
                    $enrichment[$column] = $value;
                }
            }
            if ($enrichment !== []) {
                $assignments = [];
                $bindings = [':id' => $existing['id'], ':updated' => $now];
                foreach ($enrichment as $column => $value) {
                    $assignments[] = $column . ' = :' . $column;
                    $bindings[':' . $column] = $value;
                    $existing[$column] = $value;
                }
                $this->database->execute(
                    'UPDATE messenger_messages SET ' . implode(', ', $assignments) . ', updated_at = :updated WHERE id = :id',
                    $bindings
                );
                $existing['updated_at'] = $now;
            }
            $this->touchConversation($contact, $text !== '' ? $text : $this->attachmentPreview($type), $type, $now, false);
            return $existing;
        }
        $row = $this->insertMessage([
            'id' => $this->uuid4(), 'contact_id' => $contact['id'], 'mid' => $mid, 'direction' => 'outbound', 'message_type' => $type,
            'message_text' => $text, 'attachment_url' => $url, 'attachment_id' => $attachmentId, 'media_mime_type' => $mime, 'file_name' => $fileName,
            'status' => $status, 'reply_to_mid' => $replyToMid, 'quick_replies_json' => isset($metadata['quickReplies']) ? $this->jsonEncode($metadata['quickReplies']) : null,
            'payload_json' => $metadata === [] ? null : $this->jsonEncode($metadata), 'message_at' => $now, 'created_by' => $createdBy,
        ]);
        $this->touchConversation($contact, $text !== '' ? $text : $this->attachmentPreview($type), $type, $now, false);
        return $row;
    }

    private function updateMessageStatus(string $mid, string $status): void
    {
        $allowed = $status === 'delivered' ? "AND status IN ('sent', 'accepted', 'received')" : "AND status <> 'failed'";
        $this->database->execute("UPDATE messenger_messages SET status = :status, updated_at = :updated WHERE mid = :mid AND direction = 'outbound' " . $allowed, [':status' => $status, ':updated' => $this->database->nowUtc(), ':mid' => $mid]);
    }

    private function updateStatusByWatermark(string $contactId, int $watermark, string $status): void
    {
        if ($watermark <= 0) return;
        $at = gmdate('Y-m-d H:i:s', (int) floor($watermark / 1000));
        $allowed = $status === 'delivered' ? "AND status IN ('sent', 'accepted', 'received')" : "AND status <> 'failed'";
        $this->database->execute("UPDATE messenger_messages SET status = :status, updated_at = :updated WHERE contact_id = :contact AND direction = 'outbound' AND message_at <= :at " . $allowed, [':status' => $status, ':updated' => $this->database->nowUtc(), ':at' => $at, ':contact' => $contactId]);
    }

    private function uploadAttachment(string $bytes, string $mime, string $fileName, string $type, array $settings, string $channel = 'messenger'): string
    {
        if (!function_exists('curl_init')) throw new RuntimeException('PHP cURL is required for Messenger attachments.');
        $temporary = tempnam(sys_get_temp_dir(), 'mamepilot_messenger_');
        if ($temporary === false || file_put_contents($temporary, $bytes) === false) throw new RuntimeException('Could not prepare the Messenger attachment.');
        try {
            $assetId = $channel === 'instagram'
                ? trim((string) ($settings['instagram_business_account_id'] ?? ''))
                : trim((string) ($settings['page_id'] ?? ''));
            if ($assetId === '') throw new RuntimeException('This Meta messaging channel is not connected.');
            $url = $this->graphBase($settings) . '/' . rawurlencode($assetId) . '/message_attachments';
            $handle = curl_init($url);
            curl_setopt_array($handle, [
                CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_TIMEOUT => 90,
                CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . (string) $settings['page_access_token']],
                CURLOPT_POSTFIELDS => [
                    'message' => $this->jsonEncode(['attachment' => ['type' => $type, 'payload' => ['is_reusable' => true]]]),
                    'filedata' => new \CURLFile($temporary, $mime, $fileName),
                ],
            ]);
            $raw = curl_exec($handle); $error = curl_error($handle); $status = (int) curl_getinfo($handle, CURLINFO_HTTP_CODE); curl_close($handle);
            $decoded = is_string($raw) ? json_decode($raw, true) : null;
            if ($raw === false || $error !== '') throw new RuntimeException('Messenger attachment upload failed: ' . $error);
            if ($status < 200 || $status >= 300 || !is_array($decoded) || isset($decoded['error'])) throw new RuntimeException($this->metaError($decoded, 'Messenger attachment upload failed.'));
            $id = trim((string) ($decoded['attachment_id'] ?? ''));
            if ($id === '') throw new RuntimeException('Meta did not return an attachment ID.');
            return $id;
        } finally {
            @unlink($temporary);
        }
    }

    /** @return array<string, mixed> */
    private function graphRequestWithToken(string $method, string $path, ?array $body, ?string $accessToken, string $graphVersion, array $query = []): array
    {
        if (!function_exists('curl_init')) throw new RuntimeException('PHP cURL is required for Messenger.');
        $url = 'https://graph.facebook.com/' . $this->normalizeGraphVersion($graphVersion) . '/' . ltrim($path, '/');
        if ($query !== []) $url .= '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);

        $headers = ['Accept: application/json'];
        if ($accessToken !== null && trim($accessToken) !== '') $headers[] = 'Authorization: Bearer ' . trim($accessToken);
        $options = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_TIMEOUT => 45,
            CURLOPT_CUSTOMREQUEST => strtoupper($method),
            CURLOPT_HTTPHEADER => $headers,
        ];
        if ($body !== null) {
            $headers[] = 'Content-Type: application/json';
            $options[CURLOPT_HTTPHEADER] = $headers;
            $options[CURLOPT_POSTFIELDS] = $this->jsonEncode($body);
        }

        $handle = curl_init($url);
        curl_setopt_array($handle, $options);
        $raw = curl_exec($handle);
        $error = curl_error($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_HTTP_CODE);
        curl_close($handle);
        if ($raw === false || $error !== '') throw new RuntimeException('Meta Messenger API request failed: ' . $error);
        $decoded = json_decode((string) $raw, true);
        if ($status < 200 || $status >= 300 || !is_array($decoded) || isset($decoded['error'])) {
            $error = is_array($decoded['error'] ?? null) ? $decoded['error'] : [];
            $code = trim((string) ($error['code'] ?? ''));
            $subcode = trim((string) ($error['error_subcode'] ?? ''));
            $metaCode = $code !== '' ? ' [Meta error ' . $code . ($subcode !== '' ? '/' . $subcode : '') . ']' : '';
            throw new RuntimeException($this->metaError($decoded, 'Meta Messenger API request failed.') . $metaCode . ($status > 0 ? ' (HTTP ' . $status . ')' : ''));
        }
        return $decoded;
    }

    private function graphRequest(string $method, string $path, ?array $body, ?array $settings, array $query = [], int $timeoutSeconds = 60): array
    {
        $settings = $this->settingsWithEnvironment($settings);
        if (($settings['instagram_api_host'] ?? '') === 'instagram') $settings = $this->refreshInstagramLoginToken($settings);
        if (!function_exists('curl_init')) throw new RuntimeException('PHP cURL is required for Messenger.');
        $url = $this->graphBase($settings) . '/' . ltrim($path, '/');
        if ($query !== []) $url .= '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        $handle = curl_init($url);
        $headers = ['Accept: application/json', 'Authorization: Bearer ' . (string) ($settings['page_access_token'] ?? '')];
        $options = [CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => min(10, max(2, $timeoutSeconds)), CURLOPT_TIMEOUT => max(2, $timeoutSeconds), CURLOPT_CUSTOMREQUEST => strtoupper($method), CURLOPT_HTTPHEADER => $headers];
        if ($body !== null) {
            $headers[] = 'Content-Type: application/json';
            $options[CURLOPT_HTTPHEADER] = $headers;
            $options[CURLOPT_POSTFIELDS] = $this->jsonEncode($body);
        }
        curl_setopt_array($handle, $options);
        $raw = curl_exec($handle); $error = curl_error($handle); $status = (int) curl_getinfo($handle, CURLINFO_HTTP_CODE); curl_close($handle);
        if ($raw === false || $error !== '') throw new RuntimeException('Meta Messenger API request failed: ' . $error);
        $decoded = json_decode((string) $raw, true);
        if ($status < 200 || $status >= 300 || !is_array($decoded) || isset($decoded['error'])) throw new RuntimeException($this->metaError($decoded, 'Meta Messenger API request failed.') . ($status > 0 ? ' (HTTP ' . $status . ')' : ''));
        return $decoded;
    }

    private function graphBase(array $settings): string
    {
        $host = ($settings['instagram_api_host'] ?? '') === 'instagram' ? 'graph.instagram.com' : 'graph.facebook.com';
        return 'https://' . $host . '/' . $this->normalizeGraphVersion($settings['graph_version'] ?? self::DEFAULT_GRAPH_VERSION);
    }

    private function subscriptionState(array $settings): array
    {
        $response = $this->graphRequest('GET', '/' . rawurlencode((string) $settings['page_id']) . '/subscribed_apps', null, $settings, ['fields' => 'id,subscribed_fields']);
        $fields = [];
        $subscribed = false;
        foreach ((array) ($response['data'] ?? []) as $row) {
            if (!is_array($row) || (string) ($row['id'] ?? '') === '') continue;
            $subscribed = true;
            $fields = array_values(array_unique(array_merge($fields, array_map('strval', (array) ($row['subscribed_fields'] ?? [])))));
        }
        sort($fields);
        return ['subscribed' => $subscribed, 'fields' => $fields];
    }

    private function metaError($response, string $fallback): string
    {
        if (!is_array($response)) return $fallback;
        $error = is_array($response['error'] ?? null) ? $response['error'] : [];
        return trim((string) ($error['error_user_msg'] ?? $error['message'] ?? $response['error_message'] ?? $fallback)) ?: $fallback;
    }

    private function normalizeGraphVersion($value): string
    {
        $version = strtolower(trim((string) ($value ?? self::DEFAULT_GRAPH_VERSION)));
        if (!preg_match('/^v\d+\.\d+$/', $version)) return self::DEFAULT_GRAPH_VERSION;
        return $version;
    }

    private function mediaMessageType(string $mime): string
    {
        if (str_starts_with($mime, 'image/')) return 'image';
        if (str_starts_with($mime, 'audio/')) return 'audio';
        if (str_starts_with($mime, 'video/')) return 'video';
        return 'file';
    }

    private function attachmentPreview(string $type): string
    {
        return match ($type) { 'image' => 'Photo', 'audio' => 'Voice message', 'video' => 'Video', 'file' => 'File', 'sticker' => 'Sticker', 'template' => 'Card', default => ucfirst($type) };
    }

    private function timestampToDatabase($value): string
    {
        $timestamp = (int) $value;
        if ($timestamp > 9999999999) $timestamp = (int) floor($timestamp / 1000);
        return $timestamp > 0 ? gmdate('Y-m-d H:i:s', $timestamp) : $this->database->nowUtc();
    }

    private function mapContact(array $row, ?array $settings): array
    {
        $lastResolved = $this->resolveLastUserMessageAt($row, $settings);
        $age = $lastResolved === null ? PHP_INT_MAX : max(0, time() - (strtotime($lastResolved . ' UTC') ?: 0));
        $channel = (string) ($row['channel'] ?? 'messenger');
        $humanEnabled = $channel === 'messenger' && !empty($this->settingsWithEnvironment($settings)['human_agent_enabled']);
        $window = $age <= 86400 ? 'standard' : (($humanEnabled && $age <= 604800) ? 'human_agent' : 'closed');
        $fallbackName = $channel === 'instagram' ? 'Instagram customer' : 'Messenger customer';
        $username = trim((string) ($row['username'] ?? ''));
        $firstLastName = trim((string) (($row['first_name'] ?? '') . ' ' . ($row['last_name'] ?? '')));
        $name = trim((string) ($row['name'] ?? '')) ?: $firstLastName ?: $fallbackName;
        $nameIsUsername = $username !== '' && strtolower(ltrim($name, '@')) === strtolower(ltrim($username, '@'));
        if ($channel === 'instagram' && ($username === '' || $nameIsUsername)) {
            $name = $firstLastName !== '' && strtolower(ltrim($firstLastName, '@')) !== strtolower(ltrim($username, '@'))
                ? $firstLastName
                : $fallbackName;
        }
        $preview = (string) ($row['last_message_preview'] ?? '');
        if (($row['last_message_direction'] ?? '') === 'outbound' && $preview !== '') $preview = 'You: ' . $preview;
        $handoff = false;
        $psid = (string) ($row['psid'] ?? '');
        if ($psid !== '') {
            $handoffRow = $this->database->fetchOne(
                "SELECT 1 AS matched FROM ch_customers c JOIN ch_conversations v ON v.customer_id = c.id AND v.channel = 'messenger' WHERE c.external_id = :external_id AND (v.handoff = 1 OR v.status = 'needs_human' OR v.ai_status = 'human_controlled') LIMIT 1",
                ['external_id' => 'fb_' . $psid]
            );
            $handoff = $handoffRow !== null;
        }
        return [
            'id' => (string) ($row['id'] ?? ''), 'psid' => $psid, 'channel' => $channel, 'name' => $name, 'username' => $username,
            'firstName' => (string) ($row['first_name'] ?? ''), 'lastName' => (string) ($row['last_name'] ?? ''),
            'profilePictureUrl' => (string) ($row['profile_picture_url'] ?? ''), 'locale' => (string) ($row['locale'] ?? ''),
            'unreadCount' => (int) ($row['unread_count'] ?? 0), 'lastMessagePreview' => $preview,
            'lastMessageType' => (string) ($row['last_message_type'] ?? ''), 'lastMessageDirection' => ((int) ($row['unread_count'] ?? 0) > 0 && ($row['last_message_direction'] ?? '') === 'inbound') ? 'inbound' : '',
            'lastMessageAt' => $this->toIso($row['last_message_at'] ?? null), 'handoff' => $handoff,
            'lastUserMessageAt' => $this->toIso($lastResolved), 'canReply' => $window !== 'closed', 'replyWindow' => $window,
            'createdAt' => $this->toIso($row['created_at'] ?? null), 'updatedAt' => $this->toIso($row['updated_at'] ?? null),
        ];
    }

    private function mapMessage(array $row): array
    {
        $createdBy = (string) ($row['created_by'] ?? '');
        $createdByName = trim((string) ($row['created_by_name'] ?? ''));
        if ($createdBy !== '' && $createdByName === '') {
            $user = $this->database->fetchOne('SELECT name FROM users WHERE id = :id LIMIT 1', [':id' => $createdBy]);
            $createdByName = trim((string) ($user['name'] ?? ''));
        }
        $quickReplies = [];
        foreach ($this->jsonDecodeList($row['quick_replies_json'] ?? null) as $reply) {
            if (!is_array($reply)) continue;
            $quickReplies[] = ['title' => (string) ($reply['title'] ?? ''), 'payload' => (string) ($reply['payload'] ?? ''), 'imageUrl' => (string) ($reply['image_url'] ?? '')];
        }
        $attachments = [];
        foreach ($this->jsonDecodeList($row['attachments_json'] ?? null) as $attachment) {
            if (!is_array($attachment)) continue;
            $payload = is_array($attachment['payload'] ?? null) ? $attachment['payload'] : [];
            $element = null;
            if ((string) ($attachment['type'] ?? '') === 'template') {
                foreach ((array) ($payload['elements'] ?? []) as $candidate) {
                    if (is_array($candidate)) { $element = $candidate; break; }
                }
            }
            $source = $element ?? $payload;
            $buttons = [];
            foreach ((array) ($source['buttons'] ?? []) as $button) {
                if (!is_array($button)) continue;
                $buttons[] = ['type' => (string) ($button['type'] ?? 'postback'), 'title' => (string) ($button['title'] ?? ''), 'url' => (string) ($button['url'] ?? ''), 'payload' => (string) ($button['payload'] ?? '')];
            }
            $attachments[] = [
                'type' => (string) ($attachment['type'] ?? ''),
                'url' => (string) ($source['url'] ?? $payload['url'] ?? ''),
                'title' => (string) ($source['title'] ?? $attachment['title'] ?? ''),
                'subtitle' => (string) ($source['subtitle'] ?? ''),
                'buttons' => $buttons,
            ];
        }
        $card = null;
        $payloadJson = json_decode((string) ($row['payload_json'] ?? ''), true);
        if (is_array($payloadJson) && is_array($payloadJson['card'] ?? null)) {
            $element = $payloadJson['card'];
            $buttons = [];
            foreach ((array) ($element['buttons'] ?? []) as $button) {
                if (!is_array($button)) continue;
                $buttons[] = ['type' => (string) ($button['type'] ?? 'postback'), 'title' => (string) ($button['title'] ?? ''), 'url' => (string) ($button['url'] ?? ''), 'payload' => (string) ($button['payload'] ?? '')];
            }
            $card = [
                'title' => (string) ($element['title'] ?? ''),
                'subtitle' => (string) ($element['subtitle'] ?? ''),
                'imageUrl' => (string) ($element['image_url'] ?? ''),
                'buttons' => $buttons,
            ];
        }
        return [
            'id' => (string) ($row['id'] ?? ''), 'mid' => (string) ($row['mid'] ?? ''), 'contactId' => (string) ($row['contact_id'] ?? ''),
            'direction' => (string) ($row['direction'] ?? ''), 'type' => (string) ($row['message_type'] ?? 'text'), 'text' => (string) ($row['message_text'] ?? ''),
            'attachmentUrl' => (string) ($row['attachment_url'] ?? ''), 'attachmentId' => (string) ($row['attachment_id'] ?? ''),
            'audioSourceUrl' => $this->audioSourceUrl($row),
            'attachments' => $attachments, 'card' => $card, 'mimeType' => (string) ($row['media_mime_type'] ?? ''), 'fileName' => (string) ($row['file_name'] ?? ''), 'fileSize' => (int) ($payloadJson['fileSize'] ?? 0), 'isDocument' => (bool) ($payloadJson['isDocument'] ?? false),
            'status' => (string) ($row['status'] ?? ''), 'errorCode' => (string) ($row['error_code'] ?? ''), 'errorMessage' => (string) ($row['error_message'] ?? ''),
            'replyToMid' => (string) ($row['reply_to_mid'] ?? ''), 'reaction' => (string) ($row['reaction'] ?? ''), 'reactionActor' => (string) ($row['reaction_actor'] ?? ''),
            'createdBy' => $createdBy !== '' ? $createdBy : null, 'createdByName' => $createdByName,
            'reactions' => array_values(array_filter([
                trim((string) (($row['page_reaction'] ?? '') ?: (($row['reaction_actor'] ?? '') === 'page' ? ($row['reaction'] ?? '') : ''))) !== '' ? ['emoji' => (string) (($row['page_reaction'] ?? '') ?: $row['reaction']), 'actor' => 'page'] : null,
                ($row['reaction_actor'] ?? '') === 'contact' && trim((string) ($row['reaction'] ?? '')) !== '' ? ['emoji' => (string) $row['reaction'], 'actor' => 'contact'] : null,
            ])),
            'quickReplies' => $quickReplies, 'messageAt' => $this->toIso($row['message_at'] ?? null), 'createdAt' => $this->toIso($row['created_at'] ?? null), 'updatedAt' => $this->toIso($row['updated_at'] ?? null),
        ];
    }

    private function resolveMissingAudioAttachment(array $row, ?array $settings): array
    {
        $storedType = strtolower(trim((string) ($row['message_type'] ?? '')));
        $storedUrl = trim((string) ($row['attachment_url'] ?? ''));
        $storedMime = trim((string) ($row['media_mime_type'] ?? ''));
        $storedAttachmentId = trim((string) ($row['attachment_id'] ?? ''));
        $type = $storedType;
        $attachments = $this->jsonDecodeList($row['attachments_json'] ?? null);
        $audio = null;
        foreach ($attachments as $attachment) {
            if (!is_array($attachment) || strtolower((string) ($attachment['type'] ?? '')) !== 'audio') continue;
            $audio = $attachment;
            $type = 'audio';
            break;
        }
        if ($type !== 'audio') return $row;

        $payload = is_array($audio['payload'] ?? null) ? $audio['payload'] : [];
        $url = trim((string) ($row['attachment_url'] ?? '')) ?: trim((string) ($payload['url'] ?? ''));
        $mime = trim((string) ($row['media_mime_type'] ?? '')) ?: trim((string) ($payload['mime_type'] ?? ''));
        $attachmentId = trim((string) ($row['attachment_id'] ?? '')) ?: trim((string) ($payload['attachment_id'] ?? ''));

        if ($url === '' && trim((string) ($row['mid'] ?? '')) !== '' && $settings !== null) {
            try {
                $response = $this->graphRequest('GET', '/' . rawurlencode((string) $row['mid']) . '/attachments', null, $settings, ['fields' => 'id,mime_type,file_url,name']);
                $first = is_array($response['data'][0] ?? null) ? $response['data'][0] : [];
                $url = trim((string) ($first['file_url'] ?? $first['url'] ?? ''));
                $mime = $mime ?: trim((string) ($first['mime_type'] ?? ''));
                $attachmentId = $attachmentId ?: trim((string) ($first['id'] ?? ''));
                if ($url !== '') {
                    $audio ??= ['type' => 'audio', 'payload' => []];
                    $audio['type'] = 'audio';
                    $audio['payload'] = is_array($audio['payload'] ?? null) ? $audio['payload'] : [];
                    $audio['payload']['url'] = $url;
                    if ($mime !== '') $audio['payload']['mime_type'] = $mime;
                    if ($attachmentId !== '') $audio['payload']['attachment_id'] = $attachmentId;
                    $found = false;
                    foreach ($attachments as $index => $candidate) {
                        if (is_array($candidate) && strtolower((string) ($candidate['type'] ?? '')) === 'audio') { $attachments[$index] = $audio; $found = true; break; }
                    }
                    if (!$found) $attachments[] = $audio;
                }
            } catch (\Throwable $exception) {
                error_log('[MessengerApi] Could not resolve audio attachment for ' . (string) ($row['mid'] ?? '') . ': ' . $exception->getMessage());
            }
        }

        if ($url === '' && $mime === '' && $type === $storedType) return $row;
        $row['message_type'] = 'audio';
        if ($url !== '') $row['attachment_url'] = $url;
        if ($mime !== '') $row['media_mime_type'] = $mime;
        if ($attachmentId !== '') $row['attachment_id'] = $attachmentId;
        $encodedAttachments = $this->jsonEncode($attachments);
        $needsPersist = $type !== $storedType
            || ($url !== '' && $storedUrl !== $url)
            || ($attachmentId !== '' && $storedAttachmentId !== $attachmentId)
            || ($mime !== '' && $storedMime !== $mime)
            || ($audio !== null && $url !== '' && (string) ($row['attachments_json'] ?? '') !== $encodedAttachments);
        if ($needsPersist) {
            $now = $this->database->nowUtc();
            $this->database->execute(
                'UPDATE messenger_messages SET message_type = :type, attachment_url = :url, attachment_id = :attachment_id, media_mime_type = :mime, attachments_json = :attachments, updated_at = :updated WHERE id = :id',
                [':type' => 'audio', ':url' => $url ?: null, ':attachment_id' => $attachmentId ?: null, ':mime' => $mime ?: null, ':attachments' => $encodedAttachments, ':updated' => $now, ':id' => $row['id']]
            );
            $row['attachments_json'] = $encodedAttachments;
            $row['updated_at'] = $now;
        }
        return $this->cacheMessengerAudioRow($row, $settings);
    }

    private function audioSourceUrl(array $row): string
    {
        $messageId = trim((string) ($row['id'] ?? ''));
        $tenantId = (string) (TenantContext::tenantId() ?? '');
        $secret = trim((string) $this->config->get('APP_JWT_SECRET', ''));
        if (($row['message_type'] ?? '') !== 'audio' || !$this->isRemoteMessengerMediaUrl((string) ($row['attachment_url'] ?? '')) || $messageId === '' || $tenantId === '' || strlen($secret) < 32) return '';
        $expires = (int) (floor(time() / 3600) * 3600 + 7200);
        $signature = hash_hmac('sha256', $tenantId . "\n" . $messageId . "\n" . $expires, $secret);
        return '/api/?action=serveMessengerAudio&messageId=' . rawurlencode($messageId) . '&expires=' . $expires . '&signature=' . $signature;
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
            . 'mamepilot-messenger-schema-' . TenantContext::scopeKey($databaseName) . '.lock';
        $interval = max(60, (int) ($this->config->get('MESSAGING_SCHEMA_CHECK_SECONDS', '300') ?? '300'));
        if (is_file($marker) && (int) @filemtime($marker) >= time() - $interval) {
            $ensuredForRequest = true;
            return;
        }
        $ensuredForRequest = true;
        if (!$this->tableExists('messenger_settings')) $this->database->execute("CREATE TABLE IF NOT EXISTS messenger_settings (id VARCHAR(64) NOT NULL, page_access_token TEXT NULL, page_id VARCHAR(64) NULL, instagram_business_account_id VARCHAR(64) NULL, instagram_client_business_id VARCHAR(64) NULL, instagram_config_id VARCHAR(64) NULL, instagram_access_token TEXT NULL, instagram_auth_type VARCHAR(24) NULL, instagram_token_expires_at DATETIME NULL, instagram_username VARCHAR(191) NULL, verify_token VARCHAR(255) NULL, app_secret VARCHAR(500) NULL, graph_version VARCHAR(16) NOT NULL DEFAULT 'v25.0', page_name VARCHAR(191) NULL, page_username VARCHAR(191) NULL, page_picture_url VARCHAR(1000) NULL, human_agent_enabled TINYINT(1) NOT NULL DEFAULT 0, subscribed TINYINT(1) NOT NULL DEFAULT 0, instagram_subscribed TINYINT(1) NOT NULL DEFAULT 0, subscribed_fields LONGTEXT NULL, greeting VARCHAR(160) NULL, get_started_enabled TINYINT(1) NOT NULL DEFAULT 0, ice_breakers_json LONGTEXT NULL, webhook_events_received INT NOT NULL DEFAULT 0, webhook_events_processed INT NOT NULL DEFAULT 0, last_webhook_at DATETIME NULL, last_webhook_status VARCHAR(500) NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP, PRIMARY KEY (id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        if (!$this->tableExists('messenger_contacts')) $this->database->execute("CREATE TABLE IF NOT EXISTS messenger_contacts (id VARCHAR(64) NOT NULL, psid VARCHAR(191) NOT NULL, channel ENUM('messenger','instagram') NOT NULL DEFAULT 'messenger', name VARCHAR(191) NULL, username VARCHAR(191) NULL, first_name VARCHAR(100) NULL, last_name VARCHAR(100) NULL, profile_picture_url VARCHAR(1000) NULL, locale VARCHAR(32) NULL, unread_count INT NOT NULL DEFAULT 0, last_message_preview VARCHAR(500) NULL, last_message_type VARCHAR(32) NULL, last_message_at DATETIME NULL, last_user_message_at DATETIME NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP, PRIMARY KEY (id), UNIQUE KEY uq_messenger_contacts_channel_psid (channel, psid), KEY idx_messenger_contacts_last_message (last_message_at), KEY idx_messenger_contacts_unread (unread_count)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        if (!$this->tableExists('messenger_blocked_psids')) $this->database->execute("CREATE TABLE IF NOT EXISTS messenger_blocked_psids (psid VARCHAR(191) NOT NULL, reason VARCHAR(255) NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY (psid)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        if (!$this->tableExists('messenger_messages')) $this->database->execute("CREATE TABLE IF NOT EXISTS messenger_messages (id VARCHAR(64) NOT NULL, contact_id VARCHAR(64) NOT NULL, mid VARCHAR(255) NULL, direction VARCHAR(16) NOT NULL, message_type VARCHAR(32) NOT NULL DEFAULT 'text', message_text LONGTEXT NULL, attachment_url VARCHAR(1500) NULL, attachment_id VARCHAR(255) NULL, attachments_json LONGTEXT NULL, media_mime_type VARCHAR(127) NULL, file_name VARCHAR(255) NULL, status VARCHAR(32) NOT NULL DEFAULT 'received', error_code VARCHAR(64) NULL, error_message TEXT NULL, reply_to_mid VARCHAR(255) NULL, reaction VARCHAR(64) NULL, reaction_actor VARCHAR(16) NULL, page_reaction VARCHAR(64) NULL, quick_reply_payload VARCHAR(500) NULL, quick_replies_json LONGTEXT NULL, payload_json LONGTEXT NULL, message_at DATETIME NOT NULL, created_by VARCHAR(64) NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP, PRIMARY KEY (id), UNIQUE KEY uq_messenger_messages_mid (mid), KEY idx_messenger_messages_contact_time (contact_id, message_at), KEY idx_messenger_messages_status (status)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        if ($this->tableExists('messenger_contacts') && !$this->columnExists('messenger_contacts', 'username')) $this->database->execute('ALTER TABLE messenger_contacts ADD COLUMN username VARCHAR(191) NULL AFTER name');
        if ($this->tableExists('messenger_messages') && !$this->columnExists('messenger_messages', 'page_reaction')) {
            $this->database->execute('ALTER TABLE messenger_messages ADD COLUMN page_reaction VARCHAR(64) NULL AFTER reaction_actor');
            $this->database->execute("UPDATE messenger_messages SET page_reaction = reaction, reaction = NULL, reaction_actor = NULL WHERE reaction_actor = 'page' AND reaction IS NOT NULL AND reaction <> ''");
        }
        if ($this->tableExists('messenger_contacts') && !$this->columnExists('messenger_contacts', 'last_message_direction')) $this->database->execute("ALTER TABLE messenger_contacts ADD COLUMN last_message_direction VARCHAR(16) NULL AFTER last_message_type");
        if ($this->tableExists('messenger_contacts') && !$this->columnExists('messenger_contacts', 'channel')) $this->database->execute("ALTER TABLE messenger_contacts ADD COLUMN channel ENUM('messenger','instagram') NOT NULL DEFAULT 'messenger' AFTER psid");
        if ($this->tableExists('messenger_settings') && !$this->columnExists('messenger_settings', 'instagram_business_account_id')) $this->database->execute('ALTER TABLE messenger_settings ADD COLUMN instagram_business_account_id VARCHAR(64) NULL AFTER page_id');
        if ($this->tableExists('messenger_settings') && !$this->columnExists('messenger_settings', 'instagram_client_business_id')) $this->database->execute('ALTER TABLE messenger_settings ADD COLUMN instagram_client_business_id VARCHAR(64) NULL AFTER instagram_business_account_id');
        if ($this->tableExists('messenger_settings') && !$this->columnExists('messenger_settings', 'instagram_config_id')) $this->database->execute('ALTER TABLE messenger_settings ADD COLUMN instagram_config_id VARCHAR(64) NULL AFTER instagram_client_business_id');
        if ($this->tableExists('messenger_settings') && !$this->columnExists('messenger_settings', 'instagram_access_token')) $this->database->execute('ALTER TABLE messenger_settings ADD COLUMN instagram_access_token TEXT NULL AFTER instagram_business_account_id');
        if ($this->tableExists('messenger_settings') && !$this->columnExists('messenger_settings', 'instagram_auth_type')) $this->database->execute('ALTER TABLE messenger_settings ADD COLUMN instagram_auth_type VARCHAR(24) NULL AFTER instagram_access_token');
        if ($this->tableExists('messenger_settings') && !$this->columnExists('messenger_settings', 'instagram_token_expires_at')) $this->database->execute('ALTER TABLE messenger_settings ADD COLUMN instagram_token_expires_at DATETIME NULL AFTER instagram_auth_type');
        if ($this->tableExists('messenger_settings') && !$this->columnExists('messenger_settings', 'instagram_username')) $this->database->execute('ALTER TABLE messenger_settings ADD COLUMN instagram_username VARCHAR(191) NULL AFTER instagram_business_account_id');
        if ($this->tableExists('messenger_settings') && !$this->columnExists('messenger_settings', 'instagram_subscribed')) $this->database->execute('ALTER TABLE messenger_settings ADD COLUMN instagram_subscribed TINYINT(1) NOT NULL DEFAULT 0 AFTER subscribed');
        if ($this->tableExists('messenger_settings') && !$this->columnExists('messenger_settings', 'webhook_events_received')) $this->database->execute('ALTER TABLE messenger_settings ADD COLUMN webhook_events_received INT NOT NULL DEFAULT 0, ADD COLUMN webhook_events_processed INT NOT NULL DEFAULT 0, ADD COLUMN last_webhook_at DATETIME NULL, ADD COLUMN last_webhook_status VARCHAR(500) NULL');
        @touch($marker);
    }
}
