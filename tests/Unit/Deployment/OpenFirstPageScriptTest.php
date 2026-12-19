<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Tests\Support\Temp\CreatesTemporaryDirectories;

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
    use CreatesTemporaryDirectories;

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
     * After an update the app updates its database first, and the page it shows then is not the
     * person's first page, which on a Windows 11 lab guest with two cores still took 6.6 seconds after
     * an update from 0.2.0. So the step waits, within its limit, until the health check says the app
     * serves its pages.
     */
    public function testItWaitsUntilTheAppServesItsPagesNotWhileItUpdatesItsDatabase(): void
    {
        $script = self::read('deploy/windows/open-first-page.ps1');
        $serving = substr($script, (int) strpos($script, 'function Test-ServingPages'), 600);

        self::assertStringContainsString('/api/health', $serving);
        self::assertStringContainsString('Test-TabularrHealthServesPages -StatusCode $health.StatusCode -Content $health.Content', $serving);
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
        $dir = $this->createTemporaryDirectory('open-desktop-first-page');
        mkdir($dir . '/runtime');
        $script = (string) realpath(dirname(__DIR__, 3) . '/deploy/windows/open-desktop-first-page.ps1');
        $process = new Process(['powershell.exe', '-NoProfile', '-NonInteractive', '-ExecutionPolicy', 'Bypass', '-Command',
            ". '" . str_replace("'", "''", $script) . "'; Write-TabularrShutdownIntent -DataDir '" . str_replace("'", "''", $dir) . "'"]);
        $process->setTimeout(60);
        $process->run();
        $intent = (string) @file_get_contents($dir . '/runtime/power-intent');
        $left = glob($dir . '/runtime/*') ?: [];

        self::assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        self::assertMatchesRegularExpression('/^shutdown\n\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\+00:00\n$/', $intent);
        self::assertCount(1, $left, 'Nothing but the intent is left in the runtime folder.');
    }

    /**
     * `/api/health` answers 200 while the app updates its database, with `running` as its status, and
     * the page then is the update's own page. On a Windows 11 lab guest a Desktop update from 0.2.0
     * took that page for the first page after 2.6 seconds, so the step waits for the status `idle`.
     */
    public function testOnlyAnIdleHealthAnswerCountsAsServingPages(): void
    {
        $answer = $this->probeFirstPage(<<<'PS'
            @{
                idle     = Test-TabularrHealthServesPages -StatusCode 200 -Content '{"ok":true,"service":"tabularr","status":"idle"}'
                running  = Test-TabularrHealthServesPages -StatusCode 200 -Content '{"ok":true,"service":"tabularr","status":"running"}'
                stopped  = Test-TabularrHealthServesPages -StatusCode 503 -Content '{"ok":false,"service":"tabularr","status":"stopped"}'
                notJson  = Test-TabularrHealthServesPages -StatusCode 200 -Content 'ok'
            }
            PS);

        self::assertTrue($answer['idle']);
        self::assertFalse($answer['running'], 'A database update is not the first page.');
        self::assertFalse($answer['stopped']);
        self::assertFalse($answer['notJson']);
    }

    /** A Server that is still updating its database once the page step ends is left running, because a stop would end the update. */
    public function testTheDesktopStepNeverStopsADatabaseUpdate(): void
    {
        $script = self::read('deploy/windows/open-desktop-first-page.ps1');
        $page = (int) strpos($script, "-File (Join-Path \$PSScriptRoot 'open-first-page.ps1')");
        $updating = (int) strpos($script, 'if (-not (Test-TabularrServerIdle -DataDir $DataDir)) {');
        $stop = (int) strpos($script, "    Write-TabularrShutdownIntent -DataDir \$DataDir\n");

        self::assertGreaterThan($page, $updating);
        self::assertLessThan($stop, $updating, 'The database update is asked about before the stop.');
        self::assertStringContainsString('updating its database', substr($script, $updating, 400));
    }

    /** @return array<string, mixed> */
    private function probeFirstPage(string $code): array
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            self::markTestSkipped('Setup and its PowerShell run on Windows.');
        }
        $dir = $this->createTemporaryDirectory('open-first-page-probe');
        file_put_contents($dir . '/probe.ps1', implode("\n", [
            '$ErrorActionPreference = "Stop"',
            '. ' . "'" . str_replace("'", "''", (string) realpath(dirname(__DIR__, 3) . '/deploy/windows/app-port.ps1')) . "'",
            '$answer = & {',
            $code,
            '}',
            'ConvertTo-Json -InputObject $answer -Compress',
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

    /**
     * The step keeps the data root it is given. A version that dot-sourced open-first-page.ps1, whose
     * parameters then replaced its own with empty ones, returned at once and silently on a Windows 11
     * lab guest, so no first page was opened.
     */
    public function testTheDesktopStepKeepsTheDataRootItIsGiven(): void
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            self::markTestSkipped('Setup and its PowerShell run on Windows.');
        }
        $dir = $this->createTemporaryDirectory('open-desktop-first-page-root');
        $process = new Process(['powershell.exe', '-NoProfile', '-NonInteractive', '-ExecutionPolicy', 'Bypass', '-File',
            (string) realpath(dirname(__DIR__, 3) . '/deploy/windows/open-desktop-first-page.ps1'),
            '-DataDir', $dir, '-TaskName', 'Tabularr Test Task That Does Not Exist ' . bin2hex(random_bytes(4))]);
        $process->setTimeout(60);
        $process->run();

        self::assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        self::assertStringStartsWith('Could not start the Server to open its first page:', trim($process->getOutput()));
    }
}
