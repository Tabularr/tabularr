---
covers:
  - desktop
  - deploy/windows/shell
  - deploy/windows/start-app.ps1
  - deploy/windows/app-port.ps1
  - deploy/windows/service-control.ps1
  - deploy/windows/startup-shortcut.ps1
  - deploy/windows/stop-tray.ps1
  - deploy/windows/stop-install-processes.ps1
  - deploy/windows/open-windows-again.ps1
  - deploy/windows/person-task.ps1
  - deploy/windows/install-logon-task.ps1
  - deploy/windows/tabularr-task.xml
  - deploy/linux/tabularr-ui.sh
  - deploy/linux/tabularr-service.sh
  - deploy/linux/com.tabularr.tabularr.manage-service.policy
  - deploy/linux/tabularr-claim.sh
  - deploy/linux/com.tabularr.tabularr.claim.policy
  - deploy/linux/build-desktop.sh
  - deploy/linux/desktop-build.Containerfile
  - deploy/macos/build-app.sh
  - src/Core/Lifecycle/InstallShape.php
  - src/Web/Controllers/PowerController.php
  - src/Web/Controllers/DesktopOpenController.php
  - src/Web/Views/pages/settings/desktop.php
  - src/Web/Views/partials/settings/desktop
  - web/assets/js/app/desktop-shell.js
  - web/assets/js/app/desktop-drag.js
  - web/assets/js/app/desktop-events.js
  - web/assets/js/app/desktop-history.js
  - web/assets/js/app/desktop-notify.js
  - web/assets/js/app/desktop-open.js
  - web/assets/js/app/desktop-settings.js
  - web/assets/js/app/desktop-server.js
  - web/assets/js/app/desktop-window.js
  - src/Web/Views/partials/topbar-window-controls.php
  - web/assets/js/app/drop-import.js
  - web/assets/js/app/file-clipboard.js
  - web/assets/js/app/selection-paths.js
  - page:Settings.Desktop
---

# The Desktop app

The Desktop app is a native window onto the Server running on the same machine, plus the
file gestures a browser tab cannot make. It is `TabularrShell.exe` on Windows,
`tabularr-desktop` on Linux, and `Tabularr.app` on macOS, one Tauri 2 program built from
`desktop/`. Every window loads the
unmodified app from `http://127.0.0.1:<port>/` and is a client of the Server like a browser
tab. It never opens `localhost`, which WebView2 tries as `::1` first, an address another
account can hold beside a Server that listens on IPv4 alone. A browser on another machine sees the same app with none of the desktop affordances.

[PACKAGING.md](PACKAGING.md) covers how the window ships and how the Server is installed and
supervised.

## Names

| Name | Means |
|---|---|
| The Desktop app, Tabularr Desktop | The shell and everything its windows show |
| The Server, Tabularr Server | FrankenPHP and the PHP app, however it is supervised |
| Install shape | Which supervisor runs the Server: Service or Desktop |

Some identifiers are frozen because silent upgrades, shape detection, and the process sweep
key on them: the scheduled task and service names, the AppUserModelID, the executable names,
the window label `main`, and the Startup shortcuts `Tabularr Server.lnk` and `Tabularr.lnk`.

## Moving parts

| Module | Owns |
|---|---|
| `desktop/src/main.rs` | The windows, the start path, the close contract, and the commands' registration |
| `desktop/src/args.rs` | The command line: `--port=N`, `--focus`, `--server-stopped`, `--server-restarting`, `--tray`, `--selftest`, and the notification button's URI, and a refusal of anything else, an argument that is not text included |
| `desktop/src/endpoint.rs` | Which port the Server answers on, starting it, and writing the stop intent |
| `desktop/src/listener.rs` | Which program holds the Server's port, and whether the window trusts it |
| `desktop/src/signature.rs` | On macOS, the Developer ID team the window trusts and the check of a program's signature against it |
| `desktop/src/shape.rs` | The install shape, looked up on every ask |
| `desktop/src/settings.rs` | The Desktop app's own settings, the Startup shortcut, and the Linux autostart entry |
| `desktop/src/title_bar.rs` | Whether a window shows the system's title bar for the page in view |
| `desktop/src/quit.rs` | The answer the page gives when closing the last window would quit |
| `desktop/src/session_end.rs` | Noticing that Windows is signing out or shutting down |
| `desktop/src/tray.rs` | Starting `TabularrTray.exe` when a Server is left running, and the Linux window's own tray icon |
| `desktop/src/jump_list.rs` | The New Window item of the taskbar button's menu on Windows, and the app ID the window process takes |
| `desktop/src/service.rs` | Starting and stopping the Linux service through polkit |
| `desktop/src/server_overlay.rs` | The not-running overlay on a page that loads none of the app's scripts |
| `desktop/src/gtk_window.rs` | The Linux window's default icon, the Wayland title bar, and the stop question |
| `desktop/src/commands.rs` | Open, Open With, reveal, and the file pickers |
| `desktop/src/download.rs` | Every download a page starts, and the Save dialog that asks where it goes |
| `desktop/src/drag_out.rs` | Dragging rows out as real files |
| `desktop/src/drop_in.rs` | Files dropped onto a window from the file manager |
| `desktop/src/internal_drag.rs` | The private format that marks a drag as the app's own rows |
| `desktop/src/clipboard.rs` | Files on the system clipboard |
| `desktop/src/paste_witness.rs` | A cut on the clipboard, and the paste another program reports |
| `desktop/src/user_agent.rs` | The word every window adds to its webview's user agent, so the Server lets that window's page call it |

The page side is a set of modules that do nothing in a browser. `main.js` finds
`window.__TAURI__`, which `withGlobalTauri` injects because the app has no bundler, and hands the
handle to `desktop-shell.js`, which adds `is-desktop-shell` to `<html>`. A script in the layout's
head adds the class first, so the desktop-only controls are in the first paint. Every other module
takes the handle as a parameter, which is also what lets Vitest run them with a fake.

| Module | Owns |
|---|---|
| `desktop-shell.js` | The bridge, the quit answer, and Ctrl+N for New Window |
| `desktop-drag.js` | Starting a drag from the media table |
| `drop-import.js` | The drop stream, the folder under the pointer, and the Move or Copy question |
| `desktop-events.js` | Listening to this window's events and not its siblings' |
| `desktop-open.js` | Play, Open With, and Show in File Manager from the row menu |
| `desktop-notify.js` | OS notifications for finished tasks while no window has focus, for the runs the worker marks with `desktop_notice` |
| `desktop-history.js` | Back, Forward, and Reload, the buttons and their keys, because the window has no browser controls |
| `desktop-window.js` | Minimize, Maximize, and Close, moving the window by the top bar and by a dialog's band over it, and the window's theme |
| `desktop-settings.js` | Settings → Desktop, which saves to the shell rather than the Server |

A task notification is raised for a run a person started, and for a run nobody started, such as
one a schedule, the folder watcher, a trigger, or Tabularr itself started, only when it brings
news a person acts on, which today is Check for Updates finding a new version. The worker carries
the verdict in the run's last progress update as `desktop_notice`, which
`App\Tasks\Execution\Support\DesktopNotice` decides from the job's origin and
`TaskOutcome::bringsNews()`, and `desktop-notify.js` raises nothing for an update marked `false`.
A quiet daily check, and an unattended run that failed, stay on the Events page and the badges,
because a notification for each of them interrupts a person for nothing. An update without the
mark comes from a run a person started, such as one the command line finished, and is announced.

## The bridge

A command the page may invoke needs three declarations, or Tauri refuses it at run time with
"not allowed by ACL", in the shell alone:

1. The function with `#[tauri::command]`, and its entry in `generate_handler!` in `main.rs`.
2. Its name in `COMMANDS` in `desktop/build.rs`, which generates the `allow-` permission.
3. That permission in `desktop/capabilities/default.json`, or, for the claim page's command
   alone, `CLAIM_PERMISSION` in `main.rs`.

The capability lists the windows `main` and `win-*` and grants the bundled pages. The Server's
own origin, `127.0.0.1` on the one port this window serves, gets the same
windows and permissions from `this_machines_app_capability()` in `main.rs` once the port is
known. A page on any other local port gets no command. `enter_claim_code` is not in the file, so
the bundled pages never hold it, and that function adds it on Linux alone. The capability
grants no filesystem, HTTP, or process permission, because the page talks to its own Server for
all of that. No command takes a program to run from the page.
Of the dialog plugin's commands it grants `dialog:allow-message` alone, because the plugin
answers a page's `window.alert` through it. The plugin's Open and Save commands are not granted,
because each widens what the window may read to whatever path the person picks, and the shell
opens its own pickers from Rust, which no permission gates.
`AppStartSurfaceDeploymentTest` checks that every command the page calls is declared all three
ways.

Tauri sends each call a page makes to the shell as a fetch to the window's own address,
`http://ipc.localhost` on Windows and `ipc://localhost` on macOS and Linux, which the page's
Content Security Policy must allow, or each call is refused and logged before Tauri falls back to
posting a message. Every window therefore adds the word `TabularrDesktop` to its webview's user
agent, on Windows and Linux through the webview's settings once the window is built and on macOS
as the application name of the webview's configuration, and the Server adds the window's address
to `connect-src` for a page whose request carries the word from this computer. A browser keeps
`connect-src 'self'`. docs/SECURITY.md "The Content Security Policy, enforced" holds the rule.

Every event the shell sends goes through `emit_to` with the window's label, and
`desktop-events.js` listens with the window's own target. A broadcast would paint a drag
highlight in a window the pointer is not over and ask the Move question in two windows at once.

## Install shapes

The shape decides whether the shell owns the Server. `shape.rs` answers by reading the machine
on every ask, never from a cached value or a marker, because an installer run can switch the
shape under a window opened hours earlier.

| Shape | Server | The shell |
|---|---|---|
| Service, Windows | A WinSW service that starts at boot | A client. It never stops the service, and starts it through the service manager. |
| Desktop, Windows | A per-user scheduled task with no trigger | Starts the task on demand and may stop it when the last window closes. |
| Service, Linux | `tabularr.service`, found in a systemd unit directory | A client. It starts or stops the unit only when a person asks, through polkit. |
| Desktop, macOS | The per-user launchd agent `com.tabularr.tabularr.server`, or an app that carries a Server it can register | Registers and starts the agent on demand, with no password. Closing a window never stops it. |
| None | Nothing registered, such as a checkout or an install that stopped partway | A client of whatever answers the port |

The service is asked about first, because a machine with both runs the service at boot.

A fresh install from setup.exe takes the Desktop shape unless the user chooses the service,
and an upgrade keeps the shape it finds. deploy/windows/README.md "Two shapes, one
supervisor" has the reasons.
`Get-TabularrInstallShape` in `deploy/windows/app-port.ps1` gives the same answer to the tray
and to `start-app.ps1`, and the PHP side reads `App\Core\Lifecycle\InstallShape` from the
environment `run-app.ps1` exports.

A window never owns the Server. The shell process does, and only in the Desktop shape. Every
close path, stop path, and lifecycle control is written against that rule.

The Desktop shapes on Windows and macOS answer this computer alone unless every visitor from
the network signs in. Reachable From under Security settings opens them to the network.
SECURITY.md "Who can connect" has the rule and what an upgrade decides.

## Starting

The shell resolves the port the way the launcher does. On Windows it reads `server.port` from
`config.json` under `%ProgramData%\Tabularr`, else 7676. On Linux the order is
`TABULARR_PORT`, then `server.port` from `config.json` when readable, then 7676, with the data
root at `TABULARR_DATA_DIR`, else `/var/lib/tabularr`. `--port=N` overrides both and makes the window a
developer's.

A port read from `config.json` is read again at every probe, because a person who reads that
another program holds the port sets `server.port` to a free one while the window is open. When the
file names another port, `Endpoint::launch` asks it first and moves the window there once the
Server answers on it, and only then, because a setting saved before a restart names a port nothing
serves yet while the Server still answers on the old one.

Where the account cannot read `config.json`, which is every Linux package and the Windows
Service shape, 7676 is a guess, and `Endpoint::search` looks for the Server while 7676 does not
answer. `listener.rs` lists the ports the system says `tabularr`'s own sockets listen on, or on
Windows those of the processes under the service. Only those are asked for `/api/health`, and the
first that answers as Tabularr is the Server's. A port the Server still holds is kept. A Server
that comes back on another port takes its windows along, and its new origin gets the shell's
commands. A window that reloads a page from the port the Server left is taken to the new one, and
never to the user's browser. A grant cannot be taken back, so a page of the old origin holds the
commands until its window moves, and no window loads that origin again.

A port answers only when the program holding it is the Server, which `listener.rs` asks the
system before the health request and before the claim exchange. Any program can say
`"service": "tabularr"`, and with the Server down another account may hold the port. The
window asks about the connection it has just opened, its server side, as well as every
listener on the port. A program can accept a connection and close its listener before the
Server binds, and that connection would still lead to it.

