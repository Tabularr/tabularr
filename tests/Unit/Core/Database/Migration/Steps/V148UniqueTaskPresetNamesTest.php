<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V148UniqueTaskPresetNames;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\ResultHandler;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\MigrationFailureConnection;

/** Pins duplicate repair, suffix collisions and atomic failure against the real schema. */
final class V148UniqueTaskPresetNamesTest extends TestCase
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
        (new CurrentSchema($main, $this->ddl))->create();
        self::assertTrue($this->db->exec('DELETE FROM task_presets'));
        self::assertTrue($this->db->exec("INSERT INTO task_presets (id, preset_name, task_key, description, options_json) VALUES
            (1, 'English audio first', 'one', 'Keep', '{\"deep\":true}'),
            (2, 'ENGLISH AUDIO FIRST', 'two', 'Keep', '{\"deep\":true}'),
            (3, 'ENGLISH AUDIO FIRST (2)', 'three', 'Keep', '{\"deep\":true}'),
            (4, 'English audio first', 'four', 'Keep', '{\"deep\":true}'),
            (5, 'English then Japanese audio', 'five', '', '{}'),
            (6, 'english THEN Japanese audio', 'six', '', '{}'),
            (7, 'English subtitles default', 'seven', '', '{}'),
            (8, 'english subtitles default', 'eight', '', '{}')"));
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testDuplicatesTakeFreeSuffixesAndKeepTheirIdsAndOptions(): void
    {
        $step = new V148UniqueTaskPresetNames();
        self::assertSame(148, $step->targetVersion());
        $result = $step->apply($this->db, $this->ddl, $this->logger)->log(new ResultHandler($this->logger));
        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame('ENGLISH AUDIO FIRST (3)', $this->db->querySingle('SELECT preset_name FROM task_presets WHERE id = 2'));
        self::assertSame('English audio first (4)', $this->db->querySingle('SELECT preset_name FROM task_presets WHERE id = 4'));
        self::assertSame('english THEN Japanese audio (2)', $this->db->querySingle('SELECT preset_name FROM task_presets WHERE id = 6'));
        self::assertSame('english subtitles default (2)', $this->db->querySingle('SELECT preset_name FROM task_presets WHERE id = 8'));
        self::assertSame(8, $this->db->querySingle('SELECT COUNT(*) FROM task_presets'));
        self::assertSame('Keep', $this->db->querySingle('SELECT description FROM task_presets WHERE id = 2'));
        self::assertSame('{"deep":true}', $this->db->querySingle('SELECT options_json FROM task_presets WHERE id = 2'));
        self::assertSame('two', $this->db->querySingle('SELECT task_key FROM task_presets WHERE id = 2'));
        $again = $step->apply($this->db, $this->ddl, $this->logger)->log(new ResultHandler($this->logger));
        self::assertTrue($again->isSuccess());
        self::assertFalse($this->db->exec("INSERT INTO task_presets (preset_name, task_key) VALUES ('english audio first', 'new')"));
    }

    public function testSchemaSeedsLeaveNamesOwnedByAnotherTaskAloneIgnoringCase(): void
    {
        $result = (new V148UniqueTaskPresetNames())->apply($this->db, $this->ddl, $this->logger)->log(new ResultHandler($this->logger));
        self::assertTrue($result->isSuccess());
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        (new CurrentSchema($main, $this->ddl))->ensure();
        self::assertSame(8, $this->db->querySingle('SELECT COUNT(*) FROM task_presets'));
        self::assertSame('one', $this->db->querySingle('SELECT task_key FROM task_presets WHERE id = 1'));
    }

    #[DataProvider('failures')]
    public function testFailureRollsBackEveryRename(string $operation, string $needle): void
    {
        $this->db->failNext($operation, $needle);
        $result = (new V148UniqueTaskPresetNames())->apply($this->db, $this->ddl, $this->logger)->log(new ResultHandler($this->logger));
        self::assertTrue($result->isFailure());
        self::assertSame('ENGLISH AUDIO FIRST', $this->db->querySingle('SELECT preset_name FROM task_presets WHERE id = 2'));
        self::assertSame(0, $this->db->querySingle("SELECT COUNT(*) FROM sqlite_master WHERE name = 'idx_task_presets_name'"));
    }

    /** @return array<string, array{string, string}> */
    public static function failures(): array
    {
        return [
            'begin' => ['exec', 'BEGIN IMMEDIATE'],
            'read' => ['prepare', 'SELECT id, preset_name'],
            'lookup' => ['prepare', 'SELECT 1 FROM task_presets'],
            'rename' => ['prepare', 'UPDATE task_presets'],
            'index' => ['exec', 'CREATE UNIQUE INDEX'],
            'commit' => ['exec', 'COMMIT'],
        ];
    }
}
