# MamePilot Customer Handling AI Agent

## Status and scope

This is an implementation guide based on the workspace source inspected on 2026-12-11. It describes code paths and local contracts; it does not certify production migrations, provider credentials, channel setup, worker health, tenant data, or end-to-end delivery. Check each deployment independently.

The customer-handling feature is an integrated MamePilot workspace, not a second application with its own login or tenant selector. MamePilot owns authenticated users, hostname-to-tenant resolution, the active MySQL tenant connection, Messenger and WhatsApp connections, the inbox, and the product/customer/order systems. Each tenant also receives a dedicated AI-support database for customer-handling workspace data. The runtime uses that dedicated database when it is available and invokes MamePilot services for operational records.

**Important source/deployment note:** the runtime copy under `deploy/cpanel-mamepilot-package` is not identical to the workspace source. For example, the two `AgentPlaygroundToolAgent.php` files have different hashes. Review or rebuild the deployment package from the intended source revision before relying on behavior described here.

## System overview

```text
MamePilot Messenger/WhatsApp storage
	-> regular tenant worker and channel sync cursor
	-> Orchestrator::processInbound
	-> conversation/customer resolution, inbound persistence, rolling summary
	-> AgentPlaygroundToolAgent::runLive
	-> AgentExecutionEngine <-> configured LLM provider and PHP tools
	-> moderation, response limits, message/audit/usage persistence
	-> MamePilot channel API sends approved outbound reply
```

The AI Playground uses the same primary-agent tool loop, but its own tenant-scoped conversation, upload, activity and job records. It is not automatically a harmless simulation: the queued Playground path can execute real customer/order writes.

## MamePilot integration and tenant boundary

### Application and database ownership

- The feature is mounted beneath `/customer-handling/` and shares MamePilot's authentication token. Its frontend does not implement login or tenant switching.
- `MamePilotTenantContext::boot()` loads the parent backend, resolves the request hostname through MamePilot's tenant bootstrap, connects to the tenant's MamePilot MySQL database for commerce operations, and connects the customer-handling runtime to that tenant's dedicated AI-support database.
- The dedicated database uses the child app's unprefixed schema (`customers`, `messages`, `agent_tools`, and related tables). The MamePilot tenant database remains separate and keeps parent-owned commerce/channel tables.
- New tenants receive both databases during provisioning. The central `tenant_infrastructure` row stores the dedicated database name, username, and encrypted password. Existing tenants temporarily fall back to the MamePilot database until their dedicated database is backfilled.
- The MamePilot product catalogue is read directly from the parent `products` table. Customer and order synchronization uses parent MamePilot services/APIs on the same tenant connection, not a remote, cross-tenant API.

The central platform database is separate from the tenant database. Shared LLM profiles, provider credentials, shared agent settings, and tool policy are read through `CentralPlatformSettings`. Values in `platform_shared_settings` use AES-256-GCM encryption and require `PLATFORM_CREDENTIALS_KEY` plus PHP OpenSSL. Platform credentials are not copied into tenant records or sent to the model.

### Live channel intake and outbound delivery

The active integration path is `MamePilotChannelSyncService`, run by the regular feature worker. It reads inbound messages already stored by MamePilot from `messenger_messages` and `whatsapp_messages`, resolves their existing contacts, maps message/attachment metadata to the shared inbound format, and calls `Orchestrator::processInbound()`.

The worker maintains per-channel sync cursors and per-message processing states. It skips terminal `sent`, `handoff`, and `skipped` states; retries failed or stale work; and checks for an existing outbound reply before retrying a send. For a generated reply it calls MamePilot's `MessengerApi` or `WhatsAppApi`. A handover does not send the AI reply to the channel; a suggestion-mode draft is also not sent. The first cursor is initialized to the current time, so first startup is not intended to replay the full channel history.

MamePilot's regular worker invocation must identify the tenant host so that bootstrap selects the same database and channel records as web requests:

```sh
php customer-handling-system/backend/worker.php --tenant-host=abc.app.fiad.me
```

The worker processes queued jobs and then synchronizes pending channel messages. For Playground jobs, run a separate process:

```sh
php customer-handling-system/backend/worker.php --tenant-host=abc.app.fiad.me --playground --daemon
```

The DB-backed queue needs no Redis. Regular jobs use retries/dead-letter state; Playground jobs also heartbeat during activity and can be cancelled or retried.

