-- MamePilot production-safe schema-only migration.

-- Generated from backend/database/schema.sql plus migrations/*.sql.

-- Contains row-preserving DDL only: no seed inserts and no business-row updates.

-- Statements tagged "-- @keep-data-backfill" are retained: routine derived-data

-- backfills that only fill NULL columns and are safe to re-run on every deployment.

-- Helper procedures make row-preserving column and index changes idempotent on
-- MariaDB and MySQL versions that do not support every IF NOT EXISTS form.
DROP PROCEDURE IF EXISTS sp_add_col;
DELIMITER $$
CREATE PROCEDURE sp_add_col(IN p_table VARCHAR(64), IN p_column VARCHAR(64), IN p_definition TEXT)
BEGIN
  IF NOT EXISTS (
    SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = p_table AND COLUMN_NAME = p_column
  ) THEN
    SET @sql = CONCAT('ALTER TABLE `', p_table, '` ADD COLUMN `', p_column, '` ', p_definition);
    PREPARE stmt FROM @sql;
    EXECUTE stmt;
    DEALLOCATE PREPARE stmt;
  END IF;
END $$
DELIMITER ;

DROP PROCEDURE IF EXISTS sp_modify_col;
DELIMITER $$
CREATE PROCEDURE sp_modify_col(IN p_table VARCHAR(64), IN p_column VARCHAR(64), IN p_definition TEXT)
BEGIN
  IF EXISTS (
    SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = p_table AND COLUMN_NAME = p_column
  ) THEN
    SET @sql = CONCAT('ALTER TABLE `', p_table, '` MODIFY COLUMN `', p_column, '` ', p_definition);
    PREPARE stmt FROM @sql;
    EXECUTE stmt;
    DEALLOCATE PREPARE stmt;
  END IF;
END $$
DELIMITER ;

DROP PROCEDURE IF EXISTS sp_drop_col;
DELIMITER $$
CREATE PROCEDURE sp_drop_col(IN p_table VARCHAR(64), IN p_column VARCHAR(64))
BEGIN
  IF EXISTS (
    SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = p_table AND COLUMN_NAME = p_column
  ) THEN
    SET @sql = CONCAT('ALTER TABLE `', p_table, '` DROP COLUMN `', p_column, '`');
    PREPARE stmt FROM @sql;
    EXECUTE stmt;
    DEALLOCATE PREPARE stmt;
  END IF;
END $$
DELIMITER ;

DROP PROCEDURE IF EXISTS sp_create_idx;
DELIMITER $$
CREATE PROCEDURE sp_create_idx(IN p_table VARCHAR(64), IN p_index VARCHAR(64), IN p_columns TEXT)
BEGIN
  IF NOT EXISTS (
    SELECT 1 FROM INFORMATION_SCHEMA.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = p_table AND INDEX_NAME = p_index
  ) THEN
    SET @sql = CONCAT('CREATE INDEX `', p_index, '` ON `', p_table, '` (', p_columns, ')');
    PREPARE stmt FROM @sql;
    EXECUTE stmt;
    DEALLOCATE PREPARE stmt;
  END IF;
END $$
DELIMITER ;

DROP PROCEDURE IF EXISTS sp_create_unique_idx;
DELIMITER $$
CREATE PROCEDURE sp_create_unique_idx(IN p_table VARCHAR(64), IN p_index VARCHAR(64), IN p_columns TEXT)
BEGIN
  IF NOT EXISTS (
    SELECT 1 FROM INFORMATION_SCHEMA.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = p_table AND INDEX_NAME = p_index
  ) THEN
    SET @sql = CONCAT('CREATE UNIQUE INDEX `', p_index, '` ON `', p_table, '` (', p_columns, ')');
    PREPARE stmt FROM @sql;
    EXECUTE stmt;
    DEALLOCATE PREPARE stmt;
  END IF;
END $$
DELIMITER ;

DROP PROCEDURE IF EXISTS sp_drop_idx;
DELIMITER $$
CREATE PROCEDURE sp_drop_idx(IN p_table VARCHAR(64), IN p_index VARCHAR(64))
BEGIN
  IF EXISTS (
    SELECT 1 FROM INFORMATION_SCHEMA.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = p_table AND INDEX_NAME = p_index
  ) THEN
    SET @sql = CONCAT('ALTER TABLE `', p_table, '` DROP INDEX `', p_index, '`');
    PREPARE stmt FROM @sql;
    EXECUTE stmt;
    DEALLOCATE PREPARE stmt;
  END IF;
END $$
DELIMITER ;

DROP PROCEDURE IF EXISTS sp_drop_fk;
DELIMITER $$
CREATE PROCEDURE sp_drop_fk(IN p_table VARCHAR(64), IN p_fk_name VARCHAR(64))
BEGIN
  IF EXISTS (
    SELECT 1 FROM INFORMATION_SCHEMA.TABLE_CONSTRAINTS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = p_table AND CONSTRAINT_NAME = p_fk_name AND CONSTRAINT_TYPE = 'FOREIGN KEY'
  ) THEN
    SET @sql = CONCAT('ALTER TABLE `', p_table, '` DROP FOREIGN KEY `', p_fk_name, '`');
    PREPARE stmt FROM @sql;
    EXECUTE stmt;
    DEALLOCATE PREPARE stmt;
  END IF;
END $$
DELIMITER ;

DROP PROCEDURE IF EXISTS sp_add_fk;
DELIMITER $$
CREATE PROCEDURE sp_add_fk(IN p_table VARCHAR(64), IN p_fk_name VARCHAR(64), IN p_columns TEXT, IN p_ref_table VARCHAR(64), IN p_ref_columns TEXT, IN p_extras TEXT)
BEGIN
  IF NOT EXISTS (
    SELECT 1 FROM INFORMATION_SCHEMA.TABLE_CONSTRAINTS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = p_table AND CONSTRAINT_NAME = p_fk_name AND CONSTRAINT_TYPE = 'FOREIGN KEY'
  ) THEN
    SET @sql = CONCAT('ALTER TABLE `', p_table, '` ADD CONSTRAINT `', p_fk_name, '` FOREIGN KEY ', p_columns, ' REFERENCES `', p_ref_table, '` ', p_ref_columns, ' ', p_extras);
    PREPARE stmt FROM @sql;
    EXECUTE stmt;
    DEALLOCATE PREPARE stmt;
  END IF;
END $$
DELIMITER ;

-- MamePilot pure schema file.
-- Safe for fresh installs and repeated production updates.
-- This file must not contain INSERT/seed data.

SET NAMES utf8mb4;

SET time_zone = '+00:00';

CREATE TABLE IF NOT EXISTS users (
  id VARCHAR(64) NOT NULL,
  name VARCHAR(255) NOT NULL,
  phone VARCHAR(64) NOT NULL,
  role VARCHAR(32) NOT NULL,
  is_system TINYINT(1) NOT NULL DEFAULT 0,
  image LONGTEXT NULL,
  email VARCHAR(255) NULL,
  address TEXT NULL,
  birthday DATE NULL,
  nid_passport_copy LONGTEXT NULL,
  gender VARCHAR(32) NULL,
  blood_group VARCHAR(16) NULL,
  nationality VARCHAR(128) NULL,
  cv LONGTEXT NULL,
  is_commission_based TINYINT(1) NOT NULL DEFAULT 0,
  fixed_salary DECIMAL(12,2) NULL,
  unit_amount DECIMAL(12,2) NULL,
  unit_amount_type VARCHAR(16) NULL DEFAULT 'amount',
  password_hash VARCHAR(255) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  deleted_at DATETIME NULL,
  deleted_by VARCHAR(64) NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_users_phone (phone),
  KEY idx_users_role (role),
  KEY idx_users_created_at (created_at),
  KEY idx_users_deleted_at (deleted_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CALL sp_add_col('users', 'unit_amount_type', 'VARCHAR(16) NULL DEFAULT ''amount''');

CREATE TABLE IF NOT EXISTS customers (
  id VARCHAR(64) NOT NULL,
  name VARCHAR(255) NOT NULL,
  phone VARCHAR(64) NOT NULL,
  address TEXT NULL,
  age INT NULL,
  gender VARCHAR(32) NULL,
  date_of_birth DATE NULL,
  weight DECIMAL(8,2) NULL,
  height DECIMAL(8,2) NULL,
  blood_group VARCHAR(16) NULL,
  guardian_name VARCHAR(255) NULL,
  emergency_contact VARCHAR(64) NULL,
  additional_notes TEXT NULL,
  total_orders INT NOT NULL DEFAULT 0,
  due_amount DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  fraud_check_result LONGTEXT NULL,
  fraud_check_percentage DECIMAL(5,2) NULL,
  fraud_check_phone VARCHAR(64) NULL,
  fraud_checked_at DATETIME NULL,
  created_by VARCHAR(64) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  deleted_at DATETIME NULL,
  deleted_by VARCHAR(64) NULL,
  PRIMARY KEY (id),
  KEY idx_customers_name (name),
  KEY idx_customers_phone (phone),
  KEY idx_customers_created_by (created_by),
  KEY idx_customers_created_at (created_at),
  KEY idx_customers_deleted_at (deleted_at),
  KEY idx_customers_deleted_created_at (deleted_at, created_at),
  CONSTRAINT fk_customers_created_by FOREIGN KEY (created_by) REFERENCES users (id) ON DELETE SET NULL,
  CONSTRAINT fk_customers_deleted_by FOREIGN KEY (deleted_by) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CALL sp_add_col('customers', 'fraud_check_result', 'LONGTEXT NULL');
CALL sp_add_col('customers', 'fraud_check_percentage', 'DECIMAL(5,2) NULL');
CALL sp_add_col('customers', 'fraud_check_phone', 'VARCHAR(64) NULL');
CALL sp_add_col('customers', 'fraud_checked_at', 'DATETIME NULL');
CALL sp_add_col('customers', 'age', 'INT NULL');
CALL sp_add_col('customers', 'gender', 'VARCHAR(32) NULL');
CALL sp_add_col('customers', 'date_of_birth', 'DATE NULL');
CALL sp_add_col('customers', 'weight', 'DECIMAL(8,2) NULL');
CALL sp_add_col('customers', 'height', 'DECIMAL(8,2) NULL');
CALL sp_add_col('customers', 'blood_group', 'VARCHAR(16) NULL');
CALL sp_add_col('customers', 'guardian_name', 'VARCHAR(255) NULL');
CALL sp_add_col('customers', 'emergency_contact', 'VARCHAR(64) NULL');
CALL sp_add_col('customers', 'additional_notes', 'TEXT NULL');

CREATE TABLE IF NOT EXISTS vendors (
  id VARCHAR(64) NOT NULL,
  name VARCHAR(255) NOT NULL,
  phone VARCHAR(64) NOT NULL,
  address TEXT NULL,
  total_purchases INT NOT NULL DEFAULT 0,
  due_amount DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  created_by VARCHAR(64) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  deleted_at DATETIME NULL,
  deleted_by VARCHAR(64) NULL,
  PRIMARY KEY (id),
  KEY idx_vendors_name (name),
  KEY idx_vendors_phone (phone),
  KEY idx_vendors_created_by (created_by),
  KEY idx_vendors_created_at (created_at),
  KEY idx_vendors_deleted_at (deleted_at),
  KEY idx_vendors_deleted_created_at (deleted_at, created_at),
  CONSTRAINT fk_vendors_created_by FOREIGN KEY (created_by) REFERENCES users (id) ON DELETE SET NULL,
  CONSTRAINT fk_vendors_deleted_by FOREIGN KEY (deleted_by) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS units (
  id VARCHAR(64) NOT NULL,
  name VARCHAR(100) NOT NULL,
  short_name VARCHAR(32) NOT NULL,
  description TEXT NULL,
  is_fraction TINYINT(1) NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_units_name (name),
  UNIQUE KEY uq_units_short_name (short_name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS products (
  id VARCHAR(64) NOT NULL,
  name VARCHAR(255) NOT NULL,
  slug VARCHAR(255) NULL,
  sku VARCHAR(191) NULL,
  image LONGTEXT NULL,
  description LONGTEXT NULL,
  gallery JSON NULL,
  category VARCHAR(255) NULL,
  unit_id VARCHAR(64) NULL,
  sale_price DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  purchase_price DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  stock DECIMAL(12,3) NOT NULL DEFAULT 0.000,
  dynamic_pricing LONGTEXT NULL,
  sofa_cover_pricing LONGTEXT NULL,
  manufacturer VARCHAR(255) NULL,
  batch_lot_number VARCHAR(255) NULL,
  expiry_date DATE NULL,
  recommended_dose_sequence TEXT NULL,
  notes TEXT NULL,
  created_by VARCHAR(64) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  deleted_at DATETIME NULL,
  deleted_by VARCHAR(64) NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_products_slug (slug),
  UNIQUE KEY uq_products_sku (sku),
  KEY idx_products_name (name),
  KEY idx_products_category (category),
  KEY idx_products_created_by (created_by),
  KEY idx_products_created_at (created_at),
  KEY idx_products_deleted_at (deleted_at),
  KEY idx_products_deleted_created_at (deleted_at, created_at),
  CONSTRAINT fk_products_created_by FOREIGN KEY (created_by) REFERENCES users (id) ON DELETE SET NULL,
  CONSTRAINT fk_products_deleted_by FOREIGN KEY (deleted_by) REFERENCES users (id) ON DELETE SET NULL,
  CONSTRAINT fk_products_unit_id FOREIGN KEY (unit_id) REFERENCES units (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS product_image_embeddings (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  tenant_id VARCHAR(64) NOT NULL,
  product_id VARCHAR(64) NOT NULL,
  image_key VARCHAR(160) NOT NULL,
  image_url VARCHAR(2000) NOT NULL,
  content_hash CHAR(64) NOT NULL,
  profile_id VARCHAR(64) NULL,
  embedding_dimensions INT UNSIGNED NULL,
  status ENUM('pending','processing','indexed','failed','deleted') NOT NULL DEFAULT 'pending',
  attempts INT UNSIGNED NOT NULL DEFAULT 0,
  last_error VARCHAR(500) NULL,
  updated_at DATETIME NOT NULL,
  created_at DATETIME NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_product_image_embeddings_source (product_id, image_key),
  KEY idx_product_image_embeddings_worker (status, updated_at),
  KEY idx_product_image_embeddings_tenant_product (tenant_id, product_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CALL sp_add_col('units', 'is_fraction', 'TINYINT(1) NOT NULL DEFAULT 0');

CALL sp_add_col('products', 'slug', 'VARCHAR(255) NULL');
CALL sp_add_col('products', 'unit_id', 'VARCHAR(64) NULL');
CALL sp_add_col('products', 'dynamic_pricing', 'LONGTEXT NULL');
CALL sp_add_col('products', 'sofa_cover_pricing', 'LONGTEXT NULL');
CALL sp_add_col('products', 'manufacturer', 'VARCHAR(255) NULL');
CALL sp_add_col('products', 'batch_lot_number', 'VARCHAR(255) NULL');
CALL sp_add_col('products', 'expiry_date', 'DATE NULL');
CALL sp_add_col('products', 'recommended_dose_sequence', 'TEXT NULL');
CALL sp_add_col('products', 'notes', 'TEXT NULL');

SET @mamepilot_product_unit_fk_sql = (
  SELECT IF(
    EXISTS(
      SELECT 1 FROM INFORMATION_SCHEMA.TABLE_CONSTRAINTS
      WHERE CONSTRAINT_SCHEMA = DATABASE()
        AND TABLE_NAME = 'products'
        AND CONSTRAINT_NAME = 'fk_products_unit_id'
        AND CONSTRAINT_TYPE = 'FOREIGN KEY'
    ),
    'SET @mamepilot_product_unit_fk_noop = 1',
    'ALTER TABLE `products` ADD CONSTRAINT `fk_products_unit_id` FOREIGN KEY (`unit_id`) REFERENCES `units` (`id`) ON DELETE SET NULL'
  )
);

PREPARE mamepilot_product_unit_fk_stmt FROM @mamepilot_product_unit_fk_sql;

EXECUTE mamepilot_product_unit_fk_stmt;

DEALLOCATE PREPARE mamepilot_product_unit_fk_stmt;

CREATE TABLE IF NOT EXISTS accounts (
  id VARCHAR(64) NOT NULL,
  name VARCHAR(255) NOT NULL,
  type VARCHAR(32) NOT NULL,
  opening_balance DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  current_balance DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_accounts_name (name),
  KEY idx_accounts_type (type),
  KEY idx_accounts_created_at (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS categories (
  id VARCHAR(64) NOT NULL,
  name VARCHAR(255) NOT NULL,
  type VARCHAR(32) NOT NULL,
  color VARCHAR(16) NOT NULL DEFAULT '#3B82F6',
  parent_id VARCHAR(64) NULL,
  is_system BOOLEAN NOT NULL DEFAULT FALSE,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_categories_name_type (name, type),
  KEY idx_categories_type (type),
  KEY idx_categories_parent_id (parent_id),
  CONSTRAINT fk_categories_parent_id FOREIGN KEY (parent_id) REFERENCES categories (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS payment_methods (
  id VARCHAR(64) NOT NULL,
  name VARCHAR(255) NOT NULL,
  description TEXT NULL,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_payment_methods_name (name),
  KEY idx_payment_methods_is_active (is_active)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS company_settings (
  id VARCHAR(64) NOT NULL,
  name VARCHAR(255) NOT NULL DEFAULT 'MamePilot',
  phone VARCHAR(64) NULL,
  email VARCHAR(255) NULL,
  address TEXT NULL,
  logo LONGTEXT NULL,
  pages LONGTEXT NULL,
  weight_unit VARCHAR(16) NOT NULL DEFAULT 'kg',
  height_unit VARCHAR(16) NOT NULL DEFAULT 'cm',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS order_settings (
  id VARCHAR(64) NOT NULL,
  prefix VARCHAR(32) NOT NULL DEFAULT 'ORD-',
  next_number BIGINT NOT NULL DEFAULT 1,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS invoice_settings (
  id VARCHAR(64) NOT NULL,
  title VARCHAR(255) NOT NULL DEFAULT 'Invoice',
  logo_width INT NOT NULL DEFAULT 120,
  logo_height INT NOT NULL DEFAULT 120,
  footer TEXT NULL,
  enable_order_collages TINYINT(1) NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS system_defaults (
  id VARCHAR(64) NOT NULL,
  default_account_id VARCHAR(64) NULL,
  default_payment_method VARCHAR(255) NULL,
  income_category_id VARCHAR(64) NULL,
  expense_category_id VARCHAR(64) NULL,
  records_per_page INT NOT NULL DEFAULT 10,
  max_transaction_amount DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  white_label TINYINT(1) NOT NULL DEFAULT 0,
  theme_color VARCHAR(32) NOT NULL DEFAULT '#0f2f57',
  automatic_fraud_check_on_order_creation TINYINT(1) NOT NULL DEFAULT 0,
  low_stock_threshold INT NOT NULL DEFAULT 10,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  CONSTRAINT fk_system_defaults_account FOREIGN KEY (default_account_id) REFERENCES accounts (id) ON DELETE SET NULL,
  CONSTRAINT fk_system_defaults_income_category FOREIGN KEY (income_category_id) REFERENCES categories (id) ON DELETE SET NULL,
  CONSTRAINT fk_system_defaults_expense_category FOREIGN KEY (expense_category_id) REFERENCES categories (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CALL sp_add_col('users', 'email', 'VARCHAR(255) NULL');
CALL sp_add_col('users', 'address', 'TEXT NULL');
CALL sp_add_col('users', 'birthday', 'DATE NULL');
CALL sp_add_col('users', 'nid_passport_copy', 'LONGTEXT NULL');
CALL sp_add_col('users', 'gender', 'VARCHAR(32) NULL');
CALL sp_add_col('users', 'blood_group', 'VARCHAR(16) NULL');
CALL sp_add_col('users', 'nationality', 'VARCHAR(128) NULL');
CALL sp_add_col('users', 'cv', 'LONGTEXT NULL');
CALL sp_add_col('users', 'is_commission_based', 'TINYINT(1) NOT NULL DEFAULT 0');
CALL sp_add_col('users', 'fixed_salary', 'DECIMAL(12,2) NULL');

CALL sp_add_col('system_defaults', 'white_label', 'TINYINT(1) NOT NULL DEFAULT 0');
CALL sp_add_col('system_defaults', 'theme_color', 'VARCHAR(32) NOT NULL DEFAULT ''#0f2f57''');
CALL sp_add_col('system_defaults', 'automatic_fraud_check_on_order_creation', 'TINYINT(1) NOT NULL DEFAULT 0');
CALL sp_add_col('system_defaults', 'low_stock_threshold', 'INT NOT NULL DEFAULT 10');

CREATE TABLE IF NOT EXISTS courier_settings (
  id VARCHAR(64) NOT NULL,
  steadfast_enabled TINYINT(1) NOT NULL DEFAULT 0,
  steadfast_base_url VARCHAR(255) NULL,
  steadfast_api_key VARCHAR(500) NULL,
  steadfast_secret_key VARCHAR(500) NULL,
  steadfast_webhook_auth_token VARCHAR(500) NULL,
  steadfast_invoice VARCHAR(100) NULL,
  carrybee_enabled TINYINT(1) NOT NULL DEFAULT 0,
  carrybee_base_url VARCHAR(255) NULL,
  carrybee_client_id VARCHAR(255) NULL,
  carrybee_client_secret VARCHAR(500) NULL,
  carrybee_client_context VARCHAR(255) NULL,
  carrybee_store_id VARCHAR(255) NULL,
  paperfly_base_url VARCHAR(255) NULL,
  paperfly_username VARCHAR(255) NULL,
  paperfly_password VARCHAR(500) NULL,
  paperfly_key VARCHAR(500) NULL,
  paperfly_default_shop_name VARCHAR(255) NULL,
  paperfly_max_weight_kg DECIMAL(10,3) NOT NULL DEFAULT 0.300,
  fraud_checker_provider VARCHAR(32) NOT NULL DEFAULT 'bdcourier',
  fraud_checker_api_key VARCHAR(500) NULL,
  fraudspy_api_key VARCHAR(500) NULL,
  pathao_enabled TINYINT(1) NOT NULL DEFAULT 0,
  pathao_base_url VARCHAR(255) NULL,
  pathao_client_id VARCHAR(255) NULL,
  pathao_client_secret VARCHAR(500) NULL,
  pathao_username VARCHAR(255) NULL,
  pathao_password VARCHAR(500) NULL,
  pathao_store_id VARCHAR(255) NULL,
  pathao_default_quantity INT NOT NULL DEFAULT 1,
  pathao_default_weight DECIMAL(10,2) NOT NULL DEFAULT 1.00,
  pathao_default_delivery_type INT NOT NULL DEFAULT 48,
  pathao_default_item_type INT NOT NULL DEFAULT 2,
  pathao_access_token TEXT NULL,
  pathao_refresh_token TEXT NULL,
  pathao_token_expires_at VARCHAR(64) NULL,
  automatically_deduct_shipping_costs TINYINT(1) NOT NULL DEFAULT 0,
  automatically_mark_paid_after_delivery TINYINT(1) NOT NULL DEFAULT 0,
  save_webhook_events TINYINT(1) NOT NULL DEFAULT 1,
  carrybee_webhook_signature VARCHAR(500) NULL,
  carrybee_webhook_header VARCHAR(128) NULL,
  carrybee_webhook_integration_header VARCHAR(128) NULL,
  carrybee_webhook_integration_value VARCHAR(500) NULL,
  paperfly_webhook_secret VARCHAR(500) NULL,
  pathao_webhook_header VARCHAR(128) NULL,
  pathao_webhook_secret VARCHAR(500) NULL,
  pathao_merchant_webhook_secret VARCHAR(500) NULL,
  steadfast_default_account_id VARCHAR(64) NULL,
  steadfast_default_expense_category_id VARCHAR(64) NULL,
  steadfast_default_income_category_id VARCHAR(64) NULL,
  steadfast_default_payment_method VARCHAR(255) NULL,
  carrybee_default_account_id VARCHAR(64) NULL,
  carrybee_default_expense_category_id VARCHAR(64) NULL,
  carrybee_default_income_category_id VARCHAR(64) NULL,
  carrybee_default_payment_method VARCHAR(255) NULL,
  paperfly_default_account_id VARCHAR(64) NULL,
  paperfly_default_expense_category_id VARCHAR(64) NULL,
  paperfly_default_income_category_id VARCHAR(64) NULL,
  paperfly_default_payment_method VARCHAR(255) NULL,
  pathao_default_account_id VARCHAR(64) NULL,
  pathao_default_expense_category_id VARCHAR(64) NULL,
  pathao_default_income_category_id VARCHAR(64) NULL,
  pathao_default_payment_method VARCHAR(255) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CALL sp_add_col('courier_settings', 'pathao_enabled', 'TINYINT(1) NOT NULL DEFAULT 0');
CALL sp_add_col('courier_settings', 'pathao_base_url', 'VARCHAR(255) NULL');
CALL sp_add_col('courier_settings', 'pathao_client_id', 'VARCHAR(255) NULL');
CALL sp_add_col('courier_settings', 'pathao_client_secret', 'VARCHAR(500) NULL');
CALL sp_add_col('courier_settings', 'pathao_username', 'VARCHAR(255) NULL');
CALL sp_add_col('courier_settings', 'pathao_password', 'VARCHAR(500) NULL');
CALL sp_add_col('courier_settings', 'pathao_store_id', 'VARCHAR(255) NULL');
CALL sp_add_col('courier_settings', 'pathao_default_quantity', 'INT NOT NULL DEFAULT 1');
CALL sp_add_col('courier_settings', 'pathao_default_weight', 'DECIMAL(10,2) NOT NULL DEFAULT 1.00');
CALL sp_add_col('courier_settings', 'pathao_default_delivery_type', 'INT NOT NULL DEFAULT 48');
CALL sp_add_col('courier_settings', 'pathao_default_item_type', 'INT NOT NULL DEFAULT 2');
CALL sp_add_col('courier_settings', 'pathao_access_token', 'TEXT NULL');
CALL sp_add_col('courier_settings', 'pathao_refresh_token', 'TEXT NULL');
CALL sp_add_col('courier_settings', 'pathao_token_expires_at', 'VARCHAR(64) NULL');

CALL sp_add_col('courier_settings', 'automatically_deduct_shipping_costs', 'TINYINT(1) NOT NULL DEFAULT 0');
CALL sp_add_col('courier_settings', 'automatically_mark_paid_after_delivery', 'TINYINT(1) NOT NULL DEFAULT 0');
CALL sp_add_col('courier_settings', 'save_webhook_events', 'TINYINT(1) NOT NULL DEFAULT 1');
CALL sp_add_col('courier_settings', 'steadfast_invoice', 'VARCHAR(100) NULL');
CALL sp_add_col('courier_settings', 'carrybee_webhook_signature', 'VARCHAR(500) NULL');
CALL sp_add_col('courier_settings', 'carrybee_webhook_header', 'VARCHAR(128) NULL');
CALL sp_add_col('courier_settings', 'carrybee_webhook_integration_header', 'VARCHAR(128) NULL');
CALL sp_add_col('courier_settings', 'carrybee_webhook_integration_value', 'VARCHAR(500) NULL');
CALL sp_add_col('courier_settings', 'paperfly_webhook_secret', 'VARCHAR(500) NULL');
CALL sp_add_col('courier_settings', 'pathao_webhook_header', 'VARCHAR(128) NULL');
CALL sp_add_col('courier_settings', 'pathao_webhook_secret', 'VARCHAR(500) NULL');
CALL sp_add_col('courier_settings', 'pathao_merchant_webhook_secret', 'VARCHAR(500) NULL');

CREATE TABLE IF NOT EXISTS role_permissions (
  role_name VARCHAR(64) NOT NULL,
  permissions LONGTEXT NULL,
  is_custom TINYINT(1) NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (role_name),
  KEY idx_role_permissions_is_custom (is_custom)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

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
  piprapay_webhook_url VARCHAR(1000) NULL,
  piprapay_return_url VARCHAR(1000) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS agent_settings (
  id VARCHAR(64) NOT NULL,
  enabled TINYINT(1) NOT NULL DEFAULT 0,
  main_provider VARCHAR(32) NOT NULL DEFAULT 'anthropic',
  anthropic_enabled TINYINT(1) NOT NULL DEFAULT 0,
  anthropic_base_url VARCHAR(500) NULL,
  anthropic_api_key VARCHAR(500) NULL,
  anthropic_model VARCHAR(255) NULL,
  anthropic_organization VARCHAR(255) NULL,
  anthropic_project VARCHAR(255) NULL,
  openai_enabled TINYINT(1) NOT NULL DEFAULT 0,
  openai_base_url VARCHAR(500) NULL,
  openai_api_key VARCHAR(500) NULL,
  openai_model VARCHAR(255) NULL,
  openai_organization VARCHAR(255) NULL,
  openai_project VARCHAR(255) NULL,
  google_enabled TINYINT(1) NOT NULL DEFAULT 0,
  google_base_url VARCHAR(500) NULL,
  google_api_key VARCHAR(500) NULL,
  google_model VARCHAR(255) NULL,
  google_organization VARCHAR(255) NULL,
  google_project VARCHAR(255) NULL,
  groq_enabled TINYINT(1) NOT NULL DEFAULT 0,
  groq_base_url VARCHAR(500) NULL,
  groq_api_key VARCHAR(500) NULL,
  groq_model VARCHAR(255) NULL,
  show_reasoning_summaries TINYINT(1) NOT NULL DEFAULT 1,
  show_tool_activity TINYINT(1) NOT NULL DEFAULT 1,
  max_reasoning_steps INT NOT NULL DEFAULT 8,
  max_tool_calls INT NOT NULL DEFAULT 12,
  query_row_limit INT NOT NULL DEFAULT 100,
  query_timeout_ms INT NOT NULL DEFAULT 15000,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS agent_conversations (
  id VARCHAR(64) NOT NULL,
  user_id VARCHAR(64) NOT NULL,
  title VARCHAR(255) NOT NULL DEFAULT 'New conversation',
  status VARCHAR(32) NOT NULL DEFAULT 'active',
  last_message_at DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_agent_conversations_user_id (user_id),
  KEY idx_agent_conversations_last_message_at (last_message_at),
  CONSTRAINT fk_agent_conversations_user_id FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS agent_runs (
  id VARCHAR(64) NOT NULL,
  conversation_id VARCHAR(64) NOT NULL,
  user_id VARCHAR(64) NOT NULL,
  status VARCHAR(32) NOT NULL DEFAULT 'queued',
  main_provider VARCHAR(32) NULL,
  main_model VARCHAR(255) NULL,
  deterministic_provider VARCHAR(32) NULL,
  deterministic_model VARCHAR(255) NULL,
  current_step INT NOT NULL DEFAULT 0,
  max_steps INT NOT NULL DEFAULT 0,
  stream_token VARCHAR(128) NULL,
  error_message TEXT NULL,
  started_at DATETIME NULL,
  finished_at DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_agent_runs_conversation_id (conversation_id),
  KEY idx_agent_runs_user_id (user_id),
  KEY idx_agent_runs_status (status),
  KEY idx_agent_runs_stream_token (stream_token),
  CONSTRAINT fk_agent_runs_conversation_id FOREIGN KEY (conversation_id) REFERENCES agent_conversations (id) ON DELETE CASCADE,
  CONSTRAINT fk_agent_runs_user_id FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS agent_messages (
  id VARCHAR(64) NOT NULL,
  conversation_id VARCHAR(64) NOT NULL,
  run_id VARCHAR(64) NULL,
  role VARCHAR(16) NOT NULL,
  content LONGTEXT NULL,
  reasoning_summary LONGTEXT NULL,
  metadata_json LONGTEXT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_agent_messages_conversation_id (conversation_id),
  KEY idx_agent_messages_run_id (run_id),
  KEY idx_agent_messages_created_at (created_at),
  CONSTRAINT fk_agent_messages_conversation_id FOREIGN KEY (conversation_id) REFERENCES agent_conversations (id) ON DELETE CASCADE,
  CONSTRAINT fk_agent_messages_run_id FOREIGN KEY (run_id) REFERENCES agent_runs (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS agent_run_events (
  id VARCHAR(64) NOT NULL,
  run_id VARCHAR(64) NOT NULL,
  event_type VARCHAR(64) NOT NULL,
  sequence_no INT NOT NULL,
  payload_json LONGTEXT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_agent_run_events_run_id (run_id),
  KEY idx_agent_run_events_sequence_no (sequence_no),
  CONSTRAINT fk_agent_run_events_run_id FOREIGN KEY (run_id) REFERENCES agent_runs (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS agent_tool_calls (
  id VARCHAR(64) NOT NULL,
  run_id VARCHAR(64) NOT NULL,
  step_no INT NOT NULL DEFAULT 0,
  tool_name VARCHAR(64) NOT NULL,
  tool_input_json LONGTEXT NULL,
  tool_result_json LONGTEXT NULL,
  status VARCHAR(32) NOT NULL DEFAULT 'pending',
  duration_ms INT NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_agent_tool_calls_run_id (run_id),
  KEY idx_agent_tool_calls_step_no (step_no),
  CONSTRAINT fk_agent_tool_calls_run_id FOREIGN KEY (run_id) REFERENCES agent_runs (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS agent_db_query_audit (
  id VARCHAR(64) NOT NULL,
  run_id VARCHAR(64) NULL,
  tool_call_id VARCHAR(64) NULL,
  user_id VARCHAR(64) NOT NULL,
  sql_text LONGTEXT NOT NULL,
  normalized_sql LONGTEXT NULL,
  row_count INT NOT NULL DEFAULT 0,
  duration_ms INT NOT NULL DEFAULT 0,
  safety_flags_json LONGTEXT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_agent_db_query_audit_run_id (run_id),
  KEY idx_agent_db_query_audit_tool_call_id (tool_call_id),
  KEY idx_agent_db_query_audit_user_id (user_id),
  CONSTRAINT fk_agent_db_query_audit_run_id FOREIGN KEY (run_id) REFERENCES agent_runs (id) ON DELETE SET NULL,
  CONSTRAINT fk_agent_db_query_audit_tool_call_id FOREIGN KEY (tool_call_id) REFERENCES agent_tool_calls (id) ON DELETE SET NULL,
  CONSTRAINT fk_agent_db_query_audit_user_id FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CALL sp_add_col('payment_gateway_settings', 'piprapay_base_url', 'VARCHAR(500) NULL');
CALL sp_add_col('payment_gateway_settings', 'piprapay_api_key', 'VARCHAR(500) NULL');
CALL sp_add_col('payment_gateway_settings', 'piprapay_merchant_id', 'VARCHAR(255) NULL');
CALL sp_add_col('payment_gateway_settings', 'piprapay_ipn_secret', 'VARCHAR(500) NULL');
CALL sp_add_col('payment_gateway_settings', 'piprapay_webhook_url', 'VARCHAR(1000) NULL');
CALL sp_add_col('payment_gateway_settings', 'piprapay_return_url', 'VARCHAR(1000) NULL');

CALL sp_add_col('agent_settings', 'enabled', 'TINYINT(1) NOT NULL DEFAULT 0');
CALL sp_add_col('agent_settings', 'main_provider', 'VARCHAR(32) NOT NULL DEFAULT ''anthropic''');
CALL sp_add_col('agent_settings', 'anthropic_enabled', 'TINYINT(1) NOT NULL DEFAULT 0');
CALL sp_add_col('agent_settings', 'anthropic_base_url', 'VARCHAR(500) NULL');
CALL sp_add_col('agent_settings', 'anthropic_api_key', 'VARCHAR(500) NULL');
CALL sp_add_col('agent_settings', 'anthropic_model', 'VARCHAR(255) NULL');
CALL sp_add_col('agent_settings', 'anthropic_organization', 'VARCHAR(255) NULL');
CALL sp_add_col('agent_settings', 'anthropic_project', 'VARCHAR(255) NULL');
CALL sp_add_col('agent_settings', 'openai_enabled', 'TINYINT(1) NOT NULL DEFAULT 0');
CALL sp_add_col('agent_settings', 'openai_base_url', 'VARCHAR(500) NULL');
CALL sp_add_col('agent_settings', 'openai_api_key', 'VARCHAR(500) NULL');
CALL sp_add_col('agent_settings', 'openai_model', 'VARCHAR(255) NULL');
CALL sp_add_col('agent_settings', 'openai_organization', 'VARCHAR(255) NULL');
CALL sp_add_col('agent_settings', 'openai_project', 'VARCHAR(255) NULL');
CALL sp_add_col('agent_settings', 'google_enabled', 'TINYINT(1) NOT NULL DEFAULT 0');
CALL sp_add_col('agent_settings', 'google_base_url', 'VARCHAR(500) NULL');
CALL sp_add_col('agent_settings', 'google_api_key', 'VARCHAR(500) NULL');
CALL sp_add_col('agent_settings', 'google_model', 'VARCHAR(255) NULL');
CALL sp_add_col('agent_settings', 'google_organization', 'VARCHAR(255) NULL');
CALL sp_add_col('agent_settings', 'google_project', 'VARCHAR(255) NULL');
CALL sp_add_col('agent_settings', 'groq_enabled', 'TINYINT(1) NOT NULL DEFAULT 0');
CALL sp_add_col('agent_settings', 'groq_base_url', 'VARCHAR(500) NULL');
CALL sp_add_col('agent_settings', 'groq_api_key', 'VARCHAR(500) NULL');
CALL sp_add_col('agent_settings', 'groq_model', 'VARCHAR(255) NULL');
CALL sp_add_col('agent_settings', 'show_reasoning_summaries', 'TINYINT(1) NOT NULL DEFAULT 1');
CALL sp_add_col('agent_settings', 'show_tool_activity', 'TINYINT(1) NOT NULL DEFAULT 1');
CALL sp_add_col('agent_settings', 'max_reasoning_steps', 'INT NOT NULL DEFAULT 8');
CALL sp_add_col('agent_settings', 'max_tool_calls', 'INT NOT NULL DEFAULT 12');
CALL sp_add_col('agent_settings', 'query_row_limit', 'INT NOT NULL DEFAULT 100');
CALL sp_add_col('agent_settings', 'query_timeout_ms', 'INT NOT NULL DEFAULT 15000');

CREATE TABLE IF NOT EXISTS notifications (
  id VARCHAR(64) NOT NULL,
  system_key VARCHAR(191) NULL,
  subject VARCHAR(255) NOT NULL,
  content_html LONGTEXT NOT NULL,
  target_roles LONGTEXT NOT NULL,
  starts_at DATETIME NULL,
  ends_at DATETIME NULL,
  action_config LONGTEXT NULL,
  metadata LONGTEXT NULL,
  created_by VARCHAR(64) NULL,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  is_system_generated TINYINT(1) NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_notifications_system_key (system_key),
  KEY idx_notifications_active_window (is_active, starts_at, ends_at),
  KEY idx_notifications_created_by (created_by),
  KEY idx_notifications_created_at (created_at),
  CONSTRAINT fk_notifications_created_by FOREIGN KEY (created_by) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS notification_receipts (
  notification_id VARCHAR(64) NOT NULL,
  user_id VARCHAR(64) NOT NULL,
  is_read TINYINT(1) NOT NULL DEFAULT 0,
  read_at DATETIME NULL,
  action_result VARCHAR(32) NULL,
  acted_at DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (notification_id, user_id),
  KEY idx_notification_receipts_user_read (user_id, is_read, read_at),
  KEY idx_notification_receipts_action_result (action_result),
  CONSTRAINT fk_notification_receipts_notification FOREIGN KEY (notification_id) REFERENCES notifications (id) ON DELETE CASCADE,
  CONSTRAINT fk_notification_receipts_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS service_subscription_settings (
  id VARCHAR(64) NOT NULL,
  plan_name VARCHAR(255) NULL,
  billing_interval VARCHAR(32) NULL,
  subscription_status VARCHAR(64) NOT NULL DEFAULT 'unconfigured',
  current_period_end DATETIME NULL,
  due_at DATETIME NULL,
  reset_day_of_month TINYINT UNSIGNED NULL,
  reset_time_of_day TIME NULL,
  warning_days INT NOT NULL DEFAULT 7,
  total_amount DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  nagad_number VARCHAR(64) NULL,
  billing_version INT NOT NULL DEFAULT 1,
  created_by VARCHAR(64) NULL,
  updated_by VARCHAR(64) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_service_subscription_settings_due_at (due_at),
  CONSTRAINT fk_service_subscription_settings_created_by FOREIGN KEY (created_by) REFERENCES users (id) ON DELETE SET NULL,
  CONSTRAINT fk_service_subscription_settings_updated_by FOREIGN KEY (updated_by) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CALL sp_add_col('service_subscription_settings', 'plan_name', 'VARCHAR(255) NULL');
CALL sp_add_col('service_subscription_settings', 'billing_interval', 'VARCHAR(32) NULL');
CALL sp_add_col('service_subscription_settings', 'subscription_status', 'VARCHAR(64) NOT NULL DEFAULT ''unconfigured''');
CALL sp_add_col('service_subscription_settings', 'current_period_end', 'DATETIME NULL');

CREATE TABLE IF NOT EXISTS service_subscription_items (
  id VARCHAR(64) NOT NULL,
  name VARCHAR(255) NOT NULL,
  description TEXT NULL,
  amount DECIMAL(12,2) NULL,
  is_optional TINYINT(1) NOT NULL DEFAULT 0,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  display_order INT NOT NULL DEFAULT 0,
  system_key VARCHAR(191) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_service_subscription_items_system_key (system_key),
  KEY idx_service_subscription_items_active_order (is_active, display_order)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS service_subscription_methods (
  id VARCHAR(64) NOT NULL,
  name VARCHAR(255) NOT NULL,
  description TEXT NULL,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  display_order INT NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_service_subscription_methods_active_order (is_active, display_order)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS service_subscription_payments (
  id VARCHAR(64) NOT NULL,
  billing_version INT NOT NULL,
  local_reference VARCHAR(255) NULL,
  gateway_payment_id VARCHAR(255) NULL,
  gateway_name VARCHAR(64) NULL,
  billing_interval VARCHAR(32) NULL,
  platform_plan_id VARCHAR(64) NULL,
  invoice_url VARCHAR(500) NULL,
  raw_payload LONGTEXT NULL,
  amount DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  base_amount DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  tip_amount DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  payment_method_id VARCHAR(64) NULL,
  payment_method_name VARCHAR(255) NOT NULL,
  transaction_id VARCHAR(255) NOT NULL,
  submitted_by VARCHAR(64) NOT NULL,
  status VARCHAR(32) NOT NULL DEFAULT 'processing',
  submitted_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  reactivate_at DATETIME NULL,
  processed_at DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_service_subscription_payments_version_tx (billing_version, transaction_id),
  KEY idx_service_subscription_payments_status_ready (status, reactivate_at),
  KEY idx_service_subscription_payments_billing_version (billing_version, submitted_at),
  KEY idx_service_subscription_payments_submitted_by (submitted_by),
  CONSTRAINT fk_service_subscription_payments_method FOREIGN KEY (payment_method_id) REFERENCES service_subscription_methods (id) ON DELETE SET NULL,
  CONSTRAINT fk_service_subscription_payments_submitted_by FOREIGN KEY (submitted_by) REFERENCES users (id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CALL sp_add_col('service_subscription_payments', 'local_reference', 'VARCHAR(255) NULL');
CALL sp_add_col('service_subscription_payments', 'gateway_payment_id', 'VARCHAR(255) NULL');
CALL sp_add_col('service_subscription_payments', 'gateway_name', 'VARCHAR(64) NULL');
CALL sp_add_col('service_subscription_payments', 'billing_interval', 'VARCHAR(32) NULL');
CALL sp_add_col('service_subscription_payments', 'platform_plan_id', 'VARCHAR(64) NULL');
CALL sp_add_col('service_subscription_payments', 'invoice_url', 'VARCHAR(500) NULL');
CALL sp_add_col('service_subscription_payments', 'raw_payload', 'LONGTEXT NULL');
CALL sp_add_col('service_subscription_payments', 'transaction_id', 'VARCHAR(255) NULL');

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

CREATE TABLE IF NOT EXISTS payroll_settings (
  id VARCHAR(64) NOT NULL,
  singleton TINYINT(1) NOT NULL DEFAULT 1,
  unit_amount DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  unit_amount_type VARCHAR(16) NOT NULL DEFAULT 'amount',
  counted_statuses LONGTEXT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_payroll_settings_singleton (singleton)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CALL sp_add_col('payroll_settings', 'unit_amount_type', 'VARCHAR(16) NOT NULL DEFAULT ''amount''');

CREATE TABLE IF NOT EXISTS delivery_persons (
  id VARCHAR(64) NOT NULL,
  name VARCHAR(255) NOT NULL,
  phone VARCHAR(64) NOT NULL,
  image LONGTEXT NULL,
  email VARCHAR(255) NULL,
  address TEXT NULL,
  birthday DATE NULL,
  nid_passport_copy LONGTEXT NULL,
  gender VARCHAR(32) NULL,
  blood_group VARCHAR(16) NULL,
  nationality VARCHAR(128) NULL,
  cv LONGTEXT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  deleted_at DATETIME NULL,
  deleted_by VARCHAR(64) NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_delivery_persons_phone (phone),
  KEY idx_delivery_persons_name (name),
  KEY idx_delivery_persons_deleted_at (deleted_at),
  CONSTRAINT fk_delivery_persons_deleted_by FOREIGN KEY (deleted_by) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS orders (
  id VARCHAR(64) NOT NULL,
  order_number VARCHAR(100) NOT NULL,
  order_seq BIGINT NULL,
  order_date DATE NOT NULL,
  customer_id VARCHAR(64) NOT NULL,
  page_id VARCHAR(64) NULL,
  created_by VARCHAR(64) NOT NULL,
  status VARCHAR(32) NOT NULL,
  status_changed_at DATETIME NULL,
  items LONGTEXT NULL,
  subtotal DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  discount DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  shipping DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  total DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  paid_amount DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  notes TEXT NULL,
  history LONGTEXT NULL,
  page_snapshot LONGTEXT NULL,
  collage_urls LONGTEXT NULL,
  delivery_person_id VARCHAR(64) NULL,
  delivery_person_name VARCHAR(255) NULL,
  delivery_person_shipping_cost DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  delivery_person_shipping_expense_recorded TINYINT(1) NOT NULL DEFAULT 0,
  delivery_person_shipping_expense_transaction_id VARCHAR(64) NULL,
  carrybee_consignment_id VARCHAR(255) NULL,
  steadfast_consignment_id VARCHAR(255) NULL,
  steadfast_invoice VARCHAR(100) NULL,
  steadfast_tracking_link VARCHAR(1000) NULL,
  paperfly_tracking_number VARCHAR(255) NULL,
  pathao_consignment_id VARCHAR(255) NULL,
  exchange_courier VARCHAR(32) NULL,
  exchange_steadfast_consignment_id VARCHAR(255) NULL,
  exchange_carrybee_consignment_id VARCHAR(255) NULL,
  exchange_paperfly_tracking_number VARCHAR(255) NULL,
  exchange_pathao_consignment_id VARCHAR(255) NULL,
  exchange_courier_history TEXT NULL,
  source_ad VARCHAR(64) NULL,
  processed_at DATETIME NULL,
  courier_assigned_at DATETIME NULL,
  picked_at DATETIME NULL,
  completed_at DATETIME NULL,
  returned_at DATETIME NULL,
  cancelled_at DATETIME NULL,
  partial_delivered_at DATETIME NULL,
  partial_delivery_action_required TINYINT(1) NOT NULL DEFAULT 0,
  courier_return_action_required TINYINT(1) NOT NULL DEFAULT 0,
  partial_cogs_amount DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  partial_shipping_amount DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  partial_cod_amount DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  exchange_processing_at DATETIME NULL,
  exchange_picked_at DATETIME NULL,
  exchange_delivered_at DATETIME NULL,
  exchange_returned_at DATETIME NULL,
  exchange_cancelled_at DATETIME NULL,
  repair_processing_at DATETIME NULL,
  repair_picked_at DATETIME NULL,
  repair_delivered_at DATETIME NULL,
  repair_cancelled_at DATETIME NULL,
  repair_returned_at DATETIME NULL,
  survey_id VARCHAR(64) NULL,
  survey_status VARCHAR(32) NULL DEFAULT NULL,
  survey_response VARCHAR(16) NULL,
  survey_call_status VARCHAR(32) NULL,
  survey_duration_seconds INT NOT NULL DEFAULT 0,
  survey_cost DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  confirmation_status VARCHAR(32) NULL,
  survey_result_fetch_at DATETIME NULL,
  survey_next_retry_at DATETIME NULL,
  survey_retry_count INT NOT NULL DEFAULT 0,
  survey_last_retry_reason VARCHAR(32) NULL,
  survey_last_retry_at DATETIME NULL,
  survey_triggered_at DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  deleted_at DATETIME NULL,
  deleted_by VARCHAR(64) NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_orders_order_number (order_number),
  UNIQUE KEY uq_orders_order_seq (order_seq),
  UNIQUE KEY uq_orders_steadfast_invoice (steadfast_invoice),
  KEY idx_orders_customer_id (customer_id),
  KEY idx_orders_page_id (page_id),
  KEY idx_orders_created_by (created_by),
  KEY idx_orders_status_created_at (status, created_at),
  KEY idx_orders_order_date_created_at (order_date, created_at),
  KEY idx_orders_deleted_created_at (deleted_at, created_at),
  KEY idx_orders_deleted_status_created_at (deleted_at, status, created_at),
  KEY idx_orders_deleted_status_changed_at (deleted_at, status_changed_at, status),
  KEY idx_orders_deleted_created_by_created_at (deleted_at, created_by, created_at),
  KEY idx_orders_carrybee_consignment_id (carrybee_consignment_id),
  KEY idx_orders_steadfast_consignment_id (steadfast_consignment_id),
  KEY idx_orders_paperfly_tracking_number (paperfly_tracking_number),
  KEY idx_orders_pathao_consignment_id (pathao_consignment_id),
  KEY idx_orders_survey_status (survey_status),
  KEY idx_orders_processed_at (processed_at),
  KEY idx_orders_courier_assigned_at (courier_assigned_at),
  KEY idx_orders_picked_at (picked_at),
  KEY idx_orders_completed_at (completed_at),
  KEY idx_orders_returned_at (returned_at),
  KEY idx_orders_cancelled_at (cancelled_at),
  KEY idx_orders_partial_delivered_at (partial_delivered_at),
  KEY idx_orders_exchange_processing_at (exchange_processing_at),
  KEY idx_orders_exchange_picked_at (exchange_picked_at),
  KEY idx_orders_exchange_delivered_at (exchange_delivered_at),
  KEY idx_orders_exchange_returned_at (exchange_returned_at),
  KEY idx_orders_exchange_cancelled_at (exchange_cancelled_at),
  KEY idx_orders_delivery_person_id (delivery_person_id),
  KEY idx_orders_repair_processing_at (repair_processing_at),
  KEY idx_orders_repair_picked_at (repair_picked_at),
  KEY idx_orders_repair_delivered_at (repair_delivered_at),
  KEY idx_orders_repair_cancelled_at (repair_cancelled_at),
  KEY idx_orders_repair_returned_at (repair_returned_at),
  KEY idx_orders_confirmation_status (confirmation_status),
  KEY idx_orders_survey_next_retry_at (survey_next_retry_at),
  KEY idx_orders_deleted_at (deleted_at),
  CONSTRAINT fk_orders_customer_id FOREIGN KEY (customer_id) REFERENCES customers (id) ON DELETE RESTRICT,
  CONSTRAINT fk_orders_created_by FOREIGN KEY (created_by) REFERENCES users (id) ON DELETE RESTRICT,
  CONSTRAINT fk_orders_deleted_by FOREIGN KEY (deleted_by) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS voice_survey_settings (
  id VARCHAR(64) NOT NULL,
  enabled TINYINT(1) NOT NULL DEFAULT 0,
  delay_minutes INT NOT NULL DEFAULT 5,
  api_token TEXT NULL,
  sender VARCHAR(64) NULL,
  template_name VARCHAR(191) NULL,
  webhook_secret VARCHAR(255) NULL,
  webhook_url VARCHAR(1000) NULL,
  balance DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  pulse_seconds INT NOT NULL DEFAULT 60,
  taka_per_pulse DECIMAL(12,4) NOT NULL DEFAULT 0.5500,
  recharge_notification_enabled TINYINT(1) NOT NULL DEFAULT 1,
  max_survey_time_seconds INT NOT NULL DEFAULT 120,
  missed_call_retry_minutes INT NOT NULL DEFAULT 30,
  missed_call_retry_count INT NOT NULL DEFAULT 3,
  no_key_retry_minutes INT NOT NULL DEFAULT 10,
  no_key_retry_count INT NOT NULL DEFAULT 2,
  trigger_statuses TEXT NULL,
  cron_last_run DATETIME NULL,
  cron_last_success_at DATETIME NULL,
  cron_last_error TEXT NULL,
  cron_last_processed_count INT NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS voice_survey_events (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  order_id VARCHAR(64) NOT NULL,
  survey_id VARCHAR(64) NULL,
  event_type VARCHAR(32) NOT NULL,
  call_status VARCHAR(32) NULL,
  response VARCHAR(32) NULL,
  details TEXT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_voice_survey_events_order_created (order_id, created_at),
  KEY idx_voice_survey_events_survey_id (survey_id),
  CONSTRAINT fk_voice_survey_events_order FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS woocommerce_stores (
  id VARCHAR(64) NOT NULL,
  store_name VARCHAR(191) NOT NULL,
  store_url VARCHAR(500) NOT NULL,
  consumer_key VARCHAR(255) NULL,
  consumer_secret VARCHAR(255) NULL,
  webhook_secret VARCHAR(255) NULL,
  webhook_base_url VARCHAR(1000) NULL,
  webhook_id BIGINT NULL,
  company_page_id VARCHAR(64) NULL,
  enabled TINYINT(1) NOT NULL DEFAULT 1,
  last_synced_at DATETIME NULL,
  last_products_synced_at DATETIME NULL,
  last_sync_status VARCHAR(32) NULL,
  last_sync_message VARCHAR(1000) NULL,
  products_synced INT NOT NULL DEFAULT 0,
  orders_synced INT NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_woocommerce_stores_enabled (enabled)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS woocommerce_order_links (
  id VARCHAR(64) NOT NULL,
  store_id VARCHAR(64) NOT NULL,
  wc_order_id BIGINT NOT NULL,
  wc_order_number VARCHAR(64) NULL,
  order_id VARCHAR(64) NULL,
  status VARCHAR(32) NOT NULL DEFAULT 'imported',
  message VARCHAR(1000) NULL,
  payload_hash VARCHAR(64) NULL,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_wc_order_links_store_order (store_id, wc_order_id),
  KEY idx_wc_order_links_store_created (store_id, created_at),
  CONSTRAINT fk_wc_order_links_store FOREIGN KEY (store_id) REFERENCES woocommerce_stores(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS woocommerce_product_links (
  id VARCHAR(64) NOT NULL,
  store_id VARCHAR(64) NOT NULL,
  wc_product_id BIGINT NOT NULL,
  wc_variation_id BIGINT NOT NULL DEFAULT 0,
  sku VARCHAR(191) NULL,
  product_id VARCHAR(64) NOT NULL,
  auto_created TINYINT(1) NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_wc_product_links_remote (store_id, wc_product_id, wc_variation_id),
  KEY idx_wc_product_links_product (product_id),
  CONSTRAINT fk_wc_product_links_store FOREIGN KEY (store_id) REFERENCES woocommerce_stores(id) ON DELETE CASCADE,
  CONSTRAINT fk_wc_product_links_product FOREIGN KEY (product_id) REFERENCES products(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS shopify_stores (
  id VARCHAR(64) NOT NULL,
  store_name VARCHAR(191) NOT NULL,
  store_url VARCHAR(500) NOT NULL,
  access_token VARCHAR(255) NULL,
  api_secret VARCHAR(255) NULL,
  webhook_secret VARCHAR(255) NULL,
  webhook_base_url VARCHAR(1000) NULL,
  webhook_id VARCHAR(255) NULL,
  company_page_id VARCHAR(64) NULL,
  enabled TINYINT(1) NOT NULL DEFAULT 1,
  last_synced_at DATETIME NULL,
  last_products_synced_at DATETIME NULL,
  last_orders_synced_at DATETIME NULL,
  last_sync_status VARCHAR(32) NULL,
  last_sync_message VARCHAR(1000) NULL,
  products_synced INT NOT NULL DEFAULT 0,
  orders_synced INT NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_shopify_stores_enabled (enabled)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS shopify_order_links (
  id VARCHAR(64) NOT NULL,
  store_id VARCHAR(64) NOT NULL,
  shopify_order_id VARCHAR(255) NOT NULL,
  shopify_order_number VARCHAR(64) NULL,
  dedupe_key VARCHAR(191) NULL,
  order_id VARCHAR(64) NULL,
  status VARCHAR(32) NOT NULL DEFAULT 'imported',
  message VARCHAR(1000) NULL,
  payload_hash VARCHAR(64) NULL,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_shopify_order_links_store_order (store_id, shopify_order_id),
  UNIQUE KEY uq_shopify_order_links_store_dedupe (store_id, dedupe_key),
  KEY idx_shopify_order_links_store_created (store_id, created_at),
  CONSTRAINT fk_shopify_order_links_store FOREIGN KEY (store_id) REFERENCES shopify_stores(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS shopify_product_links (
  id VARCHAR(64) NOT NULL,
  store_id VARCHAR(64) NOT NULL,
  shopify_product_id VARCHAR(255) NOT NULL,
  shopify_variant_id VARCHAR(255) NOT NULL DEFAULT '0',
  sku VARCHAR(191) NULL,
  product_id VARCHAR(64) NOT NULL,
  auto_created TINYINT(1) NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_shopify_product_links_remote (store_id, shopify_product_id, shopify_variant_id),
  KEY idx_shopify_product_links_product (product_id),
  CONSTRAINT fk_shopify_product_links_store FOREIGN KEY (store_id) REFERENCES shopify_stores(id) ON DELETE CASCADE,
  CONSTRAINT fk_shopify_product_links_product FOREIGN KEY (product_id) REFERENCES products(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS shopify_webhook_subscriptions (
  id VARCHAR(64) NOT NULL,
  store_id VARCHAR(64) NOT NULL,
  topic VARCHAR(64) NOT NULL,
  remote_id VARCHAR(255) NOT NULL,
  uri VARCHAR(1000) NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_shopify_webhook_subscriptions_store_topic (store_id, topic),
  UNIQUE KEY uq_shopify_webhook_subscriptions_remote (store_id, remote_id),
  KEY idx_shopify_webhook_subscriptions_store (store_id),
  CONSTRAINT fk_shopify_webhook_subscriptions_store FOREIGN KEY (store_id) REFERENCES shopify_stores(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS shopify_webhook_events (
  id VARCHAR(64) NOT NULL,
  store_id VARCHAR(64) NOT NULL,
  webhook_id VARCHAR(255) NOT NULL,
  event_id VARCHAR(255) NULL,
  topic VARCHAR(64) NOT NULL,
  resource_id VARCHAR(255) NULL,
  payload_hash VARCHAR(64) NOT NULL,
  payload LONGTEXT NOT NULL,
  status VARCHAR(32) NOT NULL DEFAULT 'processing',
  message VARCHAR(1000) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  processed_at DATETIME NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_shopify_webhook_events_store_webhook (store_id, webhook_id),
  KEY idx_shopify_webhook_events_status_created (status, created_at),
  CONSTRAINT fk_shopify_webhook_events_store FOREIGN KEY (store_id) REFERENCES shopify_stores(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS bills (
  id VARCHAR(64) NOT NULL,
  bill_number VARCHAR(100) NOT NULL,
  bill_seq BIGINT NULL,
  bill_date DATE NOT NULL,
  vendor_id VARCHAR(64) NOT NULL,
  created_by VARCHAR(64) NOT NULL,
  status VARCHAR(32) NOT NULL,
  items LONGTEXT NULL,
  subtotal DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  discount DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  shipping DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  total DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  paid_amount DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  notes TEXT NULL,
  history LONGTEXT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  deleted_at DATETIME NULL,
  deleted_by VARCHAR(64) NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_bills_bill_number (bill_number),
  UNIQUE KEY uq_bills_bill_seq (bill_seq),
  KEY idx_bills_vendor_id (vendor_id),
  KEY idx_bills_created_by (created_by),
  KEY idx_bills_status_created_at (status, created_at),
  KEY idx_bills_bill_date_created_at (bill_date, created_at),
  KEY idx_bills_deleted_created_at (deleted_at, created_at),
  KEY idx_bills_deleted_created_by_created_at (deleted_at, created_by, created_at),
  KEY idx_bills_deleted_at (deleted_at),
  CONSTRAINT fk_bills_vendor_id FOREIGN KEY (vendor_id) REFERENCES vendors (id) ON DELETE RESTRICT,
  CONSTRAINT fk_bills_created_by FOREIGN KEY (created_by) REFERENCES users (id) ON DELETE RESTRICT,
  CONSTRAINT fk_bills_deleted_by FOREIGN KEY (deleted_by) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS transactions (
  id VARCHAR(64) NOT NULL,
  date DATETIME NOT NULL,
  type VARCHAR(32) NOT NULL,
  category VARCHAR(255) NOT NULL,
  account_id VARCHAR(64) NOT NULL,
  transaction_id VARCHAR(255) NULL,
  account_name VARCHAR(255) NULL,
  to_account_id VARCHAR(64) NULL,
  amount DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  description TEXT NOT NULL,
  reference_id VARCHAR(64) NULL,
  contact_id VARCHAR(64) NULL,
  payment_method VARCHAR(255) NOT NULL,
  attachment_name TEXT NULL,
  attachment_url LONGTEXT NULL,
  created_by VARCHAR(64) NOT NULL,
  history LONGTEXT NULL,
  approval_status VARCHAR(32) NOT NULL DEFAULT 'approved',
  account_effect_applied TINYINT(1) NOT NULL DEFAULT 1,
  approval_requested_by VARCHAR(64) NULL,
  approval_requested_at DATETIME NULL,
  approved_by VARCHAR(64) NULL,
  approved_at DATETIME NULL,
  declined_by VARCHAR(64) NULL,
  declined_at DATETIME NULL,
  approval_note TEXT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  deleted_at DATETIME NULL,
  deleted_by VARCHAR(64) NULL,
  PRIMARY KEY (id),
  KEY idx_transactions_account_id (account_id),
  KEY idx_transactions_to_account_id (to_account_id),
  KEY idx_transactions_created_by (created_by),
  KEY idx_transactions_type_created_at (type, created_at),
  KEY idx_transactions_date_created_at (date, created_at),
  KEY idx_transactions_deleted_created_at (deleted_at, created_at),
  KEY idx_transactions_deleted_created_by_created_at (deleted_at, created_by, created_at),
  KEY idx_transactions_deleted_type_created_at (deleted_at, type, created_at),
  KEY idx_transactions_deleted_approval_status_created_at (deleted_at, approval_status, created_at),
  KEY idx_transactions_reference_id (reference_id),
  KEY idx_transactions_contact_id (contact_id),
  KEY idx_transactions_deleted_at (deleted_at),
  CONSTRAINT fk_transactions_account_id FOREIGN KEY (account_id) REFERENCES accounts (id) ON DELETE RESTRICT,
  CONSTRAINT fk_transactions_to_account_id FOREIGN KEY (to_account_id) REFERENCES accounts (id) ON DELETE SET NULL,
  CONSTRAINT fk_transactions_created_by FOREIGN KEY (created_by) REFERENCES users (id) ON DELETE RESTRICT,
  CONSTRAINT fk_transactions_deleted_by FOREIGN KEY (deleted_by) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CALL sp_add_col('transactions', 'transaction_id', 'VARCHAR(255) NULL');
CALL sp_add_col('transactions', 'account_name', 'VARCHAR(255) NULL');

CREATE TABLE IF NOT EXISTS delivery_person_payments (
  id VARCHAR(64) NOT NULL,
  delivery_person_id VARCHAR(64) NOT NULL,
  period_start DATE NOT NULL,
  period_end DATE NOT NULL,
  period_kind VARCHAR(16) NOT NULL,
  period_label VARCHAR(255) NOT NULL,
  order_count_snapshot INT NOT NULL DEFAULT 0,
  base_amount_snapshot DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  bonus_amount DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  deduction_amount DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  amount_snapshot DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  is_partial TINYINT(1) NOT NULL DEFAULT 0,
  transaction_id VARCHAR(64) NULL,
  account_id VARCHAR(64) NULL,
  payment_method VARCHAR(255) NULL,
  category_id VARCHAR(64) NULL,
  paid_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  paid_by VARCHAR(64) NOT NULL,
  note TEXT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_delivery_person_payments_person_period (delivery_person_id, period_start, period_end),
  KEY idx_delivery_person_payments_paid_at (paid_at),
  UNIQUE KEY uq_delivery_person_payments_transaction (transaction_id),
  CONSTRAINT fk_delivery_person_payments_person FOREIGN KEY (delivery_person_id) REFERENCES delivery_persons (id) ON DELETE CASCADE,
  CONSTRAINT fk_delivery_person_payments_transaction FOREIGN KEY (transaction_id) REFERENCES transactions (id) ON DELETE SET NULL,
  CONSTRAINT fk_delivery_person_payments_account FOREIGN KEY (account_id) REFERENCES accounts (id) ON DELETE RESTRICT,
  CONSTRAINT fk_delivery_person_payments_category FOREIGN KEY (category_id) REFERENCES categories (id) ON DELETE RESTRICT,
  CONSTRAINT fk_delivery_person_payments_paid_by FOREIGN KEY (paid_by) REFERENCES users (id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `courier_webhook_events` (
  id VARCHAR(64) NOT NULL,
  provider VARCHAR(32) NOT NULL,
  event_key CHAR(64) NOT NULL,
  idempotency_key VARCHAR(255) NULL,
  event_name VARCHAR(128) NOT NULL,
  order_id VARCHAR(64) NULL,
  merchant_reference VARCHAR(255) NULL,
  consignment_id VARCHAR(255) NULL,
  event_at DATETIME NULL,
  payload LONGTEXT NOT NULL,
  processing_status VARCHAR(32) NOT NULL DEFAULT 'received',
  processing_message TEXT NULL,
  received_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  processed_at DATETIME NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_courier_webhook_provider_event (provider, event_key),
  KEY idx_courier_webhook_order_received (order_id, received_at),
  KEY idx_courier_webhook_provider_received (provider, received_at),
  KEY idx_courier_webhook_unmatched_retry (provider, processing_status, processed_at),
  CONSTRAINT fk_courier_webhook_order FOREIGN KEY (order_id) REFERENCES orders (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `courier_order_charges` (
  id VARCHAR(64) NOT NULL,
  provider VARCHAR(32) NOT NULL,
  charge_key CHAR(64) NOT NULL,
  order_id VARCHAR(64) NULL,
  consignment_id VARCHAR(255) NULL,
  merchant_reference VARCHAR(255) NULL,
  cod_fee DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  delivery_fee DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  total_charge DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  collected_amount DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  currency VARCHAR(8) NOT NULL DEFAULT 'BDT',
  source_event_id VARCHAR(64) NULL,
  provider_updated_at DATETIME NULL,
  expense_transaction_id VARCHAR(64) NULL,
  expense_status VARCHAR(32) NOT NULL DEFAULT 'not_recorded',
  expense_error TEXT NULL,
  expense_recorded_at DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_courier_charge_provider_key (provider, charge_key),
  KEY idx_courier_charge_order (order_id, provider),
  KEY idx_courier_charge_consignment (provider, consignment_id),
  KEY idx_courier_charge_reference (provider, merchant_reference),
  CONSTRAINT fk_courier_charge_order FOREIGN KEY (order_id) REFERENCES orders (id) ON DELETE SET NULL,
  CONSTRAINT fk_courier_charge_event FOREIGN KEY (source_event_id) REFERENCES courier_webhook_events (id) ON DELETE SET NULL,
  CONSTRAINT fk_courier_charge_transaction FOREIGN KEY (expense_transaction_id) REFERENCES transactions (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `courier_poll_worker_state` (
  provider VARCHAR(32) NOT NULL,
  row_offset INT UNSIGNED NOT NULL DEFAULT 0,
  last_run_at DATETIME NULL,
  last_success_at DATETIME NULL,
  last_error_at DATETIME NULL,
  last_error TEXT NULL,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (provider)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `courier_tracking_events` (
  id VARCHAR(64) NOT NULL,
  provider VARCHAR(32) NOT NULL,
  event_key CHAR(64) NOT NULL,
  order_id VARCHAR(64) NOT NULL,
  consignment_id VARCHAR(255) NULL,
  merchant_reference VARCHAR(255) NULL,
  tracking_message TEXT NULL,
  event_at DATETIME NULL,
  received_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_courier_tracking_provider_event (provider, event_key),
  KEY idx_courier_tracking_order_at (order_id, event_at),
  CONSTRAINT fk_courier_tracking_order FOREIGN KEY (order_id) REFERENCES orders (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS payroll_payments (
  id VARCHAR(64) NOT NULL,
  employee_id VARCHAR(64) NOT NULL,
  period_start DATE NOT NULL,
  period_end DATE NOT NULL,
  period_kind VARCHAR(16) NOT NULL,
  period_label VARCHAR(255) NOT NULL,
  unit_amount_snapshot DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  counted_statuses_snapshot LONGTEXT NULL,
  order_count_snapshot INT NOT NULL DEFAULT 0,
  compensation_type VARCHAR(32) NOT NULL DEFAULT 'commission',
  fixed_salary_snapshot DECIMAL(12,2) NULL,
  base_amount_snapshot DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  bonus_amount DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  deduction_amount DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  amount_snapshot DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  is_partial TINYINT(1) NOT NULL DEFAULT 0,
  wallet_payout_id VARCHAR(64) NULL,
  transaction_id VARCHAR(64) NULL,
  account_id VARCHAR(64) NULL,
  payment_method VARCHAR(255) NULL,
  category_id VARCHAR(64) NULL,
  paid_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  paid_by VARCHAR(64) NOT NULL,
  note TEXT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_payroll_payments_employee_paid_at (employee_id, paid_at),
  KEY idx_payroll_payments_period (period_start, period_end),
  KEY idx_payroll_payments_employee_period (employee_id, period_start, period_end),
  UNIQUE KEY uq_payroll_payments_wallet_payout (wallet_payout_id),
  UNIQUE KEY uq_payroll_payments_transaction (transaction_id),
  CONSTRAINT fk_payroll_payments_employee FOREIGN KEY (employee_id) REFERENCES users (id) ON DELETE CASCADE,
  CONSTRAINT fk_payroll_payments_paid_by FOREIGN KEY (paid_by) REFERENCES users (id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CALL sp_add_col('payroll_payments', 'compensation_type', 'VARCHAR(32) NOT NULL DEFAULT ''commission''');
CALL sp_add_col('payroll_payments', 'fixed_salary_snapshot', 'DECIMAL(12,2) NULL');
CALL sp_add_col('payroll_payments', 'base_amount_snapshot', 'DECIMAL(12,2) NOT NULL DEFAULT 0.00');
CALL sp_add_col('payroll_payments', 'bonus_amount', 'DECIMAL(12,2) NOT NULL DEFAULT 0.00');
CALL sp_add_col('payroll_payments', 'deduction_amount', 'DECIMAL(12,2) NOT NULL DEFAULT 0.00');
CALL sp_add_col('payroll_payments', 'is_partial', 'TINYINT(1) NOT NULL DEFAULT 0');
CALL sp_add_col('payroll_payments', 'wallet_payout_id', 'VARCHAR(64) NULL');
CALL sp_add_col('payroll_payments', 'transaction_id', 'VARCHAR(64) NULL');
CALL sp_add_col('payroll_payments', 'account_id', 'VARCHAR(64) NULL');
CALL sp_add_col('payroll_payments', 'payment_method', 'VARCHAR(255) NULL');
CALL sp_add_col('payroll_payments', 'category_id', 'VARCHAR(64) NULL');

CALL sp_create_idx('payroll_payments', 'idx_payroll_payments_employee_period', '`employee_id`, `period_start`, `period_end`');
CALL sp_create_unique_idx('payroll_payments', 'uq_payroll_payments_wallet_payout', '`wallet_payout_id`');
CALL sp_create_unique_idx('payroll_payments', 'uq_payroll_payments_transaction', '`transaction_id`');

CREATE TABLE IF NOT EXISTS wallet_payouts (
  id VARCHAR(64) NOT NULL,
  employee_id VARCHAR(64) NOT NULL,
  amount DECIMAL(12,2) NOT NULL,
  account_id VARCHAR(64) NOT NULL,
  payment_method VARCHAR(255) NOT NULL,
  category_id VARCHAR(64) NOT NULL,
  transaction_id VARCHAR(64) NOT NULL,
  payroll_payment_id VARCHAR(64) NULL,
  paid_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  paid_by VARCHAR(64) NOT NULL,
  note TEXT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_wallet_payouts_transaction_id (transaction_id),
  UNIQUE KEY uq_wallet_payouts_payroll_payment (payroll_payment_id),
  KEY idx_wallet_payouts_employee_paid_at (employee_id, paid_at),
  KEY idx_wallet_payouts_paid_at (paid_at),
  CONSTRAINT fk_wallet_payouts_employee FOREIGN KEY (employee_id) REFERENCES users (id) ON DELETE CASCADE,
  CONSTRAINT fk_wallet_payouts_account FOREIGN KEY (account_id) REFERENCES accounts (id) ON DELETE RESTRICT,
  CONSTRAINT fk_wallet_payouts_category FOREIGN KEY (category_id) REFERENCES categories (id) ON DELETE RESTRICT,
  CONSTRAINT fk_wallet_payouts_transaction FOREIGN KEY (transaction_id) REFERENCES transactions (id) ON DELETE RESTRICT,
  CONSTRAINT fk_wallet_payouts_paid_by FOREIGN KEY (paid_by) REFERENCES users (id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CALL sp_add_col('wallet_payouts', 'transaction_id', 'VARCHAR(64) NULL');
CALL sp_add_col('wallet_payouts', 'payroll_payment_id', 'VARCHAR(64) NULL');

CALL sp_create_unique_idx('wallet_payouts', 'uq_wallet_payouts_payroll_payment', '`payroll_payment_id`');

CREATE TABLE IF NOT EXISTS wallet_entries (
  id VARCHAR(64) NOT NULL,
  employee_id VARCHAR(64) NOT NULL,
  entry_type VARCHAR(32) NOT NULL,
  amount_delta DECIMAL(12,2) NOT NULL,
  unit_amount_snapshot DECIMAL(12,2) NULL,
  source_order_id VARCHAR(64) NULL,
  source_order_number VARCHAR(100) NULL,
  wallet_payout_id VARCHAR(64) NULL,
  payroll_payment_id VARCHAR(64) NULL,
  note TEXT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  created_by VARCHAR(64) NULL,
  PRIMARY KEY (id),
  KEY idx_wallet_entries_order_entry_type (source_order_id, entry_type),
  UNIQUE KEY uq_wallet_entries_wallet_payout_id (wallet_payout_id),
  KEY idx_wallet_entries_employee_created_at (employee_id, created_at),
  KEY idx_wallet_entries_created_at (created_at),
  KEY idx_wallet_entries_entry_type (entry_type),
  KEY idx_wallet_entries_payroll_payment (payroll_payment_id),
  UNIQUE KEY uq_wallet_entries_payroll_entry (payroll_payment_id, entry_type),
  CONSTRAINT fk_wallet_entries_employee FOREIGN KEY (employee_id) REFERENCES users (id) ON DELETE CASCADE,
  CONSTRAINT fk_wallet_entries_order FOREIGN KEY (source_order_id) REFERENCES orders (id) ON DELETE SET NULL,
  CONSTRAINT fk_wallet_entries_wallet_payout FOREIGN KEY (wallet_payout_id) REFERENCES wallet_payouts (id) ON DELETE SET NULL,
  CONSTRAINT fk_wallet_entries_created_by FOREIGN KEY (created_by) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CALL sp_add_col('wallet_entries', 'payroll_payment_id', 'VARCHAR(64) NULL');

CALL sp_create_idx('wallet_entries', 'idx_wallet_entries_order_entry_type', '`source_order_id`, `entry_type`');

CALL sp_drop_idx('wallet_entries', 'uq_wallet_entries_order_entry_type');
CALL sp_create_idx('wallet_entries', 'idx_wallet_entries_payroll_payment', '`payroll_payment_id`');
CALL sp_create_unique_idx('wallet_entries', 'uq_wallet_entries_payroll_entry', '`payroll_payment_id`, `entry_type`');

CALL sp_add_col('orders', 'pathao_consignment_id', 'VARCHAR(255) NULL');
CALL sp_add_col('orders', 'exchange_pathao_consignment_id', 'VARCHAR(255) NULL');
CALL sp_add_col('orders', 'steadfast_invoice', 'VARCHAR(100) NULL');
CALL sp_add_col('orders', 'steadfast_tracking_link', 'VARCHAR(1000) NULL');
CALL sp_add_col('orders', 'source_ad', 'VARCHAR(64) NULL');

CALL sp_create_idx('orders', 'idx_orders_pathao_consignment_id', '`pathao_consignment_id`');

CALL sp_create_unique_idx('orders', 'uq_orders_steadfast_invoice', '`steadfast_invoice`');

CALL sp_add_col('orders', 'partial_cogs_amount', 'DECIMAL(12,2) NOT NULL DEFAULT 0.00');
CALL sp_add_col('orders', 'partial_shipping_amount', 'DECIMAL(12,2) NOT NULL DEFAULT 0.00');
CALL sp_add_col('orders', 'partial_cod_amount', 'DECIMAL(12,2) NOT NULL DEFAULT 0.00');

CALL sp_create_idx('users', 'idx_users_active_created_id', '`deleted_at`, `is_system`, `created_at`, `id`');
CALL sp_create_idx('users', 'idx_users_active_role_name_id', '`deleted_at`, `is_system`, `role`, `name`, `id`');

CALL sp_create_idx('customers', 'idx_customers_active_created_id', '`deleted_at`, `created_at`, `id`');
CALL sp_create_idx('customers', 'idx_customers_active_creator_created_id', '`deleted_at`, `created_by`, `created_at`, `id`');

CALL sp_create_idx('vendors', 'idx_vendors_active_created_id', '`deleted_at`, `created_at`, `id`');

CALL sp_create_idx('products', 'idx_products_active_created_id', '`deleted_at`, `created_at`, `id`');
CALL sp_create_idx('products', 'idx_products_active_category_created_id', '`deleted_at`, `category`, `created_at`, `id`');
CALL sp_create_idx('products', 'idx_products_active_creator_created_id', '`deleted_at`, `created_by`, `created_at`, `id`');

CALL sp_create_idx('orders', 'idx_orders_active_created_id', '`deleted_at`, `created_at`, `id`');
CALL sp_create_idx('orders', 'idx_orders_active_status_created_id', '`deleted_at`, `status`, `created_at`, `id`');
CALL sp_create_idx('orders', 'idx_orders_active_creator_created_id', '`deleted_at`, `created_by`, `created_at`, `id`');
CALL sp_create_idx('orders', 'idx_orders_active_customer_created_id', '`deleted_at`, `customer_id`, `created_at`, `id`');
CALL sp_create_idx('orders', 'idx_orders_active_source_ad_created_id', '`deleted_at`, `source_ad`, `created_at`, `id`');

CALL sp_create_idx('bills', 'idx_bills_active_created_id', '`deleted_at`, `created_at`, `id`');
CALL sp_create_idx('bills', 'idx_bills_active_status_created_id', '`deleted_at`, `status`, `created_at`, `id`');
CALL sp_create_idx('bills', 'idx_bills_active_creator_created_id', '`deleted_at`, `created_by`, `created_at`, `id`');
CALL sp_create_idx('bills', 'idx_bills_active_vendor_created_id', '`deleted_at`, `vendor_id`, `created_at`, `id`');

CALL sp_create_idx('transactions', 'idx_transactions_active_created_id', '`deleted_at`, `created_at`, `id`');
CALL sp_create_idx('transactions', 'idx_transactions_active_date_id', '`deleted_at`, `date`, `id`');
CALL sp_create_idx('transactions', 'idx_transactions_active_type_created_id', '`deleted_at`, `type`, `created_at`, `id`');
CALL sp_create_idx('transactions', 'idx_transactions_active_approval_created_id', '`deleted_at`, `approval_status`, `created_at`, `id`');
CALL sp_create_idx('transactions', 'idx_transactions_active_creator_created_id', '`deleted_at`, `created_by`, `created_at`, `id`');

CALL sp_create_idx('notifications', 'idx_notifications_active_updated_id', '`is_active`, `updated_at`, `id`');

CALL sp_create_idx('notification_receipts', 'idx_notification_receipts_user_updated', '`user_id`, `updated_at`, `notification_id`');

CALL sp_create_idx('wallet_entries', 'idx_wallet_entries_employee_created_id', '`employee_id`, `created_at`, `id`');
CALL sp_create_idx('wallet_entries', 'idx_wallet_entries_employee_type_order', '`employee_id`, `entry_type`, `source_order_id`, `created_at`, `id`');

CALL sp_create_idx('payroll_payments', 'idx_payroll_payments_type_employee_paid_id', '`compensation_type`, `employee_id`, `paid_at`, `id`');

CALL sp_create_idx('orders', 'idx_orders_pl_report', '`deleted_at`, `status`, `order_date`, `paid_amount`, `page_id`');

CALL sp_create_idx('bills', 'idx_bills_pl_report', '`deleted_at`, `bill_date`, `paid_amount`');

CALL sp_create_idx('transactions', 'idx_transactions_pl_report', '`deleted_at`, `type`, `category`, `date`');

-- ─── Batch Management Tables ───────────────────────────────────────

CREATE TABLE IF NOT EXISTS batch_categories (
  id VARCHAR(36) NOT NULL,
  name VARCHAR(255) NOT NULL,
  description TEXT NULL,
  color VARCHAR(50) NOT NULL DEFAULT '#ebf4ff',
  parent_id VARCHAR(36) NULL,
  is_system TINYINT(1) NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  deleted_at DATETIME NULL,
  deleted_by VARCHAR(36) NULL,
  PRIMARY KEY (id),
  KEY idx_batch_categories_parent_id (parent_id),
  KEY idx_batch_categories_deleted_at (deleted_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS batches (
  id VARCHAR(36) NOT NULL,
  name VARCHAR(255) NOT NULL,
  slug VARCHAR(255) NULL,
  sku VARCHAR(100) NULL,
  category_id VARCHAR(36) NULL,
  image VARCHAR(500) NOT NULL DEFAULT '/uploads/Empty_product.png',
  population INT NOT NULL DEFAULT 0,
  average_age_days INT NOT NULL DEFAULT 0,
  sale_price DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  purchase_price DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  description TEXT NULL,
  created_by VARCHAR(36) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  deleted_at DATETIME NULL,
  deleted_by VARCHAR(36) NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uk_batches_slug (slug),
  KEY idx_batches_category_id (category_id),
  KEY idx_batches_created_by (created_by),
  KEY idx_batches_deleted_at (deleted_at),
  CONSTRAINT fk_batches_category FOREIGN KEY (category_id) REFERENCES categories(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS batch_event_types (
  id VARCHAR(36) NOT NULL,
  name VARCHAR(255) NOT NULL,
  description TEXT NULL,
  is_system TINYINT(1) NOT NULL DEFAULT 1,
  requires_population_change TINYINT(1) NOT NULL DEFAULT 0,
  requires_expense_amount TINYINT(1) NOT NULL DEFAULT 0,
  requires_account_id TINYINT(1) NOT NULL DEFAULT 0,
  requires_payment_method TINYINT(1) NOT NULL DEFAULT 0,
  requires_notes TINYINT(1) NOT NULL DEFAULT 0,
  stock_adjustment_direction VARCHAR(20) NOT NULL DEFAULT 'none',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS batch_events (
  id VARCHAR(36) NOT NULL,
  batch_id VARCHAR(36) NOT NULL,
  event_type_id VARCHAR(36) NOT NULL,
  event_date DATE NOT NULL,
  population_change INT NOT NULL DEFAULT 0,
  population_after INT NOT NULL DEFAULT 0,
  expense_amount DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  account_id VARCHAR(36) NULL,
  payment_method VARCHAR(36) NULL,
  notes TEXT NULL,
  created_by VARCHAR(36) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_batch_events_batch_id (batch_id),
  KEY idx_batch_events_event_type_id (event_type_id),
  KEY idx_batch_events_event_date (event_date),
  KEY idx_batch_events_created_by (created_by),
  CONSTRAINT fk_batch_events_batch FOREIGN KEY (batch_id) REFERENCES batches(id) ON DELETE CASCADE,
  CONSTRAINT fk_batch_events_event_type FOREIGN KEY (event_type_id) REFERENCES batch_event_types(id) ON DELETE RESTRICT,
  CONSTRAINT fk_batch_events_account FOREIGN KEY (account_id) REFERENCES accounts(id) ON DELETE SET NULL,
  CONSTRAINT fk_batch_events_payment_method FOREIGN KEY (payment_method) REFERENCES payment_methods(id) ON DELETE SET NULL,
  CONSTRAINT fk_batch_events_created_by FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS batch_stock_adjustments (
  id VARCHAR(36) NOT NULL,
  batch_id VARCHAR(36) NOT NULL,
  change_amount INT NOT NULL DEFAULT 0,
  direction VARCHAR(20) NOT NULL,
  created_by VARCHAR(36) NULL,
  event_id VARCHAR(36) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_batch_stock_adj_batch_id (batch_id),
  KEY idx_batch_stock_adj_event_id (event_id),
  CONSTRAINT fk_batch_stock_adj_batch FOREIGN KEY (batch_id) REFERENCES batches(id) ON DELETE CASCADE,
  CONSTRAINT fk_batch_stock_adj_event FOREIGN KEY (event_id) REFERENCES batch_events(id) ON DELETE SET NULL,
  CONSTRAINT fk_batch_stock_adj_created_by FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CALL sp_drop_fk('batches', 'fk_batches_category');

CALL sp_add_fk('batches', 'fk_batches_category', '(`category_id`)', 'categories', '(`id`)', 'ON DELETE SET NULL');

-- Migration: 2026-06-22_central_notifications.sql
SET NAMES utf8mb4;

SET time_zone = '+00:00';

CREATE TABLE IF NOT EXISTS notifications (
  id VARCHAR(64) NOT NULL,
  system_key VARCHAR(191) NULL,
  subject VARCHAR(255) NOT NULL,
  content_html LONGTEXT NOT NULL,
  target_roles LONGTEXT NOT NULL,
  starts_at DATETIME NULL,
  ends_at DATETIME NULL,
  action_config LONGTEXT NULL,
  metadata LONGTEXT NULL,
  created_by VARCHAR(64) NULL,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  is_system_generated TINYINT(1) NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_notifications_system_key (system_key),
  KEY idx_notifications_active_window (is_active, starts_at, ends_at),
  KEY idx_notifications_created_by (created_by),
  KEY idx_notifications_created_at (created_at),
  CONSTRAINT fk_notifications_created_by FOREIGN KEY (created_by) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS notification_receipts (
  notification_id VARCHAR(64) NOT NULL,
  user_id VARCHAR(64) NOT NULL,
  is_read TINYINT(1) NOT NULL DEFAULT 0,
  read_at DATETIME NULL,
  action_result VARCHAR(32) NULL,
  acted_at DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (notification_id, user_id),
  KEY idx_notification_receipts_user_read (user_id, is_read, read_at),
  KEY idx_notification_receipts_action_result (action_result),
  CONSTRAINT fk_notification_receipts_notification FOREIGN KEY (notification_id) REFERENCES notifications (id) ON DELETE CASCADE,
  CONSTRAINT fk_notification_receipts_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CALL sp_add_col('notifications', 'system_key', 'VARCHAR(191) NULL');
CALL sp_add_col('notifications', 'action_config', 'LONGTEXT NULL');
CALL sp_add_col('notifications', 'metadata', 'LONGTEXT NULL');
CALL sp_add_col('notifications', 'is_system_generated', 'TINYINT(1) NOT NULL DEFAULT 0');
CALL sp_add_col('notifications', 'updated_at', 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP');

CALL sp_add_col('notification_receipts', 'action_result', 'VARCHAR(32) NULL');
CALL sp_add_col('notification_receipts', 'acted_at', 'DATETIME NULL');
CALL sp_add_col('notification_receipts', 'updated_at', 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP');

-- Migration: 2026-06-26_system_categories.sql
CALL sp_add_col('categories', 'is_system', 'BOOLEAN DEFAULT FALSE NOT NULL');

-- Skipped data-mutating statement from 2026-06-26_system_categories.sql.

-- Migration: 2026-07-02_meta_ads.sql
CREATE TABLE IF NOT EXISTS meta_ads_oauth_states (
  id VARCHAR(64) NOT NULL,
  user_id VARCHAR(64) NOT NULL,
  redirect_after VARCHAR(255) DEFAULT NULL,
  created_at DATETIME NOT NULL,
  expires_at DATETIME NOT NULL,
  used_at DATETIME DEFAULT NULL,
  PRIMARY KEY (id),
  KEY idx_meta_ads_oauth_states_user (user_id),
  KEY idx_meta_ads_oauth_states_expires (expires_at),
  CONSTRAINT fk_meta_ads_oauth_states_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS meta_ads_connections (
  id VARCHAR(64) NOT NULL,
  user_id VARCHAR(64) NOT NULL,
  meta_user_id VARCHAR(64) DEFAULT NULL,
  meta_user_name VARCHAR(255) DEFAULT NULL,
  access_token TEXT NOT NULL,
  token_type VARCHAR(64) DEFAULT NULL,
  expires_at DATETIME DEFAULT NULL,
  scopes TEXT DEFAULT NULL,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  last_synced_at DATETIME DEFAULT NULL,
  sync_error TEXT DEFAULT NULL,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_meta_ads_connections_user_meta (user_id, meta_user_id),
  KEY idx_meta_ads_connections_user (user_id),
  CONSTRAINT fk_meta_ads_connections_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS meta_businesses (
  id VARCHAR(64) NOT NULL,
  connection_id VARCHAR(64) NOT NULL,
  meta_business_id VARCHAR(64) NOT NULL,
  name VARCHAR(255) NOT NULL,
  verification_status VARCHAR(64) DEFAULT NULL,
  raw_json JSON DEFAULT NULL,
  last_synced_at DATETIME DEFAULT NULL,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_meta_businesses_meta_id (meta_business_id),
  KEY idx_meta_businesses_connection (connection_id),
  CONSTRAINT fk_meta_businesses_connection FOREIGN KEY (connection_id) REFERENCES meta_ads_connections (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS meta_ad_accounts (
  id VARCHAR(64) NOT NULL,
  connection_id VARCHAR(64) NOT NULL,
  business_id VARCHAR(64) DEFAULT NULL,
  meta_ad_account_id VARCHAR(64) NOT NULL,
  account_id VARCHAR(64) NOT NULL,
  name VARCHAR(255) NOT NULL,
  currency VARCHAR(16) DEFAULT NULL,
  account_status VARCHAR(64) DEFAULT NULL,
  timezone_name VARCHAR(128) DEFAULT NULL,
  raw_json JSON DEFAULT NULL,
  last_synced_at DATETIME DEFAULT NULL,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_meta_ad_accounts_meta_id (meta_ad_account_id),
  KEY idx_meta_ad_accounts_connection (connection_id),
  KEY idx_meta_ad_accounts_business (business_id),
  CONSTRAINT fk_meta_ad_accounts_connection FOREIGN KEY (connection_id) REFERENCES meta_ads_connections (id) ON DELETE CASCADE,
  CONSTRAINT fk_meta_ad_accounts_business FOREIGN KEY (business_id) REFERENCES meta_businesses (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS meta_campaigns (
  id VARCHAR(64) NOT NULL,
  ad_account_id VARCHAR(64) NOT NULL,
  business_id VARCHAR(64) DEFAULT NULL,
  meta_campaign_id VARCHAR(64) NOT NULL,
  name VARCHAR(255) NOT NULL,
  objective VARCHAR(128) DEFAULT NULL,
  status VARCHAR(64) DEFAULT NULL,
  effective_status VARCHAR(64) DEFAULT NULL,
  buying_type VARCHAR(64) DEFAULT NULL,
  start_time DATETIME DEFAULT NULL,
  stop_time DATETIME DEFAULT NULL,
  raw_json JSON DEFAULT NULL,
  last_synced_at DATETIME DEFAULT NULL,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_meta_campaigns_meta_id (meta_campaign_id),
  KEY idx_meta_campaigns_account (ad_account_id),
  KEY idx_meta_campaigns_business (business_id),
  CONSTRAINT fk_meta_campaigns_account FOREIGN KEY (ad_account_id) REFERENCES meta_ad_accounts (id) ON DELETE CASCADE,
  CONSTRAINT fk_meta_campaigns_business FOREIGN KEY (business_id) REFERENCES meta_businesses (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS meta_ad_sets (
  id VARCHAR(64) NOT NULL,
  campaign_id VARCHAR(64) DEFAULT NULL,
  ad_account_id VARCHAR(64) NOT NULL,
  business_id VARCHAR(64) DEFAULT NULL,
  meta_ad_set_id VARCHAR(64) NOT NULL,
  name VARCHAR(255) NOT NULL,
  status VARCHAR(64) DEFAULT NULL,
  effective_status VARCHAR(64) DEFAULT NULL,
  daily_budget DECIMAL(14,2) DEFAULT NULL,
  lifetime_budget DECIMAL(14,2) DEFAULT NULL,
  start_time DATETIME DEFAULT NULL,
  end_time DATETIME DEFAULT NULL,
  raw_json JSON DEFAULT NULL,
  last_synced_at DATETIME DEFAULT NULL,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_meta_ad_sets_meta_id (meta_ad_set_id),
  KEY idx_meta_ad_sets_campaign (campaign_id),
  KEY idx_meta_ad_sets_account (ad_account_id),
  KEY idx_meta_ad_sets_business (business_id),
  CONSTRAINT fk_meta_ad_sets_campaign FOREIGN KEY (campaign_id) REFERENCES meta_campaigns (id) ON DELETE SET NULL,
  CONSTRAINT fk_meta_ad_sets_account FOREIGN KEY (ad_account_id) REFERENCES meta_ad_accounts (id) ON DELETE CASCADE,
  CONSTRAINT fk_meta_ad_sets_business FOREIGN KEY (business_id) REFERENCES meta_businesses (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS meta_ads (
  id VARCHAR(64) NOT NULL,
  ad_set_id VARCHAR(64) DEFAULT NULL,
  campaign_id VARCHAR(64) DEFAULT NULL,
  ad_account_id VARCHAR(64) NOT NULL,
  business_id VARCHAR(64) DEFAULT NULL,
  meta_ad_id VARCHAR(64) NOT NULL,
  name VARCHAR(255) NOT NULL,
  status VARCHAR(64) DEFAULT NULL,
  effective_status VARCHAR(64) DEFAULT NULL,
  configured_status VARCHAR(64) DEFAULT NULL,
  objective VARCHAR(128) DEFAULT NULL,
  creative_id VARCHAR(64) DEFAULT NULL,
  thumbnail_url TEXT DEFAULT NULL,
  image_url TEXT DEFAULT NULL,
  video_url TEXT DEFAULT NULL,
  primary_text TEXT DEFAULT NULL,
  headline TEXT DEFAULT NULL,
  description TEXT DEFAULT NULL,
  call_to_action VARCHAR(128) DEFAULT NULL,
  placements_json JSON DEFAULT NULL,
  spend DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  reach BIGINT NOT NULL DEFAULT 0,
  impressions BIGINT NOT NULL DEFAULT 0,
  clicks BIGINT NOT NULL DEFAULT 0,
  ctr DECIMAL(12,6) NOT NULL DEFAULT 0.000000,
  cpc DECIMAL(14,6) NOT NULL DEFAULT 0.000000,
  cpm DECIMAL(14,6) NOT NULL DEFAULT 0.000000,
  conversions DECIMAL(14,2) DEFAULT NULL,
  results DECIMAL(14,2) DEFAULT NULL,
  roas DECIMAL(14,6) DEFAULT NULL,
  metrics_json JSON DEFAULT NULL,
  creative_json JSON DEFAULT NULL,
  raw_json JSON DEFAULT NULL,
  created_time DATETIME DEFAULT NULL,
  updated_time DATETIME DEFAULT NULL,
  start_time DATETIME DEFAULT NULL,
  end_time DATETIME DEFAULT NULL,
  last_synced_at DATETIME DEFAULT NULL,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_meta_ads_meta_id (meta_ad_id),
  KEY idx_meta_ads_status (effective_status, status),
  KEY idx_meta_ads_updated_time (updated_time),
  KEY idx_meta_ads_ad_set (ad_set_id),
  KEY idx_meta_ads_campaign (campaign_id),
  KEY idx_meta_ads_account (ad_account_id),
  KEY idx_meta_ads_business (business_id),
  CONSTRAINT fk_meta_ads_ad_set FOREIGN KEY (ad_set_id) REFERENCES meta_ad_sets (id) ON DELETE SET NULL,
  CONSTRAINT fk_meta_ads_campaign FOREIGN KEY (campaign_id) REFERENCES meta_campaigns (id) ON DELETE SET NULL,
  CONSTRAINT fk_meta_ads_account FOREIGN KEY (ad_account_id) REFERENCES meta_ad_accounts (id) ON DELETE CASCADE,
  CONSTRAINT fk_meta_ads_business FOREIGN KEY (business_id) REFERENCES meta_businesses (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Migration: 2026-07-08_meta_ads_currency_insights.sql
-- Meta Ads: Display Currency Settings + Insights Cache
-- Adds currency display configuration to meta_ads_settings
-- Adds per-ad insights breakdown cache table

-- Settings table with currency fields (created if missing, or columns added if table exists)
CREATE TABLE IF NOT EXISTS meta_ads_settings (
  id VARCHAR(64) NOT NULL,
  app_id VARCHAR(255) DEFAULT NULL,
  app_secret VARCHAR(500) DEFAULT NULL,
  redirect_uri VARCHAR(500) DEFAULT NULL,
  login_config_id VARCHAR(255) DEFAULT NULL,
  graph_version VARCHAR(64) DEFAULT NULL,
  oauth_scopes VARCHAR(500) DEFAULT NULL,
  display_currency_code VARCHAR(8) DEFAULT 'BDT',
  display_currency_rate_to_bdt DECIMAL(14,4) DEFAULT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Insights cache: stores daily, demographics, placements, devices breakdowns
CREATE TABLE IF NOT EXISTS meta_ads_insights_cache (
  id VARCHAR(36) PRIMARY KEY,
  ad_id VARCHAR(64) NOT NULL,
  category VARCHAR(32) NOT NULL,
  data_json LONGTEXT,
  last_synced_at DATETIME,
  created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_insights_ad_category (ad_id, category)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CALL sp_create_idx('meta_ads_insights_cache', 'idx_meta_ads_insights_cache_ad', 'ad_id');

-- Migration: 2026-07-08_meta_ads_sync_cache.sql
-- Meta Ads Sync Cache Table
-- Stores the last sync results to avoid repeated API calls

CREATE TABLE IF NOT EXISTS meta_ads_sync_cache (
    id VARCHAR(36) PRIMARY KEY,
    sync_data LONGTEXT,
    last_synced_at DATETIME,
    sync_duration_ms INT,
    error_message LONGTEXT,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
);

CALL sp_create_idx('meta_ads_sync_cache', 'idx_meta_ads_sync_cache_synced_at', 'last_synced_at DESC');

-- Migration: 2026-07-10_grow_your_business.sql
-- Grow Your Business: Recommendations cache + OpenRouter provider + Business Growth settings
-- Adds business_recommendations table for AI-generated product insights
-- Adds business_growth_settings table for dedicated AI config
-- Adds openrouter provider columns to agent_settings

CREATE TABLE IF NOT EXISTS business_recommendations (
  id VARCHAR(64) NOT NULL,
  recommendation_type VARCHAR(64) NOT NULL,
  title VARCHAR(255) NOT NULL,
  description LONGTEXT NOT NULL,
  badge_color VARCHAR(16) NOT NULL DEFAULT 'green',
  priority INT NOT NULL DEFAULT 0,
  product_ids_json LONGTEXT NULL,
  metadata_json LONGTEXT NULL,
  generated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  expires_at DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_business_recommendations_type (recommendation_type),
  KEY idx_business_recommendations_priority (priority),
  KEY idx_business_recommendations_generated (generated_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS business_growth_settings (
  id VARCHAR(64) NOT NULL,
  provider VARCHAR(32) NOT NULL DEFAULT 'openai',
  openai_base_url VARCHAR(500) NULL,
  openai_api_key VARCHAR(500) NULL,
  openai_model VARCHAR(255) NULL,
  anthropic_base_url VARCHAR(500) NULL,
  anthropic_api_key VARCHAR(500) NULL,
  anthropic_model VARCHAR(255) NULL,
  google_base_url VARCHAR(500) NULL,
  google_api_key VARCHAR(500) NULL,
  google_model VARCHAR(255) NULL,
  openrouter_base_url VARCHAR(500) NULL,
  openrouter_api_key VARCHAR(500) NULL,
  openrouter_model VARCHAR(255) NULL,
  groq_base_url VARCHAR(500) NULL,
  groq_api_key VARCHAR(500) NULL,
  groq_model VARCHAR(255) NULL,
  recommendation_cache_hours INT NOT NULL DEFAULT 6,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CALL sp_add_col('agent_settings', 'openrouter_enabled', 'TINYINT(1) NOT NULL DEFAULT 0');
CALL sp_add_col('agent_settings', 'openrouter_base_url', 'VARCHAR(500) NULL');
CALL sp_add_col('agent_settings', 'openrouter_api_key', 'VARCHAR(500) NULL');
CALL sp_add_col('agent_settings', 'openrouter_model', 'VARCHAR(255) NULL');

-- Migration: 2026-07-11_exchange_consignment.sql
CALL sp_add_col('orders', 'exchange_courier', 'TEXT');
CALL sp_add_col('orders', 'exchange_steadfast_consignment_id', 'TEXT');
CALL sp_add_col('orders', 'exchange_carrybee_consignment_id', 'TEXT');
CALL sp_add_col('orders', 'exchange_paperfly_tracking_number', 'TEXT');
CALL sp_add_col('orders', 'exchange_courier_history', 'TEXT');

-- Migration: 2026-07-11_meta_ads_insights_daily.sql
-- Daily Meta ads insights for range-accurate marketing dashboard metrics.
CREATE TABLE IF NOT EXISTS meta_ads_insights_daily (
  id VARCHAR(64) NOT NULL,
  ad_id VARCHAR(64) NOT NULL,
  meta_ad_id VARCHAR(64) NOT NULL,
  insight_date DATE NOT NULL,
  spend DECIMAL(14,4) NOT NULL DEFAULT 0,
  impressions INT NOT NULL DEFAULT 0,
  reach INT NOT NULL DEFAULT 0,
  clicks INT NOT NULL DEFAULT 0,
  ctr DECIMAL(12,6) DEFAULT NULL,
  cpc DECIMAL(14,4) DEFAULT NULL,
  cpm DECIMAL(14,4) DEFAULT NULL,
  conversions DECIMAL(14,4) DEFAULT NULL,
  currency VARCHAR(16) DEFAULT NULL,
  synced_at DATETIME DEFAULT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_meta_ads_insights_daily_ad_date (ad_id, insight_date),
  KEY idx_meta_ads_insights_daily_date (insight_date),
  KEY idx_meta_ads_insights_daily_meta_ad (meta_ad_id),
  KEY idx_meta_ads_insights_daily_ad_date (ad_id, insight_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Migration: 2026-07-11_meta_ads_settings_exchange_rate_mode.sql
CALL sp_add_col('meta_ads_settings', 'exchange_rate_mode', 'VARCHAR(16) NOT NULL DEFAULT ''fixed''');
CALL sp_add_col('meta_ads_settings', 'vat_percentage', 'DECIMAL(5,2) DEFAULT NULL');
CALL sp_add_col('meta_ads_settings', 'realtime_rate_cache', 'DECIMAL(14,4) DEFAULT NULL');
CALL sp_add_col('meta_ads_settings', 'realtime_rate_updated_at', 'DATETIME DEFAULT NULL');

-- Migration: 2026-07-11_order_bill_return_exchange.sql


-- Migration: 2026-07-20_auto_calling_system.sql
-- Auto Calling System (AwajDigital Voice Survey)
-- Adds voice survey columns to orders table and creates voice_survey_settings table.
-- Uses webhooks for survey result delivery (not polling).

-- Voice survey settings table
CREATE TABLE IF NOT EXISTS voice_survey_settings (
  id VARCHAR(64) NOT NULL,
  enabled TINYINT(1) NOT NULL DEFAULT 0,
  delay_minutes INT NOT NULL DEFAULT 5,
  api_token TEXT NULL,
  sender VARCHAR(64) NULL,
  template_name VARCHAR(191) NULL,
  webhook_secret VARCHAR(255) NULL,
  max_survey_time_seconds INT NOT NULL DEFAULT 120,
  missed_call_retry_minutes INT NOT NULL DEFAULT 30,
  missed_call_retry_count INT NOT NULL DEFAULT 3,
  no_key_retry_minutes INT NOT NULL DEFAULT 10,
  no_key_retry_count INT NOT NULL DEFAULT 2,
  trigger_statuses TEXT NULL,
  cron_last_run DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CALL sp_add_col('voice_survey_settings', 'trigger_statuses', 'TEXT NULL');

CALL sp_add_col('orders', 'survey_id', 'VARCHAR(64) NULL');
CALL sp_add_col('orders', 'survey_status', 'VARCHAR(32) NULL DEFAULT NULL');
CALL sp_add_col('orders', 'survey_response', 'VARCHAR(16) NULL');
CALL sp_add_col('orders', 'survey_call_status', 'VARCHAR(32) NULL');
CALL sp_add_col('orders', 'confirmation_status', 'VARCHAR(32) NULL');
CALL sp_add_col('orders', 'survey_result_fetch_at', 'DATETIME NULL');
CALL sp_add_col('orders', 'survey_next_retry_at', 'DATETIME NULL');
CALL sp_add_col('orders', 'survey_retry_count', 'INT NOT NULL DEFAULT 0');
CALL sp_add_col('orders', 'survey_last_retry_reason', 'VARCHAR(32) NULL');
CALL sp_add_col('orders', 'survey_last_retry_at', 'DATETIME NULL');
CALL sp_add_col('orders', 'survey_triggered_at', 'DATETIME NULL');

CALL sp_create_idx('orders', 'idx_orders_survey_status', 'survey_status');

CALL sp_create_idx('orders', 'idx_orders_confirmation_status', 'confirmation_status');

CALL sp_create_idx('orders', 'idx_orders_survey_next_retry_at', 'survey_next_retry_at');

-- Migration: 2026-07-20_payment_email_hardening.sql
-- Payment confirmation email settings and auto-calling recharge audit trail.
-- This migration is additive and does not modify existing business rows.

CREATE TABLE IF NOT EXISTS email_settings (
  id VARCHAR(64) NOT NULL,
  recipient_email VARCHAR(255) NULL,
  smtp_host VARCHAR(255) NULL,
  smtp_port INT NOT NULL DEFAULT 587,
  smtp_username VARCHAR(255) NULL,
  smtp_password VARCHAR(500) NULL,
  smtp_encryption VARCHAR(16) NOT NULL DEFAULT 'tls',
  sender_email VARCHAR(255) NULL,
  sender_name VARCHAR(255) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS auto_calling_recharges (
  id VARCHAR(64) NOT NULL,
  local_reference VARCHAR(64) NULL,
  gateway_payment_id VARCHAR(255) NULL,
  amount DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  status VARCHAR(32) NOT NULL DEFAULT 'processing',
  submitted_by VARCHAR(64) NULL,
  submitted_at DATETIME NULL,
  processed_at DATETIME NULL,
  raw_payload LONGTEXT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_auto_calling_recharges_reference (local_reference),
  KEY idx_recharges_status (status),
  KEY idx_recharges_gateway_payment (gateway_payment_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CALL sp_add_col('auto_calling_recharges', 'raw_payload', 'LONGTEXT NULL');

CALL sp_create_idx('auto_calling_recharges', 'idx_recharges_gateway_payment', 'gateway_payment_id');

CREATE TABLE IF NOT EXISTS developer_notes (
  id VARCHAR(64) NOT NULL,
  content LONGTEXT NULL,
  updated_by VARCHAR(64) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Migration: 2026-07-20_product_units_fractional_pricing.sql
CALL sp_add_col('units', 'is_fraction', 'TINYINT(1) NOT NULL DEFAULT 0');

CALL sp_add_col('products', 'unit_id', 'VARCHAR(64) NULL');
CALL sp_add_col('products', 'dynamic_pricing', 'LONGTEXT NULL');

-- Migration: 2026-07-21_maintenance_content.sql
CALL sp_add_col('app_capability_settings', 'maintenance_image_url', 'VARCHAR(1000) NULL');
CALL sp_add_col('app_capability_settings', 'maintenance_caption', 'VARCHAR(500) NULL');
CALL sp_add_col('app_capability_settings', 'maintenance_subtitle', 'TEXT NULL');
CALL sp_add_col('app_capability_settings', 'maintenance_explanation', 'TEXT NULL');
CALL sp_add_col('app_capability_settings', 'maintenance_ends_at', 'DATETIME NULL');

-- Migration: 2026-07-21_meta_ads_metric_accuracy.sql
CALL sp_add_col('meta_ads_insights_daily', 'purchase_value', 'DECIMAL(16,4) NULL AFTER `conversions`');
CALL sp_add_col('meta_ads_insights_daily', 'purchase_roas', 'DECIMAL(14,6) NULL AFTER `purchase_value`');

-- Migration: 2026-07-21_meta_messenger_platform.sql
-- Meta Messenger Platform shared inbox for Facebook Page conversations.
-- Message transport remains with Meta; these tables retain webhook history and Page configuration.

CREATE TABLE IF NOT EXISTS messenger_settings (
  id VARCHAR(64) NOT NULL,
  page_access_token TEXT NULL,
  page_id VARCHAR(64) NULL,
  verify_token VARCHAR(255) NULL,
  app_secret VARCHAR(500) NULL,
  graph_version VARCHAR(16) NOT NULL DEFAULT 'v25.0',
  page_name VARCHAR(191) NULL,
  page_username VARCHAR(191) NULL,
  page_picture_url VARCHAR(1000) NULL,
  human_agent_enabled TINYINT(1) NOT NULL DEFAULT 0,
  subscribed TINYINT(1) NOT NULL DEFAULT 0,
  subscribed_fields LONGTEXT NULL,
  greeting VARCHAR(160) NULL,
  get_started_enabled TINYINT(1) NOT NULL DEFAULT 0,
  ice_breakers_json LONGTEXT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS messenger_contacts (
  id VARCHAR(64) NOT NULL,
  psid VARCHAR(191) NOT NULL,
  name VARCHAR(191) NULL,
  first_name VARCHAR(100) NULL,
  last_name VARCHAR(100) NULL,
  profile_picture_url VARCHAR(1000) NULL,
  locale VARCHAR(32) NULL,
  unread_count INT NOT NULL DEFAULT 0,
  last_message_preview VARCHAR(500) NULL,
  last_message_type VARCHAR(32) NULL,
  last_message_at DATETIME NULL,
  last_user_message_at DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_messenger_contacts_psid (psid),
  KEY idx_messenger_contacts_last_message (last_message_at),
  KEY idx_messenger_contacts_unread (unread_count)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS messenger_messages (
  id VARCHAR(64) NOT NULL,
  contact_id VARCHAR(64) NOT NULL,
  mid VARCHAR(255) NULL,
  direction VARCHAR(16) NOT NULL,
  message_type VARCHAR(32) NOT NULL DEFAULT 'text',
  message_text LONGTEXT NULL,
  attachment_url VARCHAR(1500) NULL,
  attachment_id VARCHAR(255) NULL,
  attachments_json LONGTEXT NULL,
  media_mime_type VARCHAR(127) NULL,
  file_name VARCHAR(255) NULL,
  status VARCHAR(32) NOT NULL DEFAULT 'received',
  error_code VARCHAR(64) NULL,
  error_message TEXT NULL,
  reply_to_mid VARCHAR(255) NULL,
  reaction VARCHAR(64) NULL,
  reaction_actor VARCHAR(16) NULL,
  quick_reply_payload VARCHAR(500) NULL,
  quick_replies_json LONGTEXT NULL,
  payload_json LONGTEXT NULL,
  message_at DATETIME NOT NULL,
  created_by VARCHAR(64) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_messenger_messages_mid (mid),
  KEY idx_messenger_messages_contact_time (contact_id, message_at),
  KEY idx_messenger_messages_status (status),
  CONSTRAINT fk_messenger_messages_contact FOREIGN KEY (contact_id) REFERENCES messenger_contacts(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Migration: 2026-07-21_meta_whatsapp_cloud_api.sql
-- Meta WhatsApp Cloud API inbox.
-- Message transport comes from Meta; these tables retain webhook-delivered history for the inbox UI.

CREATE TABLE IF NOT EXISTS whatsapp_settings (
  id VARCHAR(64) NOT NULL,
  access_token TEXT NULL,
  phone_number_id VARCHAR(64) NULL,
  business_account_id VARCHAR(64) NULL,
  verify_token VARCHAR(255) NULL,
  app_secret VARCHAR(500) NULL,
  graph_version VARCHAR(16) NOT NULL DEFAULT 'v25.0',
  display_phone_number VARCHAR(64) NULL,
  verified_name VARCHAR(191) NULL,
  quality_rating VARCHAR(32) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS whatsapp_contacts (
  id VARCHAR(64) NOT NULL,
  wa_id VARCHAR(32) NOT NULL,
  phone_number VARCHAR(32) NOT NULL,
  name VARCHAR(191) NULL,
  profile_name VARCHAR(191) NULL,
  unread_count INT NOT NULL DEFAULT 0,
  last_message_preview VARCHAR(500) NULL,
  last_message_type VARCHAR(32) NULL,
  last_message_at DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_whatsapp_contacts_wa_id (wa_id),
  KEY idx_whatsapp_contacts_last_message_at (last_message_at),
  KEY idx_whatsapp_contacts_unread (unread_count)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS whatsapp_messages (
  id VARCHAR(64) NOT NULL,
  contact_id VARCHAR(64) NOT NULL,
  wa_message_id VARCHAR(255) NULL,
  direction VARCHAR(16) NOT NULL,
  message_type VARCHAR(32) NOT NULL DEFAULT 'text',
  message_text LONGTEXT NULL,
  caption TEXT NULL,
  media_id VARCHAR(255) NULL,
  media_url VARCHAR(500) NULL,
  media_mime_type VARCHAR(127) NULL,
  file_name VARCHAR(255) NULL,
  status VARCHAR(32) NOT NULL DEFAULT 'received',
  error_code VARCHAR(64) NULL,
  error_message TEXT NULL,
  reply_to_message_id VARCHAR(255) NULL,
  payload_json LONGTEXT NULL,
  message_at DATETIME NOT NULL,
  created_by VARCHAR(64) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_whatsapp_messages_wa_message_id (wa_message_id),
  KEY idx_whatsapp_messages_contact_time (contact_id, message_at),
  KEY idx_whatsapp_messages_status (status),
  CONSTRAINT fk_whatsapp_messages_contact FOREIGN KEY (contact_id) REFERENCES whatsapp_contacts(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Migration: 2026-07-21_whatsapp_welcome_experience.sql
CALL sp_add_col('whatsapp_settings', 'welcome_message', 'TEXT NULL AFTER quality_rating');
CALL sp_add_col('whatsapp_settings', 'get_started_enabled', 'TINYINT(1) NOT NULL DEFAULT 0 AFTER welcome_message');
CALL sp_add_col('whatsapp_settings', 'ice_breakers_json', 'LONGTEXT NULL AFTER get_started_enabled');

CALL sp_add_col('whatsapp_contacts', 'welcome_sent_at', 'DATETIME NULL AFTER last_message_at');

CALL sp_create_idx('whatsapp_contacts', 'idx_whatsapp_contacts_welcome_sent', 'welcome_sent_at');

-- Migration: 2026-07-21_woocommerce_integration.sql
CALL sp_add_col('users', 'is_system', 'TINYINT(1) NOT NULL DEFAULT 0 AFTER role');

CREATE TABLE IF NOT EXISTS woocommerce_stores (
  id VARCHAR(64) NOT NULL,
  store_name VARCHAR(191) NOT NULL,
  store_url VARCHAR(500) NOT NULL,
  consumer_key VARCHAR(255) NULL,
  consumer_secret VARCHAR(255) NULL,
  webhook_secret VARCHAR(255) NULL,
  webhook_base_url VARCHAR(1000) NULL,
  webhook_id BIGINT NULL,
  company_page_id VARCHAR(64) NULL,
  enabled TINYINT(1) NOT NULL DEFAULT 1,
  last_synced_at DATETIME NULL,
  last_sync_status VARCHAR(32) NULL,
  last_sync_message VARCHAR(1000) NULL,
  orders_synced INT NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_woocommerce_stores_enabled (enabled)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CALL sp_add_col('woocommerce_stores', 'webhook_base_url', 'VARCHAR(1000) NULL AFTER webhook_secret');

CREATE TABLE IF NOT EXISTS woocommerce_order_links (
  id VARCHAR(64) NOT NULL,
  store_id VARCHAR(64) NOT NULL,
  wc_order_id BIGINT NOT NULL,
  wc_order_number VARCHAR(64) NULL,
  order_id VARCHAR(64) NULL,
  status VARCHAR(32) NOT NULL DEFAULT 'imported',
  message VARCHAR(1000) NULL,
  payload_hash VARCHAR(64) NULL,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_wc_order_links_store_order (store_id, wc_order_id),
  KEY idx_wc_order_links_store_created (store_id, created_at),
  CONSTRAINT fk_wc_order_links_store FOREIGN KEY (store_id) REFERENCES woocommerce_stores(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS woocommerce_product_links (
  id VARCHAR(64) NOT NULL,
  store_id VARCHAR(64) NOT NULL,
  wc_product_id BIGINT NOT NULL,
  wc_variation_id BIGINT NOT NULL DEFAULT 0,
  sku VARCHAR(191) NULL,
  product_id VARCHAR(64) NOT NULL,
  auto_created TINYINT(1) NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_wc_product_links_remote (store_id, wc_product_id, wc_variation_id),
  KEY idx_wc_product_links_product (product_id),
  CONSTRAINT fk_wc_product_links_store FOREIGN KEY (store_id) REFERENCES woocommerce_stores(id) ON DELETE CASCADE,
  CONSTRAINT fk_wc_product_links_product FOREIGN KEY (product_id) REFERENCES products(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Migration: 2026-07-22_auto_calling_runtime_repair.sql
CALL sp_add_col('voice_survey_settings', 'webhook_url', 'VARCHAR(1000) NULL AFTER webhook_secret');

CREATE TABLE IF NOT EXISTS voice_survey_events (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  order_id VARCHAR(64) NOT NULL,
  survey_id VARCHAR(64) NULL,
  event_type VARCHAR(32) NOT NULL,
  call_status VARCHAR(32) NULL,
  response VARCHAR(32) NULL,
  details TEXT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_voice_survey_events_order_created (order_id, created_at),
  KEY idx_voice_survey_events_survey_id (survey_id),
  CONSTRAINT fk_voice_survey_events_order FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Migration: 2026-07-22_be_smart_llm_settings.sql
-- Central LLM profiles, per-feature model assignments, and Be smart controls.

CREATE TABLE IF NOT EXISTS llm_configurations (
  id VARCHAR(64) NOT NULL,
  label VARCHAR(191) NOT NULL,
  provider VARCHAR(32) NOT NULL,
  enabled TINYINT(1) NOT NULL DEFAULT 1,
  base_url VARCHAR(500) NULL,
  api_key TEXT NULL,
  model VARCHAR(255) NOT NULL,
  organization VARCHAR(255) NULL,
  project VARCHAR(255) NULL,
  site_url VARCHAR(500) NULL,
  app_name VARCHAR(255) NULL,
  anthropic_version VARCHAR(32) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_llm_configurations_provider_enabled (provider, enabled)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS llm_feature_assignments (
  feature_key VARCHAR(64) NOT NULL,
  configuration_id VARCHAR(64) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (feature_key),
  KEY idx_llm_feature_assignments_configuration (configuration_id),
  CONSTRAINT fk_llm_feature_assignments_configuration
    FOREIGN KEY (configuration_id) REFERENCES llm_configurations(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS be_smart_settings (
  id VARCHAR(64) NOT NULL,
  smart_customer_adding TINYINT(1) NOT NULL DEFAULT 0,
  smart_vendor_adding TINYINT(1) NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Migration: 2026-07-23_auto_calling_worker_health.sql
CALL sp_add_col('voice_survey_settings', 'cron_last_success_at', 'DATETIME NULL AFTER cron_last_run');
CALL sp_add_col('voice_survey_settings', 'cron_last_error', 'TEXT NULL AFTER cron_last_success_at');
CALL sp_add_col('voice_survey_settings', 'cron_last_processed_count', 'INT NOT NULL DEFAULT 0 AFTER cron_last_error');

-- Migration: 2026-07-23_lead_intelligence.sql
-- Lead intelligence, multimodal model profiles, analysis history, and realtime events.

CREATE TABLE IF NOT EXISTS multimodal_llm_configurations (
  id VARCHAR(64) NOT NULL,
  label VARCHAR(191) NOT NULL,
  provider VARCHAR(32) NOT NULL,
  enabled TINYINT(1) NOT NULL DEFAULT 1,
  base_url VARCHAR(500) NULL,
  api_key TEXT NULL,
  model VARCHAR(255) NOT NULL,
  organization VARCHAR(255) NULL,
  project VARCHAR(255) NULL,
  site_url VARCHAR(500) NULL,
  app_name VARCHAR(255) NULL,
  anthropic_version VARCHAR(32) NULL,
  system_prompt LONGTEXT NULL,
  temperature DECIMAL(5,3) NOT NULL DEFAULT 0.100,
  max_tokens INT NOT NULL DEFAULT 4096,
  supports_vision TINYINT(1) NOT NULL DEFAULT 1,
  supports_audio TINYINT(1) NOT NULL DEFAULT 1,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_multimodal_llm_enabled (enabled)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS multimodal_llm_assignments (
  id VARCHAR(32) NOT NULL,
  configuration_id VARCHAR(64) NULL,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  CONSTRAINT fk_multimodal_assignment_configuration FOREIGN KEY (configuration_id) REFERENCES multimodal_llm_configurations(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS lead_profiles (
  id VARCHAR(64) NOT NULL,
  source_channel VARCHAR(32) NOT NULL,
  messenger_contact_id VARCHAR(64) NULL,
  whatsapp_contact_id VARCHAR(64) NULL,
  assigned_model_id VARCHAR(64) NULL,
  status VARCHAR(32) NOT NULL DEFAULT 'new',
  stage VARCHAR(32) NOT NULL DEFAULT 'new',
  score DECIMAL(5,2) NOT NULL DEFAULT 0,
  order_probability DECIMAL(5,2) NOT NULL DEFAULT 0,
  profile_json LONGTEXT NOT NULL,
  last_analyzed_message_id VARCHAR(255) NULL,
  last_message_at DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  archived_at DATETIME NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_lead_messenger_contact (messenger_contact_id),
  UNIQUE KEY uq_lead_whatsapp_contact (whatsapp_contact_id),
  KEY idx_leads_updated (updated_at),
  KEY idx_leads_status_score (status, score),
  CONSTRAINT fk_lead_model FOREIGN KEY (assigned_model_id) REFERENCES multimodal_llm_configurations(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS lead_analysis_runs (
  id VARCHAR(64) NOT NULL,
  lead_id VARCHAR(64) NOT NULL,
  trigger_message_id VARCHAR(255) NULL,
  model_id VARCHAR(64) NULL,
  status VARCHAR(24) NOT NULL DEFAULT 'queued',
  result_json LONGTEXT NULL,
  error_message TEXT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  completed_at DATETIME NULL,
  PRIMARY KEY (id),
  KEY idx_lead_runs_lead_time (lead_id, created_at),
  CONSTRAINT fk_lead_runs_lead FOREIGN KEY (lead_id) REFERENCES lead_profiles(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS lead_suggestions (
  id VARCHAR(64) NOT NULL,
  lead_id VARCHAR(64) NOT NULL,
  analysis_run_id VARCHAR(64) NULL,
  suggestion_type VARCHAR(32) NOT NULL,
  text LONGTEXT NOT NULL,
  reason TEXT NULL,
  confidence DECIMAL(5,2) NOT NULL DEFAULT 0,
  status VARCHAR(24) NOT NULL DEFAULT 'available',
  sent_message_id VARCHAR(255) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_lead_suggestions_lead_status (lead_id, status, created_at),
  CONSTRAINT fk_lead_suggestions_lead FOREIGN KEY (lead_id) REFERENCES lead_profiles(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS lead_events (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  lead_id VARCHAR(64) NOT NULL,
  event_type VARCHAR(64) NOT NULL,
  payload_json LONGTEXT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_lead_events_cursor (id),
  KEY idx_lead_events_lead (lead_id, id),
  CONSTRAINT fk_lead_events_lead FOREIGN KEY (lead_id) REFERENCES lead_profiles(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Migration: 2026-07-24_mame_ai_agent_runtime.sql
CALL sp_add_col('llm_configurations', 'supports_tool_calling', 'TINYINT(1) NOT NULL DEFAULT 0');
CALL sp_add_col('llm_configurations', 'supports_structured_output', 'TINYINT(1) NOT NULL DEFAULT 0');
CALL sp_add_col('llm_configurations', 'supports_vision', 'TINYINT(1) NOT NULL DEFAULT 0');
CALL sp_add_col('llm_configurations', 'supports_audio', 'TINYINT(1) NOT NULL DEFAULT 0');
CALL sp_add_col('llm_configurations', 'context_window_tokens', 'INT NOT NULL DEFAULT 32768');
CALL sp_add_col('llm_configurations', 'default_output_tokens', 'INT NOT NULL DEFAULT 4096');

CALL sp_add_col('agent_settings', 'query_max_columns', 'INT NOT NULL DEFAULT 30');
CALL sp_add_col('agent_settings', 'query_max_bytes', 'INT NOT NULL DEFAULT 100000');
CALL sp_add_col('agent_settings', 'run_timeout_seconds', 'INT NOT NULL DEFAULT 240');
CALL sp_add_col('agent_settings', 'context_budget_tokens', 'INT NOT NULL DEFAULT 12000');
CALL sp_add_col('agent_settings', 'max_output_tokens', 'INT NOT NULL DEFAULT 4096');
CALL sp_add_col('agent_settings', 'retry_limit', 'INT NOT NULL DEFAULT 2');
CALL sp_add_col('agent_settings', 'confirmation_expiry_minutes', 'INT NOT NULL DEFAULT 15');
CALL sp_add_col('agent_settings', 'lease_seconds', 'INT NOT NULL DEFAULT 90');
CALL sp_add_col('agent_settings', 'worker_last_heartbeat', 'DATETIME NULL');
CALL sp_add_col('agent_settings', 'worker_last_success_at', 'DATETIME NULL');
CALL sp_add_col('agent_settings', 'worker_last_error_at', 'DATETIME NULL');
CALL sp_add_col('agent_settings', 'worker_last_error', 'TEXT NULL');

CALL sp_add_col('agent_conversations', 'summary', 'LONGTEXT NULL');
CALL sp_add_col('agent_conversations', 'summary_boundary_message_id', 'VARCHAR(64) NULL');
CALL sp_add_col('agent_conversations', 'summary_updated_at', 'DATETIME NULL');

CALL sp_add_col('agent_runs', 'active_conversation_key', 'VARCHAR(64) NULL');
CALL sp_add_col('agent_runs', 'route', 'VARCHAR(32) NULL');
CALL sp_add_col('agent_runs', 'routed_domains_json', 'LONGTEXT NULL');
CALL sp_add_col('agent_runs', 'fast_configuration_id', 'VARCHAR(64) NULL');
CALL sp_add_col('agent_runs', 'reasoning_configuration_id', 'VARCHAR(64) NULL');
CALL sp_add_col('agent_runs', 'multimodal_configuration_id', 'VARCHAR(64) NULL');
CALL sp_add_col('agent_runs', 'worker_id', 'VARCHAR(191) NULL');
CALL sp_add_col('agent_runs', 'lease_expires_at', 'DATETIME NULL');
CALL sp_add_col('agent_runs', 'heartbeat_at', 'DATETIME NULL');
CALL sp_add_col('agent_runs', 'attempts', 'INT NOT NULL DEFAULT 0');
CALL sp_add_col('agent_runs', 'cancellation_requested_at', 'DATETIME NULL');
CALL sp_add_col('agent_runs', 'cancellation_reason', 'TEXT NULL');
CALL sp_add_col('agent_runs', 'current_activity', 'VARCHAR(500) NULL');
CALL sp_add_col('agent_runs', 'tool_call_count', 'INT NOT NULL DEFAULT 0');
CALL sp_add_col('agent_runs', 'model_call_count', 'INT NOT NULL DEFAULT 0');
CALL sp_add_col('agent_runs', 'input_tokens', 'BIGINT NOT NULL DEFAULT 0');
CALL sp_add_col('agent_runs', 'output_tokens', 'BIGINT NOT NULL DEFAULT 0');
CALL sp_add_col('agent_runs', 'event_sequence', 'INT NOT NULL DEFAULT 0');
CALL sp_add_col('agent_runs', 'attachment_ids_json', 'LONGTEXT NULL');
CALL sp_add_col('agent_runs', 'resume_payload_json', 'LONGTEXT NULL');
CALL sp_create_unique_idx('agent_runs', 'uq_agent_runs_active_conversation', '`active_conversation_key`');
CALL sp_create_idx('agent_runs', 'idx_agent_runs_queue_lease', '`status`, `lease_expires_at`, `created_at`');
CALL sp_create_idx('agent_runs', 'idx_agent_runs_worker', '`worker_id`, `lease_expires_at`');

-- Skipped data-mutating statement from 2026-07-24_mame_ai_agent_runtime.sql.

CALL sp_add_col('agent_messages', 'attachment_ids_json', 'LONGTEXT NULL');
CALL sp_add_col('agent_messages', 'structured_reference_json', 'LONGTEXT NULL');

CALL sp_add_col('agent_tool_calls', 'provider_call_id', 'VARCHAR(191) NULL');
CALL sp_add_col('agent_tool_calls', 'tool_version', 'VARCHAR(32) NOT NULL DEFAULT ''1.0.0''');
CALL sp_add_col('agent_tool_calls', 'risk_class', 'VARCHAR(32) NOT NULL DEFAULT ''read''');
CALL sp_add_col('agent_tool_calls', 'error_message', 'TEXT NULL');
CALL sp_add_col('agent_tool_calls', 'confirmation_bundle_id', 'VARCHAR(64) NULL');
CALL sp_add_col('agent_tool_calls', 'updated_at', 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP');
CALL sp_create_unique_idx('agent_tool_calls', 'uq_agent_tool_calls_provider_id', '`run_id`, `provider_call_id`');
CALL sp_create_idx('agent_tool_calls', 'idx_agent_tool_calls_status', '`run_id`, `status`');

CALL sp_create_unique_idx('agent_run_events', 'uq_agent_run_events_sequence', '`run_id`, `sequence_no`');
CALL sp_create_idx('agent_run_events', 'idx_agent_run_events_cursor', '`run_id`, `sequence_no`, `created_at`');

CALL sp_add_col('agent_db_query_audit', 'allowed_datasets_json', 'LONGTEXT NULL');
CALL sp_add_col('agent_db_query_audit', 'returned_columns_json', 'LONGTEXT NULL');
CALL sp_add_col('agent_db_query_audit', 'decision', 'VARCHAR(32) NOT NULL DEFAULT ''allowed''');
CALL sp_add_col('agent_db_query_audit', 'error_message', 'TEXT NULL');

CREATE TABLE IF NOT EXISTS agent_action_bundles (
  id VARCHAR(64) NOT NULL,
  run_id VARCHAR(64) NOT NULL,
  user_id VARCHAR(64) NOT NULL,
  immutable_hash CHAR(64) NOT NULL,
  confirmation_token_hash CHAR(64) NOT NULL,
  status VARCHAR(32) NOT NULL DEFAULT 'pending',
  expires_at DATETIME NOT NULL,
  confirmed_by VARCHAR(64) NULL,
  confirmed_at DATETIME NULL,
  rejected_at DATETIME NULL,
  rejection_reason TEXT NULL,
  execution_started_at DATETIME NULL,
  execution_finished_at DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_agent_action_bundles_run (run_id, created_at),
  KEY idx_agent_action_bundles_user_status (user_id, status, expires_at),
  CONSTRAINT fk_agent_action_bundles_run FOREIGN KEY (run_id) REFERENCES agent_runs(id) ON DELETE CASCADE,
  CONSTRAINT fk_agent_action_bundles_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  CONSTRAINT fk_agent_action_bundles_confirmer FOREIGN KEY (confirmed_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS agent_action_items (
  id VARCHAR(64) NOT NULL,
  bundle_id VARCHAR(64) NOT NULL,
  position_no INT NOT NULL,
  tool_name VARCHAR(191) NOT NULL,
  tool_version VARCHAR(32) NOT NULL DEFAULT '1.0.0',
  dependencies_json LONGTEXT NULL,
  input_json LONGTEXT NOT NULL,
  preview_json LONGTEXT NULL,
  idempotency_key CHAR(64) NOT NULL,
  status VARCHAR(32) NOT NULL DEFAULT 'pending',
  result_json LONGTEXT NULL,
  error_message TEXT NULL,
  started_at DATETIME NULL,
  completed_at DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_agent_action_items_position (bundle_id, position_no),
  UNIQUE KEY uq_agent_action_items_idempotency (idempotency_key),
  KEY idx_agent_action_items_status (bundle_id, status),
  CONSTRAINT fk_agent_action_items_bundle FOREIGN KEY (bundle_id) REFERENCES agent_action_bundles(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS agent_attachments (
  id VARCHAR(64) NOT NULL,
  user_id VARCHAR(64) NOT NULL,
  original_name VARCHAR(255) NOT NULL,
  storage_path VARCHAR(1000) NOT NULL,
  mime_type VARCHAR(191) NOT NULL,
  size_bytes BIGINT NOT NULL DEFAULT 0,
  sha256_hash CHAR(64) NOT NULL,
  retention_state VARCHAR(32) NOT NULL DEFAULT 'active',
  deleted_at DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_agent_attachments_user (user_id, retention_state, created_at),
  CONSTRAINT fk_agent_attachments_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS agent_model_calls (
  id VARCHAR(64) NOT NULL,
  run_id VARCHAR(64) NOT NULL,
  phase VARCHAR(64) NOT NULL,
  profile_id VARCHAR(64) NULL,
  provider VARCHAR(32) NULL,
  model VARCHAR(255) NULL,
  provider_request_id VARCHAR(255) NULL,
  finish_reason VARCHAR(64) NULL,
  input_tokens INT NOT NULL DEFAULT 0,
  output_tokens INT NOT NULL DEFAULT 0,
  duration_ms INT NOT NULL DEFAULT 0,
  error_message TEXT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_agent_model_calls_run (run_id, created_at),
  KEY idx_agent_model_calls_profile (profile_id, created_at),
  CONSTRAINT fk_agent_model_calls_run FOREIGN KEY (run_id) REFERENCES agent_runs(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Migration: 2026-07-24_order_status_undo_journal.sql
CREATE TABLE IF NOT EXISTS order_status_undo_events (
  id VARCHAR(64) NOT NULL,
  order_id VARCHAR(64) NOT NULL,
  order_number VARCHAR(100) NOT NULL,
  from_status VARCHAR(32) NOT NULL,
  to_status VARCHAR(32) NOT NULL,
  source_action VARCHAR(64) NOT NULL,
  before_snapshot LONGTEXT NOT NULL,
  after_snapshot LONGTEXT NOT NULL,
  transaction_ids LONGTEXT NULL,
  wallet_entry_ids LONGTEXT NULL,
  stock_deltas LONGTEXT NULL,
  created_by VARCHAR(64) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  undone_at DATETIME NULL,
  undone_by VARCHAR(64) NULL,
  undo_batch_id VARCHAR(64) NULL,
  PRIMARY KEY (id),
  KEY idx_order_status_undo_events_order_active (order_id, undone_at, created_at),
  KEY idx_order_status_undo_events_batch (undo_batch_id),
  CONSTRAINT fk_order_status_undo_events_order FOREIGN KEY (order_id) REFERENCES orders (id) ON DELETE CASCADE,
  CONSTRAINT fk_order_status_undo_events_created_by FOREIGN KEY (created_by) REFERENCES users (id) ON DELETE SET NULL,
  CONSTRAINT fk_order_status_undo_events_undone_by FOREIGN KEY (undone_by) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Migration: 2026-07-25_order_status_canonicalization.sql
-- Skipped data-mutating statement from 2026-07-25_order_status_canonicalization.sql.

-- Skipped data-mutating statement from 2026-07-25_order_status_canonicalization.sql.

-- Skipped data-mutating statement from 2026-07-25_order_status_canonicalization.sql.

-- Skipped data-mutating statement from 2026-07-25_order_status_canonicalization.sql.

-- Skipped data-mutating statement from 2026-07-25_order_status_canonicalization.sql.

-- Skipped data-mutating statement from 2026-07-25_order_status_canonicalization.sql.

-- Migration: 2026-07-26_customer_fraud_snapshots.sql
CALL sp_add_col('customers', 'fraud_check_result', 'LONGTEXT NULL');
CALL sp_add_col('customers', 'fraud_check_percentage', 'DECIMAL(5,2) NULL');
CALL sp_add_col('customers', 'fraud_check_phone', 'VARCHAR(64) NULL');
CALL sp_add_col('customers', 'fraud_checked_at', 'DATETIME NULL');

-- Migration: 2026-07-26_subscription_feature_visibility.sql
CALL sp_add_col('app_capability_settings', 'tier_key', 'VARCHAR(64) NULL');
CALL sp_add_col('app_capability_settings', 'show_inactive_subscription_features', 'TINYINT(1) NOT NULL DEFAULT 1');

-- Migration: 2026-08-04_courier_webhooks_and_shipping_expenses.sql
CALL sp_add_col('courier_settings', 'automatically_deduct_shipping_costs', 'TINYINT(1) NOT NULL DEFAULT 0');
CALL sp_add_col('courier_settings', 'carrybee_webhook_signature', 'VARCHAR(500) NULL');
CALL sp_add_col('courier_settings', 'paperfly_webhook_secret', 'VARCHAR(500) NULL');
CALL sp_add_col('courier_settings', 'pathao_webhook_header', 'VARCHAR(128) NULL');
CALL sp_add_col('courier_settings', 'pathao_webhook_secret', 'VARCHAR(500) NULL');

CREATE TABLE IF NOT EXISTS `courier_webhook_events` (
  `id` VARCHAR(64) NOT NULL,
  `provider` VARCHAR(32) NOT NULL,
  `event_key` CHAR(64) NOT NULL,
  `event_name` VARCHAR(128) NOT NULL,
  `order_id` VARCHAR(64) NULL,
  `merchant_reference` VARCHAR(255) NULL,
  `consignment_id` VARCHAR(255) NULL,
  `event_at` DATETIME NULL,
  `payload` LONGTEXT NOT NULL,
  `processing_status` VARCHAR(32) NOT NULL DEFAULT 'received',
  `processing_message` TEXT NULL,
  `received_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `processed_at` DATETIME NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_courier_webhook_provider_event` (`provider`, `event_key`),
  KEY `idx_courier_webhook_order_received` (`order_id`, `received_at`),
  KEY `idx_courier_webhook_provider_received` (`provider`, `received_at`),
  CONSTRAINT `fk_courier_webhook_order` FOREIGN KEY (`order_id`) REFERENCES `orders` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `courier_order_charges` (
  `id` VARCHAR(64) NOT NULL,
  `provider` VARCHAR(32) NOT NULL,
  `charge_key` CHAR(64) NOT NULL,
  `order_id` VARCHAR(64) NULL,
  `consignment_id` VARCHAR(255) NULL,
  `merchant_reference` VARCHAR(255) NULL,
  `cod_fee` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `delivery_fee` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `total_charge` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `currency` VARCHAR(8) NOT NULL DEFAULT 'BDT',
  `source_event_id` VARCHAR(64) NULL,
  `provider_updated_at` DATETIME NULL,
  `expense_transaction_id` VARCHAR(64) NULL,
  `expense_status` VARCHAR(32) NOT NULL DEFAULT 'not_recorded',
  `expense_error` TEXT NULL,
  `expense_recorded_at` DATETIME NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_courier_charge_provider_key` (`provider`, `charge_key`),
  KEY `idx_courier_charge_order` (`order_id`, `provider`),
  KEY `idx_courier_charge_consignment` (`provider`, `consignment_id`),
  KEY `idx_courier_charge_reference` (`provider`, `merchant_reference`),
  CONSTRAINT `fk_courier_charge_order` FOREIGN KEY (`order_id`) REFERENCES `orders` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_courier_charge_event` FOREIGN KEY (`source_event_id`) REFERENCES `courier_webhook_events` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_courier_charge_transaction` FOREIGN KEY (`expense_transaction_id`) REFERENCES `transactions` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Migration: 2026-08-04_recurring_transactions.sql
-- Independent recurring transaction schedules and idempotent generated occurrences.

CREATE TABLE IF NOT EXISTS recurring_transactions (
  id VARCHAR(64) NOT NULL,
  type VARCHAR(16) NOT NULL,
  account_id VARCHAR(64) NOT NULL,
  category_id VARCHAR(64) NOT NULL,
  payment_method VARCHAR(191) NOT NULL,
  amount DECIMAL(15,2) NOT NULL DEFAULT 0,
  note TEXT NULL,
  recurrence_interval VARCHAR(16) NOT NULL,
  start_at DATETIME NOT NULL,
  next_run_at DATETIME NOT NULL,
  next_attempt_at DATETIME NULL,
  last_run_at DATETIME NULL,
  last_transaction_id VARCHAR(64) NULL,
  run_count INT UNSIGNED NOT NULL DEFAULT 0,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  last_error TEXT NULL,
  last_error_at DATETIME NULL,
  created_by VARCHAR(64) NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_recurring_transactions_due (is_active, next_run_at, next_attempt_at),
  KEY idx_recurring_transactions_account (account_id),
  KEY idx_recurring_transactions_category (category_id),
  KEY idx_recurring_transactions_creator (created_by),
  CONSTRAINT fk_recurring_transactions_account FOREIGN KEY (account_id) REFERENCES accounts (id) ON DELETE RESTRICT,
  CONSTRAINT fk_recurring_transactions_category FOREIGN KEY (category_id) REFERENCES categories (id) ON DELETE RESTRICT,
  CONSTRAINT fk_recurring_transactions_creator FOREIGN KEY (created_by) REFERENCES users (id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS recurring_transaction_worker_state (
  id TINYINT UNSIGNED NOT NULL,
  worker_started_at DATETIME NULL,
  worker_heartbeat_at DATETIME NULL,
  worker_last_success_at DATETIME NULL,
  worker_last_error_at DATETIME NULL,
  worker_last_error TEXT NULL,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CALL sp_add_col('transactions', 'recurring_transaction_id', 'VARCHAR(64) NULL AFTER reference_id');
CALL sp_add_col('transactions', 'recurring_scheduled_for', 'DATETIME NULL AFTER recurring_transaction_id');
CALL sp_create_unique_idx('transactions', 'uq_transactions_recurring_occurrence', 'recurring_transaction_id, recurring_scheduled_for');
CALL sp_create_idx('transactions', 'idx_transactions_recurring_transaction', 'recurring_transaction_id');

-- Migration: 2026-08-05_product_selection_mode.sql
-- Add product selection mode setting for order/bill product dropdowns.

CALL sp_add_col('system_defaults', 'product_selection_mode', 'VARCHAR(16) NOT NULL DEFAULT ''simple''');

-- Migration: 2026-08-05_steadfast_tracking_invoice_auto_payment.sql
CALL sp_add_col('courier_settings', 'steadfast_invoice', 'VARCHAR(100) NULL');
CALL sp_add_col('courier_settings', 'automatically_mark_paid_after_delivery', 'TINYINT(1) NOT NULL DEFAULT 0');

CALL sp_add_col('orders', 'steadfast_tracking_link', 'VARCHAR(1000) NULL');
CALL sp_add_col('orders', 'steadfast_invoice', 'VARCHAR(100) NULL');

CALL sp_create_unique_idx('orders', 'uq_orders_steadfast_invoice', '`steadfast_invoice`');

-- Migration: 2026-08-06_courier_per_courier_defaults.sql
CALL sp_add_col('courier_settings', 'steadfast_default_account_id', 'VARCHAR(64) NULL');
CALL sp_add_col('courier_settings', 'steadfast_default_expense_category_id', 'VARCHAR(64) NULL');
CALL sp_add_col('courier_settings', 'steadfast_default_income_category_id', 'VARCHAR(64) NULL');
CALL sp_add_col('courier_settings', 'steadfast_default_payment_method', 'VARCHAR(255) NULL');
CALL sp_add_col('courier_settings', 'carrybee_default_account_id', 'VARCHAR(64) NULL');
CALL sp_add_col('courier_settings', 'carrybee_default_expense_category_id', 'VARCHAR(64) NULL');
CALL sp_add_col('courier_settings', 'carrybee_default_income_category_id', 'VARCHAR(64) NULL');
CALL sp_add_col('courier_settings', 'carrybee_default_payment_method', 'VARCHAR(255) NULL');
CALL sp_add_col('courier_settings', 'paperfly_default_account_id', 'VARCHAR(64) NULL');
CALL sp_add_col('courier_settings', 'paperfly_default_expense_category_id', 'VARCHAR(64) NULL');
CALL sp_add_col('courier_settings', 'paperfly_default_income_category_id', 'VARCHAR(64) NULL');
CALL sp_add_col('courier_settings', 'paperfly_default_payment_method', 'VARCHAR(255) NULL');
CALL sp_add_col('courier_settings', 'pathao_default_account_id', 'VARCHAR(64) NULL');
CALL sp_add_col('courier_settings', 'pathao_default_expense_category_id', 'VARCHAR(64) NULL');
CALL sp_add_col('courier_settings', 'pathao_default_income_category_id', 'VARCHAR(64) NULL');
CALL sp_add_col('courier_settings', 'pathao_default_payment_method', 'VARCHAR(255) NULL');

CALL sp_add_col('courier_order_charges', 'collected_amount', 'DECIMAL(12,2) NOT NULL DEFAULT 0.00');

-- Migration: 2026-08-06_whatsapp_embedded_signup_coexistence.sql
CALL sp_add_col('whatsapp_settings', 'platform_type', 'VARCHAR(32) NULL AFTER quality_rating');
CALL sp_add_col('whatsapp_settings', 'is_on_biz_app', 'TINYINT(1) NULL AFTER platform_type');
CALL sp_add_col('whatsapp_settings', 'connection_status', 'VARCHAR(32) NOT NULL DEFAULT ''disconnected'' AFTER is_on_biz_app');
CALL sp_add_col('whatsapp_settings', 'contacts_sync_request_id', 'VARCHAR(255) NULL AFTER connection_status');
CALL sp_add_col('whatsapp_settings', 'contacts_sync_requested_at', 'DATETIME NULL AFTER contacts_sync_request_id');
CALL sp_add_col('whatsapp_settings', 'history_sync_request_id', 'VARCHAR(255) NULL AFTER contacts_sync_requested_at');
CALL sp_add_col('whatsapp_settings', 'history_sync_requested_at', 'DATETIME NULL AFTER history_sync_request_id');
CALL sp_add_col('whatsapp_settings', 'last_webhook_at', 'DATETIME NULL AFTER history_sync_requested_at');

-- Migration: 2026-08-06_whatsapp_embedded_signup_configuration.sql
CALL sp_add_col('whatsapp_settings', 'embedded_signup_app_id', 'VARCHAR(64) NULL AFTER business_account_id');
CALL sp_add_col('whatsapp_settings', 'embedded_signup_config_id', 'VARCHAR(64) NULL AFTER embedded_signup_app_id');
CALL sp_add_col('whatsapp_settings', 'webhook_url', 'VARCHAR(500) NULL AFTER app_secret');

-- Migration: 2026-08-07_dashboard_configuration.sql
CREATE TABLE IF NOT EXISTS dashboard_configurations (
  id VARCHAR(64) PRIMARY KEY,
  name VARCHAR(120) NOT NULL,
  is_system TINYINT(1) NOT NULL DEFAULT 0,
  system_key VARCHAR(20) NULL,
  kpi_cards LONGTEXT NOT NULL,
  widgets LONGTEXT NOT NULL,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  UNIQUE KEY uq_dashboard_configurations_name (name),
  UNIQUE KEY uq_dashboard_configurations_system_key (system_key),
  KEY idx_dashboard_configurations_is_system (is_system)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CALL sp_add_col('role_permissions', 'dashboard_id', 'VARCHAR(64) NULL AFTER permissions');
CALL sp_create_idx('role_permissions', 'idx_role_permissions_dashboard_id', 'dashboard_id');

-- Migration: 2026-08-08_fix_expense_shipping_category.sql
-- Skipped data-mutating statement from 2026-08-08_fix_expense_shipping_category.sql.

-- Skipped data-mutating statement from 2026-08-08_fix_expense_shipping_category.sql.

-- Skipped data-mutating statement from 2026-08-08_fix_expense_shipping_category.sql.

-- Skipped data-mutating statement from 2026-08-08_fix_expense_shipping_category.sql.

-- Skipped data-mutating statement from 2026-08-08_fix_expense_shipping_category.sql.

-- Skipped data-mutating statement from 2026-08-08_fix_expense_shipping_category.sql.

-- Migration: 2026-08-08_order_cogs_purchase_price.sql
-- Record one idempotent purchase-price COGS calculation per order.
CREATE TABLE IF NOT EXISTS order_cogs_expenses (
  id VARCHAR(64) NOT NULL,
  order_id VARCHAR(64) NOT NULL,
  transaction_id VARCHAR(64) NULL,
  amount DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  status VARCHAR(32) NOT NULL DEFAULT 'recorded',
  breakdown LONGTEXT NULL,
  source VARCHAR(32) NOT NULL DEFAULT 'automatic',
  created_by VARCHAR(64) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_order_cogs_expenses_order (order_id),
  UNIQUE KEY uq_order_cogs_expenses_transaction (transaction_id),
  KEY idx_order_cogs_expenses_status (status),
  CONSTRAINT fk_order_cogs_expenses_order FOREIGN KEY (order_id) REFERENCES orders (id) ON DELETE CASCADE,
  CONSTRAINT fk_order_cogs_expenses_transaction FOREIGN KEY (transaction_id) REFERENCES transactions (id) ON DELETE SET NULL,
  CONSTRAINT fk_order_cogs_expenses_created_by FOREIGN KEY (created_by) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Skipped data-mutating statement from 2026-08-08_order_cogs_purchase_price.sql.

CALL sp_add_col('system_defaults', 'calculate_cogs_from_purchase_price', 'TINYINT(1) NOT NULL DEFAULT 0');

-- Migration: 2026-08-08_performance_scaling.sql
CALL sp_create_idx('users', 'idx_users_active_created_id', '`deleted_at`, `is_system`, `created_at`, `id`');
CALL sp_create_idx('users', 'idx_users_active_role_name_id', '`deleted_at`, `is_system`, `role`, `name`, `id`');

CALL sp_create_idx('customers', 'idx_customers_active_created_id', '`deleted_at`, `created_at`, `id`');
CALL sp_create_idx('customers', 'idx_customers_active_creator_created_id', '`deleted_at`, `created_by`, `created_at`, `id`');

CALL sp_create_idx('vendors', 'idx_vendors_active_created_id', '`deleted_at`, `created_at`, `id`');

CALL sp_add_col('products', 'slug', 'VARCHAR(255) NULL');
CALL sp_create_idx('products', 'idx_products_active_created_id', '`deleted_at`, `created_at`, `id`');
CALL sp_create_idx('products', 'idx_products_active_category_created_id', '`deleted_at`, `category`, `created_at`, `id`');
CALL sp_create_idx('products', 'idx_products_active_creator_created_id', '`deleted_at`, `created_by`, `created_at`, `id`');

CALL sp_create_idx('orders', 'idx_orders_active_created_id', '`deleted_at`, `created_at`, `id`');
CALL sp_create_idx('orders', 'idx_orders_active_status_created_id', '`deleted_at`, `status`, `created_at`, `id`');
CALL sp_create_idx('orders', 'idx_orders_active_creator_created_id', '`deleted_at`, `created_by`, `created_at`, `id`');
CALL sp_create_idx('orders', 'idx_orders_active_customer_created_id', '`deleted_at`, `customer_id`, `created_at`, `id`');
CALL sp_create_idx('orders', 'idx_orders_active_source_ad_created_id', '`deleted_at`, `source_ad`, `created_at`, `id`');

CALL sp_create_idx('bills', 'idx_bills_active_created_id', '`deleted_at`, `created_at`, `id`');
CALL sp_create_idx('bills', 'idx_bills_active_status_created_id', '`deleted_at`, `status`, `created_at`, `id`');
CALL sp_create_idx('bills', 'idx_bills_active_creator_created_id', '`deleted_at`, `created_by`, `created_at`, `id`');
CALL sp_create_idx('bills', 'idx_bills_active_vendor_created_id', '`deleted_at`, `vendor_id`, `created_at`, `id`');

CALL sp_create_idx('transactions', 'idx_transactions_active_created_id', '`deleted_at`, `created_at`, `id`');
CALL sp_create_idx('transactions', 'idx_transactions_active_date_id', '`deleted_at`, `date`, `id`');
CALL sp_create_idx('transactions', 'idx_transactions_active_type_created_id', '`deleted_at`, `type`, `created_at`, `id`');
CALL sp_create_idx('transactions', 'idx_transactions_active_approval_created_id', '`deleted_at`, `approval_status`, `created_at`, `id`');
CALL sp_create_idx('transactions', 'idx_transactions_active_creator_created_id', '`deleted_at`, `created_by`, `created_at`, `id`');

CALL sp_create_idx('lead_profiles', 'idx_leads_active_updated_id', '`archived_at`, `updated_at`, `id`');
CALL sp_create_idx('lead_profiles', 'idx_leads_active_status_updated_id', '`archived_at`, `status`, `updated_at`, `id`');
CALL sp_create_idx('lead_profiles', 'idx_leads_active_channel_updated_id', '`archived_at`, `source_channel`, `updated_at`, `id`');

CALL sp_create_idx('notifications', 'idx_notifications_active_updated_id', '`is_active`, `updated_at`, `id`');

CALL sp_create_idx('notification_receipts', 'idx_notification_receipts_user_updated', '`user_id`, `updated_at`, `notification_id`');

CALL sp_create_idx('whatsapp_contacts', 'idx_whatsapp_contacts_last_message_id', '`last_message_at`, `updated_at`, `id`');
CALL sp_create_idx('whatsapp_contacts', 'idx_whatsapp_contacts_unread_last_message_id', '`unread_count`, `last_message_at`, `id`');

CALL sp_create_idx('whatsapp_messages', 'idx_whatsapp_messages_contact_time_id', '`contact_id`, `message_at`, `id`');
CALL sp_create_idx('whatsapp_messages', 'idx_whatsapp_messages_contact_updated_id', '`contact_id`, `updated_at`, `id`');

CALL sp_create_idx('messenger_contacts', 'idx_messenger_contacts_last_message_id', '`last_message_at`, `updated_at`, `id`');
CALL sp_create_idx('messenger_contacts', 'idx_messenger_contacts_unread_last_message_id', '`unread_count`, `last_message_at`, `id`');

CALL sp_create_idx('messenger_messages', 'idx_messenger_messages_contact_time_id', '`contact_id`, `message_at`, `id`');
CALL sp_create_idx('messenger_messages', 'idx_messenger_messages_contact_updated_id', '`contact_id`, `updated_at`, `id`');

CALL sp_create_idx('meta_ads', 'idx_meta_ads_status_updated_id', '`effective_status`, `updated_time`, `id`');
CALL sp_create_idx('meta_ads', 'idx_meta_ads_account_updated_id', '`ad_account_id`, `updated_time`, `id`');
CALL sp_create_idx('meta_ads', 'idx_meta_ads_business_updated_id', '`business_id`, `updated_time`, `id`');
CALL sp_create_idx('meta_ads', 'idx_meta_ads_campaign_updated_id', '`campaign_id`, `updated_time`, `id`');

CALL sp_create_idx('wallet_entries', 'idx_wallet_entries_employee_created_id', '`employee_id`, `created_at`, `id`');
CALL sp_create_idx('wallet_entries', 'idx_wallet_entries_employee_type_order', '`employee_id`, `entry_type`, `source_order_id`, `created_at`, `id`');

CALL sp_create_idx('payroll_payments', 'idx_payroll_payments_type_employee_paid_id', '`compensation_type`, `employee_id`, `paid_at`, `id`');

CALL sp_create_idx('recurring_transactions', 'idx_recurring_active_next_run_id', '`is_active`, `next_run_at`, `id`');

-- Migration: 2026-08-09_awajdigital_local_wallet.sql
CALL sp_add_col('voice_survey_settings', 'balance', 'DECIMAL(14,2) NOT NULL DEFAULT 0.00 AFTER webhook_url');
CALL sp_add_col('voice_survey_settings', 'pulse_seconds', 'INT NOT NULL DEFAULT 60 AFTER balance');
CALL sp_add_col('voice_survey_settings', 'taka_per_pulse', 'DECIMAL(12,4) NOT NULL DEFAULT 0.5500 AFTER pulse_seconds');
CALL sp_add_col('voice_survey_settings', 'recharge_notification_enabled', 'TINYINT(1) NOT NULL DEFAULT 1 AFTER taka_per_pulse');

CALL sp_add_col('orders', 'survey_duration_seconds', 'INT NOT NULL DEFAULT 0 AFTER survey_call_status');
CALL sp_add_col('orders', 'survey_cost', 'DECIMAL(12,2) NOT NULL DEFAULT 0.00 AFTER survey_duration_seconds');

-- Migration: 2026-08-10_shopify_integration.sql
CALL sp_add_col('products', 'sku', 'VARCHAR(191) NULL AFTER slug');

CALL sp_create_unique_idx('products', 'uq_products_sku', 'sku');

CREATE TABLE IF NOT EXISTS shopify_stores (
  id VARCHAR(64) NOT NULL,
  store_name VARCHAR(191) NOT NULL,
  store_url VARCHAR(500) NOT NULL,
  access_token VARCHAR(255) NULL,
  api_secret VARCHAR(255) NULL,
  webhook_secret VARCHAR(255) NULL,
  webhook_base_url VARCHAR(1000) NULL,
  webhook_id VARCHAR(255) NULL,
  company_page_id VARCHAR(64) NULL,
  enabled TINYINT(1) NOT NULL DEFAULT 1,
  last_synced_at DATETIME NULL,
  last_products_synced_at DATETIME NULL,
  last_orders_synced_at DATETIME NULL,
  last_sync_status VARCHAR(32) NULL,
  last_sync_message VARCHAR(1000) NULL,
  products_synced INT NOT NULL DEFAULT 0,
  orders_synced INT NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_shopify_stores_enabled (enabled)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS shopify_order_links (
  id VARCHAR(64) NOT NULL,
  store_id VARCHAR(64) NOT NULL,
  shopify_order_id VARCHAR(255) NOT NULL,
  shopify_order_number VARCHAR(64) NULL,
  dedupe_key VARCHAR(191) NULL,
  order_id VARCHAR(64) NULL,
  status VARCHAR(32) NOT NULL DEFAULT 'imported',
  message VARCHAR(1000) NULL,
  payload_hash VARCHAR(64) NULL,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_shopify_order_links_store_order (store_id, shopify_order_id),
  UNIQUE KEY uq_shopify_order_links_store_dedupe (store_id, dedupe_key),
  KEY idx_shopify_order_links_store_created (store_id, created_at),
  CONSTRAINT fk_shopify_order_links_store FOREIGN KEY (store_id) REFERENCES shopify_stores(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS shopify_product_links (
  id VARCHAR(64) NOT NULL,
  store_id VARCHAR(64) NOT NULL,
  shopify_product_id VARCHAR(255) NOT NULL,
  shopify_variant_id VARCHAR(255) NOT NULL DEFAULT '0',
  sku VARCHAR(191) NULL,
  product_id VARCHAR(64) NOT NULL,
  auto_created TINYINT(1) NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_shopify_product_links_remote (store_id, shopify_product_id, shopify_variant_id),
  KEY idx_shopify_product_links_product (product_id),
  CONSTRAINT fk_shopify_product_links_store FOREIGN KEY (store_id) REFERENCES shopify_stores(id) ON DELETE CASCADE,
  CONSTRAINT fk_shopify_product_links_product FOREIGN KEY (product_id) REFERENCES products(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CALL sp_add_col('shopify_stores', 'api_secret', 'VARCHAR(255) NULL AFTER access_token');

CALL sp_modify_col('shopify_stores', 'webhook_id', 'VARCHAR(255) NULL');

CALL sp_add_col('shopify_stores', 'last_products_synced_at', 'DATETIME NULL AFTER last_synced_at');

CALL sp_add_col('shopify_stores', 'last_orders_synced_at', 'DATETIME NULL AFTER last_products_synced_at');

CALL sp_add_col('shopify_stores', 'products_synced', 'INT NOT NULL DEFAULT 0 AFTER last_sync_message');

CALL sp_modify_col('shopify_order_links', 'shopify_order_id', 'VARCHAR(255) NOT NULL');

CALL sp_add_col('shopify_order_links', 'dedupe_key', 'VARCHAR(191) NULL AFTER shopify_order_number');

CALL sp_create_unique_idx('shopify_order_links', 'uq_shopify_order_links_store_dedupe', 'store_id, dedupe_key');

CALL sp_modify_col('shopify_product_links', 'shopify_product_id', 'VARCHAR(255) NOT NULL');

CALL sp_modify_col('shopify_product_links', 'shopify_variant_id', 'VARCHAR(255) NOT NULL DEFAULT ''0''');

CREATE TABLE IF NOT EXISTS shopify_webhook_subscriptions (
  id VARCHAR(64) NOT NULL,
  store_id VARCHAR(64) NOT NULL,
  topic VARCHAR(64) NOT NULL,
  remote_id VARCHAR(255) NOT NULL,
  uri VARCHAR(1000) NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_shopify_webhook_subscriptions_store_topic (store_id, topic),
  UNIQUE KEY uq_shopify_webhook_subscriptions_remote (store_id, remote_id),
  KEY idx_shopify_webhook_subscriptions_store (store_id),
  CONSTRAINT fk_shopify_webhook_subscriptions_store FOREIGN KEY (store_id) REFERENCES shopify_stores(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS shopify_webhook_events (
  id VARCHAR(64) NOT NULL,
  store_id VARCHAR(64) NOT NULL,
  webhook_id VARCHAR(255) NOT NULL,
  event_id VARCHAR(255) NULL,
  topic VARCHAR(64) NOT NULL,
  resource_id VARCHAR(255) NULL,
  payload_hash VARCHAR(64) NOT NULL,
  payload LONGTEXT NOT NULL,
  status VARCHAR(32) NOT NULL DEFAULT 'processing',
  message VARCHAR(1000) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  processed_at DATETIME NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_shopify_webhook_events_store_webhook (store_id, webhook_id),
  KEY idx_shopify_webhook_events_status_created (status, created_at),
  CONSTRAINT fk_shopify_webhook_events_store FOREIGN KEY (store_id) REFERENCES shopify_stores(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Migration: 2026-08-11_withdrawal_category.sql
-- Skipped data-mutating statement from 2026-08-11_withdrawal_category.sql.

-- Migration: 2026-08-12_seed_batch_event_types.sql
-- Skipped data-mutating statement from 2026-08-12_seed_batch_event_types.sql.

-- Migration: 2026-08-15_order_status_timestamp_columns.sql
CALL sp_add_col('orders', 'processed_at', 'DATETIME NULL');
CALL sp_add_col('orders', 'courier_assigned_at', 'DATETIME NULL');
CALL sp_add_col('orders', 'picked_at', 'DATETIME NULL');
CALL sp_add_col('orders', 'completed_at', 'DATETIME NULL');
CALL sp_add_col('orders', 'returned_at', 'DATETIME NULL');
CALL sp_add_col('orders', 'cancelled_at', 'DATETIME NULL');
CALL sp_add_col('orders', 'partial_delivered_at', 'DATETIME NULL');
CALL sp_add_col('orders', 'exchange_processing_at', 'DATETIME NULL');
CALL sp_add_col('orders', 'exchange_picked_at', 'DATETIME NULL');
CALL sp_add_col('orders', 'exchange_delivered_at', 'DATETIME NULL');
CALL sp_add_col('orders', 'exchange_returned_at', 'DATETIME NULL');
CALL sp_add_col('orders', 'exchange_cancelled_at', 'DATETIME NULL');

CALL sp_create_idx('orders', 'idx_orders_processed_at', '`processed_at`');
CALL sp_create_idx('orders', 'idx_orders_courier_assigned_at', '`courier_assigned_at`');
CALL sp_create_idx('orders', 'idx_orders_picked_at', '`picked_at`');
CALL sp_create_idx('orders', 'idx_orders_completed_at', '`completed_at`');
CALL sp_create_idx('orders', 'idx_orders_returned_at', '`returned_at`');
CALL sp_create_idx('orders', 'idx_orders_cancelled_at', '`cancelled_at`');
CALL sp_create_idx('orders', 'idx_orders_partial_delivered_at', '`partial_delivered_at`');
CALL sp_create_idx('orders', 'idx_orders_exchange_processing_at', '`exchange_processing_at`');
CALL sp_create_idx('orders', 'idx_orders_exchange_picked_at', '`exchange_picked_at`');
CALL sp_create_idx('orders', 'idx_orders_exchange_delivered_at', '`exchange_delivered_at`');
CALL sp_create_idx('orders', 'idx_orders_exchange_returned_at', '`exchange_returned_at`');
CALL sp_create_idx('orders', 'idx_orders_exchange_cancelled_at', '`exchange_cancelled_at`');

CALL sp_add_col('orders', 'payment_received_at', 'DATETIME NULL');
CALL sp_add_col('orders', 'refund_issued_at', 'DATETIME NULL');

CALL sp_create_idx('orders', 'idx_orders_payment_received_at', '`payment_received_at`');
CALL sp_create_idx('orders', 'idx_orders_refund_issued_at', '`refund_issued_at`');

-- Skipped data-mutating statement from 2026-08-15_order_status_timestamp_columns.sql.

-- Skipped data-mutating statement from 2026-08-15_order_status_timestamp_columns.sql.

-- Skipped data-mutating statement from 2026-08-15_order_status_timestamp_columns.sql.

-- Migration: 2026-08-16_bill_status_timestamp_columns.sql
CALL sp_add_col('bills', 'processed_at', 'DATETIME NULL');
CALL sp_add_col('bills', 'received_at', 'DATETIME NULL');
CALL sp_add_col('bills', 'paid_at', 'DATETIME NULL');
CALL sp_add_col('bills', 'returned_at', 'DATETIME NULL');
CALL sp_add_col('bills', 'cancelled_at', 'DATETIME NULL');

CALL sp_create_idx('bills', 'idx_bills_processed_at', '`processed_at`');
CALL sp_create_idx('bills', 'idx_bills_received_at', '`received_at`');
CALL sp_create_idx('bills', 'idx_bills_paid_at', '`paid_at`');
CALL sp_create_idx('bills', 'idx_bills_returned_at', '`returned_at`');
CALL sp_create_idx('bills', 'idx_bills_cancelled_at', '`cancelled_at`');

CALL sp_add_col('bills', 'payment_received_at', 'DATETIME NULL');
CALL sp_add_col('bills', 'refund_issued_at', 'DATETIME NULL');

CALL sp_create_idx('bills', 'idx_bills_payment_received_at', '`payment_received_at`');
CALL sp_create_idx('bills', 'idx_bills_refund_issued_at', '`refund_issued_at`');

-- Skipped data-mutating statement from 2026-08-16_bill_status_timestamp_columns.sql.

-- Skipped data-mutating statement from 2026-08-16_bill_status_timestamp_columns.sql.

-- Skipped data-mutating statement from 2026-08-16_bill_status_timestamp_columns.sql.

-- Migration: 2026-08-16_carrybee_webhook_variable_headers.sql
CALL sp_add_col('courier_settings', 'carrybee_webhook_header', 'VARCHAR(128) NULL');
CALL sp_add_col('courier_settings', 'carrybee_webhook_integration_header', 'VARCHAR(128) NULL');
CALL sp_add_col('courier_settings', 'carrybee_webhook_integration_value', 'VARCHAR(500) NULL');

-- Migration: 2026-08-17_dashboard_order_kpi_time_basis.sql
CALL sp_add_col('dashboard_configurations', 'order_kpi_time_basis', 'VARCHAR(20) NOT NULL DEFAULT ''created_at'' AFTER widgets');

-- Migration: 2026-08-17_pathao_merchant_webhook_secret.sql
CALL sp_add_col('courier_settings', 'pathao_merchant_webhook_secret', 'VARCHAR(500) NULL');

-- Migration: 2026-08-17_status_timestamp_history_backfills.sql
-- Status-timestamp history backfills for Orders and Bills.
--
-- The 2026-08-15 / 2026-08-16 column migrations only backfilled the new *_at
-- columns from the order_status_undo_events journal. Orders and bills created
-- before that journal, or whose events were deleted, kept NULL timestamps, so
-- every status-action filter on the Orders/Bills pages and the dashboard status
-- KPI cards returned zero. This migration reconstructs every timestamp.
--
-- Stage 1 (event journal): fills columns from the recorded status undo events
-- (earliest event wins). Stage 2 (history text): fills whatever the journal
-- missed from the legacy human-readable history JSON (four time dialects,
-- Asia/Dhaka wall-clock minus 6h -> UTC).
--
-- Each statement is @keep-data-backfill because it is a routine derived-data
-- rebuild that deployments need via schema-only.sql: it only fills NULL columns
-- and never overwrites, so re-running is always safe. The updateOrder write
-- path keeps columns current after this migration has populated them.
-- Reference copy for manual use: docs/status_timestamp_backfills.sql.

-- @keep-data-backfill stage 1. event-journal backfill (orders only)
UPDATE orders o
SET
  o.processed_at = IFNULL(o.processed_at, (
    SELECT MIN(e.created_at) FROM order_status_undo_events e
    WHERE e.order_id = o.id AND e.to_status = 'Processing' AND e.undone_at IS NULL
  )),
  o.courier_assigned_at = IFNULL(o.courier_assigned_at, (
    SELECT MIN(e.created_at) FROM order_status_undo_events e
    WHERE e.order_id = o.id AND e.to_status = 'Courier assigned' AND e.undone_at IS NULL
  )),
  o.picked_at = IFNULL(o.picked_at, (
    SELECT MIN(e.created_at) FROM order_status_undo_events e
    WHERE e.order_id = o.id AND e.to_status = 'Picked' AND e.undone_at IS NULL
  )),
  o.completed_at = IFNULL(o.completed_at, (
    SELECT MIN(e.created_at) FROM order_status_undo_events e
    WHERE e.order_id = o.id AND e.to_status = 'Completed' AND e.undone_at IS NULL
  )),
  o.returned_at = IFNULL(o.returned_at, (
    SELECT MIN(e.created_at) FROM order_status_undo_events e
    WHERE e.order_id = o.id AND e.to_status = 'Returned' AND e.undone_at IS NULL
  )),
  o.cancelled_at = IFNULL(o.cancelled_at, (
    SELECT MIN(e.created_at) FROM order_status_undo_events e
    WHERE e.order_id = o.id AND e.to_status = 'Cancelled' AND e.undone_at IS NULL
  )),
  o.partial_delivered_at = IFNULL(o.partial_delivered_at, (
    SELECT MIN(e.created_at) FROM order_status_undo_events e
    WHERE e.order_id = o.id AND e.to_status = 'partially_delivered' AND e.undone_at IS NULL
  )),
  o.exchange_processing_at = IFNULL(o.exchange_processing_at, (
    SELECT MIN(e.created_at) FROM order_status_undo_events e
    WHERE e.order_id = o.id AND e.to_status = 'Exchange processing' AND e.undone_at IS NULL
  )),
  o.exchange_picked_at = IFNULL(o.exchange_picked_at, (
    SELECT MIN(e.created_at) FROM order_status_undo_events e
    WHERE e.order_id = o.id AND e.to_status = 'Exchange picked' AND e.undone_at IS NULL
  )),
  o.exchange_delivered_at = IFNULL(o.exchange_delivered_at, (
    SELECT MIN(e.created_at) FROM order_status_undo_events e
    WHERE e.order_id = o.id AND e.to_status = 'Exchange delivered' AND e.undone_at IS NULL
  )),
  o.exchange_returned_at = IFNULL(o.exchange_returned_at, (
    SELECT MIN(e.created_at) FROM order_status_undo_events e
    WHERE e.order_id = o.id AND e.to_status = 'Exchange returned' AND e.undone_at IS NULL
  )),
  o.exchange_cancelled_at = IFNULL(o.exchange_cancelled_at, (
    SELECT MIN(e.created_at) FROM order_status_undo_events e
    WHERE e.order_id = o.id AND e.to_status = 'Exchange cancelled' AND e.undone_at IS NULL
  ))
WHERE o.id IN (
  SELECT DISTINCT order_id FROM order_status_undo_events
  WHERE undone_at IS NULL
    AND to_status IN ('Processing', 'Courier assigned', 'Picked', 'Completed', 'Returned', 'Cancelled', 'partially_delivered', 'Exchange processing', 'Exchange picked', 'Exchange delivered', 'Exchange returned', 'Exchange cancelled')
);

-- @keep-data-backfill Stage 2. history-text backfills (orders and bills)
-- Timestamp dialects found in history text:
--   1) Human DD MMM  "on 12 Aug 2026, at 05:25 PM"  -> Asia/Dhaka wall-clock -> UTC (minus 6h)
--   2) Human MMM DD  "on Aug 12, 2026, at 05:25 PM" -> Asia/Dhaka wall-clock -> UTC (minus 6h)
--   3) Webhook       "on 2026-08-12 19:31:50"       -> Asia/Dhaka webhook    -> UTC (minus 6h)
--   4) ISO           "on 2026-08-12T19:31:50+00:00" -> Asia/Dhaka webhook    -> UTC (minus 6h)
-- Earliest entry = first regex match (history lines append chronologically).

-- @keep-data-backfill 1. processed_at <- history.processing
UPDATE orders
SET processed_at = COALESCE(
    SUBTIME(STR_TO_DATE(CONCAT(
        NULLIF(REGEXP_SUBSTR(JSON_UNQUOTE(JSON_EXTRACT(history, '$.processing')), '[0-9]{1,2} [A-Za-z]{3,9} [0-9]{4}'), ''), ' ',
        UPPER(REPLACE(REGEXP_SUBSTR(JSON_UNQUOTE(JSON_EXTRACT(history, '$.processing')), '[0-9]{1,2}:[0-9]{2} ?[AP]\.?M\.?'), '.', ''))
    ), '%e %b %Y %h:%i %p'), '06:00:00'),
    SUBTIME(STR_TO_DATE(CONCAT(
        NULLIF(REPLACE(REGEXP_SUBSTR(JSON_UNQUOTE(JSON_EXTRACT(history, '$.processing')), '[A-Za-z]{3,9} [0-9]{1,2},? [0-9]{4}'), ',', ''), ''), ' ',
        UPPER(REPLACE(REGEXP_SUBSTR(JSON_UNQUOTE(JSON_EXTRACT(history, '$.processing')), '[0-9]{1,2}:[0-9]{2} ?[AP]\.?M\.?'), '.', ''))
    ), '%b %e %Y %h:%i %p'), '06:00:00'),
    SUBTIME(STR_TO_DATE(NULLIF(REGEXP_SUBSTR(JSON_UNQUOTE(JSON_EXTRACT(history, '$.processing')), '[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}(:[0-9]{2})?'), ''), '%Y-%m-%d %H:%i:%s'), '06:00:00'),
    SUBTIME(STR_TO_DATE(NULLIF(REPLACE(REGEXP_SUBSTR(JSON_UNQUOTE(JSON_EXTRACT(history, '$.processing')), '[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}(:[0-9]{2})?'), 'T', ' '), ''), '%Y-%m-%d %H:%i:%s'), '06:00:00')
)
WHERE JSON_VALID(history) = 1 AND JSON_UNQUOTE(JSON_EXTRACT(history, '$.processing')) IS NOT NULL AND processed_at IS NULL;

-- @keep-data-backfill 2. courier_assigned_at <- history.courier
UPDATE orders
SET courier_assigned_at = COALESCE(
    SUBTIME(STR_TO_DATE(CONCAT(
        NULLIF(REGEXP_SUBSTR(JSON_UNQUOTE(JSON_EXTRACT(history, '$.courier')), '[0-9]{1,2} [A-Za-z]{3,9} [0-9]{4}'), ''), ' ',
        UPPER(REPLACE(REGEXP_SUBSTR(JSON_UNQUOTE(JSON_EXTRACT(history, '$.courier')), '[0-9]{1,2}:[0-9]{2} ?[AP]\.?M\.?'), '.', ''))
    ), '%e %b %Y %h:%i %p'), '06:00:00'),
    SUBTIME(STR_TO_DATE(CONCAT(
        NULLIF(REPLACE(REGEXP_SUBSTR(JSON_UNQUOTE(JSON_EXTRACT(history, '$.courier')), '[A-Za-z]{3,9} [0-9]{1,2},? [0-9]{4}'), ',', ''), ''), ' ',
        UPPER(REPLACE(REGEXP_SUBSTR(JSON_UNQUOTE(JSON_EXTRACT(history, '$.courier')), '[0-9]{1,2}:[0-9]{2} ?[AP]\.?M\.?'), '.', ''))
    ), '%b %e %Y %h:%i %p'), '06:00:00'),
    SUBTIME(STR_TO_DATE(NULLIF(REGEXP_SUBSTR(JSON_UNQUOTE(JSON_EXTRACT(history, '$.courier')), '[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}(:[0-9]{2})?'), ''), '%Y-%m-%d %H:%i:%s'), '06:00:00'),
    SUBTIME(STR_TO_DATE(NULLIF(REPLACE(REGEXP_SUBSTR(JSON_UNQUOTE(JSON_EXTRACT(history, '$.courier')), '[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}(:[0-9]{2})?'), 'T', ' '), ''), '%Y-%m-%d %H:%i:%s'), '06:00:00')
)
WHERE JSON_VALID(history) = 1 AND JSON_UNQUOTE(JSON_EXTRACT(history, '$.courier')) IS NOT NULL AND courier_assigned_at IS NULL;

-- @keep-data-backfill 3. picked_at <- history.picked
UPDATE orders
SET picked_at = COALESCE(
    SUBTIME(STR_TO_DATE(CONCAT(
        NULLIF(REGEXP_SUBSTR(JSON_UNQUOTE(JSON_EXTRACT(history, '$.picked')), '[0-9]{1,2} [A-Za-z]{3,9} [0-9]{4}'), ''), ' ',
        UPPER(REPLACE(REGEXP_SUBSTR(JSON_UNQUOTE(JSON_EXTRACT(history, '$.picked')), '[0-9]{1,2}:[0-9]{2} ?[AP]\.?M\.?'), '.', ''))
    ), '%e %b %Y %h:%i %p'), '06:00:00'),
    SUBTIME(STR_TO_DATE(CONCAT(
        NULLIF(REPLACE(REGEXP_SUBSTR(JSON_UNQUOTE(JSON_EXTRACT(history, '$.picked')), '[A-Za-z]{3,9} [0-9]{1,2},? [0-9]{4}'), ',', ''), ''), ' ',
        UPPER(REPLACE(REGEXP_SUBSTR(JSON_UNQUOTE(JSON_EXTRACT(history, '$.picked')), '[0-9]{1,2}:[0-9]{2} ?[AP]\.?M\.?'), '.', ''))
    ), '%b %e %Y %h:%i %p'), '06:00:00'),
    SUBTIME(STR_TO_DATE(NULLIF(REGEXP_SUBSTR(JSON_UNQUOTE(JSON_EXTRACT(history, '$.picked')), '[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}(:[0-9]{2})?'), ''), '%Y-%m-%d %H:%i:%s'), '06:00:00'),
    SUBTIME(STR_TO_DATE(NULLIF(REPLACE(REGEXP_SUBSTR(JSON_UNQUOTE(JSON_EXTRACT(history, '$.picked')), '[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}(:[0-9]{2})?'), 'T', ' '), ''), '%Y-%m-%d %H:%i:%s'), '06:00:00')
)
WHERE JSON_VALID(history) = 1 AND JSON_UNQUOTE(JSON_EXTRACT(history, '$.picked')) IS NOT NULL AND picked_at IS NULL;

-- @keep-data-backfill 4. completed_at <- history.completed
UPDATE orders
SET completed_at = COALESCE(
    SUBTIME(STR_TO_DATE(CONCAT(
        NULLIF(REGEXP_SUBSTR(JSON_UNQUOTE(JSON_EXTRACT(history, '$.completed')), '[0-9]{1,2} [A-Za-z]{3,9} [0-9]{4}'), ''), ' ',
        UPPER(REPLACE(REGEXP_SUBSTR(JSON_UNQUOTE(JSON_EXTRACT(history, '$.completed')), '[0-9]{1,2}:[0-9]{2} ?[AP]\.?M\.?'), '.', ''))
    ), '%e %b %Y %h:%i %p'), '06:00:00'),
    SUBTIME(STR_TO_DATE(CONCAT(
        NULLIF(REPLACE(REGEXP_SUBSTR(JSON_UNQUOTE(JSON_EXTRACT(history, '$.completed')), '[A-Za-z]{3,9} [0-9]{1,2},? [0-9]{4}'), ',', ''), ''), ' ',
        UPPER(REPLACE(REGEXP_SUBSTR(JSON_UNQUOTE(JSON_EXTRACT(history, '$.completed')), '[0-9]{1,2}:[0-9]{2} ?[AP]\.?M\.?'), '.', ''))
    ), '%b %e %Y %h:%i %p'), '06:00:00'),
    SUBTIME(STR_TO_DATE(NULLIF(REGEXP_SUBSTR(JSON_UNQUOTE(JSON_EXTRACT(history, '$.completed')), '[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}(:[0-9]{2})?'), ''), '%Y-%m-%d %H:%i:%s'), '06:00:00'),
    SUBTIME(STR_TO_DATE(NULLIF(REPLACE(REGEXP_SUBSTR(JSON_UNQUOTE(JSON_EXTRACT(history, '$.completed')), '[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}(:[0-9]{2})?'), 'T', ' '), ''), '%Y-%m-%d %H:%i:%s'), '06:00:00')
)
WHERE JSON_VALID(history) = 1 AND JSON_UNQUOTE(JSON_EXTRACT(history, '$.completed')) IS NOT NULL AND completed_at IS NULL;

-- @keep-data-backfill 5. returned_at <- history.returned
UPDATE orders
SET returned_at = COALESCE(
    SUBTIME(STR_TO_DATE(CONCAT(
        NULLIF(REGEXP_SUBSTR(JSON_UNQUOTE(JSON_EXTRACT(history, '$.returned')), '[0-9]{1,2} [A-Za-z]{3,9} [0-9]{4}'), ''), ' ',
        UPPER(REPLACE(REGEXP_SUBSTR(JSON_UNQUOTE(JSON_EXTRACT(history, '$.returned')), '[0-9]{1,2}:[0-9]{2} ?[AP]\.?M\.?'), '.', ''))
    ), '%e %b %Y %h:%i %p'), '06:00:00'),
    SUBTIME(STR_TO_DATE(CONCAT(
        NULLIF(REPLACE(REGEXP_SUBSTR(JSON_UNQUOTE(JSON_EXTRACT(history, '$.returned')), '[A-Za-z]{3,9} [0-9]{1,2},? [0-9]{4}'), ',', ''), ''), ' ',
        UPPER(REPLACE(REGEXP_SUBSTR(JSON_UNQUOTE(JSON_EXTRACT(history, '$.returned')), '[0-9]{1,2}:[0-9]{2} ?[AP]\.?M\.?'), '.', ''))
    ), '%b %e %Y %h:%i %p'), '06:00:00'),
    SUBTIME(STR_TO_DATE(NULLIF(REGEXP_SUBSTR(JSON_UNQUOTE(JSON_EXTRACT(history, '$.returned')), '[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}(:[0-9]{2})?'), ''), '%Y-%m-%d %H:%i:%s'), '06:00:00'),
    SUBTIME(STR_TO_DATE(NULLIF(REPLACE(REGEXP_SUBSTR(JSON_UNQUOTE(JSON_EXTRACT(history, '$.returned')), '[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}(:[0-9]{2})?'), 'T', ' '), ''), '%Y-%m-%d %H:%i:%s'), '06:00:00')
)
WHERE JSON_VALID(history) = 1 AND JSON_UNQUOTE(JSON_EXTRACT(history, '$.returned')) IS NOT NULL AND returned_at IS NULL;

-- @keep-data-backfill 6. cancelled_at <- history.cancelled
UPDATE orders
SET cancelled_at = COALESCE(
    SUBTIME(STR_TO_DATE(CONCAT(
        NULLIF(REGEXP_SUBSTR(JSON_UNQUOTE(JSON_EXTRACT(history, '$.cancelled')), '[0-9]{1,2} [A-Za-z]{3,9} [0-9]{4}'), ''), ' ',
        UPPER(REPLACE(REGEXP_SUBSTR(JSON_UNQUOTE(JSON_EXTRACT(history, '$.cancelled')), '[0-9]{1,2}:[0-9]{2} ?[AP]\.?M\.?'), '.', ''))
    ), '%e %b %Y %h:%i %p'), '06:00:00'),
    SUBTIME(STR_TO_DATE(CONCAT(
        NULLIF(REPLACE(REGEXP_SUBSTR(JSON_UNQUOTE(JSON_EXTRACT(history, '$.cancelled')), '[A-Za-z]{3,9} [0-9]{1,2},? [0-9]{4}'), ',', ''), ''), ' ',
        UPPER(REPLACE(REGEXP_SUBSTR(JSON_UNQUOTE(JSON_EXTRACT(history, '$.cancelled')), '[0-9]{1,2}:[0-9]{2} ?[AP]\.?M\.?'), '.', ''))
    ), '%b %e %Y %h:%i %p'), '06:00:00'),
    SUBTIME(STR_TO_DATE(NULLIF(REGEXP_SUBSTR(JSON_UNQUOTE(JSON_EXTRACT(history, '$.cancelled')), '[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}(:[0-9]{2})?'), ''), '%Y-%m-%d %H:%i:%s'), '06:00:00'),
    SUBTIME(STR_TO_DATE(NULLIF(REPLACE(REGEXP_SUBSTR(JSON_UNQUOTE(JSON_EXTRACT(history, '$.cancelled')), '[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}(:[0-9]{2})?'), 'T', ' '), ''), '%Y-%m-%d %H:%i:%s'), '06:00:00')
)
WHERE JSON_VALID(history) = 1 AND JSON_UNQUOTE(JSON_EXTRACT(history, '$.cancelled')) IS NOT NULL AND cancelled_at IS NULL;

-- @keep-data-backfill 7. partial_delivered_at <- history.partiallyDelivered
UPDATE orders
SET partial_delivered_at = COALESCE(
    SUBTIME(STR_TO_DATE(CONCAT(
        NULLIF(REGEXP_SUBSTR(JSON_UNQUOTE(JSON_EXTRACT(history, '$.partiallyDelivered')), '[0-9]{1,2} [A-Za-z]{3,9} [0-9]{4}'), ''), ' ',
        UPPER(REPLACE(REGEXP_SUBSTR(JSON_UNQUOTE(JSON_EXTRACT(history, '$.partiallyDelivered')), '[0-9]{1,2}:[0-9]{2} ?[AP]\.?M\.?'), '.', ''))
    ), '%e %b %Y %h:%i %p'), '06:00:00'),
    SUBTIME(STR_TO_DATE(CONCAT(
        NULLIF(REPLACE(REGEXP_SUBSTR(JSON_UNQUOTE(JSON_EXTRACT(history, '$.partiallyDelivered')), '[A-Za-z]{3,9} [0-9]{1,2},? [0-9]{4}'), ',', ''), ''), ' ',
        UPPER(REPLACE(REGEXP_SUBSTR(JSON_UNQUOTE(JSON_EXTRACT(history, '$.partiallyDelivered')), '[0-9]{1,2}:[0-9]{2} ?[AP]\.?M\.?'), '.', ''))
    ), '%b %e %Y %h:%i %p'), '06:00:00'),
    SUBTIME(STR_TO_DATE(NULLIF(REGEXP_SUBSTR(JSON_UNQUOTE(JSON_EXTRACT(history, '$.partiallyDelivered')), '[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}(:[0-9]{2})?'), ''), '%Y-%m-%d %H:%i:%s'), '06:00:00'),
    SUBTIME(STR_TO_DATE(NULLIF(REPLACE(REGEXP_SUBSTR(JSON_UNQUOTE(JSON_EXTRACT(history, '$.partiallyDelivered')), '[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}(:[0-9]{2})?'), 'T', ' '), ''), '%Y-%m-%d %H:%i:%s'), '06:00:00')
)
WHERE JSON_VALID(history) = 1 AND JSON_UNQUOTE(JSON_EXTRACT(history, '$.partiallyDelivered')) IS NOT NULL AND partial_delivered_at IS NULL;

-- @keep-data-backfill 8. exchange_processing_at <- history.exchangeProcessing
UPDATE orders
SET exchange_processing_at = COALESCE(
    SUBTIME(STR_TO_DATE(CONCAT(
        NULLIF(REGEXP_SUBSTR(JSON_UNQUOTE(JSON_EXTRACT(history, '$.exchangeProcessing')), '[0-9]{1,2} [A-Za-z]{3,9} [0-9]{4}'), ''), ' ',
        UPPER(REPLACE(REGEXP_SUBSTR(JSON_UNQUOTE(JSON_EXTRACT(history, '$.exchangeProcessing')), '[0-9]{1,2}:[0-9]{2} ?[AP]\.?M\.?'), '.', ''))
    ), '%e %b %Y %h:%i %p'), '06:00:00'),
    SUBTIME(STR_TO_DATE(CONCAT(
        NULLIF(REPLACE(REGEXP_SUBSTR(JSON_UNQUOTE(JSON_EXTRACT(history, '$.exchangeProcessing')), '[A-Za-z]{3,9} [0-9]{1,2},? [0-9]{4}'), ',', ''), ''), ' ',
        UPPER(REPLACE(REGEXP_SUBSTR(JSON_UNQUOTE(JSON_EXTRACT(history, '$.exchangeProcessing')), '[0-9]{1,2}:[0-9]{2} ?[AP]\.?M\.?'), '.', ''))
    ), '%b %e %Y %h:%i %p'), '06:00:00'),
    SUBTIME(STR_TO_DATE(NULLIF(REGEXP_SUBSTR(JSON_UNQUOTE(JSON_EXTRACT(history, '$.exchangeProcessing')), '[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}(:[0-9]{2})?'), ''), '%Y-%m-%d %H:%i:%s'), '06:00:00'),
    SUBTIME(STR_TO_DATE(NULLIF(REPLACE(REGEXP_SUBSTR(JSON_UNQUOTE(JSON_EXTRACT(history, '$.exchangeProcessing')), '[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}(:[0-9]{2})?'), 'T', ' '), ''), '%Y-%m-%d %H:%i:%s'), '06:00:00')
)
WHERE JSON_VALID(history) = 1 AND JSON_UNQUOTE(JSON_EXTRACT(history, '$.exchangeProcessing')) IS NOT NULL AND exchange_processing_at IS NULL;

-- @keep-data-backfill 9. exchange_picked_at <- history.exchangePicked
UPDATE orders
SET exchange_picked_at = COALESCE(
    SUBTIME(STR_TO_DATE(CONCAT(
        NULLIF(REGEXP_SUBSTR(JSON_UNQUOTE(JSON_EXTRACT(history, '$.exchangePicked')), '[0-9]{1,2} [A-Za-z]{3,9} [0-9]{4}'), ''), ' ',
        UPPER(REPLACE(REGEXP_SUBSTR(JSON_UNQUOTE(JSON_EXTRACT(history, '$.exchangePicked')), '[0-9]{1,2}:[0-9]{2} ?[AP]\.?M\.?'), '.', ''))
    ), '%e %b %Y %h:%i %p'), '06:00:00'),
    SUBTIME(STR_TO_DATE(CONCAT(
        NULLIF(REPLACE(REGEXP_SUBSTR(JSON_UNQUOTE(JSON_EXTRACT(history, '$.exchangePicked')), '[A-Za-z]{3,9} [0-9]{1,2},? [0-9]{4}'), ',', ''), ''), ' ',
        UPPER(REPLACE(REGEXP_SUBSTR(JSON_UNQUOTE(JSON_EXTRACT(history, '$.exchangePicked')), '[0-9]{1,2}:[0-9]{2} ?[AP]\.?M\.?'), '.', ''))
    ), '%b %e %Y %h:%i %p'), '06:00:00'),
    SUBTIME(STR_TO_DATE(NULLIF(REGEXP_SUBSTR(JSON_UNQUOTE(JSON_EXTRACT(history, '$.exchangePicked')), '[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}(:[0-9]{2})?'), ''), '%Y-%m-%d %H:%i:%s'), '06:00:00'),
    SUBTIME(STR_TO_DATE(NULLIF(REPLACE(REGEXP_SUBSTR(JSON_UNQUOTE(JSON_EXTRACT(history, '$.exchangePicked')), '[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}(:[0-9]{2})?'), 'T', ' '), ''), '%Y-%m-%d %H:%i:%s'), '06:00:00')
)
WHERE JSON_VALID(history) = 1 AND JSON_UNQUOTE(JSON_EXTRACT(history, '$.exchangePicked')) IS NOT NULL AND exchange_picked_at IS NULL;

-- @keep-data-backfill 10. exchange_delivered_at <- history.exchangeDelivered
UPDATE orders
SET exchange_delivered_at = COALESCE(
    SUBTIME(STR_TO_DATE(CONCAT(
        NULLIF(REGEXP_SUBSTR(JSON_UNQUOTE(JSON_EXTRACT(history, '$.exchangeDelivered')), '[0-9]{1,2} [A-Za-z]{3,9} [0-9]{4}'), ''), ' ',
        UPPER(REPLACE(REGEXP_SUBSTR(JSON_UNQUOTE(JSON_EXTRACT(history, '$.exchangeDelivered')), '[0-9]{1,2}:[0-9]{2} ?[AP]\.?M\.?'), '.', ''))
    ), '%e %b %Y %h:%i %p'), '06:00:00'),
    SUBTIME(STR_TO_DATE(CONCAT(
        NULLIF(REPLACE(REGEXP_SUBSTR(JSON_UNQUOTE(JSON_EXTRACT(history, '$.exchangeDelivered')), '[A-Za-z]{3,9} [0-9]{1,2},? [0-9]{4}'), ',', ''), ''), ' ',
        UPPER(REPLACE(REGEXP_SUBSTR(JSON_UNQUOTE(JSON_EXTRACT(history, '$.exchangeDelivered')), '[0-9]{1,2}:[0-9]{2} ?[AP]\.?M\.?'), '.', ''))
    ), '%b %e %Y %h:%i %p'), '06:00:00'),
    SUBTIME(STR_TO_DATE(NULLIF(REGEXP_SUBSTR(JSON_UNQUOTE(JSON_EXTRACT(history, '$.exchangeDelivered')), '[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}(:[0-9]{2})?'), ''), '%Y-%m-%d %H:%i:%s'), '06:00:00'),
    SUBTIME(STR_TO_DATE(NULLIF(REPLACE(REGEXP_SUBSTR(JSON_UNQUOTE(JSON_EXTRACT(history, '$.exchangeDelivered')), '[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}(:[0-9]{2})?'), 'T', ' '), ''), '%Y-%m-%d %H:%i:%s'), '06:00:00')
)
WHERE JSON_VALID(history) = 1 AND JSON_UNQUOTE(JSON_EXTRACT(history, '$.exchangeDelivered')) IS NOT NULL AND exchange_delivered_at IS NULL;

-- @keep-data-backfill 11. exchange_returned_at <- history.exchangeReturned
UPDATE orders
SET exchange_returned_at = COALESCE(
    SUBTIME(STR_TO_DATE(CONCAT(
        NULLIF(REGEXP_SUBSTR(JSON_UNQUOTE(JSON_EXTRACT(history, '$.exchangeReturned')), '[0-9]{1,2} [A-Za-z]{3,9} [0-9]{4}'), ''), ' ',
        UPPER(REPLACE(REGEXP_SUBSTR(JSON_UNQUOTE(JSON_EXTRACT(history, '$.exchangeReturned')), '[0-9]{1,2}:[0-9]{2} ?[AP]\.?M\.?'), '.', ''))
    ), '%e %b %Y %h:%i %p'), '06:00:00'),
    SUBTIME(STR_TO_DATE(CONCAT(
        NULLIF(REPLACE(REGEXP_SUBSTR(JSON_UNQUOTE(JSON_EXTRACT(history, '$.exchangeReturned')), '[A-Za-z]{3,9} [0-9]{1,2},? [0-9]{4}'), ',', ''), ''), ' ',
        UPPER(REPLACE(REGEXP_SUBSTR(JSON_UNQUOTE(JSON_EXTRACT(history, '$.exchangeReturned')), '[0-9]{1,2}:[0-9]{2} ?[AP]\.?M\.?'), '.', ''))
    ), '%b %e %Y %h:%i %p'), '06:00:00'),
    SUBTIME(STR_TO_DATE(NULLIF(REGEXP_SUBSTR(JSON_UNQUOTE(JSON_EXTRACT(history, '$.exchangeReturned')), '[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}(:[0-9]{2})?'), ''), '%Y-%m-%d %H:%i:%s'), '06:00:00'),
    SUBTIME(STR_TO_DATE(NULLIF(REPLACE(REGEXP_SUBSTR(JSON_UNQUOTE(JSON_EXTRACT(history, '$.exchangeReturned')), '[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}(:[0-9]{2})?'), 'T', ' '), ''), '%Y-%m-%d %H:%i:%s'), '06:00:00')
)
WHERE JSON_VALID(history) = 1 AND JSON_UNQUOTE(JSON_EXTRACT(history, '$.exchangeReturned')) IS NOT NULL AND exchange_returned_at IS NULL;

-- @keep-data-backfill 12. exchange_cancelled_at <- history.exchangeCancelled
UPDATE orders
SET exchange_cancelled_at = COALESCE(
    SUBTIME(STR_TO_DATE(CONCAT(
        NULLIF(REGEXP_SUBSTR(JSON_UNQUOTE(JSON_EXTRACT(history, '$.exchangeCancelled')), '[0-9]{1,2} [A-Za-z]{3,9} [0-9]{4}'), ''), ' ',
        UPPER(REPLACE(REGEXP_SUBSTR(JSON_UNQUOTE(JSON_EXTRACT(history, '$.exchangeCancelled')), '[0-9]{1,2}:[0-9]{2} ?[AP]\.?M\.?'), '.', ''))
    ), '%e %b %Y %h:%i %p'), '06:00:00'),
    SUBTIME(STR_TO_DATE(CONCAT(
        NULLIF(REPLACE(REGEXP_SUBSTR(JSON_UNQUOTE(JSON_EXTRACT(history, '$.exchangeCancelled')), '[A-Za-z]{3,9} [0-9]{1,2},? [0-9]{4}'), ',', ''), ''), ' ',
        UPPER(REPLACE(REGEXP_SUBSTR(JSON_UNQUOTE(JSON_EXTRACT(history, '$.exchangeCancelled')), '[0-9]{1,2}:[0-9]{2} ?[AP]\.?M\.?'), '.', ''))
    ), '%b %e %Y %h:%i %p'), '06:00:00'),
    SUBTIME(STR_TO_DATE(NULLIF(REGEXP_SUBSTR(JSON_UNQUOTE(JSON_EXTRACT(history, '$.exchangeCancelled')), '[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}(:[0-9]{2})?'), ''), '%Y-%m-%d %H:%i:%s'), '06:00:00'),
    SUBTIME(STR_TO_DATE(NULLIF(REPLACE(REGEXP_SUBSTR(JSON_UNQUOTE(JSON_EXTRACT(history, '$.exchangeCancelled')), '[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}(:[0-9]{2})?'), 'T', ' '), ''), '%Y-%m-%d %H:%i:%s'), '06:00:00')
)
WHERE JSON_VALID(history) = 1 AND JSON_UNQUOTE(JSON_EXTRACT(history, '$.exchangeCancelled')) IS NOT NULL AND exchange_cancelled_at IS NULL;

-- @keep-data-backfill 13. orders.payment_received_at <- history.payment ("Payment of ..." line)
UPDATE orders
SET payment_received_at = COALESCE(
    SUBTIME(STR_TO_DATE(CONCAT(
        NULLIF(REGEXP_SUBSTR(SUBSTRING_INDEX(SUBSTRING(JSON_UNQUOTE(JSON_EXTRACT(history, '$.payment')), LOCATE('Payment of', JSON_UNQUOTE(JSON_EXTRACT(history, '$.payment')))), '\n', 1), '[0-9]{1,2} [A-Za-z]{3,9} [0-9]{4}'), ''), ' ',
        NULLIF(UPPER(REPLACE(REGEXP_SUBSTR(SUBSTRING_INDEX(SUBSTRING(JSON_UNQUOTE(JSON_EXTRACT(history, '$.payment')), LOCATE('Payment of', JSON_UNQUOTE(JSON_EXTRACT(history, '$.payment')))), '\n', 1), '[0-9]{1,2}:[0-9]{2} ?[AP]\.?M\.?'), '.', '')), '')
    ), '%e %b %Y %h:%i %p'), '06:00:00'),
    SUBTIME(STR_TO_DATE(CONCAT(
        NULLIF(REPLACE(REGEXP_SUBSTR(SUBSTRING_INDEX(SUBSTRING(JSON_UNQUOTE(JSON_EXTRACT(history, '$.payment')), LOCATE('Payment of', JSON_UNQUOTE(JSON_EXTRACT(history, '$.payment')))), '\n', 1), '[A-Za-z]{3,9} [0-9]{1,2},? [0-9]{4}'), ',', ''), ''), ' ',
        NULLIF(UPPER(REPLACE(REGEXP_SUBSTR(SUBSTRING_INDEX(SUBSTRING(JSON_UNQUOTE(JSON_EXTRACT(history, '$.payment')), LOCATE('Payment of', JSON_UNQUOTE(JSON_EXTRACT(history, '$.payment')))), '\n', 1), '[0-9]{1,2}:[0-9]{2} ?[AP]\.?M\.?'), '.', '')), '')
    ), '%b %e %Y %h:%i %p'), '06:00:00'),
    SUBTIME(STR_TO_DATE(NULLIF(REGEXP_SUBSTR(SUBSTRING_INDEX(SUBSTRING(JSON_UNQUOTE(JSON_EXTRACT(history, '$.payment')), LOCATE('Payment of', JSON_UNQUOTE(JSON_EXTRACT(history, '$.payment')))), '\n', 1), '[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}(:[0-9]{2})?'), ''), '%Y-%m-%d %H:%i:%s'), '06:00:00'),
    SUBTIME(STR_TO_DATE(NULLIF(REPLACE(REGEXP_SUBSTR(SUBSTRING_INDEX(SUBSTRING(JSON_UNQUOTE(JSON_EXTRACT(history, '$.payment')), LOCATE('Payment of', JSON_UNQUOTE(JSON_EXTRACT(history, '$.payment')))), '\n', 1), '[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}(:[0-9]{2})?'), 'T', ' '), ''), '%Y-%m-%d %H:%i:%s'), '06:00:00'),
    SUBTIME(STR_TO_DATE(CONCAT(
        NULLIF(REGEXP_SUBSTR(SUBSTRING_INDEX(SUBSTRING(JSON_UNQUOTE(JSON_EXTRACT(history, '$.payment')), LOCATE('Payment of', JSON_UNQUOTE(JSON_EXTRACT(history, '$.payment')))), '\n', 1), '[0-9]{1,2} [A-Za-z]{3,9} [0-9]{4}'), ''), ' ',
        NULLIF(REGEXP_SUBSTR(SUBSTRING_INDEX(SUBSTRING(JSON_UNQUOTE(JSON_EXTRACT(history, '$.payment')), LOCATE('Payment of', JSON_UNQUOTE(JSON_EXTRACT(history, '$.payment')))), '\n', 1), '[0-9]{1,2}:[0-9]{2}(:[0-9]{2})?'), '')
    ), '%e %b %Y %H:%i'), '06:00:00'),
    SUBTIME(STR_TO_DATE(CONCAT(
        NULLIF(REPLACE(REGEXP_SUBSTR(SUBSTRING_INDEX(SUBSTRING(JSON_UNQUOTE(JSON_EXTRACT(history, '$.payment')), LOCATE('Payment of', JSON_UNQUOTE(JSON_EXTRACT(history, '$.payment')))), '\n', 1), '[A-Za-z]{3,9} [0-9]{1,2},? [0-9]{4}'), ',', ''), ''), ' ',
        NULLIF(REGEXP_SUBSTR(SUBSTRING_INDEX(SUBSTRING(JSON_UNQUOTE(JSON_EXTRACT(history, '$.payment')), LOCATE('Payment of', JSON_UNQUOTE(JSON_EXTRACT(history, '$.payment')))), '\n', 1), '[0-9]{1,2}:[0-9]{2}(:[0-9]{2})?'), '')
    ), '%b %e %Y %H:%i'), '06:00:00')
)
WHERE JSON_VALID(history) = 1 AND JSON_UNQUOTE(JSON_EXTRACT(history, '$.payment')) IS NOT NULL AND payment_received_at IS NULL;

-- @keep-data-backfill 14. orders.refund_issued_at <- history.payment ("Refund of ..." line)
UPDATE orders
SET refund_issued_at = COALESCE(
    SUBTIME(STR_TO_DATE(CONCAT(
        NULLIF(REGEXP_SUBSTR(SUBSTRING_INDEX(SUBSTRING(JSON_UNQUOTE(JSON_EXTRACT(history, '$.payment')), LOCATE('Refund of', JSON_UNQUOTE(JSON_EXTRACT(history, '$.payment')))), '\n', 1), '[0-9]{1,2} [A-Za-z]{3,9} [0-9]{4}'), ''), ' ',
        NULLIF(UPPER(REPLACE(REGEXP_SUBSTR(SUBSTRING_INDEX(SUBSTRING(JSON_UNQUOTE(JSON_EXTRACT(history, '$.payment')), LOCATE('Refund of', JSON_UNQUOTE(JSON_EXTRACT(history, '$.payment')))), '\n', 1), '[0-9]{1,2}:[0-9]{2} ?[AP]\.?M\.?'), '.', '')), '')
    ), '%e %b %Y %h:%i %p'), '06:00:00'),
    SUBTIME(STR_TO_DATE(CONCAT(
        NULLIF(REPLACE(REGEXP_SUBSTR(SUBSTRING_INDEX(SUBSTRING(JSON_UNQUOTE(JSON_EXTRACT(history, '$.payment')), LOCATE('Refund of', JSON_UNQUOTE(JSON_EXTRACT(history, '$.payment')))), '\n', 1), '[A-Za-z]{3,9} [0-9]{1,2},? [0-9]{4}'), ',', ''), ''), ' ',
        NULLIF(UPPER(REPLACE(REGEXP_SUBSTR(SUBSTRING_INDEX(SUBSTRING(JSON_UNQUOTE(JSON_EXTRACT(history, '$.payment')), LOCATE('Refund of', JSON_UNQUOTE(JSON_EXTRACT(history, '$.payment')))), '\n', 1), '[0-9]{1,2}:[0-9]{2} ?[AP]\.?M\.?'), '.', '')), '')
    ), '%b %e %Y %h:%i %p'), '06:00:00'),
    SUBTIME(STR_TO_DATE(NULLIF(REGEXP_SUBSTR(SUBSTRING_INDEX(SUBSTRING(JSON_UNQUOTE(JSON_EXTRACT(history, '$.payment')), LOCATE('Refund of', JSON_UNQUOTE(JSON_EXTRACT(history, '$.payment')))), '\n', 1), '[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}(:[0-9]{2})?'), ''), '%Y-%m-%d %H:%i:%s'), '06:00:00'),
    SUBTIME(STR_TO_DATE(NULLIF(REPLACE(REGEXP_SUBSTR(SUBSTRING_INDEX(SUBSTRING(JSON_UNQUOTE(JSON_EXTRACT(history, '$.payment')), LOCATE('Refund of', JSON_UNQUOTE(JSON_EXTRACT(history, '$.payment')))), '\n', 1), '[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}(:[0-9]{2})?'), 'T', ' '), ''), '%Y-%m-%d %H:%i:%s'), '06:00:00'),
    SUBTIME(STR_TO_DATE(CONCAT(
        NULLIF(REGEXP_SUBSTR(SUBSTRING_INDEX(SUBSTRING(JSON_UNQUOTE(JSON_EXTRACT(history, '$.payment')), LOCATE('Refund of', JSON_UNQUOTE(JSON_EXTRACT(history, '$.payment')))), '\n', 1), '[0-9]{1,2} [A-Za-z]{3,9} [0-9]{4}'), ''), ' ',
        NULLIF(REGEXP_SUBSTR(SUBSTRING_INDEX(SUBSTRING(JSON_UNQUOTE(JSON_EXTRACT(history, '$.payment')), LOCATE('Refund of', JSON_UNQUOTE(JSON_EXTRACT(history, '$.payment')))), '\n', 1), '[0-9]{1,2}:[0-9]{2}(:[0-9]{2})?'), '')
    ), '%e %b %Y %H:%i'), '06:00:00'),
    SUBTIME(STR_TO_DATE(CONCAT(
        NULLIF(REPLACE(REGEXP_SUBSTR(SUBSTRING_INDEX(SUBSTRING(JSON_UNQUOTE(JSON_EXTRACT(history, '$.payment')), LOCATE('Refund of', JSON_UNQUOTE(JSON_EXTRACT(history, '$.payment')))), '\n', 1), '[A-Za-z]{3,9} [0-9]{1,2},? [0-9]{4}'), ',', ''), ''), ' ',
        NULLIF(REGEXP_SUBSTR(SUBSTRING_INDEX(SUBSTRING(JSON_UNQUOTE(JSON_EXTRACT(history, '$.payment')), LOCATE('Refund of', JSON_UNQUOTE(JSON_EXTRACT(history, '$.payment')))), '\n', 1), '[0-9]{1,2}:[0-9]{2}(:[0-9]{2})?'), '')
    ), '%b %e %Y %H:%i'), '06:00:00')
)
WHERE JSON_VALID(history) = 1 AND JSON_UNQUOTE(JSON_EXTRACT(history, '$.payment')) IS NOT NULL AND LOCATE('Refund of', JSON_UNQUOTE(JSON_EXTRACT(history, '$.payment'))) > 0 AND refund_issued_at IS NULL;

-- @keep-data-backfill 15. bills.processed_at <- history.processing
UPDATE bills
SET processed_at = COALESCE(
    SUBTIME(STR_TO_DATE(CONCAT(
        NULLIF(REGEXP_SUBSTR(JSON_UNQUOTE(JSON_EXTRACT(history, '$.processing')), '[0-9]{1,2} [A-Za-z]{3,9} [0-9]{4}'), ''), ' ',
        UPPER(REPLACE(REGEXP_SUBSTR(JSON_UNQUOTE(JSON_EXTRACT(history, '$.processing')), '[0-9]{1,2}:[0-9]{2} ?[AP]\.?M\.?'), '.', ''))
    ), '%e %b %Y %h:%i %p'), '06:00:00'),
    SUBTIME(STR_TO_DATE(CONCAT(
        NULLIF(REPLACE(REGEXP_SUBSTR(JSON_UNQUOTE(JSON_EXTRACT(history, '$.processing')), '[A-Za-z]{3,9} [0-9]{1,2},? [0-9]{4}'), ',', ''), ''), ' ',
        UPPER(REPLACE(REGEXP_SUBSTR(JSON_UNQUOTE(JSON_EXTRACT(history, '$.processing')), '[0-9]{1,2}:[0-9]{2} ?[AP]\.?M\.?'), '.', ''))
    ), '%b %e %Y %h:%i %p'), '06:00:00'),
    SUBTIME(STR_TO_DATE(NULLIF(REGEXP_SUBSTR(JSON_UNQUOTE(JSON_EXTRACT(history, '$.processing')), '[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}(:[0-9]{2})?'), ''), '%Y-%m-%d %H:%i:%s'), '06:00:00'),
    SUBTIME(STR_TO_DATE(NULLIF(REPLACE(REGEXP_SUBSTR(JSON_UNQUOTE(JSON_EXTRACT(history, '$.processing')), '[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}(:[0-9]{2})?'), 'T', ' '), ''), '%Y-%m-%d %H:%i:%s'), '06:00:00')
)
WHERE JSON_VALID(history) = 1 AND JSON_UNQUOTE(JSON_EXTRACT(history, '$.processing')) IS NOT NULL AND processed_at IS NULL;

-- @keep-data-backfill 16. bills.received_at <- history.received
UPDATE bills
SET received_at = COALESCE(
    SUBTIME(STR_TO_DATE(CONCAT(
        NULLIF(REGEXP_SUBSTR(JSON_UNQUOTE(JSON_EXTRACT(history, '$.received')), '[0-9]{1,2} [A-Za-z]{3,9} [0-9]{4}'), ''), ' ',
        UPPER(REPLACE(REGEXP_SUBSTR(JSON_UNQUOTE(JSON_EXTRACT(history, '$.received')), '[0-9]{1,2}:[0-9]{2} ?[AP]\.?M\.?'), '.', ''))
    ), '%e %b %Y %h:%i %p'), '06:00:00'),
    SUBTIME(STR_TO_DATE(CONCAT(
        NULLIF(REPLACE(REGEXP_SUBSTR(JSON_UNQUOTE(JSON_EXTRACT(history, '$.received')), '[A-Za-z]{3,9} [0-9]{1,2},? [0-9]{4}'), ',', ''), ''), ' ',
        UPPER(REPLACE(REGEXP_SUBSTR(JSON_UNQUOTE(JSON_EXTRACT(history, '$.received')), '[0-9]{1,2}:[0-9]{2} ?[AP]\.?M\.?'), '.', ''))
    ), '%b %e %Y %h:%i %p'), '06:00:00'),
    SUBTIME(STR_TO_DATE(NULLIF(REGEXP_SUBSTR(JSON_UNQUOTE(JSON_EXTRACT(history, '$.received')), '[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}(:[0-9]{2})?'), ''), '%Y-%m-%d %H:%i:%s'), '06:00:00'),
    SUBTIME(STR_TO_DATE(NULLIF(REPLACE(REGEXP_SUBSTR(JSON_UNQUOTE(JSON_EXTRACT(history, '$.received')), '[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}(:[0-9]{2})?'), 'T', ' '), ''), '%Y-%m-%d %H:%i:%s'), '06:00:00')
)
WHERE JSON_VALID(history) = 1 AND JSON_UNQUOTE(JSON_EXTRACT(history, '$.received')) IS NOT NULL AND received_at IS NULL;

-- @keep-data-backfill 17. bills.paid_at <- history.paid
UPDATE bills
SET paid_at = COALESCE(
    SUBTIME(STR_TO_DATE(CONCAT(
        NULLIF(REGEXP_SUBSTR(JSON_UNQUOTE(JSON_EXTRACT(history, '$.paid')), '[0-9]{1,2} [A-Za-z]{3,9} [0-9]{4}'), ''), ' ',
        UPPER(REPLACE(REGEXP_SUBSTR(JSON_UNQUOTE(JSON_EXTRACT(history, '$.paid')), '[0-9]{1,2}:[0-9]{2} ?[AP]\.?M\.?'), '.', ''))
    ), '%e %b %Y %h:%i %p'), '06:00:00'),
    SUBTIME(STR_TO_DATE(CONCAT(
        NULLIF(REPLACE(REGEXP_SUBSTR(JSON_UNQUOTE(JSON_EXTRACT(history, '$.paid')), '[A-Za-z]{3,9} [0-9]{1,2},? [0-9]{4}'), ',', ''), ''), ' ',
        UPPER(REPLACE(REGEXP_SUBSTR(JSON_UNQUOTE(JSON_EXTRACT(history, '$.paid')), '[0-9]{1,2}:[0-9]{2} ?[AP]\.?M\.?'), '.', ''))
    ), '%b %e %Y %h:%i %p'), '06:00:00'),
    SUBTIME(STR_TO_DATE(NULLIF(REGEXP_SUBSTR(JSON_UNQUOTE(JSON_EXTRACT(history, '$.paid')), '[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}(:[0-9]{2})?'), ''), '%Y-%m-%d %H:%i:%s'), '06:00:00'),
    SUBTIME(STR_TO_DATE(NULLIF(REPLACE(REGEXP_SUBSTR(JSON_UNQUOTE(JSON_EXTRACT(history, '$.paid')), '[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}(:[0-9]{2})?'), 'T', ' '), ''), '%Y-%m-%d %H:%i:%s'), '06:00:00')
)
WHERE JSON_VALID(history) = 1 AND JSON_UNQUOTE(JSON_EXTRACT(history, '$.paid')) IS NOT NULL AND paid_at IS NULL;

-- @keep-data-backfill 18. bills.returned_at <- history.returned
UPDATE bills
SET returned_at = COALESCE(
    SUBTIME(STR_TO_DATE(CONCAT(
        NULLIF(REGEXP_SUBSTR(JSON_UNQUOTE(JSON_EXTRACT(history, '$.returned')), '[0-9]{1,2} [A-Za-z]{3,9} [0-9]{4}'), ''), ' ',
        UPPER(REPLACE(REGEXP_SUBSTR(JSON_UNQUOTE(JSON_EXTRACT(history, '$.returned')), '[0-9]{1,2}:[0-9]{2} ?[AP]\.?M\.?'), '.', ''))
    ), '%e %b %Y %h:%i %p'), '06:00:00'),
    SUBTIME(STR_TO_DATE(CONCAT(
        NULLIF(REPLACE(REGEXP_SUBSTR(JSON_UNQUOTE(JSON_EXTRACT(history, '$.returned')), '[A-Za-z]{3,9} [0-9]{1,2},? [0-9]{4}'), ',', ''), ''), ' ',
        UPPER(REPLACE(REGEXP_SUBSTR(JSON_UNQUOTE(JSON_EXTRACT(history, '$.returned')), '[0-9]{1,2}:[0-9]{2} ?[AP]\.?M\.?'), '.', ''))
    ), '%b %e %Y %h:%i %p'), '06:00:00'),
    SUBTIME(STR_TO_DATE(NULLIF(REGEXP_SUBSTR(JSON_UNQUOTE(JSON_EXTRACT(history, '$.returned')), '[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}(:[0-9]{2})?'), ''), '%Y-%m-%d %H:%i:%s'), '06:00:00'),
    SUBTIME(STR_TO_DATE(NULLIF(REPLACE(REGEXP_SUBSTR(JSON_UNQUOTE(JSON_EXTRACT(history, '$.returned')), '[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}(:[0-9]{2})?'), 'T', ' '), ''), '%Y-%m-%d %H:%i:%s'), '06:00:00')
)
WHERE JSON_VALID(history) = 1 AND JSON_UNQUOTE(JSON_EXTRACT(history, '$.returned')) IS NOT NULL AND returned_at IS NULL;

-- @keep-data-backfill 19. bills.cancelled_at <- history.cancelled
UPDATE bills
SET cancelled_at = COALESCE(
    SUBTIME(STR_TO_DATE(CONCAT(
        NULLIF(REGEXP_SUBSTR(JSON_UNQUOTE(JSON_EXTRACT(history, '$.cancelled')), '[0-9]{1,2} [A-Za-z]{3,9} [0-9]{4}'), ''), ' ',
        UPPER(REPLACE(REGEXP_SUBSTR(JSON_UNQUOTE(JSON_EXTRACT(history, '$.cancelled')), '[0-9]{1,2}:[0-9]{2} ?[AP]\.?M\.?'), '.', ''))
    ), '%e %b %Y %h:%i %p'), '06:00:00'),
    SUBTIME(STR_TO_DATE(CONCAT(
        NULLIF(REPLACE(REGEXP_SUBSTR(JSON_UNQUOTE(JSON_EXTRACT(history, '$.cancelled')), '[A-Za-z]{3,9} [0-9]{1,2},? [0-9]{4}'), ',', ''), ''), ' ',
        UPPER(REPLACE(REGEXP_SUBSTR(JSON_UNQUOTE(JSON_EXTRACT(history, '$.cancelled')), '[0-9]{1,2}:[0-9]{2} ?[AP]\.?M\.?'), '.', ''))
    ), '%b %e %Y %h:%i %p'), '06:00:00'),
    SUBTIME(STR_TO_DATE(NULLIF(REGEXP_SUBSTR(JSON_UNQUOTE(JSON_EXTRACT(history, '$.cancelled')), '[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}(:[0-9]{2})?'), ''), '%Y-%m-%d %H:%i:%s'), '06:00:00'),
    SUBTIME(STR_TO_DATE(NULLIF(REPLACE(REGEXP_SUBSTR(JSON_UNQUOTE(JSON_EXTRACT(history, '$.cancelled')), '[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}(:[0-9]{2})?'), 'T', ' '), ''), '%Y-%m-%d %H:%i:%s'), '06:00:00')
)
WHERE JSON_VALID(history) = 1 AND JSON_UNQUOTE(JSON_EXTRACT(history, '$.cancelled')) IS NOT NULL AND cancelled_at IS NULL;

-- @keep-data-backfill 20. bills.payment_received_at <- history.paid
UPDATE bills
SET payment_received_at = COALESCE(
    SUBTIME(STR_TO_DATE(CONCAT(
        NULLIF(REGEXP_SUBSTR(JSON_UNQUOTE(JSON_EXTRACT(history, '$.paid')), '[0-9]{1,2} [A-Za-z]{3,9} [0-9]{4}'), ''), ' ',
        NULLIF(UPPER(REPLACE(REGEXP_SUBSTR(JSON_UNQUOTE(JSON_EXTRACT(history, '$.paid')), '[0-9]{1,2}:[0-9]{2} ?[AP]\.?M\.?'), '.', '')), '')
    ), '%e %b %Y %h:%i %p'), '06:00:00'),
    SUBTIME(STR_TO_DATE(CONCAT(
        NULLIF(REPLACE(REGEXP_SUBSTR(JSON_UNQUOTE(JSON_EXTRACT(history, '$.paid')), '[A-Za-z]{3,9} [0-9]{1,2},? [0-9]{4}'), ',', ''), ''), ' ',
        NULLIF(UPPER(REPLACE(REGEXP_SUBSTR(JSON_UNQUOTE(JSON_EXTRACT(history, '$.paid')), '[0-9]{1,2}:[0-9]{2} ?[AP]\.?M\.?'), '.', '')), '')
    ), '%b %e %Y %h:%i %p'), '06:00:00'),
    SUBTIME(STR_TO_DATE(NULLIF(REGEXP_SUBSTR(JSON_UNQUOTE(JSON_EXTRACT(history, '$.paid')), '[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}(:[0-9]{2})?'), ''), '%Y-%m-%d %H:%i:%s'), '06:00:00'),
    SUBTIME(STR_TO_DATE(NULLIF(REPLACE(REGEXP_SUBSTR(JSON_UNQUOTE(JSON_EXTRACT(history, '$.paid')), '[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}(:[0-9]{2})?'), 'T', ' '), ''), '%Y-%m-%d %H:%i:%s'), '06:00:00'),
    SUBTIME(STR_TO_DATE(CONCAT(
        NULLIF(REGEXP_SUBSTR(JSON_UNQUOTE(JSON_EXTRACT(history, '$.paid')), '[0-9]{1,2} [A-Za-z]{3,9} [0-9]{4}'), ''), ' ',
        NULLIF(REGEXP_SUBSTR(JSON_UNQUOTE(JSON_EXTRACT(history, '$.paid')), '[0-9]{1,2}:[0-9]{2}(:[0-9]{2})?'), '')
    ), '%e %b %Y %H:%i'), '06:00:00'),
    SUBTIME(STR_TO_DATE(CONCAT(
        NULLIF(REPLACE(REGEXP_SUBSTR(JSON_UNQUOTE(JSON_EXTRACT(history, '$.paid')), '[A-Za-z]{3,9} [0-9]{1,2},? [0-9]{4}'), ',', ''), ''), ' ',
        NULLIF(REGEXP_SUBSTR(JSON_UNQUOTE(JSON_EXTRACT(history, '$.paid')), '[0-9]{1,2}:[0-9]{2}(:[0-9]{2})?'), '')
    ), '%b %e %Y %H:%i'), '06:00:00')
)
WHERE JSON_VALID(history) = 1 AND JSON_UNQUOTE(JSON_EXTRACT(history, '$.paid')) IS NOT NULL AND payment_received_at IS NULL;

-- @keep-data-backfill 21. bills.refund_issued_at <- history.refund
UPDATE bills
SET refund_issued_at = COALESCE(
    SUBTIME(STR_TO_DATE(CONCAT(
        NULLIF(REGEXP_SUBSTR(JSON_UNQUOTE(JSON_EXTRACT(history, '$.refund')), '[0-9]{1,2} [A-Za-z]{3,9} [0-9]{4}'), ''), ' ',
        NULLIF(UPPER(REPLACE(REGEXP_SUBSTR(JSON_UNQUOTE(JSON_EXTRACT(history, '$.refund')), '[0-9]{1,2}:[0-9]{2} ?[AP]\.?M\.?'), '.', '')), '')
    ), '%e %b %Y %h:%i %p'), '06:00:00'),
    SUBTIME(STR_TO_DATE(CONCAT(
        NULLIF(REPLACE(REGEXP_SUBSTR(JSON_UNQUOTE(JSON_EXTRACT(history, '$.refund')), '[A-Za-z]{3,9} [0-9]{1,2},? [0-9]{4}'), ',', ''), ''), ' ',
        NULLIF(UPPER(REPLACE(REGEXP_SUBSTR(JSON_UNQUOTE(JSON_EXTRACT(history, '$.refund')), '[0-9]{1,2}:[0-9]{2} ?[AP]\.?M\.?'), '.', '')), '')
    ), '%b %e %Y %h:%i %p'), '06:00:00'),
    SUBTIME(STR_TO_DATE(NULLIF(REGEXP_SUBSTR(JSON_UNQUOTE(JSON_EXTRACT(history, '$.refund')), '[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}(:[0-9]{2})?'), ''), '%Y-%m-%d %H:%i:%s'), '06:00:00'),
    SUBTIME(STR_TO_DATE(NULLIF(REPLACE(REGEXP_SUBSTR(JSON_UNQUOTE(JSON_EXTRACT(history, '$.refund')), '[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}(:[0-9]{2})?'), 'T', ' '), ''), '%Y-%m-%d %H:%i:%s'), '06:00:00'),
    SUBTIME(STR_TO_DATE(CONCAT(
        NULLIF(REGEXP_SUBSTR(JSON_UNQUOTE(JSON_EXTRACT(history, '$.refund')), '[0-9]{1,2} [A-Za-z]{3,9} [0-9]{4}'), ''), ' ',
        NULLIF(REGEXP_SUBSTR(JSON_UNQUOTE(JSON_EXTRACT(history, '$.refund')), '[0-9]{1,2}:[0-9]{2}(:[0-9]{2})?'), '')
    ), '%e %b %Y %H:%i'), '06:00:00'),
    SUBTIME(STR_TO_DATE(CONCAT(
        NULLIF(REPLACE(REGEXP_SUBSTR(JSON_UNQUOTE(JSON_EXTRACT(history, '$.refund')), '[A-Za-z]{3,9} [0-9]{1,2},? [0-9]{4}'), ',', ''), ''), ' ',
        NULLIF(REGEXP_SUBSTR(JSON_UNQUOTE(JSON_EXTRACT(history, '$.refund')), '[0-9]{1,2}:[0-9]{2}(:[0-9]{2})?'), '')
    ), '%b %e %Y %H:%i'), '06:00:00')
)
WHERE JSON_VALID(history) = 1 AND JSON_UNQUOTE(JSON_EXTRACT(history, '$.refund')) IS NOT NULL AND refund_issued_at IS NULL;

-- Migration: 2026-08-18_low_stock_threshold.sql
-- Low-stock dashboard widget threshold. Products and batches at or below
-- this stock/population amount are listed by the Low Stock Products widget.
CALL sp_add_col('system_defaults', 'low_stock_threshold', 'INT NOT NULL DEFAULT 10');

-- Migration: 2026-08-18_messenger_webhook_diagnostics.sql
CALL sp_add_col('messenger_settings', 'webhook_events_received', 'INT NOT NULL DEFAULT 0');
CALL sp_add_col('messenger_settings', 'webhook_events_processed', 'INT NOT NULL DEFAULT 0');
CALL sp_add_col('messenger_settings', 'last_webhook_at', 'DATETIME NULL');
CALL sp_add_col('messenger_settings', 'last_webhook_status', 'VARCHAR(500) NULL');

-- Migration: 2026-08-20_pos_draft_payload.sql
CREATE TABLE IF NOT EXISTS `pos_drafts` (
  `id` VARCHAR(64) NOT NULL,
  `user_id` VARCHAR(64) NOT NULL,
  `items` JSON NOT NULL,
  `note` TEXT NULL,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_pos_drafts_user` (`user_id`),
  CONSTRAINT `fk_pos_drafts_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CALL sp_add_col('pos_drafts', 'data', 'JSON NULL AFTER `note`');

-- Migration: 2026-08-20_pos_module.sql
CALL sp_add_col('customers', 'is_walkin', 'TINYINT(1) NOT NULL DEFAULT 0 AFTER `address`');

-- Skipped data-mutating statement from 2026-08-20_pos_module.sql.

CALL sp_add_col('orders', 'vat_rate', 'DECIMAL(5,2) NOT NULL DEFAULT 0.00 AFTER `discount`');
CALL sp_add_col('orders', 'vat_amount', 'DECIMAL(12,2) NOT NULL DEFAULT 0.00 AFTER `vat_rate`');

CREATE TABLE IF NOT EXISTS `pos_drafts` (
  `id` VARCHAR(64) NOT NULL,
  `user_id` VARCHAR(64) NOT NULL,
  `items` JSON NOT NULL,
  `note` TEXT NULL,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_pos_drafts_user` (`user_id`),
  CONSTRAINT `fk_pos_drafts_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Migration: 2026-08-20_pos_sales_page.sql
-- Skipped data-mutating statement from 2026-08-20_pos_sales_page.sql.

CALL sp_add_col('orders', 'is_pos', 'TINYINT(1) NOT NULL DEFAULT 0 AFTER `vat_amount`');

CALL sp_create_idx('orders', 'idx_orders_is_pos', '`is_pos`');

-- Skipped data-mutating statement from 2026-08-20_pos_sales_page.sql.

-- Migration: 2026-08-20_steadfast_return_notice_action_required.sql
CALL sp_add_col('orders', 'courier_return_action_required', 'TINYINT(1) NOT NULL DEFAULT 0');

-- Migration: 2026-08-20_woocommerce_product_import.sql
CALL sp_add_col('woocommerce_stores', 'products_synced', 'INT NOT NULL DEFAULT 0 AFTER orders_synced');

CALL sp_add_col('woocommerce_stores', 'last_products_synced_at', 'DATETIME NULL AFTER products_synced');

-- Migration: 2026-08-21_add_action_required_to_view.sql
CALL sp_add_col('orders', 'vat_rate', 'DECIMAL(5,2) NOT NULL DEFAULT 0');
CALL sp_add_col('orders', 'vat_amount', 'DECIMAL(12,2) NOT NULL DEFAULT 0');
CALL sp_add_col('orders', 'is_pos', 'TINYINT(1) NOT NULL DEFAULT 0');
CALL sp_add_col('orders', 'processed_at', 'DATETIME NULL');
CALL sp_add_col('orders', 'courier_assigned_at', 'DATETIME NULL');
CALL sp_add_col('orders', 'picked_at', 'DATETIME NULL');
CALL sp_add_col('orders', 'completed_at', 'DATETIME NULL');
CALL sp_add_col('orders', 'returned_at', 'DATETIME NULL');
CALL sp_add_col('orders', 'cancelled_at', 'DATETIME NULL');
CALL sp_add_col('orders', 'partial_delivered_at', 'DATETIME NULL');
CALL sp_add_col('orders', 'exchange_processing_at', 'DATETIME NULL');
CALL sp_add_col('orders', 'exchange_picked_at', 'DATETIME NULL');
CALL sp_add_col('orders', 'exchange_delivered_at', 'DATETIME NULL');
CALL sp_add_col('orders', 'exchange_returned_at', 'DATETIME NULL');
CALL sp_add_col('orders', 'exchange_cancelled_at', 'DATETIME NULL');
CALL sp_add_col('orders', 'partial_delivery_action_required', 'TINYINT(1) NOT NULL DEFAULT 0');
CALL sp_add_col('orders', 'courier_return_action_required', 'TINYINT(1) NOT NULL DEFAULT 0');
CALL sp_add_col('orders', 'payment_received_at', 'DATETIME NULL');
CALL sp_add_col('orders', 'refund_issued_at', 'DATETIME NULL');

-- Migration: 2026-08-23_smart_order_bill_selection.sql
CALL sp_add_col('be_smart_settings', 'smart_order_customer_selection', 'TINYINT(1) NOT NULL DEFAULT 0 AFTER smart_vendor_adding');
CALL sp_add_col('be_smart_settings', 'smart_bill_vendor_selection', 'TINYINT(1) NOT NULL DEFAULT 0 AFTER smart_order_customer_selection');

-- Migration: 2026-08-26_delivery_action_required.sql
CALL sp_add_col('orders', 'delivery_action_required', 'TINYINT(1) NOT NULL DEFAULT 0');

-- Update the order_status_summary view to include delivery_action_required
CREATE OR REPLACE VIEW order_status_summary AS
SELECT
    status,
    COUNT(*) AS order_count,
    COALESCE(SUM(total), 0) AS total_amount,
    COALESCE(SUM(paid_amount), 0) AS paid_amount,
    MAX(created_at) AS latest_created_at
FROM orders
WHERE deleted_at IS NULL
GROUP BY status;

-- Update the order_lifecycle_view to include delivery_action_required
CREATE OR REPLACE VIEW order_lifecycle_view AS
SELECT
    o.id,
    o.order_number,
    o.status,
    o.total,
    o.paid_amount,
    o.created_at,
    o.partial_delivery_action_required,
    o.courier_return_action_required,
    o.delivery_action_required,
    c.name AS customer_name
FROM orders o
LEFT JOIN customers c ON c.id = o.customer_id
WHERE o.deleted_at IS NULL;

-- Migration: 2026-08-27_courier_sales_amount_automation.sql
CALL sp_add_col('courier_settings', 'automatically_record_sales_income', 'TINYINT(1) NOT NULL DEFAULT 0');

-- Migration: 2026-09-01_payroll_payments_is_partial.sql
-- Add is_partial column to payroll_payments (TINYINT(1) DEFAULT 0) if not already present.
-- Existing rows default to 0 (full payment).
CALL sp_add_col('payroll_payments', 'is_partial', 'TINYINT(1) NOT NULL DEFAULT 0');

-- Migration: 2026-09-01_user_unit_amount.sql
CALL sp_add_col('users', 'unit_amount', 'DECIMAL(12,2) NULL AFTER fixed_salary');

-- Migration: 2026-09-18_company_tagline.sql
-- Add a first-class tagline column for the global company branding record.
CALL sp_add_col('company_settings', 'tagline', 'TEXT NULL');

-- Migration: 2026-09-18_vaccine_dosage_text.sql
CALL sp_modify_col('products', 'recommended_dose_sequence', 'TEXT NULL');

-- Migration: 2026-09-18_vaccine_product_details.sql
CALL sp_add_col('products', 'manufacturer', 'VARCHAR(255) NULL');
CALL sp_add_col('products', 'batch_lot_number', 'VARCHAR(255) NULL');
CALL sp_add_col('products', 'expiry_date', 'DATE NULL');
CALL sp_add_col('products', 'recommended_dose_sequence', 'TEXT NULL');
CALL sp_add_col('products', 'notes', 'TEXT NULL');

-- Migration: 2026-09-23_sms_service.sql
-- SMS Service and automatic SMS settings.
CREATE TABLE IF NOT EXISTS sms_settings (
  id VARCHAR(64) NOT NULL,
  api_key TEXT NULL,
  auto_enabled TINYINT(1) NOT NULL DEFAULT 0,
  send_timing VARCHAR(32) NOT NULL DEFAULT 'after_order',
  call_statuses TEXT NULL,
  templates LONGTEXT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS sms_history (
  id VARCHAR(64) NOT NULL, customer_ids LONGTEXT NULL, recipients TEXT NULL,
  message TEXT NOT NULL, status VARCHAR(32) NOT NULL, response LONGTEXT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS sms_recharges (
  id VARCHAR(64) NOT NULL, local_reference VARCHAR(64) NULL, gateway_payment_id VARCHAR(255) NULL,
  amount DECIMAL(12,2) NOT NULL DEFAULT 0.00, status VARCHAR(32) NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Migration: 2026-09-28_auto_call_response_dictionary.sql
CALL sp_add_col('voice_survey_settings', 'response_dictionary', 'TEXT NULL');

CALL sp_add_col('orders', 'survey_response_translation', 'VARCHAR(255) NULL');

-- Migration: 2026-10-03_chat_push_notifications.sql
CREATE TABLE IF NOT EXISTS chat_push_subscriptions (
  id VARCHAR(64) NOT NULL,
  user_id VARCHAR(64) NOT NULL,
  endpoint_hash CHAR(64) NOT NULL,
  endpoint TEXT NOT NULL,
  p256dh_key VARCHAR(255) NOT NULL,
  auth_secret VARCHAR(255) NOT NULL,
  messenger_enabled TINYINT(1) NOT NULL DEFAULT 0,
  whatsapp_enabled TINYINT(1) NOT NULL DEFAULT 0,
  last_seen_at DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_chat_push_user_endpoint (user_id, endpoint_hash),
  KEY idx_chat_push_messenger_enabled (messenger_enabled),
  KEY idx_chat_push_whatsapp_enabled (whatsapp_enabled),
  CONSTRAINT fk_chat_push_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS chat_push_deliveries (
  id VARCHAR(64) NOT NULL,
  subscription_id VARCHAR(64) NOT NULL,
  channel VARCHAR(16) NOT NULL,
  message_id VARCHAR(255) NOT NULL,
  status VARCHAR(16) NOT NULL DEFAULT 'queued',
  detail VARCHAR(1000) NULL,
  sent_at DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_chat_push_delivery_message (subscription_id, channel, message_id),
  KEY idx_chat_push_deliveries_status (status, created_at),
  CONSTRAINT fk_chat_push_delivery_subscription FOREIGN KEY (subscription_id) REFERENCES chat_push_subscriptions(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Migration: 2026-10-03_sofa_cover_lifecycle_schema.sql
-- Sofa Cover delivery, collage, and repair lifecycle schema.
-- This migration ensures the database includes the columns and indexes needed by
-- the Sofa Cover business mode before order creation and processing can proceed.

CREATE TABLE IF NOT EXISTS `delivery_persons` (
  `id` VARCHAR(64) NOT NULL,
  `name` VARCHAR(255) NOT NULL,
  `phone` VARCHAR(64) NOT NULL,
  `image` LONGTEXT NULL,
  `email` VARCHAR(255) NULL,
  `address` TEXT NULL,
  `birthday` DATE NULL,
  `nid_passport_copy` LONGTEXT NULL,
  `gender` VARCHAR(32) NULL,
  `blood_group` VARCHAR(16) NULL,
  `nationality` VARCHAR(128) NULL,
  `cv` LONGTEXT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `deleted_at` DATETIME NULL,
  `deleted_by` VARCHAR(64) NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_delivery_persons_phone` (`phone`),
  KEY `idx_delivery_persons_name` (`name`),
  KEY `idx_delivery_persons_deleted_at` (`deleted_at`),
  CONSTRAINT `fk_delivery_persons_deleted_by` FOREIGN KEY (`deleted_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CALL sp_add_col('orders', 'collage_urls', 'LONGTEXT NULL');
CALL sp_add_col('orders', 'delivery_person_id', 'VARCHAR(64) NULL');
CALL sp_add_col('orders', 'delivery_person_name', 'VARCHAR(255) NULL');
CALL sp_add_col('orders', 'delivery_person_shipping_cost', 'DECIMAL(12,2) NOT NULL DEFAULT 0.00');
CALL sp_add_col('orders', 'delivery_person_shipping_expense_recorded', 'TINYINT(1) NOT NULL DEFAULT 0');
CALL sp_add_col('orders', 'delivery_person_shipping_expense_transaction_id', 'VARCHAR(64) NULL');
CALL sp_add_col('orders', 'repair_processing_at', 'DATETIME NULL');
CALL sp_add_col('orders', 'repair_picked_at', 'DATETIME NULL');
CALL sp_add_col('orders', 'repair_delivered_at', 'DATETIME NULL');
CALL sp_add_col('orders', 'repair_cancelled_at', 'DATETIME NULL');
CALL sp_add_col('orders', 'repair_returned_at', 'DATETIME NULL');

CALL sp_create_idx('orders', 'idx_orders_delivery_person_id', '`delivery_person_id`');

CALL sp_create_idx('orders', 'idx_orders_repair_processing_at', '`repair_processing_at`');

CALL sp_create_idx('orders', 'idx_orders_repair_picked_at', '`repair_picked_at`');

CALL sp_create_idx('orders', 'idx_orders_repair_delivered_at', '`repair_delivered_at`');

CALL sp_create_idx('orders', 'idx_orders_repair_cancelled_at', '`repair_cancelled_at`');

CALL sp_create_idx('orders', 'idx_orders_repair_returned_at', '`repair_returned_at`');

-- Migration: 2026-10-11_external_api_keys.sql
CREATE TABLE IF NOT EXISTS external_api_keys (
  id VARCHAR(64) NOT NULL,
  label VARCHAR(100) NOT NULL,
  key_prefix VARCHAR(32) NOT NULL,
  key_hash CHAR(64) NOT NULL,
  created_by VARCHAR(64) NULL,
  scopes JSON NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  expires_at DATETIME NULL,
  revoked_at DATETIME NULL,
  last_used_at DATETIME NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_external_api_keys_prefix (key_prefix),
  KEY idx_external_api_keys_creator (created_by, revoked_at),
  KEY idx_external_api_keys_expiry (expires_at, revoked_at),
  CONSTRAINT fk_external_api_keys_creator FOREIGN KEY (created_by) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Migration: 2026-10-11_external_api_rate_limits.sql
CALL sp_add_col('external_api_keys', 'rate_window_started_at', 'DATETIME NULL');
CALL sp_add_col('external_api_keys', 'rate_count', 'INT UNSIGNED NOT NULL DEFAULT 0');

CREATE TABLE IF NOT EXISTS external_api_request_logs (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  key_id VARCHAR(64) NULL,
  resource VARCHAR(32) NOT NULL,
  request_method VARCHAR(10) NOT NULL,
  response_status SMALLINT UNSIGNED NOT NULL,
  occurred_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_external_api_request_logs_key_time (key_id, occurred_at),
  KEY idx_external_api_request_logs_time_status (occurred_at, response_status),
  CONSTRAINT fk_external_api_request_logs_key FOREIGN KEY (key_id) REFERENCES external_api_keys (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Migration: 2026-10-14_report_query_indexes.sql
CALL sp_create_idx('transactions', 'idx_transactions_report_period', 'deleted_at, type, date');

-- Migration: 2026-10-18_sofa_cover_product_pricing.sql
CALL sp_add_col('products', 'sofa_cover_pricing', 'LONGTEXT NULL');

-- Migration: 2026-10-24_courier_webhook_idempotency_key.sql
CALL sp_add_col('courier_webhook_events', 'idempotency_key', 'VARCHAR(255) NULL');

-- Migration: 2026-10-30_fractional_product_stock.sql
CALL sp_modify_col('products', 'stock', 'DECIMAL(12,3) NOT NULL DEFAULT 0.000');

-- Migration: 2026-10-30_wallet_percentage_delivery_person_payroll.sql
CALL sp_add_col('users', 'unit_amount_type', 'VARCHAR(16) NULL DEFAULT ''amount''');

CALL sp_add_col('payroll_settings', 'unit_amount_type', 'VARCHAR(16) NOT NULL DEFAULT ''amount''');

CREATE TABLE IF NOT EXISTS delivery_person_payments (
  id VARCHAR(64) NOT NULL,
  delivery_person_id VARCHAR(64) NOT NULL,
  period_start DATE NOT NULL,
  period_end DATE NOT NULL,
  period_kind VARCHAR(16) NOT NULL,
  period_label VARCHAR(255) NOT NULL,
  order_count_snapshot INT NOT NULL DEFAULT 0,
  base_amount_snapshot DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  bonus_amount DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  deduction_amount DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  amount_snapshot DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  is_partial TINYINT(1) NOT NULL DEFAULT 0,
  transaction_id VARCHAR(64) NULL,
  account_id VARCHAR(64) NULL,
  payment_method VARCHAR(255) NULL,
  category_id VARCHAR(64) NULL,
  paid_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  paid_by VARCHAR(64) NOT NULL,
  note TEXT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_delivery_person_payments_person_period (delivery_person_id, period_start, period_end),
  KEY idx_delivery_person_payments_paid_at (paid_at),
  UNIQUE KEY uq_delivery_person_payments_transaction (transaction_id),
  CONSTRAINT fk_delivery_person_payments_person FOREIGN KEY (delivery_person_id) REFERENCES delivery_persons (id) ON DELETE CASCADE,
  CONSTRAINT fk_delivery_person_payments_transaction FOREIGN KEY (transaction_id) REFERENCES transactions (id) ON DELETE SET NULL,
  CONSTRAINT fk_delivery_person_payments_account FOREIGN KEY (account_id) REFERENCES accounts (id) ON DELETE RESTRICT,
  CONSTRAINT fk_delivery_person_payments_category FOREIGN KEY (category_id) REFERENCES categories (id) ON DELETE RESTRICT,
  CONSTRAINT fk_delivery_person_payments_paid_by FOREIGN KEY (paid_by) REFERENCES users (id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Migration: 2026-11-06_delivery_person_payroll_credits.sql
-- Add auditable, transaction-free delivery person payroll credits.
CALL sp_add_col('delivery_person_payments', 'credit_amount_snapshot', 'DECIMAL(12,2) NOT NULL DEFAULT 0.00');

CREATE TABLE IF NOT EXISTS delivery_person_payroll_credits (
  id VARCHAR(64) NOT NULL,
  delivery_person_id VARCHAR(64) NOT NULL,
  amount DECIMAL(12,2) NOT NULL,
  note TEXT NULL,
  created_by VARCHAR(64) NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_delivery_person_payroll_credits_person_created (delivery_person_id, created_at),
  KEY idx_delivery_person_payroll_credits_created_by (created_by),
  CONSTRAINT fk_delivery_person_payroll_credits_person FOREIGN KEY (delivery_person_id) REFERENCES delivery_persons (id) ON DELETE CASCADE,
  CONSTRAINT fk_delivery_person_payroll_credits_created_by FOREIGN KEY (created_by) REFERENCES users (id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Migration: 2026-11-30_general_business_order_collages.sql
CALL sp_add_col('invoice_settings', 'enable_order_collages', 'TINYINT(1) NOT NULL DEFAULT 0');

-- Migration: 2026-11-30_order_draft_status_healing.sql
-- Skipped data-mutating statement from 2026-11-30_order_draft_status_healing.sql.

-- Skipped data-mutating statement from 2026-11-30_order_draft_status_healing.sql.

-- Migration: 2026-12-03_capability_subscriptions.sql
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

CALL sp_add_col('service_subscription_settings', 'plan_name', 'VARCHAR(255) NULL');
CALL sp_add_col('service_subscription_settings', 'billing_interval', 'VARCHAR(32) NULL');
CALL sp_add_col('service_subscription_settings', 'subscription_status', 'VARCHAR(64) NOT NULL DEFAULT ''unconfigured''');
CALL sp_add_col('service_subscription_settings', 'current_period_end', 'DATETIME NULL');

CALL sp_add_col('service_subscription_payments', 'local_reference', 'VARCHAR(255) NULL');
CALL sp_add_col('service_subscription_payments', 'gateway_payment_id', 'VARCHAR(255) NULL');
CALL sp_add_col('service_subscription_payments', 'gateway_name', 'VARCHAR(64) NULL');
CALL sp_add_col('service_subscription_payments', 'billing_interval', 'VARCHAR(32) NULL');
CALL sp_add_col('service_subscription_payments', 'invoice_url', 'VARCHAR(500) NULL');
CALL sp_add_col('service_subscription_payments', 'raw_payload', 'LONGTEXT NULL');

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

-- Migration: 2026-12-03_remove_legacy_licensing.sql
CALL sp_drop_col('app_capability_settings', 'client_name');
CALL sp_drop_col('app_capability_settings', 'license_key');
CALL sp_drop_col('app_capability_settings', 'license_api_url');
CALL sp_drop_col('app_capability_settings', 'license_owner_token');
CALL sp_drop_col('app_capability_settings', 'tier_key');
CALL sp_drop_col('app_capability_settings', 'plan_name');
CALL sp_drop_col('app_capability_settings', 'license_status');
CALL sp_drop_col('app_capability_settings', 'renewal_date');
CALL sp_drop_col('app_capability_settings', 'override_enabled');
CALL sp_drop_col('app_capability_settings', 'available_tiers');
CALL sp_drop_col('app_capability_settings', 'pricing_metadata');
CALL sp_drop_col('app_capability_settings', 'last_synced_at');
CALL sp_drop_col('app_capability_settings', 'last_sync_status');
CALL sp_drop_col('app_capability_settings', 'last_sync_message');
CALL sp_drop_col('app_capability_settings', 'sync_grace_until');
CALL sp_drop_col('app_capability_settings', 'webhook_url');
CALL sp_drop_col('app_capability_settings', 'webhook_secret');

-- Migration: 2026-12-04_tenant_plan_checkout.sql
CALL sp_add_col('service_subscription_payments', 'platform_plan_id', 'VARCHAR(64) NULL');

-- Migration: 2026-12-05_order_status_changed_at.sql
CALL sp_add_col('orders', 'status_changed_at', 'DATETIME NULL');

CALL sp_create_idx('orders', 'idx_orders_deleted_status_changed_at', '`deleted_at`, `status_changed_at`, `status`');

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

-- Migration: 2026-12-09_message_reactions_by_actor.sql
CALL sp_add_col('messenger_messages', 'page_reaction', 'VARCHAR(64) NULL AFTER reaction_actor');

-- Migration: 2026-12-10_customer_handling_ai_workspace.sql
-- MamePilot tenant-scoped AI customer-handling workspace tables.
-- Parent authentication, channels, inbox, products, customers, and orders remain MamePilot-owned.
CREATE TABLE IF NOT EXISTS ch_workspace_settings (
  id VARCHAR(36) NOT NULL PRIMARY KEY,
  business_name VARCHAR(160) NOT NULL,
  currency_code VARCHAR(8) NOT NULL DEFAULT 'BDT',
  price_per_message DECIMAL(18,4) NOT NULL DEFAULT 0,
  wallet_balance DECIMAL(18,4) NOT NULL DEFAULT 0,
  status ENUM('active','suspended') NOT NULL DEFAULT 'active',
  primary_model VARCHAR(64) NULL,
  timezone VARCHAR(64) NOT NULL DEFAULT 'Asia/Dhaka',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ch_currencies (
  id                     VARCHAR(36) PRIMARY KEY,
  code                   VARCHAR(8) NOT NULL UNIQUE,
  name                   VARCHAR(80) NOT NULL,
  symbol                 VARCHAR(12) NOT NULL,
  symbol_position        ENUM('before','after') NOT NULL DEFAULT 'before',
  symbol_spacing         TINYINT(1) NOT NULL DEFAULT 1,
  exchange_rate_from_usd DECIMAL(18,8) NOT NULL DEFAULT 1,
  decimal_places         TINYINT UNSIGNED NOT NULL DEFAULT 2,
  thousands_separator    VARCHAR(4) NOT NULL DEFAULT ',',
  decimal_separator      VARCHAR(4) NOT NULL DEFAULT '.',
  is_platform_default    TINYINT(1) NOT NULL DEFAULT 0,
  is_active              TINYINT(1) NOT NULL DEFAULT 1,
  description            VARCHAR(255) NULL,
  created_at             DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ch_ai_provider_models (
  id                          VARCHAR(36) PRIMARY KEY,
  model_id                    VARCHAR(96) NOT NULL UNIQUE,
  display_name                VARCHAR(120) NOT NULL,
  provider                    ENUM('Google Gemini','OpenAI','OpenRouter','Anthropic','Groq / Llama','Ollama Dedicated') NOT NULL,
  reasoning_enabled           TINYINT(1) NOT NULL DEFAULT 0,
  api_key                     TEXT NULL,           -- encrypted at rest in prod
  endpoint_url                VARCHAR(255) NULL,
  capabilities                JSON NOT NULL,
  cost_per_million_input_usd  DECIMAL(12,6) NOT NULL DEFAULT 0,
  cost_per_million_output_usd DECIMAL(12,6) NOT NULL DEFAULT 0,
  context_window_tokens       INT UNSIGNED NOT NULL DEFAULT 0,
  max_output_tokens           INT UNSIGNED NOT NULL DEFAULT 0,
  latency_p95_ms              INT UNSIGNED NOT NULL DEFAULT 0,
  error_rate_24h_percent      DECIMAL(5,2) NOT NULL DEFAULT 0,
  status                      ENUM('active','degraded','disabled') NOT NULL DEFAULT 'active',
  is_default                  TINYINT(1) NOT NULL DEFAULT 0,
  is_fallback                 TINYINT(1) NOT NULL DEFAULT 0,
  created_at                  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ch_global_pipeline_layers (
  id                       VARCHAR(36) PRIMARY KEY,
  layer_type               ENUM('intent_classification','image_processing','voice_processing','knowledge_retrieval','final_generation') NOT NULL,
  layer_order              TINYINT UNSIGNED NOT NULL,
  title                    VARCHAR(120) NOT NULL,
  subtitle                 VARCHAR(160) NULL,
  description              TEXT NULL,
  default_model_id         VARCHAR(96) NOT NULL,
  default_fallback_model_id VARCHAR(96) NULL,
  default_temperature      DECIMAL(4,2) NOT NULL DEFAULT 0.30,
  default_max_tokens       INT UNSIGNED NOT NULL DEFAULT 1024,
  system_prompt            MEDIUMTEXT NULL,
  guidance_notes           TEXT NULL,
  input_description        TEXT NULL,
  output_description       TEXT NULL,
  is_mandatory             TINYINT(1) NOT NULL DEFAULT 0,
  is_active_globally       TINYINT(1) NOT NULL DEFAULT 1,
  updated_at               DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_gpl_type (layer_type)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ch_plans (
  tier                     ENUM('starter','growth','pro','enterprise') PRIMARY KEY,
  display_name             VARCHAR(80) NOT NULL,
  price_monthly_usd        DECIMAL(12,2) NOT NULL,
  price_monthly_bdt        DECIMAL(18,2) NOT NULL,
  conversations_allowance  INT UNSIGNED NOT NULL,
  messages_allowance       INT UNSIGNED NOT NULL,
  team_seats_allowance     INT UNSIGNED NOT NULL,
  channels_allowance       INT UNSIGNED NOT NULL,
  retention_days           INT UNSIGNED NOT NULL,
  features                 JSON NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ch_tenant_plans (
  tenant_id   VARCHAR(36) PRIMARY KEY,
  tier        ENUM('starter','growth','pro','enterprise') NOT NULL DEFAULT 'starter',
  started_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT ch_fk_tp_tenant FOREIGN KEY (tenant_id) REFERENCES ch_workspace_settings(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ch_wallet_transactions (
  id           VARCHAR(36) PRIMARY KEY,
  tenant_id    VARCHAR(36) NOT NULL,
  type         ENUM('topup','charge','refund','adjustment') NOT NULL,
  amount       DECIMAL(18,4) NOT NULL,
  currency     VARCHAR(8) NOT NULL DEFAULT 'BDT',
  amount_usd   DECIMAL(18,4) NOT NULL DEFAULT 0,
  gateway      VARCHAR(60) NULL,
  reference    VARCHAR(120) NULL,
  description  VARCHAR(255) NULL,
  status       ENUM('pending','completed','failed') NOT NULL DEFAULT 'completed',
  created_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_wallet_tenant (tenant_id, created_at),
  CONSTRAINT ch_fk_wallet_tenant FOREIGN KEY (tenant_id) REFERENCES ch_workspace_settings(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ch_customers (
  id             VARCHAR(36) PRIMARY KEY,
  customer_number VARCHAR(32) NULL,
  tenant_id      VARCHAR(36) NOT NULL,
  name           VARCHAR(160) NOT NULL,
  phone          VARCHAR(32) NULL COMMENT 'Canonical phone used for tenant-scoped customer identity',
    phone_key      VARCHAR(32) NULL COMMENT 'Legacy normalized-phone helper; new writes do not use it',
  email          VARCHAR(160) NULL,
  city           VARCHAR(120) NULL,
    delivery_address TEXT NULL,
  external_id    VARCHAR(96) NOT NULL COMMENT 'External channel identity; distinct from the customer phone',
  channel        ENUM('whatsapp','messenger') NOT NULL DEFAULT 'whatsapp',
  language       VARCHAR(24) NOT NULL DEFAULT 'Bangla',
  memory_notes   TEXT NULL,
  total_orders   INT UNSIGNED NOT NULL DEFAULT 0,
  total_spent    DECIMAL(18,2) NOT NULL DEFAULT 0,
  tags           JSON NULL,
  created_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  last_active_at DATETIME NULL,
  UNIQUE KEY uq_cust_tenant_ext (tenant_id, external_id),
  INDEX idx_cust_tenant_phone (tenant_id, phone),
  CONSTRAINT ch_fk_cust_tenant FOREIGN KEY (tenant_id) REFERENCES ch_workspace_settings(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ch_customer_orders (
  id                VARCHAR(36) PRIMARY KEY,
  order_number      VARCHAR(32) NULL,
  tenant_id         VARCHAR(36) NOT NULL,
  customer_id       VARCHAR(36) NOT NULL,
  external_order_id VARCHAR(64) NOT NULL,
  items             VARCHAR(255) NOT NULL,
  amount            DECIMAL(18,2) NOT NULL,
    product_id        VARCHAR(36) NULL,
    quantity          INT UNSIGNED NULL,
    subtotal          DECIMAL(18,2) NULL,
    shipping_cost     DECIMAL(18,2) NULL,
    total_amount      DECIMAL(18,2) NULL,
    delivery_address  TEXT NULL,
    timezone          VARCHAR(64) NULL,
    currency_code     VARCHAR(8) NULL,
    idempotency_key   VARCHAR(96) NULL,
  status            VARCHAR(40) NOT NULL,
  ordered_at        DATETIME NOT NULL,
  INDEX idx_co_customer (customer_id, ordered_at),
  CONSTRAINT ch_fk_co_customer FOREIGN KEY (customer_id) REFERENCES ch_customers(id) ON DELETE CASCADE,
  CONSTRAINT ch_fk_co_tenant FOREIGN KEY (tenant_id) REFERENCES ch_workspace_settings(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CALL sp_create_unique_idx('ch_customers', 'uq_customers_tenant_phone_key', 'tenant_id, phone_key');

CALL sp_create_unique_idx('ch_customers', 'uq_customers_tenant_phone', 'tenant_id, phone');

CALL sp_create_unique_idx('ch_customers', 'uq_customers_tenant_number', 'tenant_id, customer_number');

CALL sp_create_unique_idx('ch_customer_orders', 'uq_orders_tenant_number', 'tenant_id, order_number');

CALL sp_create_unique_idx('ch_customer_orders', 'uq_orders_tenant_idempotency', 'tenant_id, idempotency_key');

CALL sp_create_idx('ch_customer_orders', 'idx_orders_tenant_ordered', 'tenant_id, ordered_at');

CREATE TABLE IF NOT EXISTS ch_customer_order_items (
  id VARCHAR(36) PRIMARY KEY,
  tenant_id VARCHAR(36) NOT NULL,
  order_id VARCHAR(36) NOT NULL,
  product_id VARCHAR(36) NOT NULL,
  product_name_snapshot VARCHAR(255) NOT NULL,
  quantity INT UNSIGNED NOT NULL,
  unit_price DECIMAL(18,2) NOT NULL,
  line_total DECIMAL(18,2) NOT NULL,
  currency_code VARCHAR(8) NULL,
  created_at DATETIME NOT NULL,
  INDEX idx_order_items_tenant_order (tenant_id, order_id),
  CONSTRAINT ch_fk_order_items_tenant FOREIGN KEY (tenant_id) REFERENCES ch_workspace_settings(id) ON DELETE CASCADE,
  CONSTRAINT ch_fk_order_items_order FOREIGN KEY (order_id) REFERENCES ch_customer_orders(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ch_mamepilot_record_links (
  tenant_id VARCHAR(36) NOT NULL,
  resource_type ENUM('customer','order') NOT NULL,
  local_id VARCHAR(36) NOT NULL,
  external_id VARCHAR(191) NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (tenant_id, resource_type, local_id),
  UNIQUE KEY uq_mamepilot_external (tenant_id, resource_type, external_id),
  CONSTRAINT ch_fk_mamepilot_link_tenant FOREIGN KEY (tenant_id) REFERENCES ch_workspace_settings(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ch_customer_order_updates (
  id VARCHAR(36) PRIMARY KEY,
  tenant_id VARCHAR(36) NOT NULL,
  order_id VARCHAR(36) NOT NULL,
  idempotency_key VARCHAR(96) NOT NULL,
  changes TEXT NOT NULL,
  created_at DATETIME NOT NULL,
  UNIQUE KEY uq_order_updates_tenant_idempotency (tenant_id, idempotency_key),
  INDEX idx_order_updates_tenant_order (tenant_id, order_id),
  CONSTRAINT ch_fk_order_updates_tenant FOREIGN KEY (tenant_id) REFERENCES ch_workspace_settings(id) ON DELETE CASCADE,
  CONSTRAINT ch_fk_order_updates_order FOREIGN KEY (order_id) REFERENCES ch_customer_orders(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ch_conversations (
  id                   VARCHAR(36) PRIMARY KEY,
  tenant_id            VARCHAR(36) NOT NULL,
  customer_id          VARCHAR(36) NOT NULL,
  channel              ENUM('whatsapp','messenger') NOT NULL,
  status               ENUM('needs_human','ai_handling','waiting','resolved') NOT NULL DEFAULT 'ai_handling',
  assigned_staff_id    VARCHAR(36) NULL,
  assigned_team_id     VARCHAR(36) NULL,
  priority             ENUM('urgent','high','medium','low') NOT NULL DEFAULT 'medium',
  ai_status            ENUM('active','paused','human_controlled') NOT NULL DEFAULT 'active',
  handover_reason      VARCHAR(255) NULL,
  unread_count         INT UNSIGNED NOT NULL DEFAULT 0,
  tags                 JSON NULL,
  last_message_preview VARCHAR(255) NULL,
  last_message_at      DATETIME NULL,
  first_response_at    DATETIME NULL,
  resolved_at          DATETIME NULL,
  summary              TEXT NULL,
  ai_processing_token  VARCHAR(64) NULL,
  ai_processing_started_at DATETIME NULL,
  created_at           DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_conv_tenant_last (tenant_id, last_message_at),
  INDEX idx_conv_tenant_status (tenant_id, status),
  INDEX idx_conv_staff (assigned_staff_id),
  INDEX idx_conv_customer (customer_id),
  CONSTRAINT ch_fk_conv_tenant FOREIGN KEY (tenant_id) REFERENCES ch_workspace_settings(id) ON DELETE CASCADE,
  CONSTRAINT ch_fk_conv_customer FOREIGN KEY (customer_id) REFERENCES ch_customers(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ch_messages (
  id                 VARCHAR(36) PRIMARY KEY,
  tenant_id          VARCHAR(36) NOT NULL,
  conversation_id    VARCHAR(36) NOT NULL,
  sender             ENUM('customer','ai','staff','system') NOT NULL,
  sender_name        VARCHAR(120) NOT NULL,
  sender_user_id     VARCHAR(36) NULL,
  text               MEDIUMTEXT NOT NULL,
  delivery_state     ENUM('sent','delivered','read','failed') NULL,
  is_internal_note   TINYINT(1) NOT NULL DEFAULT 0,
  system_event_type  ENUM('takeover','release','pause','assigned','priority_change','tag_added') NULL,
  ai_confidence      DECIMAL(5,2) NULL,
  ai_status_decision ENUM('send','clarify','handoff') NULL,
  ai_correction_note TEXT NULL,
  ai_prevented       TINYINT(1) NOT NULL DEFAULT 0,
  external_message_id VARCHAR(96) NULL,
  created_at         DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_msg_external (external_message_id),
  INDEX idx_msg_conv_created (conversation_id, created_at),
  INDEX idx_msg_tenant_created (tenant_id, created_at),
  CONSTRAINT ch_fk_msg_conv FOREIGN KEY (conversation_id) REFERENCES ch_conversations(id) ON DELETE CASCADE,
  CONSTRAINT ch_fk_msg_tenant FOREIGN KEY (tenant_id) REFERENCES ch_workspace_settings(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ch_message_attachments (
  id          VARCHAR(36) PRIMARY KEY,
  message_id  VARCHAR(36) NOT NULL,
  tenant_id   VARCHAR(36) NOT NULL,
  type        ENUM('image','audio','file') NOT NULL,
  url         VARCHAR(255) NOT NULL,
  name        VARCHAR(200) NOT NULL,
  size        VARCHAR(32) NULL,
  duration    VARCHAR(32) NULL,
  thumbnail   VARCHAR(255) NULL,
  insights    JSON NULL,                       -- transcription / extracted text / matched product
  created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_att_message (message_id),
  CONSTRAINT ch_fk_att_message FOREIGN KEY (message_id) REFERENCES ch_messages(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ch_message_sources (
  id         VARCHAR(36) PRIMARY KEY,
  message_id VARCHAR(36) NOT NULL,
  source_id  VARCHAR(36) NULL,
  source_type VARCHAR(40) NOT NULL DEFAULT 'knowledge',
  title      VARCHAR(200) NOT NULL,
  snippet    TEXT NULL,
  score      DECIMAL(6,4) NOT NULL DEFAULT 0,
  INDEX idx_src_message (message_id),
  CONSTRAINT ch_fk_src_message FOREIGN KEY (message_id) REFERENCES ch_messages(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ch_failed_cases (
  id            VARCHAR(36) PRIMARY KEY,
  tenant_id     VARCHAR(36) NOT NULL,
  conversation_id VARCHAR(36) NULL,
  customer_name VARCHAR(160) NULL,
  channel       ENUM('messenger','whatsapp') NOT NULL DEFAULT 'whatsapp',
  snippet       VARCHAR(255) NULL,
  reason        VARCHAR(255) NULL,
  confidence    DECIMAL(5,2) NOT NULL DEFAULT 0,
  status        ENUM('needs_attention','unresolved','failed_audio') NOT NULL DEFAULT 'needs_attention',
  created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_fc_tenant_created (tenant_id, created_at),
  CONSTRAINT ch_fk_fc_tenant FOREIGN KEY (tenant_id) REFERENCES ch_workspace_settings(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ch_activity_logs (
  id          VARCHAR(36) PRIMARY KEY,
  tenant_id   VARCHAR(36) NOT NULL,
  type        ENUM('staff_takeover','knowledge_update','connection_event','rule_triggered','system_notice') NOT NULL,
  title       VARCHAR(200) NOT NULL,
  description VARCHAR(255) NULL,
  actor       VARCHAR(120) NULL,
  created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_al_tenant_created (tenant_id, created_at),
  CONSTRAINT ch_fk_al_tenant FOREIGN KEY (tenant_id) REFERENCES ch_workspace_settings(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ch_knowledge_sources (
  id                  VARCHAR(36) PRIMARY KEY,
  tenant_id           VARCHAR(36) NOT NULL,
  name                VARCHAR(160) NOT NULL,
  type                ENUM('website','document','faq','catalogue','manual','sheets') NOT NULL,
  status              ENUM('ready','processing','queued','failed','outdated') NOT NULL DEFAULT 'queued',
  source_url          VARCHAR(255) NULL,
  origin_details      VARCHAR(255) NULL,
  source_content      LONGTEXT NULL,
  error_reason        VARCHAR(255) NULL,
  chunks_count        INT UNSIGNED NOT NULL DEFAULT 0,
  is_active           TINYINT(1) NOT NULL DEFAULT 1,
  last_indexed        DATETIME NULL,
  last_content_update DATETIME NULL,
  created_at          DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_ks_tenant (tenant_id, status),
  CONSTRAINT ch_fk_ks_tenant FOREIGN KEY (tenant_id) REFERENCES ch_workspace_settings(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ch_knowledge_chunks (
  id           VARCHAR(64) PRIMARY KEY,
  tenant_id    VARCHAR(36) NOT NULL,
  source_id    VARCHAR(36) NOT NULL,
  chunk_index  INT UNSIGNED NOT NULL DEFAULT 0,
  title        VARCHAR(200) NULL,
  chunk_text   MEDIUMTEXT NOT NULL,
  embedding    MEDIUMTEXT NULL,                  -- JSON float array
  tokens       INT UNSIGNED NOT NULL DEFAULT 0,
  created_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_kc_tenant (tenant_id),
  INDEX idx_kc_source (source_id),
  CONSTRAINT ch_fk_kc_source FOREIGN KEY (source_id) REFERENCES ch_knowledge_sources(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ch_faqs (
  id                    VARCHAR(36) PRIMARY KEY,
  tenant_id             VARCHAR(36) NOT NULL,
  question              VARCHAR(255) NOT NULL,
  alternative_questions JSON NULL,
  approved_answer       MEDIUMTEXT NOT NULL,
  category              VARCHAR(80) NULL,
  applicable_channel    ENUM('All','WhatsApp','Messenger','Website') NOT NULL DEFAULT 'All',
  language              ENUM('Bangla','English','Mixed') NOT NULL DEFAULT 'Bangla',
  status                ENUM('Published','Draft','Archived') NOT NULL DEFAULT 'Draft',
  priority              INT NOT NULL DEFAULT 5,
  review_date           DATE NULL,
  internal_notes        TEXT NULL,
  created_at            DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_faq_tenant (tenant_id, status),
  CONSTRAINT ch_fk_faq_tenant FOREIGN KEY (tenant_id) REFERENCES ch_workspace_settings(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ch_business_policies (
  id                  VARCHAR(36) PRIMARY KEY,
  tenant_id           VARCHAR(36) NOT NULL,
  name                VARCHAR(160) NOT NULL,
  category            VARCHAR(80) NOT NULL,
  full_text           MEDIUMTEXT NOT NULL,
  rules_and_exceptions JSON NULL,
  effective_date      DATE NULL,
  permanent           TINYINT(1) NOT NULL DEFAULT 0,
  review_date         DATE NULL,
  publication_status  ENUM('Published','Draft','Under Review') NOT NULL DEFAULT 'Draft',
  approval_status     ENUM('Approved','Pending Approval') NOT NULL DEFAULT 'Pending Approval',
  version             VARCHAR(16) NOT NULL DEFAULT '1.0',
  last_approved_by    VARCHAR(120) NULL,
  created_at          DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at          DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  INDEX idx_bp_tenant (tenant_id, publication_status),
  CONSTRAINT ch_fk_bp_tenant FOREIGN KEY (tenant_id) REFERENCES ch_workspace_settings(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ch_products (
  id                   VARCHAR(36) PRIMARY KEY,
  tenant_id            VARCHAR(36) NOT NULL,
  mamepilot_product_id VARCHAR(191) NULL,
  sku                  VARCHAR(64) NOT NULL,
  name                 VARCHAR(200) NOT NULL,
  description          TEXT NULL,
  category             VARCHAR(80) NULL,
  variants             JSON NULL,
  price                DECIMAL(18,2) NOT NULL DEFAULT 0,
  currency             VARCHAR(8) NOT NULL DEFAULT 'BDT',
  discounted_price     DECIMAL(18,2) NULL,
  inventory_status     ENUM('In Stock','Low Stock','Out of Stock','Live API Verified') NOT NULL DEFAULT 'In Stock',
  stock_count          INT NOT NULL DEFAULT 0,
  image_url            LONGTEXT NULL,
  image_urls           JSON NULL,
  image_description    LONGTEXT NULL,
  shipping_restrictions VARCHAR(255) NULL,
  warranty_info        VARCHAR(255) NULL,
  product_url          VARCHAR(255) NULL,
  is_active            TINYINT(1) NOT NULL DEFAULT 1,
  created_at           DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_prod_tenant_sku (tenant_id, sku),
  UNIQUE KEY uq_product_mamepilot (tenant_id, mamepilot_product_id),
  INDEX idx_prod_tenant_active (tenant_id, is_active),
  CONSTRAINT ch_fk_prod_tenant FOREIGN KEY (tenant_id) REFERENCES ch_workspace_settings(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ch_training_jobs (
  id                  VARCHAR(36) PRIMARY KEY,
  tenant_id           VARCHAR(36) NOT NULL,
  source_id           VARCHAR(36) NULL,
  source_name         VARCHAR(160) NULL,
  job_type            ENUM('Initial Indexing','Re-index','Scheduled Sync','Chunk Embeddings') NOT NULL,
  status              ENUM('queued','running','completed','failed','cancelled') NOT NULL DEFAULT 'queued',
  documents_processed INT UNSIGNED NOT NULL DEFAULT 0,
  total_documents     INT UNSIGNED NOT NULL DEFAULT 0,
  records_skipped     INT UNSIGNED NOT NULL DEFAULT 0,
  duration_ms         INT UNSIGNED NOT NULL DEFAULT 0,
  started_at          DATETIME NULL,
  finished_at         DATETIME NULL,
  error_message       VARCHAR(255) NULL,
  created_at          DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_tj_tenant_created (tenant_id, created_at),
  CONSTRAINT ch_fk_tj_tenant FOREIGN KEY (tenant_id) REFERENCES ch_workspace_settings(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ch_test_cases (
  id                VARCHAR(36) PRIMARY KEY,
  tenant_id         VARCHAR(36) NOT NULL,
  question          TEXT NOT NULL,
  draft_answer      TEXT NULL,
  retrieved_sources JSON NULL,
  is_grounded       TINYINT(1) NOT NULL DEFAULT 0,
  expected_answer   TEXT NULL,
  verdict           ENUM('correct','incorrect','incomplete','untested') NOT NULL DEFAULT 'untested',
  tested_at         DATETIME NULL,
  created_at        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_tc_tenant (tenant_id),
  CONSTRAINT ch_fk_tc_tenant FOREIGN KEY (tenant_id) REFERENCES ch_workspace_settings(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ch_brand_identity (
  tenant_id            VARCHAR(36) PRIMARY KEY,
  tagline              VARCHAR(255) NULL,
  brand_voice          TEXT NULL,
  tone_pillars         JSON NULL,
  preferred_terms      JSON NULL,
  forbidden_terms      JSON NULL,
  greeting_convention  VARCHAR(255) NULL,
  cultural_nuances     TEXT NULL,
  last_updated         DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  CONSTRAINT ch_fk_brand_tenant FOREIGN KEY (tenant_id) REFERENCES ch_workspace_settings(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ch_agent_config_versions (
  id              VARCHAR(36) PRIMARY KEY,
  tenant_id       VARCHAR(36) NOT NULL,
  version         VARCHAR(16) NOT NULL,
  status          ENUM('draft','published','archived') NOT NULL DEFAULT 'draft',
  mode            ENUM('disabled','suggestion','automatic','restricted_automatic') NOT NULL DEFAULT 'automatic',
  summary         VARCHAR(255) NULL,
  identity        JSON NULL,
  instructions    JSON NULL,
  behavior        JSON NULL,
  response_rules  JSON NULL,
  published_at    DATETIME NULL,
  published_by    VARCHAR(120) NULL,
  created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_acv_tenant_version (tenant_id, version),
  INDEX idx_acv_tenant (tenant_id, status),
  CONSTRAINT ch_fk_acv_tenant FOREIGN KEY (tenant_id) REFERENCES ch_workspace_settings(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ch_handover_rules (
  id                        VARCHAR(36) PRIMARY KEY,
  tenant_id                 VARCHAR(36) NOT NULL,
  name                      VARCHAR(160) NOT NULL,
  description               VARCHAR(255) NULL,
  trigger_type              ENUM('customer_request','sentiment_frustration','missing_knowledge','refund_exception','payment_conflict','legal_privacy','low_confidence') NOT NULL,
  priority                  ENUM('urgent','high','medium','low') NOT NULL DEFAULT 'medium',
  destination_team          VARCHAR(80) NOT NULL,
  handover_message          TEXT NULL,
  notification_channels     JSON NULL,
  pause_ai_immediately      TINYINT(1) NOT NULL DEFAULT 1,
  require_explicit_resume   TINYINT(1) NOT NULL DEFAULT 0,
  confidence_threshold_percent TINYINT UNSIGNED NULL,
  is_active                 TINYINT(1) NOT NULL DEFAULT 1,
  created_at                DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_hr_tenant (tenant_id, is_active),
  CONSTRAINT ch_fk_hr_tenant FOREIGN KEY (tenant_id) REFERENCES ch_workspace_settings(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ch_quick_templates (
  id               VARCHAR(36) PRIMARY KEY,
  tenant_id        VARCHAR(36) NOT NULL,
  trigger_keyword  VARCHAR(80) NOT NULL,
  template_text    TEXT NOT NULL,
  created_at       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_qt_tenant (tenant_id),
  CONSTRAINT ch_fk_qt_tenant FOREIGN KEY (tenant_id) REFERENCES ch_workspace_settings(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ch_tenant_pipeline_config (
  tenant_id          VARCHAR(36) PRIMARY KEY,
  routing_strategy   ENUM('sequential','conditional_branch','adaptive') NOT NULL DEFAULT 'sequential',
  cost_control_mode  TINYINT(1) NOT NULL DEFAULT 0,
  updated_at         DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  CONSTRAINT ch_fk_tpc_tenant FOREIGN KEY (tenant_id) REFERENCES ch_workspace_settings(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ch_tenant_pipeline_layers (
  id                 VARCHAR(36) PRIMARY KEY,
  tenant_id          VARCHAR(36) NOT NULL,
  layer_type         ENUM('intent_classification','image_processing','voice_processing','knowledge_retrieval','final_generation') NOT NULL,
  layer_order        TINYINT UNSIGNED NOT NULL,
  title              VARCHAR(120) NOT NULL,
  subtitle           VARCHAR(160) NULL,
  description        TEXT NULL,
  selected_model_id  VARCHAR(96) NOT NULL,
  fallback_model_id  VARCHAR(96) NULL,
  temperature        DECIMAL(4,2) NOT NULL DEFAULT 0.30,
  max_tokens         INT UNSIGNED NOT NULL DEFAULT 1024,
  system_prompt      MEDIUMTEXT NULL,
  is_enabled         TINYINT(1) NOT NULL DEFAULT 1,
  input_description  TEXT NULL,
  output_description TEXT NULL,
  UNIQUE KEY uq_tpl_tenant_type (tenant_id, layer_type),
  CONSTRAINT ch_fk_tpl_tenant FOREIGN KEY (tenant_id) REFERENCES ch_workspace_settings(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ch_agent_tools (
  id                         VARCHAR(36) PRIMARY KEY,
  tenant_id                  VARCHAR(36) NOT NULL,
  name                       VARCHAR(80) NOT NULL,
  label                      VARCHAR(120) NOT NULL,
  description                TEXT NULL,
  permission_level           ENUM('Read','Limited write','Write','Restricted write','High-impact action') NOT NULL DEFAULT 'Read',
  classification             ENUM('read','limited_write','write','restricted_write','high_impact') NOT NULL DEFAULT 'read',
  required_permissions       JSON NULL,
  timeout_ms                 INT UNSIGNED NOT NULL DEFAULT 5000,
  retry_policy               JSON NULL,
  rate_limit                 JSON NULL,
  approval_requirement       ENUM('autonomous','user_confirmation','human_staff_approval','dual_approval') NOT NULL DEFAULT 'autonomous',
  audit_logging              TINYINT(1) NOT NULL DEFAULT 1,
  input_schema               JSON NULL,
  hardcoded_code_guardrails  JSON NULL,
  success_response_format    JSON NULL,
  failure_response_format    JSON NULL,
  is_enabled                 TINYINT(1) NOT NULL DEFAULT 1,
  created_at                 DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_tool_tenant_name (tenant_id, name),
  CONSTRAINT ch_fk_tool_tenant FOREIGN KEY (tenant_id) REFERENCES ch_workspace_settings(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ch_tenant_agents (
  tenant_id VARCHAR(36) NOT NULL,
  agent_id VARCHAR(80) NOT NULL,
  is_enabled TINYINT(1) NOT NULL DEFAULT 1,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (tenant_id, agent_id),
  CONSTRAINT ch_fk_ta_tenant FOREIGN KEY (tenant_id) REFERENCES ch_workspace_settings(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ch_global_agent_specialists (
  agent_id VARCHAR(80) PRIMARY KEY,
  label VARCHAR(120) NOT NULL,
  description VARCHAR(1200) NOT NULL,
  system_prompt MEDIUMTEXT NOT NULL,
  model_id VARCHAR(96) NULL,
  fallback_model_id VARCHAR(96) NULL,
  temperature DECIMAL(4,2) NOT NULL DEFAULT 0.20,
  max_tokens INT UNSIGNED NOT NULL DEFAULT 512,
  tools JSON NOT NULL,
  settings JSON NOT NULL,
  input_schema JSON NOT NULL,
  output_schema JSON NOT NULL,
  is_enabled TINYINT(1) NOT NULL DEFAULT 1,
  updated_by VARCHAR(36) NULL,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_global_specialists_enabled (is_enabled)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ch_orchestration_runs (
  id VARCHAR(36) PRIMARY KEY,
  tenant_id VARCHAR(36) NOT NULL,
  conversation_id VARCHAR(36) NOT NULL,
  inbound_message_id VARCHAR(36) NULL,
  reply_message_id VARCHAR(36) NULL,
  correlation_id VARCHAR(64) NOT NULL,
  status VARCHAR(24) NOT NULL DEFAULT 'running',
  plan JSON NULL,
  decision VARCHAR(24) NULL,
  confidence DECIMAL(5,4) NULL,
  latency_ms INT UNSIGNED NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_orchestration_tenant_created (tenant_id, created_at),
  INDEX idx_orchestration_conversation (conversation_id, created_at),
  CONSTRAINT ch_fk_or_tenant FOREIGN KEY (tenant_id) REFERENCES ch_workspace_settings(id) ON DELETE CASCADE,
  CONSTRAINT ch_fk_or_conversation FOREIGN KEY (conversation_id) REFERENCES ch_conversations(id) ON DELETE CASCADE,
  CONSTRAINT ch_fk_or_inbound FOREIGN KEY (inbound_message_id) REFERENCES ch_messages(id) ON DELETE SET NULL,
  CONSTRAINT ch_fk_or_reply FOREIGN KEY (reply_message_id) REFERENCES ch_messages(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ch_agent_runs (
  id VARCHAR(36) PRIMARY KEY,
  tenant_id VARCHAR(36) NOT NULL,
  orchestration_run_id VARCHAR(36) NOT NULL,
  agent_id VARCHAR(80) NOT NULL,
  tool_name VARCHAR(80) NULL,
  status VARCHAR(24) NOT NULL DEFAULT 'running',
  input JSON NULL,
  output JSON NULL,
  latency_ms INT UNSIGNED NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_agent_runs_orchestration (orchestration_run_id, created_at),
  CONSTRAINT ch_fk_ar_tenant FOREIGN KEY (tenant_id) REFERENCES ch_workspace_settings(id) ON DELETE CASCADE,
  CONSTRAINT ch_fk_ar_run FOREIGN KEY (orchestration_run_id) REFERENCES ch_orchestration_runs(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ch_agent_playground_conversations (
  id VARCHAR(36) PRIMARY KEY,
  tenant_id VARCHAR(36) NOT NULL,
  customer_id VARCHAR(36) NULL,
  title VARCHAR(255) NOT NULL DEFAULT '',
  ch_messages JSON NOT NULL,
  conversation_summary TEXT NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  INDEX idx_playground_tenant_updated (tenant_id, updated_at),
  CONSTRAINT ch_fk_playground_tenant FOREIGN KEY (tenant_id) REFERENCES ch_workspace_settings(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ch_agent_playground_jobs (
  id VARCHAR(36) PRIMARY KEY,
  job_id VARCHAR(36) NOT NULL UNIQUE,
  tenant_id VARCHAR(36) NOT NULL,
  conversation_id VARCHAR(36) NOT NULL,
  assistant_message_id VARCHAR(36) NOT NULL,
  status VARCHAR(24) NOT NULL DEFAULT 'pending',
  active_key VARCHAR(64) NULL UNIQUE,
  cancel_requested TINYINT(1) NOT NULL DEFAULT 0,
  pending_message_ids JSON NOT NULL,
  message_ids JSON NOT NULL,
  base_summary TEXT NOT NULL,
  started_at DATETIME NULL,
  finished_at DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  INDEX idx_playground_jobs_tenant_conversation (tenant_id, conversation_id, created_at),
  CONSTRAINT ch_fk_playground_jobs_tenant FOREIGN KEY (tenant_id) REFERENCES ch_workspace_settings(id) ON DELETE CASCADE,
  CONSTRAINT ch_fk_playground_jobs_conversation FOREIGN KEY (conversation_id) REFERENCES ch_agent_playground_conversations(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ch_agent_playground_attachments (
  id VARCHAR(64) PRIMARY KEY,
  tenant_id VARCHAR(36) NOT NULL,
  conversation_id VARCHAR(36) NOT NULL,
  type VARCHAR(24) NOT NULL,
  file_url VARCHAR(255) NOT NULL,
  file_name VARCHAR(255) NOT NULL,
  mime_type VARCHAR(160) NOT NULL,
  file_size BIGINT UNSIGNED NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_playground_attachments_owner (tenant_id, conversation_id, created_at),
  CONSTRAINT ch_fk_playground_attachment_tenant FOREIGN KEY (tenant_id) REFERENCES ch_workspace_settings(id) ON DELETE CASCADE,
  CONSTRAINT ch_fk_playground_attachment_conversation FOREIGN KEY (conversation_id) REFERENCES ch_agent_playground_conversations(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ch_tool_audit_logs (
  id                VARCHAR(36) PRIMARY KEY,
  tenant_id         VARCHAR(36) NOT NULL,
  correlation_id    VARCHAR(64) NOT NULL,
  tool_name         VARCHAR(80) NOT NULL,
  caller            ENUM('ai_model','human_staff','scheduled_job') NOT NULL,
  customer_masked_id VARCHAR(64) NULL,
  input_payload     JSON NULL,
  auth_decision     ENUM('authorized','blocked_by_guardrail','pending_approval','rejected_by_staff') NOT NULL DEFAULT 'authorized',
  guardrail_reason  VARCHAR(255) NULL,
  execution_status  ENUM('success','failed','pending','intercepted') NOT NULL DEFAULT 'success',
  execution_time_ms INT UNSIGNED NOT NULL DEFAULT 0,
  result_summary    VARCHAR(255) NULL,
  created_at        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_tal_tenant_created (tenant_id, created_at),
  CONSTRAINT ch_fk_tal_tenant FOREIGN KEY (tenant_id) REFERENCES ch_workspace_settings(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ch_business_profiles (
  tenant_id            VARCHAR(36) PRIMARY KEY,
  business_name        VARCHAR(160) NOT NULL,
  industry             VARCHAR(120) NULL,
  business_description TEXT NULL,
  website              VARCHAR(255) NULL,
  contact_phone        VARCHAR(32) NULL,
  support_email        VARCHAR(160) NULL,
  business_hours_start VARCHAR(8) NULL,
  business_hours_end   VARCHAR(8) NULL,
  time_zone            VARCHAR(64) NULL,
  operating_locations  JSON NULL,
  updated_at           DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  CONSTRAINT ch_fk_bprof_tenant FOREIGN KEY (tenant_id) REFERENCES ch_workspace_settings(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ch_service_settings (
  tenant_id                     VARCHAR(36) PRIMARY KEY,
  customer_support_hours        VARCHAR(120) NULL,
  escalation_supervisor_name    VARCHAR(120) NULL,
  escalation_supervisor_email   VARCHAR(160) NULL,
  escalation_supervisor_phone   VARCHAR(32) NULL,
  support_phone                 VARCHAR(32) NULL,
  support_email                 VARCHAR(160) NULL,
  out_of_hours_behavior         ENUM('automated_faq_and_queue','polite_closed_notice','emergency_ai_only','silent_queue') NOT NULL DEFAULT 'automated_faq_and_queue',
  default_greeting_message      TEXT NULL,
  out_of_hours_message          TEXT NULL,
  updated_at                    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  CONSTRAINT ch_fk_ssvc_tenant FOREIGN KEY (tenant_id) REFERENCES ch_workspace_settings(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ch_delivery_zones (
  id                        VARCHAR(36) PRIMARY KEY,
  tenant_id                 VARCHAR(36) NOT NULL,
  zone                      VARCHAR(120) NOT NULL,
  courier_partner           VARCHAR(120) NOT NULL,
  estimated_delivery        VARCHAR(80) NOT NULL,
  standard_fee              DECIMAL(18,2) NOT NULL DEFAULT 0,
  cash_on_delivery_available TINYINT(1) NOT NULL DEFAULT 1,
  INDEX idx_dz_tenant (tenant_id),
  CONSTRAINT ch_fk_dz_tenant FOREIGN KEY (tenant_id) REFERENCES ch_workspace_settings(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ch_escalation_rules (
  id              VARCHAR(36) PRIMARY KEY,
  tenant_id       VARCHAR(36) NOT NULL,
  trigger_type    ENUM('human_attention_requested','customer_waiting_timeout','channel_disconnected','model_rate_limit_429','knowledge_index_failure','usage_threshold_reached','negative_sentiment_complaint') NOT NULL,
  name            VARCHAR(160) NOT NULL,
  description     VARCHAR(255) NULL,
  is_enabled      TINYINT(1) NOT NULL DEFAULT 1,
  threshold_value VARCHAR(80) NULL,
  action          ENUM('notify_staff','reassign_queue','escalate_supervisor','page_engineer') NOT NULL DEFAULT 'notify_staff',
  notify_channels JSON NULL,
  assigned_role   VARCHAR(80) NULL,
  created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_esc_tenant (tenant_id),
  CONSTRAINT ch_fk_esc_tenant FOREIGN KEY (tenant_id) REFERENCES ch_workspace_settings(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ch_notifications (
  id            VARCHAR(36) PRIMARY KEY,
  tenant_id     VARCHAR(36) NOT NULL,
  user_id       VARCHAR(36) NULL,                 -- NULL = tenant-wide
  title         VARCHAR(200) NOT NULL,
  message       TEXT NULL,
  type          ENUM('urgent','warning','info','success') NOT NULL DEFAULT 'info',
  is_read       TINYINT(1) NOT NULL DEFAULT 0,
  source_module VARCHAR(80) NULL,
  action_url    VARCHAR(255) NULL,
  created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_notif_tenant (tenant_id, is_read, created_at),
  CONSTRAINT ch_fk_notif_tenant FOREIGN KEY (tenant_id) REFERENCES ch_workspace_settings(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ch_audit_logs (
  id                VARCHAR(36) PRIMARY KEY,
  tenant_id         VARCHAR(36) NULL,
  actor_name        VARCHAR(120) NULL,
  actor_email       VARCHAR(160) NULL,
  actor_role        VARCHAR(40) NULL,
  ip_address        VARCHAR(64) NULL,
  action_type       ENUM('agent_toggle','policy_published','knowledge_reindexed','agent_takeover','integration_changed','tool_call_executed','refund_issued','order_action','credentials_changed','permission_changed','customer_data_exported','customer_data_erased') NOT NULL,
  action_title      VARCHAR(200) NOT NULL,
  description       TEXT NULL,
  outcome           ENUM('success','denied','failed') NOT NULL DEFAULT 'success',
  correlation_id    VARCHAR(64) NULL,
  sanitized_metadata JSON NULL,
  target_resource   VARCHAR(200) NULL,
  created_at        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_audit_tenant_created (tenant_id, created_at),
  INDEX idx_audit_action (action_type)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ch_usage_logs (
  id              VARCHAR(64) PRIMARY KEY,
  tenant_id       VARCHAR(36) NOT NULL,
  conversation_id VARCHAR(36) NULL,
  message_id      VARCHAR(36) NULL,
  model_id        VARCHAR(96) NULL,
  provider        VARCHAR(60) NULL,
  input_tokens    INT UNSIGNED NOT NULL DEFAULT 0,
  output_tokens   INT UNSIGNED NOT NULL DEFAULT 0,
  cost_usd        DECIMAL(12,6) NOT NULL DEFAULT 0,
  cost_tenant     DECIMAL(18,4) NOT NULL DEFAULT 0,
  latency_ms      INT UNSIGNED NOT NULL DEFAULT 0,
  created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_ul_tenant_created (tenant_id, created_at),
  INDEX idx_ul_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ch_usage_counters (
  tenant_id     VARCHAR(36) NOT NULL,
  period_start  DATE NOT NULL,
  ch_conversations INT UNSIGNED NOT NULL DEFAULT 0,
  ch_messages      INT UNSIGNED NOT NULL DEFAULT 0,
  ai_messages   INT UNSIGNED NOT NULL DEFAULT 0,
  handoffs      INT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (tenant_id, period_start),
  CONSTRAINT ch_fk_uc_tenant FOREIGN KEY (tenant_id) REFERENCES ch_workspace_settings(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ch_chart_daily_stats (
  tenant_id         VARCHAR(36) NOT NULL,
  stat_date         DATE NOT NULL,
  total_conversations INT UNSIGNED NOT NULL DEFAULT 0,
  ai_handled        INT UNSIGNED NOT NULL DEFAULT 0,
  human_handled     INT UNSIGNED NOT NULL DEFAULT 0,
  messenger_msgs    INT UNSIGNED NOT NULL DEFAULT 0,
  whatsapp_msgs     INT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (tenant_id, stat_date),
  CONSTRAINT ch_fk_cds_tenant FOREIGN KEY (tenant_id) REFERENCES ch_workspace_settings(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ch_jobs (
  id            VARCHAR(36) PRIMARY KEY,
  tenant_id     VARCHAR(36) NULL,
  kind          VARCHAR(60) NOT NULL,
  status        ENUM('pending','running','completed','failed','dead','cancelled','dismissed') NOT NULL DEFAULT 'pending',
  priority      TINYINT UNSIGNED NOT NULL DEFAULT 5,
  payload       JSON NULL,
  result        JSON NULL,
  attempts      INT UNSIGNED NOT NULL DEFAULT 0,
  max_attempts  INT UNSIGNED NOT NULL DEFAULT 3,
  available_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  locked_at     DATETIME NULL,
  locked_by     VARCHAR(64) NULL,
  finished_at   DATETIME NULL,
  error_message TEXT NULL,
  created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_jobs_claim (status, available_at, priority),
  INDEX idx_jobs_tenant (tenant_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ch_channel_sync_cursors (
  channel       VARCHAR(16) NOT NULL,
  cursor_at     DATETIME NOT NULL,
  created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (channel)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ch_channel_message_states (
  channel             VARCHAR(16) NOT NULL,
  source_message_id   VARCHAR(255) NOT NULL,
  source_row_id       VARCHAR(64) NOT NULL,
  contact_id          VARCHAR(64) NOT NULL,
  status              ENUM('pending','processing','ready','sending','sent','handoff','skipped','failed') NOT NULL DEFAULT 'pending',
  reply_message_id    VARCHAR(64) NULL,
  reply_text          LONGTEXT NULL,
  outbound_message_id VARCHAR(255) NULL,
  attempts            INT UNSIGNED NOT NULL DEFAULT 0,
  error_message       TEXT NULL,
  created_at          DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at          DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (channel, source_message_id),
  KEY idx_channel_message_states_claim (channel, status, updated_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Migration: 2026-12-10_customer_handling_column_names.sql
-- Restore child-app column names while preserving any usage and playground data.
CALL sp_add_col('ch_usage_counters', 'conversations', 'INT UNSIGNED NOT NULL DEFAULT 0');

CALL sp_add_col('ch_usage_counters', 'messages', 'INT UNSIGNED NOT NULL DEFAULT 0');

-- Skipped data-mutating statement from 2026-12-10_customer_handling_column_names.sql.

CALL sp_add_col('ch_agent_playground_conversations', 'messages', 'JSON NULL');

-- Skipped data-mutating statement from 2026-12-10_customer_handling_column_names.sql.

CALL sp_modify_col('ch_agent_playground_conversations', 'messages', 'JSON NOT NULL');

-- Migration: 2026-12-10_customer_handling_legacy_columns.sql
CALL sp_drop_col('ch_agent_playground_conversations', 'ch_messages');

CALL sp_drop_col('ch_usage_counters', 'ch_conversations');

CALL sp_drop_col('ch_usage_counters', 'ch_messages');

-- Migration: 2026-12-11_product_details_and_conversation_profiles.sql
-- Add customer-facing product details and per-conversation customer memory.
-- sp_add_col is idempotent in both schema-only generation and the migration runner.
CALL sp_add_col('products', 'description', 'LONGTEXT NULL');

CALL sp_add_col('products', 'gallery', 'JSON NULL');

CALL sp_add_col('ch_conversations', 'profile_name', 'VARCHAR(255) NULL');

CALL sp_add_col('ch_conversations', 'profile_phone', 'VARCHAR(64) NULL');

CALL sp_add_col('ch_conversations', 'profile_address', 'TEXT NULL');

CALL sp_add_col('ch_conversations', 'interested_products', 'JSON NULL');

CALL sp_add_col('ch_conversations', 'profile_summary', 'TEXT NULL');

-- Migration: 2026-12-12_customer_handling_error_message.sql
-- @keep-data-backfill
CALL sp_add_col('ch_orchestration_runs', 'error_message', 'TEXT NULL');

-- Migration: 2026-12-12_customer_handling_order_notes.sql
-- Add notes to the namespaced inbox order table used by shared tenant databases.
CALL sp_add_col('ch_customer_orders', 'notes', 'TEXT NULL');

-- Migration: 2026-12-12_customer_order_notes.sql
-- @keep-data-backfill
CALL sp_add_col('customer_orders', 'notes', 'TEXT NULL');

-- Migration: 2026-12-12_inbox_conversation_handoff.sql
-- Persist inbox handoff state without changing existing conversations.
CALL sp_add_col('ch_conversations', 'handoff', 'TINYINT(1) NOT NULL DEFAULT 0');

-- Migration: 2026-12-12_inbox_processing_message_buffer.sql
-- Keep messages arriving during a live inbox run attached to that run.
CALL sp_add_col('ch_conversations', 'ai_processing_buffer', 'JSON NULL');

-- Migration: 2026-12-13_messenger_blocked_psids.sql
CREATE TABLE IF NOT EXISTS messenger_blocked_psids (
  psid VARCHAR(191) NOT NULL,
  reason VARCHAR(255) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (psid)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Migration: 2026-12-14_instagram_inbox_channel.sql
CALL sp_add_col('messenger_settings', 'instagram_business_account_id', 'VARCHAR(64) NULL AFTER page_id');
CALL sp_add_col('messenger_settings', 'instagram_username', 'VARCHAR(191) NULL AFTER instagram_business_account_id');
CALL sp_add_col('messenger_settings', 'instagram_subscribed', 'TINYINT(1) NOT NULL DEFAULT 0 AFTER subscribed');

CALL sp_add_col('messenger_contacts', 'channel', 'ENUM(''messenger'',''instagram'') NOT NULL DEFAULT ''messenger'' AFTER psid');
CALL sp_drop_idx('messenger_contacts', 'uq_messenger_contacts_psid');
CALL sp_create_unique_idx('messenger_contacts', 'uq_messenger_contacts_channel_psid', 'channel, psid');

-- Migration: 2026-12-14_shared_inbox_ai_support_capabilities.sql
-- Capability merge and dependency rewrite for stored tenant capability JSON.
--
-- 1. Messenger + WhatsApp were combined into one Shared Inbox capability, and
--    Automatic Lead & Customer Management was folded into AI Support System
--    (mamecx). The retired keys are OR-merged into their replacement: a tenant
--    keeps access if either the old or the new key was enabled, then the old
--    keys are removed so only current keys remain.
-- 2. AI Support System requires the Shared Inbox capability, so any tenant that
--    keeps mamecx enabled must also keep shared_inbox enabled.
--
-- Written values are real JSON booleans (not the strings "true"/"false") so the
-- application's boolean-only normalization reads them directly. Non-object or
-- invalid JSON is left untouched, and the statement is safe to re-run.
-- @keep-data-backfill
UPDATE app_capability_settings
SET capabilities = CASE
    WHEN capabilities IS NOT NULL
     AND JSON_VALID(capabilities) = 1
     AND JSON_TYPE(capabilities) = 'OBJECT'
    THEN JSON_REMOVE(
      JSON_SET(
        capabilities,
        '$.shared_inbox',
        JSON_EXTRACT(
          CONCAT(
            '{"v":',
            IF(
              LOWER(COALESCE(JSON_UNQUOTE(JSON_EXTRACT(capabilities, '$.shared_inbox')), '')) IN ('true', '1')
               OR LOWER(COALESCE(JSON_UNQUOTE(JSON_EXTRACT(capabilities, '$.whatsapp')), '')) IN ('true', '1')
               OR LOWER(COALESCE(JSON_UNQUOTE(JSON_EXTRACT(capabilities, '$.messenger')), '')) IN ('true', '1')
               OR LOWER(COALESCE(JSON_UNQUOTE(JSON_EXTRACT(capabilities, '$.mamecx')), '')) IN ('true', '1')
               OR LOWER(COALESCE(JSON_UNQUOTE(JSON_EXTRACT(capabilities, '$.automatic_leads')), '')) IN ('true', '1'),
              'true',
              'false'
            ),
            '}'
          ),
          '$.v'
        ),
        '$.mamecx',
        JSON_EXTRACT(
          CONCAT(
            '{"v":',
            IF(
              LOWER(COALESCE(JSON_UNQUOTE(JSON_EXTRACT(capabilities, '$.mamecx')), '')) IN ('true', '1')
               OR LOWER(COALESCE(JSON_UNQUOTE(JSON_EXTRACT(capabilities, '$.automatic_leads')), '')) IN ('true', '1'),
              'true',
              'false'
            ),
            '}'
          ),
          '$.v'
        )
      ),
      '$.whatsapp',
      '$.messenger',
      '$.automatic_leads'
    )
    ELSE capabilities
  END;

-- Migration: 2026-12-15_visual_product_embeddings.sql
CREATE TABLE IF NOT EXISTS product_image_embeddings (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  tenant_id VARCHAR(64) NOT NULL,
  product_id VARCHAR(64) NOT NULL,
  image_key VARCHAR(160) NOT NULL,
  image_url VARCHAR(2000) NOT NULL,
  content_hash CHAR(64) NOT NULL,
  profile_id VARCHAR(64) NULL,
  embedding_dimensions INT UNSIGNED NULL,
  status ENUM('pending','processing','indexed','failed','deleted') NOT NULL DEFAULT 'pending',
  attempts INT UNSIGNED NOT NULL DEFAULT 0,
  last_error VARCHAR(500) NULL,
  updated_at DATETIME NOT NULL,
  created_at DATETIME NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_product_image_embeddings_source (product_id, image_key),
  KEY idx_product_image_embeddings_worker (status, updated_at),
  KEY idx_product_image_embeddings_tenant_product (tenant_id, product_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Migration: 2026-12-16_inbox_order_action_request.sql
-- Store staff actions requested by the customer during order handoff.
CALL sp_add_col('ch_conversations', 'order_action_request', 'JSON NULL');

-- Migration: 2026-12-22_woocommerce_creator_store_name.sql
CALL sp_create_idx('woocommerce_order_links', 'idx_wc_order_links_order_id', 'order_id');

-- Migration: 2026-12-29_instagram_business_login_tokens.sql
CALL sp_add_col('messenger_settings', 'instagram_auth_type', 'VARCHAR(24) NULL AFTER instagram_access_token');
CALL sp_add_col('messenger_settings', 'instagram_token_expires_at', 'DATETIME NULL AFTER instagram_auth_type');

-- Migration: 2026-12-29_instagram_independent_connection.sql
CALL sp_add_col('messenger_settings', 'instagram_access_token', 'TEXT NULL AFTER instagram_business_account_id');

-- Migration: 2026-12-29_messenger_contact_username.sql
CALL sp_add_col('messenger_contacts', 'username', 'VARCHAR(191) NULL AFTER name');

-- Migration: 2026-12-29_whatsapp_bsuid_support.sql
CALL sp_modify_col('whatsapp_contacts', 'wa_id', 'VARCHAR(191) NOT NULL');
CALL sp_modify_col('whatsapp_contacts', 'phone_number', 'VARCHAR(191) NOT NULL');

-- Migration: 2026-12-30_customer_handling_message_sources.sql
CALL sp_add_col('ch_messages', 'source_channel', 'VARCHAR(16) NULL AFTER sender');

CALL sp_create_idx('ch_messages', 'idx_ch_messages_tenant_sender_created_source', 'tenant_id, sender, created_at, source_channel');

-- Migration: 2026-12-30_customer_handling_user_id_columns.sql
CALL sp_modify_col('ch_conversations', 'assigned_staff_id', 'VARCHAR(64) NULL');

CALL sp_modify_col('ch_messages', 'sender_user_id', 'VARCHAR(64) NULL');

-- Migration: 2026-12-30_instagram_ai_inbox.sql
CALL sp_modify_col('ch_customers', 'channel', 'ENUM(''whatsapp'',''messenger'',''instagram'') NOT NULL DEFAULT ''whatsapp''');

CALL sp_modify_col('ch_conversations', 'channel', 'ENUM(''whatsapp'',''messenger'',''instagram'') NOT NULL');

CALL sp_modify_col('ch_failed_cases', 'channel', 'ENUM(''messenger'',''whatsapp'',''instagram'') NOT NULL DEFAULT ''whatsapp''');

CALL sp_modify_col('ch_faqs', 'applicable_channel', 'ENUM(''All'',''WhatsApp'',''Messenger'',''Instagram'',''Website'') NOT NULL DEFAULT ''All''');

-- Skipped data-mutating statement from 2026-12-30_instagram_ai_inbox.sql.

-- Skipped data-mutating statement from 2026-12-30_instagram_ai_inbox.sql.

-- Skipped data-mutating statement from 2026-12-30_instagram_ai_inbox.sql.

-- Migration: 2026-12-30_instagram_unified_login.sql
CALL sp_add_col('messenger_settings', 'instagram_client_business_id', 'VARCHAR(64) NULL AFTER instagram_business_account_id');
CALL sp_add_col('messenger_settings', 'instagram_config_id', 'VARCHAR(64) NULL AFTER instagram_client_business_id');

-- Migration: 2026-12-31_meta_multi_account_connections.sql
CREATE TABLE IF NOT EXISTS meta_channel_accounts (
  id VARCHAR(191) NOT NULL,
  channel VARCHAR(16) NOT NULL,
  external_account_id VARCHAR(191) NOT NULL,
  business_account_id VARCHAR(191) NULL,
  access_token TEXT NULL,
  display_name VARCHAR(191) NULL,
  username VARCHAR(191) NULL,
  picture_url VARCHAR(1000) NULL,
  auth_type VARCHAR(24) NULL,
  token_expires_at DATETIME NULL,
  config_id VARCHAR(64) NULL,
  graph_version VARCHAR(16) NULL,
  subscribed TINYINT(1) NOT NULL DEFAULT 0,
  subscription_fields LONGTEXT NULL,
  connection_status VARCHAR(32) NOT NULL DEFAULT 'connected',
  platform_type VARCHAR(32) NULL,
  is_on_biz_app TINYINT(1) NULL,
  quality_rating VARCHAR(32) NULL,
  active TINYINT(1) NOT NULL DEFAULT 1,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_meta_channel_account (channel, external_account_id),
  KEY idx_meta_channel_accounts_active (channel, active)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Skipped data-mutating statement from 2026-12-31_meta_multi_account_connections.sql.

-- Skipped data-mutating statement from 2026-12-31_meta_multi_account_connections.sql.

-- Skipped data-mutating statement from 2026-12-31_meta_multi_account_connections.sql.

CALL sp_add_col('messenger_contacts', 'channel_account_id', 'VARCHAR(191) NULL AFTER channel');

CALL sp_add_col('messenger_contacts', 'channel_account_name', 'VARCHAR(191) NULL AFTER channel_account_id');

CALL sp_add_col('whatsapp_contacts', 'phone_number_id', 'VARCHAR(191) NULL AFTER wa_id');

CALL sp_add_col('whatsapp_contacts', 'channel_account_name', 'VARCHAR(191) NULL AFTER phone_number_id');

CALL sp_add_col('ch_messages', 'source_account_id', 'VARCHAR(191) NULL AFTER sender');

CALL sp_add_col('ch_messages', 'source_account_name', 'VARCHAR(191) NULL AFTER source_account_id');

-- Skipped data-mutating statement from 2026-12-31_meta_multi_account_connections.sql.

-- Skipped data-mutating statement from 2026-12-31_meta_multi_account_connections.sql.

-- Skipped data-mutating statement from 2026-12-31_meta_multi_account_connections.sql.

CALL sp_drop_idx('messenger_contacts', 'uq_messenger_contacts_psid');

CALL sp_drop_idx('messenger_contacts', 'uq_messenger_contacts_channel_psid');

CALL sp_create_unique_idx('messenger_contacts', 'uq_messenger_contacts_channel_account_psid', 'channel, channel_account_id, psid');

CALL sp_drop_idx('whatsapp_contacts', 'uq_whatsapp_contacts_wa_id');

CALL sp_create_unique_idx('whatsapp_contacts', 'uq_whatsapp_contacts_account_wa_id', 'phone_number_id, wa_id');

-- Migration: 2026-12-31_z_meta_multi_account_backfill.sql
-- Preserve legacy single-account connections and contact attribution when a
-- tenant receives the generated schema-only update instead of the named migration.
-- @keep-data-backfill
INSERT INTO meta_channel_accounts
  (id, channel, external_account_id, access_token, display_name, username, picture_url,
   graph_version, subscribed, subscription_fields, connection_status, active, created_at, updated_at)
SELECT CONCAT('messenger:', page_id), 'messenger', page_id, page_access_token, page_name,
       page_username, page_picture_url, graph_version, subscribed, subscribed_fields,
       'connected', 1, created_at, updated_at
FROM messenger_settings
WHERE NULLIF(page_id, '') IS NOT NULL AND NULLIF(page_access_token, '') IS NOT NULL
ON DUPLICATE KEY UPDATE external_account_id = VALUES(external_account_id);

-- @keep-data-backfill
INSERT INTO meta_channel_accounts
  (id, channel, external_account_id, business_account_id, access_token, display_name, username,
   auth_type, token_expires_at, config_id, graph_version, subscribed, connection_status, active, created_at, updated_at)
SELECT CONCAT('instagram:', instagram_business_account_id), 'instagram',
       instagram_business_account_id, instagram_client_business_id, instagram_access_token,
       instagram_username, instagram_username, instagram_auth_type, instagram_token_expires_at,
       instagram_config_id, graph_version, instagram_subscribed, 'connected', 1, created_at, updated_at
FROM messenger_settings
WHERE NULLIF(instagram_business_account_id, '') IS NOT NULL AND NULLIF(instagram_access_token, '') IS NOT NULL
ON DUPLICATE KEY UPDATE external_account_id = VALUES(external_account_id);

-- @keep-data-backfill
INSERT INTO meta_channel_accounts
  (id, channel, external_account_id, business_account_id, access_token, display_name, graph_version,
   connection_status, platform_type, is_on_biz_app, quality_rating, active, created_at, updated_at)
SELECT CONCAT('whatsapp:', phone_number_id), 'whatsapp', phone_number_id, business_account_id,
       access_token, COALESCE(NULLIF(verified_name, ''), NULLIF(display_phone_number, '')),
       graph_version, COALESCE(NULLIF(connection_status, ''), 'connected'), platform_type,
       is_on_biz_app, quality_rating, 1, created_at, updated_at
FROM whatsapp_settings
WHERE NULLIF(phone_number_id, '') IS NOT NULL AND NULLIF(access_token, '') IS NOT NULL
ON DUPLICATE KEY UPDATE external_account_id = VALUES(external_account_id);

-- @keep-data-backfill
UPDATE messenger_contacts c
JOIN messenger_settings s ON c.channel = 'messenger'
SET c.channel_account_id = s.page_id, c.channel_account_name = s.page_name
WHERE c.channel = 'messenger' AND c.channel_account_id IS NULL;

-- @keep-data-backfill
UPDATE messenger_contacts c
JOIN messenger_settings s ON c.channel = 'instagram'
SET c.channel_account_id = s.instagram_business_account_id,
    c.channel_account_name = s.instagram_username
WHERE c.channel = 'instagram' AND c.channel_account_id IS NULL;

-- @keep-data-backfill
UPDATE whatsapp_contacts c
JOIN whatsapp_settings s
SET c.phone_number_id = s.phone_number_id,
    c.channel_account_name = COALESCE(NULLIF(s.verified_name, ''), NULLIF(s.display_phone_number, ''))
WHERE c.phone_number_id IS NULL;

DROP VIEW IF EXISTS orders_with_customer_creator;

CREATE VIEW orders_with_customer_creator AS
SELECT
  o.id,
  o.order_number AS orderNumber,
  o.order_date AS orderDate,
  o.customer_id AS customerId,
  o.page_id AS pageId,
  c.name AS customerName,
  c.phone AS customerPhone,
  c.address AS customerAddress,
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
  o.courier_return_action_required AS courierReturnActionRequired
FROM orders o
LEFT JOIN customers c ON c.id = o.customer_id
LEFT JOIN users u ON u.id = o.created_by
WHERE o.deleted_at IS NULL;

DROP VIEW IF EXISTS bills_with_vendor_creator;

CREATE VIEW bills_with_vendor_creator AS
SELECT
  b.id,
  b.bill_number AS billNumber,
  b.bill_date AS billDate,
  b.vendor_id AS vendorId,
  v.name AS vendorName,
  v.phone AS vendorPhone,
  v.address AS vendorAddress,
  b.created_by AS createdBy,
  u.name AS creatorName,
  b.status,
  b.items,
  b.subtotal,
  b.discount,
  b.shipping,
  b.total,
  b.paid_amount AS paidAmount,
  b.notes,
  b.history,
  b.created_at AS createdAt,
  b.deleted_at AS deletedAt,
  b.deleted_by AS deletedBy
FROM bills b
LEFT JOIN vendors v ON v.id = b.vendor_id
LEFT JOIN users u ON u.id = b.created_by
WHERE b.deleted_at IS NULL;

DROP VIEW IF EXISTS transactions_with_relations;

CREATE VIEW transactions_with_relations AS
SELECT
  t.id,
  t.date,
  t.type,
  t.category,
  t.account_id AS accountId,
  a.name AS accountName,
  t.to_account_id AS toAccountId,
  t.amount,
  t.description,
  t.reference_id AS referenceId,
  t.contact_id AS contactId,
  COALESCE(c.name, v.name) AS contactName,
  CASE
    WHEN c.id IS NOT NULL THEN 'Customer'
    WHEN v.id IS NOT NULL THEN 'Vendor'
    ELSE NULL
  END AS contactType,
  t.payment_method AS paymentMethod,
  t.attachment_name AS attachmentName,
  t.attachment_url AS attachmentUrl,
  t.created_by AS createdBy,
  u.name AS creatorName,
  t.approval_status AS approvalStatus,
  t.account_effect_applied AS accountEffectApplied,
  t.approval_requested_at AS approvalRequestedAt,
  t.approved_at AS approvedAt,
  t.declined_at AS declinedAt,
  t.approval_note AS approvalNote,
  t.created_at AS createdAt,
  t.deleted_at AS deletedAt,
  t.deleted_by AS deletedBy
FROM transactions t
LEFT JOIN accounts a ON a.id = t.account_id
LEFT JOIN customers c ON c.id = t.contact_id
LEFT JOIN vendors v ON v.id = t.contact_id
LEFT JOIN users u ON u.id = t.created_by
WHERE t.deleted_at IS NULL;

DROP VIEW IF EXISTS employee_wallet_balances;

CREATE VIEW employee_wallet_balances AS
SELECT
  u.id AS employeeId,
  u.name AS employeeName,
  u.role AS employeeRole,
  ROUND(COALESCE(SUM(
    CASE
      WHEN we.entry_type IN ('order_credit', 'order_reversal')
        AND o.created_at >= '2026-03-31 18:00:00' THEN we.amount_delta
      WHEN we.entry_type NOT IN ('order_credit', 'order_reversal')
        AND we.created_at >= '2026-03-31 18:00:00' THEN we.amount_delta
      ELSE 0
    END
  ), 0), 2) AS currentBalance,
  ROUND(COALESCE(SUM(
    CASE
      WHEN we.entry_type = 'order_credit'
        AND o.created_at >= '2026-03-31 18:00:00' THEN we.amount_delta
      ELSE 0
    END
  ), 0), 2) AS totalEarned,
  ROUND(ABS(COALESCE(SUM(
    CASE
      WHEN we.entry_type = 'payout'
        AND we.created_at >= '2026-03-31 18:00:00' THEN we.amount_delta
      ELSE 0
    END
  ), 0)), 2) AS totalPaid,
  COALESCE(active_wallet_orders.credited_orders, 0) AS creditedOrders,
  MAX(
    CASE
      WHEN we.entry_type IN ('order_credit', 'order_reversal')
        AND o.created_at >= '2026-03-31 18:00:00' THEN we.created_at
      WHEN we.entry_type NOT IN ('order_credit', 'order_reversal')
        AND we.created_at >= '2026-03-31 18:00:00' THEN we.created_at
      ELSE NULL
    END
  ) AS lastActivityAt
FROM users u
LEFT JOIN wallet_entries we ON we.employee_id = u.id
LEFT JOIN orders o ON o.id = we.source_order_id
LEFT JOIN (
  SELECT
    active_order_credits.employee_id,
    COUNT(*) AS credited_orders
  FROM (
    SELECT
      we.employee_id,
      we.source_order_id
    FROM wallet_entries we
    INNER JOIN orders o ON o.id = we.source_order_id
    WHERE we.entry_type IN ('order_credit', 'order_reversal')
      AND o.created_at >= '2026-03-31 18:00:00'
    GROUP BY we.employee_id, we.source_order_id
    HAVING ROUND(COALESCE(SUM(we.amount_delta), 0), 2) > 0
  ) active_order_credits
  GROUP BY active_order_credits.employee_id
) active_wallet_orders ON active_wallet_orders.employee_id = u.id
WHERE u.role IN ('Employee')
  AND u.deleted_at IS NULL
GROUP BY u.id, u.name, u.role, active_wallet_orders.credited_orders;

DROP VIEW IF EXISTS wallet_activity_with_relations;

CREATE VIEW wallet_activity_with_relations AS
SELECT
  we.id,
  we.employee_id AS employeeId,
  employee_user.name AS employeeName,
  employee_user.role AS employeeRole,
  we.entry_type AS entryType,
  we.amount_delta AS amountDelta,
  we.unit_amount_snapshot AS unitAmountSnapshot,
  we.source_order_id AS orderId,
  COALESCE(we.source_order_number, o.order_number) AS orderNumber,
  we.wallet_payout_id AS payoutId,
  COALESCE(we.payroll_payment_id, wp.payroll_payment_id) AS payrollPaymentId,
  wp.transaction_id AS transactionId,
  wp.account_id AS accountId,
  a.name AS accountName,
  wp.payment_method AS paymentMethod,
  wp.category_id AS categoryId,
  c.name AS categoryName,
  pp.compensation_type AS compensationType,
  pp.base_amount_snapshot AS baseAmountSnapshot,
  pp.bonus_amount AS bonusAmount,
  pp.deduction_amount AS deductionAmount,
  pp.amount_snapshot AS netAmount,
  pp.period_start AS periodStart,
  pp.period_end AS periodEnd,
  we.note,
  we.created_at AS createdAt,
  we.created_by AS createdBy,
  creator_user.name AS createdByName,
  wp.paid_at AS paidAt,
  wp.paid_by AS paidBy,
  paid_by_user.name AS paidByName
FROM wallet_entries we
LEFT JOIN users employee_user ON employee_user.id = we.employee_id
LEFT JOIN orders o ON o.id = we.source_order_id
LEFT JOIN wallet_payouts wp ON wp.id = we.wallet_payout_id
LEFT JOIN payroll_payments pp ON pp.id = COALESCE(we.payroll_payment_id, wp.payroll_payment_id)
LEFT JOIN accounts a ON a.id = wp.account_id
LEFT JOIN categories c ON c.id = wp.category_id
LEFT JOIN users creator_user ON creator_user.id = we.created_by
LEFT JOIN users paid_by_user ON paid_by_user.id = wp.paid_by;

-- Migration views: 2026-08-05_steadfast_tracking_invoice_auto_payment.sql
DROP VIEW IF EXISTS `orders_with_customer_creator`;

CREATE VIEW `orders_with_customer_creator` AS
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
  u.name AS creatorName,
  o.status,
  o.items,
  o.subtotal,
  o.discount,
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
  o.source_ad AS sourceAd
FROM orders o
LEFT JOIN customers c ON c.id = o.customer_id
LEFT JOIN users u ON u.id = o.created_by
WHERE o.deleted_at IS NULL;

-- Migration views: 2026-08-15_order_status_timestamp_columns.sql
-- Expose the new columns through the order list view.
DROP VIEW IF EXISTS `orders_with_customer_creator`;

CREATE VIEW `orders_with_customer_creator` AS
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
  u.name AS creatorName,
  o.status,
  o.items,
  o.subtotal,
  o.discount,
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
  o.payment_received_at AS paymentReceivedAt,
  o.refund_issued_at AS refundIssuedAt
FROM orders o
LEFT JOIN customers c ON c.id = o.customer_id
LEFT JOIN users u ON u.id = o.created_by
WHERE o.deleted_at IS NULL;

-- Migration views: 2026-08-16_bill_status_timestamp_columns.sql
-- Expose the new columns through the bill list view (used by fetchBillsPage).
DROP VIEW IF EXISTS `bills_with_vendor_creator`;

CREATE VIEW `bills_with_vendor_creator` AS
SELECT
  b.id,
  b.bill_number AS billNumber,
  b.bill_date AS billDate,
  b.vendor_id AS vendorId,
  v.name AS vendorName,
  v.phone AS vendorPhone,
  v.address AS vendorAddress,
  b.created_by AS createdBy,
  u.name AS creatorName,
  b.status,
  b.items,
  b.subtotal,
  b.discount,
  b.shipping,
  b.total,
  b.paid_amount AS paidAmount,
  b.notes,
  b.history,
  b.created_at AS createdAt,
  b.processed_at AS processedAt,
  b.received_at AS receivedAt,
  b.paid_at AS paidAt,
  b.returned_at AS returnedAt,
  b.cancelled_at AS cancelledAt,
  b.payment_received_at AS paymentReceivedAt,
  b.refund_issued_at AS refundIssuedAt,
  b.deleted_at AS deletedAt,
  b.deleted_by AS deletedBy
FROM bills b
LEFT JOIN vendors v ON v.id = b.vendor_id
LEFT JOIN users u ON u.id = b.created_by
WHERE b.deleted_at IS NULL;

-- Migration views: 2026-08-20_pos_module.sql
-- Expose VAT through the order list view.
DROP VIEW IF EXISTS `orders_with_customer_creator`;

CREATE VIEW `orders_with_customer_creator` AS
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
  u.name AS creatorName,
  o.status,
  o.items,
  o.subtotal,
  o.discount,
  o.vat_rate AS vatRate,
  o.vat_amount AS vatAmount,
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
  o.payment_received_at AS paymentReceivedAt,
  o.refund_issued_at AS refundIssuedAt
FROM orders o
LEFT JOIN customers c ON c.id = o.customer_id
LEFT JOIN users u ON u.id = o.created_by
WHERE o.deleted_at IS NULL;

-- Migration views: 2026-08-20_pos_sales_page.sql
-- Expose the flag through the order list view.
DROP VIEW IF EXISTS `orders_with_customer_creator`;

CREATE VIEW `orders_with_customer_creator` AS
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
  u.name AS creatorName,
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
  o.payment_received_at AS paymentReceivedAt,
  o.refund_issued_at AS refundIssuedAt
FROM orders o
LEFT JOIN customers c ON c.id = o.customer_id
LEFT JOIN users u ON u.id = o.created_by
WHERE o.deleted_at IS NULL;

-- Migration views: 2026-08-21_add_action_required_to_view.sql
DROP VIEW IF EXISTS `orders_with_customer_creator`;

CREATE VIEW `orders_with_customer_creator` AS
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
  u.name AS creatorName,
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

-- Migration views: 2026-12-22_woocommerce_creator_store_name.sql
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

DROP PROCEDURE IF EXISTS sp_add_col;
DROP PROCEDURE IF EXISTS sp_modify_col;
DROP PROCEDURE IF EXISTS sp_drop_col;
DROP PROCEDURE IF EXISTS sp_create_idx;
DROP PROCEDURE IF EXISTS sp_create_unique_idx;
DROP PROCEDURE IF EXISTS sp_drop_idx;
