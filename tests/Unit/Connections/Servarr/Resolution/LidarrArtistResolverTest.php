<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Servarr\Resolution;

use App\Config\Model\PathMapper;
use App\Config\SettingsRegistry;
use App\Connections\Servarr\Clients\LidarrAlbumClient;
use App\Connections\Servarr\Clients\LidarrTrackFileClient;
use App\Connections\Servarr\Models\ServarrCatalog;
use App\Connections\Servarr\Models\ServarrContext;
use App\Connections\Servarr\Models\ServarrTypeMeta;
use App\Connections\Servarr\Repositories\MediaManagerArtistFolderRepository;
use App\Connections\Servarr\Resolution\LidarrArtistResolver;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Progress\WorkProgressListener;
use App\Core\Utils\ResultHandler;
use App\Library\Files\MediaWriteTransaction;
use App\MediaManager\Repositories\MediaManagerSatelliteRepository;
use PHPUnit\Framework\TestCase;

/**
 * The resolver's job is to nominate every artist that might own a local album title, so the
 * exact `trackfile.path` join downstream can decide. These tests pin the three tiers, their
 * union semantics, and, the part with real teeth, that the expensive tier stays off unless
 * needed, resumes correctly when capped, and never records a negative it has not earned.
 */
final class LidarrArtistResolverTest extends TestCase
{
    private const string MUSIC_ROOT = '/srv/library/media/Music';

    // T1: path

    public function testPathTierStillPlacesAnArtistWhoseFolderMatches(): void
    {
        $artistMap = [
            self::MUSIC_ROOT . '/M2M' => $this->artist(3095, 'M2M', self::MUSIC_ROOT . '/M2M'),
        ];
        $titles = [$this->title(100, self::MUSIC_ROOT . '/M2M/Shades of Purple (2000)')];

        $trackFileClient = $this->createMock(LidarrTrackFileClient::class);
        $trackFileClient->expects(self::never())->method('getTrackFiles');

        $resolved = $this->resolver(trackFileClient: $trackFileClient)
            ->resolve($this->context(), ServarrCatalog::fromItems($artistMap), $titles, false);

        self::assertSame([3095], array_keys($resolved['byArtist']));
        self::assertSame([], $resolved['unresolvedTitleIds']);
    }

    // T2: MusicBrainz artist id

    public function testMbidTierPlacesATitleWhoseFolderNameMatchesNothing(): void
    {
        // The reported case: Lidarr files the artist under its own script, Picard under a
        // transliteration. No string comparison can bridge those; the MBID does.
        $artistMap = [
            self::MUSIC_ROOT . '/千住明' => $this->artist(2842, '千住明', self::MUSIC_ROOT . '/千住明', 'abc-mbid'),
        ];
        $titles = [$this->title(100, self::MUSIC_ROOT . '/Akira Senju/OST 3 (2010)', 'ABC-MBID')];

        $resolved = $this->resolver()->resolve($this->context(), ServarrCatalog::fromItems($artistMap), $titles, false);

        self::assertSame([2842], array_keys($resolved['byArtist']), 'matched case-insensitively on the MBID');
        self::assertSame([], $resolved['unresolvedTitleIds']);
    }

    public function testMbidTierPlacesACreditedArtistFolder(): void
    {
        // Picard writes a folder per credit, so this folder is a *credit*, not an artist.
        // there is no name here to normalize to "A$AP Ferg".
        $artistMap = [
            self::MUSIC_ROOT . '/A$AP Ferg' => $this->artist(369, 'A$AP Ferg', self::MUSIC_ROOT . '/A$AP Ferg', 'ferg-mbid'),
        ];
        $titles = [$this->title(100, self::MUSIC_ROOT . '/A$AP Ferg feat. Future/Single (2016)', 'ferg-mbid')];

        $resolved = $this->resolver()->resolve($this->context(), ServarrCatalog::fromItems($artistMap), $titles, false);

        self::assertSame([369], array_keys($resolved['byArtist']));
    }

    public function testOneFolderHoldingTwoArtistsResolvesEachTitleToItsOwn(): void
    {
        // The per-folder bug that per-title resolution removes. Assert on the SECOND title:
        // a per-folder implementation would place the first correctly and still be wrong.
        $folder = self::MUSIC_ROOT . '/Above & Beyond';
        $artistMap = [
            self::MUSIC_ROOT . '/Above and Beyond' => $this->artist(11, 'Above & Beyond', self::MUSIC_ROOT . '/Above and Beyond', 'ab-mbid'),
            self::MUSIC_ROOT . '/tyDi'             => $this->artist(22, 'tyDi', self::MUSIC_ROOT . '/tyDi', 'tydi-mbid'),
        ];
        $titles = [
            $this->title(100, $folder . '/Group Therapy (2011)', 'ab-mbid'),
            $this->title(200, $folder . '/Shooting Stars (2010)', 'tydi-mbid'),
        ];

        $resolved = $this->resolver()->resolve($this->context(), ServarrCatalog::fromItems($artistMap), $titles, false);

        self::assertSame([11, 22], array_keys($resolved['byArtist']));
        self::assertSame([200], array_column($resolved['byArtist'][22]['titles'], 'id'), 'the second title went to tyDi');
        self::assertSame([100], array_column($resolved['byArtist'][11]['titles'], 'id'));
    }

    // Union semantics

    public function testATitleMatchingTwoTiersDifferentlyIsNominatedUnderBoth(): void
    {
        // Neither tier outranks the other: the exact path join downstream decides, and
        // dropping either candidate could lose the only artist that actually owns the files.
        $folder = self::MUSIC_ROOT . '/Ye';
        $artistMap = [
            $folder                        => $this->artist(66, 'Ye', $folder, 'ye-mbid'),
            self::MUSIC_ROOT . '/Kanye West' => $this->artist(67, 'Kanye West', self::MUSIC_ROOT . '/Kanye West', 'kanye-mbid'),
        ];
        $titles = [$this->title(100, $folder . '/Donda (2021)', 'kanye-mbid')];

        $resolved = $this->resolver()->resolve($this->context(), ServarrCatalog::fromItems($artistMap), $titles, false);

        self::assertSame([66, 67], array_keys($resolved['byArtist']), 'path candidate AND mbid candidate');
    }

    public function testATitleNoTierCanPlaceIsReportedUnresolvedExactlyOnce(): void
    {
        $artistMap = [self::MUSIC_ROOT . '/Someone' => $this->artist(1, 'Someone', self::MUSIC_ROOT . '/Someone', 'x')];
        $titles = [$this->title(100, self::MUSIC_ROOT . '/Not In Lidarr/Album (2020)', 'unknown-mbid')];

        $resolved = $this->resolver($this->writableFolderRepository())
            ->resolve($this->context(), ServarrCatalog::fromItems($artistMap), $titles, false);

        self::assertSame([], $resolved['byArtist']);
        self::assertSame([100], $resolved['unresolvedTitleIds']);
    }

    /**
     * The MBID is normalized on BOTH sides before they are compared.
     *
     * Lidarr sends `foreignArtistId` in whatever case its metadata source used, and
     * `media_titles.musicbrainz_artist_id` is written from a file tag. Picard's, foobar's,
     * whatever wrote it last. Normalizing only the side this test happens to vary leaves
     * the other one case- and whitespace-sensitive, and a tier that silently stops matching
     * is not a failure anyone sees: the title just falls through to T3, which buys a
     * ~0.4 s API call per folder to answer a question the tag already answered.
     */
    public function testTheMbidTierNormalizesTheArtistSideAsWellAsTheTitleSide(): void
    {
        $artistMap = [
            self::MUSIC_ROOT . '/Lidarr Folder' => $this->artist(
                2842,
                'Artist',
                self::MUSIC_ROOT . '/Lidarr Folder',
                '  E0D3BDFD-F5BA-4C15-B59B-875BC6666F23  ',
            ),
        ];
        $titles = [$this->title(
            100,
            self::MUSIC_ROOT . '/Picard Folder/Album (2010)',
            'e0d3bdfd-f5ba-4c15-b59b-875bc6666f23',
        )];

        $trackFileClient = $this->createMock(LidarrTrackFileClient::class);
        $trackFileClient->expects(self::never())->method('getTrackFiles');

        $resolved = $this->resolver(trackFileClient: $trackFileClient)
            ->resolve($this->context(), ServarrCatalog::fromItems($artistMap), $titles, false);

        self::assertSame([2842], array_keys($resolved['byArtist']));
        self::assertSame([], $resolved['unresolvedTitleIds']);
    }

    public function testTheMbidTierNormalizesAPaddedTitleTag(): void
    {
        $artistMap = [
            self::MUSIC_ROOT . '/Lidarr Folder' => $this->artist(2842, 'Artist', self::MUSIC_ROOT . '/Lidarr Folder', 'abc-mbid'),
        ];
        $titles = [$this->title(100, self::MUSIC_ROOT . '/Picard Folder/Album (2010)', " \tABC-MBID\n")];

        $resolved = $this->resolver()->resolve($this->context(), ServarrCatalog::fromItems($artistMap), $titles, false);

        self::assertSame([2842], array_keys($resolved['byArtist']));
    }

    /**
     * Two Lidarr artists carrying the same `foreignArtistId` is a product-side anomaly, and
     * either one is a safe nomination. The exact `trackfile.path` join downstream decides.
     * What must not happen is the index moving under a caller: it is built once per sync and
     * read for every title, so "whichever was last in the bulk map" is a nomination that
     * changes with Lidarr's own ordering.
     */
    public function testTwoArtistsSharingAForeignIdResolveToTheFirstOneSeen(): void
    {
        $artistMap = [
            self::MUSIC_ROOT . '/First'  => $this->artist(10, 'First', self::MUSIC_ROOT . '/First', 'dup-mbid'),
            self::MUSIC_ROOT . '/Second' => $this->artist(20, 'Second', self::MUSIC_ROOT . '/Second', 'dup-mbid'),
        ];
        $titles = [$this->title(100, self::MUSIC_ROOT . '/Unmatched Folder/Album (2010)', 'dup-mbid')];

        $resolved = $this->resolver()->resolve($this->context(), ServarrCatalog::fromItems($artistMap), $titles, false);

        self::assertSame([10], array_keys($resolved['byArtist']));
    }

    // T1 through a path mapper

