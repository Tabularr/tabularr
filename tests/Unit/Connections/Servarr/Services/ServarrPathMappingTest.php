<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Servarr\Services;

use App\Connections\Servarr\Clients\LidarrAlbumClient;
use App\Connections\Servarr\Clients\LidarrTrackClient;
use App\Connections\Servarr\Clients\LidarrTrackFileClient;
use App\Connections\Servarr\Clients\ServarrBulkClient;
use App\Connections\Servarr\Clients\ServarrCustomFormatClient;
use App\Connections\Servarr\Clients\ServarrFetchFailureTracker;
use App\Connections\Servarr\Clients\ServarrFilesClient;
use App\Connections\Servarr\Clients\ServarrItemClient;
use App\Connections\Servarr\Clients\ServarrLookupClient;
use App\Connections\Servarr\Clients\ServarrQualityProfileClient;
use App\Connections\Servarr\Clients\ServarrTagClient;
use App\Connections\Servarr\Clients\SonarrEpisodeClient;
use App\Connections\Servarr\Models\ServarrApiFile;
use App\Connections\Servarr\Models\ServarrCatalog;
use App\Connections\Servarr\Models\ServarrContext;
use App\Connections\Servarr\Models\ServarrTypeMeta;
use App\Connections\Servarr\Repositories\MediaManagerArtistFolderRepository;
use App\Connections\Servarr\Resolution\LidarrArtistResolver;
use App\Connections\Servarr\Services\ServarrContextProcessor;
use App\Connections\Servarr\Services\ServarrRootFolderRecorder;
use App\Connections\Servarr\Services\ServarrSyncService;
use App\Connections\Servarr\Updates\ServarrOwedPathSender;
use App\Core\Http\HttpClient;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Platform\HostPlatform;
use App\Core\Utils\ResultHandler;
use App\Library\Exclusions\ScanExclusionPolicyFactory;
use App\Library\Files\MediaWriteTransaction;
use App\Library\Merge\MetadataMergeService;
use App\MediaManager\Repositories\MediaManagerSatelliteRepository;
use App\MediaManager\Repositories\MediaManagerTitleAbsenceRepository;
use App\MediaManager\Repositories\MediaManagerTitleRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Sonarr/Radarr paths are translated before they are matched, exactly as Plex's are.
 *
 * The bug this file is the fence for
 *
 * `mediamanager_files` joins to `media_files` on the full path, and until 2026-08-17 the
 * Servarr side of the app had no path-mapping layer at all. `PathMapper` existed and was
 * wired only into the media servers. On any machine that reaches its library by a route
 * the *arr does not share (a mapped drive, a UNC share, a container bind mount), Radarr's
 * `/media/…` path could not equal an indexed `Z:/…` path, so every file record was
 * dropped.
 *
 * Measured on the test data root: 1025 file records fetched, 1025 logged
 * "No media_file match", `mediamanager_files` empty. Quality, custom formats, release group and
 * edition were blank across the whole library, and nothing failed, because the titles
 * themselves match on the `{tmdb-…}` token in the folder name, which no mapping touches.
 * That is what makes this class of bug survive: the half that works is the visible half.
 *
 * The three call sites below are the three questions Servarr asks about a path, and each
 * one has to be asked in the right vocabulary or it silently answers "no".
 */
final class ServarrPathMappingTest extends TestCase
{
    /** As Radarr reports it, from the server's own filesystem. */
    private const string REMOTE_TITLE_DIR = '/srv/library/media/Videos/Anime/A Movie (2020) {tmdb-1}';
    private const string REMOTE_FILE = self::REMOTE_TITLE_DIR . '/A Movie (2020).mkv';

    /** As this machine sees the same file, through a mapped drive. */
    private const string LOCAL_TITLE_DIR = 'Z:/Videos/Anime/A Movie (2020) {tmdb-1}';
    private const string LOCAL_FILE = self::LOCAL_TITLE_DIR . '/A Movie (2020).mkv';

    /**
     * A second title inside the mapped root that the bulk catalog does not name.
     *
     * The id in its folder name is the only thing that can reach it, so a row appearing for it
     * is the id fallback's doing and nothing else. Every test of that fallback's outcome uses
     * it, because the title above is in the bulk catalog and would produce the same row either
     * way.
     */
    private const string UNLISTED_REMOTE_TITLE_DIR = '/srv/library/media/Other Library/A Movie (2020) {tmdb-1}';
    private const string UNLISTED_LOCAL_TITLE_DIR = 'Z:/Other Library/A Movie (2020) {tmdb-1}';

    /**
     * The headline: a file record whose path only the mapping can resolve gets a
     * `mediamanager_files` row.
     */
    public function testAFileRecordIsMatchedThroughThePathMapping(): void
    {
        $asked = [];
        $upserted = [];
        $mediaRepository = $this->mediaRepository($asked, $upserted);

        $this->syncWith($mediaRepository)->syncForce(preferBulkPathLookup: true);

        self::assertSame(
            [[self::LOCAL_FILE]],
            $asked,
            'The file lookup must ask about the LOCAL path the mapping produces, not the path Radarr reported.',
        );
        self::assertSame([4242], $upserted, 'The matched file must get its mediamanager_files row.');
    }

