<?php

declare(strict_types=1);

namespace Tests\Unit\MediaServer\EpisodeOrders;

use App\Config\Config;
use App\Connections\Registry\Connection;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\EpisodeGuard\EpisodeGuard;
use App\Library\EpisodeGuard\HeldEpisodeRepository;
use App\Library\EpisodeGuard\ShownEpisodeRepository;
use App\MediaServer\EpisodeOrders\EpisodeOrderPlan;
use App\MediaServer\EpisodeOrders\EpisodeOrderPlanner;
use App\MediaServer\EpisodeOrders\MediaServerShowOrders;
use App\MediaServer\EpisodeOrders\OrderServer;
use App\MediaServer\EpisodeOrders\OrderTarget;
use App\MediaServer\EpisodeOrders\OrderTargetRepository;
use App\MediaServer\EpisodeOrders\ServerEpisode;
use App\MediaServer\EpisodeOrders\ServerShow;
use App\MetadataProvider\EpisodeOrders\EpisodeOrderFetch;
use App\MetadataProvider\MetadataProviderTitles;
use App\MetadataProvider\MetadataProviderTitlesRegistry;
use App\MetadataProvider\Models\ExternalIdScheme;
use App\Web\Presenters\EpisodeServerShows;
use App\Web\Presenters\OrderPreview;
use App\Web\Presenters\ServerShowsWrongRow;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\LibraryMutationDatabaseTest;

/**
 * A media server's cell on an Episode Matching card counts the same after a sync as after the dialog
 * it opens read the server, and the dialog lists as many files as the cell counts. Each case gives
 * both one answer of the server: the sync's rows of it, and the read's episodes.
 *
 * The series holds S01E01 in one file, S01E02 in two, S01E03 and S01E04 together in one, and S01E05
 * in one, so it is five files. Plex shows two versions of an episode as one item and a file of two
 * episodes as two, where Jellyfin and Emby show one item for each file.
 */
final class ServerCellAndDialogCountAlikeTest extends LibraryMutationDatabaseTest
{
    private const string NOW = '2026-12-15 12:00:00';

    /** The files of the series by their id, with the episodes each holds. */
    private const array FILES = [1 => [1], 2 => [2], 22 => [2], 3 => [3, 4], 5 => [5]];

