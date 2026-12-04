<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Process;

use App\Config\SettingsRegistry;
use App\Core\Platform\HostPlatform;
use App\Core\Process\PosixTimeout;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The deadline prefix and its verdict: GNU `timeout -k` on Linux and the `perl` watchdog on
 * every Mac, because macOS 15 has no `timeout`.
 *
 * The watchdog's statuses are checked by running it where `/usr/bin/perl` and `/bin/sh`
 * exist, which is every Mac and Linux host and not this suite's Windows runs. Each run reads
 * the command's output to its end, as `exec()` does, so a process left holding the pipe
 * shows as time spent.
 */
final class PosixTimeoutTest extends TestCase
{
    /** GNU `timeout -k` sends KILL after the same grace as the Mac watchdog. */
    public function testLinuxRunsGnuTimeoutWithTheKillGrace(): void
    {
        self::assertSame(
            'timeout -k ' . SettingsRegistry::POSIX_TIMEOUT_KILL_GRACE_SECONDS . ' 30 ',
            PosixTimeout::prefix(HostPlatform::Linux, 30),
        );
    }

    /** @return iterable<string, array{HostPlatform, int, float, bool}> */
    public static function verdicts(): iterable
    {
        yield 'Linux, TERM at the deadline' => [HostPlatform::Linux, 124, 3.0, true];
        yield 'Linux, KILL after the grace through dash' => [HostPlatform::Linux, 137, 8.0, true];
        yield 'Linux, KILL after the grace through bash' => [HostPlatform::Linux, 9, 8.0, true];
        yield 'Linux, the OOM killer through dash' => [HostPlatform::Linux, 137, 0.1, false];
        yield 'Linux, the OOM killer through bash' => [HostPlatform::Linux, 9, 0.1, false];
        yield 'Linux, a tool that exits 124 itself' => [HostPlatform::Linux, 124, 0.0, false];
        yield 'Linux, a hair short of the deadline' => [HostPlatform::Linux, 124, 2.999, false];
        yield 'Linux, the tool failed after the deadline' => [HostPlatform::Linux, 1, 9.0, false];
        yield 'Linux, killed by TERM from elsewhere' => [HostPlatform::Linux, 143, 9.0, false];
        yield 'Mac, the watchdog after TERM or KILL' => [HostPlatform::MacOs, 124, 3.0, true];
        yield 'Mac, KILL from elsewhere' => [HostPlatform::MacOs, 137, 9.0, false];
        yield 'Mac, a raw KILL from elsewhere' => [HostPlatform::MacOs, 9, 9.0, false];
        yield 'Windows, the PowerShell watchdog' => [HostPlatform::Windows, 124, 3.0, true];
        yield 'Windows, 137 is the tool' => [HostPlatform::Windows, 137, 9.0, false];
        yield 'any other POSIX host runs GNU timeout' => [HostPlatform::Other, 137, 8.0, true];
    }

    /** Each host's deadline statuses count only once the run has lasted the 3 s deadline. */
    #[DataProvider('verdicts')]
    public function testTimedOutJudgesEachHostsStatusesAndTheTimeTaken(HostPlatform $platform, int $exitCode, float $seconds, bool $expected): void
    {
        self::assertSame($expected, PosixTimeout::timedOut($platform, $exitCode, $seconds, 3));
    }

    /** @return iterable<string, array{HostPlatform, int, float, bool}> */
    public static function earlyKills(): iterable
    {
        yield 'the OOM killer through dash' => [HostPlatform::Linux, 137, 0.1, true];
        yield 'the OOM killer through bash' => [HostPlatform::Linux, 9, 0.1, true];
        yield 'a deadline, which is no early kill' => [HostPlatform::Linux, 137, 8.0, false];
        yield 'a failure, which is no kill' => [HostPlatform::Linux, 1, 0.1, false];
        yield 'a Mac takes only 124' => [HostPlatform::MacOs, 137, 0.1, false];
    }

    #[DataProvider('earlyKills')]
    public function testKilledEarlyIsADeadlinesStatusBeforeTheDeadline(HostPlatform $platform, int $exitCode, float $seconds, bool $expected): void
    {
        self::assertSame($expected, PosixTimeout::killedEarly($platform, $exitCode, $seconds, 3));
    }

    /** A batch's shell tests what {@see PosixTimeout::timedOut()} does: the statuses and the time. */
    public function testTheShellFormTestsTheStatusesAndTheWholeSecondsElapsed(): void
    {
        self::assertSame(
            'started=$(date +%s); timeout -k 5 45 tool 2>/dev/null; case $? in 124|137) [ $(($(date +%s) - $started)) -ge 45 ] && echo hit;; esac',
            PosixTimeout::shellOnTimeout(HostPlatform::Linux, 45, 'tool 2>/dev/null', 'echo hit'),
        );
        self::assertStringContainsString(
            '; case $? in 124) [ $(($(date +%s) - $started)) -ge 45 ] && echo hit;; esac',
            PosixTimeout::shellOnTimeout(HostPlatform::MacOs, 45, 'tool', 'echo hit'),
        );
    }

    /** @return iterable<string, array{string, list<string>}> */
    public static function shellRuns(): iterable
    {
        yield 'the deadline' => ['sleep 5', ['hit']];
        yield 'a KILL from elsewhere' => ["sh -c 'kill -KILL \$\$'", []];
        yield 'a tool that exits 124' => ["sh -c 'exit 124'", []];
        yield 'a tool that exits 137' => ["sh -c 'exit 137'", []];
        yield 'a failure' => ["sh -c 'exit 1'", []];
    }

