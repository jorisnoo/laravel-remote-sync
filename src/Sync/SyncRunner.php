<?php

namespace Noo\LaravelRemoteSync\Sync;

use Closure;
use Illuminate\Contracts\Process\ProcessResult;
use Noo\LaravelRemoteSync\Remotes\Connection;
use Noo\LaravelRemoteSync\Remotes\Probe;
use Noo\LaravelRemoteSync\Remotes\RemoteInfo;
use Noo\LaravelRemoteSync\Snapshots\Importer;
use Noo\LaravelRemoteSync\Snapshots\Inventory;
use Noo\LaravelRemoteSync\Snapshots\Snapshots;
use Noo\LaravelRemoteSync\Support\CleanupStack;
use RuntimeException;
use Throwable;

/** Both directions execute the same ordered stages with one destination. */
final class SyncRunner
{
    private bool $push;

    private array $local = [];

    public function __construct(
        private Run $run,
        private SyncRequest $request,
        private Connection $connection,
        private RemoteInfo $info,
        private Rsync $rsync,
        private Snapshots $snapshots,
        private array $config,
        private Importer $importer,
        private Closure $artisan,
    ) {
        $this->push = $request->direction === Direction::Push;
    }

    public function prepare(bool $preview, ?string $expect): SyncPlan
    {
        $info = $this->info;
        $request = $this->request;
        $remote = $this->connection->remote;
        $environment = $info->details['environment'] ?? null;
        $this->run->result += [
            'source' => $this->push ? 'local' : $remote->name,
            'target' => $this->push ? $remote->name : 'local',
            'database' => $request->database ? 'not_started' : 'not_requested',
            'files' => $request->files ? 'not_started' : 'not_requested',
        ];
        if (! $info->hasRsync) {
            throw new SyncFailure('missing_rsync', 'Install rsync on the remote.');
        }
        if (($this->push || $request->database) && (! is_string($environment) || $environment === '')) {
            throw new SyncFailure('incompatible_remote', 'Update remote-sync on both endpoints to verify the environment.');
        }
        if ($this->push && in_array(strtolower($environment), ['production', 'prod'], true)
            && (! in_array(strtolower($remote->name), ['production', 'prod'], true) || ($this->config['allow_production_push'] ?? false) !== true)) {
            throw new SyncFailure('production_refused', 'Production requires an explicitly named production target and allow_production_push.');
        }
        if (! $preview) {
            $this->run->lock(true, ($this->push || $request->database) ? $this->connection : null, $info->storagePath());
            $this->recheck();
        }
        $db = null;
        if ($request->database) {
            if (($error = $info->databaseProblem()) !== null) {
                throw new SyncFailure('incompatible_remote', $error.' Run remote-sync:doctor.');
            }
            if (! Snapshots::configuredLocalDir()) {
                throw new SyncFailure('missing_disk', 'Configure a local snapshots disk.');
            }
            if ($info->driver !== Importer::localDriver()) {
                throw new SyncFailure('driver_mismatch', 'Database driver mismatch. Check both endpoints.');
            }
            $this->local = Inventory::capture($this->importer);
            Inventory::assertCompatible($this->local, $info->details, $this->push, Importer::excludedTables());
        }
        $paths = $request->paths;
        if ($paths) {
            $missing = $this->push
                ? array_filter($paths, fn ($path) => ! is_dir(storage_path($path)))
                : $this->rsync->missingRemoteSources($info->workingPath, $paths);
            $paths = array_values(array_diff($paths, $missing));
        }
        $planner = new Planner($info, $this->rsync, $this->importer, $this->local['partitions'] ?? []);
        $plan = $this->push
            ? $planner->push($request->database, $request->files, $request->backup, $request->delete, $paths)
            : $planner->pull($request->database, $request->files, $request->full, $request->backup, $request->keepSnapshot, $request->delete, $paths);
        if ($plan->database) {
            [$source, $target] = $this->push ? [$this->local, $info->details] : [$info->details, $this->local];
            if (empty($source['tables'])) {
                throw new SyncFailure('empty_source', 'The source has no tables. Verify the database connection.');
            }
            $excluded = $plan->excluded;
            $db = [
                'driver' => $info->driver, 'schema' => $source['schema'],
                'replace' => $plan->tablesToSync,
                'empty' => $plan->tablesToTruncate,
                'preserve' => $plan->tablesToPreserve, 'filter_users' => $plan->filterUsers !== null,
                'drop' => $request->full ? array_values(array_diff($target['tables'], $source['tables'])) : [],
                'views' => array_values(array_diff($source['views'], $excluded)),
                'sequences' => array_keys(array_diff($source['sequences'], $this->push ? $excluded : [])),
                'full' => $request->full, 'maintenance' => $this->push ? ['migrate'] : ['migrate', 'optimize:clear'],
            ];
        }
        $skipped = array_values(array_diff($request->paths, $plan->paths));
        if ($skipped && $request->requested) {
            throw new SyncFailure('source_missing', 'A requested source path does not exist. Check --path.');
        }
        if (! $plan->database && ! $plan->paths) {
            throw new SyncFailure('source_missing', 'No configured source directories exist.');
        }
        $this->run->plan([
            'remote' => $remote->name, 'environment' => $environment,
            'release' => $info->release,
            'database' => $db, 'backup' => $plan->database && $plan->backup,
            'keep_snapshot' => $plan->database && $plan->keepSnapshot,
            'paths' => $plan->paths, 'skipped_paths' => $skipped,
            'changes' => array_map(static fn (FileChanges $changes) => [
                'transfers' => $changes->transferCount(), 'deletions' => $changes->deletionCount(),
            ], $plan->fileChanges),
            'transfers' => $plan->totalTransfers(),
            'delete' => $plan->delete,
            'deletions' => $plan->delete ? $plan->totalDeletions() : 0,
        ], [
            $remote, $info, $this->local, $request, $plan->fileChanges, $plan->fileExcludes,
            $this->config['exclude_paths'] ?? [], storage_path(), Snapshots::configuredLocalDir(), $this->config['filter_users'] ?? false, $excluded ?? [],
        ], $expect);

        return $plan;
    }

