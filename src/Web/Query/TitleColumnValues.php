<?php

declare(strict_types=1);

namespace App\Web\Query;

use App\Connections\Registry\ConnectionInUseSql;
use App\Core\Database\SqlIdentifier;
use App\Core\Utils\Cast;
use App\Library\Identity\MediaItemKind;
use App\Library\Identity\SameIdentitySql;
use App\MediaInfo\VideoResolution;
use App\MediaTable\Fields\CalculatedFieldCatalog;
use App\MediaTable\Fields\MediaColumnReferenceCatalog;
use App\MediaTable\Fields\PageResolvedFields;
use App\MediaTable\Fields\TaskResultFields;
use App\MetadataProvider\Support\ShownTitleIdentity;

/**
 * The one value a column gives a title, which the Posters view sorts by.
 *
 * A column of the title has the title's own. A column of files or tracks has the value all the
 * title's counted files share, as their cells show it, and none where two differ or one has none.
 * Counted are the live files that carry the media: a movie's own, and an episode's or a track's.
 * A subtitle, an extra, and a picture are not. Size and duration are the title's total, and a date
 * a file was added or changed is the newest. A column that differs from file to file by nature has
 * no value at all, see {@see self::differsByNature()}.
 *
 * Nothing is stored. Each value is worked out when a sort asks, for every title at once and
 * whatever the filter. How many files of each title count is one table for every column, which
 * {@see countedFilesSql()} fills. The columns {@see isSlow()} names are read a part of the titles at
 * a time.
 */
final class TitleColumnValues
{
    /** The column that stands for the title, and sorts by its name. */
    public const string TITLE_COLUMN = 'file.filename';

    /** The columns whose value is the title's total, and the title's column that has it. */
    private const array TOTALS = [
        'file.file_size'    => 'calc_title.total_file_size',
        'general.file_size' => 'calc_title.total_file_size',
        'general.duration'  => 'calc_title.total_duration',
        'video.duration'    => 'calc_title.total_duration',
        'audio.duration'    => 'calc_title.total_duration',
    ];

    /** The placeholder for every item with its title, kind, and identity key, {@see SameIdentitySql::keyedItems()}. */
    private const string IDENTITY_ITEMS = '{{IDENTITY_ITEMS}}';

    /** The titles' own totals, read in one pass over their files. */
    private const array TITLE_TOTALS = [
        'calc_title.file_count' => 'SELECT i.media_title_id AS id, COUNT(1) AS v FROM media_files f CROSS JOIN media_items i ON i.id = f.media_item_id WHERE f.deleted_at IS NULL GROUP BY i.media_title_id',
        'calc_title.total_file_size' => 'SELECT i.media_title_id AS id, SUM(f.file_size) AS v FROM media_files f CROSS JOIN media_items i ON i.id = f.media_item_id WHERE f.deleted_at IS NULL GROUP BY i.media_title_id',
        // Two versions or two copies of a film count once and the parts of one add up, as the
        // column counts them. Each copy has an item of its own, so the longest video of each item
        // is taken again over the items of one identity key.
        'calc_title.total_duration' => 'SELECT y.t AS id, SUM(y.d) AS v FROM (SELECT k.title_id AS t, MAX(x.d) AS d'
            . ' FROM (SELECT f.media_item_id AS m, MAX(g.duration) AS d FROM mediainfo_general_tracks g'
            . ' CROSS JOIN media_files f ON f.id = g.media_file_id WHERE f.deleted_at IS NULL GROUP BY f.media_item_id) x'
            . ' CROSS JOIN ({{IDENTITY_ITEMS}}) k ON k.id = x.m WHERE k.extra_id IS NULL GROUP BY k.title_id, k.identity_key) y GROUP BY y.t',
    ];

    /** The other columns over a title's files, as an aggregate of its live files `f` and, where it reads one, of a file's track `g`. */
    private const array TITLE_AGGREGATES = [
        'calc_title.avg_file_size' => 'AVG(CASE WHEN {carries} THEN f.file_size END)',
        'calc_title.avg_duration' => 'AVG(CASE WHEN {carries} THEN g.duration END)',
        'calc_title.avg_bit_rate' => 'AVG(CASE WHEN {carries} THEN g.overall_bit_rate END)',
        'calc_title.distinct_extension_count' => 'COUNT(DISTINCT f.file_extension)',
        'calc_title.distinct_directory_count' => 'COUNT(DISTINCT f.directory)',
    ];

