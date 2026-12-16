# MamePilot VPS Deployment Guide

This guide explains how to deploy MamePilot to the Ubuntu VPS serving `app.fiad.me`, including the wildcard tenant addresses such as `shop.app.fiad.me`. It is written for someone following the steps for the first time. Read each section in order and keep the private values mentioned here in a password manager.

## 1. What is being deployed

MamePilot has one shared platform and separate tenant databases. The shared platform database is named `mamepilot_platform` on this VPS. It stores tenant names, owner contact details, domains, plans, subscriptions, provisioning jobs, and encrypted tenant database connection details. Each tenant has its own database, usually named `mp_<slug>_<id>`. Tenant sites use subdomains under `app.fiad.me`.

The web server exposes files from `/var/www/mamepilot/public`. The Git checkout and PHP application live at `/var/www/mamepilot/source`. The private `.env` file belongs in the source directory and must never be copied into the public directory, committed to Git, or pasted into support messages. The Nginx configuration, database contents, uploaded logos, and `.env` are server data; a normal code deployment must preserve them.

Uploaded logo files under `uploads/logos/` are operational user content. Keep those files out of Git and release packages; the repository ignores newly generated `.webp` logo uploads.

## 2. Accounts, tools, and safety

You need a Windows computer with Git, Node.js/npm, and PowerShell, plus the VPS SSH private key at `%USERPROFILE%\.ssh\id_ed25519`. Open PowerShell in the project checkout. Confirm the current directory is the MamePilot repository before running release commands:

```powershell
Set-Location 'G:\Projects\React\MamePilot-multitenant'
git status --short
```

The release command commits all tracked and untracked repository changes. Review `git status --short` first. Do not place `.env`, database backups, SSH keys, or customer uploads in the repository. If you see changes you do not recognize, stop and investigate before releasing.

Connect to the VPS with the SSH key:

```powershell
ssh -i "$env:USERPROFILE\.ssh\id_ed25519" fiad@160.236.59.24
```

If Windows asks whether to trust the host key, verify the VPS identity through your hosting account before accepting it. The server password shared during the initial setup should be changed after deployment. Do not put that password in this guide.

## 3. DNS and tenant domains

At the DNS provider, configure these records. Use the VPS address shown in the deployment request (`160.236.59.24`):

| Record type | Host/name | Value |
| --- | --- | --- |
| A | `app` | `160.236.59.24` |
| A | `*.app` | `160.236.59.24` |

The first record serves the platform login and developer area. The wildcard record sends every tenant subdomain to the same VPS. DNS changes can take time to appear worldwide. Check from Windows with `Resolve-DnsName app.fiad.me` and `Resolve-DnsName example.app.fiad.me`.

Nginx must have a site configured for both `app.fiad.me` and `*.app.fiad.me`, with the application public directory as its document root. TLS must cover both the platform hostname and wildcard tenant hostnames. A wildcard certificate typically requires DNS validation. When the certificate issuer gives TXT challenge values, add every value at the exact requested DNS name, keep simultaneous values together, wait for DNS propagation, and only then continue validation. Certificate renewal must also be planned; a manually issued certificate does not renew itself unless a renewal timer or DNS automation is installed and verified.

## 4. Server layout and private configuration

On the VPS, the paths used by the running site are:

| Purpose | Path |
| --- | --- |
| Git checkout and PHP source | `/var/www/mamepilot/source` |
| Public web files and uploads | `/var/www/mamepilot/public` |
| Private environment file | `/var/www/mamepilot/source/.env` |
| Nginx site | `/etc/nginx/sites-available/mamepilot` |
| Nginx enabled site link | `/etc/nginx/sites-enabled/mamepilot` |

The server uses Ubuntu, Nginx, PHP-FPM, MariaDB, Git, and Node.js for frontend builds. PHP must have the extensions required by the project, including PDO MySQL, cURL, OpenSSL, and fileinfo. On the VPS, inspect rather than blindly reinstalling existing packages:

```bash
php -v
php -m
node --version
npm --version
nginx -t
systemctl status mariadb --no-pager
```

PHP-FPM must allow the application's 20 MB attachment uploads. The release helper keeps
`upload_max_filesize=20M`, `post_max_size=64M`, and `memory_limit=128M` in the active
PHP-FPM configuration. The Nginx site also needs `client_max_body_size 32m` for the
multipart request overhead.

The release helper also creates the Customer Handling runtime upload directory at
`customer-handling-system/backend/storage/uploads` with deployment and web-server
write access. This directory is runtime data and must be preserved across releases.