    /**
     * Path mapping applies to Lidarr exactly as it does to a media server: the artist
     * index is keyed by LIDARR'S paths, so a folder has to be asked for in Lidarr's
     * vocabulary. A connection reached by a different route than Lidarr uses has several
     * candidate spellings, and the tier takes the FIRST that hits.
     *
     * Both directions of that loop are asserted, because both fail invisibly. Every
     * affected folder simply falls through to the discovery-priced T3 sweep.
     */
    public function testThePathTierStopsAtTheFirstMappedCandidateThatHits(): void
    {
        $artistMap = [
            '/data/music/Artist' => $this->artist(31, 'Artist', '/data/music/Artist'),
        ];
        $titles = [$this->title(100, 'Z:/Music/Artist/Album (2010)')];
        $mapper = new PathMapper([
            ['remote' => '/data/music', 'local' => 'Z:/Music'],
            ['remote' => '/nothing-here', 'local' => 'Z:/Music'],
        ]);

        $trackFileClient = $this->createMock(LidarrTrackFileClient::class);
        $trackFileClient->expects(self::never())->method('getTrackFiles');

        $resolved = $this->resolver(trackFileClient: $trackFileClient)
            ->resolve($this->context(), ServarrCatalog::fromItems($artistMap), $titles, false, null, $mapper);

        self::assertSame([31], array_keys($resolved['byArtist']));
    }

    public function testThePathTierKeepsTryingCandidatesUntilOneHits(): void
    {
        $artistMap = [
            '/data/music/Artist' => $this->artist(31, 'Artist', '/data/music/Artist'),
        ];
        $titles = [$this->title(100, 'Z:/Music/Artist/Album (2010)')];
        // The miss is configured first, so the hit is only reachable by carrying on.
        $mapper = new PathMapper([
            ['remote' => '/nothing-here', 'local' => 'Z:/Music'],
            ['remote' => '/data/music', 'local' => 'Z:/Music'],
        ]);

        $resolved = $this->resolver()->resolve($this->context(), ServarrCatalog::fromItems($artistMap), $titles, false, null, $mapper);

        self::assertSame([31], array_keys($resolved['byArtist']));
    }

    // T3: track-file probe

    public function testProbeIsSkippedEntirelyWhenTheCheapTiersPlaceEverything(): void
    {
        $artistMap = [
            self::MUSIC_ROOT . '/M2M' => $this->artist(3095, 'M2M', self::MUSIC_ROOT . '/M2M'),
        ];
        $titles = [$this->title(100, self::MUSIC_ROOT . '/M2M/Album (2000)')];

        $trackFileClient = $this->createMock(LidarrTrackFileClient::class);
        $trackFileClient->expects(self::never())->method('getTrackFiles');

        $mediaRepository = $this->createMock(MediaManagerSatelliteRepository::class);
        $mediaRepository->expects(self::never())->method('findMusicArtistFolders');

        // The cache is still read once, for the placed folder's other owners.
        $folderRepository = $this->createMock(MediaManagerArtistFolderRepository::class);
        $folderRepository->expects(self::once())->method('findByFolders')
            ->with(1, [self::MUSIC_ROOT . '/M2M'], self::anything())
            ->willReturn([]);
        $folderRepository->expects(self::never())->method('findProbedArtistIds');

        $this->resolver($folderRepository, $mediaRepository, $trackFileClient)
            ->resolve($this->context(), ServarrCatalog::fromItems($artistMap), $titles, false);
    }

    // The cache for placed folders, finding 4 of the second purge's media managers review

    public function testACachedSecondOwnerOfAFolderThePathTierPlacedIsNominated(): void
    {
        // `Alice Cooper/` is the person's folder by path, and the band owns albums in it.
        $folder = self::MUSIC_ROOT . '/Alice Cooper';
        $artistMap = [
            $folder                            => $this->artist(671, 'Alice Cooper', $folder, 'person-mbid'),
            self::MUSIC_ROOT . '/Alice Cooper (band)' => $this->artist(1845, 'Alice Cooper', self::MUSIC_ROOT . '/Alice Cooper (band)', 'band-mbid'),
        ];
        $titles = [$this->title(100, $folder . '/Killer (1971)')];

        $folderRepository = self::createStub(MediaManagerArtistFolderRepository::class);
        $folderRepository->method('findByFolders')->willReturn([$folder => [671, 1845]]);

        $resolved = $this->resolver($folderRepository)->resolve($this->context(), ServarrCatalog::fromItems($artistMap), $titles, false);

        self::assertSame([671, 1845], array_keys($resolved['byArtist']));
        self::assertSame([100], array_column($resolved['byArtist'][1845]['titles'], 'id'));
    }

    public function testAPlacedFolderTakesTheOwnersThisPassProbed(): void
    {
        // Another title's folder needed the probe, which found the band's files in the placed
        // folder too. The cache is read after the probe, so the band is nominated in this pass.
        $placed = self::MUSIC_ROOT . '/Alice Cooper';
        $unplaced = self::MUSIC_ROOT . '/Various Artists';
        $artistMap = [
            $placed                                   => $this->artist(671, 'Alice Cooper', $placed),
            self::MUSIC_ROOT . '/Alice Cooper (band)' => $this->artist(1845, 'Alice Cooper', self::MUSIC_ROOT . '/Alice Cooper (band)', 'band-mbid', 8),
        ];
        $titles = [$this->title(100, $placed . '/Killer (1971)'), $this->title(200, $unplaced . '/Hits (1990)')];

        $recorded = [];
        $trackFileClient = self::createStub(LidarrTrackFileClient::class);
        $trackFileClient->method('getTrackFiles')->willReturn([
            1 => ['id' => 1, 'albumId' => 5, 'path' => $placed . '/Killer (1971)/01.mp3'],
        ]);
        $ok = Result::successWithInt(1, '', LogLevel::Debug)->withCategory('test');
        $folderRepository = self::createStub(MediaManagerArtistFolderRepository::class);
        $folderRepository->method('findByFolders')->willReturnCallback(
            /** @param list<string> $folders */
            static function (int $connectionId, array $folders) use (&$recorded): array {
                return array_intersect_key($recorded, array_flip(array_filter($folders, is_string(...))));
            },
        );
        $folderRepository->method('findProbedArtistIds')->willReturn([]);
        $folderRepository->method('recordArtistFolders')->willReturnCallback(
            /** @param list<string> $folders */
            static function (int $connectionId, int $artistId, array $folders) use (&$recorded, $ok): Result {
                foreach ($folders as $folder) {
                    if (is_string($folder)) {
                        $recorded[$folder][] = $artistId;
                    }
                }
                return $ok;
            },
        );

        $resolved = $this->resolver($folderRepository, trackFileClient: $trackFileClient)
            ->resolve($this->context(), ServarrCatalog::fromItems($artistMap), $titles, false);

        self::assertSame([100], array_column($resolved['byArtist'][1845]['titles'] ?? [], 'id'));
        self::assertSame([200], $resolved['unresolvedTitleIds']);
    }

    public function testTheTagsAlbumArtistIdPlacesATitleBeforeTheMerge(): void
    {
        // A first scan's titles hold no merged artist id yet, and their files' tags do.
        $artistMap = [
            self::MUSIC_ROOT . '/BIGBANG' => $this->artist(30, 'BIGBANG', self::MUSIC_ROOT . '/BIGBANG', 'BIGBANG-MBID'),
        ];
        $titles = [$this->title(100, self::MUSIC_ROOT . '/BigBang/MADE (2016)')];

        $mediaRepository = self::createStub(MediaManagerSatelliteRepository::class);
        $mediaRepository->method('findTagAlbumArtistIds')->willReturn([100 => ['bigbang-mbid']]);
        $trackFileClient = $this->createMock(LidarrTrackFileClient::class);
        $trackFileClient->expects(self::never())->method('getTrackFiles');

        $resolved = $this->resolver($this->writableFolderRepository(), $mediaRepository, $trackFileClient)
            ->resolve($this->context(), ServarrCatalog::fromItems($artistMap), $titles, false);

        self::assertSame([30], array_keys($resolved['byArtist']));
        self::assertSame([], $resolved['unresolvedTitleIds']);
    }

    public function testEveryIdOfAMultiValuedTagIsNominated(): void
    {
        $artistMap = [
            self::MUSIC_ROOT . '/First'  => $this->artist(1, 'First', self::MUSIC_ROOT . '/First', 'first-mbid'),
            self::MUSIC_ROOT . '/Second' => $this->artist(2, 'Second', self::MUSIC_ROOT . '/Second', 'second-mbid'),
            self::MUSIC_ROOT . '/Third'  => $this->artist(3, 'Third', self::MUSIC_ROOT . '/Third', 'third-mbid'),
        ];
        $titles = [$this->title(100, self::MUSIC_ROOT . '/First & Second/Duets (2001)', 'FIRST-MBID / second-mbid')];

        $mediaRepository = self::createStub(MediaManagerSatelliteRepository::class);
        $mediaRepository->method('findTagAlbumArtistIds')->willReturn([100 => ['third-mbid; first-mbid']]);

        $resolved = $this->resolver($this->writableFolderRepository(), $mediaRepository)
            ->resolve($this->context(), ServarrCatalog::fromItems($artistMap), $titles, false);

        self::assertSame([1, 2, 3], array_keys($resolved['byArtist']));
    }

    // The second round for placed albums no walk reached

    public function testAnUnreachedTitleGoesToACachedOwnerNotYetWalked(): void
    {
        $folder = self::MUSIC_ROOT . '/Alice Cooper';
        $artistMap = [
            $folder                                   => $this->artist(671, 'Alice Cooper', $folder),
            self::MUSIC_ROOT . '/Alice Cooper (band)' => $this->artist(1845, 'Alice Cooper', self::MUSIC_ROOT . '/Alice Cooper (band)'),
        ];
        $titles = [$this->title(100, $folder . '/Killer (1971)')];

        $trackFileClient = $this->createMock(LidarrTrackFileClient::class);
        $trackFileClient->expects(self::never())->method('getTrackFiles');
        $folderRepository = self::createStub(MediaManagerArtistFolderRepository::class);
        $folderRepository->method('findByFolders')->willReturn([$folder => [671, 1845]]);
        $folderRepository->method('findProbedArtistIds')->willReturn([1845 => true]);

        $buckets = $this->resolver($folderRepository, trackFileClient: $trackFileClient)
            ->placeUnreached($this->context(), ServarrCatalog::fromItems($artistMap), $titles, [671 => true]);

        self::assertSame([1845], array_keys($buckets));
        self::assertSame([100], array_column($buckets[1845]['titles'], 'id'));
    }

    public function testAnUnreachedTitleProbesWhileAnArtistWithFilesIsUnanswered(): void
    {
        // The band holds no fresh probe, so only a probe can say whether its files live here.
        $folder = self::MUSIC_ROOT . '/Alice Cooper';
        $artistMap = [
            $folder                                   => $this->artist(671, 'Alice Cooper', $folder),
            self::MUSIC_ROOT . '/Alice Cooper (band)' => $this->artist(1845, 'Alice Cooper', self::MUSIC_ROOT . '/Alice Cooper (band)', 'band', 8),
        ];
        $titles = [$this->title(100, $folder . '/Killer (1971)')];

        $probed = [];
        $trackFileClient = self::createStub(LidarrTrackFileClient::class);
        $trackFileClient->method('getTrackFiles')->willReturnCallback(
            static function (ServarrContext $context, int $artistId) use (&$probed, $folder): array {
                $probed[] = $artistId;
                return [1 => ['id' => 1, 'albumId' => 5, 'path' => $folder . '/Killer (1971)/01.mp3']];
            },
        );
        $folderRepository = $this->writableFolderRepository();

        $buckets = $this->resolver($folderRepository, trackFileClient: $trackFileClient)
            ->placeUnreached($this->context(), ServarrCatalog::fromItems($artistMap), $titles, [671 => true]);

        self::assertSame([1845], $probed, 'the walked artist is never probed');
        self::assertSame([1845], array_keys($buckets));
    }

