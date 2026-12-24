<?php

declare(strict_types=1);

namespace App\Web\Query;

use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\MediaInfo\MediaInfoDerivation;
use App\MediaTable\Fields\CalculatedFieldCatalog;
use App\MediaTable\Fields\MediaColumnReferenceCatalog;

/**
 * Which Media Table fields read a value that a file's general row says waits, and the SQL that tells
 * whether a file waits for one, so a filter, a tag rule, and a Folder view count never take a waiting
 * value as current, and a column shows it faded and sorts it last.
 *
 * A file waits for a field while its stamp is below the version of {@see MediaInfoDerivation} that last
 * changed a column the field reads, which the background runner's MediaInfoDerivationDuty works off,
 * and the Bitrate column's figure waits too while the file waits for the read of the program that
 * wrote its statistics tags, which StatisticsWriterBackfillDuty makes. A filter rule on such a field
 * holds for no waiting file, whether it asks for a value or for its negation, see {@see leaveOutSql()}.
 */
final class WaitingMediaInfo
{
    /** The table each MediaInfo group of the Media Table reads. */
    private const array TABLES = [
        'general' => 'mediainfo_general_tracks',
        'video'   => 'mediainfo_video_tracks',
        'audio'   => 'mediainfo_audio_tracks',
        'text'    => 'mediainfo_text_tracks',
        'music'   => 'mediainfo_music_tags',
    ];

    /** A track field whose filter reads the language code beside the tag, as {@see \App\Core\Utils\LanguageMatcher} does. */
    private const array ALSO_READS = ['language' => 'language_normalized'];

    /** The row value that lists the column keys of a page's row whose value waits, which the presenter shows faded. */
    public const string ROW_KEY = '__waiting_columns';

    /** The tooltip of a value that waits. */
    public const string TOOLTIP = 'Tabularr is working this value out again, and it may change.';

    /**
     * The two tests a filter and a sort here write that read the general rows a second time, as the
     * journal of changed files reads them, see {@see KeptFolderViews::fixedTables()}. The first asks
     * whether any file waits, which only shortens the second and changes no file's answer when it turns,
     * and the second reads only the general row of the file it tests, whose every write the journal
     * names, so a Folder view and a Flat view order that hold them stay kept across the writes.
     */
    public const array JOURNAL_COVERED_TESTS = [
        '/NOT EXISTS \(SELECT 1 FROM mediainfo_general_tracks WHERE (?:derivation_version < \d+|waits_for_read = 1)\)/',
        '/FROM mediainfo_general_tracks _wait WHERE _wait\.media_file_id = mf\.id AND/',
    ];

    /** The Bitrate column, whose figure waits for the read of the program that wrote the file's statistics tags. */
    private const string WRITER_FIELD = 'video.bit_rate';

    /**
     * The version a file must stamp for `<group>.<field>` to read a current value, and whether the field
     * also waits for the read of the program that wrote the file's statistics tags, or null for a field
     * no rule of {@see MediaInfoDerivation} works out.
     *
     * @return array{version: int, read: bool}|null
     */
    public static function of(string $group, string $field): ?array
    {
        $version = 0;
        $table = self::TABLES[$group] ?? null;
        if ($table !== null) {
            $column = MediaColumnReferenceCatalog::physicalColumn($group, $field);
            $version = max(MediaInfoDerivation::lastChanged($table, $column), MediaInfoDerivation::lastChanged($table, self::ALSO_READS[$field] ?? ''));
        } elseif (CalculatedFieldCatalog::isCalculatedSource($group)) {
            $version = self::calculatedVersion($group, $field);
        }
        $read = $group . '.' . $field === self::WRITER_FIELD;
        if ($version === 0 && !$read) {
            return null;
        }

        return ['version' => $version, 'read' => $read];
    }

    /**
     * Whether the file `$file` names waits for `<group>.<field>`, or null for a field that never waits.
     */
    public static function waitsSql(string $group, string $field, string $file = 'mf.id'): ?string
    {
        $wait = self::of($group, $field);
        if ($wait === null) {
            return null;
        }

        return 'EXISTS (SELECT 1 FROM mediainfo_general_tracks _wait WHERE _wait.media_file_id = ' . $file . ' AND ' . self::rowWaits('_wait', $wait) . ')';
    }

