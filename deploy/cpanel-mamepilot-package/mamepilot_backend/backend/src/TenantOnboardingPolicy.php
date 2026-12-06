<?php

declare(strict_types=1);

namespace App;

final class TenantOnboardingPolicy
{
    public static function setupRequired(Database $database): bool
    {
        $count = (int) ($database->fetchOne(
            "SELECT COUNT(*) AS count
             FROM users
             WHERE deleted_at IS NULL
               AND COALESCE(is_system, 0) = 0
               AND role = 'Admin'"
        )['count'] ?? 0);

        return $count === 0;
    }
}
