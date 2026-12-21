<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Servarr\Services;

use App\Config\SettingsRegistry;
use App\Connections\Servarr\Clients\LidarrAlbumClient;
use App\Connections\Servarr\Clients\LidarrTrackClient;
use App\Connections\Servarr\Clients\LidarrTrackFileClient;
use App\Connections\Servarr\Clients\ServarrBulkClient;
use App\Connections\Servarr\Clients\ServarrCustomFormatClient;
use App\Connections\Servarr\Clients\ServarrFetchFailureTracker;
use App\Connections\Servarr\Clients\ServarrFilesClient;
use App\Connections\Servarr\Clients\ServarrHistoryClient;
use App\Connections\Servarr\Clients\ServarrItemClient;
use App\Connections\Servarr\Clients\ServarrLookupClient;
use App\Connections\Servarr\Clients\ServarrQualityProfileClient;
use App\Connections\Servarr\Clients\ServarrTagClient;
use App\Connections\Servarr\Clients\SonarrEpisodeClient;
use App\Connections\Servarr\Models\ServarrContext;
use App\Connections\Servarr\Models\ServarrTypeMeta;
use App\Connections\Servarr\Resolution\LidarrArtistResolver;
use App\Connections\Servarr\Resolution\ServarrRunTitleReads;
use App\Connections\Servarr\Resolution\ServarrTitlesElsewhere;
use App\Connections\Servarr\Services\ServarrContextProcessor;
use App\Connections\Servarr\Services\ServarrHistoryLookup;
use App\Connections\Servarr\Services\ServarrRootFolderRecorder;
use App\Connections\Servarr\Services\ServarrSyncService;
use App\Connections\Servarr\Updates\ServarrOwedPathSender;
use App\Core\Cache\VersionedCache;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Files\UnreachableRootGuard;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\NameMark;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SettingsPath;
use App\Library\Exclusions\ScanExclusionPolicy;
use App\Library\Exclusions\ScanExclusionPolicyFactory;
use App\Library\Files\MediaWriteTransaction;
use App\Library\Identity\MediaIdentityRepository;
use App\Library\Merge\MetadataMergeService;
use App\Library\Scanner\FolderIdParser;
use App\Library\Scanner\ScanFence;
use App\Library\TitleNames\TitleNameRepository;
use App\MediaManager\Repositories\MediaManagerSatelliteRepository;
use App\MediaManager\Repositories\MediaManagerTitleAbsenceRepository;
use App\MediaManager\Repositories\MediaManagerTitleRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Connections\ServarrSyncGraph;
use Tests\Support\Contracts\RecordedSyncDatabaseTest;
use Tests\Support\Files\ProbeGuardFactory;
use Tests\Support\Logging\SpyLogger;

/**
 * Verifies that a scan pass picks each title's lookup alone, finds a new title in the history
 * before it downloads the catalog, warns about a connection that answered every lookup and
 * matched none of its titles, and warns about an unmatched title the service holds items below,
 * over fake Radarr HTTP and SQLite.
 */
final class ServarrSyncLookupRouteTest extends RecordedSyncDatabaseTest
{
    private const string LIBRARY = '/lib/Movies';
    private const string CATALOG_URL = 'http://radarr.fixture/api/v3/movie';

    /** The tables a pass writes a title's media manager rows to. */
    private const array WRITTEN_TABLES = ['mediamanager_titles', 'mediamanager_files', 'mediamanager_title_absences'];

    private SpyLogger $spy;
    private ServarrFetchFailureTracker $failures;

    /** @var array<int, string> Radarr movie id to the folder Radarr holds it at */
    private array $held = [];

    /** @var array<int, true> Movie ids whose read fails */
    private array $failingIds = [];

    private bool $catalogFails = false;

    /** @var list<string> The library folders Radarr covers */
    private array $libraries = [self::LIBRARY];

    /** @var list<array<string, mixed>> The history records Radarr answers, none by default */
    private array $history = [];

    private bool $historyFails = false;

    /** The request from which Radarr answers nothing but 503, counted from 1, or 0 for never. */
    private int $unansweredFrom = 0;

    /** The request at which the pass is stopped, as a killed worker is, counted from 1, or 0 for never. */
    private int $stoppedAt = 0;

    /** Whether the service keeps real owed reads, on a runtime database in memory. */
    private bool $keepsOwedReads = false;

    /** The root folder recorder a test watches, or null for one that records nothing. */
    private ?ServarrRootFolderRecorder $rootFolderRecorder = null;

    private ?ServarrOwedPathSender $owedPaths = null;

    /** @var list<array{remote: string, local: string}> The connection's path mappings */
    private array $pathMappings = [];

    /** @var array<int, true> Movies whose record in the catalog carries no ID of Radarr's own */
    private array $withoutId = [];

    /** Whether a title's folder name gives its TMDB ID to the lookup, as `{tmdb-123}` does. */
    private bool $folderIds = false;

    /** The guard the look at the disk goes through, or null for one that answers every question. */
    private ?UnreachableRootGuard $guard = null;

    /** The reads of the run the pass is part of, or null for a pass outside any run. */
    private ?ServarrRunTitleReads $runReads = null;

    /** Adds the Radarr connection the satellite rows belong to. */
    protected function setUp(): void
    {
        parent::setUp();
        $this->execute('INSERT INTO connections (id, config_key, name, type) VALUES (1, \'radarr\', \'Movies\', \'radarr\')');
    }

    /** A new title sends itself alone to the catalog, and its fifty neighbors are fetched by their stored ids. */
    public function testEachStoredIdIsFetchedAndOnlyTheNewTitleDownloadsTheCatalog(): void
    {
        for ($id = 1; $id <= 51; $id++) {
            $this->seedTitle($id);
            $this->held[100 + $id] = $this->titlePath($id);
            if ($id <= 50) {
                $this->storeRemoteId($id, 100 + $id);
            }
        }

        $stats = $this->service()->syncChangedTitles('radarr', $this->titlePaths(51));

        self::assertSame(51, $stats->getUpdated() + $stats->getUnchanged());
        self::assertSame(0, $stats->getFailed());
        self::assertCount(50, $this->itemReads());
        self::assertSame(1, $this->catalogDownloads());
        self::assertSame('151', $this->db->querySingle('SELECT remote_id FROM mediamanager_titles WHERE media_title_id = 51'));
        self::assertContains('Lookup routes for radarr|http://radarr.fixture: 50 by stored ID, 0 by folder ID, 1 by catalog.', $this->spy->messagesAt(LogLevel::Verbose));
    }

    /**
     * The read of a title after the library scan of a run that renamed its files takes the movie that the run read
     * when it gave the files their records back after that scan, so Radarr is not asked for it a second time. A
     * movie the run read for another ID, and a pass outside a run, ask Radarr as before.
     */
    /** @param list<string> $asked */
    #[DataProvider('runReads')]
    public function testTheReadAfterARenamesLibraryScanTakesTheMovieTheRunReadAfterIt(int $readId, bool $isOpen, array $asked): void
    {
        $meta = ServarrTypeMeta::forType('radarr');
        self::assertNotNull($meta);
        $this->seedTitle(1);
        $this->storeRemoteId(1, 101);
        $this->held[101] = $this->titlePath(1);
        $this->runReads = new ServarrRunTitleReads();
        $this->runReads->open();
        /** @var array<string, mixed> $movie */
        $movie = $this->movie($readId, $this->titlePath(1));
        $this->runReads->remember(new ServarrContext($meta, $this->titlePath(1), 'http://radarr.fixture', 'fixture-token', 1, 'Movies'), $this->titlePath(1), $movie);
        if (!$isOpen) {
            $this->runReads->close();
        }

        $stats = $this->service()->syncChangedTitles('radarr', $this->titlePaths(1));

        self::assertSame(1, $stats->getUpdated() + $stats->getUnchanged());
        self::assertSame($asked, $this->itemReads());
        self::assertSame('101', $this->db->querySingle('SELECT remote_id FROM mediamanager_titles WHERE media_title_id = 1'));
    }

    /** @return iterable<string, array{int, bool, list<string>}> */
    public static function runReads(): iterable
    {
        yield 'the movie the run read' => [101, true, []];
        yield 'a movie the run read for another ID' => [102, true, ['http://radarr.fixture/api/v3/movie/101']];
        yield 'a pass after the run closed' => [101, false, ['http://radarr.fixture/api/v3/movie/101']];
    }

