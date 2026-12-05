<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Query;

use App\MediaServer\Support\MediaServerWinningRow;
use App\Web\Models\MediaQueryState;
use App\Web\Query\MediaTableQueryBuilder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Which tables a /media query joins, and the exact ON clause each join carries.
 *
 * ## Why the whole clause, not just the alias
 *
 * The join plan is where this builder spends money. Every satellite here is joined
 * through a winning-row scalar subquery. "the one Plex row for this title, out of
 * however many connections and libraries hold it". And that subquery is assembled by
 * string concatenation from a correlation, a service predicate and an ORDER BY. A build
 * that emits the same aliases with those pieces in a different order joins the wrong row,
 * silently and per file: the ON clause still parses, the LEFT JOIN still produces a row,
 * and the page shows one connection's rating where another's was meant.
 *
 * Asserting the alias set alone cannot see that, so each case below pins the clause text.
 *
 * ## Why the set is asserted whole
 *
 * Both directions of the join plan cost real time, and only an exact list catches both:
 *
 *  - A missing join is an error the SELECT raises ("no such column"), which the
 *    execution tests already catch.
 *  - A surplus join is silent and expensive. `mediamanager_titles` rides on a correlated
 *    scalar subquery, so joining it for a query that shows no Servarr column pays one seek
 *    per candidate row for a satellite nothing reads. Measured at 879 ms to 725 ms on a
 *    large copy for a single count when that gate was added. Nothing about the result
 *    changes, which is exactly why it survived being wrong.
 *
 * The dependency flags this asserts through are resolved in
 * {@see \App\Web\Query\MediaTableJoins::resolveDependencies()}; the clauses come from
 * `buildJoinSql()` and `mediaServerJoinsForGrain()`.
 */
final class MediaTableJoinPlanTest extends TestCase
{
    private const string MI = 'LEFT JOIN media_items mi ON mi.id = mf.media_item_id';
    private const string MEI = 'LEFT JOIN media_entry_items mei_primary ON mei_primary.media_item_id = mi.id AND mei_primary.position = 1';
    private const string MT = 'LEFT JOIN media_titles mt ON mt.id = mi.media_title_id';
    private const string MTD = 'LEFT JOIN media_title_details mtd ON mtd.media_title_id = mt.id';
    private const string ME = 'LEFT JOIN media_entries me ON me.id = mei_primary.media_entry_id';
    private const string MVO = 'LEFT JOIN media_volumes mvo ON mvo.id = me.media_volume_id';

    private MediaTableQueryBuilder $builder;

    protected function setUp(): void
    {
        $this->builder = new MediaTableQueryBuilder();
    }

    /** @param array<int, array<string, mixed>> $filterRules */
    private function makeState(string $view = 'flat', array $filterRules = [], string $type = 'all'): MediaQueryState
    {
        $state = new MediaQueryState();
        $state->q = '';
        $state->type = $type;
        $state->sort = 'filename';
        $state->dir = 'asc';
        $state->page = 1;
        $state->perPage = null;
        $state->view = $view;
        $state->path = '';
        $state->activeLibraryIds = [];
        $state->filterPresetId = null;
        $state->columnPresetId = null;
        $state->mode = 'paged';
        $state->filterRules = $filterRules;
        $state->directChildrenOnly = false;

        return $state;
    }

    /**
     * The join clauses of a statement, in order, with runs of whitespace collapsed.
     *
     * The block is cut at the outer `WHERE mf.…` rather than at the first `WHERE`, because
     * the winning-row subqueries carry `WHERE` clauses of their own. Correlating on `p.`
     * or `s.`, never on `mf.`. And cutting at the first one silently truncates exactly the
     * text this file exists to pin.
     *
     * @return list<string>
     */
    private function joinClauses(string $sql): array
    {
        $from = strpos($sql, 'FROM media_files mf');
        self::assertIsInt($from, 'Every shape selects from media_files.');

        // Every shape constrains media_files itself, in one of two ways: the live-rows
        // predicate, or the single-row endpoint's primary-key equality. Exactly one of
        // them appears, so there is nothing to disambiguate.
        $where = strpos($sql, ' WHERE mf.deleted_at IS NULL', $from);
        if ($where === false) {
            $where = strpos($sql, ' WHERE mf.id = ', $from);
        }
        self::assertIsInt($where, 'The outer predicate on media_files is where the joins end.');

        $block = substr($sql, $from, $where - $from);
        $block = (string) preg_replace('/\s+/', ' ', $block);

        $first = strpos($block, 'LEFT JOIN ');
        if ($first === false) {
            return [];
        }

        $parts = preg_split('/(?=LEFT JOIN )/', substr($block, $first), -1, PREG_SPLIT_NO_EMPTY);

        return array_values(array_map('trim', $parts === false ? [] : $parts));
    }

