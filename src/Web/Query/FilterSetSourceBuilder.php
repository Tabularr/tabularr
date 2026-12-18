<?php

declare(strict_types=1);

namespace App\Web\Query;

use App\Core\Database\SqlFragment;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Utils\Cast;
use App\MediaManager\MediaManagerWinningRow;
use App\MediaServer\MediaServerService;
use App\MediaServer\Support\MediaServerColumnGroups;
use App\MediaServer\Support\MediaServerWinningRow;
use App\MediaTable\Fields\CalculatedFieldCatalog;
use App\MediaTable\Fields\MediaColumnReferenceCatalog;
use App\MediaTable\Fields\MediaTableMetadata;
use App\MetadataProvider\Support\MetadataProviderColumnGroups;
use App\MetadataProvider\Support\MetadataProviderDetailFields;
use App\MetadataProvider\Support\MetadataProviderDetailLinks;
use App\MetadataProvider\Support\MetadataProviderWinningRow;
use App\Nfo\Source\NfoColumnGroups;
use App\Nfo\Source\NfoWinningRow;

/**
 * Builds the key-set statement for one filter unit, which {@see FilterSetMaterializer}
 * runs once per request so every query of the request tests membership instead of
 * evaluating the unit per candidate file.
 */
final class FilterSetSourceBuilder
{
    /**
     * Title lists whose value rules read the matching rows first and then test each for its
     * title's winning row. A label or collection names a few titles, so the winner lookup
     * runs a few times instead of every row of the service being ranked. A common genre
     * would run it once per matching row, so genres keep the ranked form.
     */
    private const array NARROW_LIST_FIELDS = ['labels', 'collections'];

    /** The operators that match a value inside the list, and so stay as narrow as it is. */
    private const array NARROW_LIST_OPERATORS = ['eq', 'contains', 'starts_with', 'ends_with'];

    /**
     * The key set for one rule, or null when the rule has none: a shape whose matching
     * files a single satellite statement cannot name, or `is_null`. A negated rule's set holds
     * the keys of its positive form, and the rule matches the files outside it.
     *
     * A satellite the outer query LEFT JOINs one row of (`mediainfo_general_tracks`, the winning
     * `mediaserver_titles` row, `media_titles` itself) is read here from the satellite
     * side instead, which is the same set of files, because a positive predicate on a
     * LEFT-JOINed column is true when a row exists and satisfies it.
     *
     * A caller that reads the set of a rule on the general row as the rule's whole answer, as the
     * Folder view's count and a deep Flat page do, passes `$leaveOutWaiting`, so the set lists no file
     * whose value of the field waits, see {@see WaitingMediaInfo}. Every other caller reads the set
     * through {@see FilterConditionBuilder}, which leaves those files out around it.
     *
     * @param array<string, mixed> $rule
     */
    public static function filterSetSourceForRule(string $fingerprint, array $rule, bool $materializedRollups, ?SqlPlaceholderAllocator $allocator = null, bool $leaveOutWaiting = false): ?FilterSetSource
    {
        if (array_key_exists('compare_to', $rule)) {
            return null;
        }
        $operator = Cast::toString($rule['operator'] ?? '');
        $alloc = $allocator ?? new SqlPlaceholderAllocator();
        if (!FilterValueConditions::isNegativeOperator($operator)) {
            return self::positiveFilterSetSource($fingerprint, $rule, $materializedRollups, $alloc, $leaveOutWaiting);
        }

        // A calculated field's set reads the library's rollup as the count does, so it saves nothing.
        if (CalculatedFieldCatalog::isCalculatedSource(Cast::toString($rule['source'] ?? ''))) {
            return null;
        }
        $positive = ['operator' => FilterValueConditions::positiveOperator($operator)] + $rule;
        $source = self::negatedPeopleFilterSetSource($fingerprint, $positive, $alloc)
            ?? self::positiveFilterSetSource($fingerprint, $positive, $materializedRollups, $alloc);

        return $source?->negated();
    }

