<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V157TaskPresetUids;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\ResultHandler;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\MigrationFailureConnection;

/** Pins the portable id column, its unique index and the ids it fills in. */
final class V157TaskPresetUidsTest extends TestCase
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
                updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
                builtin_key TEXT
            )"));
        self::assertTrue($this->db->exec("INSERT INTO task_presets (id, preset_name, task_key, builtin_key) VALUES
            (1, 'English audio first', 'c89a360c', NULL),
            (2, 'Standard Fix', 'dca621c0', 'dca621c0:standard'),
            (3, 'Nightly', '5184af5c', NULL)"));
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testEveryRowGetsADistinctIdAndTheIndexRefusesADuplicate(): void
    {
        $step = new V157TaskPresetUids();
        self::assertSame(157, $step->targetVersion());

        $result = $step->apply($this->db, $this->ddl, $this->logger)->log(new ResultHandler($this->logger));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(3, $this->db->querySingle("SELECT COUNT(DISTINCT uid) FROM task_presets WHERE uid GLOB '" . str_repeat('[0-9a-f]', 32) . "'"));
        $uid = $this->db->querySingle('SELECT uid FROM task_presets WHERE id = 1');
        self::assertIsString($uid);
        self::assertFalse($this->db->exec("UPDATE task_presets SET uid = '" . $uid . "' WHERE id = 2"));
        self::assertTrue($this->db->exec("INSERT INTO task_presets (preset_name, task_key) VALUES ('Fixture row', 'c89a360c')"), 'A row without an id still inserts.');

        $again = $step->apply($this->db, $this->ddl, $this->logger)->log(new ResultHandler($this->logger));
        self::assertTrue($again->isSuccess(), $again->getMessage());
        self::assertSame($uid, $this->db->querySingle('SELECT uid FROM task_presets WHERE id = 1'), 'A written id never changes.');
    }

    public function testTheStepMatchesTheCurrentSchema(): void
    {
        (new V157TaskPresetUids())->apply($this->db, $this->ddl, $this->logger)->log(new ResultHandler($this->logger));
        $fresh = new MigrationFailureConnection(':memory:');
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($fresh);
        (new CurrentSchema($main, new SchemaDdlOperations($main, $this->logger)))->create();

        $index = "SELECT sql FROM sqlite_master WHERE name = 'idx_task_presets_uid'";
        self::assertSame($fresh->querySingle($index), $this->db->querySingle($index));
        self::assertSame(0, $fresh->querySingle('SELECT COUNT(*) FROM task_presets'), 'A fresh database seeds no preset. The first web boot saves the starter ones.');
        $fresh->close();
    }

    #[DataProvider('failures')]
    public function testFailureRollsBackTheColumn(string $operation, string $needle): void
    {
        $this->db->failNext($operation, $needle);

        $result = (new V157TaskPresetUids())->apply($this->db, $this->ddl, $this->logger)->log(new ResultHandler($this->logger));

        self::assertTrue($result->isFailure());
        self::assertFalse($this->ddl->columnExists('task_presets', 'uid'));
    }

    /** @return array<string, array{string, string}> */
    public static function failures(): array
    {
        return [
            'begin'  => ['exec', 'BEGIN IMMEDIATE'],
            'fill'   => ['exec', 'UPDATE task_presets'],
            'index'  => ['exec', 'CREATE UNIQUE INDEX'],
            'commit' => ['exec', 'COMMIT'],
        ];
    }
}