    public function testAnUnreachedTitleWithEveryArtistAnsweredGetsNoBucket(): void
    {
        $folder = self::MUSIC_ROOT . '/Alice Cooper';
        $artistMap = [$folder => $this->artist(671, 'Alice Cooper', $folder)];
        $titles = [$this->title(100, $folder . '/Unknown (2020)')];

        $trackFileClient = $this->createMock(LidarrTrackFileClient::class);
        $trackFileClient->expects(self::never())->method('getTrackFiles');
        $folderRepository = self::createStub(MediaManagerArtistFolderRepository::class);
        $folderRepository->method('findByFolders')->willReturn([$folder => [671]]);
        $folderRepository->method('findProbedArtistIds')->willReturn([]);

        $resolver = $this->resolver($folderRepository, trackFileClient: $trackFileClient);
        $buckets = $resolver->placeUnreached($this->context(), ServarrCatalog::fromItems($artistMap), $titles, [671 => true]);

        self::assertSame([], $buckets);
        self::assertTrue($resolver->answersEveryFolder($this->context(), ServarrCatalog::fromItems($artistMap), [671 => true]));
    }

    public function testEveryFolderIsAnsweredOnlyWhenEveryArtistWithFilesWasRead(): void
    {
        $artistMap = [
            self::MUSIC_ROOT . '/A' => $this->artist(1, 'A', self::MUSIC_ROOT . '/A'),
            self::MUSIC_ROOT . '/B' => $this->artist(2, 'B', self::MUSIC_ROOT . '/B'),
            self::MUSIC_ROOT . '/C' => $this->artist(3, 'C', self::MUSIC_ROOT . '/C', '', 0),
        ];
        $folderRepository = self::createStub(MediaManagerArtistFolderRepository::class);
        $folderRepository->method('findProbedArtistIds')->willReturn([2 => true]);
        $resolver = $this->resolver($folderRepository);

        self::assertFalse($resolver->answersEveryFolder($this->context(), ServarrCatalog::fromItems($artistMap), []));
        self::assertTrue($resolver->answersEveryFolder($this->context(), ServarrCatalog::fromItems($artistMap), [1 => true]), 'an artist with no files needs no answer');
    }

    public function testProbeResolvesAFolderNoTagCouldPlace(): void
    {
        // Picard and Lidarr picked different MusicBrainz entities for the same person, so the
        // MBID tier misses and only the file paths bridge it.
        $artistMap = [
            self::MUSIC_ROOT . '/千住明' => $this->artist(2842, '千住明', self::MUSIC_ROOT . '/千住明', 'lidarr-mbid', 31),
        ];
        $titles = [$this->title(100, self::MUSIC_ROOT . '/Akira Senju/OST 3 (2010)', 'picard-mbid')];

        $trackFileClient = self::createStub(LidarrTrackFileClient::class);
        $trackFileClient->method('getTrackFiles')->willReturn([
            1 => ['id' => 1, 'albumId' => 5, 'path' => self::MUSIC_ROOT . '/Akira Senju/OST 3 (2010)/01.mp3'],
        ]);

        $folderRepository = $this->createMock(MediaManagerArtistFolderRepository::class);
        $folderRepository->method('findByFolders')->willReturn([]);
        $folderRepository->method('findProbedArtistIds')->willReturn([]);
        $folderRepository->expects(self::once())->method('recordArtistFolders')
            ->with(1, 2842, [self::MUSIC_ROOT . '/Akira Senju'], self::anything())
            ->willReturn(Result::successWithInt(1, '', LogLevel::Debug)->withCategory('test'));
        $folderRepository->method('pruneOlderThan')->willReturn(Result::successWithInt(0, '', LogLevel::Debug)->withCategory('test'));

        $resolved = $this->resolver($folderRepository, trackFileClient: $trackFileClient)
            ->resolve($this->context(), ServarrCatalog::fromItems($artistMap), $titles, false);

        self::assertSame([2842], array_keys($resolved['byArtist']));
        self::assertSame([], $resolved['unresolvedTitleIds']);
    }

    public function testBandTwoProbesPathMatchedArtistsSoCreditFoldersStillResolve(): void
    {
        // Artist 369's own path matches a real local folder, so a "probe only the mismatched
        // artists" shortcut would skip it, and then brand its credit folder a permanent
        // negative. It owns files in both.
        $ownFolder = self::MUSIC_ROOT . '/A$AP Ferg';
        $creditFolder = self::MUSIC_ROOT . '/A$AP Ferg feat. Future';
        $artistMap = [$ownFolder => $this->artist(369, 'A$AP Ferg', $ownFolder, 'ferg-mbid', 100)];
        // No usable MBID on the credit folder's title => the probe is the only route.
        $titles = [$this->title(100, $creditFolder . '/Single (2016)', '')];

        $trackFileClient = self::createStub(LidarrTrackFileClient::class);
        $trackFileClient->method('getTrackFiles')->willReturn([
            1 => ['id' => 1, 'albumId' => 5, 'path' => $ownFolder . '/Album (2013)/01.mp3'],
            2 => ['id' => 2, 'albumId' => 6, 'path' => $creditFolder . '/Single (2016)/01.mp3'],
        ]);

        $mediaRepository = self::createStub(MediaManagerSatelliteRepository::class);
        $mediaRepository->method('findMusicArtistFolders')->willReturn([$ownFolder => true]);

        $folderRepository = $this->createMock(MediaManagerArtistFolderRepository::class);
        $folderRepository->method('findByFolders')->willReturn([]);
        $folderRepository->method('findProbedArtistIds')->willReturn([]);
        $folderRepository->method('recordArtistFolders')->willReturn(Result::successWithInt(2, '', LogLevel::Debug)->withCategory('test'));
        $folderRepository->method('pruneOlderThan')->willReturn(Result::successWithInt(0, '', LogLevel::Debug)->withCategory('test'));
        $folderRepository->expects(self::never())->method('recordNoArtist');

        $resolved = $this->resolver($folderRepository, $mediaRepository, $trackFileClient)
            ->resolve($this->context(), ServarrCatalog::fromItems($artistMap), $titles, false);

        self::assertSame([369], array_keys($resolved['byArtist']));
    }

    public function testACachedPositiveAnswersWithoutAnyApiCall(): void
    {
        $artistMap = [
            self::MUSIC_ROOT . '/千住明' => $this->artist(2842, '千住明', self::MUSIC_ROOT . '/千住明', 'lidarr-mbid', 31),
        ];
        $titles = [$this->title(100, self::MUSIC_ROOT . '/Akira Senju/OST 3 (2010)', 'picard-mbid')];

        $trackFileClient = $this->createMock(LidarrTrackFileClient::class);
        $trackFileClient->expects(self::never())->method('getTrackFiles');

        $folderRepository = self::createStub(MediaManagerArtistFolderRepository::class);
        $folderRepository->method('findByFolders')->willReturn([self::MUSIC_ROOT . '/Akira Senju' => [2842]]);

        $resolved = $this->resolver($folderRepository, trackFileClient: $trackFileClient)
            ->resolve($this->context(), ServarrCatalog::fromItems($artistMap), $titles, false);

        self::assertSame([2842], array_keys($resolved['byArtist']));
    }

    public function testACachedNegativeAnswersWithoutAnyApiCall(): void
    {
        // The row that makes this a resolver rather than a backfill: without it, a folder
        // Lidarr genuinely does not know re-probes on every single quick sync forever.
        $artistMap = [
            self::MUSIC_ROOT . '/Someone' => $this->artist(1, 'Someone', self::MUSIC_ROOT . '/Someone', 'x', 10),
        ];
        $titles = [$this->title(100, self::MUSIC_ROOT . '/Not In Lidarr/Album (2020)', 'unknown')];

        $trackFileClient = $this->createMock(LidarrTrackFileClient::class);
        $trackFileClient->expects(self::never())->method('getTrackFiles');

        $folderRepository = self::createStub(MediaManagerArtistFolderRepository::class);
        $folderRepository->method('findByFolders')->willReturn([
            self::MUSIC_ROOT . '/Not In Lidarr' => [MediaManagerArtistFolderRepository::NO_ARTIST],
        ]);

        $resolved = $this->resolver($folderRepository, trackFileClient: $trackFileClient)
            ->resolve($this->context(), ServarrCatalog::fromItems($artistMap), $titles, false);

        self::assertSame([], $resolved['byArtist']);
        self::assertSame([100], $resolved['unresolvedTitleIds']);
        // A fresh negative is an answer, so the title is not left open.
        self::assertSame([], $resolved['unansweredTitleIds']);
    }

    public function testAnExhaustedSweepRecordsTheFoldersItCouldNotExplain(): void
    {
        $artistMap = [
            self::MUSIC_ROOT . '/Someone' => $this->artist(1, 'Someone', self::MUSIC_ROOT . '/Someone', 'x', 10),
        ];
        $titles = [$this->title(100, self::MUSIC_ROOT . '/Not In Lidarr/Album (2020)', 'unknown')];

        $trackFileClient = self::createStub(LidarrTrackFileClient::class);
        $trackFileClient->method('getTrackFiles')->willReturn([
            1 => ['id' => 1, 'albumId' => 5, 'path' => self::MUSIC_ROOT . '/Someone/Album/01.mp3'],
        ]);

        // The probe of artist 1 leaves its row, so the settle step after the walk reads it
        // as fresh.
        $folderRepository = $this->createMock(MediaManagerArtistFolderRepository::class);
        $folderRepository->method('findByFolders')->willReturn([]);
        $folderRepository->method('findProbedArtistIds')->willReturnOnConsecutiveCalls([], [1 => true]);
        $folderRepository->method('recordArtistFolders')->willReturn(Result::successWithInt(1, '', LogLevel::Debug)->withCategory('test'));
        $folderRepository->expects(self::once())->method('recordNoArtist')
            ->with(1, [self::MUSIC_ROOT . '/Not In Lidarr'], self::anything())
            ->willReturn(Result::successWithInt(1, '', LogLevel::Debug)->withCategory('test'));
        $folderRepository->expects(self::once())->method('pruneOlderThan')
            ->willReturn(Result::successWithInt(0, '', LogLevel::Debug)->withCategory('test'));

        $resolver = $this->resolver($folderRepository, trackFileClient: $trackFileClient);
        $resolved = $resolver->resolve($this->context(), ServarrCatalog::fromItems($artistMap), $titles, false);
        self::assertSame([100], $resolved['unansweredTitleIds'], 'resolve() writes no negative, because the walk has not run yet');

        self::assertSame([100], $resolver->settleUnanswered($this->context(), ServarrCatalog::fromItems($artistMap), $titles, []));
    }