Keep the public directory limited to built frontend files, uploads, and the public PHP entry point/routing files expected by this checkout. The private application source and `.env` must remain outside the document root.

## 5. Database layout and database accounts

MariaDB has a central database called `mamepilot_platform`. The PHP application connects to it using its central database account from `.env`. Tenant provisioning uses a separate provisioning account. That account needs permission to create tenant databases and tenant users, and to grant privileges on the tenant database name prefix used by the application. The web application should not connect as MariaDB root.

The database credentials already configured on the live VPS are private operational settings. Keep them unchanged during an ordinary redeployment. For a new server, create the central database, a central application user restricted to local connections, and a separate tenant-provisioning user with only the privileges the provisioner requires. Generate unique passwords and store them only in `.env` or a password manager. Do not copy SQL examples containing real passwords into a public issue or repository.

The platform installer creates or updates the central platform tables and starter records. Each newly provisioned tenant gets a separate database, the tenant schema from `backend/database/schema.sql`, its initial tenant data, and any applicable migrations. This separation is important: central platform SQL must never be applied to tenant databases, and tenant schema SQL must never be applied to the central database.

## 6. Create or check the `.env` file

On an existing server, preserve the current `/var/www/mamepilot/source/.env`. Do not replace it from an example file during a code release. It contains the live database connection, encryption key, URLs, mail settings, and update policy. A lost `PLATFORM_CREDENTIALS_KEY` can make previously saved tenant database credentials unreadable.

For a brand-new server only, copy the repository's environment example if one is provided, then edit the copy:

```bash
cd /var/www/mamepilot/source
cp .env.example .env
nano .env
```

Set the actual values for at least the following settings, using the exact key names in the current `.env.example` and `backend/src/Config.php`:

* Central MariaDB host, port, database name, username, and password.
* `APP_FRONTEND_URL=https://app.fiad.me`.
* The tenant root domain used to resolve `*.app.fiad.me`.
* The platform credential encryption key. Generate a strong random value on the server with `openssl rand -hex 32`; do not reuse a sample value.
* The tenant database provisioning username and password.
* Production mail, payment, AI, and integration settings only when those features are configured.
* Update settings. This VPS uses manual releases, so keep automatic updates disabled unless you have deliberately configured and tested them.
* No manual Playground vector settings are required. `npm run release:push` provisions Docker Engine and Compose over the configured root SSH key, creates the two private service secrets in `.env` the first time if needed, and keeps one shared service installation for all tenants. It preserves existing secrets across releases.

Protect the file so the deployment account and PHP group can read it while web visitors cannot:

```bash
sudo chown fiad:www-data /var/www/mamepilot/source/.env
sudo chmod 640 /var/www/mamepilot/source/.env
```

Never paste the contents of `.env` into a terminal transcript or deployment guide. To check that it exists without revealing it, use `sudo test -s /var/www/mamepilot/source/.env && echo .env-present`.

## 7. Start the Playground vector services

The Customer Handling Playground uses separate Qdrant collections per tenant for knowledge retrieval and semantic product candidates, plus a local multilingual embedding service. The product catalog is read from the tenant's MamePilot database, and product details are re-read there before results are returned. Customer records are not sent to the vector service. Knowledge sources, published FAQs and policies, business context, and the shared Primary Agent instructions are synchronized from that tenant's database when the Playground retrieves knowledge. The SQL database remains the source of truth, so the vector indexes can be rebuilt.

The release command installs Docker Engine and Compose from Docker's official Ubuntu package repository when they are missing, enables the Docker service at boot, and grants the deployment account access to run Compose. It then fills any missing vector settings and random service secrets into the existing private `.env`, without printing the secret values or creating tenant-specific credentials. Root SSH access and the VPS deployment account are already configured for this host.

To run the service check manually for recovery, use:

```bash
cd /var/www/mamepilot/source
bash scripts/ensure-vps-vector-services.sh
```

The first start downloads the embedding model and may take several minutes. The helper checks the Compose configuration, starts the containers, waits for health, confirms both ports are loopback-only, and verifies the Qdrant key and embedding token without displaying either secret. `npm run release:push` runs this provisioning and verification before and after updating the VPS checkout, so a failed prerequisite stops the release before deployment. Docker's restart policy brings the containers back after a VPS reboot.

You can inspect service health without revealing secrets:

```bash
curl --fail http://127.0.0.1:8081/health
docker compose ps vector-db vector-embeddings
```