    /**
     * The bulk catalog is keyed by the service's own paths, so the local title path has to
     * be translated INTO that vocabulary. Otherwise the pull is paid for and matches
     * nothing, and every title falls through to a per-title API call.
     */
    public function testTheBulkCatalogIsSearchedWithTheRemotePath(): void
    {
        $asked = [];
        $upserted = [];
        $mediaRepository = $this->mediaRepository($asked, $upserted);

        $titleRepository = $this->createMock(MediaManagerTitleRepository::class);

        $titleRepository->method('release')->willReturn(Result::successWithBool(false));
        $titleRepository->method('heldTitleIds')->willReturn(Result::successWithArray([]));
        $titleRepository->method('holdsTitle')->willReturn(Result::successWithBool(false));
        $titleRepository->expects(self::atLeastOnce())
            ->method('upsertTitle')
            ->willReturn(Result::successWithBool(true, '', LogLevel::Debug)->withCategory('test'));

        // A lookup client that must never be reached: a bulk match makes the per-title
        // fallback call unnecessary, which is the other half of this fix.
        $lookupClient = $this->createMock(ServarrLookupClient::class);
        $lookupClient->expects(self::never())->method('getCatalogItem');

        $this->syncWith($mediaRepository, $titleRepository, $lookupClient)
            ->syncForce(preferBulkPathLookup: true);
    }

    /**
     * A Sonarr or Radarr title whose row already holds what the service answered is not written
     * again, as a Lidarr album is not, so a sync of an unchanged library writes no title row. Its
     * files are still synced, because they are compared on their own.
     */
    public function testATitleRowThatHoldsTheAnswerIsNotWrittenAgain(): void
    {
        $asked = [];
        $upserted = [];
        $mediaRepository = $this->mediaRepository($asked, $upserted);

        $titleRepository = $this->createMock(MediaManagerTitleRepository::class);

        $titleRepository->method('release')->willReturn(Result::successWithBool(false));
        $titleRepository->method('heldTitleIds')->willReturn(Result::successWithArray([]));
        $titleRepository->method('holdsTitle')->willReturn(Result::successWithBool(true));
        $titleRepository->expects(self::never())->method('upsertTitle');

        $this->syncWith($mediaRepository, $titleRepository)->syncForce(preferBulkPathLookup: true);

        self::assertSame([4242], $upserted, 'The matched file is still synced.');
    }

    /**
     * With no mapping rows the behavior is exactly what it was: one candidate, the path
     * as reported. The commonest deployment. App and *arr agreeing on paths, as on the
     * Linux server. Must not change at all, so the fixture is that machine: the title is
     * indexed under the very path Radarr reports.
     */
    public function testAnUnmappedConnectionAsksAboutTheReportedPathAlone(): void
    {
        $asked = [];
        $upserted = [];
        $mediaRepository = $this->mediaRepository(
            $asked,
            $upserted,
            titlePath: self::REMOTE_TITLE_DIR,
            matchingFile: self::REMOTE_FILE,
        );

        $this->syncWith($mediaRepository, mappings: [])->syncForce(preferBulkPathLookup: true);

        self::assertSame([[self::REMOTE_FILE]], $asked, 'An unmapped connection must ask about exactly one path.');
        self::assertSame([4242], $upserted);
    }

    /**
     * A mapping whose local side is spelled in another letter case than the library path
     * still finds the file on Windows, where the two are one folder, because the candidate
     * takes the library path's spelling before the byte-wise lookup. On Linux they are two
     * folders and nothing matches.
     */
    public function testAMappingInAnotherLetterCaseFindsTheFileOnlyWhereNamesFold(): void
    {
        $asked = [];
        $upserted = [];
        $mediaRepository = $this->mediaRepository(
            $asked,
            $upserted,
            titlePath: 'z:/Videos/Anime/A Movie (2020) {tmdb-1}',
            matchingFile: 'z:/Videos/Anime/A Movie (2020) {tmdb-1}/A Movie (2020).mkv',
        );

        $this->syncWith($mediaRepository, libraryPaths: ['z:/Videos/Anime'])->syncForce(preferBulkPathLookup: true);

        self::assertSame(HostPlatform::current()->isWindows() ? [4242] : [], $upserted);
    }

    /**
     * A file record in another letter case below the library root finds the title's stored
     * file on Windows and on a Mac, where the two spellings are one file. Linux reads the
     * title's files, because another Unicode form would name one there, and finds nothing.
     *
     * @param list<int> $expected
     */
    #[DataProvider('hosts')]
    public function testAFileRecordInAnotherLetterCaseFindsTheTitlesFileOnlyWhereNamesFold(HostPlatform $platform, array $expected): void
    {
        $asked = [];
        $upserted = [];
        $titlesRead = [];
        $stored = self::LOCAL_TITLE_DIR . '/A MOVIE (2020).mkv';
        $mediaRepository = $this->mediaRepository(
            $asked,
            $upserted,
            matchingFile: $stored,
            titleFiles: [['media_file_id' => 4242, 'media_title_id' => 100, 'file_path' => $stored]],
            titlesRead: $titlesRead,
        );

        $this->syncWith($mediaRepository, platform: $platform)->syncForce(preferBulkPathLookup: true);

        self::assertSame([[self::LOCAL_FILE]], $asked, 'The exact lookup runs first and misses.');
        self::assertSame($expected, $upserted);
        self::assertSame([[100]], $titlesRead, 'Only the synced title is read.');
    }

