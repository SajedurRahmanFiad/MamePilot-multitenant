-- Add customer-facing product details and per-conversation customer memory.
-- sp_add_col is idempotent in both schema-only generation and the migration runner.
CALL sp_add_col('products', 'description', 'LONGTEXT NULL');
CALL sp_add_col('products', 'gallery', 'JSON NULL');
CALL sp_add_col('ch_conversations', 'profile_name', 'VARCHAR(255) NULL');
CALL sp_add_col('ch_conversations', 'profile_phone', 'VARCHAR(64) NULL');
CALL sp_add_col('ch_conversations', 'profile_address', 'TEXT NULL');
CALL sp_add_col('ch_conversations', 'interested_products', 'JSON NULL');
CALL sp_add_col('ch_conversations', 'profile_summary', 'TEXT NULL');
