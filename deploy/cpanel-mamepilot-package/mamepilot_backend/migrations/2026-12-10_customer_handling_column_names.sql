-- Restore child-app column names while preserving any usage and playground data.
CALL sp_add_col('ch_usage_counters', 'conversations', 'INT UNSIGNED NOT NULL DEFAULT 0');
CALL sp_add_col('ch_usage_counters', 'messages', 'INT UNSIGNED NOT NULL DEFAULT 0');
UPDATE ch_usage_counters
SET conversations = ch_conversations,
    messages = ch_messages;

CALL sp_add_col('ch_agent_playground_conversations', 'messages', 'JSON NULL');
UPDATE ch_agent_playground_conversations
SET messages = ch_messages
WHERE ch_messages IS NOT NULL;
ALTER TABLE ch_agent_playground_conversations
MODIFY COLUMN messages JSON NOT NULL;
