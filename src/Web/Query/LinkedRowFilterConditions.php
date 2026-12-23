<?php

declare(strict_types=1);

namespace App\Web\Query;

use App\Connections\Registry\ConnectionInUseSql;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Library\Exclusions\EnrichmentScopePredicate;
use App\Library\Exclusions\ScanExclusionPolicy;
use App\MediaServer\MediaServerService;
use App\MediaServer\Support\MediaServerColumnGroups;
use App\MediaServer\Support\MediaServerWinningRow;
use App\MediaTable\Fields\EpisodeOrdinal;
use App\MediaTable\Fields\MediaColumnReferenceCatalog;
use App\MetadataProvider\Support\MetadataProviderColumnGroups;
use App\MetadataProvider\Support\MetadataProviderWinningRow;
use App\Nfo\Source\NfoColumnGroups;
use App\Nfo\Source\NfoWinningRow;

/**
 * Compiles filters answered by rows linked to a file rather than joined to it: volume and
 * entry satellites, media-server file rows, the winning media-server title and the
 * presence of a satellite row.
 */
final class LinkedRowFilterConditions
{
    /**
     * Compiles the non-materialized form of a media-server title rule.
     *
     * A positive operator matches only a winning row that satisfies the rule. `is_null` and a
     * negative operator are the complement of `is_not_null` and of the positive form, so they
     * also match a title with no row for that service and a file with no canonical title.
     *
     * @param string[] $values
     */
    public static function buildMediaServerTitleWinnerCondition(
        string $source,
        string $field,
        string $operator,
        array $values,
        SqlPlaceholderAllocator $alloc,
    ): ?SqlFragment {
        $filterSource = FilterSetSourceBuilder::mediaServerTitleFilterSetSource(
            '',
            $source,
            $field,
            self::complementedOperator($operator),
            $values,
            $alloc,
        );

        return $filterSource === null ? null : self::titleMembership($operator, $filterSource);
    }

    /** The operator whose matches the rule reads, which for `is_null` and a negative rule it then leaves out. */
    private static function complementedOperator(string $operator): string
    {
        return $operator === 'is_null' ? 'is_not_null' : FilterValueConditions::positiveOperator($operator);
    }

    /** Whether the rule matches the files {@see complementedOperator()} does not. */
    private static function complements(string $operator): bool
    {
        return $operator === 'is_null' || FilterValueConditions::isNegativeOperator($operator);
    }

    /** Tests a file's item against the items of a title key set, or against the items outside it. */
    private static function titleMembership(string $operator, FilterSetSource $titles): SqlFragment
    {
        $items = 'SELECT _set_item.id FROM media_items _set_item'
            . ' WHERE _set_item.media_title_id IN (' . $titles->keySelectSql . ')';

        return new SqlFragment(
            self::complements($operator)
                ? '(mf.media_item_id IS NULL OR mf.media_item_id NOT IN (' . $items . '))'
                : TitleRelationFilterConditions::MEDIA_ITEM_SEMI_JOIN_MARKER . $items . ')',
            $titles->bindings,
        );
    }

    /**
     * Compiles a metadata provider title rule, read from the winning row of that provider, the
     * way {@see buildMediaServerTitleWinnerCondition()} reads a media server's. A query of one
     * page seeks each row's title instead, because the semi-join reads every row the provider
     * holds, 130 ms to 1 s on a large library.
     *
     * @param string[] $values
     */
    public static function buildMetadataProviderTitleCondition(
        string $source,
        string $field,
        string $operator,
        array $values,
        SqlPlaceholderAllocator $alloc,
        bool $onePage = false,
    ): ?SqlFragment {
        $filterSource = FilterSetSourceBuilder::metadataProviderTitleFilterSetSource(
            '',
            $source,
            $field,
            self::complementedOperator($operator),
            $values,
            $alloc,
        );
        if ($filterSource === null) {
            return null;
        }

        if ($onePage) {
            return new SqlFragment(
                (self::complements($operator) ? 'NOT ' : '') . 'EXISTS (' . $filterSource->keySelectSql
                . ' AND _mpt.media_title_id = (SELECT _mpt_item.media_title_id FROM media_items _mpt_item WHERE _mpt_item.id = mf.media_item_id))',
                $filterSource->bindings,
            );
        }

        return self::titleMembership($operator, $filterSource);
    }

