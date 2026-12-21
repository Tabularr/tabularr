<?php

declare(strict_types=1);

namespace App\Core\Database;

use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;

/**
 * The table of distinct long strings, its kinds, and the columns that reference each kind.
 *
 * A long string that repeats across many rows is stored once in `shared_strings`, and each
 * row holds its id in a reference column instead of the text. Production's 364,000 encoder
 * command lines held 20,000 distinct values, 844 MB of text for 45 MB of distinct text, and
 * its 1.1 million episode and title overviews repeat across Plex, Jellyfin, Emby and Sonarr.
 * A row keeps its own reference, so every source keeps its own value and nothing that picks
 * between sources changes.
 *
 * Invariants:
 * - A string is stored once per kind. {@see intern()} inserts with one statement that checks
 *   and writes under the write lock, so two writers interning the same text get one row.
 * - The lookup index holds a 32-bit hash of the value, not the value, so the index does not
 *   store each string a second time. A lookup compares the value too, so a hash collision
 *   costs a second row read and never a wrong match.
 * - A row whose id no reference column holds is garbage, and {@see sweep()} removes it. A
 *   writer interns and writes its reference in one transaction, so the sweep never sees a
 *   string between the two.
 *
 * A new column joins by adding its table and column to {@see REFERENCES} under a kind, and a
 * new kind by adding a constant. A kind's number is stored in every row, so it never changes.
 */
final class SharedStrings
{
    public const string TABLE = 'shared_strings';

    /** A video or audio track's encoder command line, such as x264's or LAME's settings string. */
    public const int KIND_ENCODER_SETTINGS = 1;

    /** A title's, season's or episode's overview, as a source gave it and as the merge picked it. */
    public const int KIND_OVERVIEW = 2;

    /**
     * Kind, then each `[table, column]` holding an id of that kind.
     *
     * @var array<int, list<array{0: string, 1: string}>>
     */
    private const array REFERENCES = [
        self::KIND_ENCODER_SETTINGS => [
            ['mediainfo_video_tracks', 'encoded_library_settings_id'],
            ['mediainfo_audio_tracks', 'encoded_library_settings_id'],
        ],
        self::KIND_OVERVIEW => [
            ['mediaserver_titles', 'summary_id'],
            ['mediaserver_volumes', 'summary_id'],
            ['mediaserver_entries', 'summary_id'],
            ['mediamanager_titles', 'summary_id'],
            ['mediamanager_entries', 'summary_id'],
            ['metadataprovider_titles', 'summary_id'],
            ['metadataprovider_volumes', 'summary_id'],
            ['metadataprovider_entries', 'summary_id'],
            ['media_title_details', 'summary_id'],
            ['media_volumes', 'summary_id'],
            ['media_entries', 'summary_id'],
            ['nfo_titles', 'summary_id'],
            ['nfo_volumes', 'summary_id'],
            ['nfo_volumes', 'season_summary_id'],
            ['nfo_entries', 'summary_id'],
            ['nfo_people', 'summary_id'],
        ],
    ];