    /** A stored id the service answers with a 404 finds the title through the catalog and stores its new id. */
    public function testAStoredIdTheServiceNoLongerHoldsFallsThroughToTheCatalog(): void
    {
        $this->seedTitle(1);
        $this->storeRemoteId(1, 77);
        $this->held[78] = $this->titlePath(1);

        $stats = $this->service()->syncChangedTitles('radarr', $this->titlePaths(1));

        self::assertSame(1, $stats->getUpdated() + $stats->getUnchanged());
        self::assertSame(['http://radarr.fixture/api/v3/movie/77'], $this->itemReads());
        self::assertSame(1, $this->catalogDownloads());
        self::assertSame(0, $this->failures->count());
        self::assertSame('78', $this->db->querySingle('SELECT remote_id FROM mediamanager_titles WHERE media_title_id = 1'));
        self::assertSame([], $this->spy->messagesAt(LogLevel::Error));
    }

    /**
     * A stored id the service now holds at another folder names another title, as every id does
     * after the service's database was built again, so the catalog decides the title by its path.
     */
    public function testAStoredIdTheServiceHoldsAtAnotherFolderFallsThroughToTheCatalog(): void
    {
        $this->seedTitle(1);
        $this->storeRemoteId(1, 77);
        $this->held[77] = $this->titlePath(2);
        $this->held[78] = $this->titlePath(1);

        $stats = $this->service()->syncChangedTitles('radarr', $this->titlePaths(1));

        self::assertSame(1, $stats->getUpdated() + $stats->getUnchanged());
        self::assertSame(1, $this->catalogDownloads());
        self::assertSame(0, $this->failures->count());
        self::assertSame('78', $this->db->querySingle('SELECT remote_id FROM mediamanager_titles WHERE media_title_id = 1'));
    }

    /** A stored id the service holds at another folder, with no item at the title's own, leaves the title unmatched. */
    public function testAStoredIdTheServiceHoldsAtAnotherFolderAloneMatchesNothing(): void
    {
        $this->seedTitle(1);
        $this->storeRemoteId(1, 77);
        $this->held[77] = $this->titlePath(2);

        $this->service()->syncChangedTitles('radarr', $this->titlePaths(1));

        self::assertSame(1, $this->catalogDownloads());
        self::assertSame(1, $this->db->querySingle('SELECT count(*) FROM mediamanager_title_absences WHERE media_title_id = 1'));
    }

    /** Ten titles the service answered about and none matched raise one warning naming the connection and its library. */
    public function testTenAnsweredTitlesWithoutAMatchWarnOnce(): void
    {
        for ($id = 1; $id <= 10; $id++) {
            $this->seedTitle($id);
        }

        $stats = $this->service()->syncChangedTitles('radarr', $this->titlePaths(10));

        self::assertSame([0, ['Movies' => 10], ['Movies' => 10]], [$stats->getFailed(), $stats->unlisted()->byConnection(), $stats->unlisted()->connectionsWithoutAny()], 'The closing line of the run says so too.');
        $warnings = $this->noMatchWarnings();
        self::assertCount(1, $warnings);
        self::assertStringStartsWith('Movies matched none of the 10 titles this scan asked it about, under /lib/Movies.', $warnings[0]);
        self::assertStringContainsString(SettingsPath::Connections->then('Path Mappings'), $warnings[0]);
        self::assertSame(10, $this->db->querySingle('SELECT count(*) FROM mediamanager_title_absences'));
    }

    /** Nine unmatched titles stay below the floor. */
    public function testNineUnmatchedTitlesStayQuiet(): void
    {
        for ($id = 1; $id <= 9; $id++) {
            $this->seedTitle($id);
        }

        $this->service()->syncChangedTitles('radarr', $this->titlePaths(9));

        self::assertSame([], $this->noMatchWarnings());
        self::assertSame(9, $this->db->querySingle('SELECT count(*) FROM mediamanager_title_absences'));
    }

    /** One failed lookup keeps the warning quiet, because the failure explains the pass. */
    public function testAFailedLookupKeepsTheWarningQuiet(): void
    {
        for ($id = 1; $id <= 11; $id++) {
            $this->seedTitle($id);
        }
        $this->storeRemoteId(11, 500);
        $this->failingIds[500] = true;

        $stats = $this->service()->syncChangedTitles('radarr', $this->titlePaths(11));

        self::assertSame([1, 10], [$stats->getFailed(), $stats->unlisted()->total()]);
        self::assertSame([], $stats->unlisted()->connectionsWithoutAny());
        self::assertSame(1, $this->failures->count());
        self::assertSame(10, $this->db->querySingle('SELECT count(*) FROM mediamanager_title_absences'));
        self::assertSame([], $this->noMatchWarnings());
    }

    /** One matched title keeps the warning quiet, because the path mapping works. */
    public function testOneMatchKeepsTheWarningQuiet(): void
    {
        for ($id = 1; $id <= 11; $id++) {
            $this->seedTitle($id);
        }
        $this->held[211] = $this->titlePath(11);

        $stats = $this->service()->syncChangedTitles('radarr', $this->titlePaths(11));

        self::assertSame([0, 10], [$stats->getFailed(), $stats->unlisted()->total()]);
        self::assertSame([], $stats->unlisted()->connectionsWithoutAny());
        self::assertSame([], $this->noMatchWarnings());
    }

    /**
     * A library folder of ten titles of which Radarr has none gets the warning, with its own name,
     * also where Radarr has the titles of another folder, because the path mapping may be wrong for
     * that folder alone. The closing line of the run counts them by the folder.
     */
    public function testALibraryFolderWithoutAMatchWarnsWhereAnotherFolderMatches(): void
    {
        $this->seedSecondFolder(10);

        $stats = $this->service()->syncForceForDirectories('radarr', $this->libraries, preferBulkPathLookup: true);

        self::assertSame(3, $stats->getUpdated());
        self::assertSame([['Movies' => 10], [], ['Movies' => ['/lib/Movies/Kids' => 10]]], [$stats->unlisted()->byConnection(), $stats->unlisted()->connectionsWithoutAny(), $stats->unlisted()->foldersWithoutAny()]);
        $warnings = $this->noMatchWarnings();
        self::assertCount(1, $warnings, implode("\n", $warnings));
        self::assertStringStartsWith('Movies matched none of the 10 titles in /lib/Movies/Kids. It answered every request, so the usual cause is a missing or wrong path mapping.', $warnings[0]);
        self::assertStringContainsString(SettingsPath::Connections->then('Path Mappings'), $warnings[0]);
    }

    /** A connection that has none of any folder is warned of once, and not once for each folder. */
    public function testAConnectionWithoutAnyMatchWarnsOnceWhateverFoldersItHas(): void
    {
        $this->seedSecondFolder(10);
        $this->held = [];

        $stats = $this->service()->syncForceForDirectories('radarr', $this->libraries, preferBulkPathLookup: true);

        self::assertSame([['Movies' => 13], []], [$stats->unlisted()->connectionsWithoutAny(), $stats->unlisted()->foldersWithoutAny()]);
        $warnings = $this->noMatchWarnings();
        self::assertCount(1, $warnings, implode("\n", $warnings));
        self::assertStringStartsWith('Movies matched none of the 13 titles this scan asked it about, under /lib/Movies, /lib/Movies/Kids.', $warnings[0]);
    }

