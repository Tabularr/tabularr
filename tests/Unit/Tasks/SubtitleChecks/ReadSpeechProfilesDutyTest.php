<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\SubtitleChecks;

use App\Config\SettingsRegistry;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Subtitles\Speech\SpeechCheckStore;
use App\MediaProcessing\Subtitles\Speech\SpeechProfileAsks;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\ActiveLibraryScans;
use App\Tasks\Jobs\TaskJobRepository;
use App\Tasks\SubtitleChecks\ReadSpeechProfilesDuty;
use App\Tasks\System\ReadSpeechProfilesSystemTask;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\Tasks\FixedBackgroundRoom;
use Tests\Support\Tasks\HoldsRunsForTheStartupWait;
use Tests\Support\Tasks\TaskKeys;

/**
 * The duty starts Read Audio for Subtitle Checks while a video's speech profile is asked for, never while a
 * library scan runs or waits and never beside a run of it, and does not start run after run for
 * asks that no run settles.
 */
final class ReadSpeechProfilesDutyTest extends TestCase
{
    use HoldsRunsForTheStartupWait;
    private SettableMonotonicClock $clock;
    private string $owed = '2026-12-09 10:00:00|1';
    private string $checksOwed = '';
    private bool $scanning = false;
    private int $active = 0;
    /** How many runs of the task were queued at or after the latest waiting ask or check. */
    private int $queuedSince = 0;
    /** @var list<array<array-key, mixed>> */
    private array $launched = [];

    /** Whether a check a person asked for, as from Sync to Audio, waits. */
    private bool $personWaits = false;

    /** @var list<array{string, string}> The task and the line of each wake of the runs that wait. */
    private array $woken = [];

    /** How many times the waiting runs were started. */
    private int $drains = 0;

    private FixedBackgroundRoom $room;

    protected function setUp(): void
    {
        $this->room = new FixedBackgroundRoom();
        $this->clock = new SettableMonotonicClock();
    }

    public function testAnAskStartsTheTask(): void
    {
        self::assertTrue($this->duty()->tick()->isSuccess());
        self::assertSame([['task_key' => TaskKeys::of(ReadSpeechProfilesSystemTask::class), 'trigger_source' => 'auto', 'target_summary' => ReadSpeechProfilesDuty::TARGET_SUMMARY]], $this->launched);
    }

    /** A check whose video's profile is kept asks for no profile, and still needs a run to check it. */
    public function testAWaitingCheckStartsTheTask(): void
    {
        $this->owed = '';
        $this->checksOwed = '2026-12-09 10:00:00|1';

        $this->tick($this->duty());

        self::assertCount(1, $this->launched);
    }

    public function testNothingStartsWhileNothingIsAskedFor(): void
    {
        $this->owed = '';

        self::assertTrue($this->duty()->tick()->isNoOp());
        self::assertSame([], $this->launched);
    }

    /** A read takes the whole video from its drive, so a library scan has the drives to itself until it ends. */
    public function testALibraryScanHoldsTheReadsUntilItEnds(): void
    {
        $this->scanning = true;
        $duty = $this->duty();

        $first = $duty->tick();
        self::assertTrue($first->isNoOp());
        $this->clock->advance(5);
        $second = $duty->tick();
        self::assertTrue($second->isNoOp());
        self::assertSame([], $this->launched, 'Nothing starts while the scan runs or waits.');

        $this->scanning = false;
        $this->clock->advance(5);
        $this->tick($duty);
        self::assertCount(1, $this->launched);
    }

    /** Without memory for a run it starts none, makes no row, and asks again at the next look. */
    public function testNothingStartsWithoutMemoryForIt(): void
    {
        $this->room->hasRoom = false;
        $duty = $this->duty();
        self::assertTrue($duty->tick()->isNoOp());
        self::assertSame([], $this->launched);

        $this->room->hasRoom = true;
        $this->room->waits = true;
        $this->clock->advance(5);
        self::assertTrue($duty->tick()->isSuccess());
        self::assertCount(1, $this->launched);
    }

