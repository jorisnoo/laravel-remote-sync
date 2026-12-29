<?php

use Illuminate\Support\Facades\DB;
use Noo\LaravelRemoteSync\Tests\Support\AppPair;

it('executes a pull and reviewed push with two isolated Artisan applications', function (string $driver) {
    withDatabaseApps($driver, function (AppPair $apps) {
        $root = $apps->root;
        foreach (['source' => 42, 'destination' => 7] as $site => $value) {
            foreach (['posts', 'sessions'] as $table) {
                DB::connection($site)->statement("CREATE TABLE {$table} (id integer PRIMARY KEY)");
                DB::connection($site)->table($table)->insert(['id' => $value]);
            }
        }
        file_put_contents($root.'/source/storage/app/photo.txt', 'sample');
        $command = $apps->json(...);
        $pull = $command('pull', '--database', '--files', '--force');
        expect($pull['status'])->toBe('completed')
            ->and(DB::connection('destination')->table('posts')->value('id'))->toBe(42)
            ->and(DB::connection('destination')->table('sessions')->count())->toBe(0)
            ->and(file_get_contents($root.'/destination/storage/app/photo.txt'))->toBe('sample')
            ->and(is_file($root.'/destination/storage/snapshots/'.$pull['backup']['name'].'.sql.gz'))->toBeTrue();

        $repeat = $command('pull', '--files', '--force');
        expect($repeat['status'])->toBe('unchanged');
        DB::connection('destination')->table('posts')->update(['id' => 99]);
        $preview = $command('push', '--database', '--dry-run');
        $push = $command('push', '--database', '--force', '--expect='.$preview['plan_id']);
        expect($push['status'])->toBe('completed')
            ->and(DB::connection('source')->table('posts')->value('id'))->toBe(99)
            ->and(DB::connection('source')->table('sessions')->value('id'))->toBe(42)
            ->and(is_dir($root.'/source/storage/.remote-sync/active'))->toBeFalse();
    });
})->with(['pgsql', 'mysql']);
