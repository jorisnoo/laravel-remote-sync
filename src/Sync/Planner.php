<?php

namespace Noo\LaravelRemoteSync\Sync;

use Illuminate\Support\Facades\DB;
use Noo\LaravelRemoteSync\Remotes\RemoteInfo;
use Noo\LaravelRemoteSync\Snapshots\Importer;
use Noo\LaravelRemoteSync\Snapshots\Inventory;
use Noo\LaravelRemoteSync\Snapshots\Snapshots;
use RuntimeException;
use Throwable;

class Planner
{
    public function __construct(
        protected RemoteInfo $info,
        protected Rsync $rsync,
        protected Importer $importer,
        private array $localPartitions = [],
    ) {}

    /**
     * @param  list<string>  $paths
     *
     * @throws RuntimeException when a files dry-run fails
     */
    public function pull(
        bool $database,
        bool $files,
        bool $full = false,
        bool $backup = true,
        bool $keepSnapshot = false,
        bool $delete = false,
        array $paths = []
    ): SyncPlan {
        $excluded = $database && ! $full
            ? Inventory::includingPartitions(Importer::excludedTables(), $this->info->details['partitions'] ?? [])
            : [];

        $tablesToSync = $database
            ? ($full ? $this->info->tables : array_values(array_diff($this->info->tables, $excluded)))
            : [];

        if ($database && ! $full) {
            // Even an empty table is dropped and recreated on pull.
            $this->checkPartitions($this->info->tables, $this->localPartitions);
        }

        $tablesToTruncate = ($database && ! $full)
            ? array_values(array_intersect($excluded, $this->info->tables))
            : [];

        [$fileChanges, $fileExcludes] = $files
            ? $this->analyzeFiles(Direction::Pull, $paths, $delete)
            : [[], []];

        $filterUsers = config('remote-sync.filter_users', false);
        if ($database && $filterUsers) {
            $db = DB::connection();
            $builder = $db->getSchemaBuilder();
            [$schema, $users] = $builder->parseSchemaAndTable(config('auth.providers.users.table', 'users'), true);
            if ($schema !== $builder->getCurrentSchemaName() || ! in_array($db->getTablePrefix().$users, $tablesToSync, true)) {
                $filterUsers = false;
            }
        }

        return new SyncPlan(
            direction: Direction::Pull,
            database: $database,
            files: $files,
            full: $full,
            excluded: $excluded,
            backup: $backup,
            keepSnapshot: $keepSnapshot,
            delete: $delete,
            paths: $files ? $paths : [],
            tablesToSync: $tablesToSync,
            tablesToTruncate: $tablesToTruncate,
            fileChanges: $fileChanges,
            fileExcludes: $fileExcludes,
            filterUsers: ($database && is_array($filterUsers) && $filterUsers !== []) ? array_values($filterUsers) : null,
            snapshotName: $database ? Snapshots::transferName() : '',
            backupName: ($database && $backup) ? Snapshots::pullBackupName() : '',
        );
    }

    /**
     * @param  list<string>  $paths
     *
     * @throws RuntimeException when a files dry-run fails
     */
    public function push(
        bool $database,
        bool $files,
        bool $backup = true,
        bool $delete = false,
        array $paths = []
    ): SyncPlan {
        $excluded = $database
            ? Inventory::includingPartitions(Importer::excludedTables(), $this->localPartitions, $this->info->details['partitions'] ?? [])
            : [];

        $localTables = $database ? $this->importer->localTables() : [];

        $tablesToSync = $database
            ? array_values(array_diff($localTables, $excluded))
            : [];

        if ($database) {
            $this->checkPartitions($tablesToSync, $this->info->details['partitions'] ?? []);
        }

        $tablesToPreserve = $database
            ? array_values(array_intersect($excluded, $this->info->tables))
            : [];

        [$fileChanges, $fileExcludes] = $files
            ? $this->analyzeFiles(Direction::Push, $paths, $delete)
            : [[], []];

        return new SyncPlan(
            direction: Direction::Push,
            database: $database,
            files: $files,
            backup: $backup,
            delete: $delete,
            paths: $files ? $paths : [],
            tablesToSync: $tablesToSync,
            excluded: $excluded,
            tablesToPreserve: $tablesToPreserve,
            fileChanges: $fileChanges,
            fileExcludes: $fileExcludes,
            snapshotName: $database ? Snapshots::transferName() : '',
            backupName: ($database && $backup) ? Snapshots::pushBackupName() : '',
        );
    }

