ALTER TABLE ch_messages
  ADD COLUMN IF NOT EXISTS source_channel VARCHAR(16) NULL AFTER sender;

ALTER TABLE ch_messages
  ADD INDEX IF NOT EXISTS idx_ch_messages_tenant_sender_created_source (tenant_id, sender, created_at, source_channel);
