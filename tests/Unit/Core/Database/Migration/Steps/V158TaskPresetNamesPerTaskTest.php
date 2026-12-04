<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V158TaskPresetNamesPerTask;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\ResultHandler;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\MigrationFailureConnection;

/** Pins the swap from a name unique across every task to a name unique within its task. */
final class V158TaskPresetNamesPerTaskTest extends TestCase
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
                task_key TEXT NOT NULL
            )"));
        self::assertTrue($this->db->exec('CREATE UNIQUE INDEX idx_task_presets_name ON task_presets(preset_name COLLATE NOCASE)'));
        self::assertTrue($this->db->exec("INSERT INTO task_presets (id, preset_name, task_key) VALUES (1, 'Standard Fix', 'dca621c0'), (2, 'Nightly', '5184af5c')"));
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testTwoTasksMayHoldOneNameAndOneTaskStillMayNot(): void
    {
        $step = new V158TaskPresetNamesPerTask();
        self::assertSame(158, $step->targetVersion());
        self::assertFalse($this->db->exec("INSERT INTO task_presets (preset_name, task_key) VALUES ('standard fix', '2b024fe0')"));

        $result = $step->apply($this->db, $this->ddl, $this->logger)->log(new ResultHandler($this->logger));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(2, $this->db->querySingle('SELECT COUNT(*) FROM task_presets'), 'No row changes.');
        self::assertTrue($this->db->exec("INSERT INTO task_presets (preset_name, task_key) VALUES ('standard fix', '2b024fe0')"));
        self::assertFalse($this->db->exec("INSERT INTO task_presets (preset_name, task_key) VALUES ('STANDARD FIX', 'dca621c0')"));
        self::assertSame(0, $this->db->querySingle("SELECT COUNT(*) FROM sqlite_master WHERE name = 'idx_task_presets_name'"));

        $again = $step->apply($this->db, $this->ddl, $this->logger)->log(new ResultHandler($this->logger));
        self::assertTrue($again->isSuccess(), $again->getMessage());
    }

    public function testTheStepMatchesTheCurrentSchema(): void
    {
        (new V158TaskPresetNamesPerTask())->apply($this->db, $this->ddl, $this->logger)->log(new ResultHandler($this->logger));
        $fresh = new MigrationFailureConnection(':memory:');
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($fresh);
        (new CurrentSchema($main, new SchemaDdlOperations($main, $this->logger)))->create();

        $index = "SELECT sql FROM sqlite_master WHERE name = 'idx_task_presets_task_name'";
        self::assertSame($fresh->querySingle($index), $this->db->querySingle($index));
        self::assertSame(0, $fresh->querySingle("SELECT COUNT(*) FROM sqlite_master WHERE name = 'idx_task_presets_name'"));
        $fresh->close();
    }

    #[DataProvider('failures')]
    public function testFailureKeepsTheOldIndex(string $operation, string $needle): void
    {
        $this->db->failNext($operation, $needle);

        $result = (new V158TaskPresetNamesPerTask())->apply($this->db, $this->ddl, $this->logger)->log(new ResultHandler($this->logger));

        self::assertTrue($result->isFailure());
        self::assertSame(1, $this->db->querySingle("SELECT COUNT(*) FROM sqlite_master WHERE name = 'idx_task_presets_name'"));
        self::assertSame(0, $this->db->querySingle("SELECT COUNT(*) FROM sqlite_master WHERE name = 'idx_task_presets_task_name'"));
    }

    /** @return array<string, array{string, string}> */
    public static function failures(): array
    {
        return [
            'begin'  => ['exec', 'BEGIN IMMEDIATE'],
            'drop'   => ['exec', 'DROP INDEX'],
            'create' => ['exec', 'CREATE UNIQUE INDEX'],
            'commit' => ['exec', 'COMMIT'],
        ];
    }
}
