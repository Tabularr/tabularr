<?php

declare(strict_types=1);

namespace App\Web\Query;

use App\Core\Database\SqlFragment;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Utils\Cast;
use App\Library\Exclusions\ScanExclusionPolicy;
use App\Library\Exclusions\ScanExclusionPolicyFactory;
use App\Library\Extensions\FileTypeName;
use App\Library\Files\LibraryOfPathSql;
use App\MediaTable\Fields\CalculatedFieldCatalog;
use App\MediaTable\Fields\FieldComparisonCatalog;
use App\MediaTable\Fields\FieldComparisonRuleValidator;
use App\MediaTable\Fields\FilterValueParser;
use App\MediaTable\Fields\MediaColumnReferenceCatalog;
use App\MediaTable\Fields\MediaTableMetadata;
use App\MediaTable\Fields\TaskResultFields;
use App\MediaTable\Fields\TitleDetailFields;
use App\MediaTable\Fields\TrackPosition;
use App\MetadataProvider\Support\MetadataProviderColumnGroups;
use App\MetadataProvider\Support\ShownTitleIdentity;
use App\Nfo\Source\NfoColumnGroups;

/**
 * Builds the WHERE-clause SQL for media-table filter preset rules.
 *
 * It partitions the rules by connector, dispatches each rule to the class that compiles its
 * source, and swaps in the membership test for a unit this request materialized. Every
 * value is bound through the SqlPlaceholderAllocator, and MediaQueryMustBindValuesRule
 * guards this namespace.
 *
 * The exclusion policy factory gives the MediaInfo missing filter its enrichment scope.
 * Without one, as in a test that builds this class bare, no enrichment rule applies.
 */
class FilterConditionBuilder
{
    /**
     * The operator of a rule that matches nothing: a rule on a service without a connection, or
     * one {@see FilterRuleReader} cannot read. Its whole AND-group compiles to nothing matched,
     * and so it has no positive form a negation could turn into every file.
     */
    public const string MATCHES_NOTHING = 'unavailable';

    /** The comparison operands the group asks to be there, which {@see foldComparedPresence()} adds to its rule. */
    private const string PRESENT_OPERANDS = 'present_operands';

    public function __construct(
        private readonly ?ScanExclusionPolicyFactory $exclusionPolicyFactory = null,
    ) {}

    /**
     * Build SQL conditions from filter preset rules.
     *
     * Rules are partitioned into AND-groups on the per-rule `connector` field. A rule whose
     * connector is "or" ends its group and the following rule starts a new one. Within a
     * group the conditions are AND-ed, and the Same rules on one multi-track source, like
     * the positive rules on one track position, share one EXISTS, which
     * buildFilterGroupConditions() builds. The No track rules on one source share one NOT
     * EXISTS the same way. Across groups the group expressions are OR-ed.
     *
     * The single-group case is the default, covering a preset where every rule is AND-ed.
     * It returns each condition as its own array element, so the caller AND-s them at the
     * top level and the SQL and query plan are unchanged. Only a preset that uses an OR
     * connector produces a wrapped `((...) OR (...))` expression.
     *
     * `$filterSets` maps a unit fingerprint to the TEMP table {@see FilterSetMaterializer}
     * filled with that unit's matching keys for this request. A unit named there compiles
     * to a membership test on `media_files` instead of its correlated form.
     *
     * `$taskResults` is the run a results view shows. A rule on a recorded value compiles
     * against it, and without it, on any other view, such a rule matches nothing.
     *
     * `$page` says the query reads a page of known files, as {@see BoundedPage} describes.
     * `$reach` says how much of the library it tests, as {@see FilterReach} describes.
     *
     * @param array<int, array<string, mixed>> $filterRules
     * @param array<string, string> $filterSets fingerprint => TEMP table name
     * @return list<SqlFragment>
     */
    public function buildFilterConditions(array $filterRules, SqlPlaceholderAllocator $alloc, array $filterSets = [], ?TaskResultColumnSql $taskResults = null, ?BoundedPage $page = null, ?FilterReach $reach = null): array
    {
        if ($filterRules === []) {
            return [];
        }

        $groups = $this->partitionFilterRulesByConnector($filterRules);
        // Another rule can leave few files for this one to test.
        $reach = $reach === null || count($filterRules) === 1 ? $reach : new FilterReach(first: $reach->first);

        // Default / legacy case: a single AND-group. Return its conditions as independent
        // top-level ANDs so existing presets compile to structurally identical SQL.
        if (count($groups) === 1) {
            return $this->buildFilterGroupConditions($groups[0], $alloc, $filterSets, 0, $taskResults, $page, $reach);
        }

        /** @var list<SqlFragment> $groupExprs */
        $groupExprs = [];
        foreach ($groups as $groupIndex => $group) {
            $conds = $this->buildFilterGroupConditions($group, $alloc, $filterSets, $groupIndex, $taskResults, $page, $reach);
            $merged = SqlFragment::merge(' AND ', ...$conds);
            $groupExprs[] = new SqlFragment('(' . $merged->sql . ')', $merged->bindings);
        }

        $mergedGroups = SqlFragment::merge(' OR ', ...TrackFilterConditions::joinAlternatives($groupExprs));
        return [new SqlFragment('(' . $mergedGroups->sql . ')', $mergedGroups->bindings)];
    }

    /**
     * Split filter rules into AND-groups on the per-rule `connector` field. A rule whose connector
     * is "or" ends the current group; the following rule starts a new one. A missing or unknown
     * connector defaults to "and" (rule stays in the current group).
     *
     * @param array<int, array<string, mixed>> $rules
     * @return list<list<array<string, mixed>>>
     */
    private function partitionFilterRulesByConnector(array $rules): array
    {
        $groups = [];
        $current = [];
        foreach ($rules as $rule) {
            $current[] = $rule;
            if (strtolower(Cast::toString($rule['connector'] ?? 'and')) === 'or') {
                $groups[] = $current;
                $current = [];
            }
        }
        if ($current !== []) {
            $groups[] = $current;
        }
        return array_map(self::foldComparedPresence(...), $groups);
    }

