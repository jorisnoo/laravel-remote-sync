<?php

namespace Noo\LaravelRemoteSync\Snapshots;

use Illuminate\Support\Facades\DB;
use Noo\LaravelRemoteSync\Sync\SyncFailure;

final class Inventory
{
    private const MARKER = '-- remote-sync-recovery ';

    /** Keep the recovery inventory in the archive, away from the native client header. */
    public static function appendToBackup(string $path): void
    {
        $inventory = self::objects();
        $comment = "\n".self::MARKER.base64_encode(json_encode($inventory, JSON_THROW_ON_ERROR))."\n";
        if (strlen($comment) > 1048576) {
            throw new \RuntimeException('Recovery inventory exceeds the one MiB limit.');
        }
        $payload = gzencode($comment);
        if ($payload === false || file_put_contents($path, $payload, FILE_APPEND) !== strlen($payload)) {
            throw new \RuntimeException('Could not write the recovery inventory.');
        }
    }

    public static function checkRecovery(string $sql): void
    {
        $tail = file_get_contents($sql, false, null, max(0, filesize($sql) - 1048576));
        if ($tail === false) {
            throw new \RuntimeException('Cannot read the recovery inventory.');
        }
        $last = substr($tail, (int) strrpos(rtrim($tail, "\r\n"), "\n") + 1);
        if (! str_starts_with($last, self::MARKER)) {
            return;
        }
        $expected = json_decode(base64_decode(trim(substr($last, strlen(self::MARKER))), true), true, flags: JSON_THROW_ON_ERROR);
        $actual = self::objects();
        $extra = array_diff($actual, $expected);
        $missing = array_diff($expected, $actual);
        if ($extra || $missing) {
            throw new \RuntimeException('Backup SQL applied, but the inventory differs. Review before proceeding. Extra: '
                .implode(', ', $extra).'. Missing: '.implode(', ', $missing).'.');
        }
    }

    private static function objects(): array
    {
        $inventory = self::capture(new Importer);
        $objects = [];
        foreach (['tables', 'views', 'sequences'] as $type) {
            foreach ($type === 'sequences' ? array_keys($inventory[$type]) : $inventory[$type] as $name) {
                $objects[] = $type.'.'.$name;
            }
        }

        return $objects;
    }

    /**
     * @param  list<string>  $tables
     * @param  array<string, list<string>>  $partitions
     * @return list<string>
     */
    public static function includingPartitions(array $tables, array ...$partitions): array
    {
        $seen = array_fill_keys($tables, true);
        for ($i = 0; $i < count($tables); $i++) {
            foreach ($partitions as $tree) {
                foreach ($tree[$tables[$i]] ?? [] as $child) {
                    if (! isset($seen[$child])) {
                        $tables[] = $child;
                        $seen[$child] = true;
                    }
                }
            }
        }

        return $tables;
    }

    public static function migrationsTable(): string
    {
        $config = config('database.migrations', 'migrations');

        return is_array($config) ? $config['table'] : $config;
    }