A program of the window's own account is trusted only when it is the installed Server's own
program, because while the Server is stopped any program of the account can answer on the port
with a health answer that names Tabularr, such as a Python server or, on a Mac, Docker Desktop's
port publisher, and the window would load its page. A developer's window, opened with `--port=N`,
trusts every program of its account, because a checkout serves with `php -S` or a FrankenPHP of
its own. On Windows and Linux the installed Server is known by where its program lies, in a folder
only an administrator may change, and on macOS by its signature, because a Mac Server's folder
belongs to the account that runs it.

- On Linux the server side of the connection and every listening socket on the port, in
  `/proc/net/tcp` and `tcp6`, must belong to root or to `tabularr`, the unit's user. The
  package installs the window and the Server together, so no program of the window's own user
  is the installed Server, and only a developer's window trusts that user. A table that is
  absent is skipped, because a kernel without IPv6 has no `tcp6`.
- On Windows the TCP tables name the process of the connection's server side and of each
  listener. Each must descend from the process the service manager runs the `tabularr`
  service in, or run as the window's own user from the install's own
  `runtime\frankenphp\frankenphp.exe`, as the Desktop shape's Server does. The install is the
  folder three above the window's `deploy\windows\shell`, so a window built in a checkout
  trusts no program of its user unless it is a developer's. A standard account may not open
  the service's process, so the parent chain comes from the system's process list, which needs
  no right on the process. The walk stops at a parent created after its child, because Windows
  gives a dead process's ID to later processes.
- On macOS the server side of the connection and every listener on the port among the sockets
  of the window's own account must be held by a program whose running code carries a valid
  Developer ID signature of Tabularr's own team. `signature.rs` reads the team from the window's
  own signature once, with `SecCodeCopySigningInformation`, and checks that signature against the
  same requirement before it trusts the team. It checks the holder's running code with
  `SecCodeCheckValidity` against `anchor apple generic`, the Developer ID intermediate and leaf
  fields, and that team as the leaf's `subject.OU`, with the strict validation `codesign --verify`
  uses, so a program file that holds bytes its signature does not cover is refused. The Server in the app, the copy of it in the
  data root, and the bundle `run-app.sh` builds there carry that signature wherever they lie, and so
  does a Homebrew Server, whose tarball's `frankenphp` and server bundle the release signs the same
  way, while a program
  that Tabularr did not sign is refused in any of their folders, so a file put where a stopped
  Server's program lies gets neither the page nor the commands. Such a program on the port gets
  the splash, which names it and the file it runs, says that the window opens only a Server that
  carries Tabularr's signature, and lists the ways out. A program that runs from a Homebrew keg of
  Tabularr, by its own path or by its working folder, which the formula's service sets to the keg,
  is a Homebrew Server from before the signed tarball, and its splash says to run
  `brew upgrade tabularr` and then choose Start Server. A window without a Developer ID signature,
  which is every development build unless it was compiled with the team in
  `TABULARR_DEV_TEAM_ID`, trusts no program on the port, and its splash says so and that
  `--port=N` opens a server of the developer's own. A release build always carries the signature,
  and the team comes from that signature rather than from the build, so no build setting widens
  what a release trusts. The window asks the kernel about each socket of the
  account's processes with `proc_pidfdinfo`, and about nothing else, because a question about a
  file on a share whose server has gone silent waits in the kernel until macOS unmounts the
  share, up to ten minutes later, and `lsof` asks about every open file. macOS shows an account
  no other account's processes, so a connection another account accepted has no server side
  among them. The Server has 2 s to accept the connection, because until then its side belongs
  to no process.

A port held by another program reads as one that does not answer, so the window shows the
splash, never that program's page. So does a port whose TCP tables the window could not read,
and on macOS one whose connection the Server did not accept within 2 s.

1. A port that answers is a request to show the app, and the window navigates to it. The claim
   code is off by default, so a new install has no `claim-code.txt` and the window opens Setup's
   Welcome. When the claim code was turned on, the data root still holds `claim-code.txt`, and the
   window's account can read it, the window
   enters the code first, so the person at this computer never sees the claim page. That is
   the Desktop shape, whose data root its own account can read. A Service install or a Linux
   package keeps the file from the window's account, and the claim page asks for the code. The
   Linux window puts Enter the Claim Code on that page, see "Linux" below.
2. On Windows a silent port starts the Server. The Desktop shape runs `schtasks /Run` on the
   task, and the Service shape calls `StartServiceW`, which needs no prompt for the user who
   installed Tabularr. An account without that grant gets a `runas` `ShellExecuteW` instead,
   so Windows shows the UAC prompt, once per start. A declined prompt ends the start at once and
   is reported as a decision, and only Start Server asks again. See
   "Service control" below. With neither registered there is nothing to start, and the
   splash says at once that the Server is not set up, with the installer's reason from
   `runtime/startup/startup-issue.txt` and the step to run setup again. The installer removes
   the old supervisor before it registers the new one, so an install that stopped partway
   leaves this state, and the tray names it "Setup did not finish". A Desktop install of another
   account reads the same to everything that asks for its task, because Windows shows a task to its
   own account and to administrators. The task's registration under `TaskCache\Tree` is refused to
   any other account, and the window, the tray, and `start-app.ps1` then say that the server runs in
   another Windows account. With the server answering they name its address to open in a browser, and
   with it silent they say that its own account has to start it. The window trusts no Server of another
   account with a page, so it asks the port's health answer for this text alone. The tray says it from
   How to Open Tabularr and How to Start the Server. Where that account cannot read `config.json` either,
   7676 is a guess, and with no answer there the server may run on another port. All three then say that
   the account cannot see the port, and to ask the person who installed Tabularr. The tray's status is
   "Port unknown", also once the app has answered on 7676, because it can move.
3. The splash polls the port every 200 ms for up to 90 s. It shows the moving logo and the
   wordmark with no text, and after 20 s says once that the start is still going.
   A probe gives a connect 100 ms, because a listening loopback port accepts at once and Windows
   refuses one nobody holds only after about 2 s of retries. The task ignores a start while a
   previous supervisor is still draining, so the shell asks again every 6 s, and the splash says
   when a shutdown is still in progress.
4. A `runtime/startup/startup-issue.txt` written after the launch replaces the splash with its text.
   A start that never answers shows what `schtasks` said, else the start log's path. Either way
   the splash offers Start Server and keeps probing, because the supervisor goes on trying by
   itself, so a port that frees brings the window to the app with nothing clicked. Until Start
   Server is clicked, the window reads the report again at each probe and shows it whenever it
   changed, because the supervisor writes it again and names each new program that takes the port.
   `desktop/assets/splash-message.js` draws the plain text: an empty line parts two paragraphs, a
   line that starts with `- ` is an item of a bulleted list, and a line indented by four spaces is a
   path or a command in a monospace font, so the same text reads as it is in a notification or a log. A report
   older than the supervisor's `runtime/startup/served` marker is one the Server has outgrown,
   and the window ignores it, as the tray and Start do.
5. On Linux the window does not start the Server by itself. The splash says nothing for about
   5 s and then that the Server is not running, with `sudo systemctl start tabularr` and a
   Start Server button, and it keeps probing, so a start from anywhere brings the window to the
   app. The button runs the start in "Linux" below, and shows only where `pkexec`, the helper, and
   the polkit action are all installed. A reason the Server left in `/run/tabularr` shows at once,
   without the button while systemd runs the unit, as "Why the Linux Server is not up" says. On Windows and macOS it shows after a start that failed,
   except where nothing is registered to start. A program of the window's own account that
   listens on the port is named at once, as `python3 (pid 2829)`, in the lines the Server's own
   port check writes on Windows and macOS, because the unit's account may not read that
   account's processes and its own report could not name the program. The window finds it as
   `ss -p` does: the listening socket's inode comes from `/proc/net/tcp`, and the process is the
   one of the account's own whose `/proc/<pid>/fd` holds that socket. Reading those links opens
   no file, so a share that stopped answering cannot hold the walk. The report calls the program
   a copy of Tabularr's server program only when `/proc/<pid>/exe` is the package's own
   `/opt/tabularr/runtime/frankenphp/frankenphp` and the file it runs is that file, the same
   device and inode, because any program can be called frankenphp and a program in a mount
   namespace of its own can show the package's path for a file of the account's. A program that
   still runs after an upgrade replaced its file shows the path with ` (deleted)` and counts as
   a copy when root owns the file it runs. It says a copy of the server program rather than
   another copy of Tabularr because the account can run the package's file under another name
   with a site of its own. The report calls every other program another program. Each program stands on a line of its own,
   indented by four spaces, as in the Server's own report.

Neither Windows branch goes through `start-app.ps1`. That script is a dispatcher above the
window, and nothing it dispatches to may call back into it.

### Start-up timeline

A Desktop-shape start writes one timeline into `%ProgramData%\Tabularr\logs\tabularr.out.log`,
every line stamped to the millisecond. The window adds two `[shell]` lines, a start from the
sign-in shortcut adds the same two as `[start-app]` lines from `start-app.ps1`, and the
supervisor adds the rest.

| Line | What it measures |
|---|---|
| `[shell] asked Task Scheduler to start the Server` | From the window's process start to `schtasks /Run`, and how long the ask took |
| `supervisor started` | When Windows created `powershell.exe`, and how long it loaded before the script ran |
| `hiding the console took` | Compiling the console hider, which runs only with `-HideConsole` |
| `clearing what a previous run left took` | The orphan and detached-child sweeps |
| `rendering php.ini took` | `Initialize-PhpIni` |
| `checking the data root took` | `bin/provision.php` |
| `rendering the Caddyfile took` | The render and the admin port choice |
| `checking the ports took` | `bin/check-port.php`, when a port may be held |
| `binding port N took` | From the launch to a listener on the web port |
| `[shell] the Server answered` | From `schtasks /Run` to the first `/api/health` answer |

The service shape's supervisor writes the same lines through WinSW, which stamps no time, so
there the durations are the timeline and the `[shell]` lines are absent. In the Desktop shape
each launch moves the previous launch's `tabularr.server.err.log` and `tabularr.server.out.log`
to `.1` beside them, so a launch that failed is still readable after the relaunch five seconds
later.

A launch that finds the Server up, or a close that leaves it up, starts the tray icon,
`TabularrTray.exe` beside the shell. The shell has no tray of its own. The icon holds the
`Local\TabularrTrayIcon` mutex, so a second start in the session ends at once. The tray's Open
launches the shell with `--focus`, its New Window launches it with no argument, and its Start
Server runs `start-app.ps1 -ServerOnly`. Its Stop
Server and Restart Server launch the shell with `--server-stopped` or `--server-restarting` when a
window process is running in the session, and every window shows the overlay below.

### The Windows tray icon

`deploy/windows/shell/tray` holds the icon's C# source. It is a program of its own because Windows
names a program by its file, and an icon inside `powershell.exe` was Windows PowerShell in Startup
apps, in Task Manager, in the taskbar's list of icons, and on each notification.

- The file's description and product name are Tabularr, and the process carries the window's app
  ID, `com.tabularr.tabularr.shell`, which the Start menu's Tabularr shortcut declares. Its own
  shortcuts declare none, because a notification shows the name of the shortcut that does.
- Its menu follows the Windows app theme, dark on a dark desktop and light on a light one.
  `TrayTheme.cs` reads `SystemUsesLightTheme` under the user's `Themes\Personalize` key each time
  the menu opens, so a theme changed while the icon runs shows at the next click, and
  `TrayMenuThemeTest` draws the menu in both.
- It runs as the user who started it and asks for nothing. Service control that needs approval
  relaunches `powershell.exe` elevated, so the prompt names a program Windows can verify.
- In the Service shape it looks for the service's update request each time it looks at the
  machine, and `TrayUpdate.cs` checks the installer and offers it with a notification and an
  Install Update item in the menu. The person's click starts it through Windows' administrator
  prompt, because Windows brings that prompt to the front only for a program the person just used,
  as SECURITY.md "Updates from a service that is not an administrator" describes.
- `TrayState.cs` turns what is observed into the state shown, and asks the machine nothing.
  `TrayPendingStateTest` walks it. The machine is looked at on a thread of its own, every five
  seconds and after each click, so a server that does not answer holds up no menu. That thread alone
  reads the startup report. A request to the service manager goes on by itself after two seconds,
  because one for a service that does not answer takes a minute.
- An account that has nothing to control the server with gets no controls, and Exit asks it nothing.
  Exit in the middle of a restart closes the icon once the service is started again. What the menu
  was asked to do and could not is said in a dialog, but for a declined prompt.
- Every dialog of the icon, its questions, its messages, and the startup problem, is drawn by
  `TrayDialog.cs` in the shape of a Windows task dialog, with a heading, the text, and a strip of
  buttons. The dialog wraps the text itself, so no paragraph ends with one word alone on its last
  line, draws a line that starts with `- ` as an item of a list, and shows a line indented by four
  spaces, a path or a command, on a line of its own in a monospace font, with the text at least as
  wide as the widest such line, so the startup problem's program path stays whole. It stays light on
  a dark desktop, as Windows' own message boxes do.
- Libraries come from System32 and the framework's folders, and its icons are compiled in. It starts
  the shell and `start-app.ps1` from the program folder, which only an administrator may change, and
  `powershell.exe` by its full path.