    /**
     * Compiles a rule on a video's NFO file, read from the files that satisfy it. A query of one page
     * seeks each row's file instead.
     *
     * @param string[] $values
     */
    public static function buildNfoFileCondition(string $field, string $operator, array $values, SqlPlaceholderAllocator $alloc, bool $onePage = false): ?SqlFragment
    {
        $condition = FilterSetSourceBuilder::nfoFileCondition($field, self::complementedOperator($operator), $values, $alloc);
        if ($condition === null) {
            return null;
        }
        $not = self::complements($operator) ? 'NOT ' : '';
        if ($onePage) {
            return new SqlFragment(
                $not . 'EXISTS (SELECT 1 FROM nfo_files _nf WHERE _nf.id = ' . NfoWinningRow::fileIdSubquery('mf') . ' AND (' . $condition->sql . '))',
                $condition->bindings,
            );
        }
        $files = NfoWinningRow::fileIdsWhere($condition);

        return new SqlFragment('mf.id ' . $not . 'IN (' . $files->sql . ')', $files->bindings);
    }

    /**
     * Entry-linked filters, in the correlated form. A negative rule matches a file none of
     * whose entries satisfies the positive form, and `is_null` a file with an entry that has no
     * value. Both match a file with no entry.
     *
     * @param array<int|string, string> $values
     */
    public static function buildAnyLinkedEntryCondition(string $source, string $field, string $operator, array $values, SqlPlaceholderAllocator $alloc, ?FilterReach $reach = null): ?SqlFragment
    {
        return self::anyRowCondition(
            $operator,
            self::linkedEntryPredicate($source, $field, FilterValueConditions::positiveOperator($operator), $values, $alloc),
            $reach,
        );
    }

    /**
     * A rule on rows a file can have several of, or none of. `$predicate` holds the rule itself,
     * or the positive form of a negative one.
     */
    private static function anyRowCondition(string $operator, ?ChildScopedPredicate $predicate, ?FilterReach $reach): ?SqlFragment
    {
        if ($predicate === null) {
            return null;
        }
        if ($operator === 'is_null') {
            return $predicate->anyOrNoRowFragment($reach);
        }
        // A statement that reads the whole library, as a count does, reads the child table once.
        // So does a page of `is_not_null`, whose matches can lie far apart in the table's order,
        // where a probe per file walks the whole library and the one pass reads only the links.
        if ($reach?->everyFile === true || $operator === 'is_not_null') {
            return $predicate->inSetFragment(FilterValueConditions::isNegativeOperator($operator), mostRows: $operator === 'is_not_null');
        }
        $exists = $predicate->existsFragment();

        return FilterValueConditions::isNegativeOperator($operator) ? new SqlFragment('NOT ' . $exists->sql, $exists->bindings) : $exists;
    }

