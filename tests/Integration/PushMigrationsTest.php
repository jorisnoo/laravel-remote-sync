<?php

use Illuminate\Support\Facades\DB;
use Noo\LaravelRemoteSync\Tests\Support\AppPair;

it('refuses a push that would lose a pending change to an excluded table', function (string $driver) {
    withDatabaseApps($driver, function (AppPair $apps) {
        $createPosts = "Schema::create('posts', fn (Blueprint \$table) => \$table->id());";
        $createSessions = "Schema::create('sessions', fn (Blueprint \$table) => \$table->id());";
        $alterSessions = "Schema::table('sessions', fn (Blueprint \$table) => \$table->string('note')->nullable());";

        // An empty remote database first, then a remote that only misses a later change.
        foreach ([[$createPosts, $createSessions], [$alterSessions]] as $round => $bodies) {
            foreach ($bodies as $index => $body) {
                foreach (['source', 'destination'] as $site) {
                    $apps->migration($site, "2026_0{$round}_0{$index}_000000_change_{$round}_{$index}", $body);
                }
            }
            $apps->migrate('destination');
            $before = DB::connection('source')->getSchemaBuilder()->getTableListing(schemaQualified: false);

            foreach ([['--dry-run'], ['--force', '--expect='.str_repeat('a', 64)]] as $mode) {
                $refused = $apps->json('push', '--database', ...$mode);
                expect($refused['status'])->toBe('failed')
                    ->and($refused['error']['code'])->toBe('migration_mismatch')
                    ->and($refused['next'])->toContain('php artisan migrate --force')
                    ->and($apps->locks())->toBe([])
                    ->and(DB::connection('source')->getSchemaBuilder()->getTableListing(schemaQualified: false))->toBe($before);
            }

            // The advice in the message is enough to continue.
            $apps->migrate('source');
            $preview = $apps->json('push', '--database', '--dry-run');
            expect($apps->json('push', '--database', '--force', '--expect='.$preview['plan_id'])['status'])->toBe('completed');
        }

        expect(DB::connection('source')->getSchemaBuilder()->hasColumn('sessions', 'note'))->toBeTrue()
            ->and($apps->locks())->toBe([]);
    });
})->with(['pgsql', 'mysql']);
