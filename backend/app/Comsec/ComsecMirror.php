<?php

namespace App\Comsec;

use App\Models\Activity;
use App\Models\Setting;
use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use PDO;
use RuntimeException;
use Throwable;

/**
 * The backend's copy of ComSec's database (D-032): every table as ComSec has it (same table
 * and column names, every row), except ComSec's password columns and stored files, in a
 * SQLite file in the data folder. Each refresh builds a new file and switches to it only when
 * it is complete, so readers never see a half-made copy; if ComSec cannot be read, the last
 * copy stays. Only ever read: nothing is written back to ComSec.
 */
class ComsecMirror
{
    public const CONNECTION = 'comsec';

    private const CURRENT = 'comsec.mirror.current';

    private const STATUS = 'comsec.mirror.status';

    public function __construct(private ComsecExporter $exporter) {}

    public function configured(): bool
    {
        return $this->exporter->configured();
    }

    public static function dir(): string
    {
        return config('comsec.mirror_dir') ?: dirname((string) config('database.connections.sqlite.database')).DIRECTORY_SEPARATOR.'comsec';
    }

    /**
     * Reads ComSec's database into a new copy and switches to it.
     *
     * @return array{tables: int, rows: int, seconds: float, file: string}
     */
    public function refresh(string $reason = 'command'): array
    {
        $started = microtime(true);
        $export = storage_path('framework/cache/comsec-export-'.Str::uuid());
        try {
            $this->exporter->export($export);
            $file = $this->build($export);
        } catch (Throwable $e) {
            Setting::put(self::STATUS, [...(array) Setting::get(self::STATUS, []), 'failed_at' => now()->toIso8601String(), 'error' => $e->getMessage()]);
            Activity::record('comsec.mirror', "ComSec database copy failed ({$reason}): {$e->getMessage()}");
            throw $e;
        } finally {
            File::deleteDirectory($export); // client data: never left lying around
        }
        $meta = self::meta($file);
        Setting::put(self::CURRENT, basename($file));
        Setting::put(self::STATUS, ['refreshed_at' => now()->toIso8601String(), 'tables' => $meta['tables'], 'rows' => $meta['rows'],
            'seconds' => round(microtime(true) - $started, 1), 'failed_at' => null, 'error' => null]);
        DB::purge(self::CONNECTION);
        $this->tidy(basename($file));
        Activity::record('comsec.mirror', "ComSec database copied ({$reason}): {$meta['tables']} tables, ".number_format($meta['rows']).' rows', details: ['seconds' => round(microtime(true) - $started, 1)]);

        return ['tables' => $meta['tables'], 'rows' => $meta['rows'], 'seconds' => round(microtime(true) - $started, 1), 'file' => $file];
    }

    /**
     * Makes sure the copy is at most this old, refreshing it if not. One refresh at a time:
     * a caller that finds one running waits for it and then uses that copy.
     */
    public function freshen(int $maxAgeSeconds, string $reason): void
    {
        Cache::lock('comsec.mirror.refresh', 1800)->block(600, function () use ($maxAgeSeconds, $reason) {
            $at = self::status()['refreshed_at'] ?? null;
            if (! $at || CarbonImmutable::parse($at)->lt(now()->subSeconds($maxAgeSeconds)) || ! self::db()) {
                $this->refresh($reason);
            }
        });
    }

