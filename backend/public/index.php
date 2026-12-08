<?php

declare(strict_types=1);

use App\Auth;
use App\ApiException;
use App\AutoCallApi;
use App\BusinessGrowthApi;
use App\BusinessActionDispatcher;
use App\Config;
use App\CourierApi;
use App\CourierStatusRequestScheduler;
use App\Database;
use App\DataManagementApi;
use App\DeveloperUpdateApi;
use App\ExternalDataApi;
use App\FeatureAccess;
use App\GitUpdateDispatcher;
use App\Http;
use App\MasterDataApi;
use App\MetaAdsApi;
use App\MessengerApi;
use App\LeadApi;
use App\OperationsApi;
use App\OrderPostCreateEffects;
use App\WhatsAppApi;
use App\WooCommerceApi;
use App\UpdateScheduler;
use App\PlatformDatabase;
use App\PlatformAuth;
use App\PlatformApi;
use App\TenantResolver;
use App\TenantContext;
use App\TenantProvisioningService;
use App\TenantOnboardingPolicy;

require_once dirname(__DIR__) . '/bootstrap.php';

// The VPS serves the frontend and central API from /api/. Route Meta's
// verification/event callbacks before the normal action-based API router.
$requestPath = parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
if (in_array($requestPath, ['/api/messenger-webhook.php', '/messenger-webhook.php'], true)) {
    require __DIR__ . '/messenger-webhook.php';
    exit;
}
if (in_array($requestPath, ['/api/whatsapp-webhook.php', '/whatsapp-webhook.php'], true)) {
    require __DIR__ . '/whatsapp-webhook.php';
    exit;
}

if (Http::method() === 'OPTIONS') {
    Http::ok(['ok' => true]);
    exit;
}

