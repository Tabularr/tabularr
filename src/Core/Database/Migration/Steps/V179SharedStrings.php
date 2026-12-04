<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\Steps;

use App\Core\Database\Migration\MigrationStep;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;

/**
 * v178 to v179: repeated long strings move into `shared_strings`, and each row holds an id.
 *
 * A video track's encoder settings leave `mediainfo_video_track_settings` for
 * `mediainfo_video_tracks.encoded_library_settings_id`, and the side table goes. The
 * `summary` of the five media server and media manager title, season and episode tables
 * becomes `summary_id`. An empty string becomes no reference, as an absent value.
 *
 * Each table converts in its own transaction, so the write-ahead log grows by one table at a
 * time. A table already converted has no text column left and is skipped, which makes a run
 * that stopped part way safe to repeat. A distinct value is added only when the table holds
 * no row of that kind and text yet, so two tables sharing an overview share one row.
 *
 * The kinds, the table and the hash are copies of {@see \App\Core\Database\SharedStrings} as
 * this version shipped them, so the step never changes after it ships.
 */
final class V179SharedStrings implements MigrationStep
{
    private const int KIND_ENCODER_SETTINGS = 1;
    private const int KIND_OVERVIEW = 2;
    private const string HASH_FUNCTION = 'v179_shared_string_hash';

    private const array DDL = [
        'CREATE TABLE IF NOT EXISTS shared_strings (
            id INTEGER PRIMARY KEY,
            kind INTEGER NOT NULL,
            hash INTEGER NOT NULL,
            value TEXT NOT NULL
        )',
        'CREATE INDEX IF NOT EXISTS idx_shared_strings_hash ON shared_strings(kind, hash)',
    ];

    /** Each table whose `summary` becomes a reference to an overview. */
    private const array OVERVIEW_TABLES = [
        'mediaserver_titles',
        'mediaserver_volumes',
        'mediaserver_entries',
        'mediamanager_titles',
        'mediamanager_entries',
    ];

    public function targetVersion(): int
    {
        return 179;
    }

    public function describe(): string
    {
        return 'Storing repeated encoder settings and overviews once';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        foreach (self::DDL as $sql) {
            if ($db->exec($sql) === false) {
                return $this->failure('Could not create shared_strings', $db);
            }
        }
        $registered = $db->createFunction(
            self::HASH_FUNCTION,
            static fn(mixed $value): ?int => is_string($value) ? self::hash($value) : null,
            1,
            \Pdo\Sqlite::DETERMINISTIC,
        );
        if (!$registered) {
            return $this->failure('Could not register the shared string hash', $db);
        }

        if ($ddl->columnExists('mediainfo_video_track_settings', 'encoded_library_settings')) {
            $ddl->addColumnIfMissing('mediainfo_video_tracks', 'encoded_library_settings_id', 'INTEGER');
            $moved = $this->inTransaction($db, [
                $this->insertDistinctSql(self::KIND_ENCODER_SETTINGS, 'mediainfo_video_track_settings', 'encoded_library_settings'),
                'UPDATE mediainfo_video_tracks SET encoded_library_settings_id = (
                    SELECT s.id FROM mediainfo_video_track_settings vs
                      JOIN shared_strings s ON s.kind = ' . self::KIND_ENCODER_SETTINGS . '
                       AND s.hash = ' . self::HASH_FUNCTION . '(vs.encoded_library_settings)
                       AND s.value = vs.encoded_library_settings
                     WHERE vs.mediainfo_video_track_id = mediainfo_video_tracks.id)
                 WHERE id IN (SELECT mediainfo_video_track_id FROM mediainfo_video_track_settings)',
                'DROP TABLE mediainfo_video_track_settings',
            ]);
            if ($moved->isFailure()) {
                return $moved;
            }
        }

        foreach (self::OVERVIEW_TABLES as $table) {
            if (!$ddl->columnExists($table, 'summary')) {
                continue;
            }
            $ddl->addColumnIfMissing($table, 'summary_id', 'INTEGER');
            $moved = $this->inTransaction($db, [
                $this->insertDistinctSql(self::KIND_OVERVIEW, $table, 'summary'),
                'UPDATE ' . $table . ' SET summary_id = (
                    SELECT s.id FROM shared_strings s
                     WHERE s.kind = ' . self::KIND_OVERVIEW . '
                       AND s.hash = ' . self::HASH_FUNCTION . '(' . $table . '.summary)
                       AND s.value = ' . $table . '.summary)
                 WHERE summary IS NOT NULL AND summary <> \'\'',
                'ALTER TABLE ' . $table . ' DROP COLUMN summary',
            ]);
            if ($moved->isFailure()) {
                return $moved;
            }
        }

        return Result::success('Repeated encoder settings and overviews are stored once.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * xxh32 of `$value` as a signed 32-bit integer. A PDO SQLite function hands SQLite only
     * the low 32 bits of the integer it returns, so the hash fits in them.
     */
    private static function hash(string $value): int
    {
        $unpacked = unpack('N', hash('xxh32', $value, true));
        $unsigned = is_array($unpacked) && is_int($unpacked[1] ?? null) ? $unpacked[1] : 0;

        return $unsigned >= 0x80000000 ? $unsigned - 0x100000000 : $unsigned;
    }

    /** Adds each distinct non-empty `$column` of `$table` that `shared_strings` lacks as `$kind`. */
    private function insertDistinctSql(int $kind, string $table, string $column): string
    {
        $hash = self::HASH_FUNCTION;

        return "INSERT INTO shared_strings (kind, hash, value)
                SELECT {$kind}, {$hash}(v), v
                  FROM (SELECT DISTINCT {$column} AS v FROM {$table} WHERE {$column} IS NOT NULL AND {$column} <> '')
                 WHERE NOT EXISTS (SELECT 1 FROM shared_strings s WHERE s.kind = {$kind} AND s.hash = {$hash}(v) AND s.value = v)";
    }

    /**
     * Runs `$statements` in one transaction, rolled back whole on the first failure.
     *
     * @param list<string> $statements
     * @return Result<null>
     */
    private function inTransaction(SqliteConnection $db, array $statements): Result
    {
        if ($db->exec('BEGIN IMMEDIATE') === false) {
            return $this->failure('Could not begin the shared string move', $db);
        }
        foreach ($statements as $sql) {
            if ($db->exec($sql) === false) {
                $failure = $this->failure('Could not move strings into shared_strings', $db);
                $db->exec('ROLLBACK');

                return $failure;
            }
        }
        if ($db->exec('COMMIT') === false) {
            $failure = $this->failure('Could not commit the shared string move', $db);
            $db->exec('ROLLBACK');

            return $failure;
        }

        return Result::success('', LogLevel::Debug);
    }

    /** @return Result<never> */
    private function failure(string $what, SqliteConnection $db): Result
    {
        return Result::databaseFailure($what . ': ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
    }
}
