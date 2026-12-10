# MamePilot Customer Handling AI Agent

## Status

This document describes the implementation in this checkout as of 2026-12-10. It is an engineering status document, not a deployment certification. Production tenant migration state, provider configuration, and worker health must be checked in each environment.

The customer-handling feature is integrated into MamePilot. MamePilot remains the authority for login, hostname tenant resolution, the active tenant database connection, channels, inbox, products, customers, and orders.

## Architecture

Live Messenger/WhatsApp handling and AI Playground use `AgentPlaygroundToolAgent` and the shared `AgentExecutionEngine`. The engine retains the model/tool conversation, accepts multiple tool calls per model response, returns structured results to the model, and repeats until a final text response or a bounded failure. It enforces configured iteration, tool-call, elapsed-time, total-token, and estimated-cost limits. Tool results are validated as arrays with an `ok` field before being returned to the model. Provider/tool failures become error results or terminate the turn through the existing failure/handover path.

The loop is shared; its callers supply context, permissions, persistence, provider selection, and tool execution. Live mode saves an `orchestration_runs` record and `agent_runs` model-call records. Tool execution writes tenant-scoped audit rows. Playground persists its own messages, jobs, and activity. Neither path stores hidden chain-of-thought.

The Primary Agent receives enabled tool schemas as provider-native function/tool definitions on every iteration. OpenAI-compatible providers use `tools` with `tool_choice: auto`; Anthropic uses native `tools`/`tool_use`; Gemini uses `functionDeclarations`/`functionCall`. The adapters normalize calls and results to a shared internal format, then serialize the complete assistant-call/result history back to the same provider. The PHP executor remains responsible for schema checks, tenant scope, permissions, and side effects; the provider does not execute backend operations itself.

The shared Primary Agent instructions are appended to the actual model request on every turn. They make the Primary Agent the sole conversation decision-maker: call provider-native tools, use results to decide the next call, then answer naturally. It must never print task graphs, dispatch JSON, or tool-call arguments as customer text. For unresolved product discovery, it must call `search_products` before claiming the catalogue cannot be checked; returned IDs are then used with `get_product_details` for authoritative facts such as price and stock. It must not claim it lacks inventory access unless that details tool actually returns an error or unavailable result. The model still decides whether a tool is needed from the conversation context. Legacy tenant planner-only fields and `enableLiveTools` switches are filtered out before building the primary prompt.

Runtime context now reports `writesSuppressed` only when write tasks were explicitly dropped or an authorized order write was lost during failed planning/recovery. A failed read-only plan no longer inserts the order-specific “requested write was removed” directive into the Primary Agent prompt.

For compatibility with old structured prompts, a final response that is exactly a single-field `{"reply":"..."}` object is unwrapped before delivery. If the model mistakenly emits a recognizable planner task graph as text, the engine retains it in the same run history and asks the same model to continue using native tools on the next bounded iteration. It is never passed to the customer as a reply.

The legacy Overview Test Agent path previously ran the planner/specialist graph, made a separate structured-output call to the Primary Agent without tools, and replaced that reply with a generic unavailable-check message when planning failed. `Orchestrator::dryRun()` now uses the same provider-native Primary Agent loop as live and Playground. In the latest persisted Playground run inspected for this issue, the model returned a `search_products` task graph as plain text, with no provider tool call and no tool execution. The run's stored prompt still contained old tenant planner guidance and live-tool switches; these are now excluded from the Primary Agent prompt. The client displays tool names offered to the model in Primary Agent activity so a future run can distinguish a model decision error from missing tool availability.

Tool calls are currently executed sequentially, including independent reads. The shared-hosting PDO/runtime path does not have a safe concurrent database execution abstraction. The model may request multiple calls in one response and the engine preserves their call/result history, but parallel execution is not yet supported. Global execution limits are configured per tenant; individual tool `timeout_ms` metadata is not yet enforced as an independent deadline.

### Main model and intelligent tools

Primary/specialist model assignments, specialist instructions and settings, and tool configuration are platform managed and shared across tenants. Platform Console → Tools & Actions contains the primary model assignment and shared primary instructions, intelligent-tool model assignments, and tool availability. The platform settings are encrypted in the shared platform settings store. AgentRegistry reads shared specialist/primary configuration on each lookup; tenant `global_agent_specialists` rows are retained as legacy data and are no longer the runtime source. Tenants cannot update specialist settings through the tenant Agent Configuration API. Tenant business identity/brand context remains sourced from tenant data and is injected separately as business context.