    /** The title's own columns that one row of a table holds, which need no file read. */
    private const array TITLE_ROWS = [
        'title.added_at' => 'SELECT id, added_at AS v FROM media_titles',
        'title.title_path' => 'SELECT id, title_path AS v FROM media_titles',
        'title.rating_imdb' => 'SELECT media_title_id AS id, rating_imdb AS v FROM media_title_details',
    ];

    /** The names a cell shows where the column holds ids, which are another connection's in another file. */
    private const array SHOWN_NAMES = [
        'mediamanager_file.custom_formats' => "(SELECT GROUP_CONCAT(sn.name, ', ' ORDER BY sl.position) FROM mediamanager_files sm"
            . ' JOIN mediamanager_file_custom_formats sl ON sl.mediamanager_file_id = sm.id JOIN mediamanager_custom_formats sn ON sn.id = sl.mediamanager_custom_format_id WHERE sm.media_file_id = mf.id'
            . ' AND +sm.connection_id IN ' . ConnectionInUseSql::IN_USE_IDS . ')',
    ];

    /** The groups every column of which is read for all titles in about a second. */
    private const array QUICK_GROUPS = ['title', 'file', 'release', 'music', 'video', 'audio', 'text'];

    /** The columns of those groups that are not. */
    private const array SLOW_OF_QUICK_GROUPS = ['video.encoded_library_settings'];

    /** The columns whose value is the newest of the counted files'. */
    private const array NEWEST = ['file.file_mtime', 'file.created_at', 'calc_file.added_at', 'mediamanager_file.remote_added_at'];

    /** The groups whose columns name one season, one episode or track, or a place of one file. */
    private const array GROUPS_BY_NATURE = ['volume', 'entry', 'calc_volume', 'calc_entry', 'mediamanager_entry', 'nfo_volume', 'nfo_entry'];

    /** The fields of such a group that say the same of every file of a title where they say it. */
    private const array SHARED_OF_GROUPS_BY_NATURE = ['mediamanager_entry.monitored', 'has_intro_marker', 'has_credits_marker', 'chapter_source'];

    /** The fields of the other groups that differ from file to file. */
    private const array FIELDS_BY_NATURE = [
        'file' => ['file_path', 'folder_name', 'folder_path'],
        'general' => ['title', 'frame_count', 'stream_size', 'header_size', 'data_size', 'footer_size', 'encoded_date', 'tagged_date', 'extra', 'misc'],
        'video' => ['title', 'frame_count', 'stream_size', 'encoded_date', 'tagged_date', 'extra', 'misc'],
        'audio' => ['unique_id', 'title', 'frame_count', 'sampling_count', 'stream_size', 'encoded_date', 'tagged_date', 'extra', 'misc'],
        'text' => ['unique_id', 'title', 'duration', 'frame_count', 'element_count', 'stream_size', 'bit_rate', 'extra', 'misc'],
        'music' => ['track_title', 'track_position', 'isrc', 'work', 'acoustid_id', 'musicbrainz_recording_id', 'musicbrainz_track_id', 'musicbrainz_work_id'],
        'mediamanager_file' => ['remote_file_id'],
        'calc_file' => ['duplicate_group_size', 'item_file_count', 'entry_count', 'version_count', 'part_number', 'video_filename', 'directory_file_count', 'directory_extension_count'],
        'calc_title' => ['file_size_deviation_pct'],
        'calc_general' => ['container_overhead_bytes'],
        'calc_video' => ['total_stream_size'],
        'calc_audio' => ['total_stream_size'],
        'calc_text' => ['total_stream_size'],
        'nfo_file' => ['file_name'],
        'release' => ['notes'],
        'people' => ['actor', 'director', 'writer', 'producer', 'composer', 'performer', 'conductor', 'lyricist', 'arranger', 'remixer', 'mixer', 'crew'],
        'calc_people' => ['credit_count', 'role_count'],
    ];

    /** The groups whose every column is the title's own, whichever file it is read for. */
    private const array TITLE_GROUPS = ['title', 'calc_title', 'mediamanager_title', 'nfo_title'];

    /** The track columns that read another of their track for the same thing in one spelling. */
    private const array TRACK_LANGUAGES = ['language', 'language_normalized'];