    /**
     * Sonarr names a file under the composed series folder it built from the title, while
     * the disk holds the folder Finder made, decomposed. The record finds the stored file on
     * every host. Measured with Sonarr 4.0.20 on macOS 27 on 2026-11-11.
     */
    #[DataProvider('everyHost')]
    public function testAFileRecordInAnotherUnicodeFormFindsTheTitlesFile(HostPlatform $platform): void
    {
        $asked = [];
        $upserted = [];
        $stored = self::LOCAL_TITLE_DIR . "/Poke\u{301}mon (2020).mkv";
        $mediaRepository = $this->mediaRepository(
            $asked,
            $upserted,
            matchingFile: self::LOCAL_TITLE_DIR . '/unrelated.mkv',
            titleFiles: [['media_file_id' => 4242, 'media_title_id' => 100, 'file_path' => $stored]],
        );
        $files = self::createStub(ServarrFilesClient::class);
        $files->method('getFiles')->willReturn([
            ServarrApiFile::fromApiData(['id' => 9, 'path' => self::REMOTE_TITLE_DIR . "/Pok\u{e9}mon (2020).mkv"], 'movieId'),
        ]);

        $this->syncWith($mediaRepository, filesClient: $files, platform: $platform)->syncForce(preferBulkPathLookup: true);

        self::assertSame([4242], $upserted);
    }

    /**
     * A title that matches the service only in another Unicode form leaves the item to the
     * title at the service's own spelling. Linux and Windows keep both folders, a copy from a
     * Mac in decomposed form beside the composed folder Sonarr makes, and both titles would
     * otherwise carry one series id, so removing the copy from Sonarr would remove the series.
     *
     * @param list<int> $expected
     */
    #[DataProvider('titleAtTheServiceSpelling')]
    public function testATitleInAnotherUnicodeFormYieldsToTheTitleAtTheServiceSpelling(bool $titleStandsThere, array $expected): void
    {
        if (HostPlatform::current() === HostPlatform::MacOs) {
            self::markTestSkipped('APFS holds one folder for both forms, so the title is the service folder there.');
        }
        $composed = "/tv/Pok\u{e9}mon Concierge (2023)";
        $decomposed = "/tv/Poke\u{301}mon Concierge (2023)";
        $asked = [];
        $upserted = [];
        $mediaRepository = $this->mediaRepository(
            $asked,
            $upserted,
            titlePath: $decomposed,
            matchingFile: $decomposed . '/unrelated.mkv',
            titleFiles: [['media_file_id' => 4242, 'media_title_id' => 100, 'file_path' => $decomposed . '/S01E01.mkv']],
            titlesAtPaths: $titleStandsThere ? [$composed] : [],
        );
        $files = self::createStub(ServarrFilesClient::class);
        $files->method('getFiles')->willReturn([
            ServarrApiFile::fromApiData(['id' => 9, 'path' => $composed . '/S01E01.mkv'], 'movieId'),
        ]);

        $this->syncWith(
            $mediaRepository,
            mappings: [],
            filesClient: $files,
            platform: HostPlatform::Linux,
            bulkItems: [$composed => ['id' => 7, 'title' => 'Pokemon Concierge', 'path' => $composed, 'qualityProfileId' => 0]],
        )->syncForce(preferBulkPathLookup: true);

        self::assertSame($expected, $upserted);
    }

    /**
     * The folder id step asks the same question. The bulk catalog names no folder of the copy,
     * so the id in its folder name finds the series Sonarr holds at the composed folder.
     *
     * @param list<int> $expected
     */
    #[DataProvider('titleAtTheServiceSpelling')]
    public function testAFolderIdMatchInAnotherUnicodeFormYieldsToTheTitleAtTheServiceSpelling(bool $titleStandsThere, array $expected): void
    {
        if (HostPlatform::current() === HostPlatform::MacOs) {
            self::markTestSkipped('APFS holds one folder for both forms, so the title is the service folder there.');
        }
        $composed = "/tv/Pok\u{e9}mon Concierge (2023)";
        $decomposed = "/tv/Poke\u{301}mon Concierge (2023)";
        $asked = [];
        $upserted = [];
        $mediaRepository = $this->mediaRepository(
            $asked,
            $upserted,
            titlePath: $decomposed,
            matchingFile: $decomposed . '/unrelated.mkv',
            titleFiles: [['media_file_id' => 4242, 'media_title_id' => 100, 'file_path' => $decomposed . '/S01E01.mkv']],
            titlesAtPaths: $titleStandsThere ? [$composed] : [],
        );
        $files = self::createStub(ServarrFilesClient::class);
        $files->method('getFiles')->willReturn([
            ServarrApiFile::fromApiData(['id' => 9, 'path' => $composed . '/S01E01.mkv'], 'movieId'),
        ]);
        $lookupClient = $this->createMock(ServarrLookupClient::class);
        $lookupClient->expects(self::once())->method('getCatalogItem')
            ->willReturn(['id' => 7, 'title' => 'Pokemon Concierge', 'path' => $composed, 'qualityProfileId' => 0]);

        $this->syncWith(
            $mediaRepository,
            lookupClient: $lookupClient,
            mappings: [],
            filesClient: $files,
            externalId: '1',
            platform: HostPlatform::Linux,
            bulkItems: [],
        )->syncForce(preferBulkPathLookup: false);

        self::assertSame($expected, $upserted);
    }

