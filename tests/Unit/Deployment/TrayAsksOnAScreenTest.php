<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use PHPUnit\Framework\TestCase;
use Tests\Support\Deployment\BuildsTrayProgram;
use Tests\Support\ReadsFolders;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * A Windows service that is not an administrator asks the tray icons of the signed-in people to start
 * an update's Setup, and the first icon that creates the claim file asks. An icon in a session that is
 * signed in but disconnected, with nobody at its screen, claimed the request first on a Windows 11 lab
 * guest, so its prompt waited unseen while the person at the screen only read that their icon waits.
 * Only an icon in a session attached to a screen claims the request: the session at the computer's own
 * screen, or a remote session that is connected.
 */
#[ReadsFolders('deploy/windows/shell/tray')]
final class TrayAsksOnAScreenTest extends TestCase
{
    use BuildsTrayProgram;
    use CreatesTemporaryDirectories;

    protected function tearDown(): void
    {
        $this->removeTemporaryDirectories();
        parent::tearDown();
    }

    /**
     * An icon with nobody at its screen says it waits and leaves the claim, so the icon of the person at
     * the screen asks, and it claims the request once its own session is on a screen again.
     */
    public function testOnlyAnIconOnAScreenClaimsTheRequest(): void
    {
        $root = $this->createTemporaryDirectory('tray-on-a-screen');

        $result = $this->trayCode(<<<'PS1'
            $folder = Join-Path $env:ROOT 'runtime\updates\tray'
            New-Item -ItemType Directory -Force $folder | Out-Null
            $token = '0123456789abcdef0123456789abcdef'
            [IO.File]::WriteAllText("$folder\request.txt", "$token`n0.2.0.1-beta`nbeta`nhttps://updates.example.test/updates.json`nTabularr-setup.exe`nsetup-outcome-1.txt`n")
            $offer = [Action[string]] { param($version) }
            $withdrawn = [Action] { }
            function State { (Get-Content -LiteralPath (Get-ChildItem -LiteralPath $folder -Filter "answer-$token-*.txt").FullName -TotalCount 1) }
            Invoke-Internal TrayUpdate Look @($env:ROOT, $env:ROOT, $false, $offer, $withdrawn)
            "away: $(State), claimed $(Test-Path -LiteralPath "$folder\claim-$token.txt")"
            Invoke-Internal TrayUpdate Look @($env:ROOT, $env:ROOT, $false, $offer, $withdrawn)
            "away again: $(State), claimed $(Test-Path -LiteralPath "$folder\claim-$token.txt")"
            Invoke-Internal TrayUpdate Look @($env:ROOT, $env:ROOT, $true, $offer, $withdrawn)
            # The icon that claimed checks the installer, which is not there, so it answers failed.
            for ($i = 0; $i -lt 100 -and (State) -ne 'failed'; $i++) { Start-Sleep -Milliseconds 100 }
            "on a screen: $(State)"
            PS1, ['ROOT' => $root]);

        self::assertSame(
            "away: waiting, claimed False\naway again: waiting, claimed False\non a screen: failed",
            $result,
            'Only an icon whose session is on a screen claims the request, and it is the one that checks the installer.',
        );
    }

