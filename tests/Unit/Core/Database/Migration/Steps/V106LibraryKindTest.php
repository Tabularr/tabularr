<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\MigrationStep;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\Migration\Steps\V106LibraryKind;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use PHPUnit\Framework\TestCase;
use Tests\Support\MigrationV81Fixture;

/**
 * V106 adds `kind` to `libraries`, and every existing row reads as a library. The v105 shape
 * comes from the v81 fixture walked through the real steps before V106.
 */
final class V106LibraryKindTest extends TestCase
{
    private SqliteConnection $db;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        MigrationV81Fixture::load($this->db);
        foreach (SchemaMigrator::migrationSteps() as $step) {
            if ($step->targetVersion() < 106) {
                self::assertTrue($this->applyStep($step)->isSuccess(), $step::class);
            }
        }

        $this->exec("INSERT INTO libraries (id, config_key, name) VALUES (1, 'films', 'Films'), (2, 'shows', 'Shows')");
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testItTargetsOneHundredAndSix(): void
    {
        self::assertSame(106, (new V106LibraryKind())->targetVersion());
    }

    public function testEveryExistingRowIsALibrary(): void
    {
        self::assertTrue($this->apply()->isSuccess());

        self::assertSame('1:library,2:library', $this->rows());
    }

    public function testTheKindRefusesAValueOutsideItsTwo(): void
    {
        self::assertTrue($this->apply()->isSuccess());

        self::assertFalse(@$this->db->exec("UPDATE libraries SET kind = 'folder' WHERE id = 1"));
        self::assertTrue($this->db->exec("UPDATE libraries SET kind = 'work_folder' WHERE id = 1"));
        self::assertSame('1:work_folder,2:library', $this->rows());
    }

    public function testApplyingTwiceChangesNothing(): void
    {
        self::assertTrue($this->apply()->isSuccess());
        $this->exec("UPDATE libraries SET kind = 'work_folder' WHERE id = 2");
        self::assertTrue($this->apply()->isSuccess());

        self::assertSame('1:library,2:work_folder', $this->rows());
    }

    /** @return Result<null> */
    private function apply(): Result
    {
        return $this->applyStep(new V106LibraryKind());
    }

    /** @return Result<null> */
    private function applyStep(MigrationStep $step): Result
    {
        $logger = self::createStub(LoggerInterface::class);
        $library = self::createStub(MainDatabase::class);
        $library->method('getDb')->willReturn($this->db);

        return $step->apply($this->db, new SchemaDdlOperations($library, $logger), $logger);
    }

    private function rows(): string
    {
        $result = $this->db->query('SELECT id, kind FROM libraries ORDER BY id');
        self::assertNotFalse($result);
        $out = [];
        while (is_array($row = $result->fetchArray(SQLITE3_ASSOC))) {
            $out[] = implode(':', array_map(
                static fn(mixed $value): string => is_scalar($value) ? (string) $value : '?',
                array_values($row),
            ));
        }
        $result->finalize();

        return implode(',', $out);
    }

    private function exec(string $sql): void
    {
        self::assertTrue($this->db->exec($sql), $this->db->lastErrorMsg());
    }
}