    /** @param list<string> $expected */
    #[DataProvider('shellRuns')]
    public function testTheShellFormRunsItsActionOnlyForTheDeadline(string $command, array $expected): void
    {
        if (!is_file('/bin/sh') || shell_exec('command -v timeout') === null) {
            self::markTestSkipped('The shell form runs on a host with /bin/sh and GNU timeout.');
        }

        exec(PosixTimeout::shellOnTimeout(HostPlatform::Linux, 1, $command . ' 2>/dev/null', 'echo hit'), $output);

        self::assertSame($expected, $output);
    }

    public function testEveryMacRunsThePerlWatchdog(): void
    {
        $prefix = PosixTimeout::prefix(HostPlatform::MacOs, 30);

        self::assertStringStartsWith("/usr/bin/perl -e '", $prefix);
        self::assertStringEndsWith("' 30 ", $prefix);
        self::assertSame(2, substr_count($prefix, "'"), 'One pair of quotes holds the whole watchdog');
        self::assertStringContainsString('exit 124', $prefix);
        self::assertStringContainsString('alarm ' . SettingsRegistry::POSIX_TIMEOUT_KILL_GRACE_SECONDS . ' ', $prefix);
    }

    /** @return iterable<string, array{string, int}> */
    public static function commands(): iterable
    {
        yield 'deadline hit' => ['sleep 5', PosixTimeout::TIMED_OUT_EXIT_CODE];
        yield 'own status' => ["sh -c 'exit 3'", 3];
        yield 'success' => ['true', 0];
        yield 'missing tool' => ['/nonexistent/tool 2>/dev/null', 127];
        yield 'not a program' => ['/ 2>/dev/null', 126];
        yield 'killed by a signal' => ["sh -c 'kill -KILL \$\$'", 137];
    }

    #[DataProvider('commands')]
    public function testTheWatchdogExitsAsGnuTimeoutDoes(string $command, int $expected): void
    {
        self::requirePerl();

        exec(PosixTimeout::prefix(HostPlatform::MacOs, 1) . $command, $output, $status);

        self::assertSame($expected, $status);
    }

    public function testTheWatchdogPassesTheCommandsOutputThrough(): void
    {
        self::requirePerl();

        exec(PosixTimeout::prefix(HostPlatform::MacOs, 5) . "printf 'a b\\n'", $output, $status);

        self::assertSame(['a b'], $output);
        self::assertSame(0, $status);
    }

    /** A command that ignores TERM is killed once the grace has passed, where it hung before. */
    public function testACommandThatIgnoresTermEndsAfterTheGrace(): void
    {
        self::requirePerl();

        $started = microtime(true);
        exec(PosixTimeout::prefix(HostPlatform::MacOs, 1) . "/usr/bin/perl -e '\$SIG{TERM} = q(IGNORE); sleep 30'", $output, $status);
        $elapsed = microtime(true) - $started;

        self::assertSame(PosixTimeout::TIMED_OUT_EXIT_CODE, $status);
        self::assertLessThan(1 + SettingsRegistry::POSIX_TIMEOUT_KILL_GRACE_SECONDS + 3, $elapsed);
    }

    /** A child the command started is in the killed group, so it cannot hold the output open. */
    public function testTheDeadlineReachesTheCommandsChildren(): void
    {
        self::requirePerl();

        $started = microtime(true);
        exec(PosixTimeout::prefix(HostPlatform::MacOs, 1) . "sh -c 'sleep 30 & sleep 31'", $output, $status);
        $elapsed = microtime(true) - $started;

        self::assertSame(PosixTimeout::TIMED_OUT_EXIT_CODE, $status);
        self::assertLessThan(4, $elapsed);
    }

    /** The batch shape: an outer deadline over `sh` that runs a watchdog of its own per file. */
    public function testAnInnerWatchdogOutlivesTheOuterDeadlineAndEndsItsCommand(): void
    {
        self::requirePerl();

        $inner = PosixTimeout::prefix(HostPlatform::MacOs, 1) . "/usr/bin/perl -e '\$SIG{TERM} = q(IGNORE); \$| = 1; print qq(started\\n); sleep 30'";
        $started = microtime(true);
        exec(PosixTimeout::prefix(HostPlatform::MacOs, 2) . 'sh -c ' . self::shellQuote($inner . '; echo after'), $output, $status);
        $elapsed = microtime(true) - $started;

        self::assertSame(PosixTimeout::TIMED_OUT_EXIT_CODE, $status);
        self::assertSame(['started'], $output);
        self::assertLessThan(1 + SettingsRegistry::POSIX_TIMEOUT_KILL_GRACE_SECONDS + 3, $elapsed);
    }

    /** TERM sent to the watchdog alone reaches the command, as GNU timeout forwards it. */
    public function testTermSentToTheWatchdogReachesTheCommand(): void
    {
        self::requirePerl();

        $started = microtime(true);
        exec('sh -c ' . self::shellQuote(PosixTimeout::prefix(HostPlatform::MacOs, 30) . 'sleep 20 & sleep 1; kill -TERM $!; wait $!; echo $?'), $output, $status);
        $elapsed = microtime(true) - $started;

        self::assertSame(['143'], $output);
        self::assertLessThan(5, $elapsed);
    }

    private static function requirePerl(): void
    {
        if (!is_file('/usr/bin/perl') || !is_file('/bin/sh')) {
            self::markTestSkipped('The watchdog runs on a host with /usr/bin/perl and /bin/sh.');
        }
    }

    /** POSIX single quoting, which `escapeshellarg()` gives only on a POSIX host. */
    private static function shellQuote(string $word): string
    {
        return "'" . str_replace("'", "'\\''", $word) . "'";
    }
}
