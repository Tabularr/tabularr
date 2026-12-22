<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Jobs;

use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\ResultHandler;
use App\Tasks\Jobs\JobPlanEntryRepository;
use App\Tasks\Jobs\PlanEntriesInRows;
use App\Tasks\Plans\CopyPlan;
use App\Tasks\Plans\FileOpEntry;
use PHPUnit\Framework\TestCase;

/**
 * A run whose plan is read in pages looks each file's entries up in the page that starts at its path. A
 * plan can name one file twice, as a copy of one file to two folders does, and the entries of that path
 * come back whole wherever a page ends, as a plan held whole gives them.
 */
final class PlanEntriesInRowsTest extends TestCase
{
    public function testTheEntriesOfOnePathComeBackWholeWhereAPageEndsAmongThem(): void
    {
        $db = new SqliteConnection(':memory:');
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($db);
        $logger = self::createStub(LoggerInterface::class);
        self::assertTrue($db->exec("ATTACH DATABASE ':memory:' AS runtime"));
        (new CurrentSchema($main, new SchemaDdlOperations($main, $logger)))->create();
        self::assertTrue($db->exec("INSERT INTO jobs (id, task_key) VALUES (1, '24498c2a')"));
        $rows = JobPlanEntryRepository::on((new SqliteRunnerFactory())->createStatementRunner($db, $logger));
        self::assertTrue($rows->insertEntries(1, [
            ['media_file_id' => 1, 'path' => '/m/a.mkv', 'new_path' => '/n/a.mkv'],
            ['media_file_id' => 2, 'path' => '/m/b.mkv', 'new_path' => '/n/one/b.mkv'],
            ['media_file_id' => 2, 'path' => '/m/b.mkv', 'new_path' => '/n/two/b.mkv'],
            ['media_file_id' => 3, 'path' => '/m/c.mkv', 'new_path' => '/n/c.mkv'],
        ])->isSuccess());
        $index = PlanEntriesInRows::of($rows, 1, CopyPlan::class, new ResultHandler($logger), 2);

        self::assertCount(1, $index->at('/m/a.mkv'));
        $both = $index->at('/m/b.mkv');

        self::assertSame(['/n/one/b.mkv', '/n/two/b.mkv'], array_map(static fn(object $entry): ?string => $entry instanceof FileOpEntry ? $entry->newPath : null, $both), 'both entries of the file, though the first page ended between them');
        self::assertCount(1, $index->at('/m/c.mkv'));
        $db->close();
    }
}
