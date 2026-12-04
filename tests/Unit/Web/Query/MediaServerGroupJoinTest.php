<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Query;

use App\MediaServer\MediaServerService;
use App\MediaServer\Support\MediaServerColumnGroups;
use App\Web\Models\MediaQueryState;
use App\Web\Query\MediaTableQueryBuilder;
use PHPUnit\Framework\TestCase;

/**
 * The generated media-server joins.
 *
 * The invariant worth a test here is not the exact SQL text but the pairing: for every
 * one of the sixteen groups, projecting one of its columns must join the alias that
 * projection names. Both sides are generated (the
 * catalog's SELECT expression and the query builder's join block); a mismatch produces
 * `no such column: jt.year` at runtime and nothing catches it earlier.
 */
final class MediaServerGroupJoinTest extends TestCase
{
    /** @param list<string> $columnKeys */
    private function dataSql(array $columnKeys, ?MediaQueryState $state = null): string
    {
        $state ??= $this->makeState();

        return (new MediaTableQueryBuilder())->buildDataQuery($state, $columnKeys)->sql;
    }

    private function makeState(): MediaQueryState
    {
        $state = new MediaQueryState();
        $state->q = '';
        $state->type = 'all';
        $state->sort = 'created_at';
        $state->dir = 'desc';
        $state->page = 1;
        $state->perPage = 1000;
        $state->view = 'flat';
        $state->path = '';
        $state->activeLibraryIds = [];
        $state->filterPresetId = null;
        $state->columnPresetId = null;
        $state->mode = 'paged';
        $state->filterRules = [];

        return $state;
    }

    /**
     * Every group, every grain: projecting a column joins its alias.
     *
     * `title` is the one column present on all four grains, so it exercises each group
     * without a per-grain column list that could drift from the catalog.
     */
    public function testEveryGroupJoinsTheAliasItsProjectionNames(): void
    {
        foreach (MediaServerColumnGroups::allGroups() as $group) {
            $alias = MediaServerColumnGroups::alias($group['service'], $group['grain']);
            $table = MediaServerColumnGroups::tableFor($group['grain']);
            $column = $group['grain'] === 'file' ? 'remote_id' : 'title';

            $sql = $this->dataSql([$group['key'] . '.' . $column]);

            self::assertStringContainsString(
                'LEFT JOIN ' . $table . ' ' . $alias . ' ON',
                $sql,
                "{$group['key']} must join {$alias}",
            );
            self::assertStringContainsString(
                $alias . '."' . $column . '" AS col_' . $group['key'] . '_' . $column,
                $sql,
                "{$group['key']} must project through {$alias}",
            );
        }
    }

    /**
     * The `library_title` pseudo-column lists every library of its own service, read from
     * `mediaserver_libraries` in the projection rather than through a joined row.
     */
    public function testLibraryTitleListsTheLibrariesOfItsService(): void
    {
        foreach (MediaServerColumnGroups::allGroups() as $group) {
            if ($group['grain'] !== 'title' && $group['grain'] !== 'file') {
                continue;
            }
            $sql = $this->dataSql([$group['key'] . '.library_title']);

            self::assertStringContainsString(
                "(SELECT group_concat(library_title, ', ') FROM (",
                $sql,
                "{$group['key']} must list its libraries",
            );
            self::assertStringContainsString("p.service = '{$group['service']->value}'", $sql);
            self::assertStringContainsString(' AS col_' . $group['key'] . '_library_title', $sql);
            self::assertStringNotContainsString('LEFT JOIN mediaserver_', $sql, 'the column needs no winning row');
        }
    }

    /** Every group scopes its winning row to its own service. */
    public function testEveryGroupScopesToItsService(): void
    {
        foreach (MediaServerService::cases() as $service) {
            $sql = $this->dataSql([MediaServerColumnGroups::groupKey($service, 'title') . '.year']);
            self::assertStringContainsString(
                "service = '" . $service->value . "'",
                $sql,
                "the {$service->value} title subgroup must be service-scoped",
            );
        }
    }

    /**
     * The removed unified `mediaserver_*` keys must be *rejected*, not quietly joined
     * unscoped. A preset saved while they existed still references them, and an
     * unscoped `mediaserver_titles` join would resurrect exactly the cross-service
     * whole-row winner their removal was meant to eliminate.
     */
    public function testARetiredUnifiedKeyProducesNoMediaServerJoin(): void
    {
        foreach (MediaServerColumnGroups::grains() as $grain) {
            $sql = $this->dataSql(['mediaserver_' . $grain . '.year']);

            self::assertStringNotContainsString('mediaserver_' . $grain, $sql, "mediaserver_{$grain} must not resolve");
            self::assertStringNotContainsString('LEFT JOIN mediaserver_', $sql);
        }

        // Floor: the same harness DOES emit a join for a live key, so the assertions
        // above are looking at real output rather than an empty query.
        self::assertStringContainsString('LEFT JOIN mediaserver_titles', $this->dataSql(['plex_title.year']));
    }

