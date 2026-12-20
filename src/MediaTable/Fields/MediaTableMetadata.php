<?php

declare(strict_types=1);

namespace App\MediaTable\Fields;

use App\Connections\Registry\ConnectionTypeCatalog;
use App\Core\RowReference;
use App\Core\Utils\Cast;
use App\Core\Utils\NameMark;
use App\Core\ValueCatalog;
use App\MediaInfo\VideoResolution;
use App\MediaServer\Support\MediaServerColumnGroups;
use App\MetadataProvider\Details\LinkSite;
use App\MetadataProvider\Models\FinaleType;
use App\MetadataProvider\Models\SeriesType;
use App\MetadataProvider\Models\TvdbSeasonType;
use App\MetadataProvider\Support\MetadataProviderColumnGroups;
use App\MetadataProvider\Support\MetadataProviderDetailFields;
use App\Nfo\Source\NfoColumnGroups;

/**
 * @phpstan-type FilterGroup = array{label: string, fields: array<string, array<string, mixed>>, multi_track?: bool, calculated?: bool}
 */
class MediaTableMetadata
{
    /**
     * Memoized {@see masterFilterCatalog()}, a pure fold over compile-time declarations
     * like {@see MediaColumnReferenceCatalog::columns()}. That docblock says why the memo
     * is safe to hold for the whole process.
     *
     * @var array<string, FilterGroup>|null
     */
    private static ?array $masterFilterCatalogMemo = null;

    /**
     * Memoized {@see filterFields()}. `FieldComparisonCatalog::field()` reads it once per
     * field, so an unmemoized build costs 42 ms per `filterBuilderCatalog()` call.
     *
     * @var array<string, array<string, mixed>>|null
     */
    private static ?array $filterFieldsMemo = null;

    /**
     * Memoized {@see filterBuilderCatalog()}. It holds the static catalog only.
     * Connection availability is attached per request by `FilterVocabularyProvider`.
     *
     * @var array<int, array<string, mixed>>|null
     */
    private static ?array $filterBuilderCatalogMemo = null;

    /**
     * Memoized sort-key index for {@see normalizeSortKey()}: every accepted `sort_key`,
     * plus every column key that maps onto one. Built from {@see columns()}.
     *
     * @var array<string, string>|null
     */
    private static ?array $sortKeyIndexMemo = null;

    /**
     * The names the builders' source lists give a source in place of its catalog label, as
     * `SOURCE_MENU_LABELS` in `source-options.js` holds them, so the words of a rule outside
     * a builder name a source as the builder does.
     */
    public const array BUILDER_SOURCE_NAMES = [
        'release' => 'Release Info',
        'text'    => 'Subtitle',
    ];

    /** The names a Yes or No field's value list gives its stored 1 and 0. */
    public const array YES_NO_NAMES = ['1' => 'Yes', '0' => 'No'];

    public const string DEFAULT_COLUMN_PRESET_ID = 'default';
    public const string DEFAULT_FILTER_PRESET_ID = 'default';
    public const string SHOW_ALL_FILTER_PRESET_ID = '__none__';
    public const string SIMPLE_COLUMN_PRESET_ID = '__none__';

    /** The built-in column presets and their names, which no row of `ui_presets` holds. */
    public const array BUILT_IN_COLUMN_PRESETS = [
        self::SIMPLE_COLUMN_PRESET_ID => 'Built-In Columns',
    ];

    /**
     * Fixed row height (px) of the media table's canvas grid.
     *
     * It is the one authority for the row height, read by three layers:
     *
     *   - CSS injects it as --table-row-height in layout.php's <style> block.
     *   - HTML emits it as data-row-height on the virtual-table-shell <div>.
     *   - JS reads data-row-height as the grid is built, in media-grid.js.
     *
     * Changing this constant keeps the CSS, the JS and the grid's geometry in step. Nothing
     * else hard-codes 36.
     */
    public const int VIRTUAL_SCROLL_ROW_HEIGHT_PX = 36;

    /**
     * The rows in one block the media grid fetches, which is a page of the table's query.
     * The grid measured its frames at 200, the old rows per page default.
     */
    public const int GRID_BLOCK_ROWS = 200;

    /** @return array<string, array<string, mixed>> */
    public static function columns(): array
    {
        return MediaColumnReferenceCatalog::columns();
    }

    /**
     * Filter fields that still validate and still compile (a saved preset keeps working)
     * but are flagged `hidden` for the builder menus. Two reasons a field lands here:
     *
     *  - Superseded: the title-grain people fields were replaced by the `people` group,
     *    whose EXISTS spans album- and track-level credits. Movies and series carry no
     *    entry-level credits, so the two match the same rows.
     *  - Owner-hidden: `title.artist` is the merged album artist. It reads oddly beside
     *    the other Title fields now that people credits live in their own source, so it
     *    is out of the menus pending a decision on where an album artist belongs. The
     *    three per-source claims stay visible (mediamanager_title.artist_title,
     *    plex_title.artist_title, music.album_performer).
     *
     * They stay in the catalog rather than being deleted, so an existing rule can still
     * resolve its label, type and operator list. Un-hiding one is a one-line change.
     *
     * @var string[]
     */
    private const array BUILDER_HIDDEN_FIELDS = [
        'title.artist',
        'title.person',
        'title.actors',
        'title.directors',
        'title.writers',
        'title.producers',
        // Worked out after the page is read, so no filter can read them. See PageResolvedFields.
        ...PlexNotSentFields::KEYS,
        PageResolvedFields::EPISODE_ORDER,
    ];

    // -------------------------------------------------------------------------
    // Filter field master catalog
    // -------------------------------------------------------------------------

    /**
     * Master filter field catalog, keyed source.field, holding one metadata entry each.
     * value_type: free | enum | id_map | name_map | bool_select | static_enum
     * type:       text | integer | decimal | bytes | seconds | bitrate | unix_timestamp | boolean | id_map | name_map
     *
     * @return array<string, array<string, mixed>>
     */
    public static function filterFields(): array
    {
        if (self::$filterFieldsMemo !== null) {
            return self::$filterFieldsMemo;
        }

        $out = [];
        foreach (self::masterFilterCatalog() as $source => $group) {
            foreach ($group['fields'] as $fieldName => $meta) {
                $key = $source . '.' . $fieldName;
                $out[$key] = array_merge(['key' => $key, 'source' => $source, 'field' => $fieldName], $meta);
            }
        }
        self::$filterFieldsMemo = $out;
        return $out;
    }

    /**
     * Returns every source and field label, the names of a field's codes, and what names the ids
     * of a field that holds ids, without the other builder metadata. A source takes the name
     * the builders' source lists show, {@see BUILDER_SOURCE_NAMES}, because these labels word a
     * rule outside a builder, in a filter chip and under a rule, and a Yes or No field names its
     * stored 1 and 0 Yes and No, as its value list in the builders does.
     *
     * @return list<array{group: string, label: string, multi_track: bool, fields: list<array{field: string, label: string, value_labels?: mixed, lookup_type?: mixed, gone_label?: mixed}>}>
     */
    public static function conditionLabels(): array
    {
        $labels = [];
        foreach (self::masterFilterCatalog() as $source => $group) {
            $fields = [];
            foreach ($group['fields'] as $field => $meta) {
                $fields[] = ['field' => $field, 'label' => Cast::toString($meta['label'] ?? '')]
                    + (isset($meta['value_labels']) ? ['value_labels' => $meta['value_labels']] : [])
                    + (($meta['value_type'] ?? '') === 'bool_select' ? ['value_labels' => self::YES_NO_NAMES] : [])
                    + (isset($meta['gone_label']) ? ['lookup_type' => $meta['lookup_type'] ?? '', 'gone_label' => $meta['gone_label']] : []);
            }
            $labels[] = ['group' => $source, 'label' => self::BUILDER_SOURCE_NAMES[$source] ?? $group['label'], 'multi_track' => $group['multi_track'] ?? false, 'fields' => $fields];
        }
        return $labels;
    }