    /**
     * A folder that was not read whole says nothing: one with a title Radarr did not answer for, one
     * of which the pass left a title out, one with a title Radarr has, and one of nine titles.
     */
    public function testAFolderThatWasNotReadWholeStaysQuiet(): void
    {
        $this->seedSecondFolder(11);
        $kids = array_map(static fn(int $id): string => '/lib/Movies/Kids/Kid ' . $id . ' (2002)', range(101, 111));
        $asked = [...$this->titlePaths(3), ...$kids];

        $this->storeRemoteId(111, 500);
        $this->failingIds[500] = true;
        $failed = $this->service()->syncChangedTitles('radarr', $asked);
        self::assertSame([1, 10, []], [$failed->getFailed(), $failed->unlisted()->total(), $failed->unlisted()->foldersWithoutAny()]);
        self::assertSame([], $this->noMatchWarnings(), 'Radarr did not answer for a title of the folder.');

        $this->failingIds = [];
        self::assertSame([], $this->service()->syncChangedTitles('radarr', array_slice($asked, 0, 13))->unlisted()->foldersWithoutAny());
        self::assertSame([], $this->noMatchWarnings(), 'The pass did not ask about one title of the folder.');

        self::assertSame([], $this->service()->syncForceForDirectories('radarr', $this->libraries, skipTitleIds: [111])->unlisted()->foldersWithoutAny());
        self::assertSame([], $this->noMatchWarnings(), 'The pass left one title of the folder for later.');

        $this->execute("UPDATE media_files SET deleted_at = '2026-01-01 00:00:00' WHERE id = 111");
        self::assertSame(['/lib/Movies/Kids' => 10], $this->service()->syncChangedTitles('radarr', array_slice($asked, 0, 13))->unlisted()->foldersWithoutAny()['Movies'] ?? [], 'A title without a file is no title a scan asks about.');

        $this->held[901] = $kids[10];
        self::assertSame([], $this->service()->syncForceForDirectories('radarr', $this->libraries)->unlisted()->foldersWithoutAny());
        self::assertSame([], $this->noMatchWarnings(), 'Radarr has the title without a file, so it knows the folder.');

        $this->held[900] = $kids[0];
        self::assertSame([], $this->service()->syncChangedTitles('radarr', array_slice($asked, 0, 13))->unlisted()->foldersWithoutAny());
        self::assertSame([], $this->noMatchWarnings(), 'Radarr has a title of the folder.');
    }

    /**
     * A library folder whose titles Radarr has under another path keeps them as managed by Radarr,
     * and the warning and the closing line name that path, because the path mapping is what is
     * wrong. Radarr finds them by their TMDB IDs in the list it already sent.
     */
    public function testAFolderRadarrHasUnderAnotherPathKeepsItsTitlesAndNamesThePath(): void
    {
        $this->seedSecondFolder(10);
        $this->holdKidsAt('/movies/Kids', range(101, 110));

        $stats = $this->service()->syncForceForDirectories('radarr', $this->libraries, preferBulkPathLookup: true);

        self::assertSame([['Movies' => ['/lib/Movies/Kids' => 10]], [10, ['/movies/Kids']], []], [$stats->unlisted()->foldersWithoutAny(), $stats->unlisted()->elsewhere('Movies', '/lib/Movies/Kids'), $stats->unlisted()->others()]);
        $warnings = $this->noMatchWarnings();
        self::assertCount(1, $warnings, implode("\n", $warnings));
        self::assertStringStartsWith('Movies has the 10 titles in /lib/Movies/Kids under another folder, /movies/Kids, so Tabularr keeps them as managed by Movies. Most often Movies and Tabularr see the same folders under different paths, and a path mapping tells Tabularr which of its folders each path of Movies is.', $warnings[0]);
        self::assertSame(10, $this->db->querySingle('SELECT count(*) FROM mediamanager_titles WHERE media_title_id > 100'), 'Every title of the folder is still managed.');
        self::assertSame(1, $this->catalogDownloads(), 'Nothing new is asked of Radarr.');
    }

    /** Where Radarr has only some of the folder's titles under another path, those stay, the others go, and the text gives the true number. */
    public function testOnlyTheTitlesRadarrHasUnderAnotherPathStay(): void
    {
        $this->seedSecondFolder(10);
        $this->holdKidsAt('/movies/Kids', range(101, 107));
        foreach ([108, 109, 110] as $id) {
            $this->storeRemoteId($id, 600 + $id);
            $this->execute('UPDATE media_titles SET tmdb_id = :tmdb WHERE id = :id', [':tmdb' => 9600 + $id, ':id' => $id]);
        }

        $stats = $this->service()->syncForceForDirectories('radarr', $this->libraries, preferBulkPathLookup: true);

        self::assertSame([7, ['/movies/Kids']], $stats->unlisted()->elsewhere('Movies', '/lib/Movies/Kids'));
        $warnings = $this->noMatchWarnings();
        self::assertCount(1, $warnings, implode("\n", $warnings));
        self::assertStringStartsWith('Movies has 7 of the 10 titles in /lib/Movies/Kids under another folder, /movies/Kids, so Tabularr keeps those 7 as managed by Movies. It does not have the other 3.', $warnings[0]);
        self::assertSame(range(101, 107), $this->managedKids());
    }

    /**
     * A folder whose titles Radarr does not have, because nobody added them there or a person
     * deleted them, names no path mapping and writes no warning. The titles it held are let go, and
     * the closing line counts them as any title Radarr does not have.
     */
    public function testAFolderRadarrDoesNotHaveNamesNoPathMapping(): void
    {
        $this->seedSecondFolder(10);
        foreach (range(101, 110) as $id) {
            $this->storeRemoteId($id, 600 + $id);
            $this->execute('UPDATE media_titles SET tmdb_id = :tmdb WHERE id = :id', [':tmdb' => 9600 + $id, ':id' => $id]);
        }

        $stats = $this->service()->syncForceForDirectories('radarr', $this->libraries, preferBulkPathLookup: true);

        self::assertSame([[], [], ['Movies' => 10], false], [$this->noMatchWarnings(), $stats->unlisted()->foldersWithoutAny(), $stats->unlisted()->others(), $stats->unlisted()->hintsAtAPathMapping()]);
        self::assertSame([], $this->managedKids(), 'The titles Radarr held are let go, as before.');
    }

    /**
     * A title Radarr let go keeps the TMDB ID it was held with among the facts of that holding, so
     * the next sync still tells that Radarr does not have the folder's titles, and says nothing,
     * where no other source gave the title the ID.
     */
    public function testAFolderRadarrLetGoStaysQuietAtTheNextSync(): void
    {
        $this->seedSecondFolder(10);
        foreach (range(101, 110) as $id) {
            $this->execute(
                'INSERT INTO mediamanager_titles (media_title_id, connection_id, service, remote_id, tmdb_id, remote_updated_at, created_at, updated_at) '
                . 'VALUES (:title, 1, \'radarr\', :remote, :tmdb, :at, :at, :at)',
                [':title' => $id, ':remote' => (string) (600 + $id), ':tmdb' => 9600 + $id, ':at' => '2026-01-01 00:00:00'],
            );
        }

        $first = $this->service()->syncForceForDirectories('radarr', $this->libraries, preferBulkPathLookup: true);
        self::assertSame([[], [], ['Movies' => 10]], [$this->managedKids(), $this->noMatchWarnings(), $first->unlisted()->others()]);
        self::assertSame(0, $this->db->querySingle('SELECT count(*) FROM media_titles WHERE tmdb_id IS NOT NULL AND id > 100'), 'Only Radarr gave the titles their ID.');

        $next = $this->service()->syncForceForDirectories('radarr', $this->libraries, preferBulkPathLookup: true);
        self::assertSame([[], ['Movies' => 10]], [$this->noMatchWarnings(), $next->unlisted()->others()]);
    }

    /**
     * The same film in a second library folder is no title under another path, because Radarr's
     * item belongs to the title in the first folder, and a folder whose titles Radarr holds at a
     * folder Tabularr can see was moved there, so the mapping is right. Neither names a path mapping.
     */
    public function testAnItemOfAnotherTitleOrAtAFolderOnDiskIsNoTitleUnderAnotherPath(): void
    {
        $this->seedSecondFolder(10);
        foreach (range(101, 110) as $id) {
            $this->execute('UPDATE media_titles SET tmdb_id = :tmdb WHERE id = :id', [':tmdb' => 9000 + 200 + ($id % 3) + 1, ':id' => $id]);
        }

        $stats = $this->service()->syncForceForDirectories('radarr', $this->libraries, preferBulkPathLookup: true);
        self::assertSame([[], ['Movies' => 10]], [$this->noMatchWarnings(), $stats->unlisted()->others()], 'Radarr holds each such film at a title of /lib/Movies.');

        $moved = PathNormalizer::normalize($this->createTemporaryDirectory('moved'));
        $this->held = array_filter($this->held, static fn(int $id): bool => $id < 300, ARRAY_FILTER_USE_KEY);
        foreach (range(101, 110) as $id) {
            mkdir($moved . '/Kid ' . $id . ' (2002)', 0777, true);
            $this->held[400 + $id] = $moved . '/Kid ' . $id . ' (2002)';
            $this->execute('UPDATE media_titles SET tmdb_id = :tmdb WHERE id = :id', [':tmdb' => 9400 + $id, ':id' => $id]);
        }
        $stats = $this->service()->syncForceForDirectories('radarr', $this->libraries, preferBulkPathLookup: true);
        self::assertSame([[], ['Movies' => 10]], [$this->noMatchWarnings(), $stats->unlisted()->others()], 'The folders Radarr holds them at are on disk.');
    }

