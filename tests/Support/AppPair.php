<?php

namespace Noo\LaravelRemoteSync\Tests\Support;

use Closure;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;

/** Two disposable Artisan applications. The remote one is reached through a local stand-in for SSH. */
final class AppPair
{
    /** @param array<string, array<string, mixed>> $connections Keyed by "source" (remote) and "destination" (local). */
    public function __construct(public readonly string $root, array $connections)
    {
        foreach (['source', 'destination'] as $site) {
            $dir = $root.'/'.$site;
            foreach (['bootstrap/cache', 'storage/app', 'storage/framework/views', 'database/migrations'] as $path) {
                mkdir($dir.'/'.$path, 0700, true);
            }
            symlink(__DIR__.'/artisan.php', $dir.'/artisan');
            symlink(dirname(__DIR__, 2).'/vendor', $dir.'/vendor');
            file_put_contents($dir.'/fixture.json', json_encode($connections[$site], JSON_THROW_ON_ERROR));
            file_put_contents($dir.'/composer.json', '{"autoload":{"psr-4":{"App\\\\":"app/"}}}');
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
    }

    /** File syncs and prunes never dump a database, so they need no private server. */
    public static function withoutServer(Closure $test): void
    {
        $root = '/tmp/remote-sync-'.bin2hex(random_bytes(8));
        mkdir($root, 0700);
        try {
            $connections = [];
            foreach (['source', 'destination'] as $site) {
                touch($root.'/'.$site.'.sqlite');
                $connections[$site] = ['driver' => 'sqlite', 'database' => $root.'/'.$site.'.sqlite', 'prefix' => ''];
            }
            $test(new self($root, $connections));
        } finally {
            File::deleteDirectory($root);
        }
    }

    /** Use the databases of the running private server. */
    public static function withDatabases(): self
    {
        return new self(dirname(config('filesystems.disks.fixture.root')), [
            'source' => config('database.connections.source'),
            'destination' => config('database.connections.destination'),
        ]);
    }

    public function process(string $site, string ...$command): Process
    {
        return (new Process([PHP_BINARY, 'artisan', ...$command], $this->root.'/'.$site,
            ['PATH' => $this->root.':'.getenv('PATH'), 'APP_ENV' => 'staging']))->setTimeout(60);
    }

    /** Run an agent command on the local side and return its JSON result, also after a failure. */
    public function json(string $action, string ...$args): array
    {
        $process = $this->process('destination', 'remote-sync:'.$action, 'staging', '--json', ...$args);
        $process->run();

        return json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * Run a command in a real pseudo-terminal and react once to its question.
     *
     * @param  Closure(Process, InputStream): void  $react
     */
    public function terminal(array $command, string $question, Closure $react): Process
    {
        $input = new InputStream;
        $process = $this->process('destination', ...$command)->setPty(true)->setInput($input);
        $process->start();
        $deadline = microtime(true) + 30;
        while (! str_contains($process->getOutput(), $question)) {
            if (! $process->isRunning() || microtime(true) > $deadline) {
                $process->stop(0);
                throw new RuntimeException('The question was not asked: '.$process->getOutput());
            }
            usleep(20_000);
        }
        $react($process, $input);
        $input->close();
        $process->wait();

        return $process;
    }

    /** @return list<string> The sides that still hold a lock. */
    public function locks(): array
    {
        return array_values(array_filter(['source', 'destination'],
            fn (string $site) => is_dir($this->root.'/'.$site.'/storage/.remote-sync/active')));
    }

    /** The newest local receipt. */
    public function receipt(): array
    {
        $files = glob($this->root.'/destination/storage/.remote-sync/*.json');
        usort($files, fn (string $a, string $b) => filemtime($b) <=> filemtime($a));

        return json_decode(file_get_contents($files[0]), true, flags: JSON_THROW_ON_ERROR);
    }

    public function migrate(string $site): void
    {
        $this->process($site, 'migrate', '--force', '--no-interaction')->mustRun();
    }

    public function migration(string $site, string $name, string $body): void
    {
        file_put_contents($this->root.'/'.$site.'/database/migrations/'.$name.'.php', <<<PHP
            <?php

            use Illuminate\Database\Migrations\Migration;
            use Illuminate\Database\Schema\Blueprint;
            use Illuminate\Support\Facades\Schema;

            return new class extends Migration
            {
                public function up(): void
                {
                    {$body}
                }
            };
            PHP);
    }
}
