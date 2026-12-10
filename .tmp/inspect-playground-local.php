<?php
declare(strict_types=1);

$_SERVER['HTTP_HOST'] = 'cymbah.localhost';
require dirname(__DIR__) . '/customer-handling-system/backend/bootstrap.php';
$runs = Database::fetchAll(
    "SELECT j.id, j.status, j.created_at, j.locked_by, j.locked_at, j.finished_at,
            j.error_message, j.locked_by, j.locked_at, p.status AS playground_status,
            p.assistant_message_id, p.conversation_id
     FROM jobs j
     LEFT JOIN agent_playground_jobs p ON p.job_id = j.id
     WHERE j.kind = 'playground_orchestration'
     ORDER BY j.created_at DESC LIMIT 10"
);
foreach ($runs as &$run) {
    $run['error_message'] = $run['error_message'] === null ? null : mb_substr((string) $run['error_message'], 0, 300);
    if (!empty($run['conversation_id'])) {
        $conversation = Database::fetchOne('SELECT messages FROM agent_playground_conversations WHERE id = :id', ['id' => $run['conversation_id']]);
        $messages = Database::decodeJson($conversation['messages'] ?? null) ?: [];
        foreach ($messages as $message) {
            if (($message['id'] ?? '') !== ($run['assistant_message_id'] ?? '')) continue;
            $run['assistant'] = [
                'pending' => $message['pending'] ?? null,
                'text' => $message['text'] ?? null,
                'activity' => array_map(static fn(array $event): array => array_intersect_key($event, array_flip(['stage', 'status', 'agentId', 'tool', 'toolName', 'message', 'error', 'at'])), (array) ($message['activity'] ?? [])),
            ];
            break;
        }
    }
}
unset($run);
echo json_encode($runs, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), PHP_EOL;
