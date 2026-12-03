CREATE TABLE IF NOT EXISTS app_capability_settings (
  id VARCHAR(64) NOT NULL,
  capabilities LONGTEXT NULL,
  show_inactive_subscription_features TINYINT(1) NOT NULL DEFAULT 1,
  maintenance_enabled TINYINT(1) NOT NULL DEFAULT 0,
  maintenance_image_url VARCHAR(1000) NULL,
  maintenance_caption VARCHAR(500) NULL,
  maintenance_subtitle TEXT NULL,
  maintenance_explanation TEXT NULL,
  maintenance_ends_at DATETIME NULL,
  business_mode VARCHAR(32) NOT NULL DEFAULT 'general_retail',
  copyright_name VARCHAR(255) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS payment_gateway_settings (
  id VARCHAR(64) NOT NULL,
  piprapay_base_url VARCHAR(500) NULL,
  piprapay_api_key VARCHAR(500) NULL,
  piprapay_merchant_id VARCHAR(255) NULL,
  piprapay_ipn_secret VARCHAR(500) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE service_subscription_settings
  ADD COLUMN IF NOT EXISTS plan_name VARCHAR(255) NULL,
  ADD COLUMN IF NOT EXISTS billing_interval VARCHAR(32) NULL,
  ADD COLUMN IF NOT EXISTS subscription_status VARCHAR(64) NOT NULL DEFAULT 'unconfigured',
  ADD COLUMN IF NOT EXISTS current_period_end DATETIME NULL;

ALTER TABLE service_subscription_payments
  ADD COLUMN IF NOT EXISTS local_reference VARCHAR(255) NULL,
  ADD COLUMN IF NOT EXISTS gateway_payment_id VARCHAR(255) NULL,
  ADD COLUMN IF NOT EXISTS gateway_name VARCHAR(64) NULL,
  ADD COLUMN IF NOT EXISTS billing_interval VARCHAR(32) NULL,
  ADD COLUMN IF NOT EXISTS invoice_url VARCHAR(500) NULL,
  ADD COLUMN IF NOT EXISTS raw_payload LONGTEXT NULL;

CREATE TABLE IF NOT EXISTS payment_webhook_logs (
  id VARCHAR(64) NOT NULL,
  gateway VARCHAR(64) NOT NULL,
  event_id VARCHAR(255) NULL,
  local_reference VARCHAR(255) NULL,
  status VARCHAR(64) NULL,
  verified TINYINT(1) NOT NULL DEFAULT 0,
  raw_payload LONGTEXT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_payment_webhook_logs_gateway_event (gateway, event_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