    private function recheck(): void
    {
        if ((new Probe)->run($this->connection) != $this->info) {
            throw new SyncFailure('plan_changed', 'Remote deployment or inventory changed. Preview again.');
        }
    }

    public function execute(SyncPlan $plan): void
    {
        $cleanup = new CleanupStack;
        try {
            if ($plan->database) {
                $this->database($plan, $cleanup);
            }
            if ($plan->paths) {
                // Imports may change the inventory. The deployment must still match.
                $current = (new Probe)->run($this->connection);
                if ($current->workingPath !== $this->info->workingPath || (! $plan->database && $current != $this->info)) {
                    throw new SyncFailure('plan_changed', 'Remote deployment changed. Preview the file scope again.');
                }
            }
            if ($this->request->files && ! $plan->paths) {
                $this->run->result['files'] = 'skipped';
            }
            $filesChanged = false;
            foreach ($plan->paths as $path) {
                $local = storage_path($path);
                if ($this->push && ! is_dir($local)) {
                    throw new SyncFailure('source_missing', 'A source directory disappeared. Review the file plan again.');
                }
                $filesChanged = $filesChanged || ! is_dir($local);
                if (! $this->push && ! is_dir($local) && ! mkdir($local, 0755, true) && ! is_dir($local)) {
                    throw new RuntimeException('Cannot create the destination directory.');
                }
                $this->run->result['files'] = 'in_progress';
                $this->run->start('files:'.$path, "Syncing storage/{$path}", true);
                if ($this->push) {
                    // rsync creates only the last level of a missing destination.
                    $directory = escapeshellarg($this->info->storagePath().'/'.$path);
                    $created = $this->connection->run("test -d {$directory} || { mkdir -p {$directory} && echo CREATED=1; }");
                    $this->check($created, 'transfer_failed', 'Cannot create the destination directory. Check the remote storage permissions.');
                    $filesChanged = $filesChanged || str_contains($created->output(), 'CREATED=1');
                }
                $result = $this->rsync->transfer($plan->direction, $this->info->storagePath()."/{$path}/",
                    rtrim($local, '/').'/', $plan->fileExcludes[$path] ?? [], $plan->delete, itemize: $this->run->json);
                $this->check($result, 'transfer_failed', 'Inspect the destination files and retry only the file scope.');
                $filesChanged = $filesChanged || ! $this->run->json || trim($result->output()) !== '';
            }
            if ($plan->paths) {
                $this->run->result['files'] = $filesChanged ? 'synced' : 'unchanged';
            }
            $this->run->success(! $plan->database && ! $filesChanged ? 'unchanged' : 'completed');
        } finally {
            $outcome = $cleanup->run();
            foreach ($outcome['failed'] as $item => $message) {
                $this->run->result['cleanup_failed'][] = $item;
            }
        }
    }