    /**
     * One visible column from a group, and the joins that column. And only that column.
     * requires.
     *
     * @param list<string> $columns
     * @param list<string> $expected
     */
    #[DataProvider('projectionJoinProvider')]
    public function testAProjectedColumnJoinsExactlyWhatItReads(array $columns, array $expected): void
    {
        $sql = $this->builder->buildDataQuery($this->makeState(), $columns)->sql;

        self::assertSame($expected, $this->joinClauses($sql));
    }

    /** @return array<string, array{0: list<string>, 1: list<string>}> */
    public static function projectionJoinProvider(): array
    {
        return [
            // A file column reads media_files alone. This is the case every extra join is
            // measured against. The table's default page is mostly file columns.
            'a file column joins nothing' => [
                ['file.file_path'],
                [],
            ],
            'a title column stops at media_titles' => [
                ['title.title'],
                [self::MI, self::MEI, self::MT],
            ],
            'a resolved title column joins media_title_details beside it' => [
                ['title.studio'],
                [self::MI, self::MEI, self::MT, self::MTD],
            ],
            'the genre count joins media_title_details' => [
                ['calc_title.genre_count'],
                [self::MI, self::MEI, self::MT, self::MTD],
            ],
            // The Servarr satellite is gated on its OWN flag, not on needs_titles: it
            // used to ride along with media_titles, so every query showing any title
            // column paid a mediamanager_titles seek per row for a satellite it never read.
            'a title column does NOT drag in the Servarr satellite' => [
                ['title.title'],
                [self::MI, self::MEI, self::MT],
            ],
            'a Servarr title column joins the satellite by lowest connection' => [
                ['mediamanager_title.remote_id'],
                [
                    self::MI,
                    self::MEI,
                    self::MT,
                    'LEFT JOIN mediamanager_titles mmt ON mmt.id = (SELECT s.id FROM mediamanager_titles s WHERE s.media_title_id = mt.id AND +s.connection_id IN (SELECT id FROM connections WHERE enabled = 1 AND deleted_at IS NULL) ORDER BY s.connection_id LIMIT 1)',
                ],
            ],
            'an entry column joins the entry and its volume' => [
                ['entry.number'],
                [self::MI, self::MEI, self::ME, self::MVO],
            ],
            'a volume column joins the same pair' => [
                ['volume.number'],
                [self::MI, self::MEI, self::ME, self::MVO],
            ],
            'a Servarr volume column correlates on the media volume' => [
                ['mediamanager_volume.monitored'],
                [
                    self::MI,
                    self::MEI,
                    self::ME,
                    self::MVO,
                    'LEFT JOIN mediamanager_volumes mmv ON mmv.id = (SELECT s.id FROM mediamanager_volumes s WHERE s.media_volume_id = me.media_volume_id AND +s.connection_id IN (SELECT id FROM connections WHERE enabled = 1 AND deleted_at IS NULL) ORDER BY s.connection_id LIMIT 1)',
                ],
            ],
            'a Servarr entry column correlates on the primary entry item' => [
                ['mediamanager_entry.remote_id'],
                [
                    self::MI,
                    self::MEI,
                    self::ME,
                    self::MVO,
                    'LEFT JOIN mediamanager_entries mme ON mme.id = (SELECT s.id FROM mediamanager_entries s WHERE s.media_entry_id = mei_primary.media_entry_id AND +s.connection_id IN (SELECT id FROM connections WHERE enabled = 1 AND deleted_at IS NULL) ORDER BY s.connection_id LIMIT 1)',
                ],
            ],
            'a general column joins mediainfo_general_tracks and nothing above it' => [
                ['general.video_count'],
                ['LEFT JOIN mediainfo_general_tracks mg ON mg.media_file_id = mf.id'],
            ],
            'a music column joins the music satellite alone' => [
                ['music.album'],
                ['LEFT JOIN mediainfo_music_tags mm ON mm.media_file_id = mf.id'],
            ],
            'a Servarr file column joins the per-file satellite alone' => [
                ['mediamanager_file.remote_file_id'],
                ['LEFT JOIN mediamanager_files mmf ON mmf.media_file_id = mf.id AND +mmf.connection_id IN (SELECT id FROM connections WHERE enabled = 1 AND deleted_at IS NULL)'],
            ],
            // People correlate on mt.id and mi.id, so they need the title chain even
            // though no `title.*` column is on screen.
            'a people column needs the title chain it correlates on' => [
                ['people.actor'],
                [self::MI, self::MEI, self::MT],
            ],
        ];
    }

