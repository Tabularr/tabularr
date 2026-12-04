<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Diagnostics;

use App\Core\Diagnostics\AppProcessCommandLine;
use PHPUnit\Framework\TestCase;

/**
 * The rule both process readers share: is this command line one of ours, and which
 * `bin/` script is it running?
 *
 * The Windows cases are the reason this was extracted from the `/proc` reader. They
 * are asserted here rather than on a live process table because the disagreement they
 * model. A `realpath()`'d, backslashed app dir against a launcher's
 * `dirname(__DIR__, 2) . '/bin/…'` is a property of how the two strings are built,
 * not of what happens to be running.
 */
final class AppProcessCommandLineTest extends TestCase
{
    public function testAnArgumentFlushAgainstTheClosingScriptQuoteKeepsItsFirstByte(): void
    {
        self::assertSame('42', AppProcessCommandLine::firstArgument('php "/srv/app/bin/run.php"42', '/srv/app/bin'));
    }

    public function testAnEmptyQuotedArgumentDoesNotConsumeTheFollowingArgument(): void
    {
        self::assertSame('', AppProcessCommandLine::firstArgument('php /srv/app/bin/run.php "" next', '/srv/app/bin'));
    }

    public function testExtractsTheScriptAndItsFirstArgument(): void
    {
        $cmdline = 'php -f /srv/app/bin/task-worker.php 1234 --verbose';

        self::assertTrue(AppProcessCommandLine::runsAppScript($cmdline, '/srv/app/bin'));
        self::assertSame('task-worker.php', AppProcessCommandLine::script($cmdline, '/srv/app/bin'));
        self::assertSame('1234', AppProcessCommandLine::firstArgument($cmdline, '/srv/app/bin'));
    }

    public function testAScriptWithoutArgumentsHasAnEmptyDetail(): void
    {
        $cmdline = 'php -f /srv/app/bin/background-runner.php';

        self::assertSame('background-runner.php', AppProcessCommandLine::script($cmdline, '/srv/app/bin'));
        self::assertSame('', AppProcessCommandLine::firstArgument($cmdline, '/srv/app/bin'));
    }

    public function testACommandLineFromAnotherProjectIsNotOurs(): void
    {
        self::assertFalse(
            AppProcessCommandLine::runsAppScript('php -f /srv/other-app/bin/background-runner.php', '/srv/app/bin'),
        );
        self::assertSame('', AppProcessCommandLine::script('nginx: worker process', '/srv/app/bin'));
        self::assertSame('', AppProcessCommandLine::firstArgument('nginx: worker process', '/srv/app/bin'));
    }

    public function testATrailingSeparatorOnTheBinDirIsTolerated(): void
    {
        $cmdline = 'php -f /srv/app/bin/background-runner.php';

        self::assertTrue(AppProcessCommandLine::runsAppScript($cmdline, '/srv/app/bin/'));
        self::assertSame('background-runner.php', AppProcessCommandLine::script($cmdline, '/srv/app/bin/'));
    }

    /**
     *  The Windows case this exists for: `Config::getAppDir()` is `realpath()`'d and
     * comes back backslashed, while the launcher appends `'/bin/background-runner.php'`. The
     * scheduler really is running; a byte-wise match simply cannot see it.
     */
    public function testAWindowsBinDirMatchesACommandLineSpelledWithTheOtherSeparator(): void
    {
        $binDir = 'C:\\Program Files\\Tabularr\\bin';
        $cmdline = 'C:\\php\\php.exe  C:\\Program Files\\Tabularr/bin/background-runner.php';

        self::assertTrue(AppProcessCommandLine::runsAppScript($cmdline, $binDir));
        self::assertSame('background-runner.php', AppProcessCommandLine::script($cmdline, $binDir));
    }

    /** NTFS is case-insensitive, so two spellings of one directory are one directory. */
    public function testAWindowsBinDirMatchesRegardlessOfCase(): void
    {
        $cmdline = 'C:\\php\\php.exe C:\\APPS\\Tabularr\\bin\\task-worker.php 42';

        self::assertTrue(AppProcessCommandLine::runsAppScript($cmdline, 'C:\\apps\\tabularr\\bin'));
        self::assertSame('task-worker.php', AppProcessCommandLine::script($cmdline, 'C:\\apps\\tabularr\\bin'));
        self::assertSame('42', AppProcessCommandLine::firstArgument($cmdline, 'C:\\apps\\tabularr\\bin'));
    }

    /**
     *  The tolerance is decided by the path, not by the host, and it must NOT reach a
     * POSIX one: `\` is a legal character in a Linux filename and `/srv/app/Bin` is a
     * different directory from `/srv/app/bin`.
     */
    public function testAPosixBinDirIsMatchedByteForByte(): void
    {
        self::assertFalse(AppProcessCommandLine::runsAppScript('php /srv/app/Bin/background-runner.php', '/srv/app/bin'));
        self::assertFalse(AppProcessCommandLine::runsAppScript('php /srv/app\\bin\\scheduler.php', '/srv/app/bin'));
    }