The platform-shared `customerHandlingTools` setting is normalized to `toolCatalogVersion` and `toolModelAssignments`. Assignments map intelligent tool names to enabled shared LLM profile IDs and optional fallbacks. `search_products`, `search_customers`, and `inspect_attachment` are marked as model-backed capabilities. Their calls resolve the profile through `AgentIntelligentToolService`; deterministic catalog, customer/order, business-profile, delivery, and knowledge operations use PHP/database services.

Product discovery retrieves a bounded set of tenant catalog candidates and passes those candidates to the assigned discovery model for ranking. Prices and stock are read from tenant catalog records. Attachment inspection first verifies attachment ownership against the active tenant and conversation, then supplies only the selected media to the assigned attachment model. Knowledge search retrieves tenant-scoped published material; structured current facts remain database-backed.

“Specialists” are legacy names for reusable capability implementations and configuration surfaces. They are not a second conversation workforce and are not dispatched as a task graph for ordinary customer turns. Deterministic specialist logic belongs in PHP tools; only capabilities that require semantic interpretation (currently product/customer discovery and attachment understanding) may call their assigned specialized model behind a tool. The Primary Agent decides when those tools are useful. Planner, intent-router, and other specialist code remains for compatibility and admin migration, but does not replace the shared tool loop.

## Tool registry and execution safety

`AgentToolExecutor` owns the deterministic tenant tools and schemas. Platform `customerHandlingTools.toolSettings` controls shared tool availability and write approval policy. Tenant `agent_tools` rows are used only to ensure tenant tool catalog initialization; their editable enablement, description, schema, and classification do not override the compiled server contracts or platform policy. The model cannot supply a tenant ID, SQL, or a database connection. The runtime injects the active host-resolved tenant and conversation scope, and backend authorization and tenant data validation remain authoritative.

Current capabilities include product discovery/details, tenant knowledge search, customer context/search, customer order history, delivery options, business settings, attachment inspection, customer upsert/create, order create/update, and human handover. Platform tool availability and model assignment are shared; neither grants access to another tenant's data. Every tool invocation is scoped by the active tenant context.

The live caller passes audit and computed write permissions independently to the executor. Suggestion mode offers no writes. Automatic mode may write only through platform-enabled write tools whose shared approval requirement is `autonomous`. Restricted automatic mode offers only write tools in the bounded platform agent allowlist; the executor rechecks mode, allowlist, shared tool availability, approval requirement, and tenant-owned records before execution. Shared model assignments never authorize a tool.

## Agent modes

- **Disabled:** live orchestration returns before any model call or AI reply.
- **Suggestion:** generates and persists an undelivered draft; it does not send it. Writes are unavailable.
- **Automatic:** can send a reply and execute enabled, authorized autonomous writes.
- **Restricted automatic:** allows read tools and only the tenant's explicitly allowlisted write tools. A tool whose tenant configuration requires approval is not executed: a pending-approval audit record is written and the turn is handed to staff. There is not yet an approval UI/queue that can authorize and resume that specific tool request; `pending` records are audit/handover state, not a resumable job.

Permissions are enforced in PHP, not only described in prompts. Human takeover (`ai_status` not active) prevents AI processing. The model can request `handover_to_human`; server moderation and write-authorization failures can also route to staff.

## Order handling and limits

`create_customer` follows MamePilot's customer contract: name and phone are required; address is optional. Email, city, channel, language, and tags are not in its creation schema. `upsert_customer` remains the richer profile operation.

`place_order` is the higher-level order capability for a new or unresolved customer. It requires customer name/phone, delivery address/location, product IDs and quantities. The server supplies the idempotency key, timestamp, timezone, current prices, stock check, delivery fee, and totals. `create_order` is for an existing tenant customer; its model schema requires only customer ID and product IDs/quantities. Delivery address/location may be supplied when the existing profile lacks them. Current prices, stock, delivery-zone matching, shipping, totals, and timestamp are resolved by the backend. Missing or ambiguous delivery locations return a clarification result before order creation. Nested tenant transactions use savepoints so `place_order` customer and local order writes commit together. After commit, the existing MamePilot integration synchronizes the customer/order; the synced order is sent as `Processing` so MamePilot applies its stock transition and rechecks available stock. Retries reuse an inbound-message or Playground-job scoped idempotency key and do not create a second order.

`upsert_customer` remains available for customer-only profile updates. Playground writes are real tenant business operations, not simulations, unless the caller explicitly selects a supported dry-run path.

## Tenant ownership and legacy migration