- From the data root it reads `config.json` and the startup report, up to a limit and without keeping
  anybody from replacing them, and it takes what `/api/health` answers up to a limit. Its one write
  is the power intent. It makes no data root, and writes through no file that is there already.
- The event `Global\TabularrTrayIconExit-<process id>` closes it. Its user and administrators may
  set the event, and one that was there before is ignored. `Stop-TabularrTrayIcons` in
  `deploy/windows/stop-install-processes.ps1` sets it for the icons of every session, waits five
  seconds, and ends an icon that stays. Setup runs its own copy before an update, the uninstaller runs
  `stop-tray.ps1`, and the process sweep runs it on every pass.
- Setup's copy writes the session and the account of each icon it closes, and once the install
  finished, `deploy/windows/start-tray-again.ps1` starts each again in that person's session, where
  the person kept the icon, through a one-time scheduled task of the account that opens the icon's
  Startup shortcut and that the script removes. That is what brings the icons back after a Setup in
  session 0, which the Windows service on Local System runs for its own update and a management tool
  runs for a silent install, and after any Setup for the other people signed in. Setup's own session
  is left to its finish page and to the update Tabularr started there, which start the icon
  themselves.
- `--port=N` and `--data-dir=PATH` point it at another server, and `--log` writes its states to the
  console it was started from. Every shortcut starts it without one.

### The window after an update on Windows

Setup ends every open window before it replaces the files, because the window holds one of them, and
the finish page that offers to open Tabularr is skipped in the silent run of an update from the app.
So Setup opens the windows again itself, for each person who had one open.

- Setup's first sweep, `stop-install-processes.ps1` with `-WindowList`, writes the session and the
  account of each open window before anything ends it, and its last sweep adds a window opened since.
  One process holds all windows of a person, so the list has one line for each person.
- At Setup's end, `OpenWindowsAgain()` in `tabularr.iss` runs `deploy/windows/open-windows-again.ps1`.
  It writes a shortcut that passes `--after-update=window` into the program folder, opens it in the
  session of each account through a one-time task, as `person-task.ps1` does for the tray icon, and
  removes the shortcut. The person's own desktop starts the window, so it never runs elevated. A person
  who signed out since is passed over, because Windows runs no task of theirs and waiting for one would
  keep the others waiting, and `start-tray-again.ps1` does the same for the tray icons.
- Where Setup runs in the person's own session, as `start-update.ps1` and the tray icon start it, it gets
  `/SILENT /NOCANCEL` and shows a small window with its progress, from before it stops Tabularr until the
  windows are open again. `ShowProgressWithoutTheKeyboard()` shows it earlier than Inno Setup would, with no
  button, and `RaiseWithoutTheKeyboard()` puts it in front of a maximized program without the focus. Windows
  still gives the new window the keyboard for an instant, so `GiveTheKeyboardBack()` hands it to the program
  the person types in. Inno Setup hides the window after its last step, so the windows are opened within that
  step. A service on Local System starts Setup in session 0, where nobody could see a window, so it keeps
  `/VERYSILENT`.
- The Server answers by then. Where it did not start, or Setup stopped halfway, the window opens too
  and says why. A Setup a person clicked through leaves its own session to the finish page.
- Each window comes back on its page. `desktop/src/open_windows.rs` keeps the page of every open window
  in `.open-windows.json` beside `.window-state.json`, from WebView2's `SourceChanged`, which it raises
  for a page load and for an address a page gives itself. The path is kept without the port, and a path
  that leads away from the Server is not opened. The file goes when the last window closes, and a
  window with `--port=N` writes none. A version that kept no such file gives one window on the first
  page.
- The window opens above the other windows and takes no keyboard focus from the one a person types in,
  because the update ends at a moment nobody chose. The window state plugin shows and focuses each window
  whose visibility it keeps, so after an update it is not asked to keep that.
- Each window comes back where it stood, as "Where a window stood" below says.

### Where a window stood

`tauri-plugin-window-state` keeps each window's size, place, and whether it is maximized, and writes them to
`.window-state.json` only when the process ends by itself. Setup, a loss of power, and a system that ends the
window give it no such end, so `desktop/src/window_place.rs` asks the plugin to write once no window has moved
or changed its size for 0.7 seconds, on every system. On Windows the scale of each size is written in the same
step, see `window_scale.rs`, so the two files agree. The plugin writes its file in place, and a file cut short
reads as none, so a whole copy stands beside it as `.window-state.kept.json`, which the next start puts back
when the file does not read. A window minimized at its end opens as a window a person can see.

### Service control

In the Service shape the tray's Start Server, Stop Server, and Restart Server, the Start menu
shortcut, and a window's Start control the service from the user's own process. The user who
installed Tabularr sees no UAC prompt.

- Setup grants one account start, stop, and query on the `tabularr` service. It is the user
  signed in to the session Setup runs in, the person at the keyboard. An administrator who
  approves Setup's prompt for a standard user is not that person and gets no grant.
  `/LOGONUSER=DOMAIN\user` on setup.exe names another account.
- The grant is the ACE `(A;;CCLCSWRPWPLO;;;<SID>)`: query the configuration and the status,
  list dependents, start, stop, and interrogate. It never holds `DC`, the right to change the
  service's configuration. The configuration names the program and the account, so that right
  would let the user point it at a program of their own and run it as SYSTEM. `Add-ServiceAce` in
  `deploy/windows/service-account.ps1` refuses it.
- Every other account on the machine keeps what it had. The service manager refuses its
  start or stop, and the tray, `start-app.ps1`, and the window then relaunch elevated, so that
  account sees the UAC prompt. `deploy/windows/service-control.ps1` tells a refusal from any
  other failure.
- A start reads the service's state first, in the window and in `service-control.ps1`, so a
  service that runs raises no prompt, such as one that waits for a port another program holds.
- The Start menu and the tray find the Service shape for an account that may not read the service,
  as `shape.rs` does. `Test-TabularrServiceRegistered` in `deploy/windows/app-port.ps1` asks the
  service manager, whose refusal means a service that exists while its registry key does. The tray
  then reads the port for the state, and says that the port is unknown where it is a guess that
  nothing answers on. A start asks for approval as for any account without the grant.
- A window whose account may not read the state asks for no approval. It says so at once and
  names the address to open in a browser, because it shows only a Server the service manager
  names. With the address a guess that nothing listens on, it says that the account cannot see the
  port. `shape.rs` still finds the Service shape there, because Windows refuses the read only of
  a service that exists.
- The grants last as long as the service. An update registers the service again, and
  `install-service.ps1` reads the grants from the old registration and writes them onto the
  new one. The in-app updater runs Setup as SYSTEM with nobody signed in, so it names no one,
  and the carried grants keep the tray working. A re-run by another person adds that person.
- Switching to the Desktop shape and uninstalling both delete the service, and its grants go
  with its security descriptor.
- `sc.exe sdshow tabularr` lists them.

The tray's Stop Server returns once the service manager has the stop. Its Restart Server is
that stop, followed by a start once the service reports Stopped, within two minutes, because
Windows ends a service that does not answer its stop after one. Either way
the icon repaints as soon as the service reports Stopped, and a stop then offers Start Server
at once. The icon holds a restart on stopping for fifteen seconds, the Desktop shape's drain.

### When the Server goes away

A window over a Server that has gone covers its page with the power overlay the system menu's
Restart and Shut Down use, in `web/assets/js/app/system-menu.js`.

| What happened | The overlay |
|---|---|
| The tray's Stop Server | Stopping, then not running, with Start and Close |
| The tray's Restart Server | Restarting, then the page reloads into the new Server |
| Restart in another window's system menu, or a database restore that restarts the app | Restarting, then the page reloads into the new Server |
| The Server stopped answering on its own, such as a crash or a stop from outside the app | Not running, with Start and Close |

- `watch_the_server` in `main.rs` checks the port once a second with a TCP connect, which
  costs the Server no request, and asks the system who holds that connection, as the start
  check does. A full `/api/health` answer from the Server arms it. Two checks in a row that
  find the port closed, or held by another program, send `shell://server-gone` to every
  window, and the Server's next answer sends `shell://server-back`, which reloads a page
  showing the overlay.
- In the window the restart overlay reloads only on `shell://server-back`, never on a health
  answer the page fetched, because any program that took the port can give one. The watcher
  follows a restart from the moment it hears `shell://server-restarting`, and says the Server
  is back once its judged answer names another launch than the one that served the asking
  page, or once the port was lost first. After two minutes the overlay says it is still
  waiting. A browser tab keeps its own health poll, since it holds no shell command.
- An overlay already on screen keeps its own words, so the watcher's report during the
  menu's restart, or during the tray's stop, changes nothing.
- A page that asks for a restart broadcasts `shell://server-restarting` with its window's
  label and its `data-launch-id`, through `notifyHostOfRestart` in `desktop-shell.js`. The other windows see only the
  port close, and without it they showed Not running, with Start, over a restart already under
  way. The window that sent it ignores its own copy.
- Start runs `start_the_server`, the launch's own start, and the page shows its progress and
  the reason it gave up. Close closes the window without asking the quit question.
- A stop, a restart, or a Server gone detaches the page from the Mercure stream. Caddy waits
  out its shutdown grace for open connections, so a window still subscribed would hold every
  tray stop to the full five seconds, and a page that stays subscribed keeps asking whatever
  holds the port.
- In the app's own title bar mode the overlay would cover Minimize, Maximize, and Close, so it
  carries a copy of them. `desktop-window.js` answers both, and the bar over the overlay moves the
  window.
- The keys that reload the page are held while the overlay is up, because a reload over a
  missing Server lands on the webview's error page, which has no way back.
- A page that loads none of the app's scripts, such as the claim page, the sign-in page, or a
  plain error response, gets the overlay from the shell. `server_overlay.rs` evaluates
  `server_overlay.js` in it once it has loaded, so nothing more is served to a visitor who has not
  signed in. The page under it is inert, and once the Server is back the overlay asks for the
  page's address again with a GET, because the page may have answered a POST.
- A navigation to the Server's own origin, a reload or a redirect included, asks the system
  who holds the port first, through `navigation_for` in `main.rs`. While the Server does not
  hold it, the navigation is not made and the page stays as it is. The watcher learns of a
  lost Server up to a second late, and a reload in that second would otherwise load what
  another program serves on the port, as the Server's origin with the shell's commands. The
  window is sent `shell://server-gone` at once, so a press that loads nothing says why, and the
  watcher takes the loss up so `shell://server-back` follows.
- A `--port=N` window gets the same overlay over its own server, and its Start says that this
  window does not start a developer's server.
- On Linux the overlay's Start asks polkit, as the splash's Start Server does. The tray's Stop
  Server sends `shell://server-stopped` once, when the watcher sees the port close or when
  `systemctl stop` returns, whichever comes first. systemd closes the port as the stop begins
  and returns seconds later, once the Server has drained, so the overlay reads Stopping and
  then not running, and the watcher sends no `shell://server-gone` for it.
- A package upgrade restarts the Linux service with `try-restart`, and the port can be closed
  for less than the second between two connects. So the Linux watcher also reads `launch` from
  `/api/health` every 10 s and after any refused connect. A different launch sends
  `shell://server-relaunched` with the new ID, and a page whose `data-launch-id` differs reloads
  unless an overlay is up. When the upgrade replaced the window's own binary, a notification
  says to close every window, because the process keeps running the old file.
- A process that is its tray icon alone restarts into the replaced binary. The watcher checks
  `/proc/self/exe` every 10 s while no window is open, and a last close that keeps the tray
  checks it too. The process replaces its image with `sh -c 'sleep 1; exec "$0" "$1"'`, the
  binary's path and `--tray`, so the bus has released the tray icon and the single-instance name
  before the new file asks for them, and the PID and its systemd scope stay the same.

## Windows

Every launch opens a new window, in the process that is already running: one from the Start
menu, the desktop icon, Shift+click on the taskbar button, and New Window in the tray icon's menu
or in the menu a right-click on the taskbar button opens. That is Windows' convention for a
program with several windows, which Chrome, Edge, and File Explorer follow, and a plain click on
the taskbar button only switches to the open window, which Windows does without starting the
program. The tray's Open passes `--focus`, which brings the open window forward, restoring it if
it is minimized, and opens a window only when none is open, because Open is the way back to a
window closed to the tray. Linux and macOS bring the open window forward at every later launch,
as their docks and app menus do, and `what_a_later_launch_asks` in `main.rs` reads a launch for
both. One process is required, because the process owns the close contract and two processes
would each believe they held the last window.

One process shows one server, so a later launch with `--port=N` for another port still opens its
window on the running process's server, and that window shows the dialog Tabularr Kept Its Port,
which names the port kept and the one asked for, and says to close every Tabularr window and then
open Tabularr again with `--port=N`. On Linux and macOS the dialog says to quit Tabularr from its
icon in the tray or the menu bar instead.

