<?php

declare(strict_types=1);

namespace App\Web\Query;

use App\Connections\Registry\ConnectionInUseSql;
use App\Core\Database\BuiltQuery;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\RowCast;
use App\MediaManager\MediaManagerWinningRow;
use App\MediaServer\Support\MediaServerColumnGroups;
use App\MediaServer\Support\MediaServerWinningRow;
use App\MediaTable\Fields\FilterValueParser;
use App\MediaTable\Fields\TrackPosition;
use App\Web\Models\MediaQueryState;

/**
 * The files a style preset marks, found from one set of rows for each source its conditions read,
 * each read from that source's own table and its index, rather than by testing every file of the
 * library against every condition.
 *
 * A style's conditions join with OR, each one on a different table, so no index answers the whole
 * condition and the table's own statement reads every file: two seconds for Recently Added or
 * Missing IDs on a library of a million files that marks fewer than a thousand. Here each OR group
 * is answered from the table of one of its rules, such as the Plex episodes added this week, and the
 * files those rows belong to are the files the group marks. A source's files are those of all its
 * groups, so Recently Added reads 15 sets: the file, the title, the Servarr title and file, the
 * title, season, and episode of Plex, Jellyfin, and Emby, and the two halves of Date Added. Each set
 * then keeps the files the table shows, which leaves out a removed file and a work folder's, and the
 * style marks the files of every set.
 *
 * A set reads its row as the table does: the winning row of a Servarr or a media server title, any
 * linked row of a season or an episode, and only rows of a connection in use, so it names the files
 * its group marks and no others. An AND group is answered from one rule only when every other rule
 * reads the same row, as the title rules of Missing IDs all read the file's title. Date Added reads a
 * media server's date or else the file's modified time, so its two sets each hold more than it marks,
 * and the table's own condition for Date Added tests their files. A style with a group no set
 * answers, such as one that reads a file's tracks, is left to the table's statement, {@see plan()}
 * answering null.
 */
