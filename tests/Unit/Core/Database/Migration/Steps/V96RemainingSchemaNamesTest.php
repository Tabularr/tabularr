<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V96RemainingSchemaNames;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\RowCast;
use PHPUnit\Framework\TestCase;

/** Renames the title tag source, the preset kind and the tag push table, and keeps every row. */
final class V96RemainingSchemaNamesTest extends TestCase
{
    public function testRenamesKeepEveryRowAndMoveTheIndexes(): void
    {
        $db = $this->databaseAtNinetyFive();

        $this->applyTwice($db);

        self::assertSame('integration:mapping:4|rule:7', $db->querySingle(
            "SELECT GROUP_CONCAT(source_kind || ':' || source_key, '|') FROM (SELECT * FROM media_title_tags ORDER BY source_kind)",
        ));
        self::assertSame('column,rename', $db->querySingle('SELECT GROUP_CONCAT(kind) FROM (SELECT kind FROM ui_presets ORDER BY id)'));
        self::assertSame('add', $db->querySingle('SELECT operation FROM tag_pushes WHERE mapping_id = 4'));
        self::assertSame(0, (int) $db->querySingle("SELECT COUNT(*) FROM sqlite_master WHERE name = 'tag_push_outbox'"));

        self::assertSame(
            ['idx_media_title_tags_source', 'idx_tag_pushes_ready', 'idx_ui_presets_kind_default', 'idx_ui_presets_kind_hidden', 'idx_ui_presets_kind_system'],
            $this->namedIndexes($db),
        );
        self::assertStringContainsString('source_kind', RowCast::string($db->querySingle(
            "SELECT sql FROM sqlite_master WHERE name = 'idx_media_title_tags_source'",
        )));
    }

    /**
     * `DROP INDEX` deletes a retired index's statistics and a table rename leaves its rows
     * under the old name, so the step writes both under the new names.
     */
    public function testCarriesTheStatisticsUnderTheNewNames(): void
    {
        $db = $this->databaseAtNinetyFive();
        self::assertTrue($db->exec('ANALYZE'));
        $before = $this->statistics($db);
        self::assertArrayHasKey('ui_presets/idx_ui_presets_type_hidden', $before);
        self::assertArrayHasKey('tag_push_outbox/idx_tag_push_outbox_ready', $before);

        $this->applyTwice($db);

        $renamed = [];
        foreach ($before as $key => $stat) {
            $renamed[strtr($key, [
                'tag_push_outbox' => 'tag_pushes',
                'idx_ui_presets_type_' => 'idx_ui_presets_kind_',
            ])] = $stat;
        }
        ksort($renamed);
        self::assertSame($renamed, $this->statistics($db));
    }

    private function databaseAtNinetyFive(): SqliteConnection
    {
        $db = new SqliteConnection(':memory:');
        self::assertTrue($db->exec(<<<'SQL'
            CREATE TABLE media_title_tags (
                media_title_id INTEGER NOT NULL,
                tag_id INTEGER NOT NULL,
                source_type TEXT NOT NULL,
                source_key TEXT NOT NULL,
                PRIMARY KEY (media_title_id, tag_id, source_type, source_key)
            );
            CREATE INDEX idx_media_title_tags_source ON media_title_tags(source_type, source_key);
            INSERT INTO media_title_tags VALUES (1, 2, 'rule', '7'), (1, 3, 'integration', 'mapping:4');
            CREATE TABLE ui_presets (id INTEGER PRIMARY KEY AUTOINCREMENT, type TEXT NOT NULL, name TEXT NOT NULL,
                is_system INTEGER NOT NULL DEFAULT 0, is_hidden INTEGER NOT NULL DEFAULT 0, is_default INTEGER NOT NULL DEFAULT 0);
            CREATE INDEX idx_ui_presets_type_hidden  ON ui_presets(type, is_hidden);
            CREATE INDEX idx_ui_presets_type_default ON ui_presets(type, is_default);
            CREATE INDEX idx_ui_presets_type_system  ON ui_presets(type, is_system);
            INSERT INTO ui_presets (type, name) VALUES ('column', 'Mine'), ('rename', 'Tidy');
            CREATE TABLE tag_push_outbox (id INTEGER PRIMARY KEY AUTOINCREMENT, mapping_id INTEGER NOT NULL,
                media_title_id INTEGER NOT NULL, operation TEXT NOT NULL, available_at TEXT NOT NULL,
                UNIQUE (mapping_id, media_title_id));
            CREATE INDEX idx_tag_push_outbox_ready ON tag_push_outbox(available_at, mapping_id);
            INSERT INTO tag_push_outbox (mapping_id, media_title_id, operation, available_at) VALUES (4, 1, 'add', '2026-09-26 10:00:00');
            SQL));

        return $db;
    }

    private function applyTwice(SqliteConnection $db): void
    {
        $logger = self::createStub(LoggerInterface::class);
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($db);
        $step = new V96RemainingSchemaNames();
        $ddl = new SchemaDdlOperations($main, $logger);

        self::assertSame(96, $step->targetVersion());
        self::assertTrue($step->apply($db, $ddl, $logger)->isSuccess());
        self::assertTrue($step->apply($db, $ddl, $logger)->isSuccess(), 'A second run on the renamed schema is a no-op.');
    }

    /** @return array<string, string> `table/index` to its stat, in key order */
    private function statistics(SqliteConnection $db): array
    {
        $result = $db->query('SELECT tbl, idx, stat FROM sqlite_stat1');
        self::assertNotFalse($result);
        $rows = [];
        while ($row = $result->fetchArray(SQLITE3_NUM)) {
            $rows[RowCast::string($row[0]) . '/' . RowCast::string($row[1])] = RowCast::string($row[2]);
        }
        $result->finalize();
        ksort($rows);

        return $rows;
    }

    /** @return list<string> */
    private function namedIndexes(SqliteConnection $db): array
    {
        $result = $db->query("SELECT name FROM sqlite_master WHERE type = 'index' AND sql IS NOT NULL ORDER BY name");
        self::assertNotFalse($result);
        $names = [];
        while ($row = $result->fetchArray(SQLITE3_NUM)) {
            $names[] = RowCast::string($row[0]);
        }
        $result->finalize();

        return $names;
    }
}
