# DigitoMove Deployment Center

A phone-friendly owner-only dashboard at `/admin/deployments` lists standalone Git checkouts under the hosting account's `domains` directory. It compares the approved active branch's local SHA with the GitHub commit, records recent scan times, and queues selected predefined actions with a per-step history. A different SHA means the remote revision differs; it does **not** prove the server is behind. The worker verifies ancestry and will never force reset, switch branch, overwrite local changes, or perform a non-fast-forward merge.

## Security and hosting prerequisites

- This is not a web terminal. HTTP requests only enqueue fixed actions against recorded revisions; CLI processes run through DirectAdmin cron on your own hosting account. No web endpoint accepts command text, a binary, a remote URL, or a filesystem path.
- The dashboard and execution are disabled by default. Use an exclusive owner admin account, HTTPS, and restrict the admin area to trusted access (prefer a private/VPN-accessible admin entry or provider access restrictions). Set `APP_DEBUG=false`. A distinct deployment passphrase is required for each request. Do not reuse the login password.
- Shared hosting normally runs all websites as the same Unix user. This is not a separate security boundary from other compromised sites on the account. Never turn on execution on a host with untrusted projects or compromised credentials. Review the repo's history for the previously tracked environment file described in the root README; rotate any old secrets that may have been exposed.
- Register only your own reviewed repositories in a private local manifest. The scanner displays unapproved checkouts but never runs Git against them. A repository hosted elsewhere or a symlink is not a deployable target. The dashboard's own checkout is preview-only so it cannot rewrite its own worker.
- Git, PHP CLI, Composer, and optional Node/npm must already work under the hosting account. Existing GitHub SSH keys must be authorized for the exact repos and GitHub's host key must be verified; the worker will not auto-accept a new host key. Credential-bearing URLs are rejected. GitHub HTTPS public origins also work. Global credential helpers/config are not inherited; private repositories should use an authorized, direct GitHub SSH origin.
- Each application's `.env` and production database must already be configured. The worker strips the dashboard's inherited environment before launching another app's processes. Keep all credentials and backups out of Git and public web paths.
- Verify the application's database backup and maintenance window before selecting any migration. The backup checkbox is the owner's attestation, **not** an automatic backup mechanism. Avoid exercising migrations on production just to test the dashboard.

## First rollout (read-only)

From the already deployed **DigitoMove** repository, find its actual Laravel root (monorepo: `apps/web`). Use its working PHP CLI version, e.g. `/opt/alt/php84/usr/bin/php` if installed:

1. Back up the DigitoMove website database and deploy the new release through your existing method. From the Laravel root, install locked dependencies if needed and run `php artisan migrate --force`. This creates three dashboard tables only.
2. Determine your existing owner user's numeric ID from the admin user list or a read-only query. Set the following variables in the **DigitoMove website's** server-side `.env`:

   ```dotenv
   DEPLOYMENT_DASHBOARD_ENABLED=true
   DEPLOYMENT_EXECUTION_ENABLED=false
   DEPLOYMENT_OWNER_ID=<your-existing-admin-user-id>
   DEPLOYMENT_DOMAINS_ROOT=/home/YOUR_HOSTING_USER/domains
   DEPLOYMENT_PROJECTS_FILE=/home/YOUR_HOSTING_USER/.config/digitomove/deployments.json
   DEPLOYMENT_GIT_BINARY=/usr/bin/git
   DEPLOYMENT_SCAN_MINUTES=5
   ```

3. Create the private configuration directory and file via your hosting account; use mode `0700` for its directory, mode `0600` for the JSON manifest. Initially use `{}`. Run `php artisan config:clear` and `php artisan deployments:scan --force`. Sign in and open **Administration → Deployment Center**. All discovered paths should appear; those not listed in the manifest will be marked unregistered. If PHP open_basedir denies the configured directories, ask the hosting provider about an appropriate private CLI configuration rather than weakening site isolation.
4. Add one or two actual discovered checkout paths to the manifest initially. Key = exact relative path displayed, starting from `domains`. Example (replace the illustrative paths with the real ones).
   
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

   Use the actual Laravel root (omit `apps/web` if not needed). Do not create a duplicate scheduler. With `DEPLOYMENT_SCAN_MINUTES` you can choose 1, 5, 15, or 30 minutes (any 1–60). The dashboard checks the database for status every ten seconds while visible; **Check for updates** requests an earlier scan at the next minute. Scans run with a 45-second budget and rotate through least-recently checked projects; large inventories may require more than one cycle.

## Activate only after verification

Verify on a harmless test checkout that discovery is correct, the local and remote revisions are accurate, an unauthorized account receives 403, a dirty checkout is blocked, and all action controls are hidden while execution is disabled. Run feature tests on an isolated test database, never the production database:

```sh
php artisan test --filter=DeploymentCenterTest
php tests/Support/deployment-rules.php
```

Create a strong **separate** deployment passphrase privately. Generate its password hash with PHP's `password_hash(..., PASSWORD_BCRYPT)` in your own secure local terminal (do not send the passphrase to anyone, place it in command history, or commit it). Set `DEPLOYMENT_APPROVAL_HASH` to the resulting hash in the private `.env` (single-quote it). When ready, set `DEPLOYMENT_EXECUTION_ENABLED=true` and run `php artisan config:clear`. Pilot a pull-only action first and confirm the actual checkout SHA and site functionality. Only then authorize additional actions per project.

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

The original revision is checked again before every step. Jobs expire if not picked up within 15 minutes. A single host worker lock serializes deployment requests; dirty, stale, unregistered, moved, or divergent checkouts stop safely. Each step's result and the requesting owner are recorded. No raw subprocess output (which could contain secrets) is rendered in the browser. For a failed or interrupted run, inspect the real checkout and application logs privately; do not assume nothing changed. A successful command sequence is distinct from a verified live site. No automatic git commit, push, rollback, database reset, arbitrary command, or force pull is supported.