    protected function setUp(): void
    {
        parent::setUp();
        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES (1, 'plex-1', 'Plex', 'plex'), (2, 'jellyfin-2', 'Jellyfin', 'jellyfin'), (3, 'emby-3', 'Emby', 'emby'), (4, 'tmdb-4', 'TMDB', 'themoviedb')");
        $this->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES (1, 'Some Show', '/tv/Some Show', 'series', '" . self::NOW . "', '" . self::NOW . "')");
        $this->exec("INSERT INTO media_volumes (id, media_title_id, number, created_at, updated_at) VALUES (11, 1, 1, '" . self::NOW . "', '" . self::NOW . "')");
        foreach (['The Amber Gate', 'Salt and Copper', 'A Quiet Harbor', 'Landfall', 'Ember'] as $index => $name) {
            $number = $index + 1;
            $this->exec("INSERT INTO media_entries (id, media_volume_id, media_title_id, number, created_at, updated_at) VALUES ({$number}, 11, 1, {$number}, '" . self::NOW . "', '" . self::NOW . "')");
            $this->exec("INSERT INTO metadataprovider_entries (media_title_id, connection_id, service, season_number, episode_number, provider_id, name, air_date, fetched_at, created_at, updated_at)
                VALUES (1, 4, 'themoviedb', 1, {$number}, '{$number}', '{$name}', '2024-0{$number}-01', '" . self::NOW . "', '" . self::NOW . "', '" . self::NOW . "')");
            $this->exec("INSERT INTO metadataprovider_entry_matches (media_entry_id, service, state, provider_id, joined, proofs_json, created_at, updated_at)
                VALUES ({$number}, 'themoviedb', 'sure', '{$number}', 1, '[\"Name\",\"Date\"]', '" . self::NOW . "', '" . self::NOW . "')");
        }
        foreach (self::FILES as $id => $episodes) {
            // Two versions of an episode share its item.
            $item = $id === 22 ? 2 : $id;
            $this->exec("INSERT OR IGNORE INTO media_items (id, media_title_id, kind, created_at, updated_at) VALUES ({$item}, 1, 'media', '" . self::NOW . "', '" . self::NOW . "')");
            foreach ($episodes as $position => $episode) {
                $this->exec("INSERT OR IGNORE INTO media_entry_items (media_entry_id, media_item_id, media_title_id, position, created_at) VALUES ({$episode}, {$item}, 1, " . ($position + 1) . ", '" . self::NOW . "')");
            }
            $this->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at)
                VALUES ({$id}, {$item}, '" . self::path($id) . "', 'file {$id}.mkv', 'mkv', 1, 1, '" . self::NOW . "')");
        }
    }

    /**
     * Each server's items by number, each with the files it lists, its title, its ID, and its date.
     *
     * @return iterable<string, array{string, list<array{int, list<int>, string, string, string}>, array{another: int, notMatched: int, missing: int, unknown: int}}>
     */
    public static function answers(): iterable
    {
        $right = [1 => ['The Amber Gate', '1', '2024-01-01'], 2 => ['Salt and Copper', '2', '2024-02-01'], 3 => ['A Quiet Harbor', '3', '2024-03-01'], 4 => ['Landfall', '4', '2024-04-01'], 5 => ['Ember', '5', '2024-05-01']];
        $plex = [[1, [1], ...$right[1]], [2, [2, 22], ...$right[2]], [3, [3], ...$right[3]], [4, [3], ...$right[4]], [5, [5], ...$right[5]]];
        $byFile = [[1, [1], ...$right[1]], [2, [2], ...$right[2]], [2, [22], ...$right[2]], [3, [3], ...$right[3]], [5, [5], ...$right[5]]];

        yield 'Plex shows every file right' => ['plex', $plex, ['another' => 0, 'notMatched' => 0, 'missing' => 0, 'unknown' => 0]];
        yield 'Plex matched the episode of two files to nothing' => ['plex', self::put($plex, 1, ['Episode 2', '', '']), ['another' => 0, 'notMatched' => 2, 'missing' => 0, 'unknown' => 0]];
        yield 'Plex shows the episode of two files as another' => ['plex', self::put($plex, 1, ['Ember', '5', '2024-05-01']), ['another' => 2, 'notMatched' => 0, 'missing' => 0, 'unknown' => 0]];
        yield 'Plex shows one half of a double episode as another' => ['plex', self::put($plex, 3, ['Ember', '5', '2024-05-01']), ['another' => 1, 'notMatched' => 0, 'missing' => 0, 'unknown' => 0]];
        yield 'Plex matched the series to nothing' => ['plex', self::nothing($plex), ['another' => 0, 'notMatched' => 5, 'missing' => 0, 'unknown' => 0]];
        foreach (['jellyfin', 'emby'] as $server) {
            yield $server . ' shows one item for the double episode' => [$server, $byFile, ['another' => 0, 'notMatched' => 0, 'missing' => 0, 'unknown' => 1]];
            yield $server . ' shows one of two files as another' => [$server, self::put($byFile, 2, ['Ember', '5', '2024-05-01']), ['another' => 1, 'notMatched' => 0, 'missing' => 0, 'unknown' => 1]];
            yield $server . ' holds one of two files' => [$server, array_values(array_diff_key($byFile, [2 => true])), ['another' => 0, 'notMatched' => 0, 'missing' => 1, 'unknown' => 1]];
            yield $server . ' gives no episode an ID, a date, or a title' => [$server, self::nothing($byFile), ['another' => 0, 'notMatched' => 0, 'missing' => 0, 'unknown' => 5]];
            yield $server . ' gives one episode alone nothing' => [$server, self::put($byFile, 4, ['Episode 5', '', '']), ['another' => 0, 'notMatched' => 1, 'missing' => 0, 'unknown' => 1]];
        }
    }

    /**
     * The items with the one at `$at` showing another title, ID, and date.
     *
     * @param list<array{int, list<int>, string, string, string}> $items
     * @param array{string, string, string} $shows
     * @return list<array{int, list<int>, string, string, string}>
     */
    private static function put(array $items, int $at, array $shows): array
    {
        $put = [];
        foreach ($items as $index => $item) {
            $put[] = $index === $at ? [$item[0], $item[1], ...$shows] : $item;
        }

        return $put;
    }

    /**
     * The items as a server shows them that tells nothing of any.
     *
     * @param list<array{int, list<int>, string, string, string}> $items
     * @return list<array{int, list<int>, string, string, string}>
     */
    private static function nothing(array $items): array
    {
        return array_map(static fn(array $item): array => [$item[0], $item[1], 'Episode ' . $item[0], '', ''], $items);
    }

    /**
     * @param list<array{int, list<int>, string, string, string}> $items
     * @param array{another: int, notMatched: int, missing: int, unknown: int} $expected
     */
    #[DataProvider('answers')]
    public function testTheCellCountsTheSameAfterASyncAndAfterARead(string $service, array $items, array $expected): void
    {
        $afterSync = $this->afterSync($service, $items);
        self::assertSame($expected, $afterSync, 'After a sync.');

        $plan = $this->afterRead($service, $items);
        self::assertSame($expected, self::counts(EpisodeServerShows::ofKeptRead($plan, 'Attic', $service)), 'After a read.');

        $listed = ServerShowsWrongRow::allOf(new OrderPreview(1, 'Some Show', $plan->shows, '', '', $plan));
        self::assertCount(count(self::FILES), $listed, 'The dialog lists each file once.');
        self::assertCount(array_sum($expected), array_filter($listed, static fn(ServerShowsWrongRow $row): bool => $row->problem), 'The dialog lists the files the cell counts.');
        $marks = array_count_values(array_map(static fn(ServerShowsWrongRow $row): string => $row->shownAs, $listed));
        self::assertSame(
            array_values($expected),
            [$marks['Wrong episode'] ?? 0, $marks['Not matched'] ?? 0, $marks['Missing'] ?? 0, $marks['Not known'] ?? 0],
            'The dialog marks each file with the word the cell counts it by.',
        );
    }

    /**
     * Sonarr has the second of two files named for an episode on another one, so Tabularr has it there, while
     * the server goes by the file names and shows both as the episode they number. Plex keeps one row for both.
     */
    #[DataProvider('servers')]
    public function testAFileSonarrHasOnAnotherEpisodeCountsAsShownWrong(string $service): void
    {
        $this->exec('UPDATE media_files SET media_item_id = 5 WHERE id = 22');
        // Every episode of a streaming series can come out on one day, so no date tells two of them apart.
        $this->exec("UPDATE metadataprovider_entries SET air_date = '2024-01-01'");
        $right = [[1, [1], 'The Amber Gate', '1', '2024-01-01'], [3, [3], 'A Quiet Harbor', '3', '2024-01-01'], [5, [5], 'Ember', '5', '2024-01-01']];
        $numbered = ['Salt and Copper', '2', '2024-01-01'];
        $items = $service === 'plex' ? [...$right, [4, [3], 'Landfall', '4', '2024-01-01'], [2, [2, 22], ...$numbered]] : [...$right, [2, [2], ...$numbered], [2, [22], ...$numbered]];
        $expected = ['another' => 1, 'notMatched' => 0, 'missing' => 0, 'unknown' => $service === 'plex' ? 0 : 1];

        self::assertSame($expected, $this->afterSync($service, $items), 'After a sync.');
        self::assertSame($expected, self::counts(EpisodeServerShows::ofKeptRead($this->afterRead($service, $items), 'Attic', $service)), 'After a read.');
        if ($service !== 'plex') {
            // The sync of Sonarr and the server's next sync both put the row on the episode the file is on now.
            $this->exec("UPDATE mediaserver_entries SET media_entry_id = 5 WHERE remote_id = 'r4'");
            $repository = new ShownEpisodeRepository($this->main, $this->logger, $this->factory, $this->providers());
            self::assertSame($expected, self::counts(EpisodeServerShows::of(self::assertSucceeded($repository->seriesOnServers([1]))[1][0], false, $service)), 'With the row beside the file.');
        }
    }

    /**
     * 681 2 A-COPY-SONARR-KEEPS-ON-NO-EPISODE-READS-RIGHT-IN-A-SERVER-CELL: Sonarr keeps a record of both
     * files of S01E02, and its episode row names the first, so the second is a copy Sonarr keeps on no
     * episode. The episode waits for a person because the copy's name gives another episode's title, so
     * the copy is judged by its own name and is not known, though the server shows Sonarr's title for it,
     * and the file Sonarr has on the episode stays right by Sonarr's title (lab guest 1356, Goedam S01E04).
     */
    #[DataProvider('servers')]
    public function testACopySonarrKeepsOnNoEpisodeIsJudgedByItsOwnName(string $service): void
    {
        $this->exec("INSERT INTO connections (id, config_key, name, type, enabled) VALUES (6, 'sonarr-6', 'Sonarr', 'sonarr', 1)");
        $this->exec("INSERT INTO mediamanager_entries (media_entry_id, connection_id, service, remote_id, title, remote_file_id, created_at, updated_at) VALUES (2, 6, 'sonarr', '602', 'Salt and Copper', '502', '" . self::NOW . "', '" . self::NOW . "')");
        $this->exec("INSERT INTO mediamanager_files (media_file_id, connection_id, service, remote_file_id, created_at, updated_at) VALUES (2, 6, 'sonarr', '502', '" . self::NOW . "', '" . self::NOW . "'), (22, 6, 'sonarr', '522', '" . self::NOW . "', '" . self::NOW . "')");
        $this->exec("UPDATE media_files SET filename = 'Some Show - S01E02 - Ember.mkv' WHERE id = 22");
        $this->exec("UPDATE metadataprovider_entry_matches SET state = 'review', proofs_json = '[\"Sonarr\",\"Conflict\"]' WHERE media_entry_id = 2");
        $right = [1 => ['The Amber Gate', '1', '2024-01-01'], 2 => ['Salt and Copper', '2', '2024-02-01'], 3 => ['A Quiet Harbor', '3', '2024-03-01'], 4 => ['Landfall', '4', '2024-04-01'], 5 => ['Ember', '5', '2024-05-01']];
        $items = $service === 'plex'
            ? [[1, [1], ...$right[1]], [2, [2, 22], ...$right[2]], [3, [3], ...$right[3]], [4, [3], ...$right[4]], [5, [5], ...$right[5]]]
            : [[1, [1], ...$right[1]], [2, [2], ...$right[2]], [2, [22], ...$right[2]], [3, [3], ...$right[3]], [5, [5], ...$right[5]]];
        $expected = ['another' => 0, 'notMatched' => 0, 'missing' => 0, 'unknown' => $service === 'plex' ? 1 : 2];

        self::assertSame($expected, $this->afterSync($service, $items), 'After a sync.');
        $plan = $this->afterRead($service, $items);
        self::assertSame($expected, self::counts(EpisodeServerShows::ofKeptRead($plan, 'Attic', $service)), 'After a read.');
        $marks = array_map(static fn(ServerShowsWrongRow $row): array => [$row->code, $row->shownAs], ServerShowsWrongRow::allOf(new OrderPreview(1, 'Some Show', $plan->shows, '', '', $plan)));
        self::assertSame([['S01E02', 'Right episode'], ['S01E02', 'Not known']], array_values(array_filter($marks, static fn(array $mark): bool => $mark[0] === 'S01E02')), 'The file Sonarr has on the episode is right, and the copy is not known.');
    }

    /**
     * Jellyfin gives a file whose name it cannot read no season and no number, as one named by its air date. That
     * is no special, so the file counts in both, by the season Tabularr has it in.
     */
    public function testAFileTheServerGivesNoNumberCountsInBoth(): void
    {
        $items = [[1, [1], 'The Amber Gate', '1', '2024-01-01'], [2, [2], 'Salt and Copper', '2', '2024-02-01'], [2, [22], 'Salt and Copper', '2', '2024-02-01'], [3, [3], 'A Quiet Harbor', '3', '2024-03-01'], [5, [5], 'some.show.2024.05.01', '', '']];
        $expected = ['another' => 0, 'notMatched' => 1, 'missing' => 0, 'unknown' => 1];

        $this->afterSync('jellyfin', $items);
        $this->exec("UPDATE mediaserver_entries SET volume_number = NULL, entry_number = NULL WHERE remote_id = 'r4'");
        $repository = new ShownEpisodeRepository($this->main, $this->logger, $this->factory, $this->providers());
        self::assertSame($expected, self::counts(EpisodeServerShows::of(self::assertSucceeded($repository->seriesOnServers([1]))[1][0], false, 'jellyfin')), 'After a sync.');

        $items[4][0] = 0;
        $plan = $this->afterRead('jellyfin', $items);
        self::assertSame($expected, self::counts(EpisodeServerShows::ofKeptRead($plan, 'Attic', 'jellyfin')), 'After a read.');
        $listed = ServerShowsWrongRow::listOf(new OrderPreview(1, 'Some Show', $plan->shows, '', '', $plan));
        self::assertCount(2, $listed, 'The dialog lists the files the cell counts.');
    }

    /** @return iterable<string, array{string}> */
    public static function servers(): iterable
    {
        yield 'Plex' => ['plex'];
        yield 'Jellyfin' => ['jellyfin'];
        yield 'Emby' => ['emby'];
    }

    /** The dialog says of a file the server says nothing of that it shows no ID, and never that it is not matched. */
    public function testTheDialogSaysAServerThatSaysNothingGivesNoId(): void
    {
        $plan = $this->afterRead('jellyfin', [[1, [1], 'Episode 1', '', '']]);

        $row = ServerShowsWrongRow::allOf(new OrderPreview(1, 'Some Show', $plan->shows, '', '', $plan))[0];
        self::assertSame(['Not known', '', 'Episode 1'], [$row->shownAs, $row->why, $row->shows]);
    }

    /**
     * @param list<array{int, list<int>, string, string, string}> $items
     * @return array{another: int, notMatched: int, missing: int, unknown: int}
     */
    private function afterSync(string $service, array $items): array
    {
        $connection = $this->connectionId($service);
        $plex = $service === 'plex';
        $this->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_library_id, remote_id, guid, tmdb_id, created_at, updated_at) VALUES (1, {$connection}, '{$service}', '7', '70', " . ($plex ? "'plex://show/a1'" : 'NULL') . ", 10, '" . self::NOW . "', '" . self::NOW . "')");
        $linked = [];
        foreach ($items as $index => [$number, $files, $title, $tmdb, $date]) {
            $remoteId = 'r' . $index;
            $guid = !$plex ? 'NULL' : ($tmdb === '' ? "'local://{$index}'" : "'plex://episode/{$tmdb}'");
            $this->exec("INSERT INTO mediaserver_entries (media_entry_id, connection_id, service, remote_library_id, remote_id, guid, title, volume_number, entry_number, originally_available_at, tmdb_id, created_at, updated_at)
                VALUES ({$number}, {$connection}, '{$service}', '7', '{$remoteId}', {$guid}, '{$title}', 1, {$number}, " . ($date === '' ? 'NULL' : "'{$date}'") . ', ' . ($tmdb === '' ? 'NULL' : $tmdb) . ", '" . self::NOW . "', '" . self::NOW . "')");
            foreach ($files as $file) {
                // A sync keeps one record of a file, on the first item that lists it.
                if (!isset($linked[$file])) {
                    $linked[$file] = true;
                    $this->exec("INSERT INTO mediaserver_files (media_file_id, connection_id, service, remote_library_id, remote_id, remote_file_id, created_at, updated_at) VALUES ({$file}, {$connection}, '{$service}', '7', '{$remoteId}', 'f{$file}', '" . self::NOW . "', '" . self::NOW . "')");
                }
            }
        }
        $config = self::createStub(Config::class);
        $config->method('settingBool')->willReturn(false);
        $repository = new ShownEpisodeRepository($this->main, $this->logger, $this->factory, $this->providers());
        self::assertTrue((new EpisodeGuard($repository, $config, new \App\Library\Owed\RenamedFileReads($this->main, $this->logger, $this->factory)))->check([1])->isSuccess());

        return self::counts(EpisodeServerShows::of(self::assertSucceeded($repository->seriesOnServers([1]))[1][0], false, $service));
    }

    /** @param list<array{int, list<int>, string, string, string}> $items */
    private function afterRead(string $service, array $items): EpisodeOrderPlan
    {
        $plex = $service === 'plex';
        $episodes = [];
        foreach ($items as $index => [$number, $files, $title, $tmdb, $date]) {
            $guid = match (true) {
                $tmdb === '' => 'local://' . $index,
                $plex        => 'plex://episode/' . $tmdb,
                default      => 'tmdb://' . $tmdb,
            };
            $episodes[] = new ServerEpisode('r' . $index, $number === 0 ? 0 : 1, $number, $guid, $title, $date === '' ? null : $date, $tmdb === '' ? [] : ['tmdb' => [$tmdb]], array_map(self::path(...), $files), byFile: !$plex);
        }
        $orders = self::createStub(MediaServerShowOrders::class);
        $orders->method('episodes')->willReturn(Result::successWithArray($episodes, '', LogLevel::Debug));
        $show = new ServerShow('70', $plex ? 'plex://show/a1' : 'tmdb://10', 'Some Show', 2024, '7', 'TV', 'tmdbAiring', [], '', null, count($episodes), numbersByFile: !$plex);
        $planner = new EpisodeOrderPlanner(
            new HeldEpisodeRepository($this->main, $this->logger, $this->factory, $this->providers()),
            self::createStub(OrderTargetRepository::class),
            new ResultHandler($this->logger),
            self::createStub(EpisodeOrderFetch::class),
            self::createStub(\App\MediaServer\EpisodeOrders\SameShowAnswerRepository::class),
            new \App\Library\Scanner\FilesGoneFromDisk(\Tests\Support\Files\ProbeGuardFactory::probesEverything(), \Tests\Support\Config\FixedLibraryRegistry::of([])),
        );

        return self::assertSucceeded($planner->shownNow(
            new OrderServer($orders, new Connection($service . '-x', 'Attic', $service, true, '127.0.0.1', 1, false, '', 'key', ''), 'http://127.0.0.1'),
            new OrderTarget(1, 'Some Show', ['70']),
            [$show],
        ));
    }

    /** @return array{another: int, notMatched: int, missing: int, unknown: int} */
    private static function counts(EpisodeServerShows $shows): array
    {
        return ['another' => $shows->another, 'notMatched' => $shows->unmatched, 'missing' => $shows->notHeld, 'unknown' => $shows->unknown];
    }

    private static function path(int $file): string
    {
        return '/tv/Some Show/file ' . $file . '.mkv';
    }

    private function connectionId(string $service): int
    {
        return ['plex' => 1, 'jellyfin' => 2, 'emby' => 3][$service];
    }

    private function providers(): MetadataProviderTitlesRegistry
    {
        $titles = self::createStub(MetadataProviderTitles::class);
        $titles->method('idScheme')->willReturn(ExternalIdScheme::Tmdb);

        return new MetadataProviderTitlesRegistry(['themoviedb' => $titles]);
    }
}
