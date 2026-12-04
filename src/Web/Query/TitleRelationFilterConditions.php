<?php

declare(strict_types=1);

namespace App\Web\Query;

use App\Connections\Registry\ConnectionInUseSql;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Utils\Cast;
use App\MediaManager\MediaManagerWinningRow;
use App\MediaTable\Fields\FilterValueParser;

/**
 * Compiles filters on a title's people and tags, and wraps a narrow title-side predicate
 * as the `mf.media_item_id` semi-join the planner can seek on.
 */
final class TitleRelationFilterConditions
{
    /** One `media_title_people.role_kind` per title-level people filter field. */
    public const array PEOPLE_FIELD_ROLE = [
        'actors'    => 'actor',
        'directors' => 'director',
        'writers'   => 'writer',
        'producers' => 'producer',
    ];

    /**
     * One `role_kind` per unified `people`-group field. Unlike the title-only
     * {@see self::PEOPLE_FIELD_ROLE}, these match over media_title_people or
     * media_entry_people, so a hit spans album-level and track-level credits. The `person`
     * field, which means any role, is handled separately as a null role.
     */
    public const array PEOPLE_GROUP_ROLE = [
        'actor'     => 'actor',
        'director'  => 'director',
        'writer'    => 'writer',
        'producer'  => 'producer',
        'composer'  => 'composer',
        'performer' => 'performer',
        'conductor' => 'conductor',
        'lyricist'  => 'lyricist',
        'arranger'  => 'arranger',
        'remixer'   => 'remixer',
        'mixer'     => 'mixer',
        'crew'      => 'crew',
    ];

    /**
     * Opening text of every term {@see self::buildMediaItemSemiJoin()} and the title key sets
     * emit. A term for the items outside a list never holds it.
     *
     * {@see \App\Web\Query\MediaTableIndexHints::buildIndexHint()} looks for it in a
     * compiled WHERE clause to decide whether the query already has a term the planner can
     * seek on, because forcing a sort index would undo the semi-join. It derives that from
     * the compiled SQL rather than re-deciding it from the rule list, because a second copy
     * of the logic deciding which rules compile to a semi-join stops matching the moment a
     * new source is routed through that method.
     */
    public const string MEDIA_ITEM_SEMI_JOIN_MARKER = 'mf.media_item_id IN (';

    /**
     * Compile the derived effective-tag count with integer bindings. The COUNT
     * expression carries no column affinity, so the generic eq/neq path (text
     * bindings coerced by column affinity) would never match an integer count.
     *
     * @param string[] $values
     */
    public static function buildTitleTagCountCondition(
        string $operator,
        array $values,
        SqlPlaceholderAllocator $alloc,
    ): ?SqlFragment {
        $col = '(SELECT COUNT(DISTINCT mtt_fc.tag_id) FROM media_title_tags mtt_fc'
            . ' WHERE mtt_fc.media_title_id = mt.id)';
        if ($operator === 'is_null') {
            return SqlFragment::raw("{$col} = 0");
        }
        if ($operator === 'is_not_null') {
            return SqlFragment::raw("{$col} > 0");
        }

        $counts = [];
        foreach ($values as $value) {
            $raw = trim($value);
            if ($raw !== '' && ctype_digit($raw)) {
                $counts[] = (int) $raw;
            }
        }
        if ($counts === []) {
            return null;
        }

        if ($operator === 'eq' || $operator === 'neq') {
            $bindings = [];
            $names = [];
            foreach ($counts as $count) {
                $name = $alloc->next();
                $names[] = $name;
                $bindings[$name] = [$count, SQLITE3_INTEGER];
            }
            $not = $operator === 'neq' ? 'NOT ' : '';

            return new SqlFragment("{$col} {$not}IN (" . implode(', ', $names) . ')', $bindings);
        }

        $op = match ($operator) {
            'gt' => '>',
            'gte' => '>=',
            'lt' => '<',
            'lte' => '<=',
            default => null,
        };
        if ($op === null) {
            return null;
        }
        $name = $alloc->next();

        return new SqlFragment("{$col} {$op} {$name}", [$name => [$counts[0], SQLITE3_INTEGER]]);
    }

