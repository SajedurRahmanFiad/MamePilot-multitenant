-- Store staff actions requested by the customer during order handoff.
CALL sp_add_col('ch_conversations', 'order_action_request', 'JSON NULL');
