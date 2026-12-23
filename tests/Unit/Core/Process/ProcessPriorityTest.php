<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Process;

use App\Core\Platform\HostPlatform;
use App\Core\Process\ProcessPriority;
use App\Core\Process\WindowsPriority;
use App\Core\Utils\ProcessUtils;
use PHPUnit\Framework\TestCase;

/**
 * A low priority command carries its priority on each system: the shell that becomes it renices
 * itself to 10 on Linux and macOS, asks ionice for best-effort level 7 on Linux when ionice is
 * there, and Windows gives it the below normal priority class.
 */
final class ProcessPriorityTest extends TestCase
{
    private const array ARGV = ['/usr/bin/ffmpeg', '-i', '/media/a b.mkv'];

    public function testALowCommandOnLinuxIsRenicedAndAsksIoniceBeforeItRuns(): void
    {
        $script = ProcessUtils::mediaToolArgvUnder(self::ARGV, null, '/usr/bin/bash', HostPlatform::Linux, ProcessPriority::Low->shellWords(HostPlatform::Linux))[2];

        self::assertStringContainsString('[ "$n" -ge 10 ] || renice 10 -p $$ >/dev/null 2>&1; ', $script);
        self::assertStringNotContainsString('renice -n', $script, 'renice -n sets the niceness on util-linux, so it would raise a process that runs lower.');
        self::assertStringContainsString('case "$(ionice -p $$ 2>/dev/null)" in idle*) ;; *) ionice -c 2 -n 7 -p $$ >/dev/null 2>&1;; esac; ', $script);
        self::assertStringEndsWith('exec "$@"', $script, 'The shell lowers itself and then becomes the command, which keeps its priority.');
        self::assertLessThan(strpos($script, 'exec "$@"'), strpos($script, 'renice'));
    }

    public function testALowCommandOnMacOsIsRenicedWithoutIonice(): void
    {
        $script = ProcessUtils::argvWithFdCleanupUnder(self::ARGV, '/bin/bash', HostPlatform::MacOs, ProcessPriority::Low->shellWords(HostPlatform::MacOs))[2];

        self::assertStringStartsWith('n=$( (ps -o ni= -p $$ ', $script);
        self::assertStringContainsString('renice 10 -p $$', $script);
        self::assertStringNotContainsString('ionice', $script);
    }

    /**
     * The shell words run in a real shell on Linux: a shell at normal priority runs at niceness 10
     * and best-effort level 7, and one that runs lower already, at niceness 15 or in the idle
     * class, keeps its own, which the words 488 shipped raised.
     */
    public function testTheLinuxWordsLowerAndNeverRaise(): void
    {
        if (HostPlatform::current() !== HostPlatform::Linux || !is_executable('/bin/sh')) {
            self::markTestSkipped('Linux only.');
        }
        $words = ProcessPriority::Low->shellWords(HostPlatform::Linux);
        $probe = $words . 'echo "$(ps -o ni= -p $$ | tr -d " ")|$(ionice -p $$ 2>/dev/null)"';

        // tests/bootstrap.php lowers a run that no landing started to 19, which the words leave as it is.
        $expected = max(10, (int) trim((string) shell_exec('ps -o ni= -p $$')));
        self::assertSame($expected . '|best-effort: prio 7', trim((string) shell_exec('/bin/sh -c ' . escapeshellarg($probe))));
        self::assertStringStartsWith(min(19, max($expected, $expected === 10 ? 15 : 19)) . '|', trim((string) shell_exec('nice -n 15 /bin/sh -c ' . escapeshellarg($probe))));
        if (trim((string) shell_exec('command -v ionice')) !== '') {
            self::assertStringEndsWith('|idle', trim((string) shell_exec('ionice -c 3 /bin/sh -c ' . escapeshellarg($probe))));
        }
    }

    public function testANormalCommandCarriesNoPriority(): void
    {
        self::assertSame('', ProcessPriority::Normal->shellWords(HostPlatform::Linux));
        self::assertSame(
            ProcessUtils::mediaToolArgvUnder(self::ARGV, null, '/usr/bin/bash', HostPlatform::Linux),
            ProcessUtils::mediaToolArgvUnder(self::ARGV, null, '/usr/bin/bash', HostPlatform::Linux, ProcessPriority::Normal->shellWords(HostPlatform::Linux)),
        );
    }

    public function testALowCommandOnWindowsIsGivenTheBelowNormalClass(): void
    {
        self::assertSame('', ProcessPriority::Low->shellWords(HostPlatform::Windows), 'Windows starts no shell around a command.');
        $argv = WindowsPriority::powerShellArgv(4321, 99);
        self::assertSame(['powershell.exe', '-NoProfile', '-NonInteractive', '-Command'], array_slice($argv, 0, 4));
        self::assertStringContainsString('Get-Process -Id 4321', $argv[4]);
        self::assertStringContainsString("(Get-Process -Id 99).PriorityClass -eq 'Idle') { 'Idle' } else { 'BelowNormal' }", $argv[4]);
        self::assertStringContainsString("([string] \$p.PriorityClass -ne 'Idle')", $argv[4], 'An idle process is never raised.');
    }

