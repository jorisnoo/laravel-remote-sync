<?php

namespace Noo\LaravelRemoteSync\Commands;

use Noo\LaravelRemoteSync\Sync\Direction;

class PushCommand extends SyncCommand
{
    protected Direction $direction = Direction::Push;

    protected $signature = 'remote-sync:push
        {remote? : The remote environment to push to}
        {--database : Push the database}
        {--files : Push storage files}
        {--no-backup : Skip the remote backup snapshot}
        {--delete : Delete remote files that do not exist locally}
        {--path=* : Sync only these storage-relative paths}
        {--json : Emit a machine-readable plan or result}
        {--expect= : Require this preview plan_id}
        {--dry-run : Show the plan without changing anything}
        {--f|force : Answer the final confirmation with yes}';

    protected $description = 'Push the local database and/or storage files to a remote environment';
}
