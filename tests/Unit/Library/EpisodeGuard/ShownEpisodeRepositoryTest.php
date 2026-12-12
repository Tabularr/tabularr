<?php

declare(strict_types=1);

namespace Tests\Unit\Library\EpisodeGuard;

use App\Core\Database\TitleSearch;
use App\Core\Models\Result;
use App\Core\Utils\RowCast;
use App\Library\EpisodeGuard\ShownEpisodeKind;
use App\Library\EpisodeGuard\ShownEpisodeRepository;
use App\Library\EpisodeGuard\ShownEpisodeRow;
use App\Library\EpisodeGuard\ShownEpisodeSeries;
use App\MetadataProvider\MetadataProviderTitles;
use App\MetadataProvider\MetadataProviderTitlesRegistry;
use App\MetadataProvider\Models\ExternalIdScheme;
use Tests\Support\LibraryMutationDatabaseTest;

/**
 * The reads of Metadata Matches' Hidden Files and Episode Matching against the real schema: a
 * page of files is the slice of the whole list a simple sort gives, and each read takes what it
 * sorts and counts by from an index rather than from the rows of `mediaserver_entries`, which lie
 * spread over the whole table and are read from the disk one by one when the database is not in
 * memory.
 *
 * Mirrors: src/Library/EpisodeGuard/ShownEpisodeRepository.php
 */
final class ShownEpisodeRepositoryTest extends LibraryMutationDatabaseTest
{
    private const string NOW = '2026-12-03 12:00:00';

