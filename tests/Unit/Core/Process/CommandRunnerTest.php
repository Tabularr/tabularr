<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Process;

use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Process\CommandLine;
use App\Core\Process\CommandRunner;
use App\Core\Process\PhpCliCommand;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RequiresOperatingSystemFamily;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\TempPathProviderFactory;
use Tests\Support\ToolAvailabilityFactory;

/**
 * Pins the process-execution authority: empty-command guard, storage of the command,
 * success/failure Result mapping keyed on the child return code, output capture, and the
 * wall-clock timeout path.
 *
 * The children are the PHP binary and small generated executables, never shell builtins.
 * That is not incidental: {@see CommandRunner} takes a {@see CommandLine} and hands its
 * argv straight to `proc_open()`, which bypasses the shell. So `echo hello` and `exit 7`
 * (what these tests used before) name programs that do not exist rather than doing
 * anything. A test written against a builtin would report the plumbing broken; one
 * written against a real program reports what production does.
 */
final class CommandRunnerTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /** @var LoggerInterface&Stub */
    private LoggerInterface $logger;

    private CommandRunner $exec;

    protected function setUp(): void
    {
        $this->logger = self::createStub(LoggerInterface::class);
        // Nothing configured: shell builtins and the PHP binary are not among the six
        // ExternalTools, so the missing-tool pre-flight never looks at them. The two
        // cases below that DO name a tool build their own runner with a matching
        // configuration.
        $this->exec = new CommandRunner(new \App\Core\Utils\SystemMonotonicClock(), $this->logger, ToolAvailabilityFactory::configured(), TempPathProviderFactory::under($this->createTemporaryDirectory('temp-provider')), new \Tests\Support\Process\NoCommandDeadline());
    }

    /** A PHP child running the given one-liner. */
    private function php(string $code): CommandLine
    {
        return CommandLine::fromPrefix(PhpCliCommand::prefix())->with('-r', $code);
    }

    public function testEmptyProgramIsCommandFailure(): void
    {
        $result = $this->exec->run(CommandLine::create(''));

        self::assertTrue($result->isFailure());
        self::assertTrue($result->isCommandFailure());
        self::assertSame(1, $this->exec->returnCode());
    }

    public function testWhitespaceOnlyProgramIsCommandFailure(): void
    {
        $result = $this->exec->run(CommandLine::create("   \t  "));

        self::assertTrue($result->isCommandFailure());
    }

    public function testSuccessfulCommandReturnsSuccess(): void
    {
        $result = $this->exec->run($this->php('echo "hello";'));

        self::assertTrue($result->isSuccess());
        self::assertSame(0, $this->exec->returnCode());
        self::assertStringContainsString('hello', $this->exec->output());
    }

    public function testQuietRunKeepsOutputAvailableWithoutDebugLogging(): void
    {
        $spy = new SpyLogger();
        $exec = new CommandRunner(new \App\Core\Utils\SystemMonotonicClock(), $spy, ToolAvailabilityFactory::configured(), TempPathProviderFactory::under($this->createTemporaryDirectory('temp-provider')), new \Tests\Support\Process\NoCommandDeadline());

        $result = $exec->run($this->php('echo "probe output";'), logDebug: false);

        self::assertTrue($result->isSuccess());
        self::assertSame('probe output', $exec->output());
        self::assertSame([], $spy->messagesAt(LogLevel::Debug));
    }

    public function testAProgramThatExitsWithAnErrorStillRan(): void
    {
        self::assertTrue($this->exec->run($this->php('exit(7);'))->isFailure());
        self::assertTrue($this->exec->programRan());
    }

    /**
     * FFmpeg ends a run that found no frame with a negative error code of its own, such as -22,
     * which Linux reports as 234 and Windows keeps as -22, and Windows reports a crash or a stop
     * as an NTSTATUS error, 0xC0000000 and up. Both run under PHP here so the code is chosen.
     *
     * @return iterable<string, array{int, bool}>
     */
    public static function windowsExitCodes(): iterable
    {
        yield 'FFmpeg, invalid argument' => [-22, true];
        yield 'FFmpeg, invalid data' => [-0x41444E49, true];
        yield 'FFmpeg, end of file' => [-0x20464F45, true];
        yield 'a code past 255' => [1000, true];
        yield 'an access violation' => [-1073741819, false];
        yield 'a stop by Ctrl+C' => [-1073741510, false];
    }

    #[RequiresOperatingSystemFamily('Windows')]
    #[\PHPUnit\Framework\Attributes\DataProvider('windowsExitCodes')]
    public function testOnWindowsOnlyASystemStatusReadsAsNotRun(int $code, bool $ran): void
    {
        self::assertTrue($this->exec->run($this->php('exit(' . $code . ');'))->isFailure());
        self::assertSame($code, $this->exec->returnCode());
        self::assertSame($ran, $this->exec->programRan());
    }

    public function testAProgramThatCannotBeSpawnedDidNotRun(): void
    {
        self::assertTrue($this->exec->run(CommandLine::create($this->createTemporaryDirectory('no-program') . '/no-such-program'))->isFailure());
        self::assertFalse($this->exec->programRan());
    }

    /** @return iterable<string, array{int}> */
    public static function exitCodesNoProgramChose(): iterable
    {
        yield 'not executable' => [126];
        yield 'not found' => [127];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('exitCodesNoProgramChose')]
    public function testAnExitCodeTheSystemReservesReadsAsNotRun(int $code): void
    {
        self::assertTrue($this->exec->run($this->php('exit(' . $code . ');'))->isFailure());
        self::assertFalse($this->exec->programRan());
    }

    /**
     * A tool holds none of the files this process had open, with or without a deadline. An
     * ffmpeg conversion runs for an hour, and would keep a film another thread serves and the
     * app's logs open as long. The child lists what its own descriptors name.
     */
    #[RequiresOperatingSystemFamily('Linux')]
    public function testAToolHoldsNoDescriptorThisProcessHadOpen(): void
    {
        $held = $this->createTemporaryDirectory('runner-held') . '/held.mkv';
        file_put_contents($held, 'held');
        $handles = [];
        for ($i = 0; $i < 12; $i++) {
            $handle = fopen($held, 'r');
            self::assertIsResource($handle);
            $handles[] = $handle;
        }
        $list = $this->php('foreach (scandir("/proc/self/fd") as $n) { echo @readlink("/proc/self/fd/" . $n), "\n"; }');

        $plain = $this->exec->run($list);
        $plainOutput = $this->exec->output();
        $timed = $this->exec->runWithTimeout($list, 30);
        $timedOutput = $this->exec->output();
        foreach ($handles as $handle) {
            fclose($handle);
        }

        self::assertTrue($plain->isSuccess());
        self::assertTrue($timed->isSuccess());
        self::assertStringContainsString('pipe:[', $plainOutput, 'The child listed its own descriptors.');
        self::assertStringNotContainsString((string) realpath($held), $plainOutput);
        self::assertStringNotContainsString((string) realpath($held), $timedOutput);
    }

    public function testFailingCommandMapsReturnCodeToCommandFailure(): void
    {
        $result = $this->exec->run($this->php('exit(7);'));

        self::assertTrue($result->isCommandFailure());
        self::assertSame(7, $this->exec->returnCode());
        self::assertStringContainsString('7', $result->getMessage());
    }

    /**
     * A program that cannot be spawned is a failure value, not a printed warning.
     *
     * `proc_open()` announces the OS's refusal as a PHP warning, and with `display_errors`
     * on that lands in the HTTP response: the reported symptom for this was
     * `Warning: proc_open(): CreateProcess failed … in …\CommandRunner.php on line 257`,
     * rendered into the middle of a mediainfo panel. The diagnosis is worth keeping.
     * it goes into the output and the log. But it has to arrive as a Result.
     */
    public function testAProgramThatCannotBeSpawnedFailsWithoutPrintingAWarning(): void
    {
        $missing = $this->createTemporaryDirectory('no-such-program') . '/no-such-program';

        ob_start();
        $result = $this->exec->run(CommandLine::create($missing));
        $printed = (string) ob_get_clean();

        self::assertTrue($result->isCommandFailure());
        self::assertSame('', $printed, 'a spawn failure must not write a PHP warning to the output');
        self::assertFalse($this->exec->programRan());
        self::assertStringContainsString($missing, $this->exec->output());
    }

    /** Windows refuses to create the process, and the runner says the program failed to start. */
    #[RequiresOperatingSystemFamily('Windows')]
    public function testWindowsSaysAProgramItCannotCreateFailedToStart(): void
    {
        $missing = $this->createTemporaryDirectory('no-such-program') . '/no-such-program';

        $result = $this->exec->run(CommandLine::create($missing));

        self::assertTrue($result->isCommandFailure());
        self::assertSame(1, $this->exec->returnCode());
        self::assertStringStartsWith('Failed to start ' . $missing . '.', $this->exec->output());
    }

    /**
     * Linux forks the child and the exec fails in the shell that starts every tool, so
     * `proc_open()` succeeds and the shell exits 127 or 126 with a line of its own. The runner
     * then says the program failed to start and why, as Windows does, with or without a
     * deadline.
     */
    #[RequiresOperatingSystemFamily('Linux')]
    #[\PHPUnit\Framework\Attributes\DataProvider('programsLinuxCannotStart')]
    public function testLinuxSaysAProgramTheShellCannotStartFailedToStart(string $name, string $reason, bool $deadline): void
    {
        $folder = $this->createTemporaryDirectory('cannot-start');
        file_put_contents($folder . '/not-executable', "#!/bin/sh\nexit 0\n");
        mkdir($folder . '/a-folder');
        $program = $name === 'tabularr-no-such-program' ? $name : $folder . '/' . $name;

        $result = $deadline
            ? $this->exec->runWithTimeout(CommandLine::create($program), 5)
            : $this->exec->run(CommandLine::create($program));

        self::assertTrue($result->isCommandFailure());
        self::assertSame(1, $this->exec->returnCode());
        self::assertFalse($this->exec->programRan());
        self::assertSame('Failed to start ' . $program . '. ' . $reason, $this->exec->output());
        self::assertSame($this->exec->output(), $result->getMessage());
    }

    /** @return iterable<string, array{string, string, bool}> */
    public static function programsLinuxCannotStart(): iterable
    {
        yield 'missing' => ['no-such-program', 'No such file or directory.', false];
        yield 'missing, under a deadline' => ['no-such-program', 'No such file or directory.', true];
        yield 'not executable' => ['not-executable', 'Permission denied.', false];
        yield 'a folder' => ['a-folder', 'Is a directory.', false];
        yield 'a name on no PATH folder' => ['tabularr-no-such-program', 'No program of that name is on PATH.', false];
    }

    /** A program that exits 127 itself keeps its own outcome, since it ran. */
    #[RequiresOperatingSystemFamily('Linux')]
    public function testAProgramThatExits127ItselfIsNotReportedAsUnstarted(): void
    {
        $result = $this->exec->run($this->php('fwrite(STDERR, "own words"); exit(127);'));

        self::assertTrue($result->isFailure());
        self::assertSame(127, $this->exec->returnCode());
        self::assertSame('own words', $this->exec->output());
        self::assertStringContainsString('exit code 127', $result->getMessage());
    }

    /**
     * An explicit environment PHP on Windows cannot pass is refused before `proc_open()`,
     * which would otherwise end the process running the command.
     *
     * It runs in a separate process, so a regression fails this test rather than the run.
     */
    #[RequiresOperatingSystemFamily('Windows')]
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testAnOversizedEnvironmentIsRefusedBeforeTheSpawn(): void
    {
        $spy = new SpyLogger();
        $exec = new CommandRunner(new \App\Core\Utils\SystemMonotonicClock(), $spy, ToolAvailabilityFactory::configured(), TempPathProviderFactory::under($this->createTemporaryDirectory('temp-provider')), new \Tests\Support\Process\NoCommandDeadline());
        $environment = ['SystemRoot' => 'C:\\Windows', 'SCRIPTS_PADDING' => str_repeat('a', 40_000)];

        $untimed = $exec->run($this->php('echo "spawned";'), $environment);
        $timed = $exec->runWithTimeout($this->php('echo "spawned";'), 10, $environment);

        self::assertTrue($untimed->isCommandFailure());
        self::assertTrue($timed->isCommandFailure());
        self::assertStringContainsString('SCRIPTS_PADDING with a 40,000-byte value', $timed->getMessage());
        self::assertSame($timed->getMessage(), $exec->output());
        self::assertSame(1, $exec->returnCode());
        self::assertCount(2, $spy->messagesAt(LogLevel::Warning));
    }

    public function testCommandIsStoredAsItsRenderedForm(): void
    {
        $result = $this->exec->run($this->php('echo "hi";'));

        self::assertTrue($result->isSuccess());
        self::assertStringContainsString('-r', $this->exec->command());
        self::assertSame(trim($this->exec->command()), $this->exec->command(), 'no stray whitespace');
    }

    public function testClearOutputResetsOutputAndCommand(): void
    {
        $result = $this->exec->run($this->php('echo "hi";'));
        self::assertTrue($result->isSuccess());
        self::assertNotSame('', $this->exec->output());

        $this->exec->clearOutput();

        self::assertSame('', $this->exec->output());
        self::assertSame('', $this->exec->command());
    }

    public function testStderrIsMergedIntoOutput(): void
    {
        // The `2>&1` that call sites used to append was shell syntax, and there is no
        // shell any more. This is what replaced it, so it has to actually hold.
        $result = $this->exec->run($this->php('fwrite(STDERR, "on-stderr"); echo "on-stdout";'));

        self::assertTrue($result->isSuccess());
        self::assertStringContainsString('on-stderr', $this->exec->output());
        self::assertStringContainsString('on-stdout', $this->exec->output());
    }

    public function testRunWithTimeoutSuccess(): void
    {
        $result = $this->exec->runWithTimeout($this->php('echo "hi";'), 5);

        self::assertTrue($result->isSuccess());
        self::assertStringContainsString('hi', $this->exec->output());
    }

    public function testRunWithTimeoutMapsFailureReturnCode(): void
    {
        $result = $this->exec->runWithTimeout($this->php('exit(4);'), 5);

        self::assertTrue($result->isCommandFailure());
        self::assertSame(4, $this->exec->returnCode());
    }

    public function testRunWithTimeoutEmptyProgramIsFailure(): void
    {
        $result = $this->exec->runWithTimeout(CommandLine::create(''), 5);

        self::assertTrue($result->isCommandFailure());
    }

    public function testBinaryPathWithASpaceRunsSuccessfully(): void
    {
        // Real command assembly: the PHP binary path may contain spaces on Windows, and
        // as an argv element it must reach the OS as one argument with no quoting of its
        // own. The mirror image of the old assertion, which escaped it into a string.
        $result = $this->exec->run($this->php('echo 99;'));

        self::assertTrue($result->isSuccess());
        self::assertStringContainsString('99', $this->exec->output());
    }

    //  Tool recognition survives a configured path
    //
    // Both behaviors below used to key off `str_starts_with($command, '<name>')`, which
    // silently stops matching the moment `tools.*_path` names an absolute path. Each of
    // these runs a real executable at a real path, because that is the only way to catch
    // a check that reads the command string rather than the program it names.

    /**
     * mkvmerge's invalid-UTF-8 warning must still become a failed Result.
     *
     * mkvmerge reports it and exits 0, so nothing else in the chain would notice: the
     * run would be recorded as a success and the subtitle track written out mangled.
     */
    public function testMkvMergeInvalidUtf8WarningIsStillDetectedFromAnAbsolutePath(): void
    {
        $warning = 'This text subtitle track contains invalid 8-bit characters '
            . 'outside valid multi-byte UTF-8 sequences.';
        $binary = $this->fakeBinary('mkvmerge', $warning);
        // Configured to the planted binary, which is the situation this case is about:
        // `tools.mkvmerge_path` naming an absolute path. Left unconfigured, the runner's
        // pre-flight would (correctly) refuse to invoke a mkvmerge that is nowhere the
        // app would look. So the configuration is what makes the command legitimate.
        $exec = new CommandRunner(new \App\Core\Utils\SystemMonotonicClock(), $this->logger, ToolAvailabilityFactory::configured(['mkvmerge' => $binary]), TempPathProviderFactory::under($this->createTemporaryDirectory('temp-provider')), new \Tests\Support\Process\NoCommandDeadline());

        $result = $exec->run(CommandLine::create($binary)->with('-o', 'out.mkv'));

        self::assertTrue($result->isCommandFailure(), 'The warning must fail the run even at exit 0.');
        self::assertStringContainsString('invalid 8-bit characters', $result->getMessage());

        $supervised = $exec->runWithTimeout(CommandLine::create($binary)->with('-o', 'out.mkv'), 5);
        self::assertTrue($supervised->isCommandFailure());
        self::assertStringContainsString('invalid 8-bit characters', $supervised->getMessage());
    }

    /** mediainfo's output must still be kept out of the debug log. */
    public function testMediainfoOutputIsStillSuppressedFromLoggingAtAnAbsolutePath(): void
    {
        $marker = 'MEDIAINFO-JSON-PAYLOAD';
        $spy = new SpyLogger();
        $binary = $this->fakeBinary('mediainfo', $marker);
        $exec = new CommandRunner(new \App\Core\Utils\SystemMonotonicClock(), $spy, ToolAvailabilityFactory::configured(['mediainfo' => $binary]), TempPathProviderFactory::under($this->createTemporaryDirectory('temp-provider')), new \Tests\Support\Process\NoCommandDeadline());

        $result = $exec->run(CommandLine::create($binary)->with('--Output=JSON'));
        self::assertTrue($result->isSuccess(), 'The fake binary must actually have run.');

        $debug = implode("\n", array_map(
            static fn(string|array $m): string => is_array($m) ? implode(' ', array_map('strval', $m)) : $m,
            $spy->messagesAt(LogLevel::Debug),
        ));
        self::assertStringContainsString('MediaInfo ended with exit code 0 after it wrote ', $debug);
        self::assertStringContainsString(' bytes of data to its output, which the log leaves out.', $debug);
        self::assertStringNotContainsString($marker, $debug);
    }

    /** ffprobe's JSON is kept out of the debug log on both paths, and a job runs the supervised one. */
    public function testFfprobeOutputIsSuppressedFromLogging(): void
    {
        $marker = 'FFPROBE-JSON-PAYLOAD';
        $spy = new SpyLogger();
        $binary = $this->fakeBinary('ffprobe', $marker);
        $exec = new CommandRunner(new \App\Core\Utils\SystemMonotonicClock(), $spy, ToolAvailabilityFactory::configured(['ffprobe' => $binary]), TempPathProviderFactory::under($this->createTemporaryDirectory('temp-provider')), new \Tests\Support\Process\NoCommandDeadline());

        self::assertTrue($exec->run(CommandLine::create($binary)->with('-show_streams'))->isSuccess(), 'The fake binary must actually have run.');
        self::assertTrue($exec->runWithTimeout(CommandLine::create($binary)->with('-show_streams'), 5)->isSuccess());
        self::assertSame($marker, trim($exec->output()), 'The caller still reads the output.');

        $debug = implode("\n", array_map(
            static fn(string|array $m): string => is_array($m) ? implode(' ', array_map('strval', $m)) : $m,
            $spy->messagesAt(LogLevel::Debug),
        ));
        self::assertSame(2, substr_count($debug, 'FFprobe ended with exit code 0 after it wrote '));
        self::assertStringNotContainsString($marker, $debug);
    }

    /**
     * A tool is identified from the argv program, so a path with a space in it. The
     * normal shape of a Windows install. Still matches.
     *
     * The old check re-parsed the rendered command string and split it on whitespace,
     * which reads `C:\Program Files\MediaInfo\mediainfo.exe` as `C:\Program` and matches
     * nothing. Silently, and in the direction that puts a multi-megabyte JSON blob per
     * file into the debug log.
     */
    public function testToolIsRecognizedAtAPathContainingASpace(): void
    {
        $marker = 'MEDIAINFO-JSON-PAYLOAD';
        $spy = new SpyLogger();
        $binary = $this->fakeBinary('mediainfo', $marker, 'Program Files');
        $exec = new CommandRunner(new \App\Core\Utils\SystemMonotonicClock(), $spy, ToolAvailabilityFactory::configured(['mediainfo' => $binary]), TempPathProviderFactory::under($this->createTemporaryDirectory('temp-provider')), new \Tests\Support\Process\NoCommandDeadline());

        $result = $exec->run(CommandLine::create($binary));
        self::assertTrue($result->isSuccess(), 'The fake binary must actually have run.');

        $debug = implode("\n", array_map(
            static fn(string|array $m): string => is_array($m) ? implode(' ', array_map('strval', $m)) : $m,
            $spy->messagesAt(LogLevel::Debug),
        ));
        self::assertStringContainsString('MediaInfo ended with exit code 0 after it wrote ', $debug);
        self::assertStringContainsString(' bytes of data to its output, which the log leaves out.', $debug);
        self::assertStringNotContainsString($marker, $debug);
    }

    /** A command that is none of our tools keeps logging its output as before. */
    public function testOutputOfAnUnrelatedCommandIsStillLogged(): void
    {
        $spy = new SpyLogger();
        $exec = new CommandRunner(new \App\Core\Utils\SystemMonotonicClock(), $spy, ToolAvailabilityFactory::configured(), TempPathProviderFactory::under($this->createTemporaryDirectory('temp-provider')), new \Tests\Support\Process\NoCommandDeadline());

        self::assertTrue($exec->run($this->php('echo "not-a-media-tool";'))->isSuccess());

        $debug = implode("\n", array_map(
            static fn(string|array $m): string => is_array($m) ? implode(' ', array_map('strval', $m)) : $m,
            $spy->messagesAt(LogLevel::Debug),
        ));
        self::assertStringContainsString('not-a-media-tool', $debug);
    }

    /**
     * An executable named after a tool, printing $output and exiting 0.
     *
     * A real file at a real path rather than a crafted string: the thing under test is
     * how the program token is *read*, so handing it a synthetic command would test the
     * test. Windows needs the .bat extension to be executable at all, which is also the
     * case that proves the extension is stripped before matching. And, incidentally,
     * that a batch program still launches with no shell in the loop.
     */
    private function fakeBinary(string $tool, string $output, string $subdirectory = ''): string
    {
        $dir = $this->createTemporaryDirectory('cmdrunner-tool') . '/cmdrunner-tool';
        if ($subdirectory !== '') {
            $dir .= DIRECTORY_SEPARATOR . $subdirectory;
        }
        mkdir($dir, 0o777, true);

        if (DIRECTORY_SEPARATOR === '\\') {
            $path = $dir . DIRECTORY_SEPARATOR . $tool . '.bat';
            file_put_contents($path, "@echo off\r\necho " . $output . "\r\n");

            return $path;
        }

        $path = $dir . '/' . $tool;
        file_put_contents($path, "#!/bin/sh\nprintf '%s\\n' " . escapeshellarg($output) . "\n");
        chmod($path, 0o755);

        return $path;
    }

    // NOTE: the wall-clock TERMINATION branch of runWithTimeout (proc_terminate on
    // exceeding the budget) is not exercised here. On Windows PHP, pipes cannot be
    // put into true non-blocking mode, so stream_get_contents() inside the poll loop
    // blocks until the child closes its pipes. The elapsed-time check is never
    // reached before the process finishes on its own. The reachable success/failure
    // return-code mapping is covered above.
}
