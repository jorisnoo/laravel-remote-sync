<?php

use Illuminate\Support\Facades\DB;
use Noo\LaravelRemoteSync\Tests\Support\AppPair;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;

beforeEach(function () {
    if (! Process::isPtySupported()) {
        $this->markTestSkipped('Requires a pseudo-terminal.');
    }
});

it('leaves nothing behind when a question is cancelled in a terminal', function (array $command, string $question, Closure $cancel, int $exit) {
    AppPair::withoutServer(function (AppPair $apps) use ($command, $question, $cancel, $exit) {
        foreach (['source', 'destination'] as $site) {
            file_put_contents($apps->root.'/'.$site.'/storage/app/'.$site.'.txt', 'sample');
            mkdir($apps->root.'/'.$site.'/storage/snapshots', 0700);
            touch($apps->root.'/'.$site.'/storage/snapshots/pre-push-old.sql.gz');
        }
        $process = $apps->terminal($command, $question, $cancel);

        expect($apps->locks())->toBe([])
            ->and($process->getExitCode())->toBe($exit)
            ->and($apps->receipt()['status'])->toBe('cancelled')
            ->and($apps->receipt())->not->toHaveKey('error')
            ->and(is_file($apps->root.'/destination/storage/app/source.txt'))->toBeFalse()
            ->and(is_file($apps->root.'/source/storage/app/destination.txt'))->toBeFalse()
            ->and(is_file($apps->root.'/source/storage/snapshots/pre-push-old.sql.gz'))->toBeTrue()
            ->and(is_file($apps->root.'/destination/storage/snapshots/pre-push-old.sql.gz'))->toBeTrue()
            ->and($apps->json('pull', '--files', '--force')['status'])->toBe('completed');
    });
})->with([
    'pull' => [['remote-sync:pull', 'staging', '--files'], 'Replace your local files'],
    'push' => [['remote-sync:push', 'staging', '--files'], 'Push your local files'],
    'prune' => [['remote-sync:prune', '--keep=0'], 'Delete 2 snapshots?'],
])->with([
    'Ctrl+C' => [fn (Process $process, InputStream $input) => $input->write("\x03"), 1],
    'a hangup' => [function (Process $process, InputStream $input) {
        $process->signal(SIGHUP);
        $input->write('x');
    }, 128 + SIGHUP],
]);

it('releases both locks when a database pull is cancelled at the question', function (string $driver) {
    withDatabaseApps($driver, function (AppPair $apps) {
        foreach (['source' => 42, 'destination' => 7] as $site => $value) {
            DB::connection($site)->statement('CREATE TABLE posts (id integer PRIMARY KEY)');
            DB::connection($site)->table('posts')->insert(['id' => $value]);
        }
        $process = $apps->terminal(['remote-sync:pull', 'staging', '--database'], 'Replace your local database',
            fn (Process $process, InputStream $input) => $input->write("\x03"));

        expect($process->getExitCode())->toBe(1)
            ->and($apps->locks())->toBe([])
            ->and($apps->receipt()['status'])->toBe('cancelled')
            ->and(DB::connection('destination')->table('posts')->value('id'))->toBe(7)
            ->and($apps->json('pull', '--database', '--force')['status'])->toBe('completed');
    });
})->with(['pgsql', 'mysql']);
