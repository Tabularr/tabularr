<?php

declare(strict_types=1);

namespace Tests\Unit\Library\TitleTags\Sync;

use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Library\TitleTags\Sync\TagSyncConnection;
use App\Library\TitleTags\Sync\TagSyncRepository;
use App\Library\TitleTags\Sync\TagSyncSettings;
use PHPUnit\Framework\TestCase;

/** The snapshot of one connection, the usage probe behind Delete the Tag, and a link's rename. */
final class TagSyncRepositoryTest extends TestCase
{
    private const string NOW = '2026-09-27 00:00:00';

    private SqliteConnection $db;
    private TagSyncRepository $repository;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        (new \App\Core\Database\SqliteConnectionFactory())->configure($this->db, self::createStub(\App\Core\Logging\LoggerInterface::class));
        self::assertTrue($this->db->exec('PRAGMA foreign_keys = ON'));
        $mainDatabase = self::createStub(MainDatabase::class);
        $mainDatabase->method('getDb')->willReturn($this->db);
        $logger = self::createStub(LoggerInterface::class);
        (new CurrentSchema($mainDatabase, new SchemaDdlOperations($mainDatabase, $logger)))->create();
        $this->repository = new TagSyncRepository($mainDatabase, $logger, new SqliteRunnerFactory());

