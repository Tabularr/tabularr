<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Process;

use App\Core\Models\LogLevel;
use App\Core\Process\CommandLine;
use App\Core\Process\CommandRunner;
use App\Core\Process\ExternalTool;
use App\Core\Process\ToolAvailability;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\TempPathProviderFactory;
use Tests\Support\ToolAvailabilityFactory;

/**
 * The pre-flight that replaced this app's worst error message.
 *
 * `Command failed with return code: 127` was what a user got when a binary was missing.
 * on a task started hours earlier, naming neither the tool nor the fix. Every tool
 * invocation in the app funnels through {@see CommandRunner}, so refusing here is what
 * makes the message right everywhere at once.
 *
 * PATH is REPLACED in setUp rather than prepended: the development box has a real ffprobe
 * and a real ffmpeg installed, so a prepended PATH would make "refuses when the tool is
 * missing" a statement about this machine instead of about the runner.
 */
final class CommandRunnerMissingToolTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $binDir = '';
    private ?string $originalPath = null;
    private string|false $originalJobId = false;

    protected function setUp(): void
    {
        $this->binDir = $this->createTemporaryDirectory('cmd-preflight');

        $current = getenv('PATH');
        $this->originalPath = is_string($current) ? $current : '';
        putenv('PATH=' . $this->binDir);
        $this->originalJobId = getenv('TASK_JOB_ID');
        putenv('TASK_JOB_ID');
    }

    protected function tearDown(): void
    {
        putenv('PATH=' . ($this->originalPath ?? ''));
        putenv($this->originalJobId === false ? 'TASK_JOB_ID' : 'TASK_JOB_ID=' . $this->originalJobId);
    }

    /**
     * Inside a job, ffmpeg and mkvmerge go through the polling loop, which hands their
     * output to the progress reporter while they run. Any other command, and either tool
     * outside a job, keeps the plain path.
     */
    public function testAToolInAJobTakesThePollingLoop(): void
    {
        $outside = new SpyLogger();
        $outsideCommand = CommandLine::create('ffmpeg')->with('-i', 'in.mkv', 'out.mp4');
        self::assertTrue($this->runner($outside)->run($outsideCommand)->isCommandFailure());
        putenv('TASK_JOB_ID=7');
        $inJob = new SpyLogger();
        $inJobCommand = CommandLine::create('mkvmerge')->with('-o', 'out.mkv', 'in.mkv');
        self::assertTrue($this->runner($inJob)->run($inJobCommand)->isCommandFailure());
        $other = new SpyLogger();
        $otherCommand = CommandLine::create('ffprobe')->with('-show_streams', 'x.mkv');
        self::assertTrue($this->runner($other)->run($otherCommand)->isCommandFailure());

        self::assertContains('Starting command: ' . $outsideCommand->render(), $outside->messagesAt(LogLevel::Debug));
        self::assertContains('Starting command (timeout none): ' . $inJobCommand->render(), $inJob->messagesAt(LogLevel::Debug));
        self::assertContains('Starting command: ' . $otherCommand->render(), $other->messagesAt(LogLevel::Debug));
    }

    private function runner(SpyLogger $logger): CommandRunner
    {
        return new CommandRunner(new \App\Core\Utils\SystemMonotonicClock(), $logger, ToolAvailabilityFactory::configured(), TempPathProviderFactory::under($this->createTemporaryDirectory('temp-provider')), new \Tests\Support\Process\NoCommandDeadline());
    }

    public function testRefusesAMissingToolWithAMessageThatNamesItAndTheFix(): void
    {
        $result = $this->runner(new SpyLogger())->run(
            CommandLine::create('ffmpeg')->with('-i', 'in.mkv', 'out.mp4'),
        );

        self::assertTrue($result->isCommandFailure());
        self::assertStringContainsString('FFmpeg', $result->getMessage());
        self::assertStringContainsString('not installed', $result->getMessage());
        self::assertStringContainsString(ToolAvailability::FIX_HINT, $result->getMessage());
        self::assertStringNotContainsString('return code', $result->getMessage());
        self::assertSame(ExternalTool::Ffmpeg, $result->getFailureReason());
    }

    /**
     * The outcome stays what every caller already handles. Only the message improves.
     * 127 is the shell's own "command not found", so nothing up the stack has to learn a
     * new sentinel to keep behaving correctly.
     */
    public function testReportsTheShellsCommandNotFoundCode(): void
    {
        $runner = $this->runner(new SpyLogger());
        self::assertTrue(
            $runner->run(CommandLine::create('mkvmerge')->with('-o', 'out.mkv', 'in.mkv'))->isCommandFailure(),
        );

        self::assertSame(127, $runner->returnCode());
    }

    /** The timeout variant is a separate entry point and needs its own guard. */
    public function testRunWithTimeoutRefusesTheSameWay(): void
    {
        $result = $this->runner(new SpyLogger())->runWithTimeout(
            CommandLine::create('mediainfo')->with('--Output=JSON', 'x.mkv'),
            5,
        );

        self::assertTrue($result->isCommandFailure());
        self::assertStringContainsString('MediaInfo', $result->getMessage());
    }

    /**
     * A refusal is worth a log line: the run produced no process, so without this the
     * only trace of what happened is the Result the caller may or may not surface.
     */
    public function testTheRefusalIsLogged(): void
    {
        $spy = new SpyLogger();
        self::assertTrue(
            $this->runner($spy)->run(
                CommandLine::create('ffprobe')->with('-show_streams', 'x.mkv'),
            )->isCommandFailure(),
        );

        $warnings = implode("\n", array_map(
            static fn(string|array $m): string => is_array($m) ? implode(' ', array_map('strval', $m)) : $m,
            $spy->messagesAt(\App\Core\Models\LogLevel::Warning),
        ));

        self::assertStringContainsString('FFprobe', $warnings);
    }

    /**
     * The guard must be invisible to everything that is not one of our six tools.
     * otherwise it could refuse a command it has no business judging.
     *
     * Asserted on the message rather than on success, because setUp has emptied PATH and
     * the command is spawned as argv. No shell in the loop, so `echo` is not a builtin
     * that could stand in for a missing binary, and the spawn fails for reasons that have
     * nothing to do with this class. What matters is that it was *attempted*: a refusal
     * never reaches `proc_open()`, and says so in a message this asserts is absent.
     * ({@see CommandRunnerTest} covers the succeeding case, with PATH intact.)
     */
    public function testCommandsThatAreNotOneOfOurToolsAreNeverRefused(): void
    {
        $result = $this->runner(new SpyLogger())->run(
            CommandLine::create('echo')->with('still-runs'),
        );
        $message = $result->isSuccess() ? '' : $result->getMessage();

        self::assertStringNotContainsString('External tools', $message);
        self::assertStringNotContainsString('not installed', $message);
    }
}