    public function testATruncatedSweepRecordsNoNegatives(): void
    {
        // A folder's owner may simply not have been reached yet. Writing a negative here
        // would brand it "not in Lidarr" for a whole TTL on the strength of a partial probe.
        // Only a force pass is capped.
        $artistMap = [];
        for ($i = 1; $i <= SettingsRegistry::MEDIAMANAGER_ARTIST_FOLDER_PROBE_MAX + 1; $i++) {
            $path = self::MUSIC_ROOT . '/Artist ' . $i;
            $artistMap[$path] = $this->artist($i, 'Artist ' . $i, $path, 'mbid-' . $i, 5);
        }
        $titles = [$this->title(100, self::MUSIC_ROOT . '/Unknown Folder/Album (2020)', 'no-match')];

        /** @var array<int, true> $probed */
        $probed = [];
        $trackFileClient = $this->createMock(LidarrTrackFileClient::class);
        $trackFileClient->expects(self::exactly(SettingsRegistry::MEDIAMANAGER_ARTIST_FOLDER_PROBE_MAX))
            ->method('getTrackFiles')
            ->willReturnCallback(static function (ServarrContext $context, int $artistId) use (&$probed): array {
                $probed[$artistId] = true;
                return [1 => ['id' => 1, 'albumId' => 5, 'path' => self::MUSIC_ROOT . '/Somewhere/Album/01.mp3']];
            });

        $folderRepository = $this->createMock(MediaManagerArtistFolderRepository::class);
        $folderRepository->method('findByFolders')->willReturn([]);
        $folderRepository->method('findProbedArtistIds')->willReturnCallback(static function () use (&$probed): array {
            return $probed;
        });
        $folderRepository->method('recordArtistFolders')->willReturn(Result::successWithInt(1, '', LogLevel::Debug)->withCategory('test'));
        $folderRepository->expects(self::never())->method('recordNoArtist');
        $folderRepository->expects(self::never())->method('pruneOlderThan');

        $resolver = $this->resolver($folderRepository, trackFileClient: $trackFileClient);
        $resolver->resolve($this->context(), ServarrCatalog::fromItems($artistMap), $titles, true);

        self::assertSame([], $resolver->settleUnanswered($this->context(), ServarrCatalog::fromItems($artistMap), $titles, []));
    }

    public function testASecondRunResumesInsteadOfReprobingTheSameArtists(): void
    {
        // The capped sweep is only monotonic if the next run knows what was already probed.
        // Positive rows ARE that marker. No separate bookkeeping.
        $artistMap = [
            self::MUSIC_ROOT . '/Done'   => $this->artist(1, 'Done', self::MUSIC_ROOT . '/Done', 'a', 5),
            self::MUSIC_ROOT . '/Todo'   => $this->artist(2, 'Todo', self::MUSIC_ROOT . '/Todo', 'b', 5),
        ];
        $titles = [$this->title(100, self::MUSIC_ROOT . '/Unknown/Album (2020)', 'no-match')];

        $trackFileClient = $this->createMock(LidarrTrackFileClient::class);
        $trackFileClient->expects(self::once())->method('getTrackFiles')
            ->with(self::anything(), 2)
            ->willReturn([1 => ['id' => 1, 'albumId' => 5, 'path' => self::MUSIC_ROOT . '/Unknown/Album (2020)/01.mp3']]);

        $folderRepository = self::createStub(MediaManagerArtistFolderRepository::class);
        $folderRepository->method('findByFolders')->willReturn([]);
        $folderRepository->method('findProbedArtistIds')->willReturn([1 => true]);
        $folderRepository->method('recordArtistFolders')->willReturn(Result::successWithInt(1, '', LogLevel::Debug)->withCategory('test'));
        $folderRepository->method('pruneOlderThan')->willReturn(Result::successWithInt(0, '', LogLevel::Debug)->withCategory('test'));

        $resolved = $this->resolver($folderRepository, trackFileClient: $trackFileClient)
            ->resolve($this->context(), ServarrCatalog::fromItems($artistMap), $titles, false);

        self::assertSame([2], array_keys($resolved['byArtist']));
    }

    public function testAnArtistWithNoFilesOnDiskIsNeverProbed(): void
    {
        $artistMap = [
            self::MUSIC_ROOT . '/Monitored Only' => $this->artist(1, 'Monitored Only', self::MUSIC_ROOT . '/Monitored Only', 'a', 0),
        ];
        $titles = [$this->title(100, self::MUSIC_ROOT . '/Unknown/Album (2020)', 'no-match')];

        $trackFileClient = $this->createMock(LidarrTrackFileClient::class);
        $trackFileClient->expects(self::never())->method('getTrackFiles');

        $folderRepository = self::createStub(MediaManagerArtistFolderRepository::class);
        $folderRepository->method('findByFolders')->willReturn([]);
        $folderRepository->method('findProbedArtistIds')->willReturn([]);
        $folderRepository->method('recordNoArtist')->willReturn(Result::successWithInt(1, '', LogLevel::Debug)->withCategory('test'));
        $folderRepository->method('pruneOlderThan')->willReturn(Result::successWithInt(0, '', LogLevel::Debug)->withCategory('test'));

        $this->resolver($folderRepository, trackFileClient: $trackFileClient)
            ->resolve($this->context(), ServarrCatalog::fromItems($artistMap), $titles, false);
    }

    public function testAnEmptyProbeWritesNothingSoTheArtistIsRetriedNextRun(): void
    {
        // A fetch failure and "owns nothing" are indistinguishable here, so record neither:
        // no row means "still unknown", which is the safe state.
        $artistMap = [
            self::MUSIC_ROOT . '/Flaky' => $this->artist(1, 'Flaky', self::MUSIC_ROOT . '/Flaky', 'a', 5),
        ];
        $titles = [$this->title(100, self::MUSIC_ROOT . '/Unknown/Album (2020)', 'no-match')];

        $trackFileClient = $this->createMock(LidarrTrackFileClient::class);
        $trackFileClient->method('getTrackFiles')->willReturn([]);
        $trackFileClient->expects(self::once())->method('invalidate');

        $folderRepository = $this->createMock(MediaManagerArtistFolderRepository::class);
        $folderRepository->method('findByFolders')->willReturn([]);
        $folderRepository->method('findProbedArtistIds')->willReturn([]);
        $folderRepository->expects(self::never())->method('recordArtistFolders');
        $folderRepository->method('recordNoArtist')->willReturn(Result::successWithInt(1, '', LogLevel::Debug)->withCategory('test'));
        $folderRepository->method('pruneOlderThan')->willReturn(Result::successWithInt(0, '', LogLevel::Debug)->withCategory('test'));

        $this->resolver($folderRepository, trackFileClient: $trackFileClient)
            ->resolve($this->context(), ServarrCatalog::fromItems($artistMap), $titles, false);
    }

    public function testProbedArtistsAreEvictedFromTheTrackFileCache(): void
    {
        // A sweep can touch hundreds of artists and the client caches whole payloads.
        $artistMap = [
            self::MUSIC_ROOT . '/One' => $this->artist(1, 'One', self::MUSIC_ROOT . '/One', 'a', 5),
        ];
        $titles = [$this->title(100, self::MUSIC_ROOT . '/Unknown/Album (2020)', 'no-match')];

        $trackFileClient = $this->createMock(LidarrTrackFileClient::class);
        $trackFileClient->method('getTrackFiles')->willReturn([
            1 => ['id' => 1, 'albumId' => 5, 'path' => self::MUSIC_ROOT . '/One/Album/01.mp3'],
        ]);
        $trackFileClient->expects(self::once())->method('invalidate')->with(self::anything(), 1);

        $folderRepository = self::createStub(MediaManagerArtistFolderRepository::class);
        $folderRepository->method('findByFolders')->willReturn([]);
        $folderRepository->method('findProbedArtistIds')->willReturn([]);
        $folderRepository->method('recordArtistFolders')->willReturn(Result::successWithInt(1, '', LogLevel::Debug)->withCategory('test'));
        $folderRepository->method('recordNoArtist')->willReturn(Result::successWithInt(1, '', LogLevel::Debug)->withCategory('test'));
        $folderRepository->method('pruneOlderThan')->willReturn(Result::successWithInt(0, '', LogLevel::Debug)->withCategory('test'));

        $this->resolver($folderRepository, trackFileClient: $trackFileClient)
            ->resolve($this->context(), ServarrCatalog::fromItems($artistMap), $titles, false);
    }

    public function testArtistProbeReportsNestedProgressWithoutAdvancingTitleCounts(): void
    {
        $artistMap = [
            self::MUSIC_ROOT . '/One' => $this->artist(1, 'One', self::MUSIC_ROOT . '/One', 'a', 5),
        ];
        $titles = [$this->title(100, self::MUSIC_ROOT . '/Unknown/Album (2020)', 'no-match')];

        $trackFileClient = self::createStub(LidarrTrackFileClient::class);
        $trackFileClient->method('getTrackFiles')->willReturn([
            1 => ['id' => 1, 'albumId' => 5, 'path' => self::MUSIC_ROOT . '/One/Album/01.mp3'],
        ]);

        $progressNotes = [];
        $progress = $this->createMock(WorkProgressListener::class);
        $progress->expects(self::never())->method('advance');
        $progress->expects(self::exactly(2))
            ->method('note')
            ->willReturnCallback(static function (string $detail) use (&$progressNotes): void {
                $progressNotes[] = $detail;
            });

        $this->resolver($this->writableFolderRepository(), trackFileClient: $trackFileClient)
            ->resolve($this->context(), ServarrCatalog::fromItems($artistMap), $titles, false, $progress);

        self::assertSame([
            'probing Lidarr artist locations: 0 of 1 artists',
            'probing Lidarr artist locations: 1 of 1 artists',
        ], $progressNotes);
    }

    public function testBypassCacheIgnoresFreshRowsAndReprobes(): void
    {
        // What "Force Update" buys: an artist added to Lidarr after a negative was written
        // must not have to wait out the TTL, and an artist probed within it is probed again.
        $artistMap = [
            self::MUSIC_ROOT . '/Newly Added' => $this->artist(7, 'Newly Added', self::MUSIC_ROOT . '/Newly Added', 'a', 5),
        ];
        $titles = [$this->title(100, self::MUSIC_ROOT . '/Unknown/Album (2020)', 'no-match')];

        $trackFileClient = $this->createMock(LidarrTrackFileClient::class);
        $trackFileClient->expects(self::once())->method('getTrackFiles')->willReturn([
            1 => ['id' => 1, 'albumId' => 5, 'path' => self::MUSIC_ROOT . '/Unknown/Album (2020)/01.mp3'],
        ]);

        $folderRepository = $this->createMock(MediaManagerArtistFolderRepository::class);
        $folderRepository->expects(self::never())->method('findByFolders');
        $folderRepository->method('findProbedArtistIds')->willReturn([7 => true]);
        $folderRepository->method('recordArtistFolders')->willReturn(Result::successWithInt(1, '', LogLevel::Debug)->withCategory('test'));
        $folderRepository->method('pruneOlderThan')->willReturn(Result::successWithInt(0, '', LogLevel::Debug)->withCategory('test'));

        $resolved = $this->resolver($folderRepository, trackFileClient: $trackFileClient)
            ->resolve($this->context(), ServarrCatalog::fromItems($artistMap), $titles, true);

        self::assertSame([7], array_keys($resolved['byArtist']));
    }

