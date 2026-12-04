<?php

declare(strict_types=1);

namespace App\Web\Query;

use App\Connections\Registry\ConnectionInUseSql;
use App\Core\Utils\Cast;
use App\MediaManager\MediaManagerWinningRow;
use App\MediaServer\MediaServerService;
use App\MediaServer\Support\MediaServerColumnGroups;
use App\MediaServer\Support\MediaServerWinningRow;
use App\MediaTable\Fields\CalculatedFieldCatalog;
use App\MediaTable\Fields\MediaColumnReferenceCatalog;
use App\MediaTable\Fields\MediaFieldColumns;
use App\MediaTable\Fields\TitleDetailFields;
use App\MetadataProvider\Support\MetadataProviderColumnGroups;
use App\MetadataProvider\Support\MetadataProviderWinningRow;
use App\Nfo\Source\NfoColumnGroups;
use App\Nfo\Source\NfoWinningRow;
use App\Web\Models\MediaQueryState;

/**
 * Decides which tables a media-table statement joins, from its projection, filter rules and
 * request, and emits those joins in the order their correlations need.
 */
final class MediaTableJoins
{
    /** @param string[] $selectColumnKeys
     * @return array<string, mixed>
     */
    public static function resolveTreeDependencies(array $selectColumnKeys): array
    {
        // Calculated columns projected into the tree view need the same outer joins
        // the flat view resolves in resolveDependencies(); the page's rollups join on
        // those aliases (mi, me, mei_primary). Its callers read a page of known files,
        // so they join the page's rollups in place of calc_derived.
        // Projection only: this query has no filter rules and no request-level state.
        return self::composeDependencies(
            MediaColumnReferenceCatalog::requiredGroupsForKeys($selectColumnKeys),
            [],
            self::calculatedKeysFromColumnKeys($selectColumnKeys),
            true,
            readsTitleDetails: self::readsTitleDetails($selectColumnKeys, []),
        );
    }