    /** A folder no title of which holds a TMDB ID cannot be told, so the warning of before stays. */
    public function testAFolderWithoutAnyIdKeepsTheWarningOfBefore(): void
    {
        $this->seedSecondFolder(10);
        foreach (range(101, 110) as $id) {
            $this->held[500 + $id] = '/movies/Kids/Kid ' . $id . ' (2002)';
        }

        $stats = $this->service()->syncForceForDirectories('radarr', $this->libraries, preferBulkPathLookup: true);

        self::assertSame([['Movies' => ['/lib/Movies/Kids' => 10]], null], [$stats->unlisted()->foldersWithoutAny(), $stats->unlisted()->elsewhere('Movies', '/lib/Movies/Kids')]);
        self::assertStringStartsWith('Movies matched none of the 10 titles in /lib/Movies/Kids. It answered every request, so the usual cause', $this->noMatchWarnings()[0] ?? '');
    }

    /** A share that does not answer about the folder an item leads to tells nothing, so the warning of before stays and holds no run. */
    public function testASilentShareTellsNothing(): void
    {
        $this->seedSecondFolder(10);
        $this->holdKidsAt('//nas/movies/Kids', range(101, 110));
        $this->guard = ProbeGuardFactory::silentShare('//nas/movies');

        $stats = $this->service()->syncForceForDirectories('radarr', $this->libraries, preferBulkPathLookup: true);

        self::assertSame([['Movies' => ['/lib/Movies/Kids' => 10]], null], [$stats->unlisted()->foldersWithoutAny(), $stats->unlisted()->elsewhere('Movies', '/lib/Movies/Kids')]);
        self::assertStringContainsString('It answered every request, so the usual cause', $this->noMatchWarnings()[0] ?? '');
    }

    /**
     * A connection with one library folder has none of any title, so its own warning follows the
     * same three cases: it names the path Radarr has them under, or says nothing where Radarr does
     * not have them, and it keeps every title it held either way.
     */
    public function testAConnectionWithoutAnyMatchFollowsTheSameCases(): void
    {
        for ($id = 1; $id <= 10; $id++) {
            $this->seedTitle($id);
            $this->storeRemoteId($id, 100 + $id);
            $this->execute('UPDATE media_titles SET tmdb_id = :tmdb WHERE id = :id', [':tmdb' => 9100 + $id, ':id' => $id]);
            $this->held[100 + $id] = '/movies/Movie ' . $id . ' (2001)';
        }

        $stats = $this->service()->syncForceForDirectories('radarr', $this->libraries, preferBulkPathLookup: true);
        self::assertSame([['Movies' => 10], [10, ['/movies']]], [$stats->unlisted()->connectionsWithoutAny(), $stats->unlisted()->elsewhere('Movies')]);
        $warnings = $this->spy->messagesAt(LogLevel::Warning);
        self::assertCount(1, $warnings, implode("\n", $warnings));
        self::assertStringStartsWith('Movies has the 10 titles in /lib/Movies under another folder, /movies, so Tabularr keeps them as managed by Movies.', $warnings[0]);
        self::assertSame(10, $this->db->querySingle('SELECT count(*) FROM mediamanager_titles'));

        $this->held = [];
        $stats = $this->service()->syncForceForDirectories('radarr', $this->libraries, preferBulkPathLookup: true);
        self::assertSame([[], ['Movies' => 10], []], [$stats->unlisted()->connectionsWithoutAny(), $stats->unlisted()->others(), $this->spy->messagesAt(LogLevel::Warning)]);
        self::assertSame(10, $this->db->querySingle('SELECT count(*) FROM mediamanager_titles'), 'A connection that lists none of the titles it holds keeps them all, as before.');
    }

    /**
     * A connection that holds fewer titles than the warning of a folder needs and lists none of
     * them follows the same three cases, because it keeps all of them and would otherwise say a
     * path mapping is the usual cause: Radarr does not have them, as after a person deleted every
     * one, so nothing names a path mapping, or it has them under another path, which is named.
     */
    public function testASmallConnectionThatListsNoneOfItsTitlesFollowsTheSameCases(): void
    {
        for ($id = 1; $id <= 5; $id++) {
            $this->seedTitle($id);
            $this->storeRemoteId($id, 100 + $id);
            $this->execute('UPDATE media_titles SET tmdb_id = :tmdb WHERE id = :id', [':tmdb' => 9100 + $id, ':id' => $id]);
        }
        $this->held[900] = '/movies/Another Film (1999)';

        $stats = $this->service()->syncForceForDirectories('radarr', $this->libraries, preferBulkPathLookup: true);

        self::assertSame([[], [], ['Movies' => 5], false], [$this->spy->messagesAt(LogLevel::Warning), $stats->unlisted()->connectionsWithoutAny(), $stats->unlisted()->others(), $stats->unlisted()->hintsAtAPathMapping()]);
        self::assertSame(5, $this->db->querySingle('SELECT count(*) FROM mediamanager_titles'), 'A connection that lists none of the titles it holds keeps them all, as before.');

        for ($id = 1; $id <= 5; $id++) {
            $this->held[100 + $id] = '/movies-small/Movie ' . $id . ' (2001)';
        }
        $stats = $this->service()->syncForceForDirectories('radarr', $this->libraries, preferBulkPathLookup: true);

        self::assertSame([5, ['/movies-small']], $stats->unlisted()->elsewhere('Movies'));
        $warnings = $this->spy->messagesAt(LogLevel::Warning);
        self::assertCount(1, $warnings, implode("\n", $warnings));
        self::assertStringStartsWith('Movies has the 5 titles in /lib/Movies under another folder, /movies-small, so Tabularr keeps them as managed by Movies.', $warnings[0]);
        self::assertSame(5, $this->db->querySingle('SELECT count(*) FROM mediamanager_titles'));
    }

    /**
     * A Radarr on Windows lists its folders with backslashes, so the path it has titles under is
     * named that way, as a person sees it in Radarr.
     */
    public function testThePathRadarrHasTitlesUnderIsSpelledAsRadarrSpellsIt(): void
    {
        $this->seedSecondFolder(10);
        $this->holdKidsAt('Q:\\Films\\Kids', range(101, 110));
        foreach (range(101, 110) as $id) {
            $this->held[500 + $id] = 'Q:\\Films\\Kids\\Kid ' . $id . ' (2002)';
        }

        $stats = $this->service()->syncForceForDirectories('radarr', $this->libraries, preferBulkPathLookup: true);

        self::assertSame([10, ['Q:\\Films\\Kids']], $stats->unlisted()->elsewhere('Movies', '/lib/Movies/Kids'));
        self::assertStringStartsWith('Movies has the 10 titles in /lib/Movies/Kids under another folder, Q:\\Films\\Kids, so', $this->noMatchWarnings()[0] ?? '');
    }

    /**
     * A title is never held through an ID it no longer holds: the TMDB ID a Radarr held a title with
     * until it let it go counts only where the title holds none of its own, so a film Radarr has
     * under another path by that old ID keeps no title whose sources now agree on another film.
     */
    public function testATitleIsNeverHeldThroughAnIdItNoLongerHolds(): void
    {
        $this->seedSecondFolder(10);
        foreach (range(101, 110) as $id) {
            $this->execute('UPDATE media_titles SET tmdb_id = :tmdb WHERE id = :id', [':tmdb' => 9700 + $id, ':id' => $id]);
            $this->execute(
                'INSERT INTO mediamanager_released_titles (media_title_id, connection_id, service, tmdb_id, released_at) VALUES (:title, 1, \'radarr\', :tmdb, :at)',
                [':title' => $id, ':tmdb' => 9500 + $id, ':at' => '2026-01-01 00:00:00'],
            );
            $this->held[500 + $id] = '/movies/Kids/Kid ' . $id . ' (2002)';
        }

        $stats = $this->service()->syncForceForDirectories('radarr', $this->libraries, preferBulkPathLookup: true);

        self::assertSame([[], null, ['Movies' => 10]], [$this->noMatchWarnings(), $stats->unlisted()->elsewhere('Movies', '/lib/Movies/Kids'), $stats->unlisted()->others()]);
        self::assertSame([], $this->managedKids());
    }

