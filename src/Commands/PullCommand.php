<?php

namespace Noo\LaravelRemoteSync\Commands;

use Noo\LaravelRemoteSync\Sync\Direction;

class PullCommand extends SyncCommand
{
    protected Direction $direction = Direction::Pull;

    protected $signature = 'remote-sync:pull
        {remote? : The remote environment to pull from}
        {--database : Pull the database}
        {--files : Pull storage files}
        {--full : Import all tables (no exclusions) and drop local tables first}
        {--no-backup : Skip the local backup snapshot}
        {--keep-snapshot : Keep the downloaded snapshot file after import}
        {--delete : Delete local files that do not exist on the remote}
        {--path=* : Sync only these storage-relative paths}
        {--json : Emit a machine-readable plan or result}
        {--expect= : Require this preview plan_id}
        {--dry-run : Show the plan without changing anything}
        {--f|force : Answer the final confirmation with yes}';

    protected $description = 'Pull the database and/or storage files from a remote environment';
}