    /**
     * Whether an AND-group holds a rule that matches nothing, and so finds nothing itself.
     *
     * @param array<int, array<string, mixed>> $group
     */
    private static function groupMatchesNothing(array $group): bool
    {
        return array_any($group, static fn(array $rule): bool => ($rule['operator'] ?? '') === self::MATCHES_NOTHING);
    }

    /**
     * Moves an `is_not_null` rule on a service's title field into the `neq` comparison of the
     * group that reads the same field, which then asks for that operand to be there. On its own
     * the rule names every item the service holds, and a page reads them all before its first
     * row: about 400 ms against 15 ms on a library of 138,000 files.
     *
     * A date is left alone, because a comparison reads an unreadable one as missing.
     *
     * @param list<array<string, mixed>> $rules
     * @return list<array<string, mixed>>
     */
    private static function foldComparedPresence(array $rules): array
    {
        $operands = [];
        foreach ($rules as $index => $rule) {
            $right = $rule['compare_to'] ?? null;
            if (!is_array($right) || ($rule['operator'] ?? '') !== 'neq') {
                continue;
            }
            foreach (['left' => $rule, 'right' => $right] as $side => $operand) {
                $operands[Cast::toString($operand['source'] ?? '') . '.' . Cast::toString($operand['field'] ?? '')][] = [$index, $side];
            }
        }

        $asked = [];
        foreach ($operands === [] ? [] : $rules as $index => $rule) {
            $source = Cast::toString($rule['source'] ?? '');
            $field = Cast::toString($rule['field'] ?? '');
            if (($rule['operator'] ?? '') !== 'is_not_null' || array_key_exists('compare_to', $rule)
                || !isset($operands[$source . '.' . $field])
                || (!FilterColumns::isMediaServerGrain($source, 'title') && !MetadataProviderColumnGroups::isGrain($source, 'title'))
                || (FieldComparisonCatalog::field($source, $field)['domain'] ?? 'timestamp') === 'timestamp'
            ) {
                continue;
            }
            foreach ($operands[$source . '.' . $field] as [$comparison, $side]) {
                $asked[$comparison][] = $side;
            }
            unset($rules[$index]);
        }
        foreach ($asked as $comparison => $sides) {
            $rules[$comparison][self::PRESENT_OPERANDS] = $sides;
        }

        return array_values($rules);
    }

    /**
     * Compile one AND-group of filter rules into a list of SQL conditions (AND-ed by the group
     * wrapper / the top-level WHERE).
     *
     * The Same rules on one multi-track source, meaning video, audio or text, are grouped
     * into a single EXISTS subquery, so one track row satisfies every condition, and so are
     * the positive rules on one track position. Rules on track 1 and rules on track 2 form
     * two groups. The No track rules on one source form a single NOT EXISTS, so no track row
     * may satisfy all of them, on a file MediaInfo has read, and the cell's track of a page never answers it, because it
     * asks about every track of the file. This runs per AND-group, so that same-track requirement applies within a
     * group and the same source in a different OR-group is evaluated independently. A rule
     * on any track, a negated rule on a position and a single-row-source rule stay
     * independent.
     *
     * A rule that compiles to nothing, as one with no value does, makes the group match nothing. So
     * the list is never empty.
     *
     * @param array<int, array<string, mixed>> $filterRules
     * @param array<string, string> $filterSets fingerprint => TEMP table name
     * @return list<SqlFragment>
     */
    private function buildFilterGroupConditions(array $filterRules, SqlPlaceholderAllocator $alloc, array $filterSets = [], int $groupIndex = 0, ?TaskResultColumnSql $taskResults = null, ?BoundedPage $page = null, ?FilterReach $reach = null): array
    {
        if (self::groupMatchesNothing($filterRules)) {
            return [SqlFragment::raw('1 = 0')];
        }
        $cellSource = $page?->cellSource;
        /** @var list<SqlFragment> $conditions */
        $conditions = [];
        ['tracks' => $trackGroups, 'others' => $otherRules] = self::splitTrackGroups($filterRules, $cellSource);

        foreach ($trackGroups as $trackKey => $trackGroup) {
            if ($cellSource !== null && $trackKey === $cellSource . '#same') {
                $predicate = TrackFilterConditions::multiTrackGroupPredicate($cellSource, $trackGroup['rules'], $alloc);
                $conditions[] = new SqlFragment('(' . $predicate->predicate . ')', $predicate->bindings);
                continue;
            }
            $none = $trackGroup['position'] === TrackPosition::NONE;
            $condition = self::filterSetCondition($filterSets, self::multiTrackFingerprint($groupIndex, $trackKey), $none)
                ?? ($none
                    ? TrackFilterConditions::buildNoTrackGroupCondition($trackGroup['source'], $trackGroup['rules'], $alloc)
                    : TrackFilterConditions::buildMultiTrackGroupCondition($trackGroup['source'], $trackGroup['rules'], $alloc, $trackGroup['position']));
            $conditions[] = self::leavingOutWaiting($none ? TrackFilterConditions::onReadFile($condition) : $condition, $trackGroup['rules']);
        }

        // An `is_null` rule is compiled last, because it can wait for the conditions before it.
        uasort($otherRules, static fn(array $a, array $b): int => (($a['operator'] ?? '') === 'is_null') <=> (($b['operator'] ?? '') === 'is_null'));
        foreach ($otherRules as $ruleIndex => $rule) {
            /** @var array{source: string, field: string, operator: string, values: array<int, string>} $rule */
            $negated = FilterValueConditions::isNegativeOperator(Cast::toString($rule['operator'] ?? ''));
            $cond = self::filterSetCondition($filterSets, self::ruleFingerprint($groupIndex, $ruleIndex), $negated)
                ?? $this->buildFilterRuleCondition($rule, $alloc, $taskResults, $page !== null, $reach?->after($conditions));
            if ($cond === null || $cond->sql === '') {
                return [SqlFragment::raw('1 = 0')];
            }
            // A negated rule on any track of a kind holds where no track matches, which only a
            // file MediaInfo has read can tell.
            $conditions[] = self::leavingOutWaiting($negated && isset(TrackFilterConditions::FILTER_MULTI_TRACK_MAP[Cast::toString($rule['source'] ?? '')])
                ? TrackFilterConditions::onReadFile($cond)
                : $cond, [$rule]);
        }

        return $conditions;
    }