    /** @return iterable<string, array{bool, list<int>}> */
    public static function titleAtTheServiceSpelling(): iterable
    {
        yield 'a title stands at the composed folder' => [true, []];
        yield 'only the decomposed folder exists' => [false, [4242]];
    }

    /** @return iterable<string, array{HostPlatform}> */
    public static function everyHost(): iterable
    {
        yield 'windows' => [HostPlatform::Windows];
        yield 'macos' => [HostPlatform::MacOs];
        yield 'linux' => [HostPlatform::Linux];
    }

    /**
     * A retired row at the reported spelling does not make the record stale when the title's
     * live file holds that name in another letter case.
     */
    public function testARetiredRowAtTheOldSpellingYieldsToTheLiveFileInAnotherCase(): void
    {
        $asked = [];
        $upserted = [];
        $stored = self::LOCAL_TITLE_DIR . '/A MOVIE (2020).mkv';
        $mediaRepository = $this->mediaRepository(
            $asked,
            $upserted,
            matchingFile: $stored,
            titleFiles: [['media_file_id' => 4242, 'media_title_id' => 100, 'file_path' => $stored]],
            retired: true,
        );

        $this->syncWith($mediaRepository, platform: HostPlatform::Windows)->syncForce(preferBulkPathLookup: true);

        self::assertSame([4242], $upserted);
    }

    /** Two stored files that differ only in letter case name no file, because the fold cannot pick one. */
    public function testTwoStoredSpellingsOfOneNameMatchNothing(): void
    {
        $asked = [];
        $upserted = [];
        $mediaRepository = $this->mediaRepository(
            $asked,
            $upserted,
            matchingFile: self::LOCAL_TITLE_DIR . '/unrelated.mkv',
            titleFiles: [
                ['media_file_id' => 4242, 'media_title_id' => 100, 'file_path' => self::LOCAL_TITLE_DIR . '/A MOVIE (2020).mkv'],
                ['media_file_id' => 4343, 'media_title_id' => 100, 'file_path' => self::LOCAL_TITLE_DIR . '/a movie (2020).mkv'],
            ],
        );

        $this->syncWith($mediaRepository, platform: HostPlatform::Windows)->syncForce(preferBulkPathLookup: true);

        self::assertSame([], $upserted);
    }

    /** @return iterable<string, array{HostPlatform, list<int>}> */
    public static function hosts(): iterable
    {
        yield 'windows' => [HostPlatform::Windows, [4242]];
        yield 'macos' => [HostPlatform::MacOs, [4242]];
        yield 'linux' => [HostPlatform::Linux, []];
    }

    /**
     * The external-id fallback is refused for a title outside the connection's mapped roots.
     *
     * That fallback reads `{tmdb-N}` or `{tvdb-N}` out of the title's own folder name and asks
     * the service for whatever item carries it. The answer says nothing about where the
     * service holds that item, so a Sonarr or Radarr pointed at one tree adopted a title in
     * another one that merely carries the same tag. It is the Servarr half of the shape the lab
     * measured on the Plex side, where two shows both bound to a family Plex has never scanned.
     *
     * The title here sits outside `Z:`, which is the only local root this connection maps, so
     * the lookup is never made and the title is treated as unmatched.
     */
    public function testAnExternalIdInAnUnmappedTreeIsNotLookedUp(): void
    {
        $asked = [];
        $upserted = [];
        $mediaRepository = $this->mediaRepository(
            $asked,
            $upserted,
            titlePath: 'V:/Other Library/A Movie (2020) {tmdb-1}',
            matchingFile: 'V:/Other Library/A Movie (2020) {tmdb-1}/A Movie (2020).mkv',
        );

        $lookupClient = $this->createMock(ServarrLookupClient::class);
        $lookupClient->expects(self::never())->method('getCatalogItem');

        $this->syncWith($mediaRepository, null, $lookupClient, externalId: '1')
            ->syncForce(preferBulkPathLookup: false);

        self::assertSame([], $upserted, 'A title the connection does not map gets no mediamanager_files row.');
    }

    /**
     * The same title inside the mapped root is still looked up, so the guard narrows and does
     * not disable the fallback.
     */
    public function testAnExternalIdInsideTheMappedRootIsStillLookedUp(): void
    {
        $asked = [];
        $upserted = [];
        $mediaRepository = $this->mediaRepository($asked, $upserted);

        $requests = [];
        $http = self::createStub(HttpClient::class);
        $http->method('get')->willReturnCallback(static function (string $url) use (&$requests): array {
            $requests[] = $url;
            return [
                'ok' => true, 'status' => 200, 'error' => null, 'content_type' => 'application/json',
                'body' => json_encode([['id' => 7, 'title' => 'A Movie', 'path' => self::REMOTE_TITLE_DIR, 'qualityProfileId' => 0]], JSON_THROW_ON_ERROR),
            ];
        });
        $logger = self::createStub(LoggerInterface::class);
        $failures = new ServarrFetchFailureTracker();
        $lookupClient = new ServarrLookupClient($logger, $http, $failures, new ServarrItemClient($logger, $http, $failures));

        $this->syncWith($mediaRepository, null, $lookupClient, externalId: '1')
            ->syncForce(preferBulkPathLookup: false);

        self::assertSame([4242], $upserted);
        self::assertSame(['http://radarr.test/api/v3/movie/lookup?term=tmdb:1'], $requests);
    }

