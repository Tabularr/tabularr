<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V130RenameMatchMode;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\MigrationDatabaseSnapshot;
use Tests\Support\MigrationFailureConnection;

/**
 * V130 rewrites `use_regex` in every rename preset and rename task plan to `match_mode` and
 * `occurrence`, so each rule set replaces as it did.
 *
 * Other presets and plans keep their bytes, applying the step twice changes nothing, and a
 * failing statement leaves the v129 database as it was.
 */
final class V130RenameMatchModeTest extends TestCase
{
    private MigrationFailureConnection $db;

    protected function setUp(): void
    {
        $this->db = new MigrationFailureConnection(':memory:');
        $this->db->exec("CREATE TABLE ui_presets (id INTEGER PRIMARY KEY, kind TEXT NOT NULL, name TEXT NOT NULL, config_json TEXT NOT NULL DEFAULT '[]')");
        $this->db->exec('CREATE TABLE jobs (id INTEGER PRIMARY KEY, task_id TEXT NOT NULL, plan_json TEXT)');
    }

    public function testItTargetsOneHundredThirty(): void
    {
        self::assertSame(130, (new V130RenameMatchMode())->targetVersion());
    }

    public function testEachRegexFlagBecomesTheMatchItMeant(): void
    {
        $this->db->exec(<<<'SQL'
            INSERT INTO ui_presets (id, kind, name, config_json) VALUES
                (1, 'rename', 'On', '{"version":1,"mode":"current_name","rules":{"find":"\\d+","case_sensitive":false,"use_regex":true,"prefix":""}}'),
                (2, 'rename', 'Off', '{"version":1,"rules":{"find":".","use_regex":false}}'),
                (3, 'rename', 'Text one', '{"rules":{"find":"a","use_regex":"1"}}'),
                (4, 'rename', 'Text zero', '{"rules":{"find":"a","use_regex":"0"}}'),
                (5, 'rename', 'Number', '{"rules":{"find":"a","use_regex":1}}'),
                (6, 'rename', 'Number zero', '{"rules":{"find":"a","use_regex":0}}');
            SQL);

        $this->apply();
        $this->apply();

        self::assertSame(
            [
                [1, '{"version":1,"mode":"current_name","rules":{"find":"\\\\d+","case_sensitive":false,"prefix":"","match_mode":"regex","occurrence":"all"}}'],
                [2, '{"version":1,"rules":{"find":".","match_mode":"literal","occurrence":"all"}}'],
                [3, '{"rules":{"find":"a","match_mode":"regex","occurrence":"all"}}'],
                [4, '{"rules":{"find":"a","match_mode":"literal","occurrence":"all"}}'],
                [5, '{"rules":{"find":"a","match_mode":"regex","occurrence":"all"}}'],
                [6, '{"rules":{"find":"a","match_mode":"literal","occurrence":"all"}}'],
            ],
            $this->rows('SELECT id, config_json FROM ui_presets ORDER BY id'),
        );
    }

    /** A preset of another kind, a rename preset without the flag and an unreadable document keep their bytes. */
    public function testOtherDocumentsAreLeftAlone(): void
    {
        $this->db->exec(<<<'SQL'
            INSERT INTO ui_presets (id, kind, name, config_json) VALUES
                (1, 'filter', 'Filter', '{"rules":{"use_regex":true}}'),
                (2, 'rename', 'Template', '{"mode":"template","template":"{Movie Title}","rules":{"cleanup_trim":true}}'),
                (3, 'rename', 'Broken', '{"rules":{"use_regex":true');
            SQL);

        $this->apply();

        self::assertSame(
            [
                [1, '{"rules":{"use_regex":true}}'],
                [2, '{"mode":"template","template":"{Movie Title}","rules":{"cleanup_trim":true}}'],
                [3, '{"rules":{"use_regex":true'],
            ],
            $this->rows('SELECT id, config_json FROM ui_presets ORDER BY id'),
        );
    }

    /** A queued or retried rename keeps its regex, and other tasks' plans keep their bytes. */
    public function testRenameTaskPlansAreRewritten(): void
    {
        $this->db->exec(<<<'SQL'
            INSERT INTO jobs (id, task_id, plan_json) VALUES
                (1, 'rename-paths', '{"version":1,"mode":"rules","rules":{"find":"x","use_regex":true},"entries":[]}'),
                (2, 'rename-from-template', '{"mode":"template","rules":{"use_regex":false}}'),
                (3, 'rename-paths', '{"mode":"explicit","entries":[]}'),
                (4, 'track-edit', '{"rules":{"use_regex":true}}'),
                (5, 'rename-paths', NULL);
            SQL);

        $this->apply();

        self::assertSame(
            [
                [1, '{"version":1,"mode":"rules","rules":{"find":"x","match_mode":"regex","occurrence":"all"},"entries":[]}'],
                [2, '{"mode":"template","rules":{"match_mode":"literal","occurrence":"all"}}'],
                [3, '{"mode":"explicit","entries":[]}'],
                [4, '{"rules":{"use_regex":true}}'],
                [5, null],
            ],
            $this->rows('SELECT id, plan_json FROM jobs ORDER BY id'),
        );
    }

    /** Failed statements leave every document as it was. */
    #[DataProvider('failureStatements')]
    public function testFailurePreservesThePreviousDatabase(string $operation, string $statement): void
    {
        $this->db->exec(<<<'SQL'
            INSERT INTO ui_presets (id, kind, name, config_json) VALUES (1, 'rename', 'On', '{"rules":{"use_regex":true}}');
            INSERT INTO jobs (id, task_id, plan_json) VALUES (1, 'rename-paths', '{"rules":{"use_regex":true}}');
            SQL);
        $this->db->failNext($operation, $statement);
        $before = MigrationDatabaseSnapshot::read($this->db);

        $result = $this->run130();

        self::assertTrue($result->isFailure(), $result->getMessage());
        self::assertStringContainsString('migration_failure_probe', $result->getMessage());
        self::assertSame($before, MigrationDatabaseSnapshot::read($this->db));
    }

    /** @return iterable<string, array{string, string}> */
    public static function failureStatements(): iterable
    {
        yield 'begin' => ['exec', 'BEGIN IMMEDIATE'];
        yield 'presets' => ['prepare', 'UPDATE ui_presets'];
        yield 'plans' => ['prepare', 'UPDATE jobs'];
        yield 'commit' => ['exec', 'COMMIT'];
    }

    private function apply(): void
    {
        $result = $this->run130();

        self::assertTrue($result->isSuccess(), $result->getMessage());
    }

    /** @return Result<null> */
    private function run130(): Result
    {
        $logger = self::createStub(LoggerInterface::class);
        $library = self::createStub(MainDatabase::class);
        $library->method('getDb')->willReturn($this->db);

        return (new V130RenameMatchMode())->apply($this->db, new SchemaDdlOperations($library, $logger), $logger);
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
