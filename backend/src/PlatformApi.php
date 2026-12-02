<?php

declare(strict_types=1);

namespace App;

use RuntimeException;

final class PlatformApi
{
    private ?string $actorId = null;

    public function __construct(
        private Config $config,
        private PlatformDatabase $platform,
        private PlatformAuth $auth,
        private TenantProvisioningService $provisioning,
    ) {
    }

    public function platformLogin(array $payload): array
    {
        $email = strtolower(trim((string) ($payload['email'] ?? '')));
        $password = (string) ($payload['password'] ?? '');
        if ($email === '' || $password === '') throw new RuntimeException('Email and password are required.');
        $admin = $this->platform->fetchOne(
            'SELECT * FROM platform_administrators WHERE email = :email AND deleted_at IS NULL LIMIT 1',
            [':email' => $email]
        );
        if (!is_array($admin) || (string) ($admin['status'] ?? '') !== 'active') {
            return ['admin' => null, 'error' => 'Invalid credentials'];
        }
        if (!password_verify($password, (string) $admin['password_hash'])) {
            return ['admin' => null, 'error' => 'Invalid credentials'];
        }
        $this->platform->execute(
            'UPDATE platform_administrators SET last_login_at = UTC_TIMESTAMP(), updated_at = UTC_TIMESTAMP() WHERE id = :id',
            [':id' => $admin['id']]
        );
        return [
            'admin' => ['id' => $admin['id'], 'name' => $admin['name'], 'email' => $admin['email'], 'role' => $admin['role']],
            'token' => $this->auth->issueToken($admin),
            'error' => null,
        ];
    }

    public function platformBootstrap(array $payload = []): array
    {
        $admin = $this->authorize();
        return [
            'admin' => ['id' => $admin['id'], 'name' => $admin['name'], 'email' => $admin['email'], 'role' => $admin['role']],
        ];
    }

    public function platformOverview(array $payload = []): array
    {
        $this->authorize();
        $counts = $this->platform->fetchOne(
            "SELECT
              (SELECT COUNT(*) FROM tenants WHERE deleted_at IS NULL) AS tenants,
              (SELECT COUNT(*) FROM tenants WHERE status = 'active') AS active_tenants,
              (SELECT COUNT(*) FROM tenants WHERE provisioning_status = 'failed') AS failed_tenants,
              (SELECT COUNT(*) FROM tenant_domains WHERE status = 'active') AS active_domains,
              (SELECT COUNT(*) FROM provisioning_jobs WHERE status = 'running') AS running_jobs"
        ) ?? [];
        $recent = $this->platform->fetchAll(
            'SELECT t.id, t.slug, t.name, t.status, t.provisioning_status, t.created_at,
                    d.hostname
             FROM tenants t
             LEFT JOIN tenant_domains d ON d.tenant_id = t.id AND d.is_primary = 1
             WHERE t.deleted_at IS NULL
             ORDER BY t.created_at DESC LIMIT 10'
        );
        return ['counts' => $counts, 'recentTenants' => $recent];
    }

    public function createTenant(array $payload): array
    {
        $this->authorize();
        $result = $this->provisioning->create($payload);
        $tenantId = (string) (($result['job']['tenant_id'] ?? '') ?: '');
        $tenant = $tenantId !== ''
            ? $this->platform->fetchOne('SELECT t.*, d.hostname FROM tenants t LEFT JOIN tenant_domains d ON d.tenant_id = t.id AND d.is_primary = 1 WHERE t.id = :id LIMIT 1', [':id' => $tenantId])
            : null;
        $this->audit('create_tenant', $tenantId, ['slug' => $tenant['slug'] ?? null]);
        return ['tenant' => $tenant, 'provisioning' => $result];
    }

