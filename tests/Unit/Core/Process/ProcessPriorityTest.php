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

        self::assertStringContainsString('renice -n 10 -p $$ >/dev/null 2>&1; ', $script);
        self::assertStringContainsString('command -v ionice >/dev/null 2>&1 && ionice -c 2 -n 7 -p $$ >/dev/null 2>&1; ', $script);
        self::assertStringEndsWith('exec "$@"', $script, 'The shell lowers itself and then becomes the command, which keeps its priority.');
        self::assertLessThan(strpos($script, 'exec "$@"'), strpos($script, 'renice'));
    }

    public function testALowCommandOnMacOsIsRenicedWithoutIonice(): void
    {
        $script = ProcessUtils::argvWithFdCleanupUnder(self::ARGV, '/bin/bash', HostPlatform::MacOs, ProcessPriority::Low->shellWords(HostPlatform::MacOs))[2];

        self::assertStringStartsWith('renice -n 10 -p $$ >/dev/null 2>&1; ', $script);
        self::assertStringNotContainsString('ionice', $script);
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
        $argv = WindowsPriority::powerShellArgv(4321);
        self::assertSame(['powershell.exe', '-NoProfile', '-NonInteractive', '-Command'], array_slice($argv, 0, 4));
        self::assertStringContainsString('Get-Process -Id 4321', $argv[4]);
        self::assertStringContainsString("PriorityClass = 'BelowNormal'", $argv[4]);
        self::assertStringContainsString("@('Normal', 'AboveNormal', 'High', 'RealTime') -contains", $argv[4], 'A process that runs lower already is never raised.');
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