    /** Display types that compare as numbers rather than as text. */
    private const array NUMBERS = ['bytes', 'seconds', 'fps', 'unix_timestamp', 'ratio', 'bitrate', 'decimal', 'boolean', 'integer'];

    /**
     * Whether titles can be sorted by a column. A column worked out after the page is read, such as
     * Not Sent by Tabularr, holds in its statement only the keys it is worked out from, so no title
     * has a value of it.
     */
    public static function canSort(string $columnKey): bool
    {
        return $columnKey === self::TITLE_COLUMN
            || (self::column($columnKey) !== null && !PageResolvedFields::isKey($columnKey) && !self::differsByNature($columnKey));
    }

    /** Whether a column says something of one file, so that no title has one value of it. */
    public static function differsByNature(string $columnKey): bool
    {
        [$group, $field] = self::parts($columnKey);
        if (TaskResultFields::fieldOfKey($columnKey) !== null) {
            return true;
        }
        $oneEntry = in_array($group, self::GROUPS_BY_NATURE, true) || preg_match('/_(volume|entry|match)$/D', $group) === 1;
        if ($oneEntry) {
            return !in_array($columnKey, self::SHARED_OF_GROUPS_BY_NATURE, true) && !in_array($field, self::SHARED_OF_GROUPS_BY_NATURE, true);
        }
        if (str_ends_with($group, '_file') && $field === 'remote_id') {
            return true;
        }

        return in_array($field, self::FIELDS_BY_NATURE[$group] ?? [], true);
    }

    /** Whether the column's values compare as numbers. */
    public static function isNumber(string $columnKey): bool
    {
        $column = self::column(self::TOTALS[$columnKey] ?? $columnKey);

        return $columnKey === 'video.resolution' || in_array(self::displayType($column ?? []), self::NUMBERS, true);
    }

    /**
     * Whether a column's values take long enough to read for all titles that a request prepares them
     * in steps, see {@see TitleSortValues}. The others are read by the request that sorts by them.
     */
    public static function isSlow(string $columnKey): bool
    {
        $columnKey = self::TOTALS[$columnKey] ?? $columnKey;
        if ($columnKey === self::TITLE_COLUMN || isset(self::TITLE_TOTALS[$columnKey])) {
            return false;
        }
        $group = self::parts($columnKey)[0];

        return !self::isTitleColumn($group) && (!in_array($group, self::QUICK_GROUPS, true) || in_array($columnKey, self::SLOW_OF_QUICK_GROUPS, true));
    }

    /** A SELECT of each title's `id` and value `v` that reads one row of a title, or null for another column. */
    public static function rowsSql(string $columnKey): ?string
    {
        return self::titleRows()[$columnKey] ?? null;
    }

    /**
     * {@see TITLE_ROWS} and the Year, which reads the year a person sees through
     * {@see ShownTitleIdentity}.
     *
     * @return array<string, string>
     */
    private static function titleRows(): array
    {
        return ['title.release_year' => 'SELECT mt.id AS id, ' . ShownTitleIdentity::titleYearSql() . ' AS v FROM media_titles mt', ...self::TITLE_ROWS];
    }

    /**
     * A SELECT of each title's id `t` and how many of its files count `n`.
     *
     * @param array{int, int}|null $titles the ids after the first and up to the second, or every title
     */
    public static function countedFilesSql(?array $titles = null): string
    {
        // All titles read the files once, and some of them seek their own.
        $from = $titles === null
            ? 'media_files f CROSS JOIN media_items i ON i.id = f.media_item_id'
            : 'media_items i CROSS JOIN media_files f ON f.media_item_id = i.id';

        return 'SELECT i.media_title_id AS t, COUNT(1) AS n FROM ' . $from
            . ' WHERE f.deleted_at IS NULL AND ' . self::countedSql('f', 'i') . self::ofTitlesSql(' AND ', 'i', $titles) . ' GROUP BY i.media_title_id';
    }

    /** What a column's value of several files is the total of, `size` or `duration`, or null for another column. */
    public static function totalOf(string $columnKey): ?string
    {
        return match (self::TOTALS[$columnKey] ?? '') {
            'calc_title.total_file_size' => 'size',
            'calc_title.total_duration' => 'duration',
            default => null,
        };
    }

    /** The title's own column whose value a column gives a title, or the column itself. */
    public static function titleColumnOf(string $columnKey): string
    {
        return self::TOTALS[$columnKey] ?? $columnKey;
    }

