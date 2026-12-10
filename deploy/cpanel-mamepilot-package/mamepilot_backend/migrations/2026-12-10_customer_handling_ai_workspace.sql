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

CREATE UNIQUE INDEX uq_customers_tenant_phone_key ON ch_customers(tenant_id, phone_key);

CREATE UNIQUE INDEX uq_customers_tenant_phone ON ch_customers(tenant_id, phone);

CREATE UNIQUE INDEX uq_customers_tenant_number ON ch_customers(tenant_id, customer_number);

CREATE UNIQUE INDEX uq_orders_tenant_number ON ch_customer_orders(tenant_id, order_number);

CREATE UNIQUE INDEX uq_orders_tenant_idempotency ON ch_customer_orders(tenant_id, idempotency_key);

CREATE INDEX idx_orders_tenant_ordered ON ch_customer_orders(tenant_id, ordered_at);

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
