<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Query;

use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteConnectionFactory;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\UnicodeLower;
use App\Web\Query\TitleAppTagEditorQuery;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;

/** Pins satellite scoping and the remote name aliases used by tag links. */
final class TitleAppTagEditorQueryTest extends TestCase
{
    use AssertsResults;

    private SqliteConnection $db;
    private TitleAppTagEditorQuery $query;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        $logger = self::createStub(LoggerInterface::class);
        (new SqliteConnectionFactory())->configure($this->db, $logger);
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        (new CurrentSchema($main, new SchemaDdlOperations($main, $logger)))->create();
        $this->query = new TitleAppTagEditorQuery($main, $logger, new SqliteRunnerFactory(), new \App\Core\Utils\ResultHandler($logger));
        self::assertTrue($this->db->exec("INSERT INTO connections (id, config_key, name, type) VALUES (1, 'one', 'One', 'sonarr'), (2, 'two', 'Two', 'plex')"));
        self::assertTrue($this->db->exec("INSERT INTO mediamanager_titles (connection_id, service, remote_id, media_title_id, tags_json, created_at, updated_at)
            VALUES (1, 'sonarr', '101', 7, '[33,99]', '', ''), (1, 'sonarr', '102', 8, '[34]', '', '')"));
        self::assertTrue($this->db->exec("INSERT INTO mediamanager_tags (connection_id, service, remote_tag_id, name)
            VALUES (1, 'sonarr', '33', 'anime'), (1, 'sonarr', '34', 'offered')"));
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testReachingIdsAndMembershipAreScopedToTheTitle(): void
    {
        self::assertSame([1], self::assertSucceeded($this->query->reachingIds(7)));
        self::assertSame([], self::assertSucceeded($this->query->reachingIds(9)));
        $tags = self::assertSucceeded($this->query->tags(7, 1, false));
        self::assertSame(['99', '33', '34'], array_column($tags, 'key'));
        self::assertSame([true, true, false], array_column($tags, 'current'));
        self::assertSame('one', self::assertSucceeded($this->query->configKey(1)));
    }

    public function testALinkByNameResolvesToItsNumericRemoteTag(): void
    {
        self::assertTrue($this->db->exec("INSERT INTO tags (id, tag_key, label, label_normalized, created_at, updated_at) VALUES (1, 'anime', 'Anime', 'anime', '', '')"));
        self::assertTrue($this->db->exec("INSERT INTO tag_mappings (id, connection_id, tag_id, remote_key, direction, created_at, updated_at) VALUES (10, 1, 1, 'ANIME', 'bidirectional', '', '')"));
        $links = self::assertSucceeded($this->query->links(1, false));
        self::assertSame(['ANIME', '33'], $links[0]->values);
        self::assertSame(10, $links[0]->id);
        self::assertSame(1, $links[0]->tag->id);
    }

    /**
     * The editor compares a server's values case folded, so a link by a catalog id carries the
     * label's catalog name, which every spelling on the titles folds to.
     */
    public function testPlexCatalogIdsResolveToTheNameEverySpellingFoldsTo(): void
    {
        self::assertTrue($this->db->exec("INSERT INTO mediaserver_titles (connection_id, service, remote_id, media_title_id, labels_json, created_at, updated_at)
            VALUES (2, 'plex', '201', 7, '[\"ÉTÉ\"]', '', ''), (2, 'plex', '202', 7, '[\"été\"]', '', '')"));
        self::assertTrue($this->db->exec("INSERT INTO mediaserver_labels (connection_id, service, remote_tag_id, name) VALUES (2, 'plex', '99', 'Été')"));
        self::assertTrue($this->db->exec("INSERT INTO tags (id, tag_key, label, label_normalized, created_at, updated_at) VALUES (1, 'summer', 'Summer', 'summer', '', '')"));
        self::assertTrue($this->db->exec("INSERT INTO tag_mappings (id, connection_id, tag_id, remote_key, direction, created_at, updated_at) VALUES (10, 2, 1, '99', 'inbound', '', '')"));
        $tags = self::assertSucceeded($this->query->tags(7, 2, true));
        self::assertCount(1, $tags);
        self::assertSame('été', $tags[0]->key);
        self::assertTrue($tags[0]->current);
        $links = self::assertSucceeded($this->query->links(2, true));
        self::assertSame(['99', 'Été'], $links[0]->values);
        foreach (['ÉTÉ', 'été', $tags[0]->key] as $spelling) {
            self::assertContains(UnicodeLower::lower($spelling), array_map(UnicodeLower::lower(...), $links[0]->values));
        }
    }

    /**
     * A tag's count is the connection's titles that have it from any source, each once, and a
     * media server counts its movies, series, and albums, which each take a label, but not a row
     * whose kind it does not know.
     */
    public function testTagTitleCountsAreTheConnectionsTitlesThatHaveEachTag(): void
    {
        self::assertTrue($this->db->exec("INSERT INTO tags (id, tag_key, label, label_normalized, created_at, updated_at)
            VALUES (1, 'uhd', '4K', '4k', '', ''), (2, 'kids', 'Kids', 'kids', '', '')"));
        self::assertTrue($this->db->exec("INSERT INTO media_title_tags (media_title_id, tag_id, source_kind, source_key, created_at, updated_at)
            VALUES (7, 1, 'manual', 'manual', '', ''), (7, 1, 'rule', '3', '', ''), (8, 1, 'manual', 'manual', '', ''),
                   (9, 1, 'manual', 'manual', '', ''), (8, 2, 'manual', 'manual', '', ''), (10, 2, 'manual', 'manual', '', '')"));
        self::assertTrue($this->db->exec("INSERT INTO mediaserver_titles (connection_id, service, remote_id, media_title_id, library_type, labels_json, created_at, updated_at)
            VALUES (2, 'plex', '201', 7, 'movie', '[]', '', ''), (2, 'plex', '202', 10, 'album', '[]', '', ''),
                   (2, 'plex', '203', 9, NULL, '[]', '', '')"));

        self::assertSame([1 => 2, 2 => 1], self::assertSucceeded($this->query->tagTitleCounts(1, false)));
        self::assertSame([1 => 1, 2 => 1], self::assertSucceeded($this->query->tagTitleCounts(2, true)));
    }

    public function testFailedQueriesStayFailures(): void
    {
        self::assertTrue($this->db->exec('DROP TABLE mediamanager_tags'));
        self::assertTrue($this->query->tags(7, 1, false)->isFailure());
        self::assertTrue($this->query->links(1, false)->isFailure());
        self::assertTrue($this->db->exec('DROP TABLE mediaserver_labels'));
        self::assertTrue($this->query->links(2, true)->isFailure());
        self::assertTrue($this->db->exec('DROP TABLE connections'));
        self::assertTrue($this->query->configKey(1)->isFailure());
        self::assertTrue($this->db->exec('DROP TABLE media_title_tags'));
        self::assertTrue($this->query->tagTitleCounts(1, false)->isFailure());
        self::assertTrue($this->db->exec('DROP TABLE tag_mappings'));
        self::assertTrue($this->query->links(1, false)->isFailure());
    }
}
