<?php

namespace Noo\LaravelRemoteSync\Sync;

use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Support\Facades\Process;
use Noo\LaravelRemoteSync\Remotes\Connection;
use RuntimeException;
use Symfony\Component\Process\Process as SymfonyProcess;

class Rsync
{
    private ?bool $supportsProgress2 = null;

    public function __construct(
        protected Connection $connection,
        protected bool $interactive = false,
        protected bool $verbose = false,
    ) {}

    public static function version(?Connection $connection = null): string
    {
        $result = $connection === null
            ? Process::timeout(10)->run(['rsync', '--version'])
            : $connection->run('rsync --version', 10);
        $banner = trim(explode("\n", trim($result->output()), 2)[0]);

        if (! $result->successful() || $banner === '') {
            throw new RuntimeException(trim($result->errorOutput()) ?: 'Could not determine the rsync version.');
        }

        return $banner;
    }

    private function supportsProgress2(): bool
    {
        return $this->supportsProgress2 ??= preg_match('/^rsync\s+version\s+(\d+\.\d+(?:\.\d+)?)/i', self::version(), $version) === 1
            && version_compare($version[1], '3.1', '>=');
    }

    /**
     * @param  list<string>  $excludes  Extra exclude patterns for this transfer (on top of dotfiles and config).
     */
    public function transfer(
        Direction $direction,
        string $remotePath,
        string $localPath,
        array $excludes = [],
        bool $delete = false,
        bool $itemize = false,
    ): ProcessResult {
        $options = $itemize ? ['-az', '--partial', '--itemize-changes'] : ['-avz', '--partial'];

        if ($this->interactive && $this->supportsProgress2()) {
            $options[] = '--info=progress2';
        }

        $process = Process::timeout($this->connection->transferTimeout());

        if ($this->interactive && SymfonyProcess::isTtySupported()) {
            $process = $process->tty();
        }

        return $process->run($this->command($direction, $remotePath, $localPath, $options, $excludes, $delete));
    }

    /**
     * @param  list<string>  $excludes
     *
     * @throws RuntimeException when the dry-run itself fails
     */
    public function dryRun(
        Direction $direction,
        string $remotePath,
        string $localPath,
        array $excludes = [],
        bool $delete = false
    ): FileChanges {
        $options = ['-avz', '--dry-run', '--itemize-changes'];

        if ($this->verbose) {
            $options[] = '--stats';
        }

        $command = $this->command($direction, $remotePath, $localPath, $options, $excludes, $delete);

        if ($this->verbose) {
            fwrite(STDERR, '  $ '.implode(' ', $command).PHP_EOL);
        }

        $result = Process::timeout($this->connection->transferTimeout())->run(
            $command,
            $this->verbose ? fn (string $type, string $buffer) => fwrite($type === 'err' ? STDERR : STDOUT, $buffer) : null
        );

        if (! $result->successful()) {
            throw new RuntimeException(trim($result->errorOutput()) ?: 'rsync dry run failed');
        }

        return $this->parse($result->output());
    }

    /**
     * @param  list<string>  $options
     * @param  list<string>  $excludes
     * @return list<string>
     */
    protected function command(
        Direction $direction,
        string $remotePath,
        string $localPath,
        array $options,
        array $excludes,
        bool $delete
    ): array {
        $configuredExcludes = config('remote-sync.exclude_paths', []);

        $excludeOptions = collect(['.*'])
            ->merge($configuredExcludes)
            ->merge($excludes)
            ->unique()
            ->map(fn (string $pattern) => "--exclude={$pattern}")
            ->all();

        if ($delete) {
            $options[] = '--delete';
        }

        $remoteSpec = "{$this->connection->remote->host}:{$remotePath}";

        [$source, $destination] = $direction === Direction::Pull
            ? [$remoteSpec, $localPath]
            : [$localPath, $remoteSpec];

        return array_merge(['rsync', '-e', Connection::shell()], $options, $excludeOptions, ['--', $source, $destination]);
    }

    /**
     * Check all pull sources in one read-only SSH call. Walk the components
     * from a searchable directory so that an inaccessible parent (or a file
     * where a directory was expected) is an error, not a missing source.
     *
     * @param  list<string>  $paths  Validated storage-relative paths.
     * @return list<string>
     */
    public function missingRemoteSources(string $workingPath, array $paths): array
    {
        if ($paths === []) {
            return [];
        }

        $script = 'CDPATH= cd '.escapeshellarg($workingPath)." || exit 1\n"
            .'set -- '.implode(' ', array_map('escapeshellarg', $paths))."\n"
            .<<<'SH'
            set -f
            for path do
                (
                    IFS=/
                    for part in storage $path; do
                        if [ ! -e "./$part" ] && [ ! -L "./$part" ]; then
                            printf 'MISSING=%s\n' "$path"
                            break
                        fi
                        cd "./$part" || exit 1
                    done
                ) || exit 1
            done
            SH;

        $result = $this->connection->run($script);
        if (! $result->successful()) {
            throw new RuntimeException(trim($result->errorOutput()) ?: 'Could not inspect remote storage directories.');
        }

        $missing = [];
        foreach (explode("\n", $result->output()) as $line) {
            if (str_starts_with($line, 'MISSING=')) {
                $missing[] = substr($line, 8);
            }
        }

        return $missing;
    }

    public function parse(string $output): FileChanges
    {
        $transfers = [];
        $deletions = [];

        foreach (explode("\n", $output) as $line) {
            $line = trim($line);

            if ($line === '' || str_starts_with($line, 'sending') || str_starts_with($line, 'receiving')) {
                continue;
            }

            if (str_starts_with($line, '*deleting')) {
                $deletions[] = trim(substr($line, strlen('*deleting')));

                continue;
            }

            if (preg_match('/^[<>ch.][fdLDS]/', $line) && ! str_ends_with($line, '/')) {
                $transfers[] = preg_replace('/^[<>ch.][fdLDS][^ ]* /', '', $line);
            }
        }

        return new FileChanges($transfers, $deletions);
    }
}