    /**
     * `$condition` joined with the test that the file waits for no field `$rules` name, so a file
     * whose value of such a field Tabularr is working out again matches neither a rule nor its
     * negation, as {@see WaitingMediaInfo} says.
     *
     * @param array<int|string, array<string, mixed>> $rules
     */
    private static function leavingOutWaiting(SqlFragment $condition, array $rules): SqlFragment
    {
        $fields = [];
        foreach ($rules as $rule) {
            $fields[] = [Cast::toString($rule['source'] ?? ''), Cast::toString($rule['field'] ?? '')];
            $other = $rule['compare_to'] ?? null;
            if (is_array($other)) {
                $fields[] = [Cast::toString($other['source'] ?? ''), Cast::toString($other['field'] ?? '')];
            }
        }
        $terms = [];
        foreach ($fields as [$source, $field]) {
            $leaveOut = WaitingMediaInfo::leaveOutSql($source, $field);
            if ($leaveOut !== null) {
                $terms[$leaveOut] = $leaveOut;
            }
        }
        if ($terms === [] || $condition->sql === '1 = 0') {
            return $condition;
        }

        return new SqlFragment('(' . $condition->sql . ' AND ' . implode(' AND ', $terms) . ')', $condition->bindings);
    }

    /**
     * Every filter unit of `$filterRules` whose predicate lives on a child table and can
     * therefore be read as a set of `media_files` keys, in the traversal order
     * {@see self::buildFilterGroupConditions()} uses. A fingerprint names the same unit in
     * both passes, so no index has to survive the connector partitioning.
     *
     * A negated rule offers the keys of its positive form, and matches the files outside them.
     * `is_null` is not offered, because it must also match files the child table holds no row
     * for, and the keys it leaves out are most of the library. A Same group is offered even
     * with a negated rule in it, because the group needs one track row to exist that holds
     * every rule. A No track group offers the keys of that same predicate and matches the
     * files outside them.
     *
     * @param array<int, array<string, mixed>> $filterRules
     * @param bool $materializedRollups Whether {@see CalculatedRollupMaterializer} has already
     *                                  put this request's calculated rollups in TEMP tables,
     *                                  which a calculated rule's set then joins instead of
     *                                  grouping the library a second time.
     * @return list<FilterSetSource>
     */
    public function collectFilterSetSources(array $filterRules, bool $materializedRollups = false): array
    {
        /** @var list<FilterSetSource> $sources */
        $sources = [];
        foreach ($this->partitionFilterRulesByConnector($filterRules) as $groupIndex => $group) {
            if (self::groupMatchesNothing($group)) {
                continue;
            }
            ['tracks' => $trackGroups, 'others' => $otherRules] = self::splitTrackGroups($group);

            foreach ($trackGroups as $trackKey => $trackGroup) {
                // A No track group's keys are the files with a track that holds every rule.
                $position = $trackGroup['position'] === TrackPosition::NONE ? null : $trackGroup['position'];
                $predicate = TrackFilterConditions::multiTrackGroupPredicate($trackGroup['source'], $trackGroup['rules'], new SqlPlaceholderAllocator(), $position);
                $sources[] = FilterSetSourceBuilder::filterSetSource(self::multiTrackFingerprint($groupIndex, $trackKey), $predicate);
            }

            foreach ($otherRules as $ruleIndex => $rule) {
                $source = FilterSetSourceBuilder::filterSetSourceForRule(self::ruleFingerprint($groupIndex, $ruleIndex), $rule, $materializedRollups);
                if ($source !== null) {
                    $sources[] = $source;
                }
            }
        }

        return $sources;
    }

