<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Rename;

use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\Files\MediaFileRepository;
use App\Realtime\Mercure\MercurePublisher;
use App\Tasks\Batch\Processors\StoppedMoveLibraryRows;
use App\Tasks\Batch\Progress\TaskRowMutationDispatcher;
use App\Tasks\Jobs\JobPlanEntryRepository;
use App\Tasks\Jobs\TaskJobRepository;
use App\Tasks\Plans\MovePlan;
use App\Tasks\Results\TaskResultRepository;
use App\Tasks\User\Rename\MoveBackPlan;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;

/**
 * Mirrors: src/Tasks/User/Rename/MoveBackPlan.php
 *
 * The run of the Undo of Move Files writes the entries it reads from the undone run's moves as the
 * run's rows, a page of moves at a time, so neither its plan nor the run holds every entry, and an
 * earlier start of the same run leaves no row twice.
 */
final class MoveBackPlanInPagesTest extends TestCase
{
    use AssertsResults;

    private const int RUN = 5;

    public function testTheUndoRunWritesItsEntriesAsRowsAndItsPlanHoldsNone(): void
    {
        $db = new SqliteConnection(':memory:');
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($db);
        $logger = self::createStub(LoggerInterface::class);
        self::assertTrue($db->exec("ATTACH DATABASE ':memory:' AS runtime"));
        (new CurrentSchema($main, new SchemaDdlOperations($main, $logger)))->create();
        self::assertTrue($db->exec("INSERT INTO jobs (id, task_key) VALUES (" . self::RUN . ", '61183c70')"));
        $rows = JobPlanEntryRepository::on((new SqliteRunnerFactory())->createStatementRunner($db, $logger));
        self::assertSucceeded($rows->insertEntries(self::RUN, [['media_file_id' => 9, 'path' => '/left/by/an/earlier/start.mkv']]));
        $replaced = [];
        $jobs = self::createStub(TaskJobRepository::class);
        $jobs->method('planEntries')->willReturn($rows);
        $jobs->method('replacePlan')->willReturnCallback(static function (int $jobId, array $plan) use (&$replaced): Result {
            $replaced[$jobId] = $plan;

            return Result::successWithInt(1);
        });
        $moves = [
            ['old_path' => '/tv/KIDS/Show/Season 01/E01.mkv', 'new_path' => '/tv/Adults/Show/Season 01/E01.mkv'],
            ['old_path' => '/tv/KIDS/Show/Season 02/E01.mkv', 'new_path' => '/tv/Adults/Show/Season 02/E01.mkv'],
            ['old_path' => '/tv/KIDS/Show/Season 01/E02.mkv', 'new_path' => '/tv/Adults/Show/Season 01/E02.mkv'],
        ];
        $results = self::createStub(TaskResultRepository::class);
        $results->method('findGroupValuesExceptList')->willReturn(Result::successWithArray([]));
        $results->method('groupListPageOfJob')->willReturnCallback(static fn(int $jobId, string $groupKey, string $listKey, ?int $before): Result => Result::successWithArray($before === null ? [
            ['position' => 2, 'item' => $moves[2]],
            ['position' => 1, 'item' => $moves[1]],
            ['position' => 0, 'item' => $moves[0]],
        ] : []));
        $files = self::createStub(MediaFileRepository::class);
        $files->method('findMediaFileIdentityByPath')->willReturnCallback(static fn(string $path): Result => Result::successWithArray(['id' => strlen($path), 'deleted_at' => null]));
        $moveBack = new MoveBackPlan($results, $files, self::createStub(StoppedMoveLibraryRows::class), new TaskRowMutationDispatcher(self::createStub(MercurePublisher::class), new ResultHandler($logger)), new ResultHandler($logger), $logger, $jobs);

        $plan = self::assertSucceeded($moveBack->plan(['version' => 1, 'destination_dir' => '/tv/KIDS', 'undo_of' => 9, MovePlan::READS_MOVES_AT_START => true, 'entries' => []], self::RUN));

        self::assertArrayNotHasKey('entries', $plan);
        self::assertSame(['version' => 1, 'destination_dir' => '/tv/KIDS/Show/Season 01', 'undo_of' => 9], $plan);
        self::assertSame([self::RUN => $plan], $replaced, 'The plan written down for the run holds no entry either.');
        $written = self::assertSucceeded($rows->pageByPath(self::RUN, null, 10));
        self::assertSame(
            ['/tv/Adults/Show/Season 01/E01.mkv', '/tv/Adults/Show/Season 01/E02.mkv', '/tv/Adults/Show/Season 02/E01.mkv'],
            array_column(array_column($written, 'entry'), 'path'),
        );
        self::assertSame(['/tv/KIDS/Show/Season 01/E02.mkv', '/tv/KIDS/Show/Season 02/E01.mkv', '/tv/KIDS/Show/Season 01/E01.mkv'], array_map(static fn(array $row): mixed => $row['entry']['new_path'] ?? null, self::bySeq($written)), 'The entries keep the order of the moves, newest first.');
        $db->close();
    }

    /**
     * @param list<array{seq: int, path_key: string, entry: array<string, mixed>}> $rows
     * @return list<array{seq: int, path_key: string, entry: array<string, mixed>}>
     */
    private static function bySeq(array $rows): array
    {
        usort($rows, static fn(array $a, array $b): int => $a['seq'] <=> $b['seq']);

        return $rows;
    }
}
