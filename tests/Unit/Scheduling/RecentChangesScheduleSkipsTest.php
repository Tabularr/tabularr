<?php

declare(strict_types=1);

namespace Tests\Unit\Scheduling;

use App\Config\Model\Library;
use App\Config\Model\LibraryPath;
use App\Config\Registry\LibraryRegistry;
use App\Connections\Registry\Connection;
use App\Core\Models\Result;
use App\Core\Utils\DbClock;
use App\Library\RecentChanges\RecentChangesSync;
use App\Scheduling\Models\Schedule;
use App\Scheduling\RecentChangesScheduleSkips;
use App\Scheduling\ScheduleSeeder;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\TaskJob;
use App\Tasks\Jobs\TaskJobRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Tasks\TaskKeys;

/**
 * Get Recent Changes from Managers and Servers waits while a scan covers a whole library or no connection has a feed,
 * and runs beside a scan of a few folders.
 */
final class RecentChangesScheduleSkipsTest extends TestCase
{
    /** @return iterable<string, array{0: string, 1: list<string>, 2: string}> */
    public static function activeJobs(): iterable
    {
        yield 'a scan of every library' => [TaskKeys::scan('scan'), [], 'Skipped while a library scan is active.'];
        yield 'a scan of one library' => [TaskKeys::scan('scan-and-update'), ['/media/Series'], 'Skipped while a library scan is active.'];
        yield 'a watch scan of one folder' => [TaskKeys::scan('scan'), ['/media/Series/Show'], ''];
        yield 'a scan of another kind' => [TaskKeys::scan('force-populate-servarr'), [], ''];
    }

    /** @param list<string> $targets */
    #[DataProvider('activeJobs')]
    public function testAScanOfAWholeLibrarySkipsTheRun(string $taskKey, array $targets, string $sentence): void
    {
        $reason = $this->skips([$this->job($taskKey, $targets)], [self::connection()])->reasonFor($this->schedule(ScheduleSeeder::RECENT_CHANGES));

        self::assertTrue($reason->isSuccess(), $reason->getMessage());
        self::assertSame($sentence, $reason->getValue());
    }

    /**
     * A library scan that waits for its start time has no card anywhere, but it still runs, so
     * the run it would join is skipped as it always was: what this reads is unchanged.
     */
    public function testAScanThatWaitsForItsStartTimeStillSkipsTheRun(): void
    {
        $waiting = TaskJob::fromRow([
            'id' => 7, 'task_key' => TaskKeys::scan('scan'), 'status' => 'queued', 'target_paths_json' => '[]',
            'not_before' => DbClock::fromTimestamp(time() + 3600), 'trigger_source' => 'schedule',
            'queued_at' => '2026-11-21 00:00:00', 'created_at' => '2026-11-21 00:00:00', 'updated_at' => '2026-11-21 00:00:00',
        ]);
        self::assertTrue($waiting->isSuccess(), $waiting->getMessage());

        $reason = $this->skips([$waiting->getValue()], [self::connection()])->reasonFor($this->schedule(ScheduleSeeder::RECENT_CHANGES));

        self::assertTrue($reason->isSuccess(), $reason->getMessage());
        self::assertSame('Skipped while a library scan is active.', $reason->getValue());
    }

    public function testNoConnectionWithAFeedSkipsTheRun(): void
    {
        $reason = $this->skips([], [])->reasonFor($this->schedule(ScheduleSeeder::RECENT_CHANGES));

        self::assertTrue($reason->isSuccess(), $reason->getMessage());
        self::assertSame('Skipped because no media manager or media server connection is enabled.', $reason->getValue());
    }

    public function testAnEnabledConnectionWithNoApiKeyIsNamed(): void
    {
        $keyless = new Connection('sonarr_main', 'Sonarr Main', 'sonarr', true, '127.0.0.1', 8989, false, '', '', '');
        $reason = $this->skips([], [], [$keyless])->reasonFor($this->schedule(ScheduleSeeder::RECENT_CHANGES));

        self::assertTrue($reason->isSuccess(), $reason->getMessage());
        self::assertSame('Skipped because the connection "Sonarr Main" has no API key.', $reason->getValue());
    }

    public function testAnotherScheduleIsNeverSkippedHere(): void
    {
        self::assertSame('', $this->skips([$this->job(TaskKeys::scan('scan'), [])], [])->reasonFor($this->schedule('library-scan'))->getValue());
    }

    /**
     * @param list<TaskJob> $jobs
     * @param list<Connection> $connections
     * @param list<Connection> $keyless
     */
    private function skips(array $jobs, array $connections, array $keyless = []): RecentChangesScheduleSkips
    {
        $repository = self::createStub(TaskJobRepository::class);
        $repository->method('listActiveJobs')->willReturn(Result::successWithArray($jobs));
        $libraries = self::createStub(LibraryRegistry::class);
        $libraries->method('getLibraries')->willReturn([new Library('1', 'Series', '', [new LibraryPath('/media/Series', 'tv', 1, null, false)])]);
        $sync = self::createStub(RecentChangesSync::class);
        $sync->method('feedConnections')->willReturn($connections);
        $sync->method('keylessFeedConnections')->willReturn($keyless);

        return new RecentChangesScheduleSkips($repository, new TaskRegistry(), $libraries, $sync);
    }

    /** @param list<string> $targets */
    private function job(string $taskKey, array $targets): TaskJob
    {
        $job = TaskJob::fromRow([
            'id' => 7, 'task_key' => $taskKey, 'status' => 'running', 'target_paths_json' => json_encode($targets),
            'trigger_source' => 'schedule', 'queued_at' => '2026-11-21 00:00:00', 'created_at' => '2026-11-21 00:00:00', 'updated_at' => '2026-11-21 00:00:00',
        ]);
        self::assertTrue($job->isSuccess(), $job->getMessage());

        return $job->getValue();
    }

    private function schedule(string $systemKey): Schedule
    {
        $schedule = Schedule::fromRow(['id' => 1, 'kind' => 'system', 'system_key' => $systemKey, 'task_key' => 'a1b2c3d4']);
        self::assertTrue($schedule->isSuccess(), $schedule->getMessage());

        return $schedule->getValue();
    }

    private static function connection(): Connection
    {
        return new Connection('sonarr_main', 'Sonarr', 'sonarr', true, '127.0.0.1', 8989, false, '', 'key-for-a-test', '');
    }
}
