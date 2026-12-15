<?php

namespace Noo\LaravelRemoteSync\Sync;

use Closure;
use Noo\LaravelRemoteSync\Remotes\Connection;
use Noo\LaravelRemoteSync\Remotes\Probe;
use Noo\LaravelRemoteSync\Remotes\RemoteInfo;
use Noo\LaravelRemoteSync\Snapshots\Snapshots;

/** A download must never displace a recovery backup from the retention budget. */
final class Pruner
{
    public function __construct(
        private int $keep,
        private bool $all,
        private bool $local,
        private ?Connection $connection,
        private ?RemoteInfo $info,
        private ?Snapshots $snapshots,
    ) {}

    public function execute(Run $run, bool $preview, ?string $expect, Closure $confirm): void
    {
        if (! $preview) {
            $run->lock($this->local, $this->connection, $this->info?->storagePath());
            if ($this->connection && (new Probe)->run($this->connection) != $this->info) {
                throw new SyncFailure('plan_changed', 'The remote changed. Preview again.');
            }
        }
        $local = $this->local ? Snapshots::listLocal() : [];
        $remote = $this->snapshots?->listRemote() ?? [];
        $victims = ['local' => $this->select($local), 'remote' => $this->select($remote)];
        $names = array_map(static fn ($items) => array_map('basename', array_column($items, 'path')), $victims);
        $run->plan(['keep' => $this->keep, 'all' => $this->all, 'local' => $this->local,
            'remote' => $this->connection?->remote->name, 'delete' => $names],
            [$this->connection?->remote, $this->info, $local, $remote], $expect);
        $run->result['deleted'] = ['local' => 0, 'remote' => 0];
        if (! $run->json && ! $confirm($names) && ! $preview) {
            $run->success('cancelled');

            return;
        }
        if ($preview) {
            return;
        }
        foreach ($victims as $side => $items) {
            if (! $items) {
                continue;
            }
            $run->start('prune_'.$side, 'Pruning '.$side.' snapshots', true);
            foreach ($items as $item) {
                $ok = $side === 'local' ? unlink($item['path']) : $this->snapshots->pruneRemoteFile($item['path'])->successful();
                if (! $ok) {
                    throw new SyncFailure('prune_failed', "Failed to delete {$side} snapshot: ".$item['name']);
                }
                $run->result['deleted'][$side]++;
            }
        }
        $run->success($victims['local'] || $victims['remote'] ? 'completed' : 'unchanged');
    }

    private function select(array $snapshots): array
    {
        $counts = [];
        $victims = [];
        foreach ($snapshots as $snapshot) {
            $group = 'other';
            foreach (Snapshots::NAME_PREFIXES as $prefix) {
                if (str_starts_with($snapshot['name'], $prefix)) {
                    $group = $prefix;
                    break;
                }
            }
            if ($group === 'other' && ! $this->all) {
                continue;
            }
            $counts[$group] = ($counts[$group] ?? 0) + 1;
            if ($counts[$group] > $this->keep) {
                $victims[] = $snapshot;
            }
        }

        return $victims;
    }
}