    /** @param array<string, mixed> $rule */
    private static function positiveFilterSetSource(string $fingerprint, array $rule, bool $materializedRollups, SqlPlaceholderAllocator $alloc, bool $leaveOutWaiting = false): ?FilterSetSource
    {
        $source = Cast::toString($rule['source'] ?? '');
        $field = Cast::toString($rule['field'] ?? '');
        $operator = Cast::toString($rule['operator'] ?? '');
        $values = self::values($rule);

        $allowed = MediaTableMetadata::allowedFilterFields();
        if (!isset($allowed[$source]) || !in_array($field, $allowed[$source], true)) {
            return null;
        }
        if ($operator === 'is_null') {
            return null;
        }
        if ($source === 'mediamanager_file' && $field === 'custom_formats') {
            $predicate = LinkedRowFilterConditions::customFormatPredicate($operator, $values, $alloc);

            return $predicate === null ? null : self::filterSetSource($fingerprint, $predicate);
        }
        // Pseudo-columns and typed-id arrays compile to their own shapes and have no
        // single backing column to read a set from.
        if (in_array($field, ['linked', 'match_state', 'analyzed', 'resolution', 'title_tags', 'tag_count', 'person', 'tags', 'custom_formats'], true)
            || isset(TitleRelationFilterConditions::PEOPLE_FIELD_ROLE[$field])
            || ($source === 'mediamanager_title' && isset(MediaColumnReferenceCatalog::TITLE_NAME_FIELD_KINDS[$field]))
            || $source === 'people'
        ) {
            return null;
        }

        if (CalculatedFieldCatalog::isCalculatedSource($source)) {
            return self::calculatedFilterSetSource($fingerprint, $source, $field, $operator, $values, $alloc, $materializedRollups);
        }

        if ($source === NfoColumnGroups::FILE) {
            $condition = self::nfoFileCondition($field, $operator, $values, $alloc);
            $files = $condition === null ? null : NfoWinningRow::fileIdsWhere($condition);

            return $files === null ? null : new FilterSetSource($fingerprint, 'id', $files->sql, $files->bindings);
        }

        if (MetadataProviderColumnGroups::isGrain($source, 'title') || $source === NfoColumnGroups::TITLE) {
            return self::metadataProviderTitleFilterSetSource($fingerprint, $source, $field, $operator, $values, $alloc);
        }

        $predicate = null;
        if (FilterColumns::isMediaServerGrain($source, 'file')) {
            $predicate = LinkedRowFilterConditions::mediaServerFilePredicate($source, $field, $operator, $values, $alloc);
        } elseif (in_array($source, ['volume', 'entry', 'mediamanager_volume', 'mediamanager_entry'], true)
            || FilterColumns::isMediaServerGrain($source, 'volume')
            || FilterColumns::isMediaServerGrain($source, 'entry')
            || MetadataProviderColumnGroups::isGrain($source, 'volume')
            || MetadataProviderColumnGroups::isGrain($source, 'entry')
            || MetadataProviderColumnGroups::isGrain($source, 'match')
            || in_array($source, [NfoColumnGroups::VOLUME, NfoColumnGroups::ENTRY], true)
        ) {
            $predicate = LinkedRowFilterConditions::linkedEntryPredicate($source, $field, $operator, $values, $alloc);
        }
        if ($predicate !== null) {
            return self::filterSetSource($fingerprint, $predicate);
        }

        return self::joinedSatelliteFilterSetSource($fingerprint, $source, $field, $operator, $values, $alloc, $leaveOutWaiting);
    }

    /**
     * The role a people field names, '' for a person in any role, or null for a field that
     * names no person.
     */
    private static function peopleRole(string $source, string $field): ?string
    {
        if (($source === 'people' || $source === 'title') && $field === 'person') {
            return '';
        }

        return match ($source) {
            'people' => TitleRelationFilterConditions::PEOPLE_GROUP_ROLE[$field] ?? null,
            'title' => TitleRelationFilterConditions::PEOPLE_FIELD_ROLE[$field] ?? null,
            default => null,
        };
    }

