# Mame Pilot Multi-Tenant SaaS

This guide covers the current local testable SaaS foundation and its production prerequisites. It distinguishes working local behavior from infrastructure integrations that are not implemented yet.

## What is available now

- Separate central platform database and tenant database(s).
- Central administrator login, tenant listing/creation, provisioning status, suspend and reactivate actions.
- Hostname-based tenant resolution and a separate database login per tenant.
- Tenant-specific JWT claims; a token issued for one tenant is rejected on another.
- Tenant database schema and current migrations are installed during provisioning.
- Tenant-safe seed data and an initial administrator account.
- Central schema installation is repeatable and does not drop existing platform data.

Provisioning currently runs synchronously during the create request. The job and step states are persisted and failed runs can be retried, but the workflow is not yet a durable queue worker.

## Local test setup

This workspace has already been initialized for local testing:

- The local MariaDB database `mamepilot_platform` is installed.
- Two local tenants (`saas-smoke-one` and `saas-smoke-two`) have been provisioned and activated.
- Local database connection settings and platform secrets are stored in the ignored root `.env`; do not commit it.
- The local test accounts are development-only. Replace their passwords before using any shared or production environment.

If recreating the environment on another Windows machine:

1. Start MariaDB/MySQL.
2. Create a root `.env` from `.env.example`.
3. Configure `DB_HOST`, `DB_PORT`, `DB_USER`, `DB_PASS`, `DB_PROVISION_USER`, and `DB_PROVISION_PASS`.
4. Configure `CENTRAL_MODE_ENABLED=true`, the central DB connection variables, and a local test root domain such as `localhost`.
5. Generate independent random values of at least 32 characters for `APP_JWT_SECRET` and `PLATFORM_JWT_SECRET`. Set a random `PLATFORM_CREDENTIALS_KEY`; PHP OpenSSL is required.
6. For localhost testing, set `DB_TENANT_USER_HOST=127.0.0.1` and `PLATFORM_HOSTNAMES=localhost,127.0.0.1`.
7. Initialize the central database and an administrator:

   ```powershell
   & 'C:\xampp\php\php.exe' backend\bin\platform_install.php --name="Local Platform Admin" --email="admin@localhost.test" --password="use-a-unique-random-password"
   ```

   This creates `CENTRAL_DB_NAME`, applies `deploy/central-platform-schema.sql`, seeds starter plans, and creates or updates the administrator for the supplied email. Do not put the password into this document or commit it.

8. Start the PHP API in one terminal:

   ```powershell
   & 'C:\xampp\php\php.exe' -S 127.0.0.1:8001 -t backend\public backend\public\index.php
   ```

9. Start Vite in another terminal:

   ```powershell
   npm run dev
   ```

   Vite uses port 3000 and forwards `/api` requests to port 8001 while preserving the original hostname for tenant resolution.

## Try it in the browser

1. Open `http://localhost:3000/#/platform`.
2. Sign in with the platform administrator credentials created above.
3. Create a test tenant. Choose a unique slug, owner details, and an owner password of at least 12 characters.
4. Wait for the synchronous provisioning request to finish. Confirm the tenant and provisioning status show `active` and `completed`.
5. Open `http://<slug>.localhost:3000/#/login`, then sign in using the owner phone number and password entered during creation.
6. Repeat with a second tenant. A bearer token from the first tenant must not authenticate against the second.

On this initialized workspace, the smoke-test hosts are `saas-smoke-one.localhost` and `saas-smoke-two.localhost`. The owner login is the phone number and password used for the smoke test. These are local-only accounts.

## Commands

The package script is available when PHP is on `PATH`:

```powershell
npm run platform:install -- --name="Platform Admin" --email="admin@example.com" --password="a-long-random-password"
```

For XAMPP installs where PHP is not on `PATH`, call `C:\xampp\php\php.exe` directly as shown above.

To re-apply the tenant DDL source after schema changes:

```powershell
npm run schema:sync
```

The generated [schema-only.sql](../backend/database/schema-only.sql) is the production row-preserving tenant schema/update file. The central platform DDL is maintained separately in [central-platform-schema.sql](../deploy/central-platform-schema.sql); do not merge central registry tables into every tenant database.

## Configuration and security

Required central variables are documented in `.env.example`: `CENTRAL_MODE_ENABLED`, `CENTRAL_DB_*`, `PLATFORM_JWT_SECRET`, `PLATFORM_CREDENTIALS_KEY`, `PLATFORM_ROOT_DOMAIN`, `PLATFORM_HOSTNAMES`, and database provisioning credentials.

Provisioning uses the distinct `DB_PROVISION_USER` account to create a database and a restricted database user for each tenant. The generated tenant password is encrypted with AES-256-GCM using `PLATFORM_CREDENTIALS_KEY`. Losing or changing that key without rotating tenant credentials makes existing tenant database credentials unreadable.

Never use a global database administrator as the application account in production. Configure least-privileged provisioning credentials and use HTTPS in production.

## Production setup not included yet

The current implementation does not automate wildcard DNS, custom-domain verification, certificate issuance, cPanel/UAPI provisioning, durable queue workers, tenant backup/restore, shared-resource isolation for every cache/storage/queue integration, or centralized Meta webhook routing. It has not migrated the legacy central-license server data or existing standalone customer databases. Production use requires those features or controlled infrastructure procedures to be completed first.

Wildcard DNS, shared web-server routing, production MariaDB grants, HTTPS, queue workers, backup storage, monitoring, and credential rotation are external operational requirements. The local `*.localhost` setup validates routing in development; it does not prove public DNS or TLS.

## Troubleshooting

- **Unknown tenant domain:** the request hostname must match an active row in `tenant_domains`; check the URL and the tenant slug.
- **Database permission error:** confirm the provisioning account can create databases/users/grants and that `DB_TENANT_USER_HOST` matches the MySQL connection host.
- **Credential decryption error:** ensure the same `PLATFORM_CREDENTIALS_KEY` remains configured.
- **Provisioning failed:** inspect the provisioning job and step status. Fix the reported infrastructure issue, then retry the existing tenant job; do not delete its database as an automatic recovery step.
- **Cannot access `*.localhost`:** use `curl` with a `Host` header for API checks or configure a local hosts entry. The browser/app must send the tenant hostname unchanged through the development proxy.