    /**
     * A `linked` presence filter compiles to an EXISTS that correlates on mt.id and
     * reads the satellite directly. It must NOT drag in the winning-row LEFT JOIN it
     * never references. This held for plex_title via a literal source check; the check
     * is grain-parsed now, so every service's group gets the same suppression.
     */
    public function testALinkedFilterDoesNotDragInTheWinningRowJoin(): void
    {
        foreach (MediaServerColumnGroups::allGroups() as $group) {
            if ($group['grain'] !== 'title') {
                continue;
            }
            $state = $this->makeState();
            $state->filterRules = [[
                'source' => $group['key'], 'field' => 'linked', 'operator' => 'eq', 'values' => ['linked'],
            ]];

            $sql = $this->dataSql([], $state);

            self::assertStringContainsString('EXISTS', $sql, "{$group['key']}.linked must compile to an EXISTS");
            self::assertStringNotContainsString(
                'LEFT JOIN mediaserver_titles',
                $sql,
                "{$group['key']}.linked must not add the winning-row join it never reads",
            );
        }
    }

    /** Every title filter ranks rows inside its title-id set, not once per outer file. */
    public function testATitleFieldFilterDoesNotDragInTheWinningRowJoin(): void
    {
        foreach (MediaServerService::cases() as $service) {
            $state = $this->makeState();
            $state->filterRules = [[
                'source' => $service->value . '_title',
                'field' => 'guid',
                'operator' => 'is_not_null',
                'values' => [],
            ]];

            $sql = $this->dataSql([], $state);

            self::assertStringContainsString('ROW_NUMBER() OVER', $sql, $service->value);
            self::assertStringNotContainsString('LEFT JOIN media_items mi', $sql, $service->value);
            self::assertStringNotContainsString('LEFT JOIN media_titles mt', $sql, $service->value);
            self::assertStringNotContainsString('LEFT JOIN mediaserver_titles', $sql, $service->value);
        }
    }

    /**
     * Every media-server join is scoped to one service. The removed unified groups were
     * the only thing that ever ranked services inside a query, so a `CASE p.service`
     * appearing here again means a cross-service winning row has crept back in.
     */
    public function testNoJoinRanksAcrossServices(): void
    {
        $sql = $this->dataSql(['plex_title.year', 'jellyfin_title.year', 'emby_file.remote_id']);

        self::assertStringNotContainsString('CASE p.service', $sql);
        self::assertStringContainsString("p.service = 'plex'", $sql);
        self::assertStringContainsString("p.service = 'jellyfin'", $sql);
        self::assertStringContainsString("p.service = 'emby'", $sql);
    }

    /**
     * A media-server projection must pull in the canonical rows its correlation needs:
     * the title grain correlates on `mt.id`, the volume grain on `me`, the entry grain
     * on `mei_primary`.
     */
    public function testGrainsPullInTheirCanonicalCorrelationRows(): void
    {
        $title = $this->dataSql(['jellyfin_title.year']);
        self::assertStringContainsString('LEFT JOIN media_titles mt', $title);

        $volume = $this->dataSql(['emby_volume.title']);
        self::assertStringContainsString('LEFT JOIN media_entries me ', $volume);
        self::assertStringContainsString('me.media_volume_id', $volume);

        $entry = $this->dataSql(['jellyfin_entry.title']);
        self::assertStringContainsString('mei_primary.media_entry_id', $entry);
    }

    /**
     * Requesting one service's column must not join another's. The join set is what
     * makes the per-service subgroups cheap enough to offer side by side.
     */
    public function testProjectingOneServiceDoesNotJoinTheOthers(): void
    {
        $sql = $this->dataSql(['plex_title.year']);

        self::assertStringContainsString('LEFT JOIN mediaserver_titles pt ON', $sql);
        self::assertStringNotContainsString(' jt ON', $sql);
        self::assertStringNotContainsString(' ebt ON', $sql);
        self::assertStringNotContainsString(' mst ON', $sql);
    }

    /** Two services side by side is the point of the per-service groups. Both joins must appear. */
    public function testTwoServicesCanBeProjectedSideBySide(): void
    {
        $sql = $this->dataSql(['plex_title.year', 'jellyfin_title.year']);

        self::assertStringContainsString('LEFT JOIN mediaserver_titles pt ON', $sql);
        self::assertStringContainsString('LEFT JOIN mediaserver_titles jt ON', $sql);
        self::assertStringContainsString('pt."year" AS col_plex_title_year', $sql);
        self::assertStringContainsString('jt."year" AS col_jellyfin_title_year', $sql);
    }
}
