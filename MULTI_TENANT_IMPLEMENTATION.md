# Multi-Tenant SaaS Test and Implementation Status

## Installed and tested locally

- Installed the central MariaDB database `mamepilot_platform` using `deploy/central-platform-schema.sql`.
- Created a local platform administrator and starter subscription plans.
- Provisioned two independent tenants and tenant databases with current Mame Pilot schema and migrations.
- Corrected a forward foreign-key reference in `backend/database/schema.sql` that prevented fresh tenant database installation; regenerated `schema-only.sql`.
- Added tenant-safe seed data; new tenant databases do not receive the legacy sample developer account.
- Used AES-256-GCM encryption for tenant database credentials because the local PHP runtime does not have Sodium enabled.
- Preserved the original tenant hostname through Vite's API proxy.
- Removed ad hoc root-level probes, scripts, local API response dumps, and test files after reviewing them individually. Maintained tests under `tests/` and `backend/bin/` remain.

## Local integration checks passed

- Platform administrator login.
- Provisioning of two separate tenant databases.
- Tenant owner login and authenticated session bootstrap.
- Rejection of a tenant token on a different tenant hostname.
- Tenant suspension blocks host resolution; reactivation restores it.
- All provisioning steps complete for both tenants.
- Fresh schema forward-reference check and tenant-seed safety check.
- Frontend production build and PHP syntax checks.

## Remaining before production

- Provisioning is currently synchronous; it is not yet a durable queue-worker workflow.
- No custom-domain ownership verification, DNS-provider adapter, or automatic TLS issuance.
- No cPanel database provisioning adapter.
- No tenant backup/restore service or UI.
- Full cache, storage, queue, and scheduled-task isolation is not yet integrated throughout the legacy modules.
- Central Meta webhook routing and migration/import of the legacy license server and standalone customer databases remain incomplete.
- Production deployment, public DNS/TLS, security review, monitoring, and load testing have not been performed.

See [MULTI_TENANT_SAAS.md](./docs/MULTI_TENANT_SAAS.md) for the operator test guide and production limitations.
