<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V142AppTagRolesRulesAndHides;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;

/**
 * Existing catalog rows gain empty roles, and a hide goes with its link and with its title.
 *
 * The parent tables are the v141 shapes the step meets, reduced to the columns it touches.
 */
final class V142AppTagRolesRulesAndHidesTest extends TestCase
{
    use AssertsResults;

    private SqliteConnection $db;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        self::assertTrue($this->db->exec('PRAGMA foreign_keys = ON'));
        self::assertTrue($this->db->exec(<<<'SQL'
CREATE TABLE connections (id INTEGER PRIMARY KEY);
CREATE TABLE media_titles (id INTEGER PRIMARY KEY);
CREATE TABLE tag_mappings (id INTEGER PRIMARY KEY, connection_id INTEGER NOT NULL REFERENCES connections(id));
CREATE TABLE mediamanager_tags (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    connection_id INTEGER NOT NULL,
    service TEXT NOT NULL,
    remote_tag_id TEXT NOT NULL,
    name TEXT NOT NULL,
    title_count INTEGER NOT NULL DEFAULT 0,
    FOREIGN KEY(connection_id) REFERENCES connections(id),
    UNIQUE(connection_id, remote_tag_id)
);
INSERT INTO connections (id) VALUES (1);
INSERT INTO media_titles (id) VALUES (10), (11);
INSERT INTO tag_mappings (id, connection_id) VALUES (5, 1), (6, 1);
INSERT INTO mediamanager_tags (connection_id, service, remote_tag_id, name) VALUES (1, 'sonarr', '208', 'anime');
SQL));
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testExistingTagsGainEmptyRolesAndTheStepIsIdempotent(): void
    {
        $step = new V142AppTagRolesRulesAndHides();
        self::assertSame(142, $step->targetVersion());

        $this->apply();
        $this->apply();

        self::assertSame('{}', $this->db->querySingle("SELECT roles_json FROM mediamanager_tags WHERE remote_tag_id = '208'"));
        self::assertSame(0, $this->db->querySingle('SELECT COUNT(*) FROM mediamanager_auto_tag_rules'));
        self::assertSame(0, $this->db->querySingle('SELECT COUNT(*) FROM tag_mapping_exclusions'));
        self::assertSame(
            'idx_tag_mapping_exclusions_title',
            $this->db->querySingle("SELECT name FROM sqlite_master WHERE type = 'index' AND tbl_name = 'tag_mapping_exclusions' AND sql IS NOT NULL"),
        );
    }

    public function testAHideGoesWithItsLinkAndWithItsTitle(): void
    {
        $this->apply();
        self::assertTrue($this->db->exec(
            "INSERT INTO tag_mapping_exclusions (mapping_id, media_title_id, created_at)
             VALUES (5, 10, '2026-10-22 00:00:00'), (6, 10, '2026-10-22 00:00:00'), (6, 11, '2026-10-22 00:00:00')",
        ));

        self::assertTrue($this->db->exec('DELETE FROM tag_mappings WHERE id = 5'));
        self::assertTrue($this->db->exec('DELETE FROM media_titles WHERE id = 11'));

        self::assertSame('6:10', $this->db->querySingle("SELECT group_concat(mapping_id || ':' || media_title_id) FROM tag_mapping_exclusions"));
    }

    public function testAHideNeedsAnExistingLinkAndTitleAndIsStoredOnce(): void
    {
        $this->apply();
        $insert = "INSERT INTO tag_mapping_exclusions (mapping_id, media_title_id, created_at) VALUES (%d, %d, '2026-10-22 00:00:00')";
        $first = sprintf($insert, 5, 10);
        $again = sprintf($insert, 5, 10);

        self::assertTrue($this->db->exec($first));
        self::assertFalse(@$this->db->exec($again));
        self::assertFalse(@$this->db->exec(sprintf($insert, 99, 10)));
        self::assertFalse(@$this->db->exec(sprintf($insert, 5, 99)));
    }

    public function testARuleStoresOneRowPerConnectionAndRuleWithAFlagOfZeroOrOne(): void
    {
        $this->apply();
        $insert = "INSERT INTO mediamanager_auto_tag_rules (connection_id, remote_rule_id, name, remove_automatically, tag_ids_json)
                   VALUES (1, %d, 'NOT X265', %d, '[3]')";

        self::assertTrue($this->db->exec(sprintf($insert, 1, 1)));
        self::assertFalse(@$this->db->exec(sprintf($insert, 1, 0)));
        self::assertFalse(@$this->db->exec(sprintf($insert, 2, 2)));
    }

    private function apply(): void
    {
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        $logger = self::createStub(LoggerInterface::class);

        self::assertSucceeded((new V142AppTagRolesRulesAndHides())->apply($this->db, new SchemaDdlOperations($main, $logger), $logger));
    }
}
