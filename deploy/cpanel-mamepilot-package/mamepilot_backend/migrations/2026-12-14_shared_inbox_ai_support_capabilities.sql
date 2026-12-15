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
