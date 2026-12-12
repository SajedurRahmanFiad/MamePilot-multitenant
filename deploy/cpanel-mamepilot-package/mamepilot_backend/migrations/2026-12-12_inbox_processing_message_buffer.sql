-- Keep messages arriving during a live inbox run attached to that run.
CALL sp_add_col('ch_conversations', 'ai_processing_buffer', 'JSON NULL');