    /**
     * Entry-linked filters must inspect every junction row while leaving the
     * outer media-file query at one row per file.
     *
     * The junction is reached from `mf.media_item_id` alone, so the predicate is
     * child-scoped. {@see ChildScopedPredicate} renders it as a correlated EXISTS, or as the
     * key set {@see FilterSetMaterializer} may substitute.
     *
     * @param array<int|string, string> $values
     */
    public static function linkedEntryPredicate(string $source, string $field, string $operator, array $values, SqlPlaceholderAllocator $alloc): ?ChildScopedPredicate
    {
        $fieldMeta = FilterValueConditions::resolveFilterFieldMeta($source, $field);
        $derived = $source === 'entry' && $field === EpisodeOrdinal::FIELD;
        $column = match (true) {
            $derived => EpisodeOrdinal::sql(
                FilterColumns::qualifiedColumn('mvo_filter', 'volume', 'number'),
                FilterColumns::qualifiedColumn('me_filter', 'entry', 'number'),
            ),
            $source === 'volume' => FilterColumns::qualifiedColumn('mvo_filter', $source, $field),
            $source === 'entry' => FilterColumns::qualifiedColumn('me_filter', $source, $field),
            $source === 'mediamanager_volume' => FilterColumns::qualifiedColumn('mmv_filter', $source, $field),
            $source === 'mediamanager_entry' => FilterColumns::qualifiedColumn('mme_filter', $source, $field),
            FilterColumns::isMediaServerGrain($source, 'volume'), FilterColumns::isMediaServerGrain($source, 'entry')
                => FilterColumns::qualifiedColumn(FilterColumns::mediaServerFilterAlias($source), $source, $field),
            MetadataProviderColumnGroups::isGrain($source, 'volume'), MetadataProviderColumnGroups::isGrain($source, 'entry'),
            MetadataProviderColumnGroups::isGrain($source, 'match')
                => FilterColumns::qualifiedColumn(FilterColumns::metadataProviderFilterAlias($source), $source, $field),
            $source === NfoColumnGroups::VOLUME => FilterColumns::qualifiedColumn('nfov_filter', $source, $field),
            $source === NfoColumnGroups::ENTRY => FilterColumns::qualifiedColumn('nfoe_filter', $source, $field),
            default => null,
        };
        if ($column === null) {
            return null;
        }
        // The packed ordinal is an expression rather than a column, so it has no affinity
        // to coerce a TEXT-bound value with, and it routes the way a calculated field does.
        $condition = match (true) {
            $derived => FilterValueConditions::buildExpressionCondition($column, $operator, $values, $fieldMeta, $alloc),
            MediaColumnReferenceCatalog::holdsJsonNameList($source, $field) => FilterValueConditions::buildJsonTextArrayCondition($column, $operator, $values, $alloc),
            default => FilterValueConditions::buildColumnCondition($column, $operator, $values, $fieldMeta, $alloc),
        };
        if ($condition === null) {
            return null;
        }
        $satelliteJoin = match ($source) {
            'mediamanager_volume' => ' JOIN mediamanager_volumes mmv_filter ON mmv_filter.media_volume_id = mvo_filter.id AND ' . ConnectionInUseSql::predicate('mmv_filter.connection_id'),
            'mediamanager_entry' => ' JOIN mediamanager_entries mme_filter ON mme_filter.media_entry_id = me_filter.id AND ' . ConnectionInUseSql::predicate('mme_filter.connection_id'),
            NfoColumnGroups::VOLUME => ' ' . NfoWinningRow::volumeJoin('nfov_filter', 'mvo_filter.media_title_id', FilterColumns::qualifiedColumn('mvo_filter', 'volume', 'number')),
            NfoColumnGroups::ENTRY => ' ' . NfoWinningRow::entryJoin('nfoe_filter', 'me_filter.id'),
            default => MetadataProviderColumnGroups::parse($source) !== null
                ? FilterColumns::metadataProviderEntryFilterJoin($source)
                : FilterColumns::mediaServerEntryFilterJoin($source),
        };

        // media_volumes carries the volume number and is the parent a volume-grain
        // satellite hangs off, so a volume rule needs it. An entry-grain rule references
        // nothing on it, and joining it anyway costs one more B-tree descent inside a
        // subquery the correlated form runs once per candidate file.
        $volumeJoin = str_contains($satelliteJoin . $column, 'mvo_filter')
            ? '
             JOIN media_volumes mvo_filter ON mvo_filter.id = me_filter.media_volume_id'
            : '';

        return new ChildScopedPredicate(
            'media_item_id',
            'mei_filter.media_item_id',
            'media_entry_items mei_filter
             JOIN media_entries me_filter ON me_filter.id = mei_filter.media_entry_id' . $volumeJoin . $satelliteJoin,
            '',
            $condition->sql,
            $condition->bindings,
            // The UNIQUE (media_item_id, position) index, which reads the links in the order of their items.
            'INDEXED BY sqlite_autoindex_media_entry_items_2',
        );
    }