    /**
     * A Radarr whose database was built anew gave its films other IDs, so the ID Tabularr stored for
     * each title now names another film there. A title kept under another path takes the ID of the
     * film Radarr has it as, found by its TMDB ID, so a later change sent to Radarr by that ID, such
     * as an edit of the title or its tags, reaches that film and no other.
     */
    public function testATitleKeptUnderAnotherPathTakesTheIdRadarrHoldsItBy(): void
    {
        $this->seedSecondFolder(10);
        $this->holdKidsAt('/movies/Kids', range(101, 110));
        $this->execute('UPDATE mediamanager_titles SET remote_id = CAST(CAST(remote_id AS INTEGER) + 1 AS TEXT) WHERE media_title_id > 100');

        $stats = $this->service()->syncForceForDirectories('radarr', $this->libraries, preferBulkPathLookup: true);

        self::assertSame([10, ['/movies/Kids']], $stats->unlisted()->elsewhere('Movies', '/lib/Movies/Kids'));
        $ids = [];
        $rows = $this->db->query('SELECT media_title_id, remote_id FROM mediamanager_titles WHERE media_title_id > 100 ORDER BY media_title_id');
        while ($rows !== false && ($row = $rows->fetchArray(SQLITE3_NUM)) !== false) {
            $ids[Cast::toInt($row[0])] = Cast::toString($row[1]);
        }
        self::assertSame(array_combine(range(101, 110), array_map(static fn(int $id): string => (string) (500 + $id), range(101, 110))), $ids);
    }

    /**
     * A record in Radarr's list that carries no ID of Radarr's own is no movie it holds, as a record
     * it only looked up is none, so no row without that ID is written for a title, and such a row
     * cannot go while the connection keeps every other title.
     */
    public function testARecordWithoutRadarrsOwnIdIsNoMatch(): void
    {
        $this->seedTitle(1);
        $this->held[101] = $this->titlePath(1);
        $this->withoutId[101] = true;

        $stats = $this->service()->syncForceForDirectories('radarr', $this->libraries, preferBulkPathLookup: true);

        self::assertSame([0, 1], [$stats->getUpdated() + $stats->getUnchanged(), $stats->unlisted()->total()]);
        self::assertSame(0, $this->db->querySingle('SELECT count(*) FROM mediamanager_titles'));
    }

    /**
     * A large pass asks Radarr about each title once, by the TMDB ID in its folder name, and the
     * next pass reads each by the ID Radarr gave it, so no title is asked about twice.
     */
    public function testALargePassAsksAboutEachTitleOnce(): void
    {
        $this->folderIds = true;
        $paths = [];
        for ($id = 1; $id <= 1000; $id++) {
            $path = self::LIBRARY . '/Film ' . $id . ' (2001) {tmdb-' . (9000 + $id) . '}';
            $this->seedTrackedFile($id, $path . '/Film.mkv', 'Film ' . $id);
            $paths[] = $path;
            $this->held[$id] = $path;
        }
        $service = $this->service();

        $first = $service->syncChangedTitles('radarr', $paths);
        $asked = $this->lookups();
        $this->requests = [];
        $second = $service->syncChangedTitles('radarr', $paths);

        self::assertSame([1000, 1000, 1000, 0], [$first->getUpdated() + $first->getUnchanged(), count($asked), count(array_unique($asked)), $this->catalogDownloads()], 'Each title is asked once in the pass.');
        self::assertSame([1000, 0, 1000], [$second->getUpdated() + $second->getUnchanged(), count($this->lookups()), count($this->itemReads())], 'The next pass reads each title by its stored ID.');
    }

    /** @return list<string> the lookups by ID Radarr was asked */
    private function lookups(): array
    {
        return array_values(array_filter($this->requests, static fn(string $url): bool => str_contains($url, '/movie/lookup?')));
    }

    /**
     * Radarr holds each of these Kids titles under `$folder`, as a sync with a working mapping left
     * it, by the TMDB ID each title holds.
     *
     * @param list<int> $titleIds
     */
    private function holdKidsAt(string $folder, array $titleIds): void
    {
        foreach ($titleIds as $id) {
            $this->held[500 + $id] = $folder . '/Kid ' . $id . ' (2002)';
            $this->storeRemoteId($id, 500 + $id);
            $this->execute('UPDATE media_titles SET tmdb_id = :tmdb WHERE id = :id', [':tmdb' => 9500 + $id, ':id' => $id]);
        }
    }

    /** @return list<int> the titles of the Kids folder Radarr still manages */
    private function managedKids(): array
    {
        $ids = [];
        $rows = $this->db->query('SELECT media_title_id FROM mediamanager_titles WHERE media_title_id > 100 ORDER BY media_title_id');
        while ($rows !== false && ($row = $rows->fetchArray(SQLITE3_NUM)) !== false) {
            $ids[] = Cast::toInt($row[0]);
        }

        return $ids;
    }

    /** Three movies Radarr has in one library folder, and `$count` it does not have in a second one inside the first. */
    private function seedSecondFolder(int $count): void
    {
        $this->libraries = [self::LIBRARY, self::LIBRARY . '/Kids'];
        for ($id = 1; $id <= 3; $id++) {
            $this->seedTitle($id);
            $this->held[200 + $id] = $this->titlePath($id);
        }
        for ($id = 101; $id <= 100 + $count; $id++) {
            $this->seedTrackedFile($id, '/lib/Movies/Kids/Kid ' . $id . ' (2002)/Kid ' . $id . '.mkv', 'Kid ' . $id);
        }
    }

    /** An unmatched folder Radarr holds movies below warns once, naming the folder, the count and one of them. */
    public function testAnUnmatchedFolderWithMoviesBelowItWarnsOnce(): void
    {
        $this->seedCollections();
        $this->held[301] = self::LIBRARY . '/Collections/Star Wars/A New Hope (1977)';
        $this->held[302] = self::LIBRARY . '/Collections/Star Wars/The Empire Strikes Back (1980)';
        $this->held[303] = self::LIBRARY . '/Collections/Alien/Alien (1979)';

        $stats = $this->service()->syncChangedTitles('radarr', [self::LIBRARY . '/Collections']);

        self::assertSame([0, 1], [$stats->getFailed(), $stats->unlisted()->total()]);
        self::assertSame([
            'Movies holds 3 movies below /lib/Movies/Collections, such as Star Wars/A New Hope (1977), and Tabularr '
            . 'reads that folder as one title. Set where its titles are with a Title Folder Exception on its library '
            . 'path, under ' . NameMark::of(SettingsPath::Libraries->value) . '.',
        ], $this->itemsBelowWarnings());
    }

    /** A Radarr on Windows reports its own paths, which the path mapping translates before the folder is looked up. */
    public function testAMappedRadarrWarnsInTheLocalPathAndItsOwnSpelling(): void
    {
        $this->pathMappings = [['remote' => 'D:/Movies', 'local' => self::LIBRARY]];
        $this->seedCollections();
        $this->held[301] = 'D:\\Movies\\Collections\\Star Wars\\A New Hope (1977)';
        $this->held[302] = 'D:\\Movies\\Collections\\Alien\\Alien (1979)';

        $this->service()->syncChangedTitles('radarr', [self::LIBRARY . '/Collections']);

        self::assertSame([
            'Movies holds 2 movies below /lib/Movies/Collections, such as Star Wars/A New Hope (1977), and Tabularr '
            . 'reads that folder as one title. Set where its titles are with a Title Folder Exception on its library '
            . 'path, under ' . NameMark::of(SettingsPath::Libraries->value) . '.',
        ], $this->itemsBelowWarnings());
    }

    /** A title Radarr holds at its own folder is matched, so the movies below it raise nothing. */
    public function testATitleMatchedExactlyStaysQuiet(): void
    {
        $this->seedCollections();
        $this->held[300] = self::LIBRARY . '/Collections';
        $this->held[301] = self::LIBRARY . '/Collections/Star Wars/A New Hope (1977)';

        $stats = $this->service()->syncChangedTitles('radarr', [self::LIBRARY . '/Collections']);

        self::assertSame(0, $stats->getFailed());
        self::assertSame([], $this->itemsBelowWarnings());
    }

    /** A catalog that failed to download cannot say what sits below a title, so the pass stays quiet. */
    public function testAPassWithoutTheCatalogStaysQuiet(): void
    {
        $this->seedCollections();
        $this->held[301] = self::LIBRARY . '/Collections/Star Wars/A New Hope (1977)';
        $this->catalogFails = true;

        $stats = $this->service()->syncChangedTitles('radarr', [self::LIBRARY . '/Collections']);

        self::assertSame(1, $stats->getFailed());
        self::assertSame(1, $this->catalogDownloads());
        self::assertSame([], $this->itemsBelowWarnings());
    }