    private function database(SyncPlan $plan, CleanupStack $cleanup): void
    {
        $name = $plan->snapshotName;
        $backup = $plan->backupName;
        $snapshots = $this->snapshots;
        if ($plan->backup) {
            $this->run->result['backup'] = [
                'side' => $this->push ? 'remote' : 'local',
                'name' => $backup, 'verified' => false,
            ];
            $this->run->start('backup', 'Backing up the destination');
            if ($this->push) {
                $this->check($snapshots->createRemote($backup, backup: true), 'backup_failed', 'Remote backup failed.');
                $this->check($this->connection->run('gzip -t -- '.escapeshellarg($snapshots->remotePath($backup)), $this->connection->transferTimeout()), 'backup_failed', 'Remote backup verification failed.');
            } else {
                $snapshots->createLocal($backup, backup: true);
                if (! Snapshots::verifyGzip($backup)) {
                    throw new SyncFailure('backup_failed', 'Backup integrity check failed.');
                }
            }
            $this->run->result['backup']['verified'] = true;
        }

        $this->run->result['transfer_name'] = $name;
        $this->run->start('dump', 'Creating the source snapshot');
        $cleanup->push('remote:'.$name, function () use ($snapshots, $name) {
            if (! $snapshots->deleteRemote($name)->successful()) {
                throw new RuntimeException('Remote cleanup failed.');
            }
        });
        $cleanup->push('local:'.$name, static function () use ($name) {
            if (is_file(Snapshots::localPath($name)) && ! Snapshots::deleteLocal($name)) {
                throw new RuntimeException('Local cleanup failed.');
            }
        });
        if ($this->push) {
            $snapshots->createLocal($name, $plan->excluded);
        } else {
            $this->check($snapshots->createRemote($name, $plan->excluded), 'dump_failed', 'Remote snapshot creation failed.');
        }

        $this->run->start('transfer', 'Transferring and verifying the snapshot');
        $this->check($this->push ? $snapshots->upload($name) : $snapshots->download($name),
            'transfer_failed', 'Snapshot transfer failed. Check rsync and free space.');
        if (! $this->push && ! Snapshots::verifyGzip($name)) {
            throw new SyncFailure('corrupt_snapshot', 'Snapshot integrity check failed.');
        }
        $this->run->start('verify_plan', 'Rechecking the database and deployment');
        $this->recheck();
        if (Inventory::capture($this->importer) !== $this->local) {
            throw new SyncFailure('plan_changed', 'Local database inventory changed. Preview again.');
        }
        if (! $this->push && $plan->keepSnapshot) {
            $cleanup->forget('local:'.$name);
            $this->run->result['snapshot'] = $name;
        }
        $this->run->result['database'] = 'restore_started';
        $this->run->start('restore', 'Restoring the destination database', true);
        try {
            $this->check($this->push ? $snapshots->loadRemote($name) : $this->importer->import($name, dropTables: $plan->full),
                'restore_failed', $this->push ? 'Failed to load snapshot on remote:' : 'Import failed:');
        } catch (Throwable $e) {
            if (! $this->push) {
                $cleanup->forget('local:'.$name);
                $this->run->result['snapshot'] = $name;
            } elseif (! $e instanceof SyncFailure || $e->reason === 'outcome_unknown') {
                $cleanup->forget('remote:'.$name);
                $this->run->result['snapshot'] = $name;
            }
            throw $e;
        }
        $this->run->result['database'] = 'imported';
        if ($this->push) {
            $this->run->start('migrate', 'Running remote migrations');
            $this->check($this->connection->artisan($this->info, 'migrate --force --no-interaction', $this->connection->transferTimeout()),
                'maintenance_failed', 'Remote migrations failed. Check migrations before syncing files.');

            return;
        }

        if ($plan->filterUsers !== null) {
            $this->run->start('filter_users', 'Applying the user filter');
            $this->run->result['filter_users'] = $this->importer->filterUsers($plan->filterUsers);
        } elseif (! empty($this->config['filter_users'])) {
            $this->run->result['filter_users'] = ['skipped' => true, 'reason' => 'table_not_imported'];
        }
        foreach (['migrate' => ['--force' => true], 'optimize:clear' => []] as $command => $options) {
            $this->run->start($command, "Running {$command}");
            $detail = '';
            try {
                $failed = ($this->artisan)($command, $options + ['--no-interaction' => true]) !== 0;
            } catch (Throwable $e) {
                // Laravel rethrows a failing migration. The command has ended, so the outcome is known.
                $failed = true;
                $detail = $e->getMessage();
            }
            if ($failed) {
                throw new SyncFailure('maintenance_failed', $command === 'migrate'
                    ? 'Migrations failed. Check the imported database before syncing files.'
                    : 'Clearing local caches failed.', 1, $detail);
            }
        }
    }

    private function check(ProcessResult $result, string $code, string $message): void
    {
        if ($result->successful()) {
            return;
        }
        if ($this->push && $result->exitCode() === 255 && in_array($code, ['restore_failed', 'maintenance_failed'], true)) {
            throw new SyncFailure('outcome_unknown', 'Connection lost. Inspect the remote operation and lock before retrying.');
        }
        if (! $this->run->json) {
            throw new SyncFailure($code, $message, 1, trim($result->errorOutput()."\n".$result->output()));
        }
        throw new SyncFailure($code, $message);
    }
}
