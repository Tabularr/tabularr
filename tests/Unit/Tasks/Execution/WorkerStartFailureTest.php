<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Execution;

use App\Tasks\Execution\WorkerStartFailure;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * What the task dashboard says when a worker dies before it can report.
 *
 * The first version of this pasted the child's last output line into the job's status
 * cell. `The worker process never started. Last line of the worker bootstrap log:
 * sh: 1: php: not found`. Which asks the person running a library scan to work out what a
 * shell's diagnostic has to do with the scan they just started.
 *
 * The rule these tests hold to is to say it plainly when the failure is recognizable, and keep
 * the raw line when it is not. A confident wrong summary is worse than a technical right one,
 * so the fallback has to stay honest.
 */
final class WorkerStartFailureTest extends TestCase
{
    public function testIndependentMemoryAndCrashSignaturesAreRecognized(): void
    {
        foreach (['Out of memory', 'Cannot allocate memory'] as $line) {
            self::assertStringContainsString('ran out of memory', WorkerStartFailure::explain([$line]));
        }
        foreach (['Parse error: bad syntax', 'Uncaught exception while loading', '[BOOT-ERROR] setup refused'] as $line) {
            self::assertStringContainsString('crashed while starting up', WorkerStartFailure::explain([$line]));
        }
    }

    public function testTheLatestDiagnosticWinsAndIsTrimmed(): void
    {
        $message = WorkerStartFailure::explain(['First refusal', '  Second refusal  ', '#42 {main}']);
        self::assertStringEndsWith('Second refusal', $message);
        self::assertStringNotContainsString('First refusal', $message);
    }

    /** @return list<array{list<string>, string, string}> */
    public static function recognizedFailures(): array
    {
        return [
            [
                ['sh: 1: php: not found'],
                'PHP runtime they need is missing',
                'the Debian .deb case: FrankenPHP bundled, no php on PATH',
            ],
            [
                ['/bin/sh: line 1: php: command not found'],
                'PHP runtime they need is missing',
                "bash spells the same refusal differently",
            ],
            [
                ["'php' is not recognized as an internal or external command,", 'operable program or batch file.'],
                'PHP runtime they need is missing',
                'and cmd.exe differently again — across two lines',
            ],
            [
                ['CreateProcess failed: The system cannot find the file specified.'],
                'PHP runtime they need is missing',
                'the Windows spawn refusal',
            ],
            [
                ['frankenphp: error while loading shared libraries: libz.so.1: cannot open shared object file'],
                'cannot be run',
                'a runtime that is present but unusable is the same problem to whoever fixes it',
            ],
            [
                ['sh: 1: /opt/tabularr/runtime/frankenphp/frankenphp: Permission denied'],
                'not allowed to start a worker process',
                'an install whose binary lost its execute bit',
            ],
            [
                ['PHP Fatal error:  Allowed memory size of 268435456 bytes exhausted (tried to allocate 20480 bytes)'],
                'ran out of memory',
                'memory is recognized ahead of the generic fatal it arrives as',
            ],
            [
                ['PHP Fatal error:  Uncaught Error: Call to undefined function curl_init() in /opt/tabularr/bin/task-worker.php:12'],
                'missing an extension',
                'the bundled-runtime-without-PHPRC trap, also ahead of the generic fatal',
            ],
            [
                ['PHP Warning:  Unable to load dynamic library "sqlite3"'],
                'missing an extension',
                'the same failure before it becomes fatal',
            ],
            [
                ['PHP Fatal error:  Uncaught RuntimeException: config.json is unreadable in /opt/tabularr/src/Config/Config.php:88'],
                'crashed while starting up',
                'a fatal we cannot summarize is named by category',
            ],
        ];
    }

    /** @param list<string> $lines */
    #[DataProvider('recognizedFailures')]
    public function testARecognizedFailureIsSaidPlainly(array $lines, string $expected, string $why): void
    {
        $message = WorkerStartFailure::explain($lines);

        self::assertStringContainsString($expected, $message, $why);
    }

