<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use PHPUnit\Framework\TestCase;

/**
 * `deploy/windows/open-first-page.ps1`, which Setup runs at its end to ask Tabularr for its first page.
 *
 * Microsoft Defender reads each new PHP file the first time it is opened, which on a Windows 11 lab
 * guest with two cores made the first page after an install or an update take 15 to 19 seconds,
 * against 3 to 4 seconds on a later start of the same files. Setup asks for the page while its own
 * progress still shows, so the person's first page opens at the later speed, and it ends that step
 * after a limit, so Setup never hangs on an app that does not answer. No protection changes.
 */
final class OpenFirstPageScriptTest extends TestCase
{
    private static function read(string $path): string
    {
        return (string) file_get_contents(dirname(__DIR__, 3) . '/' . $path);
    }

    public function testItAsksForTheFirstPageOnceTabularrAnswersAndStopsAtItsLimit(): void
    {
        $script = self::read('deploy/windows/open-first-page.ps1');

        self::assertMatchesRegularExpression('/\[int\] \$Seconds = 90/', $script);
        self::assertStringContainsString('Test-ServingPages', $script);
        self::assertStringContainsString('Invoke-WebRequest -Uri "http://127.0.0.1:$port/"', $script);
        self::assertStringContainsString('-TimeoutSec $left', $script);
        self::assertStringNotContainsString('Add-MpPreference', $script, 'No protection changes.');
    }

    /** A Windows service install and an update of it ask for the page once the server answers, inside the step Setup's progress shows. */
    public function testTheServiceShapeAsksForItOnceItAnswers(): void
    {
        $postInstall = self::read('deploy/windows/installer/post-install.ps1');
        $answered = (int) strpos($postInstall, 'if ($answered) {');

        self::assertGreaterThan(0, $answered);
        self::assertStringContainsString("open-first-page.ps1') -DataDir \$DataDir", substr($postInstall, $answered, 600));
    }

    /**
     * The first request after new program files waits while Defender reads them, which took longer
     * than 5 seconds on a Windows 11 lab guest with two cores, so a wait that gave each request 5
     * seconds and stopped after 30 called a running server dead and never asked for the first page.
     * Each request now gets the time left of one limit.
     */
    public function testTheWaitForTheFirstAnswerGivesEachRequestTheTimeLeft(): void
    {
        $postInstall = self::read('deploy/windows/installer/post-install.ps1');
        $wait = substr($postInstall, (int) strpos($postInstall, '$answered = $false'), 1200);

        self::assertStringContainsString('$healthDeadline = (Get-Date).AddSeconds(90)', $wait);
        self::assertStringContainsString('-TimeoutSec $left', $wait);
        self::assertStringNotContainsString('-TimeoutSec 5', $wait);

        $script = self::read('deploy/windows/open-first-page.ps1');
        $serving = substr($script, (int) strpos($script, 'function Test-ServingPages'), 600);
        self::assertStringContainsString('-TimeoutSec $left', $serving);
    }

    /**
     * After an update the app answers 503 while it updates its database, and the page it shows then
     * is not the person's first page, which on a Windows 11 lab guest with two cores still took 6.6
     * seconds after an update from 0.2.0. So the step waits, within its limit, until the health
     * check answers 200.
     */
    public function testItWaitsUntilTheAppServesItsPagesNotWhileItUpdatesItsDatabase(): void
    {
        $script = self::read('deploy/windows/open-first-page.ps1');
        $serving = substr($script, (int) strpos($script, 'function Test-ServingPages'), 600);

        self::assertStringContainsString('/api/health', $serving);
        self::assertStringContainsString('.StatusCode -eq 200', $serving);
        self::assertStringContainsString('while (-not (Test-ServingPages)) {', $script);
    }

