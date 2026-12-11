<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\SubtitleChecks;

use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Subtitles\Speech\SpeechChecks;
use App\MediaProcessing\Subtitles\Speech\SpeechProfileAsks;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\ActiveLibraryScans;
use App\Tasks\Jobs\TaskJobRepository;
use App\Tasks\SubtitleChecks\ReadSpeechProfilesDuty;
use App\Tasks\System\ReadSpeechProfilesSystemTask;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\Tasks\TaskKeys;

/**
 * The duty starts Read Audio for Subtitle Checks while a video's speech profile is asked for, never while a
 * library scan runs or waits and never beside a run of it, and does not start run after run for
 * asks that no run settles.
 */
final class ReadSpeechProfilesDutyTest extends TestCase
{
    private SettableMonotonicClock $clock;
    private string $owed = '2026-12-09 10:00:00|1';
    private string $checksOwed = '';
    private bool $scanning = false;
    private int $active = 0;
    /** How many runs of the task were queued at or after the latest waiting ask or check. */
    private int $queuedSince = 0;
    /** @var list<array<array-key, mixed>> */
    private array $launched = [];

    protected function setUp(): void
    {
        $this->clock = new SettableMonotonicClock();
    }

    public function testAnAskStartsTheTask(): void
    {
        self::assertTrue($this->duty()->tick()->isSuccess());
        self::assertSame([['task_key' => TaskKeys::of(ReadSpeechProfilesSystemTask::class), 'trigger_source' => 'auto']], $this->launched);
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

    private function tick(ReadSpeechProfilesDuty $duty): void
    {
        self::assertFalse($duty->tick()->isFailure());
    }

    private function duty(): ReadSpeechProfilesDuty
    {
        $asks = $this->createStub(SpeechProfileAsks::class);
        $asks->method('owedState')->willReturnCallback(fn(): Result => Result::successWithString($this->owed));
        $checks = $this->createStub(SpeechChecks::class);
        $checks->method('owedState')->willReturnCallback(fn(): Result => Result::successWithString($this->checksOwed));
        $scans = $this->createStub(ActiveLibraryScans::class);
        $scans->method('any')->willReturnCallback(fn(): Result => Result::successWithBool($this->scanning));
        $jobs = $this->createStub(TaskJobRepository::class);
        $jobs->method('countActiveByTaskKey')->willReturnCallback(fn(): Result => Result::successWithInt($this->active));
        $jobs->method('countCreatedSince')->willReturnCallback(fn(): Result => Result::successWithInt($this->queuedSince));
        $handler = $this->createStub(TaskHandler::class);
        $handler->method('launch')->willReturnCallback(function (array $options): Result {
            $this->launched[] = $options;

            return Result::successWithArray(['job_id' => count($this->launched), 'status' => 'starting']);
        });

        return new ReadSpeechProfilesDuty($asks, $checks, $scans, $handler, new TaskRegistry(), $jobs, $this->clock, new ResultHandler($this->createStub(LoggerInterface::class)));
    }
}
