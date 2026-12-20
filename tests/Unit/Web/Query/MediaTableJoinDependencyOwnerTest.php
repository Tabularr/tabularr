<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Query;

use App\Web\Models\MediaQueryState;
use App\Web\Query\FolderGroupQueryBuilder;
use App\Web\Query\MediaTableQueryBuilder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The `needs_*` join-dependency rule, held once, from every query that resolves it.
 *
 * ## Why this file exists
 *
 * The rule ("this filter source / this projected group needs that table joined") used to
 * have three implementations in `MediaTableQueryBuilder`: the main request path
 * (`resolveDependencies()`), the projection-only tree path (`resolveTreeDependencies()`),
 * and a third copy written inline in `buildSubfolderStructureQuery()`. Three copies of one
 * rule is the shape where a source gains a join in one branch and silently keeps the old
 * answer in the other two. And the emitted SQL then names an alias the FROM clause never
 * created, which is a `prepare()` failure on whichever request first reaches that branch,
 * or (worse) a join quietly missing so a filter matches nothing.
 *
 * There is one implementation now. What holds it is not "the private method returns the
 * right array". That would pin an implementation detail. But the two claims below, which
 * are what a caller can actually observe:
 *
 * 1. Each flag is reachable and load-bearing. For every `needs_*` flag there is a
 *    filter rule that turns its join on, and the join is absent without that rule. A flag
 *    that no input can set is dead, and a flag whose join appears regardless is not a
 *    dependency at all.
 * 2. All three entry points agree. The same filter rule pulls in the same joins in the
 *    count query and in the subfolder-structure query, which is exactly the parity the
 *    deleted copy was free to break. The projected-column side is asserted against the
 *    single-row (tree) builder for the same reason.
 *
 * `MediaTableJoinPlanTest` pins the exact ordered clause list per shape; this file pins
 * which *input* is allowed to produce each clause, from each entry point.
 */
final class MediaTableJoinDependencyOwnerTest extends TestCase
{
    private MediaTableQueryBuilder $builder;
    private FolderGroupQueryBuilder $folderBuilder;

    protected function setUp(): void
    {
        $this->builder = new MediaTableQueryBuilder();
        $this->folderBuilder = new FolderGroupQueryBuilder();
    }

