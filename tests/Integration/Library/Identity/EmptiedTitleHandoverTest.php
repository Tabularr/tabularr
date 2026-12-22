<?php

declare(strict_types=1);

namespace Tests\Integration\Library\Identity;

use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\Schema\CacheSchema;
use App\Core\Database\Schema\RuntimeSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\RowCast;
use App\Core\Utils\SystemMonotonicClock;
use App\Library\Files\MediaWriteTransaction;
use App\Library\Identity\EmptiedTitleHandover;
use App\Library\Identity\FilePlace;
use App\Library\Identity\MediaIdentityRepository;
use App\Library\Identity\OwedHandoverRepository;
use App\Library\Identity\TitleFoldRepository;
use App\Library\Identity\TitleHandoverRepository;
use App\Library\ValueObjects\TitleMetadata;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Database\EpisodeMapRows;
use Tests\Support\MigrationStates;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\TitleTagStackFactory;

/**
 * A library added inside a removed library's folder at another title depth relinks every file of
 * an artist folder's title to a new title per album folder, and the artist's title is left with
 * no file. The emptied title hands each of its matches to every new title that holds none of its
 * own: the media manager rows, the provider and metadata choices but the chosen match, the manual
 * tags with their pushes, the hidden tag links, and the tag rules taken off it. The TMDB and
 * TheTVDB records, a person's chosen match with its confirmation, and "not on the provider" go
 * only to a title that took every file, and a media server's row moves only then. Real
 * repositories run over a migrated database. See docs/MEDIA_IDENTITY.md "A title emptied by a new title depth hands its matches on".
 */
final class EmptiedTitleHandoverTest extends TestCase
{
    use \Tests\Support\AssertsResults;
    use CreatesTemporaryDirectories;

    private const string BEFORE = '2026-12-01 09:00:00';
    private const string SINCE = '2026-12-04 10:00:00';
    private const string NOW = '2026-12-04 10:00:05';
    private const string ARTIST = '/media/Music/2 Chainz';

    private string $tempDir = '';
    private ?MainDatabase $mainDatabase = null;

    protected function setUp(): void
    {
        $this->tempDir = $this->createTemporaryDirectory('emptied-title-handover');
        $this->runMigration();
        self::assertTrue($this->db()->exec("ATTACH DATABASE ':memory:' AS runtime"));
        foreach (RuntimeSchema::scanOwedHandoverStatements() as $statement) {
            self::assertTrue($this->db()->exec($statement));
        }
        foreach ([[1, 'lidarr'], [2, 'sonarr'], [3, 'radarr'], [4, 'plex'], [5, 'tmdb'], [6, 'tvdb']] as [$id, $type]) {
            $this->db()->exec("INSERT INTO connections (id, config_key, name, type) VALUES ($id, '$type-1', '$type', '$type')");
        }
        $this->db()->exec("INSERT INTO tags (id, tag_key, label, label_normalized, created_at, updated_at) VALUES (1, 'keep', 'Keep', 'keep', '" . self::BEFORE . "', '" . self::BEFORE . "')");
    }

    protected function tearDown(): void
    {
        $this->mainDatabase = null;
    }

    /** @return iterable<string, array{int, string}> */
    public static function mediaManagers(): iterable
    {
        yield 'Lidarr' => [1, 'lidarr'];
        yield 'Sonarr' => [2, 'sonarr'];
        yield 'Radarr' => [3, 'radarr'];
    }