    /**
     * Splits one AND-group into its merged track groups and the rules compiled alone.
     *
     * Two or more Same rules on one multi-track source share a group keyed "audio#same",
     * negated rules and the video resolution included, so one track row has to satisfy all
     * of them. Positive rules on one track position share a group keyed "audio#2", as the
     * resolution never does. A positive rule on any track is a group of its own keyed by its
     * index, as "audio:3", so it checks every track by itself and keeps its key set. A lone
     * Same rule loses its track key and splits exactly as a rule on any track. The No track
     * rules on one source share a group keyed "text#none", a lone one included, because even
     * one of them asks for no track that holds it. A negated rule outside a Same or No track
     * group, and the video resolution on any track or a position, stay alone.
     * Both passes read this one split, so a fingerprint names the same unit in each. A Same
     * rule on `$cellSource` keeps its group even alone, because the cell's track answers it.
     *
     * @param array<int, array<string, mixed>> $rules
     * @return array{
     *     tracks: array<string, array{source: string, position: int|string|null, rules: list<array<string, mixed>>}>,
     *     others: list<array<string, mixed>>,
     * }
     */
    private static function splitTrackGroups(array $rules, ?string $cellSource = null): array
    {
        $sameCounts = [];
        foreach ($rules as $rule) {
            if (TrackPosition::ofRule($rule) === TrackPosition::SAME) {
                $src = Cast::toString($rule['source']);
                $sameCounts[$src] = ($sameCounts[$src] ?? 0) + 1;
            }
        }

        $tracks = [];
        $others = [];
        foreach ($rules as $index => $rule) {
            $src = Cast::toString($rule['source'] ?? '');
            $position = TrackPosition::ofRule($rule);
            if ($position === TrackPosition::NONE) {
                $tracks[$src . '#none'] ??= ['source' => $src, 'position' => TrackPosition::NONE, 'rules' => []];
                $tracks[$src . '#none']['rules'][] = $rule;
                continue;
            }
            if ($position === TrackPosition::SAME) {
                if ($sameCounts[$src] >= 2 || $src === $cellSource) {
                    $tracks[$src . '#same'] ??= ['source' => $src, 'position' => null, 'rules' => []];
                    $tracks[$src . '#same']['rules'][] = $rule;
                    continue;
                }
                unset($rule[TrackPosition::KEY]);
                $position = null;
            }

            $fld = Cast::toString($rule['field'] ?? '');
            $op = Cast::toString($rule['operator'] ?? '');
            if (($src === 'video' && $fld === 'resolution')
                || !isset(TrackFilterConditions::FILTER_MULTI_TRACK_MAP[$src])
                || FilterValueConditions::isNegativeOperator($op)
            ) {
                $others[] = $rule;
                continue;
            }
            $trackKey = $position === null ? $src . ':' . $index : $src . '#' . $position;
            $tracks[$trackKey] ??= ['source' => $src, 'position' => $position, 'rules' => []];
            $tracks[$trackKey]['rules'][] = $rule;
        }

        return ['tracks' => $tracks, 'others' => $others];
    }

    /** The fingerprint of a multi-track group, keyed by source and position, Same, No track, or rule index. */
    private static function multiTrackFingerprint(int $groupIndex, string $trackKey): string
    {
        return 'g' . $groupIndex . ':track:' . $trackKey;
    }

    /** The fingerprint of one independently compiled rule. */
    private static function ruleFingerprint(int $groupIndex, int $ruleIndex): string
    {
        return 'g' . $groupIndex . ':rule:' . $ruleIndex;
    }

    /**
     * The membership test standing in for a unit whose keys this request materialized, or
     * null when it did not. A negated unit matches the files outside the set, one with no item
     * included.
     *
     * @param array<string, string> $filterSets
     */
    private static function filterSetCondition(array $filterSets, string $fingerprint, bool $negated = false): ?SqlFragment
    {
        $table = $filterSets[$fingerprint] ?? null;
        if ($table === null) {
            return null;
        }

        $keyColumn = FilterSetMaterializer::keyColumnOf($table);
        $keys = match ($keyColumn) {
            'id', 'media_item_id' => 'SELECT id FROM ' . $table,
            'media_title_id' => 'SELECT _filter_item.id FROM media_items _filter_item'
                . ' JOIN ' . $table . ' _filter_title ON _filter_title.id = _filter_item.media_title_id',
            default => null,
        };
        if ($keys === null) {
            return null;
        }
        $column = $keyColumn === 'id' ? 'mf.id' : 'mf.media_item_id';
        if (!$negated) {
            return SqlFragment::raw($column . ' IN (' . $keys . ')');
        }
        $outside = $column . ' NOT IN (' . $keys . ')';

        return SqlFragment::raw($keyColumn === 'id' ? $outside : '(mf.media_item_id IS NULL OR ' . $outside . ')');
    }

    /** @param array{source: string, field: string, operator: string, values: array<int, string>} $rule */
    private function buildFilterRuleCondition(array $rule, SqlPlaceholderAllocator $alloc, ?TaskResultColumnSql $taskResults = null, bool $onePage = false, ?FilterReach $reach = null): ?SqlFragment
    {
        if (array_key_exists('compare_to', $rule)) {
            return $this->buildFieldComparison($rule, $alloc);
        }
        if (MediaManagerGate::isGate($rule)) {
            return MediaManagerGate::condition($rule, $alloc, $onePage);
        }
        $source = Cast::toString($rule['source'] ?? '');
        $field = Cast::toString($rule['field'] ?? '');
        $operator = Cast::toString($rule['operator'] ?? '');
        $values = array_values(array_filter(
            array_map(fn(mixed $v): string => Cast::toString($v), (array) ($rule['values'] ?? [])),
            static fn(string $v): bool => $v !== '',
        ));

        // A recorded value has no catalog entry, because it belongs to one run.
        if ($source === TaskResultFields::SOURCE) {
            return $taskResults?->buildRuleCondition($field, $operator, $values, $alloc);
        }

        // Security: validate against allowed catalog
        $allowed = MediaTableMetadata::allowedFilterFields();
        if (!isset($allowed[$source]) || !in_array($field, $allowed[$source], true)) {
            return null;
        }

        // resolution is a derived column read from height, so it is handled before the
        // multi-track dispatch.
        if ($source === 'video' && $field === 'resolution') {
            return TrackFilterConditions::buildVideoResolutionFilterCondition($operator, $values, TrackPosition::ofRule($rule));
        }

        // A presence column, such as "Servarr linked" against "missing", "Plex linked"
        // against "missing" or "MediaInfo analyzed" against "missing", compiles to an
        // EXISTS or NOT EXISTS over the satellite table, matching the library-health
        // tooltip's coverage SQL. It is handled before the alias lookup, because these
        // fields have no single backing column.
        if ($field === 'linked' && ($source === 'mediamanager_title' || FilterColumns::isMediaServerGrain($source, 'title')
            || MetadataProviderColumnGroups::isGrain($source, 'title'))) {
            return LinkedRowFilterConditions::buildPresenceCondition($source, $operator, $values);
        }
        if ($field === 'match_state' && MetadataProviderColumnGroups::isGrain($source, 'title')) {
            return LinkedRowFilterConditions::buildMatchStateCondition($source, $operator, $values);
        }
        if ($field === 'analyzed' && $source === 'general') {
            $policy = $this->exclusionPolicyFactory?->current() ?? ScanExclusionPolicy::none();

            return LinkedRowFilterConditions::buildMediaInfoPresenceCondition($operator, $values, $policy, $alloc);
        }

        // A calculated field resolves to an expression rather than a column, so it is
        // handled before the alias lookup, and before the multi-track dispatch, because
        // calc_audio and calc_text are per-file scalars that must not be folded into the
        // same-track EXISTS group FILTER_MULTI_TRACK_MAP drives.
        if (CalculatedFieldCatalog::isCalculatedSource($source)) {
            return FilterValueConditions::buildCalculatedFieldCondition($source, $field, $operator, $values, $alloc, $onePage);
        }

        if (isset(TrackFilterConditions::FILTER_MULTI_TRACK_MAP[$source])) {
            return TrackFilterConditions::buildMultiTrackRuleCondition($source, $field, $operator, $values, $alloc, TrackPosition::ofRule($rule));
        }

        return $this->buildSingleRowRuleCondition($source, $field, $operator, $values, $alloc, $rule, $onePage, $reach);
    }

