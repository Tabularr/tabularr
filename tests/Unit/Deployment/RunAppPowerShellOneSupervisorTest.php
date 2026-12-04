<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Tests\Support\AwaitsProcessOutput;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * An installed app has one `deploy/run-app.ps1`. A second one waits for the first to leave and then
 * ends it, so the two never clear each other's server and task workers.
 *
 * It runs the function, cut out of the file, in two Windows PowerShell processes.
 */
final class RunAppPowerShellOneSupervisorTest extends TestCase
{
    use AwaitsProcessOutput;
    use CreatesTemporaryDirectories;

    private const string SCRIPT = 'deploy/run-app.ps1';

    /** @var list<Process> */
    private array $processes = [];

    private string $probeDirectory = '';

    protected function tearDown(): void
    {
        foreach ($this->processes as $process) {
            $process->stop(0);
        }
        $this->waitForTheLockToBeClosed();
        $this->removeTemporaryDirectories();
        parent::tearDown();
    }

    public function testASecondSupervisorEndsOneThatDoesNotLeave(): void
    {
        $dir = $this->probeDirectory();

        $first = $this->supervisor($dir, 'first', 'service');
        $second = $this->supervisor($dir, 'second', 'service');

        $log = $this->log($dir, 'second');
        self::assertStringContainsString('ending an earlier supervisor of this install (pid ', $log, 'Both supervisors run.');
        self::assertStringNotContainsString('could not end it', $log);
        // Symfony starts a program under cmd.exe, which ends a moment after the supervisor it ran.
        self::assertNotSame(0, $first->wait(), 'The first one left by itself.');
        self::assertTrue($second->isRunning());
    }

    public function testASecondSupervisorWaitsForOneThatLeaves(): void
    {
        $dir = $this->probeDirectory(waitSeconds: 300);

        $first = $this->supervisor($dir, 'first', 'desktop', staysSeconds: 3);
        $second = $this->supervisor($dir, 'second', 'desktop');

        self::assertSame(0, $first->wait(), 'The first one left by itself.');
        self::assertTrue($second->isRunning());
        self::assertStringNotContainsString('ending', $this->log($dir, 'second'));
    }

    /** Several development runs share one data root, so none of them takes the lock. */
    public function testDevelopmentRunsDoNotMeet(): void
    {
        $dir = $this->probeDirectory();

        $first = $this->supervisor($dir, 'first', '');
        $second = $this->supervisor($dir, 'second', '');

        self::assertTrue($first->isRunning());
        self::assertTrue($second->isRunning());
        self::assertFileDoesNotExist($dir . '/runtime/supervisor.lock');
    }

    /** A record of a process that is gone, or whose id another process has now, ends nothing. */
    public function testAProcessThatIsNotTheRecordedSupervisorIsLeftAlone(): void
    {
        $dir = $this->probeDirectory();
        $other = new Process(['powershell.exe', '-NoProfile', '-NonInteractive', '-Command', 'Start-Sleep -Seconds 600']);
        $other->setTimeout(300);
        $this->processes[] = $other;
        $other->start();
        // The lock is held, and its record names the other process with another start time.
        $holder = new Process(['powershell.exe', '-NoProfile', '-NonInteractive', '-Command',
            "\$f = [IO.File]::Open('{$dir}/runtime/supervisor.lock', 'OpenOrCreate', 'ReadWrite', 'Read'); "
            . "\$b = [Text.Encoding]::ASCII.GetBytes('{$other->getPid()} 638000000000000000'); \$f.Write(\$b, 0, \$b.Length); \$f.Flush(); [Console]::Out.WriteLine('held'); [Console]::Out.Flush(); Start-Sleep -Seconds 600"]);
        $holder->setTimeout(300);
        $this->processes[] = $holder;
        $holder->start();
        $this->awaitOutput($holder, 'held');

        $this->supervisor($dir, 'second', 'service');

        self::assertTrue($other->isRunning(), 'A process that only has the recorded id was ended.');
        self::assertTrue($holder->isRunning());
        self::assertStringContainsString('nothing shows whether another supervisor runs', $this->log($dir, 'second'));
    }

