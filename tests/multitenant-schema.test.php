<?php

declare(strict_types=1);

$root = dirname(__DIR__);
$schemaPath = $root . '/backend/database/schema.sql';
$tenantSeedPath = $root . '/backend/database/tenant-seed.sql';
$schema = file_get_contents($schemaPath);
$tenantSeed = file_get_contents($tenantSeedPath);

if ($schema === false || $tenantSeed === false) {
    throw new RuntimeException('Tenant schema test input is missing.');
}

preg_match_all(
    '/CREATE\s+TABLE\s+IF\s+NOT\s+EXISTS\s+`?([A-Za-z0-9_]+)`?\s*\((.*?)\)\s*ENGINE/is',
    $schema,
    $tables,
    PREG_SET_ORDER
);

$tablePositions = [];
foreach ($tables as $position => $table) {
    $tablePositions[strtolower($table[1])] = $position;
}

foreach ($tables as $position => $table) {
    preg_match_all('/REFERENCES\s+`?([A-Za-z0-9_]+)`?/i', $table[2], $references);
    foreach ($references[1] as $reference) {
        $reference = strtolower($reference);
        if (isset($tablePositions[$reference]) && $tablePositions[$reference] > $position) {
            throw new RuntimeException(sprintf(
                'Table %s references %s before it exists in the fresh-install schema.',
                $table[1],
                $reference
            ));
        }
    }
}

if (preg_match('/INSERT\s+INTO\s+`?users`?/i', $tenantSeed) === 1) {
    throw new RuntimeException('Tenant seed must not install a shared sample user.');
}

echo "Multi-tenant schema checks passed.\n";
