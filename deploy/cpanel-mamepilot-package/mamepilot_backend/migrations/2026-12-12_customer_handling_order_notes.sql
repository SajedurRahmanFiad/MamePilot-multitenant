-- Add notes to the namespaced inbox order table used by shared tenant databases.
CALL sp_add_col('ch_customer_orders', 'notes', 'TEXT NULL');