    /**
     * Grouped catalog for the filter builder UI (like columnBuilderGroups).
     * Returns array of group objects each with 'group', 'label', 'multi_track', 'fields'.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function filterBuilderCatalog(): array
    {
        if (self::$filterBuilderCatalogMemo !== null) {
            return self::$filterBuilderCatalogMemo;
        }

        $catalog = self::masterFilterCatalog();

        // A field offers field mode only when another visible field shares its domain.
        // Without one the comparison picker would open on an empty list.
        $comparisons = [];
        $visibleByDomain = [];
        foreach ($catalog as $source => $group) {
            foreach (array_keys($group['fields']) as $fieldName) {
                $key = $source . '.' . $fieldName;
                $comparison = FieldComparisonCatalog::field($source, $fieldName);
                if ($comparison === null) {
                    continue;
                }
                $comparisons[$key] = $comparison;
                if (!in_array($key, self::BUILDER_HIDDEN_FIELDS, true)) {
                    $visibleByDomain[$comparison['domain']] = ($visibleByDomain[$comparison['domain']] ?? 0) + 1;
                }
            }
        }

        $out = [];
        foreach ($catalog as $source => $group) {
            $fields = [];
            foreach ($group['fields'] as $fieldName => $meta) {
                $key = $source . '.' . $fieldName;
                $entry = array_merge(['key' => $key, 'field' => $fieldName], $meta);
                $hidden = in_array($key, self::BUILDER_HIDDEN_FIELDS, true);
                $comparison = $comparisons[$key] ?? null;
                if ($comparison !== null && ($visibleByDomain[$comparison['domain']] ?? 0) - ($hidden ? 0 : 1) > 0) {
                    $entry['comparison'] = $comparison;
                }
                if ($hidden) {
                    $entry['hidden'] = true;
                }
                $number = NumberColumns::describe($fieldName, Cast::toString($meta['type'] ?? ''));
                if ($number !== null) {
                    $entry['number'] = $number;
                }
                $fields[] = $entry;
            }
            $out[] = [
                'group'       => $source,
                'label'       => $group['label'],
                'multi_track' => $group['multi_track'] ?? false,
                // Drives the builders' nested source menu: every group flagged here is
                // rendered as a child of one "Calculated" parent entry instead of a
                // top-level option (see fbBuildSourceOptions in filter-builder.js).
                'calculated'  => $group['calculated'] ?? false,
                'fields'      => $fields,
            ];
        }
        self::$filterBuilderCatalogMemo = $out;
        return $out;
    }

    /**
     * Returns true if the given source.field is enum-eligible (safe to run
     * a SELECT DISTINCT query on) from the filter catalog.
     */
    public static function isEnumFilterField(string $source, string $field): bool
    {
        $catalog = self::masterFilterCatalog();
        $fieldMeta = $catalog[$source]['fields'][$field] ?? null;
        if ($fieldMeta === null) {
            return false;
        }
        return ($fieldMeta['value_type'] ?? '') === 'enum';
    }

    /**
     * Returns true when the given source.field is a lookup field, meaning a library, a
     * Servarr tag or a custom format. Their suggestions come from the cached lookup pool
     * in `filter_lookup_data` rather than from the distinct-values endpoint, which would
     * return raw numeric ids or JSON id-array strings. A caller uses this to reject such
     * a field at the distinct-values boundary.
     */
    public static function isLookupFilterField(string $source, string $field): bool
    {
        $catalog = self::masterFilterCatalog();
        $fieldMeta = $catalog[$source]['fields'][$field] ?? null;
        if ($fieldMeta === null) {
            return false;
        }
        return in_array($fieldMeta['value_type'] ?? '', ['id_map', 'name_map'], true);
    }

    /**
     * True for a field whose values are file extensions, which is a field naming the extension
     * catalog. A rule on one may name an `@group`, and {@see \App\Web\Services\MediaFilterRuleResolver}
     * expands it to the group's extensions when the query runs.
     */
    public static function isExtensionFilterField(string $source, string $field): bool
    {
        $fieldMeta = self::masterFilterCatalog()[$source]['fields'][$field] ?? null;

        return ($fieldMeta['suggest'] ?? null) === ValueCatalog::Extension->value;
    }

    /** True for a source whose rows are a file's tracks, which a rule can pin to one position. */
    public static function isMultiTrackSource(string $source): bool
    {
        return (self::masterFilterCatalog()[$source]['multi_track'] ?? false) === true;
    }

    /**
     * Returns the complete set of allowed source+field pairs as a flat set
     * for query-builder security validation.
     *
     * @return array<string, list<int|string>>  one list of allowed field names per source
     */
    public static function allowedFilterFields(): array
    {
        $out = [];
        foreach (self::masterFilterCatalog() as $source => $group) {
            // A field with no operators is a column alone, such as Not Sent by Tabularr, which is
            // filled after the page is read, so no filter, rule, or value list may name it.
            $out[$source] = array_keys(array_filter($group['fields'], static fn(array $meta): bool => ($meta['operators'] ?? []) !== []));
        }
        return $out;
    }

    // -------------------------------------------------------------------------
    // Master catalog definition
    // -------------------------------------------------------------------------