    public function testACappedForceSweepProbesTheArtistsItProbedRecentlyLast(): void
    {
        // Every force pass used to probe the same first candidates, so an owner past the cap
        // was never reached and "the next sync resumes" never came true.
        $artistMap = [];
        for ($i = 1; $i <= SettingsRegistry::MEDIAMANAGER_ARTIST_FOLDER_PROBE_MAX + 1; $i++) {
            $path = self::MUSIC_ROOT . '/Artist ' . $i;
            $artistMap[$path] = $this->artist($i, 'Artist ' . $i, $path, 'mbid-' . $i, 5);
        }
        $titles = [$this->title(100, self::MUSIC_ROOT . '/Unknown Folder/Album (2020)', 'no-match')];

        /** @var array<int, true> $fresh */
        $fresh = [1 => true];
        $probedIds = [];
        $trackFileClient = self::createStub(LidarrTrackFileClient::class);
        $trackFileClient->method('getTrackFiles')->willReturnCallback(
            static function (ServarrContext $context, int $artistId) use (&$probedIds, &$fresh): array {
                $probedIds[] = $artistId;
                $fresh[$artistId] = true;
                return [1 => ['id' => 1, 'albumId' => 5, 'path' => self::MUSIC_ROOT . '/Artist ' . $artistId . '/Album/01.mp3']];
            },
        );

        // Artist 1 is fresh and the sweep reaches the other 500, so every artist ends fresh and
        // the folder none of them owns gets its negative. A force pass converges.
        $ok = Result::successWithInt(1, '', LogLevel::Debug)->withCategory('test');
        $folderRepository = $this->createMock(MediaManagerArtistFolderRepository::class);
        $folderRepository->method('findByFolders')->willReturn([]);
        $folderRepository->method('findProbedArtistIds')->willReturnCallback(
            static function () use (&$fresh): array {
                return $fresh;
            },
        );
        $folderRepository->method('recordArtistFolders')->willReturn($ok);
        $folderRepository->expects(self::once())->method('recordNoArtist')
            ->with(1, [self::MUSIC_ROOT . '/Unknown Folder'], self::anything())
            ->willReturn($ok);
        $folderRepository->method('pruneOlderThan')->willReturn($ok);

        $resolver = $this->resolver($folderRepository, trackFileClient: $trackFileClient);
        $resolver->resolve($this->context(), ServarrCatalog::fromItems($artistMap), $titles, true);
        $resolver->settleUnanswered($this->context(), ServarrCatalog::fromItems($artistMap), $titles, []);

        self::assertCount(SettingsRegistry::MEDIAMANAGER_ARTIST_FOLDER_PROBE_MAX, $probedIds);
        self::assertNotContains(1, $probedIds);
        self::assertContains(SettingsRegistry::MEDIAMANAGER_ARTIST_FOLDER_PROBE_MAX + 1, $probedIds);
    }

    public function testACappedForceSweepAnswersAFolderItDidNotReachFromTheCache(): void
    {
        // The artist that owns the folder is past the cap, so only an earlier probe knows it.
        $artistMap = [];
        for ($i = 1; $i <= SettingsRegistry::MEDIAMANAGER_ARTIST_FOLDER_PROBE_MAX + 1; $i++) {
            $path = self::MUSIC_ROOT . '/Artist ' . $i;
            $artistMap[$path] = $this->artist($i, 'Artist ' . $i, $path, 'mbid-' . $i, 5);
        }
        $owner = SettingsRegistry::MEDIAMANAGER_ARTIST_FOLDER_PROBE_MAX + 1;
        $folder = self::MUSIC_ROOT . '/Artist ' . $owner . ' with Guest';
        $titles = [$this->title(100, $folder . '/Album (2020)', 'no-match')];

        $trackFileClient = self::createStub(LidarrTrackFileClient::class);
        $trackFileClient->method('getTrackFiles')->willReturn([]);

        $folderRepository = $this->createMock(MediaManagerArtistFolderRepository::class);
        $folderRepository->method('findProbedArtistIds')->willReturn([$owner => true]);
        $folderRepository->expects(self::once())->method('findByFolders')
            ->with(1, [$folder], self::anything())
            ->willReturn([$folder => [$owner]]);
        $folderRepository->expects(self::never())->method('recordNoArtist');
        $folderRepository->method('pruneOlderThan')
            ->willReturn(Result::successWithInt(0, '', LogLevel::Debug)->withCategory('test'));

        $resolved = $this->resolver($folderRepository, trackFileClient: $trackFileClient)
            ->resolve($this->context(), ServarrCatalog::fromItems($artistMap), $titles, true);

        self::assertSame([$owner], array_keys($resolved['byArtist']));
        self::assertSame([], $resolved['unresolvedTitleIds']);
    }

    public function testACachedArtistTheBulkMapNoLongerCarriesLeavesItsTitlesUnplaced(): void
    {
        // Removed from Lidarr since the probe: the cached row still names it, but there is no
        // artist item to walk. Its titles must be reported unplaced, not silently dropped.
        $artistMap = [];
        $titles = [$this->title(100, self::MUSIC_ROOT . '/Orphaned/Album (2020)', 'gone')];

        $folderRepository = self::createStub(MediaManagerArtistFolderRepository::class);
        $folderRepository->method('findByFolders')->willReturn([self::MUSIC_ROOT . '/Orphaned' => [999]]);

        $resolved = $this->resolver($folderRepository)->resolve($this->context(), ServarrCatalog::fromItems($artistMap), $titles, false);

        self::assertSame([], $resolved['byArtist']);
        self::assertSame([100], $resolved['unresolvedTitleIds']);
    }

    // The probe gate: discovery belongs to Scan & Update

    public function testAPlainPassNeverReprobesAnArtistWithAFreshProbe(): void
    {
        // The regression this pins. A plain library scan re-picked every title that had
        // ever failed to sync, and each run paid a 500-call trackfile sweep at ~0.4 s a call
        // to conclude the same "still unplaced" as the run before. An artist that answered
        // within the TTL is not asked again by a plain pass.
        $artistMap = [
            self::MUSIC_ROOT . '/千住明' => $this->artist(2842, '千住明', self::MUSIC_ROOT . '/千住明', 'lidarr-mbid', 31),
        ];
        $titles = [$this->title(100, self::MUSIC_ROOT . '/Akira Senju/OST 3 (2010)', 'picard-mbid')];

        $trackFileClient = $this->createMock(LidarrTrackFileClient::class);
        $trackFileClient->expects(self::never())->method('getTrackFiles');

        $folderRepository = $this->createMock(MediaManagerArtistFolderRepository::class);
        $folderRepository->method('findByFolders')->willReturn([]);
        $folderRepository->method('findProbedArtistIds')->willReturn([2842 => true]);
        $folderRepository->expects(self::never())->method('recordArtistFolders');
        // resolve() never writes a negative. The settle step after the walk does.
        $folderRepository->expects(self::never())->method('recordNoArtist');

        $resolved = $this->resolver($folderRepository, trackFileClient: $trackFileClient)
            ->resolve($this->context(), ServarrCatalog::fromItems($artistMap), $titles, false);

        self::assertSame([], $resolved['byArtist']);
        self::assertSame([100], $resolved['unresolvedTitleIds']);
        self::assertSame([100], $resolved['unansweredTitleIds'], 'no probe answered its folder yet');
    }

    /**
     * The first production scan placed 2,587 fewer albums than the library it replaced,
     * because no pass of it could probe. A plain pass probes its gaps on a cold cache, and
     * the settle step writes the negatives the full sweep earned.
     */
    public function testAPlainPassProbesOnAColdCache(): void
    {
        $artistMap = [
            self::MUSIC_ROOT . '/千住明' => $this->artist(2842, '千住明', self::MUSIC_ROOT . '/千住明', 'lidarr-mbid', 31),
        ];
        $titles = [
            $this->title(100, self::MUSIC_ROOT . '/Akira Senju/OST 3 (2010)', 'picard-mbid'),
            $this->title(101, self::MUSIC_ROOT . '/Not In Lidarr/Album (2020)', 'unknown'),
        ];

        $trackFileClient = $this->createMock(LidarrTrackFileClient::class);
        $trackFileClient->expects(self::once())->method('getTrackFiles')
            ->willReturn([1 => ['id' => 1, 'albumId' => 5, 'path' => self::MUSIC_ROOT . '/Akira Senju/OST 3 (2010)/01.flac']]);

        $ok = Result::successWithInt(1, '', LogLevel::Debug)->withCategory('test');
        $folderRepository = $this->createMock(MediaManagerArtistFolderRepository::class);
        $folderRepository->method('findByFolders')->willReturn([]);
        $folderRepository->method('findProbedArtistIds')->willReturnOnConsecutiveCalls([], [2842 => true]);
        $folderRepository->method('recordArtistFolders')->willReturn($ok);
        $folderRepository->expects(self::once())->method('recordNoArtist')
            ->with(1, [self::MUSIC_ROOT . '/Not In Lidarr'], self::anything())
            ->willReturn($ok);
        $folderRepository->method('pruneOlderThan')->willReturn($ok);

        $resolver = $this->resolver($folderRepository, trackFileClient: $trackFileClient);
        $resolved = $resolver->resolve($this->context(), ServarrCatalog::fromItems($artistMap), $titles, false);

        self::assertSame([2842], array_keys($resolved['byArtist']));
        self::assertSame([101], $resolved['unresolvedTitleIds']);
        self::assertSame([101], $resolved['unansweredTitleIds']);
        self::assertSame(
            [101],
            $resolver->settleUnanswered($this->context(), ServarrCatalog::fromItems($artistMap), [$titles[1]], [2842 => true]),
            'the full sweep answered the other folder',
        );
    }