    /**
 * A recognized failure does not also paste the log line at the reader.
 *
 * The two exceptions earn it: a missing extension and an unsummarizable fatal are
 * categories, not causes, and the cause is only in the text.
 */
    public function testAPlainAnswerDropsTheShellDiagnostic(): void
    {
        $message = WorkerStartFailure::explain(['sh: 1: php: not found']);

        self::assertStringNotContainsString('sh: 1', $message);
        self::assertStringNotContainsString('not found', $message);
    }

    /** A fatal keeps its own text. The category alone would not get anyone anywhere. */
    public function testAFatalKeepsTheDetailItIsTheOnlyClueIn(): void
    {
        $message = WorkerStartFailure::explain([
            'PHP Fatal error:  Uncaught RuntimeException: config.json is unreadable in /x.php:88',
        ]);

        self::assertStringContainsString('config.json is unreadable', $message);
    }

    /**
 * Anything unrecognized is handed over verbatim.
 *
 * This is the half that keeps the rest honest: the plain sentences above are only
 * safe to write because a failure that does not match one of them is not forced into
 * the nearest fit.
 */
    public function testAnUnrecognizedFailureKeepsItsRawLine(): void
    {
        $message = WorkerStartFailure::explain(['segfault at 0x0 ip 00007f in libgarbage.so']);

        self::assertStringContainsString('segfault at 0x0 ip 00007f in libgarbage.so', $message);
    }

    /**
     * A boot error followed by its stack trace names the error, not the trace's closing
     * `#42 {main}`, which is what a job on the live server once reported.
     */
    public function testABootErrorWithATraceNamesTheErrorRatherThanTheLastFrame(): void
    {
        $message = WorkerStartFailure::explain([
            '[ERROR] 2026-09-22 04:39:27.123 -07:00 [task-worker]: [BOOT-ERROR] App\Tasks\Contracts\Task::__construct(): Argument #3 ($writesFiles) not passed :: /app/src/Tasks/Contracts/Task.php:28',
            '#0 /app/src/Tasks/User/FindSonarrOrphanedFiles.php(30): App\Tasks\Contracts\Task->__construct()',
            '#41 /app/bin/task-worker.php(52): cli_boot()',
            '#42 {main}',
        ]);

        self::assertSame(
            'The task could not start: its worker crashed while starting up. Details: '
            . 'App\Tasks\Contracts\Task::__construct(): Argument #3 ($writesFiles) not passed :: /app/src/Tasks/Contracts/Task.php:28',
            $message,
        );
    }

    /**
     * A warning the worker logged while it ran is not why it stopped. This is the shape the
     * live history held, with the log prefix pasted into the row.
     */
    public function testAWarningAloneIsNotReportedAsTheFailure(): void
    {
        $message = WorkerStartFailure::explain([
            '[WARNING] 2026-10-17 06:00:12.045 +00:00 [task-worker]: Library path does not exist: '
            . '/srv/library/media/Videos. The folder does not exist. The deepest part of that path that does '
            . 'exist is /, so everything below that is missing. That is usually a drive or network share that '
            . 'is not mounted here.',
        ]);

        self::assertStringStartsWith(
            'The task could not start, and its worker reported no error. Its last warning was: '
            . 'Library path does not exist: /srv/library/media/Videos.',
            $message,
        );
        self::assertStringNotContainsString('[WARNING]', $message);
        self::assertStringNotContainsString('2026-10-17', $message);
        self::assertStringNotContainsString('[task-worker]', $message);
        self::assertLessThanOrEqual(400, mb_strlen($message));
    }