    /**
     * The filter-field master catalog. Like {@see MediaColumnReferenceCatalog::columns()}
     * this is a pure fold over compile-time declarations, and it is the root every public
     * method above reads, including the per-field predicates isEnumFilterField() and
     * isLookupFilterField(), which the filter compiler calls once per rule and which each
     * rebuild all 400 fields to answer one lookup at 0.5 ms a call. It is memoized for the
     * process, and {@see \Tests\PHPStan\Rules\ConstantFoldedCatalogMustStayPureRule} keeps the
     * purity honest.
     *
     * @return array<string, FilterGroup>
     */
    private static function masterFilterCatalog(): array
    {
        if (self::$masterFilterCatalogMemo !== null) {
            return self::$masterFilterCatalogMemo;
        }

        // Operator sets
        $textOps = ['eq', 'neq', 'contains', 'not_contains', 'starts_with', 'ends_with', 'is_null', 'is_not_null'];
        $numOps = ['eq', 'neq', 'gt', 'gte', 'lt', 'lte', 'is_null', 'is_not_null'];
        $enumOps = ['eq', 'neq', 'is_null', 'is_not_null'];
        $enumText = array_merge($enumOps, ['contains', 'not_contains']);
        // A Yes or No field takes `≠`, so `Forced ≠ Yes` finds a track whose Forced value is
        // No or empty in one rule, where `= No` leaves the empty ones out.
        $boolOps = ['eq', 'neq', 'is_null', 'is_not_null'];
        $idMapOps = ['eq', 'neq', 'is_null', 'is_not_null'];
        // A number with known values, such as a bit depth or a channel count, takes the numeric
        // operators, which already hold the equality and null ones, so its menu lists each
        // operator once and in the order of every other number.
        $numEnum = $numOps;

        // Shorthand helpers
        $t = static fn(string $l): array => ['type' => 'text', 'value_type' => 'free', 'operators' => $textOps, 'label' => $l];
        $te = static fn(string $l): array => ['type' => 'text', 'value_type' => 'enum', 'operators' => $enumText, 'label' => $l];
        $e = static fn(string $l): array => ['type' => 'text', 'value_type' => 'enum', 'operators' => $enumOps, 'label' => $l];
        $n = static fn(string $l): array => ['type' => 'integer', 'value_type' => 'free', 'operators' => $numOps, 'label' => $l];
        $ne = static fn(string $l): array => ['type' => 'integer', 'value_type' => 'enum', 'operators' => $numEnum, 'label' => $l];
        // A year is a number that a rule may also count back from this year, as `5 years ago`, which
        // FilterValueParser::relativeYear() reads, so a filter of recent years moves with the date.
        $yr = static fn(string $l): array => $n($l) + ['year' => true];
        $by = static fn(string $l): array => ['type' => 'bytes', 'value_type' => 'free', 'operators' => $numOps, 'label' => $l];
        $sc = static fn(string $l): array => ['type' => 'seconds', 'value_type' => 'free', 'operators' => $numOps, 'label' => $l];
        $mn = static fn(string $l): array => ['type' => 'minutes', 'value_type' => 'free', 'operators' => $numOps, 'label' => $l];
        $br = static fn(string $l): array => ['type' => 'bitrate', 'value_type' => 'free', 'operators' => $numOps, 'label' => $l];
        $fp = static fn(string $l): array => ['type' => 'fps', 'value_type' => 'free', 'operators' => $numOps, 'label' => $l];
        $rt = static fn(string $l): array => ['type' => 'ratio', 'value_type' => 'free', 'operators' => $numOps, 'label' => $l];
        $dc = static fn(string $l): array => ['type' => 'decimal', 'value_type' => 'free', 'operators' => $numOps, 'label' => $l];
        // $ts is a timestamp field whose column stores a 'YYYY-MM-DD HH:MM:SS' or ISO-8601
        // TEXT value, which is the common case. A range filter converts it to a unix epoch
        // with strftime before comparing. See FilterValueConditions::buildColumnCondition().
        // A raw CAST(<text> AS REAL) yields the year, so every gt and lt compare is false.
        $ts = static fn(string $l): array => ['type' => 'unix_timestamp', 'value_type' => 'free', 'operators' => $numOps, 'label' => $l];
        // $tse is a timestamp field whose column already stores an INTEGER unix epoch, such
        // as file.file_mtime and title.added_at. `epoch_stored` tells the filter builder to
        // compare the column directly rather than wrapping it in strftime.
        $tse = static fn(string $l): array => ['type' => 'unix_timestamp', 'value_type' => 'free', 'operators' => $numOps, 'label' => $l, 'epoch_stored' => true];
        // DbClock writers store canonical naive UTC, so text order and equality compare instants.
        $tsc = static fn(string $l): array => $ts($l) + ['datetime_canonical' => true];
        // A release date is a calendar day, shown as its first ten characters whatever time a
        // service sent with it, so a day compares by that text in no time zone.
        $tsd = static fn(string $l): array => $ts($l) + ['calendar_day' => true];
        $bo = static fn(string $l): array => ['type' => 'boolean', 'value_type' => 'bool_select', 'operators' => $boolOps, 'label' => $l];
        $fn = static fn(string $l): array => ['type' => 'filename', 'value_type' => 'free', 'operators' => $textOps, 'label' => $l];
        $im = static fn(string $l, string $lk, string $gone): array => ['type' => 'id_map', 'value_type' => 'id_map', 'operators' => $idMapOps, 'label' => $l, 'lookup_type' => $lk, 'gone_label' => $gone];
        // A name-valued lookup, for tags and custom formats. The rule value is the name
        // rather than the remote Servarr id, because ids are namespaced per instance type
        // and collide across Radarr and Sonarr. The dropdown still comes from $lk, and the
        // tokens carry names. See MediaFilterRuleResolver.
        $nm = static fn(string $l, string $lk): array => ['type' => 'name_map', 'value_type' => 'name_map', 'operators' => $idMapOps, 'label' => $l, 'lookup_type' => $lk];
        // A derived column holding the resolution label from width and height. Its values
        // are static, so it needs no DB query.
        $rs = static fn(string $l): array => ['type' => 'resolution', 'value_type' => 'static_enum', 'operators' => $enumOps, 'label' => $l, 'static_values' => VideoResolution::LABELS];
        // A derived presence column, reading "linked" against "missing" or "analyzed"
        // against "missing". FilterConditionBuilder compiles it to an EXISTS or NOT EXISTS
        // over the satellite table, which matches the library-health tooltip's coverage
        // counts. `presence_kind` names the variant so the builder picks the right
        // correlated subquery. The operators mirror $enumOps above and are inlined,
        // because a `static` closure cannot capture an enclosing-scope variable.
        $pr = static function (string $l, string $kind, array $values): array {
            return ['type' => 'presence', 'value_type' => 'static_enum', 'operators' => ['eq', 'neq', 'is_null', 'is_not_null'], 'label' => $l, 'static_values' => $values, 'presence_kind' => $kind];
        };
        // A numeric id field: the integer type with eq and neq only, and no range
        // operators.
        $ni = static fn(string $l): array => ['type' => 'integer', 'value_type' => 'enum', 'operators' => $enumOps, 'label' => $l];
        // $idt is an external identifier, a MusicBrainz GUID or a Servarr foreign id,
        // filtered as free text with the equality and null operators only. value_type is
        // 'free' rather than 'enum', so the builder shows a plain input rather than a
        // distinct-values dropdown of thousands of opaque GUIDs.
        $idt = static fn(string $l): array => ['type' => 'text', 'value_type' => 'free', 'operators' => $idMapOps, 'label' => $l];
        // $idn is $idt for an identifier that is a number.
        $idn = static fn(string $l): array => ['type' => 'integer', 'value_type' => 'free', 'operators' => $idMapOps, 'label' => $l];
        // $js is a raw JSON document, either `extra`, which is mediainfo's dumping ground,
        // or `misc`, which is this app's, searched as TEXT against the serialized string.
        // It is not a JSON1 query. On the production library json_extract over
        // mediainfo_general_tracks costs the same as LIKE, about 500 ms, because the cost is
        // scanning 222 MB rather than matching, json_tree costs 50% more, and only the text
        // search reaches a nested key such as ConformanceErrors. Searching with the quotes
        // included, as "IsTruncated", is a key match.
        //
        // Only contains, not_contains and the null pair are offered. eq, starts_with and
        // ends_with against a whole serialized document are answerable and meaningless, and
        // return zero rows in a way that reads as a broken filter. `free` rather than
        // `enum` keeps these out of the distinct-values dropdown, which would offer
        // thousands of opaque JSON blobs as suggestions. `json_blob` drives the
        // empties-aware null handling in FilterConditionBuilder. See
        // buildColumnCondition().
        $js = static fn(string $l): array => ['type' => 'text', 'value_type' => 'free', 'operators' => ['contains', 'not_contains', 'is_null', 'is_not_null'], 'label' => $l, 'json_blob' => true];
        // A field naming a value catalog offers the supplied list beside the library's values
        // and names each value the list holds. `language_normalized` stores the ISO 639-1 code
        // in capitals, so `suggest_form` has the builders offer the base codes spelled that way.
        $sg = static fn(array $meta, ValueCatalog $catalog): array => $meta + ['suggest' => $catalog->value];
        $sgn = static fn(array $meta, ValueCatalog $catalog): array => $meta + ['suggest' => $catalog->value, 'suggest_form' => 'iso2-upper'];
        // A column worked out after a page is read, such as the fields Tabularr does not send to
        // Plex, which no filter reads, so it offers no operator. See PageResolvedFields.
        $ps = static fn(string $l): array => ['type' => 'text', 'value_type' => 'free', 'operators' => [], 'label' => $l];
        // Canonical title-tag set. Rule values are stable tag_key strings while
        // the lookup pool supplies the mutable display labels.
        $tt = static fn(string $l): array => [
            'type' => 'title_tag_set',
            'value_type' => 'id_map',
            'operators' => ['has_any', 'has_all', 'has_none', 'has_exactly', 'is_untagged', 'is_tagged'],
            'label' => $l,
            'lookup_type' => 'title_tags',
            'gone_label' => 'Removed Tag',
        ];

        // Groups and fields in the SAME order as MediaColumnReferenceCatalog::GROUP_COLUMNS.
        // A column takes its label and display type from the field declared here. See
        // MediaColumnReferenceCatalog::columns().
        $groups = [
            // File
            'file'    => [
                'label'  => 'File',
                'fields' => [
                    'file_path'      => $fn('File Path'),
                    'filename'       => $fn('Filename'),
                    'file_extension' => $sg($te('File Extension'), ValueCatalog::Extension),
                    // The type of the file by name, such as MKV Video, which
                    // MediaColumnReferenceCatalog::fieldValueSql() works out from the extension.
                    'file_type'      => $sg($te('File Type'), ValueCatalog::FileType),
                    'file_size'      => $by('File Size'),
                    'file_mtime'     => $tse('File Modified'),
                    'created_at'     => $tsc('File Added'),
                    'library_id'     => $im('Library', 'libraries', RowReference::Library->goneLabel()),
                    // The library folder that holds the file, the one the Libraries page lists, by
                    // its id, which MediaColumnReferenceCatalog::fieldValueSql() works out from the
                    // file path as the file's library is.
                    'library_folder' => $im('Library Folder', 'library_folders', RowReference::LibraryFolder->goneLabel()),
                    // The folder that holds the file, its path, and the first folder of the path,
                    // which MediaColumnReferenceCatalog::fieldValueSql() works out from the file path.
                    'folder_name'    => $t('Folder Name'),
                    'folder_path'    => $t('Folder Path'),
                    'root_dir'       => $t('Root Folder'),
                ],
            ],

            // Title (merged canonical)
            'title'   => [
                'label'  => 'Title',
                'fields' => [
                    'title'             => $t('Title'),
                    'original_title'    => $t('Original Title'),
                    'title_path'        => $fn('Title Path'),
                    'kind'              => $e('Kind'),
                    'artist'            => $t('Artist'),
                    'sub_type'          => $e('Sub Type'),
                    'release_date'      => $tsd('Release Date'),
                    'release_year'      => $yr('Release Year'),
                    'added_at'          => $tse('Title Added'),
                    'original_language' => $e('Original Language'),
                    'status'            => $e('Status'),
                    'next_episode'      => $t('Next Episode'),
                    'next_episode_fit'  => $e('Next Episode at Same Number'),
                    'duration'          => $sc('Duration'),
                    'tvdb_id'           => $ni('TVDB ID'),
                    'tmdb_id'           => $ni('TMDB ID'),
                    'imdb_id'           => $e('IMDb ID'),
                    'tvmaze_id'         => $ni('TVmaze ID'),
                    'musicbrainz_artist_id'        => $idt('MusicBrainz Artist ID'),
                    'musicbrainz_release_group_id' => $idt('MusicBrainz Release Group ID'),
                    'musicbrainz_release_id'       => $idt('MusicBrainz Release ID'),
                    'certification'     => $e('Certification'),
                    'genres'            => $te('Genres'),
                    'studio'            => $e('Studio'),
                    'countries'         => $te('Countries'),
                    'collection'        => $e('Collection'),
                    'tagline'           => $t('Tagline'),
                    'summary'           => $t('Summary'),
                    'first_source'      => $e('First Source'),
                    'metadata_choices'  => $te('Metadata Choices'),
                    'metadata_sources'  => $e('Metadata Sources'),
                    'rating_imdb'       => $dc('Rating IMDb'),
                    'rating_tmdb'       => $dc('Rating TMDB'),
                    'rating_rt_critic'  => $n('Rotten Tomatoes Critics'),
                    'rating_rt_audience' => $n('Rotten Tomatoes Audience'),
                    'rating_metacritic' => $n('Rating Metacritic'),
                    'title_tags'        => $tt('Tags'),
                    'tag_count'         => $n('Tag Count'),
                    'person'            => $te('Person (Any Role)'),
                    'actors'            => $te('Actors'),
                    'directors'         => $te('Directors'),
                    'writers'           => $te('Writers'),
                    'producers'         => $te('Producers'),
                    // The order Tabularr uses for a series, which the episode order chain resolves
                    // after the page is read. See PageResolvedFields.
                    'episode_order'     => $ps('Episode Order'),
                ],
            ],

            // People (unified credits: title + per-track or per-episode)
            // Each field is an EXISTS over media_title_people OR media_entry_people, so a
            // match considers both album-level and per-track credits. `person` is unscoped
            // by role; the rest scope to their role_kind. Display columns for the same
            // roles live in MediaColumnReferenceCatalog's `people` group. The legacy
            // title.person/actors/directors/writers/producers fields still resolve for
            // saved presets but are hidden from the builders (see self::BUILDER_HIDDEN_FIELDS).
            'people' => [
                'label'  => 'People',
                'fields' => [
                    'person'    => $te('Person (Any Role)'),
                    'actor'     => $te('Actor'),
                    'director'  => $te('Director'),
                    'writer'    => $te('Writer'),
                    'producer'  => $te('Producer'),
                    'composer'  => $te('Composer'),
                    'performer' => $te('Performer'),
                    'conductor' => $te('Conductor'),
                    'lyricist'  => $te('Lyricist'),
                    'arranger'  => $te('Arranger'),
                    'remixer'   => $te('Remixer'),
                    'mixer'     => $te('Mixer'),
                    'crew'      => $te('Crew'),
                ],
            ],

            // Media manager title (per-connection satellite)
            'mediamanager_title' => [
                'label'  => 'Media Manager Title',
                'fields' => [
                    // A media manager's remote id is TEXT holding the integers Servarr issues, so
                    // it filters, renders and sorts as an integer while Servarr is the only
                    // adapter that fills it. See docs/MEDIA_MANAGERS.md "The satellite tables".
                    'remote_id'         => $ni('Remote ID'),
                    'linked'            => $pr('Media Manager Link', 'mediamanager_title', ['linked' => 'Linked', 'missing' => 'Missing']),
                    'title'             => $t('Title'),
                    'slug'              => $t('Slug'),
                    'title_sort'        => $t('Title Sort'),
                    // Radarr, and Sonarr 5 once it has refreshed a series. It holds the title
                    // in its original language.
                    'original_title'    => $t('Original Title'),
                    // Rows of media_title_names rather than columns; see
                    // MediaColumnReferenceCatalog::TITLE_NAME_FIELD_KINDS.
                    'alternate_titles'  => $te('Alternate Titles'),
                    'translated_titles' => $te('Translated Titles'),
                    'tags'              => $nm('Tags', 'mediamanager_tags'),
                    'status'            => $e('Status'),
                    'year'              => $yr('Year'),
                    'release_date'      => $tsd('Release Date'),
                    // Radarr only. Its release date is the premiere, and this is the first of
                    // the digital and physical releases.
                    'home_release_date' => $tsd('Home Release'),
                    'duration'          => $sc('Duration'),
                    'certification'     => $e('Certification'),
                    'genres'            => $te('Genres'),
                    'studio'            => $e('Studio'),
                    // Radarr only.
                    'collection'        => $e('Collection'),
                    'original_language' => $e('Original Language'),
                    // Sonarr 5 only, and NULL until Sonarr 5 refreshes the series.
                    'metadata_language' => $e('Metadata Language'),
                    'episode_order'     => $e('Episode Order'),
                    'episode_order_name' => $e('Episode Order Name'),
                    'summary'           => $t('Summary'),
                    'monitored'         => $bo('Monitored'),
                    'quality_profile'   => $e('Quality Profile'),
                    'rating_imdb'       => $dc('Rating IMDb'),
                    'rating_tmdb'       => $dc('Rating TMDB'),
                    'rating_metacritic' => $n('Rating Metacritic'),
                    'rating_rt_critic'  => $n('Rotten Tomatoes Critics'),
                    'rating_community'  => $dc('Rating Community'),
                    'remote_added_at'   => $tsc('Remote Added At'),
                    'sub_type'          => $e('Sub Type'),
                    'artist_title'      => $t('Artist Title'),
                    'artist_remote_id'  => $ni('Artist Remote ID'),
                    'musicbrainz_release_group_id' => $idt('MusicBrainz Release Group ID'),
                    'musicbrainz_artist_id'        => $idt('MusicBrainz Artist ID'),
                ],
            ],

            // Volume (canonical)
            'volume' => [
                'label'  => 'Season / Disc',
                'fields' => [
                    'number'             => $n('Number'),
                    'name'               => $t('Name'),
                    'summary'            => $t('Summary'),
                ],
            ],

            // Entry (canonical)
            'entry' => [
                'label'  => 'Episode / Track',
                'fields' => [
                    'number'             => $n('Number'),
                    'absolute_number'    => $n('Absolute Number'),
                    'volume_plus_entry'  => $n('Season / Disc + Episode / Track'),
                    'name'               => $t('Name'),
                    'summary'            => $t('Summary'),
                    'duration'           => $sc('Duration'),
                    'release_date'       => $tsd('Release Date'),
                    'musicbrainz_recording_id' => $idt('MusicBrainz Recording ID'),
                    'musicbrainz_track_id'     => $idt('MusicBrainz Track ID'),
                    'musicbrainz_work_id'      => $idt('MusicBrainz Work ID'),
                ],
            ],

            // Media manager volume (per-connection satellite)
            'mediamanager_volume' => [
                'label'  => 'Media Manager Season / Disc',
                'fields' => [
                    // Sonarr's season number, or Lidarr's disc number.
                    'volume_number'      => $n('Season / Disc Number'),
                    'monitored'          => $bo('Monitored'),
                    // Sonarr's figures of the season, which Lidarr's discs have none of. They
                    // change only when Sonarr's files or its list of episodes change.
                    'episode_file_count'  => $n('Episodes with Files'),
                    'total_episode_count' => $n('Total Episodes'),
                    'size_on_disk'        => $by('Size on Disk'),
                ],
            ],

            // Media manager entry (per-connection satellite)
            'mediamanager_entry' => [
                'label'  => 'Media Manager Episode / Track',
                'fields' => [
                    'remote_id'          => $ni('Remote ID'),
                    // Sonarr's own season and episode numbers, or Lidarr's disc and track numbers.
                    'volume_number'      => $n('Season / Disc Number'),
                    'entry_number'       => $n('Episode / Track Number'),
                    'title'              => $t('Title'),
                    'release_date'       => $tsd('Release Date'),
                    'duration'           => $sc('Duration'),
                    'monitored'          => $bo('Monitored'),
                    'absolute_number'    => $n('Absolute Number'),
                    'summary'            => $t('Summary'),
                    'explicit'           => $bo('Explicit'),
                    'musicbrainz_track_id'     => $idt('MusicBrainz Track ID'),
                    'musicbrainz_recording_id' => $idt('MusicBrainz Recording ID'),
                ],
            ],

            // The MediaInfo General track, shown as Container
            'general' => [
                'label'  => 'Container',
                'fields' => [
                    'analyzed'                     => $pr('MediaInfo', 'mediainfo', ['analyzed' => 'Analyzed', 'missing' => 'Missing']),
                    'video_count'                  => $n('Video Count'),
                    'audio_count'                  => $n('Audio Count'),
                    'text_count'                   => $n('Text Count'),
                    'image_count'                  => $n('Image Count'),
                    'menu_count'                   => $n('Menu Count'),
                    'other_count'                  => $n('Other Count'),
                    'file_extension'               => $sg($te('File Extension'), ValueCatalog::Extension),
                    'format'                       => $te('Format'),
                    'format_version'               => $te('Format Version'),
                    'format_profile'               => $te('Format Profile'),
                    'codec_id'                     => $te('Codec ID'),
                    'codec_id_compatible'          => $t('Codec ID Compatible'),
                    'file_size'                    => $by('File Size'),
                    'duration'                     => $sc('Duration'),
                    'overall_bit_rate_mode'        => $e('Overall Bit Rate Mode'),
                    'overall_bit_rate'             => $br('Overall Bit Rate'),
                    'frame_rate'                   => $fp('Frame Rate'),
                    'frame_count'                  => $n('Frame Count'),
                    'stream_size'                  => $by('Stream Size'),
                    'header_size'                  => $by('Header Size'),
                    'data_size'                    => $by('Data Size'),
                    'footer_size'                  => $by('Footer Size'),
                    'is_streamable'                => $bo('Is Streamable'),
                    'title'                        => $t('Title'),
                    'encoded_date'                 => $ts('Encoded Date'),
                    'tagged_date'                  => $ts('Tagged Date'),
                    'encoded_application'          => $t('Encoded Application'),
                    'encoded_application_name'     => $t('Encoded Application Name'),
                    'encoded_application_version'  => $t('Encoded Application Version'),
                    'encoded_library'              => $t('Encoded Library'),
                    'encoded_library_name'         => $e('Encoded Library Name'),
                    'extra'                        => $js('Extra (JSON)'),
                    'misc'                         => $js('Misc (JSON)'),
                ],
            ],

            // Video (multi-track)
            'video'   => [
                'label'       => 'Video',
                'multi_track' => true,
                'fields'      => [
                    'stream_order'                      => $n('Stream Order'),
                    'stream_kind_order'                 => $n('Stream Kind Order'),
                    'track_id'                          => $n('Track ID'),
                    'format'                            => $te('Format'),
                    'format_profile'                    => $te('Format Profile'),
                    'format_level'                      => $sg($te('Format Level'), ValueCatalog::VideoFormatLevel),
                    'format_tier'                       => $e('Format Tier'),
                    'hdr_format'                        => $te('HDR Format'),
                    'hdr_format_compatibility'          => $t('HDR Format Compatibility'),
                    'hdr_format_profile'                => $te('HDR Format Profile'),
                    'hdr_format_version'                => $te('HDR Format Version'),
                    'hdr_format_level'                  => $e('HDR Format Level'),
                    'hdr_format_settings'               => $t('HDR Format Settings'),
                    'format_settings_cabac'             => $e('Format Settings Cabac'),
                    'format_settings_ref_frames'        => $n('Format Settings Ref Frames'),
                    'format_settings_slice_count'       => $n('Format Settings Slice Count'),
                    'format_settings_gop'               => $e('Format Settings GOP'),
                    'codec_id'                          => $te('Codec ID'),
                    'duration'                          => $sc('Duration'),
                    'bit_rate_mode'                     => $e('Bit Rate Mode'),
                    'bit_rate'                          => $br('Bit Rate'),
                    'bit_rate_nominal'                  => $br('Bit Rate Nominal'),
                    'bit_rate_maximum'                  => $br('Bit Rate Maximum'),
                    'buffer_size'                       => $n('Buffer Size'),
                    'resolution'                        => $rs('Resolution'),
                    'width'                             => $n('Width'),
                    'height'                            => $n('Height'),
                    'sampled_width'                     => $n('Sampled Width'),
                    'sampled_height'                    => $n('Sampled Height'),
                    'stored_width'                      => $n('Stored Width'),
                    'stored_height'                     => $n('Stored Height'),
                    'pixel_aspect_ratio'                => $rt('Pixel Aspect Ratio'),
                    'display_aspect_ratio'              => $rt('Display Aspect Ratio'),
                    'rotation'                          => $dc('Rotation'),
                    'frame_rate_mode'                   => $e('Frame Rate Mode'),
                    'frame_rate_mode_original'          => $e('Frame Rate Mode Original'),
                    'frame_rate'                        => $fp('Frame Rate'),
                    'frame_rate_original'               => $fp('Frame Rate Original'),
                    'frame_rate_num'                    => $n('Frame Rate Num'),
                    'frame_rate_den'                    => $n('Frame Rate Den'),
                    'frame_count'                       => $n('Frame Count'),
                    'color_space'                       => $e('Color Space'),
                    'chroma_subsampling'                => $e('Chroma Subsampling'),
                    'chroma_subsampling_position'       => $e('Chroma Subsampling Position'),
                    'bit_depth'                         => $ne('Bit Depth'),
                    'compression_mode'                  => $e('Compression Mode'),
                    'scan_type'                         => $e('Scan Type'),
                    'delay'                             => $sc('Delay'),
                    'delay_source'                      => $e('Delay Source'),
                    'stream_size'                       => $by('Stream Size'),
                    'title'                             => $t('Title'),
                    'encoded_library'                   => $t('Encoded Library'),
                    'encoded_library_name'              => $e('Encoded Library Name'),
                    'encoded_library_version'           => $t('Encoded Library Version'),
                    'encoded_library_settings'          => $t('Encoded Library Settings'),
                    'language'                          => $sg($t('Language'), ValueCatalog::Language),
                    'language_normalized'               => $sgn($e('Language Normalized'), ValueCatalog::Language),
                    'encoded_date'                      => $ts('Encoded Date'),
                    'tagged_date'                       => $ts('Tagged Date'),
                    'default'                           => $bo('Default'),
                    'forced'                            => $bo('Forced'),
                    'colour_range'                      => $e('Colour Range'),
                    'colour_range_source'               => $e('Colour Range Source'),
                    'colour_description_present'        => $e('Colour Description Present'),
                    'colour_description_present_source' => $e('Colour Description Present Source'),
                    'colour_primaries'                  => $e('Colour Primaries'),
                    'colour_primaries_source'           => $e('Colour Primaries Source'),
                    'transfer_characteristics'          => $e('Transfer Characteristics'),
                    'transfer_characteristics_source'   => $e('Transfer Characteristics Source'),
                    'matrix_coefficients'               => $e('Matrix Coefficients'),
                    'matrix_coefficients_source'        => $e('Matrix Coefficients Source'),
                    'extra'                             => $js('Extra (JSON)'),
                    'misc'                              => $js('Misc (JSON)'),
                ],
            ],

            // Audio (multi-track)
            'audio'   => [
                'label'       => 'Audio',
                'multi_track' => true,
                'fields'      => [
                    'stream_order'               => $n('Stream Order'),
                    'stream_kind_order'          => $n('Stream Kind Order'),
                    'track_id'                   => $n('Track ID'),
                    'unique_id'                  => $t('Unique ID'),
                    'format'                     => $te('Format'),
                    'format_version'             => $te('Format Version'),
                    'format_profile'             => $te('Format Profile'),
                    'format_settings_mode'       => $e('Format Settings Mode'),
                    'format_settings_sbr'        => $e('Format Settings Sbr'),
                    'format_commercial_if_any'   => $t('Format Commercial If Any'),
                    'format_settings_endianness' => $e('Format Settings Endianness'),
                    'format_additional_features' => $t('Format Additional Features'),
                    'codec_id'                   => $te('Codec ID'),
                    'duration'                   => $sc('Duration'),
                    'bit_rate_mode'              => $e('Bit Rate Mode'),
                    'bit_rate'                   => $br('Bit Rate'),
                    'bit_rate_nominal'           => $br('Bit Rate Nominal'),
                    'bit_rate_maximum'           => $br('Bit Rate Maximum'),
                    'bit_rate_minimum'           => $br('Bit Rate Minimum'),
                    'channels'                   => $ne('Channels'),
                    'channel_positions'          => $t('Channel Positions'),
                    'channel_layout'             => $sg($e('Channel Layout'), ValueCatalog::ChannelLayout),
                    'samples_per_frame'          => $n('Samples Per Frame'),
                    'sampling_rate'              => $ne('Sampling Rate'),
                    'sampling_count'             => $n('Sampling Count'),
                    'frame_rate'                 => $fp('Frame Rate'),
                    'frame_count'                => $n('Frame Count'),
                    'bit_depth'                  => $ne('Bit Depth'),
                    'compression_mode'           => $e('Compression Mode'),
                    'delay'                      => $sc('Delay'),
                    'delay_source'               => $e('Delay Source'),
                    'video_delay'                => $sc('Video Delay'),
                    'stream_size'                => $by('Stream Size'),
                    'title'                      => $t('Title'),
                    'encoded_library'            => $t('Encoded Library'),
                    'encoded_library_settings'   => $t('Encoded Library Settings'),
                    'language'                   => $sg($t('Language'), ValueCatalog::AudioLanguage),
                    'language_normalized'        => $sgn($e('Language Normalized'), ValueCatalog::AudioLanguage),
                    'service_kind'               => $te('Service Kind'),
                    'encoded_date'               => $ts('Encoded Date'),
                    'tagged_date'                => $ts('Tagged Date'),
                    'default'                    => $bo('Default'),
                    'forced'                     => $bo('Forced'),
                    'has_replay_gain'            => $bo('Has Replay Gain'),
                    'extra'                      => $js('Extra (JSON)'),
                    'misc'                       => $js('Misc (JSON)'),
                ],
            ],

            // Text / Subtitle (multi-track)
            'text'    => [
                'label'       => 'Text',
                'multi_track' => true,
                'fields'      => [
                    'stream_order'             => $n('Stream Order'),
                    'stream_kind_order'        => $n('Stream Kind Order'),
                    'track_id'                 => $n('Track ID'),
                    'unique_id'                => $t('Unique ID'),
                    'format'                   => $te('Format'),
                    'codec_id'                 => $te('Codec ID'),
                    'duration'                 => $sc('Duration'),
                    'bit_rate'                 => $br('Bit Rate'),
                    'frame_rate'               => $fp('Frame Rate'),
                    'frame_count'              => $n('Frame Count'),
                    'element_count'            => $n('Element Count'),
                    'compression_mode'         => $e('Compression Mode'),
                    'stream_size'              => $by('Stream Size'),
                    'title'                    => $t('Title'),
                    'language'                 => $sg($t('Language'), ValueCatalog::SubtitleLanguage),
                    'language_normalized'      => $sgn($e('Language Normalized'), ValueCatalog::SubtitleLanguage),
                    'service_kind'             => $te('Service Kind'),
                    'default'                  => $bo('Default'),
                    'forced'                   => $bo('Forced'),
                    'extra'                    => $js('Extra (JSON)'),
                    'misc'                     => $js('Misc (JSON)'),
                ],
            ],

            // Music Tags (mediainfo_music_tags satellite; grain = file, 1:1)
            'music' => [
                'label'  => 'Music Tags',
                'fields' => [
                    'album'                => $t('Album'),
                    'album_performer'      => $t('Album Artist'),
                    'track_title'          => $t('Track Title'),
                    'track_position'       => $n('Track Number'),
                    'track_position_total' => $n('Track Count'),
                    'part_position'        => $n('Disc Number'),
                    'part_position_total'  => $n('Disc Count'),
                    'disc_subtitle'        => $t('Disc Subtitle'),
                    'genre'                => $te('Genre'),
                    'label'                => $te('Label'),
                    'catalog_number'       => $e('Catalog Number'),
                    'barcode'              => $e('Barcode'),
                    'isrc'                 => $e('ISRC'),
                    'release_type'         => $e('Release Type'),
                    'release_status'       => $e('Release Status'),
                    'release_country'      => $e('Release Country'),
                    'media'                => $e('Media'),
                    'script'               => $e('Script'),
                    // A tag date is free-form, as '1994', '1994-05-03' or
                    // '1994-05-03 00:00', so it filters as TEXT rather than as $ts, whose
                    // range compare would strftime a value that is often not a date.
                    'recorded_date'        => $t('Recorded Date'),
                    'original_released_date' => $t('Original Release Date'),
                    'original_year'        => $yr('Original Year'),
                    'work'                 => $t('Work'),
                    'cover'                => $bo('Has Cover Art'),
                    'acoustid_id'          => $e('AcoustID'),
                    // The file's own MusicBrainz claim. `musicbrainz_track_id` is the
                    // release-track id and `musicbrainz_recording_id` the recording id,
                    // which Picard writes as MUSICBRAINZ_TRACKID. See MusicTagNormalizer.
                    'musicbrainz_artist_id'          => $idt('MusicBrainz Artist ID'),
                    'musicbrainz_album_artist_id'    => $idt('MusicBrainz Album Artist ID'),
                    'musicbrainz_release_id'         => $idt('MusicBrainz Release ID'),
                    'musicbrainz_release_group_id'   => $idt('MusicBrainz Release Group ID'),
                    'musicbrainz_recording_id'       => $idt('MusicBrainz Recording ID'),
                    'musicbrainz_track_id'           => $idt('MusicBrainz Track ID'),
                    'musicbrainz_work_id'            => $idt('MusicBrainz Work ID'),
                    'musicbrainz_disc_id'            => $idt('MusicBrainz Disc ID'),
                    'musicbrainz_original_artist_id' => $idt('MusicBrainz Original Artist ID'),
                    'musicbrainz_original_album_id'  => $idt('MusicBrainz Original Album ID'),
                ],
            ],

            'release' => [
                'label'  => 'Release',
                'fields' => [
                    'source'            => $t('Source'),
                    'resolution'        => $n('Resolution'),
                    'quality_name'      => $t('Quality Name'),
                    'streaming_service' => $t('Streaming Service'),
                    'release_group'     => $t('Release Group'),
                    'edition'           => $t('Edition'),
                    'proper'            => $bo('Proper'),
                    'repack'            => $bo('Repack'),
                    'version'           => $t('Version'),
                    // The two fields a person types in the Release Info dialog, named as the
                    // dialog names them.
                    'notes'             => $t('Notes'),
                    'revision_real'     => $n('Real Revision'),
                ],
            ],

            // Media manager file (per-file satellite)
            'mediamanager_file' => [
                'label'  => 'Media Manager File',
                'fields' => [
                    'remote_file_id'         => $n('Remote File ID'),
                    'remote_added_at'        => $tsc('Remote Added At'),
                    'release_group'          => $t('Release Group'),
                    'languages'              => $te('Languages'),
                    'quality_name'           => $te('Quality Name'),
                    'quality_source'         => $te('Quality Source'),
                    'quality_resolution'     => $ne('Quality Resolution'),
                    'custom_formats'         => $nm('Custom Formats', 'mediamanager_custom_formats'),
                    'custom_format_score'    => $n('Custom Format Score'),
                    'quality_cutoff_not_met' => $bo('Quality Cutoff Not Met'),
                    'edition'                => $t('Edition'),
                ],
            ],

        ];

        // Media server (Plex / Jellyfin / Emby)
        // One field map per grain, emitted once for the unified `mediaserver_*` group and
        // once per service subgroup. The grains, keys, labels and column lists all come
        // from MediaServerColumnGroups, the same source the column builder and the query
        // builder read, which keeps the two builders' group labels equal, asserted by a
        // consistency test, and stops a filter from naming a field the projection does not
        // expose.
        //
        // `linked` is a presence field rather than a column. It compiles to an EXISTS over
        // the satellite rather than to a comparison, so it exists only on the title grain
        // and carries its own group key as the EXISTS source.
        $mediaServerGrainFields = [
            'title' => [
                'library_title'           => $e('Library Title'),
                'title'                   => $t('Title'),
                'guid'                    => $t('Guid'),
                // $idt rather than $ni, because a remote id is opaque TEXT: a Plex or Emby
                // numeric string, or a Jellyfin 32-hex string. An integer-typed filter
                // rejects a hex id at validation, so a Jellyfin subgroup could not filter
                // on it.
                'remote_id'               => $idt('Remote ID'),
                'title_sort'              => $t('Title Sort'),
                'original_title'          => $t('Original Title'),
                // The server's own album-artist claim, one of the three inputs the
                // canonical artist merges, alongside the media manager's artist_title and the tag
                // album_performer.
                'artist_title'            => $t('Artist'),
                'artist_remote_id'        => $idt('Artist Remote ID'),
                'studio'                  => $e('Studio'),
                'content_rating'          => $e('Content Rating'),
                'year'                    => $yr('Year'),
                'originally_available_at' => $t('Originally Available'),
                'summary'                 => $t('Summary'),
                'tagline'                 => $t('Tagline'),
                'rating_critic'           => $dc('Rating Critic'),
                'rating_audience'         => $dc('Rating Audience'),
                'rating_imdb'             => $dc('Rating IMDb'),
                'rating_tmdb'             => $dc('Rating TMDB'),
                'rating_rt_critic'        => $n('Rotten Tomatoes Critics'),
                'rating_rt_audience'      => $n('Rotten Tomatoes Audience'),
                'genres'                  => $te('Genres'),
                'labels'                  => $te('Labels'),
                'collections'             => $te('Collections'),
                'leaf_count'              => $n('Leaf Count'),
                'child_count'             => $n('Child Count'),
                'has_trailer'             => $bo('Has Trailer'),
                'episode_order'           => $e('Episode Order'),
                'remote_added_at'         => $tsc('Remote Added At'),
            ],
            'volume' => [
                'guid'                    => $t('Guid'),
                // The number of the season or the disc as the server shows it.
                'volume_number'           => $n('Season / Disc Number'),
                'title'                   => $t('Title'),
                'summary'                 => $t('Summary'),
                'remote_added_at'         => $tsc('Remote Added At'),
            ],
            'entry' => [
                'guid'                    => $t('Guid'),
                // An episode's id on each provider, where a series' id is in its title group. An
                // episode has too many for a list of values to pick from.
                'tvdb_id'                 => $idn('TVDB ID'),
                'tmdb_id'                 => $idn('TMDB ID'),
                'imdb_id'                 => $idt('IMDb ID'),
                'title'                   => $t('Title'),
                // The season and episode, or disc and track, the server shows the file as.
                'volume_number'           => $n('Season / Disc Number'),
                'entry_number'            => $n('Episode / Track Number'),
                'originally_available_at' => $t('Originally Available'),
                'rating_audience'         => $dc('Rating Audience'),
                'summary'                 => $t('Summary'),
                'has_intro_marker'        => $bo('Has Intro Marker'),
                'has_credits_marker'      => $bo('Has Credits Marker'),
                'chapter_source'          => $e('Chapter Source'),
                'shown_episode'           => ['type' => 'text', 'value_type' => 'static_enum', 'operators' => $enumOps, 'label' => MediaServerColumnGroups::SHOWN_EPISODE_COLUMN, 'static_values' => array_keys(MediaServerColumnGroups::shownEpisodeLabels()), 'value_labels' => MediaServerColumnGroups::shownEpisodeLabels()],
                'remote_added_at'         => $tsc('Remote Added At'),
            ],
            'file' => [
                'library_title'           => $e('Library Title'),
                'edition_title'           => $t('Edition Title'),
                'remote_id'               => $idt('Remote ID'),
                'file_exists'             => $bo('File Exists'),
                'file_accessible'         => $bo('File Accessible'),
                'has_preview_thumbnails'  => $bo('Has Preview Thumbnails'),
            ],
        ];

        // The fields one service's groups add, which read no satellite column. Plex's are the
        // fields Tabularr does not send to Plex. See PlexNotSentFields.
        $mediaServerServiceFields = [
            PlexNotSentFields::FIELD => $ps('Not Sent by Tabularr'),
        ];

        foreach (MediaServerColumnGroups::allGroups() as $msGroup) {
            $fields = $mediaServerGrainFields[$msGroup['grain']] ?? [];
            foreach (MediaServerColumnGroups::serviceColumnsOf($msGroup['service'], $msGroup['grain']) as $serviceField) {
                $fields[$serviceField] = $mediaServerServiceFields[$serviceField];
            }
            if ($msGroup['grain'] === 'title') {
                // Each server's own word for the tags on a title: Plex says labels, and Jellyfin
                // and Emby say tags.
                $fields['labels']['label'] = ucfirst(ConnectionTypeCatalog::tagNoun($msGroup['service']->value, 2));
                $linkLabel = $msGroup['service']->label() . ' Link';
                $fields = ['linked' => $pr($linkLabel, $msGroup['key'], ['linked' => 'Linked', MediaServerColumnGroups::ANOTHER_WORK => 'Another Work', 'missing' => 'Missing'])] + $fields;
            }

            $groups[$msGroup['key']] = [
                'label'  => MediaServerColumnGroups::label($msGroup['service'], $msGroup['grain']),
                'fields' => $fields,
            ];
        }

        // Metadata providers (TMDB, TheTVDB)
        // One field map per grain, emitted once per provider type. The keys, labels and column
        // lists come from MetadataProviderColumnGroups, as the media servers' come from
        // MediaServerColumnGroups. The season and episode grains hold the rows the episode map
        // joins to the file, and the match grain is the map's own row. `linked` is a presence
        // field over the title's answered row.
        $providerGrainFields = [
            'title' => [
                'provider_id'             => $idt('Provider ID'),
                'match_method'            => ['type' => 'text', 'value_type' => 'static_enum', 'operators' => $enumOps, 'label' => 'Match Method', 'static_values' => array_keys(MetadataProviderColumnGroups::matchMethodLabels())],
                'match_source'            => $e('Match Source'),
                'match_score'             => $dc('Match Score'),
                'id_conflict'             => $bo('ID Conflict'),
                'title'                   => $t('Title'),
                'original_title'          => $t('Original Title'),
                'year'                    => $yr('Year'),
                // The provider's date as it answers it, `YYYY-MM-DD`, compared as a date in a
                // field comparison. See FieldComparisonCatalog::SHARED_DOMAINS.
                'release_date'            => $t('Release Date'),
                'original_language'       => $e('Original Language'),
                'original_language_code'  => $e('Original Language Code'),
                'origin_countries'        => $te('Origin Countries'),
                'spoken_languages'        => $te('Spoken Languages'),
                'status'                  => $e('Status'),
                'duration'                => $sc('Duration'),
                'certification'           => $e('Certification'),
                'genres'                  => $te('Genres'),
                'studio'                  => $e('Studio'),
                'rating_tmdb'             => $dc('Rating TMDB'),
                'tvdb_id'                 => $ni('TVDB ID'),
                'tmdb_id'                 => $ni('TMDB ID'),
                'imdb_id'                 => $e('IMDb ID'),
                'episode_order'           => $e('Episode Order'),
                'episode_order_name'      => $e('Episode Order Name'),
                'episode_order_fell_back' => $bo('Episode Order Fell Back'),
                'episodes_fit'            => $bo('Episodes Fit Files'),
                'episodes_at_number'      => $n('Files at Their Number'),
                'episodes_at_another'     => $n('Files at Another Number'),
                'episodes_without_match'  => $n('Files Without an Episode'),
                'episodes_to_review'      => $n('Files to Review'),
                'newest_episode_fits'     => $bo('Newest Episode at Same Number'),
                // When the provider last answered for the title, as a date the table shows in the
                // person's format. DbClock writes it, so it compares as an instant.
                'fetched_at'              => $tsc('Last Fetched'),
                'failure'                 => $t('Fetch Failure'),
                'summary'                 => $t('Summary'),
                'tagline'                 => $t('Tagline'),
                'asked_language'          => $e('Requested Language'),
                'asked_country'           => $e('Requested Country'),
                'own_key'                 => $bo('Fetched With Your API Key'),
                'collection'              => $e('Collection'),
                // The facts kept for the media table. See docs/METADATA_PROVIDERS.md "Facts kept
                // for the media table". A date is the provider's `YYYY-MM-DD`, as release_date is.
                'networks'                => $te('Networks'),
                'vote_count'              => $n('Vote Count'),
                'wikidata_id'             => $idt('Wikidata ID'),
                'eidr_id'                 => $idt('EIDR ID'),
                'season_count'            => $n('Season Count'),
                'series_kind'             => ['type' => 'text', 'value_type' => 'static_enum', 'operators' => $enumOps, 'label' => 'Series Type', 'static_values' => array_keys(SeriesType::labels())],
                'in_production'           => $bo('In Production'),
                'last_air_date'           => $t('Last Air Date'),
                'next_air_date'           => $t('Next Air Date'),
                'next_season_number'      => $n('Next Episode Season'),
                'next_episode_number'     => $n('Next Episode Number'),
                'production_countries'    => $te('Production Countries'),
                'homepage'                => $t('Homepage'),
                'adult'                   => $bo('Adult'),
                'softcore'                => $bo('Softcore'),
                'collection_id'           => $idn('Collection ID'),
                'budget'                  => $n('Budget'),
                'box_office'              => $n('Box Office'),
                'box_office_us'           => $n('Box Office US'),
                'video'                   => $bo('Video Release'),
                'default_order_kind'     => ['type' => 'text', 'value_type' => 'static_enum', 'operators' => $enumOps, 'label' => 'Default Episode Order', 'static_values' => array_keys(TvdbSeasonType::labels())],
                'order_randomized'        => $bo('Episode Order Randomized'),
                'slug'                    => $t('Slug'),
                'airs_days'               => $te('Air Days'),
                'airs_time'               => $t('Air Time'),
            ],
            'volume' => [
                'season_number'           => $n('Season Number'),
                'name'                    => $t('Name'),
                'air_date'                => $t('Air Date'),
                'episode_count'           => $n('Episode Count'),
                'summary'                 => $t('Summary'),
                'rating_tmdb'             => $dc('Rating TMDB'),
            ],
            'entry' => [
                'provider_id'             => $idt('Provider ID'),
                'season_number'           => $n('Season Number'),
                'episode_number'          => $n('Episode Number'),
                'absolute_number'         => $n('Absolute Number'),
                'name'                    => $t('Name'),
                'air_date'                => $t('Air Date'),
                'duration'                => $sc('Duration'),
                'summary'                 => $t('Summary'),
                'directors'               => $te('Directors'),
                'writers'                 => $te('Writers'),
                'finale_kind'             => ['type' => 'text', 'value_type' => 'static_enum', 'operators' => $enumOps, 'label' => 'Finale', 'static_values' => array_keys(FinaleType::labels())],
                'production_code'         => $e('Production Code'),
                'rating_tmdb'             => $dc('Rating TMDB'),
                'vote_count'              => $n('Vote Count'),
                'airs_before_season'      => $n('Airs Before Season'),
                'airs_before_episode'     => $n('Airs Before Episode'),
                'airs_after_season'       => $n('Airs After Season'),
                'is_movie'                => $bo('Movie'),
            ],
            'match' => [
                'state'                   => ['type' => 'text', 'value_type' => 'static_enum', 'operators' => $enumOps, 'label' => 'State', 'static_values' => array_keys(MetadataProviderColumnGroups::episodeMatchStateLabels())],
                'proofs'                  => $te('Proofs'),
                'provider_id'             => $idt('Provider ID'),
            ],
        ];

        foreach (MetadataProviderColumnGroups::allGroups() as $providerGroup) {
            $fields = array_intersect_key(
                $providerGrainFields[$providerGroup['grain']] ?? [],
                array_flip(MetadataProviderColumnGroups::columnsOf($providerGroup['type'], $providerGroup['grain'])),
            );
            // A Details group lists the Detailed rows its type fills. A link is one address a title.
            // A name list compares each name, and a list of several facts an item, such as a
            // release's date, country, and kind, is searched by the words it contains.
            if ($providerGroup['grain'] === MetadataProviderColumnGroups::DETAILS) {
                foreach (MetadataProviderDetailFields::fieldsFor($providerGroup['type']) as $detailField) {
                    $label = MetadataProviderDetailFields::label($detailField);
                    $fields[$detailField] = match (true) {
                        LinkSite::tryFrom($detailField) !== null => $t($label),
                        MetadataProviderDetailFields::itemsAreNames($detailField) => $te($label),
                        default => ['type' => 'text', 'value_type' => 'free', 'operators' => ['contains', 'not_contains', 'is_null', 'is_not_null'], 'label' => $label],
                    };
                }
            }
            // A grain with no fields shows no group.
            if ($fields === []) {
                continue;
            }
            if ($providerGroup['grain'] === 'title') {
                $linkLabel = MetadataProviderColumnGroups::typeLabel($providerGroup['type']) . ' Link';
                $fields = ['linked' => $pr($linkLabel, $providerGroup['key'], ['linked' => 'Linked', 'missing' => 'Missing'])] + $fields;
                // Matched, Review, Not Found or Not on Provider, read from the provider row, the
                // matcher's last attempt and a person's decision, so it has no column.
                $fields['match_state'] = ['type' => 'text', 'value_type' => 'static_enum', 'operators' => ['eq', 'neq'], 'label' => 'Match State', 'static_values' => array_keys(MetadataProviderColumnGroups::matchStateLabels())];
                // Every connection stores a title's other names, and Detailed adds each name's
                // language, country, or type, so the list sits here rather than in the Details group.
                foreach (MetadataProviderDetailFields::TITLE_FIELDS as $listField) {
                    unset($fields[$listField]);
                    $fields[$listField] = $te(MetadataProviderDetailFields::label($listField));
                }
            }

            $groups[$providerGroup['key']] = [
                'label'  => MetadataProviderColumnGroups::label($providerGroup['type'], $providerGroup['grain']),
                'fields' => $fields,
            ];
        }

        // NFO files. The file group says what became of a video's NFO file, and the others hold what
        // the file that speaks for the title, the season, or the episode says. See NfoColumnGroups.
        $nfoFields = [
            NfoColumnGroups::FILE => [
                'state'     => ['type' => 'text', 'value_type' => 'static_enum', 'operators' => $enumOps, 'label' => 'NFO', 'static_values' => array_keys(NfoColumnGroups::stateLabels())],
                'file_name' => $t('NFO File'),
            ],
            NfoColumnGroups::TITLE => [
                'title'              => $t('Title'),
                'original_title'     => $t('Original Title'),
                'english_title'      => $t('English Title'),
                'local_title'        => $t('Local Title'),
                'title_sort'         => $t('Sort Title'),
                'year'               => $yr('Year'),
                'release_date'       => $t('Release Date'),
                'status'             => $e('Status'),
                'duration'           => $sc('Duration'),
                'genres'             => $te('Genres'),
                'studio'             => $e('Studio'),
                'countries'          => $te('Countries'),
                'tags'               => $te('Tags'),
                'languages'          => $te('Languages'),
                'collection'         => $e('Collection'),
                'tagline'            => $t('Tagline'),
                'summary'            => $t('Summary'),
                'rating_imdb'        => $dc('Rating IMDb'),
                'rating_tmdb'        => $dc('Rating TMDB'),
                'rating_rt_critic'   => $n('Rotten Tomatoes Critics'),
                'rating_rt_audience' => $n('Rotten Tomatoes Audience'),
                'rating_metacritic'  => $n('Rating Metacritic'),
                'tvdb_id'            => $ni('TVDB ID'),
                'tmdb_id'            => $ni('TMDB ID'),
                'imdb_id'            => $e('IMDb ID'),
                'tvmaze_id'          => $ni('TVmaze ID'),
                'id_conflict'        => $bo('ID Conflict'),
                'episode_order'      => $e('Episode Order'),
                'edition'            => $e('Edition'),
                'release_source'     => $e('Source'),
                'original_file_name' => $t('Original File Name'),
                'user_note'          => $t('User Note'),
                'artist'             => $t('Artist'),
                'album_type'         => $e('Album Type'),
                'record_label'       => $e('Label'),
                'styles'             => $te('Styles'),
                'musicbrainz_artist_id'        => $idt('MusicBrainz Artist ID'),
                'musicbrainz_release_group_id' => $idt('MusicBrainz Release Group ID'),
                'musicbrainz_release_id'       => $idt('MusicBrainz Release ID'),
            ],
            NfoColumnGroups::VOLUME => [
                'season_number' => $n('Season Number'),
                'title'         => $t('Title'),
                'summary'       => $t('Summary'),
            ],
            NfoColumnGroups::ENTRY => [
                'season_number'      => $n('Season Number'),
                'episode_number'     => $n('Episode Number'),
                'display_season'     => $n('Display Season'),
                'display_episode'    => $n('Display Episode'),
                'title'              => $t('Title'),
                'original_title'     => $t('Original Title'),
                'release_date'       => $t('Release Date'),
                'duration'           => $sc('Duration'),
                'summary'            => $t('Summary'),
                'rating_imdb'        => $dc('Rating IMDb'),
                'rating_tmdb'        => $dc('Rating TMDB'),
                'tvdb_id'            => $ni('TVDB ID'),
                'tmdb_id'            => $ni('TMDB ID'),
                'imdb_id'            => $e('IMDb ID'),
                'release_source'     => $e('Source'),
                'original_file_name' => $t('Original File Name'),
                'user_note'          => $t('User Note'),
            ],
        ];
        foreach (NfoColumnGroups::groups() as $nfoGroup) {
            $groups[$nfoGroup] = ['label' => NfoColumnGroups::label($nfoGroup), 'fields' => $nfoFields[$nfoGroup] ?? []];
        }

        // Calculated
        // Derived values (counts, sums, averages, deviations) computed from other rows
        // rather than read from a column. They are declared once in
        // CalculatedFieldCatalog and appended here as their own `calc_*` groups so the
        // physical groups above stay a faithful list of real columns; the builders render
        // them as a single "Calculated" parent whose submenu repeats the group order
        // above.
        //
        // A calculated field is numeric and takes the range operators unless it says
        // otherwise, which is what every one of them did until `calc_file.parse_state`
        // answered with a word. A field that declares its own filter shape carries it here
        // unchanged, `static_values` included, so the builder offers the answers rather than
        // asking the database for distinct values of an expression it cannot query.
        foreach (CalculatedFieldCatalog::subgroups() as $calcSource => $calcLabel) {
            $calcFields = [];
            foreach (CalculatedFieldCatalog::fieldsForSource($calcSource) as $calcField => $calcMeta) {
                $calcFields[$calcField] = [
                    'type'       => $calcMeta['type'],
                    'value_type' => $calcMeta['value_type'] ?? 'free',
                    'operators'  => $calcMeta['operators'] ?? $numOps,
                    'label'      => $calcMeta['label'],
                ];
                if (isset($calcMeta['help'])) {
                    $calcFields[$calcField]['help'] = NameMark::plain($calcMeta['help']);
                }
                if (isset($calcMeta['static_values'])) {
                    $calcFields[$calcField]['static_values'] = $calcMeta['static_values'];
                }
            }
            $groups[$calcSource] = [
                'label'      => $calcLabel,
                'fields'     => $calcFields,
                'calculated' => true,
            ];
        }

        // A field that stores codes carries their names, which the builders list and the cells,
        // the detail panel, and the exports show. A presence field declares its own.
        foreach ($groups as $source => $group) {
            foreach ($group['fields'] as $field => $meta) {
                $static = is_array($meta['static_values'] ?? null) ? $meta['static_values'] : [];
                $names = FieldValueNames::of($source, $field);
                if ($names === [] && !array_is_list($static)) {
                    $names = $static;
                }
                if ($names !== []) {
                    $groups[$source]['fields'][$field]['value_labels'] = $names;
                }
            }
        }

        self::$masterFilterCatalogMemo = $groups;

        return $groups;
    }