    /** A plain pass probes the artists without a fresh probe, and only those. */
    public function testAPlainPassProbesOnlyTheArtistsWithoutAFreshProbe(): void
    {
        $artistMap = [
            self::MUSIC_ROOT . '/Done' => $this->artist(1, 'Done', self::MUSIC_ROOT . '/Done', 'a', 5),
            self::MUSIC_ROOT . '/Todo' => $this->artist(2, 'Todo', self::MUSIC_ROOT . '/Todo', 'b', 5),
        ];
        $titles = [$this->title(100, self::MUSIC_ROOT . '/Unknown/Album (2020)', 'no-match')];

        $trackFileClient = $this->createMock(LidarrTrackFileClient::class);
        $trackFileClient->expects(self::once())->method('getTrackFiles')
            ->with(self::anything(), 2)
            ->willReturn([1 => ['id' => 1, 'albumId' => 5, 'path' => self::MUSIC_ROOT . '/Unknown/Album (2020)/01.mp3']]);

        $folderRepository = $this->writableFolderRepository([1 => true]);

        $resolved = $this->resolver($folderRepository, trackFileClient: $trackFileClient)
            ->resolve($this->context(), ServarrCatalog::fromItems($artistMap), $titles, false);

        self::assertSame([2], array_keys($resolved['byArtist']));
    }

    /**
     * One new folder T1 and T2 cannot place is probed in the scan that finds it, whatever
     * the number of artists without a fresh probe.
     */
    public function testAPlainPassProbesEveryArtistWithoutAFreshProbeForOneNewFolder(): void
    {
        $artistMap = [];
        for ($i = 1; $i <= 26; $i++) {
            $path = self::MUSIC_ROOT . '/Artist ' . $i;
            $artistMap[$path] = $this->artist($i, 'Artist ' . $i, $path, 'mbid-' . $i, 5);
        }
        $titles = [$this->title(100, self::MUSIC_ROOT . '/New Band/Debut (2026)', 'no-match')];

        $trackFileClient = $this->createMock(LidarrTrackFileClient::class);
        $trackFileClient->expects(self::exactly(26))->method('getTrackFiles')->willReturnCallback(
            static fn(ServarrContext $context, int $artistId): array => $artistId === 26
                ? [1 => ['id' => 1, 'albumId' => 5, 'path' => self::MUSIC_ROOT . '/New Band/Debut (2026)/01.flac']]
                : [1 => ['id' => 1, 'albumId' => 5, 'path' => self::MUSIC_ROOT . '/Artist ' . $artistId . '/Album/01.flac']],
        );
        $folderRepository = $this->writableFolderRepository([999 => true]);

        $resolved = $this->resolver($folderRepository, trackFileClient: $trackFileClient)
            ->resolve($this->context(), ServarrCatalog::fromItems($artistMap), $titles, false);

        self::assertSame([26], array_keys($resolved['byArtist']));
        self::assertSame([], $resolved['unansweredTitleIds']);
    }

    /**
     * A plain pass has no cap, because a first fill spread over several scans leaves a new
     * album waiting. Every artist without a fresh probe is probed in one pass.
     */
    public function testAPlainPassProbesPastTheForceCapSoOneScanPlacesItsAlbums(): void
    {
        $artistMap = [];
        $artists = SettingsRegistry::MEDIAMANAGER_ARTIST_FOLDER_PROBE_MAX + 1;
        for ($i = 1; $i <= $artists; $i++) {
            $path = self::MUSIC_ROOT . '/Artist ' . $i;
            $artistMap[$path] = $this->artist($i, 'Artist ' . $i, $path, 'mbid-' . $i, 5);
        }
        $titles = [$this->title(100, self::MUSIC_ROOT . '/Unknown/Album (2020)', 'no-match')];

        $trackFileClient = $this->createMock(LidarrTrackFileClient::class);
        $trackFileClient->expects(self::exactly($artists))->method('getTrackFiles')->willReturnCallback(
            static fn(ServarrContext $context, int $artistId): array => $artistId === $artists
                ? [1 => ['id' => 1, 'albumId' => 5, 'path' => self::MUSIC_ROOT . '/Unknown/Album (2020)/01.flac']]
                : [],
        );
        $folderRepository = $this->writableFolderRepository();

        $resolved = $this->resolver($folderRepository, trackFileClient: $trackFileClient)
            ->resolve($this->context(), ServarrCatalog::fromItems($artistMap), $titles, false);

        self::assertSame([$artists], array_keys($resolved['byArtist']), 'the last artist owns the folder');
    }

    /**
     * When every artist was probed within the TTL, the cache's silence about a folder is an
     * answer: no artist owns it. A plain pass makes no call, and the settle step writes that
     * negative.
     */
    public function testAPlainPassWithEveryArtistFreshAnswersWithoutACall(): void
    {
        $artistMap = [
            self::MUSIC_ROOT . '/Someone' => $this->artist(1, 'Someone', self::MUSIC_ROOT . '/Someone', 'x', 10),
        ];
        $titles = [$this->title(100, self::MUSIC_ROOT . '/Not In Lidarr/Album (2020)', 'unknown')];

        $trackFileClient = $this->createMock(LidarrTrackFileClient::class);
        $trackFileClient->expects(self::never())->method('getTrackFiles');
        $ok = Result::successWithInt(1, '', LogLevel::Debug)->withCategory('test');
        $folderRepository = $this->createMock(MediaManagerArtistFolderRepository::class);
        $folderRepository->method('findByFolders')->willReturn([]);
        $folderRepository->method('findProbedArtistIds')->willReturn([1 => true]);
        $folderRepository->expects(self::once())->method('recordNoArtist')
            ->with(1, [self::MUSIC_ROOT . '/Not In Lidarr'], self::anything())
            ->willReturn($ok);
        $folderRepository->method('pruneOlderThan')->willReturn($ok);

        $resolver = $this->resolver($folderRepository, trackFileClient: $trackFileClient);
        $resolved = $resolver->resolve($this->context(), ServarrCatalog::fromItems($artistMap), $titles, false);

        self::assertSame([100], $resolved['unresolvedTitleIds']);
        self::assertSame([100], $resolver->settleUnanswered($this->context(), ServarrCatalog::fromItems($artistMap), $titles, []));
    }

    public function testAPlainScanStillAnswersFromTheProbeCache(): void
    {
        // The gate must cost nothing in the steady state: an album by an artist a previous
        // Scan & Update already placed still resolves, with no API call.
        $artistMap = [
            self::MUSIC_ROOT . '/千住明' => $this->artist(2842, '千住明', self::MUSIC_ROOT . '/千住明', 'lidarr-mbid', 31),
        ];
        $titles = [$this->title(100, self::MUSIC_ROOT . '/Akira Senju/OST 4 (2011)', 'picard-mbid')];

        $trackFileClient = $this->createMock(LidarrTrackFileClient::class);
        $trackFileClient->expects(self::never())->method('getTrackFiles');

        $folderRepository = self::createStub(MediaManagerArtistFolderRepository::class);
        $folderRepository->method('findByFolders')
            ->willReturn([self::MUSIC_ROOT . '/Akira Senju' => [2842]]);

        $resolved = $this->resolver($folderRepository, trackFileClient: $trackFileClient)
            ->resolve($this->context(), ServarrCatalog::fromItems($artistMap), $titles, false);

        self::assertSame([2842], array_keys($resolved['byArtist']));
        self::assertSame([], $resolved['unresolvedTitleIds']);
    }

    /**
     * A title nominated under two artists the bulk map no longer carries is ONE unplaced
     * title. The list is what the caller accounts unplaced titles by; a duplicate inflates
     * every "N titles could not be placed" figure the sync reports, per extra candidate.
     */
    public function testATitleUnplaceableUnderSeveralCachedArtistsIsReportedOnce(): void
    {
        $artistMap = [];
        $titles = [$this->title(100, self::MUSIC_ROOT . '/Orphaned/Album (2020)', 'gone')];

        $folderRepository = self::createStub(MediaManagerArtistFolderRepository::class);
        $folderRepository->method('findByFolders')->willReturn([self::MUSIC_ROOT . '/Orphaned' => [998, 999]]);

        $resolved = $this->resolver($folderRepository)->resolve($this->context(), ServarrCatalog::fromItems($artistMap), $titles, false);

        self::assertSame([], $resolved['byArtist']);
        self::assertSame([100], $resolved['unresolvedTitleIds']);
    }

    /**
     * The folder cache is keyed by connection id, so a connection that has no row of its own
     * yet cannot use it, and must not probe either, since there is nowhere to record what
     * it learns and the whole sweep would be paid again next run.
     */
    public function testAConnectionWithNoDatabaseIdentityNeitherReadsTheCacheNorProbes(): void
    {
        $artistMap = [self::MUSIC_ROOT . '/Someone' => $this->artist(1, 'Someone', self::MUSIC_ROOT . '/Someone')];
        $titles = [$this->title(100, self::MUSIC_ROOT . '/Unplaced/Album (2020)')];

        $trackFileClient = $this->createMock(LidarrTrackFileClient::class);
        $trackFileClient->expects(self::never())->method('getTrackFiles');
        $folderRepository = $this->createMock(MediaManagerArtistFolderRepository::class);
        $folderRepository->expects(self::never())->method('findByFolders');

        $meta = ServarrTypeMeta::forType('lidarr');
        self::assertNotNull($meta);
        $unidentified = new ServarrContext($meta, self::MUSIC_ROOT, 'http://lidarr.test', 'api-key', 0, 'Lidarr');

        $resolved = $this->resolver($folderRepository, trackFileClient: $trackFileClient)
            ->resolve($unidentified, ServarrCatalog::fromItems($artistMap), $titles, false);

        self::assertSame([], $resolved['byArtist']);
        self::assertSame([100], $resolved['unresolvedTitleIds']);
    }

    // The walk records what it reads, so T3 asks only the other artists

    /**
     * An artist T1 or T2 nominated is walked, and the walk sends the probe's request and
     * records its folders. T3 never asks it again, so a first scan probes only the artists
     * the walk does not read.
     */
    public function testAnArtistTheWalkReadsIsNeverProbed(): void
    {
        $artistMap = [
            self::MUSIC_ROOT . '/Known' => $this->artist(1, 'Known', self::MUSIC_ROOT . '/Known', 'known-mbid', 5),
            self::MUSIC_ROOT . '/Other' => $this->artist(2, 'Other', self::MUSIC_ROOT . '/Other', 'other-mbid', 5),
        ];
        $titles = [
            $this->title(100, self::MUSIC_ROOT . '/Known/Album (2020)'),
            $this->title(101, self::MUSIC_ROOT . '/Elsewhere/Album (2021)', 'no-match'),
        ];

        $probed = [];
        $trackFileClient = $this->createMock(LidarrTrackFileClient::class);
        $trackFileClient->expects(self::once())->method('getTrackFiles')->willReturnCallback(
            static function (ServarrContext $context, int $artistId) use (&$probed): array {
                $probed[] = $artistId;
                return [];
            },
        );

        $resolved = $this->resolver($this->writableFolderRepository(), trackFileClient: $trackFileClient)
            ->resolve($this->context(), ServarrCatalog::fromItems($artistMap), $titles, false);

        self::assertSame([2], $probed, 'artist 1 is walked, so only artist 2 is probed');
        self::assertSame([1], array_keys($resolved['byArtist']));
        self::assertSame([101], $resolved['unansweredTitleIds']);
    }

