ALTER TABLE ch_customers
  MODIFY channel ENUM('whatsapp','messenger','instagram') NOT NULL DEFAULT 'whatsapp';

ALTER TABLE ch_conversations
  MODIFY channel ENUM('whatsapp','messenger','instagram') NOT NULL;

ALTER TABLE ch_failed_cases
  MODIFY channel ENUM('messenger','whatsapp','instagram') NOT NULL DEFAULT 'whatsapp';

ALTER TABLE ch_faqs
  MODIFY applicable_channel ENUM('All','WhatsApp','Messenger','Instagram','Website') NOT NULL DEFAULT 'All';

UPDATE ch_customers cu
JOIN messenger_contacts instagram_contact
  ON instagram_contact.psid = SUBSTRING(cu.external_id, 4)
 AND instagram_contact.channel = 'instagram'
LEFT JOIN messenger_contacts messenger_contact
  ON messenger_contact.psid = instagram_contact.psid
 AND messenger_contact.channel = 'messenger'
LEFT JOIN ch_customers existing
  ON existing.tenant_id = cu.tenant_id
 AND existing.external_id = CONCAT('ig_', instagram_contact.psid)
 AND existing.id <> cu.id
SET cu.external_id = CONCAT('ig_', instagram_contact.psid),
    cu.channel = 'instagram'
WHERE LEFT(cu.external_id, 3) = 'fb_'
  AND messenger_contact.id IS NULL
  AND existing.id IS NULL;

UPDATE ch_conversations c
JOIN ch_customers cu ON cu.id = c.customer_id AND cu.tenant_id = c.tenant_id
SET c.channel = 'instagram'
WHERE c.channel = 'messenger'
  AND cu.channel = 'instagram';

UPDATE ch_failed_cases fc
JOIN ch_conversations c ON c.id = fc.conversation_id AND c.tenant_id = fc.tenant_id
SET fc.channel = 'instagram'
WHERE c.channel = 'instagram';