    /**
     * A command never runs above the process that starts it, and never above the class it has:
     * idle under an idle Tabularr, below normal under any other, and an idle command stays idle.
     */
    public function testAWindowsCommandIsGivenAClassNoHigherThanItsOwnOrItsStarters(): void
    {
        [$idle, $below, $normal, $above, $high] = [0x40, 0x4000, 0x20, 0x8000, 0x80];

        self::assertSame($idle, WindowsPriority::classFor($idle, $normal), 'proc_open() starts the command at normal under an idle Tabularr.');
        self::assertSame($idle, WindowsPriority::classFor($idle, $below));
        self::assertNull(WindowsPriority::classFor($idle, $idle));
        self::assertSame($below, WindowsPriority::classFor($normal, $normal));
        self::assertSame($below, WindowsPriority::classFor($high, $above));
        self::assertNull(WindowsPriority::classFor($normal, $below));
        self::assertNull(WindowsPriority::classFor($normal, $idle), 'An idle command is never raised.');
    }

    /**
     * On Windows `proc_open()` starts every process at normal, whatever the class of the process
     * that starts it, so a Tabularr held to idle priority would run its command above itself at
     * below normal. The command gets idle there, through kernel32 and through the PowerShell
     * fallback alike.
     */
    public function testWindowsNeverRunsACommandAboveTheProcessThatStartsIt(): void
    {
        if (!HostPlatform::current()->isWindows()) {
            self::markTestSkipped('Windows only.');
        }
        $self = (int) getmypid();
        $first = proc_open([PHP_BINARY, '-r', 'sleep(8);'], [], $pipes, null, null, ['bypass_shell' => true]);
        $second = proc_open([PHP_BINARY, '-r', 'sleep(8);'], [], $pipes, null, null, ['bypass_shell' => true]);
        self::assertIsResource($first);
        self::assertIsResource($second);
        try {
            $pid = (int) proc_get_status($first)['pid'];
            $other = (int) proc_get_status($second)['pid'];
            if (self::classOf($pid) !== 'Normal' || self::classOf($other) !== 'Normal') {
                self::markTestSkipped('This test run starts its children below normal, so it cannot show a child at normal under an idle parent.');
            }
            self::setClass($self, 'Idle');

            self::assertTrue((new WindowsPriority())->lower($pid));
            self::assertSame('Idle', self::classOf($pid));

            shell_exec(implode(' ', array_map(static fn(string $word): string => '"' . str_replace('"', '\\"', $word) . '"', WindowsPriority::powerShellArgv($other, $self))));
            self::assertSame('Idle', self::classOf($other), 'The PowerShell fallback follows the same rule.');
        } finally {
            self::setClass($self, 'Normal');
            foreach ([$first, $second] as $process) {
                proc_terminate($process);
                proc_close($process);
            }
        }
    }

    /** An idle command stays idle, because this only ever lowers. */
    public function testWindowsNeverRaisesAnIdleCommand(): void
    {
        if (!HostPlatform::current()->isWindows()) {
            self::markTestSkipped('Windows only.');
        }
        $process = proc_open([PHP_BINARY, '-r', 'sleep(5);'], [], $pipes, null, null, ['bypass_shell' => true]);
        self::assertIsResource($process);
        try {
            $pid = (int) proc_get_status($process)['pid'];
            self::setClass($pid, 'Idle');
            if (self::classOf($pid) !== 'Idle') {
                self::markTestSkipped('A job object holds this test run at one priority class, so a child cannot be set to idle.');
            }

            self::assertTrue((new WindowsPriority())->lower($pid));
            self::assertSame('Idle', self::classOf($pid));
        } finally {
            proc_terminate($process);
            proc_close($process);
        }
    }

    private static function setClass(int $pid, string $class): void
    {
        shell_exec('powershell.exe -NoProfile -NonInteractive -Command "(Get-Process -Id ' . $pid . ").PriorityClass = '" . $class . "'\"");
    }

    private static function classOf(int|false $pid): string
    {
        return trim((string) shell_exec('powershell.exe -NoProfile -NonInteractive -Command "(Get-Process -Id ' . (int) $pid . ').PriorityClass"'));
    }

    /**
     * On this machine's own system, a process the runner lowers runs at below normal or lower. A
     * test run held to idle priority keeps its child at idle, which is lower.
     */
    public function testWindowsLowersARunningProcess(): void
    {
        if (!HostPlatform::current()->isWindows()) {
            self::markTestSkipped('Windows only.');
        }
        $process = proc_open([PHP_BINARY, '-r', 'sleep(5);'], [], $pipes, null, null, ['bypass_shell' => true]);
        self::assertIsResource($process);
        try {
            $pid = (int) proc_get_status($process)['pid'];

            self::assertTrue((new WindowsPriority())->lower($pid));
            $class = shell_exec('powershell.exe -NoProfile -NonInteractive -Command "(Get-Process -Id ' . $pid . ').PriorityClass"');
            self::assertContains(trim((string) $class), ['BelowNormal', 'Idle']);
        } finally {
            proc_terminate($process);
            proc_close($process);
        }
    }
}
