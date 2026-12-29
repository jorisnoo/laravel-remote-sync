<?php

use Illuminate\Support\Facades\DB;
use Noo\LaravelRemoteSync\Remotes\Connection;
use Noo\LaravelRemoteSync\Remotes\Remote;
use Noo\LaravelRemoteSync\Remotes\RemoteInfo;
use Noo\LaravelRemoteSync\Snapshots\Importer;
use Noo\LaravelRemoteSync\Snapshots\Inventory;
use Noo\LaravelRemoteSync\Snapshots\SnapshotDump;
use Noo\LaravelRemoteSync\Sync\Planner;
use Noo\LaravelRemoteSync\Sync\Rsync;
use Noo\LaravelRemoteSync\Sync\SyncFailure;
use Noo\LaravelRemoteSync\Tests\Support\PrivateDatabase;

function partitionPlanner(array $remote, array $local): Planner
{
    return new Planner(
        new RemoteInfo('php', false, '/srv/app', '/snapshots', Importer::localDriver(), $remote['tables'], true, true, details: $remote),
        new Rsync(new Connection(new Remote('staging', 'fixture.test', '/srv/app'))),
        new Importer, $local['partitions'],
    );
}

it('preserves excluded rows on push and empties them on pull', function (string $driver, bool $partitioned) {
    if (getenv('REMOTE_SYNC_TEST_'.strtoupper($driver)) !== '1') {
        $this->markTestSkipped('Requires the private database fixture.');
    }

    PrivateDatabase::withServer($driver, function () use ($partitioned) {
        config()->set('remote-sync.exclude_tables', ['sessions', 'app_logs']);
        foreach (['source' => 42, 'destination' => 7] as $name => $id) {
            config()->set("database.connections.$name.prefix", 'app_');
            DB::setDefaultConnection($name);
            if ($partitioned) {
                DB::statement('CREATE TABLE app_sessions (id integer) PARTITION BY RANGE (id)');
                DB::statement('CREATE TABLE current_sessions PARTITION OF app_sessions DEFAULT PARTITION BY RANGE (id)');
                DB::statement('CREATE TABLE leaf PARTITION OF current_sessions DEFAULT');
            } else {
                DB::statement('CREATE TABLE app_sessions (id integer PRIMARY KEY)');
            }
            DB::statement('CREATE TABLE app_app_logs (id integer PRIMARY KEY)');
            DB::statement('CREATE TABLE app_posts (id integer PRIMARY KEY)');
            DB::table('sessions')->insert(['id' => $id]);
            DB::table('app_logs')->insert(['id' => $id]);
            DB::table('posts')->insert(['id' => $id]);
        }

        DB::setDefaultConnection('source');
        $importer = app(Importer::class);
        $inventory = Inventory::capture($importer);
        $planner = partitionPlanner($inventory, $inventory);
        $push = $planner->push(database: true, files: false);
        $pull = $planner->pull(database: true, files: false);
        $excluded = $partitioned
            ? ['app_sessions', 'current_sessions', 'leaf', 'app_app_logs']
            : ['app_sessions', 'app_app_logs'];
        expect($push->tablesToPreserve)->toEqualCanonicalizing($excluded)
            ->and($pull->tablesToTruncate)->toEqualCanonicalizing($excluded)
            ->and($pull->tablesToSync)->toBe(['app_posts'])
            ->and($planner->pull(database: true, files: false, full: true)->excluded)->toBe([]);

        $dump = app(SnapshotDump::class);
        $dump->create('push', exclude: $push->excluded);
        $dump->create('pull', empty: $pull->excluded);
        DB::setDefaultConnection('destination');
        $result = $importer->import('push');
        $this->assertTrue($result->successful(), $result->errorOutput());
        expect(DB::table('posts')->value('id'))->toBe(42)
            ->and(DB::table('sessions')->pluck('id')->all())->toBe([7])
            ->and(DB::table('app_logs')->pluck('id')->all())->toBe([7]);

        $result = $importer->import('pull');
        $this->assertTrue($result->successful(), $result->errorOutput());
        expect(DB::table('sessions')->count())->toBe(0)
            ->and(DB::table('app_logs')->count())->toBe(0);
    });
})->with([
    'PostgreSQL table prefix' => ['pgsql', false],
    'MySQL table prefix' => ['mysql', false],
    'nested PostgreSQL partitions' => ['pgsql', true],
]);

it('refuses to replace a PostgreSQL table with a partition in another schema', function () {
    if (getenv('REMOTE_SYNC_TEST_PGSQL') !== '1') {
        $this->markTestSkipped('Requires the private PostgreSQL fixture.');
    }

    PrivateDatabase::withServer('pgsql', function () {
        DB::setDefaultConnection('source');
        DB::statement('CREATE TABLE posts (id integer PRIMARY KEY)');
        $source = Inventory::capture(new Importer);
        DB::setDefaultConnection('destination');
        DB::statement('CREATE SCHEMA archive');
        DB::statement('CREATE TABLE posts (id integer) PARTITION BY RANGE (id)');
        DB::statement('CREATE TABLE archive.posts_old PARTITION OF posts DEFAULT');
        DB::statement('INSERT INTO posts VALUES (7)');
        $destination = Inventory::capture(new Importer);

        expect(fn () => Inventory::assertCompatible($source, $destination, true))->toThrow(SyncFailure::class, 'spans schemas')
            ->and(fn () => Inventory::assertCompatible($destination, $source, false))->toThrow(SyncFailure::class, 'spans schemas')
            ->and(DB::scalar('SELECT id FROM archive.posts_old'))->toBe(7);

        unset($source['partitions']);
        expect(fn () => Inventory::assertCompatible($destination, $source, false))->toThrow(SyncFailure::class, 'Update remote-sync');
    });
});

it('refuses a standard pull and a push that would drop a destination-only partition', function () {
    if (getenv('REMOTE_SYNC_TEST_PGSQL') !== '1') {
        $this->markTestSkipped('Requires the private PostgreSQL fixture.');
    }

    PrivateDatabase::withServer('pgsql', function () {
        DB::setDefaultConnection('source');
        DB::statement('CREATE TABLE posts (id integer PRIMARY KEY)');
        $importer = app(Importer::class);
        $source = Inventory::capture($importer);
        DB::setDefaultConnection('destination');
        DB::statement('CREATE TABLE posts (id integer) PARTITION BY RANGE (id)');
        DB::statement('CREATE TABLE posts_old PARTITION OF posts DEFAULT');
        DB::statement('INSERT INTO posts VALUES (7)');
        $destination = Inventory::capture($importer);
        $pull = partitionPlanner($source, $destination);
        expect(fn () => $pull->pull(true, false))->toThrow(SyncFailure::class, 'posts_old')
            ->and($pull->pull(true, false, full: true)->tablesToSync)->toBe(['posts']);

        DB::setDefaultConnection('source');
        expect(fn () => partitionPlanner($destination, $source)->push(true, false))->toThrow(SyncFailure::class, 'posts_old');
    });
});
