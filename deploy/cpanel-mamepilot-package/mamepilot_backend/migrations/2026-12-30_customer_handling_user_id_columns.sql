-- Align inbox user references with the platform users.id width.
ALTER TABLE ch_conversations MODIFY assigned_staff_id VARCHAR(64) NULL;
ALTER TABLE ch_messages MODIFY sender_user_id VARCHAR(64) NULL;