    /** `mediamanager_titles`: every album title takes a copy of the artist title's match, and the artist title keeps its own. */
    #[DataProvider('mediaManagers')]
    public function testEachNewTitleTakesTheMediaManagerMatch(int $connectionId, string $service): void
    {
        [$artist, $albums, $moves] = $this->artistSplitIntoAlbums();
        $this->db()->exec("INSERT INTO mediamanager_titles (media_title_id, connection_id, service, remote_id, title, monitored, created_at, updated_at)
            VALUES ($artist, $connectionId, '$service', '77', '2 Chainz', 1, '" . self::BEFORE . "', '" . self::BEFORE . "')");

        self::assertSame(2, self::assertSucceeded($this->handOverRelinks($moves, self::SINCE)));

        foreach ($albums as $album) {
            self::assertSame(["$connectionId:$service:77:2 Chainz:1"], $this->column("SELECT connection_id || ':' || service || ':' || remote_id || ':' || title || ':' || monitored FROM mediamanager_titles WHERE media_title_id = $album"));
        }
        self::assertSame(1, $this->scalar("SELECT COUNT(*) FROM mediamanager_titles WHERE media_title_id = $artist"), 'Nothing is deleted from the emptied title.');
    }

    /** A new title that holds a row of the connection keeps it, because the source answered about it. */
    public function testANewTitleKeepsItsOwnMediaManagerRow(): void
    {
        [$artist, [$first, $second], $moves] = $this->artistSplitIntoAlbums();
        $this->db()->exec("INSERT INTO mediamanager_titles (media_title_id, connection_id, service, remote_id, created_at, updated_at) VALUES
            ($artist, 1, 'lidarr', '77', '" . self::BEFORE . "', '" . self::BEFORE . "'),
            ($first, 1, 'lidarr', '901', '" . self::NOW . "', '" . self::NOW . "')");

        self::assertSucceeded($this->handOverRelinks($moves, self::SINCE));

        self::assertSame(['901'], $this->column("SELECT remote_id FROM mediamanager_titles WHERE media_title_id = $first"));
        self::assertSame(['77'], $this->column("SELECT remote_id FROM mediamanager_titles WHERE media_title_id = $second"));
    }

    /** @return iterable<string, array{int, string}> */
    public static function providers(): iterable
    {
        yield 'TMDB' => [5, 'tmdb'];
        yield 'TheTVDB' => [6, 'tvdb'];
    }

    /**
     * `metadataprovider_titles`: the one title that took every file takes a copy of the emptied
     * title's record of each provider, because it holds the one work the record describes.
     */
    #[DataProvider('providers')]
    public function testTheOneTitleThatTookEveryFileTakesTheProviderRecord(int $connectionId, string $service): void
    {
        [$artist, [$album], $moves] = $this->artistSplitIntoAlbums(albums: 1);
        $this->providerRecord($artist, $connectionId, $service);

        self::assertSucceeded($this->handOverRelinks($moves, self::SINCE));

        self::assertSame(["$connectionId:4242:user:Matched"], $this->column("SELECT connection_id || ':' || provider_id || ':' || match_kind || ':' || title FROM metadataprovider_titles WHERE media_title_id = $album"));
        self::assertSame(1, $this->scalar("SELECT COUNT(*) FROM metadataprovider_titles WHERE media_title_id = $artist"));
    }

    /**
     * A copied record takes whether the files fit its order from the emptied title's record, as the
     * record held it before the episode map's counts had a table of their own, and the map counts the
     * rest again for the new title, because it holds other files.
     */
    #[DataProvider('providers')]
    public function testACopiedProviderRecordTakesWhetherItsFilesFitItsOrder(int $connectionId, string $service): void
    {
        [$artist, [$album], $moves] = $this->artistSplitIntoAlbums(albums: 1);
        $this->providerRecord($artist, $connectionId, $service);
        self::assertTrue($this->db()->exec(EpisodeMapRows::set(['episodes_fit' => 1, 'episodes_at_number' => 9, 'episode_map_key' => 'k'], "media_title_id = $artist")));

        self::assertSucceeded($this->handOverRelinks($moves, self::SINCE));

        self::assertSame(['1::'], $this->column('SELECT COALESCE(episodes_fit, \'\') || \':\' || COALESCE(episodes_at_number, \'\') || \':\' || COALESCE(episode_map_key, \'\') FROM ' . EpisodeMapRows::FROM . " WHERE media_title_id = $album"));
    }

    /**
     * A TMDB or TheTVDB record names one work, so when the files went to several titles, as a
     * movie collection's folder becomes a title per film, no title takes it and the provider
     * searches each one.
     */
    #[DataProvider('providers')]
    public function testTheProviderRecordStaysWhenTheFilesWentToSeveralTitles(int $connectionId, string $service): void
    {
        [$artist, $albums, $moves] = $this->artistSplitIntoAlbums();
        $this->providerRecord($artist, $connectionId, $service);

        self::assertSame(2, self::assertSucceeded($this->handOverRelinks($moves, self::SINCE)));

        self::assertSame([(string) $artist], $this->column('SELECT media_title_id FROM metadataprovider_titles'));
        self::assertSame(0, $this->scalar('SELECT COUNT(*) FROM metadataprovider_titles WHERE media_title_id IN (' . implode(', ', $albums) . ')'));
    }

    /** `mediaserver_titles`: the row names one server item, so it moves to the one title that took every file. */
    public function testTheMediaServerRowMovesToTheOneTitleThatTookEveryFile(): void
    {
        [$artist, [$album], $moves] = $this->artistSplitIntoAlbums(albums: 1);
        $this->db()->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_id, title, created_at, updated_at)
            VALUES ($artist, 4, 'plex', '5150', '2 Chainz', '" . self::BEFORE . "', '" . self::BEFORE . "')");

        self::assertSucceeded($this->handOverRelinks($moves, self::SINCE));

        self::assertSame(['5150'], $this->column("SELECT remote_id FROM mediaserver_titles WHERE media_title_id = $album"));
        self::assertSame(0, $this->scalar("SELECT COUNT(*) FROM mediaserver_titles WHERE media_title_id = $artist"));
    }

    /** A media server's row stays when the files went to several titles, which each get their own row from the server's read. */
    public function testTheMediaServerRowStaysWhenTheFilesWentToSeveralTitles(): void
    {
        [$artist, , $moves] = $this->artistSplitIntoAlbums();
        $this->db()->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_id, created_at, updated_at)
            VALUES ($artist, 4, 'plex', '5150', '" . self::BEFORE . "', '" . self::BEFORE . "')");

        self::assertSucceeded($this->handOverRelinks($moves, self::SINCE));

        self::assertSame([(string) $artist], $this->column('SELECT media_title_id FROM mediaserver_titles'));
    }

    /** @return iterable<string, array{string, string}> The service and the chosen match's columns, as a person leaves them. */
    public static function chosenMatches(): iterable
    {
        yield 'a confirmed TMDB match' => ['tmdb', "provider_id = '4242', confirmed_at = '" . self::BEFORE . "'"];
        yield 'a confirmed TheTVDB match' => ['tvdb', "provider_id = '4242', confirmed_at = '" . self::BEFORE . "'"];
        yield 'not on TMDB' => ['tmdb', "not_on_provider_at = '" . self::BEFORE . "', not_on_provider_folder = '" . self::ARTIST . "'"];
    }