    /** The series by id, with the name a page sorts them by. */
    private const array SERIES = [1 => 'Harbor Lights', 2 => 'amber fields', 3 => 'Amber Fields', 4 => 'Cold Water'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES (1, 'sonarr-1', 'Sonarr', 'sonarr'), (2, 'plex-2', 'Plex', 'plex'), (3, 'jellyfin-3', 'Jellyfin', 'jellyfin'), (4, 'emby-4', 'Emby', 'emby')");
        $this->exec("UPDATE connections SET enabled = 0 WHERE id = 4");
        mt_srand(285);
        $entry = 0;
        $server = 0;
        foreach (self::SERIES as $titleId => $name) {
            $this->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES ({$titleId}, '{$name}', '/tv/{$name} {$titleId}', 'series', '" . self::NOW . "', '" . self::NOW . "')");
            foreach ([1, 2, 0] as $season) {
                $volumeId = $titleId * 10 + $season;
                $this->exec("INSERT INTO media_volumes (id, media_title_id, number, created_at, updated_at) VALUES ({$volumeId}, {$titleId}, {$season}, '" . self::NOW . "', '" . self::NOW . "')");
                foreach ([3, 1, 2] as $number) {
                    $entryId = ++$entry;
                    $this->exec("INSERT INTO media_entries (id, media_volume_id, media_title_id, number, name, created_at, updated_at) VALUES ({$entryId}, {$volumeId}, {$titleId}, {$number}, 'Episode {$number}', '" . self::NOW . "', '" . self::NOW . "')");
                    foreach ([2, 3, 4] as $connectionId) {
                        $kind = [null, 'another', 'unmatched'][mt_rand(0, 2)];
                        $since = $kind === null ? 'NULL' : "'2026-12-0" . mt_rand(1, 2) . " 10:00:00'";
                        $hidden = $kind !== null && mt_rand(0, 4) === 0 ? "'2026-12-02 11:0" . mt_rand(0, 9) . ":00'" : 'NULL';
                        $server++;
                        $this->exec("INSERT INTO mediaserver_entries (id, media_entry_id, connection_id, service, remote_library_id, remote_id, title, shown_episode, shown_episode_since, shown_episode_hidden_at, created_at, updated_at)
                            VALUES ({$server}, {$entryId}, {$connectionId}, 'plex', '7', 'r{$server}', 'Shown {$server}', " . ($kind === null ? 'NULL' : "'{$kind}'") . ", {$since}, {$hidden}, '" . self::NOW . "', '" . self::NOW . "')");
                    }
                }
            }
        }
    }

    /**
     * Every page of every size is the slice of the whole list that a simple sort of every marked
     * row gives, newest mark first, then by series name without case, series, season, episode,
     * and row, for each kind, for hidden files, and for a set of series or every series but it.
     */
    public function testEachPageIsTheSliceOfTheWholeListASimpleSortGives(): void
    {
        $repository = $this->repository();
        $cases = [
            'both kinds' => [ShownEpisodeKind::cases(), false, null],
            'one kind' => [[ShownEpisodeKind::Unmatched], false, null],
            'hidden' => [ShownEpisodeKind::cases(), true, null],
            'some series' => [ShownEpisodeKind::cases(), false, ShownEpisodeSeries::only([2, 4])],
            'all but some series' => [ShownEpisodeKind::cases(), false, ShownEpisodeSeries::except([2, 4])],
        ];
        foreach ($cases as $label => [$kinds, $hidden, $series]) {
            $expected = $this->simpleSort($kinds, $hidden, $series);
            self::assertNotSame([], $expected, $label . ' lists something.');
            $all = $repository->page($kinds, -1, 0, series: $series, hidden: $hidden)->getValue();
            self::assertSame($expected, array_map(static fn(ShownEpisodeRow $row): int => $row->rowId, $all), $label . ', the whole list.');
            foreach ([1, 4, 25] as $size) {
                $paged = [];
                for ($offset = 0; $offset < count($expected) + $size; $offset += $size) {
                    $page = $repository->page($kinds, $size, $offset, series: $series, hidden: $hidden)->getValue();
                    self::assertLessThanOrEqual($size, count($page));
                    array_push($paged, ...array_map(static fn(ShownEpisodeRow $row): int => $row->rowId, $page));
                }
                self::assertSame($expected, $paged, $label . ', pages of ' . $size . '.');
            }
        }
    }

    /**
     * The heading of a series on Media Server Matching counts every file of the series its view
     * holds, of the kinds asked, hidden or not as asked, on a server that is judged now, which is
     * what the whole list holds of the series however it is paged.
     */
    public function testTheFilesOfEachSeriesAreWhatTheWholeListHoldsOfIt(): void
    {
        $repository = $this->repository();
        foreach (['both kinds' => [ShownEpisodeKind::cases(), false], 'one kind' => [[ShownEpisodeKind::Another], false], 'hidden' => [ShownEpisodeKind::cases(), true]] as $label => [$kinds, $hidden]) {
            $expected = [];
            foreach ($repository->page($kinds, -1, 0, hidden: $hidden)->getValue() as $row) {
                $expected[$row->titleId] = ($expected[$row->titleId] ?? 0) + 1;
            }
            unset($expected[4]);
            ksort($expected);
            self::assertNotSame([], $expected, $label . ' lists something.');

            $counted = $repository->filesOfSeries($kinds, [1, 2, 3, 2], $hidden)->getValue();
            ksort($counted);

            self::assertSame($expected, $counted, $label . ': series 4 was not asked for, and a series asked twice is counted once.');
        }
        self::assertSame([], $repository->filesOfSeries([], [1])->getValue());
        self::assertSame([], $repository->filesOfSeries(ShownEpisodeKind::cases(), [])->getValue());
    }

    /**
     * Each kind's count of Media Server Matching is the number of its rows the whole list holds,
     * for every file, the hidden files, a set of series or every series but it, one series, and a
     * search, whichever table the count starts from.
     */
    public function testEachCountIsWhatTheWholeListHolds(): void
    {
        $repository = $this->repository();
        $cases = [
            'every file' => [false, null, null, null],
            'hidden' => [true, null, null, null],
            'some series' => [false, ShownEpisodeSeries::only([2, 4]), null, null],
            'all but some series' => [false, ShownEpisodeSeries::except([2, 4]), null, null],
            'one series' => [false, null, 3, null],
            'one series, hidden' => [true, null, 1, null],
            'a search' => [false, null, null, 'amber'],
        ];
        foreach ($cases as $label => [$hidden, $series, $titleId, $search]) {
            $expected = [];
            foreach (ShownEpisodeKind::cases() as $kind) {
                $among = $titleId !== null ? ShownEpisodeSeries::only([$titleId]) : ($search !== null ? ShownEpisodeSeries::only([2, 3]) : $series);
                $files = count($this->simpleSort([$kind], $hidden, $among));
                if ($files > 0) {
                    $expected[$kind->value] = $files;
                }
            }
            self::assertNotSame([], $expected, $label . ' counts something.');
            $counted = $repository->counts($titleId, $search === null ? null : TitleSearch::of($search), $series, $hidden)->getValue();
            ksort($counted);
            ksort($expected);

            self::assertSame($expected, $counted, $label);
        }
    }

    /** A row of a page carries what the whole list says of it. */
    public function testARowOfAPageCarriesWhatTheWholeListSaysOfIt(): void
    {
        $repository = $this->repository();
        $all = $repository->page(ShownEpisodeKind::cases(), -1, 0)->getValue();
        $third = $repository->page(ShownEpisodeKind::cases(), 1, 2)->getValue();

        self::assertEquals([$all[2]], $third);
    }

    /**
     * Hidden Files picks the rows of its page from the index of marked rows alone and reads a
     * row of the table only for each of the 25 rows it shows, so a page reads a few pages of the
     * database rather than one for each marked file of a large library.
     */
    public function testAPageIsPickedFromTheIndexOfMarkedRowsAlone(): void
    {
        $plans = $this->plansOf(fn() => $this->repository()->page(ShownEpisodeKind::cases(), 25, 0));

        self::assertStringContainsString('USING COVERING INDEX idx_mediaserver_entries_shown_episode', $plans);
        self::assertStringNotContainsString('USING INDEX idx_mediaserver_entries_shown_episode', $plans);
    }

    /**
     * Episode Matching finds each series' episodes on each media server through the index of the
     * episode link, and reads each row only for the provider IDs the count compares with the proved
     * matches. On the shared database copy the 25 series with the most files took 104 ms before the
     * count read the rows and 103.5 ms after, because the matches it reads for each file cost the same.
     */
    public function testWhatTheServersShowOfASeriesIsFoundThroughTheIndexOfTheEpisodeLink(): void
    {
        $plans = $this->plansOf(fn() => $this->repository()->seriesOnServers([1, 2, 3]));

        self::assertStringContainsString('SEARCH s USING INDEX idx_mediaserver_entries_media_entry (media_entry_id=?)', $plans);
        self::assertStringNotContainsString('SCAN s', $plans);
    }

    /**
     * The plan of each statement a read runs, one line per step.
     *
     * @param callable(): mixed $read
     */
    private function plansOf(callable $read): string
    {
        [$result, $texts] = $this->db->recordingStatements($read);
        self::assertInstanceOf(Result::class, $result);
        self::assertTrue($result->isSuccess());
        $plans = [];
        foreach ($texts as $text) {
            if (!str_contains($text, 'mediaserver_entries')) {
                continue;
            }
            foreach ($this->rows('EXPLAIN QUERY PLAN ' . $text) as $step) {
                $plans[] = RowCast::string($step['detail'] ?? null);
            }
        }
        self::assertNotSame([], $plans, 'The read runs a statement on mediaserver_entries.');

        return implode("\n", $plans);
    }

    /**
     * The ids of the rows the list holds, sorted by PHP from every row of the table.
     *
     * @param list<ShownEpisodeKind> $kinds
     * @return list<int>
     */
    private function simpleSort(array $kinds, bool $hidden, ?ShownEpisodeSeries $series): array
    {
        $values = array_map(static fn(ShownEpisodeKind $kind): string => $kind->value, $kinds);
        $rows = array_values(array_filter(
            $this->rows('SELECT s.id, s.shown_episode, s.shown_episode_since, s.shown_episode_hidden_at, s.connection_id, mt.id AS title_id, mt.title, mv.number AS season, me.number
                FROM mediaserver_entries s JOIN media_entries me ON me.id = s.media_entry_id JOIN media_volumes mv ON mv.id = me.media_volume_id JOIN media_titles mt ON mt.id = me.media_title_id'),
            static fn(array $row): bool => in_array($row['shown_episode'], $values, true)
                && ($row['shown_episode_hidden_at'] !== null) === $hidden
                && in_array(RowCast::int($row['connection_id'] ?? null), [2, 3], true)
                && ($series === null || in_array(RowCast::int($row['title_id'] ?? null), $series->titleIds, true) !== $series->except),
        ));
        usort($rows, static fn(array $a, array $b): int => ($hidden ? strcmp(RowCast::string($b['shown_episode_hidden_at'] ?? null), RowCast::string($a['shown_episode_hidden_at'] ?? null)) : 0)
            ?: strcmp(RowCast::string($b['shown_episode_since'] ?? null), RowCast::string($a['shown_episode_since'] ?? null))
            ?: strcmp(strtolower(RowCast::string($a['title'] ?? null)), strtolower(RowCast::string($b['title'] ?? null)))
            ?: RowCast::int($a['title_id'] ?? null) <=> RowCast::int($b['title_id'] ?? null)
            ?: RowCast::int($a['season'] ?? null) <=> RowCast::int($b['season'] ?? null)
            ?: RowCast::int($a['number'] ?? null) <=> RowCast::int($b['number'] ?? null)
            ?: RowCast::int($a['id'] ?? null) <=> RowCast::int($b['id'] ?? null));

        return array_map(static fn(array $row): int => RowCast::int($row['id'] ?? null), $rows);
    }

    private function repository(): ShownEpisodeRepository
    {
        $titles = self::createStub(MetadataProviderTitles::class);
        $titles->method('idScheme')->willReturn(ExternalIdScheme::Tmdb);

        return new ShownEpisodeRepository($this->main, $this->logger, $this->factory, new MetadataProviderTitlesRegistry(['themoviedb' => $titles]));
    }
}
