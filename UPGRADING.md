# Upgrading

## 0.9 to 0.10

1. Pause scheduled syncs and upgrade both endpoints to `jorisnoo/laravel-remote-sync:^0.10`. PostgreSQL syncs with an endpoint on 0.9 stop with `incompatible_remote`.
2. Before a push, run `php artisan migrate --force` on the remote if it has pending migrations. A push leaves excluded tables alone, so it now stops instead of skipping their schema changes.
3. Check PostgreSQL partitions. An exclusion now covers every partition below the named table. Partition trees that span schemas cannot be synced.
4. If your database connection uses a table prefix, preview the next sync. An exclusion such as `sessions` now also covers the prefixed table, for example `app_sessions`.

## 0.8 to 0.9

1. Pause scheduled syncs and upgrade both endpoints to `jorisnoo/laravel-remote-sync:^0.9`. Install the package as a regular dependency on the remote. Keep your existing snapshots disk.
2. Use the same database driver on both ends. For PostgreSQL, check that the first schema in each search path has the same name. Transfers include its tables, views and sequences. Install any required types and functions on the destination first. Other schemas stay outside the transfer, even with `--full`.
3. Pass the exact remote and `--database`, `--files` or both to unattended commands. Use `--files --path=app/public` for one directory. An explicit missing path fails the run. Move any `--delete` operation to an interactive terminal.
4. Check the migration history and deployed migrations before a push. Production pushes also require a remote named `production` or `prod` with `push` enabled and top-level `'allow_production_push' => true` in the local sync configuration. The existing `allow_production` setting controls running the command from production.
5. Run the checks and preview the first pull before resuming automation.

```sh
php artisan remote-sync:doctor staging --json
php artisan remote-sync:pull staging --database --dry-run --json
```

JSON mode requires backups. Use exactly one of `--dry-run` or `--force`. For push, prune and `--full` pull, review the preview and supply its `plan_id` as `--expect` on apply. Prune now keeps the requested count separately for each snapshot type.

Keep `storage/.remote-sync` private and shared across releases on each host. If a run stops, read `php artisan remote-sync:status <run_id> --json` before retrying. Check the destination and any active processes before clearing a stale lock. An imported database may only need maintenance or file sync. See the [agent workflow](README.md#agent-workflow).

## 0.7 to 0.8

- Laravel 11 is no longer supported. Upgrade both applications to Laravel 12 or 13 on PHP 8.3+ before installing 0.8.
- Deploy this package as a regular dependency on each database remote. `remote-sync:info`, `remote-sync:dump` and `remote-sync:load` replace Tinker discovery and Spatie's SQL loader. Configure a local snapshots disk on both ends and install the native database tools and Bash.
- Verify the server's SSH host key independently and enroll it with SSH before running sync. Use SSH config aliases for nonstandard connections.
- Keep the configured database backup disk. New backups use the same `.sql.gz` format; restore new backups with `php artisan remote-sync:load <name>`. Do not assume older dumps omit ownership or contain replacement statements.
- Exclusions on pull now transfer structure without data; push still preserves excluded remote tables. Custom Spatie dump options do not apply to the sync-specific dumper. Failed migrations return a failure status.

## 0.6 to 0.7

Version 0.7 redesigned the commands. They prompt for nothing except the remote, the scope, and one final confirmation; every other decision is a flag with a safe default.

### Commands

| Before | After |
| --- | --- |
| `remote-sync:pull` (7-8 prompts) | `remote-sync:pull` (plan preview + one confirmation) |
| `remote-sync:push` | `remote-sync:push` (scope required non-interactively) |
| `remote-sync:cleanup-snapshots` | `remote-sync:prune` |
| - | `remote-sync:doctor` (new preflight diagnosis) |

### Flags

| Before | After |
| --- | --- |
| `pull` had no `--database` / `--files` | Both commands accept `--database` / `--files` |
| `--path=` (single) | `--path=` repeatable |
| `--no-clear-cache` | Removed - caches are always cleared after a DB pull |
| `push --remote-host= --remote-path=` | Removed - push only targets configured remotes |
| `--force` skipped every prompt | `--force` only answers the final confirmation; it never implies `--delete` |
| Files delete prompt defaulted to yes | Deletion is opt-in via `--delete` only |
| `prune --all` | New - includes snapshots not created by this package |

### Config (`config/remote-sync.php`)

| Before | After |
| --- | --- |
| `remotes.*.push_allowed` | `remotes.*.push` (env: `REMOTE_SYNC_*_PUSH`) |
| - | `remotes.*.php_binary` (optional, skips auto-detection) |
| Placeholder defaults (`forge@your-server`) | No fallbacks; placeholders are rejected with the env var to set |
| `timeouts` with 6 keys | `timeouts.remote` and `timeouts.transfer` |
| `exclude_paths => ['app/snapshots']` | `[]` - snapshot directories are excluded automatically |
| - | `allow_production` (default false) |

### Behavior

- Commands now refuse to run when the local environment is production (previously a confirmation). Set `allow_production => true` to override.
- The remote snapshot location is discovered from the remote's own db-snapshots config. Local and remote snapshot disks no longer need to match.
- The migrations table is always included in dumps, and `migrate --force` always runs after an import (locally on pull, remotely on push). The migration-diff preview is gone.
- Downloaded snapshots are integrity-checked (`gzip -t`) before anything touches the database. On a failed import the downloaded snapshot is kept and the restore command for the automatic backup is printed.
- Backup snapshots are now named `pre-pull-*` / `pre-push-*` (previously `local-before-sync-*` / `pre-push-backup-*`), and `prune` only deletes package-prefixed snapshots unless `--all` is passed.
- Non-interactive runs require `--force`, and an unknown SSH host key is never accepted automatically.
