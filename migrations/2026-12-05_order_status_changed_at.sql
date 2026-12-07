ALTER TABLE `orders`
  ADD COLUMN IF NOT EXISTS `status_changed_at` DATETIME NULL;
ALTER TABLE `orders`
  ADD INDEX IF NOT EXISTS `idx_orders_deleted_status_changed_at` (`deleted_at`, `status_changed_at`, `status`);

-- @keep-data-backfill
UPDATE orders o
LEFT JOIN (
  SELECT order_id, to_status, MAX(created_at) AS status_event_at
  FROM order_status_undo_events
  WHERE undone_at IS NULL
  GROUP BY order_id, to_status
) e ON e.order_id = o.id AND e.to_status = o.status
SET o.status_changed_at = COALESCE(
  e.status_event_at,
  CASE o.status
    WHEN 'Processing' THEN o.processed_at
    WHEN 'Courier assigned' THEN o.courier_assigned_at
    WHEN 'Picked' THEN o.picked_at
    WHEN 'Completed' THEN o.completed_at
    WHEN 'Returned' THEN o.returned_at
    WHEN 'Cancelled' THEN o.cancelled_at
    WHEN 'partially_delivered' THEN o.partial_delivered_at
    WHEN 'pending_partial' THEN o.partial_delivered_at
    WHEN 'pending_delivered' THEN o.partial_delivered_at
    WHEN 'Exchange processing' THEN o.exchange_processing_at
    WHEN 'Exchange picked' THEN o.exchange_picked_at
    WHEN 'Exchange delivered' THEN o.exchange_delivered_at
    WHEN 'Exchange returned' THEN o.exchange_returned_at
    WHEN 'Exchange cancelled' THEN o.exchange_cancelled_at
    WHEN 'Repair processing' THEN o.repair_processing_at
    WHEN 'Repair picked' THEN o.repair_picked_at
    WHEN 'Repair delivered' THEN o.repair_delivered_at
    WHEN 'Repair canceled' THEN o.repair_cancelled_at
    WHEN 'Repair returned' THEN o.repair_returned_at
    ELSE NULL
  END,
  o.created_at
)
WHERE o.status_changed_at IS NULL;
