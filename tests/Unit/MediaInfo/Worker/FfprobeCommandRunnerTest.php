<?php

declare(strict_types=1);

namespace Tests\Unit\MediaInfo\Worker;

use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Models\RunStop;
use App\Core\Models\WorkStops;
use App\Core\Process\CommandLine;
use App\Core\Process\CommandRunner;
use App\Core\Process\ExternalTool;
use App\MediaInfo\Worker\FfprobeCommandRunner;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\ToolAvailabilityFactory;
use Tests\Support\ToolPaths;

/**
 * The ffprobe runner's mapping of a {@see CommandRunner} run to a Result, and the command it
 * hands that runner. The runner is stubbed, so each branch is covered whether or not this
 * machine has ffprobe.
 */
final class FfprobeCommandRunnerTest extends TestCase
{
    private const string A_FILE = '/srv/library/media/Music/Artist/Album/01 Track.mp3';
    private const string SOME_JSON = '{"format":{"format_name":"mp3"}}';

    /** A path no machine has, so the missing-tool tests hold on a box with ffprobe on `PATH`. */
    private const string NO_SUCH_BINARY = __DIR__ . '/no-such-directory/ffprobe';

    /** @var list<array{CommandLine, int}> */
    private array $runs = [];

    private function commandRunner(string $stdout, int $exitCode, bool $timedOut = false, bool $programRan = true): CommandRunner
    {
        $runner = self::createStub(CommandRunner::class);
        $runner->method('runWithTimeout')->willReturnCallback(function (CommandLine $command, int $timeout) use ($exitCode, $timedOut): Result {
            $this->runs[] = [$command, $timeout];

            return $exitCode === 0 && !$timedOut ? Result::success() : Result::commandFailure('exit ' . $exitCode);
        });
        $runner->method('timedOut')->willReturn($timedOut);
        $runner->method('programRan')->willReturn($programRan);
        $runner->method('returnCode')->willReturn($exitCode);
        $runner->method('stdout')->willReturn($stdout);

        return $runner;
    }

    private function runner(CommandRunner $commandRunner, string $ffprobe = PHP_BINARY, ?LoggerInterface $logger = null): FfprobeCommandRunner
    {
        return new FfprobeCommandRunner(
            $logger ?? self::createStub(LoggerInterface::class),
            $commandRunner,
            ToolPaths::offPath(),
            // PHP's own binary stands in for a present ffprobe, and the stubbed runner never runs it.
            ToolAvailabilityFactory::configured(['ffprobe' => $ffprobe]),
        );
    }

    public function testStdoutIsReturnedOnSuccess(): void
    {
        $result = $this->runner($this->commandRunner(self::SOME_JSON . "\n", 0))->run(self::A_FILE);

        self::assertTrue($result->isSuccess());
        self::assertSame(self::SOME_JSON, $result->getValue());
    }

    /** The probe flags go first and the file last, as one argument whatever it holds. */
    public function testTheCommandIsFfprobeWithTheProbeFlagsAndThePathAsItsLastArgument(): void
    {
        $path = "/media/A Film [1080p]'s & 100%.mkv";

        $result = $this->runner($this->commandRunner(self::SOME_JSON, 0))->run($path, 30);

        self::assertTrue($result->isSuccess());
        self::assertCount(1, $this->runs);
        [$command, $timeout] = $this->runs[0];
        self::assertSame(30, $timeout);
        self::assertSame(
            [ToolPaths::offPath()->path(ExternalTool::Ffprobe), ...FfprobeCommandRunner::PROBE_ARGUMENTS, $path],
            $command->argv(),
        );
    }

    /**
     * A probe given no deadline of its own gets the one a single mediainfo read gets, which
     * bounds a hung read and clears the slowest legitimate parse measured, about 6 s.
     */
    public function testAProbeWithoutADeadlineOfItsOwnGetsTheReadDeadline(): void
    {
        $result = $this->runner($this->commandRunner(self::SOME_JSON, 0))->run(self::A_FILE);

        self::assertTrue($result->isSuccess());
        self::assertSame(45, $this->runs[0][1] ?? null);
    }

