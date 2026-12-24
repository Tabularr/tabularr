<?php

declare(strict_types=1);

namespace Tests\Unit\MediaServer\EpisodeOrders;

use App\Core\Files\MountTable;
use App\Core\Files\UnreachableRootGuard;
use App\Core\Models\Result;
use App\Core\Utils\PathNormalizer;
use App\Library\Scanner\FilesGoneFromDisk;
use App\MediaServer\EpisodeOrders\EpisodeOrderPlan;
use App\MediaServer\EpisodeOrders\OrderTarget;
use App\MediaServer\EpisodeOrders\PlannedEpisode;
use App\MediaServer\EpisodeOrders\ServerEpisode;
use App\MetadataProvider\MetadataProviderTitles;
use App\MetadataProvider\MetadataProviderTitlesRegistry;
use App\MetadataProvider\Models\ExternalIdScheme;
use App\Web\Presenters\EpisodeServerShows;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\Config\FixedLibraryRegistry;
use Tests\Support\EpisodeOrderDatabaseTest;
use Tests\Support\Files\InProcessDiskQuestions;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Whether Set Episode Order tells the list of an order Plex reads for another show of the same
 * title and year from a short list of the series' own show. Plex keeps the IDs of the show before
 * when a person matches the item to another show of the same title and year, so only the list of
 * the order, which Plex's metadata service reads for the item's new show, tells the two apart. The
 * series, Some Show, has eight episodes at TMDB, T1 to T8, of which the files hold T1 to T5. It
 * also checks which files of the series a plan counts as missing on the server, and which files the
 * server lists at paths that are no longer on disk.
 */
final class EpisodeOrderPlannerTest extends EpisodeOrderDatabaseTest
{
    use CreatesTemporaryDirectories;

    /** The answers of a share whose disk a test makes up, or null for the real disk. */
    private ?InProcessDiskQuestions $share = null;

