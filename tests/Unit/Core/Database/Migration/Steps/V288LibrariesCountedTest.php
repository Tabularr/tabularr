<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\Migration\Steps\V288LibrariesCounted;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\Schema\TableChangeCounts;
use App\Core\Utils\RowCast;
use Tests\Support\LibraryMutationDatabaseTest;

/**
 * Mirrors: src/Core/Database/Migration/Steps/V288LibrariesCounted.php
 *
 * V288 gives a database of V287 the change count of `libraries` and its triggers, which a fresh
 * database has, so the stored count of library files is kept until a library's id, kind, or removal
 * changes, and a write of the values a library already holds, as the configuration sync makes at
 * each start, moves nothing. A second run changes nothing.
 */
final class V288LibrariesCountedTest extends LibraryMutationDatabaseTest
{
    public function testTheStepNamesItsOwnTable(): void
    {
        $file = (new \ReflectionClass(V288LibrariesCounted::class))->getFileName();
        self::assertIsString($file);
        $source = (string) file_get_contents($file);

        self::assertStringNotContainsString('TableChangeCounts::MAIN', $source, 'The step reads the live list of watched tables.');
        $tables = (new \ReflectionClassConstant(V288LibrariesCounted::class, 'TABLES'))->getValue();
        self::assertIsArray($tables);
        self::assertSame(TableChangeCounts::MAIN['libraries'], $tables['libraries'] ?? null, 'The step counts libraries as a fresh database does.');
    }

    public function testTheStepCountsTheChangesToLibrariesThatMatter(): void
    {
        $fresh = $this->objects();
        $this->exec("DROP TRIGGER app_table_changes_libraries_updated");
        $this->exec("DROP TRIGGER app_table_changes_libraries_deleted");
        $this->exec("DELETE FROM app_table_changes WHERE name = 'libraries'");
        self::assertNotSame($fresh, $this->objects());

        $step = new V288LibrariesCounted();
        self::assertSame(288, $step->targetVersion());
        foreach ([1, 2] as $run) {
            self::assertTrue($step->apply($this->db, new SchemaDdlOperations($this->main, $this->logger), $this->logger)->isSuccess(), 'Run ' . $run);
            self::assertSame($fresh, $this->objects(), 'Run ' . $run);
        }

        $this->exec("INSERT INTO libraries (id, name, kind) VALUES (1, 'Movies', 'library')");
        $count = $this->changes();
        $this->exec("UPDATE libraries SET name = 'Films', kind = 'library', updated_at = 'later' WHERE id = 1");
        self::assertSame($count, $this->changes(), 'A write of the same kind moves nothing.');
        $this->exec("UPDATE libraries SET kind = 'work_folder' WHERE id = 1");
        self::assertSame($count + 1, $this->changes(), 'A new kind moves the count.');
    }

    private function changes(): int
    {
        return RowCast::int($this->db->querySingle("SELECT changes FROM app_table_changes WHERE name = 'libraries'"));
    }

    /** @return list<string> */
    private function objects(): array
    {
        return array_map(
            static fn(array $row): string => RowCast::string($row['name'] ?? null) . ' ' . RowCast::string($row['sql'] ?? null),
            $this->rows("SELECT name, sql FROM sqlite_master WHERE name LIKE 'app_table_changes_libraries%' UNION ALL SELECT name, columns FROM app_table_changes WHERE name = 'libraries' ORDER BY 1"),
        );
    }
}
