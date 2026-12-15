<?php

use Illuminate\Support\Facades\DB;
use Noo\LaravelRemoteSync\Tests\Support\PrivateDatabase;
use Symfony\Component\Process\Process;

it('executes a pull and reviewed push with two isolated Artisan applications', function (string $driver) {
    if (getenv('REMOTE_SYNC_TEST_'.strtoupper($driver)) !== '1') {
        $this->markTestSkipped('Enable the private '.$driver.' integration tests.');
    }
    PrivateDatabase::withServer($driver, function () {
        $root = dirname(config('filesystems.disks.fixture.root'));
        foreach (['source' => 42, 'destination' => 7] as $site => $value) {
            $dir = $root.'/'.$site;
            foreach (['bootstrap/cache', 'storage/app', 'storage/framework/views', 'database/migrations'] as $path) {
                mkdir($dir.'/'.$path, 0700, true);
            }
            symlink(dirname(__DIR__).'/Support/artisan.php', $dir.'/artisan');
            symlink(dirname(__DIR__, 2).'/vendor', $dir.'/vendor');
            file_put_contents($dir.'/fixture.json', json_encode(config('database.connections.'.$site), JSON_THROW_ON_ERROR));
            file_put_contents($dir.'/composer.json', '{"autoload":{"psr-4":{"App\\\\":"app/"}}}');
            foreach (['posts', 'sessions'] as $table) {
                DB::connection($site)->statement("CREATE TABLE {$table} (id integer PRIMARY KEY)");
                DB::connection($site)->table($table)->insert(['id' => $value]);
            }
        }

        // Run remote commands and rsync locally without an SSH daemon.
        file_put_contents($root.'/ssh', <<<'SH'
            #!/bin/sh
            while [ "$#" -gt 0 ] && [ "$1" != fixture.test ]; do shift; done
            [ "$1" = fixture.test ] || exit 1
            shift
            exec /bin/sh -c "$*"
            SH);
        chmod($root.'/ssh', 0700);
        file_put_contents($root.'/source/storage/app/photo.txt', 'sample');
        $command = function (string $action, string ...$args) use ($root) {
            $process = new Process([PHP_BINARY, 'artisan', 'remote-sync:'.$action, 'staging', '--json', ...$args],
                $root.'/destination', ['PATH' => $root.':'.getenv('PATH'), 'APP_ENV' => 'staging']);
            $process->mustRun();

            return json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        };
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
