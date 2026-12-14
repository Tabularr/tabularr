<?php

declare(strict_types=1);

namespace Tests\Unit\Scheduling;

use App\Config\Config;
use App\Core\Background\DutyWithBacklog;
use App\Core\Diagnostics\AllocatorTrimmer;
use App\Core\Diagnostics\MemoryReclaimer;
use App\Core\Diagnostics\ProcessMemoryReader;
use App\Core\Diagnostics\RunnerReleaseRequest;
use App\Core\Diagnostics\SqliteMemoryReleaser;
use App\Core\Models\Result;
use App\Core\Utils\ByteFormatter;
use App\Core\Utils\ResultHandler;
use App\Scheduling\RunnerMemoryReleaseDuty;
use App\Tasks\Jobs\TaskJobRepository;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\FileTransferFactory;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The background runner gives its own cached memory back once it has been idle for the idle
 * window, once for each idle stretch, and whenever a person presses Release Cached Memory.
 */
final class RunnerMemoryReleaseDutyTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const int IDLE_MINUTES = 30;

    private SettableMonotonicClock $clock;
    private int $releases = 0;
    private int $activeJobs = 0;
    private int $newestJobId = 0;
    private bool $backlog = false;
    private bool $enabled = true;
    private string $requestPath;

    protected function setUp(): void
    {
        $this->clock = new SettableMonotonicClock();
        $this->requestPath = $this->createTemporaryDirectory('runner-release') . '/' . RunnerReleaseRequest::FILE_NAME;
    }

    public function testTheRunnerReleasesOnceItHasBeenIdleForTheIdleWindowAndOnlyOnceForThatStretch(): void
    {
        $duty = $this->duty();
        $this->passAfter($duty, 0);
        $this->passAfter($duty, self::IDLE_MINUTES * 60 - 20);
        self::assertSame(0, $this->releases);

        $this->passAfter($duty, 30);
        self::assertSame(1, $this->releases);

        $this->passAfter($duty, 3600);
        self::assertSame(1, $this->releases, 'A long idle night releases once.');
    }

    /**
     * A job that runs or waits, which a library scan is, and a duty with work in hand each keep
     * the runner from counting as idle, and the window starts again once they end.
     */
    public function testAJobOrADutyWithABacklogKeepsTheRunnerBusyAndTheWindowStartsAgainAfterIt(): void
    {
        $duty = $this->duty();
        $this->activeJobs = 1;
        $this->passAfter($duty, self::IDLE_MINUTES * 60 + 60);
        self::assertSame(0, $this->releases);

        $this->activeJobs = 0;
        $this->backlog = true;
        $this->passAfter($duty, self::IDLE_MINUTES * 60 + 60);
        self::assertSame(0, $this->releases);

        $this->backlog = false;
        $this->passAfter($duty, self::IDLE_MINUTES * 60 - 20);
        self::assertSame(0, $this->releases);
        $this->passAfter($duty, 30);
        self::assertSame(1, $this->releases);

        $this->activeJobs = 1;
        $this->passAfter($duty, 10);
        $this->activeJobs = 0;
        $this->passAfter($duty, self::IDLE_MINUTES * 60 + 10);
        self::assertSame(2, $this->releases, 'A new idle stretch after work releases again.');
    }

    /**
     * A task that starts and ends between two looks, as most scheduled system tasks and small
     * scans do in under a second, is work too, so the idle window starts again after it. The
     * runner sees it by the newest job id, because the active count never caught it.
     */
    public function testAJobThatRanBetweenTwoLooksStartsTheWindowAgain(): void
    {
        $duty = $this->duty();
        $this->passAfter($duty, 0);
        $this->passAfter($duty, self::IDLE_MINUTES * 60 - 120);

        $this->newestJobId++;
        $this->passAfter($duty, 10);
        $this->passAfter($duty, 130);
        self::assertSame(0, $this->releases, 'The window counts from the task, not from the runner\'s start.');

        $this->passAfter($duty, self::IDLE_MINUTES * 60);
        self::assertSame(1, $this->releases);
    }

    public function testTheIdleReleaseFollowsTheAutoReleaseSetting(): void
    {
        $this->enabled = false;
        $duty = $this->duty();
        $this->passAfter($duty, 0);
        $this->passAfter($duty, self::IDLE_MINUTES * 60 + 60);

        self::assertSame(0, $this->releases);
    }

    /**
     * Release Cached Memory reaches the runner through its request file, and the runner releases
     * at its next look whatever it is doing, once for each request. A request older than the
     * runner was answered by the runner before it.
     */
    public function testAPersonsRequestReleasesAtTheNextLookOnceEvenWhileTheRunnerIsBusy(): void
    {
        $request = new RunnerReleaseRequest($this->requestPath);
        $request->ask();
        touch($this->requestPath, time() - 60);
        $this->enabled = false;
        $this->activeJobs = 1;
        $duty = $this->duty();
        $this->passAfter($duty, 0);
        self::assertSame(0, $this->releases, 'A request from before the runner started is not answered again.');

        $request->ask();
        $this->passAfter($duty, 10);
        self::assertSame(1, $this->releases);

        $this->passAfter($duty, 10);
        self::assertSame(1, $this->releases);
    }

    public function testADatabaseThatDoesNotAnswerCountsAsBusy(): void
    {
        $this->activeJobs = -1;
        $duty = $this->duty();
        $this->passAfter($duty, 0);
        $this->passAfter($duty, self::IDLE_MINUTES * 60 + 60);

        self::assertSame(0, $this->releases);
    }

    private function passAfter(RunnerMemoryReleaseDuty $duty, int $seconds): void
    {
        $this->clock->advance($seconds);
        $duty->tick()->log(new ResultHandler(FileTransferFactory::silentLogger()), __METHOD__);
    }

    private function duty(): RunnerMemoryReleaseDuty
    {
        $config = self::createStub(Config::class);
        $config->method('settingBool')->willReturnCallback(fn(string $key): bool => $key === 'memory.auto_release_enabled' && $this->enabled);
        $config->method('settingInt')->willReturnCallback(static fn(string $key): int => $key === 'memory.auto_release_idle_minutes' ? self::IDLE_MINUTES : 0);

        $jobs = self::createStub(TaskJobRepository::class);
        $jobs->method('countActiveJobs')->willReturnCallback(
            fn(): Result => $this->activeJobs < 0 ? Result::databaseFailure('locked') : Result::successWithInt($this->activeJobs),
        );
        $jobs->method('newestJobId')->willReturnCallback(
            fn(): Result => $this->activeJobs < 0 ? Result::databaseFailure('locked') : Result::successWithInt($this->newestJobId),
        );

        $releaser = self::createStub(SqliteMemoryReleaser::class);
        $releaser->method('releaseCachedMemory')->willReturnCallback(function (): bool {
            $this->releases++;

            return true;
        });

        $backlog = new class ($this) implements DutyWithBacklog {
            public function __construct(private readonly RunnerMemoryReleaseDutyTest $test) {}

            public function hasBacklog(): bool
            {
                return $this->test->hasBacklog();
            }
        };

        return new RunnerMemoryReleaseDuty(
            $this->clock,
            $config,
            $jobs,
            new MemoryReclaimer($releaser, new ProcessMemoryReader(''), self::createStub(AllocatorTrimmer::class)),
            new RunnerReleaseRequest($this->requestPath),
            [$backlog],
            new ByteFormatter(),
            new ResultHandler(FileTransferFactory::silentLogger()),
            FileTransferFactory::silentLogger(),
        );
    }

    /** The backlog the stand-in duty answers with, read by the anonymous duty above. */
    public function hasBacklog(): bool
    {
        return $this->backlog;
    }
}
