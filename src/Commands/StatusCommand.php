<?php

namespace Noo\LaravelRemoteSync\Commands;

use Illuminate\Console\Command;
use Noo\LaravelRemoteSync\Sync\Run;
use Symfony\Component\Console\Output\OutputInterface;

class StatusCommand extends Command
{
    protected $signature = 'remote-sync:status {id} {--json : Always returned as JSON}';

    protected $description = 'Read the last recorded local result for a sync or prune';

    public function handle(): int
    {
        return Run::status(storage_path(), $this->argument('id'), fn ($data) => $this->output->writeln($data, OutputInterface::OUTPUT_RAW));
    }
}
