-- Persist inbox handoff state without changing existing conversations.
CALL sp_add_col('ch_conversations', 'handoff', 'TINYINT(1) NOT NULL DEFAULT 0');
