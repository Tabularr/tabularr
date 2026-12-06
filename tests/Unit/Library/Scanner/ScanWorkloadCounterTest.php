<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Scanner;

use App\Config\Model\MediaKind;
use App\Config\Registry\LibraryRegistry;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\Files\LiveFileSnapshotRepository;
use App\Library\Libraries\LibraryFirstScans;
use App\Library\Libraries\UnscannedFileCount;
use App\Library\Libraries\UnscannedFileCounter;
use App\Library\Scanner\LiveFileSnapshot;
use App\Library\Scanner\ScanTitlePathCache;
use App\Library\Scanner\ScanWorkloadCounter;
use App\Library\ValueObjects\ScanGates;
use App\Library\ValueObjects\ScanPhase;
use App\Library\ValueObjects\ScanPlan;
use App\MediaManager\MediaManagerReadPace;
use App\MediaManager\MediaManagerScanSyncs;
use App\MediaServer\MediaServerService;
use App\MediaServer\Sync\MediaServerFillEstimate;
use PHPUnit\Framework\TestCase;
use Tests\Support\Scanner\ForwardingMediaManagerScanSync;
use Tests\Support\Scanner\MediaManagerScanCalls;

final class ScanWorkloadCounterTest extends TestCase
{
    public function testItCountsKnownFilesNewFilesAndTheNewTitlesTheyName(): void
    {
        $titlePaths = self::createStub(ScanTitlePathCache::class);
        $titlePaths->method('resolve')->willReturnCallback(static fn(string $file): string => str_contains($file, 'loose') ? '' : dirname($file));
        $libraries = self::createStub(LibraryRegistry::class);
        $libraries->method('getMediaKindForPath')->willReturnCallback(
            static fn(string $path): MediaKind => str_starts_with($path, '/music') ? MediaKind::Music : MediaKind::Movie,
        );
        $known = new LiveFileSnapshot([
            '/music/Old Album/01.flac' => [1, 0, 0, -1],
            '/movies/Old Film/Old Film.mkv' => [2, 0, 0, -1],
            '/movies/Old Film/Old Film.srt' => [3, 0, 0, -1],
        ]);

        $workload = self::counter($titlePaths, $libraries)->count([
            '/music/Old Album/01.flac',
            '/movies/Old Film/Old Film.mkv',
            '/movies/Old Film/Old Film.srt',
            '/music/New Album/01.flac',
            '/music/New Album/02.flac',
            '/music/New Album/cover.jpg',
            '/movies/New Film/New Film.mkv',
            '/movies/New Film/New Film.en.srt',
            '/movies/Another/Another.mp4',
            '/movies/loose.mkv',
        ], $known, 500);

        self::assertSame(1, $workload->knownAudioFiles);
        self::assertSame(2, $workload->knownOtherFiles);
        self::assertSame(2, $workload->newAudioFiles);
        self::assertSame(3, $workload->newVideoFiles);
        self::assertSame(2, $workload->newOtherFiles);
        self::assertSame(1, $workload->newMusicTitles, 'One new album.');
        self::assertSame(2, $workload->newOtherTitles, 'Two new films, and a file with no title names none.');
        self::assertSame(500, $workload->unwalkedFiles);
        self::assertSame(0, $workload->newSeriesTitles, 'No new title is a series.');
        self::assertSame(1, $workload->newMusicArtists, 'The new album lies in one folder, its artist.');
    }

    /** The new albums' artists are the folders that hold them, each counted once. */
    public function testItCountsTheArtistsOfTheNewAlbums(): void
    {
        $titlePaths = self::createStub(ScanTitlePathCache::class);
        $titlePaths->method('resolve')->willReturnCallback(static fn(string $file): string => dirname($file));
        $libraries = self::createStub(LibraryRegistry::class);
        $libraries->method('getMediaKindForPath')->willReturn(MediaKind::Music);

        $workload = self::counter($titlePaths, $libraries)->count([
            '/music/2Pac/Album One/01.mp3',
            '/music/2Pac/Album Two/01.mp3',
            '/music/311/Voyager/01.mp3',
        ], new LiveFileSnapshot([]), 0);

        self::assertSame([3, 2], [$workload->newMusicTitles, $workload->newMusicArtists]);
        self::assertSame(4, $workload->withUnwalkedNewFiles(3, 0)->newMusicArtists, 'Files still to walk bring artists in the walked mix.');
        self::assertSame(4, $workload->plus($workload)->newMusicArtists);
    }