        $now = self::NOW;
        $this->exec("INSERT INTO connections (id, config_key, name, type, deleted_at) VALUES
            (1, 'a', 'Sonarr A', 'sonarr', NULL), (2, 'b', 'Sonarr B', 'sonarr', NULL),
            (4, 'p', 'Plex', 'plex', NULL), (5, 'gone', 'Gone', 'sonarr', '{$now}')");
        $this->exec("INSERT INTO tags (id, tag_key, label, label_normalized, is_archived, archive_kind, created_at, updated_at) VALUES
            (1, 'kids', 'Kids', 'kids', 0, NULL, '{$now}', '{$now}'),
            (2, 'anime', 'Anime', 'anime', 1, 'remote_deleted', '{$now}', '{$now}'),
            (3, 'other', 'Other', 'other', 0, NULL, '{$now}', '{$now}')");
        $this->exec("INSERT INTO mediamanager_tags (connection_id, service, remote_tag_id, name, title_count) VALUES
            (1, 'sonarr', '1', 'kids', 4), (1, 'sonarr', '2', 'Anime', 1), (2, 'sonarr', '1', 'uhd', 9)");
        $this->exec("INSERT INTO mediaserver_labels (connection_id, service, remote_tag_id, name, title_count) VALUES
            (4, 'plex', '900', 'Netflix', 3)");
        $this->exec("INSERT INTO tag_mappings (id, direction, connection_id, remote_key, remote_name, tag_id, enabled, created_at, updated_at) VALUES
            (10, 'inbound', 1, '1', 'kids', 1, 1, '{$now}', '{$now}'),
            (11, 'inbound', 2, '5', 'kids', 1, 1, '{$now}', '{$now}'),
            (12, 'inbound', 5, '6', 'other', 3, 1, '{$now}', '{$now}')");
        $this->exec("INSERT INTO tag_remote_skips (connection_id, remote_key, skip_kind, created_at) VALUES
            (1, '2', 'unlinked', '{$now}'), (2, '1', 'skipped', '{$now}')");
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testASnapshotReadsOnlyItsOwnConnectionAlthoughTagIdsCollide(): void
    {
        $snapshot = $this->repository->loadSnapshot(self::connection(1, 'sonarr'));
        self::assertTrue($snapshot->isSuccess(), $snapshot->getMessage());
        $value = $snapshot->getValue();

        self::assertSame([
            ['key' => '2', 'id' => '2', 'name' => 'Anime', 'titles' => 1],
            ['key' => '1', 'id' => '1', 'name' => 'kids', 'titles' => 4],
        ], $value->catalog);
        self::assertSame([[
            'id' => 10, 'remote_key' => '1', 'remote_name' => 'kids', 'tag_id' => 1,
            'direction' => 'inbound', 'label' => 'Kids', 'archived' => false,
        ]], $value->links);
        self::assertSame(['2' => 'unlinked'], $value->skips);
        self::assertSame([1 => [10, 11]], $value->linkIdsByTag);
    }

    public function testAPlexSnapshotKeysItsCatalogByName(): void
    {
        $snapshot = $this->repository->loadSnapshot(self::connection(4, 'plex'));
        self::assertTrue($snapshot->isSuccess(), $snapshot->getMessage());

        self::assertSame([['key' => 'Netflix', 'id' => '900', 'name' => 'Netflix', 'titles' => 3]], $snapshot->getValue()->catalog);
    }

    public function testTheNameIndexKnowsLinksOfLiveConnectionsAndEveryTag(): void
    {
        $index = $this->repository->loadNameIndex();
        self::assertTrue($index->isSuccess(), $index->getMessage());
        $names = $index->getValue();

        self::assertSame('Sonarr B', $names->linkedElsewhere('KIDS', 1)['connection_name'] ?? null);
        self::assertNull($names->linkedElsewhere('other', 1), 'a deleted connection links nothing');
        self::assertSame('remote_deleted', $names->tagWithLabel('anime')['archive_kind'] ?? null);
    }

    public function testTheNameIndexKnowsFormerLinksThatNoLiveLinkHolds(): void
    {
        $now = self::NOW;
        $this->exec("INSERT INTO tag_former_links (connection_id, remote_name, tag_id, created_at) VALUES
            (1, 'dont-encode', 3, '{$now}'), (1, 'KIDS', 3, '{$now}'), (5, 'uhd', 3, '{$now}')");

        $names = $this->repository->loadNameIndex()->getValue();

        self::assertSame('Sonarr A', $names->formerLinkElsewhere('dont-encode', 2)['connection_name'] ?? null);
        self::assertSame(3, $names->takeFormerLink('Dont-Encode', 1)['tag']['id'] ?? null);
        self::assertNull($names->takeFormerLink('kids', 1), 'a live link on the connection holds the name');
        self::assertNull($names->formerLinkElsewhere('uhd', 1), 'a deleted connection remembers nothing');
    }

    public function testATagIsUsedBeyondLinksByAnotherLinkAnAssignmentOrARule(): void
    {
        self::assertTrue($this->used(1, [10]), 'link 11 holds it');
        self::assertFalse($this->used(1, [10, 11]));

        $now = self::NOW;
        $this->exec("INSERT INTO media_titles (id, title, title_normalized, title_path, kind, created_at, updated_at)
            VALUES (20, 'T', 't', '/t', 'movie', '{$now}', '{$now}')");
        $this->exec("INSERT INTO media_title_tags (media_title_id, tag_id, source_kind, source_key, changed_at)
            VALUES (20, 1, 'connection', COALESCE((SELECT CAST(connection_id AS TEXT) FROM tag_mappings WHERE id = 10), ''), '{$now}')");
        self::assertFalse($this->used(1, [10, 11]), 'what the gone links pulled does not count');

        $this->exec("INSERT INTO media_title_tags (media_title_id, tag_id, source_kind, source_key, changed_at)
            VALUES (20, 1, 'person', '', '{$now}')");
        self::assertTrue($this->used(1, [10, 11]));

        self::assertFalse($this->used(2, []));
        $this->exec("INSERT INTO tag_definitions (id, kind, name, name_normalized, enabled, config_json, stats_json, created_at, updated_at)
            VALUES (1, 'rule', 'R', 'r', 1, '{}', '{}', '{$now}', '{$now}')");
        $this->exec('INSERT INTO tag_definition_tags (definition_id, tag_id) VALUES (1, 2)');
        self::assertTrue($this->used(2, []));
    }

    public function testRenameLinkStoresTheNewRemoteName(): void
    {
        $renamed = $this->repository->renameLink(10, 'Kids TV');

        self::assertTrue($renamed->isSuccess(), $renamed->getMessage());
        self::assertSame(1, $renamed->getValue());
        self::assertSame('Kids TV', $this->db->querySingle('SELECT remote_name FROM tag_mappings WHERE id = 10'));
    }

    /** @param list<int> $mappingIds */
    private function used(int $tagId, array $mappingIds): bool
    {
        $used = $this->repository->tagUsedBeyondLinks($tagId, $mappingIds);
        self::assertTrue($used->isSuccess(), $used->getMessage());

        return $used->getValue();
    }

    private static function connection(int $id, string $type): TagSyncConnection
    {
        return TagSyncConnection::fromRow(['id' => $id, 'name' => 'C' . $id, 'type' => $type], TagSyncSettings::defaults($id));
    }

    private function exec(string $sql): void
    {
        self::assertTrue($this->db->exec($sql), $this->db->lastErrorMsg());
    }
}