    /**
     * Compiles two catalog expressions for the same outer file. A file missing either value
     * matches `neq` alone.
     * Invalid comparisons match no rows, so they cannot broaden a request.
     * Both operands have already passed the shared domain validator.
     *
     * @param array<string, mixed> $rule
     */
    private function buildFieldComparison(array $rule, SqlPlaceholderAllocator $alloc): SqlFragment
    {
        $asked = Cast::toStringList($rule[self::PRESENT_OPERANDS] ?? []);
        unset($rule[self::PRESENT_OPERANDS]);
        if (FieldComparisonRuleValidator::error($rule) !== null) {
            return SqlFragment::raw('1 = 0');
        }
        /** @var array{source: string, field: string} $right */
        $right = $rule['compare_to'];
        $leftSource = Cast::toString($rule['source']);
        $leftField = Cast::toString($rule['field']);
        $left = FieldComparisonCatalog::expression($leftSource, $leftField);
        $reference = FieldComparisonCatalog::expression($right['source'], $right['field']);
        if ($left === null || $reference === null) {
            return SqlFragment::raw('1 = 0');
        }

        $operator = Cast::toString($rule['operator']);
        $present = "({$left} IS NOT NULL AND {$reference} IS NOT NULL)";
        if (str_starts_with($operator, 'percent_')) {
            $pointsName = $alloc->next();
            $scaleName = $alloc->next();
            [$points, $scale] = self::percentPoints(Cast::toString($rule['percent']));
            $type = is_int($points) ? SQLITE3_INTEGER : SQLITE3_FLOAT;
            // Both sides are multiplied out rather than divided, so a boundary such as 110
            // against 100 at 10% compares integers, where 1.0 + 10 / 100.0 has no exact double.
            $predicate = match ($operator) {
                'percent_above_gte' => "{$left} * {$scaleName} >= {$reference} * ({$scaleName} + {$pointsName})",
                'percent_below_gte' => "{$left} * {$scaleName} <= {$reference} * ({$scaleName} - {$pointsName})",
                default => "ABS({$left} - {$reference}) * {$scaleName} > {$reference} * {$pointsName}",
            };
            // The unary plus keeps the test that the left value is not negative off the left
            // column's index. SQLite reads `file_size >= 0` as a range on the File Size sort
            // index, which covers every file, and walking that index looked each file up in size
            // order: a count of Below Title Average Size took 7 s where reading the files in
            // their own order takes under 1 s.
            return new SqlFragment(
                "({$present} AND +({$left}) >= 0 AND {$reference} > 0 AND {$predicate})",
                [$pointsName => [$points, $type], $scaleName => [$scale, $type]],
            );
        }

        $sqlOperator = match ($operator) {
            'gt' => '>', 'gte' => '>=', 'lt' => '<', 'lte' => '<=',
            default => '=',
        };
        $kind = FieldComparisonCatalog::field($leftSource, $leftField)['kind'] ?? '';
        $compared = $kind === 'text'
            ? "({$left} COLLATE BINARY) {$sqlOperator} ({$reference} COLLATE BINARY)"
            : "{$left} {$sqlOperator} {$reference}";

        if ($operator !== 'neq') {
            return SqlFragment::raw("({$present} AND {$compared})");
        }
        $different = FilterValueConditions::complement(SqlFragment::raw($compared))->sql;
        foreach (array_unique($asked) as $side) {
            $different = '(' . ($side === 'left' ? $left : $reference) . ") IS NOT NULL AND {$different}";
        }

        return SqlFragment::raw($asked === [] ? $different : "({$different})");
    }

    /**
     * A percent as whole points over the scale that makes 100%, so 33.3 is 333 over 1000 and
     * 10 is 10 over 100. A percent with more digits than an integer holds is a float over 100,
     * which is as exact as its digits can be read anyway.
     *
     * @return array{int, int}|array{float, float}
     */
    private static function percentPoints(string $percent): array
    {
        [$whole, $fraction] = array_pad(explode('.', $percent, 2), 2, '');
        $fraction = rtrim($fraction, '0');
        $digits = ltrim($whole . $fraction, '0');
        if (strlen($fraction) <= 6 && strlen($digits) <= 12 && ctype_digit($whole . $fraction)) {
            return [(int) ($digits === '' ? '0' : $digits), 100 * 10 ** strlen($fraction)];
        }

        return [Cast::toFloat($percent), 100.0];
    }

