-- @keep-data-backfill
CALL sp_add_col('customer_orders', 'notes', 'TEXT NULL');
