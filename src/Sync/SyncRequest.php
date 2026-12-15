<?php

namespace Noo\LaravelRemoteSync\Sync;

use Noo\LaravelRemoteSync\Support\StoragePath;

final readonly class SyncRequest
{
    public array $paths;

    public function __construct(
        public Direction $direction,
        public bool $database,
        public bool $files,
        public bool $backup,
        public bool $delete,
        public array $requested,
        array $defaults,
        public bool $keepSnapshot = false,
        public bool $full = false,
    ) {
        if (! $database && ! $files) {
            throw SyncFailure::usage('Specify --database and/or --files.');
        }
        if (! $files && ($delete || $requested !== [])) {
            throw SyncFailure::usage('Use --files with --path or --delete.');
        }
        if (! $database && (! $backup || $full || $keepSnapshot)) {
            throw SyncFailure::usage('Database options require --database.');
        }
        $paths = [];
        foreach ($files ? ($requested ?: $defaults) : [] as $path) {
            $path = StoragePath::normalize($path);
            if (StoragePath::validate($path) !== null) {
                throw SyncFailure::usage('Invalid path. Use a storage-relative directory outside backups.');
            }
            $paths[] = $path;
        }
        $this->paths = array_values(array_unique($paths));
        if ($files && ! $this->paths) {
            throw SyncFailure::usage('Specify a --path or configure storage paths.');
        }
    }

    public function validate(Run $run, bool $preview, bool $force, ?string $expect, bool $interactive): void
    {
        $run->validate($preview, $force, $expect, $this->direction === Direction::Push || $this->full);
        if ($run->json && ! $this->backup) {
            throw SyncFailure::usage('Agent database sync requires a backup.');
        }
        if (! $preview && ! $interactive && $this->delete) {
            throw SyncFailure::usage('File deletion requires an interactive review.');
        }
        if (! $preview && ! $force && ! $interactive) {
            throw new SyncFailure('confirmation_required', 'Confirmation required: re-run with --force.');
        }
    }
}