    /**
     * The items a people rule names. A positive rule compiles to its own semi-join, so only a
     * negated one reads its set. Null for a rule on no person.
     *
     * @param array<string, mixed> $rule The positive form of the negated rule.
     */
    private static function negatedPeopleFilterSetSource(string $fingerprint, array $rule, SqlPlaceholderAllocator $alloc): ?FilterSetSource
    {
        $source = Cast::toString($rule['source'] ?? '');
        $role = self::peopleRole($source, Cast::toString($rule['field'] ?? ''));
        if ($role === null) {
            return null;
        }
        $items = TitleRelationFilterConditions::peopleItemSelect(
            $role === '' ? null : $role,
            $source === 'people',
            Cast::toString($rule['operator'] ?? ''),
            self::values($rule),
            $alloc,
            capped: true,
        );

        return $items === null ? null : new FilterSetSource($fingerprint, 'media_item_id', $items->sql, $items->bindings);
    }

    /**
     * @param array<string, mixed> $rule
     * @return list<string>
     */
    private static function values(array $rule): array
    {
        return array_values(array_filter(
            array_map(static fn(mixed $value): string => Cast::toString($value), (array) ($rule['values'] ?? [])),
            static fn(string $value): bool => $value !== '',
        ));
    }

    /**
     * The key set for a calculated-field rule, read once from the rollup the field
     * declares instead of once per candidate file.
     *
     * The whole-library GROUP BY behind a calculated filter is paid either way: it is what
     * the field means. What the correlated form adds on top is a rowid lookup into
     * `media_files` for the join key, per live file, in sort order. Reading the matching
     * ids here turns that into one pass, and when
     * {@see CalculatedRollupMaterializer} has already put the rollup in a TEMP table for
     * this request the pass joins that instead of grouping again.
     *
     * Measured on the 138,400-file reference library, `calc_file.duplicate_group_size > 1`
     * (about 42 matching files) per `/ui/media` request: about 3,470 MB and 620 ms correlated,
     * about 28 MB and 72 ms as a key set.
     *
     * @param string[] $values
     */
    private static function calculatedFilterSetSource(
        string $fingerprint,
        string $source,
        string $field,
        string $operator,
        array $values,
        SqlPlaceholderAllocator $alloc,
        bool $materializedRollups,
    ): ?FilterSetSource {
        if (($operator === 'is_null' || $operator === 'is_not_null') && CalculatedFieldCatalog::neverEmpty($source, $field)) {
            // Every file has a value, so the rule reads no table and needs no set.
            return null;
        }
        $derivedKeys = CalculatedFieldCatalog::derivedTablesFor($source, $field);
        $grouped = CalculatedFieldCatalog::perFileRows($source, $field) !== null || CalculatedFieldCatalog::valueRows($source, $field) !== null;
        if ($derivedKeys === [] && $grouped && in_array($operator, ['eq', 'gt', 'gte', 'lt', 'lte'], true)) {
            // A count of a file's rows reads them once grouped by file, so the page and the count
            // share that pass through the set. The rule's own condition is that grouped list,
            // which each statement builds in full, so the set is kept at any size its cap allows.
            $condition = FilterValueConditions::buildCalculatedFieldCondition($source, $field, $operator, $values, $alloc);

            return $condition === null ? null : new FilterSetSource(
                $fingerprint,
                'id',
                'SELECT mf.id AS id FROM media_files mf WHERE mf.deleted_at IS NULL AND (' . $condition->sql . ')',
                $condition->bindings,
                listsEveryMatch: true,
            );
        }
        if ($derivedKeys === []) {
            // Any other per-file correlated aggregate is already sub-millisecond per row; it has
            // no rollup to share and nothing to gain from a set.
            return null;
        }

        $condition = FilterValueConditions::buildCalculatedFieldCondition($source, $field, $operator, $values, $alloc);
        if ($condition === null) {
            return null;
        }

        $needs = CalculatedFieldCatalog::identityJoinsFor($derivedKeys);
        $joins = [];
        if ($needs !== '') {
            $joins[] = 'LEFT JOIN media_items mi ON mi.id = mf.media_item_id';
            $joins[] = 'LEFT JOIN media_entry_items mei_primary ON mei_primary.media_item_id = mi.id AND mei_primary.position = 1';
        }
        if ($needs === 'entries') {
            $joins[] = 'LEFT JOIN media_entries me ON me.id = mei_primary.media_entry_id';
        }
        foreach (CalculatedFieldCatalog::derivedJoins($derivedKeys, $materializedRollups) as $join) {
            $joins[] = $join;
        }

        // Walking media_files in the rollup's own key order turns one random probe per
        // file into a sequential read of the rollup's B-tree; see DERIVED_TABLES'
        // `scan_index`.
        $scanIndex = CalculatedFieldCatalog::scanIndexFor($derivedKeys);
        $indexedBy = $scanIndex === null ? '' : ' INDEXED BY ' . $scanIndex;

        return new FilterSetSource(
            $fingerprint,
            'id',
            'SELECT mf.id AS id FROM media_files mf' . $indexedBy . ' ' . implode(' ', $joins)
            . ' WHERE mf.deleted_at IS NULL AND (' . $condition->sql . ')',
            $condition->bindings,
        );
    }

