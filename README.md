# Laravel Remote Sync

[![Latest Version on Packagist](https://img.shields.io/packagist/v/jorisnoo/laravel-remote-sync.svg?style=flat-square)](https://packagist.org/packages/jorisnoo/laravel-remote-sync)
[![GitHub Tests Action Status](https://img.shields.io/github/actions/workflow/status/jorisnoo/laravel-remote-sync/run-tests.yml?branch=main&label=tests&style=flat-square)](https://github.com/jorisnoo/laravel-remote-sync/actions?query=workflow%3Arun-tests+branch%3Amain)
[![Total Downloads](https://img.shields.io/packagist/dt/jorisnoo/laravel-remote-sync.svg?style=flat-square)](https://packagist.org/packages/jorisnoo/laravel-remote-sync)

Pull a remote Laravel app's database and storage files to your local machine, or push them the other way. Both ends use native database clients, the configured snapshots disk and rsync over SSH.

## Agent workflow

Install the same revision on both ends. Database sync requires MySQL or PostgreSQL with the same driver on both ends. Run from the local project root. Use the exact remote name and select `--database`, `--files` or both.

```sh
php artisan remote-sync:doctor production --json
php artisan remote-sync:pull production --database --dry-run --json
php artisan remote-sync:pull production --database --force --json
php artisan remote-sync:pull production --files --path=app --dry-run --json
```

For a push, prune or `--full` pull, review the preview first. Set `PLAN_ID` to its `plan_id` and keep all scope options identical.

```sh
php artisan remote-sync:push staging --database --dry-run --json
php artisan remote-sync:push staging --database --force --expect="$PLAN_ID" --json
php artisan remote-sync:prune --local --keep=5 --dry-run --json
php artisan remote-sync:status "$RUN_ID" --json
```

- Use exactly one of `--dry-run` and `--force` for JSON pull, push and prune. JSON prune requires `--local` or `--remote` or both. Include the remote name only with `--remote`.
- A plan binds the operation to its endpoints, deployment, configuration and inventory. Live rows and file contents can still change. On `plan_changed`, review a new preview. A routine pull can also use `--expect`.
- Push requires `push` enabled on that remote. A target reporting `production` or `prod` also requires a remote named `production` or `prod` and top-level `'allow_production_push' => true` in local configuration. Both permissions default to off.
- JSON mode requires database backups. File deletion can only be applied interactively. Use one storage-relative `--path` per call for portability. A missing explicit path fails. Missing configured defaults appear in `plan.skipped_paths`. A files-only run needs at least one existing source.

### Reading the result

Stdout contains one JSON object with `version: 1`, `run_id`, `action` and `status`. Preview returns `planned` with a `plan` and `plan_id`. Exit 0 means a valid preview, successful check, `completed` or `unchanged`. Invalid requests return 2. Operational failures return 1. An interrupted process can return a signal exit code.

Read `error.code`, `error.step` and `next` before retrying. For example, `partial` with `database: imported` and `maintenance_failed` means the database changed. Finish maintenance before syncing files separately. Check `backup` and `cleanup_failed` for recovery and leftover artifacts. Never repeat an import to retry cleanup.

Apply saves a local receipt at `storage/.remote-sync/<run_id>.json`. Status reads the last recorded state and returns nonzero for an incomplete run. Sync locks local storage, plus remote storage for pushes and database pulls. Prune locks the sides it touches. Keep storage shared across deployments. If output is lost, check `storage/.remote-sync/active/owner` and the receipt. Declining the confirmation, pressing Ctrl+C or closing the terminal there records `cancelled`, changes nothing and releases the locks. After `unknown` or an abandoned `running` step, verify the processes, destination and backup on both ends before clearing any matching stale lock. No automatic retries or lock expiration.

## Requirements

Locally:

- PHP 8.3+ and Laravel 12 or 13
- `pg_dump` and `psql` for PostgreSQL, `mysqldump` and `mysql` for MySQL, or `mariadb-dump` and `mariadb` for MariaDB. Use clients compatible with the database server and dump format.
- Bash, `ssh`, `rsync`, and `gzip` on your PATH. Stock macOS openrsync is supported; Homebrew rsync is optional.
- SSH key access to the remote, with its host key already verified and recorded in known_hosts

On each remote:

- Install the matching `jorisnoo/laravel-remote-sync` revision as a normal dependency. It requires `spatie/laravel-db-snapshots` >= 2.7. Tinker is not required.
- Install Bash, `rsync`, `gzip` and the native dump and restore clients for the remote database.
- A PHP binary that satisfies the app. The default `php` is tried first, then versioned binaries (`php8.5`, `php8.4`, ...). You can also pin one with `php_binary` in the config.

The remote's snapshot location, database driver, and deployment layout are discovered on each run. Database sync refuses missing or incompatible protocol information and requires a local filesystem disk with an absolute root on each machine. Use a simple absolute application path (letters, digits, `_`, `-`, `.`, `/`) and an SSH config alias for custom ports, IPv6 or bastions.

## Installation

```bash
composer require jorisnoo/laravel-remote-sync
php artisan vendor:publish --tag="remote-sync-config"
```

Configure a snapshots disk for spatie/laravel-db-snapshots in `config/filesystems.php` (on both sides, but they may differ):

```php
'disks' => [
    'snapshots' => [
        'driver' => 'local',
        'root' => database_path('snapshots'),
    ],
],
```

Then point your `.env` at the remote:

```env
REMOTE_SYNC_PRODUCTION_HOST=forge@your-server.com
REMOTE_SYNC_PRODUCTION_PATH=/home/forge/your-app.com
```

Verify the whole setup before the first sync:

```bash
php artisan remote-sync:doctor
```

Doctor checks your local binaries and snapshots disk and, for each configured remote, the SSH host key, application path, PHP binary, package compatibility, rsync version and database driver. Older rsync and openrsync use no progress flag.

## Configuration

The published `config/remote-sync.php`:

```php
return [
    'remotes' => [
        'production' => [
            'host' => env('REMOTE_SYNC_PRODUCTION_HOST'),
            'path' => env('REMOTE_SYNC_PRODUCTION_PATH'),
            'push' => env('REMOTE_SYNC_PRODUCTION_PUSH', false),
            // 'php_binary' => '/usr/bin/php8.4',
        ],
    ],

    // Used when several remotes are configured and none is passed.
    'default' => env('REMOTE_SYNC_DEFAULT'),

    // Storage-relative paths synced by the files scope.
    'paths' => ['app'],

    // Extra rsync excludes. Dotfiles and snapshot directories are always excluded.
    'exclude_paths' => [],

    // Synced as empty tables on pull, preserved on push. The migrations
    // table is always synced and `migrate --force` runs after every import.
    'exclude_tables' => ['cache', 'sessions', 'jobs', /* ... */],

    // false, or emails / *-wildcards of users to KEEP locally after a pull.
    'filter_users' => false,

    // Pull and push refuse to run when app.env is production unless this is true.
    'allow_production' => env('REMOTE_SYNC_ALLOW_PRODUCTION', false),

    'timeouts' => [
        'remote' => 300,      // short remote commands
        'transfer' => 1800,   // dumps, imports, rsync transfers
    ],
];
```

Add more remotes by repeating the pattern - the env var names follow the remote's key (`staging` reads `REMOTE_SYNC_STAGING_HOST`, and so on). Remotes with missing or placeholder values are rejected with a message naming the exact env var to set.

Table exclusions match the configured names and their Laravel-prefixed equivalents. For example, with the prefix `app_`, the default `sessions` exclusion also covers `app_sessions`.

A PostgreSQL exclusion includes every partition below the named table. Replacing a parent also drops its partitions, so a standard pull or push stops if it would remove a partition outside the transfer. Database sync refuses partition trees that span schemas, even with `--full`. Update both endpoints together so the preview can check the partition layout.

## Pulling

```bash
php artisan remote-sync:pull
```

With a terminal, choose a remote and scope, then confirm the plan. Without a terminal, supply the remote, scope and either a preview or confirmation.

| Flag | Effect |
| --- | --- |
| `--database` / `--files` | Select one or both scopes |
| `--full` | Import all tables, dropping local tables first |
| `--no-backup` | Skip the local `pre-pull-*` backup in text mode only |
| `--keep-snapshot` | Keep the downloaded snapshot file after import |
| `--delete` | Delete local files that no longer exist on the remote |
| `--path=app/public` | Sync only specific storage-relative paths (repeatable) |
| `--dry-run` | Print the plan and exit without changing anything |
| `--force` / `-f` | Answer the final confirmation with yes |

PostgreSQL transfers use the first configured schema on both ends. Its name must match. Upgrade both endpoints together. Even with `--full`, other schemas are left alone. Safety backups still cover the whole database. A transfer includes relations in that schema, so any custom types and functions they depend on must already exist on the destination.

A standard pull creates a full local backup, dumps the remote database, and downloads and verifies the snapshot. Excluded tables arrive with their schema but no data, including on the first pull. Local-only tables remain unless `--full` is set. After import the command runs `migrate --force` and `optimize:clear`; failure stops the sync with a non-zero exit status.

PostgreSQL dumps omit ownership and grants and load in one transaction. If a local-only foreign key conflicts with the replacement, the import fails and the previous data and constraints remain intact. Resolve the dependency before retrying. MySQL DDL is not transactional: keep the default backup. Use `php artisan remote-sync:load <backup-name>` to restore; allow temporary space for the uncompressed SQL at the destination. MariaDB sandbox headers are never stripped; install a current `mariadb` client when loading those dumps.

Sync uses the app's default database connection and its own dump options, not `db-snapshots.extraOptions`, `tables`, `exclude` or custom `dump` options. MySQL uses a single transaction, quick reads and no table locks. Use transactional tables and avoid concurrent DDL during dumps.

Only `--delete` previews destination-only file removals. Applying them requires a terminal.

Recovery backups include a list of tables, views and PostgreSQL sequences in the primary schema. After loading one, the command reports missing or extra objects and exits unsuccessfully if the lists differ. Review extra objects separately. Loading a backup does not remove every object created since the backup.

## Pushing

Pushing overwrites data on the remote, so it is stricter:

```bash
php artisan remote-sync:push staging --database
```

- The remote must have `'push' => true` in its config.
- Non-interactive runs must state the scope explicitly (`--database` and/or `--files`).
- The interactive confirmation requires typing `yes`.

A push leaves excluded tables alone, so it cannot carry their schema changes. If the remote has not yet run migrations that ran locally, including on a new empty database, the push and its preview stop with `migration_mismatch`. Run `php artisan migrate --force` on the remote first, then push again. This check is skipped if no excluded table exists on either end.

A database push checks migration history against the deployed code, backs up the remote first (`pre-push-*`), uploads a local snapshot, loads it on the remote without dropping tables (excluded tables are preserved), and runs remote migrations. If the load fails, the restore command for the remote backup is printed. Flags mirror pull: `--no-backup`, `--delete`, `--path=`, `--dry-run`, `--force`.

## Pruning snapshots

Prune retains the newest snapshots separately for each prefix on each side. Kept downloads never count against the backup limit.

```bash
php artisan remote-sync:prune                      # local + remote, keep the 5 newest
php artisan remote-sync:prune --local --keep=3
php artisan remote-sync:prune production --remote --dry-run
```

Prune only touches snapshots created by this package (`remote-sync-*`, `pre-pull-*`, `pre-push-*`). Pass `--all` to include your own spatie snapshots as well. `--keep` must be a non-negative integer; use `--keep=0` only to remove all eligible snapshots. If no remote can be selected, implicit local+remote mode warns and prunes locally.

## Safety

- Pull and push refuse to run when the local app environment is production; set `REMOTE_SYNC_ALLOW_PRODUCTION=true` in your `.env` only when that is intentional (the confirmation then requires a typed `yes`).
- One plan preview and one confirmation before anything changes; `--dry-run` everywhere.
- A full backup is created by default in either direction. After a backup succeeds its restore command is included with any subsequent step failure.
- SSH uses strict host-key checking on every connection, including rsync. For an unknown host, connect separately with SSH and compare the fingerprint against one obtained independently; the sync commands never enroll new keys.
- A failed pull restore keeps the local download. An uncertain remote restore keeps the remote transfer for inspection.
- `filter_users` runs only if the users table was imported with data. It matches emails case-insensitively; only `*` is a wildcard. Filtering skips deletion when no email matches. Once an email matches, rows without an email are removed along with other nonmatches.

## Security notes

- Database passwords are handed to `mysql`/`psql` via the `MYSQL_PWD`/`PGPASSWORD` environment variables, never as command-line arguments.
- Sync paths are validated against a strict character allowlist before being used in remote rsync specs.
- Use SSH keys; the package never handles SSH passwords.

## Testing

```bash
composer test
```

The release gate additionally enables the PostgreSQL and MySQL integration suites. See [RELEASING.md](RELEASING.md) for their local prerequisites; they never connect to an existing database server.

## License

The MIT License (MIT). Please see [License File](LICENSE.md) for more information.

---

Built with [Claude Code](https://claude.ai/code).

## Maintainer releases

See [RELEASING.md](RELEASING.md) for versioning, changelog entries and the release command.