Do not open ports `6333` or `8081` in the VPS firewall, and do not change the Compose port bindings to `0.0.0.0`. PHP reads the same private `.env` file. Playground knowledge retrieval reports an error if either vector service or the Qdrant API key is unavailable; Inbox knowledge retrieval continues to use its existing SQL-backed path.

The release installs and starts `mamepilot-playground-worker.service` and `mamepilot-regular-worker.service`. Each supervisor reads active, fully provisioned tenant domains from the platform database and starts one persistent worker of its type per tenant. They refresh tenant membership every 15 seconds, start workers automatically after tenant provisioning completes, and stop them when tenants are suspended or removed. The regular worker runs channel sync and normal queued jobs; the Playground worker handles Playground jobs. The systemd units run as `fiad:www-data`; inspect them with `sudo systemctl status mamepilot-regular-worker.service mamepilot-playground-worker.service --no-pager` and follow logs with `sudo journalctl -u mamepilot-regular-worker.service -f`.

## 8. First-time central platform setup

After configuring `.env`, run the platform installer from the source directory:

```bash
cd /var/www/mamepilot/source
php backend/bin/platform_install.php
```

The command applies the idempotent central DDL from `deploy/central-platform-schema.sql` and ensures platform roles, permissions, and starter plans exist. To create or reset the platform administrator during initial setup, use the installer's documented options and provide the password through the `MAMEPILOT_PLATFORM_ADMIN_PASSWORD` environment variable. Do not save an administrator password in this guide or in shell history.

The installer is safe to run again for central schema upgrades. On an existing database, it does not mean that tenant databases have been upgraded; follow the tenant schema update section below as well.

## 9. Build and publish the frontend

The frontend must be built with the platform root domain so it generates the right tenant URLs. In the project checkout on Windows, the release script runs the frontend build and generates the production-safe tenant schema artifact automatically. To build by hand for inspection, set the Vite domain for that shell and run:

```powershell
$env:VITE_PLATFORM_ROOT_DOMAIN = 'app.fiad.me'
npm run build
```

The MamePilot `dist` directory is copied to `/var/www/mamepilot/public`, and the customer-handling build is published under `/var/www/mamepilot/public/customer-handling`. Preserve `/var/www/mamepilot/public/uploads`; it contains tenant logos and other live files. Do not use a blanket delete of the public directory. The release script synchronizes both builds while preserving the MamePilot uploads and customer-handling API wrapper.

`npm run release:push` installs the Customer Handling API route into the existing MamePilot Nginx site, validates it with `nginx -t`, and reloads Nginx. The helper saves a timestamped copy of the site configuration and restores it if validation fails. The static application remains under `/customer-handling/`; the API wrapper forwards `/customer-handling/api/` requests to the PHP front controller.

```bash
sudo rsync -a --delete --exclude='uploads/' /var/www/mamepilot/source/dist/ /var/www/mamepilot/public/
```

If `rsync` is unavailable, install it or copy files carefully without deleting the uploads directory. Never copy `.env` into `public`.

## 10. Normal release from Windows

Before release, inspect all changes and make sure they belong in the deployment:

```powershell
git status --short
git diff --check
```

Then use the repository release command:

```powershell
npm run release:push
```

`npm run release:push` runs the complete release: it checks both SSH paths and protected runtime files, ensures Docker and the vector services are ready, builds both frontends, regenerates the production-safe `backend/database/schema-only.sql`, prepares the release package, commits and pushes the release, preserves any dirty VPS checkout in a named stash, fast-forwards the VPS, rebuilds the vector services, publishes both applications while preserving uploads and the customer-handling API wrapper, applies the central platform schema, updates every active tenant from `schema-only.sql`, runs pending tenant migrations, and checks the platform health endpoint. It stops immediately if a prerequisite fails or the VPS commit does not match the pushed commit.

The following section documents the individual server commands used by the release script and is also useful for recovery when a deployment stops partway through.

## 11. VPS redeployment steps used by the release command

First open PowerShell and connect:

```powershell
ssh -i "$env:USERPROFILE\.ssh\id_ed25519" fiad@160.236.59.24
```

The release script checks the checkout and `.env` before changing anything. To inspect manually, use:

```bash
cd /var/www/mamepilot/source
git status --short
sudo test -s .env && echo .env-present
```

