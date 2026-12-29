<?php

use Noo\LaravelRemoteSync\Tests\Support\AppPair;

it('pushes a nested directory whose parents do not exist on the remote yet', function () {
    AppPair::withoutServer(function (AppPair $apps) {
        mkdir($apps->root.'/destination/storage/app/media/2026', 0700, true);
        mkdir($apps->root.'/destination/storage/app/empty/nested', 0700, true);
        file_put_contents($apps->root.'/destination/storage/app/media/2026/a.txt', 'sample');
        $push = function (string $path) use ($apps) {
            $args = ['--files', '--path='.$path];
            $preview = $apps->json('push', ...$args, ...['--dry-run']);
            $result = $apps->json('push', ...$args, ...['--force', '--expect='.$preview['plan_id']]);

            return [$preview['plan']['transfers'], $result['status'], $result['files']];
        };

        expect($push('app/media/2026'))->toBe([1, 'completed', 'synced'])
            ->and(file_get_contents($apps->root.'/source/storage/app/media/2026/a.txt'))->toBe('sample')
            ->and($push('app/media/2026'))->toBe([0, 'unchanged', 'unchanged'])
            ->and($push('app/empty/nested'))->toBe([0, 'completed', 'synced'])
            ->and(is_dir($apps->root.'/source/storage/app/empty/nested'))->toBeTrue()
            ->and($apps->locks())->toBe([]);
    });
});
