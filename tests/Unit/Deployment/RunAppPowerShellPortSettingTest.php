<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * `deploy/run-app.ps1` waits out a port another program holds, and a person who reads that
 * message sets server.port to a free port in config.json. The wait then ends within seconds, so
 * the next start renders the new port and the server starts on it, rather than after the old
 * port frees.
 *
 * Each case runs the real `Wait-HeldPort` and `Read-ServerPortSetting` from the script, with
 * stand-ins for the port checker and the listener table. The stand-in checker answers as
 * bin/check-port.php does, for the port config.json names at that moment.
 */
final class RunAppPowerShellPortSettingTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const int HELD = 7676;

    private const int FREE = 7777;

    /** A server.port changed while the wait runs ends it long before the whole check runs again. */
    public function testAPortSetWhileTheOldOneIsHeldEndsTheWait(): void
    {
        [$answer, $output] = $this->wait(followsConfig: true, changeAtPoll: 10);

        self::assertSame('True', $answer['returned'], $output);
        self::assertLessThan(10.0, (float) $answer['seconds'], 'The wait ended only when the whole check ran again: ' . $output);
        self::assertStringContainsString('server.port is now ' . self::FREE . ', so the wait for port ' . self::HELD . ' ends', $output);
    }

    /**
     * A port the start did not take from config.json, such as the built-in server's -Port, is
     * waited out whatever config.json says.
     */
    public function testAPortThatDoesNotComeFromConfigJsonIsWaitedOut(): void
    {
        [$answer, $output] = $this->wait(followsConfig: false, changeAtPoll: 10, freeAtPoll: 40);

        self::assertSame('True', $answer['returned'], $output);
        self::assertStringNotContainsString('server.port is now', $output);
        self::assertGreaterThanOrEqual(40, (int) $answer['polls'], $output);
    }

    /**
     * A server.port that already differed when the wait began is one the last start could not use,
     * such as a port another program holds too, so it does not end the wait, which would start the
     * same refused start again at once.
     */
    public function testAPortThatDifferedBeforeTheWaitDoesNotEndIt(): void
    {
        [$answer, $output] = $this->wait(followsConfig: true, changeAtPoll: 0, freeAtPoll: 40, bothHeld: true);

        self::assertSame('True', $answer['returned'], $output);
        self::assertStringNotContainsString('server.port is now', $output);
        self::assertGreaterThanOrEqual(40, (int) $answer['polls'], $output);
    }

    /**
     * Runs Wait-HeldPort over a port another program holds and returns what it returned, how long
     * it took, how many times it polled, and its log.
     *
     * @param int $changeAtPoll the poll at which config.json moves to the free port, 0 before the wait
     * @param int $freeAtPoll the poll at which the held port frees, or 0 for never
     * @param bool $bothHeld whether another program holds the new port too, until the poll that frees them
     * @return array{array<string, string>, string}
     */
    private function wait(bool $followsConfig, int $changeAtPoll, int $freeAtPoll = 0, bool $bothHeld = false): array
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            self::markTestSkipped('run-app.ps1 runs under Windows PowerShell.');
        }

        $dir = str_replace('/', '\\', $this->createTemporaryDirectory('run-app-port-setting'));
        $config = $dir . '\\config.json';
        $write = static fn(int $port): string => json_encode(['global_config' => ['server.port' => $port]], JSON_THROW_ON_ERROR);
        file_put_contents($config, $write($changeAtPoll === 0 ? self::FREE : self::HELD));

        $script = implode("\n", [
            '$ErrorActionPreference = "Stop"',
            '$DataDir = ' . self::quote($dir),
            '$script:portFollowsConfig = $' . ($followsConfig ? 'true' : 'false'),
            '$webPortForIssue = ' . self::HELD,
            '$heldPortPollMilliseconds = 50',
            '$heldPortPublishSeconds = 5',
            '$heldPortCheckSeconds = 30',
            '$boundPortCheckSeconds = 5',
            '$boundPortLaunchSeconds = 300',
            '$heldPortReminderSeconds = 3600',
            '$portSettingReadSeconds = 0.2',
            '$global:polls = 0',
            '$global:freed = $false',
            'function Write-Log([string] $message) { [Console]::Out.WriteLine("[run-app] $message") }',
            'function Write-Host { param($Object) [Console]::Out.WriteLine("$Object") }',
            'function Publish-HeldPort([string] $report) { }',
            'function Clear-StartupIssue([string] $dataDir) { }',
            'function Get-ConfiguredPort { [int] (Get-Content -LiteralPath ' . self::quote($config) . ' -Raw | ConvertFrom-Json).global_config."server.port" }',
            'function Test-PortListening([int] $portNumber) { ($portNumber -eq ' . self::HELD . ($bothHeld ? ' -or $portNumber -eq ' . self::FREE : '') . ') -and -not $global:freed }',
            'function Test-ServerCouldBind([int] $portNumber) { -not (Test-PortListening $portNumber) }',
            'function Invoke-PortCheck([string[]] $options) { $port = Get-ConfiguredPort; if (Test-PortListening $port) { return [pscustomobject]@{ Status = 3; Report = "held $port" } } return [pscustomobject]@{ Status = 0; Report = "" } }',
            'function Test-FreshShutdownIntent {',
            '    $global:polls++',
            '    if ($global:polls -eq ' . $changeAtPoll . ') { Set-Content -LiteralPath ' . self::quote($config) . ' -Value ' . self::quote($write(self::FREE)) . ' }',
            '    if ($global:polls -eq ' . $freeAtPoll . ') { $global:freed = $true }',
            '    return $false',
            '}',
            $this->functionSource('Read-ServerPortSetting', optional: true),
            $this->functionSource('Wait-HeldPort'),
            '$clock = [System.Diagnostics.Stopwatch]::StartNew()',
            '$returned = Wait-HeldPort "another program uses the port Tabularr needs" 5',
            '[Console]::Out.WriteLine("returned=$returned")',
            '[Console]::Out.WriteLine("seconds=$($clock.Elapsed.TotalSeconds.ToString([System.Globalization.CultureInfo]::InvariantCulture))")',
            '[Console]::Out.WriteLine("polls=$global:polls")',
            '',
        ]);
        file_put_contents($dir . '\\probe.ps1', $script);

        $process = new Process(['powershell.exe', '-NoProfile', '-NonInteractive', '-ExecutionPolicy', 'Bypass', '-File', $dir . '\\probe.ps1']);
        $process->setTimeout(120);
        $process->run();
        $output = str_replace("\r\n", "\n", $process->getOutput() . $process->getErrorOutput());
        self::assertSame(0, $process->getExitCode(), $output);

        preg_match_all('/^(returned|seconds|polls)=(.*)$/m', $output, $matches, PREG_SET_ORDER);
        $answer = [];
        foreach ($matches as $match) {
            $answer[$match[1]] = trim($match[2]);
        }

        return [$answer, $output];
    }

    private static function quote(string $text): string
    {
        return "'" . str_replace("'", "''", $text) . "'";
    }

    /** A function's code from its declaration to the closing brace in column 0. */
    private function functionSource(string $name, bool $optional = false): string
    {
        $source = file_get_contents(dirname(__DIR__, 3) . '/deploy/run-app.ps1');
        self::assertIsString($source);
        $start = strpos($source, "\nfunction " . $name);
        if ($start === false && $optional) {
            return '';
        }
        self::assertIsInt($start, 'run-app.ps1 has no ' . $name . ' function.');
        $end = strpos($source, "\n}\n", $start);
        self::assertIsInt($end);

        return substr($source, $start + 1, $end + 2 - $start - 1);
    }
}
