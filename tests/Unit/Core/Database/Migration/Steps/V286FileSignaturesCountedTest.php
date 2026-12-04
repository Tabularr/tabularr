<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V286FileSignaturesCounted;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\Schema\TableChangeCounts;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\RowCast;
use App\Core\Utils\SystemMonotonicClock;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Mirrors: src/Core/Database/Migration/Steps/V286FileSignaturesCounted.php
 *
 * V286 gives a database of V285, whose `media_files` count leaves out a file's size and time, the
 * counted columns and the update trigger a fresh database has. It moves the count of `media_files`
 * once, so no worker keeps a value read under the old columns, and a second run changes nothing.
 */
final class V286FileSignaturesCountedTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /** The counted columns of `media_files` before this step. */
    private const array V285_COLUMNS = ['id', 'media_item_id', 'library_id', 'file_path', 'filename', 'file_extension', 'deleted_at', 'deleted_reason', 'created_at'];

    private MainDatabase $main;

    private SqliteConnection $db;

    protected function setUp(): void
    {
        $dir = $this->createTemporaryDirectory('file-sizes-counted');
        $config = self::createStub(Config::class);
        $config->method('getDbDir')->willReturn($dir);
        $logger = self::createStub(LoggerInterface::class);
        $this->main = new MainDatabase(new SystemMonotonicClock(), $config, $logger);
        $this->db = $this->main->getDb();
        (new CurrentSchema($this->main, new SchemaDdlOperations($this->main, $logger)))->create();
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testTheStepNamesItsOwnTableAndColumns(): void
    {
        $file = (new \ReflectionClass(V286FileSignaturesCounted::class))->getFileName();
        self::assertIsString($file);
        $source = (string) file_get_contents($file);

        self::assertStringNotContainsString('TableChangeCounts::MAIN', $source, 'The step reads the live list of watched tables.');
        self::assertStringContainsString('private const array TABLES', $source);
    }

    public function testTheStepGivesADatabaseOfV285WhatAFreshOneHas(): void
    {
        $fresh = $this->countObjects();
        $this->becomeV285();
        self::assertNotSame($fresh, $this->countObjects());
        $before = $this->counts();
        $logger = self::createStub(LoggerInterface::class);
        $step = new V286FileSignaturesCounted();
        self::assertSame(286, $step->targetVersion());

        self::assertTrue($step->apply($this->db, new SchemaDdlOperations($this->main, $logger), $logger)->isSuccess());
        $after = $this->counts();
        self::assertSame($fresh, $this->countObjects());
        self::assertSame($before['media_files']['changes'] + 1, $after['media_files']['changes'], 'media_files moved once.');
        self::assertSame(implode(',', TableChangeCounts::MAIN['media_files']['columns']), $after['media_files']['columns']);
        unset($before['media_files'], $after['media_files']);
        self::assertSame($before, $after, 'No other table moved.');

        $counts = $this->counts();
        self::assertTrue($step->apply($this->db, new SchemaDdlOperations($this->main, $logger), $logger)->isSuccess());
        self::assertSame($counts, $this->counts(), 'A second run moves nothing.');
        self::assertSame($fresh, $this->countObjects());
    }

    public function testAFileSizeWrittenAfterTheStepMovesTheCount(): void
    {
        $this->becomeV285();
        self::assertTrue($this->db->exec("INSERT INTO media_files (file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES ('/m/a.mkv', 'a.mkv', 'mkv', 1, 1, 'now')"));
        self::assertTrue($this->db->exec('UPDATE media_files SET file_size = 2'));
        $before = $this->counts()['media_files']['changes'];
        self::assertTrue($this->db->exec('UPDATE media_files SET file_size = 3'));
        self::assertSame($before, $this->counts()['media_files']['changes'], 'Before the step a size moves nothing.');

        $logger = self::createStub(LoggerInterface::class);
        self::assertTrue((new V286FileSignaturesCounted())->apply($this->db, new SchemaDdlOperations($this->main, $logger), $logger)->isSuccess());
        $moved = $this->counts()['media_files']['changes'];
        self::assertTrue($this->db->exec('UPDATE media_files SET file_size = 4'));
        self::assertSame($moved + 1, $this->counts()['media_files']['changes']);
    }

    /**
     * A step that stops at any of its statements, because SQLite refused it or because the
     * process ended there, leaves the database as V285 had it, so the next start runs the step
     * again, and that run gives what a fresh database has.
     */
    public function testAStepThatStopsAtAnyStatementLeavesV285AndTheNextRunFinishesIt(): void
    {
        $fresh = $this->countObjects();
        $this->becomeV285();
        $v285 = $this->countObjects();
        $counts = $this->counts();
        $path = RowCast::string($this->db->querySingle("SELECT file FROM pragma_database_list WHERE name = 'main'"));
        $logger = self::createStub(LoggerInterface::class);
        $ddl = new SchemaDdlOperations($this->main, $logger);

        $statements = 0;
        foreach (['refused', 'ended'] as $how) {
            for ($stop = 1; ; $stop++) {
                $connection = self::stoppingAt($path, $stop, $how);
                $result = (new V286FileSignaturesCounted())->apply($connection, $ddl, $logger);
                // A connection closed inside its transaction rolls it back, as a process that ends does.
                $connection->close();
                if ($result->isSuccess()) {
                    $statements = $stop - 1;
                    // The step ran to its end, so put V285 back for the other way of stopping.
                    $this->becomeV285();
                    $counts = $this->counts();
                    break;
                }
                self::assertTrue($result->isFailure(), "The step went on after its statement {$stop} was {$how}.");
                self::assertSame($v285, $this->countObjects(), "A step {$how} at its statement {$stop} changed the triggers.");
                self::assertSame($counts, $this->counts(), "A step {$how} at its statement {$stop} moved a count.");
            }
        }
        self::assertGreaterThan(3, $statements, 'The step was stopped at each of its statements.');

        self::assertTrue((new V286FileSignaturesCounted())->apply($this->db, $ddl, $logger)->isSuccess());
        self::assertSame($fresh, $this->countObjects());
    }

    /**
     * A connection to `$path` whose statement number `$stop`, counted from the first `exec()` or
     * `prepare()`, is refused as SQLite refuses one, after which a ROLLBACK still runs, or which
     * ends the process there, so that statement and every one after it, the ROLLBACK as well, never
     * runs, and the close of the connection stands for the end of the process.
     */
    private static function stoppingAt(string $path, int $stop, string $how): SqliteConnection
    {
        return new class ($path, $stop, $how) extends SqliteConnection {
            private int $seen = 0;

            public function __construct(string $path, private readonly int $stop, private readonly string $how)
            {
                parent::__construct($path);
            }

            public function exec(string $query): bool
            {
                return ($query !== 'ROLLBACK' || $this->how === 'ended') && $this->stops() ? false : parent::exec($query);
            }

            public function prepare(string $query): \App\Core\Database\SqliteStatement|false
            {
                return $this->stops() ? false : parent::prepare($query);
            }

            private function stops(): bool
            {
                ++$this->seen;

                return $this->how === 'ended' ? $this->seen >= $this->stop : $this->seen === $this->stop;
            }
        };
    }

    /** Gives the fresh database the shape V280 left: the counted columns of `media_files` without its size and time. */
    private function becomeV285(): void
    {
        self::assertTrue($this->db->exec('DROP TRIGGER app_table_changes_media_files_updated'));
        self::assertTrue($this->db->exec("UPDATE app_table_changes SET columns = '" . implode(',', self::V285_COLUMNS) . "' WHERE name = 'media_files'"));
        foreach (TableChangeCounts::statements(['media_files' => ['columns' => self::V285_COLUMNS, 'inserts' => false]]) as $sql) {
            self::assertTrue($this->db->exec($sql), $sql);
        }
    }

    /** @return array<string, array{changes: int, columns: ?string}> Each watched table's count and counted columns. */
    private function counts(): array
    {
        $rows = $this->db->query('SELECT name, changes, columns FROM app_table_changes ORDER BY name');
        self::assertNotFalse($rows);
        $counts = [];
        while ($row = $rows->fetchArray(SQLITE3_ASSOC)) {
            $counts[RowCast::string($row['name'])] = ['changes' => RowCast::int($row['changes']), 'columns' => RowCast::nullableString($row['columns'])];
        }
        $rows->finalize();

        return $counts;
    }

    /** @return array<string, string> The SQL of the counting table and its triggers, by name, with the counted columns of `media_files`. */
    private function countObjects(): array
    {
        $rows = $this->db->query("SELECT name, sql FROM sqlite_master WHERE name = 'app_table_changes' OR name GLOB 'app_table_changes_*' ORDER BY name");
        self::assertNotFalse($rows);
        $objects = [];
        while ($row = $rows->fetchArray(SQLITE3_ASSOC)) {
            $objects[RowCast::string($row['name'])] = RowCast::string($row['sql']);
        }
        $rows->finalize();
        $objects['columns of media_files'] = RowCast::string($this->db->querySingle("SELECT columns FROM app_table_changes WHERE name = 'media_files'"));

        return $objects;
    }
}
