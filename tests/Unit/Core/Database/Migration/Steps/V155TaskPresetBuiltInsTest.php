<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V155TaskPresetBuiltIns;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\ResultHandler;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\MigrationFailureConnection;

/** Pins the built-in key column, its unique index and the cleared description copies. */
final class V155TaskPresetBuiltInsTest extends TestCase
{
    private MigrationFailureConnection $db;
    private SchemaDdlOperations $ddl;
    private LoggerInterface $logger;

    protected function setUp(): void
    {
        $this->db = new MigrationFailureConnection(':memory:');
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        $this->logger = self::createStub(LoggerInterface::class);
        $this->ddl = new SchemaDdlOperations($main, $this->logger);
        self::assertTrue($this->db->exec("CREATE TABLE task_presets (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                preset_name TEXT NOT NULL,
                task_key TEXT NOT NULL,
                description TEXT,
                options_json TEXT NOT NULL DEFAULT '{}',
                created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
            )"));
        self::assertTrue($this->db->exec("INSERT INTO task_presets (id, preset_name, task_key, description) VALUES
            (1, 'English audio first', 'c89a360c', 'Puts English audio first.'),
            (2, 'Default - System: Library Scan', 'bb3ab062', 'Run App\\Tasks\\System\\LibraryScanTask through the task engine.'),
            (3, 'Nightly', '5184af5c', NULL),
            (4, 'Filipino Shows', 'c89a360c', '')"));
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testTheKeyColumnIsAddedUniqueAndOnlyEditTracksKeepsItsDescriptions(): void
    {
        $step = new V155TaskPresetBuiltIns();
        self::assertSame(155, $step->targetVersion());

        $result = $step->apply($this->db, $this->ddl, $this->logger)->log(new ResultHandler($this->logger));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame('Puts English audio first.', $this->db->querySingle('SELECT description FROM task_presets WHERE id = 1'));
        self::assertSame('', $this->db->querySingle('SELECT description FROM task_presets WHERE id = 2'));
        self::assertNull($this->db->querySingle('SELECT description FROM task_presets WHERE id = 3'));
        self::assertSame(0, $this->db->querySingle('SELECT COUNT(*) FROM task_presets WHERE builtin_key IS NOT NULL'));
        self::assertTrue($this->db->exec("UPDATE task_presets SET builtin_key = 'a:b' WHERE id = 1"));
        self::assertTrue($this->db->exec('UPDATE task_presets SET builtin_key = NULL WHERE id = 2'));
        self::assertFalse($this->db->exec("UPDATE task_presets SET builtin_key = 'a:b' WHERE id = 3"));

        $again = $step->apply($this->db, $this->ddl, $this->logger)->log(new ResultHandler($this->logger));
        self::assertTrue($again->isSuccess(), $again->getMessage());
    }

    public function testTheStepMatchesTheCurrentSchema(): void
    {
        (new V155TaskPresetBuiltIns())->apply($this->db, $this->ddl, $this->logger)->log(new ResultHandler($this->logger));
        $fresh = new MigrationFailureConnection(':memory:');
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($fresh);
        (new CurrentSchema($main, new SchemaDdlOperations($main, $this->logger)))->create();

        $index = "SELECT sql FROM sqlite_master WHERE name = 'idx_task_presets_builtin_key'";
        self::assertSame($fresh->querySingle($index), $this->db->querySingle($index));
        $fresh->close();
    }

    #[DataProvider('failures')]
    public function testFailureRollsBackTheColumnAndTheDescriptions(string $operation, string $needle): void
    {
        $this->db->failNext($operation, $needle);

        $result = (new V155TaskPresetBuiltIns())->apply($this->db, $this->ddl, $this->logger)->log(new ResultHandler($this->logger));

        self::assertTrue($result->isFailure());
        self::assertFalse($this->ddl->columnExists('task_presets', 'builtin_key'));
        self::assertNotSame('', $this->db->querySingle('SELECT description FROM task_presets WHERE id = 2'));
    }

    /** @return array<string, array{string, string}> */
    public static function failures(): array
    {
        return [
            'begin' => ['exec', 'BEGIN IMMEDIATE'],
            'index' => ['exec', 'CREATE UNIQUE INDEX'],
            'clear' => ['prepare', 'UPDATE task_presets'],
            'commit' => ['exec', 'COMMIT'],
        ];
    }
}
