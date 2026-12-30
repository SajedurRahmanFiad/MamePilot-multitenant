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
