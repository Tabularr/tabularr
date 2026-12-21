<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Execution;

use App\Config\Automatic\AutomaticSettings;
use App\Config\SettingsRegistry;
use App\Core\Diagnostics\HostResources;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Platform\HostPlatform;
use App\Core\Utils\ResultHandler;
use App\Scheduling\ScheduledTaskLauncher;
use App\Tasks\Execution\BackgroundTaskRoom;
use App\Tasks\Execution\BackgroundTaskTurns;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\TaskQueueRepository;
use App\Tasks\System\ReadDetailedMediaInfoSystemTask;
use App\Tasks\System\ReadNewSubtitlesSystemTask;
use App\Tasks\System\ReadSpeechProfilesSystemTask;
use App\Tasks\System\RebuildEpisodeMatchesSystemTask;
use App\Tasks\System\SavePostersSystemTask;
use App\Tasks\User\Convert\ConvertToMkv;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The one answer to whether a server's memory has room for a task that runs beside every other
 * one, on servers of several sizes, with the runs at work that a test names.
 */
final class BackgroundTaskRoomTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $machine;
    private int $now = 1_800_000_000;
    private SettableMonotonicClock $clock;

    /** @var array<string, array{running: int, queued: int}> The runs at work and waiting, by task key. */
    private array $runs = [];

    /** How many runs a person started of the tasks that run beside every other one are at work. */
    private int $ofAPerson = 0;

    protected function setUp(): void
    {
        $this->machine = $this->createTemporaryDirectory('background-task-room');
        $this->clock = new SettableMonotonicClock();
    }

    /** @return array<string, array{class-string}> */
    public static function theFive(): array
    {
        return [
            'Read Detailed MediaInfo' => [ReadDetailedMediaInfoSystemTask::class],
            'Read New Subtitles' => [ReadNewSubtitlesSystemTask::class],
            'Read Audio for Subtitle Checks' => [ReadSpeechProfilesSystemTask::class],
            'Rebuild Episode Matches' => [RebuildEpisodeMatchesSystemTask::class],
            'Save Posters' => [SavePostersSystemTask::class],
        ];
    }

    /** @param class-string $task */
    #[DataProvider('theFive')]
    public function testAServerThatHoldsOneTaskLeavesItToTheRunAtWork(string $task): void
    {
        $this->memory(1024, 500);
        $room = $this->room();
        $this->runs = [$this->another() => ['running' => 1, 'queued' => 0]];

        self::assertFalse($room->mayStart(TaskKeys::of($task)));
        self::assertTrue($room->isWaiting(TaskKeys::of($task)));

        $this->runs = [];
        self::assertTrue($room->mayStart(TaskKeys::of($task)), 'Nothing else is at work any more.');
        self::assertFalse($room->isWaiting(TaskKeys::of($task)));
    }

    /** @param class-string $task */
    #[DataProvider('theFive')]
    public function testARunAtWorkEndsWhenAnotherTaskStarts(string $task): void
    {
        $this->memory(1024, 500);
        $room = $this->room();
        $key = TaskKeys::of($task);
        $this->runs = [];

        self::assertFalse($room->mustEnd($key, 7, 'auto'));
        $this->clock->advance(2);
        $this->runs = [$this->another() => ['running' => 1, 'queued' => 0]];
        self::assertTrue($room->mustEnd($key, 7, 'auto'));
        self::assertTrue($room->isWaiting($key), 'Its duty starts the next run once there is room.');
    }

    /** @param class-string $task */
    #[DataProvider('theFive')]
    public function testAServerWithRoomStartsThemBesideTheRunsAtWork(string $task): void
    {
        $this->memory(4096, 2800);
        $room = $this->room();
        $this->runs = [$this->another() => ['running' => 4, 'queued' => 3]];

        self::assertTrue($room->mayStart(TaskKeys::of($task)));
        self::assertFalse($room->mustEnd(TaskKeys::of($task), 7, 'auto'));
        self::assertFileDoesNotExist($this->machine . '/' . BackgroundTaskTurns::FILE_NAME, 'A server with room keeps no record.');
    }

    public function testTheLimitOfAContainerCounts(): void
    {
        $this->memory(16_000, 12_000);
        file_put_contents($this->machine . '/memory.max', (string) (1024 * 1048576));
        file_put_contents($this->machine . '/memory.current', (string) (500 * 1048576));
        $this->runs = [$this->another() => ['running' => 1, 'queued' => 0]];

        self::assertFalse($this->room()->mayStart($this->posters()));
    }

    public function testAMachineWhoseMemoryIsUnknownStartsThemAsWithRoom(): void
    {
        $room = $this->room($this->machine . '/absent');
        $this->runs = [$this->another() => ['running' => 3, 'queued' => 3]];

        self::assertTrue($room->mayStart($this->posters()));
        self::assertFalse($room->mustEnd($this->posters(), 7, 'auto'));
        self::assertFalse($room->keepsWaiting($this->another(), 'auto'));
        self::assertTrue($room->hasPlace(3, 4));
    }

    /** A run can hold more than its planned share, so the memory that is free now counts too. */
    public function testALargeRunAtWorkLeavesNoRoomOnAServerThatHoldsMore(): void
    {
        $this->memory(2048, 300);
        $this->runs = [$this->another() => ['running' => 1, 'queued' => 0]];
        self::assertFalse($this->room()->mayStart($this->posters()));

        $this->memory(2048, 900);
        self::assertTrue($this->room()->mayStart($this->posters()));
    }

    public function testARunEndsWhenTheMemoryIsNearlyGoneAlthoughThePlanHoldsBoth(): void
    {
        $this->memory(2048, SettingsRegistry::TASK_WORKER_BARE_MB - 1);
        $this->runs = [$this->another() => ['running' => 1, 'queued' => 0]];

        self::assertTrue($this->room()->mustEnd($this->posters(), 7, 'auto'));
    }

    /** A read of a film's audio that takes minutes goes on to its end unless the memory is nearly gone. */
    public function testARunEndsInTheMiddleOfAFileOnlyWhenTheMemoryIsNearlyGone(): void
    {
        $this->memory(1024, SettingsRegistry::TASK_WORKER_BARE_MB);
        $this->runs = [$this->another() => ['running' => 1, 'queued' => 0]];
        self::assertTrue($this->room()->mustEnd($this->posters(), 7, 'auto'));
        self::assertFalse($this->room()->mustEndMidFile($this->posters(), 7, 'auto'));

        $this->memory(1024, SettingsRegistry::TASK_WORKER_BARE_MB - 1);
        self::assertTrue($this->room()->mustEndMidFile($this->posters(), 7, 'auto'));
    }

    public function testTwoOfThemNeverRunTogetherWithoutRoomForTwo(): void
    {
        $this->memory(1024, 600);
        $this->runs = [$this->posters() => ['running' => 1, 'queued' => 0]];

        self::assertFalse($this->room()->mayStart($this->detailed()));
    }

    public function testARunThatHoldsTheOnlyPlaceGivesItToAnotherAfterItsTurn(): void
    {
        $this->memory(1024, 600);
        $room = $this->room();
        $this->runs = [$this->detailed() => ['running' => 1, 'queued' => 0]];
        self::assertFalse($room->mayStart($this->posters()));

        $worker = $this->room();
        $this->runs = [];
        for ($second = 0; $second < SettingsRegistry::BACKGROUND_TASK_TURN_SECONDS; $second += 30) {
            self::assertFalse($worker->mustEnd($this->detailed(), 7, ScheduledTaskLauncher::TRIGGER_SCHEDULE), 'after ' . $second . ' seconds');
            $this->runs = [$this->detailed() => ['running' => 1, 'queued' => 0]];
            $room->mayStart($this->posters());
            $this->runs = [];
            $this->pass(30);
        }
        self::assertTrue($worker->mustEnd($this->detailed(), 7, ScheduledTaskLauncher::TRIGGER_SCHEDULE));

        self::assertFalse($room->mayStart($this->detailed()), 'The task that waited longer goes first.');
        self::assertTrue($room->mayStart($this->posters()));
    }

    public function testAQueuedRunOfAnotherTaskGoesBeforeThem(): void
    {
        $this->memory(1024, 600);
        $room = $this->room();
        $this->runs = [$this->another() => ['running' => 0, 'queued' => 1]];

        self::assertFalse($room->mayStart($this->posters()));
        self::assertTrue($room->mustEnd($this->posters(), 7, 'auto'));
    }

    /** A queued run of a script that is gone never starts, so nothing waits for it. */
    public function testAQueuedRunOfATaskThatIsGoneHoldsNothing(): void
    {
        $this->memory(1024, 600);
        $this->runs = ['a-removed-script' => ['running' => 0, 'queued' => 1]];

        self::assertTrue($this->room()->mayStart($this->posters()));
        self::assertFalse($this->room()->mustEnd($this->posters(), 7, 'auto'));
    }

    public function testATaskThatWaitedAnHourStartsBesideTheRunAtWorkWhileMemoryIsFree(): void
    {
        $this->memory(1024, SettingsRegistry::BACKGROUND_TASK_TURN_FREE_MB);
        $room = $this->room();
        $this->runs = [$this->another() => ['running' => 1, 'queued' => 0]];
        $this->waitFor($room, $this->posters(), SettingsRegistry::BACKGROUND_TASK_LONGEST_WAIT_SECONDS - 60);
        self::assertFalse($room->mayStart($this->posters()));
        $this->pass(60);
        self::assertTrue($room->mayStart($this->posters()));

        $this->runs = [$this->another() => ['running' => 1, 'queued' => 0]];
        $worker = $this->room();
        self::assertFalse($worker->mustEnd($this->posters(), 7, 'auto'), 'It has its turn beside the run.');
        $this->pass(SettingsRegistry::BACKGROUND_TASK_TURN_SECONDS + 1);
        self::assertTrue($worker->mustEnd($this->posters(), 7, 'auto'), 'Its turn is over.');
    }

    public function testATaskThatWaitedAnHourWithoutFreeMemoryHoldsBackTheNextRunTabularrStarts(): void
    {
        $this->memory(1024, 60);
        $room = $this->room();
        $this->runs = [$this->another() => ['running' => 1, 'queued' => 1]];
        $this->waitFor($room, $this->posters(), SettingsRegistry::BACKGROUND_TASK_LONGEST_WAIT_SECONDS);

        self::assertFalse($room->mayStart($this->posters()), 'The memory is gone, so it waits for the run at work.');
        self::assertTrue($room->keepsWaiting($this->another(), ScheduledTaskLauncher::TRIGGER_SCHEDULE));
        self::assertFalse($room->keepsWaiting($this->another(), 'manual'), 'A run a person started always begins.');

        $this->runs = [$this->another() => ['running' => 0, 'queued' => 1]];
        self::assertTrue($room->mayStart($this->posters()), 'The run at work ended, so its turn comes before the queued one.');
    }

    /** Sync to Audio waits for Read Audio for Subtitle Checks, so that run goes before every other. */
    public function testARunAPersonWaitsForGoesFirstAndStartsBesideTheRunAtWork(): void
    {
        $this->memory(1024, 300);
        $room = $this->room();
        $speech = TaskKeys::of(ReadSpeechProfilesSystemTask::class);
        $this->runs = [$this->another() => ['running' => 1, 'queued' => 0]];
        $room->mayStart($this->posters());

        self::assertTrue($room->mayStart($speech, true));
        self::assertTrue($room->mayStart($speech), 'The queue asks again for the run the duty launched.');
        self::assertFalse($this->room()->mustEnd($speech, 9, 'auto'));
    }

    public function testARunAtWorkGivesItsPlaceAtOnceToOneAPersonWaitsFor(): void
    {
        $this->memory(1024, 600);
        $speech = TaskKeys::of(ReadSpeechProfilesSystemTask::class);
        $this->runs = [$this->posters() => ['running' => 1, 'queued' => 0]];
        self::assertFalse($this->room()->mayStart($speech, true), 'No two of them run together.');

        $this->runs = [];
        self::assertTrue($this->room()->mustEnd($this->posters(), 7, 'auto'));
        self::assertTrue($this->room()->mayStart($speech, true));
    }

    public function testARunAPersonStartedEndsForNoOther(): void
    {
        $this->memory(1024, 60);
        $this->runs = [$this->another() => ['running' => 1, 'queued' => 2]];

        self::assertFalse($this->room()->mustEnd($this->detailed(), 7, 'manual'));
    }

    public function testARunAPersonStartedOfOneOfThemHoldsAPlace(): void
    {
        $this->memory(1024, 600);
        self::assertTrue($this->room()->hasPlace(0, 1));
        self::assertFalse($this->room()->hasPlace(1, 1));
        $this->ofAPerson = 1;
        self::assertFalse($this->room()->hasPlace(0, 1));

        $this->memory(8192, 6000);
        self::assertTrue($this->room()->hasPlace(1, 2), 'A server whose memory holds more leaves it out of Max Parallel Workers.');
    }

    /** A number set by hand covers the other tasks, and the memory goes on deciding these. */
    public function testANumberSetByHandDoesNotLetThemRunBesideATaskOnASmallServer(): void
    {
        $this->memory(1024, 600);
        $room = $this->room();
        self::assertTrue($room->hasPlace(3, 4), 'Four tasks run at once, as the number says.');
        $this->runs = [$this->another() => ['running' => 1, 'queued' => 0]];

        self::assertFalse($room->mayStart($this->posters()));
    }

    /** A server whose memory holds two tasks starts one of them beside a run that is about to start, and the run goes on. */
    public function testAServerThatHoldsTwoStartsOneBesideAQueuedRun(): void
    {
        $this->memory(1280, 900);
        $this->runs = [$this->another() => ['running' => 0, 'queued' => 1]];

        self::assertTrue($this->room()->mayStart($this->posters()));
        self::assertFalse($this->room()->mustEnd($this->posters(), 7, 'auto'));
    }

    /** With no other run at work, a task starts and goes on however little memory is free. */
    public function testWithNoOtherRunAtWorkATaskStartsAndGoesOn(): void
    {
        $this->memory(1024, SettingsRegistry::TASK_WORKER_BARE_MB - 28);
        $this->runs = [];

        self::assertTrue($this->room()->mayStart($this->posters()));
        self::assertFalse($this->room()->mustEnd($this->posters(), 7, 'auto'));
    }

    /** Where the memory cannot be read, nothing waits for a task that waited an hour, as nothing waits for memory there. */
    public function testWhereTheMemoryCannotBeReadNoRunWaitsForATaskThatWaitedAnHour(): void
    {
        $this->memory(1024, 60);
        $room = $this->room();
        $this->runs = [$this->another() => ['running' => 1, 'queued' => 1]];
        $this->waitFor($room, $this->posters(), SettingsRegistry::BACKGROUND_TASK_LONGEST_WAIT_SECONDS);
        self::assertTrue($room->keepsWaiting($this->another(), ScheduledTaskLauncher::TRIGGER_SCHEDULE));

        self::assertFalse($this->room($this->machine . '/absent')->keepsWaiting($this->another(), ScheduledTaskLauncher::TRIGGER_SCHEDULE));
    }

    /** A turn beside the run at work is for one of them alone, so a turn ends when another of them runs beside it too. */
    public function testATurnEndsWhenAnotherOfThemRunsBesideIt(): void
    {
        $this->memory(1024, 600);
        $room = $this->room();
        $this->runs = [$this->another() => ['running' => 1, 'queued' => 0]];
        $this->waitFor($room, $this->posters(), SettingsRegistry::BACKGROUND_TASK_LONGEST_WAIT_SECONDS);
        self::assertTrue($room->mayStart($this->posters()), 'It waited an hour, so it has its turn.');

        $this->runs = [$this->another() => ['running' => 1, 'queued' => 0], $this->detailed() => ['running' => 1, 'queued' => 0]];
        self::assertTrue($this->room()->mustEnd($this->posters(), 7, 'auto'));
    }

    /** @return array<string, array{int, bool}> */
    public static function serversThatHoldTwoAndThree(): array
    {
        return ['holds two' => [1280, true], 'holds three' => [1664, false]];
    }

    /**
     * On a server whose memory holds two tasks, a run that holds the last place gives it to a run a person
     * waits for. On one that holds three, the place it holds is not the last, so it goes on.
     */
    #[DataProvider('serversThatHoldTwoAndThree')]
    public function testARunGivesOnlyTheLastPlaceToARunAPersonWaitsFor(int $megabytes, bool $ends): void
    {
        $speech = TaskKeys::of(ReadSpeechProfilesSystemTask::class);
        $this->memory($megabytes, 300);
        $this->runs = [$this->another() => ['running' => 1, 'queued' => 0], $this->posters() => ['running' => 1, 'queued' => 0]];
        self::assertFalse($this->room()->mayStart($speech, true), 'A person waits for it.');

        $this->runs = [$this->another() => ['running' => 1, 'queued' => 0]];
        self::assertSame($ends, $this->room()->mustEnd($this->posters(), 7, 'auto'));
    }

    private function waitFor(BackgroundTaskRoom $room, string $taskKey, int $seconds): void
    {
        $room->mayStart($taskKey);
        for ($waited = 0; $waited < $seconds; $waited += 60) {
            $this->pass(60);
            if ($waited + 60 < $seconds) {
                self::assertFalse($room->mayStart($taskKey), 'after ' . $waited . ' seconds');
            }
        }
    }

    private function pass(int $seconds): void
    {
        $this->now += $seconds;
        $this->clock->advance($seconds);
    }

    private function another(): string
    {
        return TaskKeys::of(ConvertToMkv::class);
    }

    private function posters(): string
    {
        return TaskKeys::of(SavePostersSystemTask::class);
    }

    private function detailed(): string
    {
        return TaskKeys::of(ReadDetailedMediaInfoSystemTask::class);
    }

    private function memory(int $totalMb, int $availableMb): void
    {
        file_put_contents($this->machine . '/meminfo', sprintf("MemTotal:       %d kB\nMemAvailable:   %d kB\n", $totalMb * 1024, $availableMb * 1024));
    }

    private function room(?string $machine = null): BackgroundTaskRoom
    {
        $machine ??= $this->machine;
        $host = new HostResources($machine, $machine, HostPlatform::Linux);
        $queue = self::createStub(TaskQueueRepository::class);
        $queue->method('countUnfinishedByTask')->willReturnCallback(fn(): Result => Result::successWithArray($this->runs));
        $queue->method('countRunningFromOtherOrigins')->willReturnCallback(fn(): Result => Result::successWithInt($this->ofAPerson));

        return new BackgroundTaskRoom(
            new TaskRegistry(),
            $queue,
            new AutomaticSettings($host),
            $host,
            new BackgroundTaskTurns($this->machine . '/' . BackgroundTaskTurns::FILE_NAME, fn(): int => $this->now),
            $this->clock,
            new ResultHandler(self::createStub(LoggerInterface::class)),
        );
    }
}
