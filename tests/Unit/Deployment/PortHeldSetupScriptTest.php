<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * deploy/windows/installer/port-held.ps1, which writes what Setup says when another program holds
 * Tabularr's port and runs the switch behind its Use Port button.
 *
 * Each test dot-sources the script into a probe and stands in for the machine where it must: the
 * process table, the check that a port is free, and the firewall. The config.json write is the real
 * one, through bin/provision.php, run by the PHP that runs the tests.
 */
final class PortHeldSetupScriptTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string SCRIPT = __DIR__ . '/../../../deploy/windows/installer/port-held.ps1';

    private const string PROVISION = __DIR__ . '/../../../bin/provision.php';

    protected function setUp(): void
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            self::markTestSkipped('Setup and its PowerShell run on Windows.');
        }
    }

    /** The port the button offers is the first one up that is free, so a held 7677 offers 7678. */
    public function testThePortChoiceSkipsEveryHeldPort(): void
    {
        $answer = $this->probe(<<<'PS'
            $held = @(7677, 7678)
            $listener = New-Object System.Net.Sockets.TcpListener ([System.Net.IPAddress]::Loopback), 0
            $listener.Start()
            $taken = $listener.LocalEndpoint.Port
            $answer = [ordered]@{
                next          = Find-TabularrFreePort -From 7676 -IsFree { param($p) $true }
                pastTwoHeld   = Find-TabularrFreePort -From 7676 -IsFree { param($p) $held -notcontains $p }
                noneFree      = Find-TabularrFreePort -From 7676 -IsFree { param($p) $false }
                atTheTop      = Find-TabularrFreePort -From 65535 -IsFree { param($p) $true }
                takenIsFree   = Test-TabularrPortFree $taken
                pastTheTaken  = Find-TabularrFreePort -From ($taken - 1)
                taken         = $taken
                outOfRange    = Test-TabularrPortFree 0
            }
            $listener.Stop()
            $answer
            PS);

        self::assertSame(7677, $answer['next']);
        self::assertSame(7679, $answer['pastTwoHeld']);
        self::assertSame(0, $answer['noneFree']);
        self::assertSame(0, $answer['atTheTop']);
        self::assertFalse($answer['takenIsFree'], 'A port a socket listens on on 127.0.0.1 alone counts as free.');
        self::assertNotSame($answer['taken'], $answer['pastTheTaken']);
        self::assertGreaterThan($answer['taken'], $answer['pastTheTaken']);
        self::assertFalse($answer['outOfRange']);
    }

    /**
     * Tabularr's own process runs from its program folder or under its service, and a program of the
     * same name anywhere else is another program.
     */
    public function testTabularrsOwnProcessIsToldFromAnotherProgram(): void
    {
        $answer = $this->probe(<<<'PS'
            function Row($id, $parent, $path) {
                [pscustomobject]@{ Id = $id; Name = [System.IO.Path]::GetFileName($path); Path = $path; Parent = $parent }
            }
            $table = @{
                50  = Row 50 1 'C:\Windows\System32\svchost.exe'
                100 = Row 100 90 'C:\Program Files\Tabularr\runtime\frankenphp\frankenphp.exe'
                200 = Row 200 1 'C:\Tools\frankenphp.exe'
                250 = Row 250 50 'C:\Windows\System32\WindowsPowerShell\v1.0\powershell.exe'
                300 = Row 300 250 'D:\Old Copy\runtime\frankenphp\frankenphp.exe'
                400 = Row 400 1 'C:\Program Files\Tabularr Old\frankenphp.exe'
                500 = Row 500 501 'C:\Tools\loop.exe'
                501 = Row 501 500 'C:\Tools\loop.exe'
                600 = Row 600 1 'c:\program files\tabularr\runtime\frankenphp\frankenphp.exe'
            }
            $app = 'C:\Program Files\Tabularr'
            [ordered]@{
                programFolder     = Test-TabularrOwnProcess -ProcessId 100 -Processes $table -AppDir $app -ServiceProcessId 50
                sameNameElsewhere = Test-TabularrOwnProcess -ProcessId 200 -Processes $table -AppDir $app -ServiceProcessId 50
                underTheService   = Test-TabularrOwnProcess -ProcessId 300 -Processes $table -AppDir $app -ServiceProcessId 50
                noServiceRunning  = Test-TabularrOwnProcess -ProcessId 300 -Processes $table -AppDir $app -ServiceProcessId 0
                folderNamePrefix  = Test-TabularrOwnProcess -ProcessId 400 -Processes $table -AppDir $app -ServiceProcessId 50
                parentLoop        = Test-TabularrOwnProcess -ProcessId 500 -Processes $table -AppDir $app -ServiceProcessId 50
                letterCase        = Test-TabularrOwnProcess -ProcessId 600 -Processes $table -AppDir ($app + '\') -ServiceProcessId 0
                gone              = Test-TabularrOwnProcess -ProcessId 700 -Processes $table -AppDir $app -ServiceProcessId 50
            }
            PS);

        self::assertSame([
            'programFolder' => true,
            'sameNameElsewhere' => false,
            'underTheService' => true,
            'noServiceRunning' => false,
            'folderNamePrefix' => false,
            'parentLoop' => false,
            'letterCase' => true,
            'gone' => false,
        ], $answer);
    }

    /** Another program is named by its full path and process ID, in whole sentences, with the button's port. */
    /**
     * The free-port check binds a port without listening on it, because a program that listens on
     * every interface makes Windows Firewall ask whether to allow Windows PowerShell, which a lab
     * run of Setup showed over its dialog. A port another program holds still reads as held.
     *
     * The held port lies below the range Windows hands out for port 0, see
     * {@see heldBelowTheDynamicRange()}, because Windows hands those ports out in order to every
     * process on the machine, so the free port just above one it handed out is the next one another
     * test's server is given, and it was, between the search and the check, when the test ran beside
     * the other tests.
     */
    public function testTheFreePortCheckBindsWithoutListening(): void
    {
        $script = (string) file_get_contents(self::SCRIPT);
        self::assertSame(1, preg_match('/^function Test-TabularrPortFree\b.*?^}/ms', $script, $check), 'Test-TabularrPortFree is gone.');
        $body = $check[0] ?? '';
        self::assertStringNotContainsString('.Start()', $body);
        self::assertStringNotContainsString('.Listen(', $body);
        self::assertStringContainsString('.Bind(', $body);

        [$server, $held] = self::heldBelowTheDynamicRange();
        try {
            $answer = $this->probe('[ordered]@{ Held = (Test-TabularrPortFree ' . $held . '); Free = (Test-TabularrPortFree (Find-TabularrFreePort -From ' . $held . ')) }');
        } finally {
            fclose($server);
        }

        self::assertFalse($answer['Held']);
        self::assertTrue($answer['Free']);
    }

    /** A port that came free since post-install looked has no holders, which Describe answers with its own exit code. */
    public function testAPortNobodyHoldsHasNoHolders(): void
    {
        $answer = $this->probe('[ordered]@{ Count = @(Get-TabularrPortHolders -ProcessIds @() -Processes @{} -AppDir "C:\Program Files\Tabularr").Count }');

        self::assertSame(0, $answer['Count']);
    }

    public function testTheDialogNamesAnotherProgramByItsPathAndOffersAFreePort(): void
    {
        $lines = $this->dialog('@([pscustomobject]@{ Id = 4242; Name = "holder.exe"; Path = "C:\Tools\Holder\holder.exe"; Own = $false })', 7677, 'desktop');

        self::assertSame([
            'p=Another program is using port 7676, so Tabularr cannot start. The program is C:\Tools\Holder\holder.exe, with the process ID 4242.',
            'own=0',
            'free=7677',
            'p=You can close that program and then open Tabularr from the Start menu, or you can give Tabularr another port.',
            "offer=Click Use Port 7677 to give Tabularr port 7677, which is free now. Setup then saves the port in config.json, moves the Windows Firewall rule named Tabularr to it, and starts Tabularr.",
            'p=To give Tabularr another port yourself, set "server.port" to a free port, such as 7677, in the file below, and save it. Then open Tabularr from the Start menu. If Windows does not let you save the file, open it in an editor that runs as an administrator.',
            'config=C:\ProgramData\Tabularr\config.json',
            'p=If other devices on your network use Tabularr, the Windows Firewall rule named Tabularr has to allow the new port too. Running Setup again moves it, or an administrator can run this command in PowerShell:',
            'command=Set-NetFirewallRule -DisplayName Tabularr -LocalPort 7677',
        ], $lines);
    }

    /** The service shape says that its Server waits and starts by itself, and a dialog with no free port offers no button. */
    public function testTheServiceShapeSaysItsServerWaits(): void
    {
        $lines = $this->dialog('@([pscustomobject]@{ Id = 7; Name = "a.exe"; Path = ""; Own = $false }, [pscustomobject]@{ Id = 8; Name = ""; Path = ""; Own = $false })', 0, 'service');

        self::assertSame('p=Other programs are using port 7676, so Tabularr cannot start. They are a.exe, with the process ID 7, whose folder Windows did not say and a program with the process ID 8, which Windows did not name.', $lines[0]);
        self::assertContains('free=0', $lines);
        self::assertContains('p=You can close those programs, and Tabularr Server, which is waiting, then starts by itself. Or you can give Tabularr another port.', $lines);
        self::assertSame([], array_values(array_filter($lines, static fn(string $line): bool => str_starts_with($line, 'offer='))));
        self::assertContains('command=Set-NetFirewallRule -DisplayName Tabularr -LocalPort 7677', $lines);
        self::assertStringContainsString('Tabularr Server, which is waiting, starts on the new port within a few seconds.', implode("\n", $lines));
    }

    /** Tabularr's own copy is called that, and the dialog says how to open or stop it and offers no other port. */
    public function testTabularrsOwnCopyIsToldHowToOpenOrStop(): void
    {
        $lines = $this->dialog('@([pscustomobject]@{ Id = 31; Name = "frankenphp.exe"; Path = "C:\Program Files\Tabularr\runtime\frankenphp\frankenphp.exe"; Own = $true })', 0, 'desktop');

        self::assertSame([
            'own=1',
            'free=0',
            'p=Another copy of Tabularr is using port 7676, so this one cannot start. That copy is C:\Program Files\Tabularr\runtime\frankenphp\frankenphp.exe, with the process ID 31.',
            'p=To use that copy, open it at http://localhost:7676/ in a browser.',
            'p=To use this one instead, stop that copy first. Click Stop Server in the menu of its Tabularr icon in the notification area, or end the process in Task Manager. Then open Tabularr from the Start menu.',
        ], $lines);
    }

    /** A program that is not Tabularr is never called a copy of Tabularr, whatever its name. */
    public function testAProgramNamedLikeTabularrsServerIsNotCalledACopy(): void
    {
        $lines = $this->dialog('@([pscustomobject]@{ Id = 9; Name = "frankenphp.exe"; Path = "C:\Tools\frankenphp.exe"; Own = $false })', 7677, 'desktop');

        self::assertStringNotContainsString('copy of Tabularr', implode("\n", $lines));
        self::assertSame('p=Another program is using port 7676, so Tabularr cannot start. The program is C:\Tools\frankenphp.exe, with the process ID 9.', $lines[0]);
    }

    /** The switch saves the port in config.json as Tabularr writes it, keeping every other key. */
    public function testTheSwitchSavesThePortAndKeepsEveryOtherKey(): void
    {
        $root = $this->dataRoot();
        $before = json_decode((string) file_get_contents($root . '/config.json'), true, 32, JSON_THROW_ON_ERROR);

        $answer = $this->probe($this->switchWith($root, '@()') . "\n" . '$result');

        self::assertTrue($answer['Ok'], json_encode($answer, JSON_THROW_ON_ERROR));
        $after = json_decode((string) file_get_contents($root . '/config.json'), true, 32, JSON_THROW_ON_ERROR);
        self::assertIsArray($before);
        $global = $before['global_config'] ?? null;
        self::assertIsArray($global);
        $global['server.port'] = 7677;
        $before['global_config'] = $global;
        self::assertSame($before, $after);
    }

    /**
     * The config step runs PHP with the php.ini Tabularr renders, as post-install.ps1 does, because
     * the bundled PHP loads no extension without one and provisioning needs mbstring.
     */
    public function testTheConfigStepRunsPhpWithTheRenderedIni(): void
    {
        $root = $this->dataRoot();
        $stub = $root . '\php-stub.cmd';
        file_put_contents($stub, "@echo off\r\n>\"%~dp0phprc.txt\" echo %PHPRC%\r\n");
        $quote = static fn(string $text): string => "'" . str_replace("'", "''", $text) . "'";

        $answer = $this->probe('$env:PHPRC = "C:\before"' . "\n"
            . '$config = New-TabularrConfigPortStep -To 7677 -DataDir ' . $quote($root) . ' -Provision provision.php -Php @(' . $quote($stub) . ') -PhpRc { "C:\rendered\php" }' . "\n"
            . '$result = Invoke-TabularrPortSwitch -Steps @($config)' . "\n"
            . '[ordered]@{ Ok = $result.Ok; After = $env:PHPRC }');

        self::assertTrue($answer['Ok'], json_encode($answer, JSON_THROW_ON_ERROR));
        self::assertSame('C:\rendered\php', trim((string) file_get_contents($root . '/phprc.txt')));
        self::assertSame('C:\before', $answer['After']);
    }

    /**
     * A step that fails after config.json and the firewall moved puts both back on the old port, and
     * the dialog names the step and the reason.
     */
    public function testAFailingStepPutsConfigAndTheFirewallBack(): void
    {
        $root = $this->dataRoot();
        $bytes = (string) file_get_contents($root . '/config.json');
        file_put_contents($root . '/firewall.txt', '7676');
        $firewall = str_replace("'", "''", $root . '\firewall.txt');
        $steps = <<<PS
            @(
                [pscustomobject]@{ Name = 'move the Windows Firewall rule named Tabularr to port 7677'; Do = { param(\$s) Set-Content -LiteralPath '{$firewall}' -Value '7677' -NoNewline }; Undo = { param(\$s) Set-Content -LiteralPath '{$firewall}' -Value '7676' -NoNewline } },
                [pscustomobject]@{ Name = 'start Tabularr on port 7677'; Do = { param(\$s) throw 'nothing answered on port 7677 within a minute' }; Undo = \$null }
            )
            PS;

        $answer = $this->probe($this->switchWith($root, $steps) . "\n" . '[ordered]@{ Ok = $result.Ok; Step = $result.Step; Text = (Format-TabularrSwitchFailure $result 7676) }');

        self::assertFalse($answer['Ok']);
        self::assertSame('start Tabularr on port 7677', $answer['Step']);
        self::assertSame('Setup could not start Tabularr on port 7677, because nothing answered on port 7677 within a minute. Tabularr still uses port 7676, and config.json and the firewall rule named Tabularr are as they were.', $answer['Text']);
        self::assertSame($bytes, (string) file_get_contents($root . '/config.json'));
        self::assertSame('7676', (string) file_get_contents($root . '/firewall.txt'));
    }

    /** A config.json Setup cannot write stops the switch before the firewall moves, and changes nothing. */
    public function testAConfigJsonSetupCannotWriteChangesNothing(): void
    {
        $root = $this->dataRoot();
        $bytes = (string) file_get_contents($root . '/config.json');
        file_put_contents($root . '/firewall.txt', '7676');
        $firewall = str_replace("'", "''", $root . '\firewall.txt');
        $steps = "@([pscustomobject]@{ Name = 'move the firewall'; Do = { param(\$s) Set-Content -LiteralPath '{$firewall}' -Value '7677' -NoNewline }; Undo = \$null })";
        chmod($root . '/config.json', 0o444);

        try {
            $answer = $this->probe($this->switchWith($root, $steps) . "\n" . '[ordered]@{ Ok = $result.Ok; Step = $result.Step; Text = (Format-TabularrSwitchFailure $result 7676) }');
        } finally {
            chmod($root . '/config.json', 0o644);
        }

        self::assertFalse($answer['Ok']);
        self::assertSame('save port 7677 in config.json', $answer['Step']);
        self::assertIsString($answer['Text']);
        self::assertStringStartsWith('Setup could not save port 7677 in config.json, because ', $answer['Text']);
        self::assertStringEndsWith(' Tabularr still uses port 7676, and config.json and the firewall rule named Tabularr are as they were.', $answer['Text']);
        self::assertSame($bytes, (string) file_get_contents($root . '/config.json'));
        self::assertSame('7676', (string) file_get_contents($root . '/firewall.txt'));
    }

    /** An undo that fails is named, because config.json and the firewall may then differ. */
    public function testAnUndoThatFailsIsNamed(): void
    {
        $answer = $this->probe(<<<'PS'
            $result = Invoke-TabularrPortSwitch -Steps @(
                [pscustomobject]@{ Name = 'move the Windows Firewall rule named Tabularr to port 7677'; Do = { param($s) }; Undo = { param($s) throw 'Access is denied.' } },
                [pscustomobject]@{ Name = 'start Tabularr on port 7677'; Do = { param($s) throw 'it did not start' }; Undo = $null }
            )
            [ordered]@{ Text = (Format-TabularrSwitchFailure $result 7676) }
            PS);

        self::assertSame("Setup could not start Tabularr on port 7677, because it did not start. Setup also could not undo the step to move the Windows Firewall rule named Tabularr to port 7677 (Access is denied.), so check config.json and the firewall rules named Tabularr and Tabularr Server before you start Tabularr.", $answer['Text']);
    }

    /**
     * A listener on every address on a port below the range Windows hands out for port 0, and the
     * port, which `netsh` names and is 49152 by default. No process is given a port there unless it
     * asks for that port, so the ports above it stay as they are while the probe runs.
     *
     * @return array{resource, int}
     */
    private static function heldBelowTheDynamicRange(): array
    {
        $shown = shell_exec('netsh int ipv4 show dynamicport tcp') ?: '';
        $start = preg_match('/:\s*(\d+)/', $shown, $match) === 1 ? (int) $match[1] : 49152;
        // The search looks at most 100 ports up, so the held port stays that far below the range.
        $last = max(2000, $start - 200);
        for ($try = 0; $try < 50; $try++) {
            $port = random_int(max(1025, $last - 20_000), $last);
            $server = @stream_socket_server('tcp://0.0.0.0:' . $port);
            if ($server !== false) {
                return [$server, $port];
            }
        }
        self::fail('No port below ' . $start . ' could be held.');
    }

    /** A data root whose config.json holds a port, a library, a connection, and a key this version does not know. */
    private function dataRoot(): string
    {
        $root = $this->createTemporaryDirectory('port-held');
        mkdir($root . '/runtime');
        file_put_contents($root . '/config.json', json_encode([
            'global_config' => [
                'mercure_publisher_jwt_key' => str_repeat('p', 48),
                'mercure_subscriber_jwt_key' => str_repeat('s', 48),
                'server.port' => 7676,
                'a_key_this_version_does_not_know' => ['kept' => true],
            ],
            'libraries' => [['name' => 'Movies', 'paths' => ['D:\Movies']]],
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));

        return $root;
    }

    /** A probe that runs the real config.json step and then the steps $more builds, and leaves the answer in $result. */
    private function switchWith(string $root, string $more): string
    {
        $quote = static fn(string $text): string => "'" . str_replace("'", "''", $text) . "'";

        return '$config = New-TabularrConfigPortStep -To 7677 -DataDir ' . $quote($root) . ' -Provision ' . $quote((string) realpath(self::PROVISION))
            . ' -Php @(' . $quote(PHP_BINARY) . ') -PhpRc { $env:PHPRC }' . "\n"
            . '$result = Invoke-TabularrPortSwitch -Steps (@($config) + ' . $more . ')';
    }

    /**
     * The dialog's lines for port 7676 held by $holders.
     *
     * @return list<string>
     */
    private function dialog(string $holders, int $free, string $shape): array
    {
        $answer = $this->probe('[ordered]@{ lines = @(Get-TabularrPortHeldDialog -Port 7676 -Holders ' . $holders . ' -FreePort ' . $free
            . " -Shape '{$shape}' -ConfigPath 'C:\\ProgramData\\Tabularr\\config.json') }");
        self::assertIsArray($answer['lines']);

        return array_values(array_map(static fn(mixed $line): string => is_scalar($line) ? (string) $line : '', $answer['lines']));
    }

    /**
     * Runs $code after the script is dot-sourced and answers its last value as JSON.
     *
     * @return array<string, mixed>
     */
    private function probe(string $code): array
    {
        $dir = $this->createTemporaryDirectory('port-held-probe');
        file_put_contents($dir . '/probe.ps1', implode("\n", [
            '$ErrorActionPreference = "Stop"',
            '. ' . "'" . str_replace("'", "''", (string) realpath(self::SCRIPT)) . "'",
            '$answer = & {',
            $code,
            '}',
            'ConvertTo-Json -InputObject $answer -Depth 6 -Compress',
            '',
        ]));
        $process = new Process(['powershell.exe', '-NoProfile', '-NonInteractive', '-ExecutionPolicy', 'Bypass', '-File', $dir . '\probe.ps1']);
        $process->setTimeout(120);
        $process->run();
        $output = trim($process->getOutput());
        self::assertSame(0, $process->getExitCode(), $output . $process->getErrorOutput());
        $lines = preg_split('/\R/', $output) ?: [];
        $answer = json_decode((string) end($lines), true);
        self::assertIsArray($answer, $output . $process->getErrorOutput());

        /** @var array<string, mixed> $answer */
        return $answer;
    }
}