    /** A pass hands every context it resolved to the root folder recorder, once. */
    public function testThePassRecordsTheRootFoldersOfItsConnections(): void
    {
        $this->seedCollections();
        $recorder = $this->createMock(ServarrRootFolderRecorder::class);
        $recorder->expects(self::once())->method('recordFor')->with(self::callback(
            static fn(array $contexts): bool => $contexts !== []
                && array_filter($contexts, static fn(mixed $context): bool => !$context instanceof ServarrContext || !$context->isRadarr()) === [],
        ));
        $this->rootFolderRecorder = $recorder;

        $this->service()->syncChangedTitles('radarr', [self::LIBRARY . '/Collections']);
    }

    /**
     * A pass sends each connection the folders it owes before it reads the connection, once
     * per connection, so a title that moved while Radarr did not answer matches its new folder.
     */
    public function testThePassSendsEachConnectionItsOwedFoldersFirst(): void
    {
        $this->seedCollections();
        $owed = $this->createMock(ServarrOwedPathSender::class);
        $owed->expects(self::once())->method('sendOwed')->with(self::callback(
            static fn(ServarrContext $context): bool => $context->isRadarr(),
        ))->willReturn(0);
        $this->owedPaths = $owed;

        $this->service()->syncChangedTitles('radarr', [self::LIBRARY . '/Collections']);
    }

    /**
     * Ten new titles the history names are each read by the id of their import, and the
     * catalog is never downloaded, while the stored ids of their neighbors are read as before.
     */
    public function testNewTitlesTheHistoryNamesAreReadByTheirImportWithoutTheCatalog(): void
    {
        for ($id = 1; $id <= 12; $id++) {
            $this->seedTitle($id);
            $this->held[100 + $id] = $this->titlePath($id);
            if ($id <= 2) {
                $this->storeRemoteId($id, 100 + $id);
            } else {
                $this->imported(100 + $id, $this->titlePath($id) . '/Movie ' . $id . '.mkv');
            }
        }

        $stats = $this->service()->syncChangedTitles('radarr', $this->titlePaths(12));

        self::assertSame(12, $stats->getUpdated() + $stats->getUnchanged());
        self::assertSame(0, $this->catalogDownloads());
        self::assertSame(1, $this->historyReads());
        self::assertCount(12, $this->itemReads());
        self::assertSame('112', $this->db->querySingle('SELECT remote_id FROM mediamanager_titles WHERE media_title_id = 12'));
        self::assertContains('Found 10 titles in the history of Movies, so its catalog was not downloaded.', $this->spy->messagesAt(LogLevel::Verbose));
    }

    /** The history is read newest first, one page of the size the setting names at a time. */
    public function testTheHistoryIsReadNewestFirstAPageAtATime(): void
    {
        $this->seedTitle(1);

        $this->service()->syncChangedTitles('radarr', $this->titlePaths(1));

        $reads = array_values(array_filter($this->requests, static fn(string $url): bool => str_contains($url, '/history?')));
        self::assertCount(1, $reads);
        parse_str((string) parse_url($reads[0], PHP_URL_QUERY), $query);
        self::assertSame([
            'page' => '1',
            'pageSize' => (string) SettingsRegistry::SERVARR_HISTORY_LOOKUP_PAGE_SIZE,
            'sortKey' => 'date',
            'sortDirection' => 'descending',
        ], $query);
    }

    /** A title the history finds is written with the same rows the catalog gives it. */
    public function testATitleFoundInTheHistoryGetsTheRowsTheCatalogGivesIt(): void
    {
        $this->seedTitle(1);
        $this->held[101] = $this->titlePath(1);
        $this->imported(101, $this->titlePath(1) . '/Movie 1.mkv');

        $this->service()->syncChangedTitles('radarr', $this->titlePaths(1));
        self::assertSame(0, $this->catalogDownloads());
        $throughHistory = $this->writtenRows();

        $this->forgetWrittenRows();
        $this->history = [];
        $this->requests = [];
        $this->service()->syncChangedTitles('radarr', $this->titlePaths(1));
        self::assertSame(1, $this->catalogDownloads());

        self::assertNotSame([], $throughHistory['mediamanager_titles']);
        self::assertSame($this->writtenRows(), $throughHistory);
    }

    /**
     * A folder the history names two movies under, a movie the service now holds at another
     * folder, and a movie the service no longer holds each leave their title to the catalog,
     * which finds the first and answers the other two as titles it does not hold.
     */
    public function testAHistoryThatDoesNotSettleTheTitleKeepsTheCatalog(): void
    {
        for ($id = 1; $id <= 3; $id++) {
            $this->seedTitle($id);
        }
        $this->held[101] = $this->titlePath(1);
        $this->imported(101, $this->titlePath(1) . '/Movie 1.mkv');
        $this->imported(201, $this->titlePath(1) . '/Movie 1 Extended.mkv');
        $this->held[201] = self::LIBRARY . '/Elsewhere (2001)';
        $this->held[102] = self::LIBRARY . '/Moved Away (2001)';
        $this->imported(102, $this->titlePath(2) . '/Movie 2.mkv');
        $this->imported(103, $this->titlePath(3) . '/Movie 3.mkv');

        $stats = $this->service()->syncChangedTitles('radarr', $this->titlePaths(3));

        self::assertSame(1, $this->catalogDownloads());
        self::assertSame(1, $stats->getUpdated() + $stats->getUnchanged());
        self::assertSame([0, 2], [$stats->getFailed(), $stats->unlisted()->total()]);
        self::assertSame('101', $this->db->querySingle('SELECT remote_id FROM mediamanager_titles WHERE media_title_id = 1'));
        self::assertSame(2, $this->db->querySingle('SELECT count(*) FROM mediamanager_title_absences'));
        self::assertSame(['http://radarr.fixture/api/v3/movie/102', 'http://radarr.fixture/api/v3/movie/103'], $this->itemReads());
        self::assertSame(0, $this->failures->count());
    }

    /**
     * A history that cannot be read is no answer about the title, so the catalog decides it and
     * a title the catalog does not hold is recorded as one Radarr answered about.
     */
    public function testAFailedHistoryReadLeavesTheTitleToTheCatalog(): void
    {
        $this->seedTitle(1);
        $this->seedTitle(2);
        $this->held[102] = $this->titlePath(2);
        $this->historyFails = true;

        $stats = $this->service()->syncChangedTitles('radarr', $this->titlePaths(2));

        self::assertSame(1, $this->catalogDownloads());
        self::assertSame(1, $this->historyReads());
        self::assertSame(1, $stats->getUpdated() + $stats->getUnchanged());
        self::assertSame([0, 1], [$stats->getFailed(), $stats->unlisted()->total()]);
        self::assertSame(1, $this->db->querySingle('SELECT count(*) FROM mediamanager_title_absences'));
    }

    /**
     * A Radarr on Windows names the imported file in its own spelling, with backslashes and
     * another letter case, which the path mapping and the service's path keys translate, so the
     * title is found in the history without the catalog.
     */
    public function testAMappedRadarrOnWindowsIsFoundInItsHistory(): void
    {
        $this->pathMappings = [['remote' => 'D:/Movies', 'local' => self::LIBRARY]];
        $this->seedTitle(1);
        $this->held[101] = 'D:\\Movies\\Movie 1 (2001)';
        $this->imported(101, 'D:\\MOVIES\\Movie 1 (2001)\\Movie 1.mkv');

        $stats = $this->service()->syncChangedTitles('radarr', $this->titlePaths(1));

        self::assertSame(1, $stats->getUpdated() + $stats->getUnchanged());
        self::assertSame(0, $this->catalogDownloads());
        self::assertSame('101', $this->db->querySingle('SELECT remote_id FROM mediamanager_titles WHERE media_title_id = 1'));
    }

    /** A pass whose titles all hold a stored id the service answers reads no history. */
    public function testStoredIdsReadNoHistory(): void
    {
        $this->seedTitle(1);
        $this->held[101] = $this->titlePath(1);
        $this->storeRemoteId(1, 101);

        $this->service()->syncChangedTitles('radarr', $this->titlePaths(1));

        self::assertSame(0, $this->historyReads());
        self::assertSame(0, $this->catalogDownloads());
    }

