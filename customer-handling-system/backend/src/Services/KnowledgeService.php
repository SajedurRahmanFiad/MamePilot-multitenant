<?php
declare(strict_types=1);

/**
 * Knowledge retrieval (RAG): SQL-backed retrieval for existing Inbox paths
 * and tenant-isolated external-vector retrieval for the Playground.
 */
final class KnowledgeService
{
    public const CHUNK_SIZE = 500;
    public const CHUNK_OVERLAP = 80;

    /** Index a source as overlapping text chunks and deterministic pseudo-vectors. */
    public static function indexSource(string $tenantId, array $source, string $content, string $titlePrefix): int
    {
        Database::delete('knowledge_chunks', 'source_id = :sid', ['sid' => $source['id']]);
        $chunks = self::split($content);
        $i = 0;
        foreach ($chunks as $chunk) {
            $emb = LLMFactory::defaultProvider()->embed($chunk);
            Database::insert('knowledge_chunks', [
                'id' => Util::id('kc'),
                'tenant_id' => $tenantId,
                'source_id' => $source['id'],
                'chunk_index' => $i,
                'title' => $titlePrefix . ' · part ' . ($i + 1),
                'chunk_text' => $chunk,
                'embedding' => Database::json($emb),
                'tokens' => MockProvider::estimateTokens($chunk),
            ]);
            $i++;
        }
        Database::update('knowledge_sources', [
            'status' => 'ready',
            'chunks_count' => count($chunks),
            'last_indexed' => Database::now(),
            'last_content_update' => Database::now(),
            'error_reason' => null,
        ], 'id = :id', ['id' => $source['id']]);
        return count($chunks);
    }

    public static function split(string $text): array
    {
        $text = trim(preg_replace('/\r\n/', "\n", $text) ?? $text);
        if ($text === '') return [];
        $parts = [];
        $start = 0;
        $len = mb_strlen($text);
        while ($start < $len) {
            $parts[] = trim(mb_substr($text, $start, self::CHUNK_SIZE));
            $start += self::CHUNK_SIZE - self::CHUNK_OVERLAP;
        }
        return array_values(array_filter($parts));
    }

