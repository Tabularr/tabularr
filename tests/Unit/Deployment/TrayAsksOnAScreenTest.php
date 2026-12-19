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
     * A session is on a screen when Windows reads it as active, which a remote session that is connected
     * is, or when it is the session at the computer's own screen. A disconnected session is not. A state
     * Windows did not give counts as on a screen, so nobody goes unasked because the question failed.
     */
    public function testASessionIsOnAScreenWhenItIsActiveOrAtTheComputersScreen(): void
    {
        $cases = [
            'active, a remote session that is connected' => [0, 2, 1, 'True'],
            'disconnected' => [4, 2, 1, 'False'],
            'connected with nobody signed in' => [1, 2, 1, 'False'],
            'the session at the computer\'s own screen' => [4, 1, 1, 'True'],
            'a state Windows did not give' => [-1, 2, 1, 'True'],
        ];
        $lines = '';
        foreach ($cases as [$state, $session, $console]) {
            $lines .= "\"\$(Invoke-Internal Native IsOnAScreen @([int] {$state}, [int] {$session}, [uint32] {$console}))\"\n";
        }

        $lines .= '"$(Invoke-Internal Native SessionIsOnAScreen @())"';
        $answers = explode("\n", $this->trayCode($lines));

        self::assertSame(
            array_values(array_map(static fn(array $case): string => $case[3], $cases)),
            array_slice($answers, 0, count($cases)),
            implode(', ', array_keys($cases)),
        );
        self::assertContains($answers[count($cases)] ?? '', ['True', 'False'], 'The session the tests run in is read without an error.');

        $icon = (string) file_get_contents(dirname(__DIR__, 3) . '/deploy/windows/shell/tray/TrayIcon.cs');
        self::assertStringContainsString('TrayUpdate.Look(options.DataDir, Path.GetFullPath(Path.Combine(folder, @"..\..\..")), Native.SessionIsOnAScreen(), ', $icon);
    }
}