    /** Each media manager of the plan that has a pace gives it, and one with none is left out. */
    public function testTheMediaManagersPacesAreReadForThePlan(): void
    {
        $pace = new MediaManagerReadPace(16_636, 8_204, 24_256);
        $calls = self::createStub(MediaManagerScanCalls::class);
        $calls->method('readPace')->willReturnCallback(static fn(string $type): ?MediaManagerReadPace => $type === 'lidarr' ? $pace : null);
        $counter = self::counter(mediaManagers: ForwardingMediaManagerScanSync::registry($calls));

        self::assertSame(['lidarr' => $pace], $counter->readPaces(ScanPlan::fromGates(ScanGates::scan(), ['radarr', 'lidarr'])));
        self::assertSame([], $counter->readPaces(ScanPlan::fromGates(ScanGates::scan(), ['radarr'])));
    }

    /** The series among the new titles are counted apart, because a provider fetches a series at its own cost. */
    public function testItCountsTheNewSeries(): void
    {
        $titlePaths = self::createStub(ScanTitlePathCache::class);
        $titlePaths->method('resolve')->willReturnCallback(static fn(string $file): string => dirname($file, str_contains($file, 'Season') ? 2 : 1));
        $libraries = self::createStub(LibraryRegistry::class);
        $libraries->method('getMediaKindForPath')->willReturnCallback(
            static fn(string $path): MediaKind => str_starts_with($path, '/tv') ? MediaKind::Series : MediaKind::Movie,
        );

        $workload = self::counter($titlePaths, $libraries)->count([
            '/tv/Show A/Season 01/Show A - S01E01.mkv',
            '/tv/Show A/Season 01/Show A - S01E02.mkv',
            '/tv/Show B/Season 01/Show B - S01E01.mkv',
            '/movies/Film/Film.mkv',
        ], new LiveFileSnapshot([]), 0);

        self::assertSame(3, $workload->newOtherTitles);
        self::assertSame(2, $workload->newSeriesTitles);
    }

    /**
     * A forced pass is sized by the titles in scope by kind. A folder inside another of the
     * scope counts once, and an empty scope counts every library path.
     */
    public function testTheTitlesInScopeAreCountedOncePerKind(): void
    {
        $asked = [];
        $titles = self::createStub(\App\Library\Identity\MediaIdentityRepository::class);
        $titles->method('countTitlesByKindUnder')->willReturnCallback(static function (string $folder) use (&$asked): Result {
            $asked[] = $folder;

            return Result::successWithArray(match ($folder) {
                '/tv' => ['series' => 20],
                '/music' => ['album' => 7],
                default => ['movie' => 5],
            });
        });
        $libraries = self::createStub(LibraryRegistry::class);
        $libraries->method('getLibraries')->willReturn([
            new \App\Config\Model\Library('a', 'A', '', [new \App\Config\Model\LibraryPath('/tv', 'series', 1, null, false), new \App\Config\Model\LibraryPath('/music', 'music', 1, null, false)]),
        ]);
        $counter = self::counter(null, $libraries, titles: $titles);

        self::assertSame(['series' => 20, 'movie' => 5], $counter->titlesInScope(['/tv', '/tv/Show A', '/movies']));
        self::assertSame(['/tv', '/movies'], $asked);
        self::assertSame(['series' => 20, 'music' => 7], $counter->titlesInScope([]));
    }

    /** Each media server the plan runs is asked about, and its seconds come back under its phase. */
    public function testTheFillIsPricedForEachMediaServerThePlanRuns(): void
    {
        $asked = [];
        $estimate = self::createStub(MediaServerFillEstimate::class);
        $estimate->method('secondsByService')->willReturnCallback(static function (array $services) use (&$asked): array {
            $asked = [];
            foreach ($services as $service) {
                self::assertInstanceOf(MediaServerService::class, $service);
                $asked[] = $service->value;
            }

            return ['jellyfin' => 348.0];
        });
        $counter = self::counter(fill: $estimate);

        $seconds = $counter->fillSeconds(ScanPlan::fromGates(ScanGates::scan(), ['radarr', 'plex', 'jellyfin']));

        self::assertSame(['plex', 'jellyfin'], $asked);
        self::assertSame(['jellyfin' => 348.0], $seconds);
    }

