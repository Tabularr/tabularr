<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use PHPUnit\Framework\TestCase;

/**
 * The user-session install mode, held together across four languages that never see each
 * other: an Inno Setup script, two PowerShell scripts, and a Task Scheduler XML manifest.
 *
 * None of them is executed by any suite here. The PowerShell gate in this directory is a
 * lint. So what can be asserted is that they still AGREE, and that the handful of
 * decisions with no second chance are still written down where they were made. Each test
 * below is one of those decisions, and each names the failure it exists to prevent.
 *
 * @see docs/NETWORK_STORAGE.md
 */
final class LogonTaskDeploymentTest extends TestCase
{
    /** The three modes the installer can register, spelled the way every layer spells them. */
    private const array SHAPES = ['service', 'desktop'];

    private function read(string $file): string
    {
        $contents = (string) file_get_contents(dirname(__DIR__, 3) . '/' . $file);
        self::assertNotSame('', $contents, $file . ' is missing or empty.');

        return $contents;
    }

    /**
 * A PowerShell file's executable lines only.
 *
 * Every one of these scripts keeps its reasoning in comments, and the reasoning names
 * the very idioms these tests forbid. "never `/inheritance:r` with `/T`" would fail a
 * naive scan for `/inheritance:r`, which is the kind of gate that gets deleted rather
 * than obeyed. Same comment rule as
 * {@see PowerShellScriptsAreAsciiOutsideCommentsTest}.
 *
 * @return list<string>
 */
    private function executableLines(string $file): array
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
            if ($trimmed === '' || str_starts_with($trimmed, '#')) {
                continue;
            }