    /**
     * An icon whose session leaves the screen after it offered the installer, and before its person
     * clicked, takes its offer back and lets the claim go, so the icon of a person at a screen asks. Its
     * own person is asked again when they come back before that.
     */
    public function testAnOfferOfASessionThatLeavesTheScreenIsTakenBackAndMadeAgainOnItsReturn(): void
    {
        $root = $this->createTemporaryDirectory('tray-leaves-the-screen');

        $result = $this->trayCode(<<<'PS1'
            $updates = Join-Path $env:ROOT 'runtime\updates'
            $folder = Join-Path $updates 'tray'
            $program = Join-Path $env:ROOT 'runtime\frankenphp'
            New-Item -ItemType Directory -Force $folder, $program | Out-Null
            # A stand-in for the check of the installer against the update feed, which finds nothing wrong.
            Add-Type -OutputType ConsoleApplication -OutputAssembly "$program\php.exe" -TypeDefinition 'public static class Check { public static int Main() { return 0; } }'
            Add-Type -TypeDefinition 'public static class Seen { public static int Offers; public static int Withdrawals; public static void Offer(string version) { Offers++; } public static void Withdraw() { Withdrawals++; } }'
            [IO.File]::WriteAllText("$updates\Tabularr-setup.exe", 'not started')
            $token = '0123456789abcdef0123456789abcdef'
            [IO.File]::WriteAllText("$folder\request.txt", "$token`n0.2.0.1-beta`nbeta`nhttps://updates.example.test/updates.json`nTabularr-setup.exe`nsetup-outcome-1.txt`n")
            $offer = [Delegate]::CreateDelegate([Action[string]], [Seen], 'Offer')
            $withdrawn = [Delegate]::CreateDelegate([Action], [Seen], 'Withdraw')
            function Look([bool] $onAScreen, [int] $offers) {
                [void] (Invoke-Internal TrayUpdate Look @($env:ROOT, $env:ROOT, $onAScreen, $offer, $withdrawn))
                for ($i = 0; $i -lt 200 -and [Seen]::Offers -lt $offers; $i++) { Start-Sleep -Milliseconds 50 }
                Start-Sleep -Milliseconds 100
                $held = $false
                try { [IO.File]::Open("$updates\Tabularr-setup.exe", 'Open', 'ReadWrite', 'None').Dispose() } catch { $held = $true }
                $state = Get-Content -LiteralPath (Get-ChildItem -LiteralPath $folder -Filter "answer-$token-*.txt").FullName -TotalCount 1
                "$state, claimed $(Test-Path -LiteralPath "$folder\claim-$token.txt"), installer held $held, offered $([Seen]::Offers), taken back $([Seen]::Withdrawals)"
            }
            "asked: $(Look $true 1)"
            "still there: $(Look $true 1)"
            "gone: $(Look $false 1)"
            "still gone: $(Look $false 1)"
            "back: $(Look $true 2)"
            # Nothing is started: the request is taken back, as the service does when its time is up.
            Remove-Item -LiteralPath "$folder\request.txt"
            "over: $(Look $true 2)"
            PS1, ['ROOT' => $root]);

        self::assertSame(
            implode("\n", [
                'asked: asked, claimed True, installer held True, offered 1, taken back 0',
                'still there: asked, claimed True, installer held True, offered 1, taken back 0',
                'gone: waiting, claimed False, installer held False, offered 1, taken back 1',
                'still gone: waiting, claimed False, installer held False, offered 1, taken back 1',
                'back: asked, claimed True, installer held True, offered 2, taken back 1',
                'over: asked, claimed False, installer held False, offered 2, taken back 2',
            ]),
            $result,
        );
    }