This live checkout can contain generated files or runtime changes. Preserve any uncommitted checkout changes in a named Git stash before pulling. `git stash push -u` includes untracked files; do not run `git stash pop` automatically after the release because that could overwrite newly deployed files. The public uploads directory is outside the checkout and remains untouched.

```bash
git stash push -u -m "before MamePilot deployment"
git pull --ff-only origin main
git rev-parse --short HEAD
```

If Git refuses the pull, stop and inspect `git status` and `git stash list`; do not reset the checkout. The commit shown by `git rev-parse` should match the commit pushed from Windows.

Build the MamePilot frontend on the VPS. Customer Handling Agent is included in this bundle. If the VPS has limited memory, keep Node's heap within the server's available memory:

```bash
cd /var/www/mamepilot/source
VITE_PLATFORM_ROOT_DOMAIN=app.fiad.me NODE_OPTIONS=--max-old-space-size=768 npm run build
```

Publish the built files while preserving uploads:

```bash
sudo rsync -a --delete --exclude='uploads/' /var/www/mamepilot/source/dist/ /var/www/mamepilot/public/
sudo mkdir -p /var/www/mamepilot/public/customer-handling/api
sudo cp /var/www/mamepilot/source/deploy/cpanel-template/public_html/customer-handling/.htaccess /var/www/mamepilot/public/customer-handling/.htaccess
sudo cp /var/www/mamepilot/source/deploy/cpanel-template/public_html/customer-handling/api/index.php /var/www/mamepilot/public/customer-handling/api/index.php
```

Install or update central platform tables, and then apply tenant schema changes as described in the next section:

```bash
cd /var/www/mamepilot/source
php backend/bin/platform_install.php
```

Finally, check PHP syntax for changed PHP files if you changed backend code, validate Nginx, and reload only if its configuration changed:

```bash
sudo nginx -t
```

Do not restore the stashed server checkout changes without reviewing them. Retain the stash until the deployment and live checks are complete. Uploads and `.env` should still be present.

## 12. Database schema updates: the important distinction

There are two schema update paths. Use both when a release changes both databases.

### 11.1 Central platform database

Edit central registry/platform table definitions in `deploy/central-platform-schema.sql`. The SQL should be safe to apply repeatedly to a live database and should preserve existing rows. Commit the SQL change with the code release. After pulling the release on the VPS, run:

```bash
cd /var/www/mamepilot/source
php backend/bin/platform_install.php
```

This applies central platform DDL and platform seed/configuration records. It does not update each tenant database.

### 11.2 Tenant databases

The fresh tenant baseline is `backend/database/schema.sql`. Production upgrades use the generated `backend/database/schema-only.sql`, which is generated from the fresh schema and every file in `migrations/`. That upgrade artifact is intended to add missing tables and columns without replacing tenant rows. Do not edit `schema-only.sql` by hand.

For a tenant schema change:

1. Update `backend/database/schema.sql` so a newly created tenant starts with the current structure.
2. Add the corresponding forward-only SQL migration under `migrations/` with a unique, sortable filename, for example `20261205_add_example_setting.sql`. Do not edit a migration that has already been applied; checksums detect edits to applied migrations.
3. Ensure the migration is safe for existing data. Prefer additive changes, explicit defaults, and existence checks/compatibility patterns already used by the project. Take a database backup before any destructive transformation. Do not assume every MariaDB DDL statement can be rolled back as a transaction.
4. From Windows, regenerate the production artifact:

   ```powershell
   npm run schema:sync
   ```

5. Review the generated `backend/database/schema-only.sql`, the new migration, and `git diff --check`, then run `npm run release:push`.
6. On the VPS, pull the release, then run the schema updater across active tenant databases:

   ```bash
   cd /var/www/mamepilot/source
   php backend/bin/update_tenant_schemas.php
   ```

   It resolves each active tenant's stored connection details and applies the generated schema file to that tenant. It prints one success line per tenant and exits with an error if any tenant could not be updated. Review every tenant result. The automatic `UpdateManager` also applies `backend/database/schema-only.sql` to its selected tenant database before completing an update.

7. Run the tenant migration runner to record and execute any pending named migrations:

   ```bash
   cd /var/www/mamepilot/source
   php backend/bin/migrate_tenants.php
   ```

   This command visits active tenants with active domains and infrastructure, resolves each tenant database, and runs files in `migrations/` with checksums. It does not itself run `schema-only.sql`; run `update_tenant_schemas.php` first. Do not run only `migrate_tenants.php` and assume it applied the generated schema artifact.

8. Confirm that the command reports success for every active tenant. Investigate any failure before considering the deployment finished.

