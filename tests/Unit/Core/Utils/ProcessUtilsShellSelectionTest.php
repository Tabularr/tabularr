<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Utils;

use App\Core\Platform\HostPlatform;
use App\Core\Utils\ProcessUtils;
use PHPUnit\Framework\TestCase;

/**
 * Which shell the descriptor cleanup is composed for. Pinned on both answers.
 *
 * Why this file exists at all
 *
 * {@see ProcessUtilsTest} is thorough about what each prologue *does*: it runs them under
 * real `bash`, `sh` and `dash` and asserts which descriptors survive, including the
 * 2026-08-24 outage reproduced as "dash starts nothing at all". What it cannot ask is
 * which of the two {@see ProcessUtils::shellWithFdCleanup()} chooses, because that
 * choice is made by a probe this host answers one way for ever:
 *
 *  - `bashPath()` short-circuits to `''` on Windows without probing anything, so every
 *    test run on this development box composes the `sh` fallback;
 *  - every deployment. Debian, the Docker image, Fedora, Rocky. Has bash and composes
 *    the other one;
 *  - and the answer memoizes into a `private static`, so even a test that could arrange a
 *    PATH gets whatever the first call in the process decided.
 *
 * So the branch that runs in production is the one no assertion here could reach, over the
 * pair of prologues whose difference is a live outage. {@see ProcessUtils::shellWithFdCleanupUnder()}
 * takes the path as an argument for exactly that reason, and both compositions are pinned
 * below.
 */
final class ProcessUtilsShellSelectionTest extends TestCase
{
    private const string BASH_GLOB = '/proc/self/fd/[0-9]*';
    private const string POSIX_GLOB = '/proc/self/fd/[3-9]';

    /**
     *  With bash present. Every supported deployment. The invocation runs bash and
     * carries the complete prologue, the one that can name a multi-digit descriptor.
     *
     * The interpreter and the prologue have to move together: bash with the reduced loop
     * silently leaves descriptor 17 open (the session-lock outage), and `sh` with the
     * complete loop starts no child at all (the dash outage). There is no safe mismatch,
     * which is why both halves are asserted in the same test.
     */
    public function testWithBashPresentTheCompletePrologueRunsUnderBash(): void
    {
        $composed = ProcessUtils::shellWithFdCleanupUnder('run-me', '/usr/bin/bash');

        self::assertStringStartsWith('/usr/bin/bash -c ', $composed, 'the probed bash is the interpreter');
        self::assertStringContainsString(self::BASH_GLOB, $composed, 'and the complete loop with it');
        self::assertStringNotContainsString(self::POSIX_GLOB, $composed, 'never the reduced one');
        self::assertStringContainsString('run-me', $composed);
    }

    /**
     *  With no bash, the fallback runs `sh` and carries the reduced prologue. Partial
     * cleanup a POSIX shell survives beats total cleanup that kills the spawn.
     */
    public function testWithNoBashTheReducedPrologueRunsUnderSh(): void
    {
        $composed = ProcessUtils::shellWithFdCleanupUnder('run-me', '');

        self::assertStringStartsWith('sh -c ', $composed);
        self::assertStringContainsString(self::POSIX_GLOB, $composed);
        self::assertStringNotContainsString(
            self::BASH_GLOB,
            $composed,
            'a multi-digit descriptor named under dash exits the shell before exec',
        );
    }

    /**
     *  A bash path with a space in it is quoted for POSIX. Single quotes. Rather
     * than for the host. `escapeshellarg()` on Windows produces double quotes, inside
     * which a POSIX shell goes on expanding `$` and backticks, and this string is always
     * read by a POSIX shell however it was composed. Nothing here ever runs on Windows;
     * the test that fences it does.
     *
     * The quoting is applied only where it is needed, so an ordinary path stays bare.
     * Both directions are asserted, because "quote everything" and "quote nothing" are
     * each one edit away, and only one of them is visible on a path without a space.
     */
    public function testABashPathWithASpaceIsQuotedForThePosixShellThatWillReadIt(): void
    {
        $spaced = ProcessUtils::shellWithFdCleanupUnder('run-me', '/opt/my tools/bash');
        self::assertStringStartsWith("'/opt/my tools/bash' -c ", $spaced, "single quotes: the shell's convention");
        self::assertStringNotContainsString('"/opt/my tools/bash"', $spaced, "never the host's");

        $plain = ProcessUtils::shellWithFdCleanupUnder('run-me', '/usr/bin/bash');
        self::assertStringStartsWith('/usr/bin/bash -c ', $plain, 'and a path needing no quoting keeps none');
    }

    /**
     * The script is inside the quoted argument, not beside it. A script that escaped the
     * quoting would be parsed by the *outer* shell, where its `&&` and `$(…)` are syntax.
     */
    public function testTheScriptTravelsInsideTheQuotedArgumentUnderEitherShell(): void
    {
        foreach (['/usr/bin/bash', ''] as $bashPath) {
            $composed = ProcessUtils::shellWithFdCleanupUnder("echo 'a b' && date", $bashPath);

            self::assertStringEndsWith("'", $composed, 'the whole script is one quoted argument');
            self::assertStringContainsString("echo ", $composed);
        }
    }

    //  detachedShellCommand: the same choice, one layer up

