<?php
declare(strict_types=1);

require_once __DIR__ . '/../src/Services/MamePilotService.php';

$check = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};

$check(MamePilotService::isAppendableOrderStatus('Draft'), 'Draft orders must be appendable.');
$check(MamePilotService::isAppendableOrderStatus('Processing'), 'Processing orders must be appendable.');
$check(!MamePilotService::isAppendableOrderStatus('Courier assigned'), 'Courier-assigned orders must not be appendable.');
$check(!MamePilotService::isAppendableOrderStatus('Picked'), 'Picked orders must not be appendable.');
$check(!MamePilotService::isAppendableOrderStatus('Completed'), 'Completed orders must not be appendable.');

$selected = MamePilotService::selectAppendableOrder([
    ['id' => 'courier', 'status' => 'Courier assigned'],
    ['id' => 'processing', 'status' => 'Processing'],
    ['id' => 'draft', 'status' => 'Draft'],
]);
$check(($selected['id'] ?? '') === 'processing', 'The latest appendable order must be selected before later Draft rows.');
$check(MamePilotService::selectAppendableOrder([
    ['id' => 'courier', 'status' => 'Courier assigned'],
    ['id' => 'picked', 'status' => 'Picked'],
]) === null, 'Only Draft or Processing orders may be selected.');

echo "MamePilot order status contract passed.\n";