    /**
     * One row per `needs_*` flag: the filter rule that sets it, and a fragment of the join
     * that flag (and only that flag) emits.
     *
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function filterDrivenFlagProvider(): iterable
    {
        yield 'needs_media_items' => [
            ['source' => 'entry', 'field' => 'number', 'operator' => 'eq', 'values' => ['3']],
            'LEFT JOIN media_items mi ON mi.id = mf.media_item_id',
        ];
        yield 'needs_titles' => [
            ['source' => 'title', 'field' => 'status', 'operator' => 'eq', 'values' => ['ended']],
            'LEFT JOIN media_titles mt ON mt.id = mi.media_title_id',
        ];
        yield 'needs_titles via people' => [
            ['source' => 'people', 'field' => 'person', 'operator' => 'neq', 'values' => ['Tom Cruise']],
            'LEFT JOIN media_titles mt ON mt.id = mi.media_title_id',
        ];
        yield 'needs_mediamanager_title' => [
            ['source' => 'mediamanager_title', 'field' => 'quality_profile', 'operator' => 'eq', 'values' => ['HD']],
            'LEFT JOIN mediamanager_titles mmt ON mmt.id =',
        ];
        yield 'needs_mediamanager_file via languages' => [
            ['source' => 'mediamanager_file', 'field' => 'languages', 'operator' => 'eq', 'values' => ['English']],
            'LEFT JOIN mediamanager_files mmf ON mmf.media_file_id = mf.id',
        ];
        yield 'needs_entries' => [
            ['source' => 'volume', 'field' => 'number', 'operator' => 'eq', 'values' => ['2']],
            'LEFT JOIN media_entries me ON me.id = mei_primary.media_entry_id',
        ];
        yield 'needs_mediamanager_volume' => [
            ['source' => 'mediamanager_volume', 'field' => 'monitored', 'operator' => 'eq', 'values' => ['1']],
            'LEFT JOIN mediamanager_volumes mmv ON mmv.id =',
        ];
        yield 'needs_mediamanager_entry' => [
            ['source' => 'mediamanager_entry', 'field' => 'monitored', 'operator' => 'eq', 'values' => ['1']],
            'LEFT JOIN mediamanager_entries mme ON mme.id =',
        ];
        yield 'needs_general' => [
            ['source' => 'general', 'field' => 'format', 'operator' => 'eq', 'values' => ['Matroska']],
            'LEFT JOIN mediainfo_general_tracks mg ON mg.media_file_id = mf.id',
        ];
        yield 'needs_mediamanager_file' => [
            ['source' => 'mediamanager_file', 'field' => 'quality_name', 'operator' => 'eq', 'values' => ['WEBDL-1080p']],
            'LEFT JOIN mediamanager_files mmf ON mmf.media_file_id = mf.id',
        ];
        yield 'needs_music' => [
            ['source' => 'music', 'field' => 'album', 'operator' => 'eq', 'values' => ['Shades of Purple']],
            'LEFT JOIN mediainfo_music_tags mm ON mm.media_file_id = mf.id',
        ];
        yield 'mediaserver volume grain' => [
            ['source' => 'jellyfin_volume', 'field' => 'title', 'operator' => 'eq', 'values' => ['Season 1']],
            'LEFT JOIN mediaserver_volumes jvo ON jvo.id =',
        ];
        yield 'mediaserver entry grain' => [
            ['source' => 'emby_entry', 'field' => 'title', 'operator' => 'eq', 'values' => ['Pilot']],
            'LEFT JOIN mediaserver_entries ebe ON ebe.id =',
        ];
        // A calculated field's requirements cannot be read off its group name. The
        // expression declares them, and the three rows below declare three different
        // things. `calc_title.file_count` correlates on mi.media_title_id and never reads
        // `mt`, so it needs the item chain rather than the title join its name implies.
        yield 'calculated field pulls the chain its expression declares' => [
            ['source' => 'calc_title', 'field' => 'file_count', 'operator' => 'gt', 'values' => ['3']],
            'LEFT JOIN media_items mi ON mi.id = mf.media_item_id',
        ];
        yield 'comparison of two provider fields pulls the title join' => [
            ['source' => 'thetvdb_title', 'field' => 'title', 'operator' => 'neq', 'values' => [], 'compare_to' => ['source' => 'themoviedb_title', 'field' => 'title']],
            'LEFT JOIN media_titles mt ON mt.id = mi.media_title_id',
        ];
        yield 'calculated genre field pulls the title join' => [
            ['source' => 'calc_title', 'field' => 'genre_count', 'operator' => 'gt', 'values' => ['1']],
            'LEFT JOIN media_titles mt ON mt.id = mi.media_title_id',
        ];
        yield 'calculated volume field pulls the entry chain' => [
            ['source' => 'calc_volume', 'field' => 'file_count', 'operator' => 'gt', 'values' => ['1']],
            'LEFT JOIN media_entries me ON me.id = mei_primary.media_entry_id',
        ];
        yield 'calculated general field pulls mediainfo_general_tracks' => [
            ['source' => 'calc_general', 'field' => 'track_count_total', 'operator' => 'gt', 'values' => ['2']],
            'LEFT JOIN mediainfo_general_tracks mg ON mg.media_file_id = mf.id',
        ];
    }

    /**
     * Claim 1: the rule sets the flag, and nothing else does.
     *
     * The negative half is the load-bearing one. Without it, a `needs_*` that had been
     * wired to "always true" would pass every positive assertion in this file.
     *
     * @param array<string, mixed> $rule
     */
    #[DataProvider('filterDrivenFlagProvider')]
    public function testAFilterRuleIsWhatTurnsItsJoinOn(array $rule, string $joinFragment): void
    {
        $withRule = $this->builder->buildCountQuery($this->stateWith([$rule]))->sql;
        $withoutRule = $this->builder->buildCountQuery($this->stateWith([]))->sql;

        self::assertStringContainsString(
            $joinFragment,
            $withRule,
            'The filter rule must pull in the join its source is stored on.',
        );
        self::assertStringNotContainsString(
            $joinFragment,
            $withoutRule,
            'An unfiltered count query must not join a table nothing references.',
        );
    }

    /** A media-server title rule owns its item and ranked-title joins inside the filter. */
    public function testAMediaServerTitleRuleAddsNoOuterJoin(): void
    {
        $sql = $this->builder->buildCountQuery($this->stateWith([[
            'source' => 'plex_title', 'field' => 'studio', 'operator' => 'eq', 'values' => ['A24'],
        ]]))->sql;

        self::assertStringContainsString('SELECT _set_item.id FROM media_items _set_item', $sql);
        self::assertStringNotContainsString('LEFT JOIN media_items mi', $sql);
        self::assertStringNotContainsString('LEFT JOIN media_titles mt', $sql);
        self::assertStringNotContainsString('LEFT JOIN mediaserver_titles pt', $sql);
    }