    /**
     * A connection with no path mappings states no root, so the guard narrows nothing there.
     *
     * That is the commonest deployment, where the app and the service see the same absolute
     * paths, and refusing the fallback on it would remove a match nothing was configured to
     * call wrong.
     */
    public function testAnUnmappedConnectionStillUsesTheExternalIdFallback(): void
    {
        $asked = [];
        $upserted = [];
        $mediaRepository = $this->mediaRepository(
            $asked,
            $upserted,
            titlePath: self::REMOTE_TITLE_DIR,
            matchingFile: self::REMOTE_FILE,
        );

        $lookupClient = $this->createMock(ServarrLookupClient::class);
        $lookupClient->expects(self::atLeastOnce())
            ->method('getCatalogItem')
            ->willReturn(['id' => 7, 'title' => 'A Movie', 'path' => self::REMOTE_TITLE_DIR, 'qualityProfileId' => 0]);

        $this->syncWith($mediaRepository, null, $lookupClient, mappings: [], externalId: '1')
            ->syncForce(preferBulkPathLookup: false);

        self::assertSame([4242], $upserted);
    }

    /**
     * Radarr answered production's lookups by TMDB id with HTTP 503 during a first scan, and
     * each was an error row on Events. A lookup the service does not answer leaves its title
     * to a later scan, so the pass logs each answer at notice and one warning with the count.
     */
    public function testLookupsTheServiceDidNotAnswerAreOneWarningForThePass(): void
    {
        $asked = [];
        $upserted = [];
        $mediaRepository = $this->mediaRepository($asked, $upserted, titlePath: self::REMOTE_TITLE_DIR, matchingFile: self::REMOTE_FILE);
        $logger = new \Tests\Support\Logging\SpyLogger();
        $failures = new ServarrFetchFailureTracker();
        $lookupClient = $this->createMock(ServarrLookupClient::class);
        $lookupClient->expects(self::once())
            ->method('getCatalogItem')
            ->with(self::anything(), '1', LogLevel::Notice)
            ->willReturnCallback(static function () use ($failures): ?array {
                $failures->recordFailure();

                return null;
            });

        $this->syncWith($mediaRepository, null, $lookupClient, mappings: [], externalId: '1', bulkItems: [], logger: $logger, failures: $failures)
            ->syncForce(preferBulkPathLookup: false);

        $about = array_values(array_filter($logger->messagesAt(LogLevel::Warning), static fn(string $line): bool => str_contains($line, 'by ID')));
        self::assertSame(['Radarr did not answer 1 lookup by ID. Its title is read again on a later scan.'], $about);
        self::assertSame([], $upserted);
    }

    /**
     * A Radarr that cannot reach TMDB answers each lookup by TMDB ID with an error after about
     * five seconds, and on lab guest 649 on 2026-11-30 a first scan spent 11 minutes on 112 of
     * them. After the first lookup the service does not answer, the pass asks that connection
     * no more lookups by ID, says so once, and finds the other titles in its catalog. A title
     * that the skipped lookup might have found and the catalog does not name is left for a
     * later scan rather than recorded as one the service does not hold.
     */
    public function testAfterOneUnansweredLookupThePassAsksTheConnectionNoMoreLookupsById(): void
    {
        $asked = [];
        $upserted = [];
        $second = '/srv/library/media/Videos/Anime/B Movie (2021) {tmdb-2}';
        $third = '/srv/library/media/Videos/Anime/C Movie (2022) {tmdb-3}';
        $mediaRepository = $this->mediaRepository($asked, $upserted, titlePath: self::REMOTE_TITLE_DIR, matchingFile: self::REMOTE_FILE, titles: [
            ['id' => 100, 'title_path' => self::REMOTE_TITLE_DIR, 'remote_id' => 0],
            ['id' => 101, 'title_path' => $second, 'remote_id' => 0],
            ['id' => 102, 'title_path' => $third, 'remote_id' => 0],
        ]);
        $logger = new \Tests\Support\Logging\SpyLogger();
        $failures = new ServarrFetchFailureTracker();
        $lookupClient = $this->createMock(ServarrLookupClient::class);
        $lookupClient->expects(self::once())
            ->method('getCatalogItem')
            ->willReturnCallback(static function () use ($failures): ?array {
                $failures->recordFailure();

                return null;
            });
        $unmatched = [];
        $absences = self::createStub(MediaManagerTitleAbsenceRepository::class);
        $absences->method('forget')->willReturn(Result::successWithInt(0, '', LogLevel::Debug)->withCategory('test'));
        $absences->method('recordUnmatched')->willReturnCallback(static function (array $titleIds) use (&$unmatched): Result {
            $unmatched = [...$unmatched, ...$titleIds];

            return Result::successWithInt(count($titleIds), '', LogLevel::Debug)->withCategory('test');
        });

        $this->syncWith($mediaRepository, null, $lookupClient, mappings: [], externalId: '1', bulkItems: [
            self::REMOTE_TITLE_DIR => ['id' => 7, 'title' => 'A Movie', 'path' => self::REMOTE_TITLE_DIR, 'qualityProfileId' => 0],
            $second => ['id' => 8, 'title' => 'B Movie', 'path' => $second, 'qualityProfileId' => 0],
        ], logger: $logger, failures: $failures, absences: $absences)
            ->syncForce(preferBulkPathLookup: false);

        $about = array_values(array_filter($logger->messagesAt(LogLevel::Notice), static fn(string $line): bool => str_contains($line, 'no more lookups')));
        self::assertSame(['Radarr did not answer a lookup by TMDB ID, so this pass asks it no more lookups by TMDB ID and looks for the other movies in its history and its catalog.'], $about);
        self::assertCount(2, $upserted, 'The two titles the catalog names are matched, the first after its lookup failed.');
        self::assertSame([], $unmatched, 'A title whose lookup was skipped is not recorded as one Radarr does not hold.');
    }

