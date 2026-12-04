<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use PHPUnit\Framework\TestCase;
use Tests\Support\Deployment\BuildsTrayProgram;

/**
 * What the tray makes of what it observes, asked of the built program.
 *
 * A stop that already reads stopped settles at once, so Start Server is offered over a service
 * the service manager reports Stopped. On a Windows 11 lab clone the latch held Start grayed for
 * 15 to 20 seconds after a service stop that finished in half a second.
 */
final class TrayPendingStateTest extends TestCase
{
    use BuildsTrayProgram;

    public function testThePendingStateFollowsTheRequest(): void
    {
        $cases = [
            'a stop that reads stopped settles at once' => ['stopped', 'stop', 1.0, 'stopped True'],
            'a stop still running holds stopping' => ['running', 'stop', 1.0, 'stopping False'],
            'a restart that reads stopped holds stopping' => ['stopped', 'restart', 1.0, 'stopping False'],
            'a restart back up after the hold settles' => ['running', 'restart', 16.0, 'running True'],
            'a restart still starting after the hold shows starting' => ['starting', 'restart', 16.0, 'starting False'],
            'a stop still running after the hold shows running and settles' => ['running', 'stop', 16.0, 'running True'],
        ];
        $lines = '';
        foreach ($cases as [$observed, $intent, $age]) {
            $lines .= "\$p = [Tabularr.Tray.TrayState]::Resolve('{$observed}', '{$intent}', {$age}); \"\$(\$p.State) \$(\$p.Settled)\"\n";
        }

        self::assertSame(
            array_map(static fn(array $case): string => $case[3], array_values($cases)),
            explode("\n", $this->trayCode($lines)),
            implode(', ', array_keys($cases)),
        );
    }

    /**
     * A course of events, one look after another: what each shape reads, seconds into the run.
     */
    public function testTheStateFollowsWhatIsObserved(): void
    {
        $result = $this->trayCode(<<<'PS1'
            $start = [DateTime]::new(2026, 1, 1)
            function Look($tray, [double] $at, [hashtable] $seen, [int] $uptime = 10000000) {
                $o = New-Object Tabularr.Tray.Observation
                foreach ($name in $seen.Keys) { $o.$name = $seen[$name] }
                $state = $tray.Show($o, $start.AddSeconds($at), $uptime)
                if ($tray.WaitingOutDelayedStart) { $state += ' (delayed)' }
                return $state
            }
            function New-Tray { return New-Object Tabularr.Tray.TrayState 210000 }
            $task = @{ HasTask = $true; TaskRuns = $true }
            $up = @{ HasTask = $true; TaskRuns = $true; Answers = $true }
            $down = @{ HasTask = $true }
            function Out([string] $name, $states) { "${name}: $($states -join ', ')" }

            $t = New-Tray
            Out 'desktop start' @((Look $t 0 $down), (Look $t 5 $task), (Look $t 10 $up))
            Out 'in-app restart' @((Look $t 15 $task), (Look $t 20 $up))
            Out 'a server that never binds again' @((Look $t 25 $task), (Look $t 79 $task), (Look $t 81 $task))
            $t = New-Tray
            $null = Look $t 0 $up
            $t.Ask('stop', $start.AddSeconds(1))
            Out 'asked to stop' @((Look $t 2 $up), (Look $t 6 $task), (Look $t 9 $down), (Look $t 12 $task))
            $t = New-Tray
            $null = Look $t 0 $up
            $t.Ask('restart', $start.AddSeconds(1))
            Out 'asked to restart' @((Look $t 2 $down), (Look $t 10 $up), (Look $t 17 $up), "[$($t.PendingIntent)]")
            $t = New-Tray
            $t.Ask('restart', $start)
            Out 'a request nothing came of' @((Look $t 100 $task), (Look $t 181 $task), "[$($t.PendingIntent)]")

            $t = New-Tray
            Out 'a port that never answered' @((Look $t 0 @{ Service = 'Running' }), (Look $t 5 @{ Service = 'Running' }), "[$($t.PortAnswered)]")
            Out 'a port that did' @((Look $t 10 @{ Service = 'Running'; Answers = $true }), (Look $t 15 @{ Service = 'Running' }), "[$($t.PortAnswered)]")
            Out 'the service manager says' @('StopPending', 'PausePending', 'StartPending', 'ContinuePending' | ForEach-Object { Look $t 20 @{ Service = $_ } })
            $boot = @{ Service = 'Stopped'; ServiceStartsItself = $true }
            $t = New-Tray
            Out 'after boot' @((Look $t 0 $boot 5000), (Look $t 1 $boot 210001), (Look $t 2 @{ Service = 'Stopped' } 5000), (Look $t 3 $boot -5))
            $t = New-Tray
            $null = Look $t 0 @{ Service = 'Running'; Answers = $true } 60000
            Out 'stopped inside the boot window' @((Look $t 1 $boot 61000))
            $t = New-Tray
            Out 'nothing registered' @((Look $t 0 @{}), (Look $t 5 @{ Answers = $true }))
            PS1);

        self::assertSame(<<<'TEXT'
            desktop start: stopped, starting, running
            in-app restart: stopping, running
            a server that never binds again: stopping, stopping, starting
            asked to stop: stopping, stopping, stopped, starting
            asked to restart: stopping, stopping, running, []
            a request nothing came of: stopping, starting, []
            a port that never answered: running, running, [False]
            a port that did: running, stopping, [True]
            the service manager says: stopping, stopping, starting, starting
            after boot: starting (delayed), stopped, stopped, stopped
            stopped inside the boot window: stopped
            nothing registered: stopped, running
            TEXT, $result);
    }
}