    /**
     * Compile canonical title-tag set membership with indexed correlated probes.
     *
     * @param array<string, mixed> $rule
     */
    public static function buildTitleTagSetCondition(
        string $operator,
        array $rule,
        SqlPlaceholderAllocator $alloc,
    ): ?SqlFragment {
        $baseExists = 'SELECT 1 FROM media_title_tags mtt WHERE mtt.media_title_id = mt.id';
        if ($operator === 'is_untagged') {
            return SqlFragment::raw("NOT EXISTS ({$baseExists})");
        }
        if ($operator === 'is_tagged') {
            return SqlFragment::raw("EXISTS ({$baseExists})");
        }

        $lookup = is_array($rule['resolved_lookup'] ?? null) ? $rule['resolved_lookup'] : [];
        $unresolved = array_values((array) ($lookup['unresolved'] ?? []));
        $ids = array_values(array_unique(array_filter(
            array_map(static fn(mixed $id): int => Cast::toInt($id), (array) ($lookup['tag_ids'] ?? [])),
            static fn(int $id): bool => $id > 0,
        )));

        if ($ids === []) {
            return match ($operator) {
                'has_none' => SqlFragment::raw('1 = 1'),
                'has_any', 'has_all', 'has_exactly' => SqlFragment::raw('1 = 0'),
                default => null,
            };
        }

        $bindings = [];
        $placeholders = [];
        foreach ($ids as $id) {
            $name = $alloc->next();
            $placeholders[] = $name;
            $bindings[$name] = [$id, SQLITE3_INTEGER];
        }
        $in = implode(', ', $placeholders);
        $matchingExists = "EXISTS ({$baseExists} AND mtt.tag_id IN ({$in}))";

        if ($operator === 'has_any') {
            return new SqlFragment($matchingExists, $bindings);
        }
        if ($operator === 'has_none') {
            return new SqlFragment("NOT {$matchingExists}", $bindings);
        }
        if ($unresolved !== [] && in_array($operator, ['has_all', 'has_exactly'], true)) {
            return SqlFragment::raw('1 = 0');
        }

        $requestedCount = count($ids);
        $matchedCount = "(SELECT COUNT(DISTINCT mtt.tag_id)
                            FROM media_title_tags mtt
                           WHERE mtt.media_title_id = mt.id
                             AND mtt.tag_id IN ({$in}))";
        if ($operator === 'has_all') {
            return new SqlFragment("{$matchedCount} = {$requestedCount}", $bindings);
        }
        if ($operator === 'has_exactly') {
            $effectiveCount = '(SELECT COUNT(DISTINCT mtt_all.tag_id)'
                . ' FROM media_title_tags mtt_all WHERE mtt_all.media_title_id = mt.id)';
            return new SqlFragment(
                "({$matchedCount} = {$requestedCount} AND {$effectiveCount} = {$requestedCount})",
                $bindings,
            );
        }