    /**
     * A person who signs out, or whose icon is closed, while the installer is offered leaves no claim,
     * so another person's icon asks at once. Once an icon started Setup, no other asks, though Setup
     * closes that icon.
     */
    public function testAnIconThatEndsLetsAnotherAskUntilSetupStarted(): void
    {
        $root = $this->createTemporaryDirectory('tray-ends');
        $folder = $root . '\\runtime\\updates\\tray';
        $token = '0123456789abcdef0123456789abcdef';
        $look = <<<'PS1'
            $updates = Join-Path $env:ROOT 'runtime\updates'
            $folder = Join-Path $updates 'tray'
            $program = Join-Path $env:ROOT 'runtime\frankenphp'
            New-Item -ItemType Directory -Force $folder, $program | Out-Null
            if (-not (Test-Path "$program\php.exe")) { Add-Type -OutputType ConsoleApplication -OutputAssembly "$program\php.exe" -TypeDefinition 'public static class Check { public static int Main() { return 0; } }' }
            Add-Type -TypeDefinition 'public static class Seen { public static int Offers; public static void Offer(string version) { Offers++; } public static void Withdraw() { } }'
            [IO.File]::WriteAllText("$updates\Tabularr-setup.exe", 'not started')
            [IO.File]::WriteAllText("$folder\request.txt", "$env:TOKEN`n0.2.0.1-beta`nbeta`nhttps://updates.example.test/updates.json`nTabularr-setup.exe`nsetup-outcome-1.txt`n")
            [void] (Invoke-Internal TrayUpdate Look @($env:ROOT, $env:ROOT, $true, [Delegate]::CreateDelegate([Action[string]], [Seen], 'Offer'), [Delegate]::CreateDelegate([Action], [Seen], 'Withdraw')))
            for ($i = 0; $i -lt 60 -and [Seen]::Offers -lt 1; $i++) { Start-Sleep -Milliseconds 50 }
            [Console]::Out.WriteLine("offered $([Seen]::Offers), claimed $(Test-Path -LiteralPath "$folder\claim-$env:TOKEN.txt")")
            [Console]::Out.Flush()
            [Diagnostics.Process]::GetCurrentProcess().Kill()
            PS1;
        $icon = function () use ($look, $root, $token): string {
            $process = $this->trayProcess($look, ['ROOT' => $root, 'TOKEN' => $token]);
            $process->run();

            return trim($process->getOutput());
        };

        self::assertSame('offered 1, claimed True', $icon());
        self::assertFileDoesNotExist($folder . '\\claim-' . $token . '.txt', 'The icon was ended with its offer open.');
        self::assertSame('offered 1, claimed True', $icon(), 'The next icon asks.');

        file_put_contents($folder . '\\answer-' . $token . '-9-S-1-5-21-1.txt', "started\nalex\n\n");
        self::assertSame('offered 0, claimed False', $icon(), 'Setup runs.');
    }

    /**
     * A click starts Setup only while the service still asks, and it says that Windows' prompt opens
     * before it looks, so the service never says that nobody answered while Setup starts. A program that
     * writes a file stands in for Setup, with no administrator prompt.
     */
    public function testAClickAfterTheServiceStoppedWaitingStartsNothing(): void
    {
        $root = $this->createTemporaryDirectory('tray-late-click');

        $result = $this->trayCode(<<<'PS1'
            $updates = Join-Path $env:ROOT 'runtime\updates'
            $folder = Join-Path $updates 'tray'
            $program = Join-Path $env:ROOT 'runtime\frankenphp'
            New-Item -ItemType Directory -Force $folder, $program | Out-Null
            Add-Type -OutputType ConsoleApplication -OutputAssembly "$program\php.exe" -TypeDefinition 'public static class Check { public static int Main() { return 0; } }'
            # It writes what the answer file says while it starts, as the service would read it.
            Add-Type -OutputType ConsoleApplication -OutputAssembly "$updates\stand-in.exe" -TypeDefinition 'public static class Setup { public static int Main(string[] a) { foreach (string f in System.IO.Directory.GetFiles(a[0], "answer-*")) { System.IO.File.AppendAllText(a[1], System.IO.File.ReadAllLines(f)[0] + ";"); } return 0; } }'
            [IO.File]::WriteAllText("$updates\Tabularr-setup.exe", 'not started')
            $flags = [System.Reflection.BindingFlags]'Static, Instance, NonPublic'
            $field = $tray.GetType('Tabularr.Tray.TrayUpdate').GetField('ready', $flags)
            # A compiled stand-in, because the program calls it on a thread of its own, where PowerShell has no session.
            Add-Type -TypeDefinition 'public static class Seen { public static void Offer(string version) { } public static void Withdraw() { } }'
            $offer = [Delegate]::CreateDelegate([Action[string]], [Seen], 'Offer')
            $withdrawn = [Delegate]::CreateDelegate([Action], [Seen], 'Withdraw')
            foreach ($case in @(@('waits', '0123456789abcdef0123456789abcdef', $true), @('stopped waiting', 'fedcba9876543210fedcba9876543210', $false))) {
                $token = $case[1]
                Remove-Item -LiteralPath "$updates\started.txt" -ErrorAction SilentlyContinue
                [IO.File]::WriteAllText("$folder\request.txt", "$token`n0.2.0.1-beta`nbeta`nhttps://updates.example.test/updates.json`nTabularr-setup.exe`nsetup-outcome-1.txt`n")
                [void] (Invoke-Internal TrayUpdate Look @($env:ROOT, $env:ROOT, $true, $offer, $withdrawn))
                for ($i = 0; $i -lt 200 -and $null -eq $field.GetValue($null); $i++) { Start-Sleep -Milliseconds 50 }
                $ready = $field.GetValue($null)
                $start = New-Object Diagnostics.ProcessStartInfo "$updates\stand-in.exe", "`"$folder`" `"$updates\started.txt`""
                $start.UseShellExecute = $false
                $start.CreateNoWindow = $true
                $ready.GetType().GetField('Start', $flags).SetValue($ready, $start)
                if (-not $case[2]) { Remove-Item -LiteralPath "$folder\request.txt" }
                [void] (Invoke-Internal TrayUpdate StartOffered @())
                for ($i = 0; $i -lt 30 -and -not (Test-Path -LiteralPath "$updates\started.txt"); $i++) { Start-Sleep -Milliseconds 50 }
                $answer = @(Get-ChildItem -LiteralPath $folder -Filter "answer-$token-*.txt" | ForEach-Object { Get-Content -LiteralPath $_.FullName -TotalCount 1 }) -join ''
                "$($case[0]): started $(Test-Path -LiteralPath "$updates\started.txt"), answer '$answer', claimed $(Test-Path -LiteralPath "$folder\claim-$token.txt")"
                Remove-Item -LiteralPath "$folder\request.txt" -ErrorAction SilentlyContinue
                [void] (Invoke-Internal TrayUpdate Look @($env:ROOT, $env:ROOT, $true, $offer, $withdrawn))
            }
            PS1, ['ROOT' => $root]);

        self::assertSame("waits: started True, answer 'started', claimed True\nstopped waiting: started False, answer '', claimed False", $result);
    }

