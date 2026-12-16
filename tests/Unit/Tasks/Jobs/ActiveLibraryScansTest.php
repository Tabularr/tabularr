<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Jobs;

use App\Core\Models\Result;
use App\Core\Utils\DbClock;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\ActiveLibraryScans;
use App\Tasks\Jobs\TaskJob;
use App\Tasks\Jobs\TaskJobRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Tasks\TaskKeys;

/**
 * A library scan that runs or waits is active, whichever of the three scans it is and whatever
 * it covers, and any other task is not.
 */
final class ActiveLibraryScansTest extends TestCase
{
    /** @return iterable<string, array{list<array{string, string}>, bool}> */
    public static function activeJobs(): iterable
    {
        yield 'nothing' => [[], false];
        yield 'a running scan' => [[[TaskKeys::scan('scan'), 'running']], true];
        yield 'a waiting Scan & Update' => [[[TaskKeys::scan('scan-and-update'), 'queued']], true];
        yield 'another task' => [[['edf12298', 'running']], false];
        yield 'another task and a scan' => [[['edf12298', 'running'], [TaskKeys::scan('scan'), 'queued']], true];
    }

    /** @param list<array{string, string}> $jobs */
    #[DataProvider('activeJobs')]
    public function testOnlyALibraryScanCounts(array $jobs, bool $active): void
    {
        $repository = self::createStub(TaskJobRepository::class);
        $repository->method('listActiveJobs')->willReturn(Result::successWithArray(array_map($this->job(...), $jobs)));

        $any = (new ActiveLibraryScans($repository, new TaskRegistry()))->any();

        self::assertTrue($any->isSuccess(), $any->getMessage());
        self::assertSame($active, $any->getValue());
    }

    /**
     * A scan that waits for its start time has no card anywhere, but it still runs, so it still
     * counts here and nothing queues a second one: what this reads is unchanged.
     */
    public function testAScanThatWaitsForItsStartTimeStillCounts(): void
    {
        $waiting = TaskJob::fromRow([
            'id' => 7, 'task_key' => TaskKeys::scan('scan'), 'status' => 'queued', 'target_paths_json' => '[]',
            'not_before' => DbClock::fromTimestamp(time() + 3600), 'trigger_source' => 'schedule',
            'queued_at' => '2026-12-01 00:00:00', 'created_at' => '2026-12-01 00:00:00', 'updated_at' => '2026-12-01 00:00:00',
        ]);
        self::assertTrue($waiting->isSuccess(), $waiting->getMessage());
        $repository = self::createStub(TaskJobRepository::class);
        $repository->method('listActiveJobs')->willReturn(Result::successWithArray([$waiting->getValue()]));

        self::assertTrue((new ActiveLibraryScans($repository, new TaskRegistry()))->any()->getValue());
    }

    public function testAListThatCannotBeReadIsAFailure(): void
    {
        $repository = self::createStub(TaskJobRepository::class);
        $repository->method('listActiveJobs')->willReturn(Result::databaseFailure('database is locked'));

        self::assertTrue((new ActiveLibraryScans($repository, new TaskRegistry()))->any()->isFailure());
    }

    /** @param array{string, string} $job */
    private function job(array $job): TaskJob
    {
        $built = TaskJob::fromRow([
            'id' => 7, 'task_key' => $job[0], 'status' => $job[1], 'target_paths_json' => '[]',
            'trigger_source' => 'schedule', 'queued_at' => '2026-12-01 00:00:00', 'created_at' => '2026-12-01 00:00:00', 'updated_at' => '2026-12-01 00:00:00',
        ]);
        self::assertTrue($built->isSuccess(), $built->getMessage());

        return $built->getValue();
    }
}