    public function testATimeoutIsAFailureNamingTheDeadline(): void
    {
        $result = $this->runner($this->commandRunner('', -1, timedOut: true, programRan: false))->run(self::A_FILE, 45);

        self::assertTrue($result->isFailure());
        self::assertNotSame(LogLevel::Debug, $result->getLogLevel());
        self::assertStringContainsString('timed out after 45 s', $result->getMessage());
        self::assertStringContainsString(self::A_FILE, $result->getMessage());
    }

    /** A warning would make an Events page row for a stop the limit asked for. */
    public function testAProbeATimeLimitEndedNamesTheLimitAndWarnsOfNothing(): void
    {
        $runner = self::createStub(CommandRunner::class);
        $runner->method('runWithTimeout')->willReturn(Result::commandFailure('Not started')->withFailureReason(RunStop::TimeLimit));
        $runner->method('timedOut')->willReturn(true);
        $logger = new SpyLogger();

        $result = $this->runner($runner, logger: $logger)->run(self::A_FILE);

        self::assertSame(RunStop::TimeLimit, WorkStops::in($result));
        self::assertSame([], $logger->messagesAt(LogLevel::Warning));
    }

    /** A process ended by another hand, such as the OOM killer, is a warning and not the quiet not-media line. */
    public function testAProcessThatDidNotFinishOnItsOwnIsAWarningFailure(): void
    {
        $result = $this->runner($this->commandRunner('', 137, programRan: false))->run(self::A_FILE, 45);

        self::assertTrue($result->isFailure());
        self::assertNotSame(LogLevel::Debug, $result->getLogLevel());
        self::assertStringContainsString('did not finish on its own, exit=137', $result->getMessage());
    }

    /**
     * ffprobe exits 1 on a file it cannot demux, such as the `.txt`, `.lnk` and `.rar` rows in
     * media_files. mediainfo exits 0 for those, so this is where the two probers differ.
     */
    public function testARefusedFileIsADebugFailureCarryingTheExitCode(): void
    {
        $result = $this->runner($this->commandRunner('{}', 1))->run(self::A_FILE);

        self::assertTrue($result->isFailure());
        self::assertSame(LogLevel::Debug, $result->getLogLevel());
        self::assertStringContainsString('exit=1', $result->getMessage());
    }

    public function testEmptyStdoutIsAFailureEvenWithASuccessfulExit(): void
    {
        $result = $this->runner($this->commandRunner('   ', 0))->run(self::A_FILE);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('empty output', $result->getMessage());
    }

    public function testAMissingBinaryIsRefusedBeforeAnythingIsSpawned(): void
    {
        $commandRunner = $this->createMock(CommandRunner::class);
        $commandRunner->expects($this->never())->method('runWithTimeout');

        $result = $this->runner($commandRunner, self::NO_SUCH_BINARY)->run(self::A_FILE);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('FFprobe', $result->getMessage());
    }

    /**
     * A missing ffprobe is one warning per process, and each file's refusal is a debug result,
     * so a library of files MediaInfo cannot read adds one Events row rather than two per file.
     */
    public function testAMissingBinaryWarnsOncePerProcessAndRefusesEachFileAtDebug(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('warning')
            ->with(self::stringContains('FFprobe'), 'FfprobeCommandRunner');
        $runner = $this->runner($this->commandRunner('', 0), self::NO_SUCH_BINARY, $logger);

        $first = $runner->run(self::A_FILE);
        $second = $runner->run(self::A_FILE . '.second');

        self::assertTrue($first->isFailure());
        self::assertTrue($second->isFailure());
        self::assertSame(LogLevel::Debug, $second->getLogLevel());
    }
}