    /**
     * A scan over selected paths reads nothing outside them, so a title that neither an id nor the
     * history finds is left for the next scan of its library rather than looked for in the
     * downloaded catalog, and nothing records that Radarr does not hold it.
     */
    public function testAScanOverSelectedPathsDownloadsNoCatalog(): void
    {
        $this->seedTitle(1);
        $this->held[101] = $this->titlePath(1);

        $fence = ScanFence::selected([$this->titlePath(1)]);
        $stats = $this->service()->syncChangedTitlesForScan('radarr', $fence->select($this->titlePaths(1)));

        self::assertSame(0, $this->catalogDownloads());
        self::assertSame(0, $stats->getUpdated() + $stats->getUnchanged());
        self::assertSame(0, (int) $this->db->querySingle('SELECT COUNT(*) FROM mediamanager_titles'));
        self::assertSame(0, (int) $this->db->querySingle('SELECT COUNT(*) FROM mediamanager_title_absences'));
        self::assertContains('Left for the next scan of its library, because a scan over selected paths downloads no catalog: ' . $this->titlePath(1), $this->spy->messagesAt(LogLevel::Verbose));
    }

    /** The same title in a scan of every library is found in the catalog, as before. */
    public function testAScanOfEveryLibraryFindsTheTitleInTheCatalog(): void
    {
        $this->seedTitle(1);
        $this->held[101] = $this->titlePath(1);

        $this->service()->syncChangedTitlesForScan('radarr', ScanFence::everyLibrary()->select($this->titlePaths(1)));

        self::assertSame(1, $this->catalogDownloads());
        self::assertSame('101', $this->db->querySingle('SELECT remote_id FROM mediamanager_titles WHERE media_title_id = 1'));
    }

    /** A quick sync of one folder downloads no catalog either, and a quick sync of every library does. */
    public function testAQuickSyncOfOneFolderDownloadsNoCatalog(): void
    {
        $this->seedTitle(1);
        $this->held[101] = $this->titlePath(1);

        $this->service()->syncQuick('radarr', $this->titlePath(1));
        self::assertSame(0, $this->catalogDownloads());

        $this->service()->syncQuick('radarr');
        self::assertSame(1, $this->catalogDownloads());
    }

    /** A whole-library pass that prefers the catalog downloads it and reads no history. */
    public function testAWholeLibraryPassKeepsTheCatalog(): void
    {
        $this->seedTitle(1);
        $this->held[101] = $this->titlePath(1);
        $this->imported(101, $this->titlePath(1) . '/Movie 1.mkv');

        $this->service()->syncForce(preferBulkPathLookup: true);

        self::assertSame(0, $this->historyReads());
        self::assertSame(1, $this->catalogDownloads());
    }

    /**
     * A pass that Radarr stops answering in the middle, and a pass that is stopped in the middle
     * as a killed worker is, each leave a state from which the next scan's owed read writes the
     * rows a pass nobody disturbed writes. The fault is placed at every request of the pass in
     * turn, for a title with a stored id, four new titles the history names, and one new title
     * only the catalog names, and no disturbed pass records that Radarr does not hold a title.
     * The fake Radarr lists no file of a movie, so a title it answered for is read again later,
     * and the next owed read reads the titles the disturbed pass got no answer for.
     */
    public function testAPassDisturbedAtAnyRequestIsCompletedByTheNextOwedRead(): void
    {
        $this->keepsOwedReads = true;
        for ($id = 1; $id <= 6; $id++) {
            $this->seedTitle($id);
            $this->held[100 + $id] = $this->titlePath($id);
            if ($id >= 2 && $id <= 5) {
                $this->imported(100 + $id, $this->titlePath($id) . '/Movie ' . $id . '.mkv');
            }
        }
        $start = function (): void {
            $this->forgetWrittenRows();
            $this->storeRemoteId(1, 101);
            $this->db->exec("DELETE FROM scan_owed_work_items WHERE reason = 'media-manager-read'");
            $this->oweReads($this->titlePaths(6));
            $this->requests = [];
            $this->unansweredFrom = 0;
            $this->stoppedAt = 0;
        };
        $sorted = function (): array {
            $rows = $this->writtenRows();
            foreach ($rows as &$tableRows) {
                usort($tableRows, static fn(array $a, array $b): int => json_encode($a, JSON_THROW_ON_ERROR) <=> json_encode($b, JSON_THROW_ON_ERROR));
            }

            return $rows;
        };
        $service = $this->service();
        $start();
        $service->syncOwedTitles('radarr', ScanFence::everyLibrary());
        $undisturbed = $sorted();
        $requests = count($this->requests);
        self::assertCount(6, $undisturbed['mediamanager_titles']);
        self::assertSame(1, $this->historyReads());
        self::assertSame(1, $this->catalogDownloads());

        $stopped = 0;
        foreach (['unansweredFrom', 'stoppedAt'] as $fault) {
            for ($request = 1; $request <= $requests; $request++) {
                $start();
                $this->{$fault} = $request;
                try {
                    $this->service()->syncOwedTitles('radarr', ScanFence::everyLibrary());
                    // @phpstan-ignore catch.swallowedException (the throw stands in for a process that ends at this request)
                } catch (\RuntimeException) {
                    $stopped++;
                }
                $where = sprintf('with %s at request %d of %d, %s', $fault, $request, $requests, $this->requests[$request - 1] ?? '');
                self::assertSame([], $this->writtenRows()['mediamanager_title_absences'], 'A disturbed pass recorded a title as not in Radarr, ' . $where);

                $this->unansweredFrom = 0;
                $this->stoppedAt = 0;
                $this->service()->syncOwedTitles('radarr', ScanFence::everyLibrary());

                self::assertSame($undisturbed, $sorted(), 'The next owed read did not complete the pass, ' . $where);
            }
        }
        self::assertSame($requests, $stopped, 'Every request of the pass was the place of one stop.');
    }

    /** Records Radarr's import of a file into the movie with this id, an hour ago. */
    private function imported(int $movieId, string $file): void
    {
        $this->history[] = [
            'id' => count($this->history) + 1,
            'movieId' => $movieId,
            'eventType' => 'downloadFolderImported',
            'date' => gmdate('Y-m-d\TH:i:s\Z', time() - 3600),
            'sourceTitle' => 'Release.2001.1080p',
            'data' => ['importedPath' => $file, 'droppedPath' => '/downloads/' . basename($file)],
        ];
    }

    private function historyReads(): int
    {
        return count(array_filter($this->requests, static fn(string $url): bool => str_contains($url, '/history?')));
    }

    /**
     * The page of the history a paged read asks for, newest first, as the manager answers it.
     *
     * @param list<array<string, mixed>> $records the history, oldest first
     */
    private static function historyPage(string $url, array $records): string
    {
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $page = max(1, Cast::toInt($query['page'] ?? 1));
        $size = max(1, Cast::toInt($query['pageSize'] ?? 10));

        return json_encode([
            'page' => $page,
            'pageSize' => $size,
            'sortKey' => 'date',
            'sortDirection' => 'descending',
            'totalRecords' => count($records),
            'records' => array_slice(array_reverse($records), ($page - 1) * $size, $size),
        ], JSON_THROW_ON_ERROR);
    }

    /**
     * Every row the pass wrote to the media manager tables, without the moments it wrote them.
     *
     * @return array<string, list<array<string, mixed>>>
     */
    private function writtenRows(): array
    {
        $rows = [];
        foreach (self::WRITTEN_TABLES as $table) {
            $rows[$table] = [];
            $result = $this->db->query('SELECT * FROM ' . $table . ' ORDER BY 1');
            self::assertNotFalse($result);
            while (($row = $result->fetchArray(SQLITE3_ASSOC)) !== false) {
                $rows[$table][] = array_filter(
                    $row,
                    static fn(string $column): bool => $column !== 'id' && !str_ends_with($column, '_at'),
                    ARRAY_FILTER_USE_KEY,
                );
            }
        }

        return $rows;
    }

    private function forgetWrittenRows(): void
    {
        foreach (self::WRITTEN_TABLES as $table) {
            $this->execute('DELETE FROM ' . $table);
        }
    }

    /** Seeds `Collections` as one title, as a path read one folder down sees a collection folder. */
    private function seedCollections(): void
    {
        $this->seedTrackedFile(1, self::LIBRARY . '/Collections/Star Wars/A New Hope (1977)/A New Hope.mkv', 'Collections');
        $this->execute('UPDATE media_titles SET title_path = :path WHERE id = 1', [':path' => self::LIBRARY . '/Collections']);
    }

