# DigitoMove Deployment Center

A phone-friendly owner-only dashboard at `/admin/deployments` lists standalone Git checkouts under the hosting account's `domains` directory. It compares the approved active branch's local SHA with the GitHub commit, records recent scan times, and queues selected predefined actions with a per-step history. A different SHA means the remote revision differs; it does **not** prove the server is behind. The worker verifies ancestry and will never force reset, switch branch, overwrite local changes, or perform a non-fast-forward merge.

## Security and hosting prerequisites

- This is not a web terminal. HTTP requests only enqueue fixed actions against recorded revisions; CLI processes run through DirectAdmin cron on your own hosting account. No web endpoint accepts command text, a binary, a remote URL, or a filesystem path.
- The dashboard and execution are disabled by default. Use an exclusive owner admin account, HTTPS, and restrict the admin area to trusted access (prefer a private/VPN-accessible admin entry or provider access restrictions). Set `APP_DEBUG=false`. A distinct deployment passphrase is required for each request. Do not reuse the login password.
- Shared hosting normally runs all websites as the same Unix user. This is not a separate security boundary from other compromised sites on the account. Never turn on execution on a host with untrusted projects or compromised credentials. Review the repo's history for the previously tracked environment file described in the root README; rotate any old secrets that may have been exposed.
- Register only your own reviewed repositories using the owner-only Project settings interface (or an optional private local manifest). The scanner displays discovered checkouts and candidate application roots but never runs Git against an unapproved checkout. A repository hosted elsewhere or a symlink is not a deployable target. The dashboard's own checkout is preview-only so it cannot rewrite its own worker.
- Git, PHP CLI, Composer, and optional Node/npm must already work under the hosting account. Existing GitHub SSH keys must be authorized for the exact repos and GitHub's host key must be verified; the worker will not auto-accept a new host key. Existing credential-bearing HTTPS origins are recognized only for the exact github.com host, using Git's existing local authorization. The repository identity shown in the dashboard and stored in its database is only owner/repo; the user-info is never displayed or saved. GitHub HTTPS public origins also work. Global credential helpers/config are not inherited. Prefer scoped read-only deploy keys or appropriately scoped tokens, and never paste credentials into the dashboard.
- Each application's `.env` and production database must already be configured. The worker strips the dashboard's inherited environment before launching another app's processes. Keep all credentials and backups out of Git and public web paths.
- Verify the application's database backup and maintenance window before selecting any migration. The backup checkbox is the owner's attestation, **not** an automatic backup mechanism. Avoid exercising migrations on production just to test the dashboard.

## First rollout (read-only)

From the already deployed **DigitoMove** repository, find its actual Laravel root (monorepo: `apps/web`). Use its working PHP CLI version, e.g. `/opt/alt/php84/usr/bin/php` if installed:

1. Back up the DigitoMove website database and deploy the new release through your existing method. From the Laravel root, install locked dependencies if needed and run `php artisan migrate --force`. This creates the dashboard tables and settings schema only.
2. Determine your existing owner user's numeric ID from the admin user list or a read-only query. Set the following variables in the **DigitoMove website's** server-side `.env`:

   ```dotenv
   DEPLOYMENT_DASHBOARD_ENABLED=true
   DEPLOYMENT_EXECUTION_ENABLED=false
   DEPLOYMENT_UI_REGISTRATION_ENABLED=true
   DEPLOYMENT_OWNER_ID=<your-existing-admin-user-id>
   DEPLOYMENT_DOMAINS_ROOT=/home/YOUR_HOSTING_USER/domains
   # Optional legacy manifest; leave blank for interface-managed registration
   DEPLOYMENT_PROJECTS_FILE=
   DEPLOYMENT_GIT_BINARY=/usr/bin/git
   DEPLOYMENT_SCAN_MINUTES=5
   ```