    public function listTenants(array $payload): array
    {
        $this->authorize();
        $search = '%' . strtolower(trim((string) ($payload['search'] ?? ''))) . '%';
        $rows = $this->platform->fetchAll(
            'SELECT t.*, d.hostname, i.database_name, i.health_status, i.database_size_bytes,
                    s.status AS subscription_status, s.trial_ends_at, s.ends_at
             FROM tenants t
             LEFT JOIN tenant_domains d ON d.tenant_id = t.id AND d.is_primary = 1
             LEFT JOIN tenant_infrastructure i ON i.tenant_id = t.id
             LEFT JOIN tenant_subscriptions s ON s.tenant_id = t.id
             WHERE t.deleted_at IS NULL
               AND (:search = \'%%\' OR LOWER(t.name) LIKE :search_name OR LOWER(t.slug) LIKE :search_slug OR LOWER(COALESCE(d.hostname, \'\')) LIKE :search_domain)
             ORDER BY t.created_at DESC LIMIT 100',
            [
                ':search' => $search,
                ':search_name' => $search,
                ':search_slug' => $search,
                ':search_domain' => $search,
            ]
        );
        return ['tenants' => $rows];
    }

    public function tenantProvisioningStatus(array $payload): array
    {
        $this->authorize();
        $jobId = trim((string) ($payload['jobId'] ?? ''));
        if ($jobId === '') throw new RuntimeException('jobId is required.');
        return $this->provisioning->status($jobId);
    }

    public function retryTenantProvisioning(array $payload): array
    {
        $this->authorize();
        $tenantId = trim((string) ($payload['tenantId'] ?? ''));
        if ($tenantId === '') throw new RuntimeException('tenantId is required.');
        $job = $this->platform->fetchOne(
            'SELECT * FROM provisioning_jobs WHERE tenant_id = :tenant_id ORDER BY created_at DESC LIMIT 1',
            [':tenant_id' => $tenantId]
        );
        if (!is_array($job)) throw new RuntimeException('Provisioning job not found.');
        $result = $this->provisioning->run((string) $job['id']);
        $this->audit('retry_tenant_provisioning', $tenantId);
        return $result;
    }

    public function suspendTenant(array $payload): array
    {
        $this->authorize();
        $tenantId = trim((string) ($payload['tenantId'] ?? ''));
        if ($tenantId === '') throw new RuntimeException('tenantId is required.');
        $reason = trim((string) ($payload['reason'] ?? 'Suspended by platform administrator'));
        $this->platform->execute(
            'UPDATE tenants SET status = :status, suspended_at = UTC_TIMESTAMP(), suspension_reason = :reason, updated_at = UTC_TIMESTAMP() WHERE id = :id',
            [':status' => 'suspended', ':reason' => $reason, ':id' => $tenantId]
        );
        $this->audit('suspend_tenant', $tenantId, ['reason' => $reason]);
        return ['ok' => true];
    }

    public function activateTenant(array $payload): array
    {
        $this->authorize();
        $tenantId = trim((string) ($payload['tenantId'] ?? ''));
        if ($tenantId === '') throw new RuntimeException('tenantId is required.');
        $this->platform->execute(
            'UPDATE tenants SET status = :status, suspended_at = NULL, suspension_reason = NULL, activated_at = COALESCE(activated_at, UTC_TIMESTAMP()), updated_at = UTC_TIMESTAMP() WHERE id = :id',
            [':status' => 'active', ':id' => $tenantId]
        );
        $this->audit('activate_tenant', $tenantId);
        return ['ok' => true];
    }

    public function listPlans(array $payload = []): array
    {
        $this->authorize();
        return ['plans' => $this->platform->fetchAll('SELECT * FROM subscription_plans WHERE status = :status ORDER BY created_at ASC', [':status' => 'active'])];
    }

    public function listSubscriptionPlans(array $payload = []): array
    {
        return $this->listPlans($payload);
    }

    private function audit(string $action, string $tenantId = '', array $details = []): void
    {
        $id = bin2hex(random_bytes(16));
        $this->platform->execute(
            'INSERT INTO platform_audit_logs (id, actor_type, actor_id, action, tenant_id, ip_address, details_json)
             VALUES (:id, :actor_type, :actor_id, :action, :tenant_id, :ip, :details)',
            [
                ':id' => $id,
                ':actor_type' => 'platform_administrator',
                ':actor_id' => $this->actorId,
                ':action' => $action,
                ':tenant_id' => $tenantId !== '' ? $tenantId : null,
                ':ip' => $_SERVER['REMOTE_ADDR'] ?? null,
                ':details' => json_encode($details, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            ]
        );
    }

    private function authorize(): array
    {
        $admin = $this->auth->requireAdmin();
        $this->actorId = (string) $admin['id'];
        return $admin;
    }
}