    /**
     * The condition a filter rule on `<group>.<field>` is joined with, so a file that waits for the
     * field matches neither the rule nor its negation, or null for a field that never waits. While no
     * file of the library waits, which SQLite answers once for the statement from an index, the
     * condition holds for every file without reading its row, so a filter costs what it did.
     */
    public static function leaveOutSql(string $group, string $field, string $file = 'mf.id'): ?string
    {
        $wait = self::of($group, $field);
        if ($wait === null) {
            return null;
        }

        return '(' . self::noneWaitSql($wait) . ' OR NOT ' . self::waitsSql($group, $field, $file) . ')';
    }

    /**
     * The condition a set of the general rows that meet a rule on `general.<field>` is read with, so the
     * set never lists a file whose value of the field waits, or null for a field that never waits. The
     * Folder view's count and a deep page of the Flat view read such a set as the rule's answer, and
     * the general row of the set is the row that says whether its file waits. Every other reader of the
     * set goes through {@see FilterConditionBuilder}, which leaves the waiting files out around the set
     * with {@see leaveOutSql()}, a negated rule's files outside the set included.
     */
    public static function generalRowLeaveOutSql(string $alias, string $field): ?string
    {
        $wait = self::of('general', $field);

        return $wait === null ? null : '(' . self::noneWaitSql($wait) . ' OR NOT ' . self::rowWaits($alias, $wait) . ')';
    }

    /**
     * The statement that counts the live files that wait for any of `$keys`, each `<group>.<field>`,
     * or null when none of them ever waits. It adds two counts that share no file, those whose stamp
     * is older and those that wait only for the read of the writer of their statistics tags, so each
     * reads its own index, where one test that joined them with OR read every general row.
     *
     * @param list<string> $keys
     */
    public static function countSql(array $keys): ?string
    {
        $wait = self::anyOf($keys);
        if ($wait === null) {
            return null;
        }
        $live = 'SELECT COUNT(*) FROM mediainfo_general_tracks _wait JOIN media_files _wf ON _wf.id = _wait.media_file_id WHERE _wf.deleted_at IS NULL AND ';
        $parts = [];
        if ($wait['version'] > 0) {
            $parts[] = '(' . $live . '_wait.derivation_version < ' . $wait['version'] . ')';
        }
        if ($wait['read']) {
            $parts[] = '(' . $live . '_wait.waits_for_read = 1' . ($wait['version'] > 0 ? ' AND _wait.derivation_version >= ' . $wait['version'] : '') . ')';
        }

        return 'SELECT ' . implode(' + ', $parts);
    }

    /**
     * Whether any file waits for any of `$keys`, which SQLite answers from the index of the stamp and
     * the index of the mark, or null when none of them ever waits.
     *
     * @param list<string> $keys
     */
    public static function anyWaitsSql(array $keys): ?string
    {
        $wait = self::anyOf($keys);

        return $wait === null ? null : 'NOT ' . self::noneWaitSql($wait);
    }

    /**
     * Whether the general row `$alias` names waits for any of `$keys`, each `<group>.<field>`, or null
     * when none of them ever waits.
     *
     * @param list<string> $keys
     */
    public static function anyRowWaitsSql(string $alias, array $keys): ?string
    {
        $terms = [];
        foreach ($keys as $key) {
            [$group, $field] = array_pad(explode('.', $key, 2), 2, '');
            $wait = self::of($group, $field);
            if ($wait !== null) {
                $terms[self::rowWaits($alias, $wait)] = self::rowWaits($alias, $wait);
            }
        }

        return $terms === [] ? null : '(' . implode(' OR ', $terms) . ')';
    }