`schema-only.sql` and `migrations/` serve related but distinct roles: the former brings missing baseline structures up to date, while the migration runner tracks named, versioned data/schema operations in each database. A new tenant is initialized from the current baseline and tenant seed. Never load `backend/database/seed.sql` into a live tenant database during an upgrade; it is for a fresh setup and can create or reset starter data.

### 11.3 Back up before database changes

Before applying a risky schema change, take a verified backup of the central database and affected tenant databases using the project's backup tool or MariaDB backup utilities. Store backups outside the web document root and restrict their permissions. Confirm that the backup file is non-empty and that you know how to restore it before proceeding. A backup that has never been tested is not a reliable rollback plan.

Never use `DROP DATABASE`, an installer `--fresh` option, or restore a backup over a live database as a routine update. If an application release needs a destructive data migration, plan and rehearse the conversion and rollback separately.

## 13. Verify the deployment

After publishing, visit `https://app.fiad.me` and sign in to the platform. Check the platform overview and tenant list. Test a known tenant at `https://<tenant-slug>.app.fiad.me`. The following health endpoint should return JSON with `ok: true` and a successful database check:

```bash
curl -fsS https://<tenant-slug>.app.fiad.me/api/?action=health
```

Confirm that the Playground worker supervisor is active and has started one child for each active tenant:

```bash
sudo systemctl status mamepilot-playground-worker.service --no-pager
sudo journalctl -u mamepilot-playground-worker.service -n 100 --no-pager
```

The log should contain `Started Playground worker for tenant ...` for each fully provisioned tenant. A newly created tenant is discovered within 15 seconds after activation; no per-tenant systemd command or manual worker restart is needed.

Also inspect the latest PHP-FPM and Nginx logs if a page returns an error. Common locations include `/var/log/nginx/error.log` and the configured PHP-FPM journal/service log. Do not post logs publicly until you have removed credentials, phone numbers, and customer data.

For a tenant creation failure, inspect the platform provisioning job and server-side PHP logs. Check that the provisioning database account can create the database/user and grant rights for the tenant database prefix. Do not fix it by granting unrestricted global privileges to the normal application database user. The tenant provisioning fix in this codebase avoids requiring MariaDB's global `RELOAD` privilege just to flush privileges; account and grants should be verified through a real tenant creation in the platform.

## 14. Rollback and recovery

If the frontend is broken immediately after deployment, retain the current checkout and deployment logs. You can redeploy the prior known-good Git commit by checking it out in a separate recovery plan and rebuilding; do not use `git reset --hard` on the live checkout when local changes or stashes may exist. A code rollback does not reverse database migrations. Database rollback needs a migration-specific reverse procedure or restoration from the verified backup, and restoring data can discard writes made after the backup.

If the schema step fails, stop before accepting new tenant activity when the application requires the missing field/table. Record which database and migration failed, preserve the error, and fix forward or restore from backup according to the migration plan. Do not mark a partially upgraded database as healthy.

## 15. Regular maintenance checklist

Before each deployment, review the changes and confirm the current version. Push with `npm run release:push`. On the VPS, preserve `.env` and stashed runtime changes, fast-forward the source checkout, build with `VITE_PLATFORM_ROOT_DOMAIN=app.fiad.me`, sync `dist` while excluding `uploads/`, run `platform_install.php` for central DDL, and run the tenant schema and migration steps when tenant schema files changed. Verify the platform, tenant API health, tenant creation, Nginx configuration, and logs. Keep a recent verified backup and monitor certificate expiry and renewal.

## 16. Files to know

| File | Purpose |
| --- | --- |
| `backend/database/schema.sql` | Fresh tenant database schema |
| `backend/database/seed.sql` | Initial tenant data for fresh setup only |
| `backend/database/schema-only.sql` | Generated production tenant schema upgrade artifact |
| `migrations/*.sql` | Versioned tenant updates applied by the migration runner |
| `deploy/central-platform-schema.sql` | Central platform database DDL |
| `backend/bin/platform_install.php` | Applies central schema and initial platform records |
| `backend/bin/migrate_tenants.php` | Runs pending named migrations across active tenants |
| `backend/bin/update_tenant_schemas.php` | Applies generated `schema-only.sql` across active tenants |
| `backend/src/UpdateManager.php` | Automatic updater; applies schema-only SQL to its target tenant database |
| `scripts/release-push.ps1` | Version bump, frontend build, schema generation, packaging, commit, and push |