    // -------------------------------------------------------------------------
    // Existing helpers
    // -------------------------------------------------------------------------

    /** @param string[] $keys
     * @return string[]
     */
    public static function sanitizeColumnKeys(array $keys): array
    {
        return MediaColumnReferenceCatalog::sanitizeColumnKeys($keys);
    }

    public static function normalizeSortKey(string $sortKey): string
    {
        $normalized = strtolower(trim($sortKey));
        if ($normalized === '') {
            return 'file.file_path';
        }

        // Legacy shorthand sort keys that are valid in URLs and DB settings and predate
        // the column-catalog sort_key convention. Without these mappings normalizeSortKey
        // falls through to the 'file.file_path' fallback, which in folder view forces
        // INDEXED BY idx_media_files_sort_file_path. That index cannot seek a directory=
        // filter and full-scans more than 400,000 entries per group, about 450 ms each
        // against under 1 ms with the correct group index.
        $legacySortKeyMap = [
            'created_at' => 'created_at',
        ];
        if (isset($legacySortKeyMap[$normalized])) {
            return $legacySortKeyMap[$normalized];
        }

        // A result column's key is its own sort key. The results view checks it against
        // its run and reads any other view's as unnamed.
        if (TaskResultFields::fieldOfKey($normalized) !== null) {
            return $normalized;
        }

        return self::sortKeyIndex()[$normalized] ?? 'file.file_path';
    }

