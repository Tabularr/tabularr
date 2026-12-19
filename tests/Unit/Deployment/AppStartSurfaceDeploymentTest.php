<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use App\Core\Utils\Cast;
use PHPUnit\Framework\TestCase;

/**
 * How a user sees the app's state, and how they get it back after stopping it.
 *
 * Two gaps of the same kind: the app was
 * behaving correctly and the machine gave the user no way to know it.
 *
 * - Clicking Shut down or Restart *inside* the app looked like it did nothing. The
 * supervisor polls for the intent file twice a second and then gives the server up to
 * ten seconds to drain (docs/PROCESS_LIFECYCLE.md), and for all of that time the tray
 * icon still said "running".
 * - After a Shut down there is no UI left, so nothing in the app can start it again. The
 * tray menu could. But the tray is opt-out at install time and its icon can be closed.
 *
 * Nothing here is executed by any suite (the PowerShell gate in this directory is a lint),
 * so what can be asserted is that the pieces still AGREE and that the decisions with no
 * second chance are still written down. Each test names the failure it exists to prevent.
 */
final class AppStartSurfaceDeploymentTest extends TestCase
{
    private function read(string $file): string
    {
        $contents = (string) file_get_contents(dirname(__DIR__, 3) . '/' . $file);
        self::assertNotSame('', $contents, $file . ' is missing or empty.');

        return $contents;
    }

    /**
 * One [Icons]/[Run] entry from an .iss, including its backslash continuation lines.
 *
 * The whole point is to scope an assertion to ONE entry. These sections put several
 * near-identical lines next to each other. Two desktop icons, three Start-menu entries.
 * And each carries its own `Check:`, `Tasks:` and target. A `assertStringContainsString`
 * against the whole file cannot tell which entry it matched, so "the icon has no Check:"
 * would pass on a file where the icon has one and some neighbor does not.
 *
 * Inno continues a line when it ends in a backslash, so an entry is its first line plus
 * every following line until one does not.
 */
    private function issEntry(string $iss, string $startsWith): string
    {
        $lines = preg_split('/\R/', $iss) ?: [];
        $entry = null;

        foreach ($lines as $line) {
            if ($entry === null) {
                if (!str_starts_with(trim($line), $startsWith)) {
                    continue;
                }
                $entry = [];
            }

            $entry[] = $line;
            if (!str_ends_with(rtrim($line), '\\')) {
                break;
            }
        }

        self::assertNotNull($entry, 'No .iss entry starts with: ' . $startsWith);

        return implode("\n", $entry);
    }

    /**
 * The call is gone, but the paragraph explaining why it went may stay.
 *
 * ASSERTING ABSENCE IS THE WRONG TOOL for anything whose history matters, and it took
 * three separate goes to learn that here. A rejected approach. `panic = "abort"`, the
 * drag plugin, `Stop-ScheduledTask`. Has to remain *nameable* in a comment, or the next
 * reader re-adds it in good faith with nothing on the page to warn them. Asserting the
 * string is absent forces whoever hits the failure to delete the warning to get green.
 *
 * @param non-empty-string $commentPrefix How this language starts a comment: '#', '//'.
 */
    private function assertOnlyNamedInComments(
        string $needle,
        string $source,
        string $file,
        string $commentPrefix,
        string $why,
    ): void {
        $mentions = 0;

        foreach (explode("\n", $source) as $number => $line) {
            if (!str_contains($line, $needle)) {
                continue;
            }

            $mentions++;
            self::assertStringStartsWith(
                $commentPrefix,
                ltrim($line),
                sprintf('%s:%d uses %s. %s', $file, $number + 1, $needle, $why),
            );
        }

        // A gate that matched nothing reports clean. If the string vanishes entirely the
        // loop above is silent, and so is the record it was protecting.
        self::assertGreaterThan(
            0,
            $mentions,
            sprintf(
                '%s no longer mentions %s even in a comment. %s Keep the paragraph that says '
                . 'so — that note IS the protection.',
                $file,
                $needle,
                $why,
            ),
        );
    }

    /**
 * The icon has a fourth state, and it is reachable from every way the app can stop.
 *
 * Three sources, because no single one covers the shapes this deployment has:
 *
 * - `StopPending`, which is the only thing Windows itself ever says about it, and it
 * says it only in service mode and only for the seconds WinSW spends stopping the
 * supervisor;
 * - the port going silent under a supervisor that is still alive, which is the ONLY
 * observable for an in-app Restart. In service mode the SCM says Running from
 * before the click to after it, because the supervisor loops internally;
 * - the tray's own menu, latched, so the click is answered before the machine has
 * anything to say about it at all.
 */
    public function testTheTrayHasAStoppingState(): void
    {
        $tray = $this->read('deploy/windows/shell/tray/TrayIcon.cs');

        self::assertStringContainsString(
            'Draw("stopping", "shutting down", "Shutting down");',
            $tray,
            'The tray no longer draws a distinct icon for the stopping state, or its tooltip no longer says so. '
            . 'A red spin tells it from the teal starting spin at 16x16, which is the size this is seen at.',
        );
        self::assertStringContainsString(
            'Draw("stopping", "restarting", "Restarting");',
            $tray,
            'A restart and a shutdown are not the same news. Saying "shutting down" about an app '
            . 'that is coming straight back is its own small alarm.',
        );
        self::assertSame(
            2,
            preg_match_all('/state\.Ask\("(?:stop|restart)", DateTime\.UtcNow\);/', $tray),
            'The tray no longer latches its own stop/restart requests, so the five-second poll '
            . 'interval is back between the click and any sign of it.',
        );
        self::assertSame(2, substr_count($tray, "                Refresh();\n") + substr_count($tray, "                Refresh();\r\n"), 'Each request is drawn at once.');
    }

    /**
 * The port probe must not be able to lie forever.
 *
 * An ordinary user cannot read config.json. Post-install.ps1 restricts the data root to
 * SYSTEM + Administrators. So on an install whose `server.port` is not 7676 the icon
 * probes the wrong port and gets silence every time. Without the `portProven` guard,
 * "the SCM says Running but nothing answers" would be read as a transition that never
 * completes, and the icon would sit on *stopping* for the life of the session.
 * TrayPendingStateTest runs the rule.
 */
    public function testTheTrayOnlyBelievesPortSilenceOnceThePortHasAnswered(): void
    {
        self::assertStringContainsString(
            'return portProven ? Transition(now) : "running";',
            $this->read('deploy/windows/shell/tray/TrayState.cs'),
            'A service the SCM reports as Running, on a port this icon has never seen answer, '
            . 'must be reported as running. The alternative is an icon stuck on "stopping" on '
            . 'every install that changed server.port.',
        );
    }

    /**
 * There is one implementation of "start this machine's app", and two doors to it.
 *
 * The tray menu and the Start Menu shortcut are different surfaces for the same
 * question, and that question has a real answer only after asking which mode is
 * installed. Plus, in service mode, an elevation for an account without the grant. Two copies of that would drift, and
 * the copy that drifted would be the one a user reaches for when the app is down.
 */
    public function testStartingTheAppHasOneImplementation(): void
    {
        $starter = $this->read('deploy/windows/start-app.ps1');
        $tray = $this->read('deploy/windows/shell/tray/TrayIcon.cs');
        $iss = $this->read('deploy/windows/installer/tabularr.iss');

        self::assertStringContainsString(
            'Start-ScheduledTask',
            $starter,
            'start-app.ps1 cannot start a logon-mode install.',
        );
        self::assertStringContainsString(
            'Start-Service',
            $starter,
            'start-app.ps1 cannot start a service-mode install.',
        );
        self::assertStringContainsString(
            '-Verb RunAs',
            $starter,
            'start-app.ps1 no longer elevates. An account Setup did not grant control of the '
            . 'service cannot start it unelevated, and the shortcut that runs this is aimed at every account.',
        );

        self::assertStringContainsString(
            'Path.Combine(folder, @"..\start-app.ps1")',
            $tray,
            "The tray no longer hands its Start item to start-app.ps1, so there are two answers "
            . 'to how this machine starts its app.',
        );

        self::assertStringContainsString(
            'start-app.ps1',
            $iss,
            'No Start Menu shortcut runs start-app.ps1. After an in-app Shut down the tray is the '
            . 'only other way back, and the tray is opt-out.',
        );
    }

    /**
 * The elevated relaunch must never be the thing that opens the browser.
 *
 * It would open it as administrator, and an elevated browser inherits that token for
 * every page it then visits. The relaunch is given -StartOnly for exactly this reason,
 * and the unelevated process that asked for it does the waiting and the opening.
 */
    public function testTheElevatedRelaunchDoesNotOpenABrowser(): void
    {
        $starter = $this->read('deploy/windows/start-app.ps1');

        self::assertStringContainsString(
            "'-StartOnly', '-Quiet', '-NoBrowser'",
            $starter,
            'The elevated relaunch in start-app.ps1 no longer passes -StartOnly, so the elevated '
            . "copy reaches the code that opens the user's browser.",
        );
        self::assertStringContainsString(
            'if ($StartOnly) {' . "\n" . '    exit 0',
            $starter,
            '-StartOnly no longer returns before the wait-and-open block, which is the only thing '
            . 'that keeps an elevated browser off the screen.',
        );
    }

    /**
 * THE DESKTOP APP IS INSTALLED IN BOTH SHAPES, AND ITS START-MENU ENTRY CARRIES NO
 * `Check:` AT ALL.
 *
 * docs/DESKTOP.md "Install shapes": somebody who chose the always-running
 * service still wants a real window rather than a browser tab, and the shell is a pure
 * client there. It attaches to whatever is serving and never touches the service.
 *
 * And the `Check:` must stay off for a second, quieter reason: this entry is the ONLY
 * declaration of the AppUserModelID, and Windows shows a toast only for an AUMID some
 * Start-menu shortcut declares. Excluding either shape would leave that half of installs
 * with toasts that silently never appear. The "still running in the tray" note among
 * them. Asserted separately in
 * {@see self::testTheNotificationAppIdIsDeclaredByTheStartMenuShortcut()}; asserted here
 * as the absence of a condition, which is the thing a future edit would add back.
 */
    public function testTheDesktopAppsStartMenuEntryIsOfferedInEveryShape(): void
    {
        $iss = $this->read('deploy/windows/installer/tabularr.iss');

        $entry = $this->issEntry($iss, 'Name: "{group}\{#AppName}"; Filename: "{app}\deploy\windows\shell\TabularrShell.exe"');
        self::assertStringNotContainsString(
            'Check:',
            $entry,
            'The desktop app must be installed in BOTH shapes. A Check: here also removes the '
            . 'AppUserModelID declaration for the excluded shape, and every toast on those '
            . 'machines then silently does nothing.',
        );

        // The Service shape keeps the two entries that only make sense where the Server is a
        // separate, independently stoppable thing.
        self::assertStringContainsString(
            'Name: "{group}\\{#AppName} in Your Browser"; Filename: "http://localhost:{code:ServedPortParam}/"',
            $iss,
            'A service install must still offer the browser entry.',
        );
        $starter = $this->issEntry($iss, 'Name: "{group}\Start {#AppName} Server"');
        self::assertStringContainsString('ShapeIsService', $starter);
        self::assertStringContainsString(
            '-ServerOnly',
            $starter,
            'The Start-menu starter must start the Server, not open a window.',
        );
    }

    /**
 * The desktop shortcut is offered in every shape, and points at the window.
 *
     * Two entries with a `Check:` apiece would be needed if the server modes had no
     * window to point at and the icon had to run start-app.ps1 instead. There is a
     * window in every shape now, and it already does the right thing from a cold
     * machine: the shell probes the port, starts the Server itself when it owns it,
     * and attaches when it does not. So one entry, one target, no condition.
 */
    public function testTheDesktopShortcutIsOptionalInEveryShapeAndOpensTheWindow(): void
    {
        $iss = $this->read('deploy/windows/installer/tabularr.iss');

        // A task with no shape Check:, so the question is asked on every install.
        self::assertMatchesRegularExpression(
            '/Name: "desktopicon"; Description: "[^"]+"; GroupDescription: "Optional:"\s*$/m',
            $iss,
            'The desktop shortcut must be offered in every shape: a Check: here would hide the '
            . 'question from whichever shape it excluded.',
        );

        $entry = $this->issEntry($iss, 'Name: "{commondesktop}\{#AppName}"');
        self::assertStringContainsString(
            'shell\\TabularrShell.exe',
            $entry,
            'The desktop icon opens the window.',
        );
        self::assertStringContainsString('Tasks: desktopicon', $entry);
        self::assertStringNotContainsString(
            'Check:',
            $entry,
            'One icon, one target, both shapes.',
        );

        // Unchecking it on a re-run must actually remove the icon: Inno deletes shortcuts on
        // uninstall, not when the task that created them stops being selected.
        self::assertStringContainsString(
            'Type: files; Name: "{commondesktop}\\{#AppName}.lnk"; Tasks: not desktopicon',
            $iss,
            'Clearing the desktop checkbox on a re-run must delete the existing icon, or the '
            . 'checkbox is a lie.',
        );
    }

    /**
 * The tray menu names the thing it acts on, and Exit ASKS about the server.
 *
 * There is no convention for what "Exit" means on a tray menu. Some apps close the
 * whole program, others only dismiss the indicator. So either silent reading is wrong
 * for somebody. Leaving a server running after the user clicked Exit is the complaint
 * that prompted this; silently stopping one mid-scan is the worse mirror image. The
 * question costs one click and removes both.
 */
    public function testTheTrayMenuNamesTheServerAndExitAsksAboutIt(): void
    {
        $tray = $this->read('deploy/windows/shell/tray/TrayIcon.cs');

        preg_match_all('/= menu\.Items\.Add\("([^"]+)"\);/', $tray, $items);
        self::assertSame(
            ['Checking...', 'Show Startup Problem', 'Start Server', 'Restart Server', 'Stop Server', 'Exit'],
            $items[1],
            'The items must name the SERVER, so they read as a set against the plain "Exit" users look '
            . 'for last, which acts on the icon.',
        );

        // Three outcomes, not two: stop-and-close, close-only, and neither, each named.
        self::assertStringContainsString(
            'SystemIcons.Question, 1, stopAndExit, keepRunning, "Cancel");',
            $tray,
            'Exit must offer stop-as-well / leave-running / cancel, with leave-running on Enter.',
        );

        // Nothing to ask about when it is already down.
        self::assertStringContainsString(
            '&& (Restarting() || state.Read(latest, DateTime.UtcNow, Environment.TickCount) != "stopped"))',
            $tray,
            'Exit must not ask about stopping an app that is already stopped, but for one this icon is restarting.',
        );
        self::assertMatchesRegularExpression(
            '/if \(latest\.CanControl\s+&& \(Restarting\(\)/',
            $tray,
            'Exit must not offer a stop to an account that has nothing to stop the server with.',
        );
        // A restart is a stop this icon follows with a start, so it outlives that start.
        self::assertMatchesRegularExpression('/if \(Restarting\(\)\)\s+\{\s+closeAfterStart = true;\s+return;/', $tray);

        // A stop the user declined at the UAC prompt must leave the icon on screen: it is
        // the only thing still reporting that the app they asked to stop is still running.
        self::assertStringContainsString(
            'if (answer == stopAndExit && !RequestStop())',
            $tray,
            'Exit must not close the icon after a stop that was never made.',
        );

        // One stop, shared by the menu item and the Exit branch.
        self::assertSame(
            3,
            substr_count($tray, 'RequestStop()'),
            'Stopping the app must have one implementation, or the two paths drift.',
        );
    }

    /**
 * A WEBVIEW THAT WILL NOT START MUST NOT LEAVE A SERVER BEHIND, AND ORDER IS THE
 * WHOLE OF IT.
 *
 * The C# shell this replaced had two failure windows and both of them leaked: one asked a
 * page that did not exist whether to quit, got "unreachable", and offered a dialog
 * defaulting to *keep running*; the other ignored the X entirely while its own text said
 * closing it would stop the app. Measured 2026-08-18 against a real App-mode install with
 * both failure modes forced, and it cost two windows' worth of close handling to paper over.
 *
 * The Tauri shell cannot have that bug, and not because it handles the case better. It
 * cannot reach it. `build_window` runs first and `watch_for_the_app` is what starts the
 * app, so a webview that fails to create takes the process down before anything has been
 * started. There is nothing to leak and no dialog to get wrong.
 *
 * That is an ORDERING guarantee, which is exactly the kind someone reverses while
 * tidying `setup()`. Start the app first. To "warm it up while the window builds". And
 * the leak is back, in a shell that no longer has a failure window to close.
 */
    public function testAWebviewThatFailsToStartCannotLeaveAServerRunning(): void
    {
        $main = $this->read('desktop/src/main.rs');

        $build = strpos($main, 'let window = build_window(');
        $watch = strpos($main, 'watch_for_the_app(window,');
        self::assertIsInt($build, 'setup() no longer builds the window through build_window.');
        self::assertIsInt($watch, 'setup() no longer hands the window to watch_for_the_app.');
        self::assertLessThan(
            $watch,
            $build,
            'The window must be built BEFORE the app is started. Reversed, a webview failure '
            . 'kills the process with a server already running and no window left to stop it '
            . '— the C# shell\'s leak, reintroduced.',
        );

        // And the start belongs to watch_for_the_app alone. A second start() call on the
        // setup path would run before the window existed however build_window is ordered.
        self::assertSame(
            1,
            substr_count($main, 'endpoint.start('),
            'Starting the app must have exactly one call site, inside watch_for_the_app.',
        );

        // The failure is loud rather than a blank window sitting over nothing.
        self::assertStringContainsString(
            '.expect("Tabularr\'s window could not be created")',
            $main,
            'A window that cannot be created must abort with a message, not be ignored.',
        );
    }