    private function checkPartitions(array $replaced, array $destination): void
    {
        foreach ($destination as $parent => $children) {
            if (in_array((string) $parent, $replaced, true) && ($lost = array_diff($children, $replaced))) {
                throw new SyncFailure('unsupported_relation', "Replacing {$parent} would drop unsynced partitions: ".implode(', ', $lost).'.');
            }
        }
    }

    /**
     * @param  list<string>  $paths
     * @return array{0: array<string, FileChanges>, 1: array<string, list<string>>}
     */
    protected function analyzeFiles(Direction $direction, array $paths, bool $delete): array
    {
        $changes = [];
        $excludes = [];

        if ($this->info->hasDbSnapshots && $this->info->snapshotDir === '') {
            throw new RuntimeException('Cannot sync files safely: the remote snapshot directory is unknown and backups cannot be excluded.');
        }

        foreach ($paths as $path) {
            $localPath = storage_path($path);
            $excludes[$path] = $this->snapshotDirExcludesFor($path);

            if ($direction === Direction::Push && ! is_dir($localPath)) {
                $changes[$path] = new FileChanges;

                continue;
            }

            $temporaryPath = null;

            try {
                if ($direction === Direction::Pull && ! is_dir($localPath)) {
                    // A first pull may target nested directories that do not exist yet.
                    // Compare with an empty directory without touching the destination.
                    $ancestor = $localPath;
                    while (! file_exists($ancestor) && ! is_link($ancestor)) {
                        $ancestor = dirname($ancestor);
                    }
                    if (! is_dir($ancestor)) {
                        throw new RuntimeException("Not a directory: {$ancestor}");
                    }

                    $localPath = sys_get_temp_dir().'/remote-sync-'.bin2hex(random_bytes(16));
                    if (! mkdir($localPath, 0700)) {
                        throw new RuntimeException('Could not create a temporary directory for the dry run.');
                    }
                    $temporaryPath = $localPath;
                }

                $changes[$path] = $this->rsync->dryRun(
                    $direction,
                    "{$this->info->storagePath()}/{$path}/",
                    rtrim($localPath, '/').'/',
                    excludes: $excludes[$path],
                    delete: $delete,
                );
            } catch (Throwable $e) {
                throw new RuntimeException("Could not analyze files for storage/{$path}: {$e->getMessage()}", previous: $e);
            } finally {
                if ($temporaryPath !== null) {
                    rmdir($temporaryPath);
                }
            }
        }

        return [$changes, $excludes];
    }

    /**
     * Exclude patterns keeping snapshot directories out of file syncs,
     * wherever the local and remote snapshot disks actually live.
     *
     * @return list<string>
     */
    protected function snapshotDirExcludesFor(string $path): array
    {
        $directories = [
            [$this->info->storagePath().'/'.$path, $this->info->snapshotDir],
            [storage_path($path), Snapshots::configuredLocalDir()],
        ];
        $excludes = [];

        foreach ($directories as [$syncDir, $snapshotDir]) {
            if ($snapshotDir === null || $snapshotDir === '') {
                continue;
            }

            $syncDir = rtrim(str_replace('\\', '/', $syncDir), '/').'/';
            $snapshotDir = rtrim(str_replace('\\', '/', $snapshotDir), '/').'/';
            if (str_starts_with($syncDir, $snapshotDir)) {
                return ['*'];
            }
            if (str_starts_with($snapshotDir, $syncDir)) {
                $excludes[] = '/'.rtrim(substr($snapshotDir, strlen($syncDir)), '/');
            }
        }

        return array_values(array_unique($excludes));
    }
}
