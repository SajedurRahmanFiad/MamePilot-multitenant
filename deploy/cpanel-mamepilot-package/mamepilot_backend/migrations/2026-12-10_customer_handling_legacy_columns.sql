-- Remove the obsolete namespaced columns after their values were copied.
ALTER TABLE ch_agent_playground_conversations
DROP COLUMN ch_messages;

ALTER TABLE ch_usage_counters
DROP COLUMN ch_conversations;

ALTER TABLE ch_usage_counters
DROP COLUMN ch_messages;