    /**
     * `accepted input => resolved sort_key` for {@see normalizeSortKey()}.
     *
     * Both accepted forms live in one map: a real sort_key maps to itself, and a column
     * key maps to its column's sort_key. sort_keys are inserted last so that when a
     * column key and a sort_key collide on the same string, the sort_key still wins,
     * which is the order the two sequential scans this replaced resolved them in.
     *
     * A map rather than a scan because normalizeSortKey() runs on every request (it is
     * part of MediaQueryState::fromRequest) and both scans walked all ~400 columns; a
     * miss walked them twice. That was ~6 ms per call.
     *
     * @return array<string, string>
     */
    private static function sortKeyIndex(): array
    {
        if (self::$sortKeyIndexMemo !== null) {
            return self::$sortKeyIndexMemo;
        }

        $byColumnKey = [];
        $bySortKey = [];
        foreach (self::columns() as $column) {
            $sortKey = Cast::toString($column['sort_key'] ?? '');
            $columnKey = Cast::toString($column['key'] ?? '');
            if ($columnKey !== '') {
                $byColumnKey[$columnKey] = $sortKey !== '' ? $sortKey : 'file.file_path';
            }
            if ($sortKey !== '') {
                $bySortKey[$sortKey] = $sortKey;
            }
        }

        self::$sortKeyIndexMemo = [...$byColumnKey, ...$bySortKey];

        return self::$sortKeyIndexMemo;
    }
}
