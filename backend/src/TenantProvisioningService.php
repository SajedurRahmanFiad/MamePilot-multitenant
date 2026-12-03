<?php

declare(strict_types=1);

namespace App;

use RuntimeException;

final class TenantProvisioningService
{
    private const STEPS = [
        'reserve_tenant',
        'reserve_domain',
        'create_database',
        'initialize_schema',
        'seed_defaults',
        'create_administrator',
        'create_subscription',
        'health_check',
        'complete',
    ];

    public function __construct(
        private Config $config,
        private PlatformDatabase $platform,
        private Database $database,
    ) {
    }

    public function create(array $input): array
    {
        $name = trim((string) ($input['name'] ?? ''));
        $slug = $this->normalizeSlug((string) ($input['slug'] ?? $name));
        $ownerName = trim((string) ($input['ownerName'] ?? ''));
        $ownerEmail = strtolower(trim((string) ($input['ownerEmail'] ?? '')));
        $ownerPhone = trim((string) ($input['ownerPhone'] ?? ''));
        $password = (string) ($input['ownerPassword'] ?? '');

        if ($name === '' || $slug === '' || $ownerName === '' || $ownerEmail === '' || $ownerPhone === '') {
            throw new RuntimeException('Name, slug, owner name, owner email and owner phone are required.');
        }
        if (!filter_var($ownerEmail, FILTER_VALIDATE_EMAIL)) {
            throw new RuntimeException('Owner email is invalid.');
        }
        if ($password === '' || strlen($password) < 12) {
            throw new RuntimeException('Owner password must contain at least 12 characters.');
        }
        $planId = trim((string) ($input['planId'] ?? ''));
        if ($planId === '' || $this->platform->fetchOne(
            'SELECT id FROM subscription_plans WHERE id = :id AND status = :status LIMIT 1',
            [':id' => $planId, ':status' => 'active']
        ) === null) {
            throw new RuntimeException('Select an active subscription tier before creating the tenant.');
        }
        $trialEnabled = filter_var($input['trialEnabled'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $trialDays = $trialEnabled ? (int) ($input['trialDays'] ?? 14) : 0;
        if ($trialEnabled && ($trialDays < 1 || $trialDays > 365)) {
            throw new RuntimeException('Trial length must be between 1 and 365 days.');
        }
        $input['trialEnabled'] = $trialEnabled;
        $input['trialDays'] = $trialDays;
        $this->assertSlugAvailable($slug);

        $input['ownerPasswordHash'] = password_hash($password, PASSWORD_DEFAULT);
        unset($input['ownerPassword']);
        $tenantId = $this->uuid();
        $jobId = $this->uuid();
        $rootDomain = strtolower(trim((string) $this->config->get('PLATFORM_ROOT_DOMAIN', ''), '.'));
        $hostname = $slug . ($rootDomain !== '' ? '.' . $rootDomain : '');
        if ($rootDomain === '') {
            throw new RuntimeException('PLATFORM_ROOT_DOMAIN is required.');
        }

        $this->platform->transaction(function (\PDO $pdo) use ($tenantId, $jobId, $name, $slug, $ownerName, $ownerEmail, $ownerPhone, $input, $hostname): void {
            $pdo->prepare(
                'INSERT INTO tenants
                 (id, slug, name, business_mode, owner_name, owner_email, owner_phone, status, provisioning_status, timezone, currency, locale)
                 VALUES (:id, :slug, :name, :mode, :owner_name, :owner_email, :owner_phone, :status, :provisioning_status, :timezone, :currency, :locale)'
            )->execute([
                ':id' => $tenantId,
                ':slug' => $slug,
                ':name' => $name,
                ':mode' => trim((string) ($input['businessMode'] ?? 'general_retail')),
                ':owner_name' => $ownerName,
                ':owner_email' => $ownerEmail,
                ':owner_phone' => $ownerPhone,
                ':status' => 'provisioning',
                ':provisioning_status' => 'pending',
                ':timezone' => trim((string) ($input['timezone'] ?? 'Asia/Dhaka')),
                ':currency' => trim((string) ($input['currency'] ?? 'BDT')),
                ':locale' => trim((string) ($input['locale'] ?? 'en')),
            ]);

            $pdo->prepare(
                'INSERT INTO tenant_domains
                 (id, tenant_id, hostname, domain_type, is_primary, status, verification_status, verification_token)
                 VALUES (:id, :tenant_id, :hostname, :domain_type, 1, :status, :verification_status, :token)'
            )->execute([
                ':id' => $this->uuid(),
                ':tenant_id' => $tenantId,
                ':hostname' => $hostname,
                ':domain_type' => 'subdomain',
                ':status' => 'pending',
                ':verification_status' => 'verified',
                ':token' => null,
            ]);

            $pdo->prepare(
                'INSERT INTO provisioning_jobs (id, tenant_id, status, payload_json)
                 VALUES (:id, :tenant_id, :status, :payload)'
            )->execute([
                ':id' => $jobId,
                ':tenant_id' => $tenantId,
                ':status' => 'pending',
                ':payload' => json_encode($input, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            ]);
            foreach (self::STEPS as $step) {
                $pdo->prepare(
                    'INSERT INTO provisioning_steps (job_id, step_key, status) VALUES (:job_id, :step, :status)'
                )->execute([':job_id' => $jobId, ':step' => $step, ':status' => 'pending']);
            }
        });

        TenantContext::set([
            'id' => $tenantId,
            'slug' => $slug,
            'name' => $name,
            'status' => 'provisioning',
            'timezone' => (string) ($input['timezone'] ?? 'Asia/Dhaka'),
            'currency' => (string) ($input['currency'] ?? 'BDT'),
        ], ['hostname' => $hostname]);

        return $this->run($jobId);
    }

    public function run(string $jobId): array
    {
        $job = $this->platform->fetchOne('SELECT * FROM provisioning_jobs WHERE id = :id LIMIT 1', [':id' => $jobId]);
        if (!is_array($job)) throw new RuntimeException('Provisioning job not found.');
        $tenantId = (string) $job['tenant_id'];
        $tenant = $this->platform->fetchOne('SELECT * FROM tenants WHERE id = :id LIMIT 1', [':id' => $tenantId]);
        if (!is_array($tenant)) throw new RuntimeException('Tenant not found.');

        $payload = json_decode((string) ($job['payload_json'] ?? '{}'), true);
        if (!is_array($payload)) $payload = [];

        $this->platform->execute(
            'UPDATE provisioning_jobs SET status = :status, attempt_count = attempt_count + 1, started_at = COALESCE(started_at, UTC_TIMESTAMP()), updated_at = UTC_TIMESTAMP() WHERE id = :id',
            [':id' => $jobId, ':status' => 'running']
        );
        $this->platform->execute(
            'UPDATE tenants SET provisioning_status = :status, status = :tenant_status, updated_at = UTC_TIMESTAMP() WHERE id = :id',
            [':id' => $tenantId, ':status' => 'running', ':tenant_status' => 'provisioning']
        );

        try {
            $this->step($jobId, 'reserve_tenant', 'Tenant identity reserved.', function () use ($tenantId): void {});
            $this->step($jobId, 'reserve_domain', 'Subdomain reserved.', function () use ($tenantId): void {});

            $existingInfrastructure = $this->platform->fetchOne(
                'SELECT * FROM tenant_infrastructure WHERE tenant_id = :tenant_id LIMIT 1',
                [':tenant_id' => $tenantId]
            );
            $databaseName = 'mp_' . preg_replace('/[^a-z0-9]/', '', (string) $tenant['slug']) . '_' . substr(str_replace('-', '', $tenantId), 0, 10);
            $databaseName = substr(strtolower($databaseName), 0, 64);
            $databaseUsername = 'mp_' . substr(hash('sha256', $tenantId), 0, 20);
            $databasePassword = $this->randomSecret(32);
            if (is_array($existingInfrastructure)) {
                $databaseName = (string) ($existingInfrastructure['database_name'] ?? $databaseName);
                $databaseUsername = (string) ($existingInfrastructure['database_username'] ?? $databaseUsername);
                $existingPassword = $this->decryptCredentials((string) ($existingInfrastructure['credentials_encrypted'] ?? ''));
                if ($existingPassword !== '') {
                    $databasePassword = $existingPassword;
                }
            }
            $host = (string) $this->config->get('DB_HOST', '127.0.0.1');
            $port = (int) $this->config->get('DB_PORT', '3306');

            $this->step($jobId, 'create_database', 'Tenant database created.', function () use ($databaseName, $databaseUsername, $databasePassword, $tenantId): void {
                $this->createDatabase($databaseName, $databaseUsername, $databasePassword);
                $encrypted = $this->encryptCredentials(json_encode(['password' => $databasePassword]) ?: '{}');
                $this->platform->execute(
                    'INSERT INTO tenant_infrastructure
                     (tenant_id, host, port, database_name, database_username, credentials_encrypted, storage_prefix, health_status)
                     VALUES (:tenant_id, :host, :port, :database_name, :username, :credentials, :prefix, :health)
                     ON DUPLICATE KEY UPDATE database_name = VALUES(database_name), database_username = VALUES(database_username),
                       credentials_encrypted = VALUES(credentials_encrypted), updated_at = UTC_TIMESTAMP()',
                    [
                        ':tenant_id' => $tenantId,
                        ':host' => (string) $this->config->get('DB_HOST', '127.0.0.1'),
                        ':port' => (int) $this->config->get('DB_PORT', '3306'),
                        ':database_name' => $databaseName,
                        ':username' => $databaseUsername,
                        ':credentials' => $encrypted,
                        ':prefix' => 'tenants/' . $tenantId,
                        ':health' => 'unknown',
                    ]
                );
            });

            $this->database->useTenantConnection([
                'host' => $host,
                'port' => $port,
                'database' => $databaseName,
                'username' => $databaseUsername,
                'password' => $databasePassword,
            ]);

            $this->step($jobId, 'initialize_schema', 'Current tenant schema installed.', function (): void {
                $schemaManager = new SchemaManager($this->config, $this->database);
                $schemaManager->runSqlFile(dirname(__DIR__) . '/database/schema.sql', false);
                $migrationManager = new MigrationManager($this->config, $this->database);
                $migrationManager->run(dirname(__DIR__, 2) . '/migrations');
            });

            $this->step($jobId, 'seed_defaults', 'Default tenant settings initialized.', function (): void {
                $seed = dirname(__DIR__) . '/database/tenant-seed.sql';
                if (is_file($seed)) {
                    (new SchemaManager($this->config, $this->database))->runSqlFile($seed, true);
                }
            });

            $this->step($jobId, 'create_administrator', 'Initial tenant administrator created.', function () use ($tenant, $payload): void {
                $passwordHash = (string) ($payload['ownerPasswordHash'] ?? '');
                if ($passwordHash === '') throw new RuntimeException('Tenant administrator password hash is missing from the provisioning job.');
                $existing = $this->database->fetchOne(
                    'SELECT id, phone, email FROM users WHERE phone = :phone OR email = :email LIMIT 1',
                    [':phone' => (string) $tenant['owner_phone'], ':email' => (string) $tenant['owner_email']]
                );
                if ($existing === null) {
                    $this->database->execute(
                        'INSERT INTO users (id, name, phone, role, email, password_hash, is_system)
                         VALUES (:id, :name, :phone, :role, :email, :password_hash, 1)',
                        [
                            ':id' => $this->uuid(),
                            ':name' => (string) $tenant['owner_name'],
                            ':phone' => (string) $tenant['owner_phone'],
                            ':role' => 'Admin',
                            ':email' => (string) $tenant['owner_email'],
                            ':password_hash' => $passwordHash,
                        ]
                    );
                } elseif (
                    (string) ($existing['phone'] ?? '') !== (string) $tenant['owner_phone']
                    || (string) ($existing['email'] ?? '') !== (string) $tenant['owner_email']
                ) {
                    throw new RuntimeException('A different tenant user already uses the owner phone or email.');
                }
            });

            $this->step($jobId, 'create_subscription', 'Initial subscription created.', function () use ($tenantId, $payload): void {
                $planId = trim((string) ($payload['planId'] ?? ''));
                $plan = $planId !== ''
                    ? $this->platform->fetchOne('SELECT * FROM subscription_plans WHERE id = :id AND status = :status LIMIT 1', [':id' => $planId, ':status' => 'active'])
                    : null;
                if (!is_array($plan)) throw new RuntimeException('Select an active subscription tier before creating the tenant.');
                $trialEnabled = filter_var($payload['trialEnabled'] ?? false, FILTER_VALIDATE_BOOLEAN);
                $trialDays = $trialEnabled ? (int) ($payload['trialDays'] ?? 14) : 0;
                if ($trialEnabled && ($trialDays < 1 || $trialDays > 365)) throw new RuntimeException('Trial length must be between 1 and 365 days.');
                $this->platform->execute(
                    'INSERT INTO tenant_subscriptions (id, tenant_id, plan_id, status, billing_cycle, trial_ends_at, starts_at, feature_overrides_json)
                     VALUES (:id, :tenant_id, :plan_id, :status, :cycle, :trial_ends, UTC_TIMESTAMP(), :features)
                     ON DUPLICATE KEY UPDATE plan_id = VALUES(plan_id), status = VALUES(status), billing_cycle = VALUES(billing_cycle), trial_ends_at = VALUES(trial_ends_at), feature_overrides_json = VALUES(feature_overrides_json), updated_at = UTC_TIMESTAMP()',
                    [
                        ':id' => $this->uuid(),
                        ':tenant_id' => $tenantId,
                        ':plan_id' => (string) $plan['id'],
                        ':status' => $trialDays > 0 ? 'trial' : 'active',
                        ':cycle' => trim((string) ($payload['billingCycle'] ?? 'monthly')),
                        ':trial_ends' => $trialDays > 0 ? gmdate('Y-m-d H:i:s', time() + $trialDays * 86400) : null,
                        ':features' => null,
                    ]
                );
            });

            $this->step($jobId, 'health_check', 'Tenant database health check passed.', function () use ($tenantId): void {
                $row = $this->database->fetchOne('SELECT 1 AS ok');
                if (!is_array($row) || (int) $row['ok'] !== 1) throw new RuntimeException('Tenant database health check failed.');
                $this->platform->execute(
                    'UPDATE tenant_infrastructure SET health_status = :health, last_health_check_at = UTC_TIMESTAMP(), migration_status = :migration WHERE tenant_id = :tenant_id',
                    [':health' => 'healthy', ':migration' => 'current', ':tenant_id' => $tenantId]
                );
            });

            $this->step($jobId, 'complete', 'Provisioning completed.', function () use ($tenantId): void {});

            $this->platform->execute(
                'UPDATE tenants SET status = :status, provisioning_status = :provisioning_status, activated_at = UTC_TIMESTAMP(), updated_at = UTC_TIMESTAMP() WHERE id = :id',
                [':id' => $tenantId, ':status' => 'active', ':provisioning_status' => 'completed']
            );
            $this->platform->execute(
                'UPDATE tenant_domains SET status = :status, activated_at = COALESCE(activated_at, UTC_TIMESTAMP()), updated_at = UTC_TIMESTAMP() WHERE tenant_id = :tenant_id',
                [':status' => 'active', ':tenant_id' => $tenantId]
            );
            $this->platform->execute(
                'UPDATE provisioning_jobs SET status = :status, current_step = :step, completed_at = UTC_TIMESTAMP(), updated_at = UTC_TIMESTAMP(), error_message = NULL WHERE id = :id',
                [':status' => 'completed', ':step' => 'complete', ':id' => $jobId]
            );
            return $this->status($jobId);
        } catch (\Throwable $exception) {
            $this->platform->execute(
                'UPDATE provisioning_jobs SET status = :status, error_message = :error, updated_at = UTC_TIMESTAMP() WHERE id = :id',
                [':status' => 'failed', ':error' => $exception->getMessage(), ':id' => $jobId]
            );
            $this->platform->execute(
                'UPDATE tenants SET provisioning_status = :status, updated_at = UTC_TIMESTAMP() WHERE id = :id',
                [':status' => 'failed', ':id' => $tenantId]
            );
            throw new RuntimeException('Tenant provisioning failed: ' . $exception->getMessage(), 0, $exception);
        } finally {
            TenantContext::clear();
            $this->database->useTenantConnection([]);
        }
    }

    private function step(string $jobId, string $key, string $message, callable $callback): void
    {
        $existing = $this->platform->fetchOne(
            'SELECT status FROM provisioning_steps WHERE job_id = :job_id AND step_key = :step LIMIT 1',
            [':job_id' => $jobId, ':step' => $key]
        );
        if (is_array($existing) && (string) ($existing['status'] ?? '') === 'completed') {
            return;
        }
        $this->platform->execute(
            'UPDATE provisioning_jobs SET current_step = :step, updated_at = UTC_TIMESTAMP() WHERE id = :id',
            [':step' => $key, ':id' => $jobId]
        );
        $this->platform->execute(
            'UPDATE provisioning_steps SET status = :status, started_at = COALESCE(started_at, UTC_TIMESTAMP()), message = :message WHERE job_id = :job_id AND step_key = :step',
            [':status' => 'running', ':message' => $message, ':job_id' => $jobId, ':step' => $key]
        );
        $callback();
        $this->platform->execute(
            'UPDATE provisioning_steps SET status = :status, completed_at = UTC_TIMESTAMP(), message = :message WHERE job_id = :job_id AND step_key = :step',
            [':status' => 'completed', ':message' => $message, ':job_id' => $jobId, ':step' => $key]
        );
    }

    public function status(string $jobId): array
    {
        $job = $this->platform->fetchOne('SELECT * FROM provisioning_jobs WHERE id = :id LIMIT 1', [':id' => $jobId]);
        if (is_array($job)) {
            unset($job['payload_json']);
        }
        $steps = $this->platform->fetchAll(
            'SELECT step_key, status, message, retry_count, started_at, completed_at
             FROM provisioning_steps WHERE job_id = :job_id ORDER BY id ASC',
            [':job_id' => $jobId]
        );
        return ['job' => $job, 'steps' => $steps];
    }

    private function assertSlugAvailable(string $slug): void
    {
        $reserved = ['admin', 'api', 'auth', 'connect', 'mail', 'support', 'status', 'www', 'assets', 'static'];
        if (in_array($slug, $reserved, true)) throw new RuntimeException('This subdomain is reserved.');
        if ($this->platform->fetchOne('SELECT id FROM tenants WHERE slug = :slug LIMIT 1', [':slug' => $slug]) !== null) {
            throw new RuntimeException('This subdomain is already in use.');
        }
    }

    private function normalizeSlug(string $value): string
    {
        $value = strtolower(trim($value));
        $value = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $value) ?: $value;
        $value = preg_replace('/[^a-z0-9]+/', '-', $value) ?? '';
        return trim(preg_replace('/-+/', '-', $value) ?? '', '-');
    }

    private function createDatabase(string $databaseName, string $username, string $password): void
    {
        if (!preg_match('/^[a-zA-Z0-9_]{1,64}$/', $databaseName) || !preg_match('/^[a-zA-Z0-9_]{1,32}$/', $username)) {
            throw new RuntimeException('Invalid generated database identifier.');
        }
        $pdo = $this->database->connectServer();
        $pdo->exec('CREATE DATABASE IF NOT EXISTS `' . str_replace('`', '``', $databaseName) . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
        $host = (string) $this->config->get('DB_TENANT_USER_HOST', 'localhost');
        $escapedUser = str_replace("'", "''", $username);
        $escapedHost = str_replace("'", "''", $host);
        $escapedPassword = str_replace("'", "''", $password);
        $pdo->exec("CREATE USER IF NOT EXISTS '{$escapedUser}'@'{$escapedHost}' IDENTIFIED BY '{$escapedPassword}'");
        $pdo->exec("ALTER USER '{$escapedUser}'@'{$escapedHost}' IDENTIFIED BY '{$escapedPassword}'");
        $pdo->exec("GRANT ALL PRIVILEGES ON `{$databaseName}`.* TO '{$escapedUser}'@'{$escapedHost}'");
        $pdo->exec('FLUSH PRIVILEGES');
    }

    private function encryptCredentials(string $json): string
    {
        $key = (string) $this->config->get('PLATFORM_CREDENTIALS_KEY', '');
        if ($key === '' || !extension_loaded('openssl')) {
            throw new RuntimeException('PLATFORM_CREDENTIALS_KEY and the PHP OpenSSL extension are required to provision tenants.');
        }
        $keyBytes = hash('sha256', $key, true);
        $nonce = random_bytes(12);
        $tag = '';
        $ciphertext = openssl_encrypt($json, 'aes-256-gcm', $keyBytes, OPENSSL_RAW_DATA, $nonce, $tag);
        if ($ciphertext === false || strlen($tag) !== 16) {
            throw new RuntimeException('Tenant database credentials could not be encrypted.');
        }
        return 'v2:' . base64_encode($nonce . $tag . $ciphertext);
    }

    private function decryptCredentials(string $encrypted): string
    {
        if (!str_starts_with($encrypted, 'v2:') || !extension_loaded('openssl')) {
            return '';
        }
        $key = (string) $this->config->get('PLATFORM_CREDENTIALS_KEY', '');
        if ($key === '') return '';
        $raw = base64_decode(substr($encrypted, 3), true);
        if ($raw === false || strlen($raw) < 29) return '';
        $nonce = substr($raw, 0, 12);
        $tag = substr($raw, 12, 16);
        $ciphertext = substr($raw, 28);
        $plaintext = openssl_decrypt($ciphertext, 'aes-256-gcm', hash('sha256', $key, true), OPENSSL_RAW_DATA, $nonce, $tag);
        $decoded = json_decode($plaintext === false ? '' : $plaintext, true);
        return is_array($decoded) ? (string) ($decoded['password'] ?? '') : '';
    }

    private function randomSecret(int $length): string
    {
        return rtrim(strtr(base64_encode(random_bytes($length)), '+/', '-_'), '=');
    }

    private function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        $hex = bin2hex($bytes);
        return substr($hex, 0, 8) . '-' . substr($hex, 8, 4) . '-' . substr($hex, 12, 4) . '-' . substr($hex, 16, 4) . '-' . substr($hex, 20);
    }
}
