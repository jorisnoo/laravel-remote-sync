<?php

namespace Noo\LaravelRemoteSync\Sync;

use RuntimeException;

final class SyncFailure extends RuntimeException
{
    public function __construct(public readonly string $reason, string $message, public readonly int $exitStatus = 1, public readonly string $detail = '')
    {
        parent::__construct($message);
    }

    public static function usage(string $message): self
    {
        return new self('invalid_request', $message, 2);
    }
}