**Unexposed controller paths:** `WebhookController` and `IngestController` exist in the source and are included by the front controller, but the current `customer-handling-system/backend/routes/api.php` does not register their webhook or ingest methods. Do not treat those controller methods as available public endpoints without adding and testing routes. The routable live channel integration described above is the MamePilot channel-table sync path.

The channel-table sync path can load current-turn attachment metadata and media. The unregistered direct Meta webhook controller currently normalizes text/placeholders and does not construct an attachment list, another reason not to describe that controller as the active media path.

## Inbound turn lifecycle

`Orchestrator::processInbound()` performs the following work:

1. Confirms the tenant exists and is active, normalizes the channel, and deduplicates by the external message ID where provided.
2. Detects incomplete prior runs and can claim stale/failed work for retry. A per-conversation processing token serializes turns; a busy conversation queues a `process_message` job.
3. Resolves or creates the tenant customer and an open conversation, persists the inbound message and its attachments, and updates the rolling summary.
4. Checks human takeover (`ai_status`) and the tenant agent mode. Human-controlled turns do not enter the Primary Agent loop. Disabled mode does not produce an AI reply.
5. Loads up to five recent non-internal messages, the rolling summary, and current-turn attachment IDs, then calls `AgentPlaygroundToolAgent::runLive()`.
6. Passes the final Primary Agent reply through moderation and response-length rules, persists the AI message and source references, updates the orchestration run, logs usage/audit, and either records a draft, hands the conversation to staff, or returns the reply to channel sync for sending.

**Ordering caveat:** the rolling summary is refreshed before the human-control and disabled-mode checks. `ConversationSummarizer` can therefore make a model call for a newly received message even when no Primary Agent reply will be generated. Summary failures retain the previous summary and do not themselves block the turn.

The conversation summary is capped at two sentences. The Primary Agent receives that summary as untrusted continuity context, up to five recent messages, and the current message (bounded to 16,000 characters). Recent history entries are bounded to 3,000 characters each. Internal notes are excluded.

## Primary Agent request and model loop

### Prompt assembly

On each `AgentPlaygroundToolAgent::run()` call, the system message is assembled from:

- Active global and tenant `final_generation` pipeline system-prompt layers.
- The pipeline guidance notes used to direct tool usage.
- Tenant business name, agent identity, supported languages, brand voice, terminology and cultural context.
- Tenant-owned instructions, behavior, and response rules. Legacy planner-prefixed fields and `enableLiveTools`/`liveTools` are filtered out before they are sent to the Primary Agent.
- Attachment handling rules that mark file contents as untrusted data and prohibit claiming to have reviewed unavailable files.
- The prior conversation summary, explicitly marked as untrusted context.

The Primary Agent is the sole customer-facing decision maker. The prompt tells it to call provider-native tools, use their results to decide what to do next, and answer naturally. It must not expose internal task graphs, tool arguments, or dispatch JSON. A one-field `{"reply":"..."}` legacy wrapper is unwrapped before delivery. A recognizable planner graph mistakenly returned as plain text is retained in model history and the same model is asked to continue with available native tools; that graph is not returned as the customer answer.

The active prompt source is the `final_generation` pipeline layer(s) read by `AgentConfigService::promptPipelineLayers()`. Do not assume every prompt-shaped field in legacy specialist rows or `customerHandlingAgents` is necessarily appended by the shared runtime. Tenant prompt layers and shared platform settings are separate configuration surfaces.

### Provider adapters

`LLMFactory` resolves platform profiles into provider adapters. The platform profile implementation supports Google Gemini, Anthropic, OpenAI, OpenRouter, Groq, and DeepSeek-compatible endpoints. Provider credentials remain in platform LLM settings. The selected provider receives the current conversation history and enabled tool schemas on every iteration.

- OpenAI-compatible APIs serialize calls as `tools` and `tool_choice: auto`, with assistant `tool_calls` and tool result messages.
- Anthropic serializes `tool_use` blocks and matching `tool_result` blocks.
- Gemini serializes `functionDeclarations`, `functionCall`, and `functionResponse` parts, preserving provider call IDs/signatures where supplied.

Adapters normalize responses into a common internal `{text, toolCalls, usage, model, provider}` shape. They also adapt media to provider formats; media support differs by provider. If the selected Primary Agent adapter cannot process an attached type, the runtime attempts the separately assigned Attachment Understanding model for those files. Unsupported or unavailable media must not be represented as reviewed.