    /** @param string[] $values
     * @param array<string, mixed> $rule The full rule, carrying the resolver's `resolved_lookup` payload.
     * @param bool $onePage Whether the query reads a page of known files, where a test of each
     *                      row beats a semi-join, which reads its table whole.
     */
    private function buildSingleRowRuleCondition(string $source, string $field, string $operator, array $values, SqlPlaceholderAllocator $alloc, array $rule = [], bool $onePage = false, ?FilterReach $reach = null): ?SqlFragment
    {
        // The unified People group has no backing alias. `person` means any role, and any
        // other field scopes to its role_kind. It matches an album-level credit in
        // media_title_people or a per-track credit in media_entry_people, and it is handled
        // before the alias lookup.
        if ($source === 'people') {
            if ($field === 'person') {
                return TitleRelationFilterConditions::buildUnifiedPeopleCondition(null, $operator, $values, $alloc, $onePage);
            }
            $role = TitleRelationFilterConditions::PEOPLE_GROUP_ROLE[$field] ?? null;
            if ($role === null) {
                return null;
            }
            return TitleRelationFilterConditions::buildUnifiedPeopleCondition($role, $operator, $values, $alloc, $onePage);
        }

        if ($source === 'title' && $field === 'title_tags') {
            return TitleRelationFilterConditions::buildTitleTagSetCondition($operator, $rule, $alloc);
        }

        // Derived effective-tag count: media_titles has no tag_count column, so the
        // generic mt.<field> path below would compile a non-existent column.
        if ($source === 'title' && $field === 'tag_count') {
            return TitleRelationFilterConditions::buildTitleTagCountCondition($operator, $values, $alloc);
        }

        // Title-grain media-server filters rank their service's rows once by title. The
        // filter-set pass normally materializes those title ids for reuse; this is also
        // the bounded fallback when that set exceeds its cap. Keeping the ranking inside
        // the condition means count and structure queries do not LEFT JOIN a correlated
        // winner once per file.
        if (FilterColumns::isMediaServerGrain($source, 'title')) {
            return LinkedRowFilterConditions::buildMediaServerTitleWinnerCondition($source, $field, $operator, $values, $alloc);
        }
        if ($source === NfoColumnGroups::FILE) {
            return LinkedRowFilterConditions::buildNfoFileCondition($field, $operator, $values, $alloc, $onePage);
        }
        if (MetadataProviderColumnGroups::isGrain($source, 'title') || $source === NfoColumnGroups::TITLE) {
            return LinkedRowFilterConditions::buildMetadataProviderTitleCondition($source, $field, $operator, $values, $alloc, $onePage);
        }

        $alias = FilterColumns::filterTableAlias($source);
        if ($alias === null) {
            return null;
        }

        // A file's custom formats are rows of mediamanager_file_custom_formats. A positive rule
        // is normally answered by its key set, and this is the form it falls back to past the
        // key cap.
        if ($source === 'mediamanager_file' && $field === 'custom_formats') {
            return LinkedRowFilterConditions::buildCustomFormatCondition($operator, $values, $alloc);
        }
        // A JSON integer array whose ids are namespaced per Servarr instance type, matched via
        // the resolver's per-type `resolved_lookup`, each id set scoped to the connection ids of
        // its type so a radarr id can't match a sonarr-connected title and vice versa.
        if ($source === 'mediamanager_title' && $field === 'tags') {
            // Positive equality is reliably narrow (a tag marks a handful of the ~69K
            // titles), so it compiles as a media-item semi-join instead of a predicate on
            // the LEFT-JOINed `mmt` alias. It is the rewrite the title-grain eq below
            // uses, for the same planner reason. See buildMediaItemSemiJoin(). Measured per
            // folder-view structure and count query on a large production copy, a
            // `tags eq` matching 1978 files went from 433 ms to 9 ms. `neq` inverts the
            // selectivity, and `is_null` keeps matching files whose LEFT JOIN produced no
            // satellite row, so both keep the joined-alias form.
            if ($operator === 'eq' && !$onePage) {
                $semi = TitleRelationFilterConditions::buildMediaManagerTitleTagsSemiJoin($rule);
                if ($semi !== null) {
                    return $semi;
                }
            }
            return FilterValueConditions::buildTypedIdArrayCondition(FilterColumns::qualifiedColumn('mmt', $source, $field), $operator, $rule);
        }
        // A media manager title's alternate and translated names are rows of media_title_names.
        if ($source === 'mediamanager_title' && isset(MediaColumnReferenceCatalog::TITLE_NAME_FIELD_KINDS[$field])) {
            return TitleRelationFilterConditions::buildTitleNameCondition($alias, MediaColumnReferenceCatalog::TITLE_NAME_FIELD_KINDS[$field], $operator, $values, $alloc);
        }
        // JSON name lists: eq/neq are array-contains checks; contains/starts/ends flatten the
        // list first. The media-server and metadata provider title grains reach theirs through
        // a filter set, so only the plain file and title grains land here.
        // The sources a title's details came from are the keys of a JSON object, matched by key.
        if ($source === 'title' && MediaColumnReferenceCatalog::holdsJsonNameKeys($source, $field)) {
            return FilterValueConditions::buildJsonObjectKeyCondition(FilterColumns::qualifiedColumn($alias, $source, $field), $operator, FilterValueConditions::metadataSourceKeys($values), $alloc);
        }
        if (in_array($source, ['title', 'mediamanager_title', 'mediamanager_file'], true) && MediaColumnReferenceCatalog::holdsJsonNameList($source, $field)) {
            return FilterValueConditions::buildJsonTextArrayCondition(FilterColumns::qualifiedColumn($alias, $source, $field), $operator, $values, $alloc);
        }
        // A person in any role is 1:N through media_title_people and unscoped by role, so
        // it matches when any credited person satisfies it, whatever their role.
        if ($source === 'title' && $field === 'person') {
            return TitleRelationFilterConditions::buildTitlePeopleCondition(null, $operator, $values, $alloc, $onePage);
        }
        // Title-level people, meaning actors, directors, writers and producers, are 1:N
        // through media_title_people, so a rule matches when any person of that role
        // satisfies it.
        if ($source === 'title' && isset(TitleRelationFilterConditions::PEOPLE_FIELD_ROLE[$field])) {
            return TitleRelationFilterConditions::buildTitlePeopleCondition(TitleRelationFilterConditions::PEOPLE_FIELD_ROLE[$field], $operator, $values, $alloc, $onePage);
        }
        // mediaserver_files is 1:N per media_file (one row per library the file appears
        // in); a filter matches when ANY of the file's rows satisfies it (EXISTS).
        if (FilterColumns::isMediaServerGrain($source, 'file')) {
            return LinkedRowFilterConditions::buildMediaServerFileExistsCondition($source, $field, $operator, $values, $alloc, $reach);
        }
        if (in_array($source, ['volume', 'entry', 'mediamanager_volume', 'mediamanager_entry'], true)
            || FilterColumns::isMediaServerGrain($source, 'volume')
            || FilterColumns::isMediaServerGrain($source, 'entry')
            || MetadataProviderColumnGroups::isGrain($source, 'volume')
            || MetadataProviderColumnGroups::isGrain($source, 'entry')
            || MetadataProviderColumnGroups::isGrain($source, 'match')
            || in_array($source, [NfoColumnGroups::VOLUME, NfoColumnGroups::ENTRY], true)
        ) {
            return LinkedRowFilterConditions::buildAnyLinkedEntryCondition($source, $field, $operator, $values, $alloc, $reach);
        }

        $fieldMeta = FilterValueConditions::resolveFilterFieldMeta($source, $field);

        // A title-grain equality is the one plain-column shape that is reliably narrow,
        // matching a handful of the 69K titles, so it compiles as a semi-join on
        // mf.media_item_id rather than as a predicate on the LEFT-JOINed `mt` alias.
        // buildMediaItemSemiJoin() says why that is the only term the planner can seek on.
        // Measured per count query on the production copy, `title.title_path eq` went from
        // 364 ms to 0.1 ms and `title.artist eq` from 754 ms to 31 ms, both of which are
        // top-search suggestion links. The worst case, `title.status eq 'ended'`, matches
        // 68K of 138K files and yields an id list too big to help, and it is a 2.6% wash
        // at about 179 ms against 184 ms rather than a cliff.
        //
        // It is restricted to `eq`. `is_null`, `neq` and `not_contains` are not equivalent under
        // the rewrite, because they keep matching files whose LEFT JOIN produced no title row.
        //
        // A page of known files reads the joined title row instead, because the semi-join lists
        // every item of the matching titles. On the production copy `title.original_language eq`
        // in the 101 languages of a style's Only When took 279 to 588 ms per 200-row page as
        // semi-joins and 2 to 4 ms as joined rows.
        if ($source === 'title' && $field === 'release_date' && $operator === 'eq' && !$onePage) {
            $select = FilterColumns::shownDateSemiJoinSelect(static fn(string $column): ?SqlFragment => FilterValueConditions::buildColumnCondition($column, $operator, $values, $fieldMeta, $alloc));
            if ($select !== null) {
                return TitleRelationFilterConditions::buildMediaItemSemiJoin([$select->sql], $select->bindings);
            }
        }
        if ($source === 'title' && $operator === 'eq' && !$onePage) {
            $inner = FilterValueConditions::buildColumnCondition(FilterColumns::qualifiedColumn('_smt', $source, $field), $operator, $values, $fieldMeta, $alloc);
            if ($inner !== null) {
                return TitleRelationFilterConditions::buildMediaItemSemiJoin(
                    ['SELECT _smi.id FROM ' . FilterColumns::titleSemiJoinSource($field) . '
                    WHERE ' . $inner->sql],
                    $inner->bindings,
                );
            }
        }

        // A page of known files names the folder of each of its files, which costs less than
        // listing every file of the folders it asks about.
        if ($source === 'file' && $field === 'library_folder' && !$onePage) {
            $byFolderRange = self::buildLibraryFolderCondition($alias, $operator, FilterValueParser::normalizeValuesForField($values, $fieldMeta, false), $alloc);
            if ($byFolderRange !== null) {
                return $byFolderRange;
            }
        }

        if ($source === 'file' && $field === 'file_type' && $operator === 'eq') {
            $byExtension = self::buildFileTypeIsCondition($alias, $values, $fieldMeta, $alloc);
            if ($byExtension !== null) {
                return $byExtension;
            }
        }

        // A positive rule on the Release Date a person sees tests the title's own date as a stored
        // column and asks a provider only for a title with none. Naming the details row as required
        // lets SQLite filter the titles first, as it does for a rule on a stored column, so a
        // library whose titles hold their own dates pays about what it paid for the stored date.
        // Every title has a details row, and a file with none has no date. `neq`, `not_contains`,
        // and `is_null` keep the plain form, because they match a file with no title too.
        if ($source === 'title' && $field === 'release_date' && $operator !== 'is_null' && !FilterValueConditions::isNegativeOperator($operator)) {
            $side = TitleDetailFields::sideAlias($alias);
            $own = FilterValueConditions::buildColumnCondition($side . '.release_date', $operator, $values, $fieldMeta, $alloc);
            $provider = FilterValueConditions::buildColumnCondition(ShownTitleIdentity::detailsProviderDateSql($side), $operator, $values, $fieldMeta, $alloc);
            if ($own !== null && $provider !== null) {
                $none = $side . '.release_date IS NULL';

                return new SqlFragment(
                    '(' . $side . '.media_title_id IS NOT NULL AND (' . $own->sql . ' OR ' . $none . ') AND (' . $own->sql . ' OR (' . $none . ' AND ' . $provider->sql . ')))',
                    $own->bindings + $provider->bindings,
                );
            }
        }

        return FilterValueConditions::buildColumnCondition(FilterColumns::qualifiedColumn($alias, $source, $field), $operator, $values, $fieldMeta, $alloc);
    }

    /**
     * File Type "is" a name, which seeks the extensions those names hold in the extension's own
     * index, so the answer is the one the cells show without working out a name. Worked out,
     * the name is read from every file of the library: about 180 ms against about 7 ms for
     * "MKV Video" on a library of about 138,000 files. Null when the rule names nothing, which
     * leaves the plain comparison.
     *
     * {@see FileTypeName::extensionOf()} gives an extension only when that extension's name is
     * the one asked for, and it has no space or dot at its ends, so every file whose extension
     * equals it without case shows that name. Comparing the worked-out name as well found no
     * other file and cost about 5 µs for each file found, about 20 ms of a page of 4,000 JPG
     * files.
     *
     * @param string[] $values
     * @param array<string, mixed>|null $fieldMeta
     */
    private static function buildFileTypeIsCondition(string $alias, array $values, ?array $fieldMeta, SqlPlaceholderAllocator $alloc): ?SqlFragment
    {
        $names = FilterValueParser::normalizeValuesForField($values, $fieldMeta, false);
        if ($names === []) {
            return null;
        }
        $extensions = [];
        foreach ($names as $name) {
            $extension = FileTypeName::extensionOf($name);
            if ($extension !== null) {
                $extensions[$extension] = $extension;
            }
        }
        // Every file's type holds its extension, so a name that holds none is no file's type. The
        // condition is a comparison, never a bare `0`, because SQLite refuses a statement that
        // forces an index beside a bare `0` with "no query solution", and a flat page forces one. It is
        // not `1 = 0` either, which marks a rule that could not be compiled.
        if ($extensions === []) {
            return SqlFragment::raw('0 = 1');
        }
        $bindings = [];
        $placeholders = [];
        foreach ($extensions as $extension) {
            $placeholder = $alloc->next();
            $placeholders[] = $placeholder;
            $bindings[$placeholder] = [$extension, SQLITE3_TEXT];
        }

        return new SqlFragment(
            "{$alias}.file_extension COLLATE NOCASE IN (" . implode(', ', $placeholders) . ')',
            $bindings,
        );
    }

    /**
     * A Library Folder rule through ranges of the folders' paths, which an index seeks, rather
     * than through the folder each file's path names, which reads every file of the library on every
     * request: on a library of about a million files the count took about 13 to 17 seconds, and an
     * empty Media Table with the rule about a minute, against 1 to 240 ms. Each form answers what
     * {@see LibraryOfPathSql::libraryFolderIdOf()} answers. Null for an operator it has no form for,
     * which leaves the plain comparison.
     *
     * @param string[] $values
     */
    private static function buildLibraryFolderCondition(string $alias, string $operator, array $values, SqlPlaceholderAllocator $alloc): ?SqlFragment
    {
        if ($operator === 'is_null' || $operator === 'is_not_null') {
            $none = LibraryOfPathSql::rowLiesInNoFolder($alias);

            return SqlFragment::raw($operator === 'is_null' ? $none : 'NOT ' . $none);
        }
        if (($operator !== 'eq' && $operator !== 'neq') || $values === []) {
            return null;
        }
        $names = [];
        $bindings = [];
        foreach (array_values($values) as $value) {
            $name = $alloc->next();
            $names[] = $name;
            $bindings[$name] = [$value, SQLITE3_TEXT];
        }
        $inFolders = LibraryOfPathSql::rowLiesInFolders($alias, '(' . implode(', ', $names) . ')');

        return new SqlFragment($operator === 'eq' ? $inFolders : 'NOT ' . $inFolders, $bindings);
    }

    /**
     * Compiles ONE raw-JSON (`extra`/`misc`) rule against an explicit column reference, for
     * the style match-set pass
     * ({@see \App\Web\Services\MediaRowEnricher::resolveStyleMatchSets()}).
     *
     * A style on a General-grain JSON column cannot be answered from the rendered cell: the
     * projection caps it at {@see MediaColumnReferenceCatalog::JSON_BLOB_DISPLAY_CAP}
     * characters, and on the production library 518 of the 607 `"IsTruncated"` keys sit past
     * that cap. The match set is computed in SQL against the full column instead, and this
     * is the seam that keeps it compiling through the private builder the filter uses, so a
     * filter and a style spelling the same rule cannot drift into answering it
     * differently.
     *
     * `$col` is a code-built identifier, the catalog's column name quoted by the caller,
     * rather than user input, and the rule's values are bound as everywhere else in this
     * class. It returns null for a field the catalog does not declare `json_blob`, or an
     * operator that field does not offer. Both mean there is no match set, and the caller
     * leaves the rule to its ordinary in-memory evaluation.
     *
     * @param string[] $values
     */
    public function buildJsonBlobCondition(
        string $source,
        string $field,
        string $col,
        string $operator,
        array $values,
        SqlPlaceholderAllocator $alloc,
    ): ?SqlFragment {
        $meta = FilterValueConditions::resolveFilterFieldMeta($source, $field);
        if ($meta === null || ($meta['json_blob'] ?? false) !== true) {
            return null;
        }

        $operators = $meta['operators'] ?? null;
        if (!is_array($operators) || !in_array($operator, $operators, true)) {
            return null;
        }

        return FilterValueConditions::buildColumnCondition($col, $operator, $values, $meta, $alloc);
    }
}
