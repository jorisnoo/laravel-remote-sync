<?php

use Illuminate\Foundation\Application;
use Noo\LaravelRemoteSync\LaravelRemoteSyncServiceProvider;
use Spatie\DbSnapshots\DbSnapshotsServiceProvider;
use Symfony\Component\Console\Input\ArgvInput;

require dirname(__DIR__, 2).'/vendor/autoload.php';

$root = getcwd();
if (! in_array(basename($root), ['source', 'destination'], true) || ! is_file($root.'/fixture.json')) {
    exit(2);
}

$app = Application::configure(basePath: $root)
    ->withExceptions()
    ->withProviders([LaravelRemoteSyncServiceProvider::class, DbSnapshotsServiceProvider::class])
    ->create();
$app->booting(function () use ($root) {
    config()->set([
        'database.default' => 'fixture',
        'database.connections.fixture' => json_decode(file_get_contents($root.'/fixture.json'), true, flags: JSON_THROW_ON_ERROR),
        'cache.default' => 'array',
        'db-snapshots.disk' => 'fixture',
        'filesystems.disks.fixture' => ['driver' => 'local', 'root' => $root.'/storage/snapshots'],
        'remote-sync.remotes' => ['staging' => ['host' => 'fixture.test', 'path' => dirname($root).'/source', 'push' => true]],
        'remote-sync.paths' => ['app'],
        'remote-sync.exclude_tables' => ['sessions'],
    ]);
});
exit($app->handleCommand(new ArgvInput));