    /** Whether a column's value of several files is the newest of theirs. */
    public static function isNewest(string $columnKey): bool
    {
        return in_array($columnKey, self::NEWEST, true);
    }

    /** Whether a column is of a file's tracks, whose cell joins them. */
    public static function isTrackColumn(string $columnKey): bool
    {
        return in_array(self::parts($columnKey)[0], ['video', 'audio', 'text'], true) && self::totalOf($columnKey) === null;
    }

    /** A column's projection of a file `mf`, as `expression AS name`. */
    public static function fileSelectSql(string $columnKey): string
    {
        return isset(self::SHOWN_NAMES[$columnKey])
            ? self::SHOWN_NAMES[$columnKey] . ' AS ' . self::projectedName(self::column($columnKey) ?? [])
            : implode(', ', MediaColumnReferenceCatalog::sqlSelectExpressionsForKeys([$columnKey]));
    }

    /** A projected value of `p` as it compares. */
    public static function fileValueSql(string $columnKey): string
    {
        return self::normalized(self::column($columnKey) ?? []);
    }

    /**
     * The condition that a video's line is its title's own rather than an extra's: a line of its
     * episodes or tracks, a film's line, or a line nothing identified in a title none of whose lines
     * links an episode or a track yet. A link names its title, so the title is asked with one seek of
     * `idx_media_entry_items_title`, where a walk of the title's lines would read all of them again for
     * each of them.
     */
    public static function ownItemSql(string $item): string
    {
        return "({$item}.kind = '" . MediaItemKind::MEDIA . "'"
            . " AND (EXISTS (SELECT 1 FROM media_entry_items l WHERE l.media_item_id = {$item}.id)"
            . " OR NOT EXISTS (SELECT 1 FROM media_entry_items e WHERE e.media_title_id = {$item}.media_title_id)))";
    }

    /**
     * A SELECT of each file `f`, its value `v` of a track column, its tracks' values in order as the
     * cell joins them, and what that sorts by `o`. The tracks are read once in their index's order,
     * because a subquery a file costs three times as much, and a sort of each file's tracks a
     * quarter more.
     *
     * @param string $where the tracks `k` to read, led by ` WHERE `, or "" for every one
     */
    public static function tracksSql(string $columnKey, string $where = ''): string
    {
        [$group, $field] = self::parts($columnKey);
        $column = self::column($columnKey) ?? [];
        $table = MediaColumnReferenceCatalog::fieldTable($group, $field === 'resolution' ? 'width' : $field);
        [$value, $first] = self::trackValue($group, $field, $column);
        $scope = MediaColumnReferenceCatalog::trackRowCondition($group, 'k');
        $where = $scope === '' ? $where : ($where === '' ? ' WHERE ' . substr($scope, strlen(' AND ')) : $where . $scope);
        $tracks = "SELECT k.media_file_id AS f, GROUP_CONCAT({$value}, ' | ' ORDER BY COALESCE(k.stream_order, k.id), k.id) AS v, {$first} AS o FROM {$table} k{$where} GROUP BY k.media_file_id";
        // Joined numbers sort by the first, because text sorts "10" before "6".
        $sorted = match (true) {
            $first !== 'NULL' => 'q.o',
            in_array(self::displayType($column), self::NUMBERS, true) => 'CAST(q.v AS REAL)',
            default => 'q.v',
        };

        return 'SELECT q.f AS f, q.v AS v, ' . $sorted . ' AS o FROM (' . $tracks . ') q';
    }

    /**
     * A SELECT of each title's `id` and value `v`, a title with no value left out or NULL. Null for
     * a column no title has one value of.
     *
     * @param string $countedTable the table {@see countedFilesSql()} filled, keyed by `t`, or that SELECT in parentheses
     * @param array{int, int}|null $titles the ids after the first and up to the second, or every title
     */
    public static function sql(string $columnKey, string $countedTable, ?array $titles = null): ?string
    {
        $columnKey = self::TOTALS[$columnKey] ?? $columnKey;
        $column = self::column($columnKey);
        if ($column === null || self::differsByNature($columnKey)) {
            return null;
        }
        $group = self::parts($columnKey)[0];

        return match (true) {
            isset(self::TITLE_TOTALS[$columnKey]) => str_replace(self::IDENTITY_ITEMS, SameIdentitySql::keyedItems()->sql, self::TITLE_TOTALS[$columnKey]),
            isset(self::TITLE_AGGREGATES[$columnKey]) => self::titleAggregateSql(self::TITLE_AGGREGATES[$columnKey]),
            isset(self::titleRows()[$columnKey]) => self::titleRows()[$columnKey],
            in_array($columnKey, self::NEWEST, true) => 'SELECT t AS id, MAX(v) AS v FROM (' . self::perFileSql($columnKey, $column, $titles) . ') GROUP BY t',
            self::isTitleColumn($group) => self::perTitleSql($columnKey, $column, $titles),
            in_array($group, ['video', 'audio', 'text'], true) => self::sharedSql(self::perFileTracksSql($columnKey, $titles), $countedTable),
            default => self::sharedSql(self::perFileSql($columnKey, $column, $titles), $countedTable),
        };
    }

