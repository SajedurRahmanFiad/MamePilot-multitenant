# Mame Pilot Multi-Tenant SaaS

This guide covers the current local testable SaaS foundation and its production prerequisites. It distinguishes working local behavior from infrastructure integrations that are not implemented yet.

## What is available now

- Separate central platform database and tenant database(s).
- Central administrator login, tenant listing/creation, provisioning status, suspend/reactivate actions, domain and plan views.
- Central API routes are served by the same `backend/public/index.php` application as tenant API routes; the platform UI does not call the separately hosted legacy central server.
- Role-permission checks for platform actions, with an explicit super-administrator bypass and installer-seeded permissions for the other built-in platform roles.
- Hostname-based tenant resolution and a separate database login per tenant.
- Tenant-specific JWT claims; a token issued for one tenant is rejected on another.
- Tenant database schema and current migrations are installed during provisioning.
- Tenant-safe default settings and tenant owner self-onboarding.
- Central schema installation is repeatable and does not drop existing platform data.

Provisioning currently runs synchronously during the create request. The job and step states are persisted and failed runs can be retried, but the workflow is not yet a durable queue worker.

## Local test setup

The local development setup uses:

- MariaDB database `mamepilot_platform` for central platform data.
- The existing `mamepilot` database as the standalone/default application database; it is not automatically registered as a tenant.
- Local database connection settings and platform secrets in the ignored root `.env`; do not commit it.
- The bare `localhost` host is reserved for Super Admin. Tenant instances must use registered tenant subdomains such as `<slug>.localhost`.
- Local platform administrator credentials are created or reset by `backend/bin/platform_install.php`; they are development-only and must not be reused in production.

If recreating the environment on another Windows machine:

1. Start MariaDB/MySQL.
2. Create a root `.env` from `.env.example`.
3. Configure `DB_HOST`, `DB_PORT`, `DB_USER`, `DB_PASS`, `DB_PROVISION_USER`, and `DB_PROVISION_PASS`.
4. Configure `CENTRAL_MODE_ENABLED=true`, the central DB connection variables, and a local test root domain such as `localhost`. Set `VITE_PLATFORM_ROOT_DOMAIN` to the same root domain.
5. Generate independent random values of at least 32 characters for `APP_JWT_SECRET` and `PLATFORM_JWT_SECRET`. Set a random `PLATFORM_CREDENTIALS_KEY`; PHP OpenSSL is required.
6. For localhost testing, set `DB_TENANT_USER_HOST=127.0.0.1` and `PLATFORM_HOSTNAMES=localhost,127.0.0.1`.
7. Initialize the central database and a phone-based platform administrator:

   ```powershell
   $env:MAMEPILOT_PLATFORM_ADMIN_PASSWORD = 'use-a-unique-random-password'
   & 'C:\xampp\php\php.exe' backend\bin\platform_install.php --name="Local Platform Admin" --phone="01404020000"
   Remove-Item Env:\MAMEPILOT_PLATFORM_ADMIN_PASSWORD
   ```

   This creates `CENTRAL_DB_NAME`, applies `deploy/central-platform-schema.sql`, seeds starter plans, and creates or updates the administrator for the supplied phone. Keep the password in private environment configuration; never commit it.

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
2. Sign in with the platform administrator phone number and password supplied to `platform_install.php`.
3. Create a test tenant. Choose the business name, slug, business mode, and subscription plan. The platform provisions the database, isolated login, schema, migrations, default settings, and subscription automatically. The business owner creates their first Admin login on that tenant's onboarding page.
4. Wait for the synchronous provisioning request to finish. Confirm the tenant and provisioning status show `active` and `completed`.
5. Open `http://<slug>.localhost:3000/` and complete the first-owner setup on the tenant onboarding page.
6. Repeat with a second tenant. A bearer token from the first tenant must not authenticate against the second.

Tenant smoke-test hostnames are created when you provision tenants, for example `<slug>.localhost`. The tenant owner login is the phone number and password entered during provisioning.

The bare platform root (`http://localhost:3000/`) and `/` hash route redirect to the Super Admin page. A tenant must use its assigned subdomain, for example `http://saas-smoke-one.localhost:3000/`.

## Commands

The package script is available when PHP is on `PATH`:

```powershell
npm run platform:install -- --name="Platform Admin" --phone="01404020000"
```

For XAMPP installs where PHP is not on `PATH`, call `C:\xampp\php\php.exe` directly as shown above.

To re-apply the tenant DDL source after schema changes:

```powershell
npm run schema:sync
```

