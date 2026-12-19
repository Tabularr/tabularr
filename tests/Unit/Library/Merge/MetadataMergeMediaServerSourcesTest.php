<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Merge;

use App\Config\AppSettingsRepository;
use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\Schema\CacheSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\Merge\MetadataMergeService;
use App\Library\Merge\MetadataSourcePrecedence;
use App\MediaServer\MediaServerService;
use App\MediaServer\Repositories\MediaServerAnotherWorkRepository;
use PHPUnit\Framework\TestCase;
use SQLite3;
use Tests\Support\MigrationStates;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Each media server is its own precedence entry, with its own service-scoped winning join.
 * See docs/METADATA_SOURCES.md "The merge rule".
 *
 * Each server is its own source, because Plex, Jellyfin and Emby can hold the SAME title, so
 * the user must be able to say "Plex dominant, Jellyfin fills the gaps". A single
 * `mediaserver` source could not express that. These tests execute the merge against a
 * real database rather than asserting on generated SQL, because two service-scoped
 * subqueries are *supposed* to be different text and are only required to disagree about
 * which row wins.
 */
final class MetadataMergeMediaServerSourcesTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $tempDir;
    private string $now = '2026-07-10 00:00:00';

    protected function setUp(): void
    {
        $this->tempDir = $this->createTemporaryDirectory('merge-ms');
        $this->runMigration();
    }

    /**
     * The fence: every media server's merge alias prefix is its descriptor's table alias,
     * read from the live types rather than a copied list, so a new media server type merges
     * under its own prefix.
     */
    public function testEveryMediaServiceHasAMergeAliasPrefix(): void
    {
        $prefixes = array_map(static fn(MediaServerService $service): string => $service->tableAlias(), MediaServerService::cases());

        self::assertNotContains('', $prefixes, 'a media server must have a merge alias prefix or it contributes nothing to the merge');

        // Prefixes must be unique, and must not collide with the non-media-server ones
        // already in play (`s_` servarr, `m_` mediainfo). A collision would silently
        // overwrite one source's result columns with another's.
        self::assertSame(array_values($prefixes), array_values(array_unique($prefixes)), 'alias prefixes must be unique');
        foreach ($prefixes as $prefix) {
            self::assertNotContains($prefix, ['s', 'm'], 'prefix collides with servarr/mediainfo');
        }
    }

    /** With only Plex holding a row, the merge answers from it alone. */
    public function testAPlexOnlyLibraryMergesUnchanged(): void
    {
        $db = $this->db();
        $this->seedTitle($db, 1);
        $this->seedConnection($db, 1, 'plex');
        $this->seedMediaServerTitle($db, 1, 1, MediaServerService::from('plex'), ['title' => 'Plex Title', 'year' => 1999]);

        self::assertTrue($this->service()->mergeAll()->isSuccess());

        $row = $this->titleRow($db, 1);
        self::assertSame('Plex Title', $row['title']);
        self::assertSame(1999, $this->intField($row, 'release_year'));
    }

    /**
     * A title ONLY Jellyfin knows must still merge. A single Plex-scoped join gives it no
     * source row and skips it, which no other test catches.
     */
    public function testATitleOnlyJellyfinKnowsStillMerges(): void
    {
        $db = $this->db();
        $this->seedTitle($db, 1);
        $this->seedConnection($db, 2, 'jellyfin');
        $this->seedMediaServerTitle($db, 1, 2, MediaServerService::from('jellyfin'), ['title' => 'Jellyfin Only', 'year' => 2005]);

        self::assertTrue($this->service()->mergeAll()->isSuccess());

        $row = $this->titleRow($db, 1);
        self::assertSame('Jellyfin Only', $row['title']);
        self::assertSame(2005, $this->intField($row, 'release_year'));
    }

    /**
     * The precedence itself: with both servers holding the same title, reordering
     * `metadata.source_precedence` flips which one wins, WITHOUT re-syncing anything.
     * That property is load-bearing (the merge is purely local) and is the whole reason
     * each server is a separate precedence entry.
     */
    public function testReorderingPrecedenceFlipsTheWinnerWithoutResyncing(): void
    {
        $db = $this->db();
        $this->seedTitle($db, 1);
        $this->seedConnection($db, 1, 'plex');
        $this->seedConnection($db, 2, 'jellyfin');
        $this->seedMediaServerTitle($db, 1, 1, MediaServerService::from('plex'), ['title' => 'Plex Title', 'year' => 1999, 'studio' => 'MGM']);
        $this->seedMediaServerTitle($db, 1, 2, MediaServerService::from('jellyfin'), ['title' => 'Jellyfin Title', 'year' => 2005]);

        self::assertTrue($this->serviceWithPrecedence(['plex', 'jellyfin'])->mergeAll()->isSuccess());
        $row = $this->titleRow($db, 1);
        self::assertSame('Plex Title', $row['title']);
        self::assertSame(1999, $this->intField($row, 'release_year'));

        // No re-sync between these two calls. Only the precedence order changes.
        self::assertTrue($this->serviceWithPrecedence(['jellyfin', 'plex'])->mergeAll()->isSuccess());
        $row = $this->titleRow($db, 1);
        self::assertSame('Jellyfin Title', $row['title']);
        self::assertSame(2005, $this->intField($row, 'release_year'));
    }

    /**
     * Winner-takes-FIELD, not winner-takes-row: a lower-precedence server still fills a
     * field the winner left NULL. This is exactly the "Plex dominant, Jellyfin fills the
     * gaps" case the per-server precedence exists for.
     */
    public function testALowerPrecedenceServerFillsAFieldTheWinnerLeftEmpty(): void
    {
        $db = $this->db();
        $this->seedTitle($db, 1);
        $this->seedConnection($db, 1, 'plex');
        $this->seedConnection($db, 2, 'jellyfin');
        // Plex wins the title but has no studio; Jellyfin supplies one.
        $this->seedMediaServerTitle($db, 1, 1, MediaServerService::from('plex'), ['title' => 'Plex Title']);
        $this->seedMediaServerTitle($db, 1, 2, MediaServerService::from('jellyfin'), ['title' => 'Jellyfin Title', 'studio' => 'Toei Animation']);

        self::assertTrue($this->serviceWithPrecedence(['plex', 'jellyfin'])->mergeAll()->isSuccess());

        $row = $this->titleRow($db, 1);
        self::assertSame('Plex Title', $row['title'], 'the higher-precedence server keeps the fields it has');
        self::assertSame('Toei Animation', $row['studio'], 'and the lower one fills the gap');
    }

    /**
     * A server item whose TMDB id the media manager contradicts matched another work, so the
     * merge judges it and takes nothing from it, and the next server fills the title.
     */
    public function testAnItemThatMatchedAnotherWorkFeedsTheMergeNothing(): void
    {
        $db = $this->db();
        $this->seedTitle($db, 1);
        $this->seedConnection($db, 1, 'plex');
        $this->seedConnection($db, 2, 'jellyfin');
        $this->seedConnection($db, 3, 'sonarr');
        $db->exec("INSERT INTO mediamanager_titles (media_title_id, connection_id, service, remote_id, tmdb_id, created_at, updated_at) VALUES (1, 3, 'sonarr', '1', 248947, '{$this->now}', '{$this->now}')");
        $this->seedMediaServerTitle($db, 1, 1, MediaServerService::from('plex'), ['title' => 'Fairy Tail', 'studio' => 'A-1 Pictures', 'tmdb_id' => 46261]);
        $this->seedMediaServerTitle($db, 1, 2, MediaServerService::from('jellyfin'), ['title' => 'Fairy Tail 100 Years Quest', 'tmdb_id' => 248947]);

        self::assertTrue($this->serviceWithPrecedence(['plex', 'jellyfin'], judging: true)->mergeAll()->isSuccess());

        $row = $this->titleRow($db, 1);
        self::assertSame('Fairy Tail 100 Years Quest', $row['title']);
        self::assertNull($row['studio']);
        self::assertSame(248947, $this->intField($row, 'tmdb_id'));
    }

    /**
     * Servarr still outranks a media server when it is listed first. Adding services
     * must not reshuffle the sources that were already there.
     */
    public function testServarrStillOutranksEveryMediaServerWhenListedFirst(): void
    {
        $db = $this->db();
        $this->seedTitle($db, 1);
        $this->seedConnection($db, 3, 'sonarr');
        $this->seedConnection($db, 1, 'plex');
        $this->seedConnection($db, 2, 'jellyfin');
        $db->exec("INSERT INTO mediamanager_titles (media_title_id, connection_id, title, created_at, updated_at, service)
                   VALUES (1, 3, 'Servarr Title', '{$this->now}', '{$this->now}', 'sonarr')");
        $this->seedMediaServerTitle($db, 1, 1, MediaServerService::from('plex'), ['title' => 'Plex Title']);
        $this->seedMediaServerTitle($db, 1, 2, MediaServerService::from('jellyfin'), ['title' => 'Jellyfin Title']);

        self::assertTrue($this->serviceWithPrecedence(['servarr', 'jellyfin', 'plex'])->mergeAll()->isSuccess());

        self::assertSame('Servarr Title', $this->titleRow($db, 1)['title']);
    }

    /**
     * A sealed Jellyfin names a replaced file's new item after the raw folder, ID token and year
     * included, so that name never wins, and the next source that gives a name gives the title.
     */
    public function testANameHoldingAnIdTokenLosesToTheNextSource(): void
    {
        $db = $this->db();
        $this->seedMovie($db, 1, '/lib/Movies/1 1 (2018) {tmdb-413576}', '1 1');
        $this->seedConnection($db, 1, 'jellyfin');
        $this->seedConnection($db, 2, 'emby');
        $this->seedMediaServerTitle($db, 1, 1, MediaServerService::from('jellyfin'), ['title' => '1 1 (2018) {tmdb-413576}', 'original_title' => '1 1 (2018) {tmdb-413576}', 'year' => 2018]);
        $this->seedMediaServerTitle($db, 1, 2, MediaServerService::from('emby'), ['title' => '1/1', 'original_title' => '1/1']);

        self::assertTrue($this->serviceWithPrecedence(['jellyfin', 'emby'])->mergeAll()->isSuccess());

        $row = $this->titleRow($db, 1);
        self::assertSame('1/1', $row['title']);
        self::assertSame('1/1', $row['original_title']);
        self::assertSame(2018, $this->intField($row, 'release_year'), 'the other fields of the item still count');
    }

    /** With no other source, the name the scan read from the folder stays. */
    public function testANameHoldingAnIdTokenNeverReplacesTheStoredName(): void
    {
        $db = $this->db();
        $this->seedMovie($db, 1, '/lib/Movies/1 1 (2018) {tmdb-413576}', '1 1');
        $this->seedConnection($db, 1, 'jellyfin');
        $this->seedMediaServerTitle($db, 1, 1, MediaServerService::from('jellyfin'), ['title' => '1 1 (2018) [imdbid-tt8000000]']);

        self::assertTrue($this->service()->mergeAll()->isSuccess());

        self::assertSame('1 1', $this->titleRow($db, 1)['title']);
    }

    /** A stored name that already holds an ID token, as an earlier merge wrote it, gives way to the folder's name. */
    public function testAStoredNameHoldingAnIdTokenGivesWayToTheFolderName(): void
    {
        $db = $this->db();
        $this->seedMovie($db, 1, '/lib/Movies/1 1 (2018) {tmdb-413576}', '1 1 (2018) {tmdb-413576}');
        $this->seedConnection($db, 1, 'jellyfin');
        $this->seedMediaServerTitle($db, 1, 1, MediaServerService::from('jellyfin'), ['title' => '1 1 (2018) {tmdb-413576}']);

        self::assertTrue($this->service()->mergeAll()->isSuccess());

        self::assertSame('1 1', $this->titleRow($db, 1)['title']);
    }

    /**
     * A Jellyfin that has no metadata for a film names it by its title folder, year included, and
     * that name never wins over the name the scan reads from the folder, so Rename Files does not
     * add the year a second time.
     */
    public function testAServerNameThatRepeatsTheFolderNeverReplacesTheFolderName(): void
    {
        $db = $this->db();
        $this->seedMovie($db, 1, '/lib/Movies/Fargo (1996)', 'Fargo');
        $this->seedConnection($db, 1, 'jellyfin');
        $this->seedMediaServerTitle($db, 1, 1, MediaServerService::from('jellyfin'), ['title' => 'Fargo (1996)', 'original_title' => 'Fargo (1996)', 'year' => 1996]);

        self::assertTrue($this->service()->mergeAll()->isSuccess());

        $row = $this->titleRow($db, 1);
        self::assertSame('Fargo', $row['title']);
        self::assertNull($row['original_title']);
        self::assertSame(1996, $this->intField($row, 'release_year'), 'the other fields of the item still count');
    }

    /**
     * The folder's ID tags and year are left out of the comparison, so a name that repeats the folder
     * without them, in another case, or with other spacing loses too, and the next server's name wins.
     */
    public function testAServerNameThatRepeatsTheFolderWithoutItsTagsLosesToTheNextServer(): void
    {
        $db = $this->db();
        $this->seedMovie($db, 1, '/lib/Movies/Fargo (1996) {tmdb-275}', 'Fargo');
        $this->seedConnection($db, 1, 'jellyfin');
        $this->seedConnection($db, 2, 'emby');
        $this->seedMediaServerTitle($db, 1, 1, MediaServerService::from('jellyfin'), ['title' => 'fargo  (1996)']);
        $this->seedMediaServerTitle($db, 1, 2, MediaServerService::from('emby'), ['title' => 'Fargo: The Film']);

        self::assertTrue($this->serviceWithPrecedence(['jellyfin', 'emby'])->mergeAll()->isSuccess());

        self::assertSame('Fargo: The Film', $this->titleRow($db, 1)['title']);
    }

    /** A stored name that repeats the folder, as an earlier merge wrote it, gives way to the folder's name. */
    public function testAStoredNameThatRepeatsTheFolderGivesWayToTheFolderName(): void
    {
        $db = $this->db();
        $this->seedMovie($db, 1, '/lib/Movies/Fargo (1996)', 'Fargo (1996)');
        $this->seedConnection($db, 1, 'jellyfin');
        $this->seedMediaServerTitle($db, 1, 1, MediaServerService::from('jellyfin'), ['title' => 'Fargo (1996)']);

        self::assertTrue($this->service()->mergeAll()->isSuccess());

        self::assertSame('Fargo', $this->titleRow($db, 1)['title']);
    }

    /** A series folder is a title folder too, so a server that names a show by it loses the same way. */
    public function testAServerNameThatRepeatsASeriesFolderNeverWins(): void
    {
        $db = $this->db();
        $db->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES (1, 'Fargo (2014)', '/lib/TV/Fargo (2014) [tvdbid-269613]', 'series', '{$this->now}', '{$this->now}')");
        $this->seedConnection($db, 1, 'emby');
        $this->seedMediaServerTitle($db, 1, 1, MediaServerService::from('emby'), ['title' => 'Fargo (2014)']);

        self::assertTrue($this->service()->mergeAll()->isSuccess());

        self::assertSame('Fargo', $this->titleRow($db, 1)['title']);
    }

    /**
     * A series whose real name ends in a year, as "Doctor Who (2005)" does on TheTVDB, in a folder
     * of that same name, keeps that name from a server whose row carries a provider ID, because the
     * server then took the name from metadata and not from the folder.
     */
    public function testANameThatRepeatsTheFolderWinsFromAServerWithAProviderId(): void
    {
        $db = $this->db();
        $db->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES (1, 'Doctor Who', '/lib/TV/Doctor Who (2005)', 'series', '{$this->now}', '{$this->now}')");
        $db->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES (2, 'Doctor Who', '/lib/TV2/Doctor Who (2005)', 'series', '{$this->now}', '{$this->now}')");
        $this->seedConnection($db, 1, 'jellyfin');
        $this->seedMediaServerTitle($db, 1, 1, MediaServerService::from('jellyfin'), ['title' => 'Doctor Who (2005)', 'tvdb_id' => 78804]);
        $this->seedMediaServerTitle($db, 2, 1, MediaServerService::from('jellyfin'), ['title' => 'Doctor Who (2005)', 'imdb_id' => 'tt0436992']);

        self::assertTrue($this->service()->mergeAll()->isSuccess());

        self::assertSame('Doctor Who (2005)', $this->titleRow($db, 1)['title']);
        self::assertSame('Doctor Who (2005)', $this->titleRow($db, 2)['title']);
    }

    /**
     * A server with no metadata for a show still reads the ID tag of its folder, so an ID the folder
     * names proves nothing, and its name that repeats the folder still gives way. A second ID the
     * folder does not name proves that the server matched the show.
     */
    public function testAProviderIdTheFolderNamesDoesNotKeepARepeatingName(): void
    {
        $db = $this->db();
        $db->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES (1, 'Doctor Who', '/lib/TV/Doctor Who (2005) {tvdb-78804}', 'series', '{$this->now}', '{$this->now}')");
        $db->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES (2, 'Doctor Who', '/lib/TV2/Doctor Who (2005) {tvdb-78804}', 'series', '{$this->now}', '{$this->now}')");
        $this->seedConnection($db, 1, 'emby');
        $this->seedMediaServerTitle($db, 1, 1, MediaServerService::from('emby'), ['title' => 'Doctor Who (2005)', 'tvdb_id' => 78804]);
        $this->seedMediaServerTitle($db, 2, 1, MediaServerService::from('emby'), ['title' => 'Doctor Who (2005)', 'tvdb_id' => 78804, 'tmdb_id' => 57243]);

        self::assertTrue($this->service()->mergeAll()->isSuccess());

        self::assertSame('Doctor Who', $this->titleRow($db, 1)['title']);
        self::assertSame('Doctor Who (2005)', $this->titleRow($db, 2)['title']);
    }

    /**
     * A server that took the name from real metadata keeps its place in the merge, both when that
     * name is the folder's own title and when it is another, and a film whose true title holds a
     * year keeps it where the folder adds no year of its own.
     */
    public function testAServerNameFromRealMetadataKeepsItsPlace(): void
    {
        $db = $this->db();
        $this->seedMovie($db, 1, '/lib/Movies/Fargo (1996)', 'Fargo');
        $this->seedMovie($db, 2, '/lib/Movies/Godzilla (1954)', 'Godzilla');
        $this->seedMovie($db, 3, '/lib/Movies/Blade Runner 2049', 'Blade Runner 2049');
        $this->seedConnection($db, 1, 'jellyfin');
        $this->seedMediaServerTitle($db, 1, 1, MediaServerService::from('jellyfin'), ['title' => 'Fargo', 'original_title' => 'Fargo']);
        $this->seedMediaServerTitle($db, 2, 1, MediaServerService::from('jellyfin'), ['title' => 'Gojira', 'original_title' => 'ゴジラ']);
        $this->seedMediaServerTitle($db, 3, 1, MediaServerService::from('jellyfin'), ['title' => 'Blade Runner 2049']);

        self::assertTrue($this->service()->mergeAll()->isSuccess());

        self::assertSame('Fargo', $this->titleRow($db, 1)['original_title'], 'a real original title is kept');
        self::assertSame('Gojira', $this->titleRow($db, 2)['title']);
        self::assertSame('Blade Runner 2049', $this->titleRow($db, 3)['title']);
    }

    /** A film kept loose is named by its file, not a folder, and a server's name for it stays a source. */
    public function testAServerNameForAFilmKeptLooseKeepsItsPlace(): void
    {
        $db = $this->db();
        $this->seedMovie($db, 1, '/lib/Movies/Alien (1979).mkv', 'Alien');
        $this->seedConnection($db, 1, 'jellyfin');
        $this->seedMediaServerTitle($db, 1, 1, MediaServerService::from('jellyfin'), ['title' => 'Alien: Director\'s Cut']);

        self::assertTrue($this->service()->mergeAll()->isSuccess());

        self::assertSame('Alien: Director\'s Cut', $this->titleRow($db, 1)['title']);
    }

    /** A name that only looks like a token, with no braces or brackets, is a name. */
    public function testANameThatOnlyMentionsAnIdIsKept(): void
    {
        $db = $this->db();
        $this->seedMovie($db, 1, '/lib/Movies/Tmdb 413576 (2018)', 'Tmdb 413576');
        $this->seedConnection($db, 1, 'jellyfin');
        $this->seedMediaServerTitle($db, 1, 1, MediaServerService::from('jellyfin'), ['title' => 'tmdb-413576: The Movie']);

        self::assertTrue($this->service()->mergeAll()->isSuccess());

        self::assertSame('tmdb-413576: The Movie', $this->titleRow($db, 1)['title']);
    }

    /**
     * Volume names come only from the media servers, and each server is its own source
     * there too. A season Jellyfin named and Plex did not must still materialize.
     */
    public function testAVolumeNameFromJellyfinAloneMaterializes(): void
    {
        $db = $this->db();
        $this->seedTitle($db, 1);
        $this->seedConnection($db, 2, 'jellyfin');
        $db->exec("INSERT INTO media_volumes (id, media_title_id, number, created_at, updated_at) VALUES (1, 1, 1, '{$this->now}', '{$this->now}')");
        $db->exec("INSERT INTO mediaserver_volumes (media_volume_id, connection_id, service, remote_id, title, created_at, updated_at)
                   VALUES (1, 2, 'jellyfin', 'season-abc', 'Season 1', '{$this->now}', '{$this->now}')");

        self::assertTrue($this->service()->mergeAll()->isSuccess());

        $name = $db->querySingle('SELECT name FROM media_volumes WHERE id = 1');
        self::assertSame('Season 1', $name);
    }

    /**
     * An entry Jellyfin decorated and Plex did not must still merge. The member pass
     * has the same per-service join as the title pass.
     */
    public function testAnEntryNameFromJellyfinAloneMaterializes(): void
    {
        $db = $this->db();
        $this->seedTitle($db, 1);
        $this->seedConnection($db, 2, 'jellyfin');
        $db->exec("INSERT INTO media_volumes (id, media_title_id, number, created_at, updated_at) VALUES (1, 1, 1, '{$this->now}', '{$this->now}')");
        $db->exec("INSERT INTO media_entries (id, media_title_id, media_volume_id, number, created_at, updated_at) VALUES (1, 1, 1, 3, '{$this->now}', '{$this->now}')");
        $db->exec("INSERT INTO mediaserver_entries (media_entry_id, connection_id, service, remote_id, title, created_at, updated_at)
                   VALUES (1, 2, 'jellyfin', 'ep-abc', 'Red River', '{$this->now}', '{$this->now}')");

        self::assertTrue($this->service()->mergeAll()->isSuccess());

        self::assertSame('Red River', $db->querySingle('SELECT name FROM media_entries WHERE id = 1'));
    }

    // harness

    private function service(): MetadataMergeService
    {
        return $this->serviceWithPrecedence(null);
    }

    /** @param list<string>|null $precedence */
    private function serviceWithPrecedence(?array $precedence, bool $judging = false): MetadataMergeService
    {
        $logger = self::createStub(LoggerInterface::class);
        $settings = self::createStub(AppSettingsRepository::class);
        $settings->method('getByKey')->willReturn(
            $precedence === null
                ? Result::successWithArray([])
                : Result::successWithArray(['value' => $precedence]),
        );

        // One connection, as the app has, because the judge writes its verdict and its debt in one transaction.
        $main = $this->createMainDatabase();

        return new MetadataMergeService(
            $main,
            new SqliteRunnerFactory(),
            new MetadataSourcePrecedence($settings, new ResultHandler($logger)),
            new ResultHandler($logger),
            $logger,
            serverItems: $judging ? new MediaServerAnotherWorkRepository($main, new SqliteRunnerFactory(), $logger, new \App\Library\Identity\PeopleRepository($main, new SqliteRunnerFactory(), $logger), self::createStub(\App\MetadataProvider\MetadataProviderIdChanges::class), new \App\Library\Merge\MediaTitleOwedMergeRepository($main, $logger, new SqliteRunnerFactory(), new \App\Library\Owed\OwedWorkLedger($main, $logger, new SqliteRunnerFactory()))) : null,
        );
    }

    private function seedTitle(SqliteConnection $db, int $id): void
    {
        $db->exec("INSERT INTO media_titles (id, title_path, kind, created_at, updated_at) VALUES ({$id}, '/lib/T{$id}', 'series', '{$this->now}', '{$this->now}')");
    }

    private function seedMovie(SqliteConnection $db, int $id, string $path, string $title): void
    {
        $db->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES ({$id}, '" . SQLite3::escapeString($title) . "', '" . SQLite3::escapeString($path) . "', 'movie', '{$this->now}', '{$this->now}')");
    }

    private function seedConnection(SqliteConnection $db, int $id, string $type): void
    {
        $db->exec("INSERT INTO connections (id, config_key, name, type) VALUES ({$id}, '{$type}-{$id}', '{$type}', '{$type}')");
    }

    /** @param array<string, scalar> $data */
    private function seedMediaServerTitle(SqliteConnection $db, int $titleId, int $connectionId, MediaServerService $service, array $data): void
    {
        $names = ['media_title_id', 'connection_id', 'service', 'remote_id', 'library_type', 'created_at', 'updated_at'];
        $values = [
            (string) $titleId,
            (string) $connectionId,
            "'" . $service->value . "'",
            "'r{$connectionId}-{$titleId}'",
            "'series'",
            "'{$this->now}'",
            "'{$this->now}'",
        ];
        foreach ($data as $col => $val) {
            $names[] = $col;
            $values[] = is_string($val) ? "'" . SQLite3::escapeString($val) . "'" : (string) $val;
        }
        $db->exec('INSERT INTO mediaserver_titles (' . implode(',', $names) . ') VALUES (' . implode(',', $values) . ')');
    }

    /** @param array<string, mixed> $row */
    private function intField(array $row, string $key): int
    {
        $value = $row[$key] ?? null;
        self::assertIsNumeric($value);

        return (int) $value;
    }

    /** @return array<string, mixed> */
    private function titleRow(SqliteConnection $db, int $id): array
    {
        $res = $db->query("SELECT mtd.*, mt.* FROM media_titles mt LEFT JOIN media_title_details mtd ON mtd.media_title_id = mt.id WHERE mt.id = {$id}");
        self::assertNotFalse($res);
        $row = $res->fetchArray(SQLITE3_ASSOC);
        self::assertIsArray($row);

        return $row;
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