    private static function titleAggregateSql(string $aggregate): string
    {
        $files = str_contains($aggregate, ' g.') ? 'mediainfo_general_tracks g CROSS JOIN media_files f ON f.id = g.media_file_id' : 'media_files f';

        return 'SELECT i.media_title_id AS id, ' . strtr($aggregate, ['{carries}' => CalculatedFieldCatalog::carriesMediaSql('f')]) . ' AS v FROM ' . $files
            . ' CROSS JOIN media_items i ON i.id = f.media_item_id WHERE f.deleted_at IS NULL GROUP BY i.media_title_id';
    }

    /**
     * The value all the counted files of each title share. A file no value was read for leaves the
     * title one short of its counted files.
     *
     * @param string $perFile a SELECT of the title `t`, the value `v`, and the value it sorts by `o`
     */
    private static function sharedSql(string $perFile, string $countedTable): string
    {
        return 'SELECT s.t AS id, CASE WHEN s.c = n.n AND s.a = s.b THEN s.o END AS v'
            . ' FROM (SELECT t, COUNT(v) AS c, MIN(v) AS a, MAX(v) AS b, MIN(o) AS o FROM (' . $perFile . ') GROUP BY t) s'
            . ' JOIN ' . $countedTable . ' n ON n.t = s.t';
    }

    /**
     * Each counted file's value of a track column.
     *
     * @param array{int, int}|null $titles
     */
    private static function perFileTracksSql(string $columnKey, ?array $titles): string
    {
        $where = $titles === null ? '' : ' WHERE k.media_file_id IN (SELECT kf.id FROM media_files kf JOIN media_items ki ON ki.id = kf.media_item_id' . self::ofTitlesSql(' WHERE ', 'ki', $titles) . ')';

        return 'SELECT i.media_title_id AS t, r.v AS v, r.o AS o FROM (' . self::tracksSql($columnKey, $where) . ') r'
            . ' CROSS JOIN media_files f ON f.id = r.f CROSS JOIN media_items i ON i.id = f.media_item_id'
            . ' WHERE f.deleted_at IS NULL AND ' . self::countedSql('f', 'i');
    }

    /**
     * What one track's cell shows, and the aggregate a file's tracks sort by, 'NULL' where that is
     * the joined text itself.
     *
     * @param array<string, mixed> $column
     * @return array{string, string}
     */
    private static function trackValue(string $group, string $field, array $column): array
    {
        $read = static fn(string $name): string => MediaColumnReferenceCatalog::fieldValueSql($group, $name, 'k.' . SqlIdentifier::quote(MediaColumnReferenceCatalog::physicalColumn($group, $name)));
        $text = static fn(string $sql): string => "NULLIF(TRIM(CAST({$sql} AS TEXT)), '')";
        if ($group === 'video' && $field === 'resolution') {
            // Two sizes of one label, such as 1920 by 1080 and 1920 by 804, show the same.
            $label = VideoResolution::labelSql($read('width'), $read('height'), $read('frame_rate'));

            return [$label, 'MAX(COALESCE(' . $read('width') . ', 0) * 100000 + COALESCE(' . $read('height') . ', 0))'];
        }
        if (in_array($field, self::TRACK_LANGUAGES, true)) {
            return ['COALESCE(' . $text($read('language_normalized')) . ', ' . $text($read('language')) . ')', 'NULL'];
        }
        if (self::displayType($column) === 'fps') {
            return ["NULLIF(CAST(ROUND({$read($field)}, 3) AS TEXT), '0.0')", 'NULL'];
        }

        return [$text($read($field)), 'NULL'];
    }