    /**
     *  The detached spawn keeps the three properties its docblock names, under both
     * shells: the cleanup runs first, `exec` replaces the cleanup shell so `$!` is the
     * real process's pid, and the redirections apply to the cleanup shell so 0/1/2 are
     * already pointed at the log before the loop skips them.
     *
     * The pid is the one worth stating twice: without `exec`, `$!` names a shell that is
     * about to disappear, the lease row records it, and every later liveness check reads a
     * dead pid. A wrong answer nothing detects.
     */
    public function testTheDetachedSpawnKeepsItsShapeUnderEitherShell(): void
    {
        foreach (['/usr/bin/bash' => self::BASH_GLOB, '' => self::POSIX_GLOB] as $bashPath => $glob) {
            $composed = ProcessUtils::detachedShellCommandUnder(
                '/usr/bin/php /srv/app/bin/background-runner.php',
                '/srv/data/logs/runner.log',
                (string) $bashPath,
            );

            self::assertStringContainsString($glob, $composed, 'the right prologue for the right shell');
            self::assertLessThan(
                strpos($composed, 'exec '),
                strpos($composed, $glob),
                'the cleanup must run before the command exists',
            );
            self::assertStringContainsString(
                'done; exec /usr/bin/php',
                $composed,
                'the command follows the cleanup with no assignment, because the environment travels outside the command line',
            );
            self::assertStringContainsString(
                "'/srv/data/logs/my runner.log'",
                ProcessUtils::detachedShellCommandUnder('/bin/true', '/srv/data/logs/my runner.log', (string) $bashPath),
                'a log path with a space is quoted, or the redirection takes only its first word',
            );
            self::assertStringEndsWith(
                ' < /dev/null >> /srv/data/logs/runner.log 2>&1 & echo $!',
                $composed,
                'stdin closed, output APPENDED (not truncated), backgrounded, and the pid reported',
            );
        }
    }

    /**
     * A spawn that asks for a session of its own starts with `setsid` on Linux and with the
     * system perl's setsid on a Mac, before the cleanup shell, so the child leaves its
     * starter's session before anything of it runs. A Linux host without `setsid` and a spawn
     * that does not ask get no prefix, and the composition after the prefix is the same.
     */
    public function testASpawnThatAsksForItsOwnSessionStartsWithSetsid(): void
    {
        $command = '/usr/bin/php /srv/app/bin/task-worker.php 7';
        $plain = ProcessUtils::detachedShellCommandUnder($command, '/srv/w.log', '/usr/bin/bash', HostPlatform::Linux);
        $own = ProcessUtils::detachedShellCommandUnder(
            $command,
            '/srv/w.log',
            '/usr/bin/bash',
            HostPlatform::Linux,
            setsidPath: '/usr/bin/setsid',
            ownSession: true,
        );
        self::assertSame('/usr/bin/setsid ' . $plain, $own);
        self::assertStringStartsWith('/usr/bin/bash -c ', $plain, 'a spawn that does not ask keeps the starter\'s session');

        self::assertSame($plain, ProcessUtils::detachedShellCommandUnder(
            $command,
            '/srv/w.log',
            '/usr/bin/bash',
            HostPlatform::Linux,
            setsidPath: '',
            ownSession: true,
        ), 'a Linux host without setsid gets no prefix, so the spawn still starts');

        $mac = ProcessUtils::detachedShellCommandUnder('/opt/php task-worker.php 7', '/tmp/w.log', '/bin/bash', HostPlatform::MacOs, ownSession: true);
        self::assertStringStartsWith("/usr/bin/perl -MPOSIX -e 'setsid; exec { \$ARGV[0] } @ARGV; exit 127' /bin/bash -c ", $mac);
        self::assertStringEndsWith(' & echo $!', $mac);

        self::assertSame('', ProcessUtils::ownSessionPrefix(HostPlatform::Windows, '/usr/bin/setsid'));
    }

    /**
     * `shellWithFdCleanup()` and `detachedShellCommand()` resolve bash once and agree.
     * Two probes would be two answers on a host where PATH changes mid-process, and the
     * launcher would compose a prologue for one shell and run it under the other.
     */
    public function testTheTwoPublicEntryPointsAgreeOnWhichShellThisHostHas(): void
    {
        $direct = ProcessUtils::shellWithFdCleanup('exec /bin/true');
        $detached = ProcessUtils::detachedShellCommand('/bin/true', '/tmp/x.log');

        $glob = str_contains($direct, self::BASH_GLOB) ? self::BASH_GLOB : self::POSIX_GLOB;
        self::assertStringContainsString($glob, $detached, 'both must pick the same shell on this host');
    }

    /**
     * And the public entry points really are public. They are called from
     * {@see \App\Web\Controllers\FileSubtitleController} and the POSIX launchers, so a
     * narrowed visibility is a fatal error in production and must be a failure here.
     */
    public function testBothEntryPointsAreCallableFromOutsideTheClass(): void
    {
        self::assertNotSame('', ProcessUtils::shellWithFdCleanup('exec /bin/true'));
        self::assertNotSame('', ProcessUtils::detachedShellCommand('/bin/true', '/tmp/x.log'));
        self::assertNotSame('', ProcessUtils::shellWithFdCleanupUnder('exec /bin/true', ''));
        self::assertNotSame('', ProcessUtils::detachedShellCommandUnder('/bin/true', '/tmp/x.log', ''));
    }
}