    /**
     * Builds a filter condition for a media-server `*_file` field as an EXISTS over the
     * file's satellite rows, so a file present in two libraries matches when *either*
     * row satisfies the rule (the 1:N analog of the single-row mediamanager_file filter).
     *
     * Each group scopes the EXISTS with `AND service = '<service>'`, so a rule on one
     * server's data can never match another server's row. A negated rule matches a file none
     * of whose rows satisfies the positive form, so "Library is not TV Shows" leaves out a file
     * in TV Shows and Documentary Shows and keeps one the server does not list. `is_null` finds
     * a row without a value, and a file the server does not list.
     *
     * @param string $source the file-grain group key (`plex_file`, `jellyfin_file`, …)
     * @param string[] $values
     */
    public static function buildMediaServerFileExistsCondition(string $source, string $field, string $operator, array $values, SqlPlaceholderAllocator $alloc, ?FilterReach $reach = null): ?SqlFragment
    {
        return self::anyRowCondition(
            $operator,
            self::mediaServerFilePredicate($source, $field, FilterValueConditions::positiveOperator($operator), $values, $alloc),
            $reach,
        );
    }

    /**
     * Compiles a `mediamanager_file.custom_formats` rule over the file's rows in
     * `mediamanager_file_custom_formats`.
     *
     * `eq` matches a file holding any named format and `is_not_null` one holding any format.
     * `neq` and `is_null` are their negations, so they also match a file with no row at all.
     *
     * @param string[] $values
     */
    public static function buildCustomFormatCondition(string $operator, array $values, SqlPlaceholderAllocator $alloc): ?SqlFragment
    {
        $positive = match ($operator) {
            'eq', 'neq' => 'eq',
            'is_null', 'is_not_null' => 'is_not_null',
            default => null,
        };
        $predicate = $positive === null ? null : self::customFormatPredicate($positive, $values, $alloc);
        if ($predicate === null) {
            return null;
        }
        $exists = $predicate->existsFragment();

        return $positive === $operator ? $exists : new SqlFragment('NOT ' . $exists->sql, $exists->bindings);
    }

    /**
     * The positive custom format rule in the child-scoped form, read as a key set by
     * {@see FilterSetSourceBuilder}. A name matches its `mediamanager_custom_formats` row ignoring
     * ASCII case, as the rule resolver matched names.
     *
     * @param string[] $values
     */
    public static function customFormatPredicate(string $operator, array $values, SqlPlaceholderAllocator $alloc): ?ChildScopedPredicate
    {
        $from = 'mediamanager_files _cf_file'
            . ' JOIN mediamanager_file_custom_formats _cf_link ON _cf_link.mediamanager_file_id = _cf_file.id'
            . ' AND ' . ConnectionInUseSql::predicate('_cf_file.connection_id');
        if ($operator === 'is_not_null') {
            return new ChildScopedPredicate('id', '_cf_file.media_file_id', $from, '', '1 = 1', []);
        }
        if ($operator !== 'eq') {
            return null;
        }

        $placeholders = [];
        $bindings = [];
        foreach ($values as $value) {
            $name = trim($value);
            if ($name === '') {
                continue;
            }
            $placeholder = $alloc->next();
            $placeholders[] = $placeholder;
            $bindings[$placeholder] = [$name, SQLITE3_TEXT];
        }
        if ($placeholders === []) {
            return null;
        }

        return new ChildScopedPredicate(
            'id',
            '_cf_file.media_file_id',
            $from . ' JOIN mediamanager_custom_formats _cf ON _cf.id = _cf_link.mediamanager_custom_format_id',
            '',
            '_cf.name COLLATE NOCASE IN (' . implode(', ', $placeholders) . ')',
            $bindings,
        );
    }