A later launch reaches the running process through `tauri-plugin-single-instance`, a named mutex
and a hidden window that receives `WM_COPYDATA`. The plugin is a copy of 2.5.5, its newest
release for Tauri 2, in `desktop/crates/tauri-plugin-single-instance`, which `[patch.crates-io]` in
`desktop/Cargo.toml` puts in place of the published one, because the published one waits only 1 s
for the running process's hidden window, so a launch that found the mutex before the running
process had made that window exits with its arguments lost, and because it sends the arguments
split at NUL under the message tag 1543, which Tabularr's own builds use for fields with their
lengths, so a window and a later launch of two builds would misread each other. The copy sends the
working folder and each argument with its length under that tag, refuses a message whose lengths
do not match its bytes or whose text is not UTF-8, reads the "|"-joined text of tag
1542 that older builds send, and has a later launch wait up to 10 s for the hidden window, becoming
the first instance itself if the running process ends meanwhile. Its own tests send an argument
that holds `|`, an empty argument, and one in another script, refuse a message cut short, and read
an older build's joined text, and `DesktopTauriReleaseTest` holds the copy to the release the
lockfile resolves, and the lockfile to a Tauri no older than the copy needs.

- The window process takes the app ID `com.tabularr.tabularr.shell`, which the Start menu
  shortcut declares, before its first window opens, so a window opened from the desktop icon
  shares the taskbar button of one opened from the Start menu. It then writes the taskbar
  button's jump list, whose one task, New Window, starts the shell with no argument. Windows
  keeps the list under that ID, so a pinned button shows it while Tabularr is closed.

- New windows take the lowest free label, `win-2` and up, so a reopened slot gets back the
  geometry `tauri-plugin-window-state` saved for it. A slot used for the first time opens
  centered.
- Ctrl+N opens a window through `new_window`. The handler takes the key from the webview,
  which would otherwise open a chromeless window at the page's URL, and ignores key repeat.
- A link to this machine's app opens in another window, and any other link goes to the
  default browser. The app is the Server's own port on `127.0.0.1` alone, so a connection's
  local Web URL, such as Sonarr on `localhost:8989`, opens in the browser too, and so does
  `localhost` on the Server's own port. `target="_blank"` and
  `window.open()` reach `on_new_window`, which builds the window from a thread rather than
  inside WebView2's callback.
- The shell's bundled pages are `http://tauri.localhost/` on Windows, with no port, and
  `tauri://localhost/` elsewhere. WebView2 sends `tauri.localhost` with a port to another
  program on this computer, and Tauri would grant that page the bundled pages' commands, so
  such a link goes to the browser.
- The window hands the OS opener only `http`, `https`, and `mailto` links. A link with any
  other scheme, such as `ms-settings:` or a scheme another program registered, opens nothing.
- A sign-in on another site that comes back to Tabularr, such as Sign In with Plex in the
  connection dialog, opens its page in the default browser through the `open_in_browser`
  command, because the page learns the address from the Server after the click, and the macOS
  and Linux webviews open no window a page asks for then. The command takes only an `http` or
  `https` page of another computer: a page of Tabularr, a loopback or unspecified address in any
  spelling, and `localhost` and the names under it are refused, because a service on this
  computer answers the browser with the person's own sessions there. The sign-in sends the site
  no return address, so the site keeps its own page open in that browser after the approval,
  and the dialog finishes the sign-in when the person comes back to the window, and
  its Continue button stays for a sign-in the account has not approved yet. That page says only
  that the sign-in succeeded and never names Tabularr, so before the browser opens the dialog's
  Account row, the line under a Plex that Setup found, and the dialog's status line name the
  site that `ConnectionSignIn::approvalSite()` gives and say to come back to the window once it
  says that the person signed in. A browser tab shows none of these, because there the page
  returns to Tabularr by itself. A window older than
  the command opens the page with `window.open()`, which `on_new_window` sends to the browser.
- `session_end.rs` chains a procedure onto every window and keeps one previous procedure per
  window handle, dropping each on `WM_NCDESTROY`. A single stored procedure would forward one
  window's messages to another window's handler.
- A Linux window takes its page's title through `on_document_title_changed`, so two windows on
  two pages read apart in the task manager rather than as "Tabularr" and "Tabularr <2>". Windows
  windows keep the app's name.

## Closing

Closing a window stops nothing by default. The Server keeps serving scans, schedules, and
watchers, and the tray icon is the way back.

| Case | Result |
|---|---|
| It is not the last window | The window closes. |
| The shape is not Desktop | The window closes and the Server is not touched. |
| Desktop shape, Keep Running in the Tray on | The window closes. A notification says Tabularr is still running in the background, unless Show the Still-Running Notification is off, and the tray icon starts. |
| Desktop shape, Keep Running in the Tray off | The quit contract below runs. |
| Linux, the last window, with a tray icon and Keep in the Tray on | The window closes and the process stays as its tray icon. A notification says so, unless Show the Still-in-the-Tray Notification is off. |
| Linux, the last window otherwise | The window closes and the process ends. The Server keeps running. |
| Windows is signing out or shutting down | The window closes without asking anything. |

The notification's Don't Show Again button turns it off, as the setting does. The process that
raised it has exited by then, so the button is a protocol activation of
`tabularr-shell:still-running-notice-off`, a scheme the installer registers to the shell.
Windows starts the shell with that URI, the shell writes the setting, tells any open window, and
exits without opening one. It accepts no other URI in the scheme. A foreground button would
need a running process or a registered COM activator, and the toast itself needs only the
AppUserModelID the Start-menu shortcut declares.

The quit contract asks the page, because the session cookie and CSRF token live in the
webview and no credential crosses into Rust.

1. The shell cancels the close and sends `shell://quit-requested` to that window.
2. The page posts `/ui/system/power/quit`, which is authenticated and never public.
3. With nothing running, the app writes the shutdown power intent. The shell says
   "Stopping", waits until the port goes silent, and closes every window.
4. With a task running, the app names it, and the page asks what to do in the app's own
   dialog. Quit Anyway posts again with `force=1`. Keep Running closes the window and leaves
   the Server and its task running. Cancel keeps the window open. Keep Running is the focused
   button, so Enter never interrupts a task, and Escape cancels.
5. With the app unreachable, keeping it running is the default, and Escape keeps the window open.
   Stopping it anyway makes the
   shell write `<data root>/runtime/power-intent` itself, and the supervisor drains the server.

The page draws the busy question because it has just answered the quit request.

1. The shell brings the window forward, restoring it when minimized, and sends
   `shell://quit-busy` with an ID and the running tasks.
2. The page shows the dialog and invokes `quit_busy_reply` with `shown` at once, then with
   `quit`, `keep`, or `cancel` once the person chooses. `unavailable` means it could not draw it.
3. The shell asks with its native three-button dialog instead when the event does not reach
   the page, when `shown` does not arrive within `BUSY_SHOWN_TIMEOUT` (4 seconds), when the
   page reports `unavailable`, or when the window starts loading a page. It then sends
   `shell://quit-busy-closed`, so a dialog the page draws late comes down. Its first button is
   Keep Running, because Windows, macOS, and GTK each give Enter to the first one.
4. Once the page has said `shown`, the shell waits for the choice without a bound, because a
   person is deciding. Closing the window again asks the page again, and a page that does not
   answer within the same bound hands the question to the native dialog. No window waits on a
   page that is wedged or gone.

A reply carries its question's ID, so a late reply to an earlier close is dropped. The server
unreachable question and the tray's confirmations stay native, because there is no page behind
them.

The wait in step 3 keeps a quick relaunch from finding the port answering and attaching to a
server that is about to stop. It is bounded, so a window is never left unclosable. The shell
never force-kills the Server. `schtasks /End` returns the task to Ready while FrankenPHP keeps
serving, so stops go through the power intent alone.

A job that starts between the running-task check and the drain is not covered, the same window
the update apply leaves.

`session_end.rs` watches for `WM_QUERYENDSESSION` and clears the flag on a canceling
`WM_ENDSESSION`. Canceling a close during sign-out would put the app on the screen of apps
blocking sign-out, and nobody is there to answer the dialog. The Server is a task in the user's
session, so sign-out ends it, and an interrupted job is reconciled on the next start. Linux has
no such veto, so the flag is always false there.

## The Desktop app's settings

Settings → Desktop holds the knobs that belong to this computer and this user rather than to
the Server. They are not in `SettingsRegistry`, because an `app_settings` row would follow the
Server, and closing a window on one machine would change what closing a window does on
another. A key belongs here only when it is per-machine, client-only, and meaningless to a
browser.

| Setting | Stored | Default |
|---|---|---|
| Keep Running When I Close the Window, `keep_in_tray` | `desktop-settings.json` | on |
| Show the Still-Running Notification, `still_running_notice` | `desktop-settings.json` | on |
| Title Bar, `title_bar` | `desktop-settings.json`, `app` or `system` | `app` |
| Your Apps, `user_apps` | `desktop-settings.json`, a list of name/program pairs | empty |
| Start the Server When I Sign In | The presence of `Tabularr Server.lnk` in the user's Startup folder, not switched off in Windows | written by a Desktop install |
| Open the Window and Tray Icon When I Sign In, in the Service shape | The presence of `Tabularr.lnk` in the user's Startup folder, not switched off in Windows | off |

- The file is `%APPDATA%\Tabularr\desktop-settings.json` on Windows and
  `$XDG_CONFIG_HOME/tabularr/desktop-settings.json` elsewhere. It carries `schema` 6, and a
  missing or corrupt file reads as the defaults.
- Start at sign-in is answered by looking for the shortcut. A stored copy would go stale when
  the user deletes the shortcut, an uninstall removes it, or a profile roams. Save returns the
  state the shell read back, so a failed write shows as off.
- The shortcut runs `start-app.ps1 -ServerOnly -Quiet` through `TabularrRun.exe`, which starts
  the Server and opens no window. `post-install.ps1` writes it for the interactive user with
  `deploy/windows/startup-shortcut.ps1`, because the installer runs as the administrator who
  approved the prompt. That script writes and reads a shortcut through the shell's Unicode
  `IShellLinkW` interface, because the `WScript.Shell` shortcut object refuses a target, and
  turns letters in the arguments into question marks, when a letter of the program folder is one
  the code page Windows uses for programs cannot write, such as a Cyrillic letter on an English
  Windows.
- In the Service shape the Server starts with Windows, so the sign-in switch is the one Window
  switch that applies, under the label in `data-service-label`. Its shortcut, `Tabularr.lnk`,
  runs `TabularrShell.exe --tray`, which on Windows opens the window and starts the tray icon,
  and only the app writes it. It has its own name because Setup deletes `Tabularr Server.lnk`
  when a machine moves to the service. Reset Defaults turns it off.
- `install-service.ps1 -Uninstall` removes `Tabularr.lnk`, and `install-logon-task.ps1 -Uninstall`
  removes `Tabularr Server.lnk`, from every profile whose shortcut opens this installation. Both
  run at uninstall and when Setup moves the machine to the other shape, and an upgrade keeps the
  Desktop shape's. Each removal clears Windows' own switch for that shortcut too, the value the
  next item names, so a reinstall starts where Setup's choice says. An upgrade keeps that switch.
- Only a signed-in account's registry is loaded, and Setup loads no other, so the switch of an
  account that is not signed in stays at an uninstall, and the log says so. A new Desktop install
  clears it for the account it writes the shortcut for, when that account is signed in by then,
  and turning the setting on in the app clears it for any account. An install for an account
  that is signed out both times leaves Windows skipping the shortcut.
- Task Manager and Settings, Apps, Startup switch a shortcut off and leave the file, in a value
  under its name in `HKCU\Software\Microsoft\Windows\CurrentVersion\Explorer\StartupApproved\StartupFolder`
  whose first byte is then odd. Windows skips that shortcut at sign-in, so the setting reads as
  off, and turning it on removes the value.
- Every tray menu offers the sign-in switch as a check item in the label the page shows:
  Start the Server When I Sign In or Open the Window and Tray Icon When I Sign In on Windows,
  Start in the Tray When I Sign In on Linux and Open in the Menu Bar When I Sign In on macOS.
  The Windows icon reads the check from the Startup folder and Windows' switch each time its menu
  opens and at every refresh, and a click runs `TabularrShell.exe --start-at-sign-in=on` or `=off`. That process
  writes the shortcut, shows a dialog when it cannot, opens no window, and hands the launch to
  a running app, whose windows reread their settings. The Linux and macOS icons write the
  setting in their own process and tell every window. Save on the page checks the item at once.
- The window process looks at the shortcuts, the autostart entry, or the agent every second, and
  a change made outside the app, in Explorer or the desktop's own autostart settings, reaches
  every window and the Linux and macOS check item. On Windows it looks at both shapes'
  shortcuts and Windows' switch on each, because asking the shape costs a process spawn.