    protected function setUp(): void
    {
        parent::setUp();
        foreach ([1 => [1, 1], 2 => [1, 2], 3 => [2, 1], 4 => [2, 2], 5 => [3, 1], 6 => [3, 2], 7 => [4, 1], 8 => [4, 2]] as $id => [$season, $number]) {
            $this->exec("INSERT INTO metadataprovider_entries (media_title_id, connection_id, service, season_number, episode_number, provider_id, name, air_date, fetched_at, created_at, updated_at)
                VALUES (1, 0, 'themoviedb', {$season}, {$number}, 'T{$id}', 'Episode T{$id}', '2019-01-0{$id}', '" . self::NOW . "', '" . self::NOW . "', '" . self::NOW . "')");
        }
    }

    /**
     * TheTVDB's DVD order of a series often lists only the seasons that came out on DVD, so a person
     * who holds only the later seasons has no file among the episodes it lists. The list is still the
     * series' own, whose episodes Tabularr knows, so the order is offered and planned like any other.
     */
    public function testAShortListOfTheSeriesOwnShowThatHoldsNoneOfTheFilesIsPlanned(): void
    {
        $this->knowsFiles();
        $this->lists('tvdbDvd', ['T7', 'T8']);

        $plan = $this->plan('tvdbDvd');

        self::assertTrue($plan->isSuccess(), 'The series\' own show lists episodes Tabularr knows of the series: ' . $plan->getMessage());
    }

    /** Plex lists none of TheTVDB's alternate orders, so the closest order may be one it does not offer, and the refusal says what that order is and not that it fits. */
    public function testAClosestOrderTheServerDoesNotOfferIsNamedByItsFiles(): void
    {
        $target = new \App\MediaServer\EpisodeOrders\OrderTarget(1, 'Some Show', ['900'], 'alternate', ExternalIdScheme::Tvdb);
        $show = new \App\MediaServer\EpisodeOrders\ServerShow('900', 'plex://show/a1', 'Some Show', 2018, '1', 'TV', 'tmdbAiring', [], 'tmdbAiring', null, 4);

        $refused = $this->planner()->resolve($target, [$show], \App\MediaServer\EpisodeOrders\OrderWish::of('best') ?? self::fail(), null, false, 'Plex');

        self::assertFailed($refused);
        self::assertSame('Plex does not offer the TVDB order with the most files of this series at their own episode numbers.', $refused->getMessage());
    }

    public function testAListOfAnotherShowIsRefusedWithTheStepThatMatchesTheSeriesAgain(): void
    {
        $this->knowsFiles();
        $this->lists('tvdbDvd', ['O1', 'O2', 'O3', 'O4']);

        $plan = $this->plan('tvdbDvd');

        self::assertTrue($plan->isFailure());
        self::assertSame('Plex now matches this series to another show. If that show is wrong, choose Fix Match on the series in Plex.', $plan->getMessage());
    }

    /**
     * A series of which Tabularr knows the episode of one file only is guarded by the episodes the
     * provider lists for the series, which Tabularr keeps whatever files the person holds.
     */
    public function testASeriesWithOneKnownFileIsStillGuardedByTheEpisodesOfTheSeries(): void
    {
        $this->knows(101, 'T1');
        $this->lists('tvdbDvd', ['O1', 'O2', 'O3', 'O4']);

        self::assertTrue($this->plan('tvdbDvd')->isFailure(), 'The list holds no episode of the series at all.');
    }

    public function testTheSameShowInAnotherOrderIsPlanned(): void
    {
        $this->knowsFiles();
        $this->lists('tvdbDvd', ['T2', 'T1', 'T3', 'T4']);

        self::assertTrue($this->plan('tvdbDvd')->isSuccess());
    }

    /**
     * Where Tabularr keeps fewer than three episodes of the series, a list that holds none of them
     * says too little, because a list of the series' own show may leave out every one of so few, so
     * the order is planned and the check of the item's GUID before it is the only guard.
     */
    public function testASeriesOfWhichTabularrKnowsFewerThanThreeEpisodesIsNotJudgedByItsList(): void
    {
        $this->exec("DELETE FROM metadataprovider_entries WHERE provider_id NOT IN ('T1', 'T2')");
        $this->knows(101, 'T1');
        $this->knows(102, 'T2');
        $this->lists('tvdbDvd', ['O1', 'O2', 'O3', 'O4']);

        self::assertTrue($this->plan('tvdbDvd')->isSuccess());
    }

    /**
     * Found on Lab Jellyfin with Foster's Home, 2026-12-12: after Rename in Sonarr, and before the
     * server scans its library, the server lists every file of the series under its old file name.
     * Each renamed file is on disk under its new name, which the server holds no episode of, so it
     * is missing, and the server's episode at the old path is at a path that is no longer on disk,
     * which counts as no file at all, so no file is counted twice. The dialog's plan of the order the
     * server shows now and the cell's plan of what the server shows agree. The series' folder is on
     * disk, which tells an old path from a path that reaches no folder here.
     */
    public function testTheFilesTheServerListsOnlyAtTheirOldPathsAreMissingAndTheOldPathsAreNotOnDisk(): void
    {
        $this->localRoot = PathNormalizer::normalize($this->createTemporaryDirectory('planner'));
        self::assertTrue(mkdir($this->localRoot . '/Some Show'));
        $this->renameOnDisk();
        $renamed = array_map(fn(string $name): string => $this->localRoot . '/Some Show/' . $name, ['S03E01-E02.mkv', 'Some Show - S01E01.mkv', 'Some Show - S01E02.mkv', 'Some Show - S02E01.mkv', 'Some Show - S02E02.mkv']);

        $shownNow = $this->shownNow();
        $plan = self::assertSucceeded($this->plan('tmdbAiring'));

        foreach (['shown now' => $shownNow, 'the order shown now' => $plan] as $which => $of) {
            $paths = array_keys($of->notHeldFiles);
            sort($paths);
            self::assertSame($renamed, $paths, 'The files on disk the server holds no episode of, by ' . $which . '.');
            self::assertSame(5, $of->notHeld);
            self::assertSame([false, false, false, false], array_map(static fn(PlannedEpisode $episode): bool => $episode->onDisk, $of->all()), 'No old path is on disk, by ' . $which . '.');
        }
        $cell = EpisodeServerShows::ofKeptRead($shownNow, 'Plex', 'Plex');
        self::assertSame([0, 0, 0, 5], [$cell->files, $cell->unknown, $cell->another, $cell->notHeld], 'Each file is counted once, as missing, and no old path as not known.');
    }

    /** A server episode at a path Tabularr's index holds a live file at is on disk. */
    public function testAFileTheServerListsAtItsPathOnDiskIsOnDisk(): void
    {
        $shownNow = $this->shownNow();

        self::assertSame([true, true, true, true], array_map(static fn(PlannedEpisode $episode): bool => $episode->onDisk, $shownNow->all()));
        self::assertSame(['/tv/Some Show/S03E01-E02.mkv'], array_keys($shownNow->notHeldFiles));
    }

    /**
     * A server whose paths name no file Tabularr knows and no folder on disk, as one whose connection
     * lacks a path mapping does, says nothing of which files it holds, so its episodes count as
     * before and no file of the series is called missing on it.
     */
    public function testAServerWhosePathsReachNoFolderOnDiskIsNotJudgedByTheDisk(): void
    {
        $this->renameOnDisk();

        $shownNow = $this->shownNow();

        self::assertSame([true, true, true, true], array_map(static fn(PlannedEpisode $episode): bool => $episode->onDisk, $shownNow->all()));
        self::assertSame([], $shownNow->notHeldFiles);
    }

    /**
     * A server that holds the series and lists no episode of it, as Jellyfin does for a series new to it
     * until its next library scan, holds none of its files, so each one is missing there. An empty
     * answer said All correct in the cell, Done in the panel, and Jellyfin Shows Every File Right in
     * the dialog (lab, 2026-12-23).
     */
    public function testEveryFileIsMissingOnAServerThatListsNoEpisodeOfTheSeries(): void
    {
        $this->orders->shown = ['900' => []];

        $shownNow = $this->shownNow();
        self::assertSame([], $shownNow->all());
        self::assertSame(5, $shownNow->notHeld);

        $cell = EpisodeServerShows::ofKeptRead($shownNow, 'Jellyfin', 'Jellyfin');
        self::assertFalse($cell->allCorrect());
        $show = array_values($shownNow->shows)[0];
        $preview = new \App\Web\Presenters\OrderPreview(1, 'Some Show', [$show], '', '', $shownNow);
        self::assertSame('Files Missing in Jellyfin', \App\Web\Presenters\ServerShowsWrongRow::title(\App\Web\Presenters\ServerShowsWrongRow::listOf($preview), 'Jellyfin', $preview));
    }

    /**
     * Sonarr moved the series to another library folder, and the server has scanned neither library
     * yet, so it lists every file at the old folder, which is gone. The old library folder is there,
     * so its files are not on disk and count as no file, and each file at the new folder is missing.
     */
    public function testTheFilesTheServerListsAtTheFolderASeriesMovedFromAreNotOnDisk(): void
    {
        $base = PathNormalizer::normalize($this->createTemporaryDirectory('planner-moved'));
        mkdir($base . '/Series A/Another Show', recursive: true);
        mkdir($base . '/Series B/Some Show', recursive: true);
        $this->localRoot = $base . '/Series A';
        $this->libraryFolders = [$base . '/Series A', $base . '/Series B'];
        $this->exec("UPDATE media_files SET file_path = REPLACE(file_path, '/tv/', '" . $base . "/Series B/')");

        foreach (['shown now' => $this->shownNow(), 'the order shown now' => self::assertSucceeded($this->plan('tmdbAiring'))] as $which => $of) {
            self::assertSame([false, false, false, false], array_map(static fn(PlannedEpisode $episode): bool => $episode->onDisk, $of->all()), 'No file is on disk at the old folder, by ' . $which . '.');
            self::assertSame(5, $of->notHeld, 'The server holds no episode of the files at the new folder, by ' . $which . '.');
        }

        rmdir($base . '/Series A/Another Show');
        $away = $this->shownNow();
        self::assertSame([true, true, true, true], array_map(static fn(PlannedEpisode $episode): bool => $episode->onDisk, $away->all()), 'An empty library folder is what a share that is not mounted leaves behind.');
        self::assertSame([], $away->notHeldFiles);
    }

    /**
     * A server on a Mac lists an accent in another Unicode form than the disk of a Linux host holds
     * it in, so its path names no file there and the file is there all the same. A file that was
     * renamed to another file name is gone.
     */
    public function testAFileTheServerSpellsInAnotherUnicodeFormIsNotGone(): void
    {
        $this->localRoot = PathNormalizer::normalize($this->createTemporaryDirectory('planner-accent'));
        mkdir($this->localRoot . '/Some Show');
        $this->exec("UPDATE media_files SET file_path = REPLACE(file_path, '/tv/', '" . $this->localRoot . "/')");
        $this->exec("UPDATE media_files SET file_path = '" . $this->localRoot . "/Some Show/\u{c9}t\u{e9}.mkv' WHERE id = 101");
        $this->exec("UPDATE media_files SET file_path = '" . $this->localRoot . "/Some Show/New Name.mkv' WHERE id = 102");
        $this->orders->shown['900'][0] = $this->shows('5101', 1, 1, 'plex://a', "E\u{301}te\u{301}.mkv");

        self::assertSame(
            ['5101' => true, '5102' => false, '5201' => true, '5202' => true],
            array_column(array_map(static fn(PlannedEpisode $episode): array => [$episode->now->remoteId, $episode->onDisk], $this->shownNow()->all()), 1, 0),
        );
    }

    /**
     * Two file names may differ in letter case alone on Linux, so a file a server lists at a Linux path
     * is gone when the disk says so, also beside a file Tabularr holds whose file name differs from it
     * in letter case alone. A server's Windows path names one file under any letter case, so there the
     * file it lists is the one Tabularr holds.
     */
    public function testAFileWhoseNameDiffersInCaseAloneIsGoneUnlessTheServerIsOnWindows(): void
    {
        $this->localRoot = '//nas/tv';
        $this->exec("UPDATE media_files SET file_path = REPLACE(file_path, '/tv/', '//nas/tv/')");
        $this->exec("UPDATE media_files SET file_path = '//nas/tv/Some Show/S01E01.MKV' WHERE id = 101");
        $this->share = new InProcessDiskQuestions();
        $this->share->answers = ['//nas/tv/Some Show/S01E01.mkv' => false, '//nas/tv/Some Show' => true];
        $onDisk = fn(): array => array_column(array_map(static fn(PlannedEpisode $episode): array => [$episode->now->remoteId, $episode->onDisk], $this->shownNow()->all()), 1, 0);

        self::assertSame(['5101' => false, '5102' => true, '5201' => true, '5202' => true], $onDisk(), 'A server on Linux lists the file at its own path.');

        $this->remoteRoot = 'D:/data';
        $this->orders->shown['900'] = array_map(
            static fn(ServerEpisode $episode): ServerEpisode => new ServerEpisode($episode->remoteId, $episode->season, $episode->number, $episode->guid, $episode->title, paths: array_map(static fn(string $path): string => 'D:' . $path, $episode->paths)),
            $this->orders->shown['900'],
        );
        self::assertSame(['5101' => true, '5102' => true, '5201' => true, '5202' => true], $onDisk(), 'A server on Windows lists the file under any case.');
    }

    protected function filesGone(): FilesGoneFromDisk
    {
        return $this->share === null
            ? parent::filesGone()
            : new FilesGoneFromDisk(new UnreachableRootGuard(new SpyLogger(), new SettableMonotonicClock(), $this->share, new MountTable(sys_get_temp_dir() . '/tabularr-no-such-mounts-file')), FixedLibraryRegistry::withPaths([]));
    }

    /** Sonarr renamed the files of seasons one and two, and Tabularr's index has them under their new file names. */
    private function renameOnDisk(): void
    {
        $this->exec("UPDATE media_files SET file_path = REPLACE(file_path, '/tv/', '" . $this->localRoot . "/')");
        foreach ([101 => 'S01E01', 102 => 'S01E02', 201 => 'S02E01', 202 => 'S02E02'] as $id => $code) {
            $this->exec("UPDATE media_files SET file_path = '" . $this->localRoot . "/Some Show/Some Show - {$code}.mkv', filename = 'Some Show - {$code}.mkv' WHERE id = {$id}");
        }
    }

    /** Tabularr knows which TMDB episode each file of seasons one to three holds. */
    private function knowsFiles(): void
    {
        foreach ([101 => 'T1', 102 => 'T2', 201 => 'T3', 202 => 'T4', 301 => 'T5'] as $file => $id) {
            $this->knows($file, $id);
        }
    }

    /**
     * The order lists one episode at each number of season one, each with its TMDB ID.
     *
     * @param list<string> $ids
     */
    private function lists(string $orderId, array $ids): void
    {
        $this->orders->lists[$orderId] = [];
        foreach ($ids as $index => $id) {
            $guid = 'plex://listed/' . $id;
            $this->orders->lists[$orderId]['S01E0' . ($index + 1)] = $guid;
            $this->orders->listed[$guid] = ['date' => '2019-01-01', 'ids' => ['tmdb' => [$id]]];
        }
    }

    /** Tabularr is sure which TMDB episode the file's first episode is, by its name. */
    private function knows(int $fileId, string $providerId): void
    {
        $this->exec("INSERT OR REPLACE INTO metadataprovider_entry_matches (media_entry_id, service, state, provider_id, provider_ids_json, proofs_json, joined, created_at, updated_at)
            VALUES ({$fileId}0, 'themoviedb', 'sure', '{$providerId}', '[\"{$providerId}\"]', '[\"Name\"]', 1, '" . self::NOW . "', '" . self::NOW . "')");
    }

    /** @return Result<EpisodeOrderPlan> */
    private function plan(string $orderId): Result
    {
        $server = $this->orderServers()->create($this->connection());
        self::assertNotNull($server);
        $target = new OrderTarget(1, 'Some Show', ['900']);
        $shows = self::assertSucceeded($this->planner()->shows($server, $target));

        return $this->planner()->plan($server, $target, $shows, $orderId);
    }

    private function shownNow(): EpisodeOrderPlan
    {
        $server = $this->orderServers()->create($this->connection());
        self::assertNotNull($server);
        $target = new OrderTarget(1, 'Some Show', ['900']);

        return self::assertSucceeded($this->planner()->shownNow($server, $target, self::assertSucceeded($this->planner()->shows($server, $target))));
    }

    protected function providerTitles(): MetadataProviderTitlesRegistry
    {
        $tmdb = self::createStub(MetadataProviderTitles::class);
        $tmdb->method('idScheme')->willReturn(ExternalIdScheme::Tmdb);

        return new MetadataProviderTitlesRegistry(['themoviedb' => $tmdb]);
    }
}