3. Create the separate deployment passphrase hash privately as described below. Leave execution disabled. Run `php artisan config:clear` and `php artisan deployments:scan --force`. Sign in and open **Administration → Deployment Center**. Discovered checkouts appear as unregistered. If PHP open_basedir denies the configured directories, ask the hosting provider about an appropriate private CLI configuration rather than weakening site isolation.
4. Click **Register project** on a discovered checkout. The popup shows the detected GitHub repository and active branch. Choose the detected Laravel application folder (e.g. repository root, `apps/web`, `web`, or another nested Laravel root) and an available PHP runtime. Select only the allowed actions, enter the separate deployment passphrase and save. This only registers settings; it never deploys. The next scanner run verifies the path, runtime, branch and origin. You can adjust or disable a registration through Project settings, and set check frequency in **Scan settings** without editing the environment again. One registration controls one application root within a checkout. Separate independent Git checkouts have their own cards.

   The scanner only offers real folders inside the checkout, never symlinks or unrelated paths. Runtime IDs reference operator-controlled executable profiles, not arbitrary browser-provided paths. Common DirectAdmin PHP 8.2–8.5 and system-default PHP are detected when installed; Composer and npm are detected at common system paths. Unusual tool locations can be set privately via `DEPLOYMENT_COMPOSER_BINARY`, `DEPLOYMENT_NPM_BINARY` or a local `runtime_profiles` configuration. The PHP runtime and chosen application folder are pinned to each approved deployment request.

   **Optional legacy manifest:** If you prefer file-based provisioning, create a private configuration directory/file (modes `0700` and `0600`), set `DEPLOYMENT_PROJECTS_FILE` to its private absolute path, then use a manifest like the example below. Interface approvals can supersede individual manifest entries when enabled. A disabled or invalidated interface registration supersedes its former manifest entry as well. Rotating the deployment passphrase or application key invalidates previous approvals; reauthorize the projects in the interface. Projects already configured in this manner continue to work.

   ```json
   {
     "digitofina": {
       "repository": "DigitoMove/digitofina-web",
       "branch": "main",
       "laravel": ".",
       "php": "/opt/alt/php84/usr/bin/php",
       "composer": "/usr/local/bin/composer",
       "actions": ["pull", "composer", "clear", "optimize", "queue_restart", "migrate", "deploy", "deploy_migrate"]
     },
     "elegantcollectionz.com/public_html": {
       "repository": "DigitoMove/elegantcollectionz",
       "branch": "main",
       "laravel": ".",
       "php": "/opt/alt/php84/usr/bin/php",
       "composer": "/usr/local/bin/composer",
       "actions": ["pull", "composer", "clear", "optimize", "deploy"]
     }
   }
   ```

   A Laravel subdirectory such as `apps/web` may be specified in `laravel`. To allow frontend builds include a trusted absolute npm executable `"npm": "/path/to/npm"` and the `"build"` action (requires package-lock.json). Composer must point to its PHP executable script/PHAR (requires composer.lock). Full workflows require every named individual step to be explicitly allowed as well. Start with just `pull` on a noncritical pilot project.
5. Configure one DirectAdmin cron entry to invoke the existing Laravel scheduler every minute, if there is not one already:

   ```cron
   * * * * * cd /home/YOUR_HOSTING_USER/domains/ACTUAL_DIGITOMOVE_CHECKOUT/apps/web && /opt/alt/php84/usr/bin/php artisan schedule:run >> /dev/null 2>&1
   ```

   Use the actual Laravel root (omit `apps/web` if not needed). Do not create a duplicate scheduler. The initial `DEPLOYMENT_SCAN_MINUTES` provides a default; **Scan settings** lets you choose 1, 5, 10, 15, 30 or 60 minutes directly in the dashboard. The dashboard checks the database for status every ten seconds while visible; **Check for updates** requests an earlier scan at the next minute. Scans run with a 45-second budget and rotate through least-recently checked projects; large inventories may require more than one cycle.

## Activate only after verification

Verify on a harmless test checkout that discovery is correct, the local and remote revisions are accurate, an unauthorized account receives 403, a dirty checkout is blocked, and all action controls are hidden while execution is disabled. Run feature tests on an isolated test database, never the production database:

```sh
php artisan test --filter='Deployment(Center|Worker)Test'
php tests/Support/deployment-rules.php
```

If not already set for interface registration, create a strong **separate** deployment passphrase privately. Generate its password hash with PHP's `password_hash(..., PASSWORD_BCRYPT)` in your own secure local terminal (do not send the passphrase to anyone, place it in command history, or commit it). Set `DEPLOYMENT_APPROVAL_HASH` to the resulting hash in the private `.env` (single-quote it). When ready, set `DEPLOYMENT_EXECUTION_ENABLED=true` and run `php artisan config:clear`. Pilot a pull-only action first and confirm the actual checkout SHA and site functionality. Only then authorize additional actions per project.

## Actions

| Action | Exact effect |
|---|---|
| Pull | Fetch approved branch, compare exact reviewed SHA, then fast-forward-only merge |
| Composer | Install locked production dependencies, no dev packages |
| Clear caches | `artisan optimize:clear` |
| Optimize | `artisan optimize` |
| Migrate | `artisan migrate --force`, only with backup attestation |
| Queue restart | `artisan queue:restart`, signals an existing worker but does not start a new one |
| Frontend build | `npm ci`, `npm run build`, only if explicitly approved |
| Deploy | Pull → Composer → clear → optimize |
| Deploy with migrations | Pull → Composer → clear → migrate → optimize |

The original revision and exact application/runtime configuration are checked again before every step. Requests queued before the settings upgrade lack that configuration fingerprint and expire or fail safely; refresh and approve them again. Jobs expire if not picked up within 15 minutes. A single host worker lock serializes deployment requests; dirty, stale, unregistered, moved, or divergent checkouts stop safely. Each step's result and the requesting owner are recorded. No raw subprocess output (which could contain secrets) is rendered in the browser. For a failed or interrupted run, inspect the real checkout and application logs privately; do not assume nothing changed. A successful command sequence is distinct from a verified live site. No automatic git commit, push, rollback, database reset, arbitrary command, or force pull is supported.
