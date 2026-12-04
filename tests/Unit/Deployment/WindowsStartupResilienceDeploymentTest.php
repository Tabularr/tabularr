<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The Windows install has to survive a start-up failure that only happens sometimes.
 *
 * The failure that produced this file, on 2026-08-17: the installer finished, started the
 * app, and PHP died before FrankenPHP had booted a single thread. *
 * Fatal Error Opcode handlers are unusable due to ASLR. Please setup
 * opcache.file_cache and opcache.file_cache_fallback directives ...
 *
 *. After which run-app.ps1 logged "server exited on its own (status 1); supervisor
 * exiting" and nothing tried again. The install had already announced "the app should be
 * answering". Twelve consecutive starts on the same box afterwards were clean, so the app
 * was one retry away from working for the whole time it was down.
 *
 * Two independent defects, and either alone would have hidden the incident:
 *
 * 1. The bundle compiles OPcache in and enables it, and on Windows a process attaching to
 * an existing opcache segment must find the opcode handlers where the process that
 * created it recorded them. ASLR relocates the image per process, and PHP's answer to
 * that disagreement is to refuse to start. Each server start now has its own segment.
 * 2. Nothing restarted it. `<RestartOnFailure>` in the task manifest does not fire when
 * the ACTION exits non-zero. Measured with a probe task of that exact shape whose
 * action was `cmd /c exit 1`: zero restarts in eight minutes at PT1M x 3. So the
 * logon mode had no restart policy at all.
 *
 * None of these files is executed by any suite (the PowerShell gate in this directory is a
 * lint), so what can be asserted is that the pieces still AGREE and that the reasoning is
 * still written where it was made. Each test names the failure it exists to prevent.
 */
final class WindowsStartupResilienceDeploymentTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /** The supervisor's port report reaches every user-facing Windows start path. */
    public function testStartupIssueIsSharedWithTheInstallerTrayLauncherAndWindow(): void
    {
        $helper = $this->read('deploy/windows/startup-issue.ps1');
        $iss = $this->read('deploy/windows/installer/tabularr.iss');
        $endpoint = $this->read('desktop/src/endpoint.rs');

        self::assertStringContainsString("Join-Path \$DataDir 'runtime\\startup'", $helper);
        self::assertStringContainsString("'startup-issue.txt'", $helper);
        self::assertStringContainsString("Result := DataRootPath() + '\\runtime\\startup\\startup-issue.txt';", $iss);
        self::assertSame(1, substr_count($iss, 'LoadStringsFromFile(StartupIssuePath(), IssueLines)'));
        self::assertStringNotContainsString('runtime\\startup-issue.txt', $iss);
        self::assertStringContainsString('pub const STARTUP_ISSUE_DIR: &str = "startup";', $endpoint);
        self::assertStringContainsString('join("runtime").join(STARTUP_ISSUE_DIR).join(STARTUP_ISSUE_FILE)', $endpoint);
        self::assertStringContainsString('Write-StartupIssue $DataDir', $this->read('deploy/run-app.ps1'));
        self::assertStringContainsString('Write-StartupIssue $DataDir', $this->read('deploy/windows/installer/post-install.ps1'));
        self::assertStringContainsString('"Show Startup Problem"', $this->read('deploy/windows/shell/tray/TrayIcon.cs'));
        $trayFiles = $this->read('deploy/windows/shell/tray/AppFiles.cs');
        self::assertStringContainsString('Path.Combine(dataDir, "runtime", "startup")', $trayFiles);
        self::assertStringContainsString('Path.Combine(folder, "startup-issue.txt")', $trayFiles);
        self::assertStringContainsString('Path.Combine(folder, "served")', $trayFiles);
        self::assertStringContainsString('Read-StartupIssueAfter $DataDir $launchRequestedAt', $this->read('deploy/windows/start-app.ps1'));
        self::assertStringContainsString('endpoint.startup_issue_after(launch_requested_at)', $this->read('desktop/src/main.rs'));
    }

    /** A report from an earlier launch cannot prevent a new start request. */
    public function testAStaleStartupIssueDoesNotRefuseTheNextLaunch(): void
    {
        $launcher = $this->executableText('deploy/windows/start-app.ps1');
        $window = $this->read('desktop/src/main.rs');

        self::assertStringNotContainsString('Read-StartupIssue $DataDir', $launcher);
        self::assertStringContainsString('$launchRequestedAt = [DateTime]::UtcNow', $launcher);
        self::assertStringContainsString('$written -le $After.ToUniversalTime()', $this->read('deploy/windows/startup-issue.ps1'));
        self::assertStringNotContainsString('if let Some(issue) = endpoint.startup_issue() {', $window);
        self::assertStringContainsString('let launch_requested_at = std::time::SystemTime::now();', $window);
    }

    /**
     * The supervisor stops the server through the admin socket the Caddyfile names, and
     * neither it nor the installer chooses a TCP port for the admin endpoint.
     */
    public function testTheSupervisorStopsTheServerThroughTheAdminSocket(): void
    {
        $installer = $this->read('deploy/windows/installer/post-install.ps1');
        $supervisor = $this->read('deploy/run-app.ps1');

        $windowsScripts = array_map('basename', glob(dirname(__DIR__, 3) . '/deploy/windows/*.ps1') ?: []);
        self::assertNotSame([], $windowsScripts);
        self::assertNotContains('admin-port.ps1', $windowsScripts, 'the admin port selector is gone');
        foreach (['installer' => $installer, 'supervisor' => $supervisor] as $name => $script) {
            self::assertStringNotContainsString('--admin-port', $script, "the {$name} still renders an admin port");
            self::assertStringNotContainsString('Select-AdminPort', $script, "the {$name} still selects an admin port");
        }
        self::assertStringNotContainsString('AdminEndpoint', $supervisor);
        self::assertStringContainsString("@('stop', '--config', (Format-CommandArgument \$Caddyfile))", $supervisor);
        self::assertStringContainsString('$script:AdminSocketConfigured = $caddyText -match', $supervisor);
        self::assertStringContainsString('$managesCaddyfile', $supervisor);
        self::assertStringContainsString('Join-Path $runtimeDir \'Caddyfile\'', $supervisor);
        self::assertStringContainsString('Prepare-Caddyfile', $supervisor);
    }

    /**
     * A port held during an install still leaves a supervisor registered.
     *
     * PrepareToInstall unregisters the old task before post-install.ps1 runs, and the port
     * check used to throw. On 2026-11-07 wslrelay.exe held [::1]:7676 during an upgrade, and
     * the machine was left with no service and no task. The tray grayed out Start, Restart and
     * Stop, and the window reported schtasks' "The system cannot find the file specified".
     */
    public function testAPortHeldDuringInstallStillRegistersTheSupervisor(): void
    {
        $postInstall = $this->executableText('deploy/windows/installer/post-install.ps1');
        $setup = $this->read('deploy/windows/installer/tabularr.iss');

        self::assertStringNotContainsString(
            'A port Tabularr needs became unavailable',
            $postInstall,
            'post-install.ps1 throws on a held port again, after the old supervisor is gone.',
        );
        self::assertStringContainsString('$portHeld = ($checkExit -eq 3)', $postInstall);
        self::assertStringContainsString('$code = 3', $postInstall);

        $check = strpos($postInstall, '$portHeld = ($checkExit -eq 3)');
        $register = strpos($postInstall, 'registering the per-user task');
        $exit = strpos($postInstall, 'function Exit-PostInstall');
        self::assertNotFalse($check);
        self::assertNotFalse($register);
        self::assertNotFalse($exit);
        self::assertLessThan($register, $check, 'The port check must come before registration and must not end the run.');
        self::assertLessThan($exit, $register, 'Exit-PostInstall is the end of a finished install, after registration.');

        self::assertMatchesRegularExpression(
            '/if ResultCode = 3 then\s+begin\s+ReportPortHeld\(\);\s+Exit;/',
            $setup,
            'The installer reports a finished install with a held port as a failed one.',
        );
        self::assertStringContainsString('PostInstallPortHeldExitCode = 12;', $setup);

        // The server waits for a held port, so nothing that registers it may refuse one.
        foreach (['deploy/windows/install-logon-task.ps1', 'deploy/windows/install-service.ps1'] as $script) {
            self::assertStringNotContainsString('check-port', $this->executableText($script), $script . ' stops on a held port again, after the old supervisor is gone.');
        }
    }

    /** A service starts by itself once the port is free, and the Desktop shape waits for a person, so each is told what is true. */
    public function testAHeldPortSaysHowEachShapeStarts(): void
    {
        $postInstall = $this->executableText('deploy/windows/installer/post-install.ps1');
        $setup = $this->read('deploy/windows/installer/tabularr.iss');

        self::assertMatchesRegularExpression('/if \(\$isDesktopShape\) \{\s+Write-Log \'close that program, then open Tabularr\.\'\s+\} else \{\s+Write-Log \'Tabularr starts by itself once the port is free\.\'/', $postInstall);
        self::assertMatchesRegularExpression('/if SelectedShapeIsTask\(\) then\s+Ending := \'Close that program, then open \{#AppName\}\.\'\s+\/\/[^\n]+\s+else if Pos\(\'starts by itself\', IssueText\) > 0 then\s+Ending := \'\'\s+else\s+Ending := \'\{#AppName\} starts by itself once the port is free\.\';/', $setup);
        self::assertLessThan(strpos($postInstall, '-WinSw $winSw'), strpos($postInstall, '$registeredAt = [DateTime]::UtcNow'));
        self::assertMatchesRegularExpression('/\$answer = Wait-StartupAnswer \$DataDir \$registeredAt 45\s+if \(\$answer -ne \'served\'\)/', $postInstall);
    }

    /** A failed step leaves nothing registered that could run the app, so Setup's last page neither says it finished nor offers to open it. */
    public function testTheLastPageAfterAFailedStepSaysSo(): void
    {
        $setup = $this->read('deploy/windows/installer/tabularr.iss');

        self::assertMatchesRegularExpression(
            '/if \(PostInstallExitCode = PostInstallNotStartedExitCode\) or \(PostInstallExitCode = PostInstallFailedExitCode\) then\s+ShowUnfinishedSetup\(\)\s+else\s+ShowFinishedPage\(\);/',
            $setup,
        );
        $start = (int) strpos($setup, 'procedure ShowUnfinishedSetup();');
        $page = substr($setup, $start, (int) strpos($setup, "\nend;\n", $start) - $start);
        self::assertStringContainsString('WizardForm.FinishedLabel.Caption := ', $page);
        self::assertStringContainsString('WizardForm.RunList.Checked[I] := False;', $page);
        self::assertStringNotContainsString('has finished', $page);
    }

    /** A step of post-install.ps1 that fails leaves its reason where the dialog, the window, and the tray read it. */
    public function testAFailedStepLeavesItsReason(): void
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            self::markTestSkipped('post-install.ps1 runs under Windows PowerShell.');
        }

        $source = $this->read('deploy/windows/installer/post-install.ps1');
        $start = strpos($source, '$script:issueFolderReady = $false');
        self::assertIsInt($start);
        $trap = substr($source, $start, (int) strpos($source, "\n}\n", $start) + 3 - $start);
        self::assertLessThan(strpos($source, '$script:issueFolderReady = $true'), strpos($source, 'Initialize-StartupIssueFolder $DataDir'));
        self::assertLessThan(strpos($source, 'checking the bundled runtime loads'), strpos($source, '$script:issueFolderReady = $true'));

        foreach (['$true', '$false'] as $ready) {
            $dir = $this->createTemporaryDirectory('post-install-failure');
            file_put_contents($dir . '/step.ps1', implode("\n", [
                '$ErrorActionPreference = "Stop"',
                '$DataDir = $PSScriptRoot',
                '. "' . dirname(__DIR__, 3) . '/deploy/windows/startup-issue.ps1' . '"',
                $trap,
                '$script:issueFolderReady = ' . $ready,
                'function Invoke-Step { throw "The step could not be done." }',
                'Invoke-Step',
                'Set-Content -LiteralPath (Join-Path $PSScriptRoot "after.txt") -Value "reached"',
                '',
            ]));
            $process = new Process(['powershell.exe', '-NoProfile', '-NonInteractive', '-ExecutionPolicy', 'Bypass', '-File', $dir . '/step.ps1']);
            $process->setTimeout(null);
            $process->run();

            self::assertSame(1, $process->getExitCode(), $process->getOutput() . $process->getErrorOutput());
            self::assertStringContainsString('The step could not be done.', $process->getOutput());
            self::assertFileDoesNotExist($dir . '/after.txt');
            $issue = $dir . '/runtime/startup/startup-issue.txt';
            self::assertSame($ready === '$true', is_file($issue), 'Only a folder the close has reset may hold a report.');
            if (is_file($issue)) {
                self::assertStringContainsString('The step could not be done.', (string) file_get_contents($issue));
            }
        }
    }

    /** The start from the Start menu shows a report as soon as there is one, instead of after 90 looks at the port. */
    public function testAStartShowsAReportWhileItWaits(): void
    {
        $start = $this->executableText('deploy/windows/start-app.ps1');
        $loop = (int) strpos($start, 'while ($waited.Elapsed.TotalSeconds -lt 90)');

        self::assertGreaterThan(0, $loop);
        $body = substr($start, $loop, (int) strpos($start, 'if (-not $answered)', $loop) - $loop);
        self::assertStringContainsString('Read-StartupIssueAfter $DataDir $launchRequestedAt', $body);
        self::assertStringContainsString("Show-Message \$startupIssue 'Error'", $body);
    }

    /**
     * A machine with nothing registered says the install did not finish.
     *
     * Before this, the tray grayed out every control with no word of why, and the window ran
     * `schtasks /Run` for a task that did not exist.
     */
    public function testAnUnfinishedInstallIsNamedByTheTrayAndTheWindow(): void
    {
        $tray = $this->read('deploy/windows/shell/tray/TrayIcon.cs');
        $endpoint = $this->read('desktop/src/endpoint.rs');

        self::assertStringContainsString('@"..\..\..\unins000.exe"', $tray);
        self::assertStringContainsString('"Setup did not finish"', $tray);
        self::assertStringContainsString('Run the Tabularr setup again to finish the install.', $tray);
        self::assertMatchesRegularExpression(
            '/InstallShape::None => Ok\(StartAnswer::Complained\(nothing_to_start\(/',
            $endpoint,
            'The window runs schtasks for a task that is not registered.',
        );
        self::assertStringContainsString('Run the Tabularr setup again to finish the install.', $endpoint);
    }

    public function testCaddyRenderFailureKeepsThePreviousRuntimeConfiguration(): void
    {
        $supervisor = $this->read('deploy/run-app.ps1');

        self::assertStringContainsString('$render --write 2>&1', $supervisor);
        self::assertStringContainsString('Using the existing Caddyfile', $supervisor);
        self::assertStringContainsString('keepStartupIssueWhileServing', $supervisor);
        self::assertStringContainsString('Test-Path -LiteralPath $Caddyfile', $supervisor);
    }

    public function testTheAppPortProbeBypassesTheProxy(): void
    {
        $probe = $this->read('deploy/windows/app-port.ps1');

        self::assertStringContainsString('-Proxy $null', $probe);
    }

    private function read(string $file): string
    {
        $contents = (string) file_get_contents(dirname(__DIR__, 3) . '/' . $file);
        self::assertNotSame('', $contents, $file . ' is missing or empty.');

        return $contents;
    }

    /**
 * A PowerShell file with its comments stripped.
 *
 * Needed by any assertion of the form "this script no longer SAYS X", because the line
 * these scripts delete is the line their comment then quotes to explain why. This test
 * class tripped over exactly that: post-install.ps1's replacement comment opens by
 * quoting the sentence the assertion forbids. Same rule as
 * {@see PowerShellScriptsAreAsciiOutsideCommentsTest}.
 */
    private function executableText(string $file): string
    {
        $lines = [];
        $inBlockComment = false;
        foreach (explode("\n", $this->read($file)) as $line) {
            $trimmed = ltrim($line);

            if ($inBlockComment) {
                if (str_contains($line, '#>')) {
                    $inBlockComment = false;
                }
                continue;
            }
            if (str_starts_with($trimmed, '<#')) {
                $inBlockComment = !str_contains($line, '#>');
                continue;
            }
            if (str_starts_with($trimmed, '#')) {
                continue;
            }

            $lines[] = $line;
        }

        return implode("\n", $lines);
    }

    /**
     * Every server start opens an OPcache segment of its own, so it never opens one an older
     * server created and never meets that server's opcode handlers. The id is rendered,
     * because it has to be new on each start, and the template carries the placeholder.
     */
    public function testEveryServerStartGetsItsOwnOpcacheSegment(): void
    {
        $ini = $this->read('deploy/php.windows.ini');
        $renderer = $this->read('deploy/render-php-ini.ps1');

        self::assertStringContainsString('{{OPCACHE_CACHE_ID}}', $ini);
        self::assertDoesNotMatchRegularExpression('/^\s*opcache\.cache_id\s*=/m', $ini);
        self::assertStringContainsString("\$cacheId = 'tabularr-' + [guid]::NewGuid()", $renderer);
        self::assertStringContainsString('"opcache.cache_id = $cacheId"', $renderer);
        self::assertStringContainsString("Replace('{{OPCACHE_CACHE_ID}}', \$opcacheLines)", $renderer);
    }

    /**
     * The supervisor renders the ini inside its launch loop, so a restart, an in-app restart
     * and the respawn after a crash each open a new segment, and it logs the id in its own log.
     */
    public function testEveryLaunchOfTheSupervisorRendersAndLogsANewSegment(): void
    {
        $script = $this->read('deploy/run-app.ps1');
        $loop = strpos($script, "
while (\$true) {");
        $render = strpos($script, 'Initialize-PhpIni $FrankenPhp');
        $launch = strpos($script, '$server = Start-Process @launchArguments');

        self::assertNotFalse($loop);
        self::assertTrue($loop < $render && $render < $launch, 'the render sits between the top of the launch loop and the launch');
        self::assertStringContainsString('Write-Log "OPcache segment: ', $script);
    }

    /**
     * Neither file sets an OPcache file cache. Two PHP threads filling a cold one at once
     * crashed 11 of 16 first starts on a Windows 11 lab clone with 0xC0000005.
     */
    public function testNoOpcacheFileCacheIsConfigured(): void
    {
        $ini = $this->read('deploy/php.windows.ini');
        $renderer = $this->read('deploy/render-php-ini.ps1');

        self::assertDoesNotMatchRegularExpression('/^\s*opcache\.file_cache/m', $ini);
        self::assertStringNotContainsString('opcache.file_cache', $renderer);
        self::assertStringNotContainsString('{{OPCACHE_FILE_CACHE}}', $ini . $renderer);
    }

    /**
 * The template is BOM-less UTF-8 and the result is written as UTF-8, so the READ has to
 * say so too.
 *
 * PowerShell 5.1's `Get-Content -Raw` decodes with the ANSI codepage, and the rendered
 * php.ini on the failing box had every em dash in its comments expanded into three
 * mojibake characters. Inert to PHP, all of it comment text. And read by a person who
 * has just opened the file because the app would not start, which is the worst possible
 * moment to look unreliable.
 */
    public function testTheRendererReadsTheTemplateAsUtf8(): void
    {
        $renderer = $this->read('deploy/render-php-ini.ps1');

        self::assertStringContainsString(
            'Get-Content -Path $template -Raw -Encoding UTF8',
            $renderer,
            'deploy/render-php-ini.ps1 reads the template without an encoding again, so PS 5.1 '
            . 'decodes BOM-less UTF-8 as ANSI and re-encodes the mojibake into the rendered ini.',
        );
    }

    /**
 * A server that died on its own gets started again.
 *
 * This is the whole difference between an intermittent fatal and an install that is
 * down until the next logon. The budget is bounded so that a permanent fault (a held
 * port, a docroot that is gone) still ends in a legible failure rather than a line
 * rewritten into the log forever.
 */
    public function testTheSupervisorRestartsAServerThatExitedOnItsOwn(): void
    {
        $supervisor = $this->read('deploy/run-app.ps1');

        self::assertStringContainsString(
            '$maxConsecutiveFailedStarts',
            $supervisor,
            'deploy/run-app.ps1 no longer bounds its restart attempts, so either it gives up on '
            . 'the first failure (the 2026-08-17 incident) or it retries a permanent fault forever.',
        );
        self::assertStringContainsString(
            '$consecutiveFailedStarts++',
            $supervisor,
            'deploy/run-app.ps1 no longer counts consecutive failed starts.',
        );
        self::assertStringContainsString(
            "\$intent = 'relaunch'",
            $supervisor,
            'deploy/run-app.ps1 no longer routes a crashed server back through the restart path, '
            . 'which is what clears the DETACHED children the dead server left holding its lease '
            . 'and, sometimes, its port.',
        );

        // The give-up path must still exist, and must still be the ONLY exit on this branch.
        self::assertStringContainsString(
            'times in a row; supervisor exiting',
            $supervisor,
            'deploy/run-app.ps1 no longer reports how many starts it tried before giving up. '
            . '"Exiting" without that number is indistinguishable from giving up immediately, '
            . 'which is the behavior this replaced.',
        );
    }

    /**
 * Giving up must still take the whole app down.
 *
 * The app spawns its scheduler and task workers DETACHED, so they are not in the
 * server's process tree and no kill of the server reaches them. Every other way out
 * of the supervisor loop sweeps them. Shutdown, in-app restart, and the crash
 * backoff, which routes through `$intent = 'relaunch'` for exactly this reason. But
 * the exhausted-budget branch exits from inside the loop and skipped the sweep it
 * never reached. That leaves a scheduler holding its lease and executing scheduled
 * tasks against an install whose web tier is gone, until the next logon.
 *
 * Asserted on the give-up block specifically, not on the file: `Stop-DetachedChildren`
 * appears several times in this script, and a match anywhere else proves nothing
 * about this exit.
 */
    public function testGivingUpStopsTheDetachedChildrenToo(): void
    {
        $supervisor = $this->read('deploy/run-app.ps1');

        $start = strpos($supervisor, 'times in a row; supervisor exiting');
        self::assertNotFalse($start, 'the give-up branch is gone; the test above explains why it must not be.');

        $end = strpos($supervisor, 'exit $code', $start);
        self::assertNotFalse($end, 'the give-up branch no longer exits with the server status.');

        self::assertStringContainsString(
            'Stop-DetachedChildren',
            substr($supervisor, $start, $end - $start),
            'deploy/run-app.ps1 gives up without sweeping the detached children, so a scheduler '
            . 'outlives the app it belongs to and keeps running scheduled tasks headless.',
        );
    }

    /**
 * The installer must ask before it announces.
 *
 * Its closing line read "the app should be answering on http://localhost:PORT" and was
 * printed unconditionally. Including on the install whose server had died eight seconds
 * earlier, one line below its own warning that the task was 'Ready' rather than Running.
 * "Should be" is the wrong verb for an installer's last sentence.
 *
 * Non-fatal when nothing answers: a `/VERYSILENT` install with nobody signed in cannot
 * start a logon task at all, and that is a correct install. The point is to stop
 * guessing, not to start refusing.
 */
    public function testPostInstallChecksTheAppAnswersBeforeSayingSo(): void
    {
        $postInstall = $this->read('deploy/windows/installer/post-install.ps1');

        // Executable lines only: the comment that replaced it opens by quoting it.
        self::assertStringNotContainsString(
            'the app should be answering',
            $this->executableText('deploy/windows/installer/post-install.ps1'),
            'post-install.ps1 announces the app without asking it. That sentence was the last '
            . 'line of an install whose server was already dead.',
        );
        self::assertStringContainsString(
            'Invoke-WebRequest -Uri "http://127.0.0.1:$Port/"',
            $postInstall,
            'post-install.ps1 no longer probes the port before reporting the install done.',
        );
        self::assertStringContainsString(
            'if ($_.Exception.Response)',
            $postInstall,
            'post-install.ps1 treats any non-200 as "not answering". The app redirects to /login '
            . 'and may answer 401 - both of which arrive as exceptions, and both of which prove a '
            . 'server is there. Only a transport failure means nothing is listening.',
        );
        self::assertStringContainsString(
            'tabularr.server.err.log',
            $postInstall,
            'post-install.ps1 no longer names the log that holds what the server said. That log '
            . 'had the whole diagnosis in it and nothing pointed at it.',
        );
    }

    /**
 * The manifest must not go back to claiming Task Scheduler covers this.
 *
 * It said `<RestartOnFailure>` "only fires when the action exits non-zero", which is the
 * opposite of what it does, and that sentence is why the logon mode went four months
 * with no restart policy while looking like it had one. Measured, not reasoned: a probe
 * task with Interval PT1M and Count 3 whose action was `cmd /c exit 1` was restarted
 * zero times in eight minutes.
 */
    public function testTheTaskManifestSaysWhereTheRestartPolicyActuallyLives(): void
    {
        $manifest = $this->read('deploy/windows/tabularr-task.xml');

        self::assertStringContainsString(
            'does not fire when the ACTION exits non-zero',
            $manifest,
            'deploy/windows/tabularr-task.xml no longer records that <RestartOnFailure> does '
            . 'not cover a non-zero action exit. That belief is what left a transient start-up '
            . 'failure permanent.',
        );
        self::assertStringContainsString(
            'deploy\\run-app.ps1',
            $manifest,
            'deploy/windows/tabularr-task.xml no longer names the supervisor as the thing '
            . 'that restarts a crashed server, so the next reader has to rediscover that Task '
            . "Scheduler's setting is not it.",
        );
    }
}