            $lines[] = $line;
        }

        return $lines;
    }

    /**
 * An XML document's real markup, with `<!-- ... -->` removed.
 *
 * Same reason as {@see self::executableLines()}: these templates keep their reasoning in
 * comments, and the reasoning names the constructs the tests forbid.
 */
    private function withoutXmlComments(string $xml): string
    {
        return (string) preg_replace('/<!--.*?-->/s', '', $xml);
    }

    /**
 * The one line in the task manifest that must never be "improved".
 *
 * UAC hands an administrator two tokens, and drive mappings belong to the unelevated
 * one. Which is precisely what EnableLinkedConnections exists to change, and precisely
 * why raising this to HighestAvailable would stop the app seeing the `Z:` this whole
 * mode was built to reach. It would break silently, only for administrators, which is
 * most home installs, and the symptom would be indistinguishable from the service-mode
 * problem the user was trying to escape.
 */
    public function testTheLogonTaskRunsUnelevated(): void
    {
        $manifest = $this->read('deploy/windows/tabularr-task.xml');

        self::assertStringContainsString(
            '<RunLevel>LeastPrivilege</RunLevel>',
            $manifest,
            'The logon task must run at LeastPrivilege. An elevated token does not carry the '
            . 'drive mappings this install mode exists to reach.',
        );
        // The element, not the word: the comment above it explains at length why
        // HighestAvailable is wrong here, and a scan that could not tell the explanation
        // from the mistake would have to be answered by deleting the explanation.
        self::assertStringNotContainsString(
            '<RunLevel>HighestAvailable</RunLevel>',
            $manifest,
            'HighestAvailable would give the task an elevated token, whose DOS-device namespace '
            . 'has none of the mappings the user made in their own session.',
        );
        // InteractiveToken is the other half: it borrows the session's existing token rather
        // than logging the account on again, which is what keeps the mounts attached.
        self::assertStringContainsString('<LogonType>InteractiveToken</LogonType>', $manifest);
    }

    /**
 * The task must supervise, not serve.
 *
 * Pointing a launcher straight at frankenphp is the recurring mistake in this
 * deployment: the app cannot stop itself, so the in-app Restart and Shut down buttons
 * write a power-intent file that only `run-app.ps1` reads. Skip the supervisor and both
 * buttons appear to work and do nothing at all.
 */
    public function testTheLogonTaskLaunchesTheSupervisorAndNotTheServer(): void
    {
        $manifest = $this->read('deploy/windows/tabularr-task.xml');

        self::assertStringContainsString('run-app.ps1', $manifest);
        self::assertStringNotContainsString(
            '<Command>{{FRANKENPHP_EXE}}</Command>',
            $manifest,
            'The task action must be run-app.ps1, which owns the power-intent protocol '
            . '(docs/PROCESS_LIFECYCLE.md), not frankenphp itself.',
        );
    }

    /**
 * Task Scheduler's default execution time limit is three days, after which it
 * terminates the action. For a scheduled backup that is a safety net; for a server it
 * is an outage every 72 hours whose cause is in a log nobody is reading.
 */
    public function testTheLogonTaskHasNoExecutionTimeLimit(): void
    {
        self::assertStringContainsString(
            '<ExecutionTimeLimit>PT0S</ExecutionTimeLimit>',
            $this->read('deploy/windows/tabularr-task.xml'),
            'PT0S means no limit. Without it Task Scheduler stops the app after three days.',
        );
    }

    /**
 * Every argument the manifest passes has to be a parameter `run-app.ps1` declares.
 *
 * PowerShell's failure here is loud but late: the supervisor exits before starting
 * anything, at logon, into a log the user has no reason to look at yet. And the two
 * flags this mode adds exist precisely because that log is the ONLY channel. One hides
 * the console window, the other creates the file being read.
 */
    public function testTheSupervisorDeclaresEveryParameterTheManifestsPass(): void
    {
        $runApp = $this->read('deploy/run-app.ps1');

        foreach (['LogFile', 'HideConsole', 'InstallShape'] as $parameter) {
            self::assertMatchesRegularExpression(
                '/^\s*(\[[^\]]+\]\s*)*\$' . $parameter . '\b/m',
                $runApp,
                'deploy/run-app.ps1 must declare a -' . $parameter . ' parameter; a manifest passes it.',
            );
        }

        $taskManifest = $this->read('deploy/windows/tabularr-task.xml');
        foreach (['-LogFile', '-HideConsole', '-InstallShape desktop'] as $argument) {
            self::assertStringContainsString($argument, $taskManifest);
        }

        // The service manifest passes the shape too, and only the shape: WinSW's <logpath>
        // already captures the output, and a service has no desktop to paint a console on.
        self::assertStringContainsString('-InstallShape service', $this->read('deploy/windows/tabularr.xml'));

        // And it must be the SAME file WinSW writes in the other mode. Both READMEs and
        // the user guide tell an operator to read tabularr.out.log when the app will
        // not start; a logon-mode install that wrote somewhere else would make every one of
        // those sentences quietly wrong for half the installs.
        self::assertStringContainsString(
            "Join-Path \$DataDir 'logs\\tabularr.out.log'",
            $this->read('deploy/windows/install-logon-task.ps1'),
        );
    }

    /**
 * One vocabulary for the shape, across the wizard, the finishing script and the app.
 *
 * The .iss builds `-Shape <word>` as a string and post-install.ps1 validates it with a
 * ValidateSet; a disagreement is a PowerShell parameter-binding error at the very end
 * of an install, reported to the user as "configuring the service failed (exit 1)".
 * {@see \App\Core\Lifecycle\InstallShape} reads the same two words out of the
 * environment, which is the third place they must match.
 */
    public function testTheInstallerScriptAndTheAppAgreeOnTheShapeWords(): void
    {
        $postInstall = $this->read('deploy/windows/installer/post-install.ps1');

        self::assertMatchesRegularExpression(
            "/ValidateSet\('service', 'desktop'\)\]\s*\[string\]\s*\\\$Shape/",
            $postInstall,
            'post-install.ps1 must accept exactly the shapes the installer can emit.',
        );

        $iss = $this->read('deploy/windows/installer/tabularr.iss');
        self::assertStringContainsString("Params + ' -Shape ' + SelectedShape()", $iss);

        foreach (self::SHAPES as $shape) {
            self::assertStringContainsString(
                "Result := '" . $shape . "'",
                $iss,
                'The installer must be able to select ' . $shape . '.',
            );
            self::assertStringContainsString(
                "case " . ucfirst($shape) . " = '" . $shape . "';",
                $this->read('src/Core/Lifecycle/InstallShape.php'),
                'App\Core\Lifecycle\InstallShape must know the ' . $shape . ' shape.',
            );
        }

        // Both manifests hard-code their shape, because each serves exactly one. There
        // is nothing left to vary. A placeholder here was what the retired logon/app
        // split needed.
        self::assertStringContainsString(
            '-InstallShape service',
            $this->read('deploy/windows/tabularr.xml'),
        );
        self::assertStringContainsString(
            '-InstallShape desktop',
            $this->read('deploy/windows/tabularr-task.xml'),
        );
    }

    /**
     * The retired mode words must not come back anywhere that acts on them.
     *
     * `logon` and `app` named two installs that are now one Desktop shape. Every place
     * that branched on them has been rewritten, and a reintroduced branch would be worse
 * than a compile error: the words still read naturally, so a plausible-looking
 * `if ($Shape -eq 'app')` would simply never fire, and whatever it guarded would silently
 * stop happening.
 *
 * Comments are stripped first, the same rule {@see self::executableLines()} applies
 * throughout: every one of these files EXPLAINS the retirement, naming the old words to
 * say why they are gone. A scan that could not tell the explanation from the mistake
 * would have to be answered by deleting the explanation.
 */
    public function testTheRetiredModeWordsAreGoneFromEveryPlaceThatBranchedOnThem(): void
    {
        $scripts = [
            'deploy/windows/app-port.ps1',
            'deploy/windows/start-app.ps1',
            'deploy/windows/install-logon-task.ps1',
            'deploy/windows/installer/post-install.ps1',
            'deploy/run-app.ps1',
        ];

        foreach ($scripts as $script) {
            $executable = implode("\n", $this->executableLines($script));

            foreach (["'logon'", "'app'"] as $retired) {
                self::assertStringNotContainsString(
                    $retired,
                    $executable,
                    $script . ' still branches on ' . $retired . '. That install shape no longer '
                    . 'exists, so the branch can never be taken and whatever it guards is dead.',
                );
            }
        }

        // run-app.ps1's ValidateSet is the one place a retired word would be REFUSED rather
        // than ignored, and refusing is correct: it means an old task manifest survived an
        // upgrade, which is a broken install worth reporting rather than one to carry.
        self::assertStringContainsString(
            "[ValidateSet('', 'service', 'desktop')]",
            $this->read('deploy/run-app.ps1'),
            'The supervisor must accept exactly the two shapes and nothing else.',
        );
    }

    /**
     * The desktop shape's task has no trigger, and nothing may render it one.
     *
     * The trigger was the whole difference between the `logon` and `app` modes, and
     * therefore the thing every layer of this deployment keyed its detection off. Both
     * modes are gone: the task is registered triggerless, always, and "start the Server
     * when I sign in" is a per-user Startup shortcut instead.
 *
 * A trigger creeping back would not fail loudly. It would start a Server at every sign-in
 * for users who never asked for one, and the setting they DID use would go on reporting
 * whatever the shortcut says. Two mechanisms for one behavior, disagreeing.
 */
    public function testTheTaskIsRegisteredWithoutAnyTrigger(): void
    {
        $manifest = $this->read('deploy/windows/tabularr-task.xml');
        $script = $this->read('deploy/windows/install-logon-task.ps1');

        // Comments stripped first, the same rule {@see self::executableLines()} applies to
        // the PowerShell files: this template's header EXPLAINS the retirement, naming
        // `<LogonTrigger>` to say why there is not one. A scan that could not tell the
        // explanation from the mistake would have to be answered by deleting the explanation,
        // which is how a gate stops being read.
        $body = $this->withoutXmlComments($manifest);

        self::assertStringContainsString(
            '<Triggers />',
            $body,
            'The element must be PRESENT and empty: Task Scheduler places <Triggers> between '
            . '<RegistrationInfo> and <Principals> and rejects a manifest without it.',
        );
        self::assertStringNotContainsString(
            '<LogonTrigger>',
            $body,
            'A logon trigger would start the Server at sign-in for everyone, behind the back '
            . 'of the setting that is supposed to decide that.',
        );

        // And the renderer must have no way to put one back.
        self::assertStringNotContainsString(
            '{{TRIGGERS}}',
            $manifest,
            'The trigger is no longer substituted; a placeholder here would be unrendered text.',
        );
        self::assertStringNotContainsString(
            '<LogonTrigger>',
            implode("\n", $this->executableLines('deploy/windows/install-logon-task.ps1')),
            'install-logon-task.ps1 must not be able to render a trigger at all.',
        );

        // Nothing may ship with a placeholder still in it. A literal `-DataDir "{{DATA_ROOT}}"`
        // binds the braces as a path, so the supervisor would exit before starting anything,
        // at the least visible moment there is.
        self::assertStringContainsString(
            'still contains the placeholder',
            $script,
            'install-logon-task.ps1 must fail loudly on an unsubstituted placeholder.',
        );
    }

    /**
 * The one surviving trigger question must still test for `$null` BEFORE counting.
 *
 * `Get-ScheduledTask` returns `$null`. Not an empty collection. For a task with no
 * triggers, and in PowerShell `@($null).Count` is 1. So the idiomatic
 * `@($task.Triggers).Count -eq 0` is never true for a triggerless task.
 *
 * Only one caller is left, and its job changed: the installer no longer decides the shape
 * from the trigger, it asks whether the install being REPLACED started at sign-in, so that
 * the setting survives an upgrade that drops the trigger. Getting it wrong is quieter than
     * it was, but still wrong in the same direction. Every upgraded machine would be
 * handed a Startup shortcut it never had, and would start a Server at every sign-in.
 *
 * Nothing else can catch this: it is not a syntax error, the idiom is correct everywhere
 * else, and the original code carried a comment confidently asserting the opposite
 * behavior. So the guard itself is asserted.
 */
    public function testEveryTriggerCountTestsForNullFirst(): void
    {
        $sites = [
            'deploy/windows/installer/tabularr.iss'  => 'LogonTaskHasTrigger',
            'deploy/windows/installer/verify-install.ps1' => 'Get-TriggerCount',
        ];

        foreach ($sites as $file => $what) {
            $contents = $this->read($file);

            self::assertStringContainsString(
                'Triggers',
                $contents,
                $file . ' no longer counts triggers at all; this gate is pointing at the wrong place.',
            );
            self::assertMatchesRegularExpression(
                '/\$null\s+-eq\s+\$\w+\.Triggers/',
                $contents,
                $what . ' in ' . $file . ' must test `$null -eq <task>.Triggers` before counting. '
                . 'Get-ScheduledTask returns $null for a triggerless task and @($null).Count is 1, '
                . 'so counting alone reports one trigger for a task that has none.',
            );
        }

        // And the retired caller must stay retired: app-port.ps1 answers the SHAPE, which no
        // longer has anything to do with triggers. A reintroduced count there would be reviving
        // the very distinction this work removed.
        self::assertStringNotContainsString(
            '.Triggers',
            implode("\n", $this->executableLines('deploy/windows/app-port.ps1')),
            'The shape is a service-or-task question now; triggers are not part of it.',
        );
    }

    /**
 * Installing must not start the Server.
 *
 * Registering the task is setup; starting the Server is somebody opening the program. An
 * installer that left one running would hand the user a Server they never started, with
 * nothing on screen representing it. Which is exactly the state the tray indicator was
 * extended to reveal.
 *
 * Belt AND braces, deliberately: the installer passes -NoStart, and the script refuses to
 * start the task whether or not it was passed. The flag alone was the old contract and it
 * only ever covered the installer's own call.
 */
    public function testInstallingNeverStartsTheServer(): void
    {
        self::assertStringContainsString(
            "'-LogonUser', \$LogonUser, '-NoStart'",
            $this->read('deploy/windows/installer/post-install.ps1'),
            'post-install.ps1 must register the task with -NoStart.',
        );

        $script = $this->executableLines('deploy/windows/install-logon-task.ps1');
        $body = implode("\n", $script);

        // The uninstall branch legitimately ENDS the task; what must not appear is a start.
        self::assertStringNotContainsString(
            'Start-ScheduledTask',
            $body,
            'install-logon-task.ps1 must not start the task in any branch: nothing about '
            . 'finishing an install is a request to launch the program.',
        );
    }

    /**
 * The "start the Server when I sign in" shortcut is spelled once, in two languages.
 *
 * The Desktop app writes and deletes it (desktop/src/settings.rs) when the user checks the
 * box; the installer writes it when migrating an old logon-mode install, and the uninstall
 * path removes it. Three writers, one file. So a disagreement about its NAME leaves a
 * duplicate that starts a second supervisor at every sign-in, and a disagreement about its
 * TARGET leaves the app reading a shortcut it did not write and reporting the wrong state.
 */
    public function testTheLogonShortcutIsSpelledTheSameWayInBothLanguages(): void
    {
        $powershell = $this->read('deploy/windows/startup-shortcut.ps1');
        $rust = $this->read('desktop/src/settings.rs');

        foreach ([$powershell, $rust] as $source) {
            self::assertStringContainsString(
                'Tabularr Server.lnk',
                $source,
                'Both writers must agree on the shortcut file name.',
            );
            self::assertStringContainsString(
                'TabularrRun.exe',
                $source,
                'The shortcut runs the GUI launcher, never powershell.exe — a console flashes '
                . 'at every sign-in otherwise, which is what that launcher exists to prevent.',
            );
            self::assertStringContainsString(
                '-ServerOnly',
                $source,
                'It must start the SERVER, not the window: start-app.ps1 opens '
                . 'TabularrShell.exe by default, so without this a window appears at every '
                . 'sign-in for a user who only asked for the Server.',
            );
        }

        // And the flag has to exist on the other side of that contract.
        self::assertMatchesRegularExpression(
            '/^\s*(\[[^\]]+\]\s*)*\$ServerOnly\b/m',
            $this->read('deploy/windows/start-app.ps1'),
            'start-app.ps1 must declare -ServerOnly; the Startup shortcut passes it.',
        );
    }

    /**
     * The Service shape's sign-in shortcut has a name of its own and leaves with the service, and
     * the Desktop shape's leaves with the task.
     *
     * A move to the service deletes the Desktop shape's shortcut, so a shared name would turn a
     * service user's setting off at every re-run of Setup. The app writes each shortcut in its
     * user's own session, so removing a shape sweeps every profile, or an uninstall leaves a
     * shortcut opening a program that is gone at every sign-in.
     */
    public function testTheServiceShapesSignInShortcutHasItsOwnNameAndLeavesWithTheService(): void
    {
        $rust = $this->read('desktop/src/settings.rs');
        self::assertStringContainsString('WINDOW_SHORTCUT: &str = "Tabularr.lnk";', $rust);
        self::assertStringContainsString('InstallShape::Service => Some(WINDOW_SHORTCUT)', $rust);
        self::assertStringContainsString('crate::args::TRAY_FLAG.into()', $rust, 'It opens the window and the tray icon.');

        self::assertStringContainsString(
            "\$script:TabularrWindowShortcutName = 'Tabularr.lnk'",
            $this->read('deploy/windows/startup-shortcut.ps1'),
        );
        $tray = $this->read('deploy/windows/shell/tray/SignIn.cs');
        self::assertMatchesRegularExpression('/case "desktop":\s+return "Tabularr Server\.lnk";/', $tray);
        self::assertMatchesRegularExpression('/case "service":\s+return "Tabularr\.lnk";/', $tray);

        $service = $this->read('deploy/windows/install-service.ps1');
        self::assertStringContainsString(". (Join-Path \$PSScriptRoot 'startup-shortcut.ps1')", $service);
        $uninstall = substr($service, (int) strpos($service, 'if ($Uninstall) {'));
        $firstReturn = (int) strpos($uninstall, 'return');
        self::assertGreaterThan(0, $firstReturn);
        self::assertStringContainsString(
            "Remove-TabularrSignInShortcuts -AppDir \$appRoot -Shape 'service'",
            substr($uninstall, 0, $firstReturn),
            'The sweep runs before the branch that returns early when no service is registered.',
        );

        $task = $this->read('deploy/windows/install-logon-task.ps1');
        $uninstall = substr($task, (int) strpos($task, 'if ($Uninstall) {'));
        $beforeTheTask = substr($uninstall, 0, (int) strpos($uninstall, '$existing = Get-TabularrTask'));
        self::assertMatchesRegularExpression(
            "/if \(-not \\\$KeepStartupShortcut\) \{\s+Remove-TabularrSignInShortcuts -AppDir \\\$appRoot -Shape 'desktop'/",
            $beforeTheTask,
            'Another account of the machine can have checked it, and the task names one account.',
        );
    }

    /**
 * An UPGRADE must not switch off "start the Server when I sign in".
 *
 * PrepareToInstall runs the same uninstall script an actual removal does, to clear the way
 * for new files. That script takes the user's per-user Startup shortcut with the task.
 * Correct when the program is going away, and silently destructive on a routine update: it
 * is the only record that the setting was ever turned on, so every upgrade would quietly
 * revert it and nothing would report that it had.
 */
    public function testAnUpgradeKeepsTheLogonShortcutAndAnUninstallRemovesIt(): void
    {
        $iss = $this->read('deploy/windows/installer/tabularr.iss');

        self::assertStringContainsString(
            "KeepShortcut := ' -KeepStartupShortcut';",
            $iss,
            "PrepareToInstall's call must be able to keep the shortcut: it is clearing the way "
            . 'for an upgrade, not removing the program.',
        );
        self::assertStringContainsString(
            "-Uninstall' + KeepShortcut",
            $iss,
            'The flag has to reach the command line it was computed for.',
        );

        // AND ONLY WHILE THE MACHINE IS STAYING IN THE DESKTOP SHAPE. Switching to the
        // service is the one re-run where the shortcut must NOT survive: nothing in the Service
        // shape reads it, so it sits in Startup running `start-app.ps1 -ServerOnly` at every
        // sign-in for a machine whose Server is already up. Silent until the day the service
        // is stopped, and then a UAC prompt at logon from a program the user believed they had
        // reconfigured. An unconditional -KeepStartupShortcut is exactly that bug.
        self::assertMatchesRegularExpression(
            "/KeepShortcut := '';\s*\n\s*if SelectedShapeIsTask\(\) then\s*\n\s*"
            . "KeepShortcut := ' -KeepStartupShortcut';/",
            $iss,
            'The shortcut may only be kept when the install is STAYING in the Desktop shape. '
            . 'Kept unconditionally, a switch to the service strands it in Startup.',
        );

        // The real removal passes no such flag, so the shortcut goes with the task.
        self::assertMatchesRegularExpression(
            '/install-logon-task\.ps1"" -Uninstall";/',
            $iss,
            '[UninstallRun] must call the plain -Uninstall, so a removed program does not leave '
            . 'a Startup shortcut trying to launch it at every sign-in.',
        );

        $script = $this->read('deploy/windows/install-logon-task.ps1');
        self::assertStringContainsString(
            'if (-not $KeepStartupShortcut) {',
            $script,
            'install-logon-task.ps1 must honor the distinction it is handed.',
        );
    }

    public function testADesktopInstallStartsAtSignInByDefaultWithoutOverridingAnExistingOptOut(): void
    {
        $iss = $this->read('deploy/windows/installer/tabularr.iss');

        self::assertMatchesRegularExpression(
            '/procedure RememberRegisteredLogonTaskUser\(\);.*?HadDesktopInstallation := True;/s',
            $iss,
            'Setup must remember whether Desktop already existed, in the memo both paths reach, '
            . 'before PrepareToInstall removes its task.',
        );

        // /VERYSILENT never runs InitializeWizard. Answered there, HadDesktopInstallation is
        // False on every silent upgrade, which writes the shortcut for a user who turned the
        // setting off.
        self::assertStringNotContainsString(
            'HadDesktopInstallation := LogonTaskIsRegistered();',
            $iss,
            'InitializeWizard cannot be the only place that answers this, because a silent '
            . 'install never runs it.',
        );

        self::assertMatchesRegularExpression(
            '/if MigrateStartAtLogon or not HadDesktopInstallation\s*\n\s*'
            . 'or ReplacingAnInstallFromBeforeTheSignInDefault\(\) then/',
            $iss,
            'A fresh Desktop install and a Service-to-Desktop switch enable the shortcut, while '
            . 'an existing Desktop install preserves an absent shortcut as an opt-out.',
        );
        self::assertStringContainsString(
            "Params := Params + ' -StartAtLogon';",
            $iss,
        );
    }

    /**
     * The catch-up for installs made before the default is bounded by a version.
     *
     * Builds before it left a new Desktop install with no shortcut, so an absent shortcut on
     * one of them is nobody's decision and one upgrade writes it. Unbounded, the same line
     * would rewrite the shortcut at every upgrade forever, which is the opt-out gone.
     */
    public function testTheSignInCatchUpOnlyRunsForInstallsOlderThanTheDefault(): void
    {
        $iss = $this->read('deploy/windows/installer/tabularr.iss');

        self::assertMatchesRegularExpression(
            '/#define SignInDefaultSinceVersion "\d+\.\d+\.\d+\.\d+[^"]*"/',
            $iss,
            'The first build that writes the shortcut on a fresh Desktop install is stated once, '
            . 'as a version.',
        );
        self::assertMatchesRegularExpression(
            '/function ReplacingAnInstallFromBeforeTheSignInDefault\(\): Boolean;.*?'
            . "Result := CompareVersions\(ExistingVersion, '\{#SignInDefaultSinceVersion\}'\) < 0;/s",
            $iss,
            'The catch-up must compare the installed version against that define, so it runs once '
            . 'and never again.',
        );
    }

    /**
 * Removal must cover the mode that is NOT installed, because nothing knows which is.
 *
 * Only one supervisor is ever present and neither script can tell from the outside, so
 * both removals run every time. At uninstall, and again before an upgrade replaces the
 * files. Drop one and a scheduled task survives pointing at a deleted directory,
 * retried three times at every logon, forever.
 */
    public function testBothSupervisorsAreRemovedOnUninstallAndBeforeAnUpgrade(): void
    {
        $iss = $this->read('deploy/windows/installer/tabularr.iss');

        // The uninstaller. RunOnceIds are the identity Inno gives these, and they are what
        // makes each one distinguishable from the other in the file.
        foreach (['StopTabularrService', 'StopTabularrLogonTask'] as $runOnceId) {
            self::assertStringContainsString(
                'RunOnceId: "' . $runOnceId . '"',
                $iss,
                'the uninstaller must remove both supervisors; only one of them is present and '
                . 'nothing here knows which',
            );
        }

        // And the upgrade path, which has to stop whatever is running before the files it
        // is running from are replaced.
        preg_match('/function StopAndPrepare.*?\n(?<body>.*?)\nend;/s', $iss, $matches);
        $prepare = (string) ($matches['body'] ?? '');
        self::assertNotSame('', $prepare, 'PrepareToInstall not found in the installer script.');
        foreach (['ServiceScript', 'LogonTaskScript'] as $variable) {
            self::assertStringContainsString($variable, $prepare);
        }
        self::assertSame(
            2,
            substr_count($prepare, '-Uninstall'),
            'PrepareToInstall must remove the task and either remove the service or, in the service '
            . 'shape, stop it, before the files are replaced.',
        );
    }

    /**
 * Both uninstalls have to be no-ops when their mode is absent.
 *
 * This is what makes "run both, always" correct rather than merely convenient. It is
     * also a regression guard. `install-service.ps1 -Uninstall` throwing "No installed
     * service found" was right when a service was the only shape an install could
     * have and is now wrong for half of them.
 */
    public function testRemovingASupervisorThatIsNotThereIsNotAnError(): void
    {
        self::assertStringContainsString(
            'no tabularr service registered; nothing to remove',
            $this->read('deploy/windows/install-service.ps1'),
        );
        self::assertStringContainsString(
            "no scheduled task named '\$TaskName'; nothing to remove",
            $this->read('deploy/windows/install-logon-task.ps1'),
        );
    }

    /**
 * The task name is a shared identifier with no single owner in code, so it is asserted
 * across the four places that must agree: the installer detects the mode by querying
 * it, the PowerShell script registers it, post-install.ps1 proves it is gone before
 * registering a service, and the tray drives it. A drift here means the wizard offers
 * to "keep" a mode it cannot see and the tray reports an app it cannot find.
 */
    public function testEveryLayerUsesTheSameTaskName(): void
    {
        self::assertStringContainsString(
            '#define TaskName "Tabularr"',
            $this->read('deploy/windows/installer/tabularr.iss'),
        );
        self::assertStringContainsString(
            "[string] \$TaskName = 'Tabularr'",
            $this->read('deploy/windows/install-logon-task.ps1'),
        );
        self::assertStringContainsString(
            'TaskName = "Tabularr";',
            $this->read('deploy/windows/shell/tray/Supervisor.cs'),
        );
        self::assertStringContainsString(
            "Get-ScheduledTask -TaskName 'Tabularr'",
            $this->read('deploy/windows/installer/post-install.ps1'),
            'post-install.ps1 checks a different task name than install-logon-task.ps1 registers, '
            . 'so its "the other supervisor is gone" proof would pass over a task that is still '
            . 'there.',
        );
    }

    /**
 * The removal is PROVEN, not reported.
 *
 * Seen on an install: switching an existing install from the service to
 * "run when I log in" left the service registered. Two supervisors on one machine is
 * not a degraded install. It is two servers fighting over one port and one data root.
 * And every step of the switch reported success, because the removal was best effort at
 * three separate layers and nothing anywhere asked the machine afterwards.
 *
 * So the read-back is the fix, and it has to be in the script rather than in the
 * caller: `PrepareToInstall` discards exit codes outright (Inno's Exec cannot do
 * otherwise usefully here), which is precisely why throwing on winsw's exit code
 * achieved nothing except skipping the SCM fallback that would have worked.
 */
    public function testTheServiceRemovalReadsTheRegistrationBackAndInsists(): void
    {
        $service = $this->read('deploy/windows/install-service.ps1');

        self::assertStringContainsString(
            'function Get-ServiceRegistrationState',
            $service,
            'install-service.ps1 no longer asks the SCM whether the registration actually went. '
            . "winsw's exit code is not evidence: it exited zero over a service that was still "
            . 'there.',
        );
        // sc.exe rather than Get-Service, because Get-Service cannot tell a live registration
        // from one that is finished but still enumerable until a reboot - and the difference
        // decides whether an install should fail or merely mention the reboot.
        self::assertStringContainsString(
            '1072',
            $service,
            'ERROR_SERVICE_MARKED_FOR_DELETE is what distinguishes "gone, pending a reboot" from '
            . '"still registered". Without it, a perfectly finished removal fails the install.',
        );
        self::assertStringContainsString(
            '& sc.exe delete tabularr',
            $service,
            'There is no SCM fallback left, so a winsw uninstall that does not take leaves the '
            . 'registration behind with nothing to remove it.',
        );
    }

    /**
 * And post-install.ps1 refuses to register a second supervisor, in both directions.
 *
 * The logon task is the worse half of the pair: it starts a second server at the next
 * sign-in, long after the install everyone watched was declared successful.
 */
    public function testInstallingOneSupervisorFailsWhileTheOtherIsStillRegistered(): void
    {
        $postInstall = $this->read('deploy/windows/installer/post-install.ps1');

        foreach (['Test-ServiceStillRegistered', 'Test-LogonTaskStillRegistered'] as $check) {
            self::assertStringContainsString(
                'function ' . $check,
                $postInstall,
                "post-install.ps1 no longer verifies the other supervisor is gone ({$check}), so a "
                . 'silent removal failure produces a machine running two of them.',
            );
        }

        self::assertSame(
            2,
            substr_count($postInstall, 'and two copies of Tabularr must '),
            'Both modes must refuse, not just one. A surviving service and a surviving logon task '
            . 'are the same fault seen from either side.',
        );
    }

    /**
 * The task must run at normal process priority, explicitly.
 *
 * Task Scheduler's default is `<Priority>7</Priority>`, which is *not* normal: measured
 * with a probe task on the development box, 7 gives BelowNormal to the action AND to the
 * process it starts, while 4 gives Normal to both. Priority is inherited, so the default
 * would run frankenphp, the task workers and every ffmpeg they spawn below normal. In
 * this mode only, while the service runs at Normal. Nothing would report that; it would
 * simply be slower here than there, forever.
 */
    public function testTheLogonTaskRunsAtNormalPriority(): void
    {
        self::assertStringContainsString(
            '<Priority>4</Priority>',
            $this->read('deploy/windows/tabularr-task.xml'),
            "4 is NORMAL_PRIORITY_CLASS. Task Scheduler's default of 7 is BelowNormal and is "
            . 'inherited by every child process the app starts.',
        );
    }

    /**
 * An account-specific grant on the data root must not outlive the mode that needed it.
 *
 * `icacls /inheritance:r` removes *inherited* ACEs; the explicit `(OI)(CI)M` that
 * install-logon-task.ps1 adds for the logon account survives it untouched. Reproduced in
 * isolation. Without a scrub, switching back to the service (or to a different account)
 * leaves the old one with Modify on config.json, which holds the Mercure signing keys and
 * the auth policy, and on the database, which holds the login credential. It is silent,
 * it is permanent, and no later run of anything removes it.
 */
    public function testTheLockdownRemovesAccountSpecificGrantsFromTheDataRoot(): void
    {
        $postInstall = $this->read('deploy/windows/installer/lock-data-root.ps1');

        self::assertStringContainsString(
            '/remove:g',
            $postInstall,
            'lock-data-root.ps1 must strip explicit non-SYSTEM/non-Administrators ACEs off the data '
            . 'root; /inheritance:r does not touch them.',
        );
        // By SID, because a name is localized and a deleted account has none at all.
        self::assertStringContainsString("\$keepSids = @('S-1-5-18', 'S-1-5-32-544', 'S-1-3-4')", $postInstall);

        // Order is the whole correctness argument: scrub the ROOT, then reset the children
        // so they inherit the cleaned version. The other way round re-propagates the very ACE
        // that was just removed.
        $scrubAt = strpos($postInstall, '/remove:g');
        $resetAt = strpos($postInstall, 'Invoke-TabularrIcaclsInside $Path $batches');
        self::assertIsInt($scrubAt);
        self::assertIsInt($resetAt);
        self::assertLessThan(
            $resetAt,
            $scrubAt,
            'The scrub must run before the child /reset, or the children inherit the stale grant.',
        );
    }

    /**
 * The logon-mode grant is checked, not merely attempted.
 *
 * {@see \Grant-TabularrDataRootAccess} reports a failure and swallows it, which is
 * right for its other caller. A service account is an optional extra there. Here the app
 * runs as that account, so without the ACE it dies at every logon complaining about
 * config.json rather than about permissions, three retries at a time, into a log nobody
 * has been given a reason to open.
 */
    public function testTheLogonInstallerProvesTheDataRootGrantLanded(): void
    {
        $script = $this->read('deploy/windows/install-logon-task.ps1');

        self::assertMatchesRegularExpression(
            '/Grant-TabularrDataRootAccess.*?Get-Acl/s',
            $script,
            'install-logon-task.ps1 must read the ACL back after granting it.',
        );
        self::assertStringContainsString('$aceSid -eq $sid.Value', $script, 'compared by SID, not by name');
        self::assertMatchesRegularExpression(
            '/if \(-not \$granted\) \{\s*\n\s*throw/',
            $script,
            'A missing grant must fail the install, where the wizard reports it.',
        );
    }

    /**
 * An upgrade must keep the account, not just the mode.
 *
     * `InitialShape()` asks the machine which supervisor is installed, but the account
     * must not come only from the Setup context. A silent upgrade would keep mode
     * `logon` and reassign it, and an interactive re-run by a second administrator
     * would prefill their name.
 * Both put the app in a session with none of the mounts it was moved there to reach.
 *
 * The read has to happen while the task still exists: `PrepareToInstall` unregisters both
 * supervisors before the files are replaced, and `CurStepChanged`. Where the answer is
 * used. Runs afterwards.
 */
    public function testAnUpgradeKeepsTheAccountTheLogonTaskIsAlreadyRegisteredFor(): void
    {
        $iss = $this->read('deploy/windows/installer/tabularr.iss');

        // Export-ScheduledTask, not Get-ScheduledTask: Task Scheduler stores a SID, and
        // Get-ScheduledTask hands back a BARE name that would qualify to the wrong account on
        // a domain. Measured on the development box.
        self::assertStringContainsString('Export-ScheduledTask', $iss);
        self::assertStringContainsString('SecurityIdentifier', $iss);
        self::assertStringContainsString('RememberRegisteredLogonTaskUser', $iss);

        // Primed inside PrepareToInstall, and before either -Uninstall runs.
        preg_match('/function StopAndPrepare.*?\n(?<body>.*?)\nend;/s', $iss, $matches);
        $prepare = (string) ($matches['body'] ?? '');
        self::assertNotSame('', $prepare, 'PrepareToInstall not found in the installer script.');

        $primeAt = strpos($prepare, 'RememberRegisteredLogonTaskUser');
        $firstRemovalAt = strpos($prepare, '-Uninstall');
        self::assertIsInt($primeAt, 'PrepareToInstall must read the registered account.');
        self::assertIsInt($firstRemovalAt);
        self::assertLessThan(
            $firstRemovalAt,
            $primeAt,
            'The account must be read BEFORE the task carrying it is unregistered.',
        );
    }

    /**
 * The two dangerous idioms live in one file each, and both installers dot-source them.
 *
 * `icacls /inheritance:r … /T` emptied every file's DACL on a VM install while exiting
 * 0, and a process sweep matched on an image name once killed a PHPUnit run. Neither is
 * a thing to have two copies of: the second copy is the one that does not get the fix.
 */
    public function testBothInstallersShareTheAclGrantAndTheProcessSweep(): void
    {
        $offenses = [];
        foreach (['install-service.ps1', 'install-logon-task.ps1', 'grant-data-root.ps1'] as $script) {
            $contents = $this->read('deploy/windows/' . $script);

            if ($script !== 'grant-data-root.ps1') {
                self::assertStringContainsString("'grant-data-root.ps1'", $contents, $script);
                self::assertStringContainsString("'stop-install-processes.ps1'", $contents, $script);
            }

            // The forbidden thing is the COMBINATION, not either half. `/inheritance:r`
            // on a single file is correct and install-service.ps1 does it to the manifest
            // holding a password; `/T` alone is how post-install.ps1 resets children to
            // inherit. Together on one icacls call they walk a tree stripping inherited
            // ACEs from every object and granting each one flags that mean nothing on a
            // leaf - which is an empty DACL on every file, reported as exit 0.
            foreach ($this->executableLines('deploy/windows/' . $script) as $number => $line) {
                if (str_contains($line, '/inheritance:r') && preg_match('~(?<!\S)/T(?!\S)~', $line) === 1) {
                    $offenses[] = $script . ': ' . trim($line);
                }
            }
        }

        self::assertSame(
            [],
            $offenses,
            "icacls /inheritance:r together with /T empties the DACL of every FILE in the tree "
            . "while exiting 0 and reporting \"Failed processing 0 files\". Protect the root only, "
            . "then /reset the children separately - see lock-data-root.ps1:\n  "
            . implode("\n  ", $offenses),
        );
    }

    /**
 * The sweep must reach the supervisor, and reach it FIRST.
 *
 * run-app.ps1 relaunches a server that died on its own about five seconds later, so a
 * sweep that ends frankenphp.exe and leaves the supervisor alive produces a brand new
 * server with {app}'s DLLs mapped, in the middle of the upgrade that just cleared them.
 * Measured on 2026-09-19: Inno Setup stopped on "DeleteFile failed; code 5" over
 * runtime\frankenphp\pthreadVC3.dll seven seconds after the sweep reported success.
 *
 * The supervisor has no image of its own, which is why it was missed. It is a plain
 * powershell.exe, so the two image-name queries that find everything else cannot see it
 * and the script path is the only thing that identifies it.
 */
    public function testTheProcessSweepEndsTheSupervisorFirst(): void
    {
        $sweep = $this->read('deploy/windows/stop-install-processes.ps1');

        self::assertStringContainsString(
            "Name='powershell.exe' OR Name='pwsh.exe'",
            $sweep,
            'The supervisor is a powershell.exe. Without this query the sweep cannot see it, '
            . 'and it restarts the server five seconds into the file copy.',
        );
        self::assertStringContainsString(
            "\\deploy\\run-app.ps1",
            $sweep,
            'The supervisor must be matched on its script path. Matching a powershell.exe on the '
            . 'app root alone would name the caller of this sweep, which runs from {app}\\deploy\\windows.',
        );

        $supervisorsAt = strpos($sweep, 'foreach ($victim in $found.Supervisors)');
        $othersAt = strpos($sweep, 'foreach ($victim in $found.Others)');
        self::assertIsInt($supervisorsAt, 'The sweep must end the supervisors as their own pass.');
        self::assertIsInt($othersAt);
        self::assertLessThan(
            $othersAt,
            $supervisorsAt,
            'The supervisor must be ended BEFORE the server. The other order is the five-second '
            . 'relaunch, and the upgrade then finds its own files locked.',
        );

        // The list is read again rather than reused, because a process ended here can start
        // another: the background runner spawns task workers, and a supervisor ended during
        // its own Start-Process leaves a server no earlier snapshot could name.
        self::assertSame(
            2,
            substr_count($sweep, 'Get-TabularrInstallProcesses -AppRoot'),
            'The sweep must re-read the process list per round and once more at the end, '
            . 'or a process started while it was killing another survives it.',
        );

        // And setup.exe carries its own copy. Everything PrepareToInstall runs before this
        // is the INSTALLED script, so without it a machine running a build whose sweep has
        // a hole keeps that hole through the upgrade that fixes the hole.
        $iss = $this->read('deploy/windows/installer/tabularr.iss');
        self::assertMatchesRegularExpression(
            '~Source: "\{#StageDir\}\\\\deploy\\\\windows\\\\stop-install-processes\.ps1";'
            . ' DestName: "sweep-install-processes\.ps1"; Flags: dontcopy~',
            $iss,
            'setup.exe must carry the sweep under a name of its own. ExtractTemporaryFile '
            . 'matches on the name, and the staged tree carries the same file.',
        );

        preg_match('/function StopAndPrepare.*?\n(?<body>.*?)\nend;/s', $iss, $matches);
        $prepare = (string) ($matches['body'] ?? '');
        self::assertNotSame('', $prepare, 'PrepareToInstall not found in the installer script.');
        $lastUninstallAt = strrpos($prepare, '-Uninstall');
        $bundledSweepAt = strpos($prepare, "'\" -StopIn \"' + ExpandConstant('{app}') + '\" -WindowList \"' + OpenWindowsList() + '\"',");
        $iconsAt = strpos($prepare, "'\" -StopIn \"' + ExpandConstant('{app}') + '\" -IconsAlone -ClosedList \"' + ClosedTrayIconsList()\n");
        self::assertIsInt($iconsAt, 'PrepareToInstall must close the tray icons with the copy it carries.');
        self::assertLessThan(strpos($prepare, '-Uninstall'), $iconsAt, 'The icons close first, or a removal ends one with the window that started it.');
        self::assertIsInt($lastUninstallAt);
        self::assertIsInt($bundledSweepAt, 'PrepareToInstall must run the sweep it carries.');
        self::assertGreaterThan(
            $lastUninstallAt,
            $bundledSweepAt,
            'The bundled sweep must run AFTER both -Uninstall calls. The task and the service '
            . 'are what start the app again, so sweeping first races them for no reason.',
        );
    }

    /**
 * The task's action must be a GUI-subsystem launcher, and it must WAIT for what it
 * starts.
 *
 * `powershell.exe` is a console application: Windows allocates and shows its console
 * before the first argument is parsed, so `-WindowStyle Hidden` and run-app.ps1's own
 * `-HideConsole` arrive too late to prevent a console appearing on the user's desktop.
 * They only shorten the flash. In logon mode that happened once at sign-in and nobody
 * minded; App mode made it visible on every launch, which is what production reported.
 *
 * The WAIT is the half that would break the app rather than merely look bad. Task
 * Scheduler stops this task by terminating the action's job object. Which is how the
 * tray's Stop, the shell's force-stop and the uninstaller all stop the app. A launcher
 * that started PowerShell and exited would take itself out of that job immediately: the
 * task would read `Ready` while the app was still serving, and nothing would be able to
 * stop it.
 */
    public function testTheTaskActionIsAGuiLauncherThatWaits(): void
    {
        $manifest = $this->read('deploy/windows/tabularr-task.xml');

        self::assertStringContainsString(
            '<Command>{{TASK_COMMAND}}</Command>',
            $manifest,
            'The action must be substituted per machine so install-logon-task.ps1 can choose '
            . 'the launcher, or fall back to powershell.exe in a checkout that has no build.',
        );
        self::assertStringNotContainsString(
            '<Command>powershell.exe</Command>',
            $this->withoutXmlComments($manifest),
            'A hard-coded powershell.exe action puts the console flash back on every launch.',
        );

        // The launcher is chosen, and its absence is survivable but SAID OUT LOUD.
        $script = $this->read('deploy/windows/install-logon-task.ps1');
        self::assertStringContainsString('shell\\TabularrRun.exe', $script);
        self::assertStringContainsString('{{TASK_COMMAND}}', $script);
        self::assertStringContainsString(
            "\$taskCommand = 'powershell.exe'",
            $script,
            'A checkout with no built launcher must still register a working task.',
        );

        // A GUI-subsystem process gets no console, and that is the entire mechanism. The two
        // executables reach it by different routes now - TabularrRun.exe through csc's
        // /target:winexe, App mode's window through a Rust crate attribute - so both are
        // asserted rather than counting one flag and assuming it covered both.
        $builder = $this->read('deploy/windows/shell/build-shell.ps1');
        self::assertStringContainsString('TabularrRun.cs', $builder);
        self::assertStringContainsString('TabularrRun.exe', $builder);
        self::assertSame(
            2,
            substr_count($builder, "'/target:winexe',"),
            'TabularrRun.exe and TabularrTray.exe must be built /target:winexe. /exe allocates a console.',
        );

        // The Rust half is the easy one to lose: delete this attribute and the build still
        // succeeds, the window still opens, and a console simply appears behind it at every
        // launch of a packaged install - on the shortcut a user clicks most.
        $shellMain = $this->read('desktop/src/main.rs');
        self::assertStringContainsString(
            'windows_subsystem = "windows"',
            $shellMain,
            'App mode\'s window must be a GUI-subsystem binary, or Windows paints a console '
            . 'behind it. The Rust equivalent of csc /target:winexe.',
        );

        // And the wait itself.
        $launcher = $this->read('deploy/windows/shell/TabularrRun.cs');
        self::assertStringContainsString(
            'Native.WaitForSingleObject(child.hProcess, Native.Infinite);',
            $launcher,
            'The launcher must stay alive for as long as the supervisor does, or Task '
            . 'Scheduler cannot stop the app it started.',
        );
        self::assertStringContainsString(
            'return unchecked((int)exitCode);',
            $launcher,
            'The task must report the supervisor\'s exit code, not the launcher\'s.',
        );

        // Shipped, and asserted at build time rather than discovered on a user's desktop.
        self::assertStringContainsString(
            "@('TabularrShell.exe', 'TabularrRun.exe', 'TabularrTray.exe')",
            $this->read('deploy/windows/installer/build-installer.ps1'),
            'build-installer.ps1 must assert the launcher and the tray icon shipped.',
        );

        // Swept with the rest of this install's processes on an uninstall or upgrade.
        self::assertStringContainsString(
            "Name='TabularrRun.exe'",
            $this->read('deploy/windows/stop-install-processes.ps1'),
        );
    }

    /**
     * A silent install from an SSH session or a remote management tool finds the Desktop shape's
     * account without /LOGONUSER=. Such a session has no signed-in user of its own, and on
     * develop 528e928e9 Setup then named the account running it with USERDOMAIN in front, which
     * an OpenSSH session on a computer outside a domain sets to "WORKGROUP", so the install
     * stopped with "WORKGROUP\lab is not an account". Setup asks for the person signed in at
     * the computer's own screen next, and then for the account running it as Windows names it,
     * and never reads USERDOMAIN.
     */
    public function testASilentInstallFromASessionWithNoUserFindsTheAccountWithoutUserDomain(): void
    {
        $iss = $this->read('deploy/windows/installer/tabularr.iss');
        preg_match('/function DefaultLogonUser\(\): String;\nbegin\n(?<body>.*?)\nend;/s', $iss, $matches);
        $body = (string) ($matches['body'] ?? '');
        self::assertNotSame('', $body, 'DefaultLogonUser not found in the installer script.');

        self::assertStringNotContainsString("GetEnv('USERDOMAIN')", $iss);
        $own = strpos($body, 'InteractiveSessionUser()');
        $console = strpos($body, 'ConsoleSessionUser()');
        $token = strpos($body, 'SetupAccountName()');
        self::assertIsInt($own);
        self::assertIsInt($console, 'The person at the computer\'s own screen comes after the session\'s own user.');
        self::assertIsInt($token, 'The account running Setup is named the way Windows qualifies it.');
        self::assertLessThan($console, $own);
        self::assertLessThan($token, $console);

        self::assertStringContainsString("external 'WTSGetActiveConsoleSessionId@kernel32.dll stdcall'", $iss);
        self::assertStringContainsString("external 'GetUserNameExA@secur32.dll stdcall'", $iss);
        self::assertStringContainsString('NameSamCompatible = 2;', $iss);
    }
}
