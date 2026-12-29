<?php

use Noo\LaravelRemoteSync\Snapshots\Inventory;
use Noo\LaravelRemoteSync\Sync\SyncFailure;

function inventoryFixture(array $overrides = []): array
{
    return $overrides + ['database_id' => 'fixture', 'schema' => null, 'tables' => ['posts'], 'views' => [], 'sequences' => [],
        'migration_table' => 'migrations', 'migrations' => ['first', 'second'], 'migration_files' => ['first', 'second']];
}

it('refuses pending remote migrations only if a push leaves tables out', function (array $local, array $remote, bool $push, bool $refused) {
    $check = fn () => Inventory::assertCompatible(inventoryFixture($local), inventoryFixture($remote), $push, ['sessions']);

    $refused
        ? expect($check)->toThrow(SyncFailure::class, 'php artisan migrate --force')
        : expect($check())->toBeNull();
})->with([
    'excluded table exists locally' => [['tables' => ['posts', 'sessions']], ['migrations' => ['first']], true, true],
    'excluded table exists on the remote' => [[], ['migrations' => ['first'], 'tables' => ['sessions']], true, true],
    'new empty remote' => [['tables' => ['posts', 'sessions']], ['migrations' => [], 'tables' => []], true, true],
    'no excluded table on either end' => [[], ['migrations' => ['first']], true, false],
    'nothing pending' => [['tables' => ['posts', 'sessions']], [], true, false],
    'only the remote has newer code' => [['tables' => ['sessions']], ['migration_files' => ['first', 'second', 'third']], true, false],
    'pull' => [['tables' => ['posts', 'sessions']], ['migrations' => ['first']], false, false],
]);