    /** @return list<string> */
    private function itemsBelowWarnings(): array
    {
        return array_values(array_filter(
            $this->spy->messagesAt(LogLevel::Warning),
            static fn(string $message): bool => str_contains($message, 'Title Folder Exception'),
        ));
    }

    private function titlePath(int $id): string
    {
        return self::LIBRARY . '/Movie ' . $id . ' (2001)';
    }

    /** @return list<string> */
    private function titlePaths(int $count): array
    {
        return array_map($this->titlePath(...), range(1, $count));
    }

    private function seedTitle(int $id): void
    {
        $this->seedTrackedFile($id, $this->titlePath($id) . '/Movie ' . $id . '.mkv', 'Movie ' . $id);
    }

    /** Stores the satellite row an earlier pass wrote for this connection. */
    private function storeRemoteId(int $mediaTitleId, int $remoteId): void
    {
        $this->execute(
            'INSERT INTO mediamanager_titles (media_title_id, connection_id, service, remote_id, remote_updated_at, created_at, updated_at) '
            . 'VALUES (:title, 1, \'radarr\', :remote, :at, :at, :at)',
            [':title' => $mediaTitleId, ':remote' => (string) $remoteId, ':at' => '2026-01-01 00:00:00'],
        );
    }

    /** @return list<string> */
    private function itemReads(): array
    {
        return array_values(array_filter(
            $this->requests,
            static fn(string $url): bool => preg_match('#/api/v3/movie/\d+$#', $url) === 1,
        ));
    }

    private function catalogDownloads(): int
    {
        return count(array_keys($this->requests, self::CATALOG_URL, true));
    }

    /** @return list<string> */
    private function noMatchWarnings(): array
    {
        return array_values(array_filter(
            $this->spy->messagesAt(LogLevel::Warning),
            static fn(string $message): bool => str_contains($message, 'matched none of') || str_contains($message, ' under another folder') || str_contains($message, ' under other folders'),
        ));
    }

    /** @return array<array-key, mixed> The recorded movie record, held at the folder and id given. */
    private function movie(int $id, string $path): array
    {
        $movie = self::fixture('radarr', 'item-detail')->bodyArray();
        $movie['id'] = $id;
        $movie['path'] = $path;
        $movie['folderName'] = $path;
        $movie['title'] = basename($path);
        $movie['tmdbId'] = 9000 + $id;
        unset($movie['movieFile']);

        return $movie;
    }

    /** Builds real clients and repositories around a Radarr that holds `$held`. */
    private function service(): ServarrSyncService
    {
        $this->spy = new SpyLogger();
        $this->logger = $this->spy;
        $http = $this->http(function (string $url): array {
            if ($this->stoppedAt > 0 && count($this->requests) === $this->stoppedAt) {
                // @phpstan-ignore throw.outsideBootstrap (the throw stands in for a process that ends at this request)
                throw new \RuntimeException('The pass was stopped at request ' . $this->stoppedAt . '.');
            }
            if ($this->unansweredFrom > 0 && count($this->requests) >= $this->unansweredFrom) {
                return [503, ''];
            }
            if ($url === self::CATALOG_URL) {
                if ($this->catalogFails) {
                    return [503, ''];
                }
                $catalog = [];
                foreach ($this->held as $id => $path) {
                    $movie = $this->movie($id, $path);
                    if (isset($this->withoutId[$id])) {
                        unset($movie['id']);
                    }
                    $catalog[] = $movie;
                }
                return [200, json_encode($catalog, JSON_THROW_ON_ERROR)];
            }
            if (preg_match('#/movie/lookup\?term=tmdb(?::|%3A)(\d+)#', $url, $match) === 1) {
                $id = (int) $match[1] - 9000;
                return [200, isset($this->held[$id]) ? json_encode([$this->movie($id, $this->held[$id])], JSON_THROW_ON_ERROR) : '[]'];
            }
            if (str_contains($url, '/history?')) {
                return $this->historyFails ? [503, ''] : [200, self::historyPage($url, $this->history)];
            }
            if (str_ends_with($url, '/system/status')) {
                return [200, '{"appName":"Radarr"}'];
            }
            if (preg_match('#/api/v3/movie/(\d+)$#', $url, $match) === 1) {
                $id = (int) $match[1];
                if (isset($this->failingIds[$id])) {
                    return [503, ''];
                }
                $path = $this->held[$id] ?? null;
                return $path === null ? [404, ''] : [200, json_encode($this->movie($id, $path), JSON_THROW_ON_ERROR)];
            }
            return [200, '[]'];
        });

        $factory = new SqliteRunnerFactory();
        $repository = new MediaManagerSatelliteRepository($this->main, $this->logger, $factory, self::createStub(VersionedCache::class), new MediaIdentityRepository($this->main, $this->logger, $factory), resultHandler: new ResultHandler($this->logger));
        $meta = ServarrTypeMeta::forType('radarr');
        if ($meta === null) {
            self::fail('Radarr has no Servarr type.');
        }
        $contexts = self::createStub(ServarrContextProcessor::class);
        $mappings = $this->pathMappings;
        $contexts->method('create')->willReturnCallback(static fn(string $path): ServarrContext => new ServarrContext($meta, $path, 'http://radarr.fixture', 'fixture-token', 1, 'Movies', $mappings));
        $contexts->method('extractExternalId')->willReturnCallback(fn(string $path): ?string => $this->folderIds ? (string) (FolderIdParser::parse($path)['tmdb'] ?? '') ?: null : null);
        $contexts->method('coveredLibraryPaths')->willReturnCallback(fn(): array => $this->libraries);
        $merge = self::createStub(MetadataMergeService::class);
        $merge->method('mergeTitles')->willReturn(Result::successWithInt(0));
        $failures = $this->failures = new ServarrFetchFailureTracker();
        $policy = self::createStub(ScanExclusionPolicyFactory::class);
        $policy->method('current')->willReturn(ScanExclusionPolicy::fromLists([], [], [], []));
        $itemClient = new ServarrItemClient($this->logger, $http, $failures);

        return ServarrSyncGraph::service(
            $this->logger,
            $contexts,
            new ServarrBulkClient($this->logger, $http, $failures),
            $itemClient,
            new ServarrLookupClient($this->logger, $http, $failures, $itemClient),
            new ServarrTagClient($this->logger, $http, $failures),
            new SonarrEpisodeClient($this->logger, $http, $failures),
            new LidarrAlbumClient($this->logger, $http, $failures),
            new LidarrTrackClient($this->logger, $http, $failures),
            new LidarrTrackFileClient($this->logger, $http, $failures),
            new ServarrFilesClient($this->logger, $http, $failures),
            $repository,
            new MediaManagerTitleRepository($this->main, $this->logger, $factory, new TitleNameRepository($this->main, $this->logger, $factory)),
            new MediaManagerTitleAbsenceRepository($this->main, $this->logger, $factory),
            new ServarrQualityProfileClient($this->logger, $http, $failures),
            $merge,
            new MediaWriteTransaction($this->main, $this->logger, $factory),
            new ResultHandler($this->logger),
            $failures,
            self::createStub(LidarrArtistResolver::class),
            $policy,
            new ServarrCustomFormatClient($http, $this->logger),
            $this->rootFolderRecorder ?? self::createStub(ServarrRootFolderRecorder::class),
            $this->owedPaths ?? self::createStub(ServarrOwedPathSender::class),
            $this->keepsOwedReads ? $this->owedReads($factory) : self::createStub(\App\MediaManager\MediaManagerOwedReads::class),
            self::createConfiguredStub(\App\Library\Identity\AbsoluteEpisodeLinks::class, ['linkTitle' => \App\Core\Models\Result::successWithArray([])]),
            self::createConfiguredStub(\App\MediaManager\SonarrFilePlacer::class, ['place' => \App\Core\Models\Result::successWithArray(['files' => [], 'entries' => []]), 'withAnotherFilesRecord' => \App\Core\Models\Result::successWithArray([])]),
            new ServarrHistoryLookup(new ServarrHistoryClient($this->logger, $http, $failures), $this->logger),
            new ServarrTitlesElsewhere(new MediaIdentityRepository($this->main, $this->logger, $factory), $this->guard ?? ProbeGuardFactory::probesEverything(), new ResultHandler($this->logger)),
            runReads: $this->runReads,
        );
    }
}
