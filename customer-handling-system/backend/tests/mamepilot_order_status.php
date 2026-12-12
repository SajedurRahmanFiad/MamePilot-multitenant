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
$check(MamePilotService::statusForExistingOrder(['status' => 'Processing']) === 'Processing', 'Updating an existing Processing order must preserve Processing.');
$check(MamePilotService::statusForExistingOrder(['status' => 'Draft']) === 'Draft', 'Updating an existing Draft order must preserve Draft.');
$check(MamePilotService::statusForExistingOrder(null) === 'Draft', 'A new MamePilot order must start in Draft.');

$syncOrderNotes = new ReflectionMethod(MamePilotService::class, 'syncOrderNotes');
$syncOrderNotes->setAccessible(true);
$check($syncOrderNotes->invoke(null, ['notes' => '  Leave at the gate  ']) === 'Leave at the gate', 'MamePilot order synchronization must preserve trimmed notes.');
$check($syncOrderNotes->invoke(null, ['notes' => '   ']) === null, 'Blank order notes must not be sent to MamePilot.');

echo "MamePilot order status contract passed.\n";