    /**
     * An item the connection holds at another path is not this title, so it is not adopted.
     *
     * This is the binding the lab measured. The title sits inside the mapped root and the bulk
     * catalog does not name it, so the id in the folder name is the only thing that can match.
     * The service answers with the item carrying that id, and the answer says the service holds
     * the item somewhere else. The service's own statement about where the item lives is what
     * decides, rather than the library configuration's statement about who owns the folder.
     */
    public function testAnItemTheConnectionHoldsAtAnotherPathIsNotAdopted(): void
    {
        $asked = [];
        $upserted = [];
        $mediaRepository = $this->mediaRepository(
            $asked,
            $upserted,
            titlePath: self::UNLISTED_LOCAL_TITLE_DIR,
            matchingFile: self::LOCAL_FILE,
        );

        $lookupClient = $this->createMock(ServarrLookupClient::class);
        $lookupClient->expects(self::atLeastOnce())
            ->method('getCatalogItem')
            ->willReturn([
                'id' => 7,
                'title' => 'Another Movie',
                'path' => '/srv/library/media/Videos/Anime/Another Movie (2021) {tmdb-1}',
                'qualityProfileId' => 0,
            ]);

        $filesClient = $this->createMock(ServarrFilesClient::class);
        $filesClient->expects(self::never())->method('getFiles');

        $this->syncWith($mediaRepository, null, $lookupClient, externalId: '1', filesClient: $filesClient)
            ->syncForce(preferBulkPathLookup: false);

        self::assertSame([], $upserted, 'An item held elsewhere gets no mediamanager_files row.');
    }

    /**
     * The service reporting this title's own path is the service saying it holds this title.
     *
     * The connection maps nothing, which is the commonest deployment, so the two paths are
     * compared as they are.
     */
    public function testAnItemTheConnectionHoldsAtThisTitlesPathIsAdopted(): void
    {
        $asked = [];
        $upserted = [];
        $mediaRepository = $this->mediaRepository(
            $asked,
            $upserted,
            titlePath: self::UNLISTED_REMOTE_TITLE_DIR,
            matchingFile: self::REMOTE_FILE,
        );

        $lookupClient = $this->createMock(ServarrLookupClient::class);
        $lookupClient->expects(self::atLeastOnce())
            ->method('getCatalogItem')
            ->willReturn(['id' => 7, 'title' => 'A Movie', 'path' => self::UNLISTED_REMOTE_TITLE_DIR, 'qualityProfileId' => 0]);

        $this->syncWith($mediaRepository, null, $lookupClient, mappings: [], externalId: '1')
            ->syncForce(preferBulkPathLookup: false);

        self::assertSame([4242], $upserted);
    }

    /**
     * A remote path a mapping rule translates to this title is this title.
     *
     * The comparison is made in local paths, so the rule that makes `/srv/library/media` and
     * `Z:` the same tree is applied to the service's answer before the two are compared.
     */
    public function testAnItemHeldAtAMappedPathThatNamesThisTitleIsAdopted(): void
    {
        $asked = [];
        $upserted = [];
        $mediaRepository = $this->mediaRepository(
            $asked,
            $upserted,
            titlePath: self::UNLISTED_LOCAL_TITLE_DIR,
            matchingFile: self::LOCAL_FILE,
        );

        $lookupClient = $this->createMock(ServarrLookupClient::class);
        $lookupClient->expects(self::atLeastOnce())
            ->method('getCatalogItem')
            ->willReturn(['id' => 7, 'title' => 'A Movie', 'path' => self::UNLISTED_REMOTE_TITLE_DIR, 'qualityProfileId' => 0]);

        $this->syncWith($mediaRepository, null, $lookupClient, externalId: '1')
            ->syncForce(preferBulkPathLookup: false);

        self::assertSame([4242], $upserted);
    }