    /** The table and its lookup index, for the schema and the migration. */
    public const array DDL = [
        'CREATE TABLE IF NOT EXISTS shared_strings (
            id INTEGER PRIMARY KEY,
            kind INTEGER NOT NULL,
            hash INTEGER NOT NULL,
            value TEXT NOT NULL
        )',
        'CREATE INDEX IF NOT EXISTS idx_shared_strings_hash ON shared_strings(kind, hash)',
    ];

    /**
     * The kind `$table.$column` references, or null when the column holds no shared string.
     */
    public static function referenceKind(string $table, string $column): ?int
    {
        foreach (self::REFERENCES as $kind => $columns) {
            if (in_array([$table, $column], $columns, true)) {
                return $kind;
            }
        }

        return null;
    }

    /**
     * Every reference column of `$kind`.
     *
     * @return list<array{0: string, 1: string}>
     */
    public static function references(int $kind): array
    {
        return self::REFERENCES[$kind] ?? [];
    }

    /**
     * Every kind, in number order.
     *
     * @return list<int>
     */
    public static function kinds(): array
    {
        return array_keys(self::REFERENCES);
    }

    /**
     * The value a reference column names, as an expression to read in place of the column.
     *
     * `$idColumnSql` is the qualified reference column, built by code. A NULL reference reads
     * NULL, as the text column it replaced read NULL.
     */
    public static function valueSql(string $idColumnSql): string
    {
        return '(SELECT value FROM ' . self::TABLE . ' WHERE id = ' . $idColumnSql . ')';
    }

    /**
     * The reference column a {@see valueSql()} expression reads, or null for any other SQL. A
     * shared string is never empty, so whether the value is empty is whether the reference is.
     */
    public static function referenceOf(string $valueSql): ?string
    {
        $prefix = '(SELECT value FROM ' . self::TABLE . ' WHERE id = ';
        if (!str_starts_with($valueSql, $prefix) || !str_ends_with($valueSql, ')')) {
            return null;
        }
        $reference = substr($valueSql, strlen($prefix), -1);

        return preg_match('/^[A-Za-z_][A-Za-z0-9_]*\."?[A-Za-z0-9_]+"?$/D', $reference) === 1 ? $reference : null;
    }

    /**
     * The hash the lookup index holds, xxh32 read as a signed 32-bit integer.
     *
     * It is 32 bits because a PDO SQLite function hands SQLite only the low 32 bits of the
     * integer it returns, and the migration hashes in SQL. Every stored row holds it, so the
     * function never changes.
     */
    public static function hash(string $value): int
    {
        $unpacked = unpack('N', hash('xxh32', $value, true));
        $unsigned = is_array($unpacked) && is_int($unpacked[1] ?? null) ? $unpacked[1] : 0;

        return $unsigned >= 0x80000000 ? $unsigned - 0x100000000 : $unsigned;
    }

    /**
     * The id of `$value` as a string of `$kind`, adding it when it is new. Null and an empty
     * string have no id.
     *
     * Call it inside the transaction that writes the reference, so a sweep cannot remove the
     * string between the two. `$runner` runs on that transaction's connection.
     *
     * @return Result<int|null>
     */
    public static function intern(SqliteStatementRunner $runner, int $kind, ?string $value): Result
    {
        if ($value === null || $value === '') {
            return Result::successWithNullableInt(null, '', LogLevel::Debug);
        }
        $bindings = [
            ':kind'  => [$kind, SQLITE3_INTEGER],
            ':hash'  => [self::hash($value), SQLITE3_INTEGER],
            ':value' => [$value, SQLITE3_TEXT],
        ];

        $found = self::find($runner, $bindings);
        if ($found->isFailure() || $found->getValue() !== null) {
            return $found;
        }

        // One statement checks and inserts under the write lock, so a parallel writer that
        // added the same text a moment ago makes this insert nothing rather than a twin.
        $inserted = $runner->executeReturning(
            'INSERT INTO shared_strings (kind, hash, value)
             SELECT :kind, :hash, :value
              WHERE NOT EXISTS (SELECT 1 FROM shared_strings WHERE kind = :kind AND hash = :hash AND value = :value)
             RETURNING id',
            $bindings,
            'internSharedString',
            LogCategory::forClass(self::class),
        );
        if ($inserted->isFailure()) {
            return $inserted;
        }
        $id = $inserted->getValue()[0]['id'] ?? null;
        if (is_int($id)) {
            return Result::successWithNullableInt($id, '', LogLevel::Debug);
        }

        return self::find($runner, $bindings);
    }

    /**
     * Deletes the strings no reference column holds, kind by kind, and returns how many.
     *
     * Each kind is one statement, so it runs under one write lock and never sees a writer's
     * string before its reference.
     *
     * @return Result<int>
     */
    public static function sweep(SqliteStatementRunner $runner): Result
    {
        $deleted = 0;
        foreach (self::REFERENCES as $kind => $columns) {
            $held = implode(' UNION ALL ', array_map(
                static fn(array $reference): string => 'SELECT ' . $reference[1] . ' FROM ' . $reference[0] . ' WHERE ' . $reference[1] . ' IS NOT NULL',
                $columns,
            ));
            /* sql-identifier: every table and column comes from REFERENCES */
            $result = $runner->execute(
                'DELETE FROM shared_strings WHERE kind = :kind AND id NOT IN (' . $held . ')',
                [':kind' => [$kind, SQLITE3_INTEGER]],
                'sweepSharedStrings',
                LogCategory::forClass(self::class),
            );
            if ($result->isFailure()) {
                return $result;
            }
            $deleted += $result->getValue();
        }

        return Result::successWithInt($deleted, sprintf('Deleted %s.', CountFormatter::withNoun($deleted, 'unused shared string', 'unused shared strings')), LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * @param array<string, array{0: mixed, 1: int}> $bindings
     * @return Result<int|null>
     */
    private static function find(SqliteStatementRunner $runner, array $bindings): Result
    {
        $row = $runner->fetchOne(
            'SELECT id FROM shared_strings WHERE kind = :kind AND hash = :hash AND value = :value',
            $bindings,
            'findSharedString',
            LogCategory::forClass(self::class),
        );
        if ($row->isFailure()) {
            return $row;
        }
        $id = $row->getValue()['id'] ?? null;

        return Result::successWithNullableInt(is_int($id) ? $id : null, '', LogLevel::Debug);
    }
}