    /**
     * The key set for a rule the outer query answers through a LEFT-JOINed satellite row,
     * read from the satellite side.
     *
     * `media_files`-grain satellites (`mediainfo_general_tracks`, `mediainfo_music_tags`,
     * `mediamanager_files`, `media_file_releases`) yield `media_file_id` directly. Title-grain ones reach
     * `media_items` and yield its id, which is `mf.media_item_id`; those carry the same
     * winning-row condition the outer join picks with, so the set can never contain a
     * file matched on a row the joined form would not have looked at.
     *
     * @param string[] $values
     */
    private static function joinedSatelliteFilterSetSource(
        string $fingerprint,
        string $source,
        string $field,
        string $operator,
        array $values,
        SqlPlaceholderAllocator $alloc,
        bool $leaveOutWaiting = false,
    ): ?FilterSetSource {
        $fieldMeta = FilterValueConditions::resolveFilterFieldMeta($source, $field);
        $jsonArrayField = MediaColumnReferenceCatalog::holdsJsonNameList($source, $field);

        $fileGrain = [
            'general' => 'mediainfo_general_tracks',
            'music' => 'mediainfo_music_tags',
            'mediamanager_file' => 'mediamanager_files',
            'release' => 'media_file_releases',
        ];
        if (isset($fileGrain[$source])) {
            $condition = $jsonArrayField
                ? FilterValueConditions::buildJsonTextArrayCondition(FilterColumns::qualifiedColumn('_fs', $source, $field), $operator, $values, $alloc)
                : FilterValueConditions::buildColumnCondition(FilterColumns::qualifiedColumn('_fs', $source, $field), $operator, $values, $fieldMeta, $alloc);

            // A general row whose value of the field waits meets no rule, see WaitingMediaInfo.
            $leaveOut = $leaveOutWaiting && $source === 'general' ? WaitingMediaInfo::generalRowLeaveOutSql('_fs', $field) : null;

            return $condition === null ? null : new FilterSetSource(
                $fingerprint,
                'id',
                'SELECT _fs.media_file_id AS id FROM ' . $fileGrain[$source] . ' _fs'
                . ' WHERE _fs.media_file_id IS NOT NULL AND (' . $condition->sql . ')' . ($leaveOut === null ? '' : ' AND ' . $leaveOut),
                $condition->bindings,
            );
        }

        if ($source === 'title' && $field === 'release_date') {
            $select = FilterColumns::shownDateSemiJoinSelect(static fn(string $column): ?SqlFragment => FilterValueConditions::buildColumnCondition($column, $operator, $values, $fieldMeta, $alloc));

            return $select === null ? null : new FilterSetSource($fingerprint, 'media_item_id', $select->sql, $select->bindings);
        }
        if ($source === 'title') {
            // The sources a title's details came from are the keys of a JSON object.
            $condition = match (true) {
                MediaColumnReferenceCatalog::holdsJsonNameKeys($source, $field) => FilterValueConditions::buildJsonObjectKeyCondition(FilterColumns::qualifiedColumn('_smt', $source, $field), $operator, FilterValueConditions::metadataSourceKeys($values), $alloc),
                $jsonArrayField => FilterValueConditions::buildJsonTextArrayCondition(FilterColumns::qualifiedColumn('_smt', $source, $field), $operator, $values, $alloc),
                default => FilterValueConditions::buildColumnCondition(FilterColumns::qualifiedColumn('_smt', $source, $field), $operator, $values, $fieldMeta, $alloc),
            };

            return $condition === null ? null : new FilterSetSource(
                $fingerprint,
                'media_item_id',
                'SELECT _smi.id AS id FROM ' . FilterColumns::titleSemiJoinSource($field) . '
                    WHERE (' . $condition->sql . ')',
                $condition->bindings,
            );
        }

        if ($source === 'mediamanager_title') {
            $condition = $jsonArrayField
                ? FilterValueConditions::buildJsonTextArrayCondition(FilterColumns::qualifiedColumn('_sst', $source, $field), $operator, $values, $alloc)
                : FilterValueConditions::buildColumnCondition(FilterColumns::qualifiedColumn('_sst', $source, $field), $operator, $values, $fieldMeta, $alloc);

            return $condition === null ? null : new FilterSetSource(
                $fingerprint,
                'media_item_id',
                'SELECT _smi.id AS id FROM mediamanager_titles _sst
                    JOIN media_items _smi ON _smi.media_title_id = _sst.media_title_id
                    WHERE (' . $condition->sql . ')
                      AND _sst.id = ' . MediaManagerWinningRow::titleWinningIdSubquery('_sst.media_title_id'),
                $condition->bindings,
            );
        }

        return self::mediaServerTitleFilterSetSource(
            $fingerprint,
            $source,
            $field,
            $operator,
            $values,
            $alloc,
        );
    }