- On Linux the three Window switches are about the window's tray icon, and the page swaps in
  their Linux labels from each element's `data-linux`. Keep in the Tray keeps the process after
  the last window closes, the notification says so, and Start in the Tray When I Sign In is the
  presence of `com.tabularr.tabularr.desktop` in `$XDG_CONFIG_HOME/autostart/`, the app's own
  desktop entry, less its comments, with `Exec=tabularr-ui --tray` and `StartupNotify=false`.
  An entry with `Hidden=true` reads as off, which is how a desktop turns one off without
  deleting it. The package writes no entry and starts nothing at install, as Linux packages do.
  The first time the window opens on a desktop that shows its tray icon, it writes the entry,
  once, and records `sign_in_start_set` in its settings file, so a user who turns it off keeps
  it off. An entry already there, on or off, is left as it is. Reset Defaults turns it on. The
  switches apply only where the window shows its tray icon. Stock GNOME shows none, so they stay
  disabled there, nothing is written, and closing the last window quits.
- The page hides nothing. A setting that does not apply stays on the page, disabled, under a
  callout that says why, and the settings sidebar shows the Desktop entry in a browser tab too.
- Outside the Desktop shape on Windows the two closing switches are disabled, because the close
  path asks whether this process owns the Server before it reads them, and with no Server
  installed the sign-in switch is disabled too. The Window section's callout says the Server
  runs as a service, or that none is installed, and on Windows names the Setup choice that makes
  them apply.
- A browser tab shows every section of this computer with its controls disabled at the defaults,
  because a browser cannot know any machine's values. The callout above them says the settings
  are changed in the Desktop app on each computer. Each section's tag and rail heading read
  Desktop app only in a browser and This computer in the shell, and Default Apps reads Every
  computer in both.
- In the shell those sections show a loading line until `get_shell_settings` answers, and Default
  Apps does not wait for it. A shell that could not be read puts a callout with Try Again above
  them, and Your Apps says so in its list.
- A Mac's stored title bar is not an edit. The page shows System there and takes that for the
  saved value, so Save and Reset Defaults stay disabled until something changes.
- A `--port=N` window manages nothing. Every control is disabled under a callout that says so.
  It reads and writes a throwaway settings file under the temp folder, writes no shortcut, and
  refuses to write the power intent. Your Apps is the exception: it edits the apps in that
  throwaway file, so a developer's window can name a program and open a file with it.

## The title bar

The window draws its own title bar by default. The system's is hidden, and the top bar takes its
place with Minimize, Maximize, and Close at its right end. Title Bar on Settings → Desktop set to
System keeps the system's title bar instead, and Save applies the choice to every open window.

| Piece | Job |
|---|---|
| `title_bar::ask` | Runs in the page after every load and after a settings change, and reports whether the page carries `data-window-controls` |
| `title_bar_for_page` | Hides the system's title bar when the setting is `app` and the page draws one, and shows it otherwise |
| The layout's head script | Shows the window buttons in the first paint, from the mode the last page stored in `localStorage` under `tabularr.title-bar` |
| `desktop-window.js` | Wires the buttons, moves the window once a press on the bar's background travels 4 px, maximizes it on a double press, and follows the app's theme |

- A page that draws no title bar, such as the sign-in page or a plain error response, gets the
  system's back, so a window never loses its way to move or close.
- The bundled splash draws a strip of its own with the same marker, so a launch opens without
  the system's title bar.
- The move starts once the press travels, not on the press. A move started on the press hands
  the mouse to the window manager, which on X11 swallows the release, so a double click never
  reached the page.
- Only the bar's own background moves the window: the bar, the logo's spare width, the history
  group's gaps, and the actions group's gaps. A press on a control, the search field, or an open
  menu stays with it.
- Below 1520 px the bar's Staged, Tasks, and Settings buttons show their icons alone, with their
  names as a tooltip, because the window buttons and the history group take that room from the
  search field.
- The window's theme is the app theme's `color-scheme`, and Auto follows the system. The
  system's title bar matches the page in System mode, and the window's frame matches it in both.
- On Wayland the system's title bar is a GTK header bar tao builds inside an event box above its
  own child. The box takes every press, so `gtk_window.rs` puts it below. Measured with GTK 3.24
  on Fedora 44 and Debian 13 under GNOME, with a tablet and with a relative mouse: above, no press
  reached Minimize, Maximize, or Close, and below, every one did, and the bar still moved the
  window and maximized it on a double click. Buttons GTK builds later, as after a change of the
  window's state, land above the box, so the fault came and went.
- Snapping to a screen edge, Win+arrow keys, and Alt+F4 work with either title bar. The Windows
  11 Snap Layouts flyout on the Maximize button needs the system's.
- An open dialog's backdrop covers the top bar, so `desktop-window.js` puts a band in every
  `.modal-backdrop` it sees, rendered with a page, built by a script, or swapped in, and puts it
  back when a swap takes it away. The band covers the title bar, moves the window and maximizes
  it on a double press, and holds a copy of Minimize, Maximize, and Close in the same place, as
  the power overlay's bar does. Its negative z-index lays it under the dialog, so a dialog that
  reaches the top of a short window keeps its own buttons. The top bar's other buttons stay under
  the backdrop while the dialog is open. The copy is hidden from a screen reader and out of the
  Tab order, because the keyboard keeps the system's shortcuts.
- The help panel opens below the title bar while the page is the title bar, as a desktop app's
  side panels do, so the window buttons stay in reach while it is open.

## Downloads

A page downloads a file in three ways: a link with `download`, a `blob:` address that a page
builds from a response it fetched, such as Compare Episodes' Export Table as CSV and the
encrypted settings export, and a response the Server sends with `Content-Disposition:
attachment`, such as a task's Download CSV. Without a handler, WKWebView cancels every one, and
WebView2 and WebKitGTK write the file to the Downloads folder without asking. Every window hands
its downloads to `download::handle`.

- When a download starts, the file goes to a folder of its own under the system's temporary
  folder, `tabularr-downloads/<process>-<number>/`, under the name the page gave it. Each engine
  numbers a name already taken in the Downloads folder, as `name (1).csv`, and the number comes
  off when the name without it is the one already there.
- When it finishes, the system's Save dialog opens over the window with that name, in the folder
  chosen last in this run, or the Downloads folder before that. The file moves to the place
  chosen, and Cancel removes it. A move that fails says why and asks again. A move to another
  drive or file system copies the file beside the chosen one under a hidden name and renames it
  over the chosen one once whole, so a copy that fails partway, on a full disk or a drive taken
  away, leaves the chosen place as it was.
- The dialog offers the type the name ends in, such as CSV File, and a `.gz` name offers the
  type inside it, Compressed CSV File for `.csv.gz`. Windows hides a known type in the name
  field, so without it a name typed over the suggested one saved a file with no extension; with
  it, Windows and GTK add the extension to a name typed without one.
- The dialog comes after the download rather than before. The engines ask for a destination
  inside their own event callback, where a modal dialog would run a nested message loop, and wry
  gives the handler no way to answer later. A download from the Server on the loopback takes a
  moment, so the dialog follows the click closely.
- The finished event names only the address, and on macOS no path, so two downloads of one
  address are matched to their ends in the order they started.
- The first download of a run removes staged folders a day old that no download holds, which a
  window that closed or crashed before its dialog was answered left behind.
- WebKitGTK asks the navigation guard about a `blob:` link before it becomes a download, so the
  guard loads a blob of the Server's own origin, which never reaches the port. A blob of any
  other origin goes nowhere.
- On macOS, wry downloads a response only when WebKit cannot show its type, whatever its
  `Content-Disposition` says, so an attachment that is a CSV or JSON, followed by a link without
  `download` or by a navigation, would open in the window. `appkit::download_attachments` gives
  wry's navigation delegate a class made from wry's, which answers Download for a response whose
  `Content-Disposition` is attachment and asks wry about every other response, so a task's
  Download CSV and Download File in Settings Transfer reach the Save dialog as every other
  download does. A delegate of another class is left alone, so a wry release that changes its
  delegate keeps wry's own behavior until this is looked at again.

## Open, Open With and reveal

The row menu's Open, Open With, and Show in File Manager hand a file to the computer the person
is sitting at.

| Host | Open | Open With | Reveal |
|---|---|---|---|
| Windows shell | `ShellExecuteW` with the `open` verb | `SHOpenWithDialog` | `SHOpenFolderAndSelectItems` |
| Linux shell | `xdg-open`, else Open With's picker for a type no app handles or a file the desktop does not recognize | `org.freedesktop.portal.OpenURI.OpenFile` with `ask` set, else GTK's app chooser dialog | `org.freedesktop.FileManager1.ShowItems` over D-Bus, else the folder through `xdg-open` |
| macOS shell | `open`, else Open With's menu for a type no app opens | A menu at the pointer of the apps `NSWorkspace` lists for the file, the default first, and Other..., an open panel on `/Applications` | `open -R` |
| A browser tab on the same machine | A POST to `/ui/desktop/open`, which `DesktopOpenController` honors only for a browser on this computer by `LoopbackRelay::isOnThisComputer()`, never through a proxy outside Trusted Proxies or a relay `LoopbackRelay` spots, and only for a folder or a listed type | the same | the same, any file included |

The window's Open, Open With, and a named app open a folder or a file whose type is on the
server's list of video, audio, subtitle, image, and text types, and refuse every other file, one
with no extension included. A folder named like a macOS bundle or `name.{CLSID}` is a program and
is refused too. The name as given and the real name through any link must both pass.
`desktop/src/program_files.rs` mirrors `App\Library\Extensions\OpenableFiles` and
`ProgramFiles::BUNDLE_EXTENSIONS`, and `OpenableFilesTest` and `ProgramFilesTest` fail when the
lists differ. Reveal takes any file, as the server's does.

On Linux the server's opener works only inside a desktop session, which is a desktop xdg-utils
names or a display. Outside one, as for the Server under systemd, nothing it starts can show, so
`DesktopOpener::canShow()` keeps the three rows out of every page and a Default Apps rule falls back
to its browser choice. A request that still reaches the route, from a page loaded earlier, gets
`DesktopOpener::NO_SESSION`, whatever the action and the file's type.

Inside a session the server's only picker is `mimeopen -a`, which asks in a terminal the server
does not have. Where it would be the one to run, for Open With and for a file the desktop does not
recognize, the answer is `DesktopOpener::NO_TERMINAL` and nothing starts. Where `mimeopen` is not
installed, Open With opens the file in its default app, and a file the desktop does not recognize
is refused.

On Linux, Open and Open With then ask `xdg-mime query filetype`, then `mimetype` when it names
none, and refuse a type outside the lists in `App\Core\Process\DesktopFileTypes`, as the server's
opener does, because `xdg-open` picks the program by that type. `file` is never asked inside a
session, because it reads rules of its own and the desktop's opener does not. Inside a session, a
file the lookup types as unknown bytes, `application/octet-stream`, goes to Open With's picker
instead of the refusal, so the person names the program. A binary PGS `.sup` or `.pgs` and a
`.truehd` track are such files. The window always has a display, so it always counts as a session.
A file no lookup types at all is still refused, as on an Xfce desktop without the `gio` and
`mimetype` commands, and SAMI, TTML, and DFXP subtitles stay refused, because a browser runs their
markup. `DesktopFileTypesTest` and `XdgMimeTypeLookupTest` fail when the window's lists differ. A
named app is not asked, because the person chose the program.

Where no desktop has its own type reader, as on sway, i3, or Hyprland, xdg-utils types by
`mimetype` or `file`, which miss some media: a `.ts` can type as a Qt translation and a Kodi XML
`.nfo` as XML, both refused, while `.dts`, WavPack `.wv`, and some MP3s type as unknown bytes.
Those go to the picker.

Each command runs off the main thread, because a path on a dead network mount blocks the shell
call for the SMB timeout. Open (a double-click, and the first row of the file menu) does not
run one of these three on its own; it runs whatever the Default Apps rule list below resolves
to, which can be Open as well as one of the app's own views or a named program.

An app opened from a browser tab starts behind the browser, and its taskbar button flashes. The
Server starts it, and Windows lets only the program in front give another the foreground, which
the browser does not hand on. An app opened from the window comes to the front.

On Linux each of the three first opens the file as the signed-in user.

- The window hands the shell the server's own path and skips `path_mappings.client_mounts`.
  It runs on the server's machine, and those mounts describe another computer, so a `Z:` mount
  written for a Windows desktop would reach it as a path it refuses.

- A file the account cannot read gets a message naming the path and the missing read
  permission, or the folder missing its execute permission. The Server reads as `tabularr`, so
  it can list a row the window's account cannot open.
- Open shows Open With's picker when `xdg-open` fails and `xdg-mime query default` names no
  app for the file's type, as a double-click in Dolphin or Files does. Windows' `ShellExecuteW`
  shows its own picker in that case. `xdg-open` exits 4 for a missing app and for an app that
  failed, and only the missing app gets the picker.
- The portal shows the desktop's own picker over the window, and takes the file as a
  descriptor, so the call goes through GIO. Cancel closes it with no other picker.
- GTK's dialog runs when no portal answers. It lists its recommended apps from
  `mimeinfo.cache`, which a stock Debian 12 KDE Plasma lacks, so there every app is behind View
  All Applications.
- The reveal encodes every byte of the URI but the unreserved ones and `/`. A space, a `#`, and
  a `%` would name another path, and `dbus-send` splits an `array:` argument at a comma.
