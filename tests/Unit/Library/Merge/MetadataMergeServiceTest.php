<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Merge;

use App\Config\AppSettingsRepository;
use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\Migration\Steps\V195AlbumYearPlaceholder;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\Schema\CacheSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\ResultHandler;
use App\Library\EpisodeGuard\EpisodeGuard;
use App\Library\Identity\ChangedRows;
use App\Library\Merge\MetadataMergeService;
use App\Library\Merge\MetadataSourcePrecedence;
use PHPUnit\Framework\TestCase;
use SQLite3;
use Tests\Support\MigrationStates;
use Tests\Support\Temp\CreatesTemporaryDirectories;

final class MetadataMergeServiceTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $tempDir;
    private string $now = '2026-07-10 00:00:00';

    protected function setUp(): void
    {
        $this->tempDir = $this->createTemporaryDirectory('merge');
        $this->runMigration();
    }

    public function testMergeMaterializesServarrValuesIntoCanonicalTitle(): void
    {
        $db = $this->db();
        $this->seedConnection($db, 1);
        $this->seedTitle($db, 1, '/lib/Show');
        $this->seedServarrTitle($db, 1, 1, [
            'title' => 'Breaking Bad', 'status' => 'ended', 'year' => 2008,
            'release_date' => '2008-01-20', 'duration' => 2820.0, 'certification' => 'TV-MA',
            'genres_json' => '["Drama","Crime"]', 'studio' => 'AMC', 'original_language' => 'en',
            'rating_imdb' => 9.5, 'rating_tmdb' => 8.9, 'rating_rt_critic' => 96, 'rating_metacritic' => 87,
        ]);

        $written = $this->service()->mergeAll();
        self::assertTrue($written->isSuccess());
        self::assertSame(1, $written->getValue());

        $row = $this->titleRow($db, 1);
        self::assertSame('Breaking Bad', $row['title']);
        self::assertSame('ended', $row['status']);
        self::assertSame(2008, Cast::toInt($row['release_year']));
        self::assertSame('AMC', $row['studio']);
        self::assertSame('en', $row['original_language']);
        self::assertSame(9.5, Cast::toFloat($row['rating_imdb']));
        self::assertSame(96, Cast::toInt($row['rating_rt_critic']));
        self::assertSame(87, Cast::toInt($row['rating_metacritic']));
        self::assertSame('["Drama","Crime"]', $row['genres_json']);
        // duration and rating_tmdb are bound like every other column. Each one that stops
        // being written is a column that silently goes blank on the next merge.
        self::assertSame(2820.0, Cast::toFloat($row['duration']));
        self::assertSame(8.9, Cast::toFloat($row['rating_tmdb']));
        self::assertSame('2008-01-20', $row['release_date']);
        self::assertSame('TV-MA', $row['certification']);
        // title_normalized is recomputed from the merged title.
        self::assertSame('breaking bad', $row['title_normalized']);
    }

    /**
     * mergeAll() resolves the id list and delegates to the chunked mergeTitles() rather
     * than fetching the whole library in one go (14k titles + 136k entry rows on a
     * production server, from a web worker). Seeding past one chunk proves the loop really
     * iterates. A broken chunk walk would merge only the first
     * {@see SettingsRegistry::METADATA_MERGE_CHUNK} titles and silently leave the rest.
     */
    public function testMergeAllSpansMoreTitlesThanASingleChunk(): void
    {
        $db = $this->db();
        $this->seedConnection($db, 1);

        $titleCount = SettingsRegistry::METADATA_MERGE_CHUNK + 5;
        for ($i = 1; $i <= $titleCount; $i++) {
            $this->seedTitle($db, $i, '/lib/Show' . $i);
            $this->seedServarrTitle($db, $i, 1, ['title' => 'Show ' . $i, 'year' => 2000 + ($i % 20)]);
        }

        self::assertSame(
            $titleCount,
            $this->service()->mergeAll()->getValue(),
            'Every title merges, not just the first chunk.',
        );
        // Spot-check a title that can only have been reached by a second chunk.
        self::assertSame(
            'Show ' . $titleCount,
            $this->titleRow($db, $titleCount)['title'],
            'The last title past the chunk boundary materialized too.',
        );
    }

    /**
     * A merge reads the source order once, at its start, and every row takes that order. A read
     * for each row made one settings line 96 percent of a debug log on production, about 712,000
     * lines over two runs of Get Recent Changes from Managers and Servers.
     */
    public function testAMergeOfAThousandRowsReadsTheSourceOrderOnce(): void
    {
        $db = $this->db();
        $this->seedConnection($db, 1);
        $this->seedTitle($db, 1, '/lib/Show');
        $this->seedServarrTitle($db, 1, 1, ['title' => 'Show']);
        $db->exec("INSERT INTO media_volumes (id, media_title_id, number, created_at, updated_at) VALUES (1, 1, 1, '{$this->now}', '{$this->now}')");
        $db->exec('BEGIN');
        for ($i = 1; $i <= 999; $i++) {
            $db->exec("INSERT INTO media_entries (id, media_title_id, media_volume_id, number, created_at, updated_at) VALUES ({$i}, 1, 1, {$i}, '{$this->now}', '{$this->now}')");
            $db->exec("INSERT INTO mediamanager_entries (media_entry_id, connection_id, service, title, created_at, updated_at) VALUES ({$i}, 1, 'sonarr', 'Episode {$i}', '{$this->now}', '{$this->now}')");
        }
        $db->exec('COMMIT');

        $reads = 0;
        $logger = self::createStub(LoggerInterface::class);
        $settings = self::createStub(AppSettingsRepository::class);
        $settings->method('getByKey')->willReturnCallback(static function (string $key) use (&$reads): Result {
            if ($key === MetadataSourcePrecedence::SETTING_KEY) {
                $reads++;
            }
            return Result::successWithArray([]);
        });
        $service = new MetadataMergeService(
            $this->createMainDatabase(),
            new SqliteRunnerFactory(),
            new MetadataSourcePrecedence($settings, new ResultHandler($logger)),
            new ResultHandler($logger),
            $logger,
        );

        self::assertTrue($service->mergeTitles([1])->isSuccess());
        self::assertSame('Show', $this->titleRow($db, 1)['title'], 'The merge ran over the title, its season, and its 999 episodes.');
        $name = $db->querySingle('SELECT name FROM media_entries WHERE id = 999');
        self::assertSame('Episode 999', $name, 'The last episode took its name from its Sonarr row.');
        self::assertSame(1, $reads, 'One merge reads metadata.source_precedence once, not once for each of its 1,000 rows.');
    }

    public function testAMergeReportsItsPositionChunkByChunk(): void
    {
        // A merge that cannot say where it is is indistinguishable from a hang. One
        // chunk costs ~111s on a large library, so a whole-library pass is hours of
        // uncounted work behind a single unchanging progress line, which is exactly how
        // one scan came to be reported as frozen. The per-chunk position is the only
        // evidence the pass is alive, and the total is known before the first chunk runs.
        $db = $this->db();
        $this->seedConnection($db, 1);

        $titleCount = SettingsRegistry::METADATA_MERGE_CHUNK + 5;
        for ($i = 1; $i <= $titleCount; $i++) {
            $this->seedTitle($db, $i, '/lib/Show' . $i);
        }

        /** @var list<array{int, int}> $seen */
        $seen = [];
        $result = $this->service()->mergeAll(
            static function (int $done, int $total) use (&$seen): void {
                $seen[] = [$done, $total];
            },
        );

        self::assertTrue($result->isSuccess());
        self::assertSame([[1, 2], [2, 2]], $seen, 'Each chunk reports its own position against a total known up front.');
    }

    public function testAScopedMergeReportsItsPositionTheSameWay(): void
    {
        // A scoped merge reports the same way a whole-library one does. The caller's
        // progress line must not depend on which entry point was used.
        $db = $this->db();
        $this->seedConnection($db, 1);
        $this->seedTitle($db, 1, '/lib/Show1');

        $seen = [];
        $result = $this->service()->mergeTitles(
            [1],
            static function (int $done, int $total) use (&$seen): void {
                $seen[] = [$done, $total];
            },
        );

        self::assertTrue($result->isSuccess());
        self::assertSame([[1, 1]], $seen);
    }

    public function testRadarrOmittedTvdbPreservesCanonicalWhileOtherIdsMaterialize(): void
    {
        $db = $this->db();
        $this->seedConnection($db, 1);
        $this->seedTitle($db, 1, '/lib/Movie');
        $db->exec("UPDATE media_titles SET tvdb_id = 111, tmdb_id = 222, imdb_id = 'tt-old' WHERE id = 1");
        $this->seedServarrTitle($db, 1, 1, ['title' => 'Movie', 'tmdb_id' => 333, 'imdb_id' => 'tt-new']);

        self::assertSame(1, $this->service()->mergeTitles([1])->getValue());
        $row = $this->titleRow($db, 1);
        self::assertSame(111, Cast::toInt($row['tvdb_id']));
        self::assertSame(333, Cast::toInt($row['tmdb_id']));
        self::assertSame('tt-new', $row['imdb_id']);
    }

    public function testSonarrOmittedTmdbAndImdbPreservesCanonicalWhileTvdbMaterializes(): void
    {
        $db = $this->db();
        $this->seedConnection($db, 1);
        $this->seedTitle($db, 1, '/lib/Show');
        $db->exec("UPDATE media_titles SET tvdb_id = 111, tmdb_id = 222, imdb_id = 'tt-old' WHERE id = 1");
        $this->seedServarrTitle($db, 1, 1, ['title' => 'Show', 'tvdb_id' => 333]);

        self::assertSame(1, $this->service()->mergeTitles([1])->getValue());
        $row = $this->titleRow($db, 1);
        self::assertSame(333, Cast::toInt($row['tvdb_id']));
        self::assertSame(222, Cast::toInt($row['tmdb_id']));
        self::assertSame('tt-old', $row['imdb_id']);
    }

    public function testCanonicalNullRemainsNullWhenEverySourceOmitsExternalIds(): void
    {
        $db = $this->db();
        $this->seedConnection($db, 1);
        $this->seedTitle($db, 1, '/lib/Show');
        $this->seedServarrTitle($db, 1, 1, ['title' => 'Show']);

        self::assertSame(1, $this->service()->mergeTitles([1])->getValue());
        $row = $this->titleRow($db, 1);
        self::assertNull($row['tvdb_id']);
        self::assertNull($row['tmdb_id']);
        self::assertNull($row['imdb_id']);
    }

    public function testPlexOnlySatelliteMaterializesAllExternalIdsThroughMerge(): void
    {
        $db = $this->db();
        $this->seedPlexConnection($db, 2);
        $this->seedTitle($db, 1, '/lib/Movie');
        $this->seedPlexTitle($db, 1, 2, [
            'remote_id' => 900, 'title' => 'Movie', 'tvdb_id' => 111, 'tmdb_id' => 222, 'imdb_id' => 'tt-plex',
        ]);

        self::assertSame(1, $this->service()->mergeTitles([1])->getValue());
        $row = $this->titleRow($db, 1);
        self::assertSame(111, Cast::toInt($row['tvdb_id']));
        self::assertSame(222, Cast::toInt($row['tmdb_id']));
        self::assertSame('tt-plex', $row['imdb_id']);
    }

    public function testConflictingExternalIdsFollowBothPrecedenceOrders(): void
    {
        $db = $this->db();
        $this->seedConnection($db, 1);
        $this->seedPlexConnection($db, 2);
        $this->seedTitle($db, 1, '/lib/Movie');
        $this->seedServarrTitle($db, 1, 1, [
            'title' => 'Movie', 'tvdb_id' => 111, 'tmdb_id' => 222, 'imdb_id' => 'tt-servarr',
        ]);
        $this->seedPlexTitle($db, 1, 2, [
            'remote_id' => 901, 'title' => 'Movie', 'tvdb_id' => 333, 'tmdb_id' => 444, 'imdb_id' => 'tt-plex',
        ]);

        self::assertSame(1, $this->service()->mergeTitles([1])->getValue());
        $row = $this->titleRow($db, 1);
        self::assertSame(111, Cast::toInt($row['tvdb_id']));
        self::assertSame(222, Cast::toInt($row['tmdb_id']));
        self::assertSame('tt-servarr', $row['imdb_id']);

        self::assertSame(1, $this->serviceWithPrecedence(['plex', 'servarr'])->mergeTitles([1])->getValue());
        $row = $this->titleRow($db, 1);
        self::assertSame(333, Cast::toInt($row['tvdb_id']));
        self::assertSame(444, Cast::toInt($row['tmdb_id']));
        self::assertSame('tt-plex', $row['imdb_id']);
    }

    public function testExternalIdMergeIsIdempotentAndLeavesUpdatedAtUnchanged(): void
    {
        $db = $this->db();
        $this->seedConnection($db, 1);
        $this->seedTitle($db, 1, '/lib/Movie');
        $this->seedServarrTitle($db, 1, 1, ['title' => 'Movie', 'tvdb_id' => 111, 'tmdb_id' => 222, 'imdb_id' => 'tt-idempotent']);

        $service = $this->service();
        self::assertSame(1, $service->mergeTitles([1])->getValue());
        $updatedAt = $this->titleRow($db, 1)['updated_at'];

        self::assertSame(0, $service->mergeTitles([1])->getValue());
        self::assertSame($updatedAt, $this->titleRow($db, 1)['updated_at']);
    }

    public function testMergeIsIdempotent(): void
    {
        $db = $this->db();
        $this->seedConnection($db, 1);
        $this->seedTitle($db, 1, '/lib/Show');
        $this->seedServarrTitle($db, 1, 1, ['title' => 'Show', 'studio' => 'HBO', 'rating_imdb' => 8.0]);

        $service = $this->service();
        self::assertSame(1, $service->mergeAll()->getValue(), 'First merge writes the canonical row.');
        self::assertSame(0, $service->mergeAll()->getValue(), 'A second merge is a no-op (nothing changed).');
    }

    /** A scan announces the rows its merge changed, and a merge that changed none names none. */
    public function testAMergeNamesTheRowsItChanged(): void
    {
        $db = $this->db();
        $this->seedConnection($db, 1);
        $this->seedTitle($db, 1, '/lib/Show');
        $this->seedTitle($db, 2, '/lib/Unchanged');
        $this->seedServarrTitle($db, 1, 1, ['title' => 'Show']);
        $db->exec("INSERT INTO media_volumes (id, media_title_id, number, created_at, updated_at) VALUES (10, 1, 1, '{$this->now}', '{$this->now}')");
        $db->exec("INSERT INTO media_entries (id, media_volume_id, media_title_id, number, created_at, updated_at) VALUES (100, 10, 1, 1, '{$this->now}', '{$this->now}'), (101, 10, 1, 2, '{$this->now}', '{$this->now}')");
        $db->exec("INSERT INTO mediamanager_entries (media_entry_id, connection_id, remote_id, title, created_at, updated_at, service) VALUES (100, 1, 555, 'Pilot', '{$this->now}', '{$this->now}', 'sonarr')");
        $db->exec("INSERT INTO connections (id, config_key, name, type) VALUES (2, 'plex_main', 'Plex', 'plex')");
        $db->exec("INSERT INTO mediaserver_volumes (media_volume_id, connection_id, service, remote_id, title, created_at, updated_at) VALUES (10, 2, 'plex', 'v1', 'Season One', '{$this->now}', '{$this->now}')");

        $service = $this->service();
        $changes = new ChangedRows();
        self::assertTrue($service->mergeAll(null, $changes)->isSuccess());
        self::assertSame(['titles' => [1], 'volumes' => [10], 'entries' => [100], 'files' => []], $changes->toArray());

        $again = new ChangedRows();
        self::assertTrue($service->mergeTitles([1, 2], null, $again)->isSuccess());
        self::assertSame([], array_merge(...array_values($again->toArray())));
    }

    public function testMergeLeavesTitleWithoutSatelliteUntouched(): void
    {
        $db = $this->db();
        // A title with no mediamanager_titles row (e.g. a Plex-only or unmatched title):
        // the servarr-only merge has nothing to contribute, so it must not blank it.
        $db->exec("UPDATE media_titles SET title = 'x' WHERE 0");
        $this->seedTitle($db, 5, '/lib/Untracked');
        $db->exec("UPDATE media_titles SET title = 'Keep Me' WHERE id = 5");
        $db->exec("INSERT INTO media_title_details (media_title_id, studio) VALUES (5, 'Existing')");

        self::assertSame(0, $this->service()->mergeAll()->getValue());
        $row = $this->titleRow($db, 5);
        self::assertSame('Keep Me', $row['title']);
        self::assertSame('Existing', $row['studio']);
    }

    public function testMergeSubsetOnlyTouchesGivenTitles(): void
    {
        $db = $this->db();
        $this->seedConnection($db, 1);
        $this->seedTitle($db, 1, '/lib/A');
        $this->seedTitle($db, 2, '/lib/B');
        $this->seedServarrTitle($db, 1, 1, ['title' => 'A merged', 'studio' => 'S1']);
        $this->seedServarrTitle($db, 2, 1, ['title' => 'B merged', 'studio' => 'S2']);

        self::assertSame(1, $this->service()->mergeTitles([1])->getValue());
        self::assertSame('A merged', $this->titleRow($db, 1)['title']);
        self::assertNull($this->titleRow($db, 2)['title'], 'Title 2 was outside the subset and stays unmerged.');
    }

    public function testMergeMaterializesMemberFieldsFromServarrGroupMembers(): void
    {
        $db = $this->db();
        $this->seedConnection($db, 1);
        $this->seedTitle($db, 1, '/lib/Show');
        $this->seedServarrTitle($db, 1, 1, ['title' => 'Show']);
        // Canonical group + member (ordinals only) and its servarr satellite.
        $db->exec("INSERT INTO media_volumes (id, media_title_id, number, created_at, updated_at) VALUES (10, 1, 1, '{$this->now}', '{$this->now}')");
        $db->exec("INSERT INTO media_entries (id, media_volume_id, media_title_id, number, created_at, updated_at) VALUES (100, 10, 1, 1, '{$this->now}', '{$this->now}')");
        $db->exec("INSERT INTO mediamanager_entries (media_entry_id, connection_id, remote_id, title, release_date, duration, created_at, updated_at, service) VALUES (100, 1, 555, 'Pilot', '2008-01-20', 2820.0, '{$this->now}', '{$this->now}', 'sonarr')");

        // Both the title (NULL to 'Show') and the member row are materialized.
        self::assertSame(2, $this->service()->mergeAll()->getValue());

        $res = $db->query('SELECT name, release_date, duration FROM media_entries WHERE id = 100');
        self::assertNotFalse($res);
        $row = $res->fetchArray(SQLITE3_ASSOC);
        self::assertIsArray($row);
        self::assertSame('Pilot', $row['name']);
        self::assertSame('2008-01-20', $row['release_date']);
        self::assertSame(2820.0, Cast::toFloat($row['duration']));
    }

    public function testMergeMaterializesPlexValuesWhenNoServarrPresent(): void
    {
        $db = $this->db();
        $this->seedPlexConnection($db, 2);
        $this->seedTitle($db, 1, '/lib/Movie');
        $this->seedPlexTitle($db, 1, 2, [
            'remote_id' => 900, 'title' => 'Dune', 'year' => 2021, 'originally_available_at' => '2021-10-22',
            'content_rating' => 'PG-13', 'genres_json' => '["Sci-Fi","Adventure"]', 'studio' => 'Legendary',
            'rating_imdb' => 8.0, 'rating_tmdb' => 7.8, 'rating_rt_critic' => 83, 'rating_rt_audience' => 90,
        ]);

        self::assertSame(1, $this->service()->mergeAll()->getValue());

        $row = $this->titleRow($db, 1);
        self::assertSame('Dune', $row['title']);
        self::assertSame(2021, Cast::toInt($row['release_year']));
        self::assertSame('2021-10-22', $row['release_date']);
        self::assertSame('PG-13', $row['certification'], 'Plex content_rating fills canonical certification.');
        self::assertSame('Legendary', $row['studio']);
        self::assertSame(90, Cast::toInt($row['rating_rt_audience']));
        self::assertSame('["Sci-Fi","Adventure"]', $row['genres_json']);
        self::assertSame('dune', $row['title_normalized']);
    }

    public function testServarrWinsSharedFieldWhilePlexFillsRtAudience(): void
    {
        $db = $this->db();
        $this->seedConnection($db, 1);       // sonarr
        $this->seedPlexConnection($db, 2);   // plex
        $this->seedTitle($db, 1, '/lib/Movie');
        $this->seedServarrTitle($db, 1, 1, ['title' => 'From Servarr', 'studio' => 'ServarrStudio']);
        $this->seedPlexTitle($db, 1, 2, ['remote_id' => 901, 'title' => 'From Plex', 'studio' => 'PlexStudio', 'rating_rt_audience' => 77]);

        self::assertSame(1, $this->service()->mergeAll()->getValue());

        $row = $this->titleRow($db, 1);
        // Default precedence is [servarr, plex]: Servarr wins every field it provides.
        self::assertSame('From Servarr', $row['title']);
        self::assertSame('ServarrStudio', $row['studio']);
        // rating_rt_audience is a Plex-only column, so it fills from Plex.
        self::assertSame(77, Cast::toInt($row['rating_rt_audience']));
    }

    /**
     * A movie's Release Date is Radarr's premiere when Radarr has one, and Plex's date when it
     * has none. Radarr's home release never stands in for the premiere.
     */
    public function testAMovieWithNoPremiereInRadarrTakesItsReleaseDateFromPlex(): void
    {
        $db = $this->db();
        $db->exec("INSERT INTO connections (id, config_key, name, type) VALUES (1, 'radarr-1', 'Radarr', 'radarr')");
        $this->seedPlexConnection($db, 2);
        $this->seedTitle($db, 1, '/lib/Premiered (2007)');
        $this->seedTitle($db, 2, '/lib/Unpremiered (2007)');
        $this->seedServarrTitle($db, 1, 1, ['title' => 'Premiered', 'release_date' => '2007-03-03', 'home_release_date' => '2009-02-28']);
        $this->seedServarrTitle($db, 2, 1, ['title' => 'Unpremiered', 'home_release_date' => '2009-02-28']);
        $this->seedPlexTitle($db, 1, 2, ['remote_id' => 902, 'originally_available_at' => '2007-03-10']);
        $this->seedPlexTitle($db, 2, 2, ['remote_id' => 903, 'originally_available_at' => '2007-03-03']);

        self::assertSame(2, $this->service()->mergeAll()->getValue());

        self::assertSame('2007-03-03', $this->titleRow($db, 1)['release_date']);
        self::assertSame('2007-03-03', $this->titleRow($db, 2)['release_date']);
    }

    public function testWinningPlexRowPrefersSectionTypeMatchingKindOverSectionId(): void
    {
        $db = $this->db();
        $this->seedPlexConnection($db, 2);
        $this->seedTitle($db, 1, '/lib/Movie');
        $db->exec("UPDATE media_titles SET kind = 'movie' WHERE id = 1");
        // Two mediaserver_titles rows in ONE connection: a wrong-type section at the LOWER
        // library_id, and the kind-matching section at a higher library_id. Decision-8
        // tiebreak must pick the kind-matching row despite its larger library_id.
        $this->seedPlexTitle($db, 1, 2, ['remote_id' => 10, 'remote_library_id' => 1, 'library_type' => 'series', 'studio' => 'WrongStudio']);
        $this->seedPlexTitle($db, 1, 2, ['remote_id' => 20, 'remote_library_id' => 2, 'library_type' => 'movie', 'studio' => 'RightStudio']);

        self::assertSame(1, $this->service()->mergeAll()->getValue());
        self::assertSame('RightStudio', $this->titleRow($db, 1)['studio']);
    }

    public function testMemberMergeKeepsRefinerRuntimeWhenPlexMatchedButServarrDidNot(): void
    {
        $db = $this->db();
        $this->seedPlexConnection($db, 2);
        $this->seedTitle($db, 1, '/lib/Music/RATM/The Battle of Los Angeles');
        $db->exec("UPDATE media_titles SET kind = 'album' WHERE id = 1");
        // Entry as the tag refiner leaves it: name + exact seconds from mediainfo, no satellites yet.
        $db->exec("INSERT INTO media_volumes (id, media_title_id, number, created_at, updated_at) VALUES (10, 1, 1, '{$this->now}', '{$this->now}')");
        $db->exec("INSERT INTO media_entries (id, media_volume_id, media_title_id, number, name, duration, created_at, updated_at) VALUES (100, 10, 1, 1, 'Testify', 210.685, '{$this->now}', '{$this->now}')");
        // Plex matched the track (album-grain walk enriches entries), Lidarr did not. So the
        // member merge sees p_row_id set but s_duration NULL. Plex renames; duration must survive.
        $db->exec("INSERT INTO mediaserver_entries (media_entry_id, connection_id, service, remote_library_id, remote_id, title, created_at, updated_at) VALUES (100, 2, 'plex', 1, 700, 'Testify (Remastered)', '{$this->now}', '{$this->now}')");

        self::assertSame(1, $this->service()->mergeAll()->getValue());

        $res = $db->query('SELECT name, duration FROM media_entries WHERE id = 100');
        self::assertNotFalse($res);
        $row = $res->fetchArray(SQLITE3_ASSOC);
        self::assertIsArray($row);
        self::assertSame('Testify (Remastered)', $row['name'], 'Plex still wins the name it provides.');
        self::assertSame(210.685, Cast::toFloat($row['duration']), 'No source provides a duration — the refiner value must not be blanked.');
    }

    /**
     * Lidarr reports `duration: 0` for tracks it has no length for. Zero is neither null
     * nor '', so it used to WIN the merge and overwrite the exact seconds mediainfo read
     * off the file, which is how ~11 real tracks lost their length in production. A zero
     * duration is a missing measurement, not a measurement of zero.
     */
    public function testAZeroDurationFromServarrNeverOverwritesAMeasuredOne(): void
    {
        $db = $this->db();
        $this->seedConnection($db, 1);
        $this->seedTitle($db, 1, '/lib/Music/Various/Complete Third');
        $db->exec("UPDATE media_titles SET kind = 'album' WHERE id = 1");
        $this->seedServarrTitle($db, 1, 1, ['title' => 'Complete Third']);
        $db->exec("INSERT INTO media_volumes (id, media_title_id, number, created_at, updated_at) VALUES (10, 1, 1, '{$this->now}', '{$this->now}')");
        $db->exec("INSERT INTO media_entries (id, media_volume_id, media_title_id, number, name, duration, created_at, updated_at) VALUES (100, 10, 1, 1, 'Stroke It Noel (backwards intro)', 129.097, '{$this->now}', '{$this->now}')");
        // Lidarr matched the track but sends 0 for its length.
        $db->exec("INSERT INTO mediamanager_entries (media_entry_id, connection_id, remote_id, title, duration, created_at, updated_at, service) VALUES (100, 1, 900, 'Stroke It Noel (backwards intro)', 0, '{$this->now}', '{$this->now}', 'sonarr')");

        self::assertTrue($this->service()->mergeAll()->isSuccess());

        $res = $db->query('SELECT duration FROM media_entries WHERE id = 100');
        self::assertNotFalse($res);
        $row = $res->fetchArray(SQLITE3_ASSOC);
        self::assertIsArray($row);
        self::assertSame(129.097, Cast::toFloat($row['duration']), 'A zero from Servarr must not beat a measured duration.');
    }

    public function testMergeMaterializesGroupNameFromPlexGroups(): void
    {
        $db = $this->db();
        $this->seedPlexConnection($db, 2);
        $this->seedTitle($db, 1, '/lib/Show');
        $db->exec("INSERT INTO media_volumes (id, media_title_id, number, created_at, updated_at) VALUES (10, 1, 1, '{$this->now}', '{$this->now}')");
        $db->exec("INSERT INTO mediaserver_volumes (media_volume_id, connection_id, service, remote_id, title, created_at, updated_at) VALUES (10, 2, 'plex', 500, 'Book One', '{$this->now}', '{$this->now}')");

        // Only the group row changes. Merge reports 1 written row.
        self::assertSame(1, $this->service()->mergeAll()->getValue());
        $res = $db->query('SELECT name FROM media_volumes WHERE id = 10');
        self::assertNotFalse($res);
        $row = $res->fetchArray(SQLITE3_ASSOC);
        self::assertIsArray($row);
        self::assertSame('Book One', $row['name']);
    }

    // Helpers

    public function testMediaInfoMusicSourceMaterializesCanonicalMusicFields(): void
    {
        $db = $this->db();
        // A music title whose ONLY source is mediainfo tags (no servarr/plex).
        $db->exec("INSERT INTO media_titles (id, title_path, title, artist, kind, created_at, updated_at) VALUES (1, '/lib/Music/M2M/The Big Room', 'The Big Room (folder)', 'M2M (folder)', 'album', '{$this->now}', '{$this->now}')");
        $db->exec("INSERT INTO media_items (id, media_title_id, part_number, created_at, updated_at) VALUES (1, 1, 1, '{$this->now}', '{$this->now}')");
        $db->exec("INSERT INTO media_files (id, media_item_id, library_id, file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES (10, 1, NULL, '/lib/Music/M2M/The Big Room/05 - x.flac', '05 - x.flac', 'flac', 1, 1, '{$this->now}')");
        $db->exec("INSERT INTO mediainfo_music_tags (media_file_id, album, album_performer, release_type, musicbrainz_artist_id, musicbrainz_release_group_id, musicbrainz_release_id, created_at, updated_at) VALUES (10, 'The Big Room', 'M2M', 'Album', 'mb-artist', 'mb-rg', 'mb-rel', '{$this->now}', '{$this->now}')");

        self::assertSame(1, $this->service()->mergeAll()->getValue());

        $row = $this->titleRow($db, 1);
        self::assertSame('The Big Room', $row['title'], 'title ← mediainfo album (over the folder title)');
        self::assertSame('M2M', $row['artist'], 'artist ← mediainfo album_performer (over the folder fallback)');
        self::assertSame('Album', $row['release_kind']);
        self::assertSame('mb-artist', $row['musicbrainz_artist_id']);
        self::assertSame('mb-rg', $row['musicbrainz_release_group_id']);
        self::assertSame('mb-rel', $row['musicbrainz_release_id']);
    }

    /** A set of discs takes its title from its first disc's tag without the disc, as its NFO file does. */
    public function testAnAlbumOfSeveralDiscsTakesItsTitleWithoutTheDisc(): void
    {
        $db = $this->db();
        $db->exec("INSERT INTO media_titles (id, title_path, title, kind, created_at, updated_at) VALUES (1, '/lib/Music/Kelp/Tides', 'Tides (folder)', 'album', '{$this->now}', '{$this->now}')");
        $db->exec("INSERT INTO media_items (id, media_title_id, part_number, created_at, updated_at) VALUES (1, 1, 1, '{$this->now}', '{$this->now}')");
        $db->exec("INSERT INTO media_files (id, media_item_id, library_id, file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES (10, 1, NULL, '/lib/Music/Kelp/Tides/CD1/01 - x.flac', '01 - x.flac', 'flac', 1, 1, '{$this->now}')");
        $db->exec("INSERT INTO mediainfo_music_tags (media_file_id, album, album_performer, created_at, updated_at) VALUES (10, 'Tides (Disc 1)', 'Kelp', '{$this->now}', '{$this->now}')");

        self::assertSame(1, $this->service()->mergeAll()->getValue());

        self::assertSame('Tides', $this->titleRow($db, 1)['title']);
    }

    /**
     * A joined or stray release type from either source lands in the closed vocabulary.
     * The media manager wins here, so the tag value never reaches the title.
     */
    public function testReleaseKindIsClosedWhicheverSourceWins(): void
    {
        $db = $this->db();
        $this->seedConnection($db, 1);
        $this->seedTitle($db, 1, '/lib/Music/A');
        $this->seedServarrTitle($db, 1, 1, ['title' => 'A', 'album_type' => 'album; live']);

        self::assertSame(1, $this->service()->mergeAll()->getValue());
        self::assertSame('Album', $this->titleRow($db, 1)['release_kind']);

        $db->exec("UPDATE mediamanager_titles SET album_type = 'Bootleg' WHERE media_title_id = 1");
        self::assertTrue($this->service()->mergeAll()->isSuccess());
        self::assertSame('Other', $this->titleRow($db, 1)['release_kind']);
    }

    /**
     * Lidarr's `0001-01-01` gave an album the stored year 1. After V195 an album no source dates
     * has no year, and one a media server dates takes the server's year. A stored year from 1000
     * on that no source names stays, as the folder title's does.
     */
    public function testAStoredYearBelowOneThousandThatNoSourceNamesIsNoYear(): void
    {
        $db = $this->db();
        $db->exec("INSERT INTO connections (id, config_key, name, type) VALUES (1, 'lidarr-1', 'Lidarr', 'lidarr')");
        $this->seedPlexConnection($db, 2);
        $this->seedTitle($db, 1, '/lib/Music/Joseph Haydn/Piano Sonatas');
        $this->seedTitle($db, 2, '/lib/Music/Amentes/It Could All Have Vanished (2018)');
        $this->seedTitle($db, 3, '/lib/Music/Nile/Live (2003)');
        $db->exec("UPDATE media_titles SET kind = 'album'");
        $db->exec('UPDATE media_titles SET release_year = 1 WHERE id IN (1, 2)');
        $db->exec('UPDATE media_titles SET release_year = 2003 WHERE id = 3');
        $placeholder = ['year' => 1, 'release_date' => '0001-01-01 00:00:00'];
        $this->seedServarrTitle($db, 1, 1, ['title' => 'Piano Sonatas'] + $placeholder);
        $this->seedServarrTitle($db, 2, 1, ['title' => 'It Could All Have Vanished'] + $placeholder);
        $this->seedServarrTitle($db, 3, 1, ['title' => 'Live']);
        $this->seedPlexTitle($db, 2, 2, ['remote_id' => 900, 'title' => 'It Could All Have Vanished', 'year' => 2018]);
        $logger = self::createStub(LoggerInterface::class);
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($db);

        self::assertTrue((new V195AlbumYearPlaceholder())->apply($db, new SchemaDdlOperations($main, $logger), $logger)->isSuccess());
        self::assertTrue($this->service()->mergeAll()->isSuccess());

        self::assertNull($this->titleRow($db, 1)['release_year'], 'No source dates the album, so the year 1 goes.');
        self::assertSame(2018, Cast::toInt($this->titleRow($db, 2)['release_year']));
        self::assertSame(2003, Cast::toInt($this->titleRow($db, 3)['release_year']), 'A real stored year no source names stays.');
    }

    public function testMediaInfoWithoutAlbumTagKeepsScannerTitleAndFolderArtist(): void
    {
        $db = $this->db();
        $db->exec("INSERT INTO media_titles (id, title_path, title, artist, kind, created_at, updated_at) VALUES (1, '/lib/Music/X/Y', 'Folder Title', 'Folder Artist', 'album', '{$this->now}', '{$this->now}')");
        $db->exec("INSERT INTO media_items (id, media_title_id, part_number, created_at, updated_at) VALUES (1, 1, 1, '{$this->now}', '{$this->now}')");
        $db->exec("INSERT INTO media_files (id, media_item_id, library_id, file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES (10, 1, NULL, '/lib/Music/X/Y/05 - x.flac', '05 - x.flac', 'flac', 1, 1, '{$this->now}')");
        // A mediainfo_music_tags row exists (an ISRC made it music-tagged) but carries no
        // album/album_performer. The scanner title and folder artist must NOT be blanked.
        $db->exec("INSERT INTO mediainfo_music_tags (media_file_id, isrc, created_at, updated_at) VALUES (10, 'USAT12345678', '{$this->now}', '{$this->now}')");

        $db->exec("INSERT INTO media_title_details (media_title_id, first_source) VALUES (1, 'servarr')");

        self::assertSame(0, $this->service()->mergeAll()->getValue(), 'Nothing to change — no destructive blanking.');

        $row = $this->titleRow($db, 1);
        self::assertSame('Folder Title', $row['title']);
        self::assertSame('Folder Artist', $row['artist']);
    }

    /**
     * The zero-duration rule is scoped to `duration` on purpose: a rating of 0 is a real
     * measurement (a critic score of 0%), and widening the rule to every numeric field
     * would drop it. Both halves are asserted here because dropping either one leaves the
     * suite green. The field-name half was unheld until this test.
     */
    public function testZeroIsMissingForDurationAndRealDataForARating(): void
    {
        $db = $this->db();
        $this->seedConnection($db, 1);
        $this->seedTitle($db, 1, '/lib/Movie');
        $this->seedServarrTitle($db, 1, 1, ['title' => 'Movie', 'duration' => 0, 'rating_rt_critic' => 0]);

        self::assertSame(1, $this->service()->mergeTitles([1])->getValue());

        $row = $this->titleRow($db, 1);
        self::assertNull($row['duration'], 'A zero duration is a missing measurement.');
        self::assertNotNull($row['rating_rt_critic'], 'A zero rating is data, not a missing value.');
        self::assertSame(0, Cast::toInt($row['rating_rt_critic']));
    }

    public function testAnEmptyGenreListNeverWinsTheField(): void
    {
        $db = $this->db();
        $this->seedConnection($db, 1);       // servarr, ahead of plex in the default order
        $this->seedPlexConnection($db, 2);
        $this->seedTitle($db, 1, '/lib/Movie');
        $this->seedServarrTitle($db, 1, 1, ['title' => 'Movie', 'genres_json' => '[]']);
        $this->seedPlexTitle($db, 1, 2, ['remote_id' => 902, 'genres_json' => '["Drama"]']);

        self::assertSame(1, $this->service()->mergeTitles([1])->getValue());
        self::assertSame(
            '["Drama"]',
            $this->titleRow($db, 1)['genres_json'],
            'An empty list is not a contribution — the next source in precedence order takes the field.',
        );
    }

    public function testReorderedGenresAreNotAChange(): void
    {
        $db = $this->db();
        $this->seedConnection($db, 1);
        $this->seedTitle($db, 1, '/lib/Show');
        $db->exec("UPDATE media_titles SET title = 'Show' WHERE id = 1");
        $db->exec("INSERT INTO media_title_details (media_title_id, genres_json, first_source, metadata_sources_json) VALUES (1, '[\"Crime\",\"Drama\"]', 'servarr', '{\"sonarr\":2}')");
        // Reordered, padded and duplicated. Every one of those is the same set, and the
        // normalization has to absorb all three or a merge rewrites the row on every run.
        $this->seedServarrTitle($db, 1, 1, ['title' => 'Show', 'genres_json' => '["Drama ","Crime","Crime"]']);

        self::assertSame(
            0,
            $this->service()->mergeTitles([1])->getValue(),
            'Genres compare as a normalized set, so a reordering must not churn updated_at.',
        );
    }

    public function testAGenreAddedToAnExistingListCountsAsAChange(): void
    {
        // The mirror of the test above: the set comparison must still SEE a real
        // difference. Nothing else on this row differs, so genres alone decides, and the
        // added genre is the SECOND entry, so a comparison that only reads the first one
        // would call this row unchanged.
        $db = $this->db();
        $this->seedConnection($db, 1);
        $this->seedTitle($db, 1, '/lib/Show');
        $db->exec("UPDATE media_titles SET title = 'Show' WHERE id = 1");
        $db->exec("INSERT INTO media_title_details (media_title_id, genres_json, first_source) VALUES (1, '[\"Crime\"]', 'servarr')");
        $this->seedServarrTitle($db, 1, 1, ['title' => 'Show', 'genres_json' => '["Crime","Drama"]']);

        self::assertSame(1, $this->service()->mergeTitles([1])->getValue());
        self::assertSame('["Crime","Drama"]', $this->titleRow($db, 1)['genres_json']);
    }

    public function testAChunkKeepsMergingPastTitlesWithNothingToDo(): void
    {
        // All three titles land in ONE chunk. A title the merge skips. No satellite, or
        // nothing that differs. Must not end the walk: title 3 is the only one that
        // changes and it sits behind both.
        $db = $this->db();
        $this->seedConnection($db, 1);
        $this->seedTitle($db, 1, '/lib/NoSatellite');
        $db->exec("UPDATE media_titles SET title = 'Untouched' WHERE id = 1");
        $this->seedTitle($db, 2, '/lib/AlreadyMerged');
        $db->exec("UPDATE media_titles SET title = 'Same' WHERE id = 2");
        $this->seedServarrTitle($db, 2, 1, ['title' => 'Same']);
        $db->exec("INSERT INTO media_title_details (media_title_id, first_source, metadata_sources_json) VALUES (2, 'servarr', '{\"sonarr\":1}')");
        $this->seedTitle($db, 3, '/lib/Fresh');
        $this->seedServarrTitle($db, 3, 1, ['title' => 'Fresh Title']);

        self::assertSame(1, $this->service()->mergeTitles([1, 2, 3])->getValue());
        self::assertSame('Untouched', $this->titleRow($db, 1)['title']);
        self::assertSame('Same', $this->titleRow($db, 2)['title']);
        self::assertSame('Fresh Title', $this->titleRow($db, 3)['title']);
    }

    /**
     * The volume pass has no non-destructive fallback. It writes whatever the precedence
     * walk produced. So the "no source row" guard is the only thing standing between a
     * season/disc/album name and NULL. Its sibling guard in the member pass is merely
     * defensive (that pass does fall back to the canonical value); this one is load-bearing.
     */
    public function testAVolumeNoMediaServerKnowsKeepsItsNameAndDoesNotStopTheWalk(): void
    {
        $db = $this->db();
        $this->seedPlexConnection($db, 2);
        $this->seedTitle($db, 1, '/lib/Show');
        $db->exec("INSERT INTO media_volumes (id, media_title_id, number, name, created_at, updated_at) VALUES (10, 1, 1, 'Kept', '{$this->now}', '{$this->now}')");
        $db->exec("INSERT INTO media_volumes (id, media_title_id, number, created_at, updated_at) VALUES (11, 1, 2, '{$this->now}', '{$this->now}')");
        $db->exec("INSERT INTO mediaserver_volumes (media_volume_id, connection_id, service, remote_id, title, created_at, updated_at) VALUES (11, 2, 'plex', 501, 'Book Two', '{$this->now}', '{$this->now}')");

        self::assertSame(1, $this->service()->mergeTitles([1])->getValue());
        self::assertSame('Kept', $this->volumeName($db, 10), 'No media server has this volume — its name must survive.');
        self::assertSame('Book Two', $this->volumeName($db, 11), 'The skipped volume must not end the walk.');
    }

    /**
     * One chunk, all three levels changing at once, and more than one row per level.
     * Both matter: the "nothing to do" short-circuit reads all three lists together, and
     * each level's update list is applied whole rather than one row deep.
     */
    public function testTitleMembersAndVolumesAllMaterializeInOneChunk(): void
    {
        $db = $this->db();
        $this->seedConnection($db, 1);
        $this->seedPlexConnection($db, 2);
        $this->seedTitle($db, 1, '/lib/Show');
        $this->seedServarrTitle($db, 1, 1, ['title' => 'Show']);

        // Volume 10 already matches its media-server row; 11 and 12 do not.
        $db->exec("INSERT INTO media_volumes (id, media_title_id, number, name, created_at, updated_at) VALUES (10, 1, 1, 'Book One', '{$this->now}', '{$this->now}')");
        $db->exec("INSERT INTO media_volumes (id, media_title_id, number, created_at, updated_at) VALUES (11, 1, 2, '{$this->now}', '{$this->now}')");
        $db->exec("INSERT INTO media_volumes (id, media_title_id, number, created_at, updated_at) VALUES (12, 1, 3, '{$this->now}', '{$this->now}')");
        foreach ([10 => 'Book One', 11 => 'Book Two', 12 => 'Book Three'] as $volumeId => $title) {
            $db->exec("INSERT INTO mediaserver_volumes (media_volume_id, connection_id, service, remote_id, title, created_at, updated_at) VALUES ({$volumeId}, 2, 'plex', 5{$volumeId}, '{$title}', '{$this->now}', '{$this->now}')");
        }

        // Member 100 already matches its satellite; 101 and 102 do not.
        $db->exec("INSERT INTO media_entries (id, media_volume_id, media_title_id, number, name, created_at, updated_at) VALUES (100, 10, 1, 1, 'Pilot', '{$this->now}', '{$this->now}')");
        $db->exec("INSERT INTO media_entries (id, media_volume_id, media_title_id, number, created_at, updated_at) VALUES (101, 11, 1, 2, '{$this->now}', '{$this->now}')");
        $db->exec("INSERT INTO media_entries (id, media_volume_id, media_title_id, number, created_at, updated_at) VALUES (102, 12, 1, 3, '{$this->now}', '{$this->now}')");
        foreach ([100 => 'Pilot', 101 => 'Cat in the Bag', 102 => 'Bag in the River'] as $entryId => $title) {
            $db->exec("INSERT INTO mediamanager_entries (media_entry_id, connection_id, remote_id, title, created_at, updated_at, service) VALUES ({$entryId}, 1, 9{$entryId}, '" . SQLite3::escapeString($title) . "', '{$this->now}', '{$this->now}', 'sonarr')");
        }

        $service = $this->service();
        self::assertSame(
            5,
            $service->mergeTitles([1])->getValue(),
            '1 title + 2 members + 2 volumes — every level, and every row of each level.',
        );
        self::assertSame('Show', $this->titleRow($db, 1)['title']);
        self::assertSame('Book Three', $this->volumeName($db, 12));
        self::assertSame('Bag in the River', $this->entryName($db, 102));

        // And the whole thing is idempotent at every level, not just the title one.
        self::assertSame(0, $service->mergeTitles([1])->getValue());
    }

    private function volumeName(SqliteConnection $db, int $id): ?string
    {
        $res = $db->query("SELECT name FROM media_volumes WHERE id = {$id}");
        self::assertNotFalse($res);
        $row = $res->fetchArray(SQLITE3_ASSOC);
        self::assertIsArray($row);
        return $row['name'] === null ? null : Cast::toString($row['name']);
    }

    private function entryName(SqliteConnection $db, int $id): ?string
    {
        $res = $db->query("SELECT name FROM media_entries WHERE id = {$id}");
        self::assertNotFalse($res);
        $row = $res->fetchArray(SQLITE3_ASSOC);
        self::assertIsArray($row);
        return $row['name'] === null ? null : Cast::toString($row['name']);
    }

    private function service(): MetadataMergeService
    {
        return $this->serviceWithPrecedence(null);
    }

    /**
     * A merge that follows Tabularr's own renumbering leaves the wrong episode marks as they are, because no
     * server has read the files under their new numbers, and every other merge judges them.
     */
    public function testAMergeAfterFilesWereRenumberedJudgesNoServer(): void
    {
        $db = $this->createMainDatabase();
        $this->seedTitle($db->getDb(), 1, '/lib/Show');
        $logger = self::createStub(LoggerInterface::class);
        $settings = self::createStub(AppSettingsRepository::class);
        $settings->method('getByKey')->willReturn(Result::successWithArray([]));
        $guard = $this->createMock(EpisodeGuard::class);
        $guard->expects(self::once())->method('check')->with([1])->willReturn(Result::successWithInt(0));
        $service = new MetadataMergeService($db, new SqliteRunnerFactory(), new MetadataSourcePrecedence($settings, new ResultHandler($logger)), new ResultHandler($logger), $logger, episodeGuard: $guard);

        self::assertTrue($service->mergeTitles([1], judgeServers: false)->isSuccess());
        self::assertTrue($service->mergeTitles([1])->isSuccess());
    }

    /** @param list<string>|null $precedence */
    private function serviceWithPrecedence(?array $precedence): MetadataMergeService
    {
        $logger = self::createStub(LoggerInterface::class);
        $settings = self::createStub(AppSettingsRepository::class);
        $settings->method('getByKey')->willReturn(
            $precedence === null
                ? Result::successWithArray([])
                : Result::successWithArray(['value' => $precedence]),
        );

        return new MetadataMergeService(
            $this->createMainDatabase(),
            new SqliteRunnerFactory(),
            new MetadataSourcePrecedence($settings, new ResultHandler($logger)),
            new ResultHandler($logger),
            $logger,
        );
    }

    /**
     * The title's `media_titles` row with its `media_title_details` values.
     *
     * @return array<string, mixed>
     */
    private function titleRow(SqliteConnection $db, int $id): array
    {
        $res = $db->query("SELECT mtd.*, mt.* FROM media_titles mt LEFT JOIN media_title_details mtd ON mtd.media_title_id = mt.id WHERE mt.id = {$id}");
        self::assertNotFalse($res);
        $row = $res->fetchArray(SQLITE3_ASSOC);
        self::assertIsArray($row);
        return $row;
    }

    private function seedConnection(SqliteConnection $db, int $id): void
    {
        $db->exec("INSERT INTO connections (id, config_key, name, type) VALUES ({$id}, 'sonarr-{$id}', 'Sonarr', 'sonarr')");
    }

    private function seedTitle(SqliteConnection $db, int $id, string $path): void
    {
        $db->exec("INSERT INTO media_titles (id, title_path, kind, created_at, updated_at) VALUES ({$id}, '{$path}', 'series', '{$this->now}', '{$this->now}')");
    }

    /** @param array<string, scalar> $data */
    private function seedServarrTitle(SqliteConnection $db, int $titleId, int $connectionId, array $data): void
    {
        $cols = ['media_title_id' => $titleId, 'connection_id' => $connectionId, 'created_at' => "'{$this->now}'", 'updated_at' => "'{$this->now}'"];
        $names = ['media_title_id', 'connection_id', 'service', 'created_at', 'updated_at'];
        $values = [(string) $titleId, (string) $connectionId, "(SELECT type FROM connections WHERE id = {$connectionId})", "'{$this->now}'", "'{$this->now}'"];
        foreach ($data as $col => $val) {
            $names[] = $col;
            $values[] = is_string($val) ? "'" . SQLite3::escapeString($val) . "'" : (string) $val;
        }
        $db->exec('INSERT INTO mediamanager_titles (' . implode(',', $names) . ') VALUES (' . implode(',', $values) . ')');
    }

    private function seedPlexConnection(SqliteConnection $db, int $id): void
    {
        $db->exec("INSERT INTO connections (id, config_key, name, type) VALUES ({$id}, 'plex-{$id}', 'Plex', 'plex')");
    }

    /** @param array<string, scalar> $data */
    private function seedPlexTitle(SqliteConnection $db, int $titleId, int $connectionId, array $data): void
    {
        $names = ['media_title_id', 'connection_id', 'service', 'created_at', 'updated_at'];
        $values = [(string) $titleId, (string) $connectionId, "'plex'", "'{$this->now}'", "'{$this->now}'"];
        foreach ($data as $col => $val) {
            $names[] = $col;
            $values[] = is_string($val) ? "'" . SQLite3::escapeString($val) . "'" : (string) $val;
        }
        $db->exec('INSERT INTO mediaserver_titles (' . implode(',', $names) . ') VALUES (' . implode(',', $values) . ')');
    }

    private function db(): SqliteConnection
    {
        return $this->createMainDatabase()->getDb();
    }

    private function runMigration(): void
    {
        $taskDb = self::createStub(RuntimeDatabase::class);
        $taskDb->method('ensureAttached')->willReturn(Result::success('attached.', LogLevel::Debug)->withCategory('RuntimeDatabase'));
        $cacheDb = self::createStub(CacheSchema::class);
        $cacheDb->method('ensure')->willReturn(Result::success('ensured.', LogLevel::Debug)->withCategory('CacheSchema'));

        (new SchemaMigrator(new \App\Core\Utils\SystemMonotonicClock(), $this->createMainDatabase(), self::createStub(LoggerInterface::class), $taskDb, $cacheDb, MigrationStates::temporary(), MigrationStates::temporaryLock()))->migrate();
    }

    private function createMainDatabase(): MainDatabase
    {
        $config = self::createStub(Config::class);
        $config->method('getDbDir')->willReturn($this->tempDir);


        return new MainDatabase(new \App\Core\Utils\SystemMonotonicClock(), $config, self::createStub(LoggerInterface::class));
    }
}
