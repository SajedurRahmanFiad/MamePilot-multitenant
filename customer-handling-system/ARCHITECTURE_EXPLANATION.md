# MamePilot customer handling

Customer handling is a tenant-scoped feature mounted at
`https://<tenant-host>/customer-handling/`. It is not a separately provisioned
application: the MamePilot deployment owns the hostname, authentication,
database connection, and channel integrations.

## Frontend

The React 19, TypeScript, and Vite frontend is built with the
`/customer-handling/` base path. MamePilot links to it from the tenant sidebar.
The child HTTP client sends MamePilot's `authToken`; it does not provide a
separate login or tenant selector. API requests are routed through the
deployment's `/customer-handling/api/` wrapper to the feature's PHP front
controller.

## Tenant boundary and data

`MamePilotTenantContext` resolves the tenant from the request hostname and
reuses MamePilot's authenticated user and tenant PDO connection. The feature's
AI workspace tables use the `ch_` prefix in that same tenant database. The
additive migration is
`../migrations/2026-12-10_customer_handling_ai_workspace.sql`; its resulting
DDL is also included in MamePilot's `../backend/database/schema-only.sql`.

MamePilot remains the source of truth for the product catalogue and operational
customer/order records. `MamePilotService` reads and writes those records
through the tenant connection and existing MamePilot services, rather than
calling a separately hosted MamePilot API. The feature keeps AI-specific
customer context and an idempotent workflow ledger in its namespaced tables,
linked to the corresponding MamePilot records. AI conversations, knowledge,
agent runs, and queued work also remain in the tenant's `ch_` workspace.

## Product boundaries

Authentication, tenant selection, Messenger, Instagram, and WhatsApp connections,
WooCommerce connections, and the shared inbox belong to MamePilot. The
customer-handling frontend does not expose standalone connection, inbox,
login, billing, or platform-administration pages. It reads shared channel
status and routes inbox and user actions back to the corresponding MamePilot
screens.

## Background work

The feature's worker must run with a tenant hostname so it resolves the same
tenant database and channel records as web requests:

```sh
php customer-handling-system/backend/worker.php --tenant-host=abc.app.fiad.me
```

Schedule the regular worker using the deployment's process manager or cron.
Long-running Playground jobs can use a separate
`--tenant-host=abc.app.fiad.me --playground --daemon` process. Production
deployment and worker scheduling are documented in
`./backend/README.md`.
