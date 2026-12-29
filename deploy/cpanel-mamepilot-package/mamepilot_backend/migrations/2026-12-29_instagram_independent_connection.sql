-- Keep the Instagram Page token separate from the Messenger Page token so
-- each channel can be connected and disconnected independently.
ALTER TABLE messenger_settings
  ADD COLUMN IF NOT EXISTS instagram_access_token TEXT NULL AFTER instagram_business_account_id;