    /**
     * Reads one winning media-server row per canonical title, then applies the filter.
     *
     * The former source joined every matching title to all of its media items. A broad
     * field such as `plex_title.guid is_not_null` therefore yielded roughly 136,800 keys,
     * crossed the file-key cap and made every request query repeat the winning-row sort
     * for every file. Ranking 14,000 server rows once and carrying title ids keeps the set
     * small enough to share across the whole request.
     *
     * @param string[] $values
     */
    public static function mediaServerTitleFilterSetSource(
        string $fingerprint,
        string $source,
        string $field,
        string $operator,
        array $values,
        SqlPlaceholderAllocator $alloc,
    ): ?FilterSetSource {
        $parsed = MediaServerColumnGroups::parse($source);
        if ($parsed === null || $parsed['grain'] !== 'title' || $parsed['service'] === null) {
            return null;
        }
        if ($field === 'library_title') {
            return self::mediaServerTitleLibrarySource($fingerprint, $source, $parsed['service'], $operator, $values, $alloc);
        }

        $valueExpression = FilterColumns::qualifiedColumn('_mst', $source, $field);

        $fieldMeta = FilterValueConditions::resolveFilterFieldMeta($source, $field);
        $jsonArrayField = MediaColumnReferenceCatalog::holdsJsonNameList($source, $field);
        $condition = $jsonArrayField
            ? FilterValueConditions::buildJsonTextArrayCondition('_ranked.filter_value', $operator, $values, $alloc)
            : FilterValueConditions::buildColumnCondition('_ranked.filter_value', $operator, $values, $fieldMeta, $alloc);
        if ($condition === null) {
            return null;
        }

        $service = $parsed['service'];
        if (in_array($field, self::NARROW_LIST_FIELDS, true) && in_array($operator, self::NARROW_LIST_OPERATORS, true)) {
            $condition = FilterValueConditions::buildJsonTextArrayCondition($valueExpression, $operator, $values, $alloc);
            if ($condition === null) {
                return null;
            }
            $winner = 'SELECT _win.id FROM mediaserver_titles _win'
                . ' JOIN media_titles mtk ON mtk.id = _win.media_title_id'
                . ' WHERE _win.media_title_id = _mst.media_title_id'
                . MediaServerWinningRow::servicePredicate('_win', $service)
                . MediaServerWinningRow::usedPredicate('_win')
                . MediaServerWinningRow::inUsePredicate('_win')
                . ' ORDER BY ' . MediaServerWinningRow::titleOrderBy('_win', 'mtk.kind') . ' LIMIT 1';

            return new FilterSetSource(
                $fingerprint,
                'media_title_id',
                'SELECT _mst.media_title_id AS id FROM mediaserver_titles _mst'
                . ' WHERE _mst.service = ' . $service->sqlLiteral()
                . MediaServerWinningRow::inUsePredicate('_mst')
                . ' AND (' . $condition->sql . ')'
                . ' AND _mst.id = (' . $winner . ')',
                $condition->bindings,
            );
        }

        $ranked = 'SELECT _mst.media_title_id, ' . $valueExpression . ' AS filter_value,'
            . ' ROW_NUMBER() OVER (PARTITION BY _mst.media_title_id ORDER BY '
            . MediaServerWinningRow::titleOrderBy('_mst', 'mtk.kind') . ') AS winner_rank'
            . ' FROM mediaserver_titles _mst'
            . ' JOIN media_titles mtk ON mtk.id = _mst.media_title_id'
            . ' WHERE _mst.service = ' . $service->sqlLiteral()
            . MediaServerWinningRow::usedPredicate('_mst')
            . MediaServerWinningRow::inUsePredicate('_mst');

        return new FilterSetSource(
            $fingerprint,
            'media_title_id',
            'SELECT _ranked.media_title_id AS id FROM (' . $ranked . ') _ranked'
            . ' WHERE _ranked.winner_rank = 1 AND (' . $condition->sql . ')',
            $condition->bindings,
        );
    }