    /**
     * The media-server satellites, one grain at a time, with the winning-row subquery
     * each grain builds.
     *
     * The four grains differ only in their correlation and their tiebreak, and the title
     * grain is the one that is genuinely different: it joins `media_titles` a second time
     * (as `mtk`) so the tiebreak can prefer a library whose *type* matches the title's
     * kind. That CASE is the most expensive thing in the file, which is why the grain
     * suppression around it is worth pinning.
     *
     * @param list<string> $columns
     * @param list<string> $expected
     */
    #[DataProvider('mediaServerJoinProvider')]
    public function testEachMediaServerGrainBuildsItsOwnWinningRowSubquery(array $columns, array $expected): void
    {
        $sql = $this->builder->buildDataQuery($this->makeState(), $columns)->sql;

        self::assertSame($expected, $this->joinClauses($sql));
    }

    /** @return array<string, array{0: list<string>, 1: list<string>}> */
    public static function mediaServerJoinProvider(): array
    {
        return [
            'file grain correlates on the file' => [
                ['plex_file.remote_id'],
                [
                    'LEFT JOIN mediaserver_files pf ON pf.id = '
                        . MediaServerWinningRow::subRowWinningIdSubquery('mediaserver_files', "p.media_file_id = mf.id AND +p.service = 'plex'"),
                ],
            ],
            'entry grain correlates on the primary entry item' => [
                ['plex_entry.guid'],
                [
                    self::MI,
                    self::MEI,
                    'LEFT JOIN mediaserver_entries pe ON pe.id = '
                        . MediaServerWinningRow::subRowWinningIdSubquery('mediaserver_entries', "p.media_entry_id = mei_primary.media_entry_id AND +p.service = 'plex'"),
                ],
            ],
            'volume grain correlates on the media volume' => [
                ['plex_volume.guid'],
                [
                    self::MI,
                    self::MEI,
                    self::ME,
                    self::MVO,
                    'LEFT JOIN mediaserver_volumes pvo ON pvo.id = '
                        . MediaServerWinningRow::subRowWinningIdSubquery('mediaserver_volumes', "p.media_volume_id = me.media_volume_id AND +p.service = 'plex'"),
                ],
            ],
            'title grain adds the kind/library-type tiebreak' => [
                ['plex_title.year'],
                [
                    self::MI,
                    self::MEI,
                    self::MT,
                    "LEFT JOIN mediaserver_titles pt ON pt.id = (SELECT p.id FROM mediaserver_titles p JOIN media_titles mtk ON mtk.id = p.media_title_id WHERE p.media_title_id = mt.id AND +p.service = 'plex' AND p.matched_another_work = 0 AND +p.connection_id IN (SELECT id FROM connections WHERE enabled = 1 AND deleted_at IS NULL) ORDER BY p.connection_id, (CASE WHEN p.library_type = mtk.kind THEN 0 ELSE 1 END), CAST(p.remote_library_id AS INTEGER), p.remote_library_id, p.id LIMIT 1)",
                ],
            ],
            // The service is part of the subquery, not the alias: two services on the same
            // grain are two joins against the same table, told apart only by that predicate.
            'a second service joins the same table under its own alias and predicate' => [
                ['jellyfin_entry.guid'],
                [
                    self::MI,
                    self::MEI,
                    'LEFT JOIN mediaserver_entries je ON je.id = '
                        . MediaServerWinningRow::subRowWinningIdSubquery('mediaserver_entries', "p.media_entry_id = mei_primary.media_entry_id AND +p.service = 'jellyfin'"),
                ],
            ],
        ];
    }