    /** The Desktop shape's update from the app starts the Server again and asks for the page before Setup ends. */
    public function testTheDesktopUpdateAsksForItAfterStartingTheServerAgain(): void
    {
        $iss = self::read('deploy/windows/installer/tabularr.iss');
        $procedure = substr($iss, (int) strpos($iss, 'procedure StartDesktopAgainAfterInAppUpdate();'), 2400);

        self::assertLessThan(
            (int) strpos($procedure, 'open-first-page.ps1'),
            (int) strpos($procedure, "'/Run /TN"),
            'The Server starts first, and then its first page is asked for.',
        );
        self::assertStringContainsString('ewWaitUntilTerminated', substr($procedure, (int) strpos($procedure, 'open-first-page.ps1')));
    }

    /**
     * A Desktop install starts no Server in Setup, so on a Windows 11 lab guest with two cores the first
     * page a person opened after a fresh install waited about a minute, most of it Defender reading the
     * new files. Every Desktop Setup that Tabularr did not start itself now starts the Server's task
     * inside post-install.ps1's step, while Setup's progress shows, asks for the first page, and then
     * stops the Server again through its power intent, because finishing an install starts nothing.
     */
    public function testADesktopSetupOpensTheFirstPageAndStopsTheServerAgain(): void
    {
        $iss = self::read('deploy/windows/installer/tabularr.iss');
        self::assertStringContainsString("if ShapeIsDesktop() and not IsInAppDesktopUpdate() then\n    Params := Params + ' -OpenFirstPage';", $iss);

        $postInstall = self::read('deploy/windows/installer/post-install.ps1');
        $desktopDone = (int) strpos($postInstall, "Write-Log 'done - nothing is running yet, which is correct for this shape.'");
        $opened = (int) strpos($postInstall, 'if ($OpenFirstPage) {');
        self::assertGreaterThan(0, $opened);
        self::assertLessThan($desktopDone, $opened, 'The page is opened inside the step whose progress shows.');
        self::assertStringContainsString("open-desktop-first-page.ps1') -DataDir \$DataDir", substr($postInstall, $opened, 400));

        $script = self::read('deploy/windows/open-desktop-first-page.ps1');
        $page = (int) strpos($script, "-File (Join-Path \$PSScriptRoot 'open-first-page.ps1')");
        self::assertGreaterThan(0, $page);
        self::assertLessThan($page, (int) strpos($script, 'Start-ScheduledTask -TaskName $TaskName'), 'The Server starts first.');
        self::assertGreaterThan($page, (int) strpos($script, "    Write-TabularrShutdownIntent -DataDir \$DataDir\n"), 'It stops once the page was asked for.');
        self::assertStringContainsString("if (\$wasRunning) {", $script, 'A Server that was running before is left running.');
        self::assertStringNotContainsString('Add-MpPreference', $script, 'No protection changes.');
        self::assertStringNotContainsString('Stop-Process', $script, 'The Server stops through its supervisor, never by a kill.');
    }

    /** The intent is the one the window writes when it cannot ask the page: shutdown and a time, renamed into place. */
    public function testTheServerIsAskedToStopTheWayTheWindowAsksIt(): void
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            self::markTestSkipped('Setup and its PowerShell run on Windows.');
        }
        $dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'open-desktop-first-page-' . bin2hex(random_bytes(4));
        mkdir($dir . '/runtime', 0o777, true);
        $script = (string) realpath(dirname(__DIR__, 3) . '/deploy/windows/open-desktop-first-page.ps1');
        $process = new \Symfony\Component\Process\Process(['powershell.exe', '-NoProfile', '-NonInteractive', '-ExecutionPolicy', 'Bypass', '-Command',
            ". '" . str_replace("'", "''", $script) . "'; Write-TabularrShutdownIntent -DataDir '" . str_replace("'", "''", $dir) . "'"]);
        $process->setTimeout(60);
        $process->run();
        $intent = (string) @file_get_contents($dir . '/runtime/power-intent');
        $left = glob($dir . '/runtime/*') ?: [];
        @unlink($dir . '/runtime/power-intent');
        @rmdir($dir . '/runtime');
        @rmdir($dir);

        self::assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        self::assertMatchesRegularExpression('/^shutdown\n\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\+00:00\n$/', $intent);
        self::assertCount(1, $left, 'Nothing but the intent is left in the runtime folder.');
    }
}