    /**
     * `metadataprovider_title_choices`: a person's chosen match, with its confirmation, and the
     * decision that the provider does not hold the title name one work, as the provider record
     * does, so the one title that took every file takes them whole.
     */
    #[DataProvider('chosenMatches')]
    public function testTheOneTitleThatTookEveryFileTakesTheChosenMatch(string $service, string $chosen): void
    {
        [$artist, [$album], $moves] = $this->artistSplitIntoAlbums(albums: 1);
        $this->providerChoice($artist, $service, $chosen);

        self::assertSucceeded($this->handOverRelinks($moves, self::SINCE));

        self::assertSame($this->choiceRows($artist), $this->choiceRows($album));
        // The copy is Tabularr's change, so the Title History names Tabularr and not a person.
        self::assertSame(0, $this->db()->querySingle("SELECT COUNT(*) FROM media_title_events WHERE media_title_id = $album AND actor = 1"));
        self::assertGreaterThan(0, $this->db()->querySingle("SELECT COUNT(*) FROM media_title_events WHERE media_title_id = $album AND action = 20 AND actor = 0"));
    }

    /**
     * When the files went to several titles, as a movie collection's folder becomes a title per
     * film, no new title takes any part of the chosen match, so none holds a confirmation without
     * its ID, and the provider searches each one. The hiding from Metadata Matches and the episode
     * order a person chose go to every new title.
     */
    #[DataProvider('chosenMatches')]
    public function testAChosenMatchStaysWhenTheFilesWentToSeveralTitles(string $service, string $chosen): void
    {
        [$artist, $albums, $moves] = $this->artistSplitIntoAlbums();
        $this->providerChoice($artist, $service, $chosen . ", hidden_at = '" . self::BEFORE . "', episode_order = 'dvd', episode_order_group = 'g7',"
            . " episode_order_name = 'DVD Order', episode_order_chosen_at = '" . self::BEFORE . "'");

        self::assertSame(2, self::assertSucceeded($this->handOverRelinks($moves, self::SINCE)));

        foreach ($albums as $album) {
            self::assertSame(
                ["$service:-:-:-:-:" . self::BEFORE . ':dvd:g7:DVD Order:' . self::BEFORE],
                $this->choiceRows($album),
            );
        }
        self::assertSame(1, $this->scalar("SELECT COUNT(*) FROM metadataprovider_title_choices WHERE media_title_id = $artist AND (provider_id IS NOT NULL OR not_on_provider_at IS NOT NULL)"));
    }

    /** A choices row that holds only the chosen match gives the new titles of a split no row at all. */
    #[DataProvider('chosenMatches')]
    public function testAChosenMatchAloneGivesTheTitlesOfASplitNoRow(string $service, string $chosen): void
    {
        [$artist, $albums, $moves] = $this->artistSplitIntoAlbums();
        $this->providerChoice($artist, $service, $chosen);

        self::assertSucceeded($this->handOverRelinks($moves, self::SINCE));

        self::assertSame([(string) $artist], $this->column('SELECT media_title_id FROM metadataprovider_title_choices'));
        self::assertSame(0, $this->scalar('SELECT COUNT(*) FROM metadataprovider_title_choices WHERE media_title_id IN (' . implode(', ', $albums) . ')'));
    }

    /**
     * A new title that already holds a choices row of the service keeps it with no chosen match
     * added, and takes the hiding, when its files are one of several titles' worth.
     */
    public function testANewTitleOfASplitWithItsOwnRowTakesTheHidingButNotTheMatch(): void
    {
        [$artist, [$first], $moves] = $this->artistSplitIntoAlbums();
        $this->providerChoice($artist, 'tmdb', "provider_id = '4242', confirmed_at = '" . self::BEFORE . "', hidden_at = '" . self::BEFORE . "'");
        $this->providerChoice($first, 'tmdb', "episode_orders_hidden_at = '" . self::NOW . "'");

        self::assertSucceeded($this->handOverRelinks($moves, self::SINCE));

        self::assertSame(['tmdb:-:-:-:-:' . self::BEFORE . ':-:-:-:-'], $this->choiceRows($first));
        self::assertSame(self::NOW, $this->scalar("SELECT episode_orders_hidden_at FROM metadataprovider_title_choices WHERE media_title_id = $first"));
    }

    /**
     * The relinks of a killed scan and of the next one are worked as one, so a chosen match goes
     * to neither album, because the files went to two titles across the two scans, and the hiding
     * goes to both.
     */
    public function testAChosenMatchOfAKilledScanAndOfTheNextGoesToNeitherTitle(): void
    {
        [$artist, [$first, $second], $moves] = $this->artistSplitIntoAlbums();
        $this->db()->exec("UPDATE media_titles SET created_at = '" . self::SINCE . "' WHERE id = $first");
        $this->providerChoice($artist, 'tmdb', "provider_id = '603', confirmed_at = '" . self::BEFORE . "', hidden_at = '" . self::BEFORE . "'");
        [$artistItem] = array_keys($moves);
        [$firstItem, $secondItem] = array_keys($moves[$artistItem]);
        $this->noteRelinks([$artistItem => [$firstItem => 2]], self::SINCE);

        self::assertSame(2, self::assertSucceeded($this->handOverRelinks([$artistItem => [$secondItem => 2]], self::NOW)));

        foreach ([$first, $second] as $album) {
            self::assertSame(['tmdb:-:-:-:-:' . self::BEFORE . ':-:-:-:-'], $this->choiceRows($album));
        }
    }