    /**
     * Retrieve top-K passages for a query within a tenant.
     * Strategy: keyword prefilter (LIKE), pseudo-vector cosine score, and keyword overlap.
     */
    public static function retrieve(string $tenantId, string $query, int $k = 4, bool $includeProducts = true): array
    {
        $keywords = Util::keywords($query);
        $candidates = [];

        // knowledge_chunks prefilter
        $params = ['tid' => $tenantId];
        $like = [];
        $i = 0;
        foreach (array_slice($keywords, 0, 8) as $kw) {
            $i++;
            $like[] = "LOWER(c.chunk_text) LIKE :kw$i";
            $params["kw$i"] = '%' . $kw . '%';
        }
        $where = $like ? ('AND (' . implode(' OR ', $like) . ')') : '';
        $rows = Database::fetchAll(
            "SELECT c.id, c.title, c.chunk_text, c.embedding, s.name AS source_name
             FROM knowledge_chunks c JOIN knowledge_sources s ON s.id = c.source_id
             WHERE c.tenant_id = :tid AND s.is_active = 1 AND s.status = 'ready' $where
             LIMIT 80", $params);
        foreach ($rows as $r) {
            $candidates[] = ['id' => $r['id'], 'sourceType' => 'knowledge_chunk', 'title' => (string) $r['title'] ?: $r['source_name'], 'text' => $r['chunk_text'], 'embedding' => $r['embedding']];
        }

        // Published FAQs
        $faqs = Database::fetchAll(
            "SELECT id, question, approved_answer AS body, status FROM faqs
             WHERE tenant_id = :tid AND status = 'Published' LIMIT 100", ['tid' => $tenantId]);
        foreach ($faqs as $f) {
            $body = $f['question'] . "\n" . $f['body'];
            if ($keywords && !self::anyKeyword($body, $keywords)) continue;
            $candidates[] = ['id' => $f['id'], 'sourceType' => 'faq', 'title' => 'FAQ: ' . $f['question'], 'text' => $body, 'embedding' => null];
        }

        // Product facts are provided by the catalog specialist so price and stock
        // come from the same authoritative row, not a free-form knowledge chunk.
        if ($includeProducts) {
            $products = array_slice(MamePilotService::catalogueProducts($tenantId), 0, 200);
            foreach ($products as $p) {
                $body = $p['name'] . ' ' . ($p['description'] ?? '') . ' price ' . $p['price'] . ' ' . $p['currency'];
                if ($keywords && !self::anyKeyword($body, $keywords)) continue;
                $candidates[] = [
                    'id' => $p['id'], 'sourceType' => 'product', 'title' => 'Product: ' . $p['name'],
                    'text' => $body . ' [' . $p['inventory_status'] . ', SKU ' . $p['sku'] . ']',
                    'embedding' => null,
                ];
            }
        }

        // Published policies
        $policies = Database::fetchAll(
            "SELECT id, name, category, full_text FROM business_policies
             WHERE tenant_id = :tid AND publication_status = 'Published' LIMIT 50", ['tid' => $tenantId]);
        foreach ($policies as $p) {
            $body = $p['name'] . "\n" . $p['full_text'];
            if ($keywords && !self::anyKeyword($body, $keywords)) continue;
            $candidates[] = ['id' => $p['id'], 'sourceType' => 'policy', 'title' => 'Policy: ' . $p['name'] . ' (' . $p['category'] . ')', 'text' => $body, 'embedding' => null];
        }

        if (!$includeProducts) {
            $brand = Database::fetchOne(
                'SELECT tagline, brand_voice, tone_pillars, preferred_terms, forbidden_terms, greeting_convention, cultural_nuances
                 FROM brand_identity WHERE tenant_id = :tid',
                ['tid' => $tenantId]
            );
            if ($brand) {
                $body = 'Tagline: ' . ($brand['tagline'] ?? '')
                    . "\nBrand voice: " . ($brand['brand_voice'] ?? '')
                    . "\nTone pillars: " . (json_encode(Database::decodeJson($brand['tone_pillars'] ?? null) ?? [], JSON_UNESCAPED_UNICODE) ?: '[]')
                    . "\nPreferred terms: " . (json_encode(Database::decodeJson($brand['preferred_terms'] ?? null) ?? [], JSON_UNESCAPED_UNICODE) ?: '[]')
                    . "\nTerms to avoid: " . (json_encode(Database::decodeJson($brand['forbidden_terms'] ?? null) ?? [], JSON_UNESCAPED_UNICODE) ?: '[]')
                    . "\nGreeting guidance: " . ($brand['greeting_convention'] ?? '')
                    . "\nCultural guidance: " . ($brand['cultural_nuances'] ?? '');
                $candidates[] = ['id' => 'brand_identity', 'sourceType' => 'brand', 'title' => 'Brand voice and identity', 'text' => $body, 'embedding' => null];
            }

            $profile = Database::fetchOne(
                'SELECT business_name, industry, business_description, website, contact_phone, support_email, business_hours_start, business_hours_end, time_zone, operating_locations
                 FROM business_profiles WHERE tenant_id = :tid',
                ['tid' => $tenantId]
            );
            if ($profile) $candidates[] = [
                'id' => 'business_profile',
                'sourceType' => 'business_profile',
                'title' => 'Business profile',
                'text' => json_encode($profile, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '',
                'embedding' => null,
            ];

            $service = Database::fetchOne(
                'SELECT customer_support_hours, support_phone, support_email, out_of_hours_behavior, default_greeting_message, out_of_hours_message
                 FROM service_settings WHERE tenant_id = :tid',
                ['tid' => $tenantId]
            );
            if ($service) $candidates[] = [
                'id' => 'service_settings',
                'sourceType' => 'service_settings',
                'title' => 'Customer support settings',
                'text' => json_encode($service, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '',
                'embedding' => null,
            ];

            $zones = Database::fetchAll(
                'SELECT zone, courier_partner, estimated_delivery, standard_fee, cash_on_delivery_available
                 FROM delivery_zones WHERE tenant_id = :tid ORDER BY zone LIMIT 50',
                ['tid' => $tenantId]
            );
            foreach ($zones as $index => $zone) $candidates[] = [
                'id' => 'delivery_zone_' . $index,
                'sourceType' => 'delivery_zone',
                'title' => 'Delivery zone: ' . (string) ($zone['zone'] ?? ''),
                'text' => json_encode($zone, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '',
                'embedding' => null,
            ];
        }

        if ($candidates === []) return [];

        $qEmb = Util::pseudoEmbedding($query);
        $scored = [];
        foreach ($candidates as $c) {
            $emb = $c['embedding'] ? Database::decodeJson($c['embedding']) : Util::pseudoEmbedding($c['text']);
            $score = Util::cosineSimilarity($qEmb, is_array($emb) ? $emb : []);
            // keyword overlap bonus
            $kwOverlap = $keywords ? (self::countKeyword($c['text'], $keywords) / count($keywords)) : 0;
            $score = $score * 0.7 + $kwOverlap * 0.3;
            $scored[] = ['id' => $c['id'], 'sourceType' => $c['sourceType'] ?? 'knowledge', 'title' => $c['title'], 'text' => $c['text'], 'score' => round(min(1.0, $score), 4)];
        }
        usort($scored, fn($a, $b) => $b['score'] <=> $a['score']);
        return array_slice($scored, 0, $k);
    }

    /** Rebuilds the tenant's Playground vector collection from authoritative tenant records. */
    public static function retrieveFromTenantVectorStore(string $tenantId, string $query, string $systemInstruction, int $k = 6): array
    {
        $documents = [];
        $chunks = Database::fetchAll(
            "SELECT c.id, c.title, c.chunk_text, s.name AS source_name
             FROM knowledge_chunks c JOIN knowledge_sources s ON s.id = c.source_id
             WHERE c.tenant_id = :chunk_tenant AND s.tenant_id = :source_tenant AND s.is_active = 1 AND s.status = 'ready'
             ORDER BY c.source_id, c.chunk_index",
            ['chunk_tenant' => $tenantId, 'source_tenant' => $tenantId],
        );
        foreach ($chunks as $chunk) {
            $documents[] = [
                'key' => 'knowledge_chunk:' . (string) $chunk['id'],
                'sourceType' => 'knowledge_chunk',
                'title' => trim((string) ($chunk['title'] ?? '')) ?: (string) ($chunk['source_name'] ?? 'Knowledge source'),
                'text' => (string) ($chunk['chunk_text'] ?? ''),
            ];
        }

        $faqs = Database::fetchAll(
            "SELECT id, question, approved_answer FROM faqs
             WHERE tenant_id = :t AND status = 'Published' ORDER BY created_at DESC LIMIT 500",
            ['t' => $tenantId],
        );
        foreach ($faqs as $faq) {
            $documents[] = [
                'key' => 'faq:' . (string) $faq['id'],
                'sourceType' => 'faq',
                'title' => 'FAQ: ' . (string) ($faq['question'] ?? ''),
                'text' => (string) ($faq['question'] ?? '') . "\n" . (string) ($faq['approved_answer'] ?? ''),
            ];
        }

        $policies = Database::fetchAll(
            "SELECT id, name, category, full_text FROM business_policies
             WHERE tenant_id = :t AND publication_status = 'Published' ORDER BY updated_at DESC LIMIT 200",
            ['t' => $tenantId],
        );
        foreach ($policies as $policy) {
            $documents[] = [
                'key' => 'policy:' . (string) $policy['id'],
                'sourceType' => 'policy',
                'title' => 'Policy: ' . (string) ($policy['name'] ?? ''),
                'text' => (string) ($policy['name'] ?? '') . "\nCategory: " . (string) ($policy['category'] ?? '') . "\n" . (string) ($policy['full_text'] ?? ''),
            ];
        }

        $brand = Database::fetchOne(
            'SELECT tagline, brand_voice, tone_pillars, preferred_terms, forbidden_terms, greeting_convention, cultural_nuances
             FROM brand_identity WHERE tenant_id = :t',
            ['t' => $tenantId],
        );
        if ($brand) {
            $documents[] = [
                'key' => 'brand_identity',
                'sourceType' => 'brand',
                'title' => 'Brand voice and identity',
                'text' => 'Tagline: ' . (string) ($brand['tagline'] ?? '')
                    . "\nBrand voice: " . (string) ($brand['brand_voice'] ?? '')
                    . "\nTone pillars: " . (json_encode(Database::decodeJson($brand['tone_pillars'] ?? null) ?? [], JSON_UNESCAPED_UNICODE) ?: '[]')
                    . "\nPreferred terms: " . (json_encode(Database::decodeJson($brand['preferred_terms'] ?? null) ?? [], JSON_UNESCAPED_UNICODE) ?: '[]')
                    . "\nTerms to avoid: " . (json_encode(Database::decodeJson($brand['forbidden_terms'] ?? null) ?? [], JSON_UNESCAPED_UNICODE) ?: '[]')
                    . "\nGreeting guidance: " . (string) ($brand['greeting_convention'] ?? '')
                    . "\nCultural guidance: " . (string) ($brand['cultural_nuances'] ?? ''),
            ];
        }

        $profile = Database::fetchOne(
            'SELECT business_name, industry, business_description, website, contact_phone, support_email, business_hours_start, business_hours_end, time_zone, operating_locations
             FROM business_profiles WHERE tenant_id = :t',
            ['t' => $tenantId],
        );
        if ($profile) {
            $documents[] = [
                'key' => 'business_profile',
                'sourceType' => 'business_profile',
                'title' => 'Business profile',
                'text' => json_encode($profile, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '',
            ];
        }

        $service = Database::fetchOne(
            'SELECT customer_support_hours, support_phone, support_email, out_of_hours_behavior, default_greeting_message, out_of_hours_message
             FROM service_settings WHERE tenant_id = :t',
            ['t' => $tenantId],
        );
        if ($service) {
            $documents[] = [
                'key' => 'service_settings',
                'sourceType' => 'service_settings',
                'title' => 'Customer support settings',
                'text' => json_encode($service, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '',
            ];
        }

        $zones = Database::fetchAll(
            'SELECT zone, courier_partner, estimated_delivery, standard_fee, cash_on_delivery_available
             FROM delivery_zones WHERE tenant_id = :t ORDER BY zone LIMIT 200',
            ['t' => $tenantId],
        );
        foreach ($zones as $index => $zone) {
            $documents[] = [
                'key' => 'delivery_zone:' . hash('sha256', (string) $index . ':' . (string) ($zone['zone'] ?? '')),
                'sourceType' => 'delivery_zone',
                'title' => 'Delivery zone: ' . (string) ($zone['zone'] ?? ''),
                'text' => json_encode($zone, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '',
            ];
        }

        if (trim($systemInstruction) !== '') {
            $documents[] = [
                'key' => 'primary_system_instruction',
                'sourceType' => 'primary_system_instruction',
                'title' => 'Shared Primary Agent system instructions',
                'text' => trim($systemInstruction),
            ];
        }

        TenantVectorStore::syncTenant($tenantId, $documents);
        return TenantVectorStore::searchTenant($tenantId, $query, $k);
    }

    private static function anyKeyword(string $text, array $keywords): bool
    {
        $lower = mb_strtolower($text);
        foreach ($keywords as $kw) {
            if (str_contains($lower, $kw)) return true;
        }
        return false;
    }

    private static function countKeyword(string $text, array $keywords): int
    {
        $lower = mb_strtolower($text);
        $n = 0;
        foreach ($keywords as $kw) {
            if (str_contains($lower, $kw)) $n++;
        }
        return $n;
    }
}
