<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V136FilterPresetConfigObject;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\MigrationDatabaseSnapshot;
use Tests\Support\MigrationFailureConnection;

/**
 * V136 wraps every filter preset's rule list in `{rules, filter_context}`, with Matching files
 * as the default.
 *
 * Other kinds keep their bytes, applying the step twice changes nothing, and a failing
 * statement leaves the v135 database as it was.
 */
final class V136FilterPresetConfigObjectTest extends TestCase
{
    private MigrationFailureConnection $db;

    protected function setUp(): void
    {
        $this->db = new MigrationFailureConnection(':memory:');
        $this->db->exec("CREATE TABLE ui_presets (id INTEGER PRIMARY KEY, kind TEXT NOT NULL, name TEXT NOT NULL, config_json TEXT NOT NULL DEFAULT '[]')");
    }

    public function testItTargetsOneHundredThirtySix(): void
    {
        self::assertSame(136, (new V136FilterPresetConfigObject())->targetVersion());
    }

    public function testEachRuleListBecomesTheRulesOfAnObject(): void
    {
        $this->db->exec(<<<'SQL'
            INSERT INTO ui_presets (id, kind, name, config_json) VALUES
                (1, 'filter', 'HDR', '[{"id":"rule_1","source":"video","field":"hdr_format","operator":"is_not_empty","values":[],"enabled":true,"connector":"and"}]'),
                (2, 'filter', 'Empty', '[]'),
                (3, 'filter', 'Broken', '[{"id":'),
                (4, 'filter', 'Stray object', '{"source":"video"}'),
                (5, 'filter', 'Already', '{"rules":[{"id":"rule_2"}],"filter_context":"title"}');
            SQL);

        $this->apply();
        $this->apply();

        self::assertSame(
            [
                [1, '{"rules":[{"id":"rule_1","source":"video","field":"hdr_format","operator":"is_not_empty","values":[],"enabled":true,"connector":"and"}],"filter_context":""}'],
                [2, '{"rules":[],"filter_context":""}'],
                [3, '{"rules":[],"filter_context":""}'],
                [4, '{"rules":[],"filter_context":""}'],
                [5, '{"rules":[{"id":"rule_2"}],"filter_context":"title"}'],
            ],
            $this->rows('SELECT id, config_json FROM ui_presets ORDER BY id'),
        );
    }

    /** Column, style, rename and tag workspace presets keep their bytes. */
    public function testOtherKindsAreLeftAlone(): void
    {
        $this->db->exec(<<<'SQL'
            INSERT INTO ui_presets (id, kind, name, config_json) VALUES
                (1, 'column', 'Columns', '[{"key":"file.filename"}]'),
                (2, 'style', 'Styles', '{"version":1,"styles":[]}'),
                (3, 'rename', 'Rename', '{"version":1,"mode":"current_name","rules":{}}'),
                (4, 'tag_workspace', 'Workspace', '{"version":1,"filter_rules":[]}');
            SQL);

        $this->apply();

        self::assertSame(
            [
                [1, '[{"key":"file.filename"}]'],
                [2, '{"version":1,"styles":[]}'],
                [3, '{"version":1,"mode":"current_name","rules":{}}'],
                [4, '{"version":1,"filter_rules":[]}'],
            ],
            $this->rows('SELECT id, config_json FROM ui_presets ORDER BY id'),
        );
    }

    /** Failed statements leave every preset as it was, a failure on the second row included. */
    #[DataProvider('failureStatements')]
    public function testFailurePreservesThePreviousDatabase(string $operation, string $statement): void
    {
        $this->db->exec(<<<'SQL'
            INSERT INTO ui_presets (id, kind, name, config_json) VALUES
                (1, 'filter', 'One', '[{"id":"rule_1"}]'),
                (2, 'filter', 'Two', '[{"id":"rule_2"}]');
            SQL);
        if ($operation === 'trigger') {
            $this->db->exec($statement);
        } else {
            $this->db->failNext($operation, $statement);
        }
        $before = MigrationDatabaseSnapshot::read($this->db);

        $result = $this->run136();

        self::assertTrue($result->isFailure(), $result->getMessage());
        self::assertStringContainsString('migration_failure_probe', $result->getMessage());
        self::assertSame($before, MigrationDatabaseSnapshot::read($this->db));
    }

    /** @return iterable<string, array{string, string}> */
    public static function failureStatements(): iterable
    {
        yield 'update' => ['prepare', 'UPDATE ui_presets'];
        yield 'trigger' => ['trigger', 'CREATE TRIGGER reject_second BEFORE UPDATE ON ui_presets WHEN OLD.id = 2 BEGIN SELECT RAISE(ABORT, \'migration_failure_probe\'); END'];
    }

    public function testAMissingTableIsSkipped(): void
    {
        $this->db->exec('DROP TABLE ui_presets');

        $this->apply();

        self::assertSame(0, $this->db->querySingle("SELECT COUNT(*) FROM sqlite_master WHERE name = 'ui_presets'"));
    }

    private function apply(): void
    {
        $result = $this->run136();

        self::assertTrue($result->isSuccess(), $result->getMessage());
    }

    /** @return Result<null> */
    private function run136(): Result
    {
        $logger = self::createStub(LoggerInterface::class);
        $library = self::createStub(MainDatabase::class);
        $library->method('getDb')->willReturn($this->db);

        return (new V136FilterPresetConfigObject())->apply($this->db, new SchemaDdlOperations($library, $logger), $logger);
    }

    /** @return list<list<mixed>> */
    private function rows(string $sql): array
    {
        $rows = [];
        $result = $this->db->query($sql);
        self::assertNotFalse($result);
        while (($row = $result->fetchArray(SQLITE3_NUM)) !== false) {
            $rows[] = $row;
        }

        return $rows;
    }
}