    /**
     * A library removed and added again at one album's folder only: the removal left every file of
     * the artist title deleted on its item, the first scan of the new library brings back one
     * album's files and relinks them, and the artist title then holds no live file. The other
     * album's files were never relinked, so the album took only some of the artist's files and
     * takes neither the TMDB record, the chosen match, nor the media server row. It takes the
     * hiding, as every new title of a split does.
     */
    public function testANewTitleThatTookOnlyTheFilesItsLibraryBroughtBackTakesNoMatch(): void
    {
        [$artist, [$first, $second], $moves] = $this->artistSplitIntoAlbums();
        [$artistItem] = array_keys($moves);
        [$firstItem, $secondItem] = array_keys($moves[$artistItem]);
        $this->providerRecord($artist, 5, 'tmdb');
        $this->providerChoice($artist, 'tmdb', "provider_id = '603', confirmed_at = '" . self::BEFORE . "', hidden_at = '" . self::BEFORE . "'");
        $this->db()->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_id, created_at, updated_at)
            VALUES ($artist, 4, 'plex', '5150', '" . self::BEFORE . "', '" . self::BEFORE . "')");
        // The second album's files stay on the artist's item, deleted with the removed library.
        $this->db()->exec("UPDATE media_files SET media_item_id = $artistItem, deleted_at = '" . self::BEFORE . "', deleted_reason = 'library_deleted' WHERE media_item_id = $secondItem");
        $this->db()->exec("DELETE FROM media_titles WHERE id = $second");

        self::assertSame(1, self::assertSucceeded($this->handOverRelinks([$artistItem => [$firstItem => 2]], self::SINCE)));

