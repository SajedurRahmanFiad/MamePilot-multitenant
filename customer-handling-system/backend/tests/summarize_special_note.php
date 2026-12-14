<?php
declare(strict_types=1);

/**
 * summarize_conversation must only touch the inbox sidebar Special note when a
 * significant fact is detected, and must never duplicate or clobber it.
 */

final class Database
{
    public static string $profileSummary = '';
    public static int $updates = 0;

    public static function scalar(string $query, array $params = []): mixed
    {
        if (!str_contains($query, 'SELECT profile_summary FROM conversations')) throw new RuntimeException('Unexpected scalar query.');
        return self::$profileSummary === '' ? null : self::$profileSummary;
    }

    public static function update(string $table, array $values, string $where, array $params = []): void
    {
        if ($table !== 'conversations') throw new RuntimeException('Only the conversation profile may be updated.');
        if (!str_contains($where, 'tenant_id')) throw new RuntimeException('The update must stay tenant-scoped.');
        self::$profileSummary = (string) ($values['profile_summary'] ?? '');
        self::$updates++;
    }
}

require_once __DIR__ . '/../src/Services/AgentIntelligentToolService.php';
require_once __DIR__ . '/../src/Services/AgentToolExecutor.php';

$check = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};

$append = new ReflectionMethod(AgentIntelligentToolService::class, 'appendSpecialNote');
$append->setAccessible(true);

// A first significant note populates the empty field.
Database::$profileSummary = '';
Database::$updates = 0;
$append->invoke(null, 'tenant-1', 'conversation-1', 'Customer prefers delivery after 8 PM.');
$check(Database::$profileSummary === 'Customer prefers delivery after 8 PM.', 'A significant note must populate the empty Special note.');
$check(Database::$updates === 1, 'Populating the Special note must write exactly once.');

// A further note is appended, never replacing the earlier one.
$append->invoke(null, 'tenant-1', 'conversation-1', 'Do not call before noon.');
$check(
    Database::$profileSummary === "Customer prefers delivery after 8 PM.\nDo not call before noon.",
    'A new significant note must be appended to the existing Special note.'
);

// A blank note writes nothing.
Database::$updates = 0;
$append->invoke(null, 'tenant-1', 'conversation-1', "   \n  ");
$check(Database::$updates === 0 && Database::$profileSummary === "Customer prefers delivery after 8 PM.\nDo not call before noon.", 'A blank note must leave the Special note unchanged.');

// A note already recorded (any casing) is not written again.
$append->invoke(null, 'tenant-1', 'conversation-1', 'customer prefers delivery after 8 pm');
$check(Database::$updates === 0, 'A note already present must not be written again.');

// Ordinary summarization with nothing significant leaves no trace: the model
// returns an empty note, which must never create a write.
$append->invoke(null, 'tenant-1', 'conversation-1', '');
$check(Database::$updates === 0, 'An empty model note must not write to the Special note.');

// The stored note stays bounded.
$long = str_repeat('Important durable fact. ', 200);
$append->invoke(null, 'tenant-1', 'conversation-1', $long);
$check(mb_strlen(Database::$profileSummary) <= 2000, 'The Special note must stay within the 2000 character profile limit.');

// The tool description tells the model the note may be populated.
$tools = (new ReflectionClass(AgentToolExecutor::class))->getConstant('TOOLS');
$check(str_contains($tools['summarize_conversation']['description'], 'Special note'), 'The summarize_conversation description must document the sidebar Special note behavior.');

echo "Summarize special-note checks passed.\n";