    /** The other live shape: a trace too long for the tail, so only its last frame was left. */
    public function testOnlyStackFramesAreReportedAsACrashWithNoDetail(): void
    {
        self::assertSame(
            'The task could not start: its worker crashed while starting up.',
            WorkerStartFailure::explain(['#42 {main}']),
        );
        self::assertSame(
            'The task could not start: its worker crashed while starting up.',
            WorkerStartFailure::explain(['#40 /app/bin/_cli_bootstrap.php(88): boot()', '#41 {main}', 'thrown in /app/x.php on line 3']),
        );
    }

    /** Warnings logged before a boot error neither name the failure nor reach the detail. */
    public function testWarningsThatPrecedeABootErrorAreSkipped(): void
    {
        $message = WorkerStartFailure::explain([
            '[WARNING] 2026-10-17 06:00:12.045 +00:00 [task-worker]: Library path does not exist: /media/Videos.',
            '[NOTICE] 2026-10-17 06:00:12.050 +00:00 [task-worker]: Queue is empty.',
            '[ERROR] 2026-10-17 06:00:12.051 +00:00 [task-worker]: [BOOT-ERROR] Container build failed :: /app/src/Kernel/Bootstrap.php:40',
            '#0 /app/bin/task-worker.php(52): cli_boot()',
            '#1 {main}',
        ]);

        self::assertSame(
            'The task could not start: its worker crashed while starting up. Details: '
            . 'Container build failed :: /app/src/Kernel/Bootstrap.php:40',
            $message,
        );
    }

    /** A warning that reads like a recognized failure does not pick the plain sentence. */
    public function testAWarningDoesNotChooseTheExplanation(): void
    {
        $message = WorkerStartFailure::explain([
            '[WARNING] 2026-10-17 06:00:12.045 +00:00 [task-worker]: Library path is not readable: Permission denied',
            'segfault at 0x0 ip 00007f in libgarbage.so',
        ]);

        self::assertSame('The task could not start. Its worker reported: segfault at 0x0 ip 00007f in libgarbage.so', $message);
    }

    /** PHP warnings around a fatal, before it or at shutdown after it, give way to the fatal's line. */
    public function testPhpWarningsAroundAFatalArePassedOver(): void
    {
        $message = WorkerStartFailure::explain([
            'PHP Warning:  Module "sqlite3" is already loaded in Unknown on line 0',
            'PHP Fatal error:  Uncaught RuntimeException: config.json is unreadable in /x.php:88',
            'Stack trace:',
            '#0 {main}',
            'thrown in /x.php on line 88',
            'PHP Warning:  Unknown: Failed to write session data in Unknown on line 0',
        ]);

        self::assertSame(
            'The task could not start: its worker crashed while starting up. Details: '
            . 'PHP Fatal error:  Uncaught RuntimeException: config.json is unreadable in /x.php:88',
            $message,
        );
    }

    /** Every error line loses its log prefix, including one written with the fallback timestamp. */
    public function testAnErrorLineLosesItsLogPrefix(): void
    {
        self::assertSame(
            'The task could not start. Its worker reported: The queue database is locked.',
            WorkerStartFailure::explain(['[ERROR] 2026-10-17 06:00:12.045 +00:00 [task-worker]: The queue database is locked.']),
        );
        self::assertSame(
            'The task could not start. Its worker reported: The queue database is locked.',
            WorkerStartFailure::explain(['[ERROR] 2026-10-17 06:00:12 [task-worker]: The queue database is locked.']),
        );
    }

    /** A worker that wrote nothing at all still gets a sentence rather than an empty cell. */
    public function testSilenceIsReportedAsSilence(): void
    {
        $message = WorkerStartFailure::explain([]);

        self::assertStringContainsString('without reporting anything', $message);
        self::assertStringNotContainsString('reported:', $message);
    }

    /**
 * Nothing here reaches the dashboard as a wall of text.
 *
 * @param list<string> $lines
 */
    #[DataProvider('recognizedFailures')]
    public function testEveryMessageFitsAStatusCell(array $lines, string $expected, string $why): void
    {
        self::assertLessThanOrEqual(400, mb_strlen(WorkerStartFailure::explain($lines)), $why);
    }
}