    /**
     * An item carrying no path is not held anywhere, so it passes as it always has.
     *
     * Sonarr and Radarr answer a lookup for a series or film they do not hold with an item that
     * has no path, and adopting it is what fills in the title, the year and the artwork.
     * Refusing it would remove the metadata-only enrichment the fallback exists for, so the
     * case is pinned rather than left to be inferred from the path test.
     */
    public function testAnItemWithNoPathIsStillAdopted(): void
    {
        $asked = [];
        $upserted = [];
        $mediaRepository = $this->mediaRepository(
            $asked,
            $upserted,
            titlePath: self::UNLISTED_LOCAL_TITLE_DIR,
            matchingFile: self::LOCAL_FILE,
        );

        $lookupClient = $this->createMock(ServarrLookupClient::class);
        $lookupClient->expects(self::atLeastOnce())
            ->method('getCatalogItem')
            ->willReturn(['id' => 7, 'title' => 'A Movie', 'qualityProfileId' => 0]);

        $this->syncWith($mediaRepository, null, $lookupClient, externalId: '1')
            ->syncForce(preferBulkPathLookup: false);

        self::assertSame([4242], $upserted);
    }

    // Fixture

    /**
     * @param list<list<string>> $asked receives each candidate list the service looked up
     * @param list<int> $upserted receives each media_file_id given a mediamanager_files row
     * @param string|null $titlePath where the app indexed the title; null = behind the mapping
     * @param string|null $matchingFile the one path that exists as a media_files row
     * @param list<array{media_file_id: int, media_title_id: int, file_path: string}> $titleFiles the stored files of the synced title
     * @param list<list<int>> $titlesRead receives each title list whose files were read
     * @param bool $retired whether every looked-up path names a retired file
     * @param list<string> $titlesAtPaths the paths where another title stands
     * @param list<array{id: int, title_path: string, remote_id: int}> $titles the titles the pass reads, or none for the one title at `$titlePath`
     */
    private function mediaRepository(
        array   &$asked,
        array   &$upserted,
        ?string $titlePath = null,
        ?string $matchingFile = null,
        array   $titleFiles = [],
        array   &$titlesRead = [],
        bool    $retired = false,
        array   $titlesAtPaths = [],
        array   $titles = [],
    ): MediaManagerSatelliteRepository {
        $titlePath ??= self::LOCAL_TITLE_DIR;
        $matchingFile ??= self::LOCAL_FILE;

        $repository = self::createStub(MediaManagerSatelliteRepository::class);
        $repository->method('upsertMediaTags')->willReturn(Result::successWithInt(0));
        $repository->method('refreshMediaTagTitleCounts')->willReturn(Result::successWithInt(0));
        $repository->method('findAllTitles')->willReturn($titles !== [] ? $titles : [
            ['id' => 100, 'title_path' => $titlePath, 'remote_id' => 0],
        ]);
        $repository->method('findMediaFileIdAmongPaths')->willReturnCallback(
            static function (array $paths) use (&$asked, $matchingFile): Result {
                $asked[] = array_values($paths);

                return Result::successWithInt(
                    in_array($matchingFile, $paths, true) ? 4242 : 0,
                    '',
                    LogLevel::Debug,
                )->withCategory('test');
            },
        );
        $repository->method('holdsRetiredFileAmongPaths')->willReturn(Result::successWithBool($retired));
        $repository->method('holdsTitleAmongPaths')->willReturnCallback(
            static fn(array $paths): Result => Result::successWithBool(array_filter(
                $paths,
                static fn(mixed $path): bool => in_array($path, $titlesAtPaths, true),
            ) !== []),
        );
        $repository->method('liveFilesOfTitles')->willReturnCallback(
            static function (array $titleIds) use (&$titlesRead, $titleFiles): Result {
                $titlesRead[] = $titleIds;

                return Result::successWithArray($titleFiles, '', LogLevel::Debug)->withCategory('test');
            },
        );
        $repository->method('upsertFile')->willReturnCallback(
            static function (int $mediaFileId) use (&$upserted): bool {
                $upserted[] = $mediaFileId;

                return true;
            },
        );

        return $repository;
    }

