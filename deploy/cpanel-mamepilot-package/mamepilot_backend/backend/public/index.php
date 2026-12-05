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

require_once dirname(__DIR__) . '/bootstrap.php';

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
            $database = new Database($config);
            $database->useTenantConnection([
                'host' => (string) $resolved['infrastructure']['host'],
                'port' => (int) $resolved['infrastructure']['port'],
                'database' => (string) $resolved['infrastructure']['database_name'],
                'username' => (string) $resolved['infrastructure']['database_username'],
                'password' => (string) ($resolved['infrastructure']['password'] ?? ''),
            ]);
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
