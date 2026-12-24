<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Process;

use App\Core\Models\FileStop;
use App\Core\Models\LogLevel;
use App\Core\Models\RunStop;
use App\Core\Models\WorkStop;
use App\Core\Process\CommandDeadline;
use App\Core\Process\CommandLine;
use App\Core\Process\CommandRunner;
use App\Core\Process\PhpCliCommand;
use App\Core\Utils\MonotonicClock;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\ClockHeldUntilFile;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Process\OutlivingPhpChild;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\TempPathProviderFactory;
use Tests\Support\ToolAvailabilityFactory;

/** Exercises the real supervisor on the current platform with an engine budget. */
final class CommandRunnerDeadlineTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /** The child a deadline test runs, which tearDown() ends if its deadline did not. */
    private ?OutlivingPhpChild $child = null;

    /** The runner's own temp folder, where the Windows arm keeps its redirect files. */
    private string $runnerTemp = '';

    /**
     * Ends a child its deadline left running and waits for its redirect files, so the temp
     * folder is removed even when an assertion failed.
     */
    protected function tearDown(): void
    {
        $this->child?->end($this->runnerTemp);
    }

    private function runner(?float $left, ?SpyLogger $logger = null, ?MonotonicClock $clock = null, ?WorkStop $stop = RunStop::TimeLimit): CommandRunner
    {
        $deadline = self::createStub(CommandDeadline::class);
        $deadline->method('secondsLeft')->willReturn($left);
        $deadline->method('nextStop')->willReturn($left === null ? null : $stop);
        return new CommandRunner(
            $clock ?? new \App\Core\Utils\SystemMonotonicClock(),
            $logger ?? new SpyLogger(),
            ToolAvailabilityFactory::configured(),
            TempPathProviderFactory::under($this->runnerTemp = $this->createTemporaryDirectory('deadline')),
            $deadline,
        );
    }

    private function command(string $code): CommandLine
    {
        return CommandLine::fromPrefix(PhpCliCommand::prefix())->with('-r', $code);
    }

    /** @return iterable<string, array{string, ?int, float}> */
    public static function limits(): iterable
    {
        yield 'run uses deadline' => ['run', null, 1.0];
        yield 'timeout uses earlier deadline' => ['timeout', 40, 1.0];
        yield 'timeout uses earlier explicit limit' => ['timeout', 1, 40.0];
        yield 'watched uses deadline without explicit limit' => ['watched', null, 1.0];
        yield 'watched uses earlier explicit limit' => ['watched', 1, 40.0];
    }

    /**
     * The runner's clock holds still until the child has said it started, so the limit runs
     * on the child rather than on its start. A PHP child measured past 1 s to its first line
     * beside parallel suites.
     *
     * The child proves the earlier limit ended it by being gone without having marked itself late,
     * which it does at 20 s of its own life, between the earlier limit and the later one. The wall
     * time also holds the child's exit and the release of its files, up to 4 s more on Windows by
     * design, so it only has to end well before the child's life would.
     */
    #[DataProvider('limits')]
    public function testEarlierLimitStopsARealChild(string $entry, ?int $explicit, float $left): void
    {
        $this->child = new OutlivingPhpChild($this->createTemporaryDirectory('deadline-child'));
        $runner = $this->runner($left, clock: new ClockHeldUntilFile($this->child->startedFile()));
        $command = $this->command($this->child->code());
        $result = match ($entry) {
            'run' => $runner->run($command),
            'timeout' => $runner->runWithTimeout($command, $explicit ?? 40),
            default => $runner->runWatched($command, $explicit, static function (): void {}, static fn(): bool => false),
        };
        $returnedAt = hrtime(true) / 1e9;
        self::assertTrue($result->isCommandFailure());
        self::assertTrue($runner->timedOut());
        self::assertStringContainsString('started', $runner->output());
        self::assertStringNotContainsString('finished', $runner->output());
        self::assertFalse($this->child->outlivedItsDeadline(), 'the earlier limit must end the child');
        self::assertSame($left < ($explicit ?? INF) ? RunStop::TimeLimit : null, $result->getFailureReason(), 'only the deadline says it stopped the command');
        self::assertSame($left < ($explicit ?? INF) ? LogLevel::Info : LogLevel::Error, $result->getLogLevel());
        self::assertLessThan(OutlivingPhpChild::LIFE_SECONDS - 5.0, $returnedAt - $this->child->startedAt());
    }

    public function testExpiredBudgetNeverStartsAChildAndClearsEarlierOutput(): void
    {
        foreach (['run', 'timeout', 'watched'] as $entry) {
            $runner = $this->runner(0.0);
            $marker = $this->createTemporaryDirectory('not-started') . '/marker';
            $command = $this->command('file_put_contents(' . var_export($marker, true) . ', "ran");');
            $result = match ($entry) {
                'run' => $runner->run($command),
                'timeout' => $runner->runWithTimeout($command, 10),
                default => $runner->runWatched($command, null, static function (): void {}, static fn(): bool => false),
            };
            self::assertTrue($result->isCommandFailure());
            self::assertSame('Not started because the time limit has passed.', $result->getMessage());
            self::assertFileDoesNotExist($marker);
            self::assertSame(RunStop::TimeLimit, $result->getFailureReason());
            self::assertSame(LogLevel::Info, $result->getLogLevel(), 'a stop of the run is no error');
        }
    }

    public function testACommandTheFileLimitStoppedSaysSoAndStaysAnError(): void
    {
        $result = $this->runner(0.0, stop: FileStop::TimeLimit)->run($this->command('echo 1;'));

        self::assertTrue($result->isCommandFailure());
        self::assertSame(FileStop::TimeLimit, $result->getFailureReason());
        self::assertSame(LogLevel::Error, $result->getLogLevel());
    }

    /**
     * A program can fail by itself in the same moment its limit passes, between the runner's look at
     * the program and its look at the clock. The program ended first, so the file keeps its cause.
     */
    public function testAProgramThatFailedAsTheLimitPassedKeepsItsOwnCause(): void
    {
        $ended = $this->createTemporaryDirectory('failed-at-the-limit') . '/ended';
        $clock = new class ($ended) implements MonotonicClock {
            private int $reads = 0;

            public function __construct(private readonly string $ended) {}

            #[\Override]
            public function now(): float
            {
                if (++$this->reads === 1) {
                    return 0.0;
                }
                for ($waited = 0; !is_file($this->ended) && $waited < 600; $waited++) {
                    usleep(50_000);
                }
                usleep(500_000);

                return 100.0;
            }
        };
        $code = 'usleep(200000); echo "disk full"; file_put_contents(' . var_export($ended, true) . ', "1"); exit(3);';

        foreach ([RunStop::TimeLimit, FileStop::TimeLimit] as $stop) {
            @unlink($ended);
            $runner = $this->runner(1.0, clock: clone $clock, stop: $stop);
            $result = $runner->run($this->command($code));

            self::assertFalse($runner->timedOut());
            self::assertSame(3, $runner->returnCode());
            self::assertTrue($result->isCommandFailure());
            self::assertNull($result->getFailureReason());
            self::assertStringContainsString('disk full', $result->getMessage());
        }
    }

    public function testNoDeadlineKeepsRunAndUnlimitedWatchWorking(): void
    {
        $runner = $this->runner(null);
        self::assertTrue($runner->run($this->command('echo "ordinary";'))->isSuccess());
        self::assertSame('ordinary', $runner->output());
        $output = '';
        $result = $runner->runWatched(
            $this->command('echo "watched";'),
            null,
            static function (string $stdout, string $stderr) use (&$output): void {
                $output .= $stdout . $stderr;
            },
            static fn(): bool => false,
        );
        self::assertTrue($result->isSuccess());
        self::assertSame('watched', $output);
        self::assertFalse($runner->timedOut());
    }

    /** A caller that turns logging off for a large output keeps it off under a deadline. */
    public function testRunUnderADeadlineHonorsItsLoggingSwitch(): void
    {
        $logger = new SpyLogger();
        $runner = $this->runner(30.0, $logger);
        self::assertTrue($runner->run($this->command('echo "large payload";'), logDebug: false)->isSuccess());
        self::assertSame('large payload', $runner->output());
        foreach ($logger->messagesAt(LogLevel::Debug) as $message) {
            self::assertStringNotContainsString('large payload', $message);
            self::assertStringNotContainsString('Starting command', $message);
        }
    }
}
