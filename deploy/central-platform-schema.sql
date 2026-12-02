SET NAMES utf8mb4;
SET time_zone = '+00:00';

CREATE TABLE IF NOT EXISTS platform_administrators (
  id VARCHAR(64) NOT NULL,
  name VARCHAR(255) NOT NULL,
  email VARCHAR(255) NOT NULL,
  password_hash VARCHAR(255) NOT NULL,
  role VARCHAR(32) NOT NULL DEFAULT 'super_admin',
  status VARCHAR(32) NOT NULL DEFAULT 'active',
  last_login_at DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  deleted_at DATETIME NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_platform_admin_email (email)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS tenants (
  id VARCHAR(64) NOT NULL,
  slug VARCHAR(100) NOT NULL,
  name VARCHAR(255) NOT NULL,
  business_mode VARCHAR(64) NOT NULL DEFAULT 'general_retail',
  owner_name VARCHAR(255) NOT NULL,
  owner_email VARCHAR(255) NOT NULL,
  owner_phone VARCHAR(64) NOT NULL,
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
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  deleted_at DATETIME NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_tenants_slug (slug),
  UNIQUE KEY uq_tenants_owner_phone (owner_phone),
  KEY idx_tenants_status (status),
  KEY idx_tenants_provisioning (provisioning_status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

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
  CONSTRAINT fk_tenant_infrastructure_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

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
  feature_overrides_json LONGTEXT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_tenant_subscription_active (tenant_id),
  KEY idx_tenant_subscriptions_status (status),
  CONSTRAINT fk_tenant_subscriptions_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE,
  CONSTRAINT fk_tenant_subscriptions_plan FOREIGN KEY (plan_id) REFERENCES subscription_plans(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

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