    /**
     * Claim 2: the subfolder-structure query resolves the SAME dependency for the SAME
     * rule. This is the parity the third copy was free to break. And did not, only
     * because nothing had exercised it.
     *
     * @param array<string, mixed> $rule
     */
    #[DataProvider('filterDrivenFlagProvider')]
    public function testTheSubfolderQueryResolvesTheSameDependency(array $rule, string $joinFragment): void
    {
        $withRule = $this->folderBuilder->buildSubfolderStructureQuery('/media/tv/', null, [$rule])->sql;
        $withoutRule = $this->folderBuilder->buildSubfolderStructureQuery('/media/tv/', null, [])->sql;

        self::assertStringContainsString($joinFragment, $withRule);
        self::assertStringNotContainsString($joinFragment, $withoutRule);
    }

    /**
     * The two entry points must agree on the WHOLE join set, not just the one clause the
     * provider names. A copy that resolved an extra dependency would still satisfy the
     * two tests above. Both are filter-only shapes (a count query projects nothing), so
     * their join lists are computed from identical inputs and must come out identical.
     *
     * @param array<string, mixed> $rule
     * @param string $joinFragment Unused here. This test compares the whole set.
     */
    #[DataProvider('filterDrivenFlagProvider')]
    public function testTheCountAndSubfolderQueriesJoinExactlyTheSameTables(array $rule, string $joinFragment): void
    {
        self::assertSame(
            $this->joinClausesIn($this->builder->buildCountQuery($this->stateWith([$rule]))->sql),
            $this->joinClausesIn($this->folderBuilder->buildSubfolderStructureQuery('/media/tv/', null, [$rule])->sql),
            'A filter-only count query and the subfolder-structure query resolve the same '
            . 'dependencies, so they must join the same tables in the same order.',
        );
    }

    /**
     * One projected column per group the projection side can pull in. A count query
     * cannot request a group at all, so these are the flags the FILTER provider above
     * cannot reach. Asserted against the single-row (tree) builder, the third entry
     * point into the shared rule.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function projectionDrivenFlagProvider(): iterable
    {
        yield 'title column' => ['title.title', 'LEFT JOIN media_titles mt ON mt.id = mi.media_title_id'];
        yield 'people column' => ['people.actor', 'LEFT JOIN media_titles mt ON mt.id = mi.media_title_id'];
        yield 'entry column' => ['entry.number', 'LEFT JOIN media_entries me ON me.id = mei_primary.media_entry_id'];
        yield 'volume column' => ['volume.number', 'LEFT JOIN media_entries me ON me.id = mei_primary.media_entry_id'];
        yield 'general column' => ['general.format', 'LEFT JOIN mediainfo_general_tracks mg ON mg.media_file_id = mf.id'];
        yield 'music column' => ['music.album', 'LEFT JOIN mediainfo_music_tags mm ON mm.media_file_id = mf.id'];
        yield 'servarr file column' => ['mediamanager_file.quality_name', 'LEFT JOIN mediamanager_files mmf ON mmf.media_file_id = mf.id'];
        yield 'servarr title column' => ['mediamanager_title.quality_profile', 'LEFT JOIN mediamanager_titles mmt ON mmt.id ='];
        yield 'servarr volume column' => ['mediamanager_volume.monitored', 'LEFT JOIN mediamanager_volumes mmv ON mmv.id ='];
        yield 'servarr entry column' => ['mediamanager_entry.monitored', 'LEFT JOIN mediamanager_entries mme ON mme.id ='];
        // The media-server FILE grain is the projection-only one: a file-grain filter
        // compiles to its own EXISTS and never asks for the join.
        yield 'media server file column' => ['plex_file.remote_id', 'LEFT JOIN mediaserver_files pf ON pf.id ='];
        yield 'media server title column' => ['plex_title.studio', 'LEFT JOIN mediaserver_titles pt ON pt.id ='];
        yield 'calculated column' => ['calc_title.genre_count', 'LEFT JOIN media_titles mt ON mt.id = mi.media_title_id'];
        yield 'calculated column of two rollups' => ['calc_people.credit_count', 'LEFT JOIN media_items mi ON mi.id = mf.media_item_id'];
    }

    #[DataProvider('projectionDrivenFlagProvider')]
    public function testAProjectedColumnIsWhatTurnsItsJoinOn(string $columnKey, string $joinFragment): void
    {
        self::assertStringContainsString(
            $joinFragment,
            $this->builder->buildSingleRowQuery(1, [$columnKey])->sql,
        );
        self::assertStringNotContainsString(
            $joinFragment,
            $this->builder->buildSingleRowQuery(1, ['file.filename'])->sql,
            'Projecting only a media_files column must join nothing.',
        );
    }

    /**
     * The media-server FILE grain is projection-only by construction: `mediaserver_files`
     * is 1:N per file, so a filter on it compiles to the files any of whose rows satisfies it,
     * which a count reads as one set of the table, rather than to a joined row. A join here
     * would pick one library's row and silently answer for it.
     */
    public function testAMediaServerFileFilterCompilesToAnExistsRatherThanAJoin(): void
    {
        $sql = $this->builder->buildCountQuery($this->stateWith([
            ['source' => 'plex_file', 'field' => 'remote_id', 'operator' => 'eq', 'values' => ['abc']],
        ]))->sql;

        self::assertStringContainsString('mf.id IN (SELECT _pf.media_file_id AS id FROM mediaserver_files _pf', $sql);
        self::assertStringNotContainsString('LEFT JOIN mediaserver_files pf', $sql);
    }

