ALTER TABLE service_subscription_payments
  ADD COLUMN IF NOT EXISTS platform_plan_id VARCHAR(64) NULL;