    /** A run that ended for another task is followed as soon as there is room, whatever wait a run that settled nothing has. */
    public function testARunThatEndedForAnotherTaskIsFollowedOnceThereIsRoom(): void
    {
        $duty = $this->duty();
        self::assertTrue($duty->tick()->isSuccess());
        $this->room->waits = true;
        $this->clock->advance(5);
        self::assertTrue($duty->tick()->isSuccess());
        self::assertCount(2, $this->launched);
    }

    /** Sync to Audio waits for this run, so the question whether it may start says that a person waits. */
    public function testARunAPersonWaitsForSaysSo(): void
    {
        $key = TaskKeys::of(ReadSpeechProfilesSystemTask::class);
        $this->tick($this->duty());
        $this->personWaits = true;
        $this->tick($this->duty());

        self::assertSame([[$key, false], [$key, true]], $this->room->asked);
    }

    public function testAnUnfinishedRunHoldsTheNext(): void
    {
        $this->active = 1;

        self::assertTrue($this->duty()->tick()->isNoOp());
        self::assertSame([], $this->launched);
    }

    /** A run that left asks waiting with nothing asked since, as a canceled run does, is followed after a minute, then two. */
    public function testAsksNoRunSettlesWaitLongerEachTime(): void
    {
        $duty = $this->duty();
        $this->tick($duty);

        $this->clock->advance(30);
        $this->tick($duty);
        self::assertCount(1, $this->launched, 'The first wait is a minute.');

        $this->clock->advance(30);
        $this->tick($duty);
        self::assertCount(2, $this->launched);

        $this->clock->advance(65);
        $this->tick($duty);
        self::assertCount(2, $this->launched, 'The second wait is two minutes.');

        $this->owed = '2026-12-09 10:05:00|2';
        $this->clock->advance(5);
        $this->tick($duty);
        self::assertCount(3, $this->launched, 'A new ask starts a run at once.');
    }

    /**
     * A run that checked one subtitle and left another waiting, such as one whose track waits to
     * be extracted, is followed a minute after it ended rather than at once by a run that finds
     * nothing to do, while a check asked during the run starts the next at once.
     */
    public function testWhatARunLeftWaitsAMinuteFromTheRunsEnd(): void
    {
        $this->owed = '';
        $this->checksOwed = '2026-12-09 10:00:00|2';
        $duty = $this->duty();
        $this->tick($duty);
        self::assertCount(1, $this->launched);

        $this->active = 1;
        $this->clock->advance(120);
        $this->tick($duty);
        $this->active = 0;
        $this->checksOwed = '2026-12-09 09:59:00|1';
        $this->queuedSince = 1;
        $this->clock->advance(5);
        $this->tick($duty);
        self::assertCount(1, $this->launched, 'The check the run left starts no run at once.');

        $this->clock->advance(55);
        $this->tick($duty);
        self::assertCount(1, $this->launched, 'The minute counts from the end of the run.');

        $this->clock->advance(5);
        $this->tick($duty);
        self::assertCount(2, $this->launched, 'It is looked at again a minute after the run ended.');

        $this->checksOwed = '2026-12-09 10:03:00|2';
        $this->queuedSince = 0;
        $this->clock->advance(5);
        $this->tick($duty);
        self::assertCount(3, $this->launched, 'A check asked after the last run was queued starts a run at once.');
    }