    /**
     * The unlisted-file check asks each media server of the plan about every file it is owed for
     * a library an earlier scan left unsettled, so those files price the check, at 27 µs each, and
     * a server the plan leaves out is not asked. SPEED-HUNT-FOLLOWUPS' check took 15.3 s for the
     * 570,989 files Emby was owed, where the bar priced the step by the changed files alone.
     */
    public function testTheUnlistedCheckIsPricedForTheFilesEachMediaServerIsOwed(): void
    {
        $asked = [];
        $estimate = self::createStub(MediaServerFillEstimate::class);
        $estimate->method('secondsByService')->willReturn([]);
        $estimate->method('owedFilesByService')->willReturnCallback(static function (array $services) use (&$asked): array {
            $asked = [];
            foreach ($services as $service) {
                self::assertInstanceOf(MediaServerService::class, $service);
                $asked[] = $service->value;
            }

            return ['emby' => 570_989, 'plex' => 373_714];
        });
        $counter = self::counter(fill: $estimate);

        $seconds = $counter->fillSeconds(ScanPlan::fromGates(ScanGates::scan(), ['plex', 'emby']));

        self::assertSame(['plex', 'emby'], $asked);
        self::assertEqualsWithDelta(25.507, $seconds[ScanPhase::unlisted()->value] ?? 0.0, 0.001);
    }

    /** A settled library owes the check no file, so it adds nothing to the step's price. */
    public function testASettledLibraryAddsNothingToTheUnlistedCheck(): void
    {
        $estimate = self::createStub(MediaServerFillEstimate::class);
        $estimate->method('secondsByService')->willReturn([]);
        $estimate->method('owedFilesByService')->willReturn([]);

        self::assertSame([], self::counter(fill: $estimate)->fillSeconds(ScanPlan::fromGates(ScanGates::scan(), ['plex', 'emby'])));
    }

    /**
     * The fill estimate learns the folders the walk reads, so a library whose first scan the walk
     * does not finish is not priced, and a walk of every library passes null.
     */
    public function testTheMediaServerFillIsPricedForTheFoldersTheWalkReads(): void
    {
        $estimate = $this->createMock(MediaServerFillEstimate::class);
        $estimate->expects(self::exactly(2))->method('secondsByService')
            ->with(self::anything(), self::callback(static fn(\App\Library\Scanner\ScanFence $fence): bool => \in_array($fence->paths(), [['/s/Shows/Thirty'], null], true)), self::callback(static fn(?array $walkRoots): bool => \in_array($walkRoots, [['/s/Shows/Thirty'], null], true)))
            ->willReturn([]);
        $counter = self::counter(fill: $estimate);

        $counter->fillSeconds(ScanPlan::fromGates(ScanGates::scan(), ['plex']), ['/s/Shows/Thirty']);
        $counter->fillSeconds(ScanPlan::fromGates(ScanGates::scan(), ['plex']), null);
    }

    /**
     * The reads are priced inside the fence the scan opens, as ScanEnrichmentRunner opens it. A
     * scan of every library that could not open the Music path is still a scan of every library,
     * so the libraries it can open are not left out as if they lay outside selected paths, and the
     * walk's folders still say which first scans it finishes. A scan of the Movies path holds that
     * library whole, which its media manager is priced for, as the scan reads it.
     */
    public function testTheFillIsPricedInsideTheFenceTheScanOpens(): void
    {
        $fences = [];
        $estimate = self::createStub(MediaServerFillEstimate::class);
        $estimate->method('secondsByService')->willReturnCallback(static function (array $services, \App\Library\Scanner\ScanFence $fence, ?array $walkRoots = null) use (&$fences): array {
            $fences[] = [$fence, $walkRoots];

            return [];
        });
        $owedFences = [];
        $radarr = self::createStub(\App\MediaManager\MediaManagerScanSync::class);
        $radarr->method('countOwedTitles')->willReturnCallback(static function (string $type, \App\Library\Scanner\ScanFence $fence) use (&$owedFences): int {
            $owedFences[] = $fence;

            return 0;
        });
        $libraries = self::createStub(LibraryRegistry::class);
        $libraries->method('getLibraries')->willReturn([
            new \App\Config\Model\Library('tv', 'TV', '', [new \App\Config\Model\LibraryPath('/media/TV', 'series', 1, null, false)]),
            new \App\Config\Model\Library('movies', 'Movies', '', [new \App\Config\Model\LibraryPath('/media/Movies', 'movie', 1, null, false)]),
            new \App\Config\Model\Library('music', 'Music', '', [new \App\Config\Model\LibraryPath('/media/Music', 'music', 1, null, false)]),
        ]);
        $counter = self::counter(libraries: $libraries, fill: $estimate, mediaManagers: new MediaManagerScanSyncs(['radarr' => $radarr]));
        $plan = ScanPlan::fromGates(ScanGates::scan(), ['radarr', 'plex']);

        $counter->fillSeconds($plan, ['/media/TV', '/media/Movies'], givenNoPaths: true);
        $counter->fillSeconds($plan, ['/media/Movies']);

        self::assertTrue($fences[0][0]->coversEveryLibrary(), 'A scan that was given no paths is priced as a scan of every library.');
        self::assertSame(['/media/TV', '/media/Movies'], $fences[0][1], 'Its walk still says which first scans it finishes.');
        self::assertTrue($owedFences[0]->coversEveryLibrary(), 'Its media managers are priced for every library too.');
        self::assertSame(['/media/Movies'], $fences[1][0]->wholeLibraries()->paths(), 'A scan of the Movies path holds that library whole.');
        self::assertTrue($owedFences[1]->wholeLibraries()->holds('/media/Movies/Film (2020)'));
    }

