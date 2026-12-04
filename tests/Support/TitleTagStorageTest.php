<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Library\Files\MediaWriteTransaction;
use App\Library\TitleTags\Remote\TitleTagOwedPushRepository;
use PHPUnit\Framework\TestCase;

/** Builds title-tag storage over the production schema in memory. */
abstract class TitleTagStorageTest extends TestCase
{
    use AssertsResults;

    protected StatementRefusingSqliteConnection $db;
    protected MainDatabase $main;
    protected LoggerInterface $logger;
    protected SqliteRunnerFactory $factory;
    protected MediaWriteTransaction $transaction;
    protected TagSyncFixture $fixture;
    protected TitleTagOwedPushRepository $owedPushes;

    protected function setUp(): void
    {
        $this->db = new StatementRefusingSqliteConnection(':memory:');
        (new \App\Core\Database\SqliteConnectionFactory())->configure($this->db, self::createStub(\App\Core\Logging\LoggerInterface::class));
        self::assertTrue($this->db->exec('PRAGMA foreign_keys = ON'));
        $this->main = self::createStub(MainDatabase::class);
        $this->main->method('getDb')->willReturn($this->db);
        $this->main->method('getDatabasePath')->willReturn(':memory:');
        $this->logger = self::createStub(LoggerInterface::class);
        $this->factory = new SqliteRunnerFactory();
        (new CurrentSchema($this->main, new SchemaDdlOperations($this->main, $this->logger)))->create();
        $this->transaction = new MediaWriteTransaction($this->main, $this->logger, $this->factory);
        $config = self::createStub(Config::class);
        $config->method('settingInt')->willReturn(15);
        $this->fixture = TagSyncFixture::create($this->main, $this->logger, $this->factory, $this->transaction, $config);
        $this->owedPushes = new TitleTagOwedPushRepository($this->main, $this->logger, $this->factory);
        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES (1, 'sonarr', 'Sonarr', 'sonarr')");
        foreach ([1, 2] as $id) {
            $this->exec("INSERT INTO tags (id, tag_key, label, label_normalized, created_at, updated_at)
                VALUES ({$id}, 'tag-{$id}', 'Tag {$id}', 'tag {$id}', '2026-01-01', '2026-01-01')");
            $this->exec("INSERT INTO tag_mappings (id, direction, connection_id, remote_key, remote_name, tag_id, created_at, updated_at)
                VALUES ({$id}, 'bidirectional', 1, '{$id}', 'Remote {$id}', {$id}, '2026-01-01', '2026-01-01')");
        }
        foreach ([10, 11, 12] as $id) {
            $this->exec("INSERT INTO media_titles (id, title, title_normalized, title_path, kind, created_at, updated_at)
                VALUES ({$id}, 'Title {$id}', 'title {$id}', '/media/{$id}', 'series', '2026-01-01', '2026-01-01')");
            $this->exec("INSERT INTO mediamanager_titles (media_title_id, connection_id, service, remote_id, tags_json, created_at, updated_at)
                VALUES ({$id}, 1, 'sonarr', '{$id}', '[1]', '2026-01-01', '2026-01-01')");
        }
        $this->exec("INSERT INTO media_title_tags (media_title_id, tag_id, source_kind, source_key, created_at, updated_at)
            VALUES (10, 1, 'integration', 'mapping:1', '2026-01-01', '2026-01-01')");
        $this->exec('INSERT INTO tag_owed_pushes (id, mapping_id, media_title_id, operation, available_at, created_at, updated_at) VALUES (1, 1, 10, \'add\', \'2000-01-01\', \'2000-01-01\', \'2000-01-01\')');
        $this->exec("INSERT INTO tag_definitions (id, kind, name, name_normalized, config_json, created_at, updated_at)
            VALUES (1, 'rule', 'Rule', 'rule', '{\"conditions\":[{\"source\":\"title\",\"field\":\"title_tags\",\"values\":[\"tag-1\"]}]}', '2026-01-01', '2026-01-01')");
        $this->exec('INSERT INTO tag_definition_tags (definition_id, tag_id) VALUES (1, 1)');
        $this->exec("INSERT INTO tag_former_links (connection_id, remote_name, tag_id, created_at) VALUES (1, 'Old', 1, '2026-01-01')");
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    /** Makes SQLite refuse a chosen write after its statement prepares successfully. */
    protected function refuseWrite(string $table, string $operation): void
    {
        $this->exec("CREATE TRIGGER refuse_write BEFORE {$operation} ON {$table}
            BEGIN SELECT RAISE(ABORT, 'storage refusal'); END");
    }

    /** Executes fixture SQL and verifies that the seed succeeds. */
    protected function exec(string $sql): void
    {
        self::assertTrue($this->db->exec($sql), $this->db->lastErrorMsg());
    }

    /** @return list<array<string, mixed>> */
    protected function rows(string $sql): array
    {
        $result = $this->db->query($sql);
        self::assertNotFalse($result);
        $rows = $result->fetchAll(SQLITE3_ASSOC);
        self::assertNotFalse($rows);
        $result->finalize();

        return $rows;
    }
}