    /**
     * The titles a Library rule matches, over every library of the service that holds the
     * title rather than the winning row's alone, as the Library column lists them.
     *
     * @param string[] $values
     */
    private static function mediaServerTitleLibrarySource(
        string $fingerprint,
        string $source,
        MediaServerService $service,
        string $operator,
        array $values,
        SqlPlaceholderAllocator $alloc,
    ): ?FilterSetSource {
        $condition = FilterValueConditions::buildColumnCondition(
            '_mst_lib.title',
            $operator,
            $values,
            FilterValueConditions::resolveFilterFieldMeta($source, 'library_title'),
            $alloc,
        );
        if ($condition === null) {
            return null;
        }
        $sql = 'SELECT DISTINCT _mst.media_title_id AS id FROM mediaserver_titles _mst'
            . ' JOIN mediaserver_libraries _mst_lib'
            . ' ON _mst_lib.connection_id = _mst.connection_id AND _mst_lib.remote_library_id = _mst.remote_library_id'
            . ' WHERE _mst.service = ' . $service->sqlLiteral()
            . MediaServerWinningRow::usedPredicate('_mst')
            . MediaServerWinningRow::inUsePredicate('_mst')
            . ' AND (' . $condition->sql . ')';

        return new FilterSetSource($fingerprint, 'media_title_id', $sql, $condition->bindings);
    }

    /**
     * A rule on an NFO file's column, read as `_nf`.
     *
     * @param string[] $values
     */
    public static function nfoFileCondition(string $field, string $operator, array $values, SqlPlaceholderAllocator $alloc): ?SqlFragment
    {
        $column = FilterColumns::qualifiedColumn('_nf', NfoColumnGroups::FILE, $field);

        return MediaColumnReferenceCatalog::holdsJsonNameList(NfoColumnGroups::FILE, $field)
            ? FilterValueConditions::buildJsonTextArrayCondition($column, $operator, $values, $alloc)
            : FilterValueConditions::buildColumnCondition($column, $operator, $values, FilterValueConditions::resolveFilterFieldMeta(NfoColumnGroups::FILE, $field), $alloc);
    }