    /**
     * In the first five minutes after the background runner first started, the run waits on its row
     * until the startup wait ends. A recycled runner keeps the first start, so a run its successor
     * starts waits only for the rest of the wait, and once the wait has ended a run starts at once.
     */
    public function testARunStartedDuringTheStartupWaitWaitsForItsEnd(): void
    {
        $this->sinceRunnerStart = 60;
        self::assertTrue($this->duty()->tick()->isSuccess());
        self::assertSame([SettingsRegistry::TASK_AFTER_STARTUP_DELAY_SECONDS - 60], $this->startDelays);

        $this->sinceRunnerStart = 200;
        self::assertTrue($this->duty()->tick()->isSuccess(), 'The runner recycled, and its successor looks at once.');
        self::assertSame([SettingsRegistry::TASK_AFTER_STARTUP_DELAY_SECONDS - 60, SettingsRegistry::TASK_AFTER_STARTUP_DELAY_SECONDS - 200], $this->startDelays, 'The successor does not begin the wait again.');

        $this->sinceRunnerStart = SettingsRegistry::TASK_AFTER_STARTUP_DELAY_SECONDS;
        self::assertTrue($this->duty()->tick()->isSuccess());
        self::assertSame([SettingsRegistry::TASK_AFTER_STARTUP_DELAY_SECONDS - 60, SettingsRegistry::TASK_AFTER_STARTUP_DELAY_SECONDS - 200, null], $this->startDelays, 'The wait has ended, so the run starts at once.');
        self::assertCount(3, $this->launched);
    }
    /**
     * A check a person asked for, as from Sync to Audio, waits for nothing Tabularr chose for itself:
     * in the startup wait the run starts at once, and a run the wait holds is started now.
     */
    public function testACheckAPersonAskedForIsNeverHeldByTheStartupWait(): void
    {
        $this->sinceRunnerStart = 30;
        $this->personWaits = true;
        $this->checksOwed = '2026-12-14 10:00:00|1';

        $this->tick($this->duty());
        self::assertSame([null], $this->startDelays, 'The run starts at once.');

        $this->launched = [];
        $this->startDelays = [];
        $this->personWaits = false;
        $this->active = 1;
        $this->tick($this->duty());
        self::assertSame([], $this->woken, 'A run the startup wait holds keeps waiting while no person waits.');

        $this->personWaits = true;
        $this->checksOwed = '2026-12-14 10:01:00|2';
        $this->tick($this->duty());
        self::assertSame([[TaskKeys::of(ReadSpeechProfilesSystemTask::class), ReadSpeechProfilesDuty::BROUGHT_FORWARD_LINE]], $this->woken);
        self::assertSame(1, $this->drains, 'The run brought forward is started now.');
        self::assertSame([], $this->launched, 'No second run is queued beside it.');
    }

    /** Once the startup wait has ended, nothing is held, so nothing is brought forward. */
    public function testAfterTheStartupWaitNothingIsBroughtForward(): void
    {
        $this->personWaits = true;
        $this->active = 1;

        $this->tick($this->duty());

        self::assertSame([], $this->woken);
    }

    private function tick(ReadSpeechProfilesDuty $duty): void
    {
        self::assertFalse($duty->tick()->isFailure());
    }

    private function duty(): ReadSpeechProfilesDuty
    {
        $asks = $this->createStub(SpeechProfileAsks::class);
        $asks->method('owedState')->willReturnCallback(fn(): Result => Result::successWithString($this->owed));
        $checks = $this->createStub(SpeechCheckStore::class);
        $checks->method('owedState')->willReturnCallback(fn(): Result => Result::successWithString($this->checksOwed));
        $checks->method('personWaits')->willReturnCallback(fn(): Result => Result::successWithBool($this->personWaits));
        $scans = $this->createStub(ActiveLibraryScans::class);
        $scans->method('any')->willReturnCallback(fn(): Result => Result::successWithBool($this->scanning));
        $jobs = $this->createStub(TaskJobRepository::class);
        $jobs->method('countActiveByTaskKey')->willReturnCallback(fn(): Result => Result::successWithInt($this->active));
        $jobs->method('countCreatedSince')->willReturnCallback(fn(): Result => Result::successWithInt($this->queuedSince));
        $handler = $this->createStub(TaskHandler::class);
        $this->recordLaunchesOf($handler, function (array $options): Result {
            $this->launched[] = $options;

            return Result::successWithArray(['job_id' => count($this->launched), 'status' => 'starting']);
        });

        $handler->method('startWaitingRuns')->willReturnCallback(function (): void {
            $this->drains++;
        });
        $handler->method('wakeWaitingRuns')->willReturnCallback(function (string $taskKey, string $notBefore, string $line): Result {
            $this->woken[] = [$taskKey, $line];

            return Result::successWithInt($this->active);
        });

        return new ReadSpeechProfilesDuty($asks, $checks, $scans, $this->room, $this->afterStartupLauncher($handler), new TaskRegistry(), $jobs, $this->clock, new ResultHandler($this->createStub(LoggerInterface::class)));
    }
}
