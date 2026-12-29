<?php

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Noo\LaravelRemoteSync\Snapshots\Snapshots;
use Noo\LaravelRemoteSync\Sync\Run;

beforeEach(function () {
    $this->root = sys_get_temp_dir().'/sync-agent-'.bin2hex(random_bytes(8));
    mkdir($this->root.'/app', 0700, true);
    $this->app->useStoragePath($this->root);
    config()->set('filesystems.disks.snapshots.root', $this->root.'/snapshots');
    config()->set('remote-sync.remotes', ['staging' => ['host' => 'server.test', 'path' => '/srv/site', 'push' => true]]);
    config()->set('remote-sync.paths', ['app']);
    config()->set('remote-sync.filter_users', ['private@example.test']);
    $this->agent = function (string $action, array $args, int $expected = 0) {
        $status = Artisan::call('remote-sync:'.$action, ['--json' => true, '--verbose' => true] + $args);
        $output = Artisan::output();
        $this->assertSame($expected, $status, $output);
        expect(trim($output))->not->toContain("\n", "\033", 'private@example.test', 'do-not-echo');

        return json_decode($output, true, flags: JSON_THROW_ON_ERROR);
    };
});

afterEach(function () {
    File::deleteDirectory($this->root);
});

it('refuses ambiguous or destructive agent input before connecting', function ($action, $args) {
    Process::fake();
    $result = ($this->agent)($action, $args + ['remote' => 'staging'], 2);
    expect($result['error']['code'])->toBe('invalid_request');
    Process::assertNothingRan();
})->with([
    ['pull', ['--path' => ['app/public'], '--force' => true]],
    ['pull', ['--database' => true, '--path' => ['app'], '--force' => true]],
    ['pull', ['--database' => true, '--force' => true, '--dry-run' => true]],
    ['pull', ['--database' => true, '--force' => true, '--no-backup' => true]],
    ['pull', ['--database' => true, '--force' => true, '--full' => true]],
    ['pull', ['--files' => true, '--delete' => true, '--force' => true]],
    ['push', ['--database' => true, '--force' => true]],
    ['prune', ['--remote' => true, '--force' => true]],
]);

it('binds previews to migration state and rejects target-only migrations', function () {
    fakeSyncProcesses(['json' => ['migrations' => ['target_only']]]);
    mockImporter();
    mockSnapshots()->shouldNotReceive('createRemote');
    $result = ($this->agent)('push', ['remote' => 'staging', '--database' => true, '--dry-run' => true], 1);
    expect($result['error']['code'])->toBe('migration_mismatch');
});

it('reports partial maintenance failure and records a readable receipt without raw output', function () {
    fakeSyncProcesses(custom: ['artisan migrate --force' => Process::result(exitCode: 1, errorOutput: 'do-not-echo')]);
    mockImporter();
    mockSnapshots();
    $args = ['remote' => 'staging', '--database' => true, '--files' => true];
    $plan = ($this->agent)('push', $args + ['--dry-run' => true]);
    expect($plan['status'])->toBe('planned')
        ->and(is_dir($this->root.'/.remote-sync'))->toBeFalse();
    $result = ($this->agent)('push', $args + ['--force' => true, '--expect' => $plan['plan_id']], 1);
    expect($result['status'])->toBe('partial')
        ->and($result['error']['code'])->toBe('maintenance_failed')
        ->and($result['database'])->toBe('imported')
        ->and($result['files'])->toBe('not_started')
        ->and($result['backup']['verified'])->toBeTrue()
        ->and(($this->agent)('status', ['id' => $result['run_id']], 1))->toBe($result);
});