    /** The walk records each folder in the local vocabulary, as a probe does. */
    public function testAWalkedArtistsFoldersAreRecordedInTheLocalVocabulary(): void
    {
        $mapper = new PathMapper([['remote' => '/data/music', 'local' => self::MUSIC_ROOT]]);

        $folderRepository = $this->createMock(MediaManagerArtistFolderRepository::class);
        $folderRepository->expects(self::once())->method('recordArtistFolders')
            ->with(1, 7, [self::MUSIC_ROOT . '/Artist', self::MUSIC_ROOT . '/Artist feat. Guest'], self::anything())
            ->willReturn(Result::successWithInt(2, '', LogLevel::Debug)->withCategory('test'));

        $this->resolver($folderRepository)->recordWalkedArtist($this->context(), 7, [
            1 => ['id' => 1, 'path' => '/data/music/Artist/Album/01.flac'],
            2 => ['id' => 2, 'path' => '/data/music/Artist/Album/02.flac'],
            3 => ['id' => 3, 'path' => '/data/music/Artist feat. Guest/Single/01.flac'],
        ], $mapper);
    }

    /** A walk that read no file records nothing, because no row means still unknown. */
    public function testAWalkWithNoTrackFilesRecordsNothing(): void
    {
        $folderRepository = $this->createMock(MediaManagerArtistFolderRepository::class);
        $folderRepository->expects(self::never())->method('recordArtistFolders');

        $this->resolver($folderRepository)->recordWalkedArtist($this->context(), 7, []);
    }

    // Settling what the walk did not write

    /**
     * A folder a walked artist owns, holding an album none of that artist's track files
     * reached, is an answer: Lidarr holds no file for the album.
     */
    public function testATitleInAFolderOnlyWalkedArtistsOwnIsAnswered(): void
    {
        $artistMap = [self::MUSIC_ROOT . '/Known' => $this->artist(1, 'Known', self::MUSIC_ROOT . '/Known', 'x', 5)];
        $titles = [$this->title(100, self::MUSIC_ROOT . '/Known feat. Guest/Bootleg (2020)')];

        $folderRepository = $this->createMock(MediaManagerArtistFolderRepository::class);
        $folderRepository->method('findByFolders')->willReturn([self::MUSIC_ROOT . '/Known feat. Guest' => [1]]);
        $folderRepository->expects(self::never())->method('recordNoArtist');

        self::assertSame([100], $this->resolver($folderRepository)->settleUnanswered($this->context(), ServarrCatalog::fromItems($artistMap), $titles, [1 => true]));
    }

    /** An owner the walk did not read may hold the album, so the title stays unanswered. */
    public function testATitleInAFolderAnUnwalkedArtistOwnsStaysUnanswered(): void
    {
        $artistMap = [
            self::MUSIC_ROOT . '/Known' => $this->artist(1, 'Known', self::MUSIC_ROOT . '/Known', 'x', 5),
            self::MUSIC_ROOT . '/Guest' => $this->artist(2, 'Guest', self::MUSIC_ROOT . '/Guest', 'y', 5),
        ];
        $titles = [$this->title(100, self::MUSIC_ROOT . '/Known feat. Guest/Bootleg (2020)')];

        $folderRepository = $this->createMock(MediaManagerArtistFolderRepository::class);
        $folderRepository->method('findByFolders')->willReturn([self::MUSIC_ROOT . '/Known feat. Guest' => [1, 2]]);
        $folderRepository->expects(self::never())->method('recordNoArtist');

        self::assertSame([], $this->resolver($folderRepository)->settleUnanswered($this->context(), ServarrCatalog::fromItems($artistMap), $titles, [1 => true]));
    }

    /**
     * An artist with files that holds no fresh probe and was not walked may own the folder,
     * so no negative is earned and the next scan asks again.
     */
    public function testNoNegativeIsWrittenWhileAnArtistWithFilesIsUnanswered(): void
    {
        $artistMap = [
            self::MUSIC_ROOT . '/Walked' => $this->artist(1, 'Walked', self::MUSIC_ROOT . '/Walked', 'x', 5),
            self::MUSIC_ROOT . '/Failed' => $this->artist(2, 'Failed', self::MUSIC_ROOT . '/Failed', 'y', 5),
        ];
        $titles = [$this->title(100, self::MUSIC_ROOT . '/Not In Lidarr/Album (2020)')];

        $folderRepository = $this->createMock(MediaManagerArtistFolderRepository::class);
        $folderRepository->method('findByFolders')->willReturn([]);
        $folderRepository->method('findProbedArtistIds')->willReturn([]);
        $folderRepository->expects(self::never())->method('recordNoArtist');

        self::assertSame([], $this->resolver($folderRepository)->settleUnanswered($this->context(), ServarrCatalog::fromItems($artistMap), $titles, [1 => true]));
    }

    /**
     * A walk that read an artist without a failure is an answer for that artist even when it
     * owned no file, so it does not hold the negative back.
     */
    public function testAWalkedArtistCountsAsAnsweredForTheNegative(): void
    {
        $artistMap = [
            self::MUSIC_ROOT . '/Walked' => $this->artist(1, 'Walked', self::MUSIC_ROOT . '/Walked', 'x', 5),
            self::MUSIC_ROOT . '/Probed' => $this->artist(2, 'Probed', self::MUSIC_ROOT . '/Probed', 'y', 5),
            self::MUSIC_ROOT . '/Empty'  => $this->artist(3, 'Empty', self::MUSIC_ROOT . '/Empty', 'z', 0),
        ];
        $titles = [$this->title(100, self::MUSIC_ROOT . '/Not In Lidarr/Album (2020)')];

        $ok = Result::successWithInt(1, '', LogLevel::Debug)->withCategory('test');
        $folderRepository = $this->createMock(MediaManagerArtistFolderRepository::class);
        $folderRepository->method('findByFolders')->willReturn([]);
        $folderRepository->method('findProbedArtistIds')->willReturn([2 => true]);
        $folderRepository->expects(self::once())->method('recordNoArtist')
            ->with(1, [self::MUSIC_ROOT . '/Not In Lidarr'], self::anything())
            ->willReturn($ok);
        $folderRepository->method('pruneOlderThan')->willReturn($ok);

        self::assertSame([100], $this->resolver($folderRepository)->settleUnanswered($this->context(), ServarrCatalog::fromItems($artistMap), $titles, [1 => true]));
    }

    /** A negative that failed to write answers nothing, so the next scan asks again. */
    public function testANegativeThatFailedToWriteAnswersNothing(): void
    {
        $artistMap = [self::MUSIC_ROOT . '/Someone' => $this->artist(1, 'Someone', self::MUSIC_ROOT . '/Someone', 'x', 5)];
        $titles = [$this->title(100, self::MUSIC_ROOT . '/Not In Lidarr/Album (2020)')];

        $folderRepository = self::createStub(MediaManagerArtistFolderRepository::class);
        $folderRepository->method('findByFolders')->willReturn([]);
        $folderRepository->method('findProbedArtistIds')->willReturn([1 => true]);
        $folderRepository->method('recordNoArtist')->willReturn(Result::databaseFailure('disk full'));
        $folderRepository->method('pruneOlderThan')->willReturn(Result::successWithInt(0, '', LogLevel::Debug)->withCategory('test'));

        self::assertSame([], $this->resolver($folderRepository)->settleUnanswered($this->context(), ServarrCatalog::fromItems($artistMap), $titles, []));
    }

    // The release group tier

    /**
     * Lidarr's album lookup takes a MusicBrainz release group id and names the artist in one
     * request, so a new album places without probing every artist.
     */
    public function testTheReleaseGroupTierPlacesATitleWithoutAProbe(): void
    {
        $artistMap = [];
        for ($i = 1; $i <= 5; $i++) {
            $path = self::MUSIC_ROOT . '/Artist ' . $i;
            $artistMap[$path] = $this->artist($i, 'Artist ' . $i, $path, 'mbid-' . $i, 5);
        }
        $titles = [$this->title(100, self::MUSIC_ROOT . '/New Band/Debut (2026)', 'no-match', 'RG-1')];

        $trackFileClient = $this->createMock(LidarrTrackFileClient::class);
        $trackFileClient->expects(self::never())->method('getTrackFiles');
        $albumClient = $this->createMock(LidarrAlbumClient::class);
        $albumClient->expects(self::once())->method('getAlbumsByReleaseGroupIds')
            ->with(self::anything(), ['rg-1'])
            ->willReturn(['rg-1' => [['id' => 9, 'artistId' => 4, 'foreignAlbumId' => 'rg-1']]]);

        $resolved = $this->resolver($this->writableFolderRepository(), trackFileClient: $trackFileClient, albumClient: $albumClient)
            ->resolve($this->context(), ServarrCatalog::fromItems($artistMap), $titles, false);

        self::assertSame([4], array_keys($resolved['byArtist']));
        self::assertSame([], $resolved['unansweredTitleIds']);
    }

    /** A title without a release group id leaves T3 to run anyway, so no lookup is sent. */
    public function testTheReleaseGroupTierStaysOffWhenATitleLacksAnId(): void
    {
        $artistMap = [self::MUSIC_ROOT . '/Artist' => $this->artist(1, 'Artist', self::MUSIC_ROOT . '/Artist', 'x', 5)];
        $titles = [
            $this->title(100, self::MUSIC_ROOT . '/New Band/Debut (2026)', 'no-match', 'rg-1'),
            $this->title(101, self::MUSIC_ROOT . '/Untagged/Album (2026)', 'no-match'),
        ];

        $trackFileClient = $this->createMock(LidarrTrackFileClient::class);
        $trackFileClient->expects(self::once())->method('getTrackFiles')->willReturn([]);
        $albumClient = $this->createMock(LidarrAlbumClient::class);
        $albumClient->expects(self::never())->method('getAlbumsByReleaseGroupIds');

        $this->resolver($this->writableFolderRepository(), trackFileClient: $trackFileClient, albumClient: $albumClient)
            ->resolve($this->context(), ServarrCatalog::fromItems($artistMap), $titles, false);
    }

    /** More lookups than the probe would send cost more, so the probe runs instead. */
    public function testTheReleaseGroupTierStaysOffWhenItCostsMoreThanTheProbe(): void
    {
        $artistMap = [self::MUSIC_ROOT . '/Artist' => $this->artist(1, 'Artist', self::MUSIC_ROOT . '/Artist', 'x', 5)];
        $titles = [
            $this->title(100, self::MUSIC_ROOT . '/New Band/Debut (2026)', 'no-match', 'rg-1'),
            $this->title(101, self::MUSIC_ROOT . '/New Band/Second (2027)', 'no-match', 'rg-2'),
        ];

        $trackFileClient = $this->createMock(LidarrTrackFileClient::class);
        $trackFileClient->expects(self::once())->method('getTrackFiles')->willReturn([]);
        $albumClient = $this->createMock(LidarrAlbumClient::class);
        $albumClient->expects(self::never())->method('getAlbumsByReleaseGroupIds');

        $this->resolver($this->writableFolderRepository(), trackFileClient: $trackFileClient, albumClient: $albumClient)
            ->resolve($this->context(), ServarrCatalog::fromItems($artistMap), $titles, false);
    }

