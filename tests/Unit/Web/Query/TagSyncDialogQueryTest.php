<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Query;

use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Library\TitleTags\Sync\TagSyncConnection;
use App\Library\TitleTags\Sync\TagSyncSettings;
use App\Web\Query\TagSyncDialogQuery;
use PHPUnit\Framework\TestCase;

/** The sync dialogs' catalog and tag reads against the production schema. */
final class TagSyncDialogQueryTest extends TestCase
{
    private const string NOW = '2026-09-28 00:00:00';

    private SqliteConnection $db;
    private TagSyncDialogQuery $query;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        (new \App\Core\Database\SqliteConnectionFactory())->configure($this->db, self::createStub(\App\Core\Logging\LoggerInterface::class));
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        $main->method('getDatabasePath')->willReturn(':memory:');
        $logger = self::createStub(LoggerInterface::class);
        $factory = new SqliteRunnerFactory();
        (new CurrentSchema($main, new SchemaDdlOperations($main, $logger)))->create();
        $this->query = new TagSyncDialogQuery($main, $logger, $factory);

        $now = self::NOW;
        $this->write("INSERT INTO connections (id, config_key, name, type) VALUES
            (1, 'sa', 'Sonarr A', 'sonarr'), (2, 'sb', 'Sonarr B', 'sonarr'), (3, 'px', 'Plex', 'plex')");
        // Both Sonarr instances use remote id 7, for different tags.
        $this->write("INSERT INTO mediamanager_tags (connection_id, service, remote_tag_id, name, title_count) VALUES
            (1, 'sonarr', '7', 'kids', 4), (2, 'sonarr', '7', 'anime', 9), (2, 'sonarr', '8', 'dual', 12)");
        // Plex lists one label name under two ids, which is one remote tag.
        $this->write("INSERT INTO mediaserver_labels (connection_id, service, remote_tag_id, name, title_count) VALUES
            (3, 'plex', '100', 'Kids', 3), (3, 'plex', '101', 'kids', 5), (3, 'plex', '102', '4K', 1)");
        $this->write("INSERT INTO tags (id, tag_key, label, label_normalized, color, icon, is_archived, created_at, updated_at) VALUES
            (1, 'kids', 'Kids', 'kids', 'style-teal', 'fa-child', 0, '{$now}', '{$now}'),
            (2, 'anime', 'Anime', 'anime', NULL, NULL, 0, '{$now}', '{$now}')");
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testNamesReadOneConnectionsCatalogMostTitlesFirst(): void
    {
        $sonarr = $this->query->names(self::connection(2, 'sonarr'));
        $plex = $this->query->names(self::connection(3, 'plex'));

        self::assertTrue($sonarr->isSuccess(), $sonarr->getMessage());
        self::assertTrue($plex->isSuccess(), $plex->getMessage());
        self::assertSame([['name' => 'dual', 'titles' => 12], ['name' => 'anime', 'titles' => 9]], $sonarr->getValue());
        self::assertCount(2, $plex->getValue());
        self::assertSame(5, $plex->getValue()[0]['titles'] ?? null);
        self::assertSame(['name' => '4K', 'titles' => 1], $plex->getValue()[1] ?? null);
    }

    public function testTagsReadTheLabelColorAndIconOfEachId(): void
    {
        $tags = $this->query->tags([1, 2, 2, 99, 0]);
        $none = $this->query->tags([]);

        self::assertTrue($tags->isSuccess(), $tags->getMessage());
        self::assertTrue($none->isSuccess(), $none->getMessage());
        self::assertSame([
            1 => ['label' => 'Kids', 'color' => 'style-teal', 'icon' => 'fa-child'],
            2 => ['label' => 'Anime', 'color' => null, 'icon' => null],
        ], $tags->getValue());
        self::assertSame([], $none->getValue());
    }

    public function testTheLinkCountIsOneConnectionsOwn(): void
    {
        $now = self::NOW;
        $this->write("INSERT INTO tag_mappings (direction, connection_id, remote_key, remote_name, tag_id, enabled, created_at, updated_at) VALUES
            ('inbound', 1, '7', 'kids', 1, 1, '{$now}', '{$now}'), ('inbound', 2, '7', 'anime', 2, 1, '{$now}', '{$now}'),
            ('inbound', 2, '8', 'dual', 2, 1, '{$now}', '{$now}')");

        $one = $this->query->linkCount(1);
        $two = $this->query->linkCount(2);
        $none = $this->query->linkCount(3);

        self::assertTrue($one->isSuccess() && $two->isSuccess() && $none->isSuccess());
        self::assertSame([1, 2, 0], [$one->getValue(), $two->getValue(), $none->getValue()]);
    }

    /**
     * The links whose tag the catalog holds: a number the app no longer has and a name still to
     * be made are left out, and a Plex link matches its label without case.
     */
    public function testTheCatalogLinkCountLeavesOutLinksWhoseTagTheCatalogLacks(): void
    {
        $now = self::NOW;
        $this->write("INSERT INTO tag_mappings (direction, connection_id, remote_key, remote_name, tag_id, enabled, created_at, updated_at) VALUES
            ('inbound', 2, '7', 'anime', 2, 1, '{$now}', '{$now}'), ('inbound', 2, '9', 'gone', 2, 1, '{$now}', '{$now}'),
            ('bidirectional', 2, 'name:8', '8', 1, 1, '{$now}', '{$now}'), ('inbound', 3, 'KIDS', 'KIDS', 1, 1, '{$now}', '{$now}')");

        $sonarr = $this->query->catalogLinkCount(2);
        $plex = $this->query->catalogLinkCount(3);

        self::assertTrue($sonarr->isSuccess() && $plex->isSuccess());
        self::assertSame([1, 1], [$sonarr->getValue(), $plex->getValue()]);
    }

    private static function connection(int $id, string $type): TagSyncConnection
    {
        return new TagSyncConnection($id, 'Connection ' . $id, $type, TagSyncSettings::defaults($id));
    }

    private function write(string $sql): void
    {
        self::assertTrue($this->db->exec($sql), $this->db->lastErrorMsg());
    }
}