    /**
     * A media manager's owed reads are priced at its type's cost per title, and Lidarr's are the
     * dearest. Production's repeat scan of 2026-11-20 read 14 owed albums in 22.3 s, most of it
     * the artist list, which an owed read of an album whose artist Tabularr stored no longer
     * reads, so the price is the 14 such albums the lab read in 1.62 and 2.26 s on 2026-11-29.
     */
    public function testAMediaManagersOwedReadsArePricedAtItsTypesCost(): void
    {
        $calls = self::createStub(MediaManagerScanCalls::class);
        $calls->method('countOwedTitles')->willReturnCallback(static fn(string $type): int => ['radarr' => 7, 'lidarr' => 14][$type] ?? 0);
        $counter = self::counter(mediaManagers: ForwardingMediaManagerScanSync::registry($calls));

        $seconds = $counter->fillSeconds(ScanPlan::fromGates(ScanGates::scan(), ['radarr', 'sonarr', 'lidarr']));

        self::assertEqualsWithDelta(['radarr' => 0.147, 'lidarr' => 1.946], $seconds, 0.001);
    }

    /**
     * A Lidarr pass that owes an album with no stored artist also reads Lidarr's artist list once,
     * 1.45 s on the lab's Lidarr, the gap between the 1.59 s an album measured with the list and
     * the 139 ms without it, so the price adds it once and not per album. Radarr reads no such list.
     */
    public function testAnOwedAlbumWithNoStoredArtistAddsTheArtistListOnce(): void
    {
        $calls = self::createStub(MediaManagerScanCalls::class);
        $calls->method('countOwedTitles')->willReturnCallback(static fn(string $type): int => ['radarr' => 7, 'lidarr' => 14][$type] ?? 0);
        $calls->method('owesAnArtistList')->willReturn(true);
        $counter = self::counter(mediaManagers: ForwardingMediaManagerScanSync::registry($calls));

        $seconds = $counter->fillSeconds(ScanPlan::fromGates(ScanGates::scan(), ['radarr', 'sonarr', 'lidarr']));

        self::assertEqualsWithDelta(['radarr' => 0.147, 'lidarr' => 1.946 + 1.45], $seconds, 0.001);
    }

    /**
     * Once a Lidarr connection has a pace measured on its last pass, its owed reads are priced at
     * that pace rather than at the type's constant, which was measured on a Lidarr of 3,160
     * artists. On guest 928 a scan owed 46 albums of 4 artists with the artist list, which the
     * constants priced at 7.8 s, and the Lidarr step took 0.55 s.
     */
    public function testAnOwedReadIsPricedAtTheConnectionsOwnPaceOnceItHasOne(): void
    {
        $calls = self::createStub(MediaManagerScanCalls::class);
        $calls->method('countOwedTitles')->willReturnCallback(static fn(string $type): int => ['radarr' => 7, 'lidarr' => 46][$type] ?? 0);
        $calls->method('owesAnArtistList')->willReturn(true);
        $calls->method('owedReadSeconds')->willReturnCallback(static fn(string $type): ?float => ['lidarr' => 0.55][$type] ?? null);
        $counter = self::counter(mediaManagers: ForwardingMediaManagerScanSync::registry($calls));

        $seconds = $counter->fillSeconds(ScanPlan::fromGates(ScanGates::scan(), ['radarr', 'sonarr', 'lidarr']));

        self::assertEqualsWithDelta(['radarr' => 0.147, 'lidarr' => 0.55], $seconds, 0.001, 'Radarr has no pace yet and keeps its constant.');
    }