    /**
     * An empty lookup is no answer, because Lidarr may file the same tracks under another
     * release group, so the probe still asks about the folder.
     */
    public function testAnEmptyReleaseGroupLookupFallsThroughToTheProbe(): void
    {
        $artistMap = [];
        for ($i = 1; $i <= 3; $i++) {
            $path = self::MUSIC_ROOT . '/Artist ' . $i;
            $artistMap[$path] = $this->artist($i, 'Artist ' . $i, $path, 'mbid-' . $i, 5);
        }
        $titles = [$this->title(100, self::MUSIC_ROOT . '/New Band/Debut (2026)', 'no-match', 'rg-1')];

        $trackFileClient = $this->createMock(LidarrTrackFileClient::class);
        $trackFileClient->expects(self::exactly(3))->method('getTrackFiles')->willReturnCallback(
            static fn(ServarrContext $context, int $artistId): array => $artistId === 3
                ? [1 => ['id' => 1, 'albumId' => 5, 'path' => self::MUSIC_ROOT . '/New Band/Debut (2026)/01.flac']]
                : [],
        );
        $albumClient = self::createStub(LidarrAlbumClient::class);
        $albumClient->method('getAlbumsByReleaseGroupIds')->willReturn(['rg-1' => []]);

        $resolved = $this->resolver($this->writableFolderRepository(), trackFileClient: $trackFileClient, albumClient: $albumClient)
            ->resolve($this->context(), ServarrCatalog::fromItems($artistMap), $titles, false);

        self::assertSame([3], array_keys($resolved['byArtist']));
    }

    /** An album filed under an artist the bulk map does not carry nominates nothing. */
    public function testAReleaseGroupLookupNamingAnUnknownArtistNominatesNothing(): void
    {
        $artistMap = [];
        for ($i = 1; $i <= 2; $i++) {
            $path = self::MUSIC_ROOT . '/Artist ' . $i;
            $artistMap[$path] = $this->artist($i, 'Artist ' . $i, $path, 'mbid-' . $i, 5);
        }
        $titles = [$this->title(100, self::MUSIC_ROOT . '/New Band/Debut (2026)', 'no-match', 'rg-1')];

        $trackFileClient = $this->createMock(LidarrTrackFileClient::class);
        $trackFileClient->expects(self::exactly(2))->method('getTrackFiles')->willReturn([]);
        $albumClient = self::createStub(LidarrAlbumClient::class);
        $albumClient->method('getAlbumsByReleaseGroupIds')->willReturn(['rg-1' => [['id' => 9, 'artistId' => 77]]]);

        $resolved = $this->resolver($this->writableFolderRepository(), trackFileClient: $trackFileClient, albumClient: $albumClient)
            ->resolve($this->context(), ServarrCatalog::fromItems($artistMap), $titles, false);

        self::assertSame([], $resolved['byArtist']);
        self::assertSame([100], $resolved['unansweredTitleIds']);
    }

    // Helpers

    /**
     * A folder-repository mock whose writes all succeed. For tests whose subject is the
     * resolution outcome rather than which rows got written.
     */
    /** @param array<int, true> $probedArtistIds The artists probed within the TTL. */
    private function writableFolderRepository(array $probedArtistIds = []): MediaManagerArtistFolderRepository
    {
        $ok = Result::successWithInt(1, '', LogLevel::Debug)->withCategory('test');

        $repository = self::createStub(MediaManagerArtistFolderRepository::class);
        $repository->method('findByFolders')->willReturn([]);
        $repository->method('findProbedArtistIds')->willReturn($probedArtistIds);
        $repository->method('recordArtistFolders')->willReturn($ok);
        $repository->method('recordNoArtist')->willReturn($ok);
        $repository->method('pruneOlderThan')->willReturn($ok);

        return $repository;
    }

    private function resolver(
        ?MediaManagerArtistFolderRepository $folderRepository = null,
        ?MediaManagerSatelliteRepository        $mediaRepository = null,
        ?LidarrTrackFileClient         $trackFileClient = null,
        ?LidarrAlbumClient             $albumClient = null,
    ): LidarrArtistResolver {
        $logger = self::createStub(LoggerInterface::class);

        $transaction = self::createStub(MediaWriteTransaction::class);
        $transaction->method('run')->willReturnCallback(static fn(callable $op): mixed => $op());

        return new LidarrArtistResolver(
            $folderRepository ?? self::createStub(MediaManagerArtistFolderRepository::class),
            $mediaRepository ?? self::createStub(MediaManagerSatelliteRepository::class),
            $trackFileClient ?? self::createStub(LidarrTrackFileClient::class),
            $transaction,
            new ResultHandler($logger),
            $logger,
            $albumClient ?? self::createStub(LidarrAlbumClient::class),
        );
    }

    private function context(): ServarrContext
    {
        $meta = ServarrTypeMeta::forType('lidarr');
        self::assertNotNull($meta);

        return new ServarrContext($meta, self::MUSIC_ROOT, 'http://lidarr.test', 'api-key', 1, 'Lidarr');
    }

    /** @return array<string, mixed> */
    private function artist(int $id, string $name, string $path, string $mbid = '', int $trackFileCount = 1): array
    {
        return [
            'id'              => $id,
            'artistName'      => $name,
            'path'            => $path,
            'foreignArtistId' => $mbid,
            'statistics'      => ['trackFileCount' => $trackFileCount, 'totalTrackCount' => $trackFileCount],
        ];
    }

    /**
     * A complete MediaTitleRow. The resolver reads only the id, the path and the two MusicBrainz ids,
     * but it hands the rows straight back to the caller, so the fixture has to be the real
     * shape rather than the three fields under test.
     *
     * @return array{
     * id: int, title_path: string, connection_id: int|null, remote_id: string|null,
     * tags: string|null, title: string|null, release_date: string|null,
     * release_year: int|null, original_language: string|null, status: string|null,
     * duration: float|null, tvdb_id: int|null, tmdb_id: int|null, imdb_id: string|null,
 * tvmaze_id: int|null,
     * slug: string|null, certification: string|null, genres: string|null,
     * remote_updated_at: string|null, musicbrainz_artist_id: string|null,
     * musicbrainz_release_group_id: string|null
     * }
     */
    private function title(int $id, string $titlePath, string $mbid = '', ?string $releaseGroupId = null): array
    {
        return [
            'id'                    => $id,
            'title_path'            => $titlePath,
            'musicbrainz_artist_id' => $mbid,
            'musicbrainz_release_group_id' => $releaseGroupId,
            'connection_id'         => null,
            'remote_id'             => null,
            'tags'                  => null,
            'title'                 => null,
            'release_date'          => null,
            'release_year'          => null,
            'original_language'     => null,
            'status'                => null,
            'duration'              => null,
            'tvdb_id'               => null,
            'tmdb_id'               => null,
            'imdb_id'               => null,
            'tvmaze_id'             => null,
            'slug'                  => null,
            'certification'         => null,
            'genres'                => null,
            'remote_updated_at'     => null,
        ];
    }

    /** Cached answers preserve multiple artist buckets after a missing owner. */
    public function testCachedFoldersReturnFullArtistBucketsAfterMissingOwners(): void
    {
        $repository = self::createStub(MediaManagerArtistFolderRepository::class);
        $repository->method('findByFolders')->willReturn(['/Music/Missing' => [999], '/Music/A' => [1], '/Music/B' => [2]]);
        $artists = ['/other/A' => $this->artist(1, 'A', '/other/A'), '/other/B' => $this->artist(2, 'B', '/other/B')];
        $first = $this->title(10, '/Music/A/Album');
        $second = $this->title(11, '/Music/B/Album');
        $resolved = $this->resolver($repository)->resolve($this->context(), ServarrCatalog::fromItems($artists), [$this->title(12, '/Music/Missing/Album'), $first, $second], false);
        self::assertSame([
            'byArtist' => [1 => ['artist' => $artists['/other/A'], 'titles' => [$first]], 2 => ['artist' => $artists['/other/B'], 'titles' => [$second]]],
            'unresolvedTitleIds' => [12],
            // Cached under an artist Lidarr no longer has, so no answer stands for it.
            'unansweredTitleIds' => [12],
        ], $resolved);
    }

    /** Unknown titles do not end the batch and unresolved ids form a list. */
    public function testUnknownFoldersDoNotHideLaterResolvedTitles(): void
    {
        $artist = $this->artist(1, 'A', '/Music/A');
        $title = $this->title(11, '/Music/A/Album');
        $resolved = $this->resolver()->resolve($this->context(), ServarrCatalog::fromItems(['/Music/A' => $artist]), [
            $this->title(10, '/Music/Unknown/Album'), $title, $this->title(12, ''),
        ], false);
        self::assertSame([
            'byArtist' => [1 => ['artist' => $artist, 'titles' => [$title]]],
            'unresolvedTitleIds' => [12, 10],
            // A title with no path has no folder to ask about.
            'unansweredTitleIds' => [10],
        ], $resolved);
    }

    /** A capped force probe requests path mismatches before artists with known folders. */
    public function testCappedProbePrioritizesPathMismatches(): void
    {
        $cap = SettingsRegistry::MEDIAMANAGER_ARTIST_FOLDER_PROBE_MAX;
        $artists = ['/Music/Known' => $this->artist(1, 'known', '/Music/Known')];
        for ($id = 2; $id <= $cap + 1; $id++) {
            $artists['/remote/' . $id] = $this->artist($id, 'candidate', '/remote/' . $id);
        }
        $media = self::createStub(MediaManagerSatelliteRepository::class);
        $media->method('findMusicArtistFolders')->willReturn(['/Music/Known' => true]);
        $seen = [];
        $tracks = $this->createMock(LidarrTrackFileClient::class);
        $tracks->expects(self::exactly($cap))->method('getTrackFiles')->willReturnCallback(
            static function (ServarrContext $context, int $id) use (&$seen): array {
                $seen[] = $id;
                return [];
            },
        );
        $repository = $this->createMock(MediaManagerArtistFolderRepository::class);
        $repository->method('findByFolders')->willReturn([]);
        $repository->method('findProbedArtistIds')->willReturn([]);
        $repository->expects(self::never())->method('recordNoArtist');
        $result = $this->resolver($repository, $media, $tracks)->resolve($this->context(), ServarrCatalog::fromItems($artists), [$this->title(10, '/Music/Unplaced/Album')], true);
        self::assertSame(range(2, $cap + 1), $seen);
        self::assertSame([10], $result['unresolvedTitleIds']);
    }

}