    /**
 * The C# window is gone, and the build no longer knows how to make one.
 *
 * It stopped shipping when the Tauri shell took its name and its place, and then sat in
 * the tree for four days as ~54KB of dead code that still compiled in a reader's head:
 * it carried its own copy of the start cycle fixed in `192647de`, deliberately left
 * broken, and every grep for a close path returned two answers. Deleted 2026-08-22 after
 * a console pass came back green on the Tauri window.
 *
 * `build-shell.ps1` is TRIMMED, not deleted. It still builds `TabularrRun.exe`,
 * the scheduled task's console-free launcher, which is still C# 5 through the in-box
 * compiler and is meant to stay that way.
 *
 * `TabularrShell.exe` is NOT gone and its name is not free: that is what cargo
 * produces now. Every mention of the exe across the installer, the tray, the task XML and
 * `start-app.ps1` refers to the Tauri window. Only the `.cs` and its manifest went.
 */
    public function testTheCSharpWindowStaysDeleted(): void
    {
        $root = dirname(__DIR__, 3);

        foreach (['MediaBrowserShell.cs', 'MediaBrowserShell.manifest'] as $gone) {
            self::assertFileDoesNotExist(
                $root . '/deploy/windows/shell/' . $gone,
                $gone . ' is back. The window is desktop/src/*.rs now; a second implementation '
                . 'of the close paths is how the first one drifted.',
            );
        }

        // The build must not learn to compile it again either. (assertOnlyNamedInComments is
        // the wrong shape here: PowerShell's block comment leaves its lines bare, so there is
        // no per-line prefix to key on. The two halves are asserted directly instead.)
        $build = $this->read('deploy/windows/shell/build-shell.ps1');
        self::assertStringContainsString(
            'MediaBrowserShell.cs',
            $build,
            'The header no longer says the C# window existed and was deleted. That note IS '
            . 'the protection — without it the next reader re-adds a compile step in good '
            . 'faith, with nothing on the page to warn them.',
        );
        preg_match_all("/Invoke-Csc -ExeName '([^']+)'/", $build, $compiled);
        self::assertSame(
            ['TabularrRun.exe', 'TabularrTray.exe'],
            $compiled[1],
            'This script compiles two C# executables, the task launcher and the tray icon. A third '
            . 'csc call means the C# window is being built again.',
        );

        // ...while still building the launcher, which is the reason the script survives.
        self::assertStringContainsString(
            "-ExeName 'TabularrRun.exe'",
            $build,
            'build-shell.ps1 must still build TabularrRun.exe — trimmed, not deleted. '
            . 'Without it the scheduled task flashes a console on every start.',
        );
    }

    /**
     * The app's own Shut down closes the window; its own Restart deliberately does not.
     *
     * The NAME half of this. That the page's `shutdown_notice` reaches a command the shell
     * actually declares. Belongs to {@see self::testTheTauriShellDeclaresEveryCommandThePageCalls},
     * which checks the commands through all three places each one has to be named. What is
     * left here is the asymmetry between the two power actions, which no vocabulary gate can
     * see: closing on a restart turns it into a quit, and the page reloads itself when the
     * launch id changes so there is nothing for the window to do.
     *
     * A `window.chrome.webview` literal that had to match a constant in the C# shell
     * went in 2026-08 with that shell. The branch must not come back, because inside
     * Tauri the webview is WebView2 and the test says yes to a host that is not
     * listening. `desktop-shell.js` carries that warning; this asserts it stays.
     */
    public function testShutDownClosesTheAppWindowAndRestartLeavesItOpen(): void
    {
        $js = $this->read('web/assets/js/app/desktop-shell.js');
        $menu = $this->read('web/assets/js/app/system-menu.js');

        self::assertStringContainsString(
            'invoke("shutdown_notice")',
            $js,
            'Shut down must tell the shell, or the window sits over a server that has gone.',
        );

        // Restart: the page reloads itself when the launch id changes, and closing the window
        // would turn a restart into a quit.
        self::assertStringNotContainsString(
            'notifyHostOfShutdown();
            showRestartOverlay',
            $menu,
            'Restart must leave the window open.',
        );

        // The C#-era host test must not reappear on either module.

        // The needle is `chrome`, not `chrome.webview`, and that is not fussiness: the
        // branch that was here read `win.chrome?.webview`, which does not contain the longer
        // string at all. A mutation check planting the old code back verbatim sailed through
        // the first version of this gate. Anyone re-adding it must still write `chrome`.
        $this->assertOnlyNamedInComments(
            'chrome',
            $js,
            'web/assets/js/app/desktop-shell.js',
            '*',
            'It branches on window.chrome.webview again. Inside Tauri that is TRUE, and a raw '
            . 'postMessage into Tauri\'s own IPC channel is swallowed as a malformed message '
            . '— the shell never learns the app stopped.',
        );
        $this->assertOnlyNamedInComments(
            'chrome',
            $menu,
            'web/assets/js/app/system-menu.js',
            '*',
            'It picks a host again. Which host it is belongs to desktop-shell.js.',
        );
    }

    /**
 * WITHOUT A STATIC CRT THE SHIPPED SHELL DOES NOT START, AND SAYS NOTHING.
 *
 * Rust on MSVC links the C runtime dynamically by default, so the exe imports
 * VCRUNTIME140.dll and MSVCP140.dll - which a clean Windows has only if somebody
 * installed the Visual C++ redistributable. Measured on a fresh Windows 11 guest in the
 * lab, 2026-08-22: App mode's window exited instantly with 0xC0000135
 * (STATUS_DLL_NOT_FOUND), no window, no message, no event-log entry.
 *
 * This is gated rather than trusted because every machine that would notice already has
 * the redistributable. A development box, a build host and a CI runner all pass with the
 * flag removed; only a user's machine fails, and the installer that produced it looks
 * perfect. It is the same borrowing lesson the installer already learned once, when the
 * FrankenPHP bundle turned out not to carry its own CRT either.
 *
 * The flag lives in desktop/.cargo/config.toml rather than in an environment variable so
 * that it belongs to the source tree, not to whoever happens to run the build.
 */
    public function testAppModesWindowLinksTheCRuntimeStatically(): void
    {
        $cargoConfig = $this->read('desktop/.cargo/config.toml');

        self::assertStringContainsString(
            'x86_64-pc-windows-msvc',
            $cargoConfig,
            'The static-CRT flag must be scoped to the MSVC target the installer ships.',
        );
        self::assertStringContainsString(
            '+crt-static',
            $cargoConfig,
            'App mode\'s window must link the CRT statically. Without it the shipped exe '
            . 'exits with STATUS_DLL_NOT_FOUND on any machine that has no Visual C++ '
            . 'redistributable, which is every clean Windows install.',
        );

        // And nothing may quietly ship the DLLs instead: the build and the install check both
        // assert their ABSENCE, so a well-meaning "just copy the runtime" fix would fail there
        // rather than here, and this points at that.
        $builder = $this->read('deploy/windows/shell/build-shell.ps1');
        self::assertStringNotContainsString(
            'VCRUNTIME140',
            $builder,
            'The shell is self-contained. Staging a CRT DLL beside it contradicts '
            . 'build-installer.ps1 and verify-install.ps1, which both fail on its presence.',
        );
    }

    /**
 * The Tauri shell has the SAME cross-language literal problem, three times over, and
 * one of them is invisible until a user closes the window.
 *
 * A `#[tauri::command]` is only callable when it appears in THREE places - the handler
 * list, build.rs's ACL command list, and an `allow-` entry in the capability - and Tauri
 * refuses an undeclared one at runtime with "not allowed by ACL". Nothing in Rust or in
 * JavaScript catches a name that is present in two of them. Measured: the first run of
 * the shell against the real app reached the page, injected the bridge, and failed
 * exactly that way.
 */
    public function testTheTauriShellDeclaresEveryCommandThePageCalls(): void
    {
        $handlers = $this->read('desktop/src/main.rs');
        $manifest = $this->read('desktop/build.rs');
        $capability = $this->read('desktop/capabilities/default.json');
        // Every page-side module that invokes the shell, not just the bridge: Settings to
        // Desktop calls two commands of its own from desktop-settings.js, and a command
        // reachable from one file and declared for none is the same ACL failure.
        $js = $this->read('web/assets/js/app/desktop-shell.js')
            . $this->read('web/assets/js/app/desktop-drag.js')
            . $this->read('web/assets/js/app/desktop-settings.js')
            . $this->read('web/assets/js/app/settings-directory-picker.js');

        // The commands the PAGE invokes by name, and what each one is for.
        $commands = [
            'open_path'              => 'open a file with the user\'s own program',
            'open_with'              => 'show the OS "Open with" chooser',
            'reveal_in_file_manager' => 'reveal a file in Explorer',
            'start_native_drag'      => 'drag files out to Explorer and other programs',
            'quit_verdict'           => 'answer the shell\'s close request',
            'quit_busy_reply'        => 'answer the busy question the page draws on quit',
            'shutdown_notice'        => 'tell the shell the app is stopping itself',
            'new_window'             => 'open another window onto the same app (Ctrl+N)',
            'get_shell_settings'     => 'read this machine\'s own settings',
            'set_shell_settings'     => 'write this machine\'s own settings',
            'pick_directory'         => 'choose a directory for a settings field',
            'pick_user_app_program'  => 'choose a program for naming a new user app',
            'list_user_apps'         => 'read this machine\'s own named apps',
            'add_user_app'           => 'name a program, or change the program a name runs',
            'remove_user_app'        => 'forget a named app',
            'launch_user_app'        => 'run a named app on a file, the Default Apps user-app choice',
        ];

        foreach ($commands as $command => $purpose) {
            self::assertStringContainsString(
                $command,
                $js,
                sprintf('The page calls %s to %s.', $command, $purpose),
            );
            self::assertStringContainsString(
                $command,
                $handlers,
                sprintf('%s must be in generate_handler! or the invoke never reaches it.', $command),
            );
            self::assertStringContainsString(
                sprintf('"%s"', $command),
                $manifest,
                sprintf(
                    '%s must be in build.rs COMMANDS or no allow- permission is generated for it.',
                    $command,
                ),
            );
            self::assertStringContainsString(
                sprintf('"allow-%s"', str_replace('_', '-', $command)),
                $capability,
                sprintf(
                    '%s must be granted in capabilities/default.json or Tauri refuses it by ACL.',
                    $command,
                ),
            );
        }
    }