    /**
     * The same predicate in the child-scoped form, so it can also be read as a key set.
     *
     * @param string[] $values
     */
    public static function mediaServerFilePredicate(string $source, string $field, string $operator, array $values, SqlPlaceholderAllocator $alloc): ?ChildScopedPredicate
    {
        $safeField = preg_replace('/[^a-z0-9_]/', '', strtolower($field)) ?? $field;
        if ($safeField === '') {
            return null;
        }
        $parsed = MediaServerColumnGroups::parse($source);
        if ($parsed === null) {
            return null;
        }
        $fieldMeta = FilterValueConditions::resolveFilterFieldMeta($source, $field);

        $scope = $parsed['service'] === null
            ? ''
            : MediaServerWinningRow::servicePredicate('_pf', $parsed['service']);

        // library_title now lives on mediaserver_libraries (SCHEMA_VERSION 18); filter it via a
        // join inside the EXISTS rather than a physical _pf column.
        if ($safeField === 'library_title') {
            $inner = FilterValueConditions::buildColumnCondition('_pfs.title', $operator, $values, $fieldMeta, $alloc);
            if ($inner === null) {
                return null;
            }
            return new ChildScopedPredicate(
                'id',
                '_pf.media_file_id',
                'mediaserver_files _pf'
                . ' LEFT JOIN mediaserver_libraries _pfs ON _pfs.connection_id = _pf.connection_id AND _pfs.remote_library_id = _pf.remote_library_id',
                $scope . MediaServerWinningRow::inUsePredicate('_pf'),
                '(' . $inner->sql . ')',
                $inner->bindings,
            );
        }

        $inner = FilterValueConditions::buildColumnCondition(FilterColumns::qualifiedColumn('_pf', $source, $safeField), $operator, $values, $fieldMeta, $alloc);
        if ($inner === null) {
            return null;
        }

        return new ChildScopedPredicate(
            'id',
            '_pf.media_file_id',
            'mediaserver_files _pf',
            $scope . MediaServerWinningRow::inUsePredicate('_pf'),
            '(' . $inner->sql . ')',
            $inner->bindings,
        );
    }

    /**
     * Compiles a title-grain presence column, media manager or media server linked against
     * missing, to an EXISTS or NOT EXISTS whose SQL mirrors
     * {@see \App\Library\Statistics\LibraryStatisticsCalculator}, so a clicked
     * library-health row shows the set of titles the tooltip counted.
     *
     * Both correlate on the file's media_title mt.id. 'missing' is the negation of 'linked'
     * and uses NOT EXISTS. `eq` and `is_not_null` mean present, `neq` and `is_null` mean
     * missing, and both spellings reach the same SQL.
     *
     * @param string[] $values
     */
    public static function buildPresenceCondition(string $source, string $operator, array $values): SqlFragment
    {
        $anotherWork = self::anotherWorkCondition($source, $operator, $values);
        if ($anotherWork !== null) {
            return $anotherWork;
        }
        // The value sets the natural polarity, where 'linked' means present and 'missing'
        // means absent. With no value the operator sets it, where `is_not_null` means
        // present. A negating operator flips it, so `linked != linked` means missing.
        if ($values !== []) {
            $present = strtolower(implode('', $values)) === 'linked';
        } else {
            $present = $operator === 'is_not_null';
        }
        if ($operator === 'neq') {
            $present = !$present;
        }

        $provider = MetadataProviderColumnGroups::parse($source);
        if ($source === 'mediamanager_title') {
            $exists = 'EXISTS (SELECT 1 FROM mediamanager_titles st WHERE st.media_title_id = mt.id AND COALESCE(CAST(st.remote_id AS INTEGER), 0) > 0 AND '
                . ConnectionInUseSql::predicate('st.connection_id') . ')';
        } elseif ($provider !== null) {
            $exists = MetadataProviderWinningRow::linkedExists('mt.id', $provider['type']);
        } else {
            // The media-server title grain asks whether this title is linked to that
            // server. FilterConditionBuilder passes only a media server title grain, and any
            // other source asks about the first media server in catalog order, because this
            // branch served Plex alone before Jellyfin and Emby joined and Plex is first.
            $parsed = MediaServerColumnGroups::parse($source);
            $service = $parsed['service'] ?? MediaServerService::cases()[0] ?? null;
            if ($service === null) {
                // Nothing is `1 = 0`, for the reason buildMatchStateCondition() gives.
                return SqlFragment::raw($present ? '1 = 0' : '1 = 1');
            }
            $exists = 'EXISTS (SELECT 1 FROM mediaserver_titles pt WHERE pt.media_title_id = mt.id AND '
                . MediaServerWinningRow::linkedPredicate('pt', $service) . ')';
        }

        return SqlFragment::raw($present ? $exists : "NOT {$exists}");
    }

