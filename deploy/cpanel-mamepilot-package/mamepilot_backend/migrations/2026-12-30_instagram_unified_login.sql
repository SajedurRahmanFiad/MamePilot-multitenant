ALTER TABLE messenger_settings
  ADD COLUMN IF NOT EXISTS instagram_client_business_id VARCHAR(64) NULL AFTER instagram_business_account_id,
  ADD COLUMN IF NOT EXISTS instagram_config_id VARCHAR(64) NULL AFTER instagram_client_business_id;