    /**
     * Whether any of `$columnKeys`, or any operand of `$filterRules`, reads a field that
     * `media_title_details` holds, so the query joins that table beside `media_titles`.
     *
     * @param string[] $columnKeys
     * @param array<int, array<string, mixed>> $filterRules
     */
    public static function readsTitleDetails(array $columnKeys, array $filterRules): bool
    {
        foreach ($columnKeys as $key) {
            [$group, $field] = array_pad(explode('.', $key, 2), 2, '');
            if (TitleDetailFields::holds($group, $field)) {
                return true;
            }
        }
        foreach ($filterRules as $rule) {
            foreach ([$rule, $rule['compare_to'] ?? null] as $operand) {
                if (is_array($operand)
                    && TitleDetailFields::holds(Cast::toString($operand['source'] ?? ''), Cast::toString($operand['field'] ?? ''))
                ) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Extract groups needed by filter rules (for JOIN dependency resolution).
     * Multi-track sources (video/audio/text) use EXISTS, so they don't need a main JOIN.
     *
     * @param array<int, array<string, mixed>> $rules
     * @return string[]
     */
    public static function extractFilterRuleGroups(array $rules): array
    {
        $groups = [];
        foreach ($rules as $rule) {
            if (array_key_exists('compare_to', $rule)) {
                $operands = [$rule, $rule['compare_to']];
                foreach ($operands as $operand) {
                    if (is_array($operand)) {
                        $operandSource = Cast::toString($operand['source'] ?? '');
                        if ($operandSource !== '' && !CalculatedFieldCatalog::isCalculatedSource($operandSource)) {
                            // A provider's and an NFO operand read their winning row by the title's id.
                            $groups[] = MetadataProviderColumnGroups::parse($operandSource) === null && !NfoColumnGroups::isGroup($operandSource) ? $operandSource : 'title';
                        }
                    }
                }
                continue;
            }
            $source = Cast::toString($rule['source'] ?? '');
            if ($source === '' || isset(TrackFilterConditions::FILTER_MULTI_TRACK_MAP[$source])) {
                continue;
            }
            $field = Cast::toString($rule['field'] ?? '');

            // A presence column, such as "mediamanager_title.linked", "plex_title.linked" or
            // "general.analyzed", compiles to an EXISTS subquery that reads the satellite
            // tables directly and correlates on media_titles as mt.id. It does not add the
            // satellite title group, which would drag in the winning-row join it does not
            // read, and it needs only the title joined. The media-server check is
            // grain-parsed rather than a literal, so a `linked` rule on jellyfin_title,
            // emby_title or mediaserver_title gets the same suppression as one on
            // plex_title. For the unified group the skipped join is the most expensive of
            // all, being a per-row precedence rank CASE inside the correlated subquery.
            $msParsed = MediaServerColumnGroups::parse($source);
            if ($field === 'linked'
                && ($source === 'mediamanager_title' || ($msParsed !== null && $msParsed['grain'] === 'title'))) {
                $groups[] = 'title';
                continue;
            }
            // Every real media-server title field compiles to a self-contained item
            // semi-join over ranked title ids. The outer query therefore needs no join;
            // projection requests its own winning-row join when a column is visible.
            if ($msParsed !== null && $msParsed['grain'] === 'title') {
                continue;
            }
            // An NFO rule compiles to a set of files or titles of its own, or to an EXISTS.
            if (NfoColumnGroups::isGroup($source)) {
                continue;
            }
            // A metadata provider rule compiles to its own semi-join or EXISTS, except
            // `linked` and `match_state`, which correlate on mt.id.
            if (MetadataProviderColumnGroups::parse($source) !== null) {
                if ($field === 'linked' || $field === 'match_state') {
                    $groups[] = 'title';
                }
                continue;
            }
            // A custom format rule reads mediamanager_file_custom_formats inside its own
            // EXISTS, keyed on mf.id, so it needs no join either.
            if ($field === 'custom_formats' && $source === 'mediamanager_file') {
                continue;
            }
            if ($field === 'analyzed' && $source === 'general') {
                // mediainfo presence correlates on mf.id, the base table, so it needs no
                // extra join.
                continue;
            }

            $groups[] = $source;
        }
        return array_unique($groups);
    }

    /** @param string[] $visibleColumnKeys
     * @return array<string, mixed> `needs_*` booleans plus `calc_derived`, a list of
     *         derived-table keys. See {@see CalculatedFieldCatalog::derivedJoins()}.
     */
    public static function resolveDependencies(MediaQueryState $state, array $visibleColumnKeys, bool $forCount): array
    {
        // A count query projects nothing, so only its filter groups can pull a join in.
        $requestedGroups = $forCount ? [] : MediaColumnReferenceCatalog::requiredGroupsForKeys($visibleColumnKeys);

        $dependencies = self::composeDependencies(
            $requestedGroups,
            self::extractFilterRuleGroups($state->filterRules),
            self::extractCalculatedFieldKeys($state, $visibleColumnKeys, $forCount),
            !$forCount,
            // A free-text search matches against the title, and the title view groups by
            // it; both need the identity chain whatever the projection asks for.
            $state->q !== '' || (!$forCount && $state->view === 'title'),
            // A media-type scope is answered from the entry chain.
            $state->type !== 'all',
            !$forCount && $state->view === 'library',
            self::readsTitleDetails($forCount ? [] : $visibleColumnKeys, $state->filterRules),
        );
        $dependencies['calc_materialized'] = $state->useMaterializedCalcRollups;

        return $dependencies;
    }

    /**
     * The one owner of the `needs_*` join-dependency rule.
     *
     * Every query this class emits resolves its joins here, so a source that starts
     * needing an extra table is wired once. The three entry points differ only in what
     * they can supply: {@see resolveDependencies()} has a whole request (projection,
     * filters and the request-level flags below), {@see resolveTreeDependencies()} has a
     * projection and nothing else, and {@see FolderGroupQueryBuilder::buildSubfolderStructureQuery()} has filter
     * rules and nothing else. Three copies of this rule drift apart in what they fold the
     * calculated-field requirements into.
     *
     * `$requestedGroups` is empty for a query that projects nothing, which is why none of
     * the disjuncts below re-test "is this a count query": a count query cannot request a
     * group in the first place. `$projects` is separate because it also gates the
     * media-server file grain, which is projection-only even when other grains filter.
     *
     * @param string[] $requestedGroups Column groups this query's projection asks for.
     * @param string[] $filterGroups    Column groups this query's filter rules ask for.
     * @param string[] $calcKeys        Calculated-field keys (`source.field`) it references.
     * @param bool $projects            Whether this query projects columns at all.
     * @param bool $needsTitlesForRequest  Request-level reason the title chain is needed.
     * @param bool $needsEntriesForRequest Request-level reason the entry chain is needed.
     * @param bool $readsTitleDetails      Whether a column, sort or rule reads a field in
     *                                     `media_title_details`. See {@see readsTitleDetails()}.
     * @return array<string, mixed> `needs_*` booleans plus `calc_derived`, a list of
     *         derived-table keys. See {@see CalculatedFieldCatalog::derivedJoins()}.
     */
    public static function composeDependencies(
        array $requestedGroups,
        array $filterGroups,
        array $calcKeys,
        bool $projects,
        bool $needsTitlesForRequest = false,
        bool $needsEntriesForRequest = false,
        bool $needsLibraries = false,
        bool $readsTitleDetails = false,
    ): array {
        $needsMediaManagerTitle = in_array('mediamanager_title', $requestedGroups, true)
            || in_array('mediamanager_title', $filterGroups, true);

        $needsMediaManagerVolume = in_array('mediamanager_volume', $requestedGroups, true)
            || in_array('mediamanager_volume', $filterGroups, true);
        $needsMediaManagerEntry = in_array('mediamanager_entry', $requestedGroups, true)
            || in_array('mediamanager_entry', $filterGroups, true);

        // Media-server groups (unified `mediaserver_*` plus one subgroup per service).
        $mediaServerNeeds = self::resolveMediaServerNeeds($requestedGroups, $filterGroups, $projects);
        // Metadata provider groups, joined for a projection or a sort only, because every
        // provider filter compiles to a self-contained semi-join or EXISTS.
        $providerNeeds = $projects ? self::resolveMetadataProviderNeeds($requestedGroups) : [];
        // So do the NFO groups' filters.
        $nfoNeeds = $projects ? array_values(array_intersect(NfoColumnGroups::groups(), $requestedGroups)) : [];

        // Calculated fields resolve to expressions, so their requirements cannot be read
        // off a group name: each one declares the outer joins it references and the
        // grouped derived tables it reads from.
        $calcRequirements = CalculatedFieldCatalog::resolveRequirements($calcKeys);
        $calcNeeds = $calcRequirements['needs'];
        $needsTitleDetails = $readsTitleDetails || in_array('title_details', $calcNeeds, true);

        $needsTitles = $needsTitlesForRequest
            || $needsTitleDetails
            || in_array('title', $requestedGroups, true)
            || in_array('title', $filterGroups, true)
            || in_array('volume', $filterGroups, true)
            || in_array('entry', $filterGroups, true)
            // A People filter's album-level EXISTS references mt.id, so the title must be joined.
            || in_array('people', $filterGroups, true)
            // People DISPLAY columns correlate on mt.id AND mi.id (title + per-track union).
            || in_array('people', $requestedGroups, true)
            || $needsMediaManagerTitle
            || self::mediaServerGrainNeeded($mediaServerNeeds, 'title')
            || self::metadataProviderGrainNeeded($providerNeeds, 'title')
            || in_array(NfoColumnGroups::TITLE, $nfoNeeds, true)
            || in_array('titles', $calcNeeds, true);

        $needsEntries = $needsEntriesForRequest
            || in_array('volume', $requestedGroups, true)
            || in_array('entry', $requestedGroups, true)
            || in_array('volume', $filterGroups, true)
            || in_array('entry', $filterGroups, true)
            || $needsMediaManagerVolume
            || $needsMediaManagerEntry
            || self::mediaServerGrainNeeded($mediaServerNeeds, 'volume')
            || self::metadataProviderGrainNeeded($providerNeeds, 'volume')
            || self::metadataProviderGrainNeeded($providerNeeds, 'entry')
            || self::metadataProviderGrainNeeded($providerNeeds, 'match')
            || array_intersect([NfoColumnGroups::VOLUME, NfoColumnGroups::ENTRY], $nfoNeeds) !== []
            || in_array('entries', $calcNeeds, true);

        // `entries` reaches its volume through mei_primary and me, which the media_items
        // join provides, so either need implies the identity chain, as titles do.
        $needsMediaItems = $needsTitles
            || $needsEntries
            || self::mediaServerGrainNeeded($mediaServerNeeds, 'entry')
            || in_array('media_items', $calcNeeds, true);

        return [
            'calc_derived'        => $calcRequirements['derived'],
            'needs_media_items'   => $needsMediaItems,
            'needs_titles'        => $needsTitles,
            'needs_title_details' => $needsTitleDetails,
            'needs_mediamanager_title' => $needsMediaManagerTitle,
            'needs_mediamanager_volume' => $needsMediaManagerVolume,
            'needs_entries'       => $needsEntries,
            'needs_mediamanager_entry' => $needsMediaManagerEntry,
            'mediaserver_groups'  => $mediaServerNeeds,
            'metadataprovider_groups' => $providerNeeds,
            'nfo_groups'          => $nfoNeeds,
            'needs_general'       => in_array('general', $requestedGroups, true)
                || in_array('general', $filterGroups, true)
                || in_array('general', $calcNeeds, true),
            'needs_mediamanager_file'       => in_array('mediamanager_file', $requestedGroups, true)
                || in_array('mediamanager_file', $filterGroups, true),
            'needs_release'       => in_array('release', $requestedGroups, true)
                || in_array('release', $filterGroups, true),
            'needs_music'         => in_array('music', $requestedGroups, true)
                || in_array('music', $filterGroups, true),
            'needs_libraries'     => $needsLibraries,
        ];
    }

    /**
     * Every calculated `<source>.<field>` key this query touches: the filter rules always,
     * plus the projected columns for a data query. A count query projects nothing, so it
     * only pays for the calculated fields it actually filters on.
     *
     * @param string[] $visibleColumnKeys
     * @return list<string>
     */
    public static function extractCalculatedFieldKeys(MediaQueryState $state, array $visibleColumnKeys, bool $forCount): array
    {
        $keys = self::calculatedKeysFromFilterRules($state->filterRules);

        if (!$forCount) {
            $keys = array_merge($keys, self::calculatedKeysFromColumnKeys($visibleColumnKeys));
        }

        return array_values(array_unique($keys));
    }

    /**
     * The calculated-field keys a rule list references. Shared with
     * {@see FolderGroupQueryBuilder::buildSubfolderStructureQuery()}, which has filter rules and no projection.
     *
     * @param array<int, array<string, mixed>> $filterRules
     * @return list<string>
     */
    public static function calculatedKeysFromFilterRules(array $filterRules): array
    {
        $keys = [];
        foreach ($filterRules as $rule) {
            $operands = [$rule, $rule['compare_to'] ?? null];
            foreach ($operands as $operand) {
                if (!is_array($operand)) {
                    continue;
                }
                $source = Cast::toString($operand['source'] ?? '');
                if (!CalculatedFieldCatalog::isCalculatedSource($source)) {
                    continue;
                }
                $field = Cast::toString($operand['field'] ?? '');
                // A field that always has a value answers is_null and is_not_null without its rollup.
                $presenceOnly = $operand === $rule && !isset($rule['compare_to'])
                    && in_array($rule['operator'] ?? null, ['is_null', 'is_not_null'], true);
                // A rule that reads the field's own value rows joins nothing for it.
                $ownRows = $operand === $rule && !isset($rule['compare_to']) && CalculatedFieldCatalog::valueRows($source, $field) !== null
                    && in_array($rule['operator'] ?? null, ['eq', 'neq', 'gt', 'gte', 'lt', 'lte'], true);
                if ($field !== '' && !$ownRows && !($presenceOnly && CalculatedFieldCatalog::neverEmpty($source, $field))) {
                    $keys[] = $source . '.' . $field;
                }
            }
        }

        return $keys;
    }

    /**
     * The calculated-field keys a projection references. Shared with
     * {@see resolveTreeDependencies()}, which has a projection and no filter rules.
     *
     * @param string[] $columnKeys
     * @return list<string>
     */
    public static function calculatedKeysFromColumnKeys(array $columnKeys): array
    {
        return array_values(array_filter(
            $columnKeys,
            static fn(string $key): bool => CalculatedFieldCatalog::isCalculatedSource(strstr($key, '.', true) ?: ''),
        ));
    }

    /**
     * Which media-server groups this query joins, as `group key => true`.
     *
     * Keeping the answer as a set rather than one flag per group is what lets a service be
     * added to {@see MediaServerService} without touching the three dependency-resolution
     * sites. They ask whether any title-grain group is needed rather than naming groups.
     *
     * The file grain is projection-only: a `*_file` FILTER compiles to an EXISTS over
     * the satellite ({@see FilterConditionBuilder}'s file-grain branch) and never reads
     * the winning-row join, so pulling that join in for a filter would add a correlated
     * subquery per row for nothing.
     *
     * @param string[] $requestedGroups groups the projection/sort asks for
     * @param string[] $filterGroups    groups the filter rules reference
     * @param bool $includeProjection   false for count/filter-only queries, which project nothing
     * @return array<string, bool>
     */
    private static function resolveMediaServerNeeds(array $requestedGroups, array $filterGroups, bool $includeProjection): array
    {
        $needed = [];
        foreach (MediaServerColumnGroups::allGroups() as $group) {
            $key = $group['key'];
            $byFilter = $group['grain'] !== 'file' && in_array($key, $filterGroups, true);
            $byProjection = $includeProjection && in_array($key, $requestedGroups, true);
            if ($byFilter || $byProjection) {
                $needed[$key] = true;
            }
        }

        return $needed;
    }

    /**
     * True when any media-server group of `$grain` is needed. That is the question the
     * identity-chain flags `needs_titles`, `needs_entries` and `needs_media_items` want
     * answered, because all three care about which canonical rows are joined rather than
     * about which service asked.
     *
     * @param array<string, bool> $needed
     */
    private static function mediaServerGrainNeeded(array $needed, string $grain): bool
    {
        foreach (array_keys($needed) as $key) {
            $parsed = MediaServerColumnGroups::parse($key);
            if ($parsed !== null && $parsed['grain'] === $grain) {
                return true;
            }
        }

        return false;
    }

    /**
     * Which metadata provider groups a projection or sort joins, as `group key => true`.
     *
     * @param string[] $requestedGroups
     * @return array<string, bool>
     */
    private static function resolveMetadataProviderNeeds(array $requestedGroups): array
    {
        $needed = [];
        foreach (MetadataProviderColumnGroups::allGroups() as $group) {
            if (in_array($group['key'], $requestedGroups, true)) {
                $needed[$group['key']] = true;
            }
        }

        return $needed;
    }

    /** @param array<string, bool> $needed */
    private static function metadataProviderGrainNeeded(array $needed, string $grain): bool
    {
        foreach (array_keys($needed) as $key) {
            if (MetadataProviderColumnGroups::isGrain($key, $grain)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The LEFT JOINs for every needed metadata provider group of one grain. The title grain
     * correlates on `mt`, and the grains below it on `me` and `mvo`, so each call site sits where
     * its correlation target is in scope.
     *
     * @param array<string, mixed> $dependencies
     * @return list<string>
     */
    public static function metadataProviderJoinsForGrain(array $dependencies, string $grain): array
    {
        $needed = $dependencies['metadataprovider_groups'] ?? [];
        if (!is_array($needed) || $needed === []) {
            return [];
        }

        $joins = [];
        foreach (MetadataProviderColumnGroups::allGroups() as $group) {
            // The Details group reads the title's row, so it joins where the title grain does.
            if (MetadataProviderColumnGroups::rowGrain($group['grain']) !== $grain || !isset($needed[$group['key']])) {
                continue;
            }
            $type = $group['type'];
            $alias = MetadataProviderColumnGroups::alias($type, $group['grain']);
            $winningId = match ($grain) {
                'title'  => MetadataProviderWinningRow::titleIdSubquery('mt.id', $type),
                'volume' => MetadataProviderWinningRow::volumeIdSubquery('me.media_title_id', 'mvo.' . MediaFieldColumns::column('media_volumes', 'number'), $type),
                'match'  => MetadataProviderWinningRow::matchIdSubquery('me.id', $type),
                default  => MetadataProviderWinningRow::entryIdSubquery('me.media_title_id', 'me.id', $type),
            };
            $joins[] = 'LEFT JOIN ' . MetadataProviderColumnGroups::tableFor($group['grain']) . ' ' . $alias . ' ON ' . $alias . '.id = ' . $winningId;
        }

        return $joins;
    }

    /**
     * The LEFT JOIN of one NFO group, or '' when the query does not need it. The title group
     * correlates on `mt`, the season group on `mvo`, the episode group on `me`, and the file group on `mf`.
     *
     * @param array<string, mixed> $dependencies
     */
    public static function nfoJoin(array $dependencies, string $group): string
    {
        $needed = $dependencies['nfo_groups'] ?? [];
        if (!is_array($needed) || !in_array($group, $needed, true)) {
            return '';
        }
        $alias = NfoColumnGroups::alias($group);

        return 'LEFT ' . match ($group) {
            NfoColumnGroups::TITLE => NfoWinningRow::titleJoin($alias, 'mt.id'),
            NfoColumnGroups::VOLUME => NfoWinningRow::volumeJoin($alias, 'mvo.media_title_id', FilterColumns::qualifiedColumn('mvo', 'volume', 'number')),
            NfoColumnGroups::ENTRY => NfoWinningRow::entryJoin($alias, 'me.id'),
            default                => 'JOIN ' . NfoColumnGroups::tableFor($group) . ' ' . $alias . ' ON ' . $alias . '.id = ' . NfoWinningRow::fileIdSubquery('mf'),
        };
    }

    /**
     * The LEFT JOINs for every needed media-server group of one grain.
     *
     * Emitted per grain rather than all at once because the joins have positional
     * dependencies on the canonical chain: the volume grain correlates on `me`, the
     * entry grain on `mei_primary`, the file grain on `mf`. Each call site sits where
     * its correlation target is already in scope.
     *
     * Every group scopes its winning row with `AND service = '<service>'`, as MEDIA_SERVERS.md "The
     * satellite tables" says, and derives its alias from {@see MediaServerColumnGroups}, the same
     * source the projection uses.
     *
     * @param array<string, mixed> $dependencies
     * @return list<string>
     */
    public static function mediaServerJoinsForGrain(array $dependencies, string $grain): array
    {
        $needed = $dependencies['mediaserver_groups'] ?? [];
        if (!is_array($needed) || $needed === []) {
            return [];
        }

        $joins = [];
        foreach (MediaServerColumnGroups::allGroups() as $group) {
            if ($group['grain'] !== $grain || !isset($needed[$group['key']])) {
                continue;
            }

            $service = $group['service'];
            $alias = MediaServerColumnGroups::alias($service, $grain);
            $table = MediaServerColumnGroups::tableFor($grain);

            if ($grain === 'title') {
                // The winning row is chosen by the tiebreak of connection, then whether
                // the library type matches the kind, then remote_library_id, then id, scoped to
                // this group's service.
                $joins[] = 'LEFT JOIN ' . $table . ' ' . $alias . ' ON ' . $alias . '.id = '
                    . MediaServerWinningRow::titleWinningIdSubquery('mt.id', $service);
            } else {
                [$correlation, $subTable] = match ($grain) {
                    'volume' => ['p.media_volume_id = me.media_volume_id', 'mediaserver_volumes'],
                    'entry'  => ['p.media_entry_id = mei_primary.media_entry_id', 'mediaserver_entries'],
                    default  => ['p.media_file_id = mf.id', 'mediaserver_files'],
                };
                // The row in the library of the title's winning row, so every grain of a
                // title in two libraries reads one server item.
                $joins[] = 'LEFT JOIN ' . $subTable . ' ' . $alias . ' ON ' . $alias . '.id = '
                    . MediaServerWinningRow::subRowWinningIdSubquery(
                        $subTable,
                        $correlation . MediaServerWinningRow::servicePredicate('p', $service),
                    );
            }
        }

        return $joins;
    }

    /** @param array<string, mixed> $dependencies */
    public static function buildJoinSql(array $dependencies): string
    {
        $joins = [];

        if ($dependencies['needs_media_items']) {
            $joins[] = 'LEFT JOIN media_items mi ON mi.id = mf.media_item_id';
            $joins[] = 'LEFT JOIN media_entry_items mei_primary ON mei_primary.media_item_id = mi.id AND mei_primary.position = 1';
        }

        if ($dependencies['needs_titles']) {
            $joins[] = 'LEFT JOIN media_titles mt ON mt.id = mi.media_title_id';
        }

        if ($dependencies['needs_title_details'] ?? false) {
            $joins[] = ltrim(TitleDetailFields::joinSql('mt'));
        }

        // The Servarr Title satellite (per-connection): its columns + the connection used by
        // type-scoped filters. Winning row = lowest connection_id.
        //
        // Gated on its own flag, not on needs_titles. The ON clause is a correlated scalar
        // subquery, so riding along with media_titles meant every query that showed or
        // filtered ANY title column paid one mediamanager_titles seek per candidate row for a
        // satellite it never referenced. Measured on a large production copy: a
        // `title.status contains` count 879ms -> 725ms, and the unfiltered folder page's
        // data query (title column projected) 759ms -> 693ms. resolveDependencies() already
        // sets needs_mediamanager_title for its one real consumer, a mediamanager_title
        // projection, sort or filter; the flag was computed and handed to this method but
        // never read.
        if ($dependencies['needs_mediamanager_title'] ?? false) {
            $joins[] = 'LEFT JOIN mediamanager_titles mmt ON mmt.id = ' . MediaManagerWinningRow::titleWinningIdSubquery('mt.id');
        }

        foreach (self::mediaServerJoinsForGrain($dependencies, 'title') as $join) {
            $joins[] = $join;
        }

        foreach (self::metadataProviderJoinsForGrain($dependencies, 'title') as $join) {
            $joins[] = $join;
        }

        $joins[] = self::nfoJoin($dependencies, NfoColumnGroups::TITLE);

        if ($dependencies['needs_entries']) {
            $joins[] = 'LEFT JOIN media_entries me ON me.id = mei_primary.media_entry_id';
            $joins[] = 'LEFT JOIN media_volumes mvo ON mvo.id = me.media_volume_id';
        }

        if ($dependencies['needs_mediamanager_volume'] ?? false) {
            $joins[] = 'LEFT JOIN mediamanager_volumes mmv ON mmv.id = ' . MediaManagerWinningRow::volumeWinningIdSubquery('me.media_volume_id');
        }

        if ($dependencies['needs_mediamanager_entry']) {
            // Servarr Entry satellite (per-connection episode leaf). Winning row = lowest connection_id.
            $joins[] = 'LEFT JOIN mediamanager_entries mme ON mme.id = ' . MediaManagerWinningRow::entryWinningIdSubquery('mei_primary.media_entry_id');
        }

        foreach (self::mediaServerJoinsForGrain($dependencies, 'entry') as $join) {
            $joins[] = $join;
        }

        foreach (self::mediaServerJoinsForGrain($dependencies, 'volume') as $join) {
            $joins[] = $join;
        }

        foreach (self::metadataProviderJoinsForGrain($dependencies, 'volume') as $join) {
            $joins[] = $join;
        }

        foreach (self::metadataProviderJoinsForGrain($dependencies, 'entry') as $join) {
            $joins[] = $join;
        }

        foreach (self::metadataProviderJoinsForGrain($dependencies, 'match') as $join) {
            $joins[] = $join;
        }

        $joins[] = self::nfoJoin($dependencies, NfoColumnGroups::VOLUME);
        $joins[] = self::nfoJoin($dependencies, NfoColumnGroups::ENTRY);
        $joins[] = self::nfoJoin($dependencies, NfoColumnGroups::FILE);

        if ($dependencies['needs_general']) {
            $joins[] = 'LEFT JOIN mediainfo_general_tracks mg ON mg.media_file_id = mf.id';
        }


        if ($dependencies['needs_mediamanager_file']) {
            $joins[] = 'LEFT JOIN mediamanager_files mmf ON mmf.media_file_id = mf.id AND ' . ConnectionInUseSql::predicate('mmf.connection_id');
        }

        if ($dependencies['needs_release'] ?? false) {
            $joins[] = 'LEFT JOIN media_file_releases mfr ON mfr.media_file_id = mf.id';
        }

        if ($dependencies['needs_music'] ?? false) {
            // The mediainfo_music_tags satellite is one row per file, as mediainfo_general_tracks is.
            $joins[] = 'LEFT JOIN mediainfo_music_tags mm ON mm.media_file_id = mf.id';
        }

        foreach (self::mediaServerJoinsForGrain($dependencies, 'file') as $join) {
            $joins[] = $join;
        }

        if ($dependencies['needs_libraries']) {
            $joins[] = 'LEFT JOIN libraries l ON l.id = mf.library_id AND l.deleted_at IS NULL';
        }

        // Grouped rollups behind the calculated fields. These come last so their ON
        // clauses can reference any alias joined above (mi, me, mei_primary), and only
        // only the tables this query references are emitted, because an unused rollup is a
        // full GROUP BY over the library for nothing.
        /** @var list<string> $calcDerived */
        $calcDerived = is_array($dependencies['calc_derived'] ?? null) ? $dependencies['calc_derived'] : [];
        $calcMaterialized = (bool) ($dependencies['calc_materialized'] ?? false);
        foreach (CalculatedFieldCatalog::derivedJoins($calcDerived, $calcMaterialized) as $calcJoin) {
            $joins[] = $calcJoin;
        }

        $joins = array_filter($joins, static fn(string $join): bool => $join !== '');
        if ($joins === []) {
            return '';
        }

        return "\n                " . implode("\n                ", $joins);
    }
}