final readonly class StyleMarkedSets
{
    /** The operators a set reads: a rule that a missing row also meets, such as `is_null`, has no set of rows. */
    private const array OPERATORS = ['eq', 'gt', 'gte', 'lt', 'lte'];

    /** The operators Date Added's sets hold every match of, a time from now after which a file was added. */
    private const array FROM_NOW = ['gt', 'gte'];

    /**
     * The file fields whose sets an index reads in range order, so a rare range costs no more than
     * its rows. A size or a modified time compares through a cast the index cannot seek, and a set
     * of a rare size read every file before the table's own statement found its first thousand.
     */
    private const array FILE_FIELDS = ['created_at'];

    /** The title fields `media_titles` holds itself, a table small enough to read in full. */
    private const array TITLE_FIELDS = ['added_at', 'kind', 'tvdb_id', 'tmdb_id', 'imdb_id', 'tvmaze_id', 'musicbrainz_artist_id', 'musicbrainz_release_group_id', 'musicbrainz_release_id'];

    /** The title rules that narrow a title's set, though a file with no title also meets them. */
    private const array TITLE_NARROWING = ['is_null', 'is_not_null'];

    /** The field of the Servarr and media server tables an index reads, which V290 made. */
    private const string REMOTE_ADDED = 'remote_added_at';

    /** @param list<BuiltQuery> $marked Each source's statement, which names the files it marks, at most one past the cap. */
    private function __construct(private array $marked, private int $cap) {}

    /**
     * The statements that find what the state's rules mark, one for each source, or null when a
     * group of the rules has no set and only the table's own statement can answer it, or when the
     * rules are one AND group, which the table's statement seeks by its own indexes.
     */
    public static function plan(MediaQueryState $state, int $cap): ?self
    {
        $groups = self::groups($state->filterRules);
        if (count($groups) < 2) {
            return null;
        }
        $alloc = new SqlPlaceholderAllocator('mk');
        $now = time();
        /** @var array<string, array{from: string, conditions: list<SqlFragment>, exact: bool, groups: list<list<array<string, mixed>>>}> $sources */
        $sources = [];
        foreach ($groups as $group) {
            $sets = self::groupSets($group, $alloc, $now);
            if ($sets === null) {
                return null;
            }
            foreach ($sets as $key => $set) {
                $sources[$key] ??= ['from' => $set['from'], 'conditions' => [], 'exact' => $set['exact'], 'groups' => []];
                $sources[$key]['conditions'][] = $set['condition'];
                $sources[$key]['groups'][] = $group;
            }
        }
        $builder = new MediaTableQueryBuilder();
        $marked = [];
        foreach ($sources as $key => $source) {
            $query = $builder->buildAllIdsQueryOver(self::tested($state, $source['exact'] ? [] : $source['groups']), self::driver($key, $source['from'], $source['conditions']));
            $marked[] = new BuiltQuery($query->sql . ' LIMIT ' . ($cap + 1), $query->bindings);
        }

        return new self($marked, $cap);
    }

    /**
     * The ids of the files the style marks, one past the cap at most, read source by source until
     * more than the cap are found. Under the cap they are every file the style marks.
     *
     * @param \Closure(BuiltQuery): Result<array<int, array<string, mixed>>> $read
     * @return Result<list<int>>
     */
    public function idsUpTo(\Closure $read): Result
    {
        $found = [];
        foreach ($this->marked as $query) {
            $rows = $read($query);
            if ($rows->isFailure()) {
                return $rows;
            }
            foreach ($rows->getValue() as $row) {
                $found[RowCast::int($row['id'] ?? null)] = true;
            }
            if (count($found) > $this->cap) {
                break;
            }
        }

        return Result::successWithArray(array_slice(array_keys($found), 0, $this->cap + 1), 'Style marks read from ' . count($this->marked) . ' sets.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /** @return list<BuiltQuery> The statement of each source, in the order they are read. */
    public function statements(): array
    {
        return $this->marked;
    }

    /**
     * The files of one source's rows, each file once. Each condition reads its own rows by the
     * table's index, and the files of all of them are read one after another, because an OR of two
     * ranges, such as added in the last day or in the last week, reads the whole table instead.
     * The titles are read in full whatever their conditions, so theirs are one OR.
     *
     * @param list<SqlFragment> $conditions
     */
    private static function driver(string $key, string $from, array $conditions): BuiltQuery
    {
        if ($key === 'title') {
            $condition = SqlFragment::merge(' OR ', ...array_map(
                static fn(SqlFragment $one): SqlFragment => new SqlFragment('(' . $one->sql . ')', $one->bindings),
                $conditions,
            ));

            return new BuiltQuery('SELECT DISTINCT id FROM (' . sprintf($from, '(' . $condition->sql . ')') . ')', $condition->bindings);
        }
        $arms = array_map(static fn(SqlFragment $one): string => sprintf($from, '(' . $one->sql . ')'), $conditions);

        return new BuiltQuery(
            'SELECT DISTINCT id FROM (' . implode(' UNION ALL ', $arms) . ')',
            array_merge(...array_map(static fn(SqlFragment $one): array => $one->bindings, $conditions)),
        );
    }

    /**
     * The request with only the groups a set holds more files than, which its statement tests
     * again, or none, so the statement keeps the files the table shows.
     *
     * @param list<list<array<string, mixed>>> $groups
     */
    private static function tested(MediaQueryState $state, array $groups): MediaQueryState
    {
        $tested = clone $state;
        $tested->filterRules = [];
        foreach ($groups as $index => $group) {
            foreach ($group as $position => $rule) {
                $last = $position === count($group) - 1;
                $tested->filterRules[] = ['connector' => $last && $index < count($groups) - 1 ? 'or' : 'and'] + $rule;
            }
        }

        return $tested;
    }

    /**
     * The rules' AND groups, split where a rule ORs the next, as {@see FilterConditionBuilder} splits them.
     *
     * @param array<int, array<string, mixed>> $rules
     * @return list<list<array<string, mixed>>>
     */
    private static function groups(array $rules): array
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

        return $groups;
    }

    /**
     * The sets that answer one AND group, by source, or null when none does. A group of title rules
     * alone is one set of titles, because each rule reads the file's one title. Any other group is
     * answered only when it holds one rule, the set of that rule's own source.
     *
     * @param list<array<string, mixed>> $group
     * @return array<string, array{from: string, condition: SqlFragment, exact: bool}>|null
     */
    private static function groupSets(array $group, SqlPlaceholderAllocator $alloc, int $now): ?array
    {
        foreach ($group as $rule) {
            if (!self::plain($rule)) {
                return null;
            }
        }
        $titles = array_filter($group, static fn(array $rule): bool => ($rule['source'] ?? '') === 'title' && in_array($rule['field'] ?? '', self::TITLE_FIELDS, true));
        if (count($titles) === count($group)) {
            return self::titleSet($group, $alloc);
        }

        return count($group) === 1 ? self::ruleSets($group[0], $alloc, $now) : null;
    }

    /**
     * Whether a rule is one the table reads as a plain comparison: on, comparing with a value, on
     * no track position.
     *
     * @param array<string, mixed> $rule
     */
    private static function plain(array $rule): bool
    {
        return ($rule['enabled'] ?? true) !== false
            && !array_key_exists('compare_to', $rule)
            && !array_key_exists(TrackPosition::KEY, $rule);
    }

    /**
     * The files of the titles that meet every rule of the group, when one rule needs a title to be
     * there, as `kind eq` does, because a file with no title meets `is_null` alone.
     *
     * @param list<array<string, mixed>> $group
     * @return array<string, array{from: string, condition: SqlFragment, exact: bool}>|null
     */
    private static function titleSet(array $group, SqlPlaceholderAllocator $alloc): ?array
    {
        $needsTitle = false;
        $conditions = [];
        foreach ($group as $rule) {
            $operator = Cast::toString($rule['operator'] ?? '');
            if (!in_array($operator, [...self::OPERATORS, ...self::TITLE_NARROWING], true)) {
                return null;
            }
            $needsTitle = $needsTitle || in_array($operator, self::OPERATORS, true);
            $condition = self::columnCondition('title', $rule, $alloc);
            if ($condition === null) {
                return null;
            }
            $conditions[] = $condition;
        }

        return $needsTitle ? ['title' => [
            'from' => 'SELECT _f.id AS id FROM media_titles _ss CROSS JOIN media_items _i ON _i.media_title_id = _ss.id'
                . ' CROSS JOIN media_files _f ON _f.media_item_id = _i.id WHERE %s',
            'condition' => SqlFragment::merge(' AND ', ...$conditions),
            'exact' => true,
        ]] : null;
    }

    /**
     * The set of one rule, by its source, or null for a source with no set.
     *
     * @param array<string, mixed> $rule
     * @return array<string, array{from: string, condition: SqlFragment, exact: bool}>|null
     */
    private static function ruleSets(array $rule, SqlPlaceholderAllocator $alloc, int $now): ?array
    {
        $source = Cast::toString($rule['source'] ?? '');
        $field = Cast::toString($rule['field'] ?? '');
        if (!in_array(Cast::toString($rule['operator'] ?? ''), self::OPERATORS, true)) {
            return null;
        }
        if ($source === 'calc_file' && $field === 'added_at') {
            return self::dateAddedSets($rule, $alloc, $now);
        }
        $from = match (true) {
            $source === 'file' && in_array($field, self::FILE_FIELDS, true)
                => 'SELECT _ss.id AS id FROM media_files _ss WHERE _ss.deleted_at IS NULL AND %s',
            $field !== self::REMOTE_ADDED => null,
            $source === 'mediamanager_file'
                => 'SELECT _ss.media_file_id AS id FROM mediamanager_files _ss WHERE _ss.media_file_id IS NOT NULL'
                    . ' AND ' . ConnectionInUseSql::predicate('_ss.connection_id') . ' AND %s',
            $source === 'mediamanager_title'
                => 'SELECT _f.id AS id FROM mediamanager_titles _ss CROSS JOIN media_items _i ON _i.media_title_id = _ss.media_title_id'
                    . ' CROSS JOIN media_files _f ON _f.media_item_id = _i.id WHERE %s'
                    . ' AND _ss.id = ' . MediaManagerWinningRow::titleWinningIdSubquery('_ss.media_title_id'),
            default => self::mediaServerFrom($source),
        };
        $condition = $from === null ? null : self::columnCondition($source, $rule, $alloc);

        return $from === null || $condition === null ? null : [$source => ['from' => $from, 'condition' => $condition, 'exact' => true]];
    }

    /**
     * The rows of one media server's titles, seasons, or episodes, read by their index on the
     * service and the date added, with the files each belongs to, as the table reads them: a
     * title's winning row, and every linked season or episode, of a connection in use. Null for a
     * source of no media server.
     */
    private static function mediaServerFrom(string $source): ?string
    {
        $parsed = MediaServerColumnGroups::parse($source);
        if ($parsed === null) {
            return null;
        }
        $service = $parsed['service'];
        // Each arm names the rule that leaves out a connection that is off beside its own read, which
        // SourceRowReadsSkipConnectionsOffTest counts statement by statement.
        $ofService = ' WHERE _ss.service = ' . $service->sqlLiteral();
        $files = ' CROSS JOIN media_entry_items _ei ON _ei.media_entry_id = _e.id CROSS JOIN media_files _f ON _f.media_item_id = _ei.media_item_id';

        return match ($parsed['grain']) {
            // The winning row as {@see FilterSetSourceBuilder::mediaServerTitleFilterSetSource()} reads it for a narrow list.
            'title' => 'SELECT _f.id AS id FROM mediaserver_titles _ss CROSS JOIN media_items _i ON _i.media_title_id = _ss.media_title_id'
                . ' CROSS JOIN media_files _f ON _f.media_item_id = _i.id' . $ofService . MediaServerWinningRow::inUsePredicate('_ss') . ' AND %s'
                . ' AND _ss.id = (SELECT _win.id FROM mediaserver_titles _win JOIN media_titles mtk ON mtk.id = _win.media_title_id'
                . ' WHERE _win.media_title_id = _ss.media_title_id'
                . MediaServerWinningRow::servicePredicate('_win', $service)
                . MediaServerWinningRow::usedPredicate('_win')
                . MediaServerWinningRow::inUsePredicate('_win')
                . ' ORDER BY ' . MediaServerWinningRow::titleOrderBy('_win', 'mtk.kind') . ' LIMIT 1)',
            'volume' => 'SELECT _f.id AS id FROM mediaserver_volumes _ss CROSS JOIN media_volumes _v ON _v.id = _ss.media_volume_id'
                . ' CROSS JOIN media_entries _e ON _e.media_volume_id = _v.id' . $files . $ofService . MediaServerWinningRow::inUsePredicate('_ss') . ' AND %s',
            'entry' => 'SELECT _f.id AS id FROM mediaserver_entries _ss CROSS JOIN media_entries _e ON _e.id = _ss.media_entry_id'
                . $files . $ofService . MediaServerWinningRow::inUsePredicate('_ss') . ' AND %s',
            default => null,
        };
    }

    /**
     * Date Added reads the date a media server added the file, or else the file's modified time,
     * so the files it marks are among those of either that fall after its time, each read from its
     * own index, and the table's own condition tests them. Only a time from now after which a file
     * was added has these sets. The time is read before the table's condition is built, so the
     * condition's time is never earlier and the sets hold every file it marks.
     *
     * @param array<string, mixed> $rule
     * @return array<string, array{from: string, condition: SqlFragment, exact: bool}>|null
     */
    private static function dateAddedSets(array $rule, SqlPlaceholderAllocator $alloc, int $now): ?array
    {
        if (!in_array(Cast::toString($rule['operator'] ?? ''), self::FROM_NOW, true)) {
            return null;
        }
        $times = [];
        foreach ((array) ($rule['values'] ?? []) as $value) {
            $time = FilterValueParser::timeFromNow(Cast::toString($value), $now);
            if ($time === null) {
                return null;
            }
            $times[] = $time;
        }
        if ($times === []) {
            return null;
        }
        $since = $alloc->next();
        $bindings = [$since => [min($times), SQLITE3_INTEGER]];

        return [
            'calc_file.added_at.server' => [
                'from' => 'SELECT _ss.media_file_id AS id FROM media_file_server_added_dates _ss WHERE %s',
                'condition' => new SqlFragment('_ss.added_at >= ' . $since, $bindings),
                'exact' => false,
            ],
            'calc_file.added_at.modified' => [
                'from' => 'SELECT _ss.id AS id FROM media_files _ss WHERE _ss.deleted_at IS NULL AND %s',
                'condition' => new SqlFragment('_ss.file_mtime >= ' . $since, $bindings),
                'exact' => false,
            ],
        ];
    }

    /**
     * The rule's own condition on its source's row, aliased `_ss`, as the table's statement
     * compares that row's column.
     *
     * @param array<string, mixed> $rule
     */
    private static function columnCondition(string $source, array $rule, SqlPlaceholderAllocator $alloc): ?SqlFragment
    {
        $field = Cast::toString($rule['field'] ?? '');
        $values = array_values(array_filter(
            array_map(Cast::toString(...), (array) ($rule['values'] ?? [])),
            static fn(string $value): bool => $value !== '',
        ));

        return FilterValueConditions::buildColumnCondition(
            FilterColumns::qualifiedColumn('_ss', $source, $field),
            Cast::toString($rule['operator'] ?? ''),
            $values,
            FilterValueConditions::resolveFilterFieldMeta($source, $field),
            $alloc,
        );
    }
}
