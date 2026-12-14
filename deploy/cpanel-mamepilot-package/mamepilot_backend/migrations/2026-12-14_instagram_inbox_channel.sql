-- Add Instagram identity and channel separation to the existing Meta inbox.
ALTER TABLE messenger_settings
  ADD COLUMN IF NOT EXISTS instagram_business_account_id VARCHAR(64) NULL AFTER page_id,
  ADD COLUMN IF NOT EXISTS instagram_username VARCHAR(191) NULL AFTER instagram_business_account_id,
  ADD COLUMN IF NOT EXISTS instagram_subscribed TINYINT(1) NOT NULL DEFAULT 0 AFTER subscribed;

ALTER TABLE messenger_contacts
  ADD COLUMN IF NOT EXISTS channel ENUM('messenger','instagram') NOT NULL DEFAULT 'messenger' AFTER psid,
  DROP INDEX IF EXISTS uq_messenger_contacts_psid,
  ADD UNIQUE KEY IF NOT EXISTS uq_messenger_contacts_channel_psid (channel, psid);
