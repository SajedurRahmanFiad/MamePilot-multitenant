# MamePilot customer-handling backend

This PHP 8.1+ backend powers the integrated customer-handling feature at `https://<tenant-host>/customer-handling/`. MamePilot owns authentication, host-based tenant resolution, the active tenant database, channels, inbox, products, customers, and orders. The feature does not create a second login or operational database.

## Shared agent runtime

Live Messenger/WhatsApp handling and AI Playground use `AgentPlaygroundToolAgent` with the reusable iterative `AgentExecutionEngine`. The model receives bounded conversation context and registered tenant tools, can request tools across multiple iterations, receives structured results in the same model history, and ends with a final response or a controlled failure. Mode checks, tenant scope, tool enablement, schemas, write authorization, approvals, and idempotency remain server-side.

Primary agent behavior, the primary model assignment, intelligent-tool model assignments, and tool availability/approval settings are platform managed and shared across tenants. They are encrypted in the shared platform settings store and configured in Platform Console → Tools & Actions. Product discovery, customer search, and attachment inspection use their individually assigned intelligent model; ordinary database and business operations stay deterministic PHP services. Shared configuration does not provide access to tenant data: the active host-resolved tenant remains injected into every operation.

Tool calls, including independent reads, are presently executed sequentially. The runtime applies global iteration, call-count, token, estimated-cost, and elapsed-time bounds. Per-tool deadlines and safe concurrent execution are not implemented.

## Modes and writes

Disabled mode skips model generation. Suggestion mode stores an undelivered draft and blocks writes. Automatic mode allows enabled autonomous writes. Restricted automatic permits only tenant allowlisted writes; tools configured to require approval are audited and handed to staff without execution. There is no approval/resume UI or queue yet.

`create_customer` follows MamePilot's required name and phone fields, with optional address. `create_order` requires an existing tenant customer and product quantities; it reads address/location from the customer when available and calculates prices, shipping, totals, and timestamps on the server. `place_order` additionally resolves or creates the customer and therefore requires customer name/phone and delivery details. Both write paths use tenant-scoped idempotency and the existing transactional MamePilot order service. Playground writes affect real tenant data unless an explicit dry-run is selected.

## Tenant agent settings

Tenant users cannot edit specialist configuration; the tenant Agents page directs administrators to Platform Console. The tenant specialist endpoint rejects writes. Historical tenant `global_agent_specialists` rows are preserved but no longer provide live specialist/primary model settings. Tenant business identity, brand and conversation policy records remain tenant scoped. Platform model profiles and credentials remain protected in the platform settings store. Legacy centralized tool settings are archived on first save and retained for audit; divergent per-tenant specialist settings are not silently merged into shared behavior.

## Development and deployment

Run `npm run dev` from the repository root or this app folder to start the integrated local stack described by the root package scripts. A worker must use the tenant hostname so it resolves the same tenant as web requests. Deploy with MamePilot's deployment package and apply only additive migrations through the normal deployment process. Never run the standalone demo seeder against a MamePilot tenant database.

See [`../../docs/CUSTOMER_HANDLING_AI_AGENT.md`](../../docs/CUSTOMER_HANDLING_AI_AGENT.md) for implementation status, source references, verification, and remaining acceptance work.