The generated [schema-only.sql](../backend/database/schema-only.sql) is the production row-preserving tenant schema/update file. The central platform DDL is maintained separately in [central-platform-schema.sql](../deploy/central-platform-schema.sql); do not merge central registry tables into every tenant database.

For the central platform database, run `backend/bin/platform_install.php` after setting the central database variables. It applies the idempotent DDL in `deploy/central-platform-schema.sql`, seeds platform roles/permissions and starter plans, and can create or reset a platform administrator when `--phone` is supplied with the password in `MAMEPILOT_PLATFORM_ADMIN_PASSWORD`. Keep the central SQL file alongside `backend/database/schema-only.sql` when preparing a production database rollout; the files target separate databases.

## Configuration and security

There is one platform `.env` for the shared application deployment. The platform does not create a separate `.env` file for every tenant. It stores each tenant's generated database name, username, host and port in `tenant_infrastructure`, and encrypts that tenant's database password with AES-256-GCM using `PLATFORM_CREDENTIALS_KEY`. Tenant-specific business integrations are stored in that tenant's own database settings. A new tenant therefore does not need a separate code deployment or manual environment file.

For a database server that permits SQL provisioning, configure `DB_PROVISION_USER` and `DB_PROVISION_PASS` with permission to create databases/users and grant access. On cPanel shared hosting, configure `CPANEL_API_URL`, `CPANEL_ACCOUNT_USERNAME`, and one private `CPANEL_API_TOKEN` with MySQL database-management permission; the app uses cPanel UAPI to create a random prefixed database/user pair and its database password. Configure that once for the platform, not once per tenant. Keep `PLATFORM_CREDENTIALS_KEY` unchanged: losing or changing it without rotating tenant credentials makes existing tenant database credentials unreadable.

Never use a global database administrator as the application account in production. Configure least-privileged provisioning credentials and use HTTPS in production.

## Production setup not included yet

The platform UI provides tenant, domain, plan, provisioning, and shared-settings management. Tenant access is resolved by the registered request domain and platform registry status. Subscription tier capabilities are read from the central plan assigned to the tenant; no tenant license key or external license API is used in central mode. Shared maintenance, payment gateway, fraud checker, and email settings are encrypted in the central database and read by all tenant domains. Tenant developers cannot edit these shared settings locally. The platform administrator account can be updated in Shared settings and can sign in to any tenant using the same phone number and password; tenant login mirrors the account into that tenant only after successful central authentication.


After updating an existing platform installation, run `php backend/bin/platform_install.php` without administrator arguments to apply the idempotent central schema update. `PLATFORM_CREDENTIALS_KEY` must be configured before saving shared settings. Use the Shared settings page to enter the common gateway, fraud checker, email, and maintenance values; tenant-local copies are deliberately ignored in central mode.

The platform does not automate wildcard DNS, custom-domain verification, certificate issuance, durable queue workers, tenant backup/restore, or every external integration's provider setup. In central mode, Meta webhook verification and signatures use `CENTRAL_WHATSAPP_*` / `CENTRAL_MESSENGER_*` credentials (falling back to the existing integration secrets); configure those values once with the matching Meta apps. Webhook business processing currently runs synchronously after signature verification and tenant routing, so this path needs a durable inbox/worker before high-volume production use.

The central domain and deployment settings are still environment/configuration based. Tenant provisioning currently runs synchronously during the create request. Do not treat the current local smoke checks as evidence of production DNS, HTTPS, independent hosting database grants, backup recovery, queue durability, or Meta provider readiness.

Wildcard DNS, shared web-server routing, production MariaDB grants, HTTPS, queue workers, backup storage, monitoring, and credential rotation are external operational requirements. The local `*.localhost` setup validates routing in development; it does not prove public DNS or TLS.

## Troubleshooting

- **Unknown tenant domain:** the request hostname must match an active row in `tenant_domains`; check the URL and the tenant slug.
- **Database permission error:** confirm the provisioning account can create databases/users/grants and that `DB_TENANT_USER_HOST` matches the MySQL connection host.
- **Credential decryption error:** ensure the same `PLATFORM_CREDENTIALS_KEY` remains configured.
- **Provisioning failed:** inspect the provisioning job and step status. Fix the reported infrastructure issue, then retry the existing tenant job; do not delete its database as an automatic recovery step.
- **Cannot access `*.localhost`:** use `curl` with a `Host` header for API checks or configure a local hosts entry. The browser/app must send the tenant hostname unchanged through the development proxy.