    /**
     * Several supervisors can wait for one. The next to take the lock is ended in its turn, and a look that
     * finds the lock between two holders does not end the wait.
     *
     * The holders are stand-ins, so that the lock passes on at the looks the test says.
     */
    public function testEachHolderOfTheLockIsEndedInItsTurn(): void
    {
        $dir = $this->probeDirectory(waitSeconds: 3);
        file_put_contents($dir . '/probe.ps1', implode("\n", [
            'param([string] $Name, [string] $InstallShape, [int] $Stays)',
            '$ErrorActionPreference = "Stop"',
            '$runtimeDir = Join-Path $PSScriptRoot "runtime"',
            'function Write-Log([string] $message) { Add-Content -LiteralPath (Join-Path $PSScriptRoot "$Name.log") -Value $message }',
            '. (Join-Path $PSScriptRoot "functions.ps1")',
            '$lockFile = Join-Path $runtimeDir "supervisor.lock"',
            '$script:held = [IO.File]::Open($lockFile, "OpenOrCreate", "ReadWrite", "Read")',
            '$script:ended = 0',
            '$script:gone = 0',
            '$script:clock = [Diagnostics.Stopwatch]::StartNew()',
            '$script:missed = $false',
            'function Get-LockedSupervisor([string] $file) {',
            '    if ($script:gone -gt 0) {',
            '        $script:gone--',
            '        if ($script:gone -eq 0 -and $script:ended -eq 2) { $script:held.Dispose() }',
            '        return $null',
            '    }',
            '    if ($script:ended -eq 0 -and -not $script:missed -and $script:clock.Elapsed.TotalSeconds -ge $earlierSupervisorWaitSeconds) {',
            '        $script:missed = $true',
            '        return $null',
            '    }',
            '    $holder = [pscustomobject] @{ Id = 111 + $script:ended }',
            '    $holder | Add-Member ScriptMethod Kill { $script:ended++; $script:gone = 2 }',
            '    return $holder',
            '}',
            'Enter-OnlySupervisor',
            '[Console]::Out.WriteLine("entered")',
            '[Console]::Out.Flush()',
            'Start-Sleep -Seconds $Stays',
            '',
        ]));

        $this->supervisor($dir, 'second', 'service');

        self::assertSame(
            ['ending an earlier supervisor of this install (pid 111)', 'ending an earlier supervisor of this install (pid 112)'],
            preg_split('/\R/', trim($this->log($dir, 'second'))),
        );
    }

    /** The lock is taken before the sweeps, which would end the earlier supervisor's server and workers. */
    public function testTheLockIsTakenBeforeTheSweeps(): void
    {
        $source = str_replace("\r\n", "\n", (string) file_get_contents(dirname(__DIR__, 3) . '/' . self::SCRIPT));

        $lock = strpos($source, "\nEnter-OnlySupervisor\n");
        self::assertIsInt($lock);
        self::assertLessThan((int) strpos($source, "\nStop-OrphanedServer\n"), $lock);
        self::assertLessThan((int) strrpos($source, "\nStop-DetachedChildren\n\n# Last"), $lock);
    }

    private function probeDirectory(int $waitSeconds = 1): string
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            self::markTestSkipped('run-app.ps1 runs under Windows PowerShell.');
        }

        $dir = $this->createTemporaryDirectory('run-app-ps1-one');
        $this->probeDirectory = $dir;
        mkdir($dir . '/runtime');
        $source = str_replace("\r\n", "\n", (string) file_get_contents(dirname(__DIR__, 3) . '/' . self::SCRIPT));
        $start = strpos($source, '$earlierSupervisorWaitSeconds = ');
        $end = strpos($source, "\nEnter-OnlySupervisor\n");
        self::assertIsInt($start);
        self::assertIsInt($end);
        file_put_contents($dir . '/functions.ps1', preg_replace('/^\$earlierSupervisorWaitSeconds = \d+$/m', '$earlierSupervisorWaitSeconds = ' . $waitSeconds, substr($source, $start, $end - $start)) . "\n");
        file_put_contents($dir . '/probe.ps1', implode("\n", [
            'param([string] $Name, [string] $InstallShape, [int] $Stays)',
            '$ErrorActionPreference = "Stop"',
            '$runtimeDir = Join-Path $PSScriptRoot "runtime"',
            'function Write-Log([string] $message) { Add-Content -LiteralPath (Join-Path $PSScriptRoot "$Name.log") -Value $message }',
            '. (Join-Path $PSScriptRoot "functions.ps1")',
            'Enter-OnlySupervisor',
            '[Console]::Out.WriteLine("entered")',
            '[Console]::Out.Flush()',
            'Start-Sleep -Seconds $Stays',
            '',
        ]));

        return $dir;
    }

    private function supervisor(string $dir, string $name, string $shape, int $staysSeconds = 600): Process
    {
        $arguments = ['powershell.exe', '-NoProfile', '-NonInteractive', '-ExecutionPolicy', 'Bypass', '-File', $dir . '/probe.ps1', '-Name', $name, '-Stays', (string) $staysSeconds];
        if ($shape !== '') {
            array_push($arguments, '-InstallShape', $shape);
        }
        $process = new Process($arguments);
        $process->setTimeout(300);
        $this->processes[] = $process;
        $process->start();
        $this->awaitOutput($process, 'entered');

        return $process;
    }

    /** Windows closes the files of an ended process a moment later on a busy machine. */
    private function waitForTheLockToBeClosed(): void
    {
        $lock = $this->probeDirectory . '/runtime/supervisor.lock';
        for ($i = 0; $i < 600 && $this->probeDirectory !== '' && is_file($lock) && !@unlink($lock); $i++) {
            usleep(100_000);
        }
    }

    private function log(string $dir, string $name): string
    {
        return is_file($dir . '/' . $name . '.log') ? (string) file_get_contents($dir . '/' . $name . '.log') : '';
    }
}
