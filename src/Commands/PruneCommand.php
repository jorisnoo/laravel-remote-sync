<?php

namespace Noo\LaravelRemoteSync\Commands;

use Illuminate\Console\Command;
use Noo\LaravelRemoteSync\Commands\Concerns\ResolvesRemote;
use Noo\LaravelRemoteSync\Remotes\Connection;
use Noo\LaravelRemoteSync\Remotes\Probe;
use Noo\LaravelRemoteSync\Remotes\RemoteRegistry;
use Noo\LaravelRemoteSync\Snapshots\Snapshots;
use Noo\LaravelRemoteSync\Sync\Pruner;
use Noo\LaravelRemoteSync\Sync\Run;
use Noo\LaravelRemoteSync\Sync\SyncFailure;
use Symfony\Component\Console\Output\OutputInterface;

use function Laravel\Prompts\confirm;

class PruneCommand extends Command
{
    use ResolvesRemote;

    protected $signature = 'remote-sync:prune
        {remote? : The remote environment to prune snapshots on}
        {--local : Only prune local snapshots}
        {--remote : Only prune remote snapshots}
        {--keep=5 : Number of most recent snapshots to keep}
        {--all : Also prune snapshots not created by this package}
        {--json : Return a JSON plan or result}
        {--expect= : Require a matching plan_id}
        {--dry-run : Show what would be deleted without deleting}
        {--f|force : Answer the confirmation with yes}';

    protected $description = 'Prune old database snapshots created by remote-sync, locally and/or on a remote';

    public function handle(): int
    {
        $run = new Run('prune', $this->option('json'), storage_path(), fn ($label) => $this->line($label));

        return $run->dispatch(fn () => $this->prune($run, $this->argument('remote')),
            fn ($data) => $this->output->writeln($data, OutputInterface::OUTPUT_RAW),
            fn ($message) => $this->components->error($message));
    }

    private function report(string $message): void
    {
        $this->line($message);
    }

    private function prune(Run $run, ?string $name): void
    {
        $local = $this->option('local');
        $remote = $this->option('remote');
        $preview = $this->option('dry-run');
        $force = $this->option('force');
        $expect = $this->option('expect');
        $raw = $this->option('keep');
        $all = $this->option('all');
        if ((! is_string($raw) && ! is_int($raw)) || ! ctype_digit((string) $raw)) {
            throw SyncFailure::usage('--keep must be a non-negative integer.');
        }
        $run->validate($preview, $force, $expect, true);
        if ($run->json && (! $local && ! $remote || $remote !== ($name !== null))) {
            throw SyncFailure::usage('Choose --local and/or --remote. Supply a remote name only with --remote.');
        }
        $connection = $info = $snapshots = null;
        if ($remote || ! $local) {
            $optional = ! $remote && $name === null;
            $target = $run->json ? app(RemoteRegistry::class)->get($name) : $this->resolveRemote($optional);
            if (! $target && ! $optional) {
                throw new SyncFailure('invalid_remote', 'Check the requested remote.');
            }
            if (! $target) {
                $this->report('No remote selected, pruning local snapshots only.');
            }
            if ($target) {
                $connection = new Connection($target);
                $connection->checkHostKey();
                $info = (new Probe)->run($connection);
                if ($info->snapshotDir === '') {
                    throw new SyncFailure('missing_disk', 'Cannot prune without a remote snapshot directory.');
                }
                $snapshots = app(Snapshots::class, compact('connection', 'info'));
            }
        }
        $pruner = new Pruner((int) $raw, $all, $local || ! $remote, $connection, $info, $snapshots);
        $pruner->execute($run, $preview, $expect, function (array $names) use ($run, $preview, $force) {
            $count = count($names['local']) + count($names['remote']);
            foreach ($names as $side => $files) {
                foreach ($files as $file) {
                    $this->report("{$side}  {$file}");
                }
            }
            if ($count === 0) {
                $this->report('Nothing to prune.');

                return true;
            }
            if ($preview) {
                $this->report('Dry run - nothing was changed.');

                return true;
            }
            if (! $force && ! $this->isInteractive()) {
                throw new SyncFailure('confirmation_required', 'Confirmation required: re-run with --force.');
            }

            return $force || $run->ask(fn () => confirm(label: "Delete {$count} snapshots?", default: false));
        });
        if (! $run->json) {
            foreach ($run->result['deleted'] as $side => $count) {
                if ($count > 0) {
                    $this->report("Deleted {$count} {$side} snapshot".($count === 1 ? '.' : 's.'));
                }
            }
        }
    }
}
