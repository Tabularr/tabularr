<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use PHPUnit\Framework\Attributes\RequiresOperatingSystemFamily;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Setup ends the Tabularr window of every signed-in person before it replaces the files, and
 * `deploy/windows/open-windows-again.ps1` opens each again at Setup's end.
 *
 * An update from the app runs Setup silently, which skips the finish page that offers to open Tabularr,
 * so a person who clicked Install Update sat before an empty desktop. Setup's sweeps now write the
 * session and the account of each open window, and the script opens Tabularr in each of those sessions
 * with that person's own rights. `desktop/src/open_windows.rs` brings back the page each window showed.
 */
final class WindowOpensAgainAfterSetupTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private static function read(string $path): string
    {
        return (string) file_get_contents(dirname(__DIR__, 3) . '/' . $path);
    }

    /**
     * Setup's first sweep closes the icons alone and leaves the window, whose person it notes, and its last
     * one ends the window. A person noted by the first is not noted twice.
     */
    #[RequiresOperatingSystemFamily('Windows')]
    public function testTheSweepsNoteThePersonOfAnOpenWindowOnce(): void
    {
        $install = $this->createTemporaryDirectory('window-again') . '\\Tabularr';
        mkdir($install . '\\deploy\\windows\\shell', recursive: true);
        $program = $install . '\\deploy\\windows\\shell\\TabularrShell.exe';
        copy(getenv('SystemRoot') . '\\System32\\ping.exe', $program);
        $list = $install . '\\open-windows.txt';

        $this->sweep($install, '-IconsAlone', '-WindowList', $list);
        self::assertFileDoesNotExist($list, 'Nobody has a window open.');

        $window = proc_open([$program, '-n', '300', '127.0.0.1'], [['file', 'NUL', 'r'], ['file', 'NUL', 'w'], ['file', 'NUL', 'w']], $pipes);
        self::assertIsResource($window);
        try {
            $this->sweep($install, '-IconsAlone', '-WindowList', $list);
            $noted = (string) file_get_contents($list);
            self::assertTrue(proc_get_status($window)['running'], 'The first sweep closes the icons alone.');
            self::assertMatchesRegularExpression('/^\d+\tS-1-\d+(-\d+)+\r?\n$/', $noted);

            $this->sweep($install, '-WindowList', $list);
            self::assertFalse(proc_get_status($window)['running'], 'The last sweep ends the window.');
            self::assertSame($noted, file_get_contents($list));
        } finally {
            proc_terminate($window);
            proc_close($window);
        }
    }

    /** The window opens as after an update, which its own note of the pages belongs to. */
    #[RequiresOperatingSystemFamily('Windows')]
    public function testTheShortcutOpensTheWindowAsAfterAnUpdate(): void
    {
        $install = str_replace('/', '\\', $this->createTemporaryDirectory('window-again-shortcut'));
        mkdir($install . '\\deploy\\windows\\shell', recursive: true);
        copy(getenv('SystemRoot') . '\\System32\\ping.exe', $install . '\\deploy\\windows\\shell\\TabularrShell.exe');
        $probe = $install . '\\probe.ps1';
        file_put_contents($probe, implode("\n", [
            '$ErrorActionPreference = "Stop"',
            ". '" . str_replace("'", "''", (string) realpath(dirname(__DIR__, 3) . '/deploy/windows/open-windows-again.ps1')) . "'",
            "\$path = New-TabularrAfterUpdateShortcut -AppRoot '" . str_replace("'", "''", $install) . "'",
            '$link = (New-Object -ComObject WScript.Shell).CreateShortcut($path)',
            '@{ path = $path; target = $link.TargetPath; arguments = $link.Arguments; task = Get-TabularrWindowTaskName -Sid "S-1-5-21-1-2-3-1001" } | ConvertTo-Json -Compress',
            '',
        ]));
        $answer = json_decode(trim($this->powershell($probe)), true);

        self::assertIsArray($answer);
        self::assertSame($install . '\\deploy\\windows\\shell\\Tabularr After Update.lnk', $answer['path']);
        self::assertSame(strtolower($install . '\\deploy\\windows\\shell\\TabularrShell.exe'), is_string($answer['target']) ? strtolower($answer['target']) : '');
        self::assertSame('--after-update=window', $answer['arguments']);
        self::assertSame('Tabularr Window S-1-5-21-1-2-3-1001', $answer['task']);
        self::assertStringContainsString('AFTER_UPDATE_FLAG: &str = "--after-update"', self::read('desktop/src/args.rs'));
    }

    /** The shortcut lies in the program folder for as long as the windows open, and no longer. */
    public function testTheShortcutIsRemovedOnceTheWindowsOpened(): void
    {
        $script = self::read('deploy/windows/open-windows-again.ps1');
        $openAt = strpos($script, '$lines += Open-TabularrWindowAgain');
        $removeAt = strpos($script, 'Remove-Item -LiteralPath $shortcut -Force');

        self::assertIsInt($openAt);
        self::assertIsInt($removeAt);
        self::assertLessThan($removeAt, $openAt);
        self::assertStringNotContainsString('Tabularr After Update', self::read('deploy/windows/installer/tabularr.iss'));
    }

    /**
     * Setup opens the windows at its end, whether the Server came up or not, and before that notes them in
     * both sweeps, the first of which runs before the installed scripts end the windows. Its own session is
     * left out only where the finish page offers to open Tabularr there.
     */
    public function testSetupNotesTheWindowsBeforeItEndsThemAndOpensThemAtItsEnd(): void
    {
        $iss = self::read('deploy/windows/installer/tabularr.iss');
        $prepare = $this->routine($iss, 'function StopAndPrepare');

        self::assertSame(2, substr_count($prepare, "-WindowList \"' + OpenWindowsList() + '\"'"));
        self::assertLessThan(strpos($prepare, '-Uninstall'), strpos($prepare, '-WindowList'));
        self::assertGreaterThan(strrpos($prepare, '-Uninstall'), strrpos($prepare, '-WindowList'));

        self::assertStringContainsString("  OpenWindowsAgain();\n", $this->routine($iss, 'procedure DeinitializeSetup'));
        $open = $this->routine($iss, 'procedure OpenWindowsAgain');
        self::assertStringContainsString('if WindowsOpenedAgain or not FileExists(OpenWindowsList()) or (ProgramFolderWasOpen and not FilesInstalled) then', $open);
        self::assertStringContainsString("if not WizardSilent and (ProcessIdToSessionId(GetCurrentProcessId(), SessionId) <> 0) then", $open);
        self::assertStringContainsString("{app}\\deploy\\windows\\open-windows-again.ps1", $open);
        self::assertStringContainsString('ewWaitUntilTerminated', $open);
        self::assertStringContainsString("begin\n  FilesInstalled := True;\n", $this->routine($iss, 'procedure ConfigureTheInstall'));
    }

    /**
     * A person who chose Install Update sees that it goes on, from before Tabularr is stopped until its windows
     * are open again, and can neither end it halfway nor lose the keyboard to it. In session 0 nobody sees a window.
     */
    public function testSetupShowsItsProgressInTheSessionOfThePersonWhoStartedIt(): void
    {
        foreach (['deploy/windows/start-update.ps1', 'deploy/windows/shell/tray/TrayUpdate.cs'] as $starts) {
            $code = self::read($starts);
            self::assertSame(1, preg_match('~/SILENT\W+/NOCANCEL\W+/SUPPRESSMSGBOXES\W+/NORESTART~', $code), $starts);
            self::assertDoesNotMatchRegularExpression('~["\']/VERYSILENT~', $code, $starts);
        }
        self::assertStringContainsString('" /VERYSILENT /SUPPRESSMSGBOXES /NORESTART', self::read('src/Updates/UpdateInstaller.php'));

        $iss = self::read('deploy/windows/installer/tabularr.iss');
        $prepare = $this->routine($iss, 'function StopAndPrepare');
        self::assertIsInt($shown = strpos($prepare, "if ShowsProgressAlone() then\n    ShowProgressWithoutTheKeyboard();"));
        self::assertLessThan(strpos($prepare, 'Stop-Service'), $shown);
        self::assertGreaterThan(strpos($prepare, "ReportUpdateOutcome('checked', '')"), $shown);
        $steps = $this->routine($iss, 'procedure CurStepChanged');
        // Inno Setup hides the window before ssDone, so the windows open within the step before it.
        self::assertMatchesRegularExpression('/<> ssPostInstall then\s+Exit;.*ConfigureTheInstall\(\);\s+if ShowsProgressAlone\(\) and [^;]+;[^;]+;\s+OpenWindowsAgain\(\);/s', $steps);
        $show = $this->routine($iss, 'procedure ShowProgressWithoutTheKeyboard');
        self::assertStringContainsString('WizardForm.CancelButton.Visible := False;', $show);
        self::assertStringContainsString('StartLeavingTheKeyboard();', $show);
        // Setup has the keyboard before its window shows, so there is no earlier window to remember.
        $back = $this->routine($iss, 'procedure GiveTheKeyboardBack');
        self::assertStringContainsString('if IsAnothersWindow(Window) then', $back);
        self::assertStringContainsString('HwndTopmost, 0, 0, 0, 0, SwpNoMove or SwpNoSize or SwpNoActivate);', $this->routine($iss, 'procedure RaiseWithoutTheKeyboard'));
        self::assertStringContainsString('RaiseWithoutTheKeyboard();', $show, 'A maximized program would hide the progress.');
        self::assertStringContainsString('GiveTheKeyboardBack();', $this->routine($iss, 'procedure InitializeWizard'));
    }

    /**
     * tao presses Alt to be allowed to take the keyboard, both when it makes a window that wants the focus and when
     * the window state plugin shows one, and the next letters a person types then go to their program's menus.
     */
    public function testAWindowThatComesBackAsksForNoFocus(): void
    {
        $main = self::read('desktop/src/main.rs');

        self::assertStringContainsString('build_window(app.handle(), FIRST_WINDOW, selftest, !cfg!(windows) || launch.after_update.is_none())', $main);
        self::assertStringContainsString('let window = build_window(app, label, false, false)?;', $main);
        self::assertStringContainsString("        .visible(true)\n        .focused(takes_the_keyboard)\n", $main);
        self::assertStringContainsString("if cfg!(windows) && launch.after_update.is_some() {\n                    tauri_plugin_window_state::StateFlags::all() - tauri_plugin_window_state::StateFlags::VISIBLE\n", $main);
    }

    private function routine(string $iss, string $start): string
    {
        self::assertSame(1, preg_match('/^' . preg_quote($start, '/') . '\(.*?^end;/ms', $iss, $matches), $start);

        return $matches[0] ?? '';
    }

    private function sweep(string $install, string ...$arguments): void
    {
        $this->powershell(dirname(__DIR__, 3) . '/deploy/windows/stop-install-processes.ps1', '-StopIn', $install, ...$arguments);
    }

    private function powershell(string $file, string ...$arguments): string
    {
        $process = new Process(['powershell.exe', '-NoProfile', '-NonInteractive', '-ExecutionPolicy', 'Bypass', '-File', $file, ...$arguments]);
        $process->setTimeout(null);
        $process->run();
        self::assertSame(0, $process->getExitCode(), $process->getOutput() . $process->getErrorOutput());

        return $process->getOutput();
    }
}
