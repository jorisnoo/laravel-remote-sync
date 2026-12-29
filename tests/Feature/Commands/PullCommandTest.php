<?php

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Process;

function pullTestConfig(): void
{
    config()->set('remote-sync.remotes', [
        'staging' => [
            'host' => 'forge@staging.acme.test',
            'path' => '/home/forge/acme',
        ],
    ]);
    config()->set('remote-sync.paths', ['app']);
    config()->set('remote-sync.exclude_tables', ['cache', 'jobs']);
    config()->set('remote-sync.filter_users', false);
    config()->set('cache.default', 'array');
}

beforeEach(function () {
    pullTestConfig();
});

describe('remote-sync:pull', function () {
    describe('guards', function () {
        it('refuses to run in production', function () {
            $this->app['env'] = 'production';

            $this->artisan('remote-sync:pull', ['--database' => true, '--force' => true])
                ->expectsOutputToContain('Refusing to run in production')
                ->assertFailed();

            $this->app['env'] = 'testing';
        });

        it('rejects placeholder configuration with the env var to set', function () {
            config()->set('remote-sync.remotes', [
                'production' => ['host' => 'forge@your-server', 'path' => '/home/forge/acme'],
            ]);

            $this->artisan('remote-sync:pull', ['--database' => true, '--force' => true])
                ->expectsOutputToContain('REMOTE_SYNC_PRODUCTION_HOST')
                ->assertFailed();
        });

        it('never enrolls an unknown host key', function (bool $nonInteractive) {
            fakeSyncProcesses(custom: [
                'BatchMode=yes' => Process::result(exitCode: 255, errorOutput: 'Host key verification failed.'),
            ]);

            $this->artisan('remote-sync:pull', ['--database' => true, '--force' => true, '--no-interaction' => $nonInteractive, 'remote' => 'staging'])
                ->expectsOutputToContain('Verify its fingerprint')
                ->assertFailed();

            Process::assertRanTimes(fn () => true, 1);
        })->with([true, false]);

        it('reports a host check exception before starting the probe', function () {
            Process::fake(fn () => throw new RuntimeException('SSH connection timed out'));

            $this->artisan('remote-sync:pull', ['--files' => true, '--force' => true])
                ->expectsOutputToContain('SSH connection timed out')
                ->assertFailed();
        });

        it('reports a probe exception and the doctor hint', function () {
            Process::fake(fn ($process) => str_contains(last($process->command), 'BASE=')
                ? throw new Exception('Remote probe failed')
                : Process::result());

            $this->artisan('remote-sync:pull', ['--files' => true, '--force' => true])
                ->expectsOutputToContain('Remote probe failed')
                ->expectsOutputToContain('remote-sync:doctor')
                ->assertFailed();
        });

        it('refuses when the host key has changed', function () {
            fakeSyncProcesses(custom: [
                'BatchMode=yes' => Process::result(exitCode: 255, errorOutput: 'REMOTE HOST IDENTIFICATION HAS CHANGED'),
            ]);

            $this->artisan('remote-sync:pull', ['--database' => true, '--force' => true])
                ->expectsOutputToContain('man-in-the-middle')
                ->assertFailed();
        });

        it('aborts on a database driver mismatch before touching anything', function () {
            fakeSyncProcesses(probeOverrides: ['json' => ['driver' => 'mysql']]);
            $snapshots = mockSnapshots();
            $snapshots->shouldNotReceive('createRemote');
            mockImporter();

            $this->artisan('remote-sync:pull', ['--database' => true, '--force' => true])
                ->expectsOutputToContain('Database driver mismatch')
                ->assertFailed();
        });

        it('requires spatie/laravel-db-snapshots on the remote', function () {
            fakeSyncProcesses(probeOverrides: ['snapshots' => '0']);
            mockSnapshots();
            mockImporter();

            $this->artisan('remote-sync:pull', ['--database' => true, '--force' => true])
                ->expectsOutputToContain('spatie/laravel-db-snapshots is not installed')
                ->expectsOutputToContain('remote-sync:doctor')
                ->assertFailed();
        });

        it('fails closed before backups when the database probe is incomplete', function ($json, $error) {
            fakeSyncProcesses(probeOverrides: ['json' => $json]);
            mockSnapshots()->shouldNotReceive('createLocal', 'createRemote');

            $this->artisan('remote-sync:pull', ['--database' => true, '--force' => true])
                ->expectsOutputToContain($error)
                ->assertFailed();
        })->with([
            [['driver' => null], 'Could not detect'],
            [['protocol' => null], 'compatible version'],
            [['driver' => 'pgsql', 'protocol' => 1], 'compatible version'],
            [['snapshots_version' => '2.6.0'], '>= 2.7.0'],
            [['snapshot_dir' => null], 'safe absolute directory'],
        ]);

        it('rejects invalid --path values', function () {
            fakeSyncProcesses();
            mockSnapshots();
            mockImporter();

            $this->artisan('remote-sync:pull', [
                '--files' => true,
                '--force' => true,
                '--path' => ['app;rm -rf /'],
            ])
                ->expectsOutputToContain('Invalid path')
                ->assertFailed();
        });

        it('requires --force when running non-interactively', function () {
            fakeSyncProcesses();
            mockSnapshots();
            $importer = mockImporter();
            $importer->shouldNotReceive('import');

            $this->artisan('remote-sync:pull', ['--database' => true, '--no-interaction' => true])
                ->expectsOutputToContain('Confirmation required: re-run with --force.')
                ->assertFailed();
        });
    });

    describe('dry run', function () {
        it('prints the plan and changes nothing', function () {
            fakeSyncProcesses();
            $snapshots = mockSnapshots();
            $snapshots->shouldNotReceive('createRemote');
            $importer = mockImporter();
            $importer->shouldNotReceive('import');

            $this->artisan('remote-sync:pull', [
                '--database' => true,
                '--files' => true,
                '--dry-run' => true,
                '--force' => true,
            ])
                ->expectsOutputToContain('Pull from staging')
                ->expectsOutputToContain('Dry run - nothing was changed.')
                ->assertSuccessful();
        });

        it('previews requested deletions before applying', function () {
            fakeSyncProcesses();
            mockSnapshots();
            mockImporter();

            $this->artisan('remote-sync:pull', ['--files' => true, '--dry-run' => true, '--delete' => true])
                ->expectsOutputToContain('Delete locally: 1 files')
                ->assertSuccessful();
        });
    });

    describe('execution', function () {
        it('stops on a thrown transfer error and cleans up the remote snapshot', function () {
            fakeSyncProcesses();
            $snapshots = mockSnapshots();
            $snapshots->shouldReceive('download')->once()->andThrow(new Exception('Snapshot download timed out'));
            $snapshots->shouldReceive('deleteRemote')->once()->andReturn(Process::result());
            mockImporter()->shouldNotReceive('import');

            $this->artisan('remote-sync:pull', ['--database' => true, '--force' => true])
                ->expectsOutputToContain('Snapshot download timed out')
                ->expectsOutputToContain('remote-sync:load pre-pull-')
                ->assertFailed();
        });

        it('shows why a local migration threw together with the recovery guidance', function () {
            fakeSyncProcesses();
            mockSnapshots();
            mockImporter();
            Artisan::command('migrate {--force}', fn () => throw new RuntimeException('Table posts already exists'));

            $this->artisan('remote-sync:pull', ['--database' => true, '--force' => true])
                ->expectsOutputToContain('Migrations failed. Check the imported database before syncing files. Table posts already exists')
                ->expectsOutputToContain('remote-sync:load pre-pull-')
                ->assertFailed();
            expect(is_dir(storage_path('.remote-sync/active')))->toBeFalse();
        });

        it('returns failure with recovery guidance if local migrations fail', function () {
            fakeSyncProcesses();
            mockSnapshots();
            mockImporter();
            $migrate = new class extends Command
            {
                protected $signature = 'migrate {--force}';

                public function handle(): int
                {
                    return self::FAILURE;
                }
            };
            Artisan::registerCommand($migrate);

            $this->artisan('remote-sync:pull', ['--database' => true, '--force' => true])
                ->expectsOutputToContain('Migrations failed')
                ->expectsOutputToContain('remote-sync:load pre-pull-')
                ->assertFailed();
        });

        it('pulls database and files end to end', function () {
            fakeSyncProcesses();
            $snapshots = mockSnapshots();
            $importer = mockImporter();

            $snapshots->shouldReceive('createLocal')->once()->withArgs(fn ($name) => str_starts_with($name, 'pre-pull-'))->andReturn(0);
            $snapshots->shouldReceive('createRemote')->once()->withArgs(
                fn ($name, $empty) => str_starts_with($name, 'remote-sync-') && $empty === ['cache', 'jobs']
            )->andReturn(Process::result());
            $snapshots->shouldReceive('download')->once()->andReturn(Process::result());
            $importer->shouldReceive('import')->once()->withArgs(
                fn ($name, $dropTables) => str_starts_with($name, 'remote-sync-') && $dropTables === false
            )->andReturn(Process::result());
            $snapshots->shouldReceive('deleteRemote')->once()->andReturn(Process::result());

            $this->artisan('remote-sync:pull', ['--database' => true, '--files' => true, '--force' => true])
                ->expectsOutputToContain('Pulled database and files from [staging].')
                ->assertSuccessful();

            // The real file transfer ran, without --delete (--force must not imply it).
            Process::assertRan(function ($process) {
                $command = is_array($process->command) ? implode(' ', $process->command) : $process->command;

                return str_contains($command, 'rsync')
                    && str_contains($command, '/home/forge/acme/storage/app/')
                    && ! str_contains($command, '--dry-run')
                    && ! str_contains($command, '--delete');
            });
        });

        it('mirrors deletions only with an explicit --delete', function () {
            fakeSyncProcesses();
            mockSnapshots();
            mockImporter();

            $this->artisan('remote-sync:pull', ['--files' => true, '--delete' => true, '--force' => true])
                ->assertSuccessful();

            Process::assertRan(function ($process) {
                $command = is_array($process->command) ? implode(' ', $process->command) : $process->command;

                return str_contains($command, 'rsync')
                    && ! str_contains($command, '--dry-run')
                    && str_contains($command, '--delete');
            });
        });

        it('skips the backup with --no-backup', function () {
            fakeSyncProcesses();
            $snapshots = mockSnapshots();
            $snapshots->shouldNotReceive('createLocal');
            mockImporter();

            $this->artisan('remote-sync:pull', ['--database' => true, '--no-backup' => true, '--force' => true])
                ->assertSuccessful();
        });

        it('imports with dropped tables in full mode', function () {
            fakeSyncProcesses();
            $snapshots = mockSnapshots();
            $snapshots->shouldReceive('createRemote')->once()->withArgs(fn ($name, $excludes) => $excludes === [])->andReturn(Process::result());
            $importer = mockImporter();
            $importer->shouldReceive('import')->once()->withArgs(fn ($name, $dropTables) => $dropTables === true)->andReturn(Process::result());

            $this->artisan('remote-sync:pull', ['--database' => true, '--full' => true, '--force' => true])
                ->expectsOutputToContain('All local tables will be DROPPED')
                ->assertSuccessful();
        });

        it('keeps the snapshot and prints restore guidance when the import fails', function () {
            fakeSyncProcesses();
            $snapshots = mockSnapshots();
            $importer = mockImporter();
            $importer->shouldReceive('import')->once()->andReturn(
                Process::result(exitCode: 1, errorOutput: 'ERROR 1064 at line 2041')
            );
            // The temporary remote snapshot is still cleaned up.
            $snapshots->shouldReceive('deleteRemote')->once()->andReturn(Process::result());

            $this->artisan('remote-sync:pull', ['--database' => true, '--force' => true])
                ->expectsOutputToContain('Import failed: ERROR 1064')
                ->expectsOutputToContain('php artisan remote-sync:load pre-pull-')
                ->expectsOutputToContain('kept for inspection')
                ->assertFailed();
        });

        it('aborts before importing when the snapshot is corrupt', function () {
            fakeSyncProcesses(custom: [
                'gzip -t' => Process::result(exitCode: 1, errorOutput: 'unexpected end of file'),
            ]);
            mockSnapshots();
            $importer = mockImporter();
            $importer->shouldNotReceive('import');

            $this->artisan('remote-sync:pull', ['--database' => true, '--force' => true])
                ->expectsOutputToContain('integrity check')
                ->assertFailed();
        });

        it('warns instead of deleting when filter_users matches nobody', function () {
            fakeSyncProcesses();
            mockSnapshots();
            $importer = mockImporter();
            config()->set('remote-sync.filter_users', ['nobody@example.test']);
            $importer->shouldReceive('filterUsers')->once()->andReturn(['kept' => 0, 'deleted' => 0, 'skipped' => true]);

            $this->artisan('remote-sync:pull', ['--database' => true, '--force' => true])
                ->expectsOutputToContain('filter_users matched no users')
                ->assertSuccessful();
        });
    });

    describe('interactive flow', function () {
        it('asks for scope and one confirmation, defaulting to both', function () {
            fakeSyncProcesses();
            mockSnapshots();
            mockImporter();

            $this->artisan('remote-sync:pull')
                ->expectsChoice('What would you like to pull?', ['database', 'files'], [
                    'database' => 'Database',
                    'files' => 'Files',
                ])
                ->expectsConfirmation('Replace your local database and files with data from [staging]?', 'yes')
                ->expectsOutputToContain('Pulled database and files from [staging].')
                ->assertSuccessful();
        });

        it('changes nothing and releases the lock after a no', function () {
            fakeSyncProcesses();
            mockSnapshots()->shouldNotReceive('createLocal', 'createRemote');
            mockImporter()->shouldNotReceive('import');

            $this->artisan('remote-sync:pull', ['--database' => true])
                ->expectsConfirmation('Replace your local database with data from [staging]?', 'no')
                ->assertSuccessful();
            expect(is_dir(storage_path('.remote-sync/active')))->toBeFalse();
        });

        it('selects the remote when several are configured', function () {
            config()->set('remote-sync.remotes', [
                'production' => ['host' => 'forge@prod.acme.test', 'path' => '/home/forge/acme'],
                'staging' => ['host' => 'forge@staging.acme.test', 'path' => '/home/forge/acme'],
            ]);
            fakeSyncProcesses();
            mockSnapshots();
            mockImporter();

            $this->artisan('remote-sync:pull', ['--database' => true])
                ->expectsChoice('Select remote environment', 'staging', ['production', 'staging'])
                ->expectsConfirmation('Replace your local database with data from [staging]?', 'yes')
                ->assertSuccessful();
        });
    });
});
