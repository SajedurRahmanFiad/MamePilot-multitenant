ALTER TABLE messenger_settings
  ADD COLUMN IF NOT EXISTS instagram_auth_type VARCHAR(24) NULL AFTER instagram_access_token,
  ADD COLUMN IF NOT EXISTS instagram_token_expires_at DATETIME NULL AFTER instagram_auth_type;