Primary/specialist registry configuration and tool policies are stored in encrypted platform shared settings and managed from Platform Console → Tools & Actions. Primary and intelligent-tool model IDs reference enabled platform LLM profiles; credentials remain in protected platform LLM settings. Tenant specialist rows are not deleted, but are shadowed by the shared runtime configuration. Tenant business identity, brand, and conversation policy settings remain tenant scoped. Existing platform-level legacy tool mappings are preserved in the encrypted legacy archive. Divergent tenant specialist settings are not silently merged into shared behavior.

The platform setting API now accepts only `toolModelAssignments` for `customerHandlingTools`. On the first save of that setting, the previous encrypted setting is retained in the encrypted `customerHandlingToolsLegacyArchive`; old primary/role/attachment assignments are used to seed intelligent-tool assignments when possible. The archive is omitted from the normal settings response and is not deleted. No tenant business settings or conversations are migrated by that platform save. Operators should review intelligent-tool assignments after saving and keep an encrypted backup of pre-migration platform settings.

The old agent and planner implementation remains in the repository for compatibility and reusable code, but live channel turns now enter through the shared tool loop. No separate planner graph is required for ordinary live turns. Legacy planner tests and interfaces are not proof that the planner remains on the live path.

## Observability and context

The runtime receives recent conversation messages and the rolling summary, plus current-turn attachment IDs. It records model iteration and usage events, redacted tool inputs/results, orchestration status, latency totals, and source evidence. PII fields are redacted in tool traces. Debug traces are operational records; they must not contain private chain-of-thought.

The live wrapper records primary and intelligent model calls in `agent_runs`; usage events from primary and intelligent calls contribute to the turn's token and estimated-cost budget. Model call latency is recorded where the adapter provides timing. Cost enforcement depends on provider usage and configured pricing being available; when cost is unknown it cannot be treated as a precise ceiling. Per-tool timeouts and parallel execution are not independently enforced beyond the global deadline and PHP/provider timeouts.

## Relevant source

- Shared loop: `customer-handling-system/backend/src/Services/AgentExecutionEngine.php`
- Shared live/Playground entry point: `customer-handling-system/backend/src/Services/AgentPlaygroundToolAgent.php`
- Deterministic tool catalog/executor: `customer-handling-system/backend/src/Services/AgentToolExecutor.php`
- Intelligent model routing: `customer-handling-system/backend/src/Services/AgentIntelligentToolService.php`
- Tenant agent configuration: `customer-handling-system/backend/src/Services/AgentRegistry.php` and `AgentConfigService.php`
- Live channel orchestration and persistence: `customer-handling-system/backend/src/Services/Orchestrator.php`
- Shared agent and tool settings: `backend/src/PlatformApi.php`, `customer-handling-system/backend/src/Services/AgentRegistry.php`, and `components/platform-admin/SharedToolsActionsPanel.tsx`
- Tenant agent UI: `customer-handling-system/src/pages/AgentConfigPage.tsx`

## Verification performed

The following checks passed in this checkout:

- `npm run lint` from `customer-handling-system` (`tsc --noEmit`).
- PHP syntax checks for the shared runtime, tool executor, agent registry, live orchestrator, platform settings API, and agent config controller.
- `customer-handling-system/backend/tests/agent_execution_engine.php`
- A regression case for leaked planner JSON confirms the same run retries through a provider-native tool call and never returns that graph as final text.
- `customer-handling-system/backend/tests/shared_tools.php`
- `customer-handling-system/backend/tests/intelligent_tools.php`
- `customer-handling-system/backend/tests/token_usage.php`
- `customer-handling-system/backend/tests/agent_plan_validator.php`

These are unit/contract checks. They do not verify a real tenant database, provider credentials, live Messenger/WhatsApp delivery, Playground write behavior against production data, duplicate webhook races, or the full acceptance scenarios end to end.

## Remaining work and rollout limits

1. Add a real approval UI/queue with an authenticated, tenant-scoped authorize/reject action and safe resume semantics. Until then approval-required writes only produce an audit record and human handover.
2. Add safe parallel execution for independent read-only tools when a database/runtime abstraction supports it; today all tool calls execute sequentially.
3. Enforce each registered tool's own timeout and expose reliable provider-specific cost where available. Current safety bound is the global deadline plus model/token/cost estimates.
4. Complete end-to-end acceptance tests for live/Playground parity, tenant isolation, actual tenant mode enforcement, real order creation, webhook/worker retry idempotency, and provider/tool failures. Current tests are local PHP unit/contract checks and do not exercise a production tenant or external channel.
5. Review archived shared settings and intelligent-tool profile assignments before rollout. Apply additive tenant migrations using the normal MamePilot deployment process; this document does not assert production migration status.
