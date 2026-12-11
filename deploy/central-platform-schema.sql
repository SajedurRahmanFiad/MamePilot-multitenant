SET NAMES utf8mb4;
SET time_zone = '+00:00';

CREATE TABLE IF NOT EXISTS platform_administrators (
  id VARCHAR(64) NOT NULL,
  name VARCHAR(255) NOT NULL,
  email VARCHAR(255) NULL,
  phone VARCHAR(64) NULL,
  password_hash VARCHAR(255) NOT NULL,
  role VARCHAR(32) NOT NULL DEFAULT 'super_admin',
  status VARCHAR(32) NOT NULL DEFAULT 'active',
  last_login_at DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  deleted_at DATETIME NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_platform_admin_email (email),
  UNIQUE KEY uq_platform_admin_phone (phone)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE platform_administrators ADD COLUMN IF NOT EXISTS phone VARCHAR(64) NULL AFTER email;
ALTER TABLE platform_administrators MODIFY email VARCHAR(255) NULL;

CREATE TABLE IF NOT EXISTS platform_shared_settings (
  setting_key VARCHAR(64) NOT NULL,
  setting_value LONGTEXT NOT NULL,
  updated_by VARCHAR(64) NULL,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (setting_key),
  KEY idx_platform_shared_settings_updated_by (updated_by)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS tenants (
  id VARCHAR(64) NOT NULL,
  slug VARCHAR(100) NOT NULL,
  name VARCHAR(255) NOT NULL,
  business_mode VARCHAR(64) NOT NULL DEFAULT 'general_retail',
  owner_name VARCHAR(255) NULL,
  owner_email VARCHAR(255) NULL,
  owner_phone VARCHAR(64) NULL,
  status VARCHAR(32) NOT NULL DEFAULT 'provisioning',
  provisioning_status VARCHAR(32) NOT NULL DEFAULT 'pending',
  timezone VARCHAR(64) NOT NULL DEFAULT 'Asia/Dhaka',
  currency VARCHAR(16) NOT NULL DEFAULT 'BDT',
  locale VARCHAR(16) NOT NULL DEFAULT 'en',
  current_schema_version VARCHAR(64) NULL,
  app_version VARCHAR(32) NULL,
  suspended_at DATETIME NULL,
  suspension_reason TEXT NULL,
  activated_at DATETIME NULL,
  scheduled_deletion_at DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  deleted_at DATETIME NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_tenants_slug (slug),
  KEY idx_tenants_status (status),
  KEY idx_tenants_provisioning (provisioning_status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE tenants ADD COLUMN IF NOT EXISTS scheduled_deletion_at DATETIME NULL AFTER activated_at;

CREATE TABLE IF NOT EXISTS tenant_domains (
  id VARCHAR(64) NOT NULL,
  tenant_id VARCHAR(64) NOT NULL,
  hostname VARCHAR(255) NOT NULL,
  domain_type VARCHAR(32) NOT NULL DEFAULT 'subdomain',
  is_primary TINYINT(1) NOT NULL DEFAULT 1,
  status VARCHAR(32) NOT NULL DEFAULT 'pending',
  verification_status VARCHAR(32) NOT NULL DEFAULT 'pending',
  verification_token VARCHAR(128) NULL,
  dns_status VARCHAR(32) NOT NULL DEFAULT 'unknown',
  ssl_status VARCHAR(32) NOT NULL DEFAULT 'unknown',
  certificate_expires_at DATETIME NULL,
  redirect_to VARCHAR(255) NULL,
  activated_at DATETIME NULL,
  last_verified_at DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_tenant_domains_hostname (hostname),
  KEY idx_tenant_domains_tenant (tenant_id),
  KEY idx_tenant_domains_status (status),
  CONSTRAINT fk_tenant_domains_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS tenant_infrastructure (
  tenant_id VARCHAR(64) NOT NULL,
  node_id VARCHAR(64) NOT NULL DEFAULT 'default',
  host VARCHAR(255) NOT NULL DEFAULT '127.0.0.1',
  port INT NOT NULL DEFAULT 3306,
  database_name VARCHAR(100) NOT NULL,
  database_username VARCHAR(100) NOT NULL,
  credentials_encrypted LONGTEXT NULL,
  ai_support_database_name VARCHAR(100) NULL,
  ai_support_database_username VARCHAR(100) NULL,
  ai_support_credentials_encrypted LONGTEXT NULL,
  storage_disk VARCHAR(64) NOT NULL DEFAULT 'tenant',
  storage_prefix VARCHAR(255) NULL,
  health_status VARCHAR(32) NOT NULL DEFAULT 'unknown',
  database_size_bytes BIGINT UNSIGNED NOT NULL DEFAULT 0,
  last_health_check_at DATETIME NULL,
  last_backup_at DATETIME NULL,
  migration_status VARCHAR(32) NOT NULL DEFAULT 'pending',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (tenant_id),
  UNIQUE KEY uq_tenant_infrastructure_database (database_name),
  UNIQUE KEY uq_tenant_infrastructure_ai_support_database (ai_support_database_name),
  CONSTRAINT fk_tenant_infrastructure_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE tenant_infrastructure
  ADD COLUMN IF NOT EXISTS ai_support_database_name VARCHAR(100) NULL,
  ADD COLUMN IF NOT EXISTS ai_support_database_username VARCHAR(100) NULL,
  ADD COLUMN IF NOT EXISTS ai_support_credentials_encrypted LONGTEXT NULL,
  ADD UNIQUE INDEX IF NOT EXISTS uq_tenant_infrastructure_ai_support_database (ai_support_database_name);

CREATE TABLE IF NOT EXISTS subscription_plans (
  id VARCHAR(64) NOT NULL,
  plan_key VARCHAR(64) NOT NULL,
  name VARCHAR(255) NOT NULL,
  billing_cycle VARCHAR(32) NOT NULL DEFAULT 'monthly',
  monthly_price DECIMAL(12,2) NOT NULL DEFAULT 0,
  yearly_price DECIMAL(12,2) NOT NULL DEFAULT 0,
  features_json LONGTEXT NULL,
  limits_json LONGTEXT NULL,
  status VARCHAR(32) NOT NULL DEFAULT 'active',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_subscription_plans_key (plan_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS tenant_subscriptions (
  id VARCHAR(64) NOT NULL,
  tenant_id VARCHAR(64) NOT NULL,
  plan_id VARCHAR(64) NOT NULL,
  status VARCHAR(32) NOT NULL DEFAULT 'trial',
  billing_cycle VARCHAR(32) NOT NULL DEFAULT 'monthly',
  trial_ends_at DATETIME NULL,
  starts_at DATETIME NOT NULL,
  ends_at DATETIME NULL,
  monthly_price_override DECIMAL(12,2) NULL,
  yearly_price_override DECIMAL(12,2) NULL,
  feature_overrides_json LONGTEXT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_tenant_subscription_active (tenant_id),
  KEY idx_tenant_subscriptions_status (status),
  CONSTRAINT fk_tenant_subscriptions_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE,
  CONSTRAINT fk_tenant_subscriptions_plan FOREIGN KEY (plan_id) REFERENCES subscription_plans(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE tenant_subscriptions ADD COLUMN IF NOT EXISTS monthly_price_override DECIMAL(12,2) NULL AFTER ends_at;
ALTER TABLE tenant_subscriptions ADD COLUMN IF NOT EXISTS yearly_price_override DECIMAL(12,2) NULL AFTER monthly_price_override;

CREATE TABLE IF NOT EXISTS provisioning_jobs (
  id VARCHAR(64) NOT NULL,
  tenant_id VARCHAR(64) NOT NULL,
  status VARCHAR(32) NOT NULL DEFAULT 'pending',
  current_step VARCHAR(64) NULL,
  attempt_count INT NOT NULL DEFAULT 0,
  error_message TEXT NULL,
  payload_json LONGTEXT NULL,
  started_at DATETIME NULL,
  completed_at DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_provisioning_jobs_tenant (tenant_id),
  KEY idx_provisioning_jobs_status (status),
  CONSTRAINT fk_provisioning_jobs_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS provisioning_steps (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  job_id VARCHAR(64) NOT NULL,
  step_key VARCHAR(64) NOT NULL,
  status VARCHAR(32) NOT NULL DEFAULT 'pending',
  message TEXT NULL,
  started_at DATETIME NULL,
  completed_at DATETIME NULL,
  retry_count INT NOT NULL DEFAULT 0,
  PRIMARY KEY (id),
  UNIQUE KEY uq_provisioning_steps_job_key (job_id, step_key),
  KEY idx_provisioning_steps_status (status),
  CONSTRAINT fk_provisioning_steps_job FOREIGN KEY (job_id) REFERENCES provisioning_jobs(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS platform_audit_logs (
  id VARCHAR(64) NOT NULL,
  actor_type VARCHAR(32) NOT NULL,
  actor_id VARCHAR(64) NULL,
  action VARCHAR(128) NOT NULL,
  tenant_id VARCHAR(64) NULL,
  ip_address VARCHAR(45) NULL,
  details_json LONGTEXT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_platform_audit_tenant (tenant_id),
  KEY idx_platform_audit_action (action),
  KEY idx_platform_audit_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS meta_connections (
  id VARCHAR(64) NOT NULL,
  tenant_id VARCHAR(64) NOT NULL,
  provider VARCHAR(32) NOT NULL,
  status VARCHAR(32) NOT NULL DEFAULT 'pending',
  credentials_encrypted LONGTEXT NULL,
  health_status VARCHAR(32) NOT NULL DEFAULT 'unknown',
  last_sync_at DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_meta_connections_tenant (tenant_id),
  CONSTRAINT fk_meta_connections_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS meta_asset_mappings (
  id VARCHAR(64) NOT NULL,
  connection_id VARCHAR(64) NOT NULL,
  tenant_id VARCHAR(64) NOT NULL,
  asset_type VARCHAR(32) NOT NULL,
  asset_id VARCHAR(255) NOT NULL,
  status VARCHAR(32) NOT NULL DEFAULT 'active',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_meta_asset (asset_type, asset_id),
  KEY idx_meta_asset_tenant (tenant_id),
  CONSTRAINT fk_meta_asset_connection FOREIGN KEY (connection_id) REFERENCES meta_connections(id) ON DELETE CASCADE,
  CONSTRAINT fk_meta_asset_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS platform_roles (
  id VARCHAR(64) NOT NULL,
  role_key VARCHAR(64) NOT NULL,
  name VARCHAR(255) NOT NULL,
  description TEXT NULL,
  is_system TINYINT(1) NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_platform_roles_key (role_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS platform_permissions (
  id VARCHAR(64) NOT NULL,
  permission_key VARCHAR(128) NOT NULL,
  name VARCHAR(255) NOT NULL,
  description TEXT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_platform_permissions_key (permission_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS platform_role_permissions (
  role_id VARCHAR(64) NOT NULL,
  permission_id VARCHAR(64) NOT NULL,
  PRIMARY KEY (role_id, permission_id),
  CONSTRAINT fk_role_permissions_role FOREIGN KEY (role_id) REFERENCES platform_roles(id) ON DELETE CASCADE,
  CONSTRAINT fk_role_permissions_permission FOREIGN KEY (permission_id) REFERENCES platform_permissions(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS platform_administrator_sessions (
  id VARCHAR(64) NOT NULL,
  administrator_id VARCHAR(64) NOT NULL,
  token_hash VARCHAR(64) NOT NULL,
  expires_at DATETIME NOT NULL,
  revoked_at DATETIME NULL,
  ip_address VARCHAR(45) NULL,
  user_agent VARCHAR(500) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_platform_session_token (token_hash),
  KEY idx_platform_sessions_admin (administrator_id),
  CONSTRAINT fk_platform_sessions_admin FOREIGN KEY (administrator_id) REFERENCES platform_administrators(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS platform_security_events (
  id VARCHAR(64) NOT NULL,
  event_type VARCHAR(64) NOT NULL,
  administrator_id VARCHAR(64) NULL,
  tenant_id VARCHAR(64) NULL,
  ip_address VARCHAR(45) NULL,
  details_json LONGTEXT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_security_events_type (event_type),
  KEY idx_security_events_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS subscription_feature_overrides (
  id VARCHAR(64) NOT NULL,
  tenant_id VARCHAR(64) NOT NULL,
  feature_key VARCHAR(128) NOT NULL,
  enabled TINYINT(1) NOT NULL DEFAULT 1,
  limit_value BIGINT UNSIGNED NULL,
  starts_at DATETIME NULL,
  ends_at DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_subscription_override (tenant_id, feature_key),
  CONSTRAINT fk_subscription_override_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS subscription_payments (
  id VARCHAR(64) NOT NULL,
  tenant_id VARCHAR(64) NOT NULL,
  subscription_id VARCHAR(64) NULL,
  invoice_id VARCHAR(64) NULL,
  amount DECIMAL(12,2) NOT NULL,
  currency VARCHAR(16) NOT NULL DEFAULT 'BDT',
  status VARCHAR(32) NOT NULL,
  gateway VARCHAR(64) NULL,
  gateway_reference VARCHAR(255) NULL,
  paid_at DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_subscription_payment_gateway (gateway, gateway_reference),
  KEY idx_subscription_payments_tenant (tenant_id),
  KEY idx_subscription_payments_status (status),
  CONSTRAINT fk_subscription_payment_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS subscription_invoices (
  id VARCHAR(64) NOT NULL,
  tenant_id VARCHAR(64) NOT NULL,
  subscription_id VARCHAR(64) NULL,
  invoice_number VARCHAR(64) NOT NULL,
  amount DECIMAL(12,2) NOT NULL,
  currency VARCHAR(16) NOT NULL DEFAULT 'BDT',
  status VARCHAR(32) NOT NULL DEFAULT 'draft',
  issued_at DATETIME NULL,
  due_at DATETIME NULL,
  paid_at DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_subscription_invoice_number (invoice_number),
  KEY idx_subscription_invoices_tenant (tenant_id),
  CONSTRAINT fk_subscription_invoice_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS subscription_coupons (
  id VARCHAR(64) NOT NULL,
  code VARCHAR(64) NOT NULL,
  discount_type VARCHAR(16) NOT NULL,
  discount_value DECIMAL(12,2) NOT NULL,
  max_redemptions INT UNSIGNED NULL,
  redemption_count INT UNSIGNED NOT NULL DEFAULT 0,
  starts_at DATETIME NULL,
  ends_at DATETIME NULL,
  status VARCHAR(32) NOT NULL DEFAULT 'active',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_subscription_coupons_code (code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS infrastructure_nodes (
  id VARCHAR(64) NOT NULL,
  name VARCHAR(255) NOT NULL,
  host VARCHAR(255) NOT NULL,
  node_type VARCHAR(32) NOT NULL DEFAULT 'database',
  status VARCHAR(32) NOT NULL DEFAULT 'active',
  capacity_limit BIGINT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_infrastructure_nodes_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS tenant_backup_records (
  id VARCHAR(64) NOT NULL,
  tenant_id VARCHAR(64) NOT NULL,
  backup_type VARCHAR(32) NOT NULL DEFAULT 'full',
  status VARCHAR(32) NOT NULL DEFAULT 'pending',
  storage_location VARCHAR(1024) NULL,
  size_bytes BIGINT UNSIGNED NOT NULL DEFAULT 0,
  started_at DATETIME NULL,
  completed_at DATETIME NULL,
  error_message TEXT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_tenant_backups_tenant (tenant_id),
  KEY idx_tenant_backups_status (status),
  CONSTRAINT fk_tenant_backups_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS tenant_restore_operations (
  id VARCHAR(64) NOT NULL,
  tenant_id VARCHAR(64) NOT NULL,
  backup_id VARCHAR(64) NULL,
  status VARCHAR(32) NOT NULL DEFAULT 'pending',
  requested_by VARCHAR(64) NULL,
  started_at DATETIME NULL,
  completed_at DATETIME NULL,
  error_message TEXT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_tenant_restores_tenant (tenant_id),
  CONSTRAINT fk_tenant_restores_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS platform_announcements (
  id VARCHAR(64) NOT NULL,
  title VARCHAR(255) NOT NULL,
  body TEXT NOT NULL,
  severity VARCHAR(32) NOT NULL DEFAULT 'info',
  starts_at DATETIME NULL,
  ends_at DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_platform_announcements_dates (starts_at, ends_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS platform_webhook_events (
  id VARCHAR(64) NOT NULL,
  provider VARCHAR(32) NOT NULL,
  event_key VARCHAR(255) NULL,
  tenant_id VARCHAR(64) NULL,
  asset_id VARCHAR(255) NULL,
  status VARCHAR(32) NOT NULL DEFAULT 'received',
  payload_json LONGTEXT NULL,
  error_message TEXT NULL,
  received_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  processed_at DATETIME NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_platform_webhook_event (provider, event_key),
  KEY idx_platform_webhook_tenant (tenant_id),
  KEY idx_platform_webhook_status (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS integration_health (
  id VARCHAR(64) NOT NULL,
  tenant_id VARCHAR(64) NOT NULL,
  provider VARCHAR(32) NOT NULL,
  status VARCHAR(32) NOT NULL DEFAULT 'unknown',
  last_error TEXT NULL,
  last_sync_at DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_integration_health (tenant_id, provider),
  CONSTRAINT fk_integration_health_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Tenant access and capabilities now come from tenants.slug and the assigned
-- subscription plan. Remove the former license-key registry on every install.
DROP TABLE IF EXISTS legacy_webhook_subscriptions;
DROP TABLE IF EXISTS legacy_deployment_users;
DROP TABLE IF EXISTS legacy_licenses;
DROP TABLE IF EXISTS legacy_license_tiers;

CREATE TABLE IF NOT EXISTS legacy_maintenance_settings (
  id VARCHAR(64) NOT NULL,
  enabled TINYINT(1) NOT NULL DEFAULT 0,
  target_deployments LONGTEXT NULL,
  deployment_scope VARCHAR(32) NOT NULL DEFAULT 'all',
  image_url VARCHAR(1000) NULL,
  caption VARCHAR(500) NULL,
  subtitle TEXT NULL,
  explanation TEXT NULL,
  ends_at DATETIME NULL,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS legacy_notifications (
  id VARCHAR(64) NOT NULL,
  subject VARCHAR(255) NOT NULL,
  content_html LONGTEXT NOT NULL,
  target_roles LONGTEXT NOT NULL,
  target_deployments LONGTEXT NULL,
  deployment_scope VARCHAR(32) NOT NULL DEFAULT 'all',
  starts_at DATETIME NULL,
  ends_at DATETIME NULL,
  action_config LONGTEXT NULL,
  metadata LONGTEXT NULL,
  system_key VARCHAR(128) NULL,
  created_by VARCHAR(255) NULL,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  is_system_generated TINYINT(1) NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_legacy_notifications_system_key (system_key),
  KEY idx_legacy_notifications_active_dates (is_active, starts_at, ends_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS legacy_notification_receipts (
  notification_id VARCHAR(64) NOT NULL,
  user_id VARCHAR(64) NOT NULL,
  tenant_slug VARCHAR(128) NULL,
  user_name VARCHAR(255) NULL,
  user_role VARCHAR(64) NULL,
  is_read TINYINT(1) NOT NULL DEFAULT 0,
  read_at DATETIME NULL,
  action_result VARCHAR(32) NULL,
  acted_at DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (notification_id, user_id),
  KEY idx_legacy_receipts_tenant (tenant_slug),
  KEY idx_legacy_receipts_user_read (user_id, is_read, read_at),
  CONSTRAINT fk_legacy_receipts_notification FOREIGN KEY (notification_id) REFERENCES legacy_notifications(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE legacy_notification_receipts
  ADD COLUMN IF NOT EXISTS tenant_slug VARCHAR(128) NULL AFTER user_id,
  DROP INDEX IF EXISTS idx_legacy_receipts_license,
  DROP COLUMN IF EXISTS license_key,
  ADD INDEX IF NOT EXISTS idx_legacy_receipts_tenant (tenant_slug);