    /** A UNC path is Windows-form too. */
    public function testAUncBinDirIsTreatedAsWindows(): void
    {
        $cmdline = 'php.exe \\\\NAS\\Apps\\Tabularr/bin/library-scan.php';

        self::assertTrue(AppProcessCommandLine::runsAppScript($cmdline, '\\\\nas\\apps\\tabularr\\bin'));
    }

    /**
     * An empty bin directory would leave the needle as a bare '/', which every absolute
     * command line on the box contains. The whole process table, reported as this app's.
     */
    public function testAnEmptyBinDirMatchesNothing(): void
    {
        self::assertFalse(AppProcessCommandLine::runsAppScript('php -f /srv/app/bin/background-runner.php', ''));
        self::assertFalse(AppProcessCommandLine::runsAppScript('php -f /srv/app/bin/background-runner.php', '/'));
    }

    /**
     *  Captured verbatim from `Get-CimInstance Win32_Process` on 2026-08-17, against
     * the real install at the installer's default location. Both command lines are
     * quoted because the path has a space in it, and that quote used to end up inside
     * the script name. So `ProcessRole::fromScript()` fell through to `Cli` and the
     * widget listed the app's own scheduler and task worker as unnamed "CLI" rows.
     *
     * The bin dir is spelled the way `Config::getAppDir()` produces it (`realpath()`'d,
     * backslashed) against a command line the launcher spelled with a forward slash.
     * the two-separator disagreement this class already handles, present in the same
     * string as the quoting, because on this machine they arrive together.
     */
    public function testAQuotedScriptPathOnASpacedInstallIsNotPartOfTheName(): void
    {
        $binDir = 'C:\\Program Files\\Tabularr\\bin';
        $runner = '"C:\\Program Files\\Tabularr\\runtime\\frankenphp\\frankenphp.exe" php-cli '
            . '"C:\\Program Files\\Tabularr/bin/background-runner.php"';
        $worker = '"C:\\Program Files\\Tabularr\\runtime\\frankenphp\\frankenphp.exe" php-cli '
            . '"C:\\Program Files\\Tabularr/bin/task-worker.php" 3';

        self::assertTrue(AppProcessCommandLine::runsAppScript($runner, $binDir));
        self::assertSame('background-runner.php', AppProcessCommandLine::script($runner, $binDir));
        self::assertSame('', AppProcessCommandLine::firstArgument($runner, $binDir));

        self::assertTrue(AppProcessCommandLine::runsAppScript($worker, $binDir));
        self::assertSame('task-worker.php', AppProcessCommandLine::script($worker, $binDir));
        self::assertSame('3', AppProcessCommandLine::firstArgument($worker, $binDir));
    }

    /**
     * The other place a quote appears: the SCRIPT path is bare (an unspaced checkout)
     * while an ARGUMENT is quoted because the media path has a space. The quotes frame
     * the argument; the value is what is inside them, spaces and all.
     */
    public function testAQuotedArgumentIsUnwrappedAndMayContainSpaces(): void
    {
        $binDir = 'C:\\Apps\\Tabularr\\bin';
        $bareScript = 'C:\\php\\php.exe C:\\Apps\\Tabularr/bin/library-scan.php "Z:\\My Videos"';
        $quotedBoth = '"C:\\Program Files\\Tabularr/bin/library-scan.php" "Z:\\My Videos"';

        self::assertSame('Z:\\My Videos', AppProcessCommandLine::firstArgument($bareScript, $binDir));
        self::assertSame(
            'Z:\\My Videos',
            AppProcessCommandLine::firstArgument($quotedBoth, 'C:\\Program Files\\Tabularr\\bin'),
        );
    }

    /**
     * An unterminated quote is a mangled command line, not a reason to return the rest
     * of the process table's worth of text: everything after the opening quote is the
     * best available reading of it, and it stops there.
     */
    public function testAnUnterminatedQuotedArgumentIsTakenToTheEnd(): void
    {
        $cmdline = 'php /srv/app/bin/library-scan.php "/media/My Videos';

        self::assertSame('/media/My Videos', AppProcessCommandLine::firstArgument($cmdline, '/srv/app/bin'));
    }

    /**
     * The script name is sliced at an offset found on a separator-unified, case-folded
     * copy, so that copy must be byte-length identical to the original. A non-ASCII
     * directory name is where a folding shortcut would shift the offset and cut the
     * name in half.
     */
    public function testANonAsciiWindowsPathDoesNotShiftTheSliceOffset(): void
    {
        $binDir = 'C:\\Médiathèque\\Tabularr\\bin';
        $cmdline = 'C:\\php\\php.exe C:\\Médiathèque\\Tabularr/bin/mediainfo-sync.php 9';

        self::assertSame('mediainfo-sync.php', AppProcessCommandLine::script($cmdline, $binDir));
        self::assertSame('9', AppProcessCommandLine::firstArgument($cmdline, $binDir));
    }
}