        return null;
    }

    /**
     * Wraps a 1:N-side predicate as a semi-join on `mf.media_item_id`, which is the shape
     * that lets SQLite drive the whole media-table query from
     * `idx_media_files_media_item_id` rather than walking every live file.
     *
     * The outer query cannot be planned any other way. media_files reaches the identity
     * chain through `LEFT JOIN media_items mi` and then `LEFT JOIN media_titles mt`, and the
     * right table of a LEFT JOIN cannot be hoisted above its left table. A predicate written
     * against `mt`, or a correlated EXISTS keyed on `mt.id` or `mf.media_item_id`, therefore
     * forces a scan of media_files with a probe per row, and that probe is paid 138K times
     * however selective the predicate is. A term on `mf.media_item_id` is a predicate on the
     * outermost table, so the planner may seek.
     *
     * Measured on the 138K-file production copy, `people.person eq 'Tom Cruise'`, which is
     * the media page a top-search person suggestion opens, went from about 630 ms to 21 ms per
     * query. The page issues four of them, for the count, the folder structure, the folder
     * count and the data, so it went from 12.3 s to 0.1 s.
     *
     * The rewrite is exact rather than an approximation. `EXISTS (SELECT 1 FROM x WHERE
     * x.media_item_id = mf.media_item_id AND p)` and `mf.media_item_id IN (SELECT
     * x.media_item_id FROM x WHERE p)` agree on every row, including a file with a NULL
     * media_item_id, because `NULL IN (…)` is NULL and does not match, as the EXISTS finds
     * no junction row. It is worth applying only when the id list is small.
     *
     * @param non-empty-list<string> $selects One `SELECT <media_item_id> FROM …` per branch.
     *                                        Several branches are UNION-ed, which is an OR
     *                                        over grains.
     * @param array<string, array{0: float|int|string|null, 1: int}> $bindings
     */
    public static function buildMediaItemSemiJoin(array $selects, array $bindings): SqlFragment
    {
        return new SqlFragment(
            self::MEDIA_ITEM_SEMI_JOIN_MARKER . implode("\n                    UNION\n                    ", $selects) . ')',
            $bindings,
        );
    }

    /**
     * Builds a filter on the names one kind of `media_title_names` row gives a title, from the
     * connection of the media manager row `$alias` names.
     *
     * The list reads as the JSON text lists do: `eq` and `contains` match when one name
     * does, `neq` and `not_contains` when none does, and `is_null` when the title has no name
     * of the kind.
     *
     * @param string[] $values
     */
    public static function buildTitleNameCondition(string $alias, string $kind, string $operator, array $values, SqlPlaceholderAllocator $alloc): ?SqlFragment
    {
        $kindName = $alloc->next();
        $bindings = [$kindName => [$kind, SQLITE3_TEXT]];
        $scope = "_mtn.media_title_id = {$alias}.media_title_id AND _mtn.connection_id = {$alias}.connection_id AND _mtn.kind = {$kindName}";
        if ($operator === 'is_null' || $operator === 'is_not_null') {
            $exists = "EXISTS (SELECT 1 FROM media_title_names _mtn WHERE {$scope})";

            return new SqlFragment($operator === 'is_null' ? 'NOT ' . $exists : $exists, $bindings);
        }

        $inner = FilterValueConditions::buildColumnCondition(
            '_mtn.name',
            FilterValueConditions::positiveOperator($operator),
            $values,
            ['type' => 'text', 'value_type' => 'enum'],
            $alloc,
        );
        if ($inner === null) {
            return null;
        }
        $exists = "EXISTS (SELECT 1 FROM media_title_names _mtn WHERE {$scope} AND ({$inner->sql}))";

        return new SqlFragment(
            FilterValueConditions::isNegativeOperator($operator) ? 'NOT ' . $exists : $exists,
            array_merge($bindings, $inner->bindings),
        );
    }

    /**
     * Builds a title-level people filter: a title matches when any credited person satisfies
     * the name rule. `$roleType` (from the internal {@see self::PEOPLE_FIELD_ROLE} map)
     * scopes the match to one role, and passing null matches a person in any role, which
     * is the generic `title.person` field.
     *
     * @param string[] $values
     */
    public static function buildTitlePeopleCondition(?string $roleType, string $operator, array $values, SqlPlaceholderAllocator $alloc, bool $onePage = false): ?SqlFragment
    {
        return self::buildPeopleCondition($roleType, false, $operator, $values, $alloc, $onePage);
    }

    /**
     * Builds a unified People-group filter matching when a credited person satisfies the
     * name rule at EITHER grain: album-level (media_title_people, keyed on the title) OR
     * per-track (media_entry_people, reached via the item's media_entry_items links). A
     * null `$roleType` matches any role (the `person` field); otherwise both halves scope
     * to that role_kind.
     *
     * The album half references mt.id, so the caller joins media_titles whenever a People
     * filter is present, which MediaTableJoins::resolveDependencies() wires up.
     *
     * @param string[] $values
     */
    public static function buildUnifiedPeopleCondition(?string $roleType, string $operator, array $values, SqlPlaceholderAllocator $alloc, bool $onePage = false): ?SqlFragment
    {
        return self::buildPeopleCondition($roleType, true, $operator, $values, $alloc, $onePage);
    }

    /**
     * One people rule. A credited name is never missing, so `is_null` is the complement of
     * `is_not_null`, a title without a credit. A negative rule is the complement of its
     * positive form, so a title that credits the person and someone else is left out.
     *
     * A positive rule is the semi-join of {@see buildMediaItemSemiJoin()}. A negative rule,
     * `is_null` and a query of one page probe each file's credits, because most files match
     * them and a page stops at its last row. A request that counts reads the items of
     * {@see peopleItemSelect()} as a key set instead.
     *
     * @param string[] $values
     */
    private static function buildPeopleCondition(?string $roleType, bool $withTracks, string $operator, array $values, SqlPlaceholderAllocator $alloc, bool $onePage): ?SqlFragment
    {
        $negated = $operator === 'is_null' || FilterValueConditions::isNegativeOperator($operator);
        $positive = $operator === 'is_null' ? 'is_not_null' : FilterValueConditions::positiveOperator($operator);

        if ($onePage || $negated) {
            $exists = self::peopleExists($roleType, $withTracks, $positive, $values, $alloc);

            return $exists === null || !$negated ? $exists : new SqlFragment('NOT ' . $exists->sql, $exists->bindings);
        }

        $items = self::peopleItemSelect($roleType, $withTracks, $positive, $values, $alloc);

        return $items === null ? null : self::buildMediaItemSemiJoin([$items->sql], $items->bindings);
    }

    /**
     * The people a rule names, by name and role, as `_ppl` joined to `$credit`.
     *
     * @param string[] $values
     */
    private static function peoplePredicate(?string $roleType, string $credit, string $operator, array $values, SqlPlaceholderAllocator $alloc): ?SqlFragment
    {
        $name = FilterValueConditions::buildColumnCondition('_ppl.name', $operator, $values, ['type' => 'text', 'value_type' => 'enum'], $alloc);
        if ($name === null || $roleType === null) {
            return $name;
        }
        $role = $alloc->next();

        return new SqlFragment($credit . '.role_kind = ' . $role . ' AND (' . $name->sql . ')', [...$name->bindings, $role => [$roleType, SQLITE3_TEXT]]);
    }

    /**
     * The ids of the media items a positive people rule matches, from the matching people
     * outward.
     *
     * A read the caller caps reads the people before the track credits. SQLite reads every
     * credit instead, 180 ms against 45 ms for a whole name on 491,000 people, and a part most
     * names hold reaches the cap in the title credits.
     *
     * @param string[] $values
     */
    public static function peopleItemSelect(?string $roleType, bool $withTracks, string $operator, array $values, SqlPlaceholderAllocator $alloc, bool $capped = false): ?SqlFragment
    {
        if ($operator === 'is_not_null') {
            return self::creditedItemSelect($roleType, $withTracks, $alloc);
        }
        $title = self::peoplePredicate($roleType, '_mtp', $operator, $values, $alloc);
        if ($title === null) {
            return null;
        }
        $selects = [new SqlFragment('SELECT _smi.id FROM people _ppl
                    JOIN media_title_people _mtp ON _mtp.person_id = _ppl.id
                    JOIN media_items _smi ON _smi.media_title_id = _mtp.media_title_id
                    WHERE ' . ConnectionInUseSql::creditCountsAcrossTitles('_mtp') . ' AND ' . $title->sql, $title->bindings)];

        // media_entries is skipped, because media_entry_items and media_entry_people both key
        // on media_entries.id, so joining them directly on media_entry_id is the same set with
        // one B-tree less to walk.
        $track = $withTracks ? self::peoplePredicate($roleType, '_mep', $operator, $values, $alloc) : null;
        if ($track !== null) {
            $selects[] = new SqlFragment('SELECT _mei.media_item_id FROM people _ppl
                    ' . ($capped ? 'CROSS ' : '') . 'JOIN media_entry_people _mep ON _mep.person_id = _ppl.id
                    JOIN media_entry_items _mei ON _mei.media_entry_id = _mep.media_entry_id
                    WHERE ' . $track->sql, $track->bindings);
        }

        return SqlFragment::merge("\n                    UNION\n                    ", ...$selects);
    }

    /**
     * The ids of the media items with a credit in the role, or in any role. A credit always names
     * a person, whose name is never missing, so the people are not read. Reading them walked every
     * credit: about 2.9 s against about 0.24 s for about 137,700 files on a library of about 247,600 title
     * credits.
     */
    private static function creditedItemSelect(?string $roleType, bool $withTracks, SqlPlaceholderAllocator $alloc): SqlFragment
    {
        $selects = [];
        foreach ($withTracks ? ['_mtp', '_mep'] : ['_mtp'] as $credit) {
            $bindings = [];
            $role = '';
            if ($roleType !== null) {
                $name = $alloc->next();
                $bindings[$name] = [$roleType, SQLITE3_TEXT];
                $role = ' AND ' . $credit . '.role_kind = ' . $name;
            }
            // A title credit of a metadata provider connection that is off credits nobody.
            $selects[] = new SqlFragment($credit === '_mtp'
                ? 'SELECT _smi.id FROM media_items _smi WHERE _smi.media_title_id IN (SELECT _mtp.media_title_id FROM media_title_people _mtp WHERE '
                    . ConnectionInUseSql::creditCountsAcrossTitles('_mtp') . $role . ')'
                : 'SELECT _mei.media_item_id FROM media_entry_items _mei WHERE _mei.media_entry_id IN (SELECT _mep.media_entry_id FROM media_entry_people _mep WHERE 1' . $role . ')', $bindings);
        }

        return SqlFragment::merge("\n                    UNION\n                    ", ...$selects);
    }

    /**
     * A positive people rule as correlated probes, which a query of one page runs once per row.
     * A whole name is looked up first, so each file probes the credits' key for a known id. A
     * part of one can name most people, and is compared credit by credit.
     *
     * @param string[] $values
     */
    private static function peopleExists(?string $roleType, bool $withTracks, string $operator, array $values, SqlPlaceholderAllocator $alloc): ?SqlFragment
    {
        $title = self::creditPredicate($roleType, '_mtp', $operator, $values, $alloc);
        if ($title === null) {
            return null;
        }
        $exists = new SqlFragment('EXISTS (SELECT 1 FROM media_title_people _mtp'
            . $title['join'] . ' WHERE _mtp.media_title_id = mt.id AND ' . ConnectionInUseSql::creditCounts('_mtp') . ' AND ' . $title['where']->sql . ')', $title['where']->bindings);

        $track = $withTracks ? self::creditPredicate($roleType, '_mep', $operator, $values, $alloc) : null;
        if ($track === null) {
            return $exists;
        }
        $either = SqlFragment::merge(' OR ', $exists, new SqlFragment('EXISTS (SELECT 1 FROM media_entry_items _mei
                    JOIN media_entry_people _mep ON _mep.media_entry_id = _mei.media_entry_id'
            . $track['join'] . ' WHERE _mei.media_item_id = mf.media_item_id AND ' . $track['where']->sql . ')', $track['where']->bindings));

        return new SqlFragment('(' . $either->sql . ')', $either->bindings);
    }

    /**
     * The join and the condition that tests one credit, named `$credit`, for the people a rule
     * names. The NOCASE list seeks the index on names, and the second one compares them exactly.
     *
     * @param string[] $values
     * @return array{join: string, where: SqlFragment}|null
     */
    private static function creditPredicate(?string $roleType, string $credit, string $operator, array $values, SqlPlaceholderAllocator $alloc): ?array
    {
        $meta = ['type' => 'text', 'value_type' => 'enum'];
        $names = FilterValueParser::normalizeValuesForField($values, $meta, false);
        if ($operator !== 'eq' || $names === []) {
            $where = self::peoplePredicate($roleType, $credit, $operator, $values, $alloc);

            return $where === null ? null : ['join' => ' JOIN people _ppl ON _ppl.id = ' . $credit . '.person_id', 'where' => $where];
        }

        $bindings = [];
        foreach ($names as $name) {
            $bindings[$alloc->next()] = [$name, SQLITE3_TEXT];
        }
        $list = implode(', ', array_keys($bindings));
        $role = '';
        if ($roleType !== null) {
            $placeholder = $alloc->next();
            $bindings[$placeholder] = [$roleType, SQLITE3_TEXT];
            $role = $credit . '.role_kind = ' . $placeholder . ' AND ';
        }

        return ['join' => '', 'where' => new SqlFragment(
            $role . $credit . '.person_id IN (SELECT _ppl.id FROM people _ppl WHERE _ppl.name COLLATE NOCASE IN (' . $list . ') AND _ppl.name IN (' . $list . '))',
            $bindings,
        )];
    }

    /**
     * Positive `mediamanager_title.tags` equality as a `mf.media_item_id` semi-join.
     *
     * Starts from the satellite side: find the mediamanager_titles rows of the right
     * connection type whose tag array contains a requested id, keep only rows that ARE
     * their title's winning satellite row, which is the lowest connection_id and the row
     * the LEFT JOIN in buildJoinSql() would have picked, so the rewrite cannot match a tag
     * on a non-winning row the joined form would not see, and map them to media items.
     * mediamanager_titles is ~14K rows, so this scans it once instead of running the winner
     * pick + LIKE once per each of the 139K files.
     *
     * There is one SELECT per instance type, because a remote id means different things in
     * Radarr and Sonarr, and {@see self::buildMediaItemSemiJoin()} UNIONs them. It returns
     * null when nothing resolved, and the caller then falls through to
     * {@see FilterValueConditions::buildTypedIdArrayCondition()}, which compiles the match-nothing form.
     *
     * All interpolated values are validated positive integers ({@see FilterValueConditions::typedLookupIdSets()}).
     *
     * @param array<string, mixed> $rule
     */
    public static function buildMediaManagerTitleTagsSemiJoin(array $rule): ?SqlFragment
    {
        $tags = FilterColumns::qualifiedColumn('_sst', 'mediamanager_title', 'tags');
        $delimited = "',' || REPLACE(REPLACE(COALESCE({$tags}, '[]'),'[',''),']','') || ','";

        $selects = [];
        foreach (FilterValueConditions::typedLookupIdSets($rule) as $sets) {
            $idLikes = array_map(fn(int $id): string => "({$delimited}) LIKE '%,{$id},%'", $sets['ids']);
            $idClause = count($idLikes) === 1 ? $idLikes[0] : '(' . implode(' OR ', $idLikes) . ')';
            $selects[] = 'SELECT _smi.id FROM mediamanager_titles _sst
                    JOIN media_items _smi ON _smi.media_title_id = _sst.media_title_id
                    WHERE _sst.connection_id IN (' . implode(',', $sets['connection_ids']) . ')
                      AND ' . $idClause . '
                      AND _sst.id = ' . MediaManagerWinningRow::titleWinningIdSubquery('_sst.media_title_id');
        }

        if ($selects === []) {
            return null;
        }

        return self::buildMediaItemSemiJoin($selects, []);
    }
}
