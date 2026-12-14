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
