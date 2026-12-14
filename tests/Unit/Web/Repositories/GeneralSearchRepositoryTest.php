<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Repositories;

use App\Config\Model\Library;
use App\Config\Model\LibraryKind;
use App\Config\Model\LibraryPath;
use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\GeneralSearchIndexSchema;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Utils\SystemMonotonicClock;
use App\Core\Utils\TitleNormalizer;
use App\Web\Models\GeneralSearchResult;
use App\Web\Repositories\GeneralSearchCloseMatches;
use App\Web\Repositories\GeneralSearchFamilies;
use App\Web\Repositories\GeneralSearchFileScan;
use App\Web\Repositories\GeneralSearchRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Config\FixedLibraryRegistry;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\PrepareRecordingSqliteConnection;

/**
 * Covers {@see GeneralSearchRepository}. The paging and artwork-decoration layer that
 * sits on top of {@see GeneralSearchQueryBuilder}.
 *
 * The builder's SQL has its own test; what lives only here is the repository's own
 * arithmetic and merging: the deliberate `limit + 1` overfetch that answers "is there
 * another page?", the slice that must hide that extra row from callers, and the batched
 * artwork lookup whose failure has to degrade instead of taking the dropdown down with
 * it. All of it runs against a real FTS-indexed SQLite database, so a change that makes
 * the SQL and the PHP disagree cannot pass by mocking the disagreement away.
 */
final class GeneralSearchRepositoryTest extends TestCase
{
    private PrepareRecordingSqliteConnection $db;
    private SpyLogger $logger;
    private GeneralSearchRepository $repository;

