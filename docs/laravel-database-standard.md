# Laravel database and deployment standard

Apply these rules to all current and new DigitoMove Laravel web/API applications, including Laravel components of monorepos.

## MySQL / MariaDB

Use **InnoDB** for new tables. The shared hosting server can report `MyISAM` as the default storage engine even after existing tables have been converted. Set both the schema builder engine and PDO connection initialization in the application's version-controlled `config/database.php`.

In **every MySQL-family connection** (both `mysql` and `mariadb` if supported by the Laravel version), use:

```php
'engine' => 'InnoDB',
'options' => extension_loaded('pdo_mysql') ? array_filter([
    (PHP_VERSION_ID >= 80500 ? \Pdo\Mysql::ATTR_SSL_CA : PDO::MYSQL_ATTR_SSL_CA)
        => env('MYSQL_ATTR_SSL_CA'),
    (PHP_VERSION_ID >= 80500 ? \Pdo\Mysql::ATTR_INIT_COMMAND : PDO::MYSQL_ATTR_INIT_COMMAND)
        => 'SET SESSION default_storage_engine = InnoDB',
]) : [],
```

Preserve the application's other connection options, credentials, TLS settings, and environment variable names. If an initialization command already exists, deliberately combine its initialization semantics rather than overwrite it. On Laravel releases that merge framework defaults, ensure implicit MySQL/MariaDB connections are also covered. Do not set this option on SQLite, PostgreSQL, or SQL Server. Keep SQLite-based tests working. Avoid migrations that explicitly select MyISAM; when writing raw CREATE TABLE statements, use InnoDB explicitly if the SQL requires an engine.

Test the configuration with the project's automated suite (including the PDO MySQL extension and without opening a production connection). In a MySQL/MariaDB test database, verify new tables created through the Laravel schema builder and raw SQL both use InnoDB.

After deploying the config change from the correct Laravel application root, clear/rebuild the existing config cache using the project's normal deployment process and verify the effective session. For a Laravel app that includes Tinker:

```bash
php artisan config:clear
php artisan tinker --execute='dump(config("database.connections.".config("database.default").".engine")); dump(DB::selectOne("SELECT @@SESSION.default_storage_engine AS engine"));'
```

Expected value for both is `InnoDB` when the default connection is MySQL/MariaDB. This query is read-only. The host's global default may still be MyISAM; request a server-wide InnoDB default from the hosting provider rather than changing shared global settings yourself. Rebuild config cache if the app normally uses it, and restart/reload long-running workers through the normal application deployment procedure.

Changing configuration does **not** convert existing tables. Audit their engines separately; never blindly convert, drop, restore, or rewrite production data. Any required conversion should have a verified backup, tested rollback/recovery plan, and data/integrity checks first.

## Monorepo hosting

Keep full source (Flutter, Android, iOS and desktop included) in GitHub. On a server used only for Laravel/web/API, use a sparse checkout (and a blob-filtered partial clone where supported for new checkouts) to omit confirmed mobile and desktop-only paths. Keep shared dependencies and download assets used by the web application. Existing sparse profiles should be preserved unless explicitly reviewed. For a **new** repository with independently verified web-only/mobile-only paths, for example:

```bash
git clone --filter=blob:none --sparse --single-branch --branch main <repo-url> <target-directory>
cd <target-directory>
git sparse-checkout set --no-cone '/*' '!/mobile/' '!/desktop/' '!/apps/mobile/' '!/apps/desktop/' '!/android/' '!/ios/'
```

Adjust the branch and exclusions to the actual repository structure. Check for local changes, untracked assets, ignored local configuration and runtime dependencies before modifying an existing checkout. Ordinary Git pulls respect the sparse profile; never commit removal of mobile/desktop source merely to free server disk space.
