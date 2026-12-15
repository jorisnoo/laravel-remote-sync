<?php

namespace Noo\LaravelRemoteSync\Commands;

use Illuminate\Console\Command;
use Noo\LaravelRemoteSync\Snapshots\SnapshotDump;
use Noo\LaravelRemoteSync\Snapshots\Snapshots;
use Throwable;

class DumpCommand extends Command
{
    protected $signature = 'remote-sync:dump
        {name} {--exclude=*} {--empty=*}
        {--schema= : Verify the configured PostgreSQL schema before transfer}
        {--all-schemas : Create a whole-database recovery backup}';

    protected $description = 'Create a compressed database snapshot for remote-sync';

    public function handle(SnapshotDump $dump): int
    {
        try {
            if ($this->option('all-schemas') && ($this->option('schema') !== null || $this->option('empty') || $this->option('exclude'))) {
                $this->components->error('Choose either a schema transfer or a whole-database backup.');

                return self::FAILURE;
            }

            Snapshots::checkSchema($this->option('schema'));
            $dump->create($this->argument('name'), $this->option('exclude'), $this->option('empty'), $this->option('all-schemas'));
        } catch (Throwable $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