it('releases the locks when local maintenance throws after an import', function (string $command) {
    fakeSyncProcesses();
    mockImporter();
    mockSnapshots();
    Artisan::command($command.' {--force}', fn () => throw new RuntimeException('do-not-echo'));
    $result = ($this->agent)('pull', ['remote' => 'staging', '--database' => true, '--files' => true, '--force' => true], 1);
    expect($result['status'])->toBe('partial')
        ->and($result['error'])->toBe(['code' => 'maintenance_failed', 'step' => $command])
        ->and($result['database'])->toBe('imported')
        ->and($result['files'])->toBe('not_started')
        ->and($result)->not->toHaveKey('inspect_locks')
        ->and(is_dir($this->root.'/.remote-sync/active'))->toBeFalse();
    Process::assertRan(fn ($process) => str_contains(implode(' ', (array) $process->command), 'rmdir'));
})->with(['migrate', 'optimize:clear']);

it('keeps the locks when a migration is interrupted, even inside a database call', function () {
    fakeSyncProcesses();
    mockImporter();
    mockSnapshots();
    Artisan::command('migrate {--force}', function () {
        try {
            posix_kill(getmypid(), SIGTERM);
        } catch (Throwable $e) {
            throw new QueryException('testing', 'select 1', [], $e);
        }
    });
    $result = ($this->agent)('pull', ['remote' => 'staging', '--database' => true, '--force' => true], 128 + SIGTERM);
    expect($result['status'])->toBe('unknown')
        ->and($result['error'])->toBe(['code' => 'outcome_unknown', 'step' => 'migrate'])
        ->and($result['inspect_locks'])->toBe(['local', 'remote'])
        ->and(file_get_contents($this->root.'/.remote-sync/active/owner'))->toBe($result['run_id']);
})->skip(! function_exists('pcntl_signal') || ! function_exists('posix_kill'), 'Requires process signals.');

it('stops a push before the transfer if the remote directory cannot be created', function () {
    fakeSyncProcesses(custom: ['CREATED=1' => Process::result(exitCode: 1, errorOutput: 'do-not-echo')]);
    $args = ['remote' => 'staging', '--files' => true];
    $plan = ($this->agent)('push', $args + ['--dry-run' => true]);
    $result = ($this->agent)('push', $args + ['--force' => true, '--expect' => $plan['plan_id']], 1);
    expect($result['error'])->toBe(['code' => 'transfer_failed', 'step' => 'files:app'])
        ->and($result['next'])->toContain('Cannot create the destination directory')
        ->and(is_dir($this->root.'/.remote-sync/active'))->toBeFalse();
    Process::assertDidntRun(fn ($process) => in_array('--partial', (array) $process->command, true));
});

it('blocks a mismatched preview before backup', function () {
    fakeSyncProcesses();
    mockImporter();
    mockSnapshots()->shouldNotReceive('createLocal', 'createRemote');
    $args = ['remote' => 'staging', '--database' => true];
    $plan = ($this->agent)('pull', $args + ['--dry-run' => true]);
    config()->set('remote-sync.exclude_tables', ['users']);
    $result = ($this->agent)('pull', $args + ['--force' => true, '--expect' => $plan['plan_id']], 1);
    expect($result['error']['code'])->toBe('plan_changed')
        ->and(is_dir($this->root.'/.remote-sync/active'))->toBeFalse();
});

it('does not filter a local-only users table', function () {
    fakeSyncProcesses(['json' => ['tables' => ['posts']]]);
    mockImporter()->shouldNotReceive('filterUsers');
    mockSnapshots();
    $result = ($this->agent)('pull', ['remote' => 'staging', '--database' => true, '--force' => true]);
    expect($result['filter_users']['reason'])->toBe('table_not_imported');
});

it('holds one lock across sync and prune and never removes a competing lock', function () {
    $other = new Run('pull', true, $this->root, fn () => null);
    $other->lock(true);
    fakeSyncProcesses();
    $result = ($this->agent)('pull', ['remote' => 'staging', '--files' => true, '--force' => true], 1);
    expect($result['error']['code'])->toBe('destination_busy')
        ->and(file_get_contents($this->root.'/.remote-sync/active/owner'))->toBe($other->id);
    $other->finish();
});