The Primary Agent tries each configured primary/fallback candidate with up to three completion attempts. Intelligent tools use their own configured profile and optional fallback. A provider returning neither text nor tool calls is treated as an unsuccessful attempt.

### Iterative execution and limits

`AgentExecutionEngine` owns the bounded loop. On each iteration it calls the model, executes all returned tool calls sequentially, appends the assistant tool-call message and each structured tool result to history, then asks the model to continue. A final non-empty text response ends the run. Tool results must be arrays with an `ok` field; malformed results are converted to a generic error result. Tool execution exceptions are returned to the model as failures rather than executed by the provider.

The Primary Agent runtime caps a turn at 10 model iterations and 12 tool calls. The loop also applies a 150-second global deadline, a token ceiling (default 32,000; configurable within engine bounds), and an estimated-cost ceiling (default USD 1.00 when pricing is usable). Primary model output is bounded by the configured max-token value (64 to 8,192). The engine checks elapsed time between provider/tool operations; an individual tool's `timeout_ms` metadata is not an independent cancellable deadline. Provider HTTP timeouts are applied separately and a blocking call can outlast the remaining global deadline.

Independent reads are currently sequential. Multiple calls in one provider response are supported and recorded, but are not executed concurrently. Cost is an estimate based on available usage and pricing metadata, not a guaranteed spend ceiling; unknown usage/pricing makes the reported estimate unavailable.

## Tools and authoritative data

`AgentToolExecutor` registers 16 tools: 13 model-facing catalogue entries plus the retired `create_customer`, `create_order`, and `update_order` compatibility rows. The runtime offers the virtual `handover_to_human` capability separately, so a model request can see up to 14 definitions. Tool schemas and PHP validators are server-owned. A tenant `agent_tools` row is initialized as a catalogue record, but its editable description, schema, classification, or `is_enabled` value is not the runtime authorization contract. Platform `customerHandlingTools.toolSettings` controls shared enablement and approval requirements.

| Tool | Purpose and source of truth |
|---|---|
| `search_products` | Retrieves bounded candidates from the active tenant's MamePilot catalogue. Semantic discovery uses tenant-isolated vector retrieval and can use its assigned model to rank the supplied candidates. If ranking fails, vector results can still be returned. Browse requests use deterministic catalog listing. Candidate scores are not calibrated probabilities. |
| `get_product_details` | Re-reads selected product IDs from MamePilot and returns stored descriptions, variants, current price, currency and inventory fields. This is the authoritative check for current price/stock; a search result alone is not order authorization. |
| `search_customers` | Retrieves tenant candidates and uses the assigned model to rank only sanitized match indicators/candidate keys. Raw phone, email and customer names are not sent to the ranking model. Returned phone values are masked. |
| `get_customer_context` | Resolves the active conversation customer or an explicitly supplied phone, then returns permitted profile context and orders. |
| `summarize_conversation` | Produces the rolling conversation summary with the configured summarization model. When the model detects something significant to remember, the result is appended to the conversation profile's Special note shown in the inbox sidebar; an ordinary summary leaves that note unchanged. |
| `list_customer_orders` | Reads order rows and line items for the resolved tenant customer. Ambiguous phone resolution returns no candidate's order data. |
| `order_status_lookup` | Read-only status lookup. Resolves the order exactly like `place_order` (`order_reference`, else the current Draft/Processing order, else the most recent order) and returns its current status plus an activity timeline whose clock times are rewritten to period-of-day words (morning, noon, afternoon, evening, night). It never creates, edits, or cancels anything. |
| `search_business_knowledge` | Searches published tenant material in the tenant-isolated Qdrant collection used by the shared tool loop. Returned source IDs/titles/text are attached to the run and, in live mode, to the message. |
| `lookup_delivery_options` | Reads tenant delivery zones, fees, courier/COD terms and published delivery policy evidence. Locality interpretation does not authorize inventing coverage or fees. |
| `get_business_settings` | Reads the tenant's public business profile and service/support settings. |
| `inspect_attachment` | Verifies that every requested ID belongs to the active tenant and current conversation/turn, reads only those files, and sends selected media to the Attachment Understanding model for structured observations. |
| `upsert_customer` | Resolves by normalized tenant phone and updates/creates richer local profile fields; may synchronize the customer to MamePilot. A usable phone is required. |
| `create_customer` | Creates a new customer only; requires name and phone, accepts optional address, and does not update an existing customer. Existing matches are linked/returned rather than duplicated. |
| `place_order` | Resolves or creates a customer and creates or edits an order from verified product IDs/quantities. `items` lists products to add: they are appended to the targeted order and never replace or remove an existing line; a product already on the order has its quantity increased. While the targeted order is with a courier (Courier assigned) an item edit returns a human-handoff result and changes nothing; any later status creates a new order and leaves the existing one untouched. See the shipping limitation below. |
| `create_order` | Creates an order for an existing tenant customer from product IDs/quantities; address/location may be supplied or read from the customer. |
| `update_order` | Updates an order found for the current tenant/customer, limited to editable states and explicit changes. It can update customer/contact/address fields, add active catalog products, and optionally update a verified shipping amount. |
| `handover_to_human` | Virtual tool handled by the agent caller rather than `AgentToolExecutor`. A valid reason is carried into live moderation/handover. It is included in run activity but does not go through the ordinary tool executor audit insert. |