    /**
     * Each counted file's value of a column of the file.
     *
     * @param array<string, mixed> $column
     * @param array{int, int}|null $titles
     */
    private static function perFileSql(string $columnKey, array $column, ?array $titles): string
    {
        $value = self::normalized($column);
        $files = 'mf.deleted_at IS NULL';
        if ($titles !== null) {
            // The plus keeps the seek on the items, where an index of live files reads them all.
            $files = '+mf.deleted_at IS NULL AND mf.media_item_id IN (SELECT fi.id FROM media_items fi' . self::ofTitlesSql(' WHERE ', 'fi', $titles) . ')';
        }

        return 'SELECT t, v, v AS o FROM (SELECT i.media_title_id AS t, ' . $value . ' AS v FROM (' . self::projectionSql($columnKey, $files) . ') p'
            . ' CROSS JOIN media_items i ON i.id = p.item_id WHERE ' . self::countedSql('p', 'i') . ')';
    }

    /**
     * Each title's own value, read for one of its live files.
     *
     * @param array<string, mixed> $column
     * @param array{int, int}|null $titles
     */
    private static function perTitleSql(string $columnKey, array $column, ?array $titles): string
    {
        $one = 'mf.id IN (SELECT MIN(f.id) FROM media_files f JOIN media_items i ON i.id = f.media_item_id WHERE f.deleted_at IS NULL' . self::ofTitlesSql(' AND ', 'i', $titles) . ' GROUP BY i.media_title_id)';

        return 'SELECT i.media_title_id AS id, ' . self::normalized($column) . ' AS v FROM (' . self::projectionSql($columnKey, $one) . ') p'
            . ' JOIN media_items i ON i.id = p.item_id';
    }

    /** The table's own projection of a column, for the files a condition names. */
    private static function projectionSql(string $columnKey, string $where): string
    {
        $joins = MediaTableJoins::buildJoinSql(MediaTableJoins::resolveTreeDependencies([$columnKey]));

        return 'SELECT mf.media_item_id AS item_id, mf.file_extension AS file_extension, ' . self::fileSelectSql($columnKey)
            . ' FROM media_files mf ' . $joins . ' WHERE ' . $where;
    }

    /** @param array<string, mixed> $column */
    private static function projectedName(array $column): string
    {
        return SqlIdentifier::quote(Cast::toString($column['row_key'] ?? ''))->quoted;
    }

    /**
     * A projected value as it compares: a number, or the text, and NULL for none.
     *
     * @param array<string, mixed> $column
     */
    private static function normalized(array $column): string
    {
        $name = 'p.' . self::projectedName($column);
        // An empty list is a column's way to hold none.
        $text = "NULLIF(NULLIF(TRIM(CAST({$name} AS TEXT)), ''), '[]')";

        return in_array(self::displayType($column), self::NUMBERS, true) ? "CAST({$text} AS REAL)" : $text;
    }

    /**
     * The files that count: carrying media, and the title's own rather than an extra. A movie's file
     * is on the title's item, an episode's or a track's on its entry's, and a companion that names
     * none carries no media. A file on an item of its own counts where the title has no entry.
     */
    private static function countedSql(string $file, string $item): string
    {
        return CalculatedFieldCatalog::carriesMediaSql($file) . ' AND ' . self::ownItemSql($item);
    }

    /**
     * The condition that keeps the items of some titles, led by `$before`, or "" for every title.
     *
     * @param array{int, int}|null $titles
     */
    private static function ofTitlesSql(string $before, string $item, ?array $titles): string
    {
        return $titles === null ? '' : "{$before}{$item}.media_title_id > {$titles[0]} AND {$item}.media_title_id <= {$titles[1]}";
    }

    private static function isTitleColumn(string $group): bool
    {
        return in_array($group, self::TITLE_GROUPS, true) || str_ends_with($group, '_title');
    }

    /** @return array{string, string} */
    private static function parts(string $columnKey): array
    {
        $parts = explode('.', $columnKey, 2);

        return [$parts[0], $parts[1] ?? ''];
    }

    /** @return array<string, mixed>|null */
    private static function column(string $columnKey): ?array
    {
        return MediaColumnReferenceCatalog::columns()[$columnKey] ?? null;
    }

    /** @param array<string, mixed> $column */
    private static function displayType(array $column): string
    {
        return Cast::toString(((array) ($column['display'] ?? []))['type'] ?? 'text');
    }
}