    /**
     * @param list<array{remote: string, local: string}>|null $mappings null = the drive
     * mapping. Configured on the CONTEXT, which is where production carries them:
     * they live under the connection in config.json and are read once, when the
     * context for a title path is built.
     * @param list<string> $libraryPaths the covered library paths the context processor reports
     * @param array<string, array<string, mixed>>|null $bulkItems the bulk catalog by service path; null = the one film
     */
    private function syncWith(
        MediaManagerSatelliteRepository  $mediaRepository,
        ?MediaManagerTitleRepository $titleRepository = null,
        ?ServarrLookupClient    $lookupClient = null,
        ?array                  $mappings = null,
        ?ServarrFilesClient     $filesClient = null,
        ?string                $externalId = null,
        array                  $libraryPaths = [],
        ?HostPlatform          $platform = null,
        ?array                 $bulkItems = null,
        ?LoggerInterface       $logger = null,
        ?ServarrFetchFailureTracker $failures = null,
        ?MediaManagerTitleAbsenceRepository $absences = null,
    ): ServarrSyncService {
        $logger ??= self::createStub(LoggerInterface::class);
        $mappings ??= [['remote' => '/srv/library/media', 'local' => 'Z:']];

        $meta = ServarrTypeMeta::forType('radarr');
        self::assertNotNull($meta);
        $context = new ServarrContext($meta, self::LOCAL_TITLE_DIR, 'http://radarr.test', 'key', 1, 'Radarr', $mappings, \App\Connections\Registry\ScanRequests::Off);
        $contextProcessor = self::createStub(ServarrContextProcessor::class);
        $contextProcessor->method('create')->willReturn($context);
        $contextProcessor->method('extractExternalId')->willReturn($externalId);
        $contextProcessor->method('coveredLibraryPaths')->willReturn($libraryPaths);

        // Keyed by the REMOTE path, which is what the bulk endpoint answers with.
        $bulkClient = self::createStub(ServarrBulkClient::class);
        $bulkClient->method('getAllItemsByPath')->willReturn(ServarrCatalog::fromItems($bulkItems ?? [
            self::REMOTE_TITLE_DIR => ['id' => 7, 'title' => 'A Movie', 'path' => self::REMOTE_TITLE_DIR, 'qualityProfileId' => 0],
        ]));

        $file = ServarrApiFile::fromApiData(['id' => 9, 'path' => self::REMOTE_FILE], 'movieId');

        if ($filesClient === null) {
            $stub = self::createStub(ServarrFilesClient::class);
            $stub->method('getFiles')->willReturn([$file]);
            $filesClient = $stub;
        }

        $transaction = self::createStub(MediaWriteTransaction::class);
        $transaction->method('run')->willReturnCallback(static fn(callable $operation): mixed => $operation());

        $mergeService = self::createStub(MetadataMergeService::class);
        $mergeService->method('mergeTitles')->willReturn(Result::successWithInt(0, '', LogLevel::Debug)->withCategory('test'));

        if ($titleRepository === null) {
            $mock = self::createStub(MediaManagerTitleRepository::class);
            $mock->method('release')->willReturn(Result::successWithBool(false));
            $mock->method('heldTitleIds')->willReturn(Result::successWithArray([]));
            $mock->method('holdsTitle')->willReturn(Result::successWithBool(false));
            $mock->method('upsertTitle')->willReturn(Result::successWithBool(true, '', LogLevel::Debug)->withCategory('test'));
            $titleRepository = $mock;
        }

        $probeRepository = $absences;
        if ($probeRepository === null) {
            $probeRepository = self::createStub(MediaManagerTitleAbsenceRepository::class);
            $probeRepository->method('forget')->willReturn(Result::successWithInt(0, '', LogLevel::Debug)->withCategory('test'));
            $probeRepository->method('recordUnmatched')->willReturn(Result::successWithInt(0, '', LogLevel::Debug)->withCategory('test'));
        }

        return new ServarrSyncService(
            $logger,
            $contextProcessor,
            $bulkClient,
            self::createStub(ServarrItemClient::class),
            $lookupClient ?? self::createStub(ServarrLookupClient::class),
            self::createStub(ServarrTagClient::class),
            self::createStub(SonarrEpisodeClient::class),
            self::createStub(LidarrAlbumClient::class),
            self::createStub(LidarrTrackClient::class),
            self::createStub(LidarrTrackFileClient::class),
            $filesClient,
            $mediaRepository,
            $titleRepository,
            $probeRepository,
            self::createStub(ServarrQualityProfileClient::class),
            $mergeService,
            $transaction,
            new ResultHandler($logger),
            $failures ?? new ServarrFetchFailureTracker(),
            new LidarrArtistResolver(
                self::recordingFolderRepository(),
                $mediaRepository,
                self::createStub(LidarrTrackFileClient::class),
                $transaction,
                new ResultHandler($logger),
                $logger,
                self::createStub(LidarrAlbumClient::class),
            ),
            self::createStub(ScanExclusionPolicyFactory::class),
            $this->idleCustomFormatClient(),
            self::createStub(ServarrRootFolderRecorder::class),
            self::createStub(ServarrOwedPathSender::class),
            self::createStub(\App\MediaManager\MediaManagerOwedReads::class),
            self::createConfiguredStub(\App\Library\Identity\AbsoluteEpisodeLinks::class, ['linkTitle' => \App\Core\Models\Result::successWithArray([])]),
            self::createConfiguredStub(\App\MediaManager\SonarrFilePlacer::class, ['place' => \App\Core\Models\Result::successWithArray(['files' => [], 'entries' => []]), 'withAnotherFilesRecord' => \App\Core\Models\Result::successWithArray([])]),
            self::createConfiguredStub(\App\Connections\Servarr\Services\ServarrHistoryLookup::class, ['recentImports' => \App\Connections\Servarr\Models\ServarrHistoryImports::none()]),
            $platform,
        );
    }

    private function idleCustomFormatClient(): ServarrCustomFormatClient
    {
        $client = self::createStub(ServarrCustomFormatClient::class);
        $client->method('list')->willReturn(Result::successWithArray([]));

        return $client;
    }

    /** An artist folder cache whose writes all succeed, for a walk that records its folders. */
    private static function recordingFolderRepository(): MediaManagerArtistFolderRepository
    {
        $ok = Result::successWithInt(0, 'test', LogLevel::Debug)->withCategory('test');
        $repository = self::createStub(MediaManagerArtistFolderRepository::class);
        $repository->method('recordArtistFolders')->willReturn($ok);
        $repository->method('recordNoArtist')->willReturn($ok);
        $repository->method('pruneOlderThan')->willReturn($ok);

        return $repository;
    }
}