    protected function setUp(): void
    {
        parent::setUp();

        $this->db = new PrepareRecordingSqliteConnection(':memory:');
        foreach ([
            'CREATE TABLE media_titles (
                id INTEGER PRIMARY KEY, kind TEXT, title TEXT, title_normalized TEXT, artist TEXT,
                title_path TEXT, release_year INTEGER, tvdb_id INTEGER, tmdb_id INTEGER, imdb_id TEXT,
                musicbrainz_artist_id TEXT, musicbrainz_release_group_id TEXT, musicbrainz_release_id TEXT
            )',
            'CREATE TABLE media_volumes (id INTEGER PRIMARY KEY, media_title_id INTEGER, number INTEGER)',
            'CREATE TABLE media_entries (
                id INTEGER PRIMARY KEY, media_title_id INTEGER, media_volume_id INTEGER, number INTEGER,
                name TEXT, release_date TEXT, musicbrainz_recording_id TEXT,
                musicbrainz_track_id TEXT, musicbrainz_work_id TEXT
            )',
            'CREATE TABLE people (id INTEGER PRIMARY KEY, name TEXT, musicbrainz_artist_id TEXT)',
            'CREATE TABLE media_title_people (media_title_id INTEGER, person_id INTEGER, role_kind TEXT, provider_connection_id INTEGER, server_connection_id INTEGER)',
            'CREATE TABLE connections (id INTEGER PRIMARY KEY, type TEXT, enabled INTEGER NOT NULL DEFAULT 1, deleted_at TEXT)',
            // The year a person sees and a search by ID read a title's provider rows.
            'CREATE TABLE metadataprovider_titles (id INTEGER PRIMARY KEY, media_title_id INTEGER, connection_id INTEGER, service TEXT, year INTEGER, tmdb_id INTEGER, tvdb_id INTEGER, imdb_id TEXT)',
            // The rule that picks a title's main provider reads the source order and a title's chosen first source.
            'CREATE TABLE app_settings (setting_key TEXT PRIMARY KEY, setting_value TEXT)',
            'CREATE TABLE media_title_metadata_choices (media_title_id INTEGER PRIMARY KEY, first_source TEXT)',
            'CREATE TABLE media_entry_people (media_entry_id INTEGER, person_id INTEGER, role_kind TEXT)',
            'CREATE TABLE media_title_names (
                id INTEGER PRIMARY KEY, media_title_id INTEGER, connection_id INTEGER, kind TEXT,
                language TEXT, name TEXT, name_normalized TEXT
            )',
            'CREATE TABLE mediamanager_titles (
                id INTEGER PRIMARY KEY, media_title_id INTEGER, connection_id INTEGER, service TEXT,
                remote_id TEXT, artwork_flags INTEGER
            )',
            'CREATE TABLE mediaserver_titles (
                id INTEGER PRIMARY KEY, media_title_id INTEGER, connection_id INTEGER, service TEXT,
                library_type TEXT, remote_library_id TEXT, remote_id TEXT, artwork_flags INTEGER,
                matched_another_work INTEGER NOT NULL DEFAULT 0
            )',
            'CREATE TABLE media_items (id INTEGER PRIMARY KEY, media_title_id INTEGER)',
            'CREATE TABLE media_entry_items (
                media_entry_id INTEGER, media_item_id INTEGER, media_title_id INTEGER, position INTEGER
            )',
            'CREATE TABLE media_files (
                id INTEGER PRIMARY KEY, media_item_id INTEGER, library_id INTEGER, file_path TEXT, filename TEXT,
                deleted_at TEXT
            )',
            'CREATE INDEX idx_media_files_sort_filename ON media_files(filename COLLATE NOCASE, id DESC) WHERE deleted_at IS NULL',
            'CREATE TABLE libraries (id INTEGER PRIMARY KEY, kind TEXT)',
        ] as $sql) {
            self::assertTrue($this->db->exec($sql), $this->db->lastErrorMsg());
        }
        foreach (GeneralSearchIndexSchema::ddl() as $sql) {
            self::assertTrue($this->db->exec($sql), $this->db->lastErrorMsg());
        }

        // Five movies that all match the prefix "dark", so the page-boundary tests can
        // ask for fewer than five and observe the overfetch being trimmed.
        self::assertTrue($this->db->exec(
            "INSERT INTO media_titles
                (id, kind, title, title_normalized, artist, title_path, release_year, imdb_id)
             VALUES
                (1, 'movie',  'Dark Alpha',   'dark alpha',   NULL, '/movies/Dark Alpha',   2001, 'tt0000001'),
                (2, 'movie',  'Dark Bravo',   'dark bravo',   NULL, '/movies/Dark Bravo',   2002, NULL),
                (3, 'movie',  'Dark Charlie', 'dark charlie', NULL, '/movies/Dark Charlie', 2003, NULL),
                (4, 'movie',  'Dark Delta',   'dark delta',   NULL, '/movies/Dark Delta',   2004, NULL),
                (5, 'movie',  'Dark Echo',    'dark echo',    NULL, '/movies/Dark Echo',    2005, NULL),
                (6, 'album',  'Discovery',    'discovery',    'Daft Punk', '/music/DP/Disc', 2001, NULL),
                (7, 'series', 'Dark Series',  'dark series',  NULL, '/series/Dark Series',  2006, NULL)",
        ), $this->db->lastErrorMsg());

        // Library presence, per title:
        //   1 to a live file 2 to only a soft-deleted one 3-5 to nothing at all
        // The soft-deleted case is the one a naive EXISTS gets wrong: the row is still
        // there, so "has files" comes back true for a title whose files are in the trash.
        self::assertTrue($this->db->exec(
            "INSERT INTO media_items (id, media_title_id) VALUES (10, 1), (20, 2), (30, 7), (31, 7);
             INSERT INTO media_files (id, media_item_id, file_path, deleted_at) VALUES
                (100, 10, '/movies/Dark Alpha/alpha.mkv', NULL),
                (200, 20, '/movies/Dark Bravo/bravo.mkv', '2026-01-01 00:00:00');",
        ), $this->db->lastErrorMsg());

        // One season with two episodes. "Dark Reckoning" has both parts of a two-part
        // file set, in reverse id order, so the position ordering is observable;
        // "Dark Silence" is the episode the library never got.
        self::assertTrue($this->db->exec(
            "INSERT INTO media_volumes (id, media_title_id, number) VALUES (70, 7, 1);
             INSERT INTO media_entries (id, media_title_id, media_volume_id, number, name) VALUES
                (700, 7, 70, 1, 'Dark Reckoning'),
                (701, 7, 70, 2, 'Dark Silence');
             INSERT INTO media_entry_items (media_entry_id, media_item_id, media_title_id, position) VALUES
                (700, 31, 7, 2),
                (700, 30, 7, 1);
             INSERT INTO media_files (id, media_item_id, file_path, deleted_at) VALUES
                (300, 30, '/series/Dark Series/Season 01/S01E01-part1.mkv', NULL),
                (301, 31, '/series/Dark Series/Season 01/S01E01-part2.mkv', NULL);",
        ), $this->db->lastErrorMsg());

        $this->logger = new SpyLogger();
        $mainDatabase = self::createStub(MainDatabase::class);
        $mainDatabase->method('getDb')->willReturn($this->db);

        $this->repository = new GeneralSearchRepository(
            new SystemMonotonicClock(),
            $mainDatabase,
            $this->logger,
            $runners = new SqliteRunnerFactory(),
            FixedLibraryRegistry::of([
                new Library('movies', 'Movies', '', [new LibraryPath('/movies', 'movie', 1, null, false)]),
                new Library('work', 'work', '', [new LibraryPath('/work', 'unknown', 1, null, false)], LibraryKind::WorkFolder),
            ]),
            new GeneralSearchFileScan(new SystemMonotonicClock(), $mainDatabase, $this->logger, $runners),
            $families = new GeneralSearchFamilies(new SystemMonotonicClock(), $mainDatabase, $this->logger, $runners),
            new GeneralSearchCloseMatches($mainDatabase, $this->logger, $runners, $families),
        );
    }

    protected function tearDown(): void
    {
        @$this->db->close();
        parent::tearDown();
    }

    // The files

    /** A search lists the files whose names start with it, and the walk the others, each once. */
    public function testTheFilesOfASearchComeInTwoParts(): void
    {
        $this->nameFiles();
        $first = $this->repository->search('alpha', ['file'], 10)->getValue()['items'];
        $rest = $this->repository->searchFiles('alpha', ['file'], 10, [$first[0]->entityId])->getValue();

        self::assertSame([100], array_map(static fn(GeneralSearchResult $hit): int => $hit->entityId, $first));
        self::assertSame([300], array_map(static fn(GeneralSearchResult $hit): int => $hit->entityId, $rest['items']));
        self::assertSame([false, true], [$rest['has_more'], $rest['complete']]);
        self::assertSame('/movies/Dark Alpha/alpha.mkv', $first[0]->navigationPath());
    }

    public function testAFullPageOfFilesSaysThereAreMore(): void
    {
        $this->nameFiles();
        $page = $this->repository->searchFiles('alpha', ['file'], 1, [])->getValue();

        self::assertCount(1, $page['items']);
        self::assertTrue($page['has_more']);
        self::assertTrue($page['complete']);
    }

    /** A query the first part answers whole takes no walk, and a list without files none either. */
    public function testOnlyAQueryOfThreeLettersWithFilesOnTakesTheWalk(): void
    {
        self::assertTrue($this->repository->walksFilenames('alp', ['movie', 'file']));
        self::assertFalse($this->repository->walksFilenames('alp', ['movie']));
        self::assertFalse($this->repository->walksFilenames('al', ['file']));
        self::assertFalse($this->repository->walksFilenames('tvdb:5 alpha', ['file']));
        self::assertFalse($this->repository->walksFilenames('aaaaaaaa-1111-4111-8111-aaaaaaaaaaaa', ['file']));
        $this->db->prepared = [];
        self::assertSame([], $this->repository->searchFiles('al', ['file'], 5, [])->getValue()['items']);
        self::assertSame([], $this->repository->searchFiles('alp', ['movie'], 5, [])->getValue()['items']);
        self::assertSame([], $this->db->prepared);
    }

    public function testAFailedReadOfTheFilenamesIsAFailure(): void
    {
        self::assertTrue($this->db->exec('DROP TABLE media_files'));

        self::assertTrue(@$this->repository->searchFiles('alpha', ['file'], 5, [])->isFailure());
    }

    /** Names the fixture's files, whose table the other cases read by path alone. */
    private function nameFiles(): void
    {
        self::assertTrue($this->db->exec(
            "UPDATE media_files SET filename = CASE id WHEN 100 THEN 'alpha.mkv' WHEN 300 THEN 'the alpha.mkv' ELSE 'other.mkv' END",
        ), $this->db->lastErrorMsg());
    }

    // The overfetch boundary

    /**
     * The exact-fill case. Five rows match and five are asked for: the sixth row the
     * repository requested does not exist, so there is no next page. Getting this
     * backwards is the classic off-by-one. It makes the dropdown advertise a "more
     * results" affordance that leads to an empty page on every exhausted search.
     */
    public function testHasMoreIsFalseWhenTheMatchesExactlyFillThePage(): void
    {
        $page = $this->search('dark', ['movie'], 5);

        self::assertCount(5, $page['items']);
        self::assertFalse($page['has_more'], 'Five matches and a page of five is the last page.');
    }

    /**
     * One fewer slot than there are matches. `has_more` flips, and. The half that a
     * `has_more` assertion alone would not catch. The overfetched row is *removed*
     * rather than handed to the caller. A regression that forgets the `array_slice`
     * returns 5 items for a page size of 4 and silently breaks every paging offset.
     */
    public function testTheOverfetchedRowIsTrimmedOffAndNotReturnedToTheCaller(): void
    {
        $page = $this->search('dark', ['movie'], 4);

        self::assertTrue($page['has_more'], 'A fifth match exists beyond a page of four.');
        self::assertCount(4, $page['items'], 'The probe row must never reach the caller.');
    }

    /** The page size is honored all the way down, not just at the boundary. */
    public function testASmallPageReturnsExactlyItsLimit(): void
    {
        $page = $this->search('dark', ['movie'], 2);

        self::assertTrue($page['has_more']);
        self::assertCount(2, $page['items']);
    }

    // The empty-scope short circuit

    /**
     * A blank term and an empty type list both mean "there is nothing to look for".
     * The contract is that neither reaches SQL. The search dropdown fires on every
     * keystroke, so the empty state must not cost a query. The proof is the absence of
     * the completion log line the query path always writes.
     */
    public function testAnEmptyScopeReturnsAnEmptyPageWithoutQuerying(): void
    {
        foreach ([['', ['movie']], ['   ', ['movie']], ['dark', []]] as [$term, $types]) {
            $this->logger->entries = [];
            $page = $this->search($term, $types, 5);

            self::assertSame([], $page['items'], sprintf('term=%s types=%d', var_export($term, true), count($types)));
            self::assertFalse($page['has_more']);
            self::assertSame(
                [],
                $this->completionLogLines(),
                'The empty scope reached the query path — it must short-circuit before SQL.',
            );
        }
    }

    /** The counterpart: a real search does log completion, so the probe above can fail. */
    public function testARealSearchDoesReachTheQueryPath(): void
    {
        $this->logger->entries = [];
        $this->search('dark', ['movie'], 5);

        self::assertCount(
            1,
            $this->completionLogLines(),
            'Without this the empty-scope test would pass even if the log line were deleted.',
        );
    }

    public function testFilenameDashFindsATitleWithAColon(): void
    {
        self::assertTrue($this->db->exec(
            "INSERT INTO media_titles (id, kind, title, title_normalized, title_path)
             VALUES (8, 'series', 'WWE: Unreal', 'wwe: unreal', '/series/WWE - Unreal')",
        ));

        self::assertSame(['found' => ['WWE: Unreal'], 'close' => null], $this->both('WWE - Unreal', ['series'], 5));
    }

    /** @return iterable<string, array{string, string}> */
    public static function completeTitles(): iterable
    {
        yield 'no article' => ['Mandalorian', 'Mandalorian'];
        yield 'the article' => ['mandalorian', 'The Mandalorian'];
        yield 'a article' => ['mandalorian', 'A Mandalorian'];
        yield 'an article' => ['mandalorian', 'An Mandalorian'];
        yield 'accent folding' => ['amelie', 'Amélie'];
        yield 'filename punctuation' => ['WWE - Unreal', 'WWE: Unreal'];
        yield 'connectors' => ['Tom and Jerry', 'Tom & Jerry'];
    }

    #[DataProvider('completeTitles')]
    public function testACompleteTitleDoesNotRunCloseMatchProbes(string $term, string $title): void
    {
        $insert = $this->db->prepare(
            "INSERT INTO media_titles (id, kind, title, title_normalized, title_path)
             VALUES (8, 'series', :title, :normalized, '/series/Exact')",
        );
        self::assertNotFalse($insert);
        $insert->bindValue(':title', $title);
        $insert->bindValue(':normalized', TitleNormalizer::normalize($title));
        $inserted = $insert->execute();
        self::assertNotFalse($inserted);
        $inserted->finalize();
        $insert->close();

        $both = $this->both($term, ['series'], 50);

        self::assertSame($title, $both['found'][0]);
        self::assertNull($both['close']);
    }

    public function testAPartialTitleStillOffersSimilarMatches(): void
    {
        self::assertTrue($this->db->exec(
            "INSERT INTO media_titles (id, kind, title, title_normalized, title_path)
             VALUES (8, 'series', 'The Mandalorian', 'the mandalorian', '/series/Mandalorian'),
                    (9, 'series', 'Mando', 'mando', '/series/Mando')",
        ));

        self::assertSame(['found' => ['The Mandalorian'], 'close' => ['Mando']], $this->both('manda', ['series'], 50));
    }

    public function testACompleteTitleFoundByAProbeEndsTheCandidateSearch(): void
    {
        self::assertTrue($this->db->exec(
            "INSERT INTO media_titles (id, kind, title, title_normalized, title_path)
             VALUES (8, 'series', 'The Mandalorian', 'the mandalorian', '/series/Mandalorian')",
        ));
        $close = $this->repository->searchClose('mandalorian', ['series', 'person', 'episode'], 50, []);

        self::assertTrue($close->isSuccess());
        self::assertSame([], $close->getValue()['items']);
    }

    public function testMissingLetterShowsASelectedTypeAsAnApproximateHit(): void
    {
        self::assertTrue($this->db->exec(
            "INSERT INTO media_titles (id, kind, title, title_normalized, title_path)
             VALUES (8, 'movie', 'Friends', 'friends', '/movies/Friends')",
        ));

        self::assertSame(['found' => [], 'close' => ['Friends']], $this->both('frends', ['movie'], 5));
        self::assertSame(['found' => [], 'close' => []], $this->both('frends', ['series'], 5));
    }

    public function testSwappedLettersInASecondWordFindTheTitle(): void
    {
        self::assertTrue($this->db->exec(
            "INSERT INTO media_titles (id, kind, title, title_normalized, title_path)
             VALUES (8, 'movie', 'Dark Knight', 'dark knight', '/movies/Dark Knight')",
        ));

        self::assertSame(['Dark Knight'], $this->both('dark knigth', ['movie'], 5)['close']);
    }

    public function testWrongLetterFindsTheCloseTitle(): void
    {
        self::assertTrue($this->db->exec(
            "INSERT INTO media_titles (id, kind, title, title_normalized, title_path)
             VALUES (8, 'movie', 'Friends', 'friends', '/movies/Friends')",
        ));

        self::assertSame(['Friends'], $this->both('fruends', ['movie'], 5)['close']);
    }

    public function testTwoEditsFindBoroughsAlongsideExactBurroughsResults(): void
    {
        self::assertTrue($this->db->exec(
            "INSERT INTO media_titles (id, kind, title, title_normalized, title_path)
             VALUES (8, 'series', 'The Boroughs', 'the boroughs', '/series/The Boroughs'),
                    (9, 'series', 'Burroughs: The Movie', 'burroughs: the movie', '/series/Burroughs')",
        ));
        self::assertTrue($this->db->exec(
            "INSERT INTO people (id, name) VALUES (10, 'William Burroughs');
             INSERT INTO media_title_people (media_title_id, person_id, role_kind)
             VALUES (9, 10, 'actor')",
        ));

        self::assertSame(
            ['found' => ['Burroughs: The Movie', 'William Burroughs'], 'close' => ['The Boroughs']],
            $this->both('Burroughs', ['series', 'person'], 5),
        );
    }

    public function testALeadingArticleOnAnEmbeddedExactWordKeepsBoroughs(): void
    {
        self::assertTrue($this->db->exec(
            "INSERT INTO media_titles (id, kind, title, title_normalized, title_path)
             VALUES (8, 'series', 'The Boroughs', 'the boroughs', '/series/The Boroughs'),
                    (9, 'series', 'The Burroughs Movie', 'the burroughs movie', '/series/Burroughs')",
        ));

        self::assertSame(['found' => ['The Burroughs Movie'], 'close' => ['The Boroughs']], $this->both('burroughs', ['series'], 50));
    }

    public function testShorterCloseTitleRanksAheadOfLongerTitlesContainingItsWord(): void
    {
        self::assertTrue($this->db->exec(
            "INSERT INTO media_titles (id, kind, title, title_normalized, title_path)
             VALUES (8, 'movie', 'Dark', 'dark', '/movies/Dark')",
        ));

        self::assertSame('Dark', $this->both('dakr', ['movie'], 5)['close'][0] ?? null);
    }

    public function testExactHitsComeInTheFirstPartAndCloseMatchesAfter(): void
    {
        self::assertTrue($this->db->exec(
            "INSERT INTO media_titles (id, kind, title, title_normalized, title_path)
             VALUES (8, 'movie', 'Dork Alpha', 'dork alpha', '/movies/Dork Alpha')",
        ));

        self::assertSame(
            ['found' => ['Dark Alpha', 'Dark Bravo', 'Dark Charlie', 'Dark Delta', 'Dark Echo'], 'close' => ['Dork Alpha']],
            $this->both('dark', ['movie'], 6),
        );
    }

    public function testAFullExactPageDoesNotAdvertiseSimilarMatches(): void
    {
        self::assertTrue($this->db->exec(
            "INSERT INTO media_titles (id, kind, title, title_normalized, title_path)
             VALUES (8, 'movie', 'Dork Alpha', 'dork alpha', '/movies/Dork Alpha')",
        ));

        $both = $this->both('dark', ['movie'], 4);

        self::assertCount(4, $both['found']);
        self::assertNull($both['close']);
    }

    // Artwork availability decoration

    /**
     * The batched second lookup merges onto the row it belongs to, keyed by
     * `media_title_id`. Both source families are asserted, because they arrive by
     * different routes: Servarr through a plain LEFT JOIN, Plex through the
     * winning-row subquery.
     */
    public function testArtworkAvailabilityIsMergedOntoTheMatchingTitle(): void
    {
        self::assertTrue($this->db->exec('INSERT INTO connections (id) VALUES (1)'), $this->db->lastErrorMsg());
        self::assertTrue($this->db->exec(
            'INSERT INTO mediamanager_titles (id, media_title_id, connection_id, remote_id, artwork_flags, service)
             VALUES (900, 1, 1, 55, 3, \'sonarr\')',
        ), $this->db->lastErrorMsg());
        self::assertTrue($this->db->exec(
            "INSERT INTO mediaserver_titles
                (id, media_title_id, connection_id, service, library_type, remote_library_id, remote_id, artwork_flags)
             VALUES (800, 1, 1, 'plex', 'movie', '2', '4242', 6)",
        ), $this->db->lastErrorMsg());

        $hit = $this->firstHitFor('Dark Alpha');

        self::assertSame(3, $hit->servarrArtworkFlags);
        self::assertTrue($hit->servarrArtworkPresent);
        self::assertSame(['present' => true, 'flags' => 6], $hit->mediaServerArtwork['plex'], 'remote_id 4242 is a present Plex rating key.');

        // A connection that is turned off gives the hit no artwork.
        self::assertTrue($this->db->exec('UPDATE connections SET enabled = 0 WHERE id = 1'), $this->db->lastErrorMsg());
        $hit = $this->firstHitFor('Dark Alpha');

        self::assertNull($hit->servarrArtworkFlags);
        self::assertSame(['present' => false, 'flags' => null], $hit->mediaServerArtwork['plex']);
    }

    /**
     * Jellyfin and Emby arrive through the same winning-row subquery as Plex, one per
     * service. Their item ids are GUID text, so presence is a non-empty `remote_id`
     * other than the `0` placeholder, the test every media server shares.
     */
    public function testJellyfinAndEmbyArtworkIsMergedOntoTheMatchingTitle(): void
    {
        self::assertTrue($this->db->exec('INSERT INTO connections (id) VALUES (3), (4)'), $this->db->lastErrorMsg());
        self::assertTrue($this->db->exec(
            "INSERT INTO mediaserver_titles
                (id, media_title_id, connection_id, service, library_type, remote_library_id, remote_id, artwork_flags)
             VALUES (801, 1, 3, 'jellyfin', 'movie', 'lib', '0769d0280f1284aa2b709a34b4ab861f', 1),
                    (802, 1, 4, 'emby', 'movie', 'lib', '5d1c4a', 4)",
        ), $this->db->lastErrorMsg());

        $hit = $this->firstHitFor('Dark Alpha');

        self::assertSame([
            'plex' => ['present' => false, 'flags' => null],
            'jellyfin' => ['present' => true, 'flags' => 1],
            'emby' => ['present' => true, 'flags' => 4],
        ], $hit->mediaServerArtwork);
    }

    /**
     * A title with no source linked reports every source *absent*, not unknown. This is
     * the discriminating case: if the lookup silently returned nothing for every row, the
     * tests above would still pass on their defaults, but this one pins the zero.
     */
    public function testATitleWithNoLinkedSourcesReportsEverySourceAsAbsent(): void
    {
        $hit = $this->firstHitFor('Dark Alpha');

        self::assertFalse($hit->servarrArtworkPresent);
        self::assertSame([
            'plex' => ['present' => false, 'flags' => null],
            'jellyfin' => ['present' => false, 'flags' => null],
            'emby' => ['present' => false, 'flags' => null],
        ], $hit->mediaServerArtwork);
    }

    /**
     * Artist hits carry no `media_title_id`. They are grouped across albums. They must
     * pass through the artwork stage untouched rather than blowing up the batch or
     * picking up some other row's flags.
     */
    public function testAHitWithoutATitleIdSurvivesTheArtworkStage(): void
    {
        $page = $this->search('daft', ['artist'], 5);

        self::assertCount(1, $page['items']);
        $hit = $page['items'][0];
        self::assertSame('artist', $hit->entityType);
        self::assertSame('Daft Punk', $hit->title);
        self::assertNull($hit->mediaTitleId);
    }

    /**
     * Graceful degradation. `mediamanager_titles` is used *only* by the artwork lookup, so
     * dropping it fails that query and leaves the main search untouched. Precisely the
     * split the class documents. Search must still answer; the artwork masks fall back
     * to "unknown", which is what makes the cover proxy resume fetching on demand.
     */
    public function testSearchStillSucceedsWhenTheArtworkLookupFails(): void
    {
        self::assertTrue($this->db->exec('DROP TABLE mediamanager_titles'), $this->db->lastErrorMsg());

        $page = $this->search('dark', ['movie'], 5);

        self::assertCount(5, $page['items'], 'A failed decoration must not empty the results.');
        $hit = $page['items'][0];
        self::assertNull($hit->servarrArtworkFlags);
        self::assertTrue(
            $hit->servarrArtworkPresent,
            'Unknown must stay the optimistic default so the proxy still tries to fetch.',
        );
    }

    // Library presence

    /**
     * An episode resolves to the file behind it, which is what lets the dropdown open
     * the containing folder and select the row instead of filtering the table down to
     * that one episode.
     *
     * Ordering is asserted, not incidental: a two-part episode must open on part 1, and
     * the fixture inserts the parts with the higher id first so a lookup that forgot
     * `ORDER BY position` returns part 2.
     */
    public function testAnEpisodeResolvesToItsFirstFile(): void
    {
        $hit = $this->firstEntryHitFor('Dark Reckoning');

        self::assertSame('/series/Dark Series/Season 01/S01E01-part1.mkv', $hit->libraryFilePath);
        self::assertSame('/series/Dark Series/Season 01/S01E01-part1.mkv', $hit->navigationPath());
        self::assertTrue($hit->inLibrary);
    }

    /**
     * The Servarr-known-but-never-downloaded episode. It keeps its metadata and still
     * navigates. To the title's folder, since it has no file of its own. But the
     * dropdown has to say so, or the empty table that follows reads as a broken click.
     */
    public function testAnEpisodeWithNoFileIsFlaggedAndFallsBackToTheTitleFolder(): void
    {
        $hit = $this->firstEntryHitFor('Dark Silence');

        self::assertSame('', $hit->libraryFilePath);
        self::assertSame('/series/Dark Series', $hit->navigationPath());
        self::assertFalse($hit->inLibrary);
    }

    /** A title with a live file behind it is in the library. */
    public function testATitleWithALiveFileIsInTheLibrary(): void
    {
        self::assertTrue($this->firstHitFor('Dark Alpha')->inLibrary);
    }

    /**
     * Both ways a title ends up empty. `Dark Charlie` never had a file row; `Dark Bravo`
     * has one that is soft-deleted, and it must not count. Media identity outlives the
     * files, which is exactly why a hit can point at an empty folder in the first place.
     */
    public function testATitleWhoseFilesAreGoneOrTrashedIsNotInTheLibrary(): void
    {
        self::assertFalse($this->firstHitFor('Dark Charlie')->inLibrary, 'No file rows at all.');
        self::assertFalse($this->firstHitFor('Dark Bravo')->inLibrary, 'Its only file is in the trash.');
    }

    /**
     * Artist and person hits span many titles, so presence has no single answer for
     * them. They stay unannotated. And unannotated must read as present, not as a row
     * the dropdown crosses out.
     */
    public function testAHitThatSpansTitlesIsNotFlagged(): void
    {
        $page = $this->search('daft', ['artist'], 5);

        self::assertCount(1, $page['items']);
        self::assertTrue($page['items'][0]->inLibrary);
    }

    /**
     * Graceful degradation, same contract as the artwork stage: losing the presence
     * lookup must not paint the whole library as missing. `media_items` is used only by
     * this stage, so dropping it fails exactly it.
     */
    public function testAFailedPresenceLookupLeavesHitsMarkedPresent(): void
    {
        self::assertTrue($this->db->exec('DROP TABLE media_items'), $this->db->lastErrorMsg());

        $page = $this->search('dark', ['movie'], 5);

        self::assertCount(5, $page['items'], 'A failed decoration must not empty the results.');
        foreach ($page['items'] as $item) {
            self::assertTrue($item->inLibrary, 'Unknown presence must stay optimistic.');
        }
    }

    // Work folders

    /**
     * A work folder's files are hidden from the media table, so its titles are left out of
     * the dropdown, the loose file that is its own title and the folder title alike. A
     * title beside the work folder whose path only starts with the same letters stays.
     */
    public function testAWorkFolderTitleIsLeftOut(): void
    {
        self::assertTrue($this->db->exec(
            "INSERT INTO media_titles (id, kind, title, title_normalized, title_path) VALUES
                (11, 'movie', 'Zephyr Rising', 'zephyr rising', '/movies/Zephyr Rising'),
                (12, NULL,    'Zephyr Rising', 'zephyr rising', '/work/Zephyr Rising.srt'),
                (13, NULL,    'Zephyr Falling', 'zephyr falling', '/work/Zephyr Falling'),
                (14, 'movie', 'Zephyr Workshop', 'zephyr workshop', '/workshop/Zephyr Workshop')",
        ), $this->db->lastErrorMsg());

        $exact = array_map(static fn(GeneralSearchResult $item): string => $item->titlePath, $this->search('zephyr', ['movie'], 10)['items']);
        $close = $this->both('zephir falling', ['movie'], 10)['close'];

        sort($exact);
        self::assertSame(['/movies/Zephyr Rising', '/workshop/Zephyr Workshop'], $exact);
        self::assertSame([], $close, 'A close match is filtered too.');
    }

    // Helpers

    /**
     * @param list<string> $types
     * @return array{items: list<GeneralSearchResult>, has_more: bool, stopped: bool, close_search: bool}
     */
    private function search(string $term, array $types, int $limit): array
    {
        $result = $this->repository->search($term, $types, $limit);
        self::assertTrue($result->isSuccess(), $result->getMessage());

        return $result->getValue();
    }

    /**
     * The titles the list shows, then the close matches it asks for, if it does.
     *
     * @param list<string> $types
     * @return array{found: list<string>, close: list<string>|null}
     */
    private function both(string $term, array $types, int $limit): array
    {
        $first = $this->search($term, $types, $limit);
        $title = static fn(GeneralSearchResult $item): string => $item->title;
        $found = array_map($title, $first['items']);
        if (!$first['close_search']) {
            return ['found' => $found, 'close' => null];
        }
        $shown = array_map(static fn(GeneralSearchResult $item): string => $item->entityType . ':' . $item->entityId, $first['items']);
        $close = $this->repository->searchClose($term, $types, $limit, $shown);
        self::assertTrue($close->isSuccess(), $close->getMessage());

        return ['found' => $found, 'close' => array_map($title, $close->getValue()['items'])];
    }

    private function firstHitFor(string $title): GeneralSearchResult
    {
        foreach ($this->search('dark', ['movie'], 5)['items'] as $item) {
            if ($item->title === $title) {
                return $item;
            }
        }

        self::fail('No search hit titled ' . $title);
    }

    private function firstEntryHitFor(string $name): GeneralSearchResult
    {
        foreach ($this->search('dark', ['episode'], 10)['items'] as $item) {
            if ($item->title === $name) {
                return $item;
            }
        }

        self::fail('No episode hit named ' . $name);
    }

    /** @return list<string> */
    private function completionLogLines(): array
    {
        $lines = [];
        foreach ($this->logger->entries as $entry) {
            $message = $entry['message'];
            if (is_string($message) && str_contains($message, 'Indexed search completed')) {
                $lines[] = $message;
            }
        }

        return $lines;
    }

    /** An empty search asks for no close matches and has no further page. */
    public function testEmptySearchPinsEveryPageMetadataField(): void
    {
        self::assertSame(['items' => [], 'has_more' => false, 'stopped' => false, 'close_search' => false], $this->search('   ', ['movie'], 5));
    }


    /** Close matches skip scopes that require an exact constrained search. */
    #[DataProvider('exactOnlyScopes')]
    public function testExactOnlyScopesDoNotProbeCandidates(string $term): void
    {
        self::assertFalse($this->search($term, ['movie'], 50)['close_search']);
        $this->db->prepared = [];
        self::assertSame([], $this->repository->searchClose($term, ['movie'], 50, [])->getValue()['items']);
        self::assertSame([], $this->db->prepared);
    }

    /** @return iterable<string, array{string}> */
    public static function exactOnlyScopes(): iterable
    {
        yield 'year qualifier' => ['frends 2001'];
        yield 'identifier' => ['imdb:tt0000001 frends'];
        yield 'short word' => ['fru'];
        yield 'a digit' => ['s01e05'];
        yield 'a digit in one of two words' => ['frends 2nite'];
        yield 'five words' => ['friend planet galaxy canyon forest'];
        yield 'long token' => [str_repeat('a', 81)];
    }

    /** The closest name comes first, on a page of one too. */
    public function testTheClosestNameIsTheFirst(): void
    {
        self::assertTrue($this->db->exec("INSERT INTO media_titles (id, kind, title, title_normalized, title_path) VALUES
            (8, 'movie', 'Friends Again', 'friends again', '/movies/Friends Again'),
            (9, 'movie', 'Friends', 'friends', '/movies/Friends')"));

        self::assertSame(['Friends'], $this->both('frends', ['movie'], 1)['close']);
        self::assertSame(['Friends', 'Friends Again'], $this->both('frends', ['movie'], 5)['close']);
    }

    /** A slip in any of the first letters is found. */
    #[DataProvider('slips')]
    public function testASlipAtTheStartIsFound(string $typed, bool $isFound): void
    {
        self::assertTrue($this->db->exec(
            "INSERT INTO media_titles (id, kind, title, title_normalized, title_path)
             VALUES (8, 'movie', 'Interstellar', 'interstellar', '/movies/Interstellar')",
        ));

        self::assertSame($isFound ? ['Interstellar'] : [], $this->both($typed, ['movie'], 5)['close']);
    }

    /** @return iterable<string, array{string, bool}> */
    public static function slips(): iterable
    {
        yield 'a letter left out inside' => ['interstelar', true];
        yield 'the second letter left out' => ['iterstellar', true];
        yield 'the first two swapped' => ['niterstellar', true];
        yield 'a letter before the first' => ['xinterstellar', true];
        yield 'a wrong second letter' => ['imterstellar', true];
        yield 'a wrong first letter' => ['unterstellar', true];
        yield 'the first letter left out' => ['nterstellar', true];
        yield 'a letter too many in second place' => ['ixnterstellar', true];
        yield 'three slips' => ['unrerstelar', false];
    }

    /** A close name that the list shows already is left out. */
    public function testAShownRowIsNoCloseMatch(): void
    {
        self::assertTrue($this->db->exec(
            "INSERT INTO media_titles (id, kind, title, title_normalized, title_path)
             VALUES (8, 'movie', 'Friends', 'friends', '/movies/Friends')",
        ));

        self::assertSame([], $this->repository->searchClose('frends', ['movie'], 5, ['movie:8'])->getValue()['items']);
    }

    /** Titles are looked at first, and people only when no title is close. */
    public function testPeopleAreComparedWhenNoTitleIsClose(): void
    {
        self::assertTrue($this->db->exec(
            "INSERT INTO people (id, name) VALUES (20, 'Nolan Ross');
             INSERT INTO media_title_people (media_title_id, person_id, role_kind) VALUES (1, 20, 'actor')",
        ));

        self::assertSame(['Nolan Ross'], $this->both('nolann', ['movie', 'person'], 5)['close']);
        self::assertTrue($this->db->exec(
            "INSERT INTO media_titles (id, kind, title, title_normalized, title_path)
             VALUES (8, 'movie', 'Nolan', 'nolan', '/movies/Nolan')",
        ));
        self::assertSame(['Nolan'], $this->both('nolann', ['movie', 'person'], 5)['close']);
    }
}