    /**
     * The titles whose winning row of one metadata provider, or whose NFO file, satisfies a rule. A
     * title holds one row per connection, so the winner is a seek per matching row rather than a
     * ranking.
     *
     * @param string[] $values
     */
    public static function metadataProviderTitleFilterSetSource(
        string $fingerprint,
        string $source,
        string $field,
        string $operator,
        array $values,
        SqlPlaceholderAllocator $alloc,
    ): ?FilterSetSource {
        $parsed = MetadataProviderColumnGroups::parse($source);
        if ($source !== NfoColumnGroups::TITLE && ($parsed === null || !MetadataProviderColumnGroups::isGrain($source, 'title'))) {
            return null;
        }

        $column = FilterColumns::qualifiedColumn('_mpt', $source, $field);
        if (MetadataProviderColumnGroups::isDetails($source) && MetadataProviderDetailLinks::isField($field)) {
            $condition = self::detailLinkCondition($field, $operator, $values, $alloc);
        } elseif (MetadataProviderDetailFields::isListField($source, $field)) {
            $condition = self::detailFieldCondition($field, $operator, $values, $alloc);
        } else {
            $condition = MediaColumnReferenceCatalog::holdsJsonNameList($source, $field)
                ? FilterValueConditions::buildJsonTextArrayCondition($column, $operator, $values, $alloc)
                : FilterValueConditions::buildColumnCondition($column, $operator, $values, FilterValueConditions::resolveFilterFieldMeta($source, $field), $alloc);
        }
        if ($condition === null) {
            return null;
        }
        if ($parsed === null) {
            return new FilterSetSource(
                $fingerprint,
                'media_title_id',
                'SELECT _mpt.media_title_id AS id FROM nfo_titles _mpt WHERE _mpt.is_winner = 1 AND (' . $condition->sql . ')',
                $condition->bindings,
            );
        }

        return new FilterSetSource(
            $fingerprint,
            'media_title_id',
            'SELECT _mpt.media_title_id AS id FROM metadataprovider_titles _mpt'
            . ' WHERE _mpt.service = ' . MetadataProviderColumnGroups::sqlLiteral($parsed['type'])
            . ' AND (' . $condition->sql . ')'
            . ' AND _mpt.id = ' . MetadataProviderWinningRow::titleIdSubquery('_mpt.media_title_id', $parsed['type']),
            $condition->bindings,
        );
    }

    /**
     * A rule on one of a provider's Details lists, {@see MetadataProviderDetailLinks}, which reads the
     * names the title row `_mpt` links to. It reads as a genres list does: `eq` and `contains`
     * match when one name does, `neq` and `not_contains` when none does, and `is_null` when the
     * row links to no name.
     *
     * @param string[] $values
     */
    private static function detailLinkCondition(string $field, string $operator, array $values, SqlPlaceholderAllocator $alloc): ?SqlFragment
    {
        $link = MetadataProviderDetailLinks::linkSql($field, '_mpt');
        if ($link === null) {
            return null;
        }
        if ($operator === 'is_null' || $operator === 'is_not_null') {
            return new SqlFragment(($operator === 'is_null' ? 'NOT ' : '') . 'EXISTS (SELECT 1 FROM ' . $link['from'] . ')', []);
        }
        $inner = FilterValueConditions::buildColumnCondition(
            $link['value'],
            FilterValueConditions::positiveOperator($operator),
            $values,
            ['type' => 'text', 'value_type' => 'enum'],
            $alloc,
        );
        if ($inner === null) {
            return null;
        }

        // The names that match are few next to the rows of the provider, so the set of the titles
        // linked to one of them is read once, from the name's side, and each row is looked up in it.
        return new SqlFragment(
            '(_mpt.media_title_id, _mpt.connection_id) ' . (FilterValueConditions::isNegativeOperator($operator) ? 'NOT ' : '')
            . 'IN (SELECT ' . $link['linked'] . ' FROM ' . $link['byValue'] . ' WHERE ' . $inner->sql . ')',
            $inner->bindings,
        );
    }

    /**
     * The test that the title row `_mpt` holds an item of a Details field the rule keeps. The
     * callers hand a positive operator, and a negative rule or `is_null` keeps the titles outside
     * this set, so a negative operator here builds nothing.
     *
     * @param string[] $values
     */
    private static function detailFieldCondition(string $field, string $operator, array $values, SqlPlaceholderAllocator $alloc): ?SqlFragment
    {
        if ($operator === 'is_not_null') {
            return MetadataProviderDetailFields::conditionSql($field, '_mpt', null, false);
        }
        if ($operator === 'is_null' || FilterValueConditions::isNegativeOperator($operator)) {
            return null;
        }
        $item = FilterValueConditions::buildColumnCondition('item', $operator, $values, ['type' => 'text', 'value_type' => 'enum'], $alloc);

        return $item === null ? null : MetadataProviderDetailFields::conditionSql($field, '_mpt', $item, false);
    }

    /** One collected unit, flattened to the statement the materializer runs. */
    public static function filterSetSource(string $fingerprint, ChildScopedPredicate $predicate): FilterSetSource
    {
        return new FilterSetSource(
            $fingerprint,
            $predicate->keyColumn,
            $predicate->keySelectSql(),
            $predicate->bindings,
        );
    }
}
