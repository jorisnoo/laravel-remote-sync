<?php

use Illuminate\Support\Facades\DB;
use Noo\LaravelRemoteSync\Tests\Support\AppPair;

it('ends a pull with a known result when a local migration throws', function (string $driver) {
    withDatabaseApps($driver, function (AppPair $apps) {
        $create = "Schema::create('posts', fn (Blueprint \$table) => \$table->id());";
        $apps->migration('source', '2026_01_01_000000_create_posts', $create);
        $apps->migrate('source');
        DB::connection('source')->table('posts')->insert(['id' => 42]);
        // The pulled data already has this table, so the pending local migration fails.
        $apps->migration('destination', '2026_01_01_000000_create_posts', $create);
        $apps->migration('destination', '2026_02_01_000000_create_posts_again', $create);
        file_put_contents($apps->root.'/source/storage/app/photo.txt', 'sample');

        $result = $apps->json('pull', '--database', '--files', '--force');
        expect($result['status'])->toBe('partial')
            ->and($result['error'])->toBe(['code' => 'maintenance_failed', 'step' => 'migrate'])
            ->and($result['database'])->toBe('imported')
            ->and($result['files'])->toBe('not_started')
            ->and($result['backup']['verified'])->toBeTrue()
            ->and($result)->not->toHaveKey('inspect_locks')
            ->and($apps->locks())->toBe([])
            ->and(DB::connection('destination')->table('posts')->value('id'))->toBe(42)
            ->and($apps->json('pull', '--files', '--force')['status'])->toBe('completed');
    });
})->with(['pgsql', 'mysql']);