try {
    $body = Http::jsonBody();
    $action = trim((string) ($_GET['action'] ?? $body['action'] ?? ''));
    $externalApiRequest = ExternalDataApi::matchesPath(Http::path());
    if ($action === '' && !$externalApiRequest) {
        Http::error(400, 'Missing action.');
        exit;
    }

    $payload = $body;
    unset($payload['action']);
    foreach ($_GET as $key => $value) {
        if ($key === 'action') {
            continue;
        }
        $payload[$key] = $value;
    }

    $config = Config::load(dirname(__DIR__, 2));
    $centralMode = (bool) filter_var($config->get('CENTRAL_MODE_ENABLED', 'false'), FILTER_VALIDATE_BOOLEAN);
    if ($centralMode) {
        $platformDatabase = new PlatformDatabase($config);
        $platformAuth = new PlatformAuth($config, $platformDatabase);
        $platformActionPrefix = str_starts_with($action, 'platform') || in_array($action, [
            'createTenant',
            'listTenants',
            'tenantProvisioningStatus',
            'retryTenantProvisioning',
            'suspendTenant',
            'activateTenant',
            'deleteTenant',
            'listDomains',
            'listSubscriptionPlans',
            'saveSubscriptionPlan',
            'fetchPlatformSharedSettings',
            'savePlatformSharedSetting',
            'discoverPlatformLlmModels',
            'runPlatformTenantDeveloperAction',
            'runPlatformTenantDeveloperRest',
            'updatePlatformDeveloperAccount',
            'listCentralNotifications',
            'createCentralNotification',
            'setCentralNotificationStatus',
            'centralNotificationRecipients',
        ], true);
        $resolver = new TenantResolver($config, $platformDatabase);
        $hostname = TenantResolver::requestHostname();

        if ($platformActionPrefix || $resolver->isPlatformHostname($hostname)) {
            if (!isset($database)) {
                $database = new Database($config);
            }
            $provisioning = new TenantProvisioningService($config, $platformDatabase, $database);
            $platformApi = new PlatformApi($config, $platformDatabase, $platformAuth, $provisioning);
            if ($action === 'health') {
                Http::ok(['ok' => true, 'centralDb' => $platformDatabase->fetchOne('SELECT 1 AS ok')]);
                exit;
            }
            if ($platformActionPrefix) {
                if (method_exists($platformApi, $action)) {
                    Http::ok($platformApi->{$action}($payload));
                    exit;
                }
                Http::error(404, 'Unknown platform action.');
                exit;
            }
            Http::error(404, 'Unknown platform action.');
            exit;
        } else {
            $resolved = $resolver->resolveForHostname($hostname);
            if (!is_array($resolved)) {
                Http::error(404, 'Unknown tenant domain.');
                exit;
            }
            TenantContext::set($resolved['tenant'], $resolved['domain']);
            if ($action === 'serveTenantUpload') {
                \App\TenantUploadResponse::serve((string) ($payload['path'] ?? ''));
            }
            $database = new Database($config);
            $database->useTenantConnection([
                'host' => (string) $resolved['infrastructure']['host'],
                'port' => (int) $resolved['infrastructure']['port'],
                'database' => (string) $resolved['infrastructure']['database_name'],
                'username' => (string) $resolved['infrastructure']['database_username'],
                'password' => (string) ($resolved['infrastructure']['password'] ?? ''),
            ]);
            if ($action === 'serveMessengerAudio') {
                \App\MessengerAudioResponse::serve($database, $config, $payload);
            }
        }
    }
    try {
        (new UpdateScheduler($config))->ensureInstalledIfDue();
    } catch (Throwable $exception) {
        error_log('MamePilot automatic update cron self-heal failed: ' . $exception->getMessage());
    }
    if (!isset($database)) {
        $database = new Database($config);
    }
    $auth = new Auth($config, $database);
    if ($centralMode && in_array($action, ['tenantOnboardingStatus', 'createFirstTenantAdmin'], true)) {
        $tenantId = TenantContext::tenantId();
        if ($tenantId === null) throw new RuntimeException('Tenant onboarding is only available on a tenant domain.');
        if ($action === 'tenantOnboardingStatus') {
            $lockName = 'mamepilot-onboarding-' . substr(hash('sha256', $tenantId), 0, 40);
            $lock = $database->fetchOne('SELECT GET_LOCK(:name, 10) AS acquired', [':name' => $lockName]);
            if ((int) ($lock['acquired'] ?? 0) !== 1) throw new RuntimeException('Workspace setup is busy. Please try again.');
            try {
                $setupRequired = TenantOnboardingPolicy::setupRequired($database);
                if ($setupRequired) {
                    // Retire the hidden bootstrap Admin created by older provisioning.
                    $legacyAdmins = $database->fetchAll("SELECT id FROM users WHERE deleted_at IS NULL AND COALESCE(is_system, 0) = 1 AND role = 'Admin'");
                    foreach ($legacyAdmins as $legacyAdmin) {
                        $legacyId = (string) $legacyAdmin['id'];
                        $database->execute('UPDATE users SET phone = :phone, deleted_at = UTC_TIMESTAMP(), updated_at = UTC_TIMESTAMP() WHERE id = :id', [
                            ':phone' => 'retired-' . substr(hash('sha256', $legacyId), 0, 48),
                            ':id' => $legacyId,
                        ]);
                    }
                }
            } finally {
                $database->fetchOne('SELECT RELEASE_LOCK(:name)', [':name' => $lockName]);
            }
            Http::ok(['setupRequired' => $setupRequired]);
            exit;
        }
        if (!TenantOnboardingPolicy::setupRequired($database)) throw new RuntimeException('This workspace has already been set up. Please sign in.');
        $name = trim((string) ($payload['name'] ?? ''));
        $phone = trim((string) ($payload['phone'] ?? ''));
        $password = (string) ($payload['password'] ?? '');
        $email = strtolower(trim((string) ($payload['email'] ?? '')));
        if ($name === '' || !preg_match('/^[0-9+() -]{7,32}$/', $phone)) throw new RuntimeException('Enter your name and a valid phone number.');
        if ($password === '') throw new RuntimeException('Enter a password.');
        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) throw new RuntimeException('Enter a valid email address.');
        $image = '/uploads/Empty_avatar.png';
        $imageData = (string) ($payload['imageData'] ?? '');
        if ($imageData !== '') {
            if (!preg_match('/^data:image\/(jpeg|png|webp);base64,([A-Za-z0-9+\/=\r\n]+)$/i', $imageData, $matches)) throw new RuntimeException('Upload a JPEG, PNG, or WebP profile photo.');
            $bytes = base64_decode(preg_replace('/\s+/', '', $matches[2]), true);
            $size = $bytes === false ? false : @getimagesizefromstring($bytes);
            if ($bytes === false || strlen($bytes) > 4 * 1024 * 1024 || $size === false) throw new RuntimeException('The profile photo is invalid or exceeds 4 MB.');
            $mime = (string) (new finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
            $extension = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'][$mime] ?? null;
            if ($extension === null) throw new RuntimeException('Upload a JPEG, PNG, or WebP profile photo.');
            $project = dirname(__DIR__, 2);
            $public = trim((string) ($_SERVER['DOCUMENT_ROOT'] ?? ''));
            if ($public === '' || !is_dir($public)) $public = $project . DIRECTORY_SEPARATOR . 'public';
            $tenantUploadScope = substr(hash('sha256', $tenantId), 0, 24);
            $directory = rtrim($public, '/\\') . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'tenants' . DIRECTORY_SEPARATOR . $tenantUploadScope . DIRECTORY_SEPARATOR . 'profiles';
            if (!is_dir($directory) && !mkdir($directory, 0755, true) && !is_dir($directory)) throw new RuntimeException('Could not create the profile photo folder.');
            $filename = bin2hex(random_bytes(16)) . '.' . $extension;
            if (file_put_contents($directory . DIRECTORY_SEPARATOR . $filename, $bytes, LOCK_EX) === false) throw new RuntimeException('Could not save the profile photo.');
            $image = '/uploads/tenants/' . $tenantUploadScope . '/profiles/' . $filename;
        }
        $pdo = $database->connect();
        $lockName = 'mamepilot-onboarding-' . substr(hash('sha256', $tenantId), 0, 40);
        $lock = $database->fetchOne('SELECT GET_LOCK(:name, 10) AS acquired', [':name' => $lockName]);
        if ((int) ($lock['acquired'] ?? 0) !== 1) throw new RuntimeException('Workspace setup is busy. Please try again.');
        $onboardingResponse = null;
        try {
            if (!TenantOnboardingPolicy::setupRequired($database)) throw new RuntimeException('This workspace has already been set up. Please sign in.');
            // Older provisioning created a hidden system Admin before onboarding existed.
            // Retire those bootstrap accounts so the workspace owner can establish their own login.
            $legacyAdmins = $database->fetchAll("SELECT id FROM users WHERE deleted_at IS NULL AND COALESCE(is_system, 0) = 1 AND role = 'Admin'");
            foreach ($legacyAdmins as $legacyAdmin) {
                $legacyId = (string) $legacyAdmin['id'];
                $database->execute('UPDATE users SET phone = :phone, deleted_at = UTC_TIMESTAMP(), updated_at = UTC_TIMESTAMP() WHERE id = :id', [
                    ':phone' => 'retired-' . substr(hash('sha256', $legacyId), 0, 48),
                    ':id' => $legacyId,
                ]);
            }
            $user = ['id' => bin2hex(random_bytes(16)), 'name' => $name, 'phone' => $phone, 'role' => 'Admin', 'email' => $email !== '' ? $email : null, 'image' => $image, 'password_hash' => password_hash($password, PASSWORD_DEFAULT)];
            $database->execute('INSERT INTO users (id, name, phone, role, email, image, password_hash, is_system) VALUES (:id, :name, :phone, :role, :email, :image, :password_hash, 0)', [':id' => $user['id'], ':name' => $name, ':phone' => $phone, ':role' => 'Admin', ':email' => $user['email'], ':image' => $image, ':password_hash' => $user['password_hash']]);
            $pdoPlatform = new PlatformDatabase($config);
            $pdoPlatform->execute('UPDATE tenants SET owner_name = :name, owner_phone = :phone, owner_email = :email WHERE id = :id AND deleted_at IS NULL', [':name' => $name, ':phone' => $phone, ':email' => $user['email'], ':id' => $tenantId]);
            $onboardingResponse = ['user' => ['id' => $user['id'], 'name' => $name, 'phone' => $phone, 'role' => 'Admin', 'image' => $image], 'token' => $auth->issueToken($user)];
        } finally {
            $database->fetchOne('SELECT RELEASE_LOCK(:name)', [':name' => $lockName]);
        }
        Http::ok($onboardingResponse ?? ['ok' => true]);
        exit;
    }
    if ($externalApiRequest) {
        $response = (new ExternalDataApi($database, $auth, $config))->handleRequest(
            Http::method(),
            Http::path(),
            $_GET,
            $body
        );
        if ($response === null) {
            Http::error(404, 'Unknown external API route.');
            exit;
        }
        Http::respond($response['status'], $response['body']);
        exit;
    }

    $recurringScheduler = new \App\RecurringTransactionScheduler($database, $auth, $config);
    register_shutdown_function(static function () use ($recurringScheduler): void {
        $recurringScheduler->triggerIfNeeded();
    });
    $courierScheduler = new CourierStatusRequestScheduler($database, $config);
    register_shutdown_function(static function () use ($courierScheduler): void {
        $courierScheduler->triggerIfNeeded();
    });
    $woocommerceProductSyncScheduler = new \App\WooCommerceProductSyncScheduler($database, $config);
    register_shutdown_function(static function () use ($woocommerceProductSyncScheduler): void {
        $woocommerceProductSyncScheduler->triggerIfNeeded();
    });
    $serviceLifecycle = new \App\ServiceLifecycle($database, $config);
    $featureAccess = new FeatureAccess($database, $auth);
    $dispatcher = new BusinessActionDispatcher($database, $auth, $config);
    $master = $dispatcher->master();
    $operations = $dispatcher->operations();
    $metaAds = $dispatcher->metaAds();

    if ($action === 'health') {
        Http::ok([
            'ok' => true,
            'time' => gmdate('c'),
            'db' => $database->fetchOne('SELECT 1 AS ok'),
        ]);
        exit;
    }

    if ($action === 'metaAdsOAuthCallback') {
        $metaAds->redirectAfterOAuth($payload);
        exit;
    }

    if ($action === 'triggerGitUpdate') {
        $auth->requireUser();
        Http::ok((new GitUpdateDispatcher($config))->dispatch());
        exit;
    }

    if ($action === 'getDeveloperUpdateSettings' || $action === 'setDeveloperAutoUpdate' || $action === 'runDeveloperUpdate') {
        $updateApi = new DeveloperUpdateApi($config, $auth, dirname(__DIR__, 2));
        $result = match ($action) {
            'getDeveloperUpdateSettings' => $updateApi->fetchSettings(),
            'setDeveloperAutoUpdate' => $updateApi->setAutoUpdate($payload),
            'runDeveloperUpdate' => $updateApi->runManualUpdate(),
        };
        Http::ok($result);
        exit;
    }

    $serviceLifecycle->assertActionAllowed($action);
    $featureAccess->assertActionAllowed($action, $payload);

    if ($action === 'streamAgentRunEvents') {
        $master->streamAgentRunEvents($payload);
        exit;
    }

    if ($action === 'batchUpdateSettings') {
        $updates = is_array($payload['updates'] ?? null) ? $payload['updates'] : $payload;
        if (isset($updates['courier']) && is_array($updates['courier'])) {
            $featureAccess->assertActionAllowed('updateCourierSettings', $updates['courier']);
        }
        if (isset($updates['permissions'])) {
            $featureAccess->assertActionAllowed('updatePermissionsSettings', []);
        }
        $walletPayload = $updates['wallet'] ?? (isset($updates['payroll']) ? [
            'unitAmount' => $updates['payroll']['unitAmount'] ?? null,
            'unitAmountType' => $updates['payroll']['unitAmountType'] ?? null,
            'countedStatuses' => $updates['payroll']['countedStatuses'] ?? null,
        ] : null);

        Http::ok([
            'company' => isset($updates['company']) ? $master->updateCompanySettings($updates['company']) : $master->fetchCompanySettings(),
            'order' => isset($updates['order']) ? $master->updateOrderSettings($updates['order']) : $master->fetchOrderSettings(),
            'invoice' => isset($updates['invoice']) ? $master->updateInvoiceSettings($updates['invoice']) : $master->fetchInvoiceSettings(),
            'defaults' => isset($updates['defaults']) ? $master->updateSystemDefaults($updates['defaults']) : $master->fetchSystemDefaults(),
            'courier' => isset($updates['courier']) ? $master->updateCourierSettings($updates['courier']) : $master->fetchCourierSettings(),
            'permissions' => isset($updates['permissions']) ? $master->updatePermissionsSettings($updates['permissions']) : $master->fetchPermissionsSettings(),
            'wallet' => $walletPayload !== null ? $operations->updateWalletSettings($walletPayload) : $operations->fetchWalletSettings(),
        ]);
        exit;
    }

    if ($dispatcher->hasAction($action)) {
        Http::ok($dispatcher->dispatch($action, $payload));
        exit;
    }

    Http::error(404, 'Unknown action.');
} catch (ApiException $exception) {
    Http::error(
        $exception->httpStatus(),
        Http::safeErrorMessage($exception->getMessage()),
        array_merge(['code' => $exception->errorCode()], $exception->extra())
    );
} catch (Throwable $exception) {
    Http::unexpectedError($exception);
}
