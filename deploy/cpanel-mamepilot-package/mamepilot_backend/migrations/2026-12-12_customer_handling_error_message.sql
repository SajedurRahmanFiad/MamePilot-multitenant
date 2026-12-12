-- @keep-data-backfill
CALL sp_add_col('ch_orchestration_runs', 'error_message', 'TEXT NULL');