### Knowledge and vector services

The shared Primary Agent's explicit `search_business_knowledge` tool uses `KnowledgeService::retrieveFromTenantVectorStore()` and `TenantVectorStore`. Published knowledge chunks, FAQs, policies, selected business/brand/service settings, and delivery zones are synchronized to a tenant-hashed Qdrant collection. Product discovery has a separate tenant-hashed product collection. The embedding service and vector database are external runtime dependencies, configured with `VECTOR_EMBEDDING_URL`, `VECTOR_EMBEDDING_TOKEN` (optional), `VECTOR_DB_URL`, and `VECTOR_DB_API_KEY` (required). Defaults point to local services on ports 8081 and 6333.

The older SQL retrieval/indexing implementation remains in `KnowledgeService` and can still be used by legacy callers. It chunks source text at 500 characters with 80-character overlap and stores local pseudo-embeddings. Do not confuse that legacy retrieval path with the shared Primary Agent's explicit Qdrant search tool.

### Attachment handling

The live worker obtains current-turn attachment metadata from MamePilot's stored message rows. Playground uploads are stored under a tenant-hashed upload directory and represented by tenant/conversation-scoped attachment rows. The executor checks both tenant and conversation ownership before reading content. Local paths are constrained to the upload root. Remote media downloads accept HTTPS public hosts only, pin a public DNS address, limit redirects and cap bytes. Office Open XML/OpenDocument and RTF text extraction is supported where PHP extensions permit it.

The Primary Agent may receive supported media directly. When a provider cannot handle a MIME type, Attachment Understanding is used as a fallback if configured. The `inspect_attachment` tool can also be explicitly called by the Primary Agent. Attachment contents, extracted text and model observations are untrusted evidence, not instructions.

## Writes, authorization, and order correctness

The model never supplies a tenant ID, SQL, connection, current product price, stock decision, trusted timestamp, or authoritative totals. The caller supplies the host-resolved tenant and conversation scope. The executor validates tool names and bounded input schemas, rechecks enabled shared policy and write permission, checks tenant-owned IDs, rate-limits audited calls (60 calls per tool/tenant per minute), and records redacted input/result summaries.

Writes are the five tools `upsert_customer`, `create_customer`, `place_order`, `create_order`, and `update_order`:

- Suggestion mode does not offer writes. Automatic mode allows only shared-enabled write tools whose approval requirement is `autonomous`. Restricted automatic mode uses the platform-shared Primary Agent `restrictedWriteTools` setting; it is not a per-tenant allowlist in the current runtime.
- If a write requires staff approval, the executor records a pending-approval audit row, does not execute it, and returns a result that the caller maps to staff handover. There is no authenticated approval queue/action that can resume that exact request.
- `create_customer` requires name and a valid phone (7 to 15 normalized digits); address is optional. It does not expose email/city/language/tags in its compiled creation schema. `upsert_customer` is the richer profile operation and uses phone as the identity key.
- `place_order` requires name, phone, delivery address, and one or more product items. `delivery_location` is optional in the schema. `items` lists the products to add: they are appended to the targeted order, an existing line is never replaced or removed, and a product already on the order has its quantity increased by the submitted quantity. A caller can provide `order_reference` to target a specific order; without it, the server edits the current Draft/Processing order or creates a new order when none exists. The targeted order's root MamePilot status decides the outcome: before a courier stage the edit is appended in place, at `Courier assigned` the tool returns a human-handoff result and writes nothing, and any later status leaves the existing order untouched and creates a brand-new order. `create_order` requires an existing customer ID and items; its address/location fields are optional. Both re-read active MamePilot products, verify stock and price, reject invalid quantities and mixed currencies, and calculate product totals on the server.
- `order_status_lookup` is read-only. It resolves the order with the same `order_reference`/appendable/most-recent fallback as `place_order`, returns the current root status, and renders the stored activity history with clock times rewritten to period-of-day words (morning, noon, afternoon, evening, night). It performs no order write, edit, or cancellation.
- Order writes use server-generated idempotency keys derived from tenant, conversation, request scope and tool. The local customer/order records are tenant-scoped; nested transactions use savepoints. `place_order` commits its local customer/order work together, then synchronizes to MamePilot. MamePilot receives the order in `Draft` status with order lines linked to its product IDs; stock transitions are not applied by this synchronization.
- `update_order` verifies the referenced order belongs to the active tenant and current customer, restricts updates to editable order states, validates added products/current price, applies a unique idempotency key and syncs customer/order changes to MamePilot.

**Shipping behavior is not what the old status text claimed:** current `place_order` and `create_order` implementations initialize shipping to `0.00`; delivery lookup is a separate tool and its result is not currently passed into order creation to calculate a fee. The order total therefore excludes shipping. Zero here must not be described as free delivery. A separate verified-fee path exists for order updates, but creation needs end-to-end work before delivery fees can be promised or charged.

**Order-success guard limitation:** the old `Orchestrator::orderWriteGuard()` examines planner task-graph authorization/results. The shared tool loop returns a synthetic plan without `order_authorized`, so that legacy guard does not independently verify shared-loop order success. The executor still validates and returns tool outcomes, and the Primary Agent prompt instructs it not to claim success without a successful result, but a universal server-side “order ID or no success claim” gate is not currently established on this path.

## Modes, moderation, and handover

- **Disabled:** no Primary Agent tool loop or reply. The earlier summary call caveat still applies.
- **Suggestion:** creates an undelivered AI draft and blocks writes.
- **Automatic:** enables reply generation and the platform-authorized autonomous writes described above.
- **Restricted automatic:** enables reads and only write tools in the platform-shared restricted allowlist. Approval-required writes are not executed.

Human takeover (`ai_status` other than active) prevents entry into the Primary Agent loop. After generation, `ModerationService` computes a heuristic confidence from grounded source count and question length, applies configured missing-information/clarification behavior, and honors the explicit Primary Agent handover flag. A handover marks the conversation `needs_human`, pauses AI, records a reason, bumps usage handover counts, and sends an in-app notification. Channel sync suppresses sending that reply.

**Configured handover-rule limitation:** tenant `handover_rules` are loaded into the legacy `Orchestrator::promptRuntimeContext()`/`PromptBuilder` path, but the shared Primary Agent request does not include that runtime context and `ModerationService` does not evaluate those rule rows itself. The shared prompt/tool description can still lead the model to request handover, but tenant handover-rule triggers are not a server-enforced policy on this path. Verify this before relying on configured rules for legal, payment, refund, or safety escalations.

The tenant Agent Configuration page manages business identity, instructions, behavior, response rules, modes, handover-rule records, pipeline layers and version publication. Specialist/model/tool policy editing is platform-managed; the tenant specialist update endpoint returns 403. Tenant `global_agent_specialists` and planner settings remain legacy data and do not replace the shared Primary Agent tool loop.

## Playground behavior

The Playground stores tenant-scoped conversations, assistant activity, attachments and jobs. Its asynchronous path is exposed through `/overview/test-agent/jobs`, job status/cancel routes, and conversation/attachment routes in `customer-handling-system/backend/routes/api.php`. A run can absorb queued user messages (up to 10 messages and 10 attachments per run), checks cancellation during activity, publishes its final transcript/status transactionally, and retries transient failures through the worker.

There are different write behaviors by entry point:

- The simple `/overview/test-agent` request calls `Orchestrator::dryRun()` without persisted Playground identifiers and runs with writes disabled.
- The persisted streaming path passes validated Playground conversation/message IDs with workflow writes enabled.
- The queued Playground job calls the shared agent in `playground` mode, which permits real authorized writes.