    /**
     * The pages are granted no plugin command that widens what the window may read or write.
     *
     * The dialog plugin's open and save commands add the path a person picks to the window's
     * file scopes, a folder with everything below it when the page asks for that, and the
     * grant lasts until the window closes. No page calls either, because the shell opens its
     * own pickers from Rust, where no permission applies, so a page that could call them would
     * hold reach it never needs. The file plugin is not registered, and none of its commands
     * may be granted while it is not.
     */
    public function testThePagesHoldNoPluginCommandThatWidensFileAccess(): void
    {
        $capability = json_decode($this->read('desktop/capabilities/default.json'), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($capability);
        self::assertIsArray($capability['permissions'] ?? null);
        $permissions = array_values(array_filter($capability['permissions'], is_string(...)));
        self::assertContains('notification:allow-notify', $permissions, 'The read found the permission list.');

        $dialog = array_values(array_filter($permissions, static fn(string $permission): bool => str_starts_with($permission, 'dialog:')));
        self::assertSame(
            ['dialog:allow-message'],
            $dialog,
            'The pages hold the dialog plugin\'s message command alone, which window.alert and window.confirm '
            . 'use. dialog:default grants open and save too, and each adds a picked path to the window\'s scopes.',
        );
        self::assertSame(
            [],
            array_values(array_filter($permissions, static fn(string $permission): bool => str_starts_with($permission, 'fs:'))),
            'The file plugin is not registered, so no page holds one of its commands.',
        );
        self::assertStringNotContainsString('tauri_plugin_fs', $this->read('desktop/src/main.rs'));
    }

    /**
     * Every command the shell registers is declared and granted, whether or not a page calls
     * it yet. The test above reads the page's calls, so a command no page calls yet passes it
     * while Tauri would refuse it by ACL. `add_user_app` and `remove_user_app` sat in
     * `generate_handler!` that way with no declaration behind them.
     */
    public function testEveryRegisteredShellCommandIsDeclaredAndGranted(): void
    {
        preg_match('/tauri::generate_handler!\[(.*?)\]/s', $this->read('desktop/src/main.rs'), $handler);
        self::assertArrayHasKey(1, $handler, 'main.rs registers its commands in one generate_handler! list.');
        $registered = [];
        foreach (explode(',', $handler[1] ?? '') as $entry) {
            $entry = trim($entry);
            if ($entry !== '') {
                $segments = explode('::', $entry);
                $registered[] = end($segments);
            }
        }

        preg_match('/const COMMANDS: &\[&str\] = &\[(.*?)\];/s', $this->read('desktop/build.rs'), $manifest);
        self::assertArrayHasKey(1, $manifest, 'build.rs declares its commands in one COMMANDS list.');
        preg_match_all('/"([a-z0-9_]+)"/', $manifest[1] ?? '', $declared);
        $declaredNames = $declared[1];

        $capability = json_decode($this->read('desktop/capabilities/default.json'), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($capability);
        self::assertIsArray($capability['permissions'] ?? null);
        $granted = [];
        foreach ($capability['permissions'] as $permission) {
            if (is_string($permission) && str_starts_with($permission, 'allow-')) {
                $granted[] = str_replace('-', '_', substr($permission, strlen('allow-')));
            }
        }

        // The claim page of a Linux Server is the one page that enters the claim code, so the
        // file, whose permissions the bundled pages hold too, leaves that command out.
        self::assertNotContains('enter_claim_code', $granted);
        $main = $this->read('desktop/src/main.rs');
        self::assertStringContainsString('const CLAIM_PERMISSION: &str = "allow-enter-claim-code";', $main);
        self::assertMatchesRegularExpression(
            '/if cfg!\(target_os = "linux"\) \{\s+capability = capability\.permission\(CLAIM_PERMISSION\);/',
            $main,
            'Only a Linux Server\'s own origin is granted it.',
        );
        $granted[] = 'enter_claim_code';

        self::assertContains('add_user_app', $registered, 'The parse found the handler list.');
        self::assertSame(
            [],
            array_values(array_diff($registered, $declaredNames)),
            'Registered in generate_handler! but missing from build.rs COMMANDS, so Tauri '
            . 'generates no allow- permission for them.',
        );
        self::assertSame(
            [],
            array_values(array_diff($registered, $granted)),
            'Registered in generate_handler! but not granted as allow-<command> in '
            . 'capabilities/default.json, so Tauri refuses them by ACL.',
        );
        self::assertSame(
            [],
            array_values(array_diff($declaredNames, $registered)),
            'Declared in build.rs COMMANDS but registered nowhere in generate_handler!.',
        );
        self::assertSame(
            [],
            array_values(array_diff($granted, $registered)),
            'Granted in capabilities/default.json but registered nowhere in generate_handler!.',
        );
    }

    /**
     * The title bar command is asked by a script the shell runs in every page, not by a page
     * module, so the declaration test above cannot find it in the page's JavaScript.
     */
    public function testTheTitleBarCommandIsDeclaredAndAskedAfterEveryPageLoad(): void
    {
        $titleBar = $this->read('desktop/src/title_bar.rs');
        $main = $this->read('desktop/src/main.rs');

        self::assertStringContainsString("core.invoke('title_bar_for_page'", $titleBar);
        self::assertStringContainsString('title_bar_for_page,', $main);
        self::assertStringContainsString('"title_bar_for_page"', $this->read('desktop/build.rs'));
        self::assertStringContainsString('"allow-title-bar-for-page"', $this->read('desktop/capabilities/default.json'));
        self::assertStringContainsString('PageLoadEvent::Finished', $main);
        self::assertStringContainsString('title_bar::ask(&webview);', $main);
        self::assertStringContainsString('title_bar::ask(&window);', $main, 'A saved change reaches every open window.');

        // The page's buttons need these, and the ACL refuses an ungranted call with no error
        // the user can see.
        $capability = $this->read('desktop/capabilities/default.json');
        foreach (['minimize', 'toggle-maximize', 'is-maximized', 'close', 'start-dragging', 'set-theme'] as $permission) {
            self::assertStringContainsString('"core:window:allow-' . $permission . '"', $capability);
        }
    }

    /**
     * The drop targets are registered again whenever a page finishes loading, and the top-level
     * window holds a fallback a drag reaches only when no window of the page holds one. On a
     * fresh Windows 11 guest on 2026-12-03 the first window took no file dragged in from Explorer,
     * and its WebView2 browser window held no target, while the targets had been registered once,
     * when the window was built. A registration that leaves that window without one, and every
     * drag that enters, write a `[shell]` line, so the next refusal names its step.
     */
    public function testTheDropTargetsAreRegisteredAgainAfterEveryPageLoadAndLogged(): void
    {
        $main = $this->read('desktop/src/main.rs');
        $dropIn = $this->read('desktop/src/drop_in.rs');

        $pageLoad = substr($main, (int) strpos($main, '.on_page_load('));
        $finished = substr($pageLoad, 0, (int) strpos($pageLoad, 'PageLoadEvent::Started'));
        self::assertStringContainsString('drop_in::register_again(&window)', $finished, 'Each page load registers the drop targets again.');
        self::assertStringContainsString('let fallback: IDropTarget = DropTarget::fallback(parent, owner.clone()).into();', $dropIn);
        self::assertStringContainsString('super::registration_note("after the page loaded", &windows)', $dropIn);
        self::assertStringContainsString('if let Some(line) = super::drag_note(paths.len(), entry) {', $dropIn);
        self::assertStringContainsString('super::fallback_entry((!under.0.is_null()).then_some(under.0 as isize), self.hwnd.0 as isize)', $dropIn);
        self::assertStringContainsString('fn note_drag_in(', $main);
    }

    /**
 * EVERY WINDOW GETS THE BRIDGE, NOT JUST THE FIRST.
 *
 * A Tauri capability applies only to the window labels it lists. With `["main"]`. Which
 * is what it said while there was one window. A second window loads the app, gets
 * `window.__TAURI__` injected, and then has EVERY invoke refused by the ACL. That
 * presents exactly like the missing-declaration trap above: a working-looking window
 * where the drag does nothing, the context menu does nothing, and the console blames an
 * ACL that appears correct.
 *
 * Nothing else can catch it. The Rust compiles, the commands are declared three times
 * over, the first window works perfectly, and the only failing case is a window a
 * developer has to remember to open.
 */
    public function testEveryWindowIsCoveredByTheCapabilityNotJustTheFirst(): void
    {
        $capability = json_decode($this->read('desktop/capabilities/default.json'), true);
        self::assertIsArray($capability);

        $windows = $capability['windows'] ?? null;
        self::assertIsArray($windows, 'The capability must still name which windows it covers.');

        self::assertContains(
            'main',
            $windows,
            'The first window is labeled `main` (FIRST_WINDOW in src/main.rs).',
        );
        self::assertContains(
            'win-*',
            $windows,
            'Windows after the first are labeled win-2, win-3, … by open_window(). Without a '
            . 'pattern covering them they load the app and then have every command refused by '
            . 'the ACL, which looks like a broken shell rather than a missing permission.',
        );

        // ...and the labels the shell actually mints have to be the ones that pattern covers.
        $main = $this->read('desktop/src/main.rs');
        self::assertStringContainsString(
            'const FIRST_WINDOW: &str = "main";',
            $main,
            'The first window\'s label is frozen: tauri-plugin-window-state keys its saved '
            . 'geometry by label, so renaming it forgets where everybody\'s window was.',
        );
        self::assertStringContainsString(
            'let candidate = format!("win-{slot}");',
            $main,
            'New windows must be labeled win-N, matching the capability pattern.',
        );
    }

    /**
     * Only the Server's own port holds the shell's commands, and the window hands the OS
     * opener only web and mail links.
     *
     * A capability file that named every local port gave the commands to any local web
     * service a script or a link reached, and the opener ran whatever program registered a
     * scheme. `cargo test` checks the patterns themselves, and this keeps the shape in the gate.
     */
    public function testOnlyTheServersOwnPortHoldsTheCommands(): void
    {
        $capability = json_decode($this->read('desktop/capabilities/default.json'), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($capability);
        self::assertArrayNotHasKey('remote', $capability, 'The capability file names no remote origin, because its port would be every port.');

        $main = $this->read('desktop/src/main.rs');
        self::assertStringContainsString('match this_machines_app_capability(port).map(|capability| app.add_capability(capability)) {', $main);
        self::assertStringContainsString('let port = self.endpoint.port();', $main, 'The port granted is the one the Server was found on.');
        self::assertStringContainsString('.remote(format!("http://127.0.0.1:{port}"))', $main);
        self::assertStringNotContainsString('.remote(format!("http://localhost:{port}"))', $main, 'localhost may resolve to an address the port check does not judge.');
        self::assertStringContainsString('url.port_or_known_default() == port', $main, 'The link guards treat only the port of the Server as the app.');

        $commands = $this->read('desktop/src/commands.rs');
        self::assertStringContainsString('matches!(url.scheme(), "http" | "https" | "mailto")', $commands);
        self::assertStringContainsString("if !is_handed_on(url) {", $commands);
    }

    /**
 * A LINK THAT ASKS FOR A NEW WINDOW HAS TO BE ANSWERED, AND SILENCE IS THE DEFAULT.
 *
 * `target="_blank"` and `window.open()` do not reach `on_navigation` at all - WebView2
 * raises them as NewWindowRequested, a separate event, and wry denies it outright when no
 * handler is registered. Nothing is logged and nothing appears, so every external link in
 * the app was simply inert inside the window while working perfectly in a browser tab
 * (owner-reported, 2026-08-27: the TVDB / TMDB / IMDB, MusicBrainz and media-server chips
 * in media-detail-panel.php, all `target="_blank"`).
 *
 * The two destinations are different answers and both are asserted, because getting the
 * predicate backwards is just as silent: an app page would open in the user's browser, and
 * a Servarr instance would open chromeless with no address bar and no way back.
 */
    /**
     * Ctrl+N builds its window on a later turn of the event loop, never inside the command.
     *
     * A plain command runs inside WebView2's message handler, and a window built there stays
     * on `about:blank` on Windows. Only a desktop session shows it, so the shape is held here.
     */
    public function testNewWindowIsBuiltOutsideTheWebViewMessageHandler(): void
    {
        $main = $this->codeOnly($this->read('desktop/src/main.rs'), 'new_window');

        self::assertStringContainsString(
            "#[tauri::command(async)]\nfn new_window(app: tauri::AppHandle)",
            $main,
            'A plain #[tauri::command] runs on the main thread inside WebMessageReceived, and '
            . 'the window it builds there never leaves about:blank.',
        );

        $begin = strpos($main, 'fn new_window(');
        self::assertIsInt($begin);
        $end = strpos($main, "\n}\n", $begin);
        self::assertIsInt($end);
        $body = substr($main, $begin, $end - $begin);

        self::assertStringContainsString(
            'app.run_on_main_thread(move || {',
            $body,
            'The window is still built on the main thread, which owns its drop target and its '
            . 'session-end subclass, but on a turn of its own.',
        );
        self::assertStringContainsString('open_window(&handle)', $body);
    }

    /**
     * A relaunch opens its window on a later turn of the event loop, never in the callback.
     *
     * The single-instance callback runs inside that plugin's window procedure, where tao does
     * not buffer nested messages. A window built there restores its saved position while
     * Tauri holds the plugin-store lock, and the WM_MOVE that sends back takes the same lock,
     * so every window stops responding. Only a desktop session shows it.
     */
    public function testASecondLaunchOpensItsWindowOutsideTheSingleInstanceCallback(): void
    {
        $main = $this->codeOnly($this->read('desktop/src/main.rs'), 'single_instance::init');

        self::assertMatchesRegularExpression(
            '/tauri_plugin_single_instance::init\(\|app, argv, _cwd\| \{\s*answer_another_launch\(app, &argv\);\s*\}\)/',
            $main,
            'The shell no longer hands a later launch from the single-instance plugin to answer_another_launch.',
        );
        self::assertStringContainsString('instance.serve(move |argv| answer_another_launch(&handle, &argv));', $main);
        $begin = strpos($main, 'fn answer_another_launch(');
        self::assertIsInt($begin, 'The single-instance callback is not where this gate looks for it.');
        $end = strpos($main, "\n}\n", $begin);
        self::assertIsInt($end, 'The single-instance callback has no end this gate can find.');
        $callback = substr($main, $begin, $end - $begin);

        self::assertStringContainsString(
            'std::thread::spawn(move || {',
            $callback,
            'Asking for the main thread from the main thread runs the work inline, inside the '
            . 'plugin window procedure, so the callback has to hand it to another thread first.',
        );
        self::assertStringContainsString('.run_on_main_thread(move || {', $callback);
        self::assertStringContainsString('answer_a_second_launch(&handle, front_first, Asker::LaterLaunch(token))', $callback);

        foreach (['open_window(', 'open_window_at(', 'build_window('] as $builds) {
            self::assertStringNotContainsString(
                $builds,
                $callback,
                'The callback builds a window itself, and a saved position then deadlocks the '
                . 'whole process on the plugin-store lock.',
            );
        }
    }

    /**
     * On Windows every launch opens another window, from the Start menu, the desktop icon, the
     * taskbar's New Window, or Shift+click on the taskbar button, as Chrome, Edge, and File
     * Explorer do, and only the tray's Open, which passes --focus, brings the open window forward.
     * On Linux and macOS a launch brings the open window forward, as their docks and app menus do
     * for a running program.
     *
     * A launch that brought the open window forward on Windows left Shift+click on the taskbar
     * button unable to open a second window, which a Windows user expects of a program with
     * several windows.
     */
    public function testALaunchOpensAnotherWindowOnWindowsAndShowsTheAppElsewhere(): void
    {
        $main = $this->codeOnly($this->read('desktop/src/main.rs'), 'single_instance::init');
        $begin = strpos($main, 'fn what_a_later_launch_asks(');
        self::assertIsInt($begin, 'A later launch is no longer read by what_a_later_launch_asks.');
        $end = strpos($main, "\n}\n", $begin);
        self::assertIsInt($end);
        $reading = substr($main, $begin, $end - $begin);

        self::assertStringContainsString('const A_LAUNCH_OPENS_ANOTHER_WINDOW: bool = cfg!(windows);', $main, 'A plain launch opens another window on some other set of systems than Windows alone.');
        self::assertStringContainsString(
            "if opens_another_window && !launch.focus {\n        return LaterLaunch::AnotherWindow;\n    }",
            $reading,
            'A plain later launch on Windows no longer opens another window, or the tray\'s Open opens one too.',
        );
        self::assertStringEndsWith('LaterLaunch::ShowTheApp', rtrim($reading), 'A later launch that is no request for another window does not show the app.');
        self::assertStringContainsString('what_a_later_launch_asks(argv, A_LAUNCH_OPENS_ANOTHER_WINDOW)', $main, 'The launch is read for some system other than the one it runs on.');
        self::assertStringContainsString('LaterLaunch::AnotherWindow => false,', $main, 'A request for another window fronts the open one first.');
    }

    /**
     * Windows' tray icon and the menu a right-click on the taskbar button opens each offer New
     * Window, as the Linux and macOS trays and a Windows browser's menus do. Each starts the window's
     * program with no argument, which on Windows opens another window.
     */
    public function testTheWindowsTrayAndTaskbarMenuOfferNewWindow(): void
    {
        $tray = $this->codeOnly($this->read('deploy/windows/shell/tray/TrayIcon.cs'), 'OpenNewWindow');
        self::assertStringContainsString('menu.Items.Add("New Window").Click += delegate { OpenNewWindow(); };', $tray, 'The Windows tray icon has no New Window item.');
        $begin = strpos($tray, 'private void OpenNewWindow()');
        self::assertIsInt($begin, 'The tray\'s New Window runs no method this gate can find.');
        self::assertStringContainsString('if (!StartShell(""))', substr($tray, $begin, 200), 'The tray\'s New Window passes an argument, and only a launch with none opens another window.');

        $main = $this->codeOnly($this->read('desktop/src/main.rs'), 'jump_list');
        $jumpList = $this->codeOnly($this->read('desktop/src/jump_list.rs'), 'NEW_WINDOW_TITLE');
        self::assertStringContainsString('pub const NEW_WINDOW_TITLE: &str = "New Window";', $jumpList);
        self::assertStringContainsString('link.SetArguments(&HSTRING::new())?;', $jumpList, 'The taskbar menu\'s New Window passes an argument, and only a launch with none opens another window.');
        self::assertStringContainsString('list.AddUserTasks(', $jumpList);
        // The title's string is COM's memory, freed by PropVariantClear. One in Rust's own memory
        // corrupted the window process's heap within a second of every start on a Windows 11 guest.
        self::assertStringContainsString('.pwszVal = SHStrDupW(', $jumpList, 'The title of the taskbar menu item is not memory of COM.');
        self::assertStringContainsString('PropVariantClear(&mut value)', $jumpList);
        self::assertStringContainsString('list.SetAppID(&HSTRING::from(app_id))?;', $jumpList, 'The taskbar menu is written under some id other than the app\'s.');

        // The process takes the Start menu shortcut's id before its first window, because a window's
        // taskbar button takes the id the process has when the window opens, and the jump list shows
        // only on a button with the id it was written under.
        $setup = substr($main, (int) strpos($main, '.setup(move |app| {'));
        $takes = strpos($setup, 'jump_list::take_the_app_id(&app_id);');
        $first = strpos($setup, 'build_window(app.handle(), FIRST_WINDOW, selftest)');
        self::assertIsInt($takes, 'The window process takes no taskbar id of its own.');
        self::assertIsInt($first);
        self::assertLessThan($first, $takes, 'The first window opens before the process takes the taskbar id, so its button lacks the menu.');
        self::assertStringContainsString('let app_id = app.config().identifier.clone();', $setup);
        self::assertStringContainsString('"identifier": "com.tabularr.tabularr.shell"', $this->read('desktop/tauri.conf.json'));
        self::assertStringContainsString('AppUserModelID: "com.tabularr.tabularr.shell"', $this->read('deploy/windows/installer/tabularr.iss'), 'The Start menu shortcut declares another id than the window takes, so a pinned button and the window part.');
    }

    /**
     * The "still running" toast reaches Windows before the last window's process exits.
     *
     * `tauri-plugin-notification`'s `show()` spawns the toast onto the async runtime and
     * returns, and closing the last window ends the process before that task runs. Only a
     * desktop session shows it, through the notification history.
     */
    public function testTheStillRunningToastIsShownBeforeTheProcessExits(): void
    {
        $main = $this->codeOnly($this->read('desktop/src/main.rs'), 'say_it_is_still_running');

        $begin = strpos($main, 'fn say_it_is_still_running(');
        self::assertIsInt($begin);
        $end = strpos($main, "\n}\n", $begin);
        self::assertIsInt($end);
        $body = substr($main, $begin, $end - $begin);

        self::assertStringNotContainsString(
            '.notification()',
            $body,
            'The plugin shows the toast from a spawned task, and the process exits first.',
        );
        self::assertStringContainsString(
            'notice::show(&window.app_handle().config().identifier)',
            $body,
            'Windows shows a toast only for an AppUserModelID that a Start-menu shortcut declares.',
        );

        // The WinRT call is made in place, and Show() returns once Windows has the toast.
        $notice = $this->codeOnly($this->read('desktop/src/notice.rs'), 'notice');
        self::assertStringContainsString('ToastNotificationManager::CreateToastNotifierWithId(', $notice);
        self::assertStringContainsString('.Show(&toast)', $notice);
        self::assertStringNotContainsString('spawn', $notice);
    }

    public function testALinkThatOpensANewWindowReachesTheBrowserOrAnAppWindow(): void
    {
        $main = $this->codeOnly($this->read('desktop/src/main.rs'), 'on_new_window');

        self::assertStringContainsString(
            '.on_new_window(move |url: tauri::Url, _features| {',
            $main,
            'Without a NewWindowRequested handler every target="_blank" in the app is inert '
            . 'inside the window, with nothing logged.',
        );
        self::assertStringContainsString(
            'commands::open_external(&url);',
            $main,
            'An external link must reach the real browser on this machine.',
        );
        self::assertStringContainsString(
            'open_window_at(&handle, Some(url))',
            $main,
            'One of our own pages must open as another app window, not in a browser.',
        );
        self::assertStringContainsString(
            'tauri::webview::NewWindowResponse::Deny',
            $main,
            'The popup WebView2 would offer has no address bar and no back button; both '
            . 'answers open their own container instead.',
        );

        // ONE READING OF "is this us", shared by both guards. Two would drift the moment
        // either was touched, and the symptom would point at the guard that was NOT edited.
        // The navigation guard reads the same two halves through `navigation_for`, which adds
        // only whether the Server holds its port.
        self::assertSame(
            2,
            substr_count($main, 'is_this_machines_app('),
            'The new-window guard asks the predicate: one declaration and one call. Another '
            . 'is a second reading of "is this us", and it drifts the moment either is touched.',
        );
        self::assertStringContainsString(
            "fn is_this_machines_app(url: &tauri::Url, port: Option<u16>) -> bool {\n    is_the_servers_origin(url, port) || is_bundled_page(url)\n}",
            $main,
            'The predicate is the two halves the navigation guard reads, and nothing else.',
        );
        self::assertSame(3, substr_count($main, 'is_bundled_page('), 'One declaration and the two readers of it.');
        self::assertSame(
            4,
            substr_count($main, 'is_the_servers_origin('),
            'One declaration, the two readers of it, and the reader of the port the Server left.',
        );
        self::assertStringContainsString('match navigation_for(url, port, held) {', $main, 'The navigation guard decides through navigation_for.');
    }

    /**
 * A WINDOW'S OWN EVENTS MUST NOT REACH THE OTHER WINDOWS.
 *
 * Tauri's plain `emit` goes to every window in the process. That was indistinguishable
 * from targeting while there was one window, and is wrong for all four things this shell
 * emits:
 *
 * - the drag-over stream carries THIS window's client pixels, so another window
 * resolves them against its own layout and highlights whatever is at those
 * coordinates. And a drop is then handled twice;
 * - the splash's starting/failed messages would paint over a window that is already
 * showing the app;
 * - `shell://quit-requested` would ask every page to quit, and each would POST its own
 * quit request to the server.
 *
 * Every one of those is silent: the events arrive, the pages act on them, and nothing
 * reports an error.
 */
    public function testEveryShellEventIsAddressedToOneWindow(): void
    {
        foreach (['desktop/src/main.rs', 'desktop/src/drop_in.rs', 'desktop/src/paste_witness.rs'] as $source) {
            $code = $this->codeOnly($this->read($source), 'emit');

            self::assertStringNotContainsString(
                'window.emit("',
                $code,
                $source . ' emits an event to EVERY window. Use emit_to(window.label(), …) — '
                . 'a plain emit is a broadcast, and these events all describe one window.',
            );
            self::assertStringNotContainsString(
                'self.window.emit(',
                $code,
                $source . ' emits an event to EVERY window. Use emit_to(self.window.label(), …).',
            );
        }

        // And the drop stream in particular, because its coordinates make the damage concrete.
        self::assertStringContainsString(
            'let _ = self.window.emit_to(self.window.label(), event, update);',
            $this->read('desktop/src/drop_in.rs'),
            'The drag-over stream must reach only the window the cursor is over.',
        );

        // Settings live in one window and a media table may be open in another, so a
        // write has to tell every window. Still with emit_to, never a plain emit.
        $main = $this->read('desktop/src/main.rs');
        self::assertStringContainsString(
            'for (label, window) in app.webview_windows()',
            $main,
            'set_shell_settings must loop every window rather than emitting a broadcast.',
        );
        self::assertStringContainsString(
            'window.emit_to(&label, "shell-settings-changed", settings)',
            $main,
            'The settings-changed event must be addressed to each window by label.',
        );
    }

    /**
 * AND THE PAGE HALF, BECAUSE `emit_to` ON ITS OWN DOES NOT NARROW ANYTHING.
 *
 * Tauri filters an event on the LISTENER's declared target, and a listener that declares
 * none is `EventTarget::Any`. Which short-circuits the emitter's filter outright:
 *
 * // tauri-2.11.6/src/event/listener.rs
 * *target == EventTarget::Any || filter.as_ref().map(|f| f(target)).unwrap_or(true)
 *
 * The JS `listen(event, handler)` registers exactly that when no target is given. So the
 * careful `emit_to` above bought nothing until the page said which window it was, and
 * dragging between two Tabularr windows put the Move/Copy question up in both of
 * them. Answering it in one left the other's dialog standing over a drop already dealt
 * with (owner-reported, 2026-08-27).
 *
 * Asserted as "no module calls the raw `listen` except the one that owns the rule",
 * because the failure is silent in both directions and only ever shows with a second
 * window open. Which no test harness and no single-window session has.
 */
    public function testThePageListensForItsOwnWindowsEventsAndNoOthers(): void
    {
        $owner = 'web/assets/js/app/desktop-events.js';

        self::assertStringContainsString(
            'listen(event, handler, {target: label});',
            $this->read($owner),
            'A bare string target is {kind: "AnyLabel", label} in the runtime, which is the '
            . 'shape emit_to(window.label(), …) produces on the Rust side.',
        );

        foreach (['desktop-shell', 'desktop-drag', 'drop-import', 'desktop-notify', 'desktop-settings'] as $module) {
            $path = 'web/assets/js/app/' . $module . '.js';
            $code = $this->codeOnly($this->read($path), 'listen');

            self::assertStringNotContainsString(
                '.event.listen(',
                $code,
                $path . ' listens without saying which window it is. That listener is '
                . 'EventTarget::Any and receives the events of EVERY other window too. '
                . 'Go through listenToThisWindow() in desktop-events.js.',
            );
            self::assertStringNotContainsString(
                '?.event?.listen(',
                $code,
                $path . ' listens without saying which window it is — see desktop-events.js.',
            );
        }
    }

    /**
 * Quitting closes every window; closing one window quits nothing.
 *
 * The close contract only runs at all for the LAST window. Anything else is a window
 * closing, and the Server is not in the conversation. In the other direction, once the
 * Server has been asked to stop, a window left open is a page whose server is draining
 * underneath it, which reads as a crash.
 */
    public function testOnlyTheLastWindowsCloseCanStopTheServer(): void
    {
        $main = $this->read('desktop/src/main.rs');

        self::assertStringContainsString(
            'if !is_last_window(window) {',
            $main,
            'Closing one of several windows must not run the quit contract.',
        );
        self::assertStringContainsString(
            'window.app_handle().webview_windows().len() <= 1',
            $main,
            'The closing window is still in the map during CloseRequested, so "the last one" '
            . 'is a map of exactly one.',
        );

        // The other direction: a stop takes every window with it.
        self::assertStringContainsString(
            'close_every_window(window);',
            $main,
            'Once the Server is stopping, no window may be left sitting over it.',
        );
        self::assertMatchesRegularExpression(
            '/close_for_real\(window, shell\);\s*\n\s*\n\s*\/\/[^\n]*\n(\s*\/\/[^\n]*\n)*\s*close_every_window\(window\);/',
            $main,
            'close_every_window must come AFTER close_for_real: agreed() has to be set first, '
            . 'or each of those closes asks the quit question all over again.',
        );
    }

    /**
 * The verdict strings cross from JavaScript into Rust's serde, where an unknown tag is
 * a deserialization failure the page never sees - the shell simply times out and calls
 * every close unreachable.
 */
    public function testTheQuitVerdictVocabularyMatchesOnBothSides(): void
    {
        $js = $this->read('web/assets/js/app/desktop-shell.js');
        $rust = $this->read('desktop/src/quit.rs');

        foreach (['quitting', 'busy', 'unreachable'] as $verdict) {
            self::assertStringContainsString(
                sprintf('"%s"', $verdict),
                $js,
                sprintf('The page reports the %s verdict by this exact name.', $verdict),
            );
        }

        // The Rust side names them through serde's rename_all = "lowercase" on the enum, so
        // the variants are the vocabulary.
        self::assertStringContainsString('rename_all = "lowercase"', $rust);
        foreach (['Quitting', 'Busy', 'Unreachable'] as $variant) {
            self::assertStringContainsString(
                $variant,
                $rust,
                sprintf('quit.rs must still deserialize the %s verdict.', $variant),
            );
        }
    }

    /**
 * The busy question is drawn by the page, and its reply names cross into Rust's serde,
 * where an unknown name is a failed invoke the page never sees. The shell then falls back
 * to the native dialog on every close, which looks like the feature was never built.
 */
    public function testTheBusyReplyVocabularyMatchesOnBothSides(): void
    {
        $js = $this->read('web/assets/js/app/desktop-shell.js');
        $rust = $this->read('desktop/src/quit.rs');
        $main = $this->read('desktop/src/main.rs');

        foreach (['shown', 'quit', 'keep', 'cancel', 'unavailable'] as $reply) {
            self::assertStringContainsString(
                sprintf('"%s"', $reply),
                $js,
                sprintf('The page sends the %s reply by this exact name.', $reply),
            );
            self::assertStringContainsString(
                sprintf('BusyReply::%s', ucfirst($reply)),
                $rust,
                sprintf('quit.rs must still act on the %s reply.', $reply),
            );
        }

        foreach (['shell://quit-busy', 'shell://quit-busy-closed'] as $event) {
            self::assertStringContainsString(sprintf('"%s"', $event), $js);
            self::assertStringContainsString(sprintf('"%s"', $event), $main);
        }
    }

    /**
     * Return and Escape both press Keep Running, the first button, and only the press of Stop
     * Server itself stops it. A question that cannot be asked keeps the Server running.
     */
    public function testTheMacStopQuestionKeepsTheServerRunning(): void
    {
        $main = $this->read('desktop/src/main.rs');
        $at = strpos($main, '#[cfg(target_os = "macos")]' . "\n" . 'fn agreed_to_stop(');
        self::assertIsInt($at);
        $question = substr($main, $at, (int) strpos($main, "\n}\n", $at) - $at);
        self::assertStringContainsString('answer.send(appkit::ask_to_stop(', $question);
        self::assertStringContainsString("if asked.is_err() {\n        return false;\n    }", $question);
        self::assertStringContainsString('answered.recv().unwrap_or(false)', $question);

        $appkit = $this->read('desktop/src/appkit.rs');
        $at = strpos($appkit, 'pub fn ask_to_stop(');
        self::assertIsInt($at);
        $alert = substr($appkit, $at, (int) strpos($appkit, "\n}\n", $at) - $at);
        self::assertStringContainsString("alert.addButtonWithTitle(&NSString::from_str(\"Keep Running\"));\n    alert.addButtonWithTitle(&NSString::from_str(\"Stop Server\"));", $alert);
        self::assertStringContainsString('NSApplication::sharedApplication(mtm).stopModalWithCode(NSAlertFirstButtonReturn);', $alert);
        self::assertStringContainsString('response == NSAlertSecondButtonReturn', $alert);
        self::assertStringContainsString('let Ok(mtm) = main_thread() else { return false };', $alert);
    }

    /** macOS asks about notifications only while Tabularr is in front, so the first window asks. */
    public function testTheMacAppAsksAboutNotificationsAsItsFirstWindowOpens(): void
    {
        $main = $this->read('desktop/src/main.rs');

        self::assertMatchesRegularExpression(
            '/let window = build_window\(app\.handle\(\), FIRST_WINDOW, selftest\)\?;.*?#\[cfg\(target_os = "macos"\)\]\s+appkit::ask_to_notify\(\);\s+Ok\(\(\)\)/s',
            $main,
        );
        self::assertStringContainsString(
            '.requestAuthorizationWithOptions_completionHandler(UNAuthorizationOptions::Alert | UNAuthorizationOptions::Sound, &answered);',
            $this->read('desktop/src/appkit.rs'),
        );
    }

    /**
 * The page asks the busy question, and the native dialog stays as its fallback.
 *
 * The fallback keeps a close from waiting on a page that is wedged, reloading or gone, so
 * the bound on "shown", the recheck on a second close and the page-load signal are each
 * asserted where they are wired.
 */
    public function testTheBusyQuestionFallsBackToTheNativeDialog(): void
    {
        $main = $this->read('desktop/src/main.rs');

        self::assertStringContainsString(
            '.unwrap_or_else(|| ask_natively_about_busy(&window, tasks));',
            $main,
            'The native dialog must ask whenever the page could not.',
        );
        self::assertMatchesRegularExpression(
            '/let \[first, second, third\] = prompt\.buttons_in_order\(\);.*?MessageDialogButtons::YesNoCancelCustom\(first, second, third\)/s',
            $main,
            'The first button is the one Enter presses, and quit.rs holds it to Keep Running.',
        );
        self::assertMatchesRegularExpression(
            '/let \[keep_running, stop_anyway, cancel\] = quit::UNREACHABLE_BUTTONS;.*?YesNoCancelCustom\(keep_running\.into\(\), stop_anyway\.into\(\), cancel\.into\(\)\)/s',
            $main,
            'The dialog plugin reports a dismissed dialog as its last button, so that one is Cancel.',
        );
        self::assertStringContainsString(
            'quit::await_busy_choice(&receiver, quit::BUSY_SHOWN_TIMEOUT,',
            $main,
            'The page gets a bounded time to show the question.',
        );
        self::assertMatchesRegularExpression(
            '/if !shell\.quit\.claim\(\) \{\s*shell\.quit\.recheck_busy_question\(\);/',
            $main,
            'A second close while the page holds the question must ask the page again, or a '
            . 'wedged page leaves the window unclosable.',
        );
        self::assertMatchesRegularExpression(
            '/PageLoadEvent::Started\) \{\s*if let Some\(shell\) = webview\.try_state::<Arc<Shell>>\(\) \{'
            . '\s*shell\.quit\.lose_busy_question\(webview\.label\(\)\);/',
            $main,
            'A page load takes the modal with it, so it must end the wait.',
        );
    }

    /**
 * The one rule the port could most easily have dropped in silence.
 *
 * WinForms reported WHY a window was closing; Tauri does not. Without recovering that,
 * the shell cancels the close during a logoff to ask a question nobody can answer, and
 * Windows puts the app on the "these apps are preventing you from signing out" screen.
 *
 * AND IT MUST LATCH NOTHING. Measured on the C# shell this replaced, whose own first
 * draft of this fix did exactly that. The question arrives TWICE in a shutdown: once as
 * `WM_QUERYENDSESSION`, where not canceling *is* the "yes" and no window closes, and again
 * for the close itself. A flag set on the query outlives a shutdown the user then cancels,
 * and the next ordinary close skips the quit: the window goes and the server stays. The
 * empty guard body is load-bearing; that C# test is gone but its bug is not hypothetical.
 */
    public function testTheTauriShellStillRefusesToVoteOnAWindowsShutdown(): void
    {
        $watcher = $this->read('desktop/src/session_end.rs');
        $main = $this->read('desktop/src/main.rs');

        self::assertStringContainsString(
            'WM_QUERYENDSESSION',
            $watcher,
            'The close reason Tauri does not report is recovered from this message.',
        );
        self::assertStringContainsString(
            'should_intervene',
            $main,
            'The close path must consult it, not merely define it.',
        );

        // Nothing is latched: a shutdown the user CANCELS must leave the window able to
        // stop the app it owns. WM_ENDSESSION with wparam 0 is the cancellation.
        self::assertStringContainsString(
            'WM_ENDSESSION',
            $watcher,
            'A canceled session end must clear the flag again.',
        );
    }

    /**
 * Quitting waits for the app to actually go before the window leaves.
 *
 * The single-instance mutex is released when this process exits, so a window that closed
 * the moment the app *agreed* to stop leaves a gap: the supervisor polls for the intent
 * file twice a second and then gives the server up to ten seconds to drain
 * (docs/PROCESS_LIFECYCLE.md), and a user who quits and immediately reopens gets a second
 * window that finds the port still answering, attaches to it, and watches the app die
 * under the page it just loaded.
 *
 * The wait is also the only feedback there is. Without it the window sits there looking
 * normal and ignoring input, which is what "closing it did nothing" looks like.
 *
 * And it must never become a trap: a second close during the wait has to go through.
 */
    public function testQuittingWaitsForTheAppToStopButNeverTrapsTheWindow(): void
    {
        $main = $this->read('desktop/src/main.rs');
        $quit = $this->read('desktop/src/quit.rs');

        // The wait latches, and says so on screen. It is the only feedback there is.

        // `emit_to(window.label(), …)` and not `emit`: with more than one window a plain
        // emit would put "Stopping Tabularr…" over every open page, including ones that
        // are about to be closed anyway.
        self::assertMatchesRegularExpression(
            '/shell\.quit\.mark_stopping\(\);\s*let _ = window\.emit_to\(window\.label\(\), "shell:\/\/stopping"/',
            $main,
            'The drain wait must latch its state and tell the page, or the window sits there '
            . 'looking normal and ignoring input — which is what "closing it did nothing" '
            . 'looks like.',
        );

        // It waits on the PORT going silent. The app agreeing to stop is not the app
        // having stopped, and it is the gap between the two that this exists to close.
        self::assertMatchesRegularExpression(
            '/if !shell\.endpoint\.is_answering\(.+\) \{\s*break;\s*\}/',
            $main,
            'The wait must end on the port going quiet, not on the app agreeing to go.',
        );

        // Bounded: a window that cannot be closed because the app will not go is worse than
        // the race it prevents.
        self::assertMatchesRegularExpression(
            '/for _ in 0\.\.quit::DRAIN_ATTEMPTS \{/',
            $main,
            'The wait must be bounded and close anyway when it expires.',
        );
        self::assertMatchesRegularExpression(
            '/pub const DRAIN_ATTEMPTS: u32 = \d+;/',
            $quit,
            'The bound must stay a named constant in quit.rs, beside the interval it pairs with.',
        );
        self::assertStringContainsString(
            'close_for_real(window, shell);',
            $main,
            'close_when_stopped must close the window after the loop whether or not the port '
            . 'ever went quiet.',
        );

        // A second close during the wait goes through. Ordered BEFORE prevent_close(), or
        // the window cancels its own close into a state nothing will close it out of.
        $second = strpos($main, 'if shell.quit.is_stopping() {');
        $prevent = strpos($main, 'api.prevent_close();');
        self::assertIsInt($second, 'The close handler no longer recognizes a second close.');
        self::assertIsInt($prevent);
        self::assertLessThan(
            $prevent,
            $second,
            'Closing the window again while it drains must close it. Checked after '
            . 'prevent_close() the cancel has already happened, and the second close starts a '
            . 'second quit instead of finishing the first.',
        );
    }

    /**
 * The tray indicator is offered in EVERY install mode, and both its shortcuts follow the
 * checkbox.
 *
     * It is not hidden in App mode. The argument that the app has a window and a
 * taskbar button there so a second indicator answers a question already on screen. That
 * argument holds only while the window is open. And the window is not what runs the app.
 * The server is a background process under a scheduled task, and it can outlive the
 * window: a fault on a close path, a user ending TabularrShell.exe from Task Manager,
 * anything that takes the window without taking the task. What is left is a server
 * serving a library with nothing on screen saying so and nothing offering to stop it,
 * which is the failure reported in production. The tray is the only surface that shows it.
 *
 * So the gate is now the checkbox rather than the mode. The same shape as the desktop
 * shortcut beside it. And unchecking it has to remove BOTH shortcuts, or the box is a lie.
 */
    public function testTheTrayIndicatorIsOfferedInEveryModeAndItsShortcutsFollowTheCheckbox(): void
    {
        $iss = $this->read('deploy/windows/installer/tabularr.iss');

        // A task with no mode Check:, so the question is asked on every install.
        self::assertMatchesRegularExpression(
            '/Name: "trayicon"; Description: "[^"]+"; GroupDescription: "Optional:"\s*$/m',
            $iss,
            'The tray must be offered in every mode. A Check: here hides the question from '
            . 'whichever mode it excludes — and App mode is the one that needs it most, '
            . 'because there the server can outlive its window with nothing reporting it.',
        );

        // Both shortcuts, and both conditioned on the task rather than on a mode.
        foreach ([
            'Type: files; Name: "{commonstartup}\{#AppName} Tray.lnk"; Tasks: not trayicon',
            'Type: files; Name: "{group}\{#AppName} Tray Icon.lnk"; Tasks: not trayicon',
        ] as $rule) {
            self::assertStringContainsString(
                $rule,
                $iss,
                'Clearing the tray checkbox on a re-run must delete the shortcut it created. '
                . 'Inno removes an icon on uninstall, not when its task stops being selected.',
            );
        }

        // Each starts the program, under the name Windows keeps its own Startup apps switch by.
        foreach (['Name: "{commonstartup}\{#AppName} Tray"', 'Name: "{group}\{#AppName} Tray Icon"'] as $name) {
            $entry = $this->issEntry($iss, $name);
            self::assertStringContainsString('Filename: "{app}\deploy\windows\shell\TabularrTray.exe"', $entry);
            self::assertStringContainsString('Tasks: trayicon', $entry);
            self::assertStringNotContainsString('AppUserModelID', $entry, 'The app id is the window\'s shortcut\'s alone, whose name a notification shows.');
        }

        // ...and the icon already on screen goes with it, or the checkbox appears to have
        // done nothing until the next sign-in. (`runasoriginaluser` identifies the [Run]
        // entry: the uninstaller's copy of stop-tray.ps1 is unconditional and elevated.)
        self::assertStringContainsString(
            'runasoriginaluser; Tasks: not trayicon',
            $iss,
            'Declining the tray must also stop an icon already running in this session.',
        );
    }

    /**
     * Each icon is asked to close before it is killed. A killed process never removes its icon,
     * so an upgrade left a dead one beside the new icon until the mouse passed over it. The event
     * carries the tray's process id, so it closes only the process that was matched, and it is
     * the machine's rather than one session's, so Setup reaches the icon of every signed-in user.
     */
    public function testStopTrayAsksTheIconToCloseBeforeItKillsIt(): void
    {
        $program = $this->read('deploy/windows/shell/tray/Program.cs');
        $tray = $this->read('deploy/windows/shell/tray/TrayIcon.cs');
        $sweep = $this->read('deploy/windows/stop-install-processes.ps1');

        self::assertStringContainsString('ExitEventPrefix = @"Global\TabularrTrayIconExit-";', $program);
        self::assertStringContainsString('"Global\TabularrTrayIconExit-$processId"', $sweep);
        self::assertStringContainsString('MutexName = @"Local\TabularrTrayIcon";', $program, 'The name an earlier version\'s icon holds, so the two never show together.');
        self::assertMatchesRegularExpression('/exit\.WaitOne\(0\)\)\s*\{\s*exitTimer\.Stop\(\);\s*Application\.Exit\(\);/', $tray);
        self::assertMatchesRegularExpression('/void Dispose\(\)\s*\{[^}]*icon\.Visible = false;/', $tray, 'Exiting must hide the icon.');
        self::assertStringContainsString('if (created)', $program, 'An event somebody else made first is not this icon\'s.');

        $open = strpos($sweep, 'OpenExisting($icon.ExitEvent)');
        $wait = strpos($sweep, '$icon.Process.WaitForExit(');
        $kill = strpos($sweep, 'Stop-OneTabularrProcess -ProcessId $icon.Id -Alone');
        self::assertIsInt($open);
        self::assertIsInt($wait);
        self::assertIsInt($kill);
        self::assertTrue($open < $wait && $wait < $kill, 'The icon is asked, then given time, then killed.');

        self::assertStringContainsString('Stop-TabularrTrayIcons -AppRoot $AppRoot', $this->read('deploy/windows/stop-tray.ps1'));
    }

    /**
 * The Desktop shape's Start opens the WINDOW; it never starts a bare, windowless Server.
 *
 * This is what makes the tray safe to offer here. The icon's Start item hands off to
 * start-app.ps1. One answer to "how do you start this machine's app". And if that script
 * started the scheduled task directly, clicking Start would MANUFACTURE the exact
 * windowless-Server state the icon exists to reveal. TabularrShell.exe starts the task
 * itself, so nothing is skipped by going through it.
 *
 * That last sentence was an ASSUMPTION for two months and it was false. The window
 * called this script straight back. The test below now holds it to it.
 *
 * -ServerOnly IS THE ONE SANCTIONED WAY PAST THE WINDOW, and it must stay narrow. The
 * Startup shortcut passes it because a user who asked for the Server at sign-in did not
 * ask for a window at every boot. Any OTHER caller reaching the headless branch is the
 * old bug wearing a new flag, so the branch is asserted to be guarded by exactly that.
 * (-StartOnly rides with it: that is the elevated service relaunch, which by construction
 * wants no UI at all.)
 *
 * AND IT MUST COME BEFORE THE "already answering" PROBE. That ordering was harmless
 * only while a running Server implied a window on screen. Closing the window and leaving
 * the Server in the tray is the DEFAULT now, so "up, with no window" is the ordinary state
 *. And it is precisely the state somebody is in when they ask to open the app. With the
 * probe first, that request is answered with a browser tab.
 */
    public function testTheDesktopShapesStartOpensTheWindowRatherThanAHeadlessServer(): void
    {
        $starter = $this->read('deploy/windows/start-app.ps1');

        // The window branch is split out of the task branch, and reached FIRST.
        $windowBranch = strpos(
            $starter,
            "if ((\$installShape -eq 'desktop') -and (-not \$ServerOnly) -and (-not \$StartOnly)) {",
        );
        self::assertNotFalse(
            $windowBranch,
            'start-app.ps1 no longer opens the window for the Desktop shape, so it starts the '
            . 'task directly and leaves the machine with a Server and nothing on screen.',
        );
        $taskBranch = strpos($starter, "if (\$installShape -eq 'desktop') {");
        self::assertNotFalse($taskBranch, 'The headless task branch is gone.');
        self::assertLessThan(
            $taskBranch,
            $windowBranch,
            'The window branch must come first, or the headless branch claims every launch and '
            . 'nobody ever gets a window.',
        );

        // The ordering that the close-to-tray default made load-bearing.
        // An indented one answers an account that has no task to start.
        $answeringProbe = strpos(str_replace("\r\n", "\n", $starter), "\nif (Test-TabularrAnswering -Port \$Port) {");
        self::assertNotFalse($answeringProbe, 'The already-answering short circuit is gone.');
        self::assertLessThan(
            $answeringProbe,
            $windowBranch,
            'The window branch must be reached BEFORE the already-answering probe. Behind it, a '
            . 'Desktop-shape machine whose Server is up — the normal state once the window has '
            . 'been closed to the tray — answers "open Tabularr" with a browser tab.',
        );

        self::assertStringContainsString(
            "Join-Path \$PSScriptRoot 'shell\\TabularrShell.exe'",
            $starter,
            'The Desktop shape must start the window.',
        );
        // It exits rather than falling through into the wait-and-open-a-browser tail: the
        // shell does its own waiting, and a browser tab beside the window is a second app.
        self::assertMatchesRegularExpression(
            '/Start-Process -FilePath \$shellExe[^\n]*\n\s*exit 0/',
            $starter,
            'Opening the window must end the script — falling through opens a browser tab at '
            . 'the same app and then waits for a port the shell is already waiting on.',
        );
    }

    /**
 * THE TRAY'S TWO ITEMS DO TWO DIFFERENT THINGS, and closing to the tray by default is
 * what made the difference matter.
 *
 * While closing the window meant quitting the app, a tray icon with no window behind it
 * meant the app had been left running headless, and both items could reasonably mean "get
 * me back to it". Now the icon sits there all day over a perfectly ordinary Server, and the
 * two questions separate:
 *
 * - Open Tabularr is how somebody returns to an app they use every day. It must
 * be the WINDOW. A browser tab there means the desktop app they installed is quietly
 * replaced by a browser the first time they close its window. And this was
 * `Start-Process $appUrl`, unconditionally, in every shape.
 * - Start Server is the answer to "it is down and I want it up", and must not put a
 * window on screen to achieve it. That is what -ServerOnly is for.
 *
 * Open passes --focus so a second click SHOWS the window rather than stacking another.
 * A bare launch is Explorer's answer to a deliberate second launch and the right one for
 * the Start-menu icon; it is the wrong one for a tray click repeated through the day.
 */
    public function testTheTrayOpensTheWindowAndStartsTheServerWithoutOne(): void
    {
        $tray = $this->codeOnly($this->read('deploy/windows/shell/tray/TrayIcon.cs'), 'StartShell');

        self::assertStringContainsString(
            'ShellProgram = "TabularrShell.exe";',
            $tray,
            'The tray Open item must launch the desktop window, not a browser tab.',
        );
        self::assertStringContainsString(
            'if (!StartShell("--focus"))',
            $tray,
            'The tray Open must pass --focus, or every click through the day opens another '
            . 'window instead of showing the one already there.',
        );

        // The URL survives ONLY as the fallback for a payload with no shell in it.
        self::assertSame(
            1,
            substr_count($tray, '"http://localhost:"'),
            'A payload without the shell still has to offer something, and there a tab is it.',
        );

        // AND THE DOUBLE-CLICK IS THE SAME REQUEST AS THE MENU ITEM. Double-clicking a
        // tray icon is the conventional "open the thing", and it opened a browser tab while
        // the menu item beside it opened the window (owner-reported, 2026-08-27). One method,
        // wired to both, because two copies of "open the app" is exactly how they came to
        // disagree.
        self::assertStringContainsString(
            'icon.DoubleClick += delegate { OpenApp(); };',
            $tray,
            'Double-clicking the tray icon must open the app window, through the same '
            . 'method the Open menu item runs.',
        );
        self::assertStringContainsString(
            'menu.Items.Add("Open Tabularr").Click += delegate { OpenApp(); };',
            $tray,
            'The Open menu item must run that same method, or the two drift apart again.',
        );

        // Start Server goes through the one dispatcher, and asks it for the headless half.
        self::assertStringContainsString(
            '"-File \"" + starter + "\" -ServerOnly -Quiet"',
            $tray,
            'The tray Start item must pass start-app.ps1 -ServerOnly. Without it start-app.ps1 answers '
            . 'the Desktop shape with a WINDOW, which is the other item\'s job.',
        );

        // And the flag the tray spells has to be the one the shell parses.
        self::assertStringContainsString(
            'pub const FOCUS_FLAG: &str = "--focus";',
            $this->read('desktop/src/args.rs'),
            'The shell must accept --focus by that exact spelling — an argument it does not '
            . 'recognize is refused with a message box, at every tray click.',
        );
    }

    /**
     * Every tray menu offers the sign-in switch in the words Settings, Desktop gives it.
     *
     * The Windows icon is a C# program and the Linux and macOS icons are drawn by the
     * shell, so nothing but this keeps three menus and one settings page saying the same thing.
     * The Windows item writes through the shell's own flag, so the settings page on screen is
     * told and there is one writer of each shortcut.
     */
    public function testTheTrayMenusOfferTheSignInSwitchInTheSettingsWords(): void
    {
        $section = $this->read('src/Web/Views/partials/settings/desktop/section-window.php');
        $switch = (int) strpos($section, "'desktop-start-at-logon'");
        self::assertGreaterThan(0, $switch, 'The Window section has no sign-in switch.');
        $row = substr($section, (int) strrpos(substr($section, 0, $switch), '<div class="settings-row"'), $switch);
        $label = static function (string $attribute) use ($row): string {
            self::assertSame(
                1,
                preg_match('/' . $attribute . '="<\?= ViewEscape::escape\(\'([^\']+)\'\); \?>"/', $row, $match),
                'The sign-in row has no ' . $attribute . '.',
            );

            return $match[1];
        };
        self::assertStringContainsString('>Start the Server When I Sign In</strong>', $row);

        $words = $this->read('deploy/windows/shell/tray/SignIn.cs');
        self::assertStringContainsString('"Start the Server When I Sign In"', $words);
        self::assertStringContainsString('"' . $label('data-service-label') . '"', $words);
        $windows = $this->codeOnly($this->read('deploy/windows/shell/tray/TrayIcon.cs'), 'ShowSignIn');

        $tray = $this->read('desktop/src/tray.rs');
        self::assertStringContainsString('SIGN_IN_LABEL: &str = "' . $label('data-linux-label') . '"', $tray);
        self::assertStringContainsString('SIGN_IN_LABEL: &str = "' . $label('data-macos-label') . '"', $tray);

        self::assertStringContainsString('"--start-at-sign-in=" + wanted', $windows);
        self::assertStringContainsString(
            'START_AT_SIGN_IN_FLAG: &str = "--start-at-sign-in"',
            $this->read('desktop/src/args.rs'),
        );
        self::assertStringContainsString(
            'if launch.silence_notice || launch.start_at_sign_in.is_some() {',
            $this->read('desktop/src/main.rs'),
            'A running app has to tell its windows what the tray changed.',
        );
        self::assertStringContainsString(
            'menu.Opening += delegate { ShowSignIn(); };',
            $windows,
            'The check has to be read from the Startup folder when the menu opens.',
        );
    }

    /**
     * Stop Server and Restart Server in the tray tell every Tabularr window.
     *
     * Each window covers its page with an overlay that says the Server stopped, with Start and
     * Close, or that it is restarting, rather than sitting over a Server that is gone. Both go
     * through the second-launch path, and a launch that finds no window opens none.
     */
    public function testStopAndRestartInTheTrayTellTheWindows(): void
    {
        $tray = $this->codeOnly($this->read('deploy/windows/shell/tray/TrayIcon.cs'), 'TellWindows');

        foreach (['RequestStop' => '--server-stopped', 'RestartServer' => '--server-restarting'] as $method => $flag) {
            self::assertSame(
                1,
                preg_match('/private (?:bool|void) ' . $method . '\(\)\s*\{(.*?)\n        \}/s', $tray, $body),
                "The tray no longer has {$method}.",
            );
            self::assertStringContainsString(
                'TellWindows("' . $flag . '");',
                $body[1] ?? '',
                'Every request the icon makes has to tell the windows, in both shapes.',
            );
        }
        self::assertStringContainsString(
            'found |= process.SessionId == session;',
            $tray,
            'With no window process running in this session, a launch would open a window over a stopping Server.',
        );

        $args = $this->read('desktop/src/args.rs');
        self::assertStringContainsString('pub const SERVER_STOPPED_FLAG: &str = "--server-stopped";', $args);
        self::assertStringContainsString('pub const SERVER_RESTARTING_FLAG: &str = "--server-restarting";', $args);

        $main = $this->codeOnly($this->read('desktop/src/main.rs'), 'tell_every_window');
        self::assertStringContainsString('LaterLaunch::TellEveryWindow(SERVER_STOPPED_EVENT)', $main);
        self::assertStringContainsString('LaterLaunch::TellEveryWindow(SERVER_RESTARTING_EVENT)', $main);
        self::assertStringContainsString('std::thread::spawn(move || tell_every_window(&handle, event));', $main);
        $setup = substr($main, (int) strpos($main, '.setup(move |app| {'));
        self::assertLessThan(
            (int) strpos($setup, 'build_window('),
            (int) strpos($setup, 'if server_stopped || server_restarting {'),
            'A first launch carrying either flag has to leave before it builds a window.',
        );

        $page = $this->read('web/assets/js/app/desktop-server.js');
        foreach (['shell://server-stopped', 'shell://server-restarting', 'shell://server-gone', 'shell://server-back'] as $event) {
            self::assertStringContainsString('"' . $event . '"', $main . $page, $event . ' is missing on one side.');
        }
    }

    /**
 * The window runs the task ITSELF. It must never call start-app.ps1. That is a CYCLE.
 *
 * The test above documents start-app.ps1's App-mode answer: *open
 * TabularrShell.exe*. So a window that starts the app by running start-app.ps1 asks
 * the script to start the app, the script starts the window, the single-instance plugin
 * finds a window already open, brings it forward and exits. And `Start-ScheduledTask` is
 * never reached. The user gets a splash that counts to 90 and gives up. Both shells
 * shipped with exactly that, each one's comment asserting that the other side did the
 * work.
 *
 * Measured 2026-08-22 on a real App-mode install: after every launch the task's Last Run
 * Time was still `11/30/1999` and Last Result `267011` (SCHED_S_TASK_HAS_NOT_RUN), no
 * frankenphp process ever existed, and tabularr.out.log had nothing newer than the
 * previous day.
 *
 * Nothing else could have caught this. The Rust compiles, the ACL allows it, every unit
 * test passes, and on a development host the shell is pointed at `--port=N` where a server is
 * already running. So the start path is skipped entirely and the window works
 * perfectly. It only fails where it matters: a real install, cold.
 *
 * The rule this encodes is general: start-app.ps1 is a DISPATCHER that sits above the
 * window and chooses it. Nothing it dispatches to may call back up into it.
 */
    public function testTheAppWindowRunsTheTaskItselfAndNeverCallsTheStarterBack(): void
    {
        $endpoint = $this->read('desktop/src/endpoint.rs');

        self::assertStringContainsString(
            'command.args(["/Run", "/TN", TASK_NAME]);',
            $endpoint,
            'The app window no longer runs its scheduled task, so nothing it does starts the '
            . 'server it is waiting for.',
        );

        // Naming the script in a comment is REQUIRED. The block in endpoint.rs is the
        // only thing standing between the next reader and re-introducing the cycle on
        // "one start authority" grounds. So this asserts that every mention is a comment,
        // rather than that the name is absent.
        foreach (['desktop/src/endpoint.rs', 'desktop/src/main.rs'] as $source) {
            foreach (explode("\n", $this->read($source)) as $number => $line) {
                if (!str_contains($line, 'start-app.ps1')) {
                    continue;
                }

                self::assertStringStartsWith(
                    '//',
                    ltrim($line),
                    $source . ':' . ($number + 1) . ' invokes start-app.ps1. In App mode that '
                    . 'script opens this very window, so the app never starts. Run the task '
                    . 'directly, as force_stop already ends it directly.',
                );
            }
        }
    }

    /**
 * A start that never happened must not be reported as a start that went wrong.
 *
     * The splash must not answer a 90-second timeout with "what it said is in
     * tabularr.out.log". When the task never ran, that file's newest lines are
     * from the previous successful run. So the one message a user gets sends them to
     * evidence that the app started fine. Whatever `schtasks` actually said is the
     * only thing that explains it.
 */
    public function testAStartThatFailedReportsWhatWindowsSaidRatherThanAStaleLogFile(): void
    {
        $endpoint = $this->read('desktop/src/endpoint.rs');
        $main = $this->read('desktop/src/main.rs');

        self::assertStringContainsString(
            'fn schtasks_said(',
            $endpoint,
            "Nothing captures schtasks' own complaint, so a failed start has nothing to report.",
        );
        self::assertStringContainsString(
            'let outcome = command.output()?;',
            $endpoint,
            'start_app spawns without waiting, so the exit code and the message are both '
            . 'thrown away and every failure looks identical.',
        );

        self::assertStringContainsString(
            'Some(said) => format!("\\n\\nWindows said:\\n{said}"),',
            $main,
            'The timeout message no longer prefers what Windows said over the log path.',
        );

        // And the complaint must NOT be treated as a failure on its own: "an instance of
        // this task is already running" is a non-zero exit and a perfectly normal answer to
        // two launches in quick succession.
        self::assertMatchesRegularExpression(
            '/let mut complaint = match first_ask \{\s*\n\s*Ok\(StartAnswer::Asked\) => None,\s*\n\s*Ok\(StartAnswer::Complained\(said\)\) => Some\(said\),/',
            $main,
            'A non-zero schtasks exit must be held for the timeout message, not raised '
            . 'immediately — an already-running task exits non-zero and is not an error.',
        );

        // The shape belongs inside the thing that starts the app, so every ask re-reads it.
        // A window can be open across an installer run that switches the machine, and a
        // latched answer then starts the wrong supervisor or complains about a task a
        // service install never had. It matters more now that the start is re-issued: the
        // retry below runs every 6 s across the 90 s wait.
        self::assertMatchesRegularExpression(
            '/let mut ask_to_start = \|\| \{\s*\n\s*let shape = InstallShape::detect\(\);/',
            $main,
            'The shape must be detected AT THE CALL rather than resolved once and reused.',
        );

        // The icon reuses what the last ask detected rather than asking Windows again. It
        // is one `schtasks.exe` spawn per launch, on the path that has already spawned
        // several, and the answer cannot have changed in the moment between them.
        self::assertStringContainsString(
            'asked_with.unwrap_or_else(InstallShape::detect)',
            $main,
            'The notification icon detects the shape a second time on a launch that has '
            . 'just detected it to start the Server.',
        );

        // A machine with nothing registered has nothing to wait for. Its complaint names the
        // unfinished install, and it is shown at once rather than after the countdown.
        self::assertStringContainsString(
            'if shape == InstallShape::None {',
            $main,
            'A machine with no supervisor counts out the whole splash before saying why.',
        );
    }

    /**
     * A start refused because the previous supervisor is still going down must be asked
     * again, not waited out.
     *
     * The scheduled task is `MultipleInstancesPolicy=IgnoreNew`, so a start issued while
     * the old instance is still draining is discarded. The port then never answers, the
     * splash counts out its ninety seconds, and the user is told the app did not start
     * moments after they asked it to stop. Re-asking is what lands once the old instance
     * has gone.
     */
    public function testAStartIsReissuedWhileThePortStaysSilent(): void
    {
        $main = $this->read('desktop/src/main.rs');

        self::assertStringContainsString(
            'const START_RETRY_AFTER: Duration =',
            $main,
            'Nothing re-issues the start, so a start swallowed by IgnoreNew is never retried.',
        );
        self::assertMatchesRegularExpression(
            '/if last_asked_at\.elapsed\(\) >= START_RETRY_AFTER \{\s*\n\s*last_asked_at = std::time::Instant::now\(\);\s*\n\s*let \(shape, said\) = ask_to_start\(\);/',
            $main,
            'The poll loop must ask again rather than only watching the port.',
        );

        // And the user is told which of the two waits they are in. "Starting..." over a
        // machine that is still stopping reads as the app failing to start.
        self::assertStringContainsString(
            'Tabularr is still shutting down.',
            $main,
            'A launch that lands mid-shutdown must say so rather than counting silently.',
        );
        self::assertStringContainsString(
            'fn shutdown_is_in_progress(',
            $this->read('desktop/src/endpoint.rs'),
            'Nothing can tell a shutdown in progress from a slow start.',
        );
    }

    /**
     * Leaving the Server running must leave something on screen that says so.
     *
     * The notification-area icon is started by the installer's shortcuts and by nothing
     * else, so choosing Exit on its own menu and answering "leave the Server running"
     * removed the only indicator until the next sign-in. The window starts it instead, on
     * the close that leaves the Server up, on the launch that finds one already serving, and
     * on a start from the not-running overlay.
     */
    public function testTheWindowKeepsANotificationIconOverAServerItLeavesRunning(): void
    {
        $main = $this->read('desktop/src/main.rs');
        $tray = $this->read('desktop/src/tray.rs');

        self::assertSame(
            3,
            substr_count($main, 'tray::ensure_running('),
            'The icon is restored on exactly three paths: the close that leaves the Server '
            . 'running, the launch that finds one already up, and the overlay\'s Start.',
        );
        self::assertStringContainsString(
            'pub const TRAY_PROGRAM: &str = "TabularrTray.exe";',
            $tray,
            'The shell must start the program the installer ships, not a second icon of its own.',
        );
        self::assertStringContainsString(
            'shape == InstallShape::Desktop && !port_overridden',
            $tray,
            'A service Server is the machine\'s and a --port= window manages nothing, so '
            . 'neither may put an icon on screen.',
        );
    }

    /**
 * Paths reach the OS with NATIVE separators, decided here and not on the page.
 *
 * The app stores and builds paths with "/" throughout. Measured 2026-08-22 against a real
 * library whose every row is `//RaiDrive-Administrator/media/...`:
 * `ILCreateFromPathW` returns NULL for every forward-slash spelling. `F:/x`, `T:/x`
 * and `//host/share/x` alike. And succeeds for all three the moment they are
 * backslash-spelled. `ShellExecuteW` is looser but not loose enough: it opened `F:/…`
 * and failed `//host/share/…` with ERROR_FILE_NOT_FOUND (2).
 *
 * So the user saw three unrelated-looking bugs from one cause: Play said "Windows could
 * not open this file (error 2)", Show in File Manager opened Documents, and the file
 * played fine in the in-app player. Because THAT path is read by the server, and PHP's
 * file APIs normalize separators the way the shell does not.
 *
 * Why it cannot be fixed on the page's side, where it was first attempted: the JS
 * `forDisplay()` rewrites a drive-rooted or `\\`-spelled path and deliberately leaves
 * `//host/share` alone, which is CORRECT. That spelling is also a legal POSIX path and
 * the page cannot tell which it is holding. The shell can: it is compiled for Windows,
 * where "/" is never a filename character. The separator belongs to whoever knows the OS;
 * the page keeps the mount translation, which needs config the shell does not have.
 */
    public function testPathsReachTheOsWithNativeSeparators(): void
    {
        $commands = $this->read('desktop/src/commands.rs');

        self::assertStringContainsString(
            'let native = native_separators(trimmed);',
            $commands,
            'validated() no longer makes separators native, so every path on a UNC share '
            . 'reaches the shell in a form ILCreateFromPathW and explorer.exe reject.',
        );
        self::assertStringContainsString(
            'return path.replace(\'/\', "\\\\");',
            $commands,
            'The separator rewrite is gone from native_separators().',
        );

        // And it must stay behind the Windows check: "\" is a legal filename character on
        // POSIX, so the same rewrite there corrupts real names instead of fixing paths.
        self::assertMatchesRegularExpression(
            '/if cfg!\(windows\) \{\s*\n\s*return path\.replace/',
            $commands,
            'native_separators() must rewrite only on Windows.',
        );
    }

    /**
 * A panic OFF the main thread is survivable. On it, nothing here can help.
 *
 * This gate was first written as "a panic in a plugin cannot kill the window", which
 * is FALSE, and the correction is the useful part. `tauri-plugin-drag` to `drag` 2.1.1
 * canonicalized every dragged path; dunce strips `\\?\` off a disk path but never off
 * `\\?\UNC\`, so any UNC share or mapped network drive arrived verbatim,
 * `ILCreateFromPathW` returned NULL and the crate `.unwrap()`ed the None. Switching the
 * profile to unwind was expected to turn that into a rejected invoke, and a retest showed the
 * window still died. The drag ran inside
 * `app.run_on_main_thread(...)`, i.e. in tao's event-loop callback, entered across a C
 * ABI frame that a panic cannot unwind out of, so the abort guard fires whatever the
 * panic strategy is.
 *
 * That is why the drag was fixed by OWNING it (desktop/src/drag_out.rs, gated by
 * {@see self::testTheDragCanNeverPanicBecauseAMainThreadPanicIsFatal}) rather than by any
 * profile knob. What unwind still buys is real but narrower: our own commands run on the
 * async runtime, where a panic fails the task instead of the process. And that is all
 * this asserts.
 */
    public function testTheReleaseProfileUnwindsSoAnOffThreadPanicIsSurvivable(): void
    {
        $cargo = $this->read('desktop/Cargo.toml');

        self::assertStringContainsString(
            "\npanic = \"unwind\"",
            $cargo,
            'The release profile no longer unwinds, so a panic in one of our own commands '
            . 'ends the process instead of failing that one command. (It was never what '
            . 'saved the window from the drag crash — see this test\'s docblock.)',
        );
        // The rejected setting is NAMED in the comment above it, deliberately. That
        // paragraph is the record of what unwind does and does not buy, and the next reader
        // needs it. So this asserts every mention is a comment, not that the string is absent.
        foreach (explode("\n", $cargo) as $number => $line) {
            if (!str_contains($line, 'panic = "abort"')) {
                continue;
            }

            self::assertStringStartsWith(
                '#',
                ltrim($line),
                'desktop/Cargo.toml:' . ($number + 1) . ' sets panic = "abort" again. That '
                . 'costs the off-thread case this test is about; make the trade knowingly '
                . 'rather than by editing past the comment above it.',
            );
        }
    }

    /**
 * THE DRAG MAY NOT PANIC, BECAUSE ITS PANIC IS NOT SURVIVABLE.
 *
 * This is the enforceable form of the most expensive lesson in the shell's history. The
 * drag runs inside `app.run_on_main_thread(...)`. Tao's event-loop callback, entered
 * across a C ABI frame. A Rust panic cannot unwind out of one, so the abort guard fires
 * whatever `[profile.release] panic` says. There is no `catch_unwind` that reaches it
 * and no profile setting that contains it.
 *
 * `tauri-plugin-drag` had exactly one `.unwrap()` on that path, on a `None` that any
 * network path produces. The result was not an error message: the window vanished, with
 * nothing in any log and nothing in the event log, for every file in a library that lives
 * on a NAS. Two separate sessions tried to fix it by other means before the mechanism was
 * understood.
 *
 * So the cost of breaking this rule is not a failing test. It is a user losing their
 * window mid-gesture, with no way to tell why. Every fallible step in drag_out.rs returns
 * a `Failed` outcome on the channel instead.
 */
    public function testTheDragGivesBackTheOleApartmentItTakes(): void
    {
        $rust = $this->codeOnly($this->read('desktop/src/drag_out.rs'), 'drag_out.rs');

        // EVERY SUCCESSFUL OleInitialize OWES AN OleUninitialize, INCLUDING THE S_FALSE ONE.
        // tao already initialized the event-loop thread, so ours returns S_FALSE. A success,
        // and a reference count that still has to come back down. Unbalanced, the counter
        // climbed by one per drag for the life of the process.

        // Gated because nothing observable breaks at any particular number: a test cannot see
        // this, which is exactly how an unbalanced initialize survives review. Asserted as a
        // Drop impl rather than "the file says OleUninitialize somewhere", because a bare call
        // at the end of a function with six early returns is the bug in a different shape.
        self::assertMatchesRegularExpression(
            '/impl Drop for Ole \{\s*fn drop\(&mut self\) \{\s*unsafe \{ OleUninitialize\(\) \};/',
            $rust,
            'The drag no longer returns its OLE apartment through a Drop guard. Either the '
            . 'balance is gone entirely, or it moved to a call an early return can skip.',
        );

        self::assertSame(
            1,
            substr_count($rust, 'OleInitialize(None)'),
            'There must be exactly one OleInitialize, inside the guard that balances it. A '
            . 'second one anywhere is a count that never comes back down.',
        );
    }

    public function testTheDragCanNeverPanicBecauseAMainThreadPanicIsFatal(): void
    {
        $this->assertNothingCanPanicIn(
            'desktop/src/drag_out.rs',
            100,
            'The drag runs on the main thread, where a panic ABORTS THE PROCESS whatever the '
            . 'panic strategy is — the user loses the window with no message in any log. '
            . 'Return a DragOutcome::Failed on the channel instead.',
        );
    }

    /**
 * A source file with its comment lines removed, for gates that assert a call is PRESENT.
 *
 * A FILE THAT EXPLAINS ITSELF WILL DEFEAT A GATE THAT READS THE WHOLE FILE. Every rule
 * pinned here is written up in the header of the file it governs. That is the point of
 * those headers. So `assertStringContainsString('SetAllowExternalDrop(false)', $source)`
 * goes on passing after the call is gone, satisfied by the sentence explaining why the
 * call has to be there. Three of these escaped a mutation check written the naive way.
 *
 * The tripwire matters as much as the strip: a filter that removed everything would make
 * every "not contains" assertion pass and every "contains" one fail loudly. The second
 * half is safe, the first is not.
 *
 * @param string $source The file.
 * @param string $named What to call it when the tripwire fires.
 */
    private function codeOnly(string $source, string $named): string
    {
        // AND THE FILE'S OWN TESTS DO NOT COUNT EITHER. `drop_in.rs` asserts its four event
        // names in a #[cfg(test)] module. Real code, so stripping comments does not remove
        // it. And that assertion kept the string `"shell://drag-over"` alive in the file
        // after the shipping constant had been renamed to something else. The gate went on
        // passing while the shell emitted an event nothing listened for. Measured, not
        // reasoned: that mutation escaped twice before this line.
        $testsBegin = strpos($source, "\n#[cfg(test)]");
        if ($testsBegin !== false) {
            $source = substr($source, 0, $testsBegin);
        }

        $kept = [];
        foreach (explode("\n", $source) as $line) {
            $trimmed = ltrim($line);
            if ($trimmed === ''
                || str_starts_with($trimmed, '//')
                || str_starts_with($trimmed, '/*')
                || str_starts_with($trimmed, '*')
            ) {
                continue;
            }
            $kept[] = $line;
        }

        self::assertGreaterThan(
            40,
            count($kept),
            sprintf(
                'Stripping comments from %s left %d lines, so this gate is reading almost '
                . 'nothing and would report clean whatever the file said.',
                $named,
                count($kept),
            ),
        );

        return implode("\n", $kept);
    }

    /**
 * The shared body of the no-panic gates, because there are two files under this rule now
 * and the gate itself has a history of being subtly wrong.
 *
 * @param string $relativePath The Rust file, from the repo root.
 * @param int $minimumCode Lines of real code the split must find. The tripwire.
 * @param string $why What breaking the rule costs, said in the failure.
 */
    private function assertNothingCanPanicIn(string $relativePath, int $minimumCode, string $why): void
    {
        $rust = $this->read($relativePath);

        // THE ATTRIBUTE, NOT THE FIRST MENTION OF IT. Written as strpos('#[cfg(test)]') this
        // gate found the module header, which QUOTES the attribute while stating the no-panic
        // rule. So "shipping code" came out as 21 lines of comment, the loop below ran zero
        // times, and a deliberately planted .unwrap() sailed through. The leading newline is
        // what distinguishes the real, column-0 attribute from a backticked one in prose.
        $testsBegin = strpos($rust, "\n#[cfg(test)]");
        self::assertIsInt(
            $testsBegin,
            $relativePath . ' has no #[cfg(test)] attribute at the start of a line, so this gate '
            . 'cannot tell shipping code from test code.',
        );

        $shipping = substr($rust, 0, (int) $testsBegin);
        $lines = explode("\n", $shipping);

        // AND THE SPLIT MUST HAVE FOUND SOMETHING. A gate that scans nothing reports clean,
        // which is how the bug above stayed invisible; this is the tripwire for the next way
        // that could happen.
        $codeLines = array_filter(
            $lines,
            static fn(string $line): bool => ltrim($line) !== '' && !str_starts_with(ltrim($line), '//'),
        );
        self::assertGreaterThan(
            $minimumCode,
            count($codeLines),
            'This gate is only looking at ' . count($codeLines) . ' lines of ' . $relativePath
            . ', which means the shipping/test split is wrong and it is asserting almost nothing.',
        );

        // Line by line, and a COMMENT is allowed to say ".unwrap()". The module headers'
        // whole job is to explain which unwrap closed the window and why it cannot be caught.
        // Asserting the string is absent would delete that record to satisfy the test, which
        // is how the reasoning gets lost and the crate gets re-added in good faith. Same
        // pattern as the panic = "abort" loop above.
        foreach ($lines as $number => $line) {
            $code = ltrim($line);
            if ($code === '' || str_starts_with($code, '//')) {
                continue;
            }

            foreach (['.unwrap(', '.expect(', 'panic!('] as $forbidden) {
                self::assertStringNotContainsString(
                    $forbidden,
                    $code,
                    sprintf('%s:%d uses %s in shipping code. %s', $relativePath, $number + 1, $forbidden, $why),
                );
            }
        }
    }

    /**
 * ⛔ AND THE CRATE THAT CAUSED IT MUST NOT COME BACK.
 *
 * There is no fixed release to upgrade to. Checked against crates.io on 2026-08-22,
 * `drag` 2.1.1 (published 2026-05-01) is the newest there is, so "just bump it" is not an
 * option a future reader can take. Re-adding the plugin re-adds the crash.
 *
 * The capability grant matters as much as the dependency: `drag:default` is what let the
 * page invoke `plugin:drag|start_drag`, and a grant left behind for a plugin that is gone
 * is a puzzle for whoever reads it next.
 */
    public function testTheCrashingDragPluginStaysGone(): void
    {
        $cargo = $this->read('desktop/Cargo.toml');

        foreach (explode("\n", $cargo) as $number => $line) {
            if (!str_contains($line, 'tauri-plugin-drag')) {
                continue;
            }

            // Named in the comment on purpose. That paragraph is the record of WHY it went,
            // and deleting the record is how a plugin gets re-added in good faith.
            self::assertStringStartsWith(
                '#',
                ltrim($line),
                'desktop/Cargo.toml:' . ($number + 1) . ' depends on tauri-plugin-drag again. '
                . 'It canonicalizes every dragged path, which makes any network path '
                . 'unresolvable, and then unwraps the failure — closing the window outright. '
                . 'There is no newer release: 2.1.1 is the latest.',
            );
        }

        self::assertStringNotContainsString(
            'tauri_plugin_drag',
            $this->read('desktop/src/main.rs'),
            'main.rs registers the drag plugin again.',
        );
        self::assertStringNotContainsString(
            '"drag:default"',
            $this->read('desktop/capabilities/default.json'),
            'The capability still grants the removed plugin\'s commands.',
        );
        self::assertStringNotContainsString(
            'plugin:drag|',
            $this->read('web/assets/js/app/desktop-drag.js'),
            'The page invokes the removed plugin, which now fails by ACL instead of dragging.',
        );
    }

    /**
 * How a drag ended crosses from Rust's serde into the page, and only one of the three
 * words is acted on.
 *
     * `failed` is the one that means a closed window. If it is renamed on either side
     * the page simply stops reporting failures. No error, no log, and the symptom is
     * once again "the drag does nothing". The other two are asserted so that a partial
     * rename is caught too.
 */
    public function testTheDragOutcomeVocabularyMatchesOnBothSides(): void
    {
        // codeOnly, not the raw source: every rule in this repo is written up in the header
        // of the file it governs, so a gate over the whole text is satisfied by the sentence
        // explaining why the thing it is checking for has to be there. Three fences over
        // drop_in.rs passed on their own documentation before this helper existed.
        $rust = $this->codeOnly($this->read('desktop/src/drag_out.rs'), 'drag_out.rs');
        $js = $this->codeOnly($this->read('web/assets/js/app/desktop-drag.js'), 'desktop-drag.js');

        // serde spells the variants from the enum via rename_all = "lowercase", so the enum
        // and its tag attribute are what actually decide the wire words.
        self::assertStringContainsString(
            '#[serde(rename_all = "lowercase", tag = "outcome")]',
            $rust,
            'The outcome enum no longer serializes as {"outcome":"…"}, which is the shape the '
            . 'page reads.',
        );

        foreach (['Dropped', 'Moved', 'Canceled', 'Failed'] as $variant) {
            self::assertMatchesRegularExpression(
                '/^\s*' . $variant . '\b/m',
                $rust,
                sprintf('DragOutcome::%s is gone; the page still expects it.', $variant),
            );
        }

        self::assertStringContainsString(
            'const DRAG_FAILED = "failed";',
            $js,
            'The page no longer recognizes the failed outcome by that name, so a drag that '
            . 'could not be completed goes back to being silent — the exact symptom that hid '
            . 'the crash for a day.',
        );
        self::assertStringContainsString(
            'outcome === DRAG_FAILED',
            $js,
            'Nothing on the page reacts to a failed drag any more.',
        );

        // The other direction. The page sends the button, and `DragButton` has no serde
        // default, so a spelling mismatch fails the command during argument deserialization,
        // which is a gesture that is inert, with nothing drawn and nothing logged.
        self::assertStringContainsString(
            '#[serde(rename_all = "lowercase")]',
            $rust,
            'DragButton no longer reads the lowercase words the page writes.',
        );
        foreach (['left', 'right'] as $word) {
            self::assertStringContainsString(
                sprintf('const DRAG_%s = "%s";', strtoupper($word), $word),
                $js,
                sprintf('The page stopped spelling the %s button the way Rust reads it.', $word),
            );
        }

        self::assertStringContainsString(
            'const DRAG_MOVED = "moved";',
            $js,
            'The page no longer recognizes a move, so files relocated out of the library are '
            . 'never mentioned and the table goes on listing paths that are not there.',
        );
        self::assertStringContainsString(
            'outcome === DRAG_MOVED',
            $js,
            'Nothing on the page reacts to a drop that moved the files.',
        );
    }

    /**
 * TWO CLIPBOARD FORMATS, AND FORGETTING THE SECOND IS SILENT IN BOTH DIRECTIONS.
 *
 * `CF_HDROP` says *which* files. Whether the user pressed Copy or Cut lives in a separate
 * registered format, "Preferred DropEffect". A single DWORD. Write only `CF_HDROP` and
 * Explorer assumes COPY, so a Cut degrades into a second copy: nothing errors, and the
 * user's "move these" quietly moved nothing.
 *
 * The name is a Windows constant in all but spelling (`CFSTR_PREFERREDDROPEFFECT`), so the
 * literal has to be exact. Every file manager registers that same string to arrive at the
 * same format id, and a typo produces a private format nobody else reads.
 */
    public function testTheClipboardVocabularyMatchesOnBothSides(): void
    {
        $rust = $this->codeOnly($this->read('desktop/src/clipboard.rs'), 'clipboard.rs');
        $js = $this->codeOnly($this->read('web/assets/js/app/file-clipboard.js'), 'file-clipboard.js');

        self::assertStringContainsString(
            'const PREFERRED_DROP_EFFECT: &str = "Preferred DropEffect";',
            $rust,
            'The Copy-vs-Cut clipboard format is gone or misspelled. Explorer then assumes '
            . 'COPY, and every Cut silently becomes a second copy.',
        );

        self::assertStringContainsString(
            '#[serde(rename_all = "lowercase")]',
            $rust,
            'ClipboardIntent no longer reads the lowercase words the page writes.',
        );
        foreach (['copy', 'cut'] as $word) {
            self::assertMatchesRegularExpression(
                '/^\s*' . ucfirst($word) . ',/m',
                $rust,
                sprintf('ClipboardIntent::%s is gone; the page still sends it.', ucfirst($word)),
            );
            self::assertStringContainsString(
                sprintf('const INTENT_%s = "%s";', strtoupper($word), $word),
                $js,
                sprintf('The page stopped spelling %s the way Rust reads it.', $word),
            );
        }

        // Both commands, by the exact names the page invokes. A rename on one side is a
        // shortcut that does nothing at all. No error, because the invoke's rejection is only
        // reported as a toast the user reads as "clipboard is broken".
        foreach (['copy_files_to_clipboard', 'files_from_clipboard'] as $command) {
            self::assertStringContainsString(
                sprintf('pub async fn %s', $command),
                $rust,
                sprintf('The shell no longer exposes %s.', $command),
            );
            self::assertStringContainsString(
                sprintf('invoke("%s"', $command),
                $js,
                sprintf('The page no longer calls %s.', $command),
            );
            self::assertStringContainsString(
                sprintf('"%s",', $command),
                $this->read('desktop/build.rs'),
                sprintf('%s is missing from build.rs, so its ACL permission is never '
                    . 'generated and every call is refused.', $command),
            );
            self::assertStringContainsString(
                sprintf('"allow-%s"', str_replace('_', '-', $command)),
                $this->read('desktop/capabilities/default.json'),
                sprintf('%s is not allowed by the capability file; the page gets '
                    . '"not allowed by ACL".', $command),
            );
        }

        // THE ANSWER SHAPE, WHICH CARRIES THE HALF THAT USED TO BE LOST. `files_from_clipboard`
        // returns `{paths, cut}`; the page reads both by name. A rename on the Rust side leaves
        // the page reading `undefined`, which is FALSY. So a cut silently becomes a copy again
        // and the user's originals stay put while they believe otherwise. Nothing fails.
        foreach (['paths', 'cut'] as $field) {
            self::assertMatchesRegularExpression(
                '/pub ' . $field . ':/',
                $rust,
                sprintf('ClipboardFiles::%s is gone; the page still reads it by that name.', $field),
            );
        }
        self::assertStringContainsString(
            'answer?.cut === true',
            $js,
            'The page no longer reads the cut flag strictly. Anything truthy would do here, '
            . 'and a shape this code does not understand must read as a COPY — the lenient '
            . 'reading is the one that offers to move files nobody cut.',
        );

        // The cut carries the server form of each path, which comes back once a paste took
        // the files. A renamed argument fails deserialization, and every Ctrl+X fails with it.
        self::assertStringContainsString('library_paths: Vec<String>,', $rust, 'copy_files_to_clipboard no longer takes the library paths.');
        self::assertStringContainsString('{paths, libraryPaths, intent}', $js, 'The page no longer sends the library paths with a cut.');

        // The report of a paste, by event name and by payload field. A rename on either side
        // is a paste the page never hears, so no scan follows it.
        $witness = $this->codeOnly($this->read('desktop/src/paste_witness.rs'), 'paste_witness.rs');
        self::assertStringContainsString(
            'pub const CUT_PASTED: &str = "shell://cut-pasted";',
            $witness,
            'The shell no longer names the paste report the way the page listens for it.',
        );
        self::assertStringContainsString(
            'const CUT_PASTED = "shell://cut-pasted";',
            $js,
            'The page no longer listens for the paste report the shell sends.',
        );
        self::assertMatchesRegularExpression('/pub paths: Vec<String>,/', $witness, 'CutPasted::paths is gone; the page reads it by that name.');
        self::assertStringContainsString('payload?.paths', $js, 'The page no longer reads the paths of a paste report.');
    }

    /**
     * A cut goes on the clipboard as the paste witness's data object, and the app flushes it at exit.
     *
     * Raw clipboard formats hear nothing from a paste, measured on Windows 10 and 11, so a cut
     * written by `write()` never queues its scan. Without the flush, the cut leaves the
     * clipboard when the app exits, and a paste after that pastes nothing.
     */
    public function testACutIsPublishedThroughThePasteWitnessAndFlushedAtExit(): void
    {
        $clipboard = $this->codeOnly($this->read('desktop/src/clipboard.rs'), 'clipboard.rs');
        self::assertStringContainsString(
            'if intent == ClipboardIntent::Cut {',
            $clipboard,
            'copy_files_to_clipboard no longer treats a cut apart from a copy.',
        );
        self::assertStringContainsString(
            'crate::paste_witness::publish(',
            $clipboard,
            'A cut no longer goes on the clipboard through the paste witness, so no paste is heard.',
        );

        $witness = $this->codeOnly($this->read('desktop/src/paste_witness.rs'), 'paste_witness.rs');
        self::assertStringContainsString('OleSetClipboard(data)', $witness, 'The witness no longer publishes a live data object.');
        self::assertStringContainsString('OleFlushClipboard()', $witness, 'The witness no longer flushes the cut it holds.');

        $main = $this->codeOnly($this->read('desktop/src/main.rs'), 'main.rs');
        self::assertMatchesRegularExpression(
            '/if let tauri::RunEvent::Exit = event \{\s*paste_witness::flush_on_exit\(\);/',
            $main,
            'The app no longer flushes a cut at exit, so the cut leaves the clipboard with the app.',
        );
    }

    /**
 * A REFUSED CLIPBOARD WRITE MUST NOT LEAVE THE FILES ON THE CLIPBOARD.
 *
 * `write()` puts `CF_HDROP` down first and the copy-or-move effect second. Both failures
 * after that first success return an error. The user gets a "could not copy" toast. While
 * the files sit on the clipboard as an implicit COPY. Their next Ctrl+V anywhere then pastes
 * a copy of what they asked to CUT, which is precisely the degradation the second format
 * exists to prevent, arrived at from the other direction.
 *
 * Gated as "every post-CF_HDROP failure goes through `abandon`", because a presence check
 * for `EmptyClipboard` cannot see which arm it sits on. And the arm is the entire point.
 */
    public function testARefusedClipboardWriteClearsWhatItAlreadyWrote(): void
    {
        $rust = $this->codeOnly($this->read('desktop/src/clipboard.rs'), 'clipboard.rs');

        self::assertMatchesRegularExpression(
            '/fn abandon\(reason: &str\) -> Result<\(\), String> \{\s*unsafe \{\s*let _ = EmptyClipboard\(\);/',
            $rust,
            'The clear-then-fail helper is gone or no longer clears. A refused write now leaves '
            . 'the files on the clipboard after telling the user it did not happen.',
        );

        // Both arms: the format that would not register, and the effect that would not be set.
        // The lookbehind excludes the declaration. `substr_count('abandon(')` counts `fn
        // abandon(` as a third call and turns this into an assertion about nothing.
        self::assertSame(
            2,
            preg_match_all('/(?<!fn )abandon\(/', $rust),
            'Both post-CF_HDROP failures must clear before returning — one call means an arm '
            . 'was rewritten to return a bare Err, which is the half-written clipboard again.',
        );
    }

    /**
 * THE CLIPBOARD ALLOCATION CHANGES OWNER HALFWAY THROUGH ONE FUNCTION.
 *
 * Until `SetClipboardData` returns Ok the `HGLOBAL` is ours and must be freed on every
 * failing path. The moment it returns Ok it belongs to the clipboard, and freeing it
 * corrupts whatever is pasted next. In another process. Both mistakes are silent here and
 * surface somewhere else entirely.
 *
 * And the clipboard itself must be closed however the function leaves. A clipboard left
 * open is not a leak that shows up later: it locks the clipboard for the WHOLE DESKTOP
 * until this process exits, so nothing anywhere can paste. That is why the open is a `Drop`
 * guard rather than a matching call at the end of a function with six early returns.
 */
    public function testTheClipboardIsAlwaysClosedAndItsMemoryFreedExactlyOnce(): void
    {
        $rust = $this->codeOnly($this->read('desktop/src/clipboard.rs'), 'clipboard.rs');

        self::assertMatchesRegularExpression(
            '/impl Drop for Clipboard \{\s*fn drop\(&mut self\) \{\s*unsafe \{ let _ = CloseClipboard\(\);/',
            $rust,
            'The clipboard is no longer closed by a Drop guard. An early return now leaves it '
            . 'open, which locks the clipboard for every program on the desktop.',
        );

        // Asserted as "the free is on the error arms", not as "the file mentions GlobalFree":
        // one free in the wrong place is the whole bug, and a presence check cannot see where
        // it sits. Both failing paths in `put()` free; the success path must not.
        self::assertSame(
            2,
            substr_count($rust, 'let _ = GlobalFree(Some(memory));'),
            'There should be exactly two frees — the failed lock and the refused '
            . 'SetClipboardData. A third means the success path frees memory the clipboard now '
            . 'owns; one fewer means a leak on a path that can be hit repeatedly.',
        );
        self::assertMatchesRegularExpression(
            '/if SetClipboardData\(.*\)\.is_err\(\) \{\s*let _ = GlobalFree\(Some\(memory\)\);/',
            $rust,
            'A refused SetClipboardData no longer frees the block it still owns.',
        );
    }

    /**
 * AN ORDINARY DRAG MUST NOT BE ABLE TO MOVE THE USER'S FILES.
 *
 * The drop TARGET decides what a drop does; all a source does is say which effects are
 * permitted. Offer MOVE on an ordinary left drag and Explorer takes it as the DEFAULT for a
 * drop within the same volume. So dragging a real library file into a scratch folder
 * relocates it, with no menu and no confirmation, and the `media_files` row is left pointing
 * at nothing.
 *
 * The secondary button is the whole reason MOVE exists here at all: Windows answers a
 * right-button drop with its own "Copy here / Move here / Create shortcuts here / Cancel"
 * menu, so the choice is explicit by construction rather than a default someone else picked.
 *
 * `cargo test` pins the same law in `an_ordinary_drag_cannot_move_the_users_files`, but it
 * is not part of `composer test` and a Rust toolchain is not on every machine that runs
 * these. So the shape is gated here too.
 */
    public function testOnlyASecondaryButtonDragMayEverMoveAFile(): void
    {
        $rust = $this->codeOnly($this->read('desktop/src/drag_out.rs'), 'drag_out.rs');

        self::assertMatchesRegularExpression(
            '/DragButton::Left\s*=>\s*DROPEFFECT_COPY\s*,/',
            $rust,
            'A left drag no longer offers COPY and nothing else. Whatever it offers instead, '
            . 'Explorer will act on — and MOVE is the one that deletes the original.',
        );

        // Asserted as one arm, not as "the file mentions MOVE somewhere": DROPEFFECT_MOVE
        // appears in the outcome check further down too, so a looser needle would go on passing
        // with the right-drag arm widened, narrowed, or deleted outright.
        self::assertMatchesRegularExpression(
            '/DragButton::Right\s*=>\s*DROPEFFECT_COPY \| DROPEFFECT_MOVE \| DROPEFFECT_LINK\s*,/',
            $rust,
            'The right drag no longer offers the three effects the shell menu is built from. '
            . 'Drop MOVE and the gesture silently degrades to an ordinary copy with no menu.',
        );
    }

    /**
 * `dragstart` NEVER FIRES FOR THE SECONDARY BUTTON, so the right drag has no browser
 * event to hang off and is assembled by hand out of raw mouse events. Two pieces of that
 * are load-bearing in ways that fail as "the app is broken" rather than as "the drag is":
 *
 * - The movement threshold. Without it every right-click is a drag, and the context
 * menu. How nearly everything in this table is operated. Becomes unreachable.
 * - The context-menu suppression, in the CAPTURE phase. Windows raises the menu on
 * RELEASE, so a press that became a drag would open the menu over whatever was just
 * dropped onto. context-menus.js listens on `document` in the bubble phase; only a
 * capture listener at the document runs before it.
 */
    public function testTheRightDragIsRecognizedByHandAndKeepsTheContextMenuUsable(): void
    {
        $js = $this->codeOnly($this->read('web/assets/js/app/desktop-drag.js'), 'desktop-drag.js');

        self::assertMatchesRegularExpression(
            '/const RIGHT_DRAG_SLOP = [1-9]\d*;/',
            $js,
            'The right drag has no movement threshold, so every right-click on a row is now a '
            . 'drag and the context menu cannot be opened at all.',
        );

        self::assertMatchesRegularExpression(
            '/addEventListener\("contextmenu",.*\n(.*\n)*?\s*\}, true\);/',
            $js,
            'The contextmenu listener is no longer in the capture phase, so context-menus.js '
            . 'sees the event first and opens its menu on top of the drop that just happened.',
        );
        self::assertStringContainsString(
            'swallowNextContextMenu = false;',
            $js,
            'Nothing clears the suppression flag any more. Left standing it eats the NEXT '
            . 'right-click, which presents as the menu randomly refusing to open.',
        );
    }

    /**
 * ONE STRING IN THREE FILES DECIDES WHETHER A NOTIFICATION IS EVER SEEN.
 *
 * The shell raises a Windows toast when a task finishes while the app is not in front. The
 * plugin stamps that toast with the bundle identifier as its AppUserModelID, and Windows
 * 10/11 displays a toast only for an AUMID some Start-menu shortcut declares. With no
 * shortcut declaring it the call still succeeds. Nothing throws, nothing is logged, and
 * nothing appears on screen.
 *
 * So the identifier in tauri.conf.json and the `AppUserModelID:` on the installer's
 * App-mode Start-menu entry have to be the same string, and there is no runtime, no build
 * and no review step that would notice them drifting apart.
 */
    public function testTheNotificationAppIdIsDeclaredByTheStartMenuShortcut(): void
    {
        $config = json_decode($this->read('desktop/tauri.conf.json'), true);
        self::assertIsArray($config);
        $identifier = Cast::toString($config['identifier'] ?? '');
        self::assertNotSame('', $identifier, 'The shell has no bundle identifier to notify under.');

        $installer = $this->read('deploy/windows/installer/tabularr.iss');

        self::assertStringContainsString(
            'AppUserModelID: "' . $identifier . '"',
            $installer,
            sprintf(
                'No Start-menu shortcut declares AppUserModelID "%s", so every task-finished '
                . 'toast is silently discarded by Windows. Nothing errors; nothing appears.',
                $identifier,
            ),
        );

        // Windows names a notification's sender from the shortcut that declares its app ID only
        // once its Start menu has read the new shortcut. Until then it shows the ID itself, which
        // the tray's held-port notification did on guest 821 on 2026-12-03, and a probe with no
        // shortcut did on guest 923 on 2026-12-04, where the registration below named it Tabularr.
        $registration = 'Software\Classes\AppUserModelId\\' . $identifier;
        self::assertStringContainsString(
            'Root: HKA; Subkey: "' . $registration . '"; ValueType: string; ValueName: "DisplayName"; ValueData: "{#AppName}"; Flags: uninsdeletekey',
            $installer,
            'The app ID has no registered display name, so a notification raised before Windows reads the Start menu shortcut names its sender ' . $identifier . '.',
        );
        self::assertStringContainsString(
            'Root: HKA; Subkey: "' . $registration . '"; ValueType: string; ValueName: "IconUri"; ValueData: "{app}\web\assets\img\brand\tabularr-favicon-32x32.png"',
            $installer,
        );
        self::assertFileExists(dirname(__DIR__, 3) . '/web/assets/img/brand/tabularr-favicon-32x32.png');

        // And it has to be on the APP-MODE entry. A desktop shortcut does not register an
        // AUMID, and a server-mode entry points at a URL rather than at the shell.
        self::assertMatchesRegularExpression(
            '/TabularrShell\.exe[^\r\n]*(?:\\\\\s*[\r\n]+[^\r\n]*)*AppUserModelID/',
            $installer,
            'The AppUserModelID is no longer on the shortcut that launches TabularrShell.exe.',
        );

        self::assertStringContainsString(
            'tauri_plugin_notification::init()',
            $this->read('desktop/src/main.rs'),
            'The notification plugin is not registered, so the page\'s notify command fails by '
            . 'ACL — silently, since a notification that cannot be shown is not reported.',
        );
        self::assertStringContainsString(
            '"notification:allow-notify"',
            $this->read('desktop/capabilities/default.json'),
            'The capability no longer lets the page raise a notification.',
        );
    }

    /**
     * The still-running notification's button opens a URI the installer registers to the shell.
     *
     * The scheme, the URI the shell accepts and the button's arguments are three spellings in
     * three files, and a mismatch makes the button open nothing or a refusal dialog.
     */
    public function testTheNoticeButtonsUriIsRegisteredToTheShell(): void
    {
        $iss = $this->read('deploy/windows/installer/tabularr.iss');
        self::assertStringContainsString(
            'Root: HKA; Subkey: "Software\Classes\tabularr-shell"; ValueType: string; ValueName: "URL Protocol"',
            $iss,
            'Without "URL Protocol" Windows does not treat tabularr-shell as a URI scheme.',
        );
        self::assertStringContainsString(
            'Subkey: "Software\Classes\tabularr-shell\shell\open\command"; ValueType: string; ValueName: ""; '
            . 'ValueData: """{app}\deploy\windows\shell\TabularrShell.exe"" ""%1"""',
            $iss,
            'The scheme must start the shell with the URI as its only argument.',
        );

        self::assertMatchesRegularExpression(
            '/pub const SILENCE_NOTICE_URI: &str = "tabularr-shell:[a-z-]+";/',
            $this->read('desktop/src/args.rs'),
            'The URI the shell accepts must be in the scheme the installer registers.',
        );
        $notice = $this->read('desktop/src/notice.rs');
        self::assertStringContainsString('activationType=\"protocol\"', $notice);
        self::assertStringContainsString('crate::args::SILENCE_NOTICE_URI', $notice);
    }

    public function testTheDesktopSplashFitsItsViewportWithoutScrolling(): void
    {
        $splash = $this->read('desktop/assets/index.html');

        self::assertMatchesRegularExpression(
            '/html, body\s*\{[^}]*height:\s*100%;[^}]*box-sizing:\s*border-box;/s',
            $splash,
            'The splash body adds padding to a full viewport height unless border-box sizing contains it.',
        );
    }

    /**
 * THE INBOUND HALF'S VOCABULARY, WHICH IS FOUR EVENT NAMES AND THREE FIELDS.
 *
 * `drop_in.rs` emits and `drop-import.js` listens; serde spells the payload from a struct,
 * so a rename on either side compiles, passes its own unit tests, and produces a shell
 * where dragging a file in does nothing at all. No error, no log, nothing to search for.
 * The same failure shape the outbound drag kept producing, which is why both halves are
 * pinned here rather than trusted to review.
 */
    public function testTheDropVocabularyMatchesOnBothSides(): void
    {
        // CODE ONLY, AND THE MUTATION CHECK IS WHY. Both files DOCUMENT this contract. The
        // Rust module header carries a table of the four event names, the JS header explains
        // the payload. So a gate reading the whole file passes on the prose after the code
        // has been renamed out from under it. Planting `shell://dragging` over the real
        // constant sailed through until this line was added. Same lesson as the no-panic loop
        // above, which is allowed to say ".unwrap()" in a comment for the same reason.
        $rust = $this->codeOnly($this->read('desktop/src/drop_in.rs'), 'desktop/src/drop_in.rs');
        $js = $this->codeOnly($this->read('web/assets/js/app/drop-import.js'), 'drop-import.js');

        foreach (['drag-enter', 'drag-over', 'drag-leave', 'drag-drop'] as $event) {
            $name = 'shell://' . $event;
            self::assertStringContainsString(
                '"' . $name . '"',
                $rust,
                sprintf('The shell no longer emits %s.', $name),
            );
            self::assertStringContainsString(
                '"' . $name . '"',
                $js,
                sprintf('The page no longer listens for %s.', $name),
            );
        }

        // The payload is a plain struct with no serde renaming, so the Rust field names ARE
        // the JSON keys. Both sides are asserted because a rename here is the silent kind.
        $fields = [
            'pub x: i32',
            'pub y: i32',
            'pub paths: Vec<String>',
            // The mark that says the drag is our own rows rather than files from
            // Explorer. Absent, every internal move silently becomes an import - which
            // creates a second record of a file the library already knew and leaves the
            // original row pointing at a path nothing is at.
            'pub internal: Option<String>',
        ];
        foreach ($fields as $field) {
            self::assertStringContainsString(
                $field,
                $rust,
                sprintf('DragUpdate no longer carries `%s`, which the page reads.', $field),
            );
        }
        self::assertStringNotContainsString(
            '#[serde(rename',
            $rust,
            'A serde rename on DragUpdate would change the JSON keys without changing the '
            . 'field names this test reads.',
        );

        foreach (['payload?.x', 'payload?.y', 'payload?.paths', 'payload?.internal'] as $read) {
            self::assertStringContainsString(
                $read,
                $js,
                sprintf('The page stopped reading `%s` off the drop payload.', $read),
            );
        }

        // AND THE FORMAT NAME ITSELF, which is the one string that has to be identical
        // in the writer and the reader. They are the same Rust constant today, so this guards
        // the direction that would actually break: somebody spelling it by hand in a third
        // place, where a typo reads as "this drag is not ours" and every move becomes an
        // import with nothing reporting anything.
        $internal = $this->codeOnly(
            $this->read('desktop/src/internal_drag.rs'),
            'desktop/src/internal_drag.rs',
        );
        self::assertStringContainsString(
            'pub const FORMAT_NAME: &str = "Tabularr.InternalDrag";',
            $internal,
            'The private clipboard format is what tells our own drags apart from every other '
            . 'program.',
        );
        self::assertSame(
            1,
            substr_count($internal, '"Tabularr.InternalDrag"'),
            'The format name must be spelled ONCE. A second literal is a second thing to keep '
            . 'in step, and a mismatch is silent in both directions.',
        );
    }

    /**
 * TWO HALVES, AND EITHER ONE MISSING MAKES THE DROP TARGET DEAD CODE.
 *
 * wry only calls `SetAllowExternalDrop(false)` when a drag-drop handler is installed, and
 * ours deliberately is not. `disable_drag_drop_handler()` is what gives the page back the
 * HTML5 drag-and-drop twelve builders depend on. So WebView2 keeps its own drop target on
 * its child window and eats every drag before ours is consulted. Registering is not
 * enough; disabling is not enough; the pair is.
 *
 * This is unreviewable from either file alone and unobservable without a mouse, which is
 * exactly the combination that earns a fence.
 */
    public function testTheDropTargetBothDisablesWebviewDropsAndRegistersItsOwn(): void
    {
        // Code only. The module header spells out both halves in prose, and a gate that read
        // it would pass on a file whose actual calls had been deleted. See the on the
        // vocabulary test below.
        $rust = $this->codeOnly($this->read('desktop/src/drop_in.rs'), 'desktop/src/drop_in.rs');

        self::assertStringContainsString(
            'SetAllowExternalDrop(false)',
            $rust,
            'WebView2 handles external drops again, so the shell\'s own drop target never '
            . 'sees one. Drag-in is silently dead.',
        );
        self::assertStringContainsString(
            'RegisterDragDrop(child, &target)',
            $rust,
            'Nothing registers a drop target any more.',
        );
        // The CALL, not the name: `use …::EnumChildWindows;` keeps the bare word in the file
        // long after the enumeration has been deleted. Planting exactly that escaped.
        self::assertStringContainsString(
            'EnumChildWindows(Some(parent)',
            $rust,
            'The registration moved off the webview\'s child windows. OLE hit-tests the window '
            . 'UNDER THE CURSOR, and the WebView2 child covers the whole client area — a '
            . 'target on the top-level window is never reached.',
        );

        self::assertStringContainsString(
            'disable_drag_drop_handler()',
            $this->codeOnly($this->read('desktop/src/main.rs'), 'desktop/src/main.rs'),
            'wry\'s own handler is back, which costs the page every HTML5 drag it has.',
        );

        // And the drop must never report MOVE: Explorer deletes the original when a target
        // says so, which would take the user's file before the import task had copied a byte.
        self::assertStringNotContainsString(
            'DROPEFFECT_MOVE',
            $rust,
            'A drop reporting MOVE has Explorer delete the source the moment the page accepts '
            . 'it — whatever the user later picks in the confirm popover. The Move import is '
            . 'performed by ImportFiles, which unlinks only after a verified copy.',
        );
    }

    /**
 * The Linux window keeps Tauri's drag-drop events, because the page needs the stream of
 * positions. Turning the handler off there too leaves the window with no file drop at all.
 * Windows is the opposite case, and the attribute keeps the call on that side.
 */
    public function testOnlyWindowsTurnsTauriDropEventsOffAndLinuxRelaysThem(): void
    {
        self::assertMatchesRegularExpression(
            '/#\[cfg\(windows\)\]\s*let builder = builder\.disable_drag_drop_handler\(\);/',
            $this->codeOnly($this->read('desktop/src/main.rs'), 'desktop/src/main.rs'),
            'The handler is no longer off on Windows alone. On Linux that ends drop in, and '
            . 'on Windows leaving it on costs the page every HTML5 drag.',
        );

        $rust = $this->codeOnly($this->read('desktop/src/drop_in.rs'), 'desktop/src/drop_in.rs');
        self::assertStringContainsString(
            'WindowEvent::DragDrop(drag)',
            $rust,
            'Nothing relays Tauri\'s drag-drop events to the page on Linux.',
        );
        self::assertStringContainsString(
            'physical(position.x, position.y, scale)',
            $rust,
            'Tauri\'s point is GTK\'s layout pixels. Without the scale the page halves it at a '
            . 'display scale of 2 and highlights the wrong row.',
        );
        self::assertStringContainsString(
            'crate::internal_drag::offer(&list)',
            $rust,
            'WebKit never requests the private mark, so every drag between windows reads as an '
            . 'import.',
        );
    }

    /**
 * The Linux source has the same law as the Windows one, and it reads the same two arms. The
 * left arm is the one that keeps a drag into Dolphin from ever offering to move a library file.
 */
    public function testALinuxLeftDragOffersCopyAloneAndCarriesItsMark(): void
    {
        $rust = $this->codeOnly($this->read('desktop/src/drag_out.rs'), 'drag_out.rs');

        self::assertMatchesRegularExpression(
            '/DragButton::Left\s*=>\s*gdk::DragAction::COPY\s*,/',
            $rust,
            'A left drag on Linux no longer offers copy and nothing else.',
        );
        self::assertStringContainsString(
            'crate::internal_drag::offer(&targets)',
            $rust,
            'A drag on Linux no longer offers the private mark, so a drop in another window '
            . 'reads as an import.',
        );

        $internal = $this->codeOnly($this->read('desktop/src/internal_drag.rs'), 'internal_drag.rs');
        self::assertSame(
            1,
            substr_count($internal, '"application/x-tabularr-internal-drag"'),
            'The MIME type must be spelled once. A mismatch is silent in both directions.',
        );
    }

    /**
 * Nothing in the drop path may panic, for the same reason nothing in `drag_out.rs` may:
 * these methods are called by ole32 from inside the drag loop, across a C ABI frame on the
 * main thread. A Rust panic cannot unwind out of one, so the abort guard fires whatever
 * the panic strategy says and the user loses their window mid-gesture.
 *
 * `panic = "unwind"` does NOT contain this. That was tried, and a retest proved
 * it. See the in Cargo.toml.
 */
    public function testTheDropTargetCanNeverPanicBecauseAMainThreadPanicIsFatal(): void
    {
        $this->assertNothingCanPanicIn(
            'desktop/src/drop_in.rs',
            80,
            'ole32 calls these methods from inside the drag loop, across a C ABI frame on the '
            . 'main thread; a Rust panic cannot unwind out of one, so the abort guard fires '
            . 'whatever the panic strategy says and the user loses the window mid-gesture. '
            . 'Refuse the drag (DROPEFFECT_NONE) instead.',
        );
    }

    /**
     * Nothing in the paste witness may panic.
     *
     * Other programs call its data object across a C ABI frame on COM's threads, where a panic
     * aborts the process whatever the panic strategy says.
     */
    public function testThePasteWitnessCanNeverPanic(): void
    {
        $this->assertNothingCanPanicIn(
            'desktop/src/paste_witness.rs',
            150,
            'Explorer calls the data object from another process across a C ABI frame, where a '
            . 'panic aborts the app. Return an error, or leave the cut unwatched, instead.',
        );
    }

    /**
 * And the same law for the private clipboard format, which is reached from BOTH sides of
 * that frame: `attach()` runs inside `DoDragDrop` on the main thread, and `read()` runs
 * inside the drop target's own `DragEnter`/`Drop`.
 *
 * It is also the file most likely to grow an `unwrap()` by accident. It handles raw
 * HGLOBAL memory whose every step returns something fallible, and the "obvious" spelling
 * of each of those steps is the one that panics.
 */
    public function testTheInternalDragMarkCanNeverPanicEither(): void
    {
        $this->assertNothingCanPanicIn(
            'desktop/src/internal_drag.rs',
            40,
            'This is called from inside the OLE drag loop on the main thread, from both the '
            . 'drag source and the drop target. A panic there aborts the process whatever the '
            . 'panic strategy says. An unreadable mark is `None` - which simply means the drag '
            . 'is treated as foreign files, the correct answer for every other program.',
        );
    }

    /**
 * THE POWER-INTENT CONTRACT SPANS FOUR LANGUAGES, AND NOTHING ELSE CHECKS IT.
 *
 * One filename and two words decide whether asking the app to stop does anything at all.
 * PHP writes the file when the page asks; the Rust shell writes it when the page cannot be
 * asked; the tray writes it from its Stop and Restart items; `run-app.ps1` is the only
 * reader. A typo in any one of them is silent in every language. The writer succeeds, the
 * supervisor sees a file it does not recognize, and the app either keeps running after a
 * stop or stays down after a restart. There is no compiler and no linter that spans this.
 *
 * And it is not hypothetical: until 2026-08-22 the tray and the shell both "stopped" the
 * app with `Stop-ScheduledTask`, which returns the task to Ready while the detached
 * supervisor keeps serving. And then restarts the server five seconds after anything
 * kills it. Both reported success over an app that was still running.
 */
    public function testThePowerIntentContractMatchesEverywhereItIsWritten(): void
    {
        $php = $this->read('src/Core/Lifecycle/PowerIntentFile.php');
        $action = $this->read('src/Core/Lifecycle/PowerAction.php');
        $rust = $this->read('desktop/src/endpoint.rs');
        $supervisor = $this->read('deploy/run-app.ps1');
        $files = $this->read('deploy/windows/shell/tray/AppFiles.cs');
        $tray = $this->read('deploy/windows/shell/tray/TrayIcon.cs');

        // The filename, as each side spells it.
        self::assertStringContainsString(
            "public const string FILE_NAME = 'power-intent';",
            $php,
            'PHP no longer names the intent file power-intent.',
        );
        self::assertStringContainsString(
            'pub const POWER_INTENT_FILE: &str = "power-intent";',
            $rust,
            'The shell writes a different filename, so its hard stop lands somewhere the '
            . 'supervisor never looks and the app keeps running.',
        );
        self::assertStringContainsString(
            'Path.Combine(folder, "power-intent")',
            $files,
            'The tray writes a different filename, so Stop and Restart do nothing.',
        );
        self::assertStringContainsString(
            "Join-Path \$runtimeDir 'power-intent'",
            $supervisor,
            'The supervisor watches a different filename than everything writing to it.',
        );

        // The two words. `shutdown` is the one the shell and the tray depend on; `restart`
        // the tray shares with the page.
        self::assertStringContainsString(
            "case Shutdown = 'shutdown';",
            $action,
            'PowerAction no longer spells shutdown that way, and it is the vocabulary the '
            . 'supervisor matches on.',
        );
        self::assertStringContainsString(
            'pub const POWER_INTENT_SHUTDOWN: &str = "shutdown";',
            $rust,
            'The shell writes a word the supervisor does not recognize. An unrecognized intent '
            . 'makes it exit WITHOUT stopping the server — a windowless server, which is the '
            . 'exact outcome the hard stop exists to prevent.',
        );
        self::assertStringContainsString(
            'AskSupervisor("shutdown", "stopped")',
            $tray,
            'The tray\'s Stop no longer asks for a shutdown.',
        );
        self::assertStringContainsString(
            'AskSupervisor("restart", "restarted")',
            $tray,
            'The tray\'s Restart no longer asks for a restart.',
        );
        self::assertMatchesRegularExpression(
            "/'shutdown'\s*\{/",
            $supervisor,
            'The supervisor no longer has a shutdown branch to match what everything writes.',
        );

        // And neither user-facing stop path may go back to ending the task, which is the
        // thing that looked like a stop and was not. Both files SAY so in a comment, on
        // purpose. That paragraph is what stops it being re-added in good faith.
        self::assertStringContainsString('Ending the scheduled task would not stop the app.', $files);
        self::assertStringNotContainsString(
            '"Stop"',
            $this->read('deploy/windows/shell/tray/Supervisor.cs'),
            'Ending the task returns it to Ready while the DETACHED supervisor and frankenphp '
            . 'keep serving, and that supervisor restarts the server five seconds after '
            . 'anything kills it, so Stop reports success over a running app.',
        );
        $this->assertOnlyNamedInComments(
            '/End',
            $rust,
            'desktop/src/endpoint.rs',
            '//',
            'The shell stops the app by writing a power intent; see the ⚠⚠ on '
            . 'request_shutdown for what schtasks /End actually did.',
        );
    }

    /**
 * A shutdown asked for while nothing is running must not be swallowed.
 *
 * The supervisor's intent poll only runs while the server is alive. Between launches.
 * Above all during the five-second backoff after a server that died on its own. A request
 * lands where nobody is looking, and the pre-launch cleanup deletes it unread. That is
 * precisely when a user reaches for the hard stop (an app that will not stay up), and the
 * supervisor would start the server again anyway. This is the restart-fighting the whole
 * change exists to end, so the check that closes it is worth pinning.
 */
    public function testAShutdownRequestedBetweenLaunchesStopsTheRelaunch(): void
    {
        $supervisor = $this->read('deploy/run-app.ps1');

        self::assertStringContainsString(
            'function Test-FreshShutdownIntent',
            $supervisor,
            'The supervisor no longer checks for a shutdown that arrived while nothing was '
            . 'running, so a hard stop during the crash backoff is deleted unread.',
        );
        self::assertStringContainsString(
            'if (-not $firstLaunch -and (Test-FreshShutdownIntent))',
            $supervisor,
            'The between-launches check is gone from the loop, or no longer skips the first '
            . 'launch. Both matter: without the check a hard stop is lost, and without the '
            . 'first-launch exemption a hard stop issued while the app was already down makes '
            . 'the NEXT start refuse for two minutes.',
        );

        // The clock is the file's mtime, on purpose: three languages write this file and
        // asking each of them to agree on a timestamp format is a fourth thing to keep right.
        self::assertStringContainsString(
            'LastWriteTimeUtc',
            $supervisor,
            'The freshness check no longer uses the file\'s own modification time.',
        );
    }

    /**
     * The tray's questions name their buttons and say only what the choice changes.
     *
     * Restart, Stop and Exit draw one dialog helper, and each warns about a running task from
     * one helper, only while a task runs. A MessageBox's Yes and No needed a paragraph each,
     * and the old text spent sentences on journaling and on what open windows show.
     */
    public function testTheTrayQuestionsNameTheirButtonsAndWarnOnlyAboutARunningTask(): void
    {
        $tray = $this->read('deploy/windows/shell/tray/TrayIcon.cs');

        self::assertSame(3, substr_count($tray, '= TrayDialog.Ask('), 'Restart, Stop and Exit all ask through it.');
        self::assertSame(3, substr_count($tray, ' + RunningTaskNote("'), 'Each stop warns about a running task.');
        self::assertStringContainsString('return probe.IsBusy() ? " A task is running, and "', $tray, 'The warning shows only while a task runs.');
        self::assertStringNotContainsString('MessageBoxButtons.YesNo', $tray);
        self::assertStringNotContainsString('reconciled when it next starts', $tray);
        self::assertStringNotContainsString('hard restart', $tray);
    }

    /**
     * An update the Desktop shape started from the app runs Setup silently, and the finish page's
     * entries skip a silent run, so two entries of their own start the Server's task and the tray
     * icon again once the files are in place. The task runs as the account it was registered for,
     * whoever approved the administrator prompt, and the tray only where the person kept it.
     */
    /**
     * An in-app update of the Desktop shape starts the Server's task and the tray again after
     * post-install.ps1 registered the task, and not from [Run], which Inno Setup runs before
     * ssPostInstall, when the task does not exist yet, as a Windows 11 lab guest showed.
     */
    public function testAnInAppDesktopUpdateStartsTheServerAndTheTrayAgain(): void
    {
        $iss = $this->read('deploy/windows/installer/tabularr.iss');
        $run = substr($iss, (int) strpos($iss, "\n[Run]"), (int) strpos($iss, "\n[", (int) strpos($iss, "\n[Run]") + 1) - (int) strpos($iss, "\n[Run]"));

        self::assertStringNotContainsString('IsInAppDesktopUpdate', $run);
        self::assertMatchesRegularExpression(
            "/procedure StartDesktopAgainAfterInAppUpdate\\(\\);.*?if not IsInAppDesktopUpdate\\(\\) then\\s+Exit;"
            . ".*?Exec\\(ExpandConstant\\('\\{sys\\}\\\\schtasks\\.exe'\\), '\\/Run \\/TN \"\\{#TaskName\\}\"'"
            . ".*?if WizardIsTaskSelected\\('trayicon'\\) then\\s+if not ExecAsOriginalUser\\(ExpandConstant\\('\\{win\\}\\\\explorer\\.exe'\\), '\"' \\+ ExpandConstant\\('\\{commonstartup\\}\\\\\\{#AppName\\} Tray\\.lnk'\\)/s",
            $iss,
        );

        $exited = (int) strpos($iss, "Log('post-install.ps1 exited with code '");
        $call = (int) strpos($iss, "  if ResultCode = 0 then\n    StartDesktopAgainAfterInAppUpdate();");
        self::assertGreaterThan(0, $exited);
        self::assertGreaterThan($exited, $call, 'The restart follows post-install.ps1, which registers the task.');

        self::assertMatchesRegularExpression(
            "/function IsInAppDesktopUpdate\\(\\): Boolean;\nbegin\n\\s+Result := ShapeIsDesktop\\(\\) and \\(ExpandConstant\\('\\{param:UPDATEOUTCOME\\|\\}'\\) <> ''\\);\nend;/",
            $iss,
        );
    }

    /** @return list<int> Where each occurrence of the text starts. */
    private static function offsetsOf(string $haystack, string $needle): array
    {
        $offsets = [];
        for ($at = strpos($haystack, $needle); $at !== false; $at = strpos($haystack, $needle, $at + 1)) {
            $offsets[] = $at;
        }

        return $offsets;
    }
}
