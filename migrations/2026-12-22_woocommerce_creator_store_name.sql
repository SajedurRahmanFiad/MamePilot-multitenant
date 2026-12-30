-- Show the connected WooCommerce website name in the order "Created by" column.
-- Imported orders keep created_by = 'woocommerce-system'; the displayed name is
-- resolved through woocommerce_order_links -> woocommerce_stores, so renaming a
-- website under Settings > WooCommerce updates existing orders automatically.
-- Non-WooCommerce creators and WooCommerce orders without a linked store keep
-- the plain system user name ("WooCommerce").

ALTER TABLE woocommerce_order_links
  ADD INDEX IF NOT EXISTS idx_wc_order_links_order_id (order_id);

DROP VIEW IF EXISTS orders_with_customer_creator;

CREATE VIEW orders_with_customer_creator AS
SELECT
  o.id,
  o.order_number AS orderNumber,
  o.order_date AS orderDate,
  o.customer_id AS customerId,
  c.name AS customerName,
  c.phone AS customerPhone,
  c.address AS customerAddress,
  o.page_id AS pageId,
  o.created_by AS createdBy,
  CASE
    WHEN u.id = 'woocommerce-system' THEN COALESCE(
      (
        SELECT CONCAT('WooCommerce (', wcs.store_name, ')')
        FROM woocommerce_order_links wcl
        JOIN woocommerce_stores wcs ON wcs.id = wcl.store_id
        WHERE wcl.order_id = o.id
          AND TRIM(COALESCE(wcs.store_name, '')) <> ''
        ORDER BY wcl.created_at ASC
        LIMIT 1
      ),
      u.name
    )
    ELSE u.name
  END AS creatorName,
  o.status,
  o.items,
  o.subtotal,
  o.discount,
  o.vat_rate AS vatRate,
  o.vat_amount AS vatAmount,
  o.is_pos AS isPos,
  o.shipping,
  o.total,
  o.paid_amount AS paidAmount,
  o.notes,
  o.history,
  o.page_snapshot AS pageSnapshot,
  o.created_at AS createdAt,
  o.deleted_at AS deletedAt,
  o.deleted_by AS deletedBy,
  o.carrybee_consignment_id AS carrybeeConsignmentId,
  o.steadfast_consignment_id AS steadfastConsignmentId,
  o.steadfast_invoice AS steadfastInvoice,
  o.steadfast_tracking_link AS steadfastTrackingLink,
  o.paperfly_tracking_number AS paperflyTrackingNumber,
  o.pathao_consignment_id AS pathaoConsignmentId,
  o.exchange_courier AS exchangeCourier,
  o.exchange_steadfast_consignment_id AS exchangeSteadfastConsignmentId,
  o.exchange_carrybee_consignment_id AS exchangeCarrybeeConsignmentId,
  o.exchange_paperfly_tracking_number AS exchangePaperflyTrackingNumber,
  o.exchange_pathao_consignment_id AS exchangePathaoConsignmentId,
  o.exchange_courier_history AS exchangeCourierHistory,
  o.source_ad AS sourceAd,
  o.processed_at AS processedAt,
  o.courier_assigned_at AS courierAssignedAt,
  o.picked_at AS pickedAt,
  o.completed_at AS completedAt,
  o.returned_at AS returnedAt,
  o.cancelled_at AS cancelledAt,
  o.partial_delivered_at AS partialDeliveredAt,
  o.exchange_processing_at AS exchangeProcessingAt,
  o.exchange_picked_at AS exchangePickedAt,
  o.exchange_delivered_at AS exchangeDeliveredAt,
  o.exchange_returned_at AS exchangeReturnedAt,
  o.exchange_cancelled_at AS exchangeCancelledAt,
  o.partial_delivery_action_required AS partialDeliveryActionRequired,
  o.courier_return_action_required AS courierReturnActionRequired,
  o.payment_received_at AS paymentReceivedAt,
  o.refund_issued_at AS refundIssuedAt
FROM orders o
LEFT JOIN customers c ON c.id = o.customer_id
LEFT JOIN users u ON u.id = o.created_by
WHERE o.deleted_at IS NULL;