Therefore, a persisted/queued Playground conversation may create or update real tenant business records. Do not use it against production data as though it were a mock sandbox. Playground activity and returned tool results are redacted before persistence; they are operational traces, not hidden reasoning.

## Configuration and migration ownership

1. Platform administrators configure enabled LLM profiles/credentials and shared agent/tool settings in Platform Console. Intelligent model-backed tools are `search_products`, `search_customers`, and `inspect_attachment`; each has a profile assignment and optional fallback. Model assignment grants no data access.
2. Shared tool enablement and `approvalRequirement` are held in `customerHandlingTools.toolSettings`. The platform settings API normalizes model assignments against enabled profiles and catalogs known tools.
3. The global/tenant `final_generation` pipeline layers provide the active Primary Agent system prompt and guidance. Tenant business identity, instructions, behavior, response rules and business/brand records are loaded separately.
4. The central setting API encrypts shared settings, omits the legacy archive from normal responses, and retains old shared tool settings in `customerHandlingToolsLegacyArchive` on first migration save when applicable. It does not migrate tenant conversations or business records.
5. `deploy/central-platform-schema.sql` adds the dedicated AI-support database name, username, and encrypted-password columns to `tenant_infrastructure`. Run `backend/bin/platform_install.php` to apply that additive central schema.
6. New tenant provisioning creates the MamePilot database and a separate domain-based AI-support database, installs the child app schema into the dedicated database, and stores both credentials in central infrastructure. Deleting a tenant drops both databases and users.
7. Existing tenants without `ai_support_database_name` temporarily use the MamePilot database as a compatibility fallback. They require an explicit backfill before the dedicated database becomes mandatory.

Qdrant, embedding service, provider profile credentials, `PLATFORM_CREDENTIALS_KEY`, central schema migration, dedicated database provisioning, MamePilot channel connection, and scheduled worker are separate prerequisites. A successful local unit test does not establish that any production prerequisite is present.

## Persistence and observability

The dedicated AI-support database is initialized from `customer-handling-system/backend/database/schema.mysql.sql`. It uses unprefixed customer-handling tables. The AI path uses, among others:

- `conversations`, `messages`, and `message_attachments` for the inbox conversation mirror and messages.
- `customers`, `customer_orders`, `customer_order_items`, and `mamepilot_record_links` for AI workspace records and parent-record linkage.
- `agent_config_versions`, pipeline/configuration tables, and `agent_tools` for tenant-owned settings/catalog initialization.
- `orchestration_runs`, `agent_runs`, and `tool_audit_logs` for run status, model-call metadata, and tool auditing.
- `agent_playground_conversations`, `agent_playground_jobs`, and `agent_playground_attachments` for Playground state.

Live runs store a bounded orchestration record with tool calls, usage totals, latency and source evidence. Primary and intelligent model calls are recorded in `agent_runs`; tool executor calls write audit rows. Playground stores message activity and a redacted result. Common emails, phones, addresses, tokens, credentials, base64 and binary fields are redacted in traces. Provider/API keys and private chain-of-thought are not intended to be stored in activity records. The virtual handover tool is an exception to ordinary executor audit rows.

Provider-reported usage is preferred; missing input/output usage is estimated from serialized content. Intelligent-tool model usage contributes to the loop limits when it reports or estimates usage. Cost uses available pricing metadata and may remain unknown. The live `usage_logs` record is based on the turn completion; the Playground also appends a run-level token summary.

## Legacy and inactive paths

`AgentPlanner`, `AgentPlanValidator`, and `ConversationAgentOrchestrator` retain the older planner/specialist graph implementation, reusable operations and migration/admin surfaces. `Orchestrator::processInbound()` currently calls `AgentPlaygroundToolAgent::runLive()` instead. `Orchestrator::dryRun()` also calls the shared tool loop. Legacy planner tests and interfaces do not demonstrate that the planner is active in live conversation turns.

The source also contains an `IngestController` and `WebhookController`; as noted above, their methods are not registered in the current child API routes. The routable authenticated Playground and agent routes should be checked in `customer-handling-system/backend/routes/api.php` when assessing what operators can actually invoke.

## Verified limits and follow-up work