it('checks the actual remote environment even when a staging alias allows push', function () {
    fakeSyncProcesses(['json' => ['environment' => 'production']]);
    $result = ($this->agent)('push', ['remote' => 'staging', '--files' => true, '--dry-run' => true], 1);
    expect($result['error']['code'])->toBe('production_refused');
});

it('prunes only the reviewed files', function () {
    mkdir(Snapshots::localDir(), 0700);
    touch(Snapshots::localPath('pre-push-new'));
    $args = ['--local' => true, '--keep' => '0'];
    $plan = ($this->agent)('prune', $args + ['--dry-run' => true]);
    $result = ($this->agent)('prune', $args + ['--force' => true, '--expect' => $plan['plan_id']]);
    expect($result['deleted']['local'])->toBe(1)
        ->and(Snapshots::listLocal())->toBe([]);
});

it('returns structured failed checks for doctor', function () {
    fakeSyncProcesses();
    $result = ($this->agent)('doctor', ['remote' => 'staging'], 1);
    expect($result['checks'])->not->toBeEmpty()
        ->and($result['error']['code'])->toBe('checks_failed');
});

it('refuses remote prefixes in agent mode before starting SSH', function () {
    Process::fake();
    $result = ($this->agent)('pull', ['remote' => 'stag', '--files' => true, '--dry-run' => true], 2);
    expect($result['error']['code'])->toBe('invalid_remote');
    Process::assertNothingRan();
});

it('stops if the release switches while acquiring the destination lock', function () {
    $n = 0;
    Process::fake(function ($process) use (&$n) {
        $command = is_array($process->command) ? implode(' ', $process->command) : $process->command;

        return str_contains($command, 'BASE=')
            ? Process::result(output: 'RELEASE=/srv/release-'.(++$n)."\n".syncProbeOutput())
            : Process::result();
    });
    mockSnapshots()->shouldNotReceive('createLocal', 'createRemote');
    $result = ($this->agent)('pull', ['remote' => 'staging', '--database' => true, '--force' => true], 1);
    expect($result['error']['code'])->toBe('plan_changed')
        ->and($result['database'])->toBe('not_started');
});

it('reports an unknown remote restore without removing its input', function () {
    fakeSyncProcesses();
    mockImporter();
    $snapshots = mockSnapshots();
    $snapshots->shouldReceive('loadRemote')->once()->andReturn(Process::result(exitCode: 255));
    $snapshots->shouldNotReceive('deleteRemote');
    $args = ['remote' => 'staging', '--database' => true];
    $preview = ($this->agent)('push', $args + ['--dry-run' => true]);
    $result = ($this->agent)('push', $args + ['--force' => true, '--expect' => $preview['plan_id']], 1);
    expect($result['status'])->toBe('unknown')
        ->and($result['inspect_locks'])->toBe(['local', 'remote'])
        ->and($result['snapshot'])->toBe($result['transfer_name'])
        ->and($result['backup']['verified'])->toBeTrue()
        ->and(file_get_contents($this->root.'/.remote-sync/active/owner'))->toBe($result['run_id']);
});

it('distinguishes failed cleanup from a failed import', function () {
    fakeSyncProcesses();
    mockImporter();
    mockSnapshots()->shouldReceive('deleteRemote')->once()->andReturn(Process::result(exitCode: 1));
    $result = ($this->agent)('pull', ['remote' => 'staging', '--database' => true, '--force' => true], 1);
    expect($result['error']['code'])->toBe('cleanup_failed')
        ->and($result['database'])->toBe('imported')
        ->and($result['cleanup_failed'])->toBe(['remote:'.$result['transfer_name']]);
});

it('refuses to print a damaged receipt as a valid result', function () {
    $id = str_repeat('a', 24);
    mkdir($this->root.'/.remote-sync', 0700);
    file_put_contents($this->root.'/.remote-sync/'.$id.'.json', 'do-not-echo');
    $result = ($this->agent)('status', ['id' => $id], 1);
    expect($result['error']['code'])->toBe('receipt_invalid');
});