- `dbus-send` runs with `--print-reply`. Without it the exit code is 0 when nothing owns
  `org.freedesktop.FileManager1`, and the folder fallback never runs.

## Default apps

Settings → Desktop → Default Apps decides what opening a file does: a list of rules, by
extension group, first match wins, with an always-matching "Everything Else" rule last. Each
rule's choice is Preview, Edit Subtitles, Default App, Ask Each Time, or one of this
machine's own named programs.

| Piece | Job |
|---|---|
| `opening_rules` (`App\Config\SettingsRegistry`) | The rule list, stored on the Server |
| `OpeningRulesService`, `OpeningRulesController` | Reads, validates, and resolves the rules |
| `opening-rules-settings.php`, `OpeningRuleText` | The card: a line per rule that says what it does |
| `default-apps.js`, `opening-rule-dialog.js` | Move a rule, and add, edit, or delete one |
| `opening-rules.js` | Fetches `/ui/opening-rules` once per page load and resolves one extension |
| `preview-modals.js`'s `openMediaRow`, `context-menus.js`'s row-open items | Call the resolution instead of reading a fixed per-machine toggle |

- It is a Server setting, not a per-machine one like the rest of this page: the rules apply to
  a browser tab too, which has no shell to ask. Only Default App, Ask Each Time, and one of this
  machine's own apps are desktop-only, and a rule naming one of those also names a browser
  fallback (one of the two views, or none, which the page calls Download), which is what a browser
  tab resolves to.
- A rule keeps its group's name when the group is deleted on Settings → Scanning. It then claims
  nothing, its row says so, and every other rule stays as it was. `saveRules()` takes a group that
  does not exist only from the stored rule of the same ID, so such a rule never blocks a change to
  another one, and no other rule can name that group.
- A change answers with the whole card, and a refusal with JSON, so the card and the dialog keep
  what they show. Changes go out one at a time, each applied to the whole list. The card draws
  again after the last one, with focus on the same control. A refused move puts its row back.
- This machine's own apps are named here, not on the Server: a name and the program chosen in a
  file dialog, in `user_apps` in `desktop-settings.json`. The Server names an app only by this
  name and never learns the program, so it can tell a window to launch one but can never launch
  one itself. Two machines can point the same name at a different program.
- Settings → Desktop → Your Apps (`section-your-apps.php`, `your-apps.js`) adds, changes, and
  removes them, at once rather than through Save. Add App calls `pick_user_app_program` for
  the file dialog and then asks for the name in the app's confirm dialog. `add_user_app` takes
  only a program that dialog returned in this process, and each one only until an app holds it,
  so a page can name an app but never choose what it runs. Change Program calls
  `add_user_app` with the same name and a new program, which replaces it, so every rule naming
  it keeps working. Remove calls `remove_user_app`, and asks first when a rule on the page names
  the app. Renaming is not offered, because a rule addresses an app by its name.
- `list_user_apps` hands this machine's page each app's program and whether it is still on the
  computer, and the page shows both. The page sends the program nowhere. A program that has
  gone stays listed and marked until it is changed or removed, and `launch_user_app` refuses it
  with a message naming the path rather than the OS error.
- `add_user_app` and `remove_user_app` emit `user-apps-changed` with the new list to every
  window, each by its label. `desktop-shell.js`'s `onUserAppsChanged` hands it to
  `opening-rules.js`, `default-apps.js`, and `your-apps.js`, so a media table in another window
  opens with an app the moment it is added.
- A rule naming an app this computer lacks falls back to its browser choice, never silently.
  The Default Apps card and the rule dialog show a warning, and a double-click or the menu's Open
  shows a note naming the app and what opened instead (`missingAppNote`). A browser tab says
  nothing, since it has no apps of its own.
- Every command `main.rs` registers is in `build.rs`'s `COMMANDS` and granted as
  `allow-<command>` in `capabilities/default.json`, which
  `AppStartSurfaceDeploymentTest::testEveryRegisteredShellCommandIsDeclaredAndGranted` holds.
  A command missing from either is refused by Tauri's ACL at runtime, in the shell alone.
- `launch_user_app` runs `std::process::Command::new(program).arg(file).spawn()`, with no shell
  and the file's absolute path as the program's one argument, on Windows and Linux alike. It
  refuses a program or a script as the file, so a picked interpreter is never handed one. A
  picked macOS app is a bundle, not a single executable, so there it runs `open -a <bundle>
  <file>` instead, the same call `open_with()` makes for the OS picker's own app list. A bundle
  is a folder, so `settings::is_program` accepts a `.app` folder there. The macOS path is
  unverified on a real Mac.
- A fresh install's "Everything Else" rule is Preview, not Default App, so a library with no
  rules configured yet still opens every file somewhere.

## Drag out

A drag from the media table is a real OS drag carrying file paths, which a file manager, a
player, or an editor accepts as files. On Windows `drag_out.rs` builds the data object from
pidls through `SHCreateShellItemArrayFromIDLists` and `BindToHandler(BHID_DataObject)`, and
runs `DoDragDrop` with its own `IDropSource`.

- A left drag permits copy alone. A right drag permits copy, move, and link, so Explorer raises
  its menu, and a move reported back tells the user to run [Scan & Update](../site/content/manual/system-tasks/scan-update.md).
- Explorer reports Move here in the data object, not through `DoDragDrop`. It hands back
  `DROPEFFECT_NONE` and writes `DROPEFFECT_MOVE` into `Performed DropEffect` and
  `Logical Performed DropEffect`, so `outcome_of` reads all three. A right drop that reports
  no move is checked against the disk off the main thread, and a source the file system says
  is gone makes it a move.
- A drag that starts on an unselected row makes it the selection, through
  `selection-model.js`, at `dragstart` or when a right drag crosses its threshold. Changing the
  selection at mouse down would change what a plain click does.
- `rootsAmong()` in `selection-paths.js` drops every entry inside a dragged folder, so a folder
  drag carries the folder and not loose copies of its contents.
- Nothing in `drag_out.rs`, `drop_in.rs`, or `internal_drag.rs` may panic. Their code runs on
  the main thread across a C ABI frame, where a panic aborts the process whatever the panic
  strategy is. `AppStartSurfaceDeploymentTest` gates it.
- `tauri-plugin-drag` is not a dependency. It canonicalized every path and unwrapped a failure,
  and a drag of a file on a UNC share closed the window.

On Linux `drag_out.rs` starts a GTK drag from the window, offering `text/uri-list`. WebKitGTK's
own drag cannot carry a selection, because `DataTransfer` runs the page's `text/uri-list`
through a URL parser that drops the line breaks. WebKitGTK 2.50.6 sent three files as one URI.

- The paths are the server's own and skip `path_mappings.client_mounts`, for the reason Open
  gives.
- A left drag permits copy alone, as on Windows. There is no right drag, because WebKitGTK sends
  `contextmenu` on the press, and `desktop-drag.js` ends a pending right drag when the menu
  opens.
- The window opens each file before the drag starts and names a path the signed-in account
  cannot read, because a file manager reports that only after the drop.
- The window asks whether a mouse button is still held before it starts GTK's drag. GTK started
  after the release holds the pointer grab until Escape.

## Drop in

Files dropped from the file manager become an import, because only the shell can see their
paths. A browser's `drop` event carries a `File` without one.

The window is built with `disable_drag_drop_handler()`, because wry's handler swallows the
in-page HTML5 drags that the column builder, track ordering, and other builders use.
`drop_in.rs` puts the file drop back with both halves Windows needs: `SetAllowExternalDrop(false)`
on the WebView2 controller, and `RegisterDragDrop` on the webview's child windows, which is
where OLE hit-tests.

WebView2 makes its windows again while a page loads, so each page load registers the targets
again. The top-level window also holds a fallback target, which OLE reaches when the window under
the pointer holds none. Windows 11 gives a window an invisible resize border outside its frame,
which the page does not cover, so a drag from Explorer that crosses the window's side in small
steps meets the fallback there first and the page's target a moment later. The fallback takes the
drag as the others do. Over the window's own edge it says nothing, and over a window of the page
that holds no target it registers the targets on the children again. A focus change keeps them:
on a Windows 11 guest every drag after the window lost the focus to Explorer, was minimized, was
reloaded, or waited met the page's target. Each drag that enters a target of the page writes a
`[shell] drag-in:` line to the server log, a drag that met a window of the page without one says
so, and a registration that leaves the browser window without a target writes one too.

| Event | Payload |
|---|---|
| `shell://drag-enter` | `{x, y, paths}` |
| `shell://drag-over` | `{x, y, paths: []}` |
| `shell://drag-leave` | none |
| `shell://drag-drop` | `{x, y, paths}` |

The coordinates are physical client pixels, and the page divides by `devicePixelRatio`, which
carries the page zoom. `drop-import.js` highlights the folder row under the pointer, scrolls at
the table's edges, and asks Move or Copy before anything is written. Copy is the primary button
there, because a mistaken copy costs disk space and a mistaken move costs the user's files.
`AppStartSurfaceDeploymentTest` holds the event and field names on both sides.

On Linux Tauri's own drag-drop events stay on, and `drop_in.rs` relays them as the four events
above, so `drop-import.js` has one vocabulary.

| Measured on WebKitGTK 2.50.6, X11 | Result |
|---|---|
| In-page drag carrying `text/plain` with the handler on | `dragstart`, `dragover`, `drop`, and `dragend` all reach the page |
| In-page drag carrying `text/uri-list` with the handler on | `drop` does not reach the page. Tauri reports the drop instead. |
| Drag from Dolphin with the handler on | Enter with decoded paths, then Over for each move, then Drop |
| Drag from Dolphin with the handler off | The page's `drop` has an empty `text/uri-list` and no file |

- Tauri labels its point physical, but it is GTK's layout pixels. The relay multiplies by the
  window's scale factor, because the page divides by `devicePixelRatio`, which is 2 at
  `GDK_SCALE=2`.
- A drag holding any item that is not a local file leaves the page alone. wry strips `file://`
  and passes every other URI through, so a link dragged inside the page arrives as a relative
  path.

The Server imports under its own account, so `ImportPlanBuilder` refuses a source that account
cannot reach, with its path, before anything starts. It names the folder the account cannot
enter or the file it cannot read, and on a move the folder it cannot write in. A home folder
is `0700` on Debian 13, so this is the common case there.

A source still being written waits. `ImportLauncher` asks the file-in-use check about every
source before it queues the import, and when one is busy the job is queued to start after the
file leaves the two-minute window, so the toast says the import waits rather than that it is
copying. A run that still finds a busy file queues that file again, waiting longer each round
up to 30 minutes, and stops after six hours with a warning naming the files it left. A drop is
one launch, so without this a deferred file would never be imported.

## The drag between windows

A drag of the app's own rows carries a second format, `Tabularr.InternalDrag`, alongside
`CF_HDROP`. Explorer ignores it, and the drop target reads it, so a drop never has to guess
from paths whether files are already in the library.

- The payload is an opaque string the page builds and parses: the page's origin, the file row
  IDs, and the folder paths. The shell carries it and does not know its schema.
- The IDs feed the Move and Copy dialog's own endpoint, which keeps a file's history, artwork,
  and lineage. A folder row has no ID and keeps its stored path.
- A drop of rows from the same origin onto a folder asks Move or Copy, with Move primary. A
  mark from another origin is a different installation's media and imports.
- The page always sends `operation_mode`. A drop holding folders and loose files is two
  launches, one per mode, because one mixed request lands in files mode and flattens the
  folders. The server refuses a folder moved into its own subtree.
- The OLE reply stays copy, because the drag source reads move as "the files left the
  library" and would tell the user to scan.
- The format is read only up to the first NUL, because `GlobalSize` can report more than was
  written.

On Linux the mark is the private MIME type `application/x-tabularr-internal-drag`, on the drag
beside `text/uri-list`. Tauri's events carry paths alone, and WebKit requests only the types it
reads, so `drop_in.rs` asks for the mark on a drag's first motion. Its `drag-data-received`
handler keeps the reply for the drop and stops the signal there, because WebKit counts every
reply against its own requests. Each new drag clears the mark before asking, so a drop from
another program never carries an earlier drag's rows.

## The clipboard

Ctrl+C and Ctrl+X put `CF_HDROP` on the clipboard with "Preferred DropEffect", and Ctrl+V reads
files copied anywhere else and imports them into the folder in view. Without the second format
Explorer reads a cut as a copy. A paste asks the drop's question, with Move Here primary when the
clipboard says cut and Copy Here primary otherwise.

A cut that another program pastes queues a [Library Scan](../site/content/manual/system-tasks/library-scan.md)
of the folders its files left. The shell deletes nothing.

- A copy goes on as raw formats through `SetClipboardData`. A cut goes on through
  `OleSetClipboard` as the data object of `paste_witness.rs`, because a program that pastes
  reports back only to a live object.
- The page sends the server form of each path with the cut. A paster writing "Performed
  DropEffect", "Logical Performed DropEffect", or "Paste Succeeded", or anything replacing the
  clipboard, makes the shell check the sources on disk. `shell://cut-pasted` carries the gone
  ones to the window that cut them, or to another window when that one has closed.