    /**
     * A session is on a screen when Windows reads it as active, which a remote session that is connected
     * is, or when it is the session at the computer's own screen. A disconnected session is not, and
     * neither is a locked one, whose person would miss the notification. A state Windows did not give
     * counts as on a screen, so nobody goes unasked because the question failed.
     */
    public function testASessionIsOnAScreenWhenItIsActiveOrAtTheComputersScreen(): void
    {
        $cases = [
            'active, a remote session that is connected' => [0, 1, 2, 1, 'True'],
            'disconnected' => [4, 1, 2, 1, 'False'],
            'connected with nobody signed in' => [1, 1, 2, 1, 'False'],
            'the session at the computer\'s own screen' => [4, 1, 1, 1, 'True'],
            'a state Windows did not give' => [-1, 1, 2, 1, 'True'],
            'a remote session that is locked' => [0, 0, 2, 1, 'False'],
            'the computer\'s own screen, locked' => [0, 0, 1, 1, 'False'],
            'a lock Windows did not tell of' => [0, -1, 1, 1, 'True'],
        ];
        $lines = '';
        foreach ($cases as [$state, $flags, $session, $console]) {
            $lines .= "\"\$(Invoke-Internal Native IsOnAScreen @([int] {$state}, [int] {$flags}, [int] {$session}, [uint32] {$console}))\"\n";
        }

        $lines .= '"$(Invoke-Internal Native SessionIsOnAScreen @())"';
        $answers = explode("\n", $this->trayCode($lines));

        self::assertSame(
            array_values(array_map(static fn(array $case): string => $case[4], $cases)),
            array_slice($answers, 0, count($cases)),
            implode(', ', array_keys($cases)),
        );
        self::assertContains($answers[count($cases)] ?? '', ['True', 'False'], 'The session the tests run in is read without an error.');

        $icon = (string) file_get_contents(dirname(__DIR__, 3) . '/deploy/windows/shell/tray/TrayIcon.cs');
        self::assertStringContainsString('TrayUpdate.Look(options.DataDir, Path.GetFullPath(Path.Combine(folder, @"..\..\..")), Native.SessionIsOnAScreen(), ', $icon);
    }
}
