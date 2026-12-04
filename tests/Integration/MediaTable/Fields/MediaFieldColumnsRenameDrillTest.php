<?php

declare(strict_types=1);

namespace Tests\Integration\MediaTable\Fields;

use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use App\Core\Process\ProcessEnvironment;
use App\Core\Utils\RowCast;
use App\MediaTable\Fields\MediaFieldColumns;
use PHPUnit\Framework\TestCase;
use Tests\Support\FieldColumnDrill\FieldColumnDrill;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Renaming a physical column needs one `MediaFieldColumns` entry and nothing else from
 * the field-driven SQL.
 *
 * The test renames the columns {@see FieldColumnDrill} lists in a fresh schema, then runs
 * {@see \Tests\Support\FieldColumnDrill\FieldColumnDrillProbeTest} in a child PHPUnit process
 * whose `MediaFieldColumns` names the new columns. The probe projects every column, and
 * sorts, filters, compares, probes and suggests every drilled field. A generator that
 * spells a column from its field key instead of resolving it fails there with
 * `no such column`. See docs/DATABASE.md "Schema and migrations", session 1A.
 */
final class MediaFieldColumnsRenameDrillTest extends TestCase
{
    use CreatesTemporaryDirectories;

    public function testEveryFieldDrivenGeneratorReadsARenamedColumnThroughTheMap(): void
    {
        $path = $this->createTemporaryDirectory('field-column-drill') . '/drill.db';
        $this->buildDrilledSchema($path);

        $root = dirname(__DIR__, 4);
        $environment = ProcessEnvironment::forChild([FieldColumnDrill::DATABASE_ENV => $path]);
        self::assertTrue($environment->isSuccess(), $environment->getMessage());

        $process = proc_open(
            [
                PHP_BINARY,
                '-d', 'memory_limit=1G',
                $root . '/vendor/phpunit/phpunit/phpunit',
                '--no-configuration',
                '--bootstrap', $root . '/tests/Support/FieldColumnDrill/bootstrap.php',
                '--fail-on-empty-test-suite',
                $root . '/tests/Support/FieldColumnDrill/FieldColumnDrillProbeTest.php',
            ],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $root,
            $environment->getValue(),
        );
        self::assertIsResource($process, 'Could not spawn the drill probe.');
        $output = (string) stream_get_contents($pipes[1]) . (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exitCode = proc_close($process);

        self::assertSame(0, $exitCode, "The drill probe failed:\n" . $output);
        self::assertMatchesRegularExpression('/OK \(\d+ tests?, \d+ assertions?\)/', $output, $output);
    }

    public function testEveryDrilledColumnExistsInTheCurrentSchema(): void
    {
        $db = $this->freshSchema($this->createTemporaryDirectory('field-column-drill') . '/fresh.db');
        foreach (FieldColumnDrill::COLUMNS as $table => $columns) {
            $present = $this->columnsOf($db, $table);
            foreach (array_keys($columns) as $field) {
                $column = MediaFieldColumns::column($table, $field);
                self::assertContains($column, $present, "The drill renames {$table}.{$column}, which the schema no longer has.");
            }
        }
        $db->close();
    }

    private function buildDrilledSchema(string $path): void
    {
        $db = $this->freshSchema($path);
        foreach (FieldColumnDrill::COLUMNS as $table => $columns) {
            foreach ($columns as $field => $renamed) {
                $column = MediaFieldColumns::column($table, $field);
                self::assertTrue(
                    $db->exec('ALTER TABLE "' . $table . '" RENAME COLUMN "' . $column . '" TO "' . $renamed . '"'),
                    "Renaming {$table}.{$column}: " . $db->lastErrorMsg(),
                );
            }
        }
        $db->close();
    }

    private function freshSchema(string $path): SqliteConnection
    {
        $db = new SqliteConnection($path);
        $mainDatabase = self::createStub(MainDatabase::class);
        $mainDatabase->method('getDb')->willReturn($db);
        $logger = self::createStub(LoggerInterface::class);
        (new CurrentSchema($mainDatabase, new SchemaDdlOperations($mainDatabase, $logger)))->create();

        return $db;
    }

    /** @return list<string> */
    private function columnsOf(SqliteConnection $db, string $table): array
    {
        $columns = [];
        $result = $db->query('PRAGMA table_info("' . $table . '")');
        self::assertNotFalse($result);
        while (($row = $result->fetchArray(SQLITE3_ASSOC)) !== false) {
            $columns[] = RowCast::string($row['name'] ?? '');
        }
        $result->finalize();

        return $columns;
    }
}