    /**
     * The line a Media Table filter shows while `$count` files wait for a field its rules read, which
     * names the fields `$keys` give by their column labels. The count is of every live file that waits,
     * which the index of the stamp gives at once, so the line says how many files wait rather than how
     * many the filter would otherwise have shown.
     *
     * @param list<string> $keys
     */
    public static function filterNotice(int $count, array $keys): string
    {
        $labels = [];
        foreach (MediaColumnReferenceCatalog::columns() as $column) {
            $key = Cast::toString($column['key'] ?? '');
            if (in_array($key, $keys, true)) {
                $labels[$key] = Cast::toString($column['label'] ?? $key);
            }
        }
        $labels = array_values(array_unique(array_values($labels)));
        $named = count($labels) <= 1
            ? ($labels[0] ?? 'a value')
            : implode(', ', array_slice($labels, 0, -1)) . (count($labels) > 2 ? ',' : '') . ' or ' . $labels[count($labels) - 1];

        return sprintf(
            'Tabularr is working out the %s of %s again, so the filter leaves %s out, because the value may change.',
            $named,
            CountFormatter::withNoun($count, 'file', 'files'),
            $count === 1 ? 'it' : 'them',
        );
    }

    /**
     * What a file waits for when it waits for any of `$keys`: a stamp below the latest version any of
     * them needs, or the read of the writer of its statistics tags when one of them waits for it.
     *
     * @param list<string> $keys
     * @return array{version: int, read: bool}|null
     */
    private static function anyOf(array $keys): ?array
    {
        $any = null;
        foreach ($keys as $key) {
            [$group, $field] = array_pad(explode('.', $key, 2), 2, '');
            $wait = self::of($group, $field);
            if ($wait !== null) {
                $any = ['version' => max($any['version'] ?? 0, $wait['version']), 'read' => ($any['read'] ?? false) || $wait['read']];
            }
        }

        return $any;
    }

    /** @param array{version: int, read: bool} $wait */
    private static function rowWaits(string $alias, array $wait): string
    {
        $terms = [];
        if ($wait['version'] > 0) {
            $terms[] = $alias . '.derivation_version < ' . $wait['version'];
        }
        if ($wait['read']) {
            $terms[] = $alias . '.waits_for_read = 1';
        }

        return '(' . implode(' OR ', $terms) . ')';
    }

    /** @param array{version: int, read: bool} $wait */
    private static function noneWaitSql(array $wait): string
    {
        $terms = [];
        if ($wait['version'] > 0) {
            $terms[] = 'NOT EXISTS (SELECT 1 FROM mediainfo_general_tracks WHERE derivation_version < ' . $wait['version'] . ')';
        }
        if ($wait['read']) {
            $terms[] = 'NOT EXISTS (SELECT 1 FROM mediainfo_general_tracks WHERE waits_for_read = 1)';
        }

        return '(' . implode(' AND ', $terms) . ')';
    }

    /**
     * The latest version that changed a column a calculated field reads, from the SQL the catalog
     * holds for it and, for a stored figure, from what the figure is worked out from, or 0 when it
     * reads none.
     */
    private static function calculatedVersion(string $group, string $field): int
    {
        $rows = CalculatedFieldCatalog::perFileRows($group, $field);
        $sql = implode(' ', [
            CalculatedFieldCatalog::expression($group, $field) ?? '',
            CalculatedFieldCatalog::valueRows($group, $field) ?? '',
            CalculatedFieldCatalog::storedFrom($group, $field) ?? '',
            $rows === null ? '' : $rows['from'] . ' ' . $rows['where'],
            ...array_map(static fn(string $derived): string => implode(' ', CalculatedFieldCatalog::materializationStatements($derived) ?? []), CalculatedFieldCatalog::derivedTablesFor($group, $field)),
        ]);
        $version = 0;
        foreach (MediaInfoDerivation::CHANGED as $changed => $tables) {
            foreach ($tables as $table => $columns) {
                $named = str_contains($sql, $table) || ($table === self::TABLES['general'] && str_contains($sql, 'mg.'));
                if ($named && array_any($columns, static fn(string $column): bool => preg_match('/\b' . preg_quote($column, '/') . '\b/', $sql) === 1)) {
                    $version = max($version, $changed);
                }
            }
        }

        return $version;
    }
}