    /**
     * The two request-level reasons the shared rule takes as inputs rather than deriving:
     * a free-text search matches the title, and a media-type scope is answered from the
     * entry chain. Neither is expressible as a column group, and both are absent from the
     * subfolder query. Which carries neither a search term nor a type scope, and whose
     * WHERE clause therefore never names those aliases.
     */
    public function testASearchTermJoinsTheTitleChainWithNoTitleColumnProjected(): void
    {
        $sql = $this->builder->buildCountQuery($this->stateWith([], 'blade runner'))->sql;

        self::assertStringContainsString('LEFT JOIN media_titles mt ON mt.id = mi.media_title_id', $sql);
    }

    public function testAMediaTypeScopeJoinsTheEntryChain(): void
    {
        $unscoped = $this->builder->buildCountQuery($this->stateWith([]))->sql;
        $scoped = $this->builder->buildCountQuery($this->stateWith([], '', 'movie'))->sql;

        self::assertStringNotContainsString('LEFT JOIN media_entries me ON', $unscoped);
        self::assertStringContainsString('LEFT JOIN media_entries me ON me.id = mei_primary.media_entry_id', $scoped);
    }

    /**
     * The library view is the one flag whose only producer is the view name, and it is
     * projection-side: a count query never joins the libraries table.
     */
    public function testTheLibraryViewIsTheOnlyProducerOfTheLibrariesJoin(): void
    {
        $state = $this->stateWith([]);
        $state->view = 'library';

        self::assertStringContainsString('libraries', $this->builder->buildDataQuery($state, [])->sql);
        self::assertStringNotContainsString('libraries lib', $this->builder->buildCountQuery($state, [])->sql);
    }

    /** @param array<int, array<string, mixed>> $filterRules */
    private function stateWith(array $filterRules, string $q = '', string $type = 'all'): MediaQueryState
    {
        $state = new MediaQueryState();
        $state->q = $q;
        $state->type = $type;
        $state->sort = 'created_at';
        $state->dir = 'desc';
        $state->page = 1;
        $state->perPage = 100;
        $state->view = 'flat';
        $state->path = '';
        $state->activeLibraryIds = [];
        $state->filterPresetId = null;
        $state->columnPresetId = null;
        $state->mode = 'paged';
        $state->filterRules = $filterRules;

        return $state;
    }

    /**
     * The query's top-level join clauses, in order. Only the ones the dependency map
     * produces: subquery joins inside an EXISTS are indented differently and belong to
     * the filter compiler, not to this rule.
     *
     * @return list<string>
     */
    private function joinClausesIn(string $sql): array
    {
        // Everything up to the WHERE both shapes open with. A correlated EXISTS in the
        // filter carries JOINs of its own; those belong to the filter compiler, not to
        // the dependency rule, and stopping at the WHERE is what excludes them.
        $whereAt = strpos($sql, 'WHERE mf.deleted_at IS NULL');
        self::assertNotFalse($whereAt, 'Both shapes open their WHERE with the live-file predicate.');

        preg_match_all('/^\s*((?:LEFT )?JOIN .+?)\s*$/m', substr($sql, 0, $whereAt), $matches);

        return $matches[1];
    }
}
