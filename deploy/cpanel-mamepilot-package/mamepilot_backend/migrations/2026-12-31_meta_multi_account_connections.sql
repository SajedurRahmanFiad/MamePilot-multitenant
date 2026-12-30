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

INSERT INTO meta_channel_accounts
  (id, channel, external_account_id, access_token, display_name, username, picture_url,
   graph_version, subscribed, subscription_fields, connection_status, active, created_at, updated_at)
SELECT CONCAT('messenger:', page_id), 'messenger', page_id, page_access_token, page_name,
       page_username, page_picture_url, graph_version, subscribed, subscribed_fields,
       'connected', 1, created_at, updated_at
FROM messenger_settings
WHERE NULLIF(page_id, '') IS NOT NULL AND NULLIF(page_access_token, '') IS NOT NULL
ON DUPLICATE KEY UPDATE access_token = VALUES(access_token), display_name = VALUES(display_name),
  username = VALUES(username), picture_url = VALUES(picture_url), graph_version = VALUES(graph_version),
  subscribed = VALUES(subscribed), subscription_fields = VALUES(subscription_fields),
  connection_status = VALUES(connection_status), active = VALUES(active), updated_at = VALUES(updated_at);

INSERT INTO meta_channel_accounts
  (id, channel, external_account_id, business_account_id, access_token, display_name, username,
   auth_type, token_expires_at, config_id, graph_version, subscribed, connection_status, active, created_at, updated_at)
SELECT CONCAT('instagram:', instagram_business_account_id), 'instagram',
       instagram_business_account_id, instagram_client_business_id, instagram_access_token,
       instagram_username, instagram_username, instagram_auth_type, instagram_token_expires_at,
       instagram_config_id, graph_version, instagram_subscribed, 'connected', 1, created_at, updated_at
FROM messenger_settings
WHERE NULLIF(instagram_business_account_id, '') IS NOT NULL AND NULLIF(instagram_access_token, '') IS NOT NULL
ON DUPLICATE KEY UPDATE business_account_id = VALUES(business_account_id), access_token = VALUES(access_token),
  display_name = VALUES(display_name), username = VALUES(username), auth_type = VALUES(auth_type),
  token_expires_at = VALUES(token_expires_at), config_id = VALUES(config_id),
  graph_version = VALUES(graph_version), subscribed = VALUES(subscribed),
  connection_status = VALUES(connection_status), active = VALUES(active), updated_at = VALUES(updated_at);

INSERT INTO meta_channel_accounts
  (id, channel, external_account_id, business_account_id, access_token, display_name, graph_version,
   connection_status, platform_type, is_on_biz_app, quality_rating, active, created_at, updated_at)
SELECT CONCAT('whatsapp:', phone_number_id), 'whatsapp', phone_number_id, business_account_id,
       access_token, COALESCE(NULLIF(verified_name, ''), NULLIF(display_phone_number, '')),
       graph_version, COALESCE(NULLIF(connection_status, ''), 'connected'), platform_type,
       is_on_biz_app, quality_rating, 1, created_at, updated_at
FROM whatsapp_settings
WHERE NULLIF(phone_number_id, '') IS NOT NULL AND NULLIF(access_token, '') IS NOT NULL
ON DUPLICATE KEY UPDATE business_account_id = VALUES(business_account_id), access_token = VALUES(access_token),
  display_name = VALUES(display_name), graph_version = VALUES(graph_version),
  connection_status = VALUES(connection_status), platform_type = VALUES(platform_type),
  is_on_biz_app = VALUES(is_on_biz_app), quality_rating = VALUES(quality_rating),
  active = VALUES(active), updated_at = VALUES(updated_at);

CALL sp_add_col('messenger_contacts', 'channel_account_id', 'VARCHAR(191) NULL AFTER channel');
CALL sp_add_col('messenger_contacts', 'channel_account_name', 'VARCHAR(191) NULL AFTER channel_account_id');
CALL sp_add_col('whatsapp_contacts', 'phone_number_id', 'VARCHAR(191) NULL AFTER wa_id');
CALL sp_add_col('whatsapp_contacts', 'channel_account_name', 'VARCHAR(191) NULL AFTER phone_number_id');
CALL sp_add_col('ch_messages', 'source_account_id', 'VARCHAR(191) NULL AFTER sender');
CALL sp_add_col('ch_messages', 'source_account_name', 'VARCHAR(191) NULL AFTER source_account_id');

UPDATE messenger_contacts c
JOIN messenger_settings s ON c.channel = 'messenger'
SET c.channel_account_id = s.page_id, c.channel_account_name = s.page_name
WHERE c.channel = 'messenger' AND c.channel_account_id IS NULL;

UPDATE messenger_contacts c
JOIN messenger_settings s ON c.channel = 'instagram'
SET c.channel_account_id = s.instagram_business_account_id,
    c.channel_account_name = s.instagram_username
WHERE c.channel = 'instagram' AND c.channel_account_id IS NULL;

UPDATE whatsapp_contacts c
JOIN whatsapp_settings s
SET c.phone_number_id = s.phone_number_id,
    c.channel_account_name = COALESCE(NULLIF(s.verified_name, ''), NULLIF(s.display_phone_number, ''))
WHERE c.phone_number_id IS NULL;

ALTER TABLE messenger_contacts DROP INDEX uq_messenger_contacts_psid;
ALTER TABLE messenger_contacts DROP INDEX uq_messenger_contacts_channel_psid;
ALTER TABLE messenger_contacts
  ADD UNIQUE KEY uq_messenger_contacts_channel_account_psid (channel, channel_account_id, psid);

ALTER TABLE whatsapp_contacts DROP INDEX uq_whatsapp_contacts_wa_id;
ALTER TABLE whatsapp_contacts
  ADD UNIQUE KEY uq_whatsapp_contacts_account_wa_id (phone_number_id, wa_id);