- The page posts their parent folders to `/ui/libraries/scan-folders` with the `scan` preset,
  which is the scan the folder watcher queues. A scan of the gone path itself is refused, as
  [LIBRARY_SCAN_CONTRACT.md](LIBRARY_SCAN_CONTRACT.md#a-scope-directory-that-is-not-on-disk-is-refused-not-walked)
  says.
- The object belongs to a `paste-witness` thread, which pumps messages while the cut is on the
  clipboard. The app flushes it to plain formats at exit, so the cut still pastes after the app
  closes.
- A program that moves the files without reporting is noticed when the clipboard next changes.
  Until then, only Monitor for changes or a scan the user runs catches the move.

On Linux a file clipboard is three selection targets. A copy offers `text/uri-list` and
`x-special/gnome-copied-files`, whose first line is `copy`, and a cut says `cut` there and adds
`application/x-kde-cutselection` set to `1`, which is what Dolphin reads. Ctrl+V reads the GNOME
target first, then the URI list with Dolphin's mark, and keeps only local `file://` URIs.

- GTK serves the targets from a closure this process registers, and frees it when another
  program takes the clipboard. Nautilus and Dolphin take it once they paste a cut. The cut's
  `CutWatch` drops with the closure and checks the sources every 2 s for 30 s, then every 10 s
  for half an hour, because a move across file systems copies first. Each source that goes is
  sent once in `shell://cut-pasted`. Any later copy also takes the clipboard, so the disk is the
  verdict here too.
- Nothing flushes a cut at exit. KDE's Klipper keeps a file clipboard, cut mark included, when
  its owner exits, and stock GNOME keeps nothing.
- A file the signed-in user cannot read is refused with its path before the clipboard changes,
  as a drag is.

What Explorer reports, measured 2026-11-08 with the folder view Explorer windows host, and with
Explorer itself on Windows 11:

| Clipboard | Windows 10 22H2 | Windows 11 25H2 |
|---|---|---|
| Raw formats | Nothing, and the clipboard is left as it was | The same |
| An `OleSetClipboard` object | Both performed formats set to move, then "Paste Succeeded" set to 0, then the clipboard emptied | Both performed formats set to move, and the clipboard keeps the object |

Every report arrived after the sources were gone, on one volume and across volumes. Directory
Opus writes "Preferred DropEffect" back as soon as a cut appears, so a report is a reason to
look and the disk is the verdict.

## Linux

The `.deb` and the `.rpm` carry the window at `/opt/tabularr/desktop/tabularr-desktop`, and
WebKitGTK is a `Recommends`, so a headless server leaves it out.

- `deploy/linux/build-desktop.sh` compiles it in a `debian:12` container under Podman, and the
  build fails when the binary needs a glibc newer than 2.36. A build on a newer distribution
  does not start on Debian 12. The image, `deploy/linux/desktop-build.Containerfile`, installs
  Rust with the `rustup-init` of its own architecture from rustup's archive, and compares it with
  the SHA-256 the file pins for that architecture before it runs it, so a file that differs
  stops the build.
- The image installs the Rust version `desktop/rust-toolchain.toml` names, which
  `build-desktop.sh` reads and hands to it, and the build refuses a warning in Tabularr's own
  crate, because code that only Windows calls warns only there. Mark such code with
  `#[cfg_attr(not(any(windows, test)), allow(dead_code))]`, or `not(windows)` when no test calls
  it either. Dependencies keep their warnings.
- `tabularr-ui` opens the window when the binary is executable, `ldconfig -p` lists
  `libwebkit2gtk-4.1.so.0`, `DISPLAY` or `WAYLAND_DISPLAY` is set, and `TABULARR_URL` is
  unset. Otherwise it opens the default browser.
- The desktop entry sets `StartupWMClass=tabularr-desktop` to match the window.
- A later launch reaches the running process over the session bus, through the Linux part of the
  single-instance plugin, and hands it the launch's `XDG_ACTIVATION_TOKEN`, or its
  `DESKTOP_STARTUP_ID` on X11, which the plugin reads before GTK opens the display, because GTK
  clears both then. The running process raises the window with that token through
  `gtk_window_set_startup_id` and `gtk_window_present_with_time`, and on X11 with the time the
  startup ID carries, or with the X server's own time when a launch from a shell carries none,
  because KWin raises a window only for a request no older than the active window's last input,
  and otherwise marks its taskbar button. The bus method that carries the token is new, so a later
  launch that finds an older build running falls back to the method that carries none, which the
  running process still answers for an older later launch.
- Open, Open With, and reveal use the Linux commands in the table above. "Drag out", "Drop in",
  "The drag between windows", "The clipboard", and "The Desktop app's settings" each say what
  differs on Linux.
- Closing the window never asks the quit question there, because the window is a client of
  the unit. The busy question's dialog is the page's own, so WebKitGTK would draw it as
  WebView2 does, with the same native fallback.

The window draws its own tray icon through Tauri and `libayatana-appindicator3`, which the
`.deb` recommends as `libayatana-appindicator3-1`. The Windows build stays trayless.

- The icon is a StatusNotifierItem. KDE Plasma shows it, and GNOME shows it only with the
  AppIndicator extension. The window builds it only when `dlopen` finds the library and
  `org.kde.StatusNotifierWatcher` has an owner on the session bus, because Tauri panics on a
  missing library and an icon with no host is a process nobody can see. A `--port=N` window
  shows none.
- Its menu is the Server's state, Open Tabularr, New Window, Start Server, Stop Server, the
  Start in the Tray When I Sign In check item, and Quit. Open Tabularr brings the open window
  forward, as a second launch from the menu does, and New Window always opens another one.
  The state reads "Running on port N" or "Not running", and the icon is the Windows tray's
  running or stopped frame, from `desktop/icons/tray/`. Start Server is enabled while the Server
  is down and Stop Server while it answers.
- Stop Server asks first, in a GTK dialog whose default button is Cancel, so Enter stops nothing.
  The dialog plugin gives Enter to its first button. Quit closes every window and ends the
  process, and the Server keeps running.
- `--tray`, which the autostart entry passes through `tabularr-ui`, starts the process with the
  icon and no window. It waits up to 20 s for a tray host, because Plasma starts its panel beside
  the autostart entries, and opens a window instead when none appears. A second launch with
  `--tray` does nothing. `tabularr-ui --tray` on a machine that cannot show the window exits
  without opening a browser.

Start Server and Stop Server, in the tray, on the splash, and on the not-running overlay, run
`pkexec /opt/tabularr/desktop/tabularr-service start` or `stop`.

- The helper takes those two words and nothing else, and runs `systemctl` on
  `tabularr.service`. It is root's, at 0755.
- The polkit action `com.tabularr.tabularr.manage-service` names the helper in
  `org.freedesktop.policykit.exec.path`, so pkexec authorizes it under that action. It asks
  for an administrator's password, and keeps the answer for five minutes for the window process
  that gave it, so a newly opened window asks again.
  The package installs it at `/usr/share/polkit-1/actions/`, and a headless server without
  polkit carries the file unread.
- `pkexec` exits 126 when the person closes the password dialog, which the window treats as an
  answer and says nothing about, and 127 when polkit refuses or no agent can ask, which the
  window reports with the terminal command. A failure from `systemctl` reaches the page in its
  own words.
- `pkexec` is a `Recommends`, and polkit a weak dependency of the `.rpm`. Without it, the
  helper or the action, the window names `sudo systemctl start tabularr` as it did before.

On the claim page the window has a button, Enter the Claim Code, in `claim.rs` and
`claim_button.js`. It runs `pkexec --disable-internal-agent /opt/tabularr/desktop/tabularr-claim`
and enters what that prints.

- The helper takes no argument and reads no environment. Root asks systemd for the unit's main
  process, and reads nothing else. The process's environment, which names the data root, and the
  code's file are read as the `tabularr` account in a transient unit, through `systemd-run`. That
  account owns both, and could put a link, a pipe, or an endless file in the code's place, so a read
  as root would hand it any file on the machine, or hold the machine's memory. The unit is
  systemd's own child and ends within ten seconds. A child of the helper's would run in the desktop
  user's session, where the account's other processes could take it over.
- Only a whole claim code is printed. Exit 3 is an install with no code, and exit 4 a code that
  could not be read. The window asks the Server again before it says the install was claimed.
- The polkit action `com.tabularr.tabularr.claim` is its own, with `auth_admin` and no `_keep`. pkexec
  finds an action by the helper's path, so a helper shared with Start Server would read the code
  under the password kept for a start.
- The window asks only while the page in view is `/claim` on the Server's origin, and never in a
  `--port=N` window. It looks at its own address, and the page passes it nothing. It asks the
  Server first whether it still waits, so a claimed install costs nobody a password.
- The code goes from the helper's pipe to the claim's POST in the window's process. The page is
  told only how it went, the code has no printed form in the window, and it is on no command line
  and in no environment or file.
- It is sent only to a connection the `tabularr` account holds. The window shows a page that
  root's or its own account's program serves, and a container's published port is root's.
- A closed prompt is exit 126. A refusal, a wrong password given three times in KDE, and a KDE
  prompt that was closed are 127, and no agent is 127 with pkexec's own words, which the C locale
  keeps. pkexec's text agent is off, because it would ask in a terminal nobody looks at.
- A browser shows no button, and neither do the Windows and Mac windows.

Why the Linux Server is not up reaches the window through `/run/tabularr/startup-issue.txt`,
because the packages' data root is closed to the window's account.

- systemd makes `/run/tabularr` for the unit, as `RuntimeDirectory=`. Every account can read it,
  and only root and the service account can write it.
- `run-app.sh` writes the file while the Server waits for a port, between failed starts, after it
  has given up, and after a refusal. It removes the file once the Server listens and at a stop or
  a start, so a file that is there tells of now.
- It holds the port report and the supervisor's own sentences, which name the journal command for
  the rest. Output of the server or of provisioning never goes there, because it can quote a
  setting.
- The window reads at most 8 KB of a plain file. It follows no link and waits on no pipe.
- While `systemctl is-active` says the unit runs, the splash shows the reason without Start Server,
  because the Server is waiting or trying again by itself. The overlay's Start shows the reason
  then and asks for no password, because a start of a running unit changes nothing.

Task notifications reach the desktop over D-Bus, through `org.freedesktop.Notifications`. The
Linux page hands each finish to `notify_task`, which raises it once per job and only while no
window of the process has focus, so two windows do not raise one finish twice. The shell raises
it with notify-rust, naming the app Tabularr with the desktop entry and icon
`com.tabularr.tabularr`, because the notification plugin's command names the app after the
binary. The still-in-the-tray and updated notifications go the same way. A shell without the
command, such as the old binary after an upgrade, gets the plugin's command on the page's own
focus rule.
- The window acts as the signed-in user and the Server as `tabularr`, so a library both use
  needs a shared group. [SECURITY.md](SECURITY.md) covers it.

## macOS

`Tabularr.app` carries the window as `Contents/MacOS/Tabularr` and the Server's tarball as
`Contents/Resources/server`. [PACKAGING.md](PACKAGING.md) "The macOS app" covers the bundle and the
disk image.

- The window builds on a Mac, for `aarch64-apple-darwin`, because it links against the macOS
  SDK. A release's window is built on a Mac with Apple silicon by `.github/ci/runtime-build.sh
  macos-window`, on the project's Mac or GitHub's macOS runner, with the pinned compiler and no
  warning allowed in Tabularr's own crate, and
  `deploy/macos/assemble-app.sh` puts the bundle and the `.dmg` together on the build rig. On a
  Mac, `deploy/macos/build-app.sh` builds the window the same way, assembles the bundle, signs it
  ad hoc, and makes the `.dmg`. PACKAGING.md "The macOS app" has both routes.
- Every `target_os = "linux"` arm in `desktop/src` has a `target_os = "macos"` arm beside it.
  AppKit calls live in `appkit.rs` and run on the main thread.
- The data root is `~/Library/Application Support/Tabularr`, the agent's, or `TABULARR_DATA_DIR`. The
  port follows the Linux cascade. The window's own settings are
  `~/Library/Application Support/com.tabularr.tabularr.shell/desktop-settings.json`, beside the
  data root rather than in it.
- Launch Services may pass a `-psn_` argument, which the parser passes over.

The Server is the user's launchd agent, `launch_agent.rs`.

- The plist in `~/Library/LaunchAgents/` is the Desktop shape. An app that carries a Server
  counts as Desktop before it registers one, because its first start registers it.
- The Server never runs from inside the bundle. A Server running from `Tabularr.app` keeps
  Finder from replacing the app, which measured as error -36 and a half-copied bundle, because
  the agent outlives every window. The window copies `Contents/Resources/server` with `ditto`
  to `~/Library/Application Support/com.tabularr.tabularr.shell/server/<version>-<build>-<seal>`,
  after `codesign --verify --strict` of the bundle, through a `.partial` folder renamed into
  place. `<seal>` is a hash of the bundle's `_CodeSignature/CodeResources`, so two builds of one
  commit, which share a build number, never share a copy.
- On a nearly full disk `ditto` can leave files out and still succeed, so the window compares the
  copy's files and their sizes with the bundle's, and deletes a copy that is not whole. The
  splash then says at once that there is not enough space and offers Start Server, which copies
  again.
- The copy keeps every file's quarantine flag. launchd runs it, measured on macOS 27 with all
  5,208 files flagged, so the copy needs no Gatekeeper exception of its own.
- The copy's `run-app.sh` runs `frankenphp` from the Tabularr bundle it builds under the data
  root's `runtime/frankenphp/`, as Homebrew's does, because macOS names a bare binary by its
  file name and ties a folder answer to its path, and the copy's folder changes with every
  build. Every prompt then names Tabularr, and an app update keeps the answers for the
  Desktop, Documents, and Downloads folders. See PACKAGING.md's supervisor rules.
- `tabularr-agent.sh` records the app that registered the agent, its folder and inode, in the
  copy's `app-location`, and the window writes it again when the same build opens from another
  folder, so Install Update replaces the app that was opened last. At each start `run-app.sh`
  follows the app when it is renamed or moved, and stays down and removes the server and sign-in
  agents and then the copy once it is in the Trash or deleted. An app put back from the Trash
  copies its server again.
- Every open, a replaced app found by the watcher and a start register the agent from that
  copy with `deploy/macos/tabularr-agent.sh install` when the copy or the plist naming it is
  missing, which a first open and a new build both are. The script waits, polling once a
  second for up to 50 s, until launchd lets go of the old agent, because a bootstrap before
  that fails with status 5. A start then runs
  `launchctl kickstart gui/<uid>/com.tabularr.tabularr.server`, and `launchctl bootstrap` when
  launchd has not loaded it. Neither asks a password. The other builds' copies are removed once
  the agent has moved.
- `brew services` registers the same label from the Homebrew formula. An agent whose plist
  names a program outside the servers folder that still holds `deploy/run-app.sh` belongs to
  another install, and the window leaves it alone and shows its Server, as the Linux window shows
  the system service. Opening the app therefore never swaps a Homebrew Server for its own, which
  may be older than the data root's schema. `brew services stop tabularr` removes that plist, and
  the app's next open registers its own copy.
- An app opened from its mounted disk image, or from the random read-only copy macOS runs a
  downloaded app from until it is moved, copies nothing. Its splash says at once to quit Tabularr
  and drag it into the Applications folder, with no Start Server button, because waiting or
  asking again cannot change it.
- Stop Server asks first. Its first button is Keep Running, which Return presses, and Escape
  presses it too, so neither key stops anything. The question is an `NSAlert` of Tabularr's own,
  asked on the main thread after Tabularr comes to the front, because the menu bar icon's actions
  run while another app is in front. rfd and the dialog plugin show a question without a parent
  window through macOS's UserNotificationCenter process, which macOS 27 opened without the
  keyboard, so Return and Escape did nothing until it was clicked, and Tabularr cannot bring
  another process to the front. The dialog plugin also reports a dismissed dialog as its last
  button, which here would be Stop Server.
- Stop Server writes the power intent and waits up to 45 s for the port to close.
  `run-app.sh` unloads the agent and exits 0 for it, so the next start takes the bootstrap
  path and `brew services start` works too.

Closing the last window leaves the app in the Dock and its icon in the menu bar, as Mac apps do,
and the Server keeps serving. The close asks nothing and raises no notification. Clicking the
Dock icon with no window open opens one. Quit, from the app menu, Command-Q, the Dock, or the menu
bar icon, ends the window process and leaves the Server running. Tauri's default menu supplies
the app, File, Edit, View, Window, and Help menus, and the Edit menu is what makes Command-C and
Command-V work in fields.

The menu bar icon is Tauri's tray as an `NSStatusItem`, with the Linux menu and the same running
and stopped frames. `--tray`, which the sign-in agent passes, starts the process with the icon
and no window. Such a start registers the app's own Server as a window does, because an app that
was replaced while it was closed may next start at sign-in.

`--after-update=window`, `menu-bar`, or `nothing` is how `deploy/macos/update-app.sh` starts the app
that an update put in place, so it comes back as the old one was. `nothing` sets the new Server up
and ends before Tauri starts, so nothing shows on a Mac whose person had quit the app. In each case
an app whose new Server does not come up opens its window and says why. PACKAGING.md "Updates" says
how the script learns what was on the screen. On Windows Setup passes `window` alone, as "The window
after an update on Windows" above says.

Start at Sign-In, shown as Open in the Menu Bar When I Sign In, is the presence of
`~/Library/LaunchAgents/com.tabularr.tabularr.window.plist`, which runs the app's own
`Contents/MacOS/Tabularr --tray`. macOS names an agent by its first program's file name in
Login Items and its background activity notice, and shows no app name or icon there without a
Developer ID, so the agent starts the executable rather than `open`. A second copy hands its
arguments to the running one, which then comes to the front, and opens a window only when none is
open. The single-instance plugin's socket sits in `/tmp`, which every account on a Mac shares, so a
socket another account left there blocked it and every launch ran as a process of its own. A Mac
therefore uses `single_instance.rs`, a lock and a socket in the account's own temporary folder,
which only that account can enter. The running process reads each later launch for up to 5 s and
up to 1 MiB, the most a Mac passes as arguments, and drops a connection that sends more, sends
text that is not UTF-8, or is still sending when the 5 s end, so a program that connects and never
finishes holds the next launch back by those 5 s at most. The running process asks `open` for its own bundle to come to
the front, because macOS 14 and later leave a window behind the app in front when the app asks for
focus itself. The Server's agent starts at
sign-in either way, so Keep in the Tray and the still-running notification do not apply and the
page disables them.

Task notifications go through `notify_task`, as on Linux, and `UNUserNotificationCenter` posts
them as the bundle, so Notification Center shows the app's name and icon. macOS asks once per
app, and only while the app is in front: macOS 27 refuses a request from an app in the
background with "Notifications are not allowed for this application", shows no question, and
records the app's notifications as off. A task notification is raised only while no window has
focus, so the app asks in `.setup` through `appkit::ask_to_notify`, as its first window opens.
Once the app's notifications are off, every request is refused at once and the window prints
macOS's reason. macOS also hides every banner while the display is shared or
mirrored when its Notifications setting says so, so a check over Screen Sharing or VNC can show
nothing while the unified log reads `Added notification request` with no error. notify-rust
takes NSUserNotification, deprecated since macOS 11, so a Mac no longer uses it.

A Mac window always has the system's title bar, whose buttons sit at the left, so
`title_bar::effective` reads `App` as `System` there and the page shows the choice disabled.

Tauri builds a titled Mac window with full-size content, which lays the 32-point title bar over
the webview's top. WebKit then sometimes starts the page below the bar and sometimes not. When it
did, every drop landed 32 points low and the bar stayed white instead of taking the page's color.
`keep_content_below_title_bar` clears the flag once the window is built, so the webview starts
below the bar. Measured on macOS 27, the window then reads mask `0xf` with a 900-point content
view and webview under a 932-point frame, and drops land on the row under the pointer. macOS 15
keeps the content view at the whole frame when the flag goes, measured on 15.6.1 as a 799-point
view under a 28-point title bar, so the function also sets the view to the window's content
rectangle. It then reads 771 points, and 650 after a resize to a 678-point frame.

Each window takes its page's title, which the Window menu lists. The watcher's launch check
reloads open windows into a new Server launch as on Linux. Finder refuses to replace an app
that is open, so an update by hand starts with Quit, and the new app's first open copies its Server
and registers the agent again, which restarts the Server on the new version. Install Update does
the same itself: the Server downloads the release's disk image, checks its SHA-256 against the
signed feed, and starts `deploy/macos/update-app.sh` from its copy in a session of its own. The
script checks the new app's Developer ID team, signature, notarization, and version, quits the
window by its program file, swaps the two app folders in one step, and opens the new app.
`renamex_np` with `RENAME_SWAP` does the swap, so a Mac that restarts or a script that is killed at
any moment leaves a whole app in its place. APFS has it, and every startup volume is APFS. HFS+,
ExFAT, and FAT answer that they do not, measured on macOS 27, so an app on such a volume is moved
aside and the new one into its place with two renames. `run-app.sh` puts the old app back when the
Server next starts after a stop between the two. It also deletes the hidden copies of the app that a
stopped update left beside it, as the next update does.
PACKAGING.md "Updates" lists its refusals.

The old Server answers until the new one does, so a second Install Update that was queued while the
first ran starts in the old Server as soon as the first reads the script's checked outcome, about 20
seconds before the script puts the new app in its place. `UpdateInstaller::launchOnMac()` writes the
script's pid, its start mark, the Server's version, and the release to `runtime/updates/update-app.run`,
and `UpdateInstaller::updateUnderway()` names that release while the script runs and the Server is the
version that started it. A run whose release is underway, or that the app in its place carries already,
which `MacAppUpdate::appVersion()` reads from the app's `Info.plist`, installs nothing, because
installing it again would close the window the first run opened. A run of a newer release queues
Install Update again for a minute later, `InstallUpdateSystemTask::AFTER_THE_UPDATE_SECONDS`, so the
new Server installs it, and a run that starts while the script still runs queues itself again.

Open, Open With, and reveal use the commands in the table above. "Drag out", "Drop in", and "The
clipboard" differ as follows.

- Drag out starts an AppKit dragging session from Rust, with one pasteboard item per file
  carrying its `public.file-url`, the way Finder drags. A left drag offers copy alone. The first
  item carries the private type `com.tabularr.internal-drag` when the drag is the app's own.
- Drop in relays Tauri's drag-drop events, which stay on, and reads the private type off the
  drag pasteboard on enter.
- Copy and cut put one `public.file-url` item per file on the general pasteboard. Finder has no
  cut: its Paste copies and Option-Command-V moves. A cut therefore starts `CutWatch`'s checks
  at once, and paste reads file URLs and never a cut.

## Building on Windows

`deploy/windows/shell/build-shell.ps1` builds the executables, and `build-installer.ps1` fails when
one is missing. With `-SkipWindow` it builds the two C# ones, which needs no Rust.

| Executable | Toolchain | Job |
|---|---|---|
| `TabularrShell.exe` | cargo, the pinned Rust for `x86_64-pc-windows-msvc`, through rustup | The window, which fails to build on a warning in Tabularr's own crate |
| `TabularrRun.exe` | the C# 5 compiler that ships with Windows | The scheduled task's action, which runs `run-app.ps1` without painting a console |
| `TabularrTray.exe` | the same C# 5 compiler | The icon in the notification area |

`TabularrRun.exe` is built for any processor and `TabularrTray.exe` for x64, because ESET's
real-time protection, from its detection update of 2026-12-02, removes every fresh x64 build of
the launcher as soon as it is written and none of the builds for any processor. Both run as
64-bit processes on a 64-bit Windows, so the launcher starts the 64-bit `powershell.exe`, which
`WindowsTrayProgramTest` checks.

The shell links the WebView2 loader statically and uses the Evergreen runtime on the machine,
so the installer ships none of the WebView2 SDK DLLs. `Cargo.lock` is committed.

Notifications need an AppUserModelID that a Start-menu shortcut declares. The installer's
Start-menu entry carries `com.tabularr.tabularr.shell` with no `Check:` condition, and a build
under `target/` never notifies, so a dev window that shows no notification proves nothing.
Windows reads a notification's sender name from that shortcut only once it has indexed the
shortcut, which can come after the first start, so the installer also registers the ID under
`Software\Classes\AppUserModelId\com.tabularr.tabularr.shell` with the display name Tabularr and
the app's icon. A notification then names Tabularr from the first start, where it otherwise
showed the bare ID.

## The Rust toolchain

`desktop/rust-toolchain.toml` names the one Rust version every build of the window uses, with
the targets of the three systems: `x86_64-pc-windows-msvc`, `aarch64-apple-darwin`, and the
x64 and arm64 `linux-gnu` targets. On Windows and on a Mac, rustup reads the file when cargo
runs in `desktop/` and installs that version with those targets the first time, so a machine
needs only rustup. The Linux image cannot read the file, because only `deploy/linux/` is its
build context, so `build-desktop.sh` reads the channel from it, hands it to the image as
`RUST_TOOLCHAIN`, and sets `RUSTUP_TOOLCHAIN` for the build. The image refuses to build without
it.

`build-shell.ps1`, `build-app.sh`, and the Linux build compile the window with
`cargo rustc --release --locked -- -D warnings`, which turns a warning in Tabularr's own crate
into an error and leaves the dependencies' warnings alone. A build refuses a warning only
because the compiler is pinned: a newer Rust can add a lint, and an unpinned build would then
fail on a machine that updated rustup.

To move to a newer Rust, change `channel` in the file, build on the three systems, and fix
every warning the new version reports in the same change. `DesktopToolchainPinTest` checks that
the file pins an exact version with the targets, and `LinuxDesktopBuildRefusesWarningsTest`
checks that the Linux build takes its version from the file.