        self::assertSame([(string) $artist], $this->column('SELECT media_title_id FROM metadataprovider_titles'), 'the TMDB record names the artist, not the album');
        self::assertSame(['tmdb:-:-:-:-:' . self::BEFORE . ':-:-:-:-'], $this->choiceRows($first));
        self::assertSame([(string) $artist], $this->column('SELECT media_title_id FROM mediaserver_titles'));
    }

    /**
     * Two libraries added in a removed library's folder, one at each album, are scanned apart. The
     * first scan relinks one album's files while the artist title still holds the other's, and
     * walks its folder to the end, so it forgets those relinks. The second scan empties the artist
     * title with only its own relinks written down, and its album took one of two albums' files,
     * so it takes neither the TMDB record, the chosen match, nor the media server row.
     */
    public function testATitleSplitByTwoScansThatRanApartGivesItsMatchToNeither(): void
    {
        [$artist, [$first, $second], $moves] = $this->artistSplitIntoAlbums();
        [$artistItem] = array_keys($moves);
        [$firstItem, $secondItem] = array_keys($moves[$artistItem]);
        $this->providerRecord($artist, 5, 'tmdb');
        $this->providerChoice($artist, 'tmdb', "provider_id = '603', confirmed_at = '" . self::BEFORE . "', hidden_at = '" . self::BEFORE . "'");
        $this->db()->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_id, created_at, updated_at)
            VALUES ($artist, 4, 'plex', '5150', '" . self::BEFORE . "', '" . self::BEFORE . "')");
        // The first scan: the second album's files are still the artist's and live.
        $this->db()->exec("UPDATE media_files SET media_item_id = $artistItem WHERE media_item_id = $secondItem");
        self::assertSame(0, self::assertSucceeded($this->handOverRelinks([$artistItem => [$firstItem => 2]], self::SINCE)), 'the artist still holds a file');
        self::assertSucceeded($this->handover()->forgetWaitingUnder([self::ARTIST . '/ColleGrove (2016)']));
        self::assertSame([], $this->owedRows(), 'fixture precondition: the first scan forgot its relinks');

        // The second scan relinks the other album's files.
        $this->db()->exec("UPDATE media_files SET media_item_id = $secondItem WHERE media_item_id = $artistItem");
        self::assertSame(1, self::assertSucceeded($this->handOverRelinks([$artistItem => [$secondItem => 2]], self::NOW)));

        self::assertSame([(string) $artist], $this->column('SELECT media_title_id FROM metadataprovider_titles'), 'the TMDB record names the artist, not the second album');
        self::assertSame(['tmdb:-:-:-:-:' . self::BEFORE . ':-:-:-:-'], $this->choiceRows($second));
        self::assertSame([(string) $artist], $this->column('SELECT media_title_id FROM mediaserver_titles'));
        self::assertSame([], $this->choiceRows($first), 'the first album took nothing, because the artist still held a file then');
    }

    /** `media_title_metadata_choices`: the first source and the language a person chose go to every new title. */
    public function testEachNewTitleTakesTheMetadataChoices(): void
    {
        [$artist, $albums, $moves] = $this->artistSplitIntoAlbums();
        $this->db()->exec("INSERT INTO media_title_metadata_choices (media_title_id, first_source, provider_language, chosen_at)
            VALUES ($artist, 'lidarr', 'ja', '" . self::BEFORE . "')");

        self::assertSucceeded($this->handOverRelinks($moves, self::SINCE));

        foreach ($albums as $album) {
            self::assertSame(['lidarr:ja'], $this->column("SELECT first_source || ':' || provider_language FROM media_title_metadata_choices WHERE media_title_id = $album"));
        }
    }

    /**
     * `media_title_tags`: a person's tag goes to every new title, turned on by Tabularr, and its
     * send waits for the link's connection to read the new title. A tag a connection's sync put
     * on the emptied title stays for that sync to read again.
     */
    public function testEachNewTitleTakesTheManualTagsWithTheirPushes(): void
    {
        [$artist, $albums, $moves] = $this->artistSplitIntoAlbums();
        $this->db()->exec("INSERT INTO tags (id, tag_key, label, label_normalized, created_at, updated_at) VALUES (2, 'synced', 'Synced', 'synced', '" . self::BEFORE . "', '" . self::BEFORE . "')");
        $this->db()->exec("INSERT INTO tag_mappings (id, connection_id, remote_key, remote_name, direction, tag_id, created_at, updated_at)
            VALUES (10, 2, '5', 'keep', 'bidirectional', 1, '" . self::BEFORE . "', '" . self::BEFORE . "')");
        // The push goes to the Sonarr item each new title holds once it took the artist title's row.
        $this->db()->exec("INSERT INTO mediamanager_titles (media_title_id, connection_id, service, remote_id, created_at, updated_at)
            VALUES ($artist, 2, 'sonarr', '77', '" . self::BEFORE . "', '" . self::BEFORE . "')");
        $this->db()->exec("INSERT INTO media_title_tags (media_title_id, tag_id, source_kind, source_key, changed_at) VALUES
            ($artist, 1, 'person', '', '" . self::BEFORE . "'),
            ($artist, 2, 'connection', 'lidarr-1', '" . self::BEFORE . "')");

        self::assertSucceeded($this->handOverRelinks($moves, self::SINCE));

        foreach ($albums as $album) {
            self::assertSame(['1:tabularr'], $this->column("SELECT tag_id || ':' || source_kind FROM media_title_tags WHERE media_title_id = $album"));
            self::assertSame([], $this->column("SELECT mapping_id FROM tag_mapping_titles WHERE media_title_id = $album"), 'The send waits for Sonarr to read the new title.');
        }
        self::assertSame(2, $this->scalar("SELECT COUNT(*) FROM media_title_tags WHERE media_title_id = $artist"));
    }

    /** `tag_mapping_exclusions` and `tag_definition_titles`: a hidden link and a rule taken off go to every new title. */
    public function testEachNewTitleTakesTheHiddenLinksAndTheRulesTakenOff(): void
    {
        [$artist, $albums, $moves] = $this->artistSplitIntoAlbums();
        $this->db()->exec("INSERT INTO tag_mappings (id, connection_id, remote_key, remote_name, direction, tag_id, created_at, updated_at)
            VALUES (10, 2, '5', 'keep', 'bidirectional', 1, '" . self::BEFORE . "', '" . self::BEFORE . "')");
        $this->db()->exec("INSERT INTO tag_mapping_exclusions (mapping_id, media_title_id, created_at) VALUES (10, $artist, '" . self::BEFORE . "')");
        $this->db()->exec("INSERT INTO tag_definitions (id, kind, name, name_normalized, created_at, updated_at) VALUES (3, 'rule', 'Rule', 'rule', '" . self::BEFORE . "', '" . self::BEFORE . "')");
        $this->db()->exec("INSERT INTO tag_definition_titles (definition_id, media_title_id, kind, dedupe_key, reason, created_at)
            VALUES (3, $artist, 'exclusion', 'excl:3:$artist', 'Not this one', '" . self::BEFORE . "')");

        self::assertSucceeded($this->handOverRelinks($moves, self::SINCE));

        foreach ($albums as $album) {
            self::assertSame(1, $this->scalar("SELECT COUNT(*) FROM tag_mapping_exclusions WHERE mapping_id = 10 AND media_title_id = $album"));
            self::assertSame(["excl:3:$album:Not this one"], $this->column("SELECT dedupe_key || ':' || reason FROM tag_definition_titles WHERE media_title_id = $album"));
        }
    }

    /** A title that still holds a live file was not emptied, so it hands nothing on. */
    public function testATitleThatStillHoldsAFileHandsNothingOn(): void
    {
        [$artist, $albums, $moves] = $this->artistSplitIntoAlbums();
        $this->file($this->titleItem($artist, 9), self::ARTIST . '/cover.mp3');
        $this->db()->exec("INSERT INTO mediamanager_titles (media_title_id, connection_id, service, remote_id, created_at, updated_at)
            VALUES ($artist, 1, 'lidarr', '77', '" . self::BEFORE . "', '" . self::BEFORE . "')");

        self::assertSame(0, self::assertSucceeded($this->handOverRelinks($moves, self::SINCE)));

        self::assertSame(0, $this->scalar('SELECT COUNT(*) FROM mediamanager_titles WHERE media_title_id IN (' . implode(', ', $albums) . ')'));
    }

    /** A title made before the scan has its own matches, so a relink onto it carries none, as when a title depth goes back. */
    public function testATitleTheScanDidNotMakeTakesNothing(): void
    {
        [$artist, $albums, $moves] = $this->artistSplitIntoAlbums();
        $this->db()->exec("INSERT INTO mediamanager_titles (media_title_id, connection_id, service, remote_id, created_at, updated_at)
            VALUES ($artist, 1, 'lidarr', '77', '" . self::BEFORE . "', '" . self::BEFORE . "')");

        self::assertSame(0, self::assertSucceeded($this->handOverRelinks($moves, self::NOW . 'Z')));

        self::assertSame(0, $this->scalar('SELECT COUNT(*) FROM mediamanager_titles WHERE media_title_id IN (' . implode(', ', $albums) . ')'));
    }

    /** A new title that took files from two emptied titles takes the match of the one that gave it the most files. */
    public function testANewTitleTakesFromTheEmptiedTitleThatGaveItTheMostFiles(): void
    {
        [$artist, [$album], $moves] = $this->artistSplitIntoAlbums(albums: 1);
        $other = $this->title('/media/Music/2 Chainz, Lil Wayne', self::BEFORE);
        $otherItem = $this->titleItem($other, 1);
        $albumItem = $this->titleItem($album, 1);
        $this->file($otherItem, '/media/Music/2 Chainz, Lil Wayne/one.mp3');
        $this->db()->exec("UPDATE media_files SET media_item_id = $albumItem WHERE media_item_id = $otherItem");
        $moves[$otherItem] = [$albumItem => 1];
        $this->db()->exec("INSERT INTO mediamanager_titles (media_title_id, connection_id, service, remote_id, created_at, updated_at) VALUES
            ($artist, 1, 'lidarr', '77', '" . self::BEFORE . "', '" . self::BEFORE . "'),
            ($other, 1, 'lidarr', '88', '" . self::BEFORE . "', '" . self::BEFORE . "')");

        self::assertSucceeded($this->handOverRelinks($moves, self::SINCE));

        self::assertSame(['77'], $this->column("SELECT remote_id FROM mediamanager_titles WHERE media_title_id = $album"));
    }

    /**
     * The relinks of the emptied title are settled and forgotten once it handed its matches on,
     * and a relink of a title that still holds a file waits, because the scan that wrote it may
     * have been killed before it relinked the rest.
     */
    public function testTheRelinksOfAnEmptiedTitleAreForgottenAndTheRelinksOfATitleThatHoldsAFileWait(): void
    {
        [, , $moves] = $this->artistSplitIntoAlbums();
        $other = $this->title('/media/Music/Other', self::BEFORE);
        $otherItem = $this->titleItem($other, 1);
        $this->file($otherItem, '/media/Music/Other/stays.mp3');
        $moved = $this->file($otherItem, '/media/Music/Other/Album/01.mp3');
        $album = $this->title('/media/Music/Other/Album', self::NOW);
        $albumItem = $this->titleItem($album, 1);
        $this->db()->exec("UPDATE media_files SET media_item_id = $albumItem WHERE id = $moved");
        $moves[$otherItem] = [$albumItem => 1];

        self::assertSame(2, self::assertSucceeded($this->handOverRelinks($moves, self::SINCE)));

        self::assertSame(["$otherItem>$albumItem@" . self::SINCE . 'x1'], $this->owedRows());
    }

    /**
     * A relink that waits on a title that still holds a file is forgotten once a scan walked its
     * new title's folder to the end, and kept while no walk reached it. A relink of an emptied
     * title stays, as one whose hand-over failed does, so the next scan hands it over.
     */
    public function testAWaitingRelinkIsForgottenOnceAWalkReachedTheEndOfItsFolder(): void
    {
        [$artist, , $moves] = $this->artistSplitIntoAlbums();
        $this->file($this->titleItem($artist, 9), self::ARTIST . '/cover.mp3');
        $this->noteRelinks($moves, self::SINCE);

        self::assertSame(0, self::assertSucceeded($this->handover()->forgetWaitingUnder(['/media/Videos'])));
        self::assertCount(2, $this->owedRows(), 'No walk reached the albums\' folders.');
        self::assertSame(2, self::assertSucceeded($this->handover()->forgetWaitingUnder([self::ARTIST])));
        self::assertSame([], $this->owedRows());

        $this->db()->exec("UPDATE media_files SET deleted_at = '" . self::NOW . "' WHERE file_path = '" . self::ARTIST . "/cover.mp3'");
        $this->noteRelinks($moves, self::SINCE);
        self::assertSame(0, self::assertSucceeded($this->handover()->forgetWaitingUnder([self::ARTIST])));
        self::assertCount(2, $this->owedRows(), 'The emptied title\'s relinks wait for their hand-over.');
    }

    /**
     * A scan killed after it relinked one album's tracks leaves its relinks, and the next scan
     * relinks the other album and works them with its own: the emptied title hands its matches to
     * both albums, each made by the scan that relinked to it, and its TMDB record to neither,
     * because its files went to two titles across the two scans.
     */
    public function testTheRelinksOfAKilledScanAndOfTheNextAreHandedOverAsOne(): void
    {
        [$artist, [$first, $second], $moves] = $this->artistSplitIntoAlbums();
        $this->db()->exec("UPDATE media_titles SET created_at = '" . self::SINCE . "' WHERE id = $first");
        $this->db()->exec("INSERT INTO media_title_metadata_choices (media_title_id, first_source, provider_language, chosen_at)
            VALUES ($artist, 'lidarr', 'ja', '" . self::BEFORE . "')");
        $this->providerRecord($artist, 5, 'tmdb');
        [$artistItem] = array_keys($moves);
        [$firstItem, $secondItem] = array_keys($moves[$artistItem]);
        $this->noteRelinks([$artistItem => [$firstItem => 2]], self::SINCE);

        self::assertSame(2, self::assertSucceeded($this->handOverRelinks([$artistItem => [$secondItem => 2]], self::NOW)));

        self::assertSame(['lidarr:ja'], $this->column("SELECT first_source || ':' || provider_language FROM media_title_metadata_choices WHERE media_title_id = $first"));
        self::assertSame(['lidarr:ja'], $this->column("SELECT first_source || ':' || provider_language FROM media_title_metadata_choices WHERE media_title_id = $second"));
        self::assertSame([(string) $artist], $this->column('SELECT media_title_id FROM metadataprovider_titles'));
        self::assertSame([], $this->owedRows());
    }

    /**
     * A music library's title depth fix relinks every track to an item of its own, so the rows
     * the hand-over settles are forgotten many to a statement, and the rows it did not settle stay.
     */
    public function testRelinksPastOneStatementAreForgottenAndTheRestStay(): void
    {
        for ($track = 1; $track <= 650; $track++) {
            self::assertSucceeded($this->owed()->note($track, 10_000 + $track, self::SINCE));
        }
        $all = self::assertSucceeded($this->owed()->all());

        self::assertSame(640, self::assertSucceeded($this->owed()->forget(array_slice($all, 0, 640))));

        self::assertSame(['641>10641@' . self::SINCE . 'x1'], array_slice($this->owedRows(), 0, 1));
        self::assertCount(10, $this->owedRows());
    }

    /** A hand-over with no relink written down does nothing. */
    public function testNoRelinkWrittenDownHandsNothingOver(): void
    {
        self::assertSame(0, self::assertSucceeded($this->handover()->handOverOwed(self::NOW)));
    }

    /**
     * The artist folder's title, made before the scan with two tracks per album folder, and a
     * title per album folder made by the scan, with each track relinked from the artist's item to
     * its album's item.
     *
     * @return array{0: int, 1: list<int>, 2: array<int, array<int, int>>} The artist title, the album titles, and the relinks.
     */
    private function artistSplitIntoAlbums(int $albums = 2): array
    {
        $artist = $this->title(self::ARTIST, self::BEFORE);
        $artistItem = $this->titleItem($artist, 1);
        $titles = [];
        $moves = [];
        foreach (array_slice(['ColleGrove (2016)', 'So Help Me God! (2020)'], 0, $albums) as $folder) {
            $album = $this->title(self::ARTIST . '/' . $folder, self::NOW);
            $albumItem = $this->titleItem($album, 1);
            foreach ([1, 2] as $track) {
                $file = $this->file($artistItem, sprintf('%s/%s/%02d.mp3', self::ARTIST, $folder, $track));
                $this->db()->exec("UPDATE media_files SET media_item_id = $albumItem WHERE id = $file");
                $moves[$artistItem][$albumItem] = ($moves[$artistItem][$albumItem] ?? 0) + 1;
            }
            $titles[] = $album;
        }

        return [$artist, $titles, $moves];
    }

    /**
     * Writes the relinks down as the scan that started at `$since` writes them, a row per file,
     * and hands over what they owe.
     *
     * @param array<int, array<int, int>> $moves
     * @return Result<int>
     */
    private function handOverRelinks(array $moves, string $since): Result
    {
        $this->noteRelinks($moves, $since);

        return $this->handover()->handOverOwed(self::NOW);
    }

    /** @param array<int, array<int, int>> $moves */
    private function noteRelinks(array $moves, string $since): void
    {
        foreach ($moves as $fromItem => $toItems) {
            foreach ($toItems as $toItem => $files) {
                for ($file = 0; $file < $files; $file++) {
                    self::assertSucceeded($this->owed()->note($fromItem, $toItem, $since));
                }
            }
        }
    }

    /** @return list<string> The written-down relinks, as from item, to item, scan start, and files. */
    private function owedRows(): array
    {
        return $this->column("SELECT subject_id || '>' || subject_path || '@' || source || 'x' || detail FROM scan_owed_work_items
            WHERE reason = '" . \App\Library\Owed\OwedWorkLedger::TITLE_HANDOVER . "' ORDER BY subject_id, CAST(subject_path AS INTEGER), source");
    }

    private function owed(): OwedHandoverRepository
    {
        return new OwedHandoverRepository($this->mainDatabase(), self::createStub(LoggerInterface::class), new SqliteRunnerFactory(), new \App\Library\Owed\OwedWorkLedger($this->mainDatabase(), self::createStub(LoggerInterface::class), new SqliteRunnerFactory()));
    }

    private function providerRecord(int $titleId, int $connectionId, string $service): void
    {
        $this->db()->exec("INSERT INTO metadataprovider_titles (media_title_id, connection_id, service, provider_id, match_kind, title, fetched_at, created_at, updated_at)
            VALUES ($titleId, $connectionId, '$service', '4242', 'user', 'Matched', '" . self::BEFORE . "', '" . self::BEFORE . "', '" . self::BEFORE . "')");
    }

    private function providerChoice(int $titleId, string $service, string $set): void
    {
        self::assertTrue($this->db()->exec("INSERT INTO metadataprovider_title_choices (media_title_id, service) VALUES ($titleId, '$service')"));
        self::assertTrue($this->db()->exec("UPDATE metadataprovider_title_choices SET $set WHERE media_title_id = $titleId AND service = '$service'"));
    }

    /**
     * A title's provider choices, each as the service, the chosen ID, its confirmation, not on the
     * provider with its folder, the hiding, and the episode order with its group, name, and time.
     *
     * @return list<string>
     */
    private function choiceRows(int $titleId): array
    {
        $columns = ['provider_id', 'confirmed_at', 'not_on_provider_at', 'not_on_provider_folder', 'hidden_at', 'episode_order', 'episode_order_group', 'episode_order_name', 'episode_order_chosen_at'];

        return $this->column("SELECT service || ':' || " . implode(" || ':' || ", array_map(static fn(string $c): string => "COALESCE($c, '-')", $columns))
            . " FROM metadataprovider_title_choices WHERE media_title_id = $titleId ORDER BY service");
    }

    private function title(string $path, string $at): int
    {
        return self::assertSucceeded($this->identity()->createTitle(new TitleMetadata($path, basename($path), null, null, null, 'album'), $at));
    }

    private function titleItem(int $titleId, int $part): int
    {
        return self::assertSucceeded($this->identity()->lineOf(FilePlace::unidentified($titleId, $part), self::BEFORE));
    }

    private function file(int $itemId, string $path): int
    {
        $stmt = $this->db()->prepare(
            "INSERT INTO media_files (media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at)
             VALUES (:item, :path, :name, 'mp3', 100, 1, :now)",
        );
        self::assertNotFalse($stmt);
        $stmt->bindValue(':item', $itemId, SQLITE3_INTEGER);
        $stmt->bindValue(':path', $path, SQLITE3_TEXT);
        $stmt->bindValue(':name', basename($path), SQLITE3_TEXT);
        $stmt->bindValue(':now', self::BEFORE, SQLITE3_TEXT);
        self::assertNotFalse($stmt->execute());

        return (int) $this->db()->lastInsertRowID();
    }

    private function scalar(string $sql): mixed
    {
        return $this->db()->querySingle($sql);
    }

    /** @return list<string> */
    private function column(string $sql): array
    {
        $rows = $this->db()->query($sql);
        self::assertNotFalse($rows);
        $values = [];
        while (($row = $rows->fetchArray(SQLITE3_NUM)) !== false) {
            $values[] = RowCast::string($row[0] ?? null);
        }

        return $values;
    }

    private function handover(): EmptiedTitleHandover
    {
        $main = $this->mainDatabase();
        $logger = self::createStub(LoggerInterface::class);
        $factory = new SqliteRunnerFactory();

        return new EmptiedTitleHandover(
            new TitleHandoverRepository($main, $logger, $factory),
            new TitleFoldRepository($main, $logger, $factory),
            new MediaWriteTransaction($main, $logger, $factory),
            (new TitleTagStackFactory($main, $logger, $factory, new MediaWriteTransaction($main, $logger, $factory)))->changes,
            new OwedHandoverRepository($main, $logger, $factory, new \App\Library\Owed\OwedWorkLedger($main, $logger, $factory)),
            $logger,
            new \App\Library\TitleHistory\TitleHistory($main, $logger, $factory),
        );
    }

    private function identity(): MediaIdentityRepository
    {
        return new MediaIdentityRepository($this->mainDatabase(), self::createStub(LoggerInterface::class), new SqliteRunnerFactory());
    }

    private function db(): SqliteConnection
    {
        return $this->mainDatabase()->getDb();
    }

    private function mainDatabase(): MainDatabase
    {
        if ($this->mainDatabase === null) {
            $config = self::createStub(Config::class);
            $config->method('getDbDir')->willReturn($this->tempDir);
            $this->mainDatabase = new MainDatabase(new SystemMonotonicClock(), $config, self::createStub(LoggerInterface::class));
        }

        return $this->mainDatabase;
    }

    private function runMigration(): void
    {
        $taskDb = self::createStub(RuntimeDatabase::class);
        $taskDb->method('ensureAttached')->willReturn(Result::success('attached.', LogLevel::Debug)->withCategory('RuntimeDatabase'));
        $cacheDb = self::createStub(CacheSchema::class);
        $cacheDb->method('ensure')->willReturn(Result::success('ensured.', LogLevel::Debug)->withCategory('CacheSchema'));

        (new SchemaMigrator(
            new SystemMonotonicClock(),
            $this->mainDatabase(),
            self::createStub(LoggerInterface::class),
            $taskDb,
            $cacheDb,
            MigrationStates::temporary(),
            MigrationStates::temporaryLock(),
        ))->migrate();
    }
}