    /**
     * The count query resolves its joins from the filters only. A projected column
     * buys no join there, because a count selects nothing.
     *
     * This is the `$forCount` half of every `needs_*` flag, and it is the half that pays:
     * the count runs over the whole filtered scope, so a join added for a column that is
     * never selected multiplies across every row in the library rather than a page's worth.
     */
    public function testTheCountQueryJoinsForItsFiltersAndNotForItsColumns(): void
    {
        $projectionOnly = $this->builder->buildCountQuery(
            $this->makeState(),
            ['title.title', 'general.video_count', 'mediamanager_file.remote_file_id'],
        )->sql;

        self::assertSame([], $this->joinClauses($projectionOnly), 'A count selects nothing, so it joins nothing for a column.');

        $filtered = $this->builder->buildCountQuery(
            $this->makeState(filterRules: [
                ['source' => 'general', 'field' => 'duration', 'operator' => 'gt', 'values' => ['10']],
            ]),
            [],
        )->sql;

        self::assertSame(
            ['LEFT JOIN mediainfo_general_tracks mg ON mg.media_file_id = mf.id'],
            $this->joinClauses($filtered),
            'A filter on a joined table is the one thing a count does have to join for.',
        );
    }

    /**
     * A type filter needs the identity chain in *both* halves, because the predicate it
     * compiles to (`mei_primary.media_entry_id IS NOT NULL`) reads an alias the join
     * provides.
     *
     * `needs_media_items` is one of the few flags that is not gated on `$forCount`, and
     * this is why: the count's own WHERE clause references it.
     */
    public function testATypeFilterJoinsTheIdentityChainInTheCountToo(): void
    {
        $sql = $this->builder->buildCountQuery($this->makeState(type: 'episode'), [])->sql;

        self::assertSame([self::MI, self::MEI, self::ME, self::MVO], $this->joinClauses($sql));
        self::assertStringContainsString('mei_primary.media_entry_id IS NOT NULL', $sql);
    }

    /** The library view is the only shape that joins `libraries`. */
    public function testOnlyTheLibraryViewJoinsTheLibrariesTable(): void
    {
        $libraryView = $this->builder->buildDataQuery($this->makeState(view: 'library'), ['file.file_path'])->sql;
        $flatView = $this->builder->buildDataQuery($this->makeState(view: 'flat'), ['file.file_path'])->sql;

        self::assertSame(
            ['LEFT JOIN libraries l ON l.id = mf.library_id AND l.deleted_at IS NULL'],
            $this->joinClauses($libraryView),
        );
        self::assertSame([], $this->joinClauses($flatView));
    }

    /**
     * The single-row endpoint joins for its columns like the data query, but never joins a
     * rollup of the whole library.
     *
     * One row fetched by primary key is the most bounded page there is, so a calculated column
     * groups that row's title alone. The global rollup would run a whole-library GROUP BY to
     * re-render one `<tr>` on every Mercure `file.updated` event.
     */
    public function testTheSingleRowQueryNeverJoinsAWholeLibraryRollup(): void
    {
        $singleRow = $this->builder->buildSingleRowQuery(42, ['title.title', 'calc_title.file_count'])->sql;
        [, $statement] = explode(") SELECT\n", $singleRow, 2);

        self::assertSame(
            [self::MI, self::MEI, self::MT, 'LEFT JOIN calc_page_title_files ctf ON ctf.title_id = mi.media_title_id'],
            $this->joinClauses($statement),
            "The identity chain, and the row's own rollup.",
        );
        self::assertStringContainsString(
            'AND mi_c.media_title_id IN (SELECT mi.media_title_id FROM media_files mf',
            $singleRow,
            "The rollup reads this row's title, not the library.",
        );

        // The contrast that gives the assertion above its meaning: the same column on an
        // unpaged flat query, where the rollup genuinely is a whole-library GROUP BY
        // joined once and probed per row.
        $unpaged = $this->builder->buildDataQuery($this->makeState(), ['calc_title.file_count'])->sql;

        self::assertStringContainsString('GROUP BY mi_c.media_title_id) ctf ON ctf.title_id = mi.media_title_id', $unpaged);
        self::assertStringNotContainsString('calc_page', $unpaged);
        self::assertStringNotContainsString('GROUP BY mi_c.media_title_id) ctf ON', $singleRow);
    }
}