    /**
     * The media server presence value `another_work`, a title with an item of that server that
     * matched another work, correlated on the title as mt.id. Such a title is also missing,
     * because the item feeds it nothing. Null for any other value or source.
     *
     * @param string[] $values
     */
    private static function anotherWorkCondition(string $source, string $operator, array $values): ?SqlFragment
    {
        $service = MediaServerColumnGroups::parse($source)['service'] ?? null;
        if ($service === null || array_map(strtolower(...), $values) !== [MediaServerColumnGroups::ANOTHER_WORK]) {
            return null;
        }
        $exists = 'EXISTS (SELECT 1 FROM mediaserver_titles pt WHERE pt.media_title_id = mt.id'
            . MediaServerWinningRow::servicePredicate('pt', $service)
            . MediaServerWinningRow::inUsePredicate('pt')
            . ' AND pt.matched_another_work = 1)';

        return SqlFragment::raw($operator === 'neq' ? "NOT {$exists}" : $exists);
    }

    /**
     * Compiles a metadata provider's match state, correlated on the title as mt.id. `eq`
     * matches a title in any of the values, `neq` one in none of them, and an empty value list
     * matches nothing or everything. Nothing is `1 = 0`, never a bare `0`, because SQLite folds a
     * bare `0` into the WHERE and then refuses the statement with "no query solution" when it
     * names a partial index of live files, as the Media page's sort indexes are.
     *
     * @param string[] $values
     */
    public static function buildMatchStateCondition(string $source, string $operator, array $values): SqlFragment
    {
        $provider = MetadataProviderColumnGroups::parse($source);
        $labels = MetadataProviderColumnGroups::matchStateLabels();
        $states = array_values(array_filter(array_map(strtolower(...), $values), static fn(string $value): bool => isset($labels[$value])));
        if ($provider === null || $states === []) {
            return SqlFragment::raw($operator === 'neq' ? '1 = 1' : '1 = 0');
        }
        $any = '(' . implode(' OR ', array_map(
            static fn(string $state): string => MetadataProviderWinningRow::matchStateSql('mt.id', $provider['type'], $state),
            $states,
        )) . ')';

        return SqlFragment::raw($operator === 'neq' ? 'NOT ' . $any : $any);
    }

    /**
     * Compiles the MediaInfo presence column, correlated on mf.id, with the SQL
     * {@see \App\Library\Statistics\LibraryStatisticsCalculator} counts the library band's
     * MediaInfo row with.
     *
     * 'analyzed' is a `mediainfo_general_tracks` row. 'missing' is no row on a file the
     * enrichment rules cover, read through {@see EnrichmentScopePredicate}, so a sidecar the
     * rules skip is neither. `neq` negates the value's predicate, which makes `neq analyzed`
     * every file without a row. With no value, `is_not_null` is a row and `is_null` is none.
     *
     * @param string[] $values
     */
    public static function buildMediaInfoPresenceCondition(string $operator, array $values, ScanExclusionPolicy $policy, SqlPlaceholderAllocator $alloc): SqlFragment
    {
        $exists = 'EXISTS (SELECT 1 FROM mediainfo_general_tracks mg WHERE mg.media_file_id = mf.id)';
        if ($values === []) {
            return SqlFragment::raw($operator === 'is_not_null' ? $exists : "NOT {$exists}");
        }

        $negate = $operator === 'neq';
        if (strtolower(implode('', $values)) === 'analyzed') {
            return SqlFragment::raw($negate ? "NOT {$exists}" : $exists);
        }
        if (!$policy->hasEnrichmentRules()) {
            return SqlFragment::raw($negate ? $exists : "NOT {$exists}");
        }

        $covered = EnrichmentScopePredicate::covers($policy, $alloc);
        $missing = "NOT {$exists} AND {$covered->sql}";

        return new SqlFragment($negate ? "NOT ({$missing})" : "({$missing})", $covered->bindings);
    }
}
