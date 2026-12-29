<?php

namespace Noo\LaravelRemoteSync\Sync;

use Closure;
use Laravel\Prompts\Prompt;
use Noo\LaravelRemoteSync\Remotes\Connection;
use RuntimeException;
use Throwable;

/** One command invocation. Only explicitly public fields go into receipts and JSON. */
final class Run
{
    public readonly string $id;

    public array $result;

    private ?string $receipt = null;

    private ?Connection $connection = null;

    private ?string $remoteLock = null;

    private ?string $localLock = null;

    private bool $changed = false;

    private ?string $step = null;

    private ?SyncFailure $interruption = null;

    private int $cancelStatus = 0;

    public function __construct(
        public readonly string $action,
        public readonly bool $json,
        private readonly string $storage,
        private readonly Closure $progress,
    ) {
        $this->id = bin2hex(random_bytes(12));
        $this->result = [
            'version' => 1, 'run_id' => $this->id, 'action' => $action,
            'status' => 'checking', 'steps' => [], 'retry_safe' => false,
        ];
    }

    public function dispatch(Closure $execute, Closure $write, Closure $error): int
    {
        $exit = 0;
        $handlers = [];
        $async = false;
        if (function_exists('pcntl_signal')) {
            $async = pcntl_async_signals(true);
            foreach ([SIGINT, SIGTERM, SIGHUP] as $signal) {
                $handlers[$signal] = pcntl_signal_get_handler($signal);
                pcntl_signal($signal, function (int $received): void {
                    throw $this->interruption = new SyncFailure('outcome_unknown', 'Interrupted. Inspect the last recorded step before retrying.', 128 + $received);
                });
            }
        }
        try {
            $execute();
            $exit = $this->cancelStatus;
        } catch (Throwable $e) {
            // A database call can wrap the interruption in its own exception.
            $e = $this->interruption ?? $e;
            $exit = $this->fail($e);
            if (! $this->json) {
                $error(trim($e->getMessage().' '.($e instanceof SyncFailure ? $e->detail : '')));
            }
        } finally {
            foreach ($handlers as $signal => $handler) {
                pcntl_signal($signal, $handler);
            }
            if ($handlers) {
                pcntl_async_signals($async);
            }
            try {
                $this->finish();
            } catch (Throwable $e) {
                $exit = $this->fail($e);
                if (! $this->json) {
                    $error(trim($e->getMessage().' '.($e instanceof SyncFailure ? $e->detail : '')));
                }
            }
        }
        if ($this->json) {
            $write($this->encode());
        } elseif (! empty($this->result['cleanup_failed'])) {
            $error('Cleanup failed: '.implode(', ', $this->result['cleanup_failed']));
        }

        return $exit ?: (isset($this->result['error']) ? 1 : 0);
    }

    public function validate(bool $preview, bool $force, ?string $expect, bool $requiresPreview): void
    {
        if ($this->json && $preview === $force) {
            throw SyncFailure::usage('Choose exactly one of --dry-run or --force.');
        }
        if ($expect !== null && ($preview || ! preg_match('/\A[a-f0-9]{64}\z/', $expect))) {
            throw SyncFailure::usage('Pass --expect with the plan_id from a previous preview when applying.');
        }
        if ($this->json && ! $preview && $requiresPreview && $expect === null) {
            throw SyncFailure::usage('Preview with --dry-run --json first, then pass --expect with the returned plan_id.');
        }
    }

    public function plan(array $public, array $identity, ?string $expect): void
    {
        $digest = hash('sha256', json_encode([$this->action, $public, $identity], JSON_THROW_ON_ERROR));
        $this->result['plan'] = $public;
        $this->result['plan_id'] = $digest;
        $this->result['status'] = 'planned';
        if ($expect !== null && ! hash_equals($expect, $digest)) {
            throw new SyncFailure('plan_changed', 'The plan changed. Review a new --dry-run before applying.');
        }
    }

    /**
     * Ask for confirmation while holding the locks. Nothing has changed yet, so
     * Ctrl+C or a closed terminal is an answer: no. Prompts would otherwise
     * exit() on Ctrl+C, which skips the release of the locks.
     */
    public function ask(Closure $question): bool
    {
        Prompt::cancelUsing(static fn () => throw new SyncFailure('cancelled', 'Cancelled.'));
        try {
            return $question();
        } catch (SyncFailure $e) {
            if ($e->reason !== 'cancelled' && $e !== $this->interruption) {
                throw $e;
            }
            $this->interruption = null;
            $this->cancelStatus = $e->exitStatus;

            return false;
        } finally {
            Prompt::cancelUsing(null);
        }
    }

    /** Lock before collecting the inventory for an apply. Never steal a lock on timeout. */
    public function lock(bool $local, ?Connection $connection = null, ?string $remoteStorage = null): void
    {
        $dir = $this->storage.'/.remote-sync';
        if (! is_dir($dir) && ! @mkdir($dir, 0700, true) && ! is_dir($dir)) {
            throw new SyncFailure('storage_unavailable', 'Cannot create the run directory under storage.');
        }
        if ($local) {
            if (! @mkdir($dir.'/active', 0700)) {
                throw new SyncFailure('destination_busy', 'Check storage/.remote-sync/active before starting another sync.');
            }
            $this->localLock = $dir.'/active';
            if (file_put_contents($this->localLock.'/owner', $this->id) !== strlen($this->id)) {
                throw new RuntimeException('Cannot record local lock owner.');
            }
        }
        $this->receipt = $dir.'/'.$this->id.'.json';
        $this->save();
        if ($connection !== null && $remoteStorage !== null) {
            $base = $remoteStorage.'/.remote-sync';
            $lock = escapeshellarg($base.'/active');
            $command = 'umask 077; mkdir -p '.escapeshellarg($base)
                ." && mkdir {$lock} && printf %s {$this->id} > {$lock}/owner";
            if (! $connection->run($command)->successful()) {
                throw new SyncFailure('remote_lock_failed', 'Could not lock the destination. Check remote storage/.remote-sync/active and permissions.');
            }
            $this->connection = $connection;
            $this->remoteLock = $lock;
        }
    }