    /** Builds a copy from an export folder; returns its path. */
    public function build(string $export): string
    {
        $manifest = json_decode((string) @file_get_contents($export.DIRECTORY_SEPARATOR.'manifest.json'), true);
        if (! is_array($manifest) || ! isset($manifest['tables'])) {
            throw new RuntimeException('The export has no manifest.');
        }
        File::ensureDirectoryExists(self::dir());
        $file = self::dir().DIRECTORY_SEPARATOR.'comsec-'.now()->format('Ymd-His').'-'.Str::random(4).'.sqlite';
        $pdo = new PDO('sqlite:'.$file, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $pdo->exec('PRAGMA journal_mode = OFF; PRAGMA synchronous = OFF;');
        $tables = 0;
        $rows = 0;
        try {
            $pdo->beginTransaction();
            foreach ($manifest['tables'] as $entry) {
                $data = json_decode((string) file_get_contents($export.DIRECTORY_SEPARATOR.$entry['file']), true);
                if (! is_array($data)) {
                    throw new RuntimeException("Cannot read {$entry['file']}.");
                }
                $rows += $this->table($pdo, $data);
                $tables++;
            }
            $pdo->exec('CREATE TABLE "_mirror" ("key" TEXT PRIMARY KEY, "value" TEXT)');
            $meta = $pdo->prepare('INSERT INTO "_mirror" VALUES (?, ?)');
            foreach (['server' => $manifest['server'] ?? '', 'database' => $manifest['database'] ?? '', 'exported_at' => $manifest['finished'] ?? '',
                'tables' => (string) $tables, 'rows' => (string) $rows] as $key => $value) {
                $meta->execute([$key, $value]);
            }
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo = null;
            @unlink($file);
            throw $e;
        }
        $pdo = null;

        return $file;
    }

    /** One table, as ComSec has it; returns its row count. */
    private function table(PDO $pdo, array $data): int
    {
        $name = self::tableName((string) $data['schema'], (string) $data['table']);
        $columns = array_values($data['columns']);
        $types = array_values($data['types'] ?? []);
        $q = fn (string $id) => '"'.str_replace('"', '""', $id).'"';
        $definitions = array_map(fn ($col, $i) => $q($col).' '.self::affinity((string) ($types[$i] ?? '')), $columns, array_keys($columns));
        $pdo->exec('CREATE TABLE '.$q($name).' ('.implode(', ', $definitions).')');
        if ($data['rows'] ?? []) {
            $insert = $pdo->prepare('INSERT INTO '.$q($name).' VALUES ('.implode(', ', array_fill(0, count($columns), '?')).')');
            foreach ($data['rows'] as $row) {
                $insert->execute(array_map(fn ($v) => is_bool($v) ? (int) $v : $v, $row));
            }
        }
        // Look-ups by the table's key and by company or person are quick.
        $indexed = array_values(array_unique([...array_intersect($columns, ['CompId', 'PersonId', 'MemberId']), ...($data['keys'] ?? [])]));
        foreach ($indexed as $i => $col) {
            $pdo->exec('CREATE INDEX '.$q("ix_{$name}_{$i}").' ON '.$q($name).' ('.$q($col).')');
        }

        return count($data['rows'] ?? []);
    }

    /** dbo tables keep their name; others are "schema_table". */
    public static function tableName(string $schema, string $table): string
    {
        return strtolower($schema) === 'dbo' ? $table : "{$schema}_{$table}";
    }

    private static function affinity(string $type): string
    {
        return match (true) {
            in_array($type, ['int', 'bigint', 'smallint', 'tinyint', 'bit'], true) => 'INTEGER',
            in_array($type, ['decimal', 'numeric', 'money', 'smallmoney', 'float', 'real'], true) => 'NUMERIC',
            default => 'TEXT',
        };
    }

    /** The current copy as a database connection ("comsec"), or null if there is none yet. */
    public static function db(): ?Connection
    {
        $current = Setting::get(self::CURRENT);
        $path = $current ? self::dir().DIRECTORY_SEPARATOR.$current : null;
        if (! $path || ! is_file($path)) {
            return null;
        }
        if (config('database.connections.'.self::CONNECTION.'.database') !== $path) {
            config(['database.connections.'.self::CONNECTION => ['driver' => 'sqlite', 'database' => $path, 'prefix' => '', 'foreign_key_constraints' => false]]);
            DB::purge(self::CONNECTION);
        }

        return DB::connection(self::CONNECTION);
    }

    /** For the dashboard: when it was copied, how much, and the last failure. */
    public static function status(): array
    {
        return (array) Setting::get(self::STATUS, []);
    }

    /** @return array{tables: int, rows: int} */
    private static function meta(string $file): array
    {
        $pdo = new PDO('sqlite:'.$file);
        $meta = $pdo->query('SELECT "key", "value" FROM "_mirror"')->fetchAll(PDO::FETCH_KEY_PAIR);

        return ['tables' => (int) ($meta['tables'] ?? 0), 'rows' => (int) ($meta['rows'] ?? 0)];
    }

    /** Removes older copies beyond the ones kept (a copy still open elsewhere is left for next time). */
    private function tidy(string $current): void
    {
        $files = collect(File::glob(self::dir().DIRECTORY_SEPARATOR.'comsec-*.sqlite'))
            ->reject(fn ($f) => basename($f) === $current)->sort()->reverse()->values();
        foreach ($files->slice((int) config('comsec.mirror_keep')) as $old) {
            @unlink($old);
        }
    }
}
