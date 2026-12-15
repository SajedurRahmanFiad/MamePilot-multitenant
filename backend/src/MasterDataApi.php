<?php
declare(strict_types=1);

namespace App;

use RuntimeException;
use Throwable;

final class MasterDataApi extends BaseService
{
    private ?PlatformDatabase $platformDatabase;
    private bool $capabilitySettingsRuntimeSchemaChecked = false;
    private bool $centralTenantPriceOverrideSchemaChecked = false;
    private ?bool $batchesTableExists = null;
    /** @var array<int, array{id: string, name: string, phone: string, email: ?string}>|null */
    private ?array $sharedDeveloperAccounts = null;

    private const MAINTENANCE_DEFAULT_IMAGE_URL = '/uploads/Rat_avatar.png';
    private const MAINTENANCE_DEFAULT_CAPTION = 'A mouse is stuck in your server';
    private const MAINTENANCE_DEFAULT_SUBTITLE = 'Mame is actively chasing him with a piece of cheese to get it back to make the server work again.';
    private const MAINTENANCE_DEFAULT_EXPLANATION = "Some new updates are in progress. For the sake of safety and security, the server is currently turned off. You'll be able to access the app again as soon as the update is complete.";
    private const SUB_CAPABILITY_PARENTS = [
        'hr_management' => 'human_resources',
        'payroll' => 'human_resources',
        'accounts' => 'banking',
        'transactions' => 'banking',
        'transfer' => 'banking',
        'steadfast_courier' => 'courier_automation',
        'carrybee_courier' => 'courier_automation',
        'paperfly_courier' => 'courier_automation',
        'pathao_courier' => 'courier_automation',
        'recycle_bin' => 'recycle_bin_undoer',
        'undoer' => 'recycle_bin_undoer',
        'batch_management' => 'inventory',
    ];

    public function __construct(Database $database, Auth $auth, Config $config, ?PlatformDatabase $platformDatabase = null)
    {
        parent::__construct($database, $auth, $config);
        $this->platformDatabase = $platformDatabase;
    }

    private function platformDatabase(): PlatformDatabase
    {
        return $this->platformDatabase ??= new PlatformDatabase($this->config);
    }

    private function appendEncodedTextFilter(
        string &$where,
        array &$bindings,
        string $column,
        string $value,
        string $bindingName,
        bool $negative = false
    ): void {
        if ($value === '') return;

        $prefix = '__mp_filter_v1__:';
        $contains = false;
        if (str_starts_with($value, $prefix)) {
            $payload = substr($value, strlen($prefix));
            $separator = strpos($payload, ':');
            $mode = $separator === false ? '' : substr($payload, 0, $separator);
            if ($separator !== false && in_array($mode, ['equals', 'contains'], true)) {
                $value = rawurldecode(substr($payload, $separator + 1));
                $contains = $mode === 'contains';
            }
        } else {
            // Backward compatibility for navigation state created before tagged filters.
            $contains = strlen($value) >= 2 && str_starts_with($value, '%') && str_ends_with($value, '%');
            if ($contains) {
                $value = substr($value, 1, -1);
            }
        }
        if (!$contains) {
            $where .= " AND COALESCE({$column}, '') " . ($negative ? '<>' : '=') . " :{$bindingName}";
            $bindings[':' . $bindingName] = $this->normalizeUnicodeString($value);
            return;
        }

        $escaped = str_replace(['=', '%', '_'], ['==', '=%', '=_'], $this->normalizeUnicodeString($value));
        $where .= " AND COALESCE({$column}, '') " . ($negative ? 'NOT LIKE' : 'LIKE') . " :{$bindingName} ESCAPE '='";
        $bindings[':' . $bindingName] = '%' . $escaped . '%';
    }

    public function me(array $params = []): array
    {
        return $this->mapTenantUser($this->currentUser());
    }

    public function bootstrapSession(array $params = []): array
    {
        return [
            'user' => $this->mapTenantUser($this->currentUser()),
            'permissions' => $this->buildPermissionsSettingsPayload(),
            'capabilities' => $this->fetchCapabilitySettings(),
        ];
    }

    /** Return the canonical platform profile for the tenant's local developer shadow user. */
    private function mapTenantUser(array $row): array
    {
        $user = $this->mapUser($row);
        $userId = (string) ($row['id'] ?? '');
        if (!str_starts_with($userId, 'platform-dev-')) return $user;

        try {
            if ($this->sharedDeveloperAccounts === null) {
                $this->sharedDeveloperAccounts = $this->platformDatabase()->fetchAll(
                    'SELECT id, name, phone, email FROM platform_administrators WHERE deleted_at IS NULL AND role = :role',
                    [':role' => 'super_admin']
                );
            }
            foreach ($this->sharedDeveloperAccounts as $account) {
                $expectedId = 'platform-dev-' . substr(hash('sha256', (string) $account['id']), 0, 48);
                if (!hash_equals($expectedId, $userId)) continue;
                $user['name'] = (string) ($account['name'] ?? $user['name']);
                $user['phone'] = (string) ($account['phone'] ?? $user['phone']);
                $user['email'] = $account['email'] ?? null;
                break;
            }
        } catch (Throwable) {
            // Keep the local shadow profile if central profile lookup is temporarily unavailable.
        }

        return $user;
    }

    public function loginUser(array $params): array
    {
        $phone = trim((string) ($params['phone'] ?? ''));
        $password = (string) ($params['password'] ?? '');
        if ($phone === '' || $password === '') {
            return ['user' => null, 'error' => 'Phone and password are required.'];
        }

        $row = null;
        $tenantUser = null;
        $sharedAdminFound = false;
        $centralMode = TenantContext::tenantId() !== null && filter_var($this->config->get('CENTRAL_MODE_ENABLED', 'false'), FILTER_VALIDATE_BOOLEAN);
        if ($centralMode) {
            $tenantUser = $this->database->fetchOne(
                'SELECT * FROM users WHERE phone = :phone AND deleted_at IS NULL LIMIT 1',
                [':phone' => $phone]
            );
            if (is_array($tenantUser) && password_verify($password, (string) ($tenantUser['password_hash'] ?? ''))) {
                $row = $tenantUser;
            } else {
                $platform = $this->platformDatabase();
                $shared = $platform->fetchOne(
                    'SELECT id, name, phone, email, password_hash, status, role FROM platform_administrators WHERE phone = :phone AND deleted_at IS NULL LIMIT 1',
                    [':phone' => $phone]
                );
                $sharedAdminFound = is_array($shared);
                if (is_array($shared)
                    && (string) ($shared['status'] ?? '') === 'active'
                    && (string) ($shared['role'] ?? '') === 'super_admin'
                    && password_verify($password, (string) $shared['password_hash'])) {
                    $sharedUserId = 'platform-dev-' . substr(hash('sha256', (string) $shared['id']), 0, 48);
                    $sharedPhone = 'platform-' . substr(hash('sha256', (string) $shared['id']), 0, 48);
                    $existing = $this->database->fetchOne('SELECT id FROM users WHERE id = :id LIMIT 1', [':id' => $sharedUserId]);
                    if ($existing === null) {
                        $this->database->execute(
                            'INSERT INTO users (id, name, phone, role, email, password_hash, is_system)
                             VALUES (:id, :name, :phone, :role, :email, :hash, 1)',
                            [':id' => $sharedUserId, ':name' => (string) $shared['name'], ':phone' => $sharedPhone, ':role' => 'Developer', ':email' => (string) $shared['email'], ':hash' => (string) $shared['password_hash']]
                        );
                    } else {
                        $this->database->execute(
                            'UPDATE users SET name = :name, phone = :phone, role = :role, email = :email, password_hash = :hash, deleted_at = NULL, updated_at = UTC_TIMESTAMP() WHERE id = :id',
                            [':id' => $sharedUserId, ':name' => (string) $shared['name'], ':phone' => $sharedPhone, ':role' => 'Developer', ':email' => (string) $shared['email'], ':hash' => (string) $shared['password_hash']]
                        );
                    }
                    $row = $this->database->fetchOne('SELECT * FROM users WHERE id = :id LIMIT 1', [':id' => $sharedUserId]);
                }
            }
        }
        if ($row === null && !$centralMode) {
            $row = $this->database->fetchOne(
                'SELECT * FROM users WHERE phone = :phone AND deleted_at IS NULL LIMIT 1',
                [':phone' => $phone]
            );
        }

        if ($row === null) {
            return ['user' => null, 'error' => $tenantUser !== null || $sharedAdminFound ? 'Invalid password' : 'User not found'];
        }

        $hash = (string) ($row['password_hash'] ?? '');
        if ($hash === '' || !password_verify($password, $hash)) {
            return ['user' => null, 'error' => 'Invalid password'];
        }

        return [
            'user' => $this->mapTenantUser($row),
            'token' => $this->auth->issueToken($row),
            'error' => null,
        ];
    }

    public function fetchMaintenanceStatus(array $params = []): array
    {
        $sharedMaintenance = $this->centralSharedSetting('maintenance');
        if ($sharedMaintenance !== null) {
            $status = array_merge($this->localMaintenanceStatus(null), $sharedMaintenance);
            $status['maintenanceEnabled'] = !empty($status['maintenanceEnabled'] ?? $status['enabled'] ?? false);
            if (!empty($status['endsAt']) && strtotime((string) $status['endsAt']) <= time()) $status['maintenanceEnabled'] = false;
            $status['maintenanceModeEnabled'] = $status['maintenanceEnabled'];
            $status['sharedPlatformMaintenance'] = true;
            return $status;
        }
        if ($this->isCentralTenantRequest()) return $this->localMaintenanceStatus(null);
        $row = $this->capabilityRow();
        $status = $this->localMaintenanceStatus($row);
        $maintenanceEnabled = !empty($status['maintenanceEnabled']);

        $status['maintenanceEnabled'] = $maintenanceEnabled;
        return $status;
    }

    public function setMaintenanceStatus(array $params): array
    {
        $this->assertNotCentralTenantSettingWrite('Maintenance mode');
        $enabled = !empty($params['maintenanceEnabled'] ?? $params['maintenance_enabled'] ?? false);
        $this->requireDeveloperUser();

        $targetDeployments = $this->normalizeNotificationTargetRoles($params['targetDeployments'] ?? $params['target_deployments'] ?? []);
        $deploymentScope = trim((string) ($params['deploymentScope'] ?? $params['deployment_scope'] ?? 'all'));
        if (!in_array($deploymentScope, ['all', 'include', 'exclude'], true)) {
            $deploymentScope = 'all';
        }
        if ($deploymentScope === 'all') {
            $targetDeployments = [];
        } elseif ($enabled && $targetDeployments === []) {
            throw new RuntimeException('Select at least one deployment.');
        }

        $row = $this->capabilityRow();
        $imageInput = trim((string) ($params['imageUrl'] ?? $params['image_url'] ?? self::MAINTENANCE_DEFAULT_IMAGE_URL));
        $imageUrl = $this->normalizeUploadedFileValue(
            $imageInput !== '' ? $imageInput : self::MAINTENANCE_DEFAULT_IMAGE_URL,
            'maintenance',
            isset($params['imageName']) ? trim((string) $params['imageName']) : null
        ) ?? self::MAINTENANCE_DEFAULT_IMAGE_URL;
        if ($this->isDataUrl($imageUrl)) {
            throw new RuntimeException('Failed to store the maintenance image in the uploads folder.');
        }
        $caption = trim((string) ($params['caption'] ?? '')) ?: self::MAINTENANCE_DEFAULT_CAPTION;
        $subtitle = trim((string) ($params['subtitle'] ?? '')) ?: self::MAINTENANCE_DEFAULT_SUBTITLE;
        $explanation = trim((string) ($params['explanation'] ?? '')) ?: self::MAINTENANCE_DEFAULT_EXPLANATION;
        $endsAtInput = trim((string) ($params['endsAt'] ?? $params['ends_at'] ?? ''));
        $endsAt = $endsAtInput !== '' ? $this->normalizeDateTimeInput($endsAtInput) : null;
        if ($enabled && $endsAt !== null && strtotime($endsAt . ' UTC') <= time()) {
            $enabled = false;
        }

        $status = [
            'maintenanceEnabled' => $enabled,
            'maintenanceModeEnabled' => $enabled,
            'targetDeployments' => $targetDeployments,
            'deploymentScope' => $deploymentScope,
            'imageUrl' => $imageUrl,
            'caption' => $caption,
            'subtitle' => $subtitle,
            'explanation' => $explanation,
            'endsAt' => $this->toIso($endsAt),
        ];
        $this->persistLocalMaintenanceStatus((string) ($row['id'] ?? 'app-capabilities-default'), $status);
        return $status;
    }

    public function fetchUsers(array $params = []): array
    {
        $rows = $this->database->fetchAll(
            'SELECT id, name, phone, role, image, email, address, birthday, gender, blood_group, nationality, is_commission_based, fixed_salary, created_at, deleted_at, deleted_by
             FROM users
             WHERE deleted_at IS NULL AND COALESCE(is_system, 0) = 0
             ORDER BY created_at DESC, name ASC'
        );
        // Attach per-user unit_amount when the column exists
        try {
            $unitRows = $this->database->fetchAll('SELECT id, unit_amount FROM users WHERE deleted_at IS NULL');
            $unitMap = [];
            foreach ($unitRows as $ur) {
                $unitMap[(string) $ur['id']] = ($ur['unit_amount'] ?? null) !== null ? (float) $ur['unit_amount'] : null;
            }
            foreach ($rows as &$row) {
                $row['unit_amount'] = $unitMap[(string) $row['id']] ?? null;
            }
            unset($row);
        } catch (\Throwable $e) {
            // Column unit_amount does not exist yet
        }

        return array_map(fn(array $row): array => $this->mapTenantUser($row), $rows);
    }

    public function fetchUsersPage(array $params): array
    {
        $page = max(1, (int) ($params['page'] ?? 1));
        $pageSize = max(1, min(200, (int) ($params['pageSize'] ?? self::DEFAULT_PAGE_SIZE)));
        $offset = ($page - 1) * $pageSize;
        $search = trim((string) ($params['search'] ?? ''));
        $role = trim((string) ($params['role'] ?? ''));

        $where = 'WHERE deleted_at IS NULL AND COALESCE(is_system, 0) = 0';
        $bindings = [];

        if ($role !== '' && $role !== 'All') {
            $where .= ' AND role = :role';
            $bindings[':role'] = $role;
        }
        $roleNot = trim((string) ($params['roleNot'] ?? ''));
        if ($roleNot !== '') {
            $where .= ' AND role <> :role_not';
            $bindings[':role_not'] = $roleNot;
        }

        if ($search !== '') {
            $where .= " AND CONVERT(CONCAT_WS(' ',
                id, name, phone, role, email, address, birthday, gender, blood_group, nationality,
                CAST(is_commission_based AS CHAR), CAST(fixed_salary AS CHAR), created_at
            ) USING utf8mb4) COLLATE utf8mb4_unicode_ci LIKE :raw_user_search ESCAPE '='";
            $bindings[':raw_user_search'] = '%' . str_replace(['=', '%', '_'], ['==', '=%', '=_'], $search) . '%';
        }

        $this->appendEncodedTextFilter($where, $bindings, 'name', trim((string) ($params['name'] ?? '')), 'user_name');
        $this->appendEncodedTextFilter($where, $bindings, 'name', trim((string) ($params['nameNot'] ?? '')), 'user_name_not', true);
        $this->appendEncodedTextFilter($where, $bindings, 'phone', trim((string) ($params['phone'] ?? '')), 'user_phone');
        $this->appendEncodedTextFilter($where, $bindings, 'phone', trim((string) ($params['phoneNot'] ?? '')), 'user_phone_not', true);
        $this->appendEncodedTextFilter($where, $bindings, 'nationality', trim((string) ($params['nationality'] ?? '')), 'user_nationality');
        $this->appendEncodedTextFilter($where, $bindings, 'nationality', trim((string) ($params['nationalityNot'] ?? '')), 'user_nationality_not', true);
        foreach ([['gender', 'gender'], ['bloodGroup', 'blood_group']] as [$key, $column]) {
            $value = trim((string) ($params[$key] ?? ''));
            if ($value !== '') {
                $where .= " AND COALESCE({$column}, '') = :user_{$key}";
                $bindings[':user_' . $key] = $value === '__not_specified__' ? '' : $value;
            }
            $notValue = trim((string) ($params[$key . 'Not'] ?? ''));
            if ($notValue !== '') {
                $where .= " AND COALESCE({$column}, '') <> :user_{$key}_not";
                $bindings[':user_' . $key . '_not'] = $notValue === '__not_specified__' ? '' : $notValue;
            }
        }
        $joined = is_array($params['joined'] ?? null) ? $params['joined'] : [];
        $joinedValue = trim((string) ($joined['value'] ?? ''));
        $joinedOperator = ['on' => '=', 'before' => '<', 'after' => '>'][(string) ($joined['operator'] ?? '')] ?? null;
        if ($joinedOperator !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $joinedValue)) {
            if ($joinedOperator === '=') {
                $where .= ' AND created_at >= :joined_start AND created_at < :joined_end';
                $bindings[':joined_start'] = $joinedValue . ' 00:00:00';
                $bindings[':joined_end'] = gmdate('Y-m-d H:i:s', strtotime($joinedValue . ' 00:00:00 UTC +1 day'));
            } elseif ($joinedOperator === '<') {
                $where .= ' AND created_at < :joined_start';
                $bindings[':joined_start'] = $joinedValue . ' 00:00:00';
            } else {
                $where .= ' AND created_at >= :joined_end';
                $bindings[':joined_end'] = gmdate('Y-m-d H:i:s', strtotime($joinedValue . ' 00:00:00 UTC +1 day'));
            }
        }

        $countRow = $this->database->fetchOne("SELECT COUNT(*) AS count FROM users {$where}", $bindings);
        $rows = $this->database->fetchAll(
            "SELECT id, name, phone, role, image, email, address, birthday, gender, blood_group, nationality, is_commission_based, fixed_salary, created_at, deleted_at, deleted_by
             FROM users
             {$where}
             ORDER BY created_at DESC, id DESC
             LIMIT {$pageSize} OFFSET {$offset}",
            $bindings
        );
        // Attach per-user unit_amount when the column exists
        try {
            $allIds = array_map(fn(array $r): string => (string) $r['id'], $rows);
            if ($allIds !== []) {
                [$ph, $b] = $this->inClause($allIds, 'uq');
                $unitRows = $this->database->fetchAll("SELECT id, unit_amount FROM users WHERE id IN (" . implode(',', $ph) . ")", $b);
                $unitMap = [];
                foreach ($unitRows as $ur) {
                    $unitMap[(string) $ur['id']] = ($ur['unit_amount'] ?? null) !== null ? (float) $ur['unit_amount'] : null;
                }
                foreach ($rows as &$row) {
                    $row['unit_amount'] = $unitMap[(string) $row['id']] ?? null;
                }
                unset($row);
            }
        } catch (\Throwable $e) {
            // Column unit_amount does not exist yet
        }
        $roleRows = $this->database->fetchAll(
            'SELECT DISTINCT role FROM users WHERE deleted_at IS NULL AND COALESCE(is_system, 0) = 0 ORDER BY role ASC'
        );

        return [
            'data' => array_map(fn(array $row): array => $this->mapTenantUser($row), $rows),
            'count' => (int) ($countRow['count'] ?? 0),
            'roles' => array_values(array_filter(array_map(
                static fn(array $row): string => trim((string) ($row['role'] ?? '')),
                $roleRows
            ))),
        ];
    }

    public function fetchUsersMini(array $params = []): array
    {
        return $this->database->fetchAll(
            'SELECT id, name, role FROM users WHERE deleted_at IS NULL AND COALESCE(is_system, 0) = 0 ORDER BY role ASC, name ASC, id ASC'
        );
    }

    public function fetchUserFilterOptions(array $params = []): array
    {
        $result = [];
        foreach ([
            'names' => 'name',
            'phones' => 'phone',
            'roles' => 'role',
            'genders' => 'gender',
            'nationalities' => 'nationality',
            'bloodGroups' => 'blood_group',
        ] as $key => $column) {
            $rows = $this->database->fetchAll(
                "SELECT DISTINCT {$column} AS value
                 FROM users
                 WHERE deleted_at IS NULL
                   AND COALESCE(is_system, 0) = 0
                   AND TRIM(COALESCE({$column}, '')) <> ''
                 ORDER BY {$column} ASC
                 LIMIT 500"
            );
            $result[$key] = array_values(array_filter(array_map(
                static fn(array $row): string => trim((string) ($row['value'] ?? '')),
                $rows
            )));
        }
        return $result;
    }

    public function fetchUserByPhone(array $params): ?array
    {
        $phone = trim((string) ($params['phone'] ?? ''));
        if ($phone === '') {
            return null;
        }

        $row = $this->database->fetchOne(
            'SELECT * FROM users WHERE phone = :phone AND deleted_at IS NULL LIMIT 1',
            [':phone' => $phone]
        );

        return $row ? $this->mapTenantUser($row) : null;
    }

    public function fetchUserById(array $params): ?array
    {
        $id = trim((string) ($params['id'] ?? ''));
        if ($id === '') {
            return null;
        }

        $row = $this->database->fetchOne(
            'SELECT * FROM users WHERE id = :id AND deleted_at IS NULL LIMIT 1',
            [':id' => $id]
        );

        return $row ? $this->mapTenantUser($row) : null;
    }

    public function createUser(array $params): array
    {
        $requiresAdmin = PHP_SAPI !== 'cli' && PHP_SAPI !== 'phpdbg';
        if ($requiresAdmin) {
            $existingUser = $this->database->fetchOne('SELECT id FROM users WHERE deleted_at IS NULL LIMIT 1');
            if ($existingUser !== null) {
                $this->requireAdmin();
            }
        }

        $password = (string) ($params['password'] ?? '');
        if ($password === '') {
            throw new RuntimeException('Password is required to create a user.');
        }

        $requestedRole = trim((string) ($params['role'] ?? 'Employee'));
        if ($requestedRole === 'Developer') {
            throw new RuntimeException('Developer users can only be assigned directly in the database.');
        }

        $id = $this->stringId($params['id'] ?? null);
        $fixedSalaryInput = $params['fixedSalary'] ?? $params['fixed_salary'] ?? null;
        $unitAmountInput = $params['unitAmount'] ?? $params['unit_amount'] ?? null;
        $hasCommissionSelection = array_key_exists('isCommissionBased', $params) || array_key_exists('is_commission_based', $params);
        $isCommissionBased = $hasCommissionSelection
            ? !empty($params['isCommissionBased'] ?? $params['is_commission_based'] ?? false)
            : ($fixedSalaryInput === null || $fixedSalaryInput === '' || (float) $fixedSalaryInput <= 0);
        $fixedSalary = $isCommissionBased || $fixedSalaryInput === null || $fixedSalaryInput === ''
            ? null
            : (float) $fixedSalaryInput;
        $unitAmount = $unitAmountInput === null || $unitAmountInput === ''
            ? null
            : max(0, (float) $unitAmountInput);
        $unitAmountType = ($params['unitAmountType'] ?? 'amount') === 'percentage' ? 'percentage' : 'amount';
        if ($unitAmountType === 'percentage' && $unitAmount !== null && $unitAmount > 100) {
            throw new RuntimeException('Commission percentage must be between 0 and 100.');
        }
        if ($requestedRole === 'Employee' && !$isCommissionBased && ($fixedSalary === null || $fixedSalary <= 0)) {
            throw new RuntimeException('A fixed-salary employee must have a monthly salary greater than zero.');
        }
        $phone = trim((string) ($params['phone'] ?? ''));
        $existingPhone = $this->database->fetchOne(
            'SELECT deleted_at FROM users WHERE phone = :phone LIMIT 1',
            [':phone' => $phone]
        );
        if ($existingPhone !== null) {
            if (!empty($existingPhone['deleted_at'])) {
                throw new RuntimeException('This phone number belongs to a deleted user. Restore or permanently delete that user from the recycle bin before reusing it.');
            }
            throw new RuntimeException('A user with this phone number already exists.');
        }
        $this->database->execute(
            'INSERT INTO users (
                id,
                name,
                phone,
                role,
                image,
                email,
                address,
                birthday,
                nid_passport_copy,
                gender,
                blood_group,
                nationality,
                cv,
                is_commission_based,
                fixed_salary,
                password_hash,
                created_at,
                updated_at
             ) VALUES (
                :id,
                :name,
                :phone,
                :role,
                :image,
                :email,
                :address,
                :birthday,
                :nid_passport_copy,
                :gender,
                :blood_group,
                :nationality,
                :cv,
                :is_commission_based,
                :fixed_salary,
                :password_hash,
                :created_at,
                :updated_at
             )',
            [
                ':id' => $id,
                ':name' => trim((string) ($params['name'] ?? '')),
                ':phone' => $phone,
                ':role' => $requestedRole,
                ':image' => $this->normalizeUploadedWebpValue($params['image'] ?? null, 'profile-pictures', isset($params['imageName']) ? trim((string) $params['imageName']) : null),
                ':email' => $this->nullableString($params['email'] ?? null),
                ':address' => $this->nullableString($params['address'] ?? null),
                ':birthday' => $this->nullableString($this->normalizeDateOnly((string) ($params['birthday'] ?? ''))),
                ':nid_passport_copy' => $this->normalizeUploadedFileValue($params['nidPassportCopy'] ?? $params['nid_passport_copy'] ?? null, 'documents', null),
                ':gender' => $this->nullableString($params['gender'] ?? null),
                ':blood_group' => $this->nullableString($params['bloodGroup'] ?? $params['blood_group'] ?? null),
                ':nationality' => $this->nullableString($params['nationality'] ?? null),
                ':cv' => $this->normalizeUploadedFileValue($params['cv'] ?? null, 'documents', null),
                ':is_commission_based' => $isCommissionBased ? 1 : 0,
                ':fixed_salary' => $fixedSalary,
                ':password_hash' => password_hash($password, PASSWORD_BCRYPT, ['cost' => 12]),
                ':created_at' => $this->database->nowUtc(),
                ':updated_at' => $this->database->nowUtc(),
            ]
        );
        // Set per-user unit_amount when the column exists
        if ($unitAmount !== null) {
            try {
                $this->database->execute('UPDATE users SET unit_amount = :ua WHERE id = :id', [':ua' => $unitAmount, ':id' => $id]);
            } catch (\Throwable $e) {
                // Column unit_amount does not exist yet – ignore
            }
        }
        try {
            $this->database->execute('UPDATE users SET unit_amount_type = :uat WHERE id = :id', [':uat' => $unitAmountType, ':id' => $id]);
        } catch (\Throwable $e) {
            // Column unit_amount_type does not exist yet - ignore
        }

        return $this->fetchUserById(['id' => $id]) ?? throw new RuntimeException('Failed to create user.');
    }

    public function updateUser(array $params): array
    {
        $this->requireAdmin();
        $id = trim((string) ($params['id'] ?? ''));
        if ($id === '') {
            throw new RuntimeException('User id is required.');
        }

        $existing = $this->database->fetchOne(
            'SELECT id, role, is_commission_based, fixed_salary FROM users WHERE id = :id AND deleted_at IS NULL LIMIT 1',
            [':id' => $id]
        );
        if ($existing === null) {
            throw new RuntimeException('User not found.');
        }

        $updates = $params['updates'] ?? [];
        if (!is_array($updates)) {
            $updates = [];
        }

        $payload = [];
        if (array_key_exists('name', $updates)) {
            $payload['name'] = trim((string) $updates['name']);
        }
        if (array_key_exists('phone', $updates)) {
            $payload['phone'] = trim((string) $updates['phone']);
        }
        if (array_key_exists('role', $updates)) {
            $requestedRole = trim((string) $updates['role']);
            $currentRole = trim((string) ($existing['role'] ?? ''));
            if ($requestedRole === 'Developer' || ($currentRole === 'Developer' && $requestedRole !== 'Developer')) {
                throw new RuntimeException('Developer role changes can only be made directly in the database.');
            }
            $payload['role'] = $requestedRole;
        }
        if (array_key_exists('image', $updates)) {
            $payload['image'] = $this->normalizeUploadedWebpValue($updates['image'] ?? null, 'profile-pictures', isset($updates['imageName']) ? trim((string) $updates['imageName']) : null);
        }
        if (array_key_exists('email', $updates)) {
            $payload['email'] = $this->nullableString($updates['email']);
        }
        if (array_key_exists('address', $updates)) {
            $payload['address'] = $this->nullableString($updates['address']);
        }
        if (array_key_exists('birthday', $updates)) {
            $payload['birthday'] = $this->nullableString($this->normalizeDateOnly((string) $updates['birthday']));
        }
        if (array_key_exists('nidPassportCopy', $updates) || array_key_exists('nid_passport_copy', $updates)) {
            $payload['nid_passport_copy'] = $this->normalizeUploadedFileValue($updates['nidPassportCopy'] ?? $updates['nid_passport_copy'] ?? null, 'documents', null);
        }
        if (array_key_exists('gender', $updates)) {
            $payload['gender'] = $this->nullableString($updates['gender']);
        }
        if (array_key_exists('bloodGroup', $updates) || array_key_exists('blood_group', $updates)) {
            $payload['blood_group'] = $this->nullableString($updates['bloodGroup'] ?? $updates['blood_group'] ?? null);
        }
        if (array_key_exists('nationality', $updates)) {
            $payload['nationality'] = $this->nullableString($updates['nationality']);
        }
        if (array_key_exists('cv', $updates)) {
            $payload['cv'] = $this->normalizeUploadedFileValue($updates['cv'] ?? null, 'documents', null);
        }
        if (array_key_exists('isCommissionBased', $updates) || array_key_exists('is_commission_based', $updates)) {
            $isCommissionBased = !empty($updates['isCommissionBased'] ?? $updates['is_commission_based'] ?? false);
            $payload['is_commission_based'] = $isCommissionBased ? 1 : 0;
            if ($isCommissionBased) {
                $payload['fixed_salary'] = null;
            }
        }
        if (array_key_exists('fixedSalary', $updates) || array_key_exists('fixed_salary', $updates)) {
            $fixedSalary = $updates['fixedSalary'] ?? $updates['fixed_salary'] ?? null;
            $payload['fixed_salary'] = $fixedSalary === null || $fixedSalary === '' ? null : (float) $fixedSalary;
        }
        if (array_key_exists('unitAmount', $updates) || array_key_exists('unit_amount', $updates)) {
            $unitAmount = $updates['unitAmount'] ?? $updates['unit_amount'] ?? null;
            $payload['unit_amount'] = $unitAmount === null || $unitAmount === '' ? null : max(0, (float) $unitAmount);
        }
        if (array_key_exists('unitAmountType', $updates) || array_key_exists('unit_amount_type', $updates)) {
            $unitAmountType = ($updates['unitAmountType'] ?? $updates['unit_amount_type'] ?? 'amount') === 'percentage' ? 'percentage' : 'amount';
            $effectiveUnitAmount = array_key_exists('unit_amount', $payload) ? $payload['unit_amount'] : null;
            if ($unitAmountType === 'percentage' && $effectiveUnitAmount !== null && $effectiveUnitAmount > 100) {
                throw new RuntimeException('Commission percentage must be between 0 and 100.');
            }
            $payload['unit_amount_type'] = $unitAmountType;
        }
        if (!empty($updates['password'])) {
            $payload['password_hash'] = password_hash((string) $updates['password'], PASSWORD_BCRYPT, ['cost' => 12]);
        }

        $compensationTouched = array_key_exists('role', $updates)
            || array_key_exists('isCommissionBased', $updates)
            || array_key_exists('is_commission_based', $updates)
            || array_key_exists('fixedSalary', $updates)
            || array_key_exists('fixed_salary', $updates);
        $finalRole = (string) ($payload['role'] ?? $existing['role'] ?? '');
        $finalIsCommissionBased = array_key_exists('is_commission_based', $payload)
            ? (bool) $payload['is_commission_based']
            : !empty($existing['is_commission_based'] ?? false);
        $finalFixedSalary = array_key_exists('fixed_salary', $payload)
            ? $payload['fixed_salary']
            : ($existing['fixed_salary'] ?? null);
        if (
            $compensationTouched
            && $finalRole === 'Employee'
            && !$finalIsCommissionBased
            && ($finalFixedSalary === null || (float) $finalFixedSalary <= 0)
        ) {
            throw new RuntimeException('A fixed-salary employee must have a monthly salary greater than zero.');
        }

        $this->touchUpdate('users', $id, $payload);
        return $this->fetchUserById(['id' => $id]) ?? throw new RuntimeException('User not found.');
    }

    public function deleteUser(array $params): array
    {
        $this->requireAdmin();
        $id = trim((string) ($params['id'] ?? ''));
        $existing = $this->database->fetchOne(
            'SELECT id, role FROM users WHERE id = :id AND deleted_at IS NULL LIMIT 1',
            [':id' => $id]
        );
        if ($existing !== null && trim((string) ($existing['role'] ?? '')) === 'Developer') {
            throw new RuntimeException('Developer users cannot be archived from the app.');
        }

        $this->softDelete('users', $id);
        return ['success' => true];
    }

    public function fetchDeliveryPersonsPage(array $params): array
    {
        $page = max(1, (int) ($params['page'] ?? 1));
        $pageSize = max(1, min(200, (int) ($params['pageSize'] ?? self::DEFAULT_PAGE_SIZE)));
        $offset = ($page - 1) * $pageSize;
        $search = trim((string) ($params['search'] ?? ''));
        $where = 'WHERE deleted_at IS NULL';
        $bindings = [];
        if ($search !== '') {
            $where .= " AND CONVERT(CONCAT_WS(' ', id, name, phone, email, address, birthday, gender, blood_group, nationality) USING utf8mb4) COLLATE utf8mb4_unicode_ci LIKE :search ESCAPE '='";
            $bindings[':search'] = '%' . str_replace(['=', '%', '_'], ['==', '=%', '=_'], $search) . '%';
        }

        $this->appendEncodedTextFilter($where, $bindings, 'name', trim((string) ($params['name'] ?? '')), 'delivery_name');
        $this->appendEncodedTextFilter($where, $bindings, 'name', trim((string) ($params['nameNot'] ?? '')), 'delivery_name_not', true);
        $this->appendEncodedTextFilter($where, $bindings, 'phone', trim((string) ($params['phone'] ?? '')), 'delivery_phone');
        $this->appendEncodedTextFilter($where, $bindings, 'phone', trim((string) ($params['phoneNot'] ?? '')), 'delivery_phone_not', true);
        $this->appendEncodedTextFilter($where, $bindings, 'nationality', trim((string) ($params['nationality'] ?? '')), 'delivery_nationality');
        $this->appendEncodedTextFilter($where, $bindings, 'nationality', trim((string) ($params['nationalityNot'] ?? '')), 'delivery_nationality_not', true);
        foreach ([['gender', 'gender'], ['bloodGroup', 'blood_group']] as [$key, $column]) {
            $value = trim((string) ($params[$key] ?? ''));
            if ($value !== '') {
                $where .= " AND COALESCE({$column}, '') = :delivery_{$key}";
                $bindings[":delivery_{$key}"] = $value === '__not_specified__' ? '' : $value;
            }
            $notValue = trim((string) ($params[$key . 'Not'] ?? ''));
            if ($notValue !== '') {
                $where .= " AND COALESCE({$column}, '') <> :delivery_{$key}_not";
                $bindings[":delivery_{$key}_not"] = $notValue === '__not_specified__' ? '' : $notValue;
            }
        }
        $joined = is_array($params['joined'] ?? null) ? $params['joined'] : [];
        $joinedValue = trim((string) ($joined['value'] ?? ''));
        $joinedOperator = ['on' => '=', 'before' => '<', 'after' => '>'][(string) ($joined['operator'] ?? '')] ?? null;
        if ($joinedOperator !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $joinedValue)) {
            if ($joinedOperator === '=') {
                $where .= ' AND created_at >= :delivery_joined_start AND created_at < :delivery_joined_end';
                $bindings[':delivery_joined_end'] = gmdate('Y-m-d H:i:s', strtotime($joinedValue . ' 00:00:00 UTC +1 day'));
            } else {
                $where .= " AND created_at {$joinedOperator} :delivery_joined_start";
            }
            $bindings[':delivery_joined_start'] = $joinedValue . ' 00:00:00';
        }

        $countRow = $this->database->fetchOne("SELECT COUNT(*) AS count FROM delivery_persons {$where}", $bindings);
        $rows = $this->database->fetchAll(
            "SELECT id, name, phone, image, email, address, birthday, nid_passport_copy, gender, blood_group, nationality, cv, created_at FROM delivery_persons {$where} ORDER BY created_at DESC, id DESC LIMIT {$pageSize} OFFSET {$offset}",
            $bindings
        );
        return [
            'data' => array_map(fn(array $row): array => $this->mapDeliveryPerson($row), $rows),
            'count' => (int) ($countRow['count'] ?? 0),
        ];
    }

    public function fetchDeliveryPersonFilterOptions(array $params = []): array
    {
        $result = [];
        foreach (['names' => 'name', 'phones' => 'phone', 'genders' => 'gender', 'nationalities' => 'nationality', 'bloodGroups' => 'blood_group'] as $key => $column) {
            $rows = $this->database->fetchAll("SELECT DISTINCT {$column} AS value FROM delivery_persons WHERE deleted_at IS NULL AND TRIM(COALESCE({$column}, '')) <> '' ORDER BY {$column} ASC LIMIT 500");
            $result[$key] = array_values(array_filter(array_map(static fn(array $row): string => trim((string) ($row['value'] ?? '')), $rows)));
        }
        return $result;
    }

    public function fetchDeliveryPersonById(array $params): ?array
    {
        $id = trim((string) ($params['id'] ?? ''));
        if ($id === '') return null;
        $row = $this->database->fetchOne(
            'SELECT id, name, phone, image, email, address, birthday, nid_passport_copy, gender, blood_group, nationality, cv, created_at FROM delivery_persons WHERE id = :id AND deleted_at IS NULL LIMIT 1',
            [':id' => $id]
        );
        return $row ? $this->mapDeliveryPerson($row) : null;
    }

    public function createDeliveryPerson(array $params): array
    {
        $this->requireAdmin();
        $name = trim((string) ($params['name'] ?? ''));
        $phone = trim((string) ($params['phone'] ?? ''));
        if ($name === '' || $phone === '') {
            throw new RuntimeException('Name and phone are required for a delivery person.');
        }
        $id = $this->stringId($params['id'] ?? null);
        $this->database->execute(
            'INSERT INTO delivery_persons (id, name, phone, image, email, address, birthday, nid_passport_copy, gender, blood_group, nationality, cv, created_at, updated_at)
             VALUES (:id, :name, :phone, :image, :email, :address, :birthday, :nid_passport_copy, :gender, :blood_group, :nationality, :cv, :created_at, :updated_at)',
            [
                ':id' => $id,
                ':name' => $name,
                ':phone' => $phone,
                ':image' => $this->normalizeUploadedWebpValue($params['image'] ?? null, 'profile-pictures', isset($params['imageName']) ? trim((string) $params['imageName']) : null),
                ':email' => $this->nullableString($params['email'] ?? null),
                ':address' => $this->nullableString($params['address'] ?? null),
                ':birthday' => $this->nullableString($this->normalizeDateOnly((string) ($params['birthday'] ?? ''))),
                ':nid_passport_copy' => $this->normalizeUploadedFileValue($params['nidPassportCopy'] ?? null, 'documents', null),
                ':gender' => $this->nullableString($params['gender'] ?? null),
                ':blood_group' => $this->nullableString($params['bloodGroup'] ?? null),
                ':nationality' => $this->nullableString($params['nationality'] ?? null),
                ':cv' => $this->normalizeUploadedFileValue($params['cv'] ?? null, 'documents', null),
                ':created_at' => $this->database->nowUtc(),
                ':updated_at' => $this->database->nowUtc(),
            ]
        );
        return $this->fetchDeliveryPersonById(['id' => $id]) ?? throw new RuntimeException('Failed to create delivery person.');
    }

    public function updateDeliveryPerson(array $params): array
    {
        $this->requireAdmin();
        $id = trim((string) ($params['id'] ?? ''));
        if ($id === '' || $this->fetchDeliveryPersonById(['id' => $id]) === null) {
            throw new RuntimeException('Delivery person not found.');
        }
        $updates = is_array($params['updates'] ?? null) ? $params['updates'] : [];
        $payload = [];
        foreach (['name', 'phone'] as $field) {
            if (array_key_exists($field, $updates)) {
                $value = trim((string) $updates[$field]);
                if ($value === '') throw new RuntimeException(ucfirst($field) . ' is required.');
                $payload[$field] = $value;
            }
        }
        if (array_key_exists('address', $updates)) {
            $payload['address'] = $this->nullableString($updates['address']);
        }
        if (array_key_exists('email', $updates)) $payload['email'] = $this->nullableString($updates['email']);
        if (array_key_exists('birthday', $updates)) $payload['birthday'] = $this->nullableString($this->normalizeDateOnly((string) $updates['birthday']));
        if (array_key_exists('nidPassportCopy', $updates)) $payload['nid_passport_copy'] = $this->normalizeUploadedFileValue($updates['nidPassportCopy'] ?? null, 'documents', null);
        if (array_key_exists('gender', $updates)) $payload['gender'] = $this->nullableString($updates['gender']);
        if (array_key_exists('bloodGroup', $updates)) $payload['blood_group'] = $this->nullableString($updates['bloodGroup']);
        if (array_key_exists('nationality', $updates)) $payload['nationality'] = $this->nullableString($updates['nationality']);
        if (array_key_exists('cv', $updates)) $payload['cv'] = $this->normalizeUploadedFileValue($updates['cv'] ?? null, 'documents', null);
        if (array_key_exists('image', $updates)) {
            $payload['image'] = $this->normalizeUploadedWebpValue($updates['image'] ?? null, 'profile-pictures', isset($updates['imageName']) ? trim((string) $updates['imageName']) : null);
        }
        if ($payload !== []) $this->touchUpdate('delivery_persons', $id, $payload);
        return $this->fetchDeliveryPersonById(['id' => $id]) ?? throw new RuntimeException('Delivery person not found.');
    }

    public function deleteDeliveryPerson(array $params): array
    {
        $this->requireAdmin();
        $id = trim((string) ($params['id'] ?? ''));
        if ($id === '') throw new RuntimeException('Delivery person id is required.');
        $this->softDelete('delivery_persons', $id);
        return ['success' => true];
    }

    private function mapDeliveryPerson(array $row): array
    {
        return [
            'id' => (string) ($row['id'] ?? ''),
            'name' => (string) ($row['name'] ?? ''),
            'phone' => (string) ($row['phone'] ?? ''),
            'image' => $this->ensurePublicUploadedFileValue((string) ($row['image'] ?? '/uploads/Empty_avatar.png')),
            'email' => $this->nullableString($row['email'] ?? null),
            'address' => $this->nullableString($row['address'] ?? null),
            'birthday' => $this->nullableString($row['birthday'] ?? null),
            'nidPassportCopy' => $this->nullableString($row['nid_passport_copy'] ?? null),
            'gender' => $this->nullableString($row['gender'] ?? null),
            'bloodGroup' => $this->nullableString($row['blood_group'] ?? null),
            'nationality' => $this->nullableString($row['nationality'] ?? null),
            'cv' => $this->nullableString($row['cv'] ?? null),
            'createdAt' => $this->toIso($row['created_at'] ?? null),
        ];
    }

    public function fetchCustomers(array $params = []): array
    {
        $rows = $this->database->fetchAll(
            'SELECT id, name, phone, address, age, gender, weight, height, blood_group, guardian_name, emergency_contact, additional_notes, total_orders, due_amount, created_by, created_at, fraud_check_result, fraud_check_percentage, fraud_check_phone, fraud_checked_at, deleted_at, deleted_by
             FROM customers
             WHERE deleted_at IS NULL AND is_walkin = 0
             ORDER BY created_at DESC'
        );

        return array_map(fn(array $row): array => $this->mapCustomer($row), $rows);
    }

    public function fetchCustomersPage(array $params): array
    {
        $page = max(1, (int) ($params['page'] ?? 1));
        $pageSize = max(1, min(200, (int) ($params['pageSize'] ?? self::DEFAULT_PAGE_SIZE)));
        $offset = ($page - 1) * $pageSize;
        $search = trim((string) ($params['search'] ?? ''));

        $where = 'WHERE deleted_at IS NULL AND is_walkin = 0';
        $bindings = [];
        if ($search !== '') {
            $where .= " AND CONVERT(CONCAT_WS(' ', id, name, phone, address, CAST(total_orders AS CHAR), CAST(due_amount AS CHAR), created_by, created_at) USING utf8mb4) COLLATE utf8mb4_unicode_ci LIKE :raw_customer_search ESCAPE '='";
            $bindings[':raw_customer_search'] = '%' . str_replace(['=', '%', '_'], ['==', '=%', '=_'], $search) . '%';
        }

        $this->appendEncodedTextFilter($where, $bindings, 'name', trim((string) ($params['name'] ?? '')), 'name');
        $this->appendEncodedTextFilter($where, $bindings, 'name', trim((string) ($params['nameNot'] ?? '')), 'name_not', true);
        $this->appendEncodedTextFilter($where, $bindings, 'phone', trim((string) ($params['phone'] ?? '')), 'phone');
        $this->appendEncodedTextFilter($where, $bindings, 'phone', trim((string) ($params['phoneNot'] ?? '')), 'phone_not', true);
        $this->appendEncodedTextFilter($where, $bindings, 'address', trim((string) ($params['address'] ?? '')), 'address');
        $this->appendEncodedTextFilter($where, $bindings, 'address', trim((string) ($params['addressNot'] ?? '')), 'address_not', true);

        foreach ([['createdByIds', false], ['createdByNotIds', true]] as [$key, $negative]) {
            $ids = is_array($params[$key] ?? null) ? array_values(array_filter(array_map('strval', $params[$key]))) : [];
            if ($ids === []) continue;
            [$placeholders, $idBindings] = $this->inClause($ids, $negative ? 'customer_creator_not' : 'customer_creator');
            $where .= ' AND created_by ' . ($negative ? 'NOT IN' : 'IN') . ' (' . implode(', ', $placeholders) . ')';
            $bindings += $idBindings;
        }

        foreach ([['totalOrders', 'total_orders'], ['dueAmount', 'due_amount']] as [$key, $column]) {
            $filter = is_array($params[$key] ?? null) ? $params[$key] : [];
            $operator = (string) ($filter['operator'] ?? '');
            $value = $filter['value'] ?? null;
            $sqlOperator = ['=' => '=', '≠' => '<>', '<' => '<', '>' => '>'][$operator] ?? null;
            if ($sqlOperator === null || !is_numeric($value)) continue;
            $bindingKey = $key === 'totalOrders' ? 'total_orders' : 'due_amount';
            $where .= " AND {$column} {$sqlOperator} :{$bindingKey}";
            $bindings[':' . $bindingKey] = (float) $value;
        }

        $countRow = $this->database->fetchOne("SELECT COUNT(*) AS count FROM customers {$where}", $bindings);
        $rows = $this->database->fetchAll(
            "SELECT id, name, phone, address, age, gender, weight, height, blood_group, guardian_name, emergency_contact, additional_notes, total_orders, due_amount, created_by, created_at, fraud_check_result, fraud_check_percentage, fraud_check_phone, fraud_checked_at, deleted_at, deleted_by
             FROM customers
             {$where}
             ORDER BY created_at DESC, id DESC
             LIMIT {$pageSize} OFFSET {$offset}",
            $bindings
        );

        return [
            'data' => array_map(fn(array $row): array => $this->mapCustomer($row), $rows),
            'count' => (int) ($countRow['count'] ?? 0),
        ];
    }

    public function fetchCustomersMini(array $params = []): array
    {
        return $this->database->fetchAll(
            'SELECT id, name, phone FROM customers WHERE deleted_at IS NULL AND is_walkin = 0 ORDER BY created_at DESC'
        );
    }

    public function fetchCustomerById(array $params): ?array
    {
        $id = trim((string) ($params['id'] ?? ''));
        if ($id === '' || str_starts_with($id, 'temp-')) {
            return null;
        }

        $row = $this->database->fetchOne(
            'SELECT * FROM customers WHERE id = :id AND deleted_at IS NULL LIMIT 1',
            [':id' => $id]
        );

        return $row ? $this->mapCustomer($row) : null;
    }

    public function createCustomer(array $params): array
    {
        $params = $this->resolveSmartContactInput($params, 'customer');
        $actor = $this->currentUser();
        $phone = trim((string) ($params['phone'] ?? ''));
        $name = trim((string) ($params['name'] ?? ''));
        $address = $this->nullableString($params['address'] ?? null);
        $patientFields = [
            'age' => isset($params['age']) && $params['age'] !== '' ? (int) $params['age'] : null,
            'gender' => $this->nullableString($params['gender'] ?? null),
            'date_of_birth' => $this->nullableString($params['dateOfBirth'] ?? null),
            'weight' => isset($params['weight']) && $params['weight'] !== '' ? (float) $params['weight'] : null,
            'height' => isset($params['height']) && $params['height'] !== '' ? (float) $params['height'] : null,
            'blood_group' => $this->nullableString($params['bloodGroup'] ?? null),
            'guardian_name' => $this->nullableString($params['guardianName'] ?? null),
            'emergency_contact' => $this->nullableString($params['emergencyContact'] ?? null),
            'additional_notes' => $this->nullableString($params['additionalNotes'] ?? null),
        ];

        if ($phone !== '') {
            $existing = $this->database->fetchOne(
                'SELECT id FROM customers WHERE phone = :phone AND deleted_at IS NULL LIMIT 1',
                [':phone' => $phone]
            );
            if ($existing) {
                $payload = ['updated_at' => $this->database->nowUtc()];
                if ($name !== '') $payload['name'] = $name;
                if ($address !== null) $payload['address'] = $address;
                if (count($payload) > 1) {
                    $this->touchUpdate('customers', (string) $existing['id'], $payload);
                }
                return $this->fetchCustomerById(['id' => $existing['id']]) ?? throw new RuntimeException('Failed to update existing customer.');
            }
        }

        $id = $this->stringId($params['id'] ?? null);
        $this->database->execute(
            'INSERT INTO customers (id, name, phone, address, age, gender, date_of_birth, weight, height, blood_group, guardian_name, emergency_contact, additional_notes, total_orders, due_amount, created_by, created_at, updated_at)
             VALUES (:id, :name, :phone, :address, :age, :gender, :date_of_birth, :weight, :height, :blood_group, :guardian_name, :emergency_contact, :additional_notes, :total_orders, :due_amount, :created_by, :created_at, :updated_at)',
            [
                ':id' => $id,
                ':name' => $name,
                ':phone' => $phone,
                ':address' => $address,
                ':age' => $patientFields['age'],
                ':gender' => $patientFields['gender'],
                ':date_of_birth' => $patientFields['date_of_birth'],
                ':weight' => $patientFields['weight'],
                ':height' => $patientFields['height'],
                ':blood_group' => $patientFields['blood_group'],
                ':guardian_name' => $patientFields['guardian_name'],
                ':emergency_contact' => $patientFields['emergency_contact'],
                ':additional_notes' => $patientFields['additional_notes'],
                ':total_orders' => (int) ($params['totalOrders'] ?? 0),
                ':due_amount' => $this->formatMoney($params['dueAmount'] ?? 0),
                ':created_by' => (string) $actor['id'],
                ':created_at' => $this->database->nowUtc(),
                ':updated_at' => $this->database->nowUtc(),
            ]
        );

        return $this->fetchCustomerById(['id' => $id]) ?? throw new RuntimeException('Failed to create customer.');
    }

    public function lookupCustomerBySmartInput(array $params): array
    {
        $text = trim((string) ($params['smartInput'] ?? ''));
        if ($text === '') {
            throw new ApiException('Please paste the customer details first.', 422, 'SMART_INPUT_REQUIRED');
        }

        $resolved = $this->resolveSmartContactInput(['smartInput' => $text], 'customer');
        $phone = trim((string) ($resolved['phone'] ?? ''));

        if ($phone === '') {
            throw new ApiException('A valid phone number could not be extracted from the text.', 422, 'SMART_NO_PHONE');
        }

        $existing = $this->database->fetchOne(
            'SELECT id FROM customers WHERE phone = :phone AND deleted_at IS NULL LIMIT 1',
            [':phone' => $phone]
        );

        if ($existing) {
            $customer = $this->fetchCustomerById(['id' => $existing['id']]);
            return ['customer' => $customer, 'found' => true];
        }

        return [
            'customer' => null,
            'found' => false,
            'extracted' => [
                'name' => trim((string) ($resolved['name'] ?? '')),
                'phone' => $phone,
                'address' => trim((string) ($resolved['address'] ?? '')),
            ],
        ];
    }

    public function updateCustomer(array $params): array
    {
        $this->currentUser();
        $id = trim((string) ($params['id'] ?? ''));
        $updates = is_array($params['updates'] ?? null) ? $params['updates'] : [];
        $updates = $this->resolveSmartContactInput($updates, 'customer');
        $payload = [];

        if (array_key_exists('name', $updates)) {
            $payload['name'] = trim((string) $updates['name']);
        }
        if (array_key_exists('phone', $updates)) {
            $payload['phone'] = trim((string) $updates['phone']);
        }
        if (array_key_exists('address', $updates)) {
            $payload['address'] = $this->nullableString($updates['address']);
        }
        foreach ([
            'age' => 'age', 'gender' => 'gender', 'dateOfBirth' => 'date_of_birth', 'weight' => 'weight',
            'height' => 'height', 'bloodGroup' => 'blood_group', 'guardianName' => 'guardian_name',
            'emergencyContact' => 'emergency_contact', 'additionalNotes' => 'additional_notes',
        ] as $input => $column) {
            if (array_key_exists($input, $updates)) {
                $payload[$column] = in_array($input, ['age', 'weight', 'height'], true)
                    ? ($updates[$input] === '' || $updates[$input] === null ? null : (float) $updates[$input])
                    : $this->nullableString($updates[$input]);
            }
        }
        if (array_key_exists('totalOrders', $updates)) {
            $payload['total_orders'] = (int) $updates['totalOrders'];
        }
        if (array_key_exists('dueAmount', $updates)) {
            $payload['due_amount'] = $this->formatMoney($updates['dueAmount']);
        }

        $this->touchUpdate('customers', $id, $payload);
        return $this->fetchCustomerById(['id' => $id]) ?? throw new RuntimeException('Customer not found.');
    }

    public function deleteCustomer(array $params): array
    {
        $this->currentUser();
        $id = trim((string) ($params['id'] ?? ''));
        if (str_starts_with($id, 'temp-')) {
            throw new RuntimeException('Cannot delete unsaved customer. Please refresh and try again.');
        }
        $row = $this->database->fetchOne(
            'SELECT is_walkin FROM customers WHERE id = :id LIMIT 1',
            [':id' => $id]
        );
        if ($row !== null && (int) ($row['is_walkin'] ?? 0) === 1) {
            throw new RuntimeException('The walk-in customer used by the point of sale cannot be deleted.');
        }
        $this->softDelete('customers', $id);
        return ['success' => true];
    }

    public function fetchVendors(array $params = []): array
    {
        $rows = $this->database->fetchAll(
            'SELECT id, name, phone, address, total_purchases, due_amount, created_by, created_at, deleted_at, deleted_by
             FROM vendors
             WHERE deleted_at IS NULL
             ORDER BY created_at DESC'
        );

        return array_map(fn(array $row): array => $this->mapVendor($row), $rows);
    }

    public function fetchVendorsPage(array $params): array
    {
        $page = max(1, (int) ($params['page'] ?? 1));
        $pageSize = max(1, min(200, (int) ($params['pageSize'] ?? self::DEFAULT_PAGE_SIZE)));
        $offset = ($page - 1) * $pageSize;
        $search = trim((string) ($params['search'] ?? ''));

        $where = 'WHERE deleted_at IS NULL';
        $bindings = [];
        if ($search !== '') {
            $where .= " AND CONVERT(CONCAT_WS(' ', id, name, phone, address, CAST(total_purchases AS CHAR), CAST(due_amount AS CHAR), created_by, created_at) USING utf8mb4) COLLATE utf8mb4_unicode_ci LIKE :raw_vendor_search ESCAPE '='";
            $bindings[':raw_vendor_search'] = '%' . str_replace(['=', '%', '_'], ['==', '=%', '=_'], $search) . '%';
        }
        $this->appendEncodedTextFilter($where, $bindings, 'name', trim((string) ($params['name'] ?? '')), 'vendor_name');
        $this->appendEncodedTextFilter($where, $bindings, 'name', trim((string) ($params['nameNot'] ?? '')), 'vendor_name_not', true);
        $this->appendEncodedTextFilter($where, $bindings, 'phone', trim((string) ($params['phone'] ?? '')), 'vendor_phone');
        $this->appendEncodedTextFilter($where, $bindings, 'phone', trim((string) ($params['phoneNot'] ?? '')), 'vendor_phone_not', true);
        $this->appendEncodedTextFilter($where, $bindings, 'address', trim((string) ($params['address'] ?? '')), 'vendor_address');
        $this->appendEncodedTextFilter($where, $bindings, 'address', trim((string) ($params['addressNot'] ?? '')), 'vendor_address_not', true);
        foreach ([['purchases', 'total_purchases'], ['payable', 'due_amount']] as [$key, $column]) {
            $filter = is_array($params[$key] ?? null) ? $params[$key] : [];
            $operator = ['=' => '=', '≠' => '<>', '<' => '<', '>' => '>'][(string) ($filter['operator'] ?? '')] ?? null;
            if ($operator === null || !is_numeric($filter['value'] ?? null)) continue;
            $bindingKey = 'vendor_' . $key;
            $where .= " AND {$column} {$operator} :{$bindingKey}";
            $bindings[':' . $bindingKey] = (float) $filter['value'];
        }

        $countRow = $this->database->fetchOne("SELECT COUNT(*) AS count FROM vendors {$where}", $bindings);
        $rows = $this->database->fetchAll(
            "SELECT id, name, phone, address, total_purchases, due_amount, created_by, created_at, deleted_at, deleted_by
             FROM vendors
             {$where}
             ORDER BY created_at DESC, id DESC
             LIMIT {$pageSize} OFFSET {$offset}",
            $bindings
        );

        return [
            'data' => array_map(fn(array $row): array => $this->mapVendor($row), $rows),
            'count' => (int) ($countRow['count'] ?? 0),
        ];
    }

    public function fetchVendorById(array $params): ?array
    {
        $id = trim((string) ($params['id'] ?? ''));
        if ($id === '') {
            return null;
        }

        $row = $this->database->fetchOne(
            'SELECT * FROM vendors WHERE id = :id AND deleted_at IS NULL LIMIT 1',
            [':id' => $id]
        );

        return $row ? $this->mapVendor($row) : null;
    }

    public function createVendor(array $params): array
    {
        $params = $this->resolveSmartContactInput($params, 'vendor');
        $actor = $this->currentUser();
        $phone = trim((string) ($params['phone'] ?? ''));
        $name = trim((string) ($params['name'] ?? ''));
        $address = $this->nullableString($params['address'] ?? null);

        if ($phone !== '') {
            $existing = $this->database->fetchOne(
                'SELECT id FROM vendors WHERE phone = :phone AND deleted_at IS NULL LIMIT 1',
                [':phone' => $phone]
            );
            if ($existing) {
                $payload = ['updated_at' => $this->database->nowUtc()];
                if ($name !== '') $payload['name'] = $name;
                if ($address !== null) $payload['address'] = $address;
                if (count($payload) > 1) {
                    $this->touchUpdate('vendors', (string) $existing['id'], $payload);
                }
                return $this->fetchVendorById(['id' => $existing['id']]) ?? throw new RuntimeException('Failed to update existing vendor.');
            }
        }

        $id = $this->stringId($params['id'] ?? null);
        $this->database->execute(
            'INSERT INTO vendors (id, name, phone, address, total_purchases, due_amount, created_by, created_at, updated_at)
             VALUES (:id, :name, :phone, :address, :total_purchases, :due_amount, :created_by, :created_at, :updated_at)',
            [
                ':id' => $id,
                ':name' => $name,
                ':phone' => $phone,
                ':address' => $address,
                ':total_purchases' => (int) ($params['totalPurchases'] ?? 0),
                ':due_amount' => $this->formatMoney($params['dueAmount'] ?? 0),
                ':created_by' => (string) $actor['id'],
                ':created_at' => $this->database->nowUtc(),
                ':updated_at' => $this->database->nowUtc(),
            ]
        );

        return $this->fetchVendorById(['id' => $id]) ?? throw new RuntimeException('Failed to create vendor.');
    }

    public function lookupVendorBySmartInput(array $params): array
    {
        $text = trim((string) ($params['smartInput'] ?? ''));
        if ($text === '') {
            throw new ApiException('Please paste the vendor details first.', 422, 'SMART_INPUT_REQUIRED');
        }

        $resolved = $this->resolveSmartContactInput(['smartInput' => $text], 'vendor');
        $phone = trim((string) ($resolved['phone'] ?? ''));

        if ($phone === '') {
            throw new ApiException('A valid phone number could not be extracted from the text.', 422, 'SMART_NO_PHONE');
        }

        $existing = $this->database->fetchOne(
            'SELECT id FROM vendors WHERE phone = :phone AND deleted_at IS NULL LIMIT 1',
            [':phone' => $phone]
        );

        if ($existing) {
            $vendor = $this->fetchVendorById(['id' => $existing['id']]);
            return ['vendor' => $vendor, 'found' => true];
        }

        return [
            'vendor' => null,
            'found' => false,
            'extracted' => [
                'name' => trim((string) ($resolved['name'] ?? '')),
                'phone' => $phone,
                'address' => trim((string) ($resolved['address'] ?? '')),
            ],
        ];
    }

    public function updateVendor(array $params): array
    {
        $this->currentUser();
        $id = trim((string) ($params['id'] ?? ''));
        $updates = is_array($params['updates'] ?? null) ? $params['updates'] : [];
        $updates = $this->resolveSmartContactInput($updates, 'vendor');
        $payload = [];

        if (array_key_exists('name', $updates)) {
            $payload['name'] = trim((string) $updates['name']);
        }
        if (array_key_exists('phone', $updates)) {
            $payload['phone'] = trim((string) $updates['phone']);
        }
        if (array_key_exists('address', $updates)) {
            $payload['address'] = $this->nullableString($updates['address']);
        }
        if (array_key_exists('totalPurchases', $updates)) {
            $payload['total_purchases'] = (int) $updates['totalPurchases'];
        }
        if (array_key_exists('dueAmount', $updates)) {
            $payload['due_amount'] = $this->formatMoney($updates['dueAmount']);
        }

        $this->touchUpdate('vendors', $id, $payload);
        return $this->fetchVendorById(['id' => $id]) ?? throw new RuntimeException('Vendor not found.');
    }

    public function deleteVendor(array $params): array
    {
        $this->currentUser();
        $this->softDelete('vendors', trim((string) ($params['id'] ?? '')));
        return ['success' => true];
    }

    public function fetchProducts(array $params = []): array
    {
        $category = trim((string) ($params['category'] ?? ''));

        $where = 'WHERE deleted_at IS NULL';
        $bindings = [];

        if ($category !== '') {
            $where .= ' AND category = :category';
            $bindings[':category'] = $category;
        }

        $rows = $this->database->fetchAll(
            "SELECT
                id,
                name,
                slug,
                sku,
                image,
                category,
                unit_id,
                sale_price,
                purchase_price,
                stock,
                dynamic_pricing,
                sofa_cover_pricing,
                manufacturer,
                batch_lot_number,
                expiry_date,
                recommended_dose_sequence,
                notes,
                created_by,
                created_at,
                deleted_at,
                deleted_by
            FROM products {$where}
            ORDER BY created_at DESC",
            $bindings
        );

        // Map rows to unified format
        $mappedRows = [];
        foreach ($rows as $row) {
            $mappedRows[] = $this->mapProduct($row);
            $mappedRows[count($mappedRows) - 1]['itemType'] = 'product';
        }

        return $mappedRows;
    }

    public function fetchProductsPage(array $params): array
    {
        $page = max(1, (int) ($params['page'] ?? 1));
        $pageSize = max(1, min(200, (int) ($params['pageSize'] ?? self::DEFAULT_PAGE_SIZE)));
        $offset = ($page - 1) * $pageSize;
        $search = trim((string) ($params['search'] ?? ''));
        $category = trim((string) ($params['category'] ?? ''));
        $createdByIds = is_array($params['createdByIds'] ?? null) ? $params['createdByIds'] : [];

        $where = 'WHERE deleted_at IS NULL';
        $bindings = [];
        if ($search !== '') {
            // The Products page free-text box is intentionally a product-name
            // search. Structured chips remain available for category, prices,
            // stock, creator, and other fields.
            // Normalize the search string to NFC form for consistent Unicode matching
            // This ensures that composed characters (like Bengali with matras) match
            // regardless of how they were input.
            $normalizedSearch = $this->normalizeUnicodeString($search);
            $where .= " AND CONVERT(name USING utf8mb4) COLLATE utf8mb4_unicode_ci LIKE :raw_product_search ESCAPE '='";
            $bindings[':raw_product_search'] = '%' . str_replace(['=', '%', '_'], ['==', '=%', '=_'], $normalizedSearch) . '%';
        }
        if ($category !== '') {
            $this->appendEncodedTextFilter($where, $bindings, 'category', $category, 'category');
        }
        $categoryNot = trim((string) ($params['categoryNot'] ?? ''));
        $this->appendEncodedTextFilter($where, $bindings, 'category', $categoryNot, 'category_not', true);
        $name = trim((string) ($params['name'] ?? ''));
        $this->appendEncodedTextFilter($where, $bindings, 'name', $name, 'name_filter');
        $nameNot = trim((string) ($params['nameNot'] ?? ''));
        $this->appendEncodedTextFilter($where, $bindings, 'name', $nameNot, 'name_not', true);
        $sku = trim((string) ($params['sku'] ?? ''));
        $this->appendEncodedTextFilter($where, $bindings, 'sku', $sku, 'sku_filter');
        $skuNot = trim((string) ($params['skuNot'] ?? ''));
        $this->appendEncodedTextFilter($where, $bindings, 'sku', $skuNot, 'sku_not', true);
        $createdByIds = array_values(array_filter(array_map('strval', $createdByIds), static fn(string $id): bool => trim($id) !== ''));
        if ($createdByIds !== []) {
            [$placeholders, $inBindings] = $this->inClause($createdByIds, 'created_by');
            $where .= ' AND created_by IN (' . implode(', ', $placeholders) . ')';
            $bindings += $inBindings;
        }
        $createdByNotIds = is_array($params['createdByNotIds'] ?? null) ? array_values(array_filter(array_map('strval', $params['createdByNotIds']))) : [];
        if ($createdByNotIds !== []) {
            [$placeholders, $notBindings] = $this->inClause($createdByNotIds, 'product_created_by_not');
            $where .= ' AND created_by NOT IN (' . implode(', ', $placeholders) . ')';
            $bindings += $notBindings;
        }
        foreach ([['stock', 'stock'], ['salePrice', 'sale_price'], ['purchasePrice', 'purchase_price']] as [$key, $column]) {
            $filter = is_array($params[$key] ?? null) ? $params[$key] : [];
            $operator = ['=' => '=', '≠' => '<>', '<' => '<', '>' => '>'][(string) ($filter['operator'] ?? '')] ?? null;
            if ($operator === null || !is_numeric($filter['value'] ?? null)) continue;
            $bindingKey = 'product_' . strtolower(preg_replace('/(?<!^)[A-Z]/', '_$0', $key));
            $where .= " AND {$column} {$operator} :{$bindingKey}";
            $bindings[':' . $bindingKey] = (float) $filter['value'];
        }

        $countRow = $this->database->fetchOne("SELECT COUNT(*) AS count FROM products {$where}", $bindings);
        $rows = $this->database->fetchAll(
            "SELECT id, name, slug, sku, description, gallery, category, unit_id, sale_price, purchase_price, stock, sofa_cover_pricing, manufacturer, batch_lot_number, expiry_date, recommended_dose_sequence, notes, created_by, created_at, deleted_at, deleted_by
             FROM products
             {$where}
             ORDER BY created_at DESC, id DESC
             LIMIT {$pageSize} OFFSET {$offset}",
            $bindings
        );

        return [
            'data' => array_map(fn(array $row): array => $this->mapProduct($row), $rows),
            'count' => (int) ($countRow['count'] ?? 0),
        ];
    }

    public function fetchProductsMini(array $params = []): array
    {
        $rows = $this->database->fetchAll(
            "SELECT
                id,
                name,
                slug,
                sku,
                image,
                sale_price,
                purchase_price,
                stock,
                dynamic_pricing,
                sofa_cover_pricing,
                category
             FROM products WHERE deleted_at IS NULL
             ORDER BY created_at DESC
             LIMIT 100"
        );

        $mappedRows = [];
        foreach ($rows as $row) {
            $mappedRows[] = $this->mapProduct($row);
            $mappedRows[count($mappedRows) - 1]['itemType'] = 'product';
        }

        return $mappedRows;
    }

    /**
     * Check whether the batches table exists in the current database.
     * Cached for the lifetime of the request so repeated search calls
     * don't hit information_schema on every keystroke.
     */
    private function hasBatchesTable(): bool
    {
        if ($this->batchesTableExists !== null) {
            return $this->batchesTableExists;
        }

        try {
            $this->batchesTableExists = $this->database->fetchOne(
                "SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'batches' LIMIT 1"
            ) !== null;
        } catch (\Throwable) {
            $this->batchesTableExists = false;
        }

        return $this->batchesTableExists;
    }

    public function fetchProductsSearch(array $params): array
    {
        $query = trim((string) ($params['q'] ?? ''));
        $limit = max(1, min(200, (int) ($params['limit'] ?? 50)));
        if ($query === '') {
            return [];
        }

        $normalizedQuery = $this->normalizeUnicodeString($query);
        $escapedQuery = str_replace(['=', '%', '_'], ['==', '=%', '=_'], $normalizedQuery);
        $likeValue = '%' . $escapedQuery . '%';

        $sql = "(
                SELECT
                    id, name, slug, sku, image, sale_price, purchase_price,
                    stock, dynamic_pricing, sofa_cover_pricing, category, recommended_dose_sequence, 'product' AS item_type,
                    NULL AS population, NULL AS average_age_days
                 FROM products
                 WHERE deleted_at IS NULL AND (name LIKE :p_search_name OR sku LIKE :p_search_sku)
             )";

        $bindings = [
            ':p_search_name' => $likeValue,
            ':p_search_sku'  => $likeValue,
        ];

        if ($this->hasBatchesTable()) {
            $sql .= "
             UNION ALL
             (
                SELECT
                    id, name, slug, sku, image, sale_price, purchase_price,
                    population AS stock, 0 AS dynamic_pricing, NULL AS sofa_cover_pricing, '' AS category, NULL AS recommended_dose_sequence, 'batch' AS item_type,
                    population, average_age_days
                 FROM batches
                 WHERE deleted_at IS NULL AND (name LIKE :b_search_name OR sku LIKE :b_search_sku)
             )";
            $bindings[':b_search_name'] = $likeValue;
            $bindings[':b_search_sku']  = $likeValue;
        }

        $sql .= " ORDER BY name ASC, id ASC LIMIT {$limit}";

        $rows = $this->database->fetchAll($sql, $bindings);

        $mappedRows = [];
        foreach ($rows as $row) {
            $itemType = $row['item_type'] ?? 'product';
            unset($row['item_type']);
            $mapped = $this->mapProduct($row);
            $mapped['itemType'] = $itemType;
            if ($itemType === 'batch') {
                $mapped['population'] = (int) ($row['population'] ?? 0);
                $mapped['averageAgeDays'] = (int) ($row['average_age_days'] ?? 0);
            }
            $mappedRows[] = $mapped;
        }

        // Numeric-aware sort for Bengali numeral suffixes
        usort($mappedRows, fn($a, $b) => $this->compareProductNames($a['name'] ?? '', $b['name'] ?? ''));

        return $mappedRows;
    }

    /**
     * Return a bounded, deterministic product search window for order/bill
     * autocomplete controls. Unlike fetchProductsSearch this also supports an
     * empty query and exposes continuation metadata so callers never need to
     * load the whole catalog into the browser.
     */
    public function fetchProductsSearchPage(array $params): array
    {
        $query = trim((string) ($params['q'] ?? ''));
        $page = max(1, (int) ($params['page'] ?? 1));
        $pageSize = max(1, min(50, (int) ($params['pageSize'] ?? 30)));
        $offset = ($page - 1) * $pageSize;

        $productWhere = 'WHERE deleted_at IS NULL';
        $batchWhere   = 'WHERE deleted_at IS NULL';
        $bindings = [];

        if ($query !== '') {
            $normalizedQuery = $this->normalizeUnicodeString($query);
            $escapedQuery = str_replace(['=', '%', '_'], ['==', '=%', '=_'], $normalizedQuery);
            $likeValue = '%' . $escapedQuery . '%';
            $productWhere .= ' AND (name LIKE :p_search_name OR sku LIKE :p_search_sku)';
            $batchWhere   .= ' AND (name LIKE :b_search_name OR sku LIKE :b_search_sku)';
            $bindings[':p_search_name'] = $likeValue;
            $bindings[':p_search_sku']  = $likeValue;
            $bindings[':b_search_name'] = $likeValue;
            $bindings[':b_search_sku']  = $likeValue;
        }

        // Fetch one extra row instead of running a full COUNT(*) scan for
        // every autocomplete keystroke. The dropdown only needs to know
        // whether another bounded page exists.
        $sql = "(
                SELECT
                    id, name, slug, sku, image, sale_price, purchase_price,
                          stock, dynamic_pricing, sofa_cover_pricing, category, recommended_dose_sequence, 'product' AS item_type,
                    NULL AS population, NULL AS average_age_days
                 FROM products {$productWhere}
             )";

        if ($this->hasBatchesTable()) {
            $sql .= "
             UNION ALL
             (
                SELECT
                    id, name, slug, sku, image, sale_price, purchase_price,
                    population AS stock, 0 AS dynamic_pricing, NULL AS sofa_cover_pricing, '' AS category, NULL AS recommended_dose_sequence, 'batch' AS item_type,
                    population, average_age_days
                 FROM batches
                 {$batchWhere}
             )";
        }

        $sql .= " ORDER BY name ASC, id ASC LIMIT " . ($pageSize + 1) . " OFFSET {$offset}";

        $rows = $this->database->fetchAll($sql, $bindings);
        $hasMore = count($rows) > $pageSize;
        if ($hasMore) array_pop($rows);

        // Map rows to unified format
        $mappedRows = [];
        foreach ($rows as $row) {
            $itemType = $row['item_type'] ?? 'product';
            unset($row['item_type']);
            $mapped = $this->mapProduct($row);
            $mapped['itemType'] = $itemType;
            if ($itemType === 'batch') {
                $mapped['population'] = (int) ($row['population'] ?? 0);
                $mapped['averageAgeDays'] = (int) ($row['average_age_days'] ?? 0);
            }
            $mappedRows[] = $mapped;
        }

        // Re-sort so that product names sharing the same alphabetic prefix
        // but differing in trailing Bengali numerals are ordered numerically
        // (e.g. ৫, ১০, ১৫, ২০) instead of purely alphabetically.
        usort($mappedRows, fn($a, $b) => $this->compareProductNames($a['name'] ?? '', $b['name'] ?? ''));

        return [
            'data' => $mappedRows,
            'page' => $page,
            'pageSize' => $pageSize,
            'hasMore' => $hasMore,
        ];
    }

    public function fetchProductById(array $params): ?array
    {
        $id = trim((string) ($params['id'] ?? ''));
        if ($id === '') {
            return null;
        }

        $row = $this->database->fetchOne(
            'SELECT * FROM products WHERE id = :id AND deleted_at IS NULL LIMIT 1',
            [':id' => $id]
        );

        return $row ? $this->mapProduct($row) : null;
    }

    public function fetchProductImagesByIds(array $params): array
    {
        $productIds = is_array($params['productIds'] ?? null) ? $params['productIds'] : [];
        $productIds = array_values(array_filter(array_map('strval', $productIds), static fn(string $id): bool => trim($id) !== ''));
        if ($productIds === []) {
            return [];
        }

        [$placeholders, $bindings] = $this->inClause($productIds, 'product');
        return $this->database->fetchAll(
            'SELECT id, image FROM products WHERE deleted_at IS NULL AND id IN (' . implode(', ', $placeholders) . ')',
            $bindings
        );
    }

    public function createProduct(array $params): array
    {
        $actor = $this->currentUser();
        $id = $this->stringId($params['id'] ?? null);
        $name = trim((string) ($params['name'] ?? ''));
        $slug = $this->generateProductSlug($params['slug'] ?? null, $name);
        $sku = $this->normalizeProductSku($params['sku'] ?? null);
        $productImage = $this->normalizeUploadedFileValue($params['image'] ?? null, 'product-images', isset($params['imageName']) ? trim((string) $params['imageName']) : null);
        $productGallery = array_values(array_filter(array_map(fn($image) => $this->normalizeUploadedFileValue(is_string($image) ? $image : null, 'product-images'), (array) ($params['gallery'] ?? []))));
        $this->database->execute(
            'INSERT INTO products (id, name, slug, sku, image, description, gallery, category, unit_id, sale_price, purchase_price, stock, dynamic_pricing, sofa_cover_pricing, manufacturer, batch_lot_number, expiry_date, recommended_dose_sequence, notes, created_by, created_at, updated_at)
             VALUES (:id, :name, :slug, :sku, :image, :description, :gallery, :category, :unit_id, :sale_price, :purchase_price, :stock, :dynamic_pricing, :sofa_cover_pricing, :manufacturer, :batch_lot_number, :expiry_date, :recommended_dose_sequence, :notes, :created_by, :created_at, :updated_at)',
            [
                ':id' => $id,
                ':name' => $name,
                ':slug' => $slug,
                ':sku' => $sku,
                ':image' => $productImage,
                ':description' => $this->nullableString($params['description'] ?? null),
                ':gallery' => json_encode($productGallery, JSON_UNESCAPED_SLASHES),
                ':category' => $this->nullableString($params['category'] ?? null),
                ':unit_id' => $this->nullableString($params['unitId'] ?? null),
                ':sale_price' => $this->formatMoney($params['salePrice'] ?? 0),
                ':purchase_price' => $this->formatMoney($params['purchasePrice'] ?? 0),
                ':stock' => round((float) ($params['stock'] ?? 0), 3),
                ':dynamic_pricing' => $this->nullableString($params['dynamicPricing'] ?? null),
                ':sofa_cover_pricing' => $this->nullableString($params['sofaCoverPricing'] ?? null),
                ':manufacturer' => $this->nullableString($params['manufacturer'] ?? null),
                ':batch_lot_number' => $this->nullableString($params['batchLotNumber'] ?? null),
                ':expiry_date' => $this->nullableString($params['expiryDate'] ?? null),
                ':recommended_dose_sequence' => $this->nullableString($params['recommendedDoseSequence'] ?? null),
                ':notes' => $this->nullableString($params['notes'] ?? null),
                ':created_by' => (string) $actor['id'],
                ':created_at' => $this->database->nowUtc(),
                ':updated_at' => $this->database->nowUtc(),
            ]
        );
        $this->queueProductImageIndexing($id, (string) $productImage, $productGallery, true);
        $this->syncLowStockNotification($id);

        return $this->fetchProductById(['id' => $id]) ?? throw new RuntimeException('Failed to create product.');
    }

    public function duplicateProduct(array $params): array
    {
        $this->currentUser();
        $source = $this->fetchProductById(['id' => $params['id'] ?? null]);
        if ($source === null) {
            throw new RuntimeException('Product not found.');
        }

        $baseName = preg_replace('/\s+\(\d+\)$/u', '', trim((string) ($source['name'] ?? ''))) ?? trim((string) ($source['name'] ?? ''));
        $baseSlug = preg_replace('/-\d+$/', '', trim((string) ($source['slug'] ?? ''))) ?? trim((string) ($source['slug'] ?? ''));
        $baseSku = preg_replace('/-\d+$/', '', trim((string) ($source['sku'] ?? ''))) ?? trim((string) ($source['sku'] ?? ''));
        $counter = 1;

        do {
            $name = $baseName . ' (' . $counter . ')';
            $slug = $this->generateProductSlug($baseSlug !== '' ? $baseSlug . '-' . $counter : null, $name);
            $sku = $baseSku !== '' ? $baseSku . '-' . $counter : null;
            $conflict = $this->database->fetchOne(
                'SELECT id FROM products
                 WHERE LOWER(name) = LOWER(:name) OR LOWER(slug) = LOWER(:slug) OR LOWER(sku) = LOWER(:sku)
                 LIMIT 1',
                [':name' => $name, ':slug' => $slug, ':sku' => $sku]
            );
            $counter++;
        } while ($conflict !== null);

        return $this->createProduct([
            'name' => $name,
            'slug' => $slug,
            'sku' => $sku,
            'category' => $source['category'] ?? null,
            'image' => $source['image'] ?? null,
            'description' => $source['description'] ?? null,
            'gallery' => $source['gallery'] ?? [],
            'unitId' => $source['unitId'] ?? null,
            'salePrice' => $source['salePrice'] ?? 0,
            'purchasePrice' => $source['purchasePrice'] ?? 0,
            'stock' => $source['stock'] ?? 0,
            'dynamicPricing' => $source['dynamicPricing'] ?? null,
            'sofaCoverPricing' => $source['sofaCoverPricing'] ?? null,
            'manufacturer' => $source['manufacturer'] ?? null,
            'batchLotNumber' => $source['batchLotNumber'] ?? null,
            'expiryDate' => $source['expiryDate'] ?? null,
            'recommendedDoseSequence' => $source['recommendedDoseSequence'] ?? null,
            'notes' => $source['notes'] ?? null,
        ]);
    }

    public function updateProduct(array $params): array
    {
        $this->currentUser();
        $id = trim((string) ($params['id'] ?? ''));
        $updates = is_array($params['updates'] ?? null) ? $params['updates'] : [];
        $payload = [];

        $existing = $this->database->fetchOne(
            'SELECT id, name, image, gallery FROM products WHERE id = :id AND deleted_at IS NULL LIMIT 1',
            [':id' => $id]
        );
        if ($existing === null) {
            throw new RuntimeException('Product not found.');
        }

        if (array_key_exists('name', $updates)) {
            $nextName = trim((string) $updates['name']);
            if (
                $this->productIdentityNumbers((string) ($existing['name'] ?? '')) !== $this->productIdentityNumbers($nextName)
                && $this->productHasInventoryHistory($id)
            ) {
                throw new RuntimeException('This product is already used by inventory-bearing orders or bills. Create a new product instead of changing its size, quantity, or other numeric identity.');
            }
            $payload['name'] = $nextName;
        }
        if (array_key_exists('slug', $updates)) {
            $slugValue = trim((string) ($updates['slug'] ?? ''));
            $payload['slug'] = $slugValue !== '' ? $this->slugify($slugValue) : null;
        }
        if (array_key_exists('sku', $updates)) {
            $payload['sku'] = $this->normalizeProductSku($updates['sku']);
        }
        if (array_key_exists('image', $updates)) {
            $payload['image'] = $this->normalizeUploadedFileValue($updates['image'] ?? null, 'product-images', isset($updates['imageName']) ? trim((string) $updates['imageName']) : null);
        }
        if (array_key_exists('description', $updates)) $payload['description'] = $this->nullableString($updates['description']);
        if (array_key_exists('gallery', $updates)) $payload['gallery'] = json_encode(array_values(array_filter(array_map(fn($image) => $this->normalizeUploadedFileValue(is_string($image) ? $image : null, 'product-images'), (array) $updates['gallery']))), JSON_UNESCAPED_SLASHES);
        if (array_key_exists('category', $updates)) {
            $payload['category'] = $this->nullableString($updates['category']);
        }
        if (array_key_exists('unitId', $updates)) {
            $payload['unit_id'] = $this->nullableString($updates['unitId']);
        }
        if (array_key_exists('salePrice', $updates)) {
            $payload['sale_price'] = $this->formatMoney($updates['salePrice']);
        }
        if (array_key_exists('purchasePrice', $updates)) {
            $payload['purchase_price'] = $this->formatMoney($updates['purchasePrice']);
        }
        if (array_key_exists('stock', $updates)) {
            $payload['stock'] = round((float) $updates['stock'], 3);
        }
        if (array_key_exists('dynamicPricing', $updates)) {
            $payload['dynamic_pricing'] = $this->nullableString($updates['dynamicPricing']);
        }
        if (array_key_exists('sofaCoverPricing', $updates)) {
            $payload['sofa_cover_pricing'] = $this->nullableString($updates['sofaCoverPricing']);
        }
        foreach ([
            'manufacturer' => 'manufacturer', 'batchLotNumber' => 'batch_lot_number', 'expiryDate' => 'expiry_date',
            'recommendedDoseSequence' => 'recommended_dose_sequence', 'notes' => 'notes',
        ] as $input => $column) {
            if (array_key_exists($input, $updates)) {
                $payload[$column] = $this->nullableString($updates[$input]);
            }
        }

        $this->touchUpdate('products', $id, $payload);
        if (array_key_exists('image', $updates) || array_key_exists('gallery', $updates)) {
            $nextImage = array_key_exists('image', $updates) ? (string) ($payload['image'] ?? '') : (string) ($existing['image'] ?? '');
            $nextGallery = array_key_exists('gallery', $updates) ? (array) (json_decode((string) ($payload['gallery'] ?? '[]'), true) ?: []) : (array) (json_decode((string) ($existing['gallery'] ?? '[]'), true) ?: []);
            $this->queueProductImageIndexing($id, $nextImage, $nextGallery, false);
        }
        if (array_key_exists('stock', $updates) || array_key_exists('name', $updates)) {
            $this->syncLowStockNotification($id);
        }
        return $this->fetchProductById(['id' => $id]) ?? throw new RuntimeException('Product not found.');
    }

    public function deleteProduct(array $params): array
    {
        $this->currentUser();
        $id = trim((string) ($params['id'] ?? ''));
        if ($this->productHasInventoryHistory($id)) {
            throw new RuntimeException('This product is used by inventory-bearing orders or bills and cannot be deleted. Keep it for history and create a replacement product if needed.');
        }
        $this->softDelete('products', $id);
        try { $this->database->execute("UPDATE product_image_embeddings SET status = 'deleted', updated_at = :now WHERE product_id = :product", [':now' => $this->database->nowUtc(), ':product' => $id]); } catch (Throwable) { /* Migration may be pending during an upgrade. */ }
        $this->syncLowStockNotification($id);
        return ['success' => true];
    }

    private function queueProductImageIndexing(string $productId, string $mainImage, array $gallery, bool $newProduct): void
    {
        $tenantId = (string) (TenantContext::tenantId() ?? '');
        if ($tenantId === '') return;
        $images = [];
        $main = trim($mainImage);
        if ($main !== '') $images['main'] = $main;
        foreach (array_values($gallery) as $url) if (is_string($url) && trim($url) !== '') $images['gallery:' . substr(hash('sha256', trim($url)), 0, 64)] = trim($url);
        $now = $this->database->nowUtc();
        try {
            foreach ($images as $key => $url) {
                $this->database->execute(
                    "INSERT INTO product_image_embeddings (tenant_id, product_id, image_key, image_url, content_hash, status, attempts, updated_at, created_at)
                     VALUES (:tenant, :product, :image_key, :url, :hash, 'pending', 0, :now_updated, :now_created)
                     ON DUPLICATE KEY UPDATE content_hash = IF(image_url = VALUES(image_url), content_hash, VALUES(content_hash)), attempts = IF(image_url = VALUES(image_url) AND status NOT IN ('failed','deleted'), attempts, 0), status = IF(image_url = VALUES(image_url) AND status IN ('indexed','processing'), status, 'pending'), image_url = VALUES(image_url), last_error = NULL, updated_at = VALUES(updated_at)",
                    [':tenant' => $tenantId, ':product' => $productId, ':image_key' => $key, ':url' => $url, ':hash' => hash('sha256', $url), ':now_updated' => $now, ':now_created' => $now]
                );
            }
            if (!$newProduct) {
                $keep = array_keys($images);
                if ($keep === []) $this->database->execute("UPDATE product_image_embeddings SET status = 'deleted', updated_at = :now WHERE product_id = :product", [':now' => $now, ':product' => $productId]);
                else {
                    $marks = [];
                    $bindings = [':now' => $now, ':product' => $productId];
                    foreach ($keep as $index => $key) { $mark = ':k' . $index; $marks[] = $mark; $bindings[$mark] = $key; }
                    $this->database->execute("UPDATE product_image_embeddings SET status = 'deleted', updated_at = :now WHERE product_id = :product AND image_key NOT IN (" . implode(',', $marks) . ')', $bindings);
                }
            }
        } catch (Throwable) { /* Saving catalog data must remain available if indexing is not installed yet. */ }
    }

    /** @return array<int, string> */
    private function productIdentityNumbers(string $name): array
    {
        $normalized = strtr($name, [
            '০' => '0', '১' => '1', '২' => '2', '৩' => '3', '৪' => '4',
            '৫' => '5', '৬' => '6', '৭' => '7', '৮' => '8', '৯' => '9',
        ]);
        preg_match_all('/\d+/u', $normalized, $matches);
        return array_map(static fn(string $value): string => ltrim($value, '0') ?: '0', $matches[0] ?? []);
    }

    private function productHasInventoryHistory(string $productId): bool
    {
        if ($productId === '') {
            return false;
        }

        $bindings = [':product_id' => $productId];
        $order = $this->database->fetchOne(
            "SELECT id FROM orders
             WHERE deleted_at IS NULL
               AND status IN ('Processing', 'Courier assigned', 'Picked', 'Exchange processing', 'Exchange picked', 'Exchange delivered', 'Completed')
               AND JSON_VALID(items)
               AND JSON_SEARCH(items, 'one', :product_id, NULL, '$[*].productId') IS NOT NULL
             LIMIT 1",
            $bindings
        );
        if ($order !== null) {
            return true;
        }

        $bill = $this->database->fetchOne(
            "SELECT id FROM bills
             WHERE deleted_at IS NULL
               AND status IN ('Received', 'Paid')
               AND JSON_VALID(items)
               AND JSON_SEARCH(items, 'one', :product_id, NULL, '$[*].productId') IS NOT NULL
             LIMIT 1",
            $bindings
        );
        return $bill !== null;
    }

    public function fetchAccounts(array $params = []): array
    {
        $rows = $this->database->fetchAll('SELECT * FROM accounts ORDER BY created_at DESC');
        return array_map(fn(array $row): array => $this->mapAccount($row), $rows);
    }

    public function fetchAccountById(array $params): ?array
    {
        $id = trim((string) ($params['id'] ?? ''));
        if ($id === '') {
            return null;
        }

        $row = $this->database->fetchOne('SELECT * FROM accounts WHERE id = :id LIMIT 1', [':id' => $id]);
        return $row ? $this->mapAccount($row) : null;
    }

    public function createAccount(array $params): array
    {
        $this->requireAdmin();
        $id = $this->stringId($params['id'] ?? null);
        $openingBalance = $this->formatMoney($params['openingBalance'] ?? 0);
        $currentBalance = array_key_exists('currentBalance', $params)
            ? $this->formatMoney($params['currentBalance'])
            : $openingBalance;

        $this->database->execute(
            'INSERT INTO accounts (id, name, type, opening_balance, current_balance, created_at, updated_at)
             VALUES (:id, :name, :type, :opening_balance, :current_balance, :created_at, :updated_at)',
            [
                ':id' => $id,
                ':name' => trim((string) ($params['name'] ?? '')),
                ':type' => trim((string) ($params['type'] ?? 'Cash')),
                ':opening_balance' => $openingBalance,
                ':current_balance' => $currentBalance,
                ':created_at' => $this->database->nowUtc(),
                ':updated_at' => $this->database->nowUtc(),
            ]
        );

        return $this->fetchAccountById(['id' => $id]) ?? throw new RuntimeException('Failed to create account.');
    }

    public function updateAccount(array $params): array
    {
        $this->requireAdmin();
        $id = trim((string) ($params['id'] ?? ''));
        $updates = is_array($params['updates'] ?? null) ? $params['updates'] : [];
        $payload = [];
        if (array_key_exists('name', $updates)) {
            $payload['name'] = trim((string) $updates['name']);
        }
        if (array_key_exists('type', $updates)) {
            $payload['type'] = trim((string) $updates['type']);
        }
        if (array_key_exists('openingBalance', $updates)) {
            $payload['opening_balance'] = $this->formatMoney($updates['openingBalance']);
        }
        if (array_key_exists('currentBalance', $updates)) {
            $payload['current_balance'] = $this->formatMoney($updates['currentBalance']);
        }

        $this->touchUpdate('accounts', $id, $payload);
        return $this->fetchAccountById(['id' => $id]) ?? throw new RuntimeException('Account not found.');
    }

    public function deleteAccount(array $params): array
    {
        $this->requireAdmin();
        $id = trim((string) ($params['id'] ?? ''));
        $this->database->execute('DELETE FROM accounts WHERE id = :id', [':id' => $id]);
        return ['success' => true];
    }

    private function ensureSystemRecords(): void
    {
        $this->database->execute(
            "INSERT INTO categories (id, name, type, color, is_system)
             VALUES
                ('income_sales', 'Sales', 'Income', '#10B981', 1),
                ('expense_purchases', 'Purchases', 'Expense', '#EF4444', 1),
                ('expense_shipping', 'Shipping Costs', 'Expense', '#EF4444', 1)
             ON DUPLICATE KEY UPDATE id = id"
        );
        $this->database->execute(
            "INSERT INTO payment_methods (id, name, description, is_active)
             VALUES ('cash', 'Cash', 'Cash payment', 1)
             ON DUPLICATE KEY UPDATE id = id"
        );
    }

    public function fetchCategories(array $params = []): array
    {
        $this->ensureSystemRecords();
        $type = trim((string) ($params['type'] ?? ''));
        $sql = 'SELECT * FROM categories';
        $bindings = [];
        if ($type !== '') {
            $sql .= ' WHERE type = :type';
            $bindings[':type'] = $type;
        }
        $sql .= ' ORDER BY name ASC';
        $rows = $this->database->fetchAll($sql, $bindings);

        return array_map(fn(array $row): array => $this->mapCategory($row), $rows);
    }

    public function fetchCategoriesById(array $params): ?array
    {
        $row = $this->database->fetchOne(
            'SELECT * FROM categories WHERE id = :id LIMIT 1',
            [':id' => trim((string) ($params['id'] ?? ''))]
        );
        return $row ? $this->mapCategory($row) : null;
    }

    public function createCategory(array $params): array
    {
        $this->requireAdmin();
        $id = $this->stringId($params['id'] ?? null);
        $this->database->execute(
            'INSERT INTO categories (id, name, type, color, parent_id, created_at, updated_at)
             VALUES (:id, :name, :type, :color, :parent_id, :created_at, :updated_at)',
            [
                ':id' => $id,
                ':name' => trim((string) ($params['name'] ?? '')),
                ':type' => trim((string) ($params['type'] ?? 'Other')),
                ':color' => trim((string) ($params['color'] ?? '#3B82F6')),
                ':parent_id' => $this->nullableString($params['parentId'] ?? null),
                ':created_at' => $this->database->nowUtc(),
                ':updated_at' => $this->database->nowUtc(),
            ]
        );

        return $this->fetchCategoriesById(['id' => $id]) ?? throw new RuntimeException('Failed to create category.');
    }

    public function updateCategory(array $params): array
    {
        $this->requireAdmin();
        $id = trim((string) ($params['id'] ?? ''));
        $updates = is_array($params['updates'] ?? null) ? $params['updates'] : [];
        
        // Check if category is a system category
        $category = $this->database->fetchOne(
            'SELECT is_system FROM categories WHERE id = :id LIMIT 1',
            [':id' => $id]
        );
        if ($category && $category['is_system']) {
            throw new RuntimeException('System categories cannot be edited.');
        }
        
        $payload = [];
        if (array_key_exists('name', $updates)) {
            $payload['name'] = trim((string) $updates['name']);
        }
        if (array_key_exists('type', $updates)) {
            $payload['type'] = trim((string) $updates['type']);
        }
        if (array_key_exists('color', $updates)) {
            $payload['color'] = trim((string) $updates['color']);
        }
        if (array_key_exists('parentId', $updates)) {
            $payload['parent_id'] = $this->nullableString($updates['parentId']);
        }
        $this->touchUpdate('categories', $id, $payload);
        return $this->fetchCategoriesById(['id' => $id]) ?? throw new RuntimeException('Category not found.');
    }

    public function deleteCategory(array $params): array
    {
        $this->requireAdmin();
        $id = trim((string) ($params['id'] ?? ''));
        
        // Check if category is a system category
        $category = $this->database->fetchOne(
            'SELECT is_system FROM categories WHERE id = :id LIMIT 1',
            [':id' => $id]
        );
        if (($category && $category['is_system']) || in_array($id, ['income_sales', 'expense_purchases', 'expense_shipping'], true)) {
            throw new RuntimeException('System categories cannot be deleted.');
        }
        
        $this->database->execute('DELETE FROM categories WHERE id = :id', [':id' => $id]);
        return ['success' => true];
    }

    public function fetchPaymentMethods(array $params = []): array
    {
        $this->ensureSystemRecords();
        $activeOnly = !array_key_exists('activeOnly', $params) || (bool) $params['activeOnly'];
        $sql = 'SELECT * FROM payment_methods';
        if ($activeOnly) {
            $sql .= ' WHERE is_active = 1';
        }
        $sql .= ' ORDER BY name ASC';
        $rows = $this->database->fetchAll($sql);

        return array_map(fn(array $row): array => $this->mapPaymentMethod($row), $rows);
    }

    public function fetchPaymentMethodById(array $params): ?array
    {
        $row = $this->database->fetchOne(
            'SELECT * FROM payment_methods WHERE id = :id LIMIT 1',
            [':id' => trim((string) ($params['id'] ?? ''))]
        );
        return $row ? $this->mapPaymentMethod($row) : null;
    }

    public function createPaymentMethod(array $params): array
    {
        $this->requireAdmin();
        $id = $this->stringId($params['id'] ?? null);
            $this->database->execute(
                'INSERT INTO payment_methods (id, name, description, is_active, created_at, updated_at)
                 VALUES (:id, :name, :description, :is_active, :created_at, :updated_at)',
                [
                    ':id' => $id,
                    ':name' => trim((string) ($params['name'] ?? '')),
                    ':description' => $this->nullableString($params['description'] ?? null),
                    ':is_active' => 1,
                    ':created_at' => $this->database->nowUtc(),
                    ':updated_at' => $this->database->nowUtc(),
                ]
            );

        return $this->fetchPaymentMethodById(['id' => $id]) ?? throw new RuntimeException('Failed to create payment method.');
    }

    public function updatePaymentMethod(array $params): array
    {
        $this->requireAdmin();
        $id = trim((string) ($params['id'] ?? ''));
        $updates = is_array($params['updates'] ?? null) ? $params['updates'] : [];
        if ($id === 'cash' && array_key_exists('isActive', $updates) && !$updates['isActive']) {
            throw new RuntimeException('Cash is a system payment method and cannot be disabled.');
        }
        $payload = [];
        if (array_key_exists('name', $updates)) {
            $payload['name'] = trim((string) $updates['name']);
        }
        if (array_key_exists('description', $updates)) {
            $payload['description'] = $this->nullableString($updates['description']);
        }
        if (array_key_exists('isActive', $updates)) {
            $payload['is_active'] = $updates['isActive'] ? 1 : 0;
        }
        $this->touchUpdate('payment_methods', $id, $payload);
        return $this->fetchPaymentMethodById(['id' => $id]) ?? throw new RuntimeException('Payment method not found.');
    }

    public function deletePaymentMethod(array $params): array
    {
        $this->requireAdmin();
        $id = trim((string) ($params['id'] ?? ''));
        if ($id === 'cash') {
            throw new RuntimeException('Cash is a system payment method and cannot be deleted.');
        }
        $this->database->execute(
            'DELETE FROM payment_methods WHERE id = :id',
            [':id' => $id]
        );
        return ['success' => true];
    }

    public function fetchUnits(array $params = []): array
    {
        $rows = $this->database->fetchAll('SELECT * FROM units ORDER BY name ASC');
        return array_map(fn(array $row): array => $this->mapUnit($row), $rows);
    }

    public function fetchUnitById(array $params): ?array
    {
        $row = $this->database->fetchOne(
            'SELECT * FROM units WHERE id = :id LIMIT 1',
            [':id' => trim((string) ($params['id'] ?? ''))]
        );
        return $row ? $this->mapUnit($row) : null;
    }

    public function createUnit(array $params): array
    {
        $this->requireAdmin();
        $id = strtolower(trim((string) ($params['shortName'] ?? $params['id'] ?? '')));
        if ($id === '') {
            throw new RuntimeException('Unit short name is required.');
        }

        $this->database->execute(
            'INSERT INTO units (id, name, short_name, description, is_fraction, created_at, updated_at)
             VALUES (:id, :name, :short_name, :description, :is_fraction, :created_at, :updated_at)',
            [
                ':id' => $id,
                ':name' => trim((string) ($params['name'] ?? '')),
                ':short_name' => trim((string) ($params['shortName'] ?? '')),
                ':description' => $this->nullableString($params['description'] ?? null),
                ':is_fraction' => (int) (!empty($params['isFraction'])),
                ':created_at' => $this->database->nowUtc(),
                ':updated_at' => $this->database->nowUtc(),
            ]
        );

        return $this->fetchUnitById(['id' => $id]) ?? throw new RuntimeException('Failed to create unit.');
    }

    public function updateUnit(array $params): array
    {
        $this->requireAdmin();
        $id = trim((string) ($params['id'] ?? ''));
        $updates = is_array($params['updates'] ?? null) ? $params['updates'] : [];
        $payload = [];
        if (array_key_exists('name', $updates)) {
            $payload['name'] = trim((string) $updates['name']);
        }
        if (array_key_exists('shortName', $updates)) {
            $payload['short_name'] = trim((string) $updates['shortName']);
        }
        if (array_key_exists('description', $updates)) {
            $payload['description'] = $this->nullableString($updates['description']);
        }
        if (array_key_exists('isFraction', $updates)) {
            $payload['is_fraction'] = (int) !empty($updates['isFraction']);
        }
        $this->touchUpdate('units', $id, $payload);
        return $this->fetchUnitById(['id' => $id]) ?? throw new RuntimeException('Unit not found.');
    }

    public function deleteUnit(array $params): array
    {
        $this->requireAdmin();
        $this->database->execute('DELETE FROM units WHERE id = :id', [':id' => trim((string) ($params['id'] ?? ''))]);
        return ['success' => true];
    }

    public function fetchCompanySettings(array $params = []): array
    {
        $row = $this->database->fetchOne('SELECT * FROM company_settings LIMIT 1');
        $pages = $this->normalizeCompanyPages($row['pages'] ?? [], $row ?? []);
        $globalPage = $this->getGlobalCompanyPage($pages);

        return [
            'id' => (string) ($row['id'] ?? 'company-default'),
            'name' => (string) ($globalPage['name'] ?? 'Mame Pilot'),
            'tagline' => (string) ($globalPage['tagline'] ?? ($row['tagline'] ?? '')),
            'phone' => (string) ($globalPage['phone'] ?? '+880'),
            'email' => (string) ($globalPage['email'] ?? 'info@company.com'),
            'address' => (string) ($globalPage['address'] ?? ''),
            'logo' => (string) ($globalPage['logo'] ?? '/uploads/Avatar.png'),
            'pages' => $pages,
            'weightUnit' => in_array((string) ($row['weight_unit'] ?? ''), ['pound', 'kg', 'gram'], true) ? (string) $row['weight_unit'] : 'kg',
            'heightUnit' => ($row['height_unit'] ?? '') === 'feet-inches' ? 'feet-inches' : 'cm',
        ];
    }

    public function updateCompanySettings(array $params): array
    {
        $this->requireAdmin();
        if (!$this->columnExists('company_settings', 'weight_unit')) {
            $this->database->execute("ALTER TABLE `company_settings` ADD COLUMN `weight_unit` VARCHAR(16) NOT NULL DEFAULT 'kg'");
        }
        if (!$this->columnExists('company_settings', 'height_unit')) {
            $this->database->execute("ALTER TABLE `company_settings` ADD COLUMN `height_unit` VARCHAR(16) NOT NULL DEFAULT 'cm'");
        }
        if (!$this->columnExists('company_settings', 'tagline')) {
            $this->database->execute("ALTER TABLE `company_settings` ADD COLUMN `tagline` TEXT NULL");
        }
        $current = $this->fetchCompanySettings();
        $pages = [];

        if (array_key_exists('pages', $params)) {
            $pages = $this->normalizeCompanyPages($params['pages'], $current);
            if (array_key_exists('tagline', $params)) {
                $globalIndex = 0;
                foreach ($pages as $index => $page) {
                    if ((bool) ($page['isGlobalBranding'] ?? false)) {
                        $globalIndex = $index;
                        break;
                    }
                }
                $pages[$globalIndex] = $this->normalizeCompanyPage(
                    [...$pages[$globalIndex], 'tagline' => $params['tagline']],
                    $globalIndex,
                );
            }
        } else {
            $pages = $this->normalizeCompanyPages($current['pages'] ?? [], $current);
            $globalIndex = 0;

            foreach ($pages as $index => $page) {
                if ((bool) ($page['isGlobalBranding'] ?? false)) {
                    $globalIndex = $index;
                    break;
                }
            }

            $pages[$globalIndex] = $this->normalizeCompanyPage(
                [
                    ...$pages[$globalIndex],
                    'name' => $params['name'] ?? $pages[$globalIndex]['name'],
                    'tagline' => $params['tagline'] ?? $pages[$globalIndex]['tagline'],
                    'phone' => $params['phone'] ?? $pages[$globalIndex]['phone'],
                    'email' => $params['email'] ?? $pages[$globalIndex]['email'],
                    'address' => array_key_exists('address', $params) ? $params['address'] : $pages[$globalIndex]['address'],
                    'logo' => array_key_exists('logo', $params) ? $params['logo'] : $pages[$globalIndex]['logo'],
                    'isGlobalBranding' => true,
                ],
                $globalIndex
            );
            $pages = $this->normalizeCompanyPages($pages, $current);
        }

        $globalPage = $this->getGlobalCompanyPage($pages);

        $saved = $this->saveSingleton(
            'company_settings',
            'company-default',
            [
                'name' => $globalPage['name'] ?? $current['name'],
                'tagline' => $globalPage['tagline'] ?? ($current['tagline'] ?? ''),
                'phone' => $globalPage['phone'] ?? $current['phone'],
                'email' => $globalPage['email'] ?? $current['email'],
                'address' => $globalPage['address'] ?? $current['address'],
                'logo' => $globalPage['logo'] ?? $current['logo'],
                'pages' => $this->jsonEncode($pages),
                'weight_unit' => in_array((string) ($params['weightUnit'] ?? $current['weightUnit'] ?? 'kg'), ['pound', 'kg', 'gram'], true) ? (string) ($params['weightUnit'] ?? $current['weightUnit'] ?? 'kg') : 'kg',
                'height_unit' => ($params['heightUnit'] ?? $current['heightUnit'] ?? 'cm') === 'feet-inches' ? 'feet-inches' : 'cm',
            ],
            fn(): array => $this->fetchCompanySettings()
        );
        $this->purgeGlobalBrandingCache();
        return $saved;
    }

    public function fetchOrderSettings(array $params = []): array
    {
        $row = $this->database->fetchOne('SELECT * FROM order_settings LIMIT 1');
        return [
            'prefix' => (string) ($row['prefix'] ?? 'ORD-'),
            'nextNumber' => (int) ($row['next_number'] ?? 1),
        ];
    }

    public function updateOrderSettings(array $params): array
    {
        $this->requireAdmin();
        $current = $this->fetchOrderSettings();
        return $this->saveSingleton(
            'order_settings',
            'order-default',
            [
                'prefix' => $params['prefix'] ?? $current['prefix'],
                'next_number' => array_key_exists('nextNumber', $params) ? (int) $params['nextNumber'] : $current['nextNumber'],
            ],
            fn(): array => $this->fetchOrderSettings()
        );
    }

    public function fetchInvoiceSettings(array $params = []): array
    {
        $row = $this->database->fetchOne('SELECT * FROM invoice_settings LIMIT 1');
        return [
            'title' => (string) ($row['title'] ?? 'Invoice'),
            'logoWidth' => (int) ($row['logo_width'] ?? 120),
            'logoHeight' => (int) ($row['logo_height'] ?? 120),
            'footer' => (string) ($row['footer'] ?? ''),
            'enableOrderCollages' => (bool) ($row['enable_order_collages'] ?? false),
        ];
    }

    public function updateInvoiceSettings(array $params): array
    {
        $this->requireAdmin();
        $current = $this->fetchInvoiceSettings();
        return $this->saveSingleton(
            'invoice_settings',
            'invoice-default',
            [
                'title' => $params['title'] ?? $current['title'],
                'logo_width' => array_key_exists('logoWidth', $params) ? (int) $params['logoWidth'] : $current['logoWidth'],
                'logo_height' => array_key_exists('logoHeight', $params) ? (int) $params['logoHeight'] : $current['logoHeight'],
                'footer' => array_key_exists('footer', $params) ? $params['footer'] : $current['footer'],
                'enable_order_collages' => array_key_exists('enableOrderCollages', $params) ? (int) (bool) $params['enableOrderCollages'] : (int) $current['enableOrderCollages'],
            ],
            fn(): array => $this->fetchInvoiceSettings()
        );
    }

    public function fetchSystemDefaults(array $params = []): array
    {
        $row = $this->database->fetchOne('SELECT * FROM system_defaults LIMIT 1');
        $capabilitySettings = $this->fetchCapabilitySettings();
        return [
            'defaultAccountId' => (string) ($row['default_account_id'] ?? ''),
            'defaultPaymentMethod' => (string) ($row['default_payment_method'] ?? ''),
            'incomeCategoryId' => (string) ($row['income_category_id'] ?? ''),
            'expenseCategoryId' => (string) ($row['expense_category_id'] ?? ''),
            'recordsPerPage' => (int) ($row['records_per_page'] ?? 10),
            'maxTransactionAmount' => (float) ($row['max_transaction_amount'] ?? 0),
            'whiteLabel' => (bool) (($capabilitySettings['capabilities']['whitelabel'] ?? null) ?? ($row['white_label'] ?? 0)),
            'themeColor' => trim((string) ($row['theme_color'] ?? '#0f2f57')),
            'productSelectionMode' => (string) ($row['product_selection_mode'] ?? 'simple'),
            'calculateCogsFromPurchasePrice' => (bool) ($row['calculate_cogs_from_purchase_price'] ?? false),
            'automaticFraudCheckOnOrderCreation' => (bool) ($row['automatic_fraud_check_on_order_creation'] ?? false),
            'lowStockThreshold' => (int) ($row['low_stock_threshold'] ?? 10),
        ];
    }

    public function updateSystemDefaults(array $params): array
    {
        $this->requireAdmin();
        $payload = [];

        if (array_key_exists('defaultAccountId', $params)) {
            $payload['default_account_id'] = $this->nullableString($params['defaultAccountId']);
        }
        if (array_key_exists('defaultPaymentMethod', $params)) {
            $payload['default_payment_method'] = $this->nullableString($params['defaultPaymentMethod']);
        }
        if (array_key_exists('incomeCategoryId', $params)) {
            $payload['income_category_id'] = $this->nullableString($params['incomeCategoryId']);
        }
        if (array_key_exists('expenseCategoryId', $params)) {
            $payload['expense_category_id'] = $this->nullableString($params['expenseCategoryId']);
        }
        if (array_key_exists('recordsPerPage', $params)) {
            $payload['records_per_page'] = (int) $params['recordsPerPage'];
        }
        if (array_key_exists('maxTransactionAmount', $params)) {
            $payload['max_transaction_amount'] = $this->formatMoney($params['maxTransactionAmount']);
        }
        if (array_key_exists('whiteLabel', $params)) {
            $payload['white_label'] = (int) (bool) $params['whiteLabel'];
        }
        if (array_key_exists('themeColor', $params)) {
            $themeColor = $this->nullableString($params['themeColor']);
            if ($themeColor !== null) {
                $payload['theme_color'] = $themeColor;
            }
        }
        if (array_key_exists('productSelectionMode', $params)) {
            $productSelectionMode = trim((string) $params['productSelectionMode']);
            if (!in_array($productSelectionMode, ['simple', 'multi'], true)) {
                throw new ApiException(
                    'Product selection mode must be simple or multi-select.',
                    422,
                    'INVALID_PRODUCT_SELECTION_MODE'
                );
            }
            if (!$this->columnExists('system_defaults', 'product_selection_mode')) {
                $this->database->execute(
                    "ALTER TABLE `system_defaults` ADD COLUMN `product_selection_mode` VARCHAR(16) NOT NULL DEFAULT 'simple'"
                );
            }
            $payload['product_selection_mode'] = $productSelectionMode;
        }
        if (array_key_exists('calculateCogsFromPurchasePrice', $params)) {
            $enabled = (bool) $params['calculateCogsFromPurchasePrice'];
            $capabilities = (new FeatureAccess($this->database, $this->auth))->fetchCapabilities();
            if ($enabled && !empty($capabilities['purchases'])) {
                throw new ApiException('Purchase-price COGS can only be enabled when Bills & Purchases is not active.', 422, 'PURCHASE_PRICE_COGS_NOT_AVAILABLE');
            }
            if (!$this->columnExists('system_defaults', 'calculate_cogs_from_purchase_price')) {
                $this->database->execute(
                    "ALTER TABLE `system_defaults` ADD COLUMN `calculate_cogs_from_purchase_price` TINYINT(1) NOT NULL DEFAULT 0"
                );
            }
            $payload['calculate_cogs_from_purchase_price'] = (int) $enabled;
        }
        if (array_key_exists('automaticFraudCheckOnOrderCreation', $params)) {
            $autoFraudEnabled = (bool) $params['automaticFraudCheckOnOrderCreation'];
            if (!$this->columnExists('system_defaults', 'automatic_fraud_check_on_order_creation')) {
                $this->database->execute(
                    "ALTER TABLE `system_defaults` ADD COLUMN `automatic_fraud_check_on_order_creation` TINYINT(1) NOT NULL DEFAULT 0"
                );
            }
            $payload['automatic_fraud_check_on_order_creation'] = (int) $autoFraudEnabled;
        }
        if (array_key_exists('lowStockThreshold', $params)) {
            $lowStockThreshold = (int) $params['lowStockThreshold'];
            if ($lowStockThreshold < 1 || $lowStockThreshold > 99999) {
                throw new ApiException(
                    'Low stock threshold must be between 1 and 99999.',
                    422,
                    'INVALID_LOW_STOCK_THRESHOLD'
                );
            }
            if (!$this->columnExists('system_defaults', 'low_stock_threshold')) {
                $this->database->execute(
                    "ALTER TABLE `system_defaults` ADD COLUMN `low_stock_threshold` INT NOT NULL DEFAULT 10"
                );
            }
            $payload['low_stock_threshold'] = $lowStockThreshold;
        }

        $row = $this->database->fetchOne('SELECT id FROM system_defaults LIMIT 1');
        if ($row !== null) {
            $this->touchUpdate('system_defaults', (string) $row['id'], $payload);
            if (array_key_exists('lowStockThreshold', $params)) $this->syncAllLowStockNotifications();
            return $this->fetchSystemDefaults();
        }

        $saved = $this->saveSingleton(
            'system_defaults',
            'system-default',
            $payload,
            fn(): array => $this->fetchSystemDefaults()
        );
        if (array_key_exists('lowStockThreshold', $params)) $this->syncAllLowStockNotifications();
        return $saved;
    }

    private function normalizeCapabilities($value): array
    {
        $defaults = FeatureAccess::defaultCapabilities();
        $raw = is_array($value) ? $value : $this->jsonDecodeAssoc($value);
        if (!is_array($raw)) $raw = [];
        // Fold retired capability keys (whatsapp/messenger -> shared_inbox,
        // automatic_leads -> mamecx) into their replacement keys.
        foreach (['whatsapp' => 'shared_inbox', 'messenger' => 'shared_inbox', 'automatic_leads' => 'mamecx'] as $legacyKey => $targetKey) {
            if (array_key_exists($legacyKey, $raw)) {
                $raw[$targetKey] = !empty($raw[$targetKey]) || !empty($raw[$legacyKey]);
                unset($raw[$legacyKey]);
            }
        }
        foreach ($defaults as $key => $default) {
            if (array_key_exists($key, $raw)) {
                $defaults[$key] = (bool) $raw[$key];
            }
        }

        $rawSubCapabilities = $raw['subCapabilities'] ?? $raw['sub_capabilities'] ?? null;
        if (is_array($rawSubCapabilities)) {
            $defaults['subCapabilities'] = $this->normalizeSubCapabilities($rawSubCapabilities, $defaults);
        }

        // Enforce capability dependencies (AI Support mamecx requires shared_inbox).
        return FeatureAccess::enforceCapabilityRequirements($defaults);
    }

    /**
     * Fold retired capability keys into their replacement inside stored plan or
     * subscription feature JSON (whatsapp + messenger -> shared_inbox,
     * automatic_leads -> mamecx).
     */
    private function foldLegacyCapabilityFeatures(array $features): array
    {
        if (isset($features['capabilities']) && is_array($features['capabilities'])) {
            $features['capabilities'] = $this->foldLegacyCapabilityFeatures($features['capabilities']);
        }
        foreach (['whatsapp' => 'shared_inbox', 'messenger' => 'shared_inbox', 'automatic_leads' => 'mamecx'] as $legacyKey => $targetKey) {
            if (array_key_exists($legacyKey, $features)) {
                $features[$targetKey] = !empty($features[$targetKey]) || !empty($features[$legacyKey]);
                unset($features[$legacyKey]);
            }
        }
        // Enforce capability dependencies (AI Support mamecx requires shared_inbox).
        return FeatureAccess::enforceCapabilityRequirements($features);
    }

    private function normalizeSubCapabilities($value, array $parentCapabilities): array
    {
        $raw = is_array($value) ? $value : $this->jsonDecodeAssoc($value);
        $normalized = [];
        foreach (self::SUB_CAPABILITY_PARENTS as $key => $parentKey) {
            $parentEnabled = !empty($parentCapabilities[$parentKey]);
            $hasValue = is_array($raw) && array_key_exists($key, $raw);
            $subEnabled = true;
            if ($hasValue) {
                $candidate = $raw[$key];
                if (is_bool($candidate)) {
                    $subEnabled = $candidate;
                } elseif (in_array($candidate, [0, 1, '0', '1'], true)) {
                    $subEnabled = (bool) $candidate;
                }
            }
            $normalized[$key] = $parentEnabled && $subEnabled;
        }

        return $normalized;
    }

    private function capabilityRow(): ?array
    {
        return $this->tableExists('app_capability_settings')
            ? $this->database->fetchOne('SELECT * FROM app_capability_settings LIMIT 1')
            : null;
    }

    public function fetchCapabilitySettings(array $params = []): array
    {
        $row = $this->capabilityRow();
        $capabilities = $this->normalizeCapabilities($row['capabilities'] ?? null);
        $businessMode = $this->normalizeBusinessMode($row['business_mode'] ?? null);
        $capabilities['subCapabilities'] = $this->normalizeSubCapabilities($capabilities['subCapabilities'] ?? [], $capabilities);
        $maintenanceEnabled = !empty($row['maintenance_enabled'] ?? 0);
        $centralPlan = $this->centralTenantPlan();
        if ($centralPlan !== null) {
            foreach ($capabilities as $key => $value) {
                if ($key !== 'subCapabilities' && array_key_exists($key, $centralPlan['features'])) $capabilities[$key] = (bool) $centralPlan['features'][$key];
            }
            if (is_array($centralPlan['features']['subCapabilities'] ?? null)) {
                $capabilities['subCapabilities'] = $this->normalizeSubCapabilities($centralPlan['features']['subCapabilities'], $capabilities);
            }
            $maintenance = $this->centralSharedSetting('maintenance');
            if ($maintenance !== null) $maintenanceEnabled = !empty($maintenance['maintenanceEnabled'] ?? $maintenance['enabled'] ?? false);
        }

        return [
            'capabilities' => $capabilities,
            'subCapabilities' => $capabilities['subCapabilities'],
            'tierKey' => $centralPlan['plan_key'] ?? null,
            'planName' => $centralPlan['plan_name'] ?? null,
            'pricingMetadata' => $centralPlan !== null
                ? ['monthly' => $centralPlan['monthly_price'], 'yearly' => $centralPlan['yearly_price']]
                : [],
            'showInactiveSubscriptionFeatures' => !array_key_exists('show_inactive_subscription_features', $row ?? [])
                || !empty($row['show_inactive_subscription_features']),
            'maintenanceEnabled' => $maintenanceEnabled,
            'copyrightName' => trim((string) ($row['copyright_name'] ?? '')),
            'businessMode' => $businessMode,
        ];
    }

    private function normalizeBusinessMode($value): string
    {
        return in_array((string) $value, ['general_retail', 'vaccine_center', 'sofa_cover'], true)
            ? (string) $value
            : 'general_retail';
    }

    /** @return array<string, mixed> */
    private function localMaintenanceStatus(?array $row): array
    {
        $maintenanceEnabled = !empty($row['maintenance_enabled'] ?? 0);
        $endsAt = $this->toIso($row['maintenance_ends_at'] ?? null);
        if ($maintenanceEnabled && $endsAt !== null) {
            $deadline = strtotime($endsAt);
            if ($deadline !== false && $deadline <= time()) {
                $maintenanceEnabled = false;
                if ($row !== null && isset($row['id'])) {
                    $this->touchUpdate('app_capability_settings', (string) $row['id'], ['maintenance_enabled' => 0]);
                }
            }
        }

        return [
            'maintenanceEnabled' => $maintenanceEnabled,
            'maintenanceModeEnabled' => $maintenanceEnabled,
            'targetDeployments' => [],
            'deploymentScope' => 'all',
            'imageUrl' => trim((string) ($row['maintenance_image_url'] ?? '')) ?: self::MAINTENANCE_DEFAULT_IMAGE_URL,
            'caption' => trim((string) ($row['maintenance_caption'] ?? '')) ?: self::MAINTENANCE_DEFAULT_CAPTION,
            'subtitle' => trim((string) ($row['maintenance_subtitle'] ?? '')) ?: self::MAINTENANCE_DEFAULT_SUBTITLE,
            'explanation' => trim((string) ($row['maintenance_explanation'] ?? '')) ?: self::MAINTENANCE_DEFAULT_EXPLANATION,
            'endsAt' => $endsAt,
        ];
    }

    public function fetchGlobalBranding(array $params = []): array
    {
        $cacheKey = $this->globalBrandingCacheKey();
        if (function_exists('apcu_fetch')) {
            $hit = false;
            $cached = apcu_fetch($cacheKey, $hit);
            if ($hit && is_array($cached)) {
                return $cached;
            }
        }

        $cachePath = $this->globalBrandingCachePath();
        if (is_file($cachePath)) {
            $decoded = json_decode((string) @file_get_contents($cachePath), true);
            if (is_array($decoded) && isset($decoded['name'], $decoded['logo'], $decoded['version'])) {
                if (function_exists('apcu_store')) {
                    @apcu_store($cacheKey, $decoded, 86400);
                }
                return $decoded;
            }
        }

        $row = $this->database->fetchOne('SELECT name, logo, pages, updated_at FROM company_settings LIMIT 1');
        $pages = $this->normalizeCompanyPages($row['pages'] ?? [], $row ?? []);
        $globalPage = $this->getGlobalCompanyPage($pages);
        $branding = [
            'name' => (string) ($globalPage['name'] ?? $row['name'] ?? 'Mame Pilot'),
            'logo' => (string) ($globalPage['logo'] ?? $row['logo'] ?? '/uploads/Avatar.png'),
            'version' => (string) ($row['updated_at'] ?? 'default'),
        ];

        @file_put_contents($cachePath, $this->jsonEncode($branding), LOCK_EX);
        if (function_exists('apcu_store')) {
            @apcu_store($cacheKey, $branding, 86400);
        }
        return $branding;
    }

    /** @param array<string, mixed> $fallback @return array<string, mixed> */
    private function normalizeMaintenanceStatus(array $response, array $fallback): array
    {
        $deploymentScope = trim((string) ($response['deploymentScope'] ?? $response['deployment_scope'] ?? $fallback['deploymentScope'] ?? 'all'));
        if (!in_array($deploymentScope, ['all', 'include', 'exclude'], true)) {
            $deploymentScope = 'all';
        }
        $endsAtValue = trim((string) ($response['endsAt'] ?? $response['ends_at'] ?? $fallback['endsAt'] ?? ''));
        $maintenanceEnabled = !empty($response['maintenanceEnabled'] ?? $response['maintenance_enabled'] ?? $fallback['maintenanceEnabled'] ?? false);

        return [
            'maintenanceEnabled' => $maintenanceEnabled,
            'maintenanceModeEnabled' => !empty($response['maintenanceModeEnabled'] ?? $response['maintenance_mode_enabled'] ?? $fallback['maintenanceModeEnabled'] ?? $maintenanceEnabled),
            'targetDeployments' => $this->normalizeNotificationTargetRoles($response['targetDeployments'] ?? $response['target_deployments'] ?? $fallback['targetDeployments'] ?? []),
            'deploymentScope' => $deploymentScope,
            'imageUrl' => trim((string) ($response['imageUrl'] ?? $response['image_url'] ?? $fallback['imageUrl'] ?? '')) ?: self::MAINTENANCE_DEFAULT_IMAGE_URL,
            'caption' => trim((string) ($response['caption'] ?? $fallback['caption'] ?? '')) ?: self::MAINTENANCE_DEFAULT_CAPTION,
            'subtitle' => trim((string) ($response['subtitle'] ?? $fallback['subtitle'] ?? '')) ?: self::MAINTENANCE_DEFAULT_SUBTITLE,
            'explanation' => trim((string) ($response['explanation'] ?? $fallback['explanation'] ?? '')) ?: self::MAINTENANCE_DEFAULT_EXPLANATION,
            'endsAt' => $endsAtValue !== '' ? $this->toIso($endsAtValue) : null,
        ];
    }

    /** @param array<string, mixed> $status */
    private function persistLocalMaintenanceStatus(string $id, array $status): void
    {
        if ($id === '' || !$this->tableExists('app_capability_settings')) {
            return;
        }

        $endsAt = trim((string) ($status['endsAt'] ?? ''));
        $payload = [
            'maintenance_enabled' => !empty($status['maintenanceEnabled']) ? 1 : 0,
            'maintenance_image_url' => trim((string) ($status['imageUrl'] ?? '')) ?: self::MAINTENANCE_DEFAULT_IMAGE_URL,
            'maintenance_caption' => trim((string) ($status['caption'] ?? '')) ?: self::MAINTENANCE_DEFAULT_CAPTION,
            'maintenance_subtitle' => trim((string) ($status['subtitle'] ?? '')) ?: self::MAINTENANCE_DEFAULT_SUBTITLE,
            'maintenance_explanation' => trim((string) ($status['explanation'] ?? '')) ?: self::MAINTENANCE_DEFAULT_EXPLANATION,
            'maintenance_ends_at' => $endsAt !== '' ? $this->normalizeDateTimeInput($endsAt) : null,
        ];
        foreach (array_keys($payload) as $column) {
            if (!$this->columnExists('app_capability_settings', $column)) {
                unset($payload[$column]);
            }
        }
        $current = $this->capabilityRow();
        foreach ($payload as $column => $value) {
            $currentValue = $current[$column] ?? null;
            if (($currentValue === null && $value === null) || (string) $currentValue === (string) $value) {
                unset($payload[$column]);
            }
        }
        if ($payload !== []) {
            $this->touchUpdate('app_capability_settings', $id, $payload);
        }
    }

    private function absoluteMaintenanceImageUrl(string $imageUrl): string
    {
        $imageUrl = trim($imageUrl);
        if ($imageUrl === '' || $imageUrl === self::MAINTENANCE_DEFAULT_IMAGE_URL || preg_match('#^https?://#i', $imageUrl) === 1) {
            return $imageUrl !== '' ? $imageUrl : self::MAINTENANCE_DEFAULT_IMAGE_URL;
        }
        if (!str_starts_with($imageUrl, '/')) {
            return $imageUrl;
        }

        $baseUrl = rtrim(trim((string) ($this->config->get('APP_FRONTEND_URL', '') ?? '')), '/');
        if ($baseUrl === '') {
            $forwardedProto = trim((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? ''));
            $scheme = $forwardedProto !== ''
                ? strtolower(explode(',', $forwardedProto)[0])
                : ((!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http');
            $host = trim((string) ($_SERVER['HTTP_HOST'] ?? ''));
            if ($host !== '') {
                $baseUrl = $scheme . '://' . $host;
            }
        }

        return $baseUrl !== '' ? $baseUrl . $imageUrl : $imageUrl;
    }

    public function updateCapabilitySettings(array $params): array
    {
        if (empty($params['__skipDeveloperCheck'])) {
            $this->requireDeveloperUser();
        }
        if (!$this->tableExists('app_capability_settings')) {
            throw new RuntimeException('Capability settings table is missing. Run the latest migration first.');
        }
        $this->ensureCapabilitySettingsRuntimeColumns();

        $current = $this->fetchCapabilitySettings();
        $capabilities = array_key_exists('capabilities', $params)
            ? $this->normalizeCapabilities($params['capabilities'])
            : $this->normalizeCapabilities($current['capabilities'] ?? []);
        if (array_key_exists('subCapabilities', $params) || array_key_exists('sub_capabilities', $params)) {
            $capabilities['subCapabilities'] = $this->normalizeSubCapabilities(
                $params['subCapabilities'] ?? $params['sub_capabilities'] ?? [],
                $capabilities
            );
        }

        $row = $this->capabilityRow();
        $id = (string) ($row['id'] ?? 'app-capabilities-default');
$payload = [
            'capabilities' => $this->jsonEncode($capabilities),
            'copyright_name' => array_key_exists('copyrightName', $params) ? $this->nullableString($params['copyrightName']) : $this->nullableString($row['copyright_name'] ?? null),
            'show_inactive_subscription_features' => array_key_exists('showInactiveSubscriptionFeatures', $params)
                ? (!empty($params['showInactiveSubscriptionFeatures']) ? 1 : 0)
                : (int) ($row['show_inactive_subscription_features'] ?? 1),
            'maintenance_enabled' => array_key_exists('maintenanceEnabled', $params) ? (!empty($params['maintenanceEnabled']) ? 1 : 0) : (int) ($row['maintenance_enabled'] ?? 0),
            'maintenance_image_url' => array_key_exists('maintenanceImageUrl', $params) ? $this->nullableString($params['maintenanceImageUrl']) : ($row['maintenance_image_url'] ?? null),
            'maintenance_caption' => array_key_exists('maintenanceCaption', $params) ? $this->nullableString($params['maintenanceCaption']) : ($row['maintenance_caption'] ?? null),
            'maintenance_subtitle' => array_key_exists('maintenanceSubtitle', $params) ? $this->nullableString($params['maintenanceSubtitle']) : ($row['maintenance_subtitle'] ?? null),
            'maintenance_explanation' => array_key_exists('maintenanceExplanation', $params) ? $this->nullableString($params['maintenanceExplanation']) : ($row['maintenance_explanation'] ?? null),
            'maintenance_ends_at' => array_key_exists('maintenanceEndsAt', $params) && $params['maintenanceEndsAt'] ? $this->normalizeDateTimeInput((string) $params['maintenanceEndsAt']) : ($row['maintenance_ends_at'] ?? null),
            'business_mode' => $this->normalizeBusinessMode($params['businessMode'] ?? $row['business_mode'] ?? null),
        ];
        foreach (['copyright_name', 'show_inactive_subscription_features', 'maintenance_enabled', 'maintenance_image_url', 'maintenance_caption', 'maintenance_subtitle', 'maintenance_explanation', 'maintenance_ends_at', 'business_mode'] as $column) {
            if (!$this->columnExists('app_capability_settings', $column)) unset($payload[$column]);
        }
        if ($row !== null) {
            $payload['updated_at'] = $this->database->nowUtc();
            [$setClause, $bindings] = $this->database->buildSetClause($payload);
            $bindings[':id'] = $id;
            $this->database->execute("UPDATE app_capability_settings SET {$setClause} WHERE id = :id", $bindings);
        } else {
            $payload['id'] = $id;
            $payload['created_at'] = $this->database->nowUtc();
            $payload['updated_at'] = $this->database->nowUtc();
            $columns = implode(', ', array_keys($payload));
            $placeholders = implode(', ', array_map(static fn(string $column): string => ':' . $column, array_keys($payload)));
            $bindings = [];
            foreach ($payload as $column => $value) {
                $bindings[':' . $column] = $value;
            }
            $this->database->execute("INSERT INTO app_capability_settings ({$columns}) VALUES ({$placeholders})", $bindings);
        }

        $this->database->execute(
            'UPDATE system_defaults SET white_label = :white_label, updated_at = :updated_at',
            [
                ':white_label' => !empty($capabilities['whitelabel']) ? 1 : 0,
                ':updated_at' => $this->database->nowUtc(),
            ]
        );

        return $this->fetchCapabilitySettings();
    }

    private function ensureCapabilitySettingsRuntimeColumns(): void
    {
        if ($this->capabilitySettingsRuntimeSchemaChecked) {
            return;
        }
        $this->capabilitySettingsRuntimeSchemaChecked = true;

        $definitions = [
            'tier_key' => 'VARCHAR(64) NULL',
            'copyright_name' => 'VARCHAR(255) NULL',
            'show_inactive_subscription_features' => 'TINYINT(1) NOT NULL DEFAULT 1',
            'business_mode' => "VARCHAR(32) NOT NULL DEFAULT 'general_retail'",
        ];
        $missing = [];
        foreach ($definitions as $column => $definition) {
            $exists = $this->database->fetchOne(
                'SELECT 1 AS present
                 FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE()
                   AND TABLE_NAME = :table
                   AND COLUMN_NAME = :column
                 LIMIT 1',
                [':table' => 'app_capability_settings', ':column' => $column]
            );
            if ($exists === null) {
                $missing[] = sprintf('ADD COLUMN `%s` %s', $column, $definition);
            }
        }

        if ($missing !== []) {
            $this->database->execute('ALTER TABLE `app_capability_settings` ' . implode(', ', $missing));
        }
    }

    private function fetchCentralNotifications(array $params = []): array
    {
        if (!$this->isCentralTenantRequest()) return [];
        $tenantSlug = trim((string) (TenantContext::tenantSlug() ?? ''));
        if ($tenantSlug === '') return [];

        $user = $this->currentUser();
        $userId = trim((string) ($params['userId'] ?? $user['id'] ?? ''));
        $createdAfter = trim((string) ($params['createdAfter'] ?? $user['created_at'] ?? ''));
        $roles = is_array($params['targetRoles'] ?? null) ? $params['targetRoles'] : [(string) ($user['role'] ?? '')];
        $roles = array_values(array_unique(array_filter(array_map(static fn($role): string => trim((string) $role), $roles))));
        if ($userId === '' || $roles === [] || $createdAfter === '') return [];

        $bindings = [
            ':tenant_slug' => $tenantSlug,
            ':receipt_user_id' => $this->centralNotificationReceiptUserId($userId),
        ];
        $roleClauses = [];
        foreach ($roles as $index => $role) {
            $key = ':target_role_' . $index;
            $roleClauses[] = 'n.target_roles LIKE ' . $key;
            $bindings[$key] = '%' . '"' . addcslashes($role, '\\%_') . '"' . '%';
        }
        $where = ['(' . implode(' OR ', $roleClauses) . ')'];
        $where[] = 'n.created_at > :account_created_at';
        $bindings[':account_created_at'] = $createdAfter;
        $id = trim((string) ($params['id'] ?? ''));
        if ($id !== '') {
            $where[] = 'n.id = :notification_id';
            $bindings[':notification_id'] = $id;
        }
        if (empty($params['includeAll'])) {
            $where[] = 'n.is_active = 1';
            $where[] = '(n.starts_at IS NULL OR n.starts_at <= UTC_TIMESTAMP())';
            $where[] = '(n.ends_at IS NULL OR n.ends_at >= UTC_TIMESTAMP())';
        }

        $platform = new PlatformDatabase($this->config);
        $rows = $platform->fetchAll(
            'SELECT n.*, a.name AS created_by_name,
                    IFNULL(r.is_read, 0) AS is_read, r.read_at, r.action_result, r.acted_at
             FROM legacy_notifications n
             LEFT JOIN platform_administrators a ON a.id = n.created_by
             LEFT JOIN legacy_notification_receipts r
               ON r.notification_id = n.id
              AND r.tenant_slug = :tenant_slug
              AND r.user_id = :receipt_user_id
             WHERE ' . implode(' AND ', $where) . '
             ORDER BY COALESCE(n.updated_at, n.starts_at, n.created_at) DESC, n.id DESC
             LIMIT 500',
            $bindings
        );

        $items = [];
        foreach ($rows as $row) {
            $targetRoles = $this->normalizeNotificationTargetRoles($row['target_roles'] ?? []);
            if (array_intersect($roles, $targetRoles) === []) continue;
            $targetDeployments = $this->normalizeNotificationTargetRoles($row['target_deployments'] ?? []);
            $scope = trim((string) ($row['deployment_scope'] ?? 'all'));
            if (($scope === 'include' && !in_array($tenantSlug, $targetDeployments, true))
                || ($scope === 'exclude' && in_array($tenantSlug, $targetDeployments, true))) continue;
            $items[] = $row;
        }
        return $items;
    }

    private function mapCentralNotification(array $row): array
    {
        $mapped = $this->mapNotification($row);
        $mapped['isRead'] = (int) ($row['is_read'] ?? 0) === 1;
        $mapped['readAt'] = $this->toIso($row['read_at'] ?? null);
        $mapped['actionResult'] = $this->nullableString($row['action_result'] ?? null);
        $mapped['actedAt'] = $this->toIso($row['acted_at'] ?? null);
        return $mapped;
    }

    private function centralNotificationReceiptUserId(string $userId): string
    {
        return hash('sha256', (string) (TenantContext::tenantSlug() ?? '') . "\0" . $userId);
    }

    private function saveCentralNotificationReceipt(string $notificationId, array $user, ?string $actionResult = null): void
    {
        $tenantSlug = trim((string) (TenantContext::tenantSlug() ?? ''));
        $userId = trim((string) ($user['id'] ?? ''));
        if ($tenantSlug === '' || $userId === '' || $notificationId === '') return;
        $now = gmdate('Y-m-d H:i:s');
        (new PlatformDatabase($this->config))->execute(
            'INSERT INTO legacy_notification_receipts (
                notification_id, user_id, tenant_slug, user_name, user_role, is_read, read_at, action_result, acted_at
             ) VALUES (
                :notification_id, :user_id, :tenant_slug, :user_name, :user_role, 1, :read_at, :action_result, :acted_at
             ) ON DUPLICATE KEY UPDATE
                tenant_slug = VALUES(tenant_slug), user_name = VALUES(user_name), user_role = VALUES(user_role),
                is_read = 1, read_at = COALESCE(legacy_notification_receipts.read_at, VALUES(read_at)),
                action_result = COALESCE(VALUES(action_result), legacy_notification_receipts.action_result),
                acted_at = COALESCE(VALUES(acted_at), legacy_notification_receipts.acted_at),
                updated_at = UTC_TIMESTAMP()',
            [
                ':notification_id' => $notificationId,
                ':user_id' => $this->centralNotificationReceiptUserId($userId),
                ':tenant_slug' => $tenantSlug,
                ':user_name' => trim((string) ($user['name'] ?? '')) ?: 'Tenant user',
                ':user_role' => trim((string) ($user['role'] ?? '')),
                ':read_at' => $now,
                ':action_result' => $actionResult,
                ':acted_at' => $actionResult !== null ? $now : null,
            ]
        );
    }

    private function syncCentralDeploymentUsers(): void
    {
    }

    private function syncCentralNotifications(array $targetRoles = []): void
    {
    }
    public function fetchPaymentGatewaySettings(array $params = []): array
    {
        $this->requireDeveloperUser();
        $row = $this->paymentGatewaySettingsRow();

        $settings = [
            'piprapayBaseUrl' => (string) ($row['piprapay_base_url'] ?? ''),
            'piprapayApiKey' => (string) ($row['piprapay_api_key'] ?? ''),
            'piprapayMerchantId' => (string) ($row['piprapay_merchant_id'] ?? ''),
            'piprapayIpnSecret' => (string) ($row['piprapay_ipn_secret'] ?? ''),
            'piprapayWebhookUrl' => (string) ($row['piprapay_webhook_url'] ?? ''),
            'piprapayReturnUrl' => (string) ($row['piprapay_return_url'] ?? ''),
        ];
        $shared = $this->centralSharedSetting('paymentGateway');
        if ($this->isCentralTenantRequest()) {
            $visible = array_merge($settings, $shared ?? []);
            $visible['piprapayApiKey'] = '';
            $visible['piprapayIpnSecret'] = '';
            return $visible;
        }
        return $shared ?? $settings;
    }

    public function fetchLlmSettings(array $params = []): array
    {
        $this->requireDeveloperUser();
        $sharedSettings = $this->centralSharedSetting('llmSettings');
        if ($sharedSettings !== null) return $sharedSettings;
        $assignments = array_fill_keys(LlmClient::features(), null);
        $multimodalConfigurations = [];
        $multimodalAssignment = null;
        if (!$this->tableExists('llm_configurations') || !$this->tableExists('llm_feature_assignments')) {
            return ['configurations' => [], 'assignments' => $assignments, 'multimodalConfigurations' => [], 'multimodalAssignment' => null];
        }

        $client = new LlmClient($this->database, $this->config);
        $configurations = array_map(
            static fn(array $row): array => $client->mapConfiguration($row),
            $this->database->fetchAll('SELECT * FROM llm_configurations ORDER BY label ASC, created_at ASC')
        );
        foreach ($this->database->fetchAll('SELECT feature_key, configuration_id FROM llm_feature_assignments') as $row) {
            $feature = (string) ($row['feature_key'] ?? '');
            if (array_key_exists($feature, $assignments)) {
                $value = trim((string) ($row['configuration_id'] ?? ''));
                $assignments[$feature] = $value !== '' ? $value : null;
            }
        }

        if ($this->tableExists('multimodal_llm_configurations')) {
            $multimodalConfigurations = array_map(
                static fn(array $row): array => $client->mapMultimodalConfiguration($row),
                $this->database->fetchAll('SELECT * FROM multimodal_llm_configurations ORDER BY label ASC, created_at ASC')
            );
            $selected = $this->tableExists('multimodal_llm_assignments') ? $this->database->fetchOne("SELECT a.configuration_id AS id FROM multimodal_llm_assignments a INNER JOIN multimodal_llm_configurations c ON c.id = a.configuration_id WHERE a.id = 'default' AND c.enabled = 1 LIMIT 1") : null;
            if ($selected === null) $selected = $this->database->fetchOne('SELECT id FROM multimodal_llm_configurations WHERE enabled = 1 ORDER BY updated_at DESC LIMIT 1');
            $multimodalAssignment = $selected ? (string) $selected['id'] : null;
        }

        return ['configurations' => $configurations, 'assignments' => $assignments, 'multimodalConfigurations' => $multimodalConfigurations, 'multimodalAssignment' => $multimodalAssignment];
    }

    public function updateLlmSettings(array $params): array
    {
        $this->requireDeveloperUser();
        if (!$this->tableExists('llm_configurations') || !$this->tableExists('llm_feature_assignments')) {
            throw new RuntimeException('LLM settings tables are missing. Run the latest database update first.');
        }

        $rows = is_array($params['configurations'] ?? null) ? array_values($params['configurations']) : [];
        if (count($rows) > 100) throw new ApiException('You can save up to 100 LLM configurations.', 422);
        $client = new LlmClient($this->database, $this->config);
        $configurations = [];
        $ids = [];
        foreach ($rows as $row) {
            if (!is_array($row)) continue;
            $config = $client->normalizeConfiguration($row);
            $id = trim((string) ($config['id'] ?? '')) ?: $this->uuid4();
            if (!preg_match('/^[A-Za-z0-9_-]{1,64}$/', $id)) throw new ApiException('An LLM configuration has an invalid id.', 422);
            if (array_key_exists($id, $ids)) throw new ApiException('Duplicate LLM configuration id.', 422);
            if ($config['label'] === '') throw new ApiException('Every LLM configuration needs a name.', 422);
            if ($config['apiKey'] === '') throw new ApiException($config['label'] . ' needs an API key.', 422);
            if ($config['model'] === '') throw new ApiException($config['label'] . ' needs a model.', 422);
            $config['id'] = $id;
            $configurations[] = $config;
            $ids[$id] = [
                'enabled' => (bool) $config['enabled'],
                'supportsToolCalling' => (bool) $config['supportsToolCalling'],
                'supportsVision' => (bool) $config['supportsVision'],
                'supportsAudio' => (bool) $config['supportsAudio'],
            ];
        }

        $multimodalRows = is_array($params['multimodalConfigurations'] ?? null) ? array_values($params['multimodalConfigurations']) : [];
        if (count($multimodalRows) > 100) throw new ApiException('You can save up to 100 multimodal model configurations.', 422);
        $multimodalConfigurations = [];
        $multimodalIds = [];
        foreach ($multimodalRows as $row) {
            if (!is_array($row)) continue;
            $config = $client->normalizeConfiguration($row);
            $id = trim((string) ($config['id'] ?? '')) ?: $this->uuid4();
            if (!preg_match('/^[A-Za-z0-9_-]{1,64}$/', $id)) throw new ApiException('A multimodal configuration has an invalid id.', 422);
            if (array_key_exists($id, $multimodalIds)) throw new ApiException('Duplicate multimodal configuration id.', 422);
            if ($config['label'] === '') throw new ApiException('Every multimodal configuration needs a name.', 422);
            if ($config['apiKey'] === '') throw new ApiException($config['label'] . ' needs an API key.', 422);
            if ($config['model'] === '') throw new ApiException($config['label'] . ' needs a model.', 422);
            $config['id'] = $id;
            $config['systemPrompt'] = trim((string) ($row['systemPrompt'] ?? ''));
            $config['temperature'] = max(0, min(2, (float) ($row['temperature'] ?? 0.1)));
            $config['maxTokens'] = max(64, min(16384, (int) ($row['maxTokens'] ?? 4096)));
            $config['supportsVision'] = !array_key_exists('supportsVision', $row) || !empty($row['supportsVision']);
            $config['supportsAudio'] = !array_key_exists('supportsAudio', $row) || !empty($row['supportsAudio']);
            $multimodalConfigurations[] = $config;
            $multimodalIds[$id] = (bool) $config['enabled'];
        }
        $selectedMultimodal = trim((string) ($params['multimodalAssignment'] ?? ''));
        if ($selectedMultimodal !== '' && !array_key_exists($selectedMultimodal, $multimodalIds)) throw new ApiException('The selected multimodal model does not exist.', 422);
        if ($selectedMultimodal !== '' && !$multimodalIds[$selectedMultimodal]) throw new ApiException('The selected multimodal model is disabled.', 422);

        $submittedAssignments = is_array($params['assignments'] ?? null) ? $params['assignments'] : [];
        $assignments = [];
        foreach (LlmClient::features() as $feature) {
            $configurationId = trim((string) ($submittedAssignments[$feature] ?? ''));
            if ($configurationId !== '' && !array_key_exists($configurationId, $ids)) {
                throw new ApiException('The selected model for ' . str_replace('_', ' ', $feature) . ' does not exist.', 422);
            }
            if ($configurationId !== '' && empty($ids[$configurationId]['enabled'])) {
                throw new ApiException('The selected model for ' . str_replace('_', ' ', $feature) . ' is disabled.', 422);
            }
            if ($feature === 'mame_ai_reasoning' && $configurationId !== '' && empty($ids[$configurationId]['supportsToolCalling'])) {
                throw new ApiException('The Mame AI reasoning profile must be marked as supporting tool calls.', 422);
            }
            if ($feature === 'mame_ai_multimodal' && $configurationId !== '' && empty($ids[$configurationId]['supportsVision']) && empty($ids[$configurationId]['supportsAudio'])) {
                throw new ApiException('The Mame AI multimodal profile must support image or audio input.', 422);
            }
            $assignments[$feature] = $configurationId !== '' ? $configurationId : null;
        }

        $this->database->transaction(function () use ($configurations, $ids, $assignments, $multimodalConfigurations, $multimodalIds, $selectedMultimodal): void {
            foreach ($configurations as $config) {
                $this->database->execute(
                    'INSERT INTO llm_configurations (
                        id, label, provider, enabled, base_url, api_key, model, organization, project,
                        site_url, app_name, anthropic_version, supports_tool_calling, supports_structured_output,
                        supports_vision, supports_audio, context_window_tokens, default_output_tokens, created_at, updated_at
                     ) VALUES (
                        :id, :label, :provider, :enabled, :base_url, :api_key, :model, :organization, :project,
                        :site_url, :app_name, :anthropic_version, :supports_tool_calling, :supports_structured_output,
                        :supports_vision, :supports_audio, :context_window_tokens, :default_output_tokens, :created_at, :updated_at
                     ) ON DUPLICATE KEY UPDATE
                        label = VALUES(label), provider = VALUES(provider), enabled = VALUES(enabled),
                        base_url = VALUES(base_url), api_key = VALUES(api_key), model = VALUES(model),
                        organization = VALUES(organization), project = VALUES(project), site_url = VALUES(site_url),
                        app_name = VALUES(app_name), anthropic_version = VALUES(anthropic_version),
                        supports_tool_calling = VALUES(supports_tool_calling), supports_structured_output = VALUES(supports_structured_output),
                        supports_vision = VALUES(supports_vision), supports_audio = VALUES(supports_audio),
                        context_window_tokens = VALUES(context_window_tokens), default_output_tokens = VALUES(default_output_tokens),
                        updated_at = VALUES(updated_at)',
                    [
                        ':id' => $config['id'],
                        ':label' => $config['label'],
                        ':provider' => $config['provider'],
                        ':enabled' => $config['enabled'] ? 1 : 0,
                        ':base_url' => $config['baseUrl'],
                        ':api_key' => $config['apiKey'],
                        ':model' => $config['model'],
                        ':organization' => $this->nullableString($config['organization']),
                        ':project' => $this->nullableString($config['project']),
                        ':site_url' => $this->nullableString($config['siteUrl']),
                        ':app_name' => $this->nullableString($config['appName']),
                        ':anthropic_version' => $config['anthropicVersion'],
                        ':supports_tool_calling' => $config['supportsToolCalling'] ? 1 : 0,
                        ':supports_structured_output' => $config['supportsStructuredOutput'] ? 1 : 0,
                        ':supports_vision' => $config['supportsVision'] ? 1 : 0,
                        ':supports_audio' => $config['supportsAudio'] ? 1 : 0,
                        ':context_window_tokens' => $config['contextWindowTokens'],
                        ':default_output_tokens' => $config['defaultOutputTokens'],
                        ':created_at' => $this->database->nowUtc(),
                        ':updated_at' => $this->database->nowUtc(),
                    ]
                );
            }

            if ($ids === []) {
                $this->database->execute('DELETE FROM llm_configurations');
            } else {
                $bindings = [];
                $placeholders = [];
                foreach (array_keys($ids) as $index => $id) {
                    $key = ':llm_keep_' . $index;
                    $placeholders[] = $key;
                    $bindings[$key] = $id;
                }
                $this->database->execute('DELETE FROM llm_configurations WHERE id NOT IN (' . implode(', ', $placeholders) . ')', $bindings);
            }

            foreach ($assignments as $feature => $configurationId) {
                $this->database->execute(
                    'INSERT INTO llm_feature_assignments (feature_key, configuration_id, created_at, updated_at)
                     VALUES (:feature_key, :configuration_id, :created_at, :updated_at)
                     ON DUPLICATE KEY UPDATE configuration_id = VALUES(configuration_id), updated_at = VALUES(updated_at)',
                    [
                        ':feature_key' => $feature,
                        ':configuration_id' => $configurationId,
                        ':created_at' => $this->database->nowUtc(),
                        ':updated_at' => $this->database->nowUtc(),
                    ]
                );
            }

            if ($this->tableExists('multimodal_llm_configurations')) {
                foreach ($multimodalConfigurations as $config) {
                    $this->database->execute(
                        'INSERT INTO multimodal_llm_configurations (id, label, provider, enabled, base_url, api_key, model, organization, project, site_url, app_name, anthropic_version, system_prompt, temperature, max_tokens, supports_vision, supports_audio, created_at, updated_at)
                         VALUES (:id, :label, :provider, :enabled, :base_url, :api_key, :model, :organization, :project, :site_url, :app_name, :anthropic_version, :system_prompt, :temperature, :max_tokens, :supports_vision, :supports_audio, :created_at, :updated_at)
                         ON DUPLICATE KEY UPDATE label = VALUES(label), provider = VALUES(provider), enabled = VALUES(enabled), base_url = VALUES(base_url), api_key = VALUES(api_key), model = VALUES(model), organization = VALUES(organization), project = VALUES(project), site_url = VALUES(site_url), app_name = VALUES(app_name), anthropic_version = VALUES(anthropic_version), system_prompt = VALUES(system_prompt), temperature = VALUES(temperature), max_tokens = VALUES(max_tokens), supports_vision = VALUES(supports_vision), supports_audio = VALUES(supports_audio), updated_at = VALUES(updated_at)',
                        [':id' => $config['id'], ':label' => $config['label'], ':provider' => $config['provider'], ':enabled' => $config['enabled'] ? 1 : 0, ':base_url' => $config['baseUrl'], ':api_key' => $config['apiKey'], ':model' => $config['model'], ':organization' => $this->nullableString($config['organization']), ':project' => $this->nullableString($config['project']), ':site_url' => $this->nullableString($config['siteUrl']), ':app_name' => $this->nullableString($config['appName']), ':anthropic_version' => $config['anthropicVersion'], ':system_prompt' => $config['systemPrompt'], ':temperature' => $config['temperature'], ':max_tokens' => $config['maxTokens'], ':supports_vision' => $config['supportsVision'] ? 1 : 0, ':supports_audio' => $config['supportsAudio'] ? 1 : 0, ':created_at' => $this->database->nowUtc(), ':updated_at' => $this->database->nowUtc()]
                    );
                }
                if ($multimodalIds === []) $this->database->execute('DELETE FROM multimodal_llm_configurations');
                else {
                    [$placeholders, $bindings] = $this->inClause(array_keys($multimodalIds), 'multimodal_keep');
                    $this->database->execute('DELETE FROM multimodal_llm_configurations WHERE id NOT IN (' . implode(', ', $placeholders) . ')', $bindings);
                }
                if ($this->tableExists('multimodal_llm_assignments')) {
                    $this->database->execute('INSERT INTO multimodal_llm_assignments (id, configuration_id, updated_at) VALUES (\'default\', :configuration, :updated) ON DUPLICATE KEY UPDATE configuration_id = VALUES(configuration_id), updated_at = VALUES(updated_at)', [':configuration' => $selectedMultimodal !== '' ? $selectedMultimodal : null, ':updated' => $this->database->nowUtc()]);
                }
            }
        });

        return $this->fetchLlmSettings();
    }

    public function discoverLlmModels(array $params): array
    {
        $this->requireDeveloperUser();
        $configuration = is_array($params['configuration'] ?? null) ? $params['configuration'] : $params;
        $models = (new LlmClient($this->database, $this->config))->discoverModels($configuration);
        return ['models' => $models];
    }

    public function fetchBeSmartSettings(array $params = []): array
    {
        $this->currentUser();
        $row = $this->tableExists('be_smart_settings')
            ? $this->database->fetchOne('SELECT * FROM be_smart_settings LIMIT 1')
            : null;
        return [
            'smartCustomerAdding' => !empty($row['smart_customer_adding'] ?? false),
            'smartVendorAdding' => !empty($row['smart_vendor_adding'] ?? false),
            'smartOrderCustomerSelection' => !empty($row['smart_order_customer_selection'] ?? false),
            'smartBillVendorSelection' => !empty($row['smart_bill_vendor_selection'] ?? false),
        ];
    }

    public function updateBeSmartSettings(array $params): array
    {
        $this->requireAdmin();
        if (!$this->tableExists('be_smart_settings')) {
            throw new RuntimeException('Be smart settings are missing. Run the latest database update first.');
        }
        return $this->saveSingleton(
            'be_smart_settings',
            'be-smart-default',
            [
                'smart_customer_adding' => !empty($params['smartCustomerAdding']) ? 1 : 0,
                'smart_vendor_adding' => !empty($params['smartVendorAdding']) ? 1 : 0,
                'smart_order_customer_selection' => !empty($params['smartOrderCustomerSelection']) ? 1 : 0,
                'smart_bill_vendor_selection' => !empty($params['smartBillVendorSelection']) ? 1 : 0,
            ],
            fn(): array => $this->fetchBeSmartSettings()
        );
    }

    public function fetchAgentSettings(array $params = []): array
    {
        $this->requireDeveloperUser();
        $row = $this->tableExists('agent_settings')
            ? $this->database->fetchOne('SELECT * FROM agent_settings LIMIT 1')
            : null;

        $queue = $this->tableExists('agent_runs') ? $this->database->fetchOne("SELECT COUNT(*) AS count FROM agent_runs WHERE status = 'queued'") : null;
        $heartbeat = trim((string) ($row['worker_last_heartbeat'] ?? ''));
        return [
            'enabled' => !empty($row['enabled'] ?? 0),
            'showPlanActivity' => !empty($row['show_reasoning_summaries'] ?? 1),
            'showToolActivity' => !empty($row['show_tool_activity'] ?? 1),
            'maxReasoningSteps' => max(1, (int) ($row['max_reasoning_steps'] ?? 8)),
            'maxToolCalls' => max(1, (int) ($row['max_tool_calls'] ?? 12)),
            'queryRowLimit' => max(1, (int) ($row['query_row_limit'] ?? 100)),
            'queryTimeoutMs' => max(1000, (int) ($row['query_timeout_ms'] ?? 15000)),
            'queryMaxColumns' => max(1, (int) ($row['query_max_columns'] ?? 30)),
            'queryMaxBytes' => max(10000, (int) ($row['query_max_bytes'] ?? 100000)),
            'runTimeoutSeconds' => max(30, (int) ($row['run_timeout_seconds'] ?? 240)),
            'contextBudgetTokens' => max(1000, (int) ($row['context_budget_tokens'] ?? 12000)),
            'maxOutputTokens' => max(64, (int) ($row['max_output_tokens'] ?? 4096)),
            'retryLimit' => max(0, (int) ($row['retry_limit'] ?? 2)),
            'confirmationExpiryMinutes' => max(1, (int) ($row['confirmation_expiry_minutes'] ?? 15)),
            'leaseSeconds' => max(30, (int) ($row['lease_seconds'] ?? 90)),
            'workerReady' => $heartbeat !== '' && strtotime($heartbeat) >= time() - 300,
            'queueDepth' => (int) ($queue['count'] ?? 0),
            'workerLastHeartbeat' => $heartbeat !== '' ? $heartbeat : null,
            'workerLastSuccessAt' => $row['worker_last_success_at'] ?? null,
            'workerLastErrorAt' => $row['worker_last_error_at'] ?? null,
            'workerLastError' => trim((string) ($row['worker_last_error'] ?? '')) ?: null,
        ];
    }

    public function updateAgentSettings(array $params): array
    {
        $this->requireDeveloperUser();
        if (!$this->tableExists('agent_settings')) {
            throw new RuntimeException('Agent settings table is missing. Run the latest migration first.');
        }

        $payload = [
            'enabled' => !empty($params['enabled'] ?? false) ? 1 : 0,
            'show_reasoning_summaries' => !empty($params['showPlanActivity'] ?? $params['showReasoningSummaries'] ?? true) ? 1 : 0,
            'show_tool_activity' => !empty($params['showToolActivity'] ?? true) ? 1 : 0,
            'max_reasoning_steps' => max(1, (int) ($params['maxReasoningSteps'] ?? 8)),
            'max_tool_calls' => max(1, (int) ($params['maxToolCalls'] ?? 12)),
            'query_row_limit' => max(1, (int) ($params['queryRowLimit'] ?? 100)),
            'query_timeout_ms' => max(1000, (int) ($params['queryTimeoutMs'] ?? 15000)),
            'query_max_columns' => max(1, min(100, (int) ($params['queryMaxColumns'] ?? 30))),
            'query_max_bytes' => max(10000, min(1000000, (int) ($params['queryMaxBytes'] ?? 100000))),
            'run_timeout_seconds' => max(30, min(900, (int) ($params['runTimeoutSeconds'] ?? 240))),
            'context_budget_tokens' => max(1000, min(200000, (int) ($params['contextBudgetTokens'] ?? 12000))),
            'max_output_tokens' => max(64, min(65536, (int) ($params['maxOutputTokens'] ?? 4096))),
            'retry_limit' => max(0, min(5, (int) ($params['retryLimit'] ?? 2))),
            'confirmation_expiry_minutes' => max(1, min(120, (int) ($params['confirmationExpiryMinutes'] ?? 15))),
            'lease_seconds' => max(30, min(300, (int) ($params['leaseSeconds'] ?? 90))),
        ];

        $this->saveSingleton('agent_settings', 'agent-settings-default', $payload, fn(): array => $this->fetchAgentSettings());
        return $this->fetchAgentSettings();
    }

    public function fetchBusinessGrowthSettings(array $params = []): array
    {
        $this->requireDeveloperUser();
        $row = $this->tableExists('business_growth_settings')
            ? $this->database->fetchOne('SELECT * FROM business_growth_settings LIMIT 1')
            : null;

        return [
            'recommendationCacheHours' => max(1, (int) ($row['recommendation_cache_hours'] ?? 6)),
        ];
    }

    public function updateBusinessGrowthSettings(array $params): array
    {
        $this->requireDeveloperUser();
        if (!$this->tableExists('business_growth_settings')) {
            throw new RuntimeException('Business growth settings table is missing. Run the latest migration first.');
        }

        $payload = [
            'recommendation_cache_hours' => max(1, (int) ($params['recommendationCacheHours'] ?? 6)),
        ];

        $this->saveSingleton('business_growth_settings', 'business-growth-default', $payload, fn(): array => $this->fetchBusinessGrowthSettings());
        return $this->fetchBusinessGrowthSettings();
    }

    public function updatePaymentGatewaySettings(array $params): array
    {
        $this->assertNotCentralTenantSettingWrite('Payment gateway');
        $this->requireDeveloperUser();
        if (!$this->tableExists('payment_gateway_settings')) {
            throw new RuntimeException('Payment gateway settings table is missing. Run the latest migration first.');
        }

        $row = $this->database->fetchOne('SELECT id FROM payment_gateway_settings LIMIT 1');
        $id = (string) ($row['id'] ?? 'payment-gateway-default');
        $payload = [
            'piprapay_base_url' => $this->nullableString($params['piprapayBaseUrl'] ?? null),
            'piprapay_api_key' => $this->nullableString($params['piprapayApiKey'] ?? null),
            'piprapay_merchant_id' => $this->nullableString($params['piprapayMerchantId'] ?? null),
            'piprapay_ipn_secret' => $this->nullableString($params['piprapayIpnSecret'] ?? null),
            'piprapay_webhook_url' => $this->nullableString($params['piprapayWebhookUrl'] ?? null),
            'piprapay_return_url' => $this->nullableString($params['piprapayReturnUrl'] ?? null),
        ];

        if ($row !== null) {
            $this->touchUpdate('payment_gateway_settings', $id, $payload);
        } else {
            $payload['id'] = $id;
            $payload['created_at'] = $this->database->nowUtc();
            $payload['updated_at'] = $this->database->nowUtc();
            $columns = implode(', ', array_keys($payload));
            $placeholders = implode(', ', array_map(static fn(string $column): string => ':' . $column, array_keys($payload)));
            $bindings = [];
            foreach ($payload as $column => $value) {
                $bindings[':' . $column] = $value;
            }
            $this->database->execute("INSERT INTO payment_gateway_settings ({$columns}) VALUES ({$placeholders})", $bindings);
        }

        return $this->fetchPaymentGatewaySettings();
    }

    public function fetchLocalUsageSummary(array $params = []): array
    {
        $this->requireDeveloperUser();
        $count = function (string $table, string $where = ''): int {
            if (!$this->tableExists($table)) {
                return 0;
            }
            $row = $this->database->fetchOne("SELECT COUNT(*) AS count FROM {$table} {$where}");
            return (int) ($row['count'] ?? 0);
        };

        return [
            'activeUsers' => $count('users', 'WHERE deleted_at IS NULL AND COALESCE(is_system, 0) = 0'),
            'totalTransactions' => $count('transactions', 'WHERE deleted_at IS NULL'),
            'totalOrders' => $count('orders', 'WHERE deleted_at IS NULL'),
            'totalBills' => $count('bills', 'WHERE deleted_at IS NULL'),
            'totalCustomers' => $count('customers', 'WHERE deleted_at IS NULL'),
            'totalProducts' => $count('products', 'WHERE deleted_at IS NULL'),
        ];
    }

    public function initiatePipraPayCheckout(array $params): array
    {
        $user = $this->currentUser();
        if (!$this->hasAdminAccess((string) ($user['role'] ?? ''))) {
            throw new ApiException('Admin access required.', 403, 'ADMIN_ACCESS_REQUIRED');
        }
        if (!$this->tableExists('payment_gateway_settings') || !$this->tableExists('service_subscription_payments')) {
            throw new RuntimeException('Payment gateway tables are missing. Run the latest migration first.');
        }

        $gateway = $this->paymentGatewaySettingsRow();
        if (!is_array($gateway)) {
            // Create a default entry if none exists
            $defaultId = $this->uuid4();
            $this->database->execute(
                'INSERT INTO payment_gateway_settings (id) VALUES (:id)',
                [':id' => $defaultId]
            );
            $gateway = $this->paymentGatewaySettingsRow();
            if (!is_array($gateway)) {
                throw new RuntimeException('Failed to initialize PipraPay gateway settings.');
            }
        }
        $gatewayBaseUrl = trim((string) ($gateway['piprapay_base_url'] ?? ''));
        $gatewayBaseUrl = rtrim($gatewayBaseUrl, '/');
        $baseUrl = $gatewayBaseUrl;
        $apiKey = trim((string) ($gateway['piprapay_api_key'] ?? ''));
        if ($baseUrl === '' || $apiKey === '') {
            throw new RuntimeException('PipraPay is not configured yet. Add the base URL and API key in Platform manager > Shared settings > Payment Gateway.');
        }

        $interval = trim((string) ($params['interval'] ?? 'monthly')) === 'yearly' ? 'yearly' : 'monthly';
        $this->expireStalePipraPaySubscriptionPayments();
        $capabilitySettings = $this->fetchCapabilitySettings();
        $pricing = is_array($capabilitySettings['pricingMetadata'] ?? null) ? $capabilitySettings['pricingMetadata'] : [];
        $centralPlan = $this->centralTenantPlan();
        if ($this->isCentralTenantRequest() && $centralPlan === null) {
            throw new RuntimeException('This tenant has no subscription plan assigned. Ask the platform developer to assign one.');
        }
        $amount = $centralPlan !== null
            ? max(0.0, (float) ($centralPlan[$interval === 'yearly' ? 'yearly_price' : 'monthly_price'] ?? 0))
            : max(0.0, (float) ($pricing[$interval] ?? 0));
        if ($amount <= 0 && $centralPlan === null) {
            $amount = max(0.0, (float) ($params['amount'] ?? 0));
        }
        if ($amount <= 0 && $centralPlan === null) {
            $overview = $this->buildServiceSubscriptionOverview($user);
            $amount = (float) ($overview['totalAmount'] ?? 0);
        }
        if ($amount <= 0) {
            throw new RuntimeException('Checkout amount must be greater than zero.');
        }

        $settings = $this->tableExists('service_subscription_settings') ? $this->database->fetchOne('SELECT * FROM service_subscription_settings LIMIT 1') : null;
        $billingVersion = max(1, (int) ($settings['billing_version'] ?? 1));
        $existingPayment = $this->database->fetchOne(
            "SELECT id, status, local_reference, gateway_payment_id, transaction_id
             FROM service_subscription_payments
             WHERE billing_version = :billing_version AND status IN ('processing', 'approved')
             ORDER BY submitted_at DESC LIMIT 1",
            [':billing_version' => $billingVersion]
        );
        if ($existingPayment !== null) {
            $existingStatus = strtolower((string) ($existingPayment['status'] ?? 'processing'));
            $existingTransactionId = trim((string) ($existingPayment['gateway_payment_id'] ?? $existingPayment['transaction_id'] ?? ''));
            $existingReference = trim((string) ($existingPayment['local_reference'] ?? ''));
            if ($existingStatus === 'approved') {
                return [
                    'checkoutUrl' => null,
                    'localReference' => $existingReference,
                    'gatewayPaymentId' => $existingTransactionId,
                    'alreadyPaid' => true,
                    'transactionId' => $existingTransactionId,
                    'message' => 'This subscription period has already been paid. No new payment was created.',
                ];
            }
            if (empty($params['replaceProcessingPayment'])) {
                throw new RuntimeException('A subscription payment is already processing. Confirm replacement before starting another checkout.');
            }
            if (trim((string) ($existingPayment['gateway_payment_id'] ?? '')) === '') {
                throw new RuntimeException('The current payment cannot be verified yet. Please try again shortly before starting another checkout.');
            }

            $verification = $this->verifyPipraPayPayment([
                'ppId' => (string) $existingPayment['gateway_payment_id'],
                'reference' => $existingReference,
            ]);
            if (!empty($verification['paid'])) {
                return [
                    'checkoutUrl' => null,
                    'localReference' => (string) ($verification['reference'] ?? $existingReference),
                    'gatewayPaymentId' => $existingTransactionId,
                    'alreadyPaid' => true,
                    'transactionId' => $existingTransactionId,
                    'message' => 'The previous payment was received. No new payment was created.',
                ];
            }
            if (($verification['paymentOutcome'] ?? '') === 'pending') {
                $cancelledAt = $this->database->nowUtc();
                $cancelledCount = $this->database->execute(
                    "UPDATE service_subscription_payments
                     SET status = 'cancelled', processed_at = :processed_at, updated_at = :updated_at
                     WHERE id = :id AND status = 'processing'",
                    [':processed_at' => $cancelledAt, ':updated_at' => $cancelledAt, ':id' => (string) $existingPayment['id']]
                );
                if ($cancelledCount === 0) {
                    $latestStatus = $this->database->fetchOne(
                        'SELECT status FROM service_subscription_payments WHERE id = :id LIMIT 1',
                        [':id' => (string) $existingPayment['id']]
                    );
                    if (strtolower((string) ($latestStatus['status'] ?? '')) === 'approved') {
                        return [
                            'checkoutUrl' => null,
                            'localReference' => $existingReference,
                            'gatewayPaymentId' => $existingTransactionId,
                            'alreadyPaid' => true,
                            'transactionId' => $existingTransactionId,
                            'message' => 'The previous payment was received. No new payment was created.',
                        ];
                    }
                    throw new RuntimeException('The current payment changed while it was being verified. Refresh and try again.');
                }
            } elseif (!in_array(($verification['paymentOutcome'] ?? ''), ['failed', 'canceled', 'cancelled'], true)) {
                throw new RuntimeException('The current payment could not be confirmed as pending. No replacement was started.');
            }
        }
        $reference = 'SUB-' . strtoupper(substr($this->uuid4(), 0, 12));

        $host = (string) ($_SERVER['HTTP_HOST'] ?? '');
        $forwardedProto = strtolower(trim(explode(',', (string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? ''))[0]));
        $scheme = $forwardedProto === 'https' || (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
        $returnBase = $scheme . '://' . $host;
        $metadataArray = [
            'type' => $centralPlan !== null ? 'tenant_plan_subscription' : 'service_subscription',
            'local_reference' => $reference,
            'billing_interval' => $interval,
            'billing_version' => (string) $billingVersion,
            'tenant_slug' => (string) (TenantContext::tenantSlug() ?? ''),
            'tier_key' => (string) (($capabilitySettings['tierKey'] ?? '') ?: ''),
            'plan_name' => (string) (($capabilitySettings['planName'] ?? '') ?: ''),
            'plan_id' => (string) ($centralPlan['plan_id'] ?? ''),
            'payment_datetime' => gmdate('c'),
            'payment_period' => $interval,
            'domain' => $host,
        ];
        $configuredWebhookUrl = trim((string) ($gateway['piprapay_webhook_url'] ?? ''));
        if ($this->isCentralTenantRequest() || $configuredWebhookUrl === '') {
            $configuredWebhookUrl = $returnBase . '/api/?action=handlePipraPayIpn';
        }
        $configuredReturnUrl = trim((string) ($gateway['piprapay_return_url'] ?? ''));
        if ($this->isCentralTenantRequest() || $configuredReturnUrl === '') {
            $configuredReturnUrl = $returnBase . '/#/subscriptions';
        } elseif (strpos($configuredReturnUrl, '#') === false) {
            $configuredReturnUrl = preg_replace('#(/subscriptions/?)(\?.*)?$#', '/#\1$2', $configuredReturnUrl);
        }
        $configuredReturnUrl = $this->appendUrlQueryParameter($configuredReturnUrl, 'reference', $reference);

        $payload = [
            'full_name' => (string) ($user['name'] ?? 'Admin'),
            'email_address' => (string) (($user['email'] ?? null) ?: 'admin@example.com'),
            'mobile_number' => (string) (($user['phone'] ?? null) ?: '01700000000'),
            'amount' => number_format(round($amount, 2), 2, '.', ''),
            'currency' => 'BDT',
            'metadata' => json_encode($metadataArray),
            'return_url' => $configuredReturnUrl,
            'webhook_url' => $configuredWebhookUrl,
        ];

        $response = $this->httpJson('POST', $this->pipraPayApiUrl($baseUrl, 'checkout/redirect'), [
            'MHS-PIPRAPAY-API-KEY' => $apiKey,
            'Accept' => 'application/json',
        ], $payload);
        if ($response['status'] < 200 || $response['status'] >= 300 || !is_array($response['json'])) {
            $details = [
                'status' => $response['status'] ?? 'unknown',
                'baseUrl' => $baseUrl,
                'apiKeySet' => !empty($apiKey),
                'response' => $response['json'] ?? $response['body'] ?? 'no response body',
            ];
            throw new RuntimeException('PipraPay checkout initialization failed: ' . $this->jsonEncode($details));
        }

        $body = $response['json'];
        $checkoutUrl = (string) ($body['pp_url'] ?? $body['checkout_url'] ?? $body['url'] ?? $body['data']['pp_url'] ?? $body['data']['checkout_url'] ?? '');
        $gatewayPaymentId = (string) ($body['pp_id'] ?? $body['payment_id'] ?? $body['data']['pp_id'] ?? '');
        if ($checkoutUrl === '') {
            throw new RuntimeException('PipraPay did not return a checkout URL.');
        }

        $paymentId = $this->uuid4();
        $actorId = (string) ($user['id'] ?? $this->resolveSystemActorId());
        $this->database->execute(
            'INSERT INTO service_subscription_payments (
                id, billing_version, local_reference, gateway_payment_id, gateway_name, billing_interval, platform_plan_id,
                amount, base_amount, tip_amount, payment_method_id, payment_method_name, transaction_id,
                submitted_by, status, submitted_at, reactivate_at, processed_at, raw_payload, created_at, updated_at
             ) VALUES (
                :id, :billing_version, :local_reference, :gateway_payment_id, :gateway_name, :billing_interval, :platform_plan_id,
                :amount, :base_amount, :tip_amount, NULL, :payment_method_name, :transaction_id,
                :submitted_by, :status, :submitted_at, NULL, NULL, :raw_payload, :created_at, :updated_at
             )',
            [
                ':id' => $paymentId,
                ':billing_version' => $billingVersion,
                ':local_reference' => $reference,
                ':gateway_payment_id' => $gatewayPaymentId ?: null,
                ':gateway_name' => 'piprapay',
                ':billing_interval' => $interval,
                ':platform_plan_id' => $centralPlan['plan_id'] ?? null,
                ':amount' => $this->formatMoney($amount),
                ':base_amount' => $this->formatMoney($amount),
                ':tip_amount' => $this->formatMoney(0),
                ':payment_method_name' => 'PipraPay',
                ':transaction_id' => $gatewayPaymentId ?: $reference,
                ':submitted_by' => $actorId,
                ':status' => 'processing',
                ':submitted_at' => $this->database->nowUtc(),
                ':raw_payload' => $this->jsonEncode($body),
                ':created_at' => $this->database->nowUtc(),
                ':updated_at' => $this->database->nowUtc(),
            ]
        );

        return [
            'checkoutUrl' => $checkoutUrl,
            'localReference' => $reference,
            'gatewayPaymentId' => $gatewayPaymentId,
        ];
    }

    public function pipraPayReturn(array $params = []): array
    {
        $reference = trim((string) ($params['reference'] ?? $params['transaction_ref'] ?? $params['transaction_reference'] ?? $params['localReference'] ?? $params['local_reference'] ?? ''));
        $eventId = trim((string) ($params['pp_id'] ?? $params['payment_id'] ?? $params['transaction_id'] ?? $params['order_id'] ?? ''));
        if ($eventId === '' && $reference !== '' && $this->tableExists('service_subscription_payments')) {
            $payment = $this->database->fetchOne(
                'SELECT gateway_payment_id FROM service_subscription_payments WHERE local_reference = :reference OR transaction_id = :transaction_reference OR gateway_payment_id = :gateway_reference LIMIT 1',
                [
                    ':reference' => $reference,
                    ':transaction_reference' => $reference,
                    ':gateway_reference' => $reference,
                ]
            );
            $eventId = trim((string) ($payment['gateway_payment_id'] ?? ''));
        }

        $paymentState = 'processing';
        if ($eventId !== '') {
            try {
                $result = $this->verifyAndApplyPipraPayPayment($eventId, $reference, $params);
                $paymentOutcome = (string) ($result['paymentOutcome'] ?? '');
                $paymentState = $paymentOutcome === 'completed'
                    ? 'success'
                    : (in_array($paymentOutcome, ['canceled', 'cancelled'], true) ? 'cancelled' : (in_array($paymentOutcome, ['failed', 'unknown'], true) ? 'failed' : 'processing'));
                $reference = trim((string) ($result['reference'] ?? $reference));
            } catch (\Throwable $exception) {
                $paymentState = 'processing';
            }
        }

        $host = (string) ($_SERVER['HTTP_HOST'] ?? '');
        $forwardedProto = strtolower(trim(explode(',', (string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? ''))[0]));
        $scheme = $forwardedProto === 'https' || (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
        $base = $scheme . '://' . $host;

        $qs = '?payment=' . $paymentState;
        if ($reference !== '') {
            $qs .= '&reference=' . rawurlencode($reference);
        }
        if ($eventId !== '') {
            $qs .= '&pp_id=' . rawurlencode($eventId);
        }
        header('Location: ' . $base . '/#/subscriptions' . $qs);
        exit;
    }

    public function verifyPipraPayPayment(array $params = []): array
    {
        $user = $this->currentUser();
        if (!$this->hasAdminAccess((string) ($user['role'] ?? ''))) {
            throw new ApiException('Admin access required.', 403, 'ADMIN_ACCESS_REQUIRED');
        }

        $eventId = trim((string) ($params['ppId'] ?? $params['pp_id'] ?? $params['paymentId'] ?? $params['payment_id'] ?? $params['transaction_id'] ?? $params['order_id'] ?? ''));
        $reference = trim((string) ($params['reference'] ?? $params['transaction_ref'] ?? $params['transaction_reference'] ?? $params['localReference'] ?? $params['local_reference'] ?? ''));
        if ($eventId === '' && $reference !== '') {
            $payment = null;
            if ($this->tableExists('auto_calling_recharges')) {
                $payment = $this->database->fetchOne(
                    'SELECT gateway_payment_id FROM auto_calling_recharges WHERE local_reference = :reference OR gateway_payment_id = :gateway_reference LIMIT 1',
                    [':reference' => $reference, ':gateway_reference' => $reference]
                );
            }
            if ($payment === null && $this->tableExists('service_subscription_payments')) {
                $payment = $this->database->fetchOne(
                    'SELECT gateway_payment_id FROM service_subscription_payments WHERE local_reference = :reference OR transaction_id = :transaction_reference OR gateway_payment_id = :gateway_reference LIMIT 1',
                    [
                        ':reference' => $reference,
                        ':transaction_reference' => $reference,
                        ':gateway_reference' => $reference,
                    ]
                );
            }
            if ($payment === null && $this->tableExists('sms_recharges')) {
                $payment = $this->database->fetchOne(
                    'SELECT gateway_payment_id FROM sms_recharges WHERE local_reference = :reference OR gateway_payment_id = :gateway_reference LIMIT 1',
                    [':reference' => $reference, ':gateway_reference' => $reference]
                );
            }
            $eventId = trim((string) ($payment['gateway_payment_id'] ?? ''));
        }
        if ($eventId === '') {
            throw new RuntimeException('PipraPay payment id is required for verification.');
        }

        return $this->verifyAndApplyPipraPayPayment($eventId, $reference, $params);
    }

    public function handlePipraPayIpn(array $params = []): array
    {
        $eventId = trim((string) ($params['pp_id'] ?? $params['payment_id'] ?? $params['transaction_id'] ?? $params['order_id'] ?? ''));
        $rawMetadata = $params['metadata'] ?? null;
        $metadata = is_array($rawMetadata) ? $rawMetadata : (is_string($rawMetadata) ? (json_decode($rawMetadata, true) ?: []) : []);
        $reference = trim((string) ($metadata['local_reference'] ?? $params['order_id'] ?? $params['local_reference'] ?? ''));

        if ($eventId === '') {
            return ['success' => false, 'message' => 'Missing PipraPay payment id.'];
        }

        return $this->verifyAndApplyPipraPayPayment($eventId, $reference, $params);
    }

    private function verifyAndApplyPipraPayPayment(string $eventId, string $reference = '', array $rawPayload = []): array
    {
        $gateway = $this->paymentGatewaySettingsRow();
        $apiKey = trim((string) ($gateway['piprapay_api_key'] ?? ''));
        $gatewayBaseUrl = trim((string) ($gateway['piprapay_base_url'] ?? ''));
        $gatewayBaseUrl = rtrim($gatewayBaseUrl, '/');
        $baseUrl = $gatewayBaseUrl;
        $eventId = trim($eventId);
        $reference = trim($reference);
        if ($baseUrl === '' || $apiKey === '') {
            throw new RuntimeException('PipraPay gateway is not configured yet.');
        }
        if ($eventId === '') {
            throw new RuntimeException('PipraPay payment id is required for verification.');
        }

        // PipraPay V3 verification requires the transaction id in a JSON
        // `pp_id` field and authenticates with the exact API-key header.
        $verify = $this->httpJson('POST', $this->pipraPayApiUrl($baseUrl, 'verify-payment'), [
            'MHS-PIPRAPAY-API-KEY' => $apiKey,
            'accept' => 'application/json',
            'content-type' => 'application/json',
        ], ['pp_id' => $eventId]);
        if ($verify['status'] < 200 || $verify['status'] >= 300 || !is_array($verify['json'])) {
            throw new RuntimeException('PipraPay verification failed.');
        }

        $verified = $this->normalizePipraPayVerificationPayload($verify['json']);
        $status = strtolower(trim((string) ($verified['status'] ?? '')));
        $trustedReference = trim((string) ($verified['reference'] ?? ''));
        $verifiedPaymentId = trim((string) ($verified['paymentId'] ?? ''));
        if ($verifiedPaymentId !== '' && !hash_equals($eventId, $verifiedPaymentId)) {
            throw new RuntimeException('PipraPay verification returned a different payment id.');
        }

        $paymentOutcome = 'pending';
        $databaseStatus = 'processing';
        $paymentMessage = 'Payment is still pending verification.';
        if (in_array($status, ['completed', 'complete', 'success', 'successful', 'paid'], true)) {
            $paymentOutcome = 'completed';
            $databaseStatus = 'approved';
            $paymentMessage = 'Payment verified successfully. Your subscription has been renewed.';
        } elseif (in_array($status, ['pending', 'processing', 'initiated', 'unpaid', 'awaiting_payment', 'awaiting payment'], true) || $status === '') {
            $paymentOutcome = 'pending';
            $databaseStatus = 'processing';
            $paymentMessage = 'Payment is still pending verification.';
        } elseif (in_array($status, ['failed', 'failure', 'declined', 'expired'], true)) {
            $paymentOutcome = 'failed';
            $databaseStatus = 'failed';
            $paymentMessage = 'Payment failed. Please try again or use a different payment method.';
        } elseif (in_array($status, ['cancelled', 'canceled'], true)) {
            $paymentOutcome = 'canceled';
            $databaseStatus = 'canceled';
            $paymentMessage = 'Payment was cancelled by the user. No charges were made.';
        } elseif ($status !== '') {
            $paymentOutcome = 'unknown';
            $databaseStatus = 'error';
            $paymentMessage = 'Something went wrong while verifying the payment. Please contact the Mame Studios team for assistance.';
        }

        $isSuccess = $paymentOutcome === 'completed';
        $isFailure = in_array($paymentOutcome, ['failed', 'canceled', 'unknown'], true);
        $applyResult = $this->database->transaction(function () use (
            $eventId,
            $trustedReference,
            $status,
            $databaseStatus,
            $isSuccess,
            $isFailure,
            $verified,
            $rawPayload,
            $verify
        ): array {
            $metadata = is_array($verified['metadata'] ?? null) ? $verified['metadata'] : [];
            $declaredType = strtolower(trim((string) ($metadata['type'] ?? '')));
            $subscriptionBindings = [':gateway_event_id' => $eventId, ':transaction_event_id' => $eventId];
            $subscriptionConditions = '(gateway_payment_id = :gateway_event_id OR transaction_id = :transaction_event_id)';
            $rechargeBindings = [':recharge_event_id' => $eventId];
            $rechargeConditions = 'gateway_payment_id = :recharge_event_id';
            if ($trustedReference !== '') {
                $subscriptionConditions .= ' OR local_reference = :subscription_reference';
                $subscriptionBindings[':subscription_reference'] = $trustedReference;
                $rechargeConditions .= ' OR local_reference = :recharge_reference';
                $rechargeBindings[':recharge_reference'] = $trustedReference;
            }

            $recharge = null;
            if ($this->tableExists('auto_calling_recharges')) {
                $recharge = $this->database->fetchOne(
                    "SELECT * FROM auto_calling_recharges WHERE {$rechargeConditions} LIMIT 1 FOR UPDATE",
                    $rechargeBindings
                );
            }
            $smsRecharge = $this->tableExists('sms_recharges')
                ? $this->database->fetchOne("SELECT * FROM sms_recharges WHERE {$rechargeConditions} LIMIT 1 FOR UPDATE", $rechargeBindings)
                : null;
            $subscription = $this->tableExists('service_subscription_payments')
                ? $this->database->fetchOne(
                    "SELECT * FROM service_subscription_payments WHERE {$subscriptionConditions} LIMIT 1 FOR UPDATE",
                    $subscriptionBindings
                )
                : null;

            $kind = $declaredType === 'auto_calling_recharge' || str_starts_with($trustedReference, 'RCH-')
                ? 'recharge'
                : 'subscription';
            if ($declaredType === 'sms_recharge' || str_starts_with($trustedReference, 'SMS-')) {
                $kind = 'sms_recharge';
            } elseif ($declaredType === 'tenant_plan_subscription') {
                $kind = 'tenant_plan_subscription';
            }
            $payment = $kind === 'recharge' ? $recharge : $subscription;
            if ($kind === 'sms_recharge') $payment = $smsRecharge;
            if ($payment === null) {
                $kind = $recharge !== null ? 'recharge' : 'subscription';
                $payment = $recharge ?? $subscription;
            }
            if ($payment === null) {
                throw new RuntimeException('Verified PipraPay payment does not match a local checkout.');
            }

            $expectedReference = trim((string) ($payment['local_reference'] ?? ''));
            if ($trustedReference !== '' && $expectedReference !== '' && !hash_equals($expectedReference, $trustedReference)) {
                throw new RuntimeException('PipraPay payment reference does not match the local checkout.');
            }
            $verifiedAmount = $verified['amount'] ?? null;
            if ($verifiedAmount !== null && abs((float) $verifiedAmount - (float) ($payment['amount'] ?? 0)) > 0.009) {
                throw new RuntimeException('PipraPay payment amount does not match the local checkout.');
            }
            $verifiedCurrency = strtoupper(trim((string) ($verified['currency'] ?? '')));
            if ($verifiedCurrency !== '' && $verifiedCurrency !== 'BDT') {
                throw new RuntimeException('PipraPay payment currency does not match the local checkout.');
            }

            $previousStatus = strtolower(trim((string) ($payment['status'] ?? 'processing')));
            $nextStatus = $isSuccess ? 'approved' : ($isFailure ? $databaseStatus : $previousStatus);
            $newlyApproved = $isSuccess && $previousStatus !== 'approved';
            $processedAt = $isSuccess || $isFailure ? $this->database->nowUtc() : ($payment['processed_at'] ?? null);
            $storedPayload = $this->jsonEncode(['webhook' => $rawPayload, 'verified' => $verify['json']]);

            if ($kind === 'recharge') {
                $this->touchUpdate('auto_calling_recharges', (string) $payment['id'], [
                    'gateway_payment_id' => $eventId,
                    'status' => $nextStatus,
                    'processed_at' => $processedAt,
                    'raw_payload' => $storedPayload,
                ]);
                if ($newlyApproved && $this->tableExists('voice_survey_settings') && $this->columnExists('voice_survey_settings', 'balance')) {
                    $this->database->execute(
                        'UPDATE voice_survey_settings SET balance = balance + :recharge_amount, updated_at = :recharge_updated_at',
                        [
                            ':recharge_amount' => $this->formatMoney((float) ($payment['amount'] ?? 0)),
                            ':recharge_updated_at' => $this->database->nowUtc(),
                        ]
                    );
                }
            } elseif ($kind === 'sms_recharge') {
                $this->touchUpdate('sms_recharges', (string) $payment['id'], [
                    'gateway_payment_id' => $eventId,
                    'status' => $nextStatus,
                    'updated_at' => $this->database->nowUtc(),
                ]);
            } else {
                $this->touchUpdate('service_subscription_payments', (string) $payment['id'], [
                    'gateway_payment_id' => $eventId,
                    'transaction_id' => $eventId,
                    'status' => $nextStatus,
                    'processed_at' => $processedAt,
                    'raw_payload' => $storedPayload,
                ]);
                if ($newlyApproved) {
                    if ($kind === 'tenant_plan_subscription' || !empty($payment['platform_plan_id'])) {
                        $this->applyCentralTenantPlanPayment($payment);
                    } else {
                        $this->extendSubscriptionFromPayment($payment);
                    }
                }
            }

            if ($this->tableExists('payment_webhook_logs')) {
                $this->database->execute(
                    'INSERT INTO payment_webhook_logs (id, gateway, event_id, local_reference, status, verified, raw_payload, created_at)
                     VALUES (:id, :gateway, :event_id, :local_reference, :status, :verified, :raw_payload, :created_at)
                     ON DUPLICATE KEY UPDATE local_reference = VALUES(local_reference), status = VALUES(status), verified = VALUES(verified), raw_payload = VALUES(raw_payload)',
                    [
                        ':id' => $this->uuid4(),
                        ':gateway' => 'piprapay',
                        ':event_id' => $eventId,
                        ':local_reference' => $expectedReference ?: null,
                        ':status' => $status ?: null,
                        ':verified' => $isSuccess ? 1 : 0,
                        ':raw_payload' => $storedPayload,
                        ':created_at' => $this->database->nowUtc(),
                    ]
                );
            }

            return [
                'kind' => $kind,
                'payment' => $payment,
                'reference' => $expectedReference,
                'newlyApproved' => $newlyApproved,
            ];
        });

        $paymentKind = (string) $applyResult['kind'];
        $reference = (string) $applyResult['reference'];
        $emailSent = false;
        if ($isSuccess && (bool) $applyResult['newlyApproved']) {
            $emailSent = $this->sendPaymentConfirmationEmail($paymentKind, $applyResult['payment'], $reference, $eventId);
            if ($paymentKind === 'recharge') {
                $this->sendRechargeDeveloperNotification($applyResult['payment'], $reference);
            }
        }
        if ($isSuccess && $paymentKind === 'recharge') {
            $paymentMessage = 'Recharge payment verified and added to the auto-calling balance.';
        }

        return [
            'success' => true,
            'paid' => $isSuccess,
            'status' => $status,
            'paymentOutcome' => $paymentOutcome,
            'paymentStatus' => $databaseStatus,
            'message' => $paymentMessage,
            'reference' => $reference,
            'paymentFound' => true,
            'paymentKind' => $paymentKind,
            'emailSent' => $emailSent,
        ];
    }

    private function normalizePipraPayVerificationPayload(array $payload): array
    {
        $data = is_array($payload['data'] ?? null) ? $payload['data'] : $payload;
        $metadataRaw = $data['metadata'] ?? $payload['metadata'] ?? null;
        $metadata = is_array($metadataRaw) ? $metadataRaw : (is_string($metadataRaw) ? (json_decode($metadataRaw, true) ?: []) : []);

        $statusValue = $data['status'] ?? $data['payment_status'] ?? $payload['status'] ?? $payload['payment_status'] ?? $data['pp_status'] ?? $payload['pp_status'] ?? '';
        $status = is_bool($statusValue)
            ? ($statusValue ? 'completed' : 'failed')
            : strtolower(trim((string) $statusValue));
        $reference = trim((string) (
            $metadata['local_reference'] ??
            $data['order_id'] ??
            $data['transaction_ref'] ??
            $data['transaction_reference'] ??
            $payload['order_id'] ??
            $payload['transaction_ref'] ??
            $payload['transaction_reference'] ??
            $metadata['transaction_ref'] ??
            $metadata['transaction_reference'] ??
            ''
        ));

        return [
            'status' => $status,
            'paymentId' => trim((string) ($data['pp_id'] ?? $payload['pp_id'] ?? '')),
            'reference' => $reference,
            'metadata' => $metadata,
            'amount' => isset($data['amount']) && is_numeric($data['amount'])
                ? (float) $data['amount']
                : (isset($data['paid_amount']) && is_numeric($data['paid_amount'])
                    ? (float) $data['paid_amount']
                    : (isset($data['charged_amount']) && is_numeric($data['charged_amount']) ? (float) $data['charged_amount'] : null)),
            'currency' => strtoupper(trim((string) ($data['currency'] ?? $payload['currency'] ?? ''))),
        ];
    }

    public function mameChat(array $params): array
    {
        $this->currentUser();
        $executor = new AgentExecutor($this->database, $this->auth, $this->config);
        return $executor->startRun($params);
    }

    public function agentRunStream(array $params): array
    {
        $this->currentUser();
        $executor = new AgentExecutor($this->database, $this->auth, $this->config);
        return $executor->fetchRunEvents($params);
    }

    public function startAgentRun(array $params): array
    {
        $this->currentUser();
        $executor = new AgentExecutor($this->database, $this->auth, $this->config);
        return $executor->startRun($params);
    }

    public function fetchAgentRunStream(array $params): array
    {
        $this->currentUser();
        $executor = new AgentExecutor($this->database, $this->auth, $this->config);
        return $executor->fetchRunStream($params);
    }

    public function fetchAgentRunEvents(array $params): array
    {
        $this->currentUser();
        return (new AgentExecutor($this->database, $this->auth, $this->config))->fetchRunEvents($params);
    }

    public function streamAgentRunEvents(array $params): void
    {
        $this->currentUser();
        (new AgentExecutor($this->database, $this->auth, $this->config))->streamRunEvents($params);
    }

    public function cancelAgentRun(array $params): array
    {
        return (new AgentExecutor($this->database, $this->auth, $this->config))->cancelRun($params);
    }

    public function confirmAgentActionBundle(array $params): array
    {
        return (new AgentExecutor($this->database, $this->auth, $this->config))->confirmActionBundle($params);
    }

    public function rejectAgentActionBundle(array $params): array
    {
        return (new AgentExecutor($this->database, $this->auth, $this->config))->rejectActionBundle($params);
    }

    public function fetchAgentConversations(array $params = []): array
    {
        return (new AgentExecutor($this->database, $this->auth, $this->config))->fetchConversations($params);
    }

    public function fetchAgentConversation(array $params): array
    {
        return (new AgentExecutor($this->database, $this->auth, $this->config))->fetchConversation($params);
    }

    public function createAgentAttachment(array $params): array
    {
        return (new AgentExecutor($this->database, $this->auth, $this->config))->createAttachment($params);
    }

    public function legacyMameChat(array $params): array
    {
        // Temporary compatibility alias. It deliberately has the same durable
        // asynchronous semantics as startAgentRun and never enters the retired
        // generated-SQL/direct-write implementation below.
        return $this->mameChat($params);
    }

    /**
     * @return array{status:int, body:string, json:mixed}
     */
    private function httpJson(string $method, string $url, array $headers = [], ?array $jsonBody = null): array
    {
        $body = $jsonBody !== null ? json_encode($jsonBody, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null;

        if (function_exists('curl_init')) {
            $handle = curl_init($url);
            if ($handle === false) {
                throw new RuntimeException('Failed to initialize HTTP request.');
            }

            $headerList = [];
            foreach ($headers as $name => $value) {
                $headerList[] = $name . ': ' . $value;
            }
            $hasContentType = array_key_exists('content-type', array_change_key_case($headers, CASE_LOWER));
            if ($body !== null && !$hasContentType) {
                $headerList[] = 'Content-Type: application/json';
            }

            curl_setopt_array($handle, [
                CURLOPT_CUSTOMREQUEST => strtoupper($method),
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_HTTPHEADER => $headerList,
                CURLOPT_TIMEOUT => 30,
                CURLOPT_CONNECTTIMEOUT => 15,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
            ]);

            if ($body !== null) {
                curl_setopt($handle, CURLOPT_POSTFIELDS, $body);
            }

            $responseBody = curl_exec($handle);
            if ($responseBody === false) {
                $message = curl_error($handle) ?: 'Unknown cURL error';
                curl_close($handle);
                throw new RuntimeException($message);
            }

            $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
            curl_close($handle);
        } else {
            $headerList = [];
            foreach ($headers as $name => $value) {
                $headerList[] = $name . ': ' . $value;
            }
            $hasContentType = array_key_exists('content-type', array_change_key_case($headers, CASE_LOWER));
            if ($body !== null && !$hasContentType) {
                $headerList[] = 'Content-Type: application/json';
            }

            $context = stream_context_create([
                'http' => [
                    'method' => strtoupper($method),
                    'header' => implode("\r\n", $headerList),
                    'content' => $body ?? '',
                    'timeout' => 30,
                    'ignore_errors' => true,
                ],
            ]);

            $responseBody = file_get_contents($url, false, $context);
            if ($responseBody === false) {
                throw new RuntimeException('HTTP request failed.');
            }

            $status = 200;
            foreach (($http_response_header ?? []) as $headerLine) {
                if (preg_match('/^HTTP\/\S+\s+(\d{3})/', $headerLine, $matches) === 1) {
                    $status = (int) $matches[1];
                    break;
                }
            }
        }

        $decoded = json_decode((string) $responseBody, true);
        return [
            'status' => $status,
            'body' => (string) $responseBody,
            'json' => $decoded,
        ];
    }

    private function resolveSystemActorId(): string
    {
        $row = $this->database->fetchOne(
            "SELECT id FROM users WHERE role IN ('Developer', 'Admin') AND deleted_at IS NULL AND COALESCE(is_system, 0) = 0 ORDER BY FIELD(role, 'Developer', 'Admin'), created_at ASC LIMIT 1"
        );

        return (string) ($row['id'] ?? '');
    }

    private function extendSubscriptionFromPayment(array $payment): void
    {
        if (!$this->tableExists('service_subscription_settings')) {
            return;
        }

        $settings = $this->database->fetchOne('SELECT * FROM service_subscription_settings LIMIT 1');
        if ($settings === null) {
            return;
        }

        $interval = trim((string) ($payment['billing_interval'] ?? 'monthly')) === 'yearly' ? 'yearly' : 'monthly';
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $currentEnd = $this->parseDateTimeValue((string) ($settings['current_period_end'] ?? $settings['due_at'] ?? ''), new \DateTimeZone('UTC'));
        $base = $currentEnd instanceof \DateTimeImmutable && $currentEnd > $now ? $currentEnd : $now;
        $nextEnd = new \DateTimeImmutable(
            RecurringTransactionSchedule::nextOccurrence(
                $base->format('Y-m-d H:i:s'),
                $interval,
                $base->format('Y-m-d H:i:s')
            ),
            new \DateTimeZone('UTC')
        );
        $settingsId = (string) ($settings['id'] ?? 'service-subscriptions-default');
        $billingVersion = max(1, (int) ($settings['billing_version'] ?? 1)) + 1;

        $this->touchUpdate('service_subscription_settings', $settingsId, [
            'subscription_status' => 'active',
            'billing_interval' => $interval,
            'current_period_end' => $nextEnd->format('Y-m-d H:i:s'),
            'due_at' => $nextEnd->format('Y-m-d H:i:s'),
            'billing_version' => $billingVersion,
        ]);
    }

    private function applyCentralTenantPlanPayment(array $payment): void
    {
        $tenantId = TenantContext::tenantId();
        $planId = trim((string) ($payment['platform_plan_id'] ?? ''));
        if ($tenantId === null || $planId === '') return;

        $cycle = trim((string) ($payment['billing_interval'] ?? 'monthly')) === 'yearly' ? 'yearly' : 'monthly';
        $platform = new PlatformDatabase($this->config);
        $this->ensureCentralTenantPriceOverrideColumns($platform);
        $planPricing = $platform->fetchOne(
            'SELECT COALESCE(s.monthly_price_override, p.monthly_price) AS monthly_price,
                    COALESCE(s.yearly_price_override, p.yearly_price) AS yearly_price
             FROM tenant_subscriptions s JOIN subscription_plans p ON p.id = s.plan_id
             WHERE s.tenant_id = :tenant_id AND s.plan_id = :plan_id LIMIT 1',
            [':tenant_id' => $tenantId, ':plan_id' => $planId]
        );
        if (is_array($planPricing)) {
            $paidAmount = (float) ($payment['amount'] ?? 0);
            $matchesMonthly = abs($paidAmount - (float) ($planPricing['monthly_price'] ?? 0)) < 0.01;
            $matchesYearly = abs($paidAmount - (float) ($planPricing['yearly_price'] ?? 0)) < 0.01;
            if ($matchesYearly && !$matchesMonthly) $cycle = 'yearly';
            elseif ($matchesMonthly && !$matchesYearly) $cycle = 'monthly';
        }
        $interval = $cycle === 'yearly' ? 'YEAR' : 'MONTH';
        $platform->execute(
            "UPDATE tenant_subscriptions
             SET status = 'active', billing_cycle = :cycle, trial_ends_at = NULL,
                 ends_at = DATE_ADD(GREATEST(COALESCE(ends_at, trial_ends_at, UTC_TIMESTAMP()), UTC_TIMESTAMP()), INTERVAL 1 {$interval}),
                 updated_at = UTC_TIMESTAMP()
             WHERE tenant_id = :tenant_id AND plan_id = :plan_id",
            [':cycle' => $cycle, ':tenant_id' => $tenantId, ':plan_id' => $planId]
        );
    }

    private function markSubscriptionPastDue(): void
    {
        if (!$this->tableExists('service_subscription_settings')) {
            return;
        }

        $settings = $this->database->fetchOne('SELECT * FROM service_subscription_settings LIMIT 1');
        if ($settings === null) {
            return;
        }

        $this->touchUpdate('service_subscription_settings', (string) $settings['id'], [
            'subscription_status' => 'past_due',
        ]);
    }

    public function fetchCourierSettings(array $params = []): array
    {
        $row = $this->database->fetchOne('SELECT * FROM courier_settings LIMIT 1');
        $hasFraudCheckerColumn = $this->columnExists('courier_settings', 'fraud_checker_api_key');
        $settings = [
            'automaticallyDeductShippingCosts' => (bool) ($row['automatically_deduct_shipping_costs'] ?? false),
            'automaticallyRecordSalesIncome' => (bool) ($row['automatically_record_sales_income'] ?? false),
            'automaticallyMarkPaidAfterDelivery' => (bool) ($row['automatically_mark_paid_after_delivery'] ?? false),
            'steadfast' => [
                'baseUrl' => (string) ($row['steadfast_base_url'] ?? ''),
                'apiKey' => (string) ($row['steadfast_api_key'] ?? ''),
                'secretKey' => (string) ($row['steadfast_secret_key'] ?? ''),
                'webhookAuthToken' => (string) ($row['steadfast_webhook_auth_token'] ?? ''),
                'invoice' => (string) ($row['steadfast_invoice'] ?? ''),
                'defaultAccountId' => (string) ($row['steadfast_default_account_id'] ?? ''),
                'defaultExpenseCategoryId' => (string) ($row['steadfast_default_expense_category_id'] ?? ''),
                'defaultIncomeCategoryId' => (string) ($row['steadfast_default_income_category_id'] ?? ''),
                'defaultPaymentMethod' => (string) ($row['steadfast_default_payment_method'] ?? ''),
            ],
            'carryBee' => [
                'baseUrl' => (string) ($row['carrybee_base_url'] ?? ''),
                'clientId' => (string) ($row['carrybee_client_id'] ?? ''),
                'clientSecret' => (string) ($row['carrybee_client_secret'] ?? ''),
                'clientContext' => (string) ($row['carrybee_client_context'] ?? ''),
                'storeId' => (string) ($row['carrybee_store_id'] ?? ''),
                'webhookSignature' => (string) ($row['carrybee_webhook_signature'] ?? ''),
                'webhookHeader' => (string) ($row['carrybee_webhook_header'] ?? 'X-Carrybee-Webhook-Signature'),
                'webhookIntegrationHeader' => (string) ($row['carrybee_webhook_integration_header'] ?? 'X-CB-Webhook-Integration-Header'),
                'webhookIntegrationValue' => (string) ($row['carrybee_webhook_integration_value'] ?? '40489fe0-9386-4fc9-8e92-2b2fcb9d451c'),
                'defaultAccountId' => (string) ($row['carrybee_default_account_id'] ?? ''),
                'defaultExpenseCategoryId' => (string) ($row['carrybee_default_expense_category_id'] ?? ''),
                'defaultIncomeCategoryId' => (string) ($row['carrybee_default_income_category_id'] ?? ''),
                'defaultPaymentMethod' => (string) ($row['carrybee_default_payment_method'] ?? ''),
            ],
            'paperfly' => [
                'baseUrl' => (string) ($row['paperfly_base_url'] ?? ''),
                'username' => (string) ($row['paperfly_username'] ?? ''),
                'password' => (string) ($row['paperfly_password'] ?? ''),
                'paperflyKey' => (string) ($row['paperfly_key'] ?? ''),
                'defaultShopName' => (string) ($row['paperfly_default_shop_name'] ?? ''),
                'maxWeightKg' => (float) ($row['paperfly_max_weight_kg'] ?? 0.3),
                'webhookSecret' => (string) ($row['paperfly_webhook_secret'] ?? ''),
                'defaultAccountId' => (string) ($row['paperfly_default_account_id'] ?? ''),
                'defaultExpenseCategoryId' => (string) ($row['paperfly_default_expense_category_id'] ?? ''),
                'defaultIncomeCategoryId' => (string) ($row['paperfly_default_income_category_id'] ?? ''),
                'defaultPaymentMethod' => (string) ($row['paperfly_default_payment_method'] ?? ''),
            ],
            'fraudChecker' => [
                'provider' => (string) ($row['fraud_checker_provider'] ?? 'bdcourier'),
                'apiKey' => $hasFraudCheckerColumn ? (string) ($row['fraud_checker_api_key'] ?? '') : '',
                'fraudspyApiKey' => (string) ($row['fraudspy_api_key'] ?? ''),
            ],
            'pathao' => [
                'baseUrl' => (string) ($row['pathao_base_url'] ?? ''),
                'clientId' => (string) ($row['pathao_client_id'] ?? ''),
                'clientSecret' => (string) ($row['pathao_client_secret'] ?? ''),
                'username' => (string) ($row['pathao_username'] ?? ''),
                'password' => (string) ($row['pathao_password'] ?? ''),
                'storeId' => (string) ($row['pathao_store_id'] ?? ''),
                'defaultQuantity' => (int) ($row['pathao_default_quantity'] ?? 1),
                'defaultWeight' => (float) ($row['pathao_default_weight'] ?? 1.0),
                'defaultDeliveryType' => (int) ($row['pathao_default_delivery_type'] ?? 48),
                'defaultItemType' => (int) ($row['pathao_default_item_type'] ?? 2),
                'accessToken' => (string) ($row['pathao_access_token'] ?? ''),
                'refreshToken' => (string) ($row['pathao_refresh_token'] ?? ''),
                'tokenExpiresAt' => (string) ($row['pathao_token_expires_at'] ?? ''),
                'webhookHeader' => (string) ($row['pathao_webhook_header'] ?? 'X-MamePilot-Webhook-Secret'),
                'webhookSecret' => (string) ($row['pathao_webhook_secret'] ?? ''),
                'merchantWebhookSecret' => (string) ($row['pathao_merchant_webhook_secret'] ?? ''),
                'defaultAccountId' => (string) ($row['pathao_default_account_id'] ?? ''),
                'defaultExpenseCategoryId' => (string) ($row['pathao_default_expense_category_id'] ?? ''),
                'defaultIncomeCategoryId' => (string) ($row['pathao_default_income_category_id'] ?? ''),
                'defaultPaymentMethod' => (string) ($row['pathao_default_payment_method'] ?? ''),
            ],
        ];
        $sharedFraud = $this->centralSharedSetting('fraudChecker');
        $fraudSettings = $sharedFraud ?? ($this->isCentralTenantRequest()
            ? ['provider' => 'bdcourier', 'apiKey' => '', 'fraudspyApiKey' => '']
            : $settings['fraudChecker']);
        $fraudSettings['apiKeyConfigured'] = trim((string) ($fraudSettings['apiKey'] ?? '')) !== '';
        $fraudSettings['fraudspyApiKeyConfigured'] = trim((string) ($fraudSettings['fraudspyApiKey'] ?? '')) !== '';
        if ($this->isCentralTenantRequest()) {
            $fraudSettings['apiKey'] = '';
            $fraudSettings['fraudspyApiKey'] = '';
        }
        $settings['fraudChecker'] = $fraudSettings;
        return $settings;
    }

    public function updateCourierSettings(array $params): array
    {
        if ($this->isCentralTenantRequest() && array_key_exists('fraudChecker', $params)) {
            if (count($params) === 1) $this->assertNotCentralTenantSettingWrite('Fraud checker');
            unset($params['fraudChecker']);
        }
        $this->requireAdmin();
        $current = $this->fetchCourierSettings();
        $steadfast = is_array($params['steadfast'] ?? null) ? $params['steadfast'] : [];
        $carryBee = is_array($params['carryBee'] ?? null) ? $params['carryBee'] : [];
        $paperfly = is_array($params['paperfly'] ?? null) ? $params['paperfly'] : [];
        $pathao = is_array($params['pathao'] ?? null) ? $params['pathao'] : [];
        $fraudChecker = is_array($params['fraudChecker'] ?? null) ? $params['fraudChecker'] : [];
        $hasFraudCheckerColumn = $this->columnExists('courier_settings', 'fraud_checker_api_key');
        $invoice = array_key_exists('invoice', $steadfast)
            ? trim((string) $steadfast['invoice'])
            : trim((string) ($current['steadfast']['invoice'] ?? ''));
        if ($invoice !== '' && preg_match('/^[A-Za-z0-9_-]+$/', $invoice) !== 1) {
            throw new RuntimeException('Steadfast invoice can only contain letters, numbers, hyphens, and underscores.');
        }
        if (strlen($invoice) > 100) {
            throw new RuntimeException('Steadfast invoice cannot exceed 100 characters.');
        }

        $automaticallyMarkPaid = array_key_exists('automaticallyMarkPaidAfterDelivery', $params)
            ? (bool) $params['automaticallyMarkPaidAfterDelivery']
            : (bool) ($current['automaticallyMarkPaidAfterDelivery'] ?? false);
        if ($automaticallyMarkPaid) {
            $account = $this->database->fetchOne(
                'SELECT a.id
                 FROM accounts a
                 LEFT JOIN system_defaults d ON d.default_account_id = a.id
                 ORDER BY CASE WHEN d.default_account_id = a.id THEN 0 ELSE 1 END, a.created_at ASC, a.id ASC
                 LIMIT 1'
            );
            if ($account === null) {
                throw new RuntimeException('Create an account before enabling automatic payment after courier delivery.');
            }
        }

        if (
            !$hasFraudCheckerColumn
            && array_key_exists('apiKey', $fraudChecker)
            && trim((string) $fraudChecker['apiKey']) !== trim((string) ($current['fraudChecker']['apiKey'] ?? ''))
        ) {
            throw new RuntimeException('Fraud Checker settings column is missing. Run the fraud checker migration first.');
        }

        $updates = [
            'automatically_deduct_shipping_costs' => array_key_exists('automaticallyDeductShippingCosts', $params)
                ? ((bool) $params['automaticallyDeductShippingCosts'] ? 1 : 0)
                : (($current['automaticallyDeductShippingCosts'] ?? false) ? 1 : 0),
            'automatically_record_sales_income' => array_key_exists('automaticallyRecordSalesIncome', $params)
                ? ((bool) $params['automaticallyRecordSalesIncome'] ? 1 : 0)
                : (($current['automaticallyRecordSalesIncome'] ?? false) ? 1 : 0),
            'automatically_mark_paid_after_delivery' => $automaticallyMarkPaid ? 1 : 0,
            'steadfast_base_url' => $steadfast['baseUrl'] ?? $current['steadfast']['baseUrl'],
            'steadfast_api_key' => $steadfast['apiKey'] ?? $current['steadfast']['apiKey'],
            'steadfast_secret_key' => $steadfast['secretKey'] ?? $current['steadfast']['secretKey'],
            'steadfast_webhook_auth_token' => $steadfast['webhookAuthToken'] ?? $current['steadfast']['webhookAuthToken'],
            'steadfast_invoice' => $invoice,
            'steadfast_default_account_id' => $this->nullableString($steadfast['defaultAccountId'] ?? $current['steadfast']['defaultAccountId'] ?? null),
            'steadfast_default_expense_category_id' => $this->nullableString($steadfast['defaultExpenseCategoryId'] ?? $current['steadfast']['defaultExpenseCategoryId'] ?? null),
            'steadfast_default_income_category_id' => $this->nullableString($steadfast['defaultIncomeCategoryId'] ?? $current['steadfast']['defaultIncomeCategoryId'] ?? null),
            'steadfast_default_payment_method' => $this->nullableString($steadfast['defaultPaymentMethod'] ?? $current['steadfast']['defaultPaymentMethod'] ?? null),
            'carrybee_base_url' => $carryBee['baseUrl'] ?? $current['carryBee']['baseUrl'],
            'carrybee_client_id' => $carryBee['clientId'] ?? $current['carryBee']['clientId'],
            'carrybee_client_secret' => $carryBee['clientSecret'] ?? $current['carryBee']['clientSecret'],
            'carrybee_client_context' => $carryBee['clientContext'] ?? $current['carryBee']['clientContext'],
            'carrybee_store_id' => $carryBee['storeId'] ?? $current['carryBee']['storeId'],
            'carrybee_webhook_signature' => $carryBee['webhookSignature'] ?? $current['carryBee']['webhookSignature'],
            'carrybee_webhook_header' => array_key_exists('webhookHeader', $carryBee)
                ? trim((string) $carryBee['webhookHeader'])
                : ($current['carryBee']['webhookHeader'] ?? 'X-Carrybee-Webhook-Signature'),
            'carrybee_webhook_integration_header' => array_key_exists('webhookIntegrationHeader', $carryBee)
                ? trim((string) $carryBee['webhookIntegrationHeader'])
                : ($current['carryBee']['webhookIntegrationHeader'] ?? 'X-CB-Webhook-Integration-Header'),
            'carrybee_webhook_integration_value' => array_key_exists('webhookIntegrationValue', $carryBee)
                ? trim((string) $carryBee['webhookIntegrationValue'])
                : ($current['carryBee']['webhookIntegrationValue'] ?? '40489fe0-9386-4fc9-8e92-2b2fcb9d451c'),
            'carrybee_default_account_id' => $this->nullableString($carryBee['defaultAccountId'] ?? $current['carryBee']['defaultAccountId'] ?? null),
            'carrybee_default_expense_category_id' => $this->nullableString($carryBee['defaultExpenseCategoryId'] ?? $current['carryBee']['defaultExpenseCategoryId'] ?? null),
            'carrybee_default_income_category_id' => $this->nullableString($carryBee['defaultIncomeCategoryId'] ?? $current['carryBee']['defaultIncomeCategoryId'] ?? null),
            'carrybee_default_payment_method' => $this->nullableString($carryBee['defaultPaymentMethod'] ?? $current['carryBee']['defaultPaymentMethod'] ?? null),
            'paperfly_base_url' => $paperfly['baseUrl'] ?? $current['paperfly']['baseUrl'],
            'paperfly_username' => $paperfly['username'] ?? $current['paperfly']['username'],
            'paperfly_password' => $paperfly['password'] ?? $current['paperfly']['password'],
            'paperfly_key' => $paperfly['paperflyKey'] ?? $current['paperfly']['paperflyKey'],
            'paperfly_default_shop_name' => $paperfly['defaultShopName'] ?? $current['paperfly']['defaultShopName'],
            'paperfly_max_weight_kg' => array_key_exists('maxWeightKg', $paperfly) ? (float) $paperfly['maxWeightKg'] : $current['paperfly']['maxWeightKg'],
            'paperfly_webhook_secret' => $paperfly['webhookSecret'] ?? $current['paperfly']['webhookSecret'],
            'paperfly_default_account_id' => $this->nullableString($paperfly['defaultAccountId'] ?? $current['paperfly']['defaultAccountId'] ?? null),
            'paperfly_default_expense_category_id' => $this->nullableString($paperfly['defaultExpenseCategoryId'] ?? $current['paperfly']['defaultExpenseCategoryId'] ?? null),
            'paperfly_default_income_category_id' => $this->nullableString($paperfly['defaultIncomeCategoryId'] ?? $current['paperfly']['defaultIncomeCategoryId'] ?? null),
            'paperfly_default_payment_method' => $this->nullableString($paperfly['defaultPaymentMethod'] ?? $current['paperfly']['defaultPaymentMethod'] ?? null),
            'pathao_base_url' => $pathao['baseUrl'] ?? $current['pathao']['baseUrl'],
            'pathao_client_id' => $pathao['clientId'] ?? $current['pathao']['clientId'],
            'pathao_client_secret' => $pathao['clientSecret'] ?? $current['pathao']['clientSecret'],
            'pathao_username' => $pathao['username'] ?? $current['pathao']['username'],
            'pathao_password' => $pathao['password'] ?? $current['pathao']['password'],
            'pathao_store_id' => $pathao['storeId'] ?? $current['pathao']['storeId'],
            'pathao_default_quantity' => array_key_exists('defaultQuantity', $pathao) ? (int) $pathao['defaultQuantity'] : $current['pathao']['defaultQuantity'],
            'pathao_default_weight' => array_key_exists('defaultWeight', $pathao) ? (float) $pathao['defaultWeight'] : $current['pathao']['defaultWeight'],
            'pathao_default_delivery_type' => array_key_exists('defaultDeliveryType', $pathao) ? (int) $pathao['defaultDeliveryType'] : $current['pathao']['defaultDeliveryType'],
            'pathao_default_item_type' => array_key_exists('defaultItemType', $pathao) ? (int) $pathao['defaultItemType'] : $current['pathao']['defaultItemType'],
            'pathao_access_token' => $pathao['accessToken'] ?? $current['pathao']['accessToken'] ?? '',
            'pathao_refresh_token' => $pathao['refreshToken'] ?? $current['pathao']['refreshToken'] ?? '',
            'pathao_token_expires_at' => $pathao['tokenExpiresAt'] ?? $current['pathao']['tokenExpiresAt'] ?? '',
            'pathao_webhook_header' => array_key_exists('webhookHeader', $pathao)
                ? trim((string) $pathao['webhookHeader'])
                : ($current['pathao']['webhookHeader'] ?? 'X-MamePilot-Webhook-Secret'),
            'pathao_webhook_secret' => $pathao['webhookSecret'] ?? $current['pathao']['webhookSecret'],
            'pathao_merchant_webhook_secret' => $pathao['merchantWebhookSecret'] ?? $current['pathao']['merchantWebhookSecret'],
            'pathao_default_account_id' => $this->nullableString($pathao['defaultAccountId'] ?? $current['pathao']['defaultAccountId'] ?? null),
            'pathao_default_expense_category_id' => $this->nullableString($pathao['defaultExpenseCategoryId'] ?? $current['pathao']['defaultExpenseCategoryId'] ?? null),
            'pathao_default_income_category_id' => $this->nullableString($pathao['defaultIncomeCategoryId'] ?? $current['pathao']['defaultIncomeCategoryId'] ?? null),
            'pathao_default_payment_method' => $this->nullableString($pathao['defaultPaymentMethod'] ?? $current['pathao']['defaultPaymentMethod'] ?? null),
        ];

        if (!$this->columnExists('courier_settings', 'fraud_checker_provider')) {
            $this->database->execute(
                "ALTER TABLE `courier_settings` ADD COLUMN `fraud_checker_provider` VARCHAR(32) NOT NULL DEFAULT 'bdcourier'"
            );
        }
        if (!$this->columnExists('courier_settings', 'fraud_checker_api_key')) {
            $this->database->execute(
                "ALTER TABLE `courier_settings` ADD COLUMN `fraud_checker_api_key` VARCHAR(500) NULL"
            );
        }
        if (!$this->columnExists('courier_settings', 'fraudspy_api_key')) {
            $this->database->execute(
                "ALTER TABLE `courier_settings` ADD COLUMN `fraudspy_api_key` VARCHAR(500) NULL"
            );
        }
        $this->ensureCourierWebhookColumns();

        $provider = array_key_exists('provider', $fraudChecker)
            ? (trim((string) $fraudChecker['provider']) === 'fraudspy' ? 'fraudspy' : 'bdcourier')
            : ($current['fraudChecker']['provider'] ?? 'bdcourier');

        $updates['fraud_checker_provider'] = $provider;
        $updates['fraud_checker_api_key'] = array_key_exists('apiKey', $fraudChecker)
            ? (string) $fraudChecker['apiKey']
            : ($current['fraudChecker']['apiKey'] ?? '');
        $updates['fraudspy_api_key'] = array_key_exists('fraudspyApiKey', $fraudChecker)
            ? (string) $fraudChecker['fraudspyApiKey']
            : ($current['fraudChecker']['fraudspyApiKey'] ?? '');
        if ($this->isCentralTenantRequest()) {
            unset($updates['fraud_checker_provider'], $updates['fraud_checker_api_key'], $updates['fraudspy_api_key']);
        }

        return $this->saveSingleton(
            'courier_settings',
            'courier-default',
            $updates,
            fn(): array => $this->fetchCourierSettings()
        );
    }

    /**
     * Self-heal the courier webhook-era columns so saving settings never
     * fails with "Unknown column" when an installation has not applied the
     * corresponding migration yet.
     */
    private function ensureCourierWebhookColumns(): void
    {
        $definitions = [
            'automatically_deduct_shipping_costs' => 'TINYINT(1) NOT NULL DEFAULT 0',
            'automatically_record_sales_income' => 'TINYINT(1) NOT NULL DEFAULT 0',
            'automatically_mark_paid_after_delivery' => 'TINYINT(1) NOT NULL DEFAULT 0',
            'steadfast_webhook_auth_token' => 'VARCHAR(500) NULL',
            'carrybee_webhook_signature' => 'VARCHAR(500) NULL',
            'carrybee_webhook_header' => 'VARCHAR(128) NULL',
            'carrybee_webhook_integration_header' => 'VARCHAR(128) NULL',
            'carrybee_webhook_integration_value' => 'VARCHAR(500) NULL',
            'paperfly_webhook_secret' => 'VARCHAR(500) NULL',
            'pathao_base_url' => 'VARCHAR(255) NULL',
            'pathao_client_id' => 'VARCHAR(255) NULL',
            'pathao_client_secret' => 'VARCHAR(500) NULL',
            'pathao_username' => 'VARCHAR(255) NULL',
            'pathao_password' => 'VARCHAR(500) NULL',
            'pathao_store_id' => 'VARCHAR(255) NULL',
            'pathao_default_quantity' => 'INT NOT NULL DEFAULT 1',
            'pathao_default_weight' => 'DECIMAL(10,2) NOT NULL DEFAULT 1.00',
            'pathao_default_delivery_type' => 'INT NOT NULL DEFAULT 48',
            'pathao_default_item_type' => 'INT NOT NULL DEFAULT 2',
            'pathao_access_token' => 'TEXT NULL',
            'pathao_refresh_token' => 'TEXT NULL',
            'pathao_token_expires_at' => 'VARCHAR(64) NULL',
            'pathao_webhook_header' => 'VARCHAR(128) NULL',
            'pathao_webhook_secret' => 'VARCHAR(500) NULL',
            'pathao_merchant_webhook_secret' => 'VARCHAR(500) NULL',
            'pathao_default_account_id' => 'VARCHAR(64) NULL',
            'pathao_default_expense_category_id' => 'VARCHAR(64) NULL',
            'pathao_default_income_category_id' => 'VARCHAR(64) NULL',
            'pathao_default_payment_method' => 'VARCHAR(255) NULL',
            'save_webhook_events' => 'TINYINT(1) NOT NULL DEFAULT 1',
        ];
        foreach ($definitions as $column => $definition) {
            if (!$this->columnExists('courier_settings', $column)) {
                try {
                    $this->database->execute(
                        "ALTER TABLE `courier_settings` ADD COLUMN `{$column}` {$definition}"
                    );
                } catch (\Throwable) {
                    // Column creation may fail on restricted hosting. The save
                    // will still work for existing columns via filterExistingColumns.
                }
            }
        }
    }

    private function notificationBroadcastDirectory(): string
    {
        $databaseName = trim((string) ($this->config->get('DB_NAME', 'mamepilot') ?? 'mamepilot'));
        return rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR)
            . DIRECTORY_SEPARATOR . 'mamepilot_notification_broadcasts'
            . DIRECTORY_SEPARATOR . TenantContext::scopeKey($databaseName);
    }

    private function globalBrandingCacheKey(): string
    {
        $databaseName = trim((string) ($this->config->get('DB_NAME', 'mamepilot') ?? 'mamepilot'));
        return 'mamepilot:global-branding:' . hash('sha256', __DIR__) . ':' . TenantContext::scopeKey($databaseName);
    }

    private function globalBrandingCachePath(): string
    {
        $databaseName = trim((string) ($this->config->get('DB_NAME', 'mamepilot') ?? 'mamepilot'));
        return rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR)
            . DIRECTORY_SEPARATOR
            . 'mamepilot_global_branding_' . hash('sha256', __DIR__) . '_' . TenantContext::scopeKey($databaseName) . '.json';
    }

    private function purgeGlobalBrandingCache(): void
    {
        if (function_exists('apcu_delete')) {
            @apcu_delete($this->globalBrandingCacheKey());
        }
        $path = $this->globalBrandingCachePath();
        if (is_file($path)) {
            @unlink($path);
        }
    }

    public function fetchPermissionsSettings(array $params = []): array
    {
        return $this->buildPermissionsSettingsPayload();
    }

    public function fetchDashboardSettings(array $params = []): array
    {
        $this->currentUser();
        if (!$this->tableExists('dashboard_configurations')) {
            throw new RuntimeException('Dashboard settings table is missing. Run the dashboard configuration migration first.');
        }
        return $this->buildDashboardSettingsPayload();
    }

    public function updateDashboardSettings(array $params): array
    {
        $this->requireAdmin();
        if (!$this->tableExists('dashboard_configurations')) {
            throw new RuntimeException('Dashboard settings table is missing. Run the dashboard configuration migration first.');
        }

        $dashboards = is_array($params['dashboards'] ?? null) ? $params['dashboards'] : [];
        $normalized = [];
        $names = [];
        foreach ($dashboards as $dashboard) {
            if (!is_array($dashboard)) continue;
            $id = trim((string) ($dashboard['id'] ?? ''));
            if ($id === '' || preg_match('/^[A-Za-z0-9_-]{1,64}$/', $id) !== 1) {
                throw new RuntimeException('Every dashboard needs a valid identifier.');
            }
            $systemKey = match ($id) {
                self::ADMIN_DEFAULT_DASHBOARD_ID => 'admin',
                self::EMPLOYEE_DEFAULT_DASHBOARD_ID => 'employee',
                default => null,
            };
            $name = match ($systemKey) {
                'admin' => 'Admin Dashboard (Default)',
                'employee' => 'Employee Dashboard (Default)',
                default => trim((string) ($dashboard['name'] ?? '')),
            };
            if ($name === '' || mb_strlen($name) > 120) {
                throw new RuntimeException('Dashboard names are required and may contain up to 120 characters.');
            }
            $nameKey = mb_strtolower($name, 'UTF-8');
            if (isset($names[$nameKey])) {
                throw new RuntimeException('Dashboard names must be unique.');
            }
            $names[$nameKey] = true;
            $normalized[$id] = [
                'id' => $id,
                'name' => $name,
                'isSystem' => $systemKey !== null,
                'systemKey' => $systemKey,
                'kpiCards' => $this->normalizeDashboardItems($dashboard['kpiCards'] ?? [], self::DASHBOARD_KPI_SCOPES, $systemKey),
                'widgets' => $this->normalizeDashboardItems($dashboard['widgets'] ?? [], self::DASHBOARD_WIDGET_SCOPES, $systemKey),
                'orderKpiTimeBasis' => $this->normalizeOrderKpiTimeBasis($dashboard['orderKpiTimeBasis'] ?? null),
            ];
        }

        foreach (['admin', 'employee'] as $systemKey) {
            $systemId = $systemKey === 'admin' ? self::ADMIN_DEFAULT_DASHBOARD_ID : self::EMPLOYEE_DEFAULT_DASHBOARD_ID;
            if (!isset($normalized[$systemId])) {
                $normalized[$systemId] = [
                    'id' => $systemId,
                    'name' => $systemKey === 'admin' ? 'Admin Dashboard (Default)' : 'Employee Dashboard (Default)',
                    'isSystem' => true,
                    'systemKey' => $systemKey,
                    'kpiCards' => $this->defaultDashboardItems(self::DASHBOARD_KPI_SCOPES, $systemKey),
                    'widgets' => $this->defaultDashboardItems(self::DASHBOARD_WIDGET_SCOPES, $systemKey),
                    'orderKpiTimeBasis' => 'created_at',
                ];
            }
        }

        $this->database->transaction(function () use ($normalized): void {
            $this->ensureSystemDashboardConfigurations();
            $this->database->execute(
                "UPDATE dashboard_configurations SET name = CONCAT('__dashboard_update__', id) WHERE is_system = 0"
            );
            $now = $this->database->nowUtc();
            foreach ($normalized as $dashboard) {
                $this->database->execute(
                    'INSERT INTO dashboard_configurations
                        (id, name, is_system, system_key, kpi_cards, widgets, order_kpi_time_basis, created_at, updated_at)
                     VALUES
                        (:id, :name, :is_system, :system_key, :kpi_cards, :widgets, :order_kpi_time_basis, :created_at, :updated_at)
                     ON DUPLICATE KEY UPDATE
                        name = VALUES(name),
                        is_system = VALUES(is_system),
                        system_key = VALUES(system_key),
                        kpi_cards = VALUES(kpi_cards),
                        widgets = VALUES(widgets),
                        order_kpi_time_basis = VALUES(order_kpi_time_basis),
                        updated_at = VALUES(updated_at)',
                    [
                        ':id' => $dashboard['id'],
                        ':name' => $dashboard['name'],
                        ':is_system' => $dashboard['isSystem'] ? 1 : 0,
                        ':system_key' => $dashboard['systemKey'],
                        ':kpi_cards' => $this->jsonEncode($dashboard['kpiCards']),
                        ':widgets' => $this->jsonEncode($dashboard['widgets']),
                        ':order_kpi_time_basis' => $dashboard['orderKpiTimeBasis'],
                        ':created_at' => $now,
                        ':updated_at' => $now,
                    ]
                );
            }

            $customIds = array_values(array_map(
                static fn(array $dashboard): string => (string) $dashboard['id'],
                array_filter($normalized, static fn(array $dashboard): bool => !$dashboard['isSystem'])
            ));
            $deleteBindings = [];
            $deleteSql = 'SELECT id FROM dashboard_configurations WHERE is_system = 0';
            if ($customIds !== []) {
                [$placeholders, $deleteBindings] = $this->inClause($customIds, 'dashboard_keep');
                $deleteSql .= ' AND id NOT IN (' . implode(', ', $placeholders) . ')';
            }
            $removedIds = array_map(
                static fn(array $row): string => (string) ($row['id'] ?? ''),
                $this->database->fetchAll($deleteSql, $deleteBindings)
            );
            if ($removedIds !== []) {
                [$placeholders, $bindings] = $this->inClause($removedIds, 'dashboard_remove');
                if ($this->columnExists('role_permissions', 'dashboard_id')) {
                    $this->database->execute(
                        'UPDATE role_permissions
                         SET dashboard_id = CASE
                           WHEN role_name = :admin_role_name THEN :admin_fallback_dashboard_id
                           ELSE :employee_fallback_dashboard_id
                         END
                         WHERE dashboard_id IN (' . implode(', ', $placeholders) . ')',
                        array_merge([
                            ':admin_role_name' => 'Admin',
                            ':admin_fallback_dashboard_id' => self::ADMIN_DEFAULT_DASHBOARD_ID,
                            ':employee_fallback_dashboard_id' => self::EMPLOYEE_DEFAULT_DASHBOARD_ID,
                        ], $bindings)
                    );
                }
                $this->database->execute(
                    'DELETE FROM dashboard_configurations WHERE is_system = 0 AND id IN (' . implode(', ', $placeholders) . ')',
                    $bindings
                );
            }
        });

        $this->permissionsSettingsPayloadCache = null;
        return $this->fetchDashboardSettings();
    }

    public function updatePermissionsSettings(array $params): array
    {
        $this->requireAdmin();
        $roles = is_array($params['roles'] ?? null) ? $params['roles'] : [];
        if (!$this->tableExists('role_permissions')) {
            throw new RuntimeException('Permissions table is missing. Run the permissions migration first.');
        }
        if (!$this->columnExists('role_permissions', 'dashboard_id')) {
            throw new RuntimeException('Dashboard role assignment column is missing. Run the dashboard configuration migration first.');
        }

        $customRoleNames = [];
        foreach ($roles as $roleConfig) {
            if (!is_array($roleConfig)) {
                continue;
            }

            $roleName = $this->normalizeRoleName((string) ($roleConfig['roleName'] ?? ''));
            if ($roleName === '' || $roleName === 'Developer') {
                continue;
            }

            $permissions = $roleName === 'Admin'
                ? $this->allEnabledRolePermissions()
                : $this->normalizeRolePermissions(
                    $roleConfig['permissions'] ?? null,
                    $this->defaultRolePermissions($roleName),
                    $roleName
                );
            $dashboardId = trim((string) ($roleConfig['dashboardId'] ?? ''));
            if ($dashboardId === '') $dashboardId = $this->fallbackDashboardIdForPermissions($permissions);
            if ($this->dashboardConfigurationById($dashboardId) === null) {
                throw new RuntimeException('Select a valid dashboard for every role.');
            }
            $now = $this->database->nowUtc();
            $isCustom = !$this->isBuiltInPermissionRole($roleName);
            if ($isCustom) {
                $customRoleNames[$roleName] = $roleName;
            }

            $this->database->execute(
                'INSERT INTO role_permissions (role_name, permissions, dashboard_id, is_custom, created_at, updated_at)
                 VALUES (:role_name, :permissions, :dashboard_id, :is_custom, :created_at, :updated_at)
                 ON DUPLICATE KEY UPDATE
                   permissions = VALUES(permissions),
                   dashboard_id = VALUES(dashboard_id),
                   is_custom = VALUES(is_custom),
                   updated_at = VALUES(updated_at)',
                [
                    ':role_name' => $roleName,
                    ':permissions' => $this->jsonEncode($permissions),
                    ':dashboard_id' => $dashboardId,
                    ':is_custom' => $isCustom ? 1 : 0,
                    ':created_at' => $now,
                    ':updated_at' => $now,
                ]
            );
        }

        $customRoleNames = array_values($customRoleNames);
        if ($customRoleNames === []) {
            $this->database->execute('DELETE FROM role_permissions WHERE is_custom = 1');
        } else {
            [$placeholders, $bindings] = $this->inClause($customRoleNames, 'permission_role_name');
            $this->database->execute(
                'DELETE FROM role_permissions WHERE is_custom = 1 AND role_name NOT IN (' . implode(', ', $placeholders) . ')',
                $bindings
            );
        }

        $builtInRoleNames = array_values(self::BUILT_IN_PERMISSION_ROLES);
        if ($builtInRoleNames !== []) {
            $builtInPlaceholders = [];
            $builtInBindings = [];
            foreach ($builtInRoleNames as $index => $roleName) {
                $placeholder = ':builtin_role_' . $index;
                $builtInPlaceholders[] = $placeholder;
                $builtInBindings[$placeholder] = $roleName;
            }

            $this->database->execute(
                'DELETE FROM role_permissions WHERE is_custom = 0 AND role_name NOT IN (' . implode(', ', $builtInPlaceholders) . ')',
                $builtInBindings
            );
        }

        $this->database->execute(
            'DELETE FROM role_permissions WHERE role_name = :deprecated_role_name',
            [':deprecated_role_name' => 'Employee1']
        );

        $this->permissionsSettingsPayloadCache = null;
        return $this->fetchPermissionsSettings();
    }

    private function resolveSmartContactInput(array $params, string $contactType): array
    {
        if (!array_key_exists('smartInput', $params)) return $params;
        $text = trim((string) ($params['smartInput'] ?? ''));
        unset($params['smartInput']);
        if ($text === '') throw new ApiException('Paste the raw name, phone, and address before saving.', 422, 'SMART_INPUT_REQUIRED');

        $capabilities = (new FeatureAccess($this->database, $this->auth))->fetchCapabilities();
        $settings = $this->tableExists('be_smart_settings')
            ? $this->database->fetchOne('SELECT smart_customer_adding, smart_vendor_adding, smart_order_customer_selection, smart_bill_vendor_selection FROM be_smart_settings LIMIT 1')
            : null;
        if ($contactType === 'vendor') {
            $allowed = !empty($settings['smart_vendor_adding'] ?? false) || !empty($settings['smart_bill_vendor_selection'] ?? false);
        } else {
            $allowed = !empty($settings['smart_customer_adding'] ?? false) || !empty($settings['smart_order_customer_selection'] ?? false);
        }
        if (empty($capabilities['be_smart']) || !$allowed) {
            throw new ApiException('Smart ' . $contactType . ' adding is not enabled.', 403, 'SMART_ADDING_DISABLED');
        }

        $prompt = <<<'PROMPT'
You are an information extraction engine. Your task is to extract the customer's Full Name, Phone Number, and Delivery Address from a raw Bengali or English order message.

The input may contain: order confirmations, greetings, product names, marketing text, emojis, courier instructions, payment information, random conversations, multiple phone numbers, and labels such as "নাম", "Name", "Phone", "মোবাইল", "ঠিকানা", etc.

EXTRACTION RULES

1. NAME
- Extract only the customer's actual name.
- Remove any labels such as নাম:, Name:, Customer:, গ্রাহক:.
- Preserve the original spelling, emojis, punctuation, and special characters if they are part of the name.
- Do not translate or modify the name.

2. PHONE NUMBER
- Extract the customer's primary Bangladeshi mobile number.
- Normalize the output to 01XXXXXXXXX.
- Convert Bengali digits to English digits.
- Remove spaces, hyphens, brackets, country codes, and other separators.
- Examples: +8801712345678 → 01712345678, 01712-345678 → 01712345678, ০১৭১২৩৪৫৬৭৮ → 01712345678
- If multiple numbers exist, choose the number most likely associated with the customer.
- Ignore courier, support, business, and hotline numbers whenever possible.

3. ADDRESS
- Extract the complete delivery address.
- Remove labels such as ঠিকানা:, Address:, Delivery Address:.
- Preserve all emojis, punctuation, commas, slashes, hashtags, apartment numbers, road numbers, village names, and special characters.
- Do not shorten, summarize, translate, or rewrite the address.

4. GENERAL RULES
- Ignore order confirmation text, product descriptions, prices, courier information, promotional messages, greetings, signatures, and payment instructions.
- Do not hallucinate missing information.
- If a field is not found, return an empty string.

OUTPUT FORMAT
Return ONLY valid JSON with no markdown fences and no extra text:
{
"name": "",
"phone": "",
"address": ""
}

INPUT:
PROMPT;
        $prompt .= $text;

        $extracted = null;
        $lastLlmError = null;
        $lastRawResponse = null;
        for ($attempt = 1; $attempt <= 5; $attempt++) {
            try {
                $response = (new LlmClient($this->database, $this->config))->generateForFeature(
                    'information_extraction',
                    $prompt,
                    'Extract the customer details now.',
                    [],
                    ['temperature' => 0.0, 'maxTokens' => 1024]
                );
                $lastRawResponse = $response;
                $json = trim($response);
                $json = preg_replace('/^```(?:json)?\s*/i', '', $json) ?? $json;
                $json = preg_replace('/\s*```$/', '', $json) ?? $json;
                if (!str_starts_with($json, '{')) {
                    $start = strpos($json, '{');
                    $end = strrpos($json, '}');
                    if ($start !== false && $end !== false && $end > $start) $json = substr($json, $start, $end - $start + 1);
                }
                $extracted = json_decode($json, true);
                if (is_array($extracted)) break;
                $lastLlmError = 'LLM returned invalid JSON: ' . mb_substr(trim((string) $response), 0, 300);
            } catch (\RuntimeException $llmError) {
                $detail = $llmError->getMessage();
                if (str_contains($detail, 'No enabled LLM') || str_contains($detail, 'not installed') || str_contains($detail, 'not have an API key') || str_contains($detail, 'not have a model')) {
                    throw new ApiException('AI configuration error: ' . $detail, 422, 'SMART_LLM_NOT_CONFIGURED');
                }
                $lastLlmError = 'Attempt ' . $attempt . '/5 failed: ' . $detail;
            }
            if ($attempt < 5) usleep(500000);
        }

        if (!is_array($extracted)) {
            $extracted = $this->regexFallbackExtractContact($text);
        }
        if (!is_array($extracted)) {
            $debug = [
                'llm_error' => $lastLlmError,
                'raw_response' => $lastRawResponse !== null ? mb_substr(trim((string) $lastRawResponse), 0, 500) : null,
                'regex_phone' => $this->normalizeBangladeshPhone($text) ?? 'none',
            ];
            throw new ApiException(
                'Could not extract customer details from the pasted text. Please enter the details manually.',
                422,
                'SMART_LLM_FAILED',
                ['debug' => $debug] + $debug
            );
        }

        $phone = $this->normalizeBangladeshPhone((string) ($extracted['phone'] ?? ''));
        if ($phone === null) {
            throw new ApiException('A valid 11-digit Bangladesh phone number could not be extracted. Check the pasted text and try again.', 422, 'SMART_EXTRACTION_INVALID_PHONE');
        }
        $name = trim((string) ($extracted['name'] ?? ''));
        $address = trim((string) ($extracted['address'] ?? ''));
        $params['name'] = $name !== '' ? $name : 'N/A';
        $params['phone'] = $phone;
        $params['address'] = $address !== '' ? $address : 'N/A';
        return $params;
    }

    private function normalizeBangladeshPhone(string $value): ?string
    {
        $value = strtr($value, [
            '০' => '0', '১' => '1', '২' => '2', '৩' => '3', '৪' => '4',
            '৫' => '5', '৬' => '6', '৭' => '7', '৮' => '8', '৯' => '9',
        ]);
        $segments = preg_split('/[,;|\/\r\n]+/u', $value) ?: [$value];
        foreach ($segments as $segment) {
            $digits = preg_replace('/\D+/', '', $segment) ?? '';
            if (str_starts_with($digits, '00880')) $digits = substr($digits, 5);
            elseif (str_starts_with($digits, '880')) $digits = substr($digits, 3);
            if (strlen($digits) === 10 && str_starts_with($digits, '1')) $digits = '0' . $digits;
            if (preg_match('/^0\d{10}$/', $digits) === 1) return $digits;
        }
        return null;
    }

    private function regexFallbackExtractContact(string $text): ?array
    {
        $phone = $this->normalizeBangladeshPhone($text);
        if ($phone === null) return null;

        $lines = array_filter(array_map('trim', preg_split('/[\r\n]+/u', $text)));
        $name = 'N/A';
        $address = 'N/A';

        $banglaNumberMap = ['০'=>'0','১'=>'1','২'=>'2','৩'=>'3','৪'=>'4','৫'=>'5','৬'=>'6','৭'=>'7','৮'=>'8','৯'=>'9'];
        foreach ($lines as $line) {
            $normalized = strtr($line, $banglaNumberMap);
            $digitsOnly = preg_replace('/\D+/', '', $normalized);
            if ($digitsOnly === $phone || preg_match('/0\d{10}/', $digitsOnly)) continue;

            $value = preg_replace('/^\p{So}+\s*/u', '', $line);
            $value = preg_replace('/^\p{N}+\s*/u', '', $value);
            $value = trim($value);
            if ($value === '') continue;

            if (preg_match('/^(.+?)\s*[:\|]\s*(.+)$/u', $value, $m)) {
                $label = trim($m[1]);
                $val = trim($m[2]);
                $labelLower = preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower($label, 'UTF-8'));
                if (preg_match('/(name|phone|mobile|cell|tel|fax|email|e-mail|নাম|ফোন|নম্বর|নাম্বার|মোবাইল)/u', $labelLower)) {
                    if (preg_match('/(phone|mobile|cell|tel|fax|ফোন|নম্বর|নাম্বার|মোবাইল)/u', $labelLower)) continue;
                    if ($name === 'N/A') $name = $val;
                } elseif (preg_match('/(address|addr|location|place|area|street|road|city|district|ঠিকানা|পুরো|এলাকা|সড়ক|রাস্তা|শহর|জেলা|উপজেলা|থানা|ইউনিয়ন|গ্রাম|বাড়ি|বাসা|ফ্ল্যাট|ব্লক|সেক্টর)/u', $labelLower)) {
                    if ($address === 'N/A') $address = $val;
                } else {
                    if ($name === 'N/A') $name = $val;
                }
                continue;
            }

            $hasDigits = preg_match('/\d/', $value);
            $hasSpecial = preg_match('/[$%&@#^*()+=\[\]{}<>\/\\~`]/', $value);
            $wordCount = str_word_count($value);
            $charCount = mb_strlen($value, 'UTF-8');

            if ($hasDigits && $wordCount <= 2) continue;

            if (!$hasDigits && !$hasSpecial && $wordCount >= 1 && $wordCount <= 5 && $charCount <= 40) {
                if ($name === 'N/A') {
                    $name = $value;
                } elseif ($address === 'N/A' && $wordCount >= 2) {
                    $address = $value;
                }
            } elseif ($wordCount >= 2 && $charCount > 10) {
                if ($address === 'N/A') {
                    $address = $value;
                }
            }
        }

        return ['name' => $name, 'phone' => $phone, 'address' => $address];
    }

    private function requireDeveloperUser(): array
    {
        $user = $this->currentUser();
        if (trim((string) ($user['role'] ?? '')) !== 'Developer') {
            throw new ApiException('Developer access required.', 403, 'DEVELOPER_ACCESS_REQUIRED');
        }

        return $user;
    }

    private function formatLocalDateTimeLabel(?string $value): string
    {
        $trimmed = trim((string) ($value ?? ''));
        if ($trimmed === '') {
            return '';
        }

        try {
            $date = new \DateTimeImmutable($trimmed, new \DateTimeZone('UTC'));
        } catch (\Exception) {
            return $trimmed;
        }

        return $date
            ->setTimezone(new \DateTimeZone($this->config->timezone()))
            ->format('j M Y, g:i A');
    }

    private function extractLocalDayOfMonthFromDateTime(?string $value): ?int
    {
        $trimmed = trim((string) ($value ?? ''));
        if ($trimmed === '') {
            return null;
        }

        try {
            $date = new \DateTimeImmutable($trimmed, new \DateTimeZone('UTC'));
        } catch (\Exception) {
            return null;
        }

        return (int) $date
            ->setTimezone(new \DateTimeZone($this->config->timezone()))
            ->format('j');
    }

    /**
     * @param array<string, mixed>|null $settingsRow
     * @param array<string, mixed> $state
     */
    private function resolveServiceSubscriptionResetDayOfMonth(?array $settingsRow, array $state): ?int
    {
        $configuredDay = (int) ($settingsRow['reset_day_of_month'] ?? 0);
        if ($configuredDay >= 1 && $configuredDay <= 31) {
            return $configuredDay;
        }

        return $this->extractLocalDayOfMonthFromDateTime((string) ($settingsRow['due_at'] ?? $state['dueAt'] ?? ''));
    }

    /**
     * @return array{0:int, 1:int, 2:int}
     */
    private function parseTimeOfDayParts(?string $value): array
    {
        $parts = explode(':', trim((string) ($value ?? '')));
        if (count($parts) >= 2) {
            return [
                max(0, min(23, (int) $parts[0])),
                max(0, min(59, (int) $parts[1])),
                max(0, min(59, (int) ($parts[2] ?? 0))),
            ];
        }

        return [0, 0, 0];
    }

    private function calculateNextServiceSubscriptionDueAt(int $resetDayOfMonth, ?string $preferredTimeOfDay = null): string
    {
        $timezone = new \DateTimeZone($this->config->timezone());
        $nowLocal = new \DateTimeImmutable('now', $timezone);
        [$hour, $minute, $second] = $this->parseTimeOfDayParts($preferredTimeOfDay);

        $targetYear = (int) $nowLocal->format('Y');
        $targetMonth = (int) $nowLocal->format('n');
        $lastDayOfMonth = cal_days_in_month(CAL_GREGORIAN, $targetMonth, $targetYear);
        $targetDay = min(max(1, $resetDayOfMonth), $lastDayOfMonth);

        $candidate = $nowLocal
            ->setDate($targetYear, $targetMonth, $targetDay)
            ->setTime($hour, $minute, $second);

        if ($candidate->getTimestamp() <= $nowLocal->getTimestamp()) {
            $targetMonth++;
            if ($targetMonth > 12) {
                $targetMonth = 1;
                $targetYear++;
            }

            $lastDayOfMonth = cal_days_in_month(CAL_GREGORIAN, $targetMonth, $targetYear);
            $targetDay = min(max(1, $resetDayOfMonth), $lastDayOfMonth);
            $candidate = $candidate
                ->setDate($targetYear, $targetMonth, $targetDay)
                ->setTime($hour, $minute, $second);
        }

        return $candidate
            ->setTimezone(new \DateTimeZone('UTC'))
            ->format('Y-m-d H:i:s');
    }

    /**
     * @param mixed $value
     * @return array<string, mixed>
     */
    private function normalizeNotificationActionConfig($value, array $targetRoles = []): array
    {
        $raw = is_array($value) ? $value : $this->jsonDecodeAssoc($value);
        $kind = trim((string) ($raw['kind'] ?? 'none'));
        if (!in_array($kind, ['none', 'link', 'decision', 'link_and_decision'], true)) {
            $kind = 'none';
        }

        $decisionMode = trim((string) ($raw['decisionMode'] ?? 'record_only'));
        if (!in_array($decisionMode, ['record_only', 'transaction_approval'], true)) {
            $decisionMode = 'record_only';
        }

        $decisionScope = trim((string) ($raw['decisionScope'] ?? 'all_users'));
        if (!in_array($decisionScope, ['single_user', 'all_users'], true)) {
            $decisionScope = 'all_users';
        }

        $config = [
            'kind' => $kind,
        ];

        foreach (['linkLabel', 'linkUrl', 'acceptLabel', 'declineLabel'] as $field) {
            $fieldValue = trim((string) ($raw[$field] ?? ''));
            if ($fieldValue !== '') {
                $config[$field] = $fieldValue;
            }
        }

        if (in_array($kind, ['decision', 'link_and_decision'], true)) {
            $config['decisionMode'] = $decisionMode;
            if ($decisionMode === 'transaction_approval') {
                $decisionScope = 'single_user';
            } elseif ($targetRoles !== [] && !$this->notificationTargetsAdminAccessOnly($targetRoles)) {
                $decisionScope = 'all_users';
            }
            $config['decisionScope'] = $decisionScope;
        }

        if (is_array($raw['decisionContext'] ?? null) && $raw['decisionContext'] !== []) {
            $config['decisionContext'] = $raw['decisionContext'];
        }

        return $config;
    }

    /**
     * @param mixed $value
     * @return array<int, string>
     */
    private function normalizeNotificationTargetRoles($value): array
    {
        $roles = is_array($value) ? $value : $this->jsonDecodeList($value);
        $normalized = [];
        foreach ($roles as $role) {
            $roleName = trim((string) $role);
            if ($roleName !== '' && !in_array($roleName, $normalized, true)) {
                $normalized[] = $roleName;
            }
        }

        return $normalized;
    }

    /**
     * @param array<int, string> $roles
     */
    private function notificationTargetsAdminAccessOnly(array $roles): bool
    {
        if ($roles === []) {
            return false;
        }

        foreach ($roles as $role) {
            if (!$this->hasAdminAccess(trim((string) $role))) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return array<string, mixed>
     */
    private function mapNotificationRecipient(array $row): array
    {
        return [
            'userId' => (string) ($row['user_id'] ?? $row['id'] ?? ''),
            'userName' => $this->nullableString($row['user_name'] ?? $row['name'] ?? null),
            'userRole' => $this->nullableString($row['user_role'] ?? $row['role'] ?? null),
            'deploymentKey' => $this->nullableString($row['deployment_key'] ?? $row['deploymentKey'] ?? $row['tenant_slug'] ?? null),
            'deploymentName' => $this->nullableString($row['deployment_name'] ?? $row['deploymentName'] ?? null),
            'isRead' => (int) ($row['is_read'] ?? 0) === 1,
            'readAt' => $this->toIso($row['read_at'] ?? null),
            'actionResult' => $this->nullableString($row['action_result'] ?? null),
            'actedAt' => $this->toIso($row['acted_at'] ?? null),
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function fetchNotificationTargetViewerRows(array $notification): array
    {
        $targetRoles = $this->normalizeNotificationTargetRoles($notification['target_roles'] ?? $notification['targetRoles'] ?? []);
        if ($targetRoles === []) {
            return [];
        }

        [$placeholders, $bindings] = $this->inClause($targetRoles, 'notification_target_role');
        if (!$this->tableExists('notification_receipts')) {
            return $this->database->fetchAll(
                'SELECT
                    u.id AS user_id,
                    u.name AS user_name,
                    u.role AS user_role,
                    0 AS is_read,
                    NULL AS read_at,
                    NULL AS action_result,
                    NULL AS acted_at
                 FROM users u
                 WHERE u.deleted_at IS NULL
                   AND COALESCE(u.is_system, 0) = 0
                   AND u.role IN (' . implode(', ', $placeholders) . ')
                 ORDER BY
                   CASE u.role
                     WHEN \'Admin\' THEN 0
                     WHEN \'Developer\' THEN 1
                     ELSE 2
                   END,
                   u.name ASC',
                $bindings
            );
        }

        return $this->database->fetchAll(
            'SELECT
                u.id AS user_id,
                u.name AS user_name,
                u.role AS user_role,
                IFNULL(nr.is_read, 0) AS is_read,
                nr.read_at,
                nr.action_result,
                nr.acted_at
             FROM users u
             LEFT JOIN notification_receipts nr
               ON nr.user_id = u.id
              AND nr.notification_id = :notification_id
             WHERE u.deleted_at IS NULL
               AND COALESCE(u.is_system, 0) = 0
               AND u.role IN (' . implode(', ', $placeholders) . ')
             ORDER BY
               CASE u.role
                 WHEN \'Admin\' THEN 0
                 WHEN \'Developer\' THEN 1
                 ELSE 2
               END,
               u.name ASC',
            [':notification_id' => (string) ($notification['id'] ?? '')] + $bindings
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function buildNotificationDetailPayload(array $notification): array
    {
        $mappedNotification = $this->mapNotification($notification);
        $recipientRows = $this->fetchNotificationTargetViewerRows($notification);
        $recipients = array_map(fn(array $row): array => $this->mapNotificationRecipient($row), $recipientRows);
        $readCount = count(array_filter(
            $recipients,
            static fn(array $recipient): bool => (bool) ($recipient['isRead'] ?? false)
        ));
        $actedCount = count(array_filter(
            $recipients,
            static fn(array $recipient): bool => trim((string) ($recipient['actionResult'] ?? '')) !== ''
        ));
        $acceptedCount = count(array_filter(
            $recipients,
            static fn(array $recipient): bool => (string) ($recipient['actionResult'] ?? '') === 'accepted'
        ));
        $declinedCount = count(array_filter(
            $recipients,
            static fn(array $recipient): bool => (string) ($recipient['actionResult'] ?? '') === 'declined'
        ));

        return [
            'notification' => $mappedNotification,
            'recipients' => $recipients,
            'deployments' => [],
            'summary' => [
                'recipientCount' => count($recipients),
                'readCount' => $readCount,
                'actedCount' => $actedCount,
                'acceptedCount' => $acceptedCount,
                'declinedCount' => $declinedCount,
            ],
        ];
    }

    private function buildCentralNotificationDetailPayload(array $notification): array
    {
        $mappedNotification = $this->mapNotification($notification);
        $isRead = (bool) ($mappedNotification['isRead'] ?? false);
        $actionResult = trim((string) ($mappedNotification['actionResult'] ?? ''));

        $recipients = [];
        $deployments = [];
        try {
            $centralDetail = $this->fetchCentralNotificationRecipients(trim((string) ($notification['id'] ?? '')));
            $recipients = $centralDetail['recipients'] ?? [];
            $deployments = $centralDetail['deployments'] ?? [];
        } catch (\Throwable $e) {
            // Fall back to basic detail if central fetch fails
        }

        // Merge this tenant's local roster so unread users are visible too.
        $localSlug = TenantContext::tenantSlug() ?? '';
        $targetDeployments = $this->normalizeNotificationTargetRoles($notification['targetDeployments'] ?? $notification['target_deployments'] ?? []);
        $deploymentScope = trim((string) ($notification['deploymentScope'] ?? $notification['deployment_scope'] ?? 'all'));
        $localDeploymentAllowed = $deploymentScope === 'all'
            || ($deploymentScope === 'include' && in_array($localSlug, $targetDeployments, true))
            || ($deploymentScope === 'exclude' && !in_array($localSlug, $targetDeployments, true));
        if ($localSlug !== '' && $localDeploymentAllowed) {
            $localDeployment = array_values(array_filter(
                $deployments,
                static fn(array $deployment): bool => (string) ($deployment['slug'] ?? '') === $localSlug
            ))[0] ?? null;
            $localDeploymentName = trim((string) ($localDeployment['name'] ?? $localSlug));
            $localRecipients = array_map(
                fn(array $row): array => array_merge($this->mapNotificationRecipient($row), [
                    'deploymentKey' => $localSlug,
                    'deploymentName' => $localDeploymentName,
                ]),
                $this->fetchNotificationTargetViewerRows($notification)
            );
            $localUserIds = array_fill_keys(array_map(
                static fn(array $recipient): string => (string) ($recipient['userId'] ?? ''),
                $localRecipients
            ), true);
            $recipients = array_values(array_filter(
                $recipients,
                static fn(array $recipient): bool => !(
                    (string) ($recipient['deploymentKey'] ?? '') === $localSlug
                    && isset($localUserIds[(string) ($recipient['userId'] ?? '')])
                )
            ));
            $recipients = array_merge($recipients, $localRecipients);
        }

        // Fill registered tenants without a receipt so the audience is visible.
        try {
            $allDeployments = $this->fetchCentralDeployments();
            $recipientDeploymentKeys = array_fill_keys(array_values(array_filter(array_map(
                static fn(array $recipient): string => trim((string) ($recipient['deploymentKey'] ?? '')),
                $recipients
            ))), true);
            foreach ($allDeployments as $deployment) {
                $deploymentKey = trim((string) ($deployment['slug'] ?? ''));
                if ($deploymentKey === '' || isset($recipientDeploymentKeys[$deploymentKey])) continue;
                $deploymentAllowed = $deploymentScope === 'all'
                    || ($deploymentScope === 'include' && in_array($deploymentKey, $targetDeployments, true))
                    || ($deploymentScope === 'exclude' && !in_array($deploymentKey, $targetDeployments, true));
                if (!$deploymentAllowed) continue;

                $deploymentName = trim((string) ($deployment['name'] ?? $deploymentKey));
                $recipients[] = [
                    'userId' => $deploymentKey . ':pending',
                    'userName' => 'Not viewed',
                    'userRole' => null,
                    'deploymentKey' => $deploymentKey,
                    'deploymentName' => $deploymentName,
                    'isRead' => false,
                    'readAt' => null,
                    'actionResult' => null,
                    'actedAt' => null,
                ];
                $deployments[] = [
                    'slug' => $deploymentKey,
                    'name' => $deploymentName,
                    'domain' => $deployment['domain'] ?? null,
                ];
                $recipientDeploymentKeys[$deploymentKey] = true;
            }
        } catch (Throwable) {
            // The receipt/local roster remains usable if deployment listing fails.
        }

        if ($recipients === []) {
            $recipients = [
                [
                    'userId' => (string) ($mappedNotification['createdBy'] ?? ''),
                    'userName' => $this->nullableString($mappedNotification['createdByName'] ?? null),
                    'userRole' => null,
                    'deploymentKey' => null,
                    'deploymentName' => null,
                    'isRead' => $isRead,
                    'readAt' => $mappedNotification['readAt'] ?? null,
                    'actionResult' => $mappedNotification['actionResult'] ?? null,
                    'actedAt' => $mappedNotification['actedAt'] ?? null,
                ],
            ];
        }

        $readCount = count(array_filter($recipients, static fn(array $r): bool => (bool) ($r['isRead'] ?? false)));
        $actedCount = count(array_filter($recipients, static fn(array $r): bool => trim((string) ($r['actionResult'] ?? '')) !== ''));
        $acceptedCount = count(array_filter($recipients, static fn(array $r): bool => (string) ($r['actionResult'] ?? '') === 'accepted'));
        $declinedCount = count(array_filter($recipients, static fn(array $r): bool => (string) ($r['actionResult'] ?? '') === 'declined'));

        return [
            'notification' => $mappedNotification,
            'recipients' => $recipients,
            'deployments' => $deployments,
            'summary' => [
                'recipientCount' => count($recipients),
                'readCount' => $readCount,
                'actedCount' => $actedCount,
                'acceptedCount' => $acceptedCount,
                'declinedCount' => $declinedCount,
            ],
        ];
    }

    private function fetchCentralNotificationRecipients(string $notificationId): array
    {
        if (!$this->isCentralTenantRequest() || trim($notificationId) === '') return ['recipients' => [], 'deployments' => []];
        $platform = new PlatformDatabase($this->config);
        $recipients = $platform->fetchAll(
            'SELECT user_id, tenant_slug, user_name, user_role, is_read, read_at, action_result, acted_at
             FROM legacy_notification_receipts WHERE notification_id = :id ORDER BY tenant_slug, user_name LIMIT 2000',
            [':id' => $notificationId]
        );
        $deployments = $platform->fetchAll(
            'SELECT t.slug, t.name, d.hostname AS domain
             FROM tenants t
             LEFT JOIN tenant_domains d ON d.tenant_id = t.id AND d.is_primary = 1 AND d.status = \'active\'
             WHERE t.deleted_at IS NULL AND t.status = \'active\'
             ORDER BY t.name, t.slug'
        );
        return [
            'recipients' => array_map(fn(array $row): array => [
                'userId' => (string) ($row['user_id'] ?? ''),
                'userName' => (string) ($row['user_name'] ?? ''),
                'userRole' => (string) ($row['user_role'] ?? ''),
                'deploymentKey' => (string) ($row['tenant_slug'] ?? ''),
                'isRead' => (int) ($row['is_read'] ?? 0) === 1,
                'readAt' => $this->toIso($row['read_at'] ?? null),
                'actionResult' => $this->nullableString($row['action_result'] ?? null),
                'actedAt' => $this->toIso($row['acted_at'] ?? null),
            ], $recipients),
            'deployments' => array_map(static fn(array $row): array => [
                'slug' => (string) ($row['slug'] ?? ''),
                'name' => (string) ($row['name'] ?? ''),
                'domain' => $row['domain'] ?? null,
            ], $deployments),
        ];
    }
    private function fetchCentralDeployments(): array
    {
        return $this->fetchDeployments();
    }

    /**
     * @param array<int, string> $userIds
     */
    private function haveAllNotificationTargetUsersActed(string $notificationId, array $userIds): bool
    {
        if ($notificationId === '' || $userIds === [] || !$this->tableExists('notification_receipts')) {
            return false;
        }

        [$placeholders, $bindings] = $this->inClause($userIds, 'notification_target_user');
        $row = $this->database->fetchOne(
            'SELECT COUNT(*) AS acted_count
             FROM notification_receipts
             WHERE notification_id = :notification_id
               AND user_id IN (' . implode(', ', $placeholders) . ')
               AND action_result IS NOT NULL',
            [':notification_id' => $notificationId] + $bindings
        );

        return (int) ($row['acted_count'] ?? 0) >= count($userIds);
    }

    /**
     * @param array<string, mixed> $notification
     * @param array<string, mixed> $metadataPatch
     */
    private function deactivateNotificationWithMetadata(array $notification, array $metadataPatch = []): void
    {
        $notificationId = trim((string) ($notification['id'] ?? ''));
        if ($notificationId === '' || !$this->tableExists('notifications')) {
            return;
        }

        $now = $this->database->nowUtc();
        $metadata = array_merge(
            $this->jsonDecodeAssoc($notification['metadata'] ?? []),
            $metadataPatch
        );

        $this->database->execute(
            'UPDATE notifications
             SET is_active = 0,
                 ends_at = COALESCE(ends_at, :ends_at),
                 metadata = :metadata,
                 updated_at = :updated_at
             WHERE id = :id',
            [
                ':id' => $notificationId,
                ':ends_at' => $now,
                ':metadata' => $this->jsonEncode($metadata),
                ':updated_at' => $now,
            ]
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function mapNotification(array $row): array
    {
        $metadata = $this->jsonDecodeAssoc($row['metadata'] ?? $row['notification_metadata'] ?? []);
        $targetRoles = $this->normalizeNotificationTargetRoles($row['target_roles'] ?? $row['targetRoles'] ?? []);
        return [
            'id' => (string) ($row['id'] ?? ''),
            'subject' => (string) ($row['subject'] ?? ''),
            'contentHtml' => (string) ($row['content_html'] ?? $row['contentHtml'] ?? ''),
            'targetRoles' => $targetRoles,
            'startsAt' => $this->toIso($row['starts_at'] ?? $row['startsAt'] ?? null),
            'endsAt' => $this->toIso($row['ends_at'] ?? $row['endsAt'] ?? null),
            'createdAt' => $this->toIso($row['created_at'] ?? $row['createdAt'] ?? null),
            'updatedAt' => $this->toIso($row['updated_at'] ?? $row['updatedAt'] ?? null),
            'createdBy' => $this->nullableString($row['created_by'] ?? $row['createdBy'] ?? null),
            'createdByName' => $this->nullableString($row['created_by_name'] ?? $row['createdByName'] ?? null),
            'isActive' => (int) ($row['is_active'] ?? $row['isActive'] ?? 1) === 1,
            'isSystemGenerated' => (int) ($row['is_system_generated'] ?? $row['isSystemGenerated'] ?? 0) === 1,
            'systemKey' => $this->nullableString($row['system_key'] ?? $row['systemKey'] ?? null),
            'isRead' => (int) ($row['is_read'] ?? $row['isRead'] ?? 0) === 1,
            'readAt' => $this->toIso($row['read_at'] ?? $row['readAt'] ?? null),
            'actionResult' => $this->nullableString($row['action_result'] ?? $row['actionResult'] ?? null),
            'actedAt' => $this->toIso($row['acted_at'] ?? $row['actedAt'] ?? null),
            'actionConfig' => $this->normalizeNotificationActionConfig($row['action_config'] ?? $row['actionConfig'] ?? [], $targetRoles),
            'metadata' => $metadata !== [] ? $metadata : null,
            'targetDeployments' => $this->normalizeNotificationTargetRoles($row['target_deployments'] ?? $row['targetDeployments'] ?? []),
            'deploymentScope' => trim((string) ($row['deployment_scope'] ?? $row['deploymentScope'] ?? 'all')),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function mapServiceSubscriptionItem(array $row): array
    {
        return [
            'id' => (string) ($row['id'] ?? ''),
            'name' => (string) ($row['name'] ?? ''),
            'description' => $this->nullableString($row['description'] ?? null),
            'amount' => array_key_exists('amount', $row) && $row['amount'] !== null ? (float) $row['amount'] : null,
            'isOptional' => (int) ($row['is_optional'] ?? 0) === 1,
            'isActive' => (int) ($row['is_active'] ?? 1) === 1,
            'displayOrder' => (int) ($row['display_order'] ?? 0),
            'systemKey' => $this->nullableString($row['system_key'] ?? null),
            'createdAt' => $this->toIso($row['created_at'] ?? null),
            'updatedAt' => $this->toIso($row['updated_at'] ?? null),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function mapServiceSubscriptionMethod(array $row): array
    {
        return [
            'id' => (string) ($row['id'] ?? ''),
            'name' => (string) ($row['name'] ?? ''),
            'description' => $this->nullableString($row['description'] ?? null),
            'isActive' => (int) ($row['is_active'] ?? 1) === 1,
            'displayOrder' => (int) ($row['display_order'] ?? 0),
            'createdAt' => $this->toIso($row['created_at'] ?? null),
            'updatedAt' => $this->toIso($row['updated_at'] ?? null),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function mapServiceSubscriptionPayment(array $row): array
    {
        return [
            'id' => (string) ($row['id'] ?? ''),
            'billingVersion' => (int) ($row['billing_version'] ?? 1),
            'localReference' => $this->nullableString($row['local_reference'] ?? null),
            'gatewayPaymentId' => $this->nullableString($row['gateway_payment_id'] ?? null),
            'gatewayName' => $this->nullableString($row['gateway_name'] ?? null),
            'billingInterval' => $this->nullableString($row['billing_interval'] ?? null),
            'invoiceUrl' => $this->nullableString($row['invoice_url'] ?? null),
            'amount' => (float) ($row['amount'] ?? 0),
            'baseAmount' => (float) ($row['base_amount'] ?? 0),
            'tipAmount' => (float) ($row['tip_amount'] ?? 0),
            'paymentMethodId' => $this->nullableString($row['payment_method_id'] ?? null),
            'paymentMethodName' => (string) ($row['payment_method_name'] ?? ''),
            'transactionId' => (string) ($row['transaction_id'] ?? ''),
            'submittedBy' => (string) ($row['submitted_by'] ?? ''),
            'submittedByName' => $this->nullableString($row['submitted_by_name'] ?? null),
            'status' => (string) ($row['status'] ?? 'processing'),
            'submittedAt' => $this->toIso($row['submitted_at'] ?? null),
            'reactivateAt' => $this->toIso($row['reactivate_at'] ?? null),
            'processedAt' => $this->toIso($row['processed_at'] ?? null),
            'createdAt' => $this->toIso($row['created_at'] ?? null),
            'updatedAt' => $this->toIso($row['updated_at'] ?? null),
        ];
    }

    /**
     * @param array<int, string> $targetRoles
     * @param array<string, mixed> $actionConfig
     * @param array<string, mixed> $metadata
     */
    private function upsertSystemNotification(
        string $systemKey,
        string $subject,
        string $contentHtml,
        array $targetRoles,
        array $actionConfig = [],
        array $metadata = [],
        bool $isActive = true,
        ?string $startsAt = null,
        ?string $endsAt = null
    ): void {
        if (
            !$this->tableExists('notifications')
            || !$this->columnExists('notifications', 'system_key')
            || !$this->columnExists('notifications', 'action_config')
        ) {
            return;
        }

        $notificationId = trim($systemKey);
        if ($notificationId === '') {
            return;
        }

        $now = $this->database->nowUtc();
        $this->database->execute(
            'INSERT INTO notifications (
                id, system_key, subject, content_html, target_roles, starts_at, ends_at,
                action_config, metadata, created_by, is_active, is_system_generated, created_at, updated_at
             ) VALUES (
                :id, :system_key, :subject, :content_html, :target_roles, :starts_at, :ends_at,
                :action_config, :metadata, NULL, :is_active, 1, :created_at, :updated_at
             )
             ON DUPLICATE KEY UPDATE
                subject = VALUES(subject),
                content_html = VALUES(content_html),
                target_roles = VALUES(target_roles),
                starts_at = VALUES(starts_at),
                ends_at = VALUES(ends_at),
                action_config = VALUES(action_config),
                metadata = VALUES(metadata),
                is_active = VALUES(is_active),
                updated_at = VALUES(updated_at)',
            [
                ':id' => $notificationId,
                ':system_key' => $systemKey,
                ':subject' => $subject,
                ':content_html' => $contentHtml,
                ':target_roles' => $this->jsonEncode($targetRoles),
                ':starts_at' => $startsAt,
                ':ends_at' => $endsAt,
                ':action_config' => $this->jsonEncode($actionConfig),
                ':metadata' => $this->jsonEncode($metadata),
                ':is_active' => $isActive ? 1 : 0,
                ':created_at' => $now,
                ':updated_at' => $now,
            ]
        );
    }

    /**
     * @param array<int, string> $exceptKeys
     */
    private function deactivateSystemNotificationsByPrefix(string $prefix, array $exceptKeys = []): void
    {
        if (
            !$this->tableExists('notifications')
            || !$this->columnExists('notifications', 'system_key')
        ) {
            return;
        }

        $bindings = [
            ':updated_at' => $this->database->nowUtc(),
            ':ends_at' => $this->database->nowUtc(),
            ':prefix' => $prefix,
        ];
        $sql = 'UPDATE notifications
                SET is_active = 0,
                    ends_at = COALESCE(ends_at, :ends_at),
                    updated_at = :updated_at
                WHERE system_key LIKE :prefix';

        if ($exceptKeys !== []) {
            [$placeholders, $inBindings] = $this->inClause($exceptKeys, 'notification_key');
            $sql .= ' AND system_key NOT IN (' . implode(', ', $placeholders) . ')';
            $bindings += $inBindings;
        }

        $this->database->execute($sql, $bindings);
    }

    /**
     * @return array<string, mixed>
     */
    private function buildServiceSubscriptionOverview(array $user): array
    {
        $this->expireStalePipraPaySubscriptionPayments();
        $state = $this->serviceLifecycle()->getState();
        $centralPlan = $this->centralTenantPlan();
        $settingsRow = $this->tableExists('service_subscription_settings')
            ? $this->database->fetchOne('SELECT * FROM service_subscription_settings LIMIT 1')
            : null;

        $items = $this->tableExists('service_subscription_items')
            ? array_map(fn(array $row): array => $this->mapServiceSubscriptionItem($row), $this->database->fetchAll(
                'SELECT * FROM service_subscription_items ORDER BY is_active DESC, display_order ASC, created_at ASC'
            ))
            : [];

        $methods = $this->tableExists('service_subscription_methods')
            ? array_map(fn(array $row): array => $this->mapServiceSubscriptionMethod($row), $this->database->fetchAll(
                'SELECT * FROM service_subscription_methods ORDER BY is_active DESC, display_order ASC, created_at ASC'
            ))
            : [];

        $payments = [];
        if ($this->tableExists('service_subscription_payments')) {
            $paymentRows = $this->database->fetchAll(
                "SELECT p.*, submitter.name AS submitted_by_name
                 FROM service_subscription_payments p
                 LEFT JOIN users submitter ON submitter.id = p.submitted_by
                 ORDER BY p.submitted_at DESC, p.created_at DESC
                 LIMIT 100"
            );
            $payments = array_map(fn(array $row): array => $this->mapServiceSubscriptionPayment($row), $paymentRows);
        }

        $billingVersion = max(1, (int) ($settingsRow['billing_version'] ?? $state['billingVersion'] ?? 1));
        $capabilityRow = $this->capabilityRow();
        $pricingMetadata = $centralPlan !== null
            ? ['monthly' => $centralPlan['monthly_price'], 'yearly' => $centralPlan['yearly_price']]
            : [];
        $monthlyAmount = max(0.0, (float) ($pricingMetadata['monthly'] ?? $settingsRow['total_amount'] ?? 0));
        $yearlyAmount = max(0.0, (float) ($pricingMetadata['yearly'] ?? ($monthlyAmount > 0 ? $monthlyAmount * 12 : 0)));
        $subscriptionStatus = $centralPlan['subscription_status'] ?? $settingsRow['subscription_status'] ?? null;
        $periodEnd = $centralPlan !== null
            ? (($centralPlan['subscription_status'] ?? '') === 'trial' ? $centralPlan['trial_ends_at'] : $centralPlan['ends_at'])
            : $this->toIso($settingsRow['current_period_end'] ?? null);
        $displayState = (string) ($state['state'] ?? 'unconfigured');
        $writeBlocked = (bool) ($state['writeBlocked'] ?? false);
        if ($centralPlan !== null) {
            $displayState = match (strtolower((string) $subscriptionStatus)) {
                'trial' => 'trial',
                'active' => 'active',
                'past_due' => 'warning',
                'suspended', 'cancelled', 'canceled', 'expired' => 'expired',
                default => 'unconfigured',
            };
            if ($periodEnd !== null && strtotime((string) $periodEnd) !== false && strtotime((string) $periodEnd) <= time()) {
                $displayState = 'expired';
            }
            $writeBlocked = $displayState === 'expired';
        }
        $currentPayment = null;
        $terminalPayment = null;
        $processingPayment = null;
        foreach ($payments as $payment) {
            if ((int) ($payment['billingVersion'] ?? 0) !== $billingVersion) {
                continue;
            }

            $status = strtolower(trim((string) ($payment['status'] ?? 'processing')));
            if (in_array($status, ['approved', 'failed', 'canceled', 'cancelled'], true)) {
                $terminalPayment = $payment;
                break;
            }

            if ($processingPayment === null && $status === 'processing') {
                $processingPayment = $payment;
            }
        }

        $currentPayment = $terminalPayment ?? $processingPayment;

        return [
            'state' => $displayState,
            'writeBlocked' => $writeBlocked,
            'canManageConfig' => $centralPlan === null && trim((string) ($user['role'] ?? '')) === 'Developer',
            'planName' => $centralPlan['plan_name'] ?? $this->nullableString($settingsRow['plan_name'] ?? null),
            'billingInterval' => $centralPlan['billing_cycle'] ?? $this->nullableString($settingsRow['billing_interval'] ?? null),
            'subscriptionStatus' => $subscriptionStatus !== null ? (string) $subscriptionStatus : null,
            'currentPeriodEnd' => $periodEnd,
            'dueAt' => $periodEnd ?? $this->toIso($settingsRow['due_at'] ?? $state['dueAt'] ?? null),
            'resetDayOfMonth' => $this->resolveServiceSubscriptionResetDayOfMonth($settingsRow, $state),
            'warningDays' => max(1, (int) ($settingsRow['warning_days'] ?? $state['warningDays'] ?? 7)),
            'billingVersion' => $billingVersion,
            'totalAmount' => $monthlyAmount,
            'yearlyAmount' => $yearlyAmount,
            'pricingMetadata' => $pricingMetadata,
            'minimumPaymentAmount' => $monthlyAmount,
            'nagadNumber' => $this->nullableString($settingsRow['nagad_number'] ?? null),
            'items' => $items,
            'methods' => $methods,
            'currentPayment' => $currentPayment,
            'payments' => $payments,
        ];
    }

    /**
     * @param array<string, mixed> $overview
     */
    private function syncServiceSubscriptionNotifications(array $overview): void
    {
        $prefix = 'service-subscription-%';
        $activeKey = null;
        $state = trim((string) ($overview['state'] ?? ''));
        $dueLabel = $this->formatLocalDateTimeLabel((string) ($overview['dueAt'] ?? ''));
        $linkUrl = '/subscriptions';
        $actionConfig = [
            'kind' => 'link',
            'linkLabel' => 'Open subscriptions',
            'linkUrl' => $linkUrl,
        ];

        if ($state === 'renewing') {
            $activeKey = 'service-subscription-renewing-v' . (int) ($overview['billingVersion'] ?? 1);
        } elseif ($state === 'expired') {
            $activeKey = 'service-subscription-expired-v' . (int) ($overview['billingVersion'] ?? 1);
        } elseif ($state === 'warning') {
            $activeKey = 'service-subscription-warning-v' . (int) ($overview['billingVersion'] ?? 1);
        }

        if (
            $this->tableExists('notifications')
            && $this->columnExists('notifications', 'system_key')
        ) {
            $activeRows = $this->database->fetchAll(
                'SELECT system_key
                 FROM notifications
                 WHERE system_key LIKE :prefix
                   AND is_active = 1',
                [':prefix' => $prefix]
            );
            $activeKeys = array_values(array_unique(array_filter(array_map(
                static fn(array $row): string => trim((string) ($row['system_key'] ?? '')),
                $activeRows
            ))));
            sort($activeKeys);
            $desiredKeys = $activeKey !== null ? [$activeKey] : [];
            sort($desiredKeys);

            if ($activeKeys === $desiredKeys) {
                return;
            }
        }

        if ($state === 'renewing') {
            $this->upsertSystemNotification(
                $activeKey,
                'Service renewal is processing',
                '<p>A renewal payment is being processed. The subscription will be available again within 10 minutes.</p><p><a href="' . htmlspecialchars($linkUrl, ENT_QUOTES, 'UTF-8') . '">Click Here</a> to view the subscription status.</p>',
                ['Admin', 'Developer'],
                $actionConfig,
                [
                    'state' => 'renewing',
                    'billingVersion' => (int) ($overview['billingVersion'] ?? 1),
                ],
                true,
                $this->database->nowUtc(),
                null
            );
        } elseif ($state === 'expired') {
            $this->upsertSystemNotification(
                $activeKey,
                'Backend services have expired',
                '<p>Your subscription has expired. Please renew it from <strong>Subscriptions</strong>.</p><p>' . ($dueLabel !== '' ? 'Due date: <strong>' . htmlspecialchars($dueLabel, ENT_QUOTES, 'UTF-8') . '</strong>.</p><p>' : '') . '<a href="' . htmlspecialchars($linkUrl, ENT_QUOTES, 'UTF-8') . '">Click Here</a> to renew them.</p>',
                ['Admin', 'Developer'],
                $actionConfig,
                [
                    'state' => 'expired',
                    'billingVersion' => (int) ($overview['billingVersion'] ?? 1),
                ],
                true,
                $this->database->nowUtc(),
                null
            );
        } elseif ($state === 'warning') {
            $this->upsertSystemNotification(
                $activeKey,
                'Backend services will expire soon',
                '<p>Your subscription will expire soon. Please make the renewal payment before <strong>' . htmlspecialchars($dueLabel, ENT_QUOTES, 'UTF-8') . '</strong>.</p><p><a href="' . htmlspecialchars($linkUrl, ENT_QUOTES, 'UTF-8') . '">Click Here</a> to open the subscription page.</p>',
                ['Admin', 'Developer'],
                $actionConfig,
                [
                    'state' => 'warning',
                    'billingVersion' => (int) ($overview['billingVersion'] ?? 1),
                ],
                true,
                $this->database->nowUtc(),
                null
            );
        }

        $this->deactivateSystemNotificationsByPrefix($prefix, $activeKey !== null ? [$activeKey] : []);
    }

    /**
     * Webhook endpoint: receives notifications pushed from the central server.
     * No authentication required - signature verification is used instead.
     */
    private function broadcastNotificationEvent(array $notification): void
    {
        $broadcastDir = $this->notificationBroadcastDirectory();
        if (!is_dir($broadcastDir)) {
            @mkdir($broadcastDir, 0700, true);
        }

        // Use microtime for unique filenames to avoid overwrites
        $microtime = microtime(true);
        $filename = $broadcastDir . '/evt_' . str_replace('.', '_', sprintf('%.6f', $microtime)) . '_' . bin2hex(random_bytes(4)) . '.json';

        $payload = json_encode([
            'event' => 'notification.created',
            'notification' => $notification,
            'timestamp' => $microtime,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        @file_put_contents($filename, $payload);

        // Clean up old broadcast files (older than 60 seconds)
        $cutoff = $microtime - 60;
        $files = glob($broadcastDir . '/evt_*.json');
        if (is_array($files)) {
            foreach ($files as $f) {
                if (filemtime($f) < $cutoff) {
                    @unlink($f);
                }
            }
        }
    }

    /**
     * SSE endpoint: streams real-time notification events to the frontend.
     */
    public function streamNotifications(array $params = []): void
    {
        // For SSE, we need to authenticate via query param since EventSource doesn't support headers
        $token = trim((string) ($_GET['token'] ?? $params['token'] ?? ''));
        if ($token !== '') {
            // Validate token and get user
            $user = $this->auth->userFromToken($token);
            if ($user === null) {
                http_response_code(401);
                echo "event: error\ndata: {\"error\": \"Invalid token\"}\n\n";
                flush();
                return;
            }
        } else {
            $user = $this->currentUser();
        }

        // Set SSE headers
        header('Content-Type: text/event-stream');
        header('Cache-Control: no-cache');
        header('Connection: keep-alive');
        header('X-Accel-Buffering: no');

        $broadcastDir = $this->notificationBroadcastDirectory();
        $lastEventTime = 0.0;
        $heartbeatInterval = 30; // seconds
        $lastHeartbeat = time();

        // Disable output buffering
        while (ob_get_level() > 0) {
            ob_end_flush();
        }

        echo "event: connected\ndata: " . json_encode(['userId' => (string) ($user['id'] ?? ''), 'role' => (string) ($user['role'] ?? '')]) . "\n\n";
        flush();

        while (true) {
            // Check for broadcast files in the directory
            if (is_dir($broadcastDir)) {
                $files = glob($broadcastDir . '/evt_*.json');
                if (is_array($files)) {
                    // Sort by filename which encodes microtime
                    sort($files);
                    foreach ($files as $file) {
                        $content = @file_get_contents($file);
                        if ($content === false) {
                            continue;
                        }
                        $data = json_decode($content, true);
                        if (!is_array($data)) {
                            continue;
                        }
                        $ts = (float) ($data['timestamp'] ?? 0);
                        if ($ts <= $lastEventTime) {
                            continue;
                        }
                        $lastEventTime = $ts;

                        // Check if this notification targets the user's role
                        $notification = $data['notification'] ?? [];
                        $targetRoles = $notification['targetRoles'] ?? [];
                        $userRole = (string) ($user['role'] ?? '');

                        if (empty($targetRoles) || in_array($userRole, $targetRoles, true)) {
                            echo "event: notification\ndata: " . json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n\n";
                            flush();
                        }
                    }
                }
            }

            // Send heartbeat
            if (time() - $lastHeartbeat >= $heartbeatInterval) {
                echo ": heartbeat\n\n";
                flush();
                $lastHeartbeat = time();
            }

            // Check if client disconnected
            if (connection_aborted()) {
                break;
            }

            usleep(200000); // 200ms polling (reduced from 500ms)
        }
    }

    public function fetchMyNotifications(array $params = []): array
    {
        $user = $this->currentUser();
        $hasNotificationsTable = $this->tableExists('notifications');
        if (!$hasNotificationsTable) {
            return [
                'items' => [],
                'unreadCount' => 0,
            ];
        }

        $hasReceiptsTable = $this->tableExists('notification_receipts');

        if ($this->hasAdminAccess((string) ($user['role'] ?? ''))) {
            $this->syncServiceSubscriptionNotifications($this->buildServiceSubscriptionOverview($user));
        }

        $now = $this->database->nowUtc();
        $baseBindings = [
            ':role_needle' => '%"' . trim((string) ($user['role'] ?? '')) . '"%',
            ':starts_now' => $now,
            ':ends_now' => $now,
            ':account_created_at' => (string) ($user['created_at'] ?? ''),
        ];
        $queryBindings = $baseBindings;
        if ($hasReceiptsTable) {
            $queryBindings[':user_id'] = (string) ($user['id'] ?? '');
        }

        try {
            $rows = $this->database->fetchAll(
                $hasReceiptsTable
                ? "SELECT
                        n.*,
                        creator.name AS created_by_name,
                        nr.is_read,
                        nr.read_at,
                        nr.action_result,
                        nr.acted_at
                     FROM notifications n
                     LEFT JOIN users creator
                       ON creator.id = n.created_by
                     LEFT JOIN notification_receipts nr
                       ON nr.notification_id = n.id
                      AND nr.user_id = :user_id
                     WHERE n.target_roles LIKE :role_needle
                       AND (n.starts_at IS NULL OR n.starts_at <= :starts_now)
                       AND (n.ends_at IS NULL OR n.ends_at >= :ends_now)
                       AND n.is_active = 1
                       AND n.created_at > :account_created_at
                       AND nr.notification_id IS NULL
                     ORDER BY COALESCE(n.starts_at, n.created_at) DESC, n.created_at DESC"
                : "SELECT
                        n.*,
                        creator.name AS created_by_name,
                        0 AS is_read,
                        NULL AS read_at,
                        NULL AS action_result,
                        NULL AS acted_at
                     FROM notifications n
                     LEFT JOIN users creator
                       ON creator.id = n.created_by
                     WHERE n.target_roles LIKE :role_needle
                       AND (n.starts_at IS NULL OR n.starts_at <= :starts_now)
                       AND (n.ends_at IS NULL OR n.ends_at >= :ends_now)
                       AND n.is_active = 1
                       AND n.created_at > :account_created_at
                     ORDER BY COALESCE(n.starts_at, n.created_at) DESC, n.created_at DESC",
                $queryBindings
            );
        } catch (\Throwable $e) {
            $rows = [];
        }

        $items = array_map(fn(array $row): array => $this->mapNotification($row), $rows);
        $indexedItems = [];
        foreach ($items as $item) {
            $indexedItems[(string) ($item['id'] ?? '')] = $item;
        }

        try {
            $centralNotifications = $this->fetchCentralNotifications([
                'targetRoles' => [trim((string) ($user['role'] ?? ''))],
                'userId' => (string) ($user['id'] ?? ''),
            ]);
            foreach ($centralNotifications as $notification) {
                if (!is_array($notification)) {
                    continue;
                }
                $notificationId = trim((string) ($notification['id'] ?? ''));
                if ($notificationId === '') {
                    continue;
                }
                $isRead = (bool) ($notification['isRead'] ?? false);
                if (array_key_exists($notificationId, $indexedItems)) {
                    if ($isRead) {
                        unset($indexedItems[$notificationId]);
                        continue;
                    }
                    $indexedItems[$notificationId] = $this->mapCentralNotification($notification);
                    continue;
                }

                if ($isRead) {
                    continue;
                }

                $indexedItems[$notificationId] = $this->mapCentralNotification($notification);
            }
        } catch (Throwable $error) {
            error_log('[Notifications] Central notification fetch failed: ' . $error->getMessage());
        }

        $items = array_values($indexedItems);
        usort($items, static fn(array $a, array $b): int => strcmp((string) ($b['updatedAt'] ?? ''), (string) ($a['updatedAt'] ?? '')));

        $unreadCount = count(array_filter(
            $items,
            static fn(array $item): bool => !((bool) ($item['isRead'] ?? false)) && ((bool) ($item['isActive'] ?? true))
        ));

        return [
            'items' => array_slice($items, 0, 200),
            'unreadCount' => $unreadCount,
        ];
    }

    public function fetchMyNotificationsPaginated(array $params = []): array
    {
        $user = $this->currentUser();
        $hasNotificationsTable = $this->tableExists('notifications');
        if (!$hasNotificationsTable) {
            return [
                'items' => [],
                'total' => 0,
                'page' => 1,
                'pageSize' => 10,
                'totalPages' => 0,
            ];
        }

        $page = max(1, (int) ($params['page'] ?? 1));
        $pageSize = max(1, min(100, (int) ($params['pageSize'] ?? 10)));
        $offset = ($page - 1) * $pageSize;

        $hasReceiptsTable = $this->tableExists('notification_receipts');

        if ($this->hasAdminAccess((string) ($user['role'] ?? ''))) {
            $this->syncServiceSubscriptionNotifications($this->buildServiceSubscriptionOverview($user));
        }

        $now = $this->database->nowUtc();
        $baseBindings = [
            ':role_needle' => '%"' . trim((string) ($user['role'] ?? '')) . '"%',
            ':starts_now' => $now,
            ':ends_now' => $now,
            ':account_created_at' => (string) ($user['created_at'] ?? ''),
        ];
        $queryBindings = $baseBindings;
        if ($hasReceiptsTable) {
            $queryBindings[':user_id'] = (string) ($user['id'] ?? '');
        }

        $centralNotifications = [];
        try {
            $centralNotifications = $this->fetchCentralNotifications([
                'targetRoles' => [trim((string) ($user['role'] ?? ''))],
                'userId' => (string) ($user['id'] ?? ''),
            ]);
        } catch (Throwable $error) {
            error_log('[Notifications] Central notification feed failed: ' . $error->getMessage());
        }

        $notificationWhere = 'WHERE n.target_roles LIKE :role_needle
            AND (n.starts_at IS NULL OR n.starts_at <= :starts_now)
            AND (n.ends_at IS NULL OR n.ends_at >= :ends_now)
            AND n.created_at > :account_created_at
            AND n.is_active = 1';
        $localRows = $this->database->fetchAll(
            $hasReceiptsTable
            ? "SELECT
                    n.*,
                    creator.name AS created_by_name,
                    IFNULL(nr.is_read, 0) AS is_read,
                    nr.read_at,
                    nr.action_result,
                    nr.acted_at
                 FROM notifications n
                 LEFT JOIN users creator ON creator.id = n.created_by
                 LEFT JOIN notification_receipts nr ON nr.notification_id = n.id AND nr.user_id = :user_id
                 {$notificationWhere}
                 ORDER BY COALESCE(n.updated_at, n.starts_at, n.created_at) DESC, n.id DESC
                 LIMIT 1000"
            : "SELECT
                    n.*,
                    creator.name AS created_by_name,
                    0 AS is_read,
                    NULL AS read_at,
                    NULL AS action_result,
                    NULL AS acted_at
                 FROM notifications n
                 LEFT JOIN users creator ON creator.id = n.created_by
                 {$notificationWhere}
                 ORDER BY COALESCE(n.updated_at, n.starts_at, n.created_at) DESC, n.id DESC
                 LIMIT 1000",
            $queryBindings
        );
        $indexed = [];
        foreach ($localRows as $row) {
            $item = $this->mapNotification($row);
            $indexed[(string) $item['id']] = $item;
        }
        foreach ($centralNotifications as $row) {
            $item = $this->mapCentralNotification($row);
            $indexed[(string) $item['id']] = $item;
        }
        $items = array_values($indexed);
        usort($items, static fn(array $left, array $right): int => strcmp((string) ($right['updatedAt'] ?? $right['createdAt'] ?? ''), (string) ($left['updatedAt'] ?? $left['createdAt'] ?? '')));
        $total = count($items);
        $items = array_slice($items, $offset, $pageSize);
        $totalPages = max(1, (int) ceil($total / $pageSize));

        return [
            'items' => $items,
            'total' => $total,
            'page' => $page,
            'pageSize' => $pageSize,
            'totalPages' => $totalPages,
        ];
    }

    public function fetchAllNotifications(array $params = []): array
    {
        $this->requireDeveloperUser();
        $createdAfter = (string) ($this->currentUser()['created_at'] ?? '');
        if (!$this->tableExists('notifications')) {
            return [];
        }

        $items = [];
        try {
            $rows = $this->database->fetchAll(
                "SELECT n.*, creator.name AS created_by_name
                 FROM notifications n
                 LEFT JOIN users creator ON creator.id = n.created_by
                 WHERE n.created_at > :account_created_at
                 ORDER BY n.created_at DESC
                 LIMIT 500",
                [':account_created_at' => $createdAfter]
            );
            $items = array_map(fn(array $row): array => $this->mapNotification($row), $rows);
        } catch (\Throwable $e) {
            // Ignore local fetch failures and continue with remote results only.
        }

        try {
            foreach ($this->fetchCentralNotifications([
                'userId' => (string) ($this->currentUser()['id'] ?? ''),
                'includeAll' => true,
            ]) as $row) $items[] = $this->mapCentralNotification($row);
        } catch (Throwable $error) {
            error_log('[Notifications] Central notification history failed: ' . $error->getMessage());
        }

        $unique = [];
        foreach ($items as $item) $unique[(string) ($item['id'] ?? '')] = $item;
        $items = array_values($unique);

        usort($items, static fn(array $a, array $b): int => strcmp((string) ($b['updatedAt'] ?? ''), (string) ($a['updatedAt'] ?? '')));
        return array_slice($items, 0, 500);
    }

    public function fetchNotificationHistoryPage(array $params = []): array
    {
        $this->requireDeveloperUser();
        $createdAfter = (string) ($this->currentUser()['created_at'] ?? '');
        if (!$this->tableExists('notifications')) {
            return [
                'items' => [],
                'total' => 0,
                'page' => 1,
                'pageSize' => 12,
                'totalPages' => 0,
            ];
        }

        $page = max(1, (int) ($params['page'] ?? 1));
        $pageSize = max(1, min(100, (int) ($params['pageSize'] ?? 12)));
        $offset = ($page - 1) * $pageSize;

        $rows = $this->database->fetchAll(
            "SELECT n.*, creator.name AS created_by_name
             FROM notifications n
             LEFT JOIN users creator ON creator.id = n.created_by
             WHERE n.created_at > :account_created_at
             ORDER BY COALESCE(n.updated_at, n.created_at) DESC, n.id DESC
             LIMIT 1000",
            [':account_created_at' => $createdAfter]
        );
        $items = array_map(fn(array $row): array => $this->mapNotification($row), $rows);
        try {
            foreach ($this->fetchCentralNotifications([
                'userId' => (string) ($this->currentUser()['id'] ?? ''),
                'includeAll' => true,
            ]) as $row) $items[] = $this->mapCentralNotification($row);
        } catch (Throwable $error) {
            error_log('[Notifications] Central notification history failed: ' . $error->getMessage());
        }
        $unique = [];
        foreach ($items as $item) $unique[(string) ($item['id'] ?? '')] = $item;
        $items = array_values($unique);
        usort($items, static fn(array $left, array $right): int => strcmp((string) ($right['updatedAt'] ?? $right['createdAt'] ?? ''), (string) ($left['updatedAt'] ?? $left['createdAt'] ?? '')));
        $total = count($items);
        $items = array_slice($items, $offset, $pageSize);
        $totalPages = $total > 0 ? (int) ceil($total / $pageSize) : 0;

        return [
            'items' => $items,
            'total' => $total,
            'page' => $page,
            'pageSize' => $pageSize,
            'totalPages' => $totalPages,
        ];
    }

    public function fetchNotificationById(array $params): ?array
    {
        $this->requireDeveloperUser();
        if (!$this->tableExists('notifications')) {
            return null;
        }

        $notificationId = trim((string) ($params['id'] ?? ''));
        if ($notificationId === '') {
            throw new RuntimeException('Notification id is required.');
        }

        $currentUser = $this->currentUser();
        $row = $this->database->fetchOne(
            "SELECT n.*, creator.name AS created_by_name
             FROM notifications n
             LEFT JOIN users creator ON creator.id = n.created_by
             WHERE n.id = :id
               AND n.created_at > :account_created_at
             LIMIT 1",
            [':id' => $notificationId, ':account_created_at' => (string) ($currentUser['created_at'] ?? '')]
        );

        if ($row !== null) {
            $systemKey = trim((string) ($row['system_key'] ?? ''));
            if ($systemKey !== '' && strpos($systemKey, 'central:') === 0) {
                $centralNotification = $this->fetchCentralNotifications([
                    'id' => $notificationId,
                    'userId' => (string) ($currentUser['id'] ?? ''),
                ]);
                if (is_array($centralNotification) && count($centralNotification) === 1) {
                    return $this->buildCentralNotificationDetailPayload($centralNotification[0]);
                }
            }

            return $this->buildNotificationDetailPayload($row);
        }

        $centralNotification = $this->fetchCentralNotifications([
            'id' => $notificationId,
            'userId' => (string) ($currentUser['id'] ?? ''),
        ]);
        if (is_array($centralNotification) && count($centralNotification) === 1) {
            return $this->buildCentralNotificationDetailPayload($centralNotification[0]);
        }

        return null;
    }

    public function fetchDeployments(array $params = []): array
    {
        $this->requireDeveloperUser();
        if (!$this->isCentralTenantRequest()) return [];

        return (new PlatformDatabase($this->config))->fetchAll(
            'SELECT t.slug, t.name, d.hostname AS domain, p.plan_key AS planKey
             FROM tenants t
             LEFT JOIN tenant_domains d ON d.tenant_id = t.id AND d.is_primary = 1 AND d.status = \'active\'
             LEFT JOIN tenant_subscriptions s ON s.tenant_id = t.id
             LEFT JOIN subscription_plans p ON p.id = s.plan_id
             WHERE t.deleted_at IS NULL AND t.status = \'active\'
             ORDER BY t.name, t.slug'
        );
    }

    public function createNotification(array $params): array
    {
        $developer = $this->requireDeveloperUser();
        if (!$this->tableExists('notifications')) {
            throw new RuntimeException('Notifications table is missing. Run the latest migration first.');
        }

        $subject = trim((string) ($params['subject'] ?? ''));
        $contentHtml = trim((string) ($params['contentHtml'] ?? ''));
        $targetRoles = $this->normalizeNotificationTargetRoles($params['targetRoles'] ?? []);
        if ($subject === '') {
            throw new RuntimeException('Notification subject is required.');
        }
        if ($contentHtml === '') {
            throw new RuntimeException('Notification content is required.');
        }
        if ($targetRoles === []) {
            throw new RuntimeException('Select at least one target role.');
        }

        $startsAt = array_key_exists('startsAt', $params)
            ? $this->nullableString($params['startsAt'])
            : $this->database->nowUtc();
        $startsAt = $startsAt !== null ? $this->normalizeDateTimeInput($startsAt) : $this->database->nowUtc();
        $endsAt = array_key_exists('endsAt', $params) ? $this->nullableString($params['endsAt']) : null;
        $endsAt = $endsAt !== null ? $this->normalizeDateTimeInput($endsAt) : null;
        $actionConfig = $this->normalizeNotificationActionConfig($params['actionConfig'] ?? [], $targetRoles);
        $metadata = array_key_exists('metadata', $params)
            ? (is_array($params['metadata']) ? $params['metadata'] : (is_string($params['metadata']) ? json_decode((string) $params['metadata'], true) : []))
            : [];
        if (!is_array($metadata)) {
            $metadata = [];
        }

        $targetDeployments = $this->normalizeNotificationTargetRoles($params['targetDeployments'] ?? []);
        $deploymentScope = trim((string) ($params['deploymentScope'] ?? 'all'));
        if (!in_array($deploymentScope, ['all', 'include', 'exclude'], true)) {
            $deploymentScope = 'all';
        }

        $payload = [
            'subject' => $subject,
            'contentHtml' => $contentHtml,
            'targetRoles' => $targetRoles,
            'targetDeployments' => $targetDeployments,
            'deploymentScope' => $deploymentScope,
            'startsAt' => $startsAt,
            'endsAt' => $endsAt,
            'actionConfig' => $actionConfig,
            'metadata' => $metadata,
        ];

        $id = $this->uuid4();
        $now = $this->database->nowUtc();
        $this->database->execute(
            'INSERT INTO notifications (
                id, system_key, subject, content_html, target_roles, starts_at, ends_at,
                action_config, metadata, created_by, is_active, is_system_generated, created_at, updated_at
             ) VALUES (
                :id, NULL, :subject, :content_html, :target_roles, :starts_at, :ends_at,
                :action_config, :metadata, :created_by, 1, 0, :created_at, :updated_at
             )',
            [
                ':id' => $id,
                ':subject' => $subject,
                ':content_html' => $contentHtml,
                ':target_roles' => $this->jsonEncode($targetRoles),
                ':starts_at' => $startsAt,
                ':ends_at' => $endsAt,
                ':action_config' => $this->jsonEncode($actionConfig),
                ':metadata' => $this->jsonEncode($metadata),
                ':created_by' => (string) ($developer['id'] ?? ''),
                ':created_at' => $now,
                ':updated_at' => $now,
            ]
        );

        $row = $this->database->fetchOne(
            "SELECT n.*, creator.name AS created_by_name
             FROM notifications n
             LEFT JOIN users creator ON creator.id = n.created_by
             WHERE n.id = :id
             LIMIT 1",
            [':id' => $id]
        );

        return $row !== null ? $this->mapNotification($row) : throw new RuntimeException('Failed to create notification.');
    }

    public function markNotificationRead(array $params): array
    {
        $user = $this->currentUser();
        $requestedIds = [];
        $primaryId = trim((string) ($params['notificationId'] ?? ''));
        if ($primaryId !== '') {
            $requestedIds[] = $primaryId;
        }
        if (is_array($params['notificationIds'] ?? null)) {
            foreach ($params['notificationIds'] as $candidateId) {
                $trimmedId = trim((string) $candidateId);
                if ($trimmedId !== '' && !in_array($trimmedId, $requestedIds, true)) {
                    $requestedIds[] = $trimmedId;
                }
            }
        }

        if ($requestedIds === []) {
            return ['success' => true];
        }

        $roleNeedle = '%"' . trim((string) ($user['role'] ?? '')) . '"%';
        $localAllowedIds = [];
        $centralIds = [];
        $missingIds = $requestedIds;

        if ($this->tableExists('notifications')) {
            if (count($requestedIds) === 1) {
                $notification = $this->database->fetchOne(
                    'SELECT id, target_roles, system_key FROM notifications WHERE id = :id AND target_roles LIKE :role_needle LIMIT 1',
                    [
                        ':id' => $requestedIds[0],
                        ':role_needle' => $roleNeedle,
                    ]
                );
                if ($notification !== null) {
                    $systemKey = trim((string) ($notification['system_key'] ?? ''));
                    if (strpos($systemKey, 'central:') === 0) {
                        $centralIds[] = (string) ($notification['id'] ?? '');
                    } else {
                        $localAllowedIds[] = (string) ($notification['id'] ?? '');
                    }
                    $missingIds = [];
                }
            } else {
                [$placeholders, $bindings] = $this->inClause($requestedIds, 'notification_id');
                $rows = $this->database->fetchAll(
                    'SELECT id, system_key FROM notifications WHERE id IN (' . implode(', ', $placeholders) . ') AND target_roles LIKE :role_needle',
                    [':role_needle' => $roleNeedle] + $bindings
                );
                foreach ($rows as $row) {
                    $id = (string) ($row['id'] ?? '');
                    $systemKey = trim((string) ($row['system_key'] ?? ''));
                    if (strpos($systemKey, 'central:') === 0) {
                        $centralIds[] = $id;
                    } else {
                        $localAllowedIds[] = $id;
                    }
                }
                $missingIds = array_values(array_diff($requestedIds, array_merge($localAllowedIds, $centralIds)));
            }
        }

        foreach ($missingIds as $missingId) {
            try {
                $central = $this->fetchCentralNotifications([
                    'id' => $missingId,
                    'userId' => (string) ($user['id'] ?? ''),
                    'targetRoles' => [trim((string) ($user['role'] ?? ''))],
                ]);
                if ($central !== []) $centralIds[] = $missingId;
            } catch (Throwable) {
                // A tenant-local notification can still be marked read if central services are unavailable.
            }
        }
        $centralIds = array_values(array_unique($centralIds));
        foreach ($centralIds as $centralId) $this->saveCentralNotificationReceipt($centralId, $user);
        $localAllowedIds = array_values(array_unique($localAllowedIds));

        if ($localAllowedIds === [] || !$this->tableExists('notification_receipts')) {
            return ['success' => true];
        }

        $now = $this->database->nowUtc();
        $this->database->transaction(function () use ($localAllowedIds, $user, $now): void {
            foreach ($localAllowedIds as $notificationId) {
                $this->database->execute(
                    'INSERT INTO notification_receipts (
                        notification_id, user_id, is_read, read_at, action_result, acted_at, created_at, updated_at
                     ) VALUES (
                        :notification_id, :user_id, 1, :read_at, NULL, NULL, :created_at, :updated_at
                     )
                     ON DUPLICATE KEY UPDATE
                        is_read = 1,
                        read_at = COALESCE(notification_receipts.read_at, VALUES(read_at)),
                        updated_at = VALUES(updated_at)',
                    [
                        ':notification_id' => $notificationId,
                        ':user_id' => (string) ($user['id'] ?? ''),
                        ':read_at' => $now,
                        ':created_at' => $now,
                        ':updated_at' => $now,
                    ]
                );
            }
        });

        return ['success' => true];
    }

    public function respondToNotification(array $params): array
    {
        $user = $this->currentUser();
        $notificationId = trim((string) ($params['notificationId'] ?? ''));
        $decision = trim((string) ($params['decision'] ?? ''));
        if ($notificationId === '') {
            throw new RuntimeException('Notification id is required.');
        }
        if (!in_array($decision, ['accepted', 'declined'], true)) {
            throw new RuntimeException('A valid notification decision is required.');
        }

        $localNotification = null;
        $isCentralNotification = false;
        if ($this->tableExists('notifications')) {
            $localNotification = $this->database->fetchOne(
                'SELECT * FROM notifications WHERE id = :id AND target_roles LIKE :role_needle LIMIT 1 FOR UPDATE',
                [
                    ':id' => $notificationId,
                    ':role_needle' => '%"' . trim((string) ($user['role'] ?? '')) . '"%',
                ]
            );
        }

        $notification = $localNotification;
        if ($notification === null) {
            $centralRows = $this->fetchCentralNotifications([
                'id' => $notificationId,
                'userId' => (string) ($user['id'] ?? ''),
                'targetRoles' => [trim((string) ($user['role'] ?? ''))],
            ]);
            if ($centralRows !== []) {
                $notification = $this->mapCentralNotification($centralRows[0]);
                $isCentralNotification = true;
            }
        }

        if ($notification === null) {
            throw new RuntimeException('Notification not found.');
        }
        if (((int) ($notification['is_active'] ?? $notification['isActive'] ?? 1)) !== 1) {
            throw new RuntimeException('This notification is no longer active.');
        }

        $targetRoles = $this->normalizeNotificationTargetRoles($notification['target_roles'] ?? $notification['targetRoles'] ?? []);
        if (!in_array((string) ($user['role'] ?? ''), $targetRoles, true)) {
            throw new RuntimeException('This notification is not assigned to your role.');
        }
        $actionConfig = $this->normalizeNotificationActionConfig($notification['action_config'] ?? $notification['actionConfig'] ?? [], $targetRoles);
        $kind = (string) ($actionConfig['kind'] ?? 'none');
        if (!in_array($kind, ['decision', 'link_and_decision'], true)) {
            throw new RuntimeException('This notification does not support decisions.');
        }

        if ($isCentralNotification) {
            $this->saveCentralNotificationReceipt($notificationId, $user, $decision);
            if ((string) ($actionConfig['decisionScope'] ?? 'all_users') === 'single_user') {
                $platform = new PlatformDatabase($this->config);
                $metadata = $notification['metadata'] ?? [];
                if (!is_array($metadata)) $metadata = [];
                $metadata = array_merge($metadata, [
                    'decisionScope' => 'single_user',
                    'resolvedDecision' => $decision,
                    'resolvedAt' => $this->toIso(gmdate('Y-m-d H:i:s')),
                    'resolvedByName' => trim((string) ($user['name'] ?? '')),
                ]);
                $platform->execute(
                    'UPDATE legacy_notifications SET is_active = 0, metadata = :metadata, updated_at = UTC_TIMESTAMP() WHERE id = :id',
                    [':id' => $notificationId, ':metadata' => $this->jsonEncode($metadata)]
                );
            }
            return ['success' => true];
        }

        if (!$this->tableExists('notification_receipts')) {
            throw new RuntimeException('Notifications migration is missing. Run the latest migration first.');
        }

        return $this->database->transaction(function () use ($user, $notificationId, $decision, $notification, $actionConfig): array {
            if ((string) ($actionConfig['decisionMode'] ?? 'record_only') === 'transaction_approval') {
                $decisionContext = is_array($actionConfig['decisionContext'] ?? null) ? $actionConfig['decisionContext'] : [];
                $transactionId = trim((string) ($decisionContext['transactionId'] ?? ''));
                if ($transactionId === '') {
                    throw new RuntimeException('Transaction approval context is missing.');
                }

                $this->serviceLifecycle()->assertActionAllowed('reviewTransactionApproval');
                $operations = new OperationsApi($this->database, $this->auth, $this->config);
                $operations->reviewTransactionApproval([
                    'transactionId' => $transactionId,
                    'decision' => $decision === 'accepted' ? 'approve' : 'decline',
                ]);
            }

            $now = $this->database->nowUtc();
            $this->database->execute(
                'INSERT INTO notification_receipts (
                    notification_id, user_id, is_read, read_at, action_result, acted_at, created_at, updated_at
                 ) VALUES (
                    :notification_id, :user_id, 1, :read_at, :action_result, :acted_at, :created_at, :updated_at
                 )
                 ON DUPLICATE KEY UPDATE
                    is_read = 1,
                    read_at = COALESCE(notification_receipts.read_at, VALUES(read_at)),
                    action_result = VALUES(action_result),
                    acted_at = VALUES(acted_at),
                    updated_at = VALUES(updated_at)',
                [
                    ':notification_id' => $notificationId,
                    ':user_id' => (string) ($user['id'] ?? ''),
                    ':read_at' => $now,
                    ':action_result' => $decision,
                    ':acted_at' => $now,
                    ':created_at' => $now,
                    ':updated_at' => $now,
                ]
            );

            if ((string) ($actionConfig['decisionMode'] ?? 'record_only') === 'transaction_approval') {
                return ['success' => true];
            }

            $decisionScope = (string) ($actionConfig['decisionScope'] ?? 'all_users');
            if ($decisionScope === 'single_user') {
                $this->deactivateNotificationWithMetadata($notification, [
                    'decisionScope' => 'single_user',
                    'resolvedDecision' => $decision,
                    'resolvedAt' => $this->toIso($now),
                    'resolvedByUserId' => (string) ($user['id'] ?? ''),
                    'resolvedByName' => $this->nullableString($user['name'] ?? null),
                ]);
                return ['success' => true];
            }

            $targetViewerIds = array_values(array_filter(array_map(
                static fn(array $row): string => trim((string) ($row['user_id'] ?? '')),
                $this->fetchNotificationTargetViewerRows($notification)
            )));
            if ($this->haveAllNotificationTargetUsersActed($notificationId, $targetViewerIds)) {
                $this->deactivateNotificationWithMetadata($notification, [
                    'decisionScope' => 'all_users',
                    'allUsersActedAt' => $this->toIso($now),
                ]);
            }

            return ['success' => true];
        });
    }

    public function fetchServiceSubscriptionOverview(array $params = []): array
    {
        $user = $this->currentUser();
        return $this->buildServiceSubscriptionOverview($user);
    }

    public function fetchDeveloperTenantSubscriptions(array $params = []): array
    {
        $this->requireDeveloperUser();
        if (!$this->isCentralTenantRequest()) {
            throw new RuntimeException('Tenant subscription management is available from a centrally managed tenant.');
        }
        $platform = new PlatformDatabase($this->config);
        $this->ensureCentralTenantPriceOverrideColumns($platform);
        $slug = strtolower(trim((string) ($params['slug'] ?? '')));
        $where = 'WHERE t.deleted_at IS NULL';
        $bindings = [];
        if ($slug !== '') {
            if (!preg_match('/^[a-z0-9][a-z0-9-]{0,98}$/', $slug)) throw new RuntimeException('A valid tenant slug is required.');
            $where .= ' AND t.slug = :slug';
            $bindings[':slug'] = $slug;
        }
        $rows = $platform->fetchAll(
            'SELECT t.slug, t.name AS tenant_name, t.status AS tenant_status, d.hostname,
                    s.status AS subscription_status, s.billing_cycle, s.trial_ends_at, s.ends_at,
                    s.feature_overrides_json, s.monthly_price_override, s.yearly_price_override,
                    p.id AS plan_id, p.plan_key, p.name AS plan_name,
                    COALESCE(s.monthly_price_override, p.monthly_price) AS monthly_price,
                    COALESCE(s.yearly_price_override, p.yearly_price) AS yearly_price,
                    p.monthly_price AS plan_monthly_price, p.yearly_price AS plan_yearly_price, p.features_json
             FROM tenants t
             LEFT JOIN tenant_domains d ON d.tenant_id = t.id AND d.is_primary = 1
             LEFT JOIN tenant_subscriptions s ON s.tenant_id = t.id
             LEFT JOIN subscription_plans p ON p.id = s.plan_id
             ' . $where . '
             ORDER BY t.name ASC',
            $bindings
        );
        $tenants = [];
        foreach ($rows as $row) {
            $planFeatures = json_decode((string) ($row['features_json'] ?? ''), true);
            if (!is_array($planFeatures)) $planFeatures = [];
            if (isset($planFeatures['capabilities']) && is_array($planFeatures['capabilities'])) {
                $planFeatures = array_merge($planFeatures['capabilities'], ['subCapabilities' => $planFeatures['subCapabilities'] ?? []]);
            } elseif (array_is_list($planFeatures)) {
                $planFeatures = array_fill_keys(array_map('strval', $planFeatures), true);
            }
            $overrides = json_decode((string) ($row['feature_overrides_json'] ?? ''), true);
            if (!is_array($overrides)) $overrides = null;
            $planFeatures = $this->foldLegacyCapabilityFeatures($planFeatures);
            if ($overrides !== null) $overrides = $this->foldLegacyCapabilityFeatures($overrides);
            $effectiveFeatures = $overrides !== null ? array_replace_recursive($planFeatures, $overrides) : $planFeatures;
            $effectiveFeatures = FeatureAccess::enforceCapabilityRequirements($effectiveFeatures);
            $tenants[] = [
                'slug' => (string) $row['slug'],
                'name' => (string) $row['tenant_name'],
                'domain' => (string) ($row['hostname'] ?? ''),
                'tenantStatus' => (string) $row['tenant_status'],
                'subscriptionStatus' => (string) ($row['subscription_status'] ?? 'unconfigured'),
                'billingCycle' => (string) ($row['billing_cycle'] ?? 'monthly'),
                'trialEndsAt' => $this->toIso($row['trial_ends_at'] ?? null),
                'endsAt' => $this->toIso($row['ends_at'] ?? null),
                'planId' => (string) ($row['plan_id'] ?? ''),
                'planKey' => (string) ($row['plan_key'] ?? ''),
                'planName' => (string) ($row['plan_name'] ?? ''),
                'monthlyPrice' => (float) ($row['monthly_price'] ?? 0),
                'yearlyPrice' => (float) ($row['yearly_price'] ?? 0),
                'monthlyPriceOverride' => $row['monthly_price_override'] !== null ? (float) $row['monthly_price_override'] : null,
                'yearlyPriceOverride' => $row['yearly_price_override'] !== null ? (float) $row['yearly_price_override'] : null,
                'planMonthlyPrice' => (float) ($row['plan_monthly_price'] ?? 0),
                'planYearlyPrice' => (float) ($row['plan_yearly_price'] ?? 0),
                'planFeatures' => $planFeatures,
                'featureOverrides' => $overrides,
                'effectiveFeatures' => $effectiveFeatures,
            ];
        }
        return ['tenants' => $tenants];
    }

    public function saveDeveloperTenantSubscriptionOverrides(array $params): array
    {
        $this->requireDeveloperUser();
        if (!$this->isCentralTenantRequest()) {
            throw new RuntimeException('Tenant subscription management is available from a centrally managed tenant.');
        }
        $slug = strtolower(trim((string) ($params['slug'] ?? '')));
        if (!preg_match('/^[a-z0-9][a-z0-9-]{0,98}$/', $slug)) {
            throw new RuntimeException('A valid tenant slug is required.');
        }
        $platform = new PlatformDatabase($this->config);
        $tenant = $platform->fetchOne(
            'SELECT t.id, s.id AS subscription_id
             FROM tenants t LEFT JOIN tenant_subscriptions s ON s.tenant_id = t.id
             WHERE t.slug = :slug AND t.deleted_at IS NULL LIMIT 1',
            [':slug' => $slug]
        );
        if (!is_array($tenant)) throw new RuntimeException('Tenant slug is not registered on this platform.');
        if (trim((string) ($tenant['subscription_id'] ?? '')) === '') throw new RuntimeException('Assign a subscription plan to this tenant before setting capability overrides.');

        $overrideJson = null;
        if (empty($params['resetOverrides'])) {
            $raw = $params['featureOverrides'] ?? null;
            if (!is_array($raw)) throw new RuntimeException('Capability overrides must be provided as a capability map.');
            $normalized = $this->normalizeCapabilities($raw);
            $normalized['subCapabilities'] = $this->normalizeSubCapabilities($raw['subCapabilities'] ?? [], $normalized);
            $overrideJson = $this->jsonEncode($normalized);
        }
        $platform->execute(
            'UPDATE tenant_subscriptions SET feature_overrides_json = :overrides, updated_at = UTC_TIMESTAMP()
             WHERE tenant_id = :tenant_id',
            [':overrides' => $overrideJson, ':tenant_id' => (string) $tenant['id']]
        );
        return ['ok' => true];
    }

    public function updateDeveloperTenantSubscriptionRenewalDate(array $params): array
    {
        $this->requireDeveloperUser();
        if (!$this->isCentralTenantRequest()) {
            throw new RuntimeException('Tenant subscription management is available from a centrally managed tenant.');
        }
        $slug = strtolower(trim((string) ($params['slug'] ?? '')));
        $renewalDate = trim((string) ($params['renewalDate'] ?? ''));
        if (!preg_match('/^[a-z0-9][a-z0-9-]{0,98}$/', $slug)) {
            throw new RuntimeException('A valid tenant slug is required.');
        }
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $renewalDate, new \DateTimeZone('UTC'));
        if (!$date || $date->format('Y-m-d') !== $renewalDate) {
            throw new RuntimeException('Choose a valid renewal date.');
        }

        $platform = new PlatformDatabase($this->config);
        $tenant = $platform->fetchOne(
            'SELECT t.id, s.status AS subscription_status
             FROM tenants t
             LEFT JOIN tenant_subscriptions s ON s.tenant_id = t.id
             WHERE t.slug = :slug AND t.deleted_at IS NULL LIMIT 1',
            [':slug' => $slug]
        );
        if (!is_array($tenant)) throw new RuntimeException('Tenant slug is not registered on this platform.');
        if (!array_key_exists('subscription_status', $tenant) || $tenant['subscription_status'] === null) {
            throw new RuntimeException('Assign a subscription plan to this tenant before changing its renewal date.');
        }

        $isTrial = strtolower((string) $tenant['subscription_status']) === 'trial';
        $dateColumn = $isTrial ? 'trial_ends_at' : 'ends_at';
        $otherDateColumn = $isTrial ? 'ends_at' : 'trial_ends_at';
        $platform->execute(
            "UPDATE tenant_subscriptions
             SET {$dateColumn} = :renewal_at, {$otherDateColumn} = NULL, updated_at = UTC_TIMESTAMP()
             WHERE tenant_id = :tenant_id",
            [':renewal_at' => $date->format('Y-m-d') . ' 23:59:59', ':tenant_id' => (string) $tenant['id']]
        );
        return ['ok' => true, 'renewalDate' => $renewalDate];
    }

    public function updateDeveloperTenantSubscriptionPricing(array $params): array
    {
        $this->requireDeveloperUser();
        if (!$this->isCentralTenantRequest()) {
            throw new RuntimeException('Tenant subscription management is available from a centrally managed tenant.');
        }
        $slug = strtolower(trim((string) ($params['slug'] ?? '')));
        if (!preg_match('/^[a-z0-9][a-z0-9-]{0,98}$/', $slug)) {
            throw new RuntimeException('A valid tenant slug is required.');
        }
        foreach (['monthlyPrice', 'yearlyPrice'] as $field) {
            if (!isset($params[$field]) || !is_numeric($params[$field]) || (float) $params[$field] < 0) {
                throw new RuntimeException('Enter valid non-negative monthly and yearly prices.');
            }
        }

        $platform = new PlatformDatabase($this->config);
        $this->ensureCentralTenantPriceOverrideColumns($platform);
        $tenant = $platform->fetchOne(
            'SELECT t.id, p.monthly_price, p.yearly_price
             FROM tenants t
             LEFT JOIN tenant_subscriptions s ON s.tenant_id = t.id
             LEFT JOIN subscription_plans p ON p.id = s.plan_id
             WHERE t.slug = :slug AND t.deleted_at IS NULL LIMIT 1',
            [':slug' => $slug]
        );
        if (!is_array($tenant)) throw new RuntimeException('Tenant slug is not registered on this platform.');
        if ($tenant['monthly_price'] === null || $tenant['yearly_price'] === null) {
            throw new RuntimeException('Assign a subscription plan to this tenant before changing its prices.');
        }

        $monthlyPrice = round((float) $params['monthlyPrice'], 2);
        $yearlyPrice = round((float) $params['yearlyPrice'], 2);
        $planMonthlyPrice = (float) $tenant['monthly_price'];
        $planYearlyPrice = (float) $tenant['yearly_price'];
        $platform->execute(
            'UPDATE tenant_subscriptions
             SET monthly_price_override = :monthly_price, yearly_price_override = :yearly_price,
                 updated_at = UTC_TIMESTAMP()
             WHERE tenant_id = :tenant_id',
            [
                ':monthly_price' => abs($monthlyPrice - $planMonthlyPrice) < 0.01 ? null : $this->formatMoney($monthlyPrice),
                ':yearly_price' => abs($yearlyPrice - $planYearlyPrice) < 0.01 ? null : $this->formatMoney($yearlyPrice),
                ':tenant_id' => (string) $tenant['id'],
            ]
        );
        return ['ok' => true, 'monthlyPrice' => $monthlyPrice, 'yearlyPrice' => $yearlyPrice];
    }

    private function expireStalePipraPaySubscriptionPayments(): void
    {
        if (!$this->tableExists('service_subscription_payments')) return;
        $stalePayments = $this->database->fetchAll(
            "SELECT id, local_reference, gateway_payment_id
             FROM service_subscription_payments
             WHERE status = 'processing' AND gateway_name = 'piprapay'
               AND submitted_at <= DATE_SUB(UTC_TIMESTAMP(), INTERVAL 15 MINUTE)
             ORDER BY submitted_at ASC LIMIT 20"
        );
        foreach ($stalePayments as $payment) {
            $gatewayPaymentId = trim((string) ($payment['gateway_payment_id'] ?? ''));
            if ($gatewayPaymentId === '') continue;
            try {
                $verification = $this->verifyAndApplyPipraPayPayment(
                    $gatewayPaymentId,
                    trim((string) ($payment['local_reference'] ?? ''))
                );
                if (($verification['paymentOutcome'] ?? '') !== 'pending') continue;
                $now = $this->database->nowUtc();
                $this->database->execute(
                    "UPDATE service_subscription_payments
                     SET status = 'cancelled', processed_at = :processed_at, updated_at = :updated_at
                     WHERE id = :id AND status = 'processing'",
                    [':processed_at' => $now, ':updated_at' => $now, ':id' => (string) $payment['id']]
                );
            } catch (\Throwable $error) {
                // Keep the payment unresolved if the gateway cannot confirm its status.
            }
        }
    }

    private function ensureCentralTenantPriceOverrideColumns(PlatformDatabase $platform): void
    {
        if ($this->centralTenantPriceOverrideSchemaChecked) return;

        $columns = $platform->fetchAll(
            'SELECT COLUMN_NAME FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table_name
               AND COLUMN_NAME IN (:monthly_column, :yearly_column)',
            [
                ':table_name' => 'tenant_subscriptions',
                ':monthly_column' => 'monthly_price_override',
                ':yearly_column' => 'yearly_price_override',
            ]
        );
        $existing = array_fill_keys(array_map(static fn(array $row): string => (string) ($row['COLUMN_NAME'] ?? ''), $columns), true);
        $ensureColumn = static function (string $column, string $statement) use ($platform): void {
            try {
                $platform->execute($statement);
            } catch (Throwable $error) {
                $present = $platform->fetchOne(
                    'SELECT COLUMN_NAME FROM information_schema.COLUMNS
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table_name AND COLUMN_NAME = :column_name LIMIT 1',
                    [':table_name' => 'tenant_subscriptions', ':column_name' => $column]
                );
                if ($present === null) throw $error;
            }
        };
        if (!isset($existing['monthly_price_override'])) {
            $ensureColumn('monthly_price_override', 'ALTER TABLE tenant_subscriptions ADD COLUMN monthly_price_override DECIMAL(12,2) NULL AFTER ends_at');
        }
        if (!isset($existing['yearly_price_override'])) {
            $ensureColumn('yearly_price_override', 'ALTER TABLE tenant_subscriptions ADD COLUMN yearly_price_override DECIMAL(12,2) NULL AFTER monthly_price_override');
        }
        $this->centralTenantPriceOverrideSchemaChecked = true;
    }

    public function saveServiceSubscriptionSettings(array $params): array
    {
        $developer = $this->requireDeveloperUser();
        if (
            !$this->tableExists('service_subscription_settings')
            || !$this->tableExists('service_subscription_items')
            || !$this->tableExists('service_subscription_methods')
            || !$this->tableExists('service_subscription_payments')
        ) {
            throw new RuntimeException('Service subscription tables are missing. Run the latest migration first.');
        }

        return $this->database->transaction(function () use ($developer, $params): array {
            $settingsRow = $this->database->fetchOne(
                'SELECT * FROM service_subscription_settings LIMIT 1 FOR UPDATE'
            );
            $hasResetScheduleColumns =
                $this->columnExists('service_subscription_settings', 'reset_day_of_month')
                && $this->columnExists('service_subscription_settings', 'reset_time_of_day');

            $currentVersion = max(1, (int) ($settingsRow['billing_version'] ?? 1));
            $currentDueAt = $this->nullableString($settingsRow['due_at'] ?? null);
            $currentTotalAmount = (float) ($settingsRow['total_amount'] ?? 0);
            $nextWarningDays = array_key_exists('warningDays', $params)
                ? max(1, (int) $params['warningDays'])
                : max(1, (int) ($settingsRow['warning_days'] ?? 7));
            $nextTotalAmount = array_key_exists('totalAmount', $params)
                ? max(0.0, (float) $params['totalAmount'])
                : $currentTotalAmount;
            $nextNagadNumber = array_key_exists('nagadNumber', $params)
                ? $this->nullableString($params['nagadNumber'])
                : $this->nullableString($settingsRow['nagad_number'] ?? null);
            $existingResetDay = $this->resolveServiceSubscriptionResetDayOfMonth($settingsRow, ['dueAt' => $currentDueAt]) ?? 1;
            $existingResetTime = $this->nullableString($hasResetScheduleColumns ? ($settingsRow['reset_time_of_day'] ?? null) : null);
            if ($existingResetTime === null && $currentDueAt !== null && strtotime($currentDueAt) !== false) {
                $existingResetTime = gmdate('H:i:s', strtotime($currentDueAt));
            }

            $legacyDueAt = array_key_exists('dueAt', $params)
                ? $this->nullableString($params['dueAt'])
                : null;
            $legacyDueAt = $legacyDueAt !== null ? $this->normalizeDateTimeInput($legacyDueAt) : null;
            $requestedResetDay = array_key_exists('resetDayOfMonth', $params)
                ? max(1, min(31, (int) $params['resetDayOfMonth']))
                : null;

            $nextResetDay = $requestedResetDay
                ?? ($legacyDueAt !== null ? $this->extractLocalDayOfMonthFromDateTime($legacyDueAt) : null)
                ?? $existingResetDay;
            $nextResetTime = $existingResetTime ?? ($legacyDueAt !== null && strtotime($legacyDueAt) !== false ? gmdate('H:i:s', strtotime($legacyDueAt)) : '00:00:00');
            $now = $this->database->nowUtc();

            $approvedCurrentVersion = $this->database->fetchOne(
                "SELECT id
                 FROM service_subscription_payments
                 WHERE billing_version = :billing_version
                   AND status = 'approved'
                 LIMIT 1",
                [':billing_version' => $currentVersion]
            );
            $shouldPreservePastDueAt =
                $currentDueAt !== null
                && strtotime($currentDueAt) !== false
                && strtotime($currentDueAt) <= strtotime($now)
                && $approvedCurrentVersion === null;

            if ($shouldPreservePastDueAt) {
                $nextDueAt = $currentDueAt;
            } elseif ($legacyDueAt !== null && $requestedResetDay === null) {
                $nextDueAt = $legacyDueAt;
            } elseif ($nextResetDay !== null) {
                $nextDueAt = $this->calculateNextServiceSubscriptionDueAt($nextResetDay, $nextResetTime);
            } else {
                $nextDueAt = $currentDueAt;
            }
            $billingVersion = $currentVersion;
            $settingsId = (string) ($settingsRow['id'] ?? 'service-subscriptions-default');

            if ($settingsRow === null) {
                $columns = [
                    'id',
                    'due_at',
                    'warning_days',
                    'total_amount',
                    'nagad_number',
                    'billing_version',
                    'created_by',
                    'updated_by',
                    'created_at',
                    'updated_at',
                ];
                $placeholders = [
                    ':id',
                    ':due_at',
                    ':warning_days',
                    ':total_amount',
                    ':nagad_number',
                    ':billing_version',
                    ':created_by',
                    ':updated_by',
                    ':created_at',
                    ':updated_at',
                ];
                $insertParams = [
                    ':id' => $settingsId,
                    ':due_at' => $nextDueAt,
                    ':warning_days' => $nextWarningDays,
                    ':total_amount' => $this->formatMoney($nextTotalAmount),
                    ':nagad_number' => $nextNagadNumber,
                    ':billing_version' => $billingVersion,
                    ':created_by' => (string) ($developer['id'] ?? ''),
                    ':updated_by' => (string) ($developer['id'] ?? ''),
                    ':created_at' => $now,
                    ':updated_at' => $now,
                ];
                if ($hasResetScheduleColumns) {
                    array_splice($columns, 2, 0, ['reset_day_of_month', 'reset_time_of_day']);
                    array_splice($placeholders, 2, 0, [':reset_day_of_month', ':reset_time_of_day']);
                    $insertParams[':reset_day_of_month'] = $nextResetDay;
                    $insertParams[':reset_time_of_day'] = $nextResetTime;
                }

                $this->database->execute(
                    'INSERT INTO service_subscription_settings (
                        ' . implode(', ', $columns) . '
                     ) VALUES (
                        ' . implode(', ', $placeholders) . '
                     )',
                    $insertParams
                );
            } else {
                $settingsPayload = [
                    'due_at' => $nextDueAt,
                    'warning_days' => $nextWarningDays,
                    'total_amount' => $this->formatMoney($nextTotalAmount),
                    'nagad_number' => $nextNagadNumber,
                    'billing_version' => $billingVersion,
                    'updated_by' => (string) ($developer['id'] ?? ''),
                ];
                if ($hasResetScheduleColumns) {
                    $settingsPayload['reset_day_of_month'] = $nextResetDay;
                    $settingsPayload['reset_time_of_day'] = $nextResetTime;
                }

                $this->touchUpdate('service_subscription_settings', $settingsId, $settingsPayload);
            }

            $items = is_array($params['items'] ?? null) ? $params['items'] : [];
            foreach ($items as $index => $item) {
                if (!is_array($item)) {
                    continue;
                }

                $existingItem = null;
                $systemKey = $this->nullableString($item['systemKey'] ?? null);
                $itemId = trim((string) ($item['id'] ?? ''));
                if ($itemId !== '') {
                    $existingItem = $this->database->fetchOne(
                        'SELECT id FROM service_subscription_items WHERE id = :id LIMIT 1',
                        [':id' => $itemId]
                    );
                } elseif ($systemKey !== null) {
                    $existingItem = $this->database->fetchOne(
                        'SELECT id FROM service_subscription_items WHERE system_key = :system_key LIMIT 1',
                        [':system_key' => $systemKey]
                    );
                    $itemId = (string) ($existingItem['id'] ?? '');
                }
                if ($itemId === '') {
                    $itemId = $this->uuid4();
                }

                $payload = [
                    'name' => trim((string) ($item['name'] ?? '')),
                    'description' => $this->nullableString($item['description'] ?? null),
                    'amount' => array_key_exists('amount', $item) && $item['amount'] !== null
                        ? $this->formatMoney((float) $item['amount'])
                        : null,
                    'is_optional' => !empty($item['isOptional']) ? 1 : 0,
                    'is_active' => array_key_exists('isActive', $item) ? (!empty($item['isActive']) ? 1 : 0) : 1,
                    'display_order' => array_key_exists('displayOrder', $item) ? (int) $item['displayOrder'] : (($index + 1) * 10),
                    'system_key' => $systemKey,
                ];
                if ($payload['name'] === '') {
                    continue;
                }

                if ($existingItem !== null) {
                    $this->touchUpdate('service_subscription_items', $itemId, $payload);
                } else {
                    $this->database->execute(
                        'INSERT INTO service_subscription_items (
                            id, name, description, amount, is_optional, is_active, display_order,
                            system_key, created_at, updated_at
                         ) VALUES (
                            :id, :name, :description, :amount, :is_optional, :is_active, :display_order,
                            :system_key, :created_at, :updated_at
                         )',
                        [
                            ':id' => $itemId,
                            ':name' => $payload['name'],
                            ':description' => $payload['description'],
                            ':amount' => $payload['amount'],
                            ':is_optional' => $payload['is_optional'],
                            ':is_active' => $payload['is_active'],
                            ':display_order' => $payload['display_order'],
                            ':system_key' => $payload['system_key'],
                            ':created_at' => $now,
                            ':updated_at' => $now,
                        ]
                    );
                }
            }

            $methods = is_array($params['methods'] ?? null) ? $params['methods'] : [];
            foreach ($methods as $index => $method) {
                if (!is_array($method)) {
                    continue;
                }

                $methodId = trim((string) ($method['id'] ?? ''));
                $existingMethod = null;
                if ($methodId !== '') {
                    $existingMethod = $this->database->fetchOne(
                        'SELECT id FROM service_subscription_methods WHERE id = :id LIMIT 1',
                        [':id' => $methodId]
                    );
                }
                if ($methodId === '') {
                    $methodId = $this->uuid4();
                }

                $payload = [
                    'name' => trim((string) ($method['name'] ?? '')),
                    'description' => $this->nullableString($method['description'] ?? null),
                    'is_active' => array_key_exists('isActive', $method) ? (!empty($method['isActive']) ? 1 : 0) : 1,
                    'display_order' => array_key_exists('displayOrder', $method) ? (int) $method['displayOrder'] : (($index + 1) * 10),
                ];
                if ($payload['name'] === '') {
                    continue;
                }

                if ($existingMethod !== null) {
                    $this->touchUpdate('service_subscription_methods', $methodId, $payload);
                } else {
                    $this->database->execute(
                        'INSERT INTO service_subscription_methods (
                            id, name, description, is_active, display_order, created_at, updated_at
                         ) VALUES (
                            :id, :name, :description, :is_active, :display_order, :created_at, :updated_at
                         )',
                        [
                            ':id' => $methodId,
                            ':name' => $payload['name'],
                            ':description' => $payload['description'],
                            ':is_active' => $payload['is_active'],
                            ':display_order' => $payload['display_order'],
                            ':created_at' => $now,
                            ':updated_at' => $now,
                        ]
                    );
                }
            }

            $overview = $this->buildServiceSubscriptionOverview($developer);
            $this->syncServiceSubscriptionNotifications($overview);
            return $overview;
        });
    }

    public function submitServiceSubscriptionPayment(array $params): array
    {
        $user = $this->currentUser();
        if (!$this->hasAdminAccess((string) ($user['role'] ?? ''))) {
            throw new ApiException('Admin access required.', 403, 'ADMIN_ACCESS_REQUIRED');
        }
        if (
            !$this->tableExists('service_subscription_settings')
            || !$this->tableExists('service_subscription_methods')
            || !$this->tableExists('service_subscription_payments')
        ) {
            throw new RuntimeException('Service subscription tables are missing. Run the latest migration first.');
        }

        return $this->database->transaction(function () use ($user, $params): array {
            $settingsRow = $this->database->fetchOne(
                'SELECT * FROM service_subscription_settings LIMIT 1 FOR UPDATE'
            );
            if ($settingsRow === null) {
                throw new RuntimeException('Service subscription settings are not configured yet.');
            }

            $billingVersion = max(1, (int) ($settingsRow['billing_version'] ?? 1));
            $minimumAmount = (float) ($settingsRow['total_amount'] ?? 0);
            $amount = max(0.0, (float) ($params['amount'] ?? 0));
            if ($amount < $minimumAmount) {
                throw new RuntimeException('Entered amount cannot be lower than the required renewal amount.');
            }

            $paymentMethodId = trim((string) ($params['paymentMethodId'] ?? ''));
            $transactionId = trim((string) ($params['transactionId'] ?? ''));
            if ($paymentMethodId === '') {
                throw new RuntimeException('Select a payment method.');
            }
            if ($transactionId === '') {
                throw new RuntimeException('Transaction id is required.');
            }

            $methodRow = $this->database->fetchOne(
                'SELECT id, name, is_active FROM service_subscription_methods WHERE id = :id LIMIT 1',
                [':id' => $paymentMethodId]
            );
            if ($methodRow === null || (int) ($methodRow['is_active'] ?? 0) !== 1) {
                throw new RuntimeException('Selected payment method is not available.');
            }

            $approvedCurrentVersion = $this->database->fetchOne(
                "SELECT id
                 FROM service_subscription_payments
                 WHERE billing_version = :billing_version
                   AND status = 'approved'
                 LIMIT 1",
                [':billing_version' => $billingVersion]
            );
            if ($approvedCurrentVersion !== null) {
                return $this->buildServiceSubscriptionOverview($user);
            }

            $existingProcessing = $this->database->fetchOne(
                "SELECT id
                 FROM service_subscription_payments
                 WHERE billing_version = :billing_version
                   AND status = 'processing'
                 ORDER BY submitted_at DESC
                 LIMIT 1",
                [':billing_version' => $billingVersion]
            );
            if ($existingProcessing !== null) {
                return $this->buildServiceSubscriptionOverview($user);
            }

            $delaySeconds = random_int(300, 600);
            $submittedAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
            $reactivateAt = $submittedAt->modify('+' . $delaySeconds . ' seconds');
            $paymentId = $this->uuid4();
            $now = $submittedAt->format('Y-m-d H:i:s');

            $this->database->execute(
                'INSERT INTO service_subscription_payments (
                    id, billing_version, amount, base_amount, tip_amount, payment_method_id,
                    payment_method_name, transaction_id, submitted_by, status,
                    submitted_at, reactivate_at, processed_at, created_at, updated_at
                 ) VALUES (
                    :id, :billing_version, :amount, :base_amount, :tip_amount, :payment_method_id,
                    :payment_method_name, :transaction_id, :submitted_by, :status,
                    :submitted_at, :reactivate_at, NULL, :created_at, :updated_at
                 )',
                [
                    ':id' => $paymentId,
                    ':billing_version' => $billingVersion,
                    ':amount' => $this->formatMoney($amount),
                    ':base_amount' => $this->formatMoney($minimumAmount),
                    ':tip_amount' => $this->formatMoney(max(0, $amount - $minimumAmount)),
                    ':payment_method_id' => (string) ($methodRow['id'] ?? ''),
                    ':payment_method_name' => (string) ($methodRow['name'] ?? ''),
                    ':transaction_id' => $transactionId,
                    ':submitted_by' => (string) ($user['id'] ?? ''),
                    ':status' => 'processing',
                    ':submitted_at' => $now,
                    ':reactivate_at' => $reactivateAt->format('Y-m-d H:i:s'),
                    ':created_at' => $now,
                    ':updated_at' => $now,
                ]
            );

            $overview = $this->buildServiceSubscriptionOverview($user);
            $this->syncServiceSubscriptionNotifications($overview);
            return $overview;
        });
    }

    // ── Developer Notes ──────────────────────────────────────────────

    public function fetchDeveloperNotes(array $params = []): array
    {
        $this->requireDeveloperUser();
        $row = $this->database->fetchOne('SELECT content, updated_at FROM developer_notes LIMIT 1');
        return [
            'content' => (string) ($row['content'] ?? ''),
            'updatedAt' => $this->toIso($row['updated_at'] ?? null),
        ];
    }

    public function updateDeveloperNotes(array $params): array
    {
        $user = $this->requireDeveloperUser();
        $content = (string) ($params['content'] ?? '');
        $now = $this->database->nowUtc();
        $userId = (string) ($user['id'] ?? '');

        $existing = $this->database->fetchOne('SELECT id FROM developer_notes LIMIT 1');
        if ($existing !== null) {
            $this->database->execute(
                'UPDATE developer_notes SET content = :content, updated_by = :updated_by, updated_at = :updated_at WHERE id = :id',
                [':content' => $content, ':updated_by' => $userId, ':updated_at' => $now, ':id' => $existing['id']]
            );
        } else {
            $id = $this->stringId(null);
            $this->database->execute(
                'INSERT INTO developer_notes (id, content, updated_by, created_at, updated_at) VALUES (:id, :content, :updated_by, :created_at, :updated_at)',
                [':id' => $id, ':content' => $content, ':updated_by' => $userId, ':created_at' => $now, ':updated_at' => $now]
            );
        }

        return ['success' => true, 'updatedAt' => $now];
    }

    // ── Email Settings ───────────────────────────────────────────────

    public function fetchEmailSettings(array $params = []): array
    {
        $this->requireDeveloperUser();
        if ($this->isCentralTenantRequest()) {
            $defaults = ['recipientEmail' => '', 'smtpHost' => '', 'smtpPort' => 587, 'smtpUsername' => '', 'smtpPassword' => '', 'smtpEncryption' => 'tls', 'senderEmail' => '', 'senderName' => ''];
            $settings = array_merge($defaults, $this->centralSharedSetting('email') ?? []);
            $settings['smtpPassword'] = '';
            return $settings;
        }
        $this->ensureEmailSettingsTable();
        $row = $this->database->fetchOne('SELECT * FROM email_settings LIMIT 1');
        if ($row === null) {
            $defaults = [
                'recipientEmail' => '',
                'smtpHost' => '',
                'smtpPort' => 587,
                'smtpUsername' => '',
                'smtpPassword' => '',
                'smtpEncryption' => 'tls',
                'senderEmail' => '',
                'senderName' => '',
            ];
            return $this->centralSharedSetting('email') ?? $defaults;
        }
        $settings = [
            'recipientEmail' => (string) ($row['recipient_email'] ?? ''),
            'smtpHost' => (string) ($row['smtp_host'] ?? ''),
            'smtpPort' => (int) ($row['smtp_port'] ?? 587),
            'smtpUsername' => (string) ($row['smtp_username'] ?? ''),
            'smtpPassword' => (string) ($row['smtp_password'] ?? ''),
            'smtpEncryption' => (string) ($row['smtp_encryption'] ?? 'tls'),
            'senderEmail' => (string) ($row['sender_email'] ?? ''),
            'senderName' => (string) ($row['sender_name'] ?? ''),
        ];
        return $this->centralSharedSetting('email') ?? $settings;
    }

    public function updateEmailSettings(array $params): array
    {
        $this->assertNotCentralTenantSettingWrite('Email configuration');
        $this->requireDeveloperUser();
        $this->ensureEmailSettingsTable();
        $now = $this->database->nowUtc();

        $data = [
            'recipient_email' => $this->nullableString($params['recipientEmail'] ?? null),
            'smtp_host' => $this->nullableString($params['smtpHost'] ?? null),
            'smtp_port' => (int) ($params['smtpPort'] ?? 587),
            'smtp_username' => $this->nullableString($params['smtpUsername'] ?? null),
            'smtp_password' => $this->nullableString($params['smtpPassword'] ?? null),
            'smtp_encryption' => in_array(($params['smtpEncryption'] ?? 'tls'), ['tls', 'ssl', 'none'], true) ? $params['smtpEncryption'] : 'tls',
            'sender_email' => $this->nullableString($params['senderEmail'] ?? null),
            'sender_name' => $this->nullableString($params['senderName'] ?? null),
        ];

        $existing = $this->database->fetchOne('SELECT id FROM email_settings LIMIT 1');
        if ($existing !== null) {
            [$setClause, $setParams] = $this->database->buildSetClause($data);
            $this->database->execute(
                "UPDATE email_settings SET {$setClause}, updated_at = :updated_at WHERE id = :id",
                array_merge($setParams, [':updated_at' => $now, ':id' => $existing['id']])
            );
        } else {
            $id = $this->stringId(null);
            $columns = implode(', ', array_keys($data));
            $placeholders = implode(', ', array_map(fn($k) => ':' . $k, array_keys($data)));
            $bindings = [];
            foreach ($data as $k => $v) {
                $bindings[':' . $k] = $v;
            }
            $bindings[':id'] = $id;
            $bindings[':created_at'] = $now;
            $bindings[':updated_at'] = $now;
            $this->database->execute(
                "INSERT INTO email_settings (id, {$columns}, created_at, updated_at) VALUES (:id, {$placeholders}, :created_at, :updated_at)",
                $bindings
            );
        }

        return ['success' => true];
    }

    private function sendPaymentConfirmationEmail(string $kind, array $payment, string $reference, string $gatewayPaymentId): bool
    {
        $amount = number_format((float) ($payment['amount'] ?? 0), 2, '.', ',');
        $safeReference = htmlspecialchars($reference, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $safeGatewayId = htmlspecialchars($gatewayPaymentId, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $safeAmount = htmlspecialchars($amount, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $isRecharge = $kind === 'recharge';
        $subject = $isRecharge ? 'Auto-calling recharge payment confirmed' : 'Subscription renewal payment confirmed';
        $nextStep = $isRecharge
            ? 'The payment is verified and the deployment auto-calling balance was updated automatically.'
            : 'The subscription period has been renewed automatically.';
        $html = '<!doctype html><html><body style="font-family:Arial,sans-serif;color:#172033">'
            . '<h2 style="margin:0 0 16px">' . htmlspecialchars($subject, ENT_QUOTES, 'UTF-8') . '</h2>'
            . '<p>' . htmlspecialchars($nextStep, ENT_QUOTES, 'UTF-8') . '</p>'
            . '<table cellpadding="6" cellspacing="0" style="border-collapse:collapse">'
            . '<tr><td><strong>Amount</strong></td><td>BDT ' . $safeAmount . '</td></tr>'
            . '<tr><td><strong>Reference</strong></td><td>' . $safeReference . '</td></tr>'
            . '<tr><td><strong>PipraPay ID</strong></td><td>' . $safeGatewayId . '</td></tr>'
            . '</table></body></html>';

        return $this->sendEmailNotification($subject, $html);
    }

    private function sendRechargeDeveloperNotification(array $payment, string $reference): bool
    {
        if (!$this->tableExists('voice_survey_settings') || !$this->columnExists('voice_survey_settings', 'recharge_notification_enabled')) {
            return false;
        }
        $voiceSettings = $this->database->fetchOne('SELECT recharge_notification_enabled FROM voice_survey_settings LIMIT 1');
        if (empty($voiceSettings['recharge_notification_enabled'])) {
            return false;
        }

        $settingsRow = $this->capabilityRow();
        $clientName = trim((string) ($settingsRow['client_name'] ?? '')) ?: 'MamePilot Client';
        $amount = number_format((float) ($payment['amount'] ?? 0), 2, '.', ',');
        $safeClient = htmlspecialchars($clientName, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $safeAmount = htmlspecialchars($amount, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $safeReference = htmlspecialchars($reference, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $payload = [
            'subject' => 'Auto-calling balance recharged',
            'contentHtml' => '<p><strong>' . $safeClient . '</strong> recharged the auto-calling balance by <strong>BDT ' . $safeAmount . '</strong>.</p><p>Reference: ' . $safeReference . '</p>',
            'targetRoles' => ['Developer'],
            'targetDeployments' => [],
            'deploymentScope' => 'all',
            'startsAt' => $this->database->nowUtc(),
            'endsAt' => null,
            'actionConfig' => [],
            'metadata' => [
                'type' => 'auto_calling_recharge',
                'clientName' => $clientName,
                'amount' => (float) ($payment['amount'] ?? 0),
                'reference' => $reference,
            ],
        ];

        if (!$this->tableExists('notifications')) {
            return false;
        }

        $id = $this->uuid4();
        $now = $this->database->nowUtc();
        try {
            $this->database->execute(
                'INSERT INTO notifications (
                    id, system_key, subject, content_html, target_roles, starts_at, ends_at,
                    action_config, metadata, created_by, is_active, is_system_generated, created_at, updated_at
                 ) VALUES (
                    :id, :system_key, :subject, :content_html, :target_roles, :starts_at, NULL,
                    :action_config, :metadata, NULL, 1, 1, :created_at, :updated_at
                 )',
                [
                    ':id' => $id,
                    ':system_key' => 'auto_calling_recharge_' . $id,
                    ':subject' => $payload['subject'],
                    ':content_html' => $payload['contentHtml'],
                    ':target_roles' => $this->jsonEncode(['Developer']),
                    ':starts_at' => $now,
                    ':action_config' => '{}',
                    ':metadata' => $this->jsonEncode($payload['metadata']),
                    ':created_at' => $now,
                    ':updated_at' => $now,
                ]
            );
            $this->broadcastNotificationEvent([
                'id' => $id,
                'subject' => $payload['subject'],
                'contentHtml' => $payload['contentHtml'],
                'targetRoles' => ['Developer'],
                'startsAt' => $now,
                'isActive' => true,
                'isRead' => false,
            ]);
            return true;
        } catch (\Throwable $exception) {
            error_log('[Auto Calling] Local recharge notification failed: ' . $exception->getMessage());
            return false;
        }
    }

    public function sendEmailNotification(string $subject, string $htmlBody): bool
    {
        $this->ensureEmailSettingsTable();
        if ($this->isCentralTenantRequest()) {
            $shared = $this->centralSharedSetting('email') ?? [];
            $row = [
                'smtp_host' => $shared['smtpHost'] ?? '', 'smtp_port' => $shared['smtpPort'] ?? 587,
                'smtp_username' => $shared['smtpUsername'] ?? '', 'smtp_password' => $shared['smtpPassword'] ?? '',
                'smtp_encryption' => $shared['smtpEncryption'] ?? 'tls', 'recipient_email' => $shared['recipientEmail'] ?? '',
                'sender_email' => $shared['senderEmail'] ?? '', 'sender_name' => $shared['senderName'] ?? '',
            ];
        } else {
            $row = $this->database->fetchOne('SELECT * FROM email_settings LIMIT 1');
        }
        if ($row === null) {
            return false;
        }

        $host = trim((string) ($row['smtp_host'] ?? ''));
        $username = trim((string) ($row['smtp_username'] ?? ''));
        $password = (string) ($row['smtp_password'] ?? '');
        $recipient = trim((string) ($row['recipient_email'] ?? ''));
        if ($host === '' || !filter_var($recipient, FILTER_VALIDATE_EMAIL)) {
            return false;
        }

        $port = (int) ($row['smtp_port'] ?? 587);
        $encryption = (string) ($row['smtp_encryption'] ?? 'tls');
        $senderEmail = trim((string) (($row['sender_email'] ?? null) ?: $username));
        $senderName = trim((string) (($row['sender_name'] ?? null) ?: 'MamePilot'));
        if (!filter_var($senderEmail, FILTER_VALIDATE_EMAIL) || $port < 1 || $port > 65535) {
            return false;
        }

        try {
            return $this->sendSmtpMessage(
                $host,
                $port,
                $encryption,
                $username,
                $password,
                $senderEmail,
                $senderName,
                $recipient,
                $subject,
                $htmlBody
            );
        } catch (\Throwable $exception) {
            error_log('[SMTP] Email delivery failed: ' . $exception->getMessage());
            return false;
        }
    }

    private function ensureEmailSettingsTable(): void
    {
        if ($this->tableExists('email_settings')) {
            return;
        }

        $this->database->execute(
            "CREATE TABLE IF NOT EXISTS email_settings (
                id VARCHAR(64) NOT NULL,
                recipient_email VARCHAR(255) NULL,
                smtp_host VARCHAR(255) NULL,
                smtp_port INT NOT NULL DEFAULT 587,
                smtp_username VARCHAR(255) NULL,
                smtp_password VARCHAR(500) NULL,
                smtp_encryption VARCHAR(16) NOT NULL DEFAULT 'tls',
                sender_email VARCHAR(255) NULL,
                sender_name VARCHAR(255) NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
    }

    private function sendSmtpMessage(
        string $host,
        int $port,
        string $encryption,
        string $username,
        string $password,
        string $senderEmail,
        string $senderName,
        string $recipient,
        string $subject,
        string $htmlBody
    ): bool {
        $remote = ($encryption === 'ssl' ? 'ssl://' : 'tcp://') . $host . ':' . $port;
        $errorNumber = 0;
        $errorMessage = '';
        $socket = @stream_socket_client($remote, $errorNumber, $errorMessage, 20, STREAM_CLIENT_CONNECT);
        if (!is_resource($socket)) {
            throw new RuntimeException('Could not connect to the configured SMTP server.');
        }
        stream_set_timeout($socket, 20);

        try {
            $this->expectSmtpResponse($socket, [220]);
            $serverName = preg_replace('/[^A-Za-z0-9.-]/', '', (string) ($_SERVER['SERVER_NAME'] ?? 'localhost')) ?: 'localhost';
            $this->writeSmtpCommand($socket, 'EHLO ' . $serverName, [250]);

            if ($encryption === 'tls') {
                $this->writeSmtpCommand($socket, 'STARTTLS', [220]);
                if (!@stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
                    throw new RuntimeException('SMTP TLS negotiation failed.');
                }
                $this->writeSmtpCommand($socket, 'EHLO ' . $serverName, [250]);
            }

            if ($username !== '') {
                $this->writeSmtpCommand($socket, 'AUTH LOGIN', [334]);
                $this->writeSmtpCommand($socket, base64_encode($username), [334]);
                $this->writeSmtpCommand($socket, base64_encode($password), [235]);
            }

            $this->writeSmtpCommand($socket, 'MAIL FROM:<' . $senderEmail . '>', [250]);
            $this->writeSmtpCommand($socket, 'RCPT TO:<' . $recipient . '>', [250, 251]);
            $this->writeSmtpCommand($socket, 'DATA', [354]);

            $encodedSubject = '=?UTF-8?B?' . base64_encode(str_replace(["\r", "\n"], '', $subject)) . '?=';
            $encodedName = '=?UTF-8?B?' . base64_encode(str_replace(["\r", "\n"], '', $senderName)) . '?=';
            $headers = [
                'Date: ' . gmdate('D, d M Y H:i:s O'),
                'Message-ID: <' . bin2hex(random_bytes(16)) . '@' . $serverName . '>',
                'From: ' . $encodedName . ' <' . $senderEmail . '>',
                'To: <' . $recipient . '>',
                'Reply-To: <' . $senderEmail . '>',
                'Subject: ' . $encodedSubject,
                'MIME-Version: 1.0',
                'Content-Type: text/html; charset=UTF-8',
                'Content-Transfer-Encoding: 8bit',
            ];
            $message = implode("\r\n", $headers) . "\r\n\r\n" . str_replace(["\r\n", "\r"], "\n", $htmlBody);
            $message = str_replace("\n", "\r\n", $message);
            $message = preg_replace('/(?m)^\./', '..', $message) ?? $message;
            fwrite($socket, $message . "\r\n.\r\n");
            $this->expectSmtpResponse($socket, [250]);
            @fwrite($socket, "QUIT\r\n");
            return true;
        } finally {
            fclose($socket);
        }
    }

    /** @param resource $socket */
    private function writeSmtpCommand($socket, string $command, array $expectedCodes): void
    {
        if (fwrite($socket, $command . "\r\n") === false) {
            throw new RuntimeException('Failed to write to the SMTP server.');
        }
        $this->expectSmtpResponse($socket, $expectedCodes);
    }

    /** @param resource $socket */
    private function expectSmtpResponse($socket, array $expectedCodes): void
    {
        $response = '';
        $code = 0;
        while (($line = fgets($socket, 515)) !== false) {
            $response .= $line;
            if (preg_match('/^(\d{3})([ -])/', $line, $matches) === 1) {
                $code = (int) $matches[1];
                if ($matches[2] === ' ') {
                    break;
                }
            }
        }
        if (!in_array($code, $expectedCodes, true)) {
            $safeResponse = trim(preg_replace('/[\r\n]+/', ' ', $response) ?? '');
            throw new RuntimeException('SMTP server rejected the request (' . $code . '): ' . mb_substr($safeResponse, 0, 200));
        }
    }

    private function slugify(string $text): string
    {
        $slug = strtolower(trim($text));
        $slug = preg_replace('/[^a-z0-9]+/', '-', $slug) ?? '';
        return trim($slug, '-');
    }

    private function generateProductSlug(?string $slug, string $name): ?string
    {
        $normalized = trim((string) ($slug ?? ''));
        if ($normalized !== '') {
            return $this->slugify($normalized);
        }
        $fromName = $this->slugify($name);
        return $fromName !== '' ? $fromName : null;
    }

    private function normalizeProductSku(mixed $value): ?string
    {
        $sku = trim((string) ($value ?? ''));
        if ($sku === '') return null;
        if (mb_strlen($sku) > 191) {
            throw new RuntimeException('Product SKU cannot be longer than 191 characters.');
        }
        return $sku;
    }

    protected function paymentGatewaySettingsRow(): array
    {
        $row = $this->tableExists('payment_gateway_settings')
            ? $this->database->fetchOne('SELECT * FROM payment_gateway_settings LIMIT 1')
            : null;
        $shared = $this->centralSharedSetting('paymentGateway');
        if ($shared === null) {
            if (!$this->isCentralTenantRequest()) return $row ?? [];
            $row ??= [];
            foreach (['piprapay_base_url','piprapay_api_key','piprapay_merchant_id','piprapay_ipn_secret','piprapay_webhook_url','piprapay_return_url'] as $column) $row[$column] = '';
            return $row;
        }
        $row ??= [];
        $map = ['piprapayBaseUrl' => 'piprapay_base_url', 'piprapayApiKey' => 'piprapay_api_key', 'piprapayMerchantId' => 'piprapay_merchant_id', 'piprapayIpnSecret' => 'piprapay_ipn_secret', 'piprapayWebhookUrl' => 'piprapay_webhook_url', 'piprapayReturnUrl' => 'piprapay_return_url'];
        foreach ($map as $source => $column) $row[$column] = (string) ($shared[$source] ?? '');
        return $row;
    }

    private function centralTenantPlan(): ?array
    {
        if (TenantContext::tenantId() === null || !filter_var($this->config->get('CENTRAL_MODE_ENABLED', 'false'), FILTER_VALIDATE_BOOLEAN)) return null;
        $platform = new PlatformDatabase($this->config);
        $this->ensureCentralTenantPriceOverrideColumns($platform);
        $row = $platform->fetchOne(
            'SELECT p.id AS plan_id, p.plan_key, p.name AS plan_name,
                    COALESCE(s.monthly_price_override, p.monthly_price) AS monthly_price,
                    COALESCE(s.yearly_price_override, p.yearly_price) AS yearly_price,
                    p.features_json, s.feature_overrides_json, s.status AS subscription_status,
                    s.billing_cycle, s.trial_ends_at, s.ends_at
             FROM tenant_subscriptions s JOIN subscription_plans p ON p.id = s.plan_id
             WHERE s.tenant_id = :tenant_id LIMIT 1',
            [':tenant_id' => TenantContext::tenantId()]
        );
        if ($row === null) return null;
        $features = json_decode((string) ($row['features_json'] ?? ''), true);
        if (!is_array($features)) $features = [];
        if (isset($features['capabilities']) && is_array($features['capabilities'])) {
            $features = array_merge($features['capabilities'], ['subCapabilities' => $features['subCapabilities'] ?? []]);
        } elseif (array_is_list($features)) {
            $features = array_fill_keys(array_map('strval', $features), true);
        }
        $overrides = json_decode((string) ($row['feature_overrides_json'] ?? ''), true);
        if (is_array($overrides)) {
            if (isset($overrides['capabilities']) && is_array($overrides['capabilities'])) {
                $overrides = array_merge($overrides['capabilities'], ['subCapabilities' => $overrides['subCapabilities'] ?? []]);
            }
            $features = array_replace_recursive($features, $overrides);
        }
        $features = $this->foldLegacyCapabilityFeatures($features);
        return [
            'plan_id' => (string) $row['plan_id'],
            'plan_key' => (string) $row['plan_key'],
            'plan_name' => (string) $row['plan_name'],
            'monthly_price' => (float) ($row['monthly_price'] ?? 0),
            'yearly_price' => (float) ($row['yearly_price'] ?? 0),
            'features' => $features,
            'subscription_status' => (string) ($row['subscription_status'] ?? 'active'),
            'billing_cycle' => (string) ($row['billing_cycle'] ?? 'monthly'),
            'trial_ends_at' => $this->toIso($row['trial_ends_at'] ?? null),
            'ends_at' => $this->toIso($row['ends_at'] ?? null),
        ];
    }

    private function assertNotCentralTenantSettingWrite(string $label): void
    {
        if ($this->isCentralTenantRequest()) {
            throw new RuntimeException($label . ' is managed centrally by the platform administrator.');
        }
    }

    private function isCentralTenantRequest(): bool
    {
        return TenantContext::tenantId() !== null && filter_var($this->config->get('CENTRAL_MODE_ENABLED', 'false'), FILTER_VALIDATE_BOOLEAN);
    }
}