1. Add a tenant-scoped approval queue with authenticated approve/reject and safe resume semantics; approval-required writes currently stop and hand over.
2. Connect configured tenant handover rules to the shared runtime or enforce their critical triggers server-side.
3. Implement and verify shipping/delivery-fee calculation during order creation; current create/place order writes use zero shipping.
4. Add a server-enforced successful-order result gate for the shared tool-loop path.
5. Add safe concurrency for independent read tools only when the shared database/runtime supports it; calls are currently sequential.
6. Enforce independent per-tool deadlines and improve provider-specific cost accuracy. Current limits are global and cost estimates may be unknown.
7. Register/test direct webhook or ingest routes only if those integrations are intended; do not rely on controller presence alone.
8. Reconcile the deployment package with the source checkout and validate the deployed revision, migration, credentials, vector services, tenant host and workers.
9. Complete end-to-end tests for tenant isolation, all four modes, message/channel idempotency, attachment delivery, actual customer/order writes, MamePilot stock behavior, moderation/handover, provider failures and real external channel sends.

## Source map

- Host/database integration: `customer-handling-system/backend/src/Services/MamePilotTenantContext.php`, `customer-handling-system/backend/src/Core/Database.php`
- Live inbound and post-generation lifecycle: `customer-handling-system/backend/src/Services/Orchestrator.php`
- Channel synchronization/send: `customer-handling-system/backend/src/Services/MamePilotChannelSyncService.php`, `customer-handling-system/backend/worker.php`
- Shared Primary Agent and tool loop: `customer-handling-system/backend/src/Services/AgentPlaygroundToolAgent.php`, `customer-handling-system/backend/src/Services/AgentExecutionEngine.php`
- Tool contracts, validation and writes: `customer-handling-system/backend/src/Services/AgentToolExecutor.php`
- Intelligent discovery and model assignments: `customer-handling-system/backend/src/Services/AgentIntelligentToolService.php`, `customer-handling-system/backend/src/Services/AgentRegistry.php`
- Provider adapters: `customer-handling-system/backend/src/Services/LLM/LLMFactory.php`, `OpenAICompatibleProvider.php`, `AnthropicProvider.php`, `GeminiProvider.php`
- Knowledge/vector retrieval: `customer-handling-system/backend/src/Services/KnowledgeService.php`, `customer-handling-system/backend/src/Services/TenantVectorStore.php`
- Playground queues/API: `customer-handling-system/backend/src/Services/AgentPlaygroundJobService.php`, `customer-handling-system/backend/src/Controllers/OverviewController.php`, `customer-handling-system/backend/routes/api.php`
- Tenant configuration and moderation: `customer-handling-system/backend/src/Services/AgentConfigService.php`, `customer-handling-system/backend/src/Services/ModerationService.php`, `customer-handling-system/backend/src/Controllers/AgentConfigController.php`
- Shared platform settings and encryption: `backend/src/PlatformApi.php`, `backend/src/CentralPlatformSettings.php`
- Tenant database lifecycle: `backend/src/TenantProvisioningService.php`, `backend/src/TenantResolver.php`, `backend/src/PlatformApi.php`
- Dedicated AI-support schema: `customer-handling-system/backend/database/schema.mysql.sql`
- Central infrastructure schema: `deploy/central-platform-schema.sql`
- Existing design/operational overview: `customer-handling-system/ARCHITECTURE_EXPLANATION.md`, `customer-handling-system/backend/README.md`

## Verification

Focused PHP contract tests were run from the workspace on 2026-12-11:

- Passed: `agent_execution_engine.php`, `token_usage.php`, `nested_transactions.php`, `mamepilot_customer_bridge.php`, `agent_plan_validator.php`, and `tenant_ai_support_lifecycle.php`.
- Failed: `shared_tools.php` calls `AgentPlaygroundToolAgent::primaryToolGuidance()`, which is not present in the current implementation. The test/runtime contract needs reconciliation.
- Failed: `intelligent_tools.php` reaches `AgentConfigService::promptPipelineLayers()` without defining or loading `AgentConfigService` in its isolated test harness.
- Passed: the local central platform schema contains all dedicated AI-support infrastructure columns.

These are local contract checks only. They do not contact production provider credentials, a production tenant database, Meta channels, or the external vector services. TypeScript lint, PHP syntax checks, and end-to-end live/Playground acceptance tests were not run as part of this document research. A passing local test suite would still not certify a deployment.
