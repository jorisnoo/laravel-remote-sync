<?php

namespace Noo\LaravelRemoteSync\Commands;

use Illuminate\Console\Command;
use Noo\LaravelRemoteSync\Commands\Concerns\ResolvesRemote;
use Noo\LaravelRemoteSync\Remotes\Connection;
use Noo\LaravelRemoteSync\Remotes\Probe;
use Noo\LaravelRemoteSync\Remotes\RemoteRegistry;
use Noo\LaravelRemoteSync\Snapshots\Importer;
use Noo\LaravelRemoteSync\Snapshots\Snapshots;
use Noo\LaravelRemoteSync\Sync\Direction;
use Noo\LaravelRemoteSync\Sync\PlanRenderer;
use Noo\LaravelRemoteSync\Sync\Rsync;
use Noo\LaravelRemoteSync\Sync\Run;
use Noo\LaravelRemoteSync\Sync\SyncFailure;
use Noo\LaravelRemoteSync\Sync\SyncPlan;
use Noo\LaravelRemoteSync\Sync\SyncRequest;
use Noo\LaravelRemoteSync\Sync\SyncRunner;
use Symfony\Component\Console\Output\OutputInterface;

use function Laravel\Prompts\multiselect;

abstract class SyncCommand extends Command
{
    use ResolvesRemote;

    protected Direction $direction;

    public function handle(): int
    {
        $plan = null;
        $run = new Run($this->direction->value, $this->option('json'), storage_path(), fn ($label) => $this->line($label));
        $exit = $run->dispatch(function () use ($run, &$plan) {
            $plan = $this->sync($run);
        },
            fn ($json) => $this->output->writeln($json, OutputInterface::OUTPUT_RAW),
            function ($error) use ($run) {
                $this->components->error($error);
                if (($run->result['error']['code'] ?? null) === 'incompatible_remote') {
                    $this->line('Run remote-sync:doctor.');
                }
                if ($run->result['backup']['verified'] ?? false) {
                    $backup = $run->result['backup'];
                    $this->line("Restore database data on {$run->result['target']}: php artisan remote-sync:load {$backup['name']}");
                }
                if (isset($run->result['snapshot'])) {
                    $this->line('Snapshot kept for inspection: '.$run->result['snapshot']);
                }
            });
        $push = $this->direction === Direction::Push;
        if (! $run->json && $exit === 0 && $plan) {
            if ($run->result['filter_users']['skipped'] ?? false) {
                $this->components->warn(isset($run->result['filter_users']['reason']) ? 'Users were not imported. Filter skipped.' : __('remote-sync::messages.warnings.filter_users_skipped'));
            }
            $this->components->success(__('remote-sync::messages.success.'.($push ? 'pushed' : 'pulled'), ['scope' => $plan->scopeSummary(), 'name' => $run->result[$push ? 'target' : 'source']]));
        }

        return $exit;
    }

    private function sync(Run $run): ?SyncPlan
    {
        if (app()->isProduction() && ! config('remote-sync.allow_production')) {
            throw new SyncFailure('production_refused', __('remote-sync::messages.errors.production_refused'));
        }
        $push = $this->direction === Direction::Push;
        $interactive = ! $run->json && $this->isInteractive();
        $preview = $this->option('dry-run');
        $force = $this->option('force');
        $database = $this->option('database');
        $files = $this->option('files');
        if (! $database && ! $files && $interactive && ! $force && ! $this->option('path')) {
            $chosen = multiselect(
                label: __('remote-sync::prompts.operations.'.$run->action.'_label'),
                options: ['database' => __('remote-sync::prompts.operations.database'), 'files' => __('remote-sync::prompts.operations.files')],
                default: $push ? ['database'] : ['database', 'files'], required: true,
            );
            $database = in_array('database', $chosen, true);
            $files = in_array('files', $chosen, true);
        }
        $request = new SyncRequest($this->direction, $database, $files, ! $this->option('no-backup'), $this->option('delete'),
            $this->option('path'), config('remote-sync.paths', []), ! $push && $this->option('keep-snapshot'), ! $push && $this->option('full'));
        $request->validate($run, $preview, $force, $this->option('expect'), $interactive);
        if (! $interactive && ! $this->argument('remote')) {
            throw SyncFailure::usage('Specify the full remote name.');
        }
        if ($run->json) {
            $remote = app(RemoteRegistry::class)->get($this->argument('remote'));
        } else {
            $remote = $this->resolveRemote() ?? throw new SyncFailure('invalid_remote', 'Check the remote configuration.');
        }
        if ($push && ! $remote->push) {
            throw new SyncFailure('push_disabled', "Push is not allowed for remote [{$remote->name}].");
        }
        $connection = new Connection($remote);
        $connection->checkHostKey();
        try {
            $info = app(Probe::class)->run($connection);
        } catch (\Throwable $e) {
            if (! $run->json) {
                $this->line("Run remote-sync:doctor {$remote->name}");
            }
            throw $e;
        }
        $rsync = new Rsync($connection, $interactive, ! $run->json && $this->output->isVerbose());
        $runner = new SyncRunner($run, $request, $connection, $info, $rsync,
            app(Snapshots::class, compact('connection', 'info')), config('remote-sync'), app(Importer::class), $this->callSilently(...));
        $plan = $runner->prepare($preview, $this->option('expect'));
        if (! $run->json) {
            (new PlanRenderer($this->getOutput()))->render($remote, $info, $plan);
            if ($preview) {
                $this->components->info(__('remote-sync::messages.info.dry_run_done'));
            }
        }
        if ($preview) {
            return null;
        }
        $label = $force ? '' : __('remote-sync::prompts.confirm.'.$run->action, ['scope' => $plan->scopeSummary(), 'name' => $remote->name]);
        if (! $force && ! $run->ask(fn () => $push ? $this->confirmWithTypedYes($label) : $this->confirmPlan($label))) {
            $run->success('cancelled');

            return null;
        }
        $runner->execute($plan);

        return $plan;
    }
}