    public function start(string $step, string $label, bool $writes = false): void
    {
        $this->completeStep();
        $this->step = $step;
        $this->result['status'] = 'running';
        $this->result['steps'][$step] = 'running';
        $this->save();
        if (! $this->json) {
            ($this->progress)($label);
        }
        $this->changed = $this->changed || $writes;
    }

    private function completeStep(): void
    {
        if ($this->step !== null) {
            $this->result['steps'][$this->step] = 'succeeded';
            $this->step = null;
        }
    }

    public function success(string $status = 'completed'): void
    {
        $this->completeStep();
        $this->result['status'] = $status;
    }

    public function fail(Throwable $error): int
    {
        if ($this->step === null && $error instanceof \InvalidArgumentException) {
            $error = new SyncFailure('invalid_remote', 'Check the exact remote name and its configuration.', 2);
        }
        $reason = $error instanceof SyncFailure ? $error->reason : ($this->step ?? 'preflight').'_failed';
        $unknown = $reason === 'outcome_unknown' || ($this->changed && ! $error instanceof SyncFailure);
        $this->result['status'] = $unknown ? 'unknown' : ($this->changed ? 'partial' : 'failed');
        if ($this->step !== null) {
            $this->result['steps'][$this->step] = $unknown ? 'unknown' : 'failed';
        }
        $this->result['error'] = ['code' => $reason, 'step' => $this->step];
        if ($unknown) {
            $this->result['inspect_locks'] = array_values(array_filter([
                $this->localLock ? 'local' : null, $this->remoteLock ? 'remote' : null,
            ]));
        }
        $this->result['next'] = $error instanceof SyncFailure ? $error->getMessage()
            : ($this->changed ? 'Inspect the destination and backup before any retry.' : 'Check the configuration and run doctor.');

        return $error instanceof SyncFailure ? $error->exitStatus : 1;
    }

    public function finish(): void
    {
        // A dropped SSH session can leave a remote import running. Keep its marker for inspection.
        if ($this->remoteLock !== null && $this->result['status'] !== 'unknown') {
            $lock = $this->remoteLock;
            try {
                $released = $this->connection->run("test \"$(cat {$lock}/owner)\" = {$this->id} && rm {$lock}/owner && rmdir {$lock}")->successful();
            } catch (Throwable) {
                $released = false;
            }
            if (! $released) {
                $this->result['cleanup_failed'][] = 'remote lock';
            }
        }
        if ($this->localLock !== null && $this->result['status'] !== 'unknown') {
            $owner = $this->localLock.'/owner';
            if (@file_get_contents($owner) !== $this->id || ! @unlink($owner) || ! @rmdir($this->localLock)) {
                $this->result['cleanup_failed'][] = 'local lock';
            }
        }
        if (! empty($this->result['cleanup_failed']) && ! isset($this->result['error'])) {
            $this->fail(new SyncFailure('cleanup_failed', 'Inspect the remaining files or lock. Do not repeat a completed import.'));
        }
        $this->save();
    }

    private function save(): void
    {
        if ($this->receipt === null) {
            return;
        }
        $data = $this->encode();
        if (file_put_contents($this->receipt.'.tmp', $data) !== strlen($data) || ! rename($this->receipt.'.tmp', $this->receipt)) {
            throw new SyncFailure('receipt_failed', 'Cannot save the run receipt. Inspect the destination.');
        }
    }

    public function encode(): string
    {
        return json_encode($this->result, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES);
    }

    public static function read(string $storage, string $id): string
    {
        if (! preg_match('/\A[0-9a-f]{24}\z/', $id)) {
            throw SyncFailure::usage('Supply a valid run ID.');
        }
        $data = @file_get_contents($storage.'/.remote-sync/'.$id.'.json');
        if (! $data) {
            throw new SyncFailure('receipt_missing', 'No local receipt for this run ID.');
        }

        return $data;
    }

    public static function status(string $storage, string $id, Closure $write): int
    {
        try {
            $data = self::read($storage, $id);
            $result = json_decode($data, true);
            if (($result['run_id'] ?? null) !== $id || ($result['version'] ?? null) !== 1 || ! isset($result['status'])) {
                throw new SyncFailure('receipt_invalid', 'Cannot verify this receipt. Inspect the destination before retrying.');
            }
            $write($data);

            return in_array($result['status'], ['completed', 'unchanged'], true) ? 0 : 1;
        } catch (SyncFailure $e) {
            $write(json_encode(['version' => 1, 'status' => 'failed', 'error' => ['code' => $e->reason], 'next' => $e->getMessage()], JSON_THROW_ON_ERROR));

            return $e->exitStatus;
        }
    }
}