    /** A media manager outside the plan is not asked. */
    public function testAMediaManagerOutsideThePlanIsNotAsked(): void
    {
        $calls = $this->createMock(MediaManagerScanCalls::class);
        $calls->expects(self::once())->method('countOwedTitles')->with('radarr')->willReturn(0);
        $counter = self::counter(mediaManagers: ForwardingMediaManagerScanSync::registry($calls));

        self::assertSame([], $counter->fillSeconds(ScanPlan::fromGates(ScanGates::scan(), ['radarr'])));
    }

    /**
     * The media servers count the unscanned folders the scope holds, and the files the database
     * already holds there come off. The music share follows the count.
     */
    public function testTheUnscannedFoldersInScopeAreCountedLessWhatTheDatabaseHolds(): void
    {
        $servers = $this->createMock(UnscannedFileCounter::class);
        $servers->expects(self::once())->method('count')->with(['/media/Movies', '/media/Music'])
            ->willReturn(new UnscannedFileCount(1_000, 400, ['/media/Movies', '/media/Music']));
        // A media server counts videos and audio, so the 60 NFO files and images beside the
        // 100 videos the database holds do not come off its count.
        $live = self::createStub(LiveFileSnapshotRepository::class);
        $live->method('countLiveFilesUnderDirectory')->willReturnCallback(static fn(string $folder): int => $folder === '/media/Movies' ? 160 : 0);
        $live->method('countLiveMediaFilesUnderDirectory')->willReturnCallback(static fn(string $folder): int => $folder === '/media/Movies' ? 100 : 0);
        $counter = self::counter(
            firstScans: self::unstamped(['/media/Movies', '/media/Music', '/media/Other']),
            servers: $servers,
            liveFiles: $live,
        );

        self::assertSame([900, 360], $counter->unscannedFiles(['/media/Movies', '/media/Music']));
    }

    /** A scope that holds part of an unscanned folder asks no media server, whose count is the whole folder's. */
    public function testAScopeInsideAnUnscannedFolderAsksNoMediaServer(): void
    {
        $servers = $this->createMock(UnscannedFileCounter::class);
        $servers->expects(self::never())->method('count');
        $counter = self::counter(firstScans: self::unstamped(['/media/Movies']), servers: $servers);

        self::assertSame([0, 0], $counter->unscannedFiles(['/media/Movies/Film A']));
    }

    /** @param list<string> $paths */
    private static function unstamped(array $paths): LibraryFirstScans
    {
        $firstScans = self::createStub(LibraryFirstScans::class);
        $firstScans->method('unstampedPaths')->willReturn(Result::successWithArray(array_map(
            static fn(string $path): array => ['library_id' => 1, 'name' => 'Library', 'path' => $path, 'created_at' => ''],
            $paths,
        )));

        return $firstScans;
    }

    private static function counter(
        ?ScanTitlePathCache $titlePaths = null,
        ?LibraryRegistry $libraries = null,
        ?MediaServerFillEstimate $fill = null,
        ?MediaManagerScanSyncs $mediaManagers = null,
        ?LibraryFirstScans $firstScans = null,
        ?UnscannedFileCounter $servers = null,
        ?LiveFileSnapshotRepository $liveFiles = null,
        ?\App\Library\Identity\MediaIdentityRepository $titles = null,
        ?\App\MediaInfo\Database\MediaInfoRepository $mediaInfo = null,
    ): ScanWorkloadCounter {
        return new ScanWorkloadCounter(
            $titlePaths ?? self::createStub(ScanTitlePathCache::class),
            $libraries ?? self::createStub(LibraryRegistry::class),
            $fill ?? self::createStub(MediaServerFillEstimate::class),
            $mediaManagers ?? new MediaManagerScanSyncs([]),
            $firstScans ?? self::unstamped([]),
            $servers ?? self::createStub(UnscannedFileCounter::class),
            $liveFiles ?? self::createStub(LiveFileSnapshotRepository::class),
            new ResultHandler(self::createStub(LoggerInterface::class)),
            $titles ?? self::createStub(\App\Library\Identity\MediaIdentityRepository::class),
            $mediaInfo ?? self::createStub(\App\MediaInfo\Database\MediaInfoRepository::class),
        );
    }
}