    public static function capture(Importer $importer): array
    {
        $db = DB::connection();
        $builder = $db->getSchemaBuilder();
        $schema = $builder->getCurrentSchemaName();
        $tables = $importer->localTables();
        $views = [];
        $sequences = [];
        $partitions = [];
        $crossSchemaPartitions = false;
        if ($db->getDriverName() === 'pgsql') {
            // PostgreSQL drops attached partitions with their parent, even across schemas.
            $children = $db->selectFromWriteConnection(<<<'SQL'
                SELECT p.relname AS parent, c.relname AS child, pn.nspname AS parent_schema, cn.nspname AS child_schema
                FROM pg_inherits i
                JOIN pg_class c ON c.oid = i.inhrelid
                JOIN pg_class p ON p.oid = i.inhparent
                JOIN pg_namespace cn ON cn.oid = c.relnamespace
                JOIN pg_namespace pn ON pn.oid = p.relnamespace
                WHERE c.relispartition AND p.relkind = 'p' AND (cn.nspname = ? OR pn.nspname = ?)
                ORDER BY p.relname, c.relname
                SQL, [$schema, $schema]);
            foreach ($children as $child) {
                if ($child->parent_schema !== $child->child_schema) {
                    $crossSchemaPartitions = true;
                } else {
                    $partitions[$child->parent][] = $child->child;
                }
            }

            $relations = $db->selectFromWriteConnection(<<<'SQL'
                SELECT c.relname, c.relkind, t.relname AS owner
                FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace
                LEFT JOIN pg_depend d ON c.relkind = 'S' AND d.classid = 'pg_class'::regclass
                    AND d.objid = c.oid AND d.deptype IN ('a','i') AND d.refclassid = 'pg_class'::regclass
                LEFT JOIN pg_class t ON t.oid = d.refobjid
                WHERE n.nspname = ? AND c.relkind IN ('v','m','S','f')
                ORDER BY c.relname
                SQL, [$schema]);
            foreach ($relations as $relation) {
                if ($relation->relkind === 'S') {
                    $sequences[$relation->relname] = $relation->owner;
                } elseif ($relation->relkind === 'f') {
                    throw new SyncFailure('unsupported_relation', 'Foreign tables cannot be synced.');
                } else {
                    $views[] = $relation->relname;
                }
            }
        } else {
            $views = array_column($builder->getViews($schema), 'name');
        }
        sort($tables);
        sort($views);
        $migrationTable = self::migrationsTable();
        $migrations = in_array($db->getTablePrefix().$migrationTable, $tables, true) && $builder->hasColumn($migrationTable, 'migration')
            ? $db->table($migrationTable)->useWritePdo()->orderBy('migration')->pluck('migration')->all() : [];
        $config = $db->getConfig();

        return [
            'environment' => app()->environment(),
            'database_id' => hash('sha256', json_encode([$config['host'] ?? null, $config['port'] ?? null, $config['unix_socket'] ?? null, $db->getDatabaseName()], JSON_THROW_ON_ERROR)),
            'schema' => $db->getDriverName() === 'pgsql' ? $schema : null,
            'tables' => $tables, 'views' => $views, 'sequences' => $sequences,
            'partitions' => $partitions, 'cross_schema_partitions' => $crossSchemaPartitions,
            'migration_table' => $db->getTablePrefix().$migrationTable,
            'migrations' => $migrations,
            'migration_files' => array_keys(app('migrator')->getMigrationFiles([...app('migrator')->paths(), database_path('migrations')])),
        ];
    }

    /** @param list<string> $excluded Tables that a push leaves alone on the remote. */
    public static function assertCompatible(array $local, array $remote, bool $push, array $excluded = []): void
    {
        foreach (['tables', 'sequences', 'views', 'migrations', 'migration_files'] as $key) {
            if (empty($remote['database_id']) || ! is_array($remote[$key] ?? null)) {
                throw new SyncFailure('incompatible_remote', 'Update remote-sync on both endpoints.');
            }
        }
        if (! array_key_exists('schema', $remote) || $local['schema'] !== $remote['schema']) {
            throw new SyncFailure('schema_mismatch', 'The local and remote database schemas do not match.');
        }
        if ($local['schema'] !== null) {
            if (! is_array($remote['partitions'] ?? null) || ! is_bool($remote['cross_schema_partitions'] ?? null)) {
                throw new SyncFailure('incompatible_remote', 'Update remote-sync on both endpoints to check PostgreSQL partitions.');
            }
            if ($local['cross_schema_partitions'] || $remote['cross_schema_partitions']) {
                throw new SyncFailure('unsupported_relation', 'Cannot sync a PostgreSQL partition tree that spans schemas.');
            }
        }
        if ($push && ($local['migration_table'] !== ($remote['migration_table'] ?? null)
            || array_diff($remote['migrations'], $local['migrations'])
            || array_diff($local['migrations'], $remote['migrations'], $remote['migration_files']))) {
            throw new SyncFailure('migration_mismatch', 'Align the migration history and deployed code before pushing.');
        }
        // The pushed migrations table marks these as run, so the remote would never apply them to the tables left out.
        if ($push && array_diff($local['migrations'], $remote['migrations'])
            && array_intersect($excluded, [...$local['tables'], ...$local['views'], ...$remote['tables'], ...$remote['views']])) {
            throw new SyncFailure('migration_mismatch', 'Run `php artisan migrate --force` on the remote, then push again. '
                .'It has pending migrations, and a push leaves out excluded tables, so their changes would be lost.');
        }
    }
}
