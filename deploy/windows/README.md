# Running Tabularr on Windows — the service and the per-user task

> This page describes wiring the supervisor up by hand. The installer does that for you: see
> [installer/](installer/) and build one with `build-installer.ps1`. Read this page to work
> on the deployment itself, or to repair an install.

The Windows deployment is one supervised process. The web process spawns the scheduler, the
task workers, and the mediainfo workers on demand. `ProcessLeaseRepository` makes that spawn
idempotent, so there is nothing else to register.

    Windows Service Manager                          (session 0 — no desktop)
      └── winsw.exe  (tabularr)
            └── powershell -File deploy\run-app.ps1 -FrankenPhp … -DataDir …
                  └── frankenphp.exe run --config <Caddyfile>     ← serves HTTP + the Mercure hub
                        └── (spawned on demand) scheduler, task workers, mediainfo workers

    The logged-on user's session                     (optional, reports only)
      └── shell\TabularrTray.exe                    ← the notification-area icon

## Two shapes, one supervisor

An install registers one of two things: that service, or a per-user scheduled task. The
diagram above holds in both from `run-app.ps1` downwards. Only what starts the supervisor,
and when, changes:

    Task Scheduler                                   (the user's own session)
      └── shell\TabularrRun.exe -File deploy\run-app.ps1 … -InstallShape desktop -HideConsole
            └── frankenphp.exe run --config <Caddyfile>
                  └── (spawned on demand) scheduler, task workers, mediainfo workers

    What runs that task                              (the user's own session)
      Startup shortcut  →  start-app.ps1 -ServerOnly  →  Start-ScheduledTask "Tabularr"
      TabularrShell.exe, the Start menu entry, and the tray's Start run the same task
        └── the shell hosts WebView2 pointed at http://localhost:<port>/
              closing the window POSTs /ui/system/power/quit → power intent → drain

| id        | what a user is shown                | starts | stops |
|-----------|-------------------------------------|--------|-------|
| `desktop` | In My Windows Account | sign-in, or whenever the user opens the app | sign-out, or the user quits |
| `service` | As a Windows Service  | about two minutes after boot | shutdown |

A fresh install preselects `desktop`, the first choice on the page. An upgrade preselects
whatever supervisor is registered, and a silent install with no `/SHAPE=` takes that same
answer. `ChooseInstallShape` in `installer\install-shape.iss` states the order, and
`installer\install-shape-check.iss` runs its cases. A fresh silent install that cannot name a
signed-in user, such as Setup run as SYSTEM, takes `service`, because a per-user task would
have no session to run in.

The Desktop shape is the default because it sees every drive the user sees and needs no
account set up. The service runs as a built-in account, which most NAS refuse, so a share needs a
dedicated account and its password, and it cannot see a mapped drive or a RaiDrive, rclone,
or Google Drive mount at all. The Desktop shape's one cost is that nothing runs before
sign-in or after a sign-out. Plex Media Server has no service mode on Windows, so a typical
user's Plex has the same cost, and the Servarr wiki gives Sonarr users the same advice.

The Desktop shape exists because a drive letter belongs to the logon session that created
it. No service, whatever account it runs as, can see a user's `Z:`, a RaiDrive or rclone
mount, or the Google Drive client. Running inside that session is the only fix. Leaving the
shape page for the service therefore lists each library on such a letter and asks first.
`installer\service-reach.iss` holds the rule and `installer\service-reach-check.iss` runs its
cases. [docs/NETWORK_STORAGE.md](../../docs/NETWORK_STORAGE.md) is the user-facing guide, with the
trade-offs and how to switch.

An earlier third option ran that same task as a program the user opened and closed. It is
gone. `tabularr-task.xml` renders `<Triggers />` in every install, and a trigger put
back into the template would start a Server at sign-in for users who turned that off, which
a deployment test fails the build on. [docs/DESKTOP.md](../../docs/DESKTOP.md) describes the
shapes and the window.

Whether the Server starts at sign-in is a per-user Startup shortcut,
`Tabularr Server.lnk`, rather than a property of the installation. An install writes it,
and the user removes it from Settings → Desktop without reinstalling anything.
`start-app.ps1`, the tray, and the shell each answer the shape by reading the machine, and the
tray and the shell answer the setting by looking in the Startup folder. None reads a marker
written at install time, because an install, an uninstall, or a shape switch can happen underneath a tray icon started
hours earlier.

## Why on-by-default is right

The Server starts at sign-in unless the user turns it off. The default is argued here so
that changing it has something to answer.

1. **It is a server, and a server that runs only while a window is open is not one.** The
   background runner, the schedules, the watchers, the Servarr and Plex sync, and the nightly
   backup are the product. Off by default means every one of them does nothing after a
   reboot until somebody opens a window, and nothing reports that. An absent job is the
   worst kind of failure, because there is nothing on screen to notice.
2. **The reason for off is gone.** It came from the retired third option, which ran the app
   like a program. The two shapes that remain both mean that this machine runs a Tabularr
   server. They differ in whose session it runs in, which is a question about drive
   mounts rather than about whether it runs.
3. **The costs are asymmetric.** With the default on, a user who does not want it sees the
   tray icon and the process within a minute, and turns it off in two clicks. With the
   default off, a user who wants it finds out days later through a missed scan, and then has
   to learn that a triggerless task and a per-user Startup shortcut are involved.
4. **Comparable apps do this.** Plex, the Sonarr and Radarr trays, Jellyfin, Syncthing, and
   qBittorrent all come up with the session. Users arrive with that expectation, and a tray
   icon appearing at sign-in confirms it before they find the setting.
5. **The app already says so.** Settings → Desktop describes the switch as starting the
   Server in the background when you sign in. A default that contradicts the product's own
   description is the defect, not the description.

The Desktop shape starts at sign-in rather than at boot, which is the one thing the service
shape does better. That trade belongs on the installer's shape page, where the choice is
made, rather than behind this switch.

These properties of the Desktop shape are easy to undo by accident:

- The task runs at `LeastPrivilege`. An elevated token carries none of the drive mappings
  the shape exists to reach, which is what `EnableLinkedConnections` addresses. Running with
  highest privileges therefore defeats the shape, and only for administrators.
  `tabularr-task.xml` carries the long version, and a deployment test fails the build
  on it.
- Nothing captures the supervisor's output, so the task passes `-LogFile`. It passes
  `-HideConsole` as well, or a console window appears on the user's desktop at every logon.
  In the service shape WinSW's `<logpath>` does that job and neither flag is passed.
- `post-install.ps1` removes the other shape before registering one, and both removals are
  no-ops when their shape is absent. That is what makes switching shapes on a re-run work, and
  why `install-service.ps1 -Uninstall` treats a missing service as success. It also scrubs
  account-specific ACEs off the data root. Those ACEs are explicit, so
  `icacls /inheritance:r` leaves them behind, and an abandoned logon account would keep
  Modify on `config.json`.
- The removal is read back before the new shape is registered. `winsw uninstall` exiting zero
  is not evidence that the service is gone, and `PrepareToInstall` discards exit codes.
  `install-service.ps1 -Uninstall` asks `sc query` afterwards and falls back to `sc delete`.
  It reads 1060 as gone, 1072 as gone at the next reboot, which is exit 4 and a note rather
  than a failure, and anything else as fatal. `post-install.ps1` refuses to register either
  supervisor while the other is still registered, in both directions. Without those checks a
  machine ends up with two supervisors fighting over one port and one data root.
- One task, one account, one instance. The task is registered for a single account, and
  another user signing in gets nothing of their own. There is one port and one data root, so
  a second instance has nowhere to go. Whose session the app runs in is a separate question
  from who may use it, because the app serves everyone on the network at
  `http://<machine>:<port>/`.
- The task sets `<Priority>4</Priority>`. Task Scheduler's default is 7, which is
  BelowNormal and is inherited by frankenphp, the workers, and every `ffmpeg` they spawn, as
  measured. The service runs at Normal, so the default would make the two shapes perform
  differently.

```powershell
deploy\windows\install-logon-task.ps1 `
    -FrankenPhp C:\Users\<you>\.frankenphp\frankenphp.exe `
    -DataDir    C:\ProgramData\Tabularr `
    -LogonUser  MYPC\me

deploy\windows\install-logon-task.ps1 -Uninstall
```

The installer does not ask which account. It reads the interactive user of the session Setup
runs in, which is the person at the keyboard even when another administrator approved the
UAC prompt, because elevation changes the token and not the session. An upgrade keeps
whatever account the task is already registered for. Pass `/LOGONUSER=DOMAIN\user` to
setup.exe to install for somebody else.

The task's action is `shell\TabularrRun.exe` rather than `powershell.exe`. It is a
GUI-subsystem launcher that runs `run-app.ps1` through PowerShell and waits for it. Windows
shows a console application's console before the first argument is parsed, so
`-WindowStyle Hidden` and `-HideConsole` shorten that flash without preventing it. The
Desktop shape launches the task at every open as well as at sign-in, which is what makes the
flash worth removing. A checkout that has never run `shell\build-shell.ps1` falls back to
`powershell.exe` and says so.

`TabularrRun.exe` starts the supervisor in a job object of its own that ends every process in
it when the launcher ends without clearing it first, so ending `TabularrRun.exe` in Task
Manager, or ending the task in Task Scheduler, ends the supervisor, the server, its background
runner, and its task workers with it, as the Mac app's server ends with its launcher. Before,
the server and its runner went on serving with nothing to restart them after a crash. When the
supervisor exits by itself, after a Stop Server or a sign-out, it has already stopped the server
and its workers, and the launcher clears the job's rule before it closes it, so a program a
person opened through Tabularr, such as a player chosen in Open With, stays open.

`run-app.ps1` sits between the supervisor and the server. The app cannot stop itself, so it
writes a one-line power intent file and the supervisor acts on it
([docs/PROCESS_LIFECYCLE.md](../../docs/PROCESS_LIFECYCLE.md)). Pointing the service straight
at `frankenphp.exe` leaves the in-app Restart button doing nothing.

## What you need

| Piece | Where from | Notes |
|---|---|---|
| FrankenPHP (Windows) | <https://github.com/php/frankenphp/releases> | The bundle ships **no compiled-in PHP extensions**; `run-app.ps1` renders `deploy/php.windows.ini` to supply them. See the AV note below. |
| WinSW | <https://github.com/winsw/winsw/releases> | `WinSW.NET461.exe` (655 KB) runs on the .NET Framework already in Windows 10/11. The self-contained build is 18 MB and buys nothing here. It must be a 2.x release, because `install-service.ps1` writes the service account in the form WinSW 2 reads, and `build-installer.ps1` refuses another major version, and any file but the 2.12.0 release's by its SHA-256. Save it as `deploy\windows\installer\build-cache\winsw.exe` and `build.ps1` finds it. That directory is gitignored and never reaches the payload. |
| A rendered `Caddyfile` | `php bin/render-caddyfile.php --write` | Run it from this install. It serves the folder the renderer runs from. |

## Install

Run this from an elevated PowerShell, because registering a service needs administrator
rights. Without them `winsw install` fails with an access denied that reads like a bad
manifest:

```powershell
deploy\windows\install-service.ps1 `
    -WinSw       C:\tools\winsw.exe `
    -FrankenPhp  C:\Users\<you>\.frankenphp\frankenphp.exe `
    -DataDir     C:\ProgramData\Tabularr
```

That renders `deploy/windows/tabularr.xml` for this machine, drops WinSW beside it
under the name WinSW requires, then installs and starts the service.

Add `-ControlUser MYPC\me` to let that account start, stop, and query the service without
elevation, which is what setup.exe does for the person who runs it. The grant never includes
changing the service's configuration, because that names the program and the account. A registration
the script replaces hands its grants to the new one. docs/DESKTOP.md "Service control" covers
who gets the grant and what other accounts see.

Setup checks the database and configuration before a downgrade replaces any files. When a newer
version changed them, `bin/check-downgrade.php` exits 3 and its report names the backup the older
version will offer to restore, which is the newest one an update made from a schema the older version
opens and brings up to date, in the backup folder or still waiting in the `.backup-working` folder
beside the database, as the offer itself picks it, or says that there is none, and what restoring it loses. The report names that backup by when it
was made, by the update that made it, and by its folder, and leaves its file name to the offer page,
because that name has no space and is wider than the message box's text, so the box broke it in the
middle wherever it stood. Setup keeps the report's lines. An interactive install shows the
report and asks whether to install anyway, with No as the default, and the older version then shows
the restore offer that docs/DATABASE_RESTORE.md "Going back to an older version" describes. An
interactive install also asks when the check itself cannot run. A silent install stops in both cases
unless `/FORCEDOWNGRADE` is present, and the in-app updater never installs an older version.

Uninstall:

```powershell
deploy\windows\install-service.ps1 -Uninstall
```

### A library on a network share

Add `-ServiceAccount .\mediasvc -ServicePassword '<password>'` to run the service as an
account that can open the share. NetworkService and LocalSystem reach the network as the
machine account, and a NAS almost never grants that. The script grants the account "Log on as
a service", and grants the service's own identity, `NT SERVICE\tabularr`, access to
`-DataDir` and the local folders the data root names: the library folders in
`libraries-and-connections.json`, the copy of the libraries that Tabularr writes beside
`config.json` after every change, or in `config.json` while there is no copy yet, and the folders
`config.json` sets for the database, backups, and the rest. A hand edit of either file changes
nothing in Tabularr, so the libraries a grant follows are those Tabularr last saved. A start fails
without either grant and says nothing. `-Uninstall` takes back every folder grant it recorded in `granted-folders.txt`.
docs/NETWORK_STORAGE.md "The service's own identity" lists the grants. It reads the
account back from the service registration after `winsw install` and stops before the start
when Windows recorded another one. On an installed app `-WinSw` and `-FrankenPhp` default to
the copies under `runtime\`.

In the service shape a library path on a share is a UNC path such as `\\nas\media\Anime`
rather than a mapped drive letter. A drive letter belongs to the login session that mapped
it, and no service logon session has one whichever account it runs as. The app offers the
UNC when the letter is a real SMB mapping. A virtual drive has no UNC spelling, and the
Desktop shape above is the answer there. [docs/NETWORK_STORAGE.md](../../docs/NETWORK_STORAGE.md) is
the full guide.

### The media tools setup.exe offers

FFmpeg, MediaInfo, and MKVToolNix are downloaded at install time rather than carried in
setup.exe. That keeps the installer at about 45 MB, leaves each project's security updates
with the project, and redistributes nothing.

The wizard checks what the machine already has before it asks, on the tasks page, and says
so on the tool's own row, in the list's right-hand column:

- A managed copy, meaning `<data root>\tools\<package>\.installed.json`, which a previous
  install of this app wrote. The data root survives uninstall, so this is the normal state of
  every upgrade. The row reads "Installed by Tabularr", loses its download size, and stays
  checked, because `install-tool.php` skips a copy at the pinned version and replaces an older
  one. That is what a silent upgrade, which never shows the page, already does.
- A system copy, meaning every executable in the package resolves through `where.exe` or one
  of the directories `App\Core\Process\ExecutableSearch` searches beyond `PATH`. Those are
  `%ProgramFiles%\MKVToolNix`, `%ProgramFiles%\MediaInfo`, `%ProgramFiles%\ffmpeg\bin`, and
  `%ProgramData%\chocolatey\bin`. The wizard mirrors the four rather than trusting
  `where.exe` alone, so it and the installed app reach the same verdict. A wizard that
  differed would offer a download `install-tool.php` then declines. The row reads "Found on
  this computer" and is unchecked.

Detection is shallow because it runs before any file is laid down, and a fresh install has
no PHP on the machine to ask. `install-tool.php` is the authority at install time, and
detection only decides what the checkbox looks like.

Checking a box that detection unchecked carries a meaning of its own. `post-install.ps1`
passes `--skip-system-provided`, which protects the default. The boxes are checked by
default, and that default would otherwise fetch 68 MB over three working tools and then
shadow them, because discovery prefers a managed copy over anything on `PATH`. A box
re-checked after the wizard has shown what the machine holds asks for the download, so it
travels in `-ForceTools` and installs without that flag.

## Operating it

```powershell
deploy\windows\service\tabularr.exe status      # or: Get-Service tabularr
deploy\windows\service\tabularr.exe restart
Get-Content C:\ProgramData\Tabularr\logs\tabularr.out.log -Tail 40   # supervisor
Get-Content C:\ProgramData\Tabularr\logs\app.log -Tail 40                 # application
```

The Desktop shape writes to the same log path, because `run-app.ps1 -LogFile` points there,
so this section reads the same either way. The control verbs are Task Scheduler's. Neither needs
elevation, because the task belongs to the user running them.

```powershell
Get-ScheduledTask -TaskName 'Tabularr' | Select-Object State
Get-ScheduledTaskInfo -TaskName 'Tabularr'          # LastTaskResult, LastRunTime
Start-ScheduledTask -TaskName 'Tabularr'
Stop-ScheduledTask  -TaskName 'Tabularr'
Get-Content C:\ProgramData\Tabularr\logs\tabularr.server.err.log -Tail 40  # the server itself
Get-Content C:\ProgramData\Tabularr\logs\tabularr.server.err.log.1 -Tail 40  # the launch before
```

## The tray icon

An optional companion that shows whether the app is running, in the notification area:

```powershell
deploy\windows\shell\TabularrTray.exe
deploy\windows\stop-tray.ps1      # close it again
```

It is a C# program, `shell\tray\*.cs`, which `shell\build-shell.ps1 -SkipWindow` builds in a
checkout. [docs/DESKTOP.md](../../docs/DESKTOP.md) "The Windows tray icon" says what it trusts and how
Windows names it.

The installer offers it as a checkbox, puts a shortcut in `shell:common startup` so it
returns at every logon, and starts it once at the end of the install.

`stop-tray.ps1` asks the icon to close through an event named after its process id, so the
icon removes itself from the notification area. It ends the process only when the icon has
not gone after five seconds, because a killed process leaves a dead icon there until the
mouse passes over it.

Right-click gives Start Server, Restart Server, and Stop Server, each enabled only in the
state it applies to and each confirming first, then Exit. Stop Server closes every open
Tabularr window as well. A confirmation adds that the running task ends only while a task
runs.

Exit closes the icon and asks whether to stop the server too. Stop Server and Exit stops it
and closes the icon, Keep Running leaves it running and closes the icon, and Cancel does
neither. Enter answers Keep Running. It asks because Exit on a tray menu
means close the whole program in some apps and dismiss this indicator in others, and either
reading is wrong for somebody. It does not ask when the app is already stopped. A stop that
was refused, or declined at a UAC prompt, leaves the icon open, because the icon is the only
thing still reporting that the app is running.

None of the three raises a UAC prompt for the user who installed Tabularr. In the service
shape Setup grants that user start, stop, and query on the service, and never the right to
change its configuration, so the icon controls the service from its own process like any
other app. Another account on the same machine has no grant, and for it the icon relaunches
the action elevated, so Windows shows the UAC prompt. docs/DESKTOP.md "Service control" says
who holds the grant and how it survives an update. In the Desktop shape there is no prompt
for anyone. The task belongs to this user, the icon runs as that user, and starting one's own
task needs no elevation. The icon works out which shape
it is in on every tick by looking for a registered service, then a registered task, then the
port. An install, an uninstall, or a shape switch underneath a long-running icon is therefore
picked up rather than remembered wrongly.

Those three are hard stops, because the service stop ends the supervisor's tree. They are safe by
design, but the graceful drain is the in-app Restart and Shut down buttons, which are the
ones to use while the app is reachable. The tray covers the case where it is not, because
the in-app Shut down stops the app and leaves no UI to start it again.

The icon is a separate process, and it cannot be the app. The app is a service running in
session 0, which has had no interactive desktop since Windows Vista and
therefore no notification area to put an icon in. A tray indicator is necessarily a process
inside the logged-on user's session, and this one only reports. It does not host, supervise,
or restart anything. That separation is why its Exit asks about the server rather than
assumes, because closing the icon and stopping the app are two different acts here.

Two consequences follow:

- It reads the service's status rather than the app's internals. With no service registered,
  which is a developer running `run-app.ps1` by hand or a half-repaired install, it asks
  whether anything answers on the port, so the icon stays honest.
- Four states. The app icon is running, a teal spin is starting, a red spin is shutting down
  or restarting, and gray is not running.
  - Starting exists because of `delayedAutoStart`. The unit is a delayed auto-start service,
    so for about 2 minutes after every boot it is `Stopped` while Windows waits.
    `HKLM\SYSTEM\CurrentControlSet\Control\AutoStartDelay` holds that delay, 120 s by
    default. Without the state the icon reads "not running" for that whole window, which a
    new user cannot tell from a broken install right after the first reboot.
  - Shutting down exists because no Windows API reports it. The supervisor polls for the
    intent file twice a second and then gives the server up to ten seconds to drain. In
    the service shape a restart never touches the service at all, because the supervisor loops
    internally and the SCM reads `Running` from before the click to after it. The icon
    therefore watches three things: `StopPending`, which is the only stopping state Windows
    names, the port going silent under a supervisor that is still alive, and its own menu,
    latched for fifteen seconds so a click is answered before the machine has anything to
    say about it. It says restarting rather than shutting down when it knows which.
  - Port silence counts only once the port has answered at least once. On an install whose
    `server.port` is not 7676 the icon probes the wrong port and gets silence forever, as
    the next bullet explains. Without that guard the icon would sit on shutting down for the
    life of the session. Where the port is unproven, the service manager is believed.
- It normally cannot read `config.json`, because `post-install.ps1` restricts the data root
  to SYSTEM and Administrators, and lets an owner only read the entries. The data root holds the Mercure signing keys and the login
  credential. The icon falls back to port 7676, which is the number the installer opens in
  the firewall. Pass `--port=N` after changing `server.port`.

The menu and the dialogs are drawn at the display's scale. The icon moves out of the folder its
shortcut started it in, and `start-app.ps1` does the same through `user-session.ps1`, because Windows
cannot remove a folder that a process has as its working folder. Setup's last page
starts the icon and the window through `explorer.exe`, so neither is elevated when Setup was started
from an elevated program.

The icon is the app icon in every state. A running server shows the row's own teal and gold,
and a stopped one a gray middle row. While something is under way, one cell steps clockwise
around the edge of the grid and goes around every two seconds, with the cell it just left half
faded: a teal cell on paper tiles while the server starts, a red one while it shuts down or
restarts, and the gold cell while a task runs. The tray asks `/ui/system/tray-activity` whether a task is running, which answers a
request from this machine only.
`brand/logo/icons.py` writes the files into `tray-icons`, and the build compiles them into the program.

## Starting the app again after you have stopped it

The in-app Shut down button stops the app, and from that moment there is no UI to start it
from. Two doors lead back, both installed by setup.exe:

- Start menu → Tabularr → Start Tabularr, which runs
  `deploy\windows\start-app.ps1`.
- The tray icon's Start, which runs the same script.

```powershell
powershell -NoProfile -ExecutionPolicy Bypass -File deploy\windows\start-app.ps1
```

It asks the machine which shape is installed rather than being told, starts the scheduled task
or the service accordingly, waits for the port, and opens the app. There is one implementation
of this, because it is what a user reaches for when the app is down and a second would drift
from the first.

Two details follow:

- In the service shape it starts the service from its own process, which works with no
  prompt for the user Setup granted control. Another account is refused, and the script
  relaunches itself elevated for that one call, so Windows shows a UAC prompt. In the Desktop
  shape there is no prompt, because the task belongs to the user.
- The elevated half is passed `-StartOnly` and never opens the browser. An elevated browser
  carries that token into every page it then visits. The unelevated process that asked for
  the elevation does the waiting and the opening.

The Start menu also has a plain Tabularr entry that opens `http://localhost:7676/`, or the port
`server.port` names when Setup runs, for the everyday case where the app is already running and
only the page is wanted.

## Port conflicts

The installer and the supervisor both check whether the port is already taken before anything
tries to bind, and they name what holds it:

```
Another program is using port 7676, so Tabularr cannot start:
    C:\Tools\python.exe (pid 4242)

To start Tabularr, do one of these:
- Close that program.
- Give Tabularr another port. Set "server.port" to a free one, such as 7677, in this file, as an administrator if Windows refuses to open it, and then start Tabularr again:
    C:\ProgramData\Tabularr\config.json

If other devices on your network use Tabularr, the Windows Firewall rule named Tabularr has to allow the new port. Running the installer again moves it, or an administrator runs this command in PowerShell:
    Set-NetFirewallRule -DisplayName Tabularr -LocalPort 7677
```

Each paragraph is one line that the reader wraps, an empty line parts two paragraphs, a line that
starts with `- ` is a way out, and a path or a command stands on a line of its own, indented by
four spaces. The desktop window's start screen shows the ways out as a bulleted list and the path
and the command in a monospace font, and a log or a notification shows the same plain text.

That block goes to the installer's transcript, to WinSW's log, and to the app's own `app.log`,
so Settings → Logs shows it too. `post-install.ps1` checks before it registers anything, and
`run-app.ps1` checks when the port is taken before a launch, and after a launch that failed. The
scripts that register the service and the task do not check. Run it by hand at any time:

```powershell
bin\check-port.php          # via: <frankenphp> php-cli bin\check-port.php
```

`server.port` is the one setting to change. The Mercure hub is served by the same Caddy site, so
the app publishes its live updates on that port too. A supervisor waiting for the held port reads
`server.port` every second and starts on a new port as soon as it is free, and an open window and
the tray icon follow the new port once the Server answers there. Provisioning moves Tabularr
Address and the Plex provider's address to the new port when they named this computer on the old
one.

The report names a holder by its full path, or by its name when Windows does not say the path, and
calls it another copy of Tabularr only when its program runs from the program folder of the
Tabularr that checks, because any program can be called `frankenphp.exe`.

An install with the web port taken still registers the supervisor, and Setup ends with exit code
12. `PrepareToInstall` has removed the old supervisor by then, so stopping would leave nothing to
start the app. A service waits and starts the app by itself once the port is free. In the Desktop
shape, close the other program and open the app from the tray or the Start menu.

An interactive Setup then shows a dialog about the held port, which
`installer\port-held.ps1 -Action Describe` writes. It names the holder by its full path and
process ID, and gives the choices in short paragraphs, with the path of `config.json` and the
firewall command each in a field that can be selected and copied. When the holder is another
program, a **Use Port N** button offers the next free port above the held one, which the script
checked by binding it, and a **Close** button leaves things as they are. The button runs
`port-held.ps1 -Action Switch`, which takes these steps in order:

1. It checks that the port is still free.
2. It saves the port in `config.json` through `bin\provision.php --port=N`, which keeps every other
   key, with PHP running on the rendered `php.ini`.
3. It moves the firewall rules named Tabularr and Tabularr Server through `firewall-rule.ps1`.
4. It moves the Start menu's browser entry of the service shape.
5. It starts Tabularr and waits until it answers on the new port.

A step that fails undoes the steps before it in reverse, so `config.json` and the firewall stay on
the old port together, and the dialog names the step and the reason above the manual steps. A port
taken since Setup looked makes the dialog look again and offer the next free one. After a switch
Setup ends with exit code 0, opens Tabularr through its Start menu entry as the signed-in user, and
leaves the last page's box to open it unchecked. When the holder is another copy of Tabularr, the
dialog says how to open that copy or stop it and offers no switch. A port that came free before the
dialog shows, as when post-install stopped a copy left running from the program folder after it
checked the port, ends Setup with exit code 0 and no dialog. A silent install shows nothing
and switches nothing, and keeps exit code 12 and the report in its log.

Setup's own window comes to the front once it shows, because Windows can leave it behind the
window that started Setup after the User Account Control prompt.

## A step that fails

`post-install.ps1` ends with nothing registered when a step fails. The reason goes to
`startup-issue.txt`, which Setup's dialog, the window, and the tray show, and to
`logs\install.log`. Setup's last page then says that the app is not set up, offers to open
nothing, and Setup exits 11. A runtime Windows cannot load is one such step, and the supervisor
refuses to start on one with the same reason.

Caddy's admin endpoint is a Unix socket at `runtime\admin.sock` in the data root, and it holds
no TCP port. The socket takes the data root's access, which is SYSTEM and Administrators on the
Service shape, so a standard account cannot stop the server or load a configuration into it.
The web port stays at `server.port`, and if another process holds it, the installer or tray
reports the conflict.

The installer shows a port conflict in a warning dialog. A failed start also appears in the
tray as a notification and a persistent **Show Startup Problem** item. Opening the app from
the Start Menu and desktop window show the same report. It names the port and process and offers a
remedy. A `frankenphp.exe` holder may be another Tabularr install, so the report says
that possibility without assuming it is the same installation.

The public port check enumerates listening and bound sockets. On Windows PHP can bind a port
that is already held because `SO_REUSEADDR` permits it. A bind probe can therefore answer
"free" about a port the server will refuse. `App\Core\Diagnostics\PortListenerTable` holds the
measurements.

A service stop is a hard stop. WinSW runs `stop-service.ps1`, which writes
`runtime\stop-requested` and then ends the supervisor's tree, child before parent, and the app's
detached processes. It waits for WinSW to close the service's logs, so a start right after the
stop finds them free, and it needs no WMI. The record
is what makes a task the stop cut off end as canceled rather than failed, and
`tabularr.xml` says why it cannot be written from inside the supervisor. The hard stop is
safe here: SQLite's WAL survives it, and an interrupted job is journaled and reconciled on the
next boot. The graceful path is the in-app Restart and Shut down buttons,
which drain through Caddy's admin socket with `frankenphp stop --config`, and they are the
ones to use while the app is reachable.

## The bundled SQLite library

The installer replaces the FrankenPHP bundle's `libsqlite3.dll` with one built from the same
SQLite release without `/Qspectre`. The bundle's copy makes every query about 1.45 times
slower. [docs/DATABASE.md](../../docs/DATABASE.md#pdosqlite-behind-a-sqlite3-surface) has the
measurements.

- `sqlite/libsqlite3.json` pins the version, the source id, the sqlite.org URL, its
  SHA3-256, and the compiler and linker flags.
- `sqlite/build-sqlite.ps1` downloads the amalgamation into the gitignored
  `sqlite/build-cache/`, compiles it with the Visual Studio C++ build tools that `vswhere`
  finds, and refuses a DLL that holds any `lfence`, reports another version, lacks FTS5
  or column metadata, or has `PRAGMA compile_options` other than the bundle DLL's.
  `build-installer.ps1` runs it and fails without its output.
- A new FrankenPHP bundle that ships another SQLite release needs a new pin. Set `version`,
  `source_id`, and `url` from sqlite.org, then take the hash with
  `php -r "echo hash_file('sha3-256', 'sqlite-amalgamation-NNNNNNN.zip');"` and check that
  the archive's `sqlite3.h` carries the bundle's `sqlite_source_id()`.

## Things that will bite you

The Visual C++ runtime is not part of Windows, and the FrankenPHP bundle does not carry it.
`frankenphp.exe` and `php8ts.dll` import `VCRUNTIME140.dll`, and other bundled DLLs pull in
`VCRUNTIME140_1.dll` and `MSVCP140.dll`. All three come from the Microsoft Visual C++
2015–2022 Redistributable (x64), which a clean Windows 10/11 install does not have. Without
them the process dies at load with `0xC0000135`, which PowerShell surfaces as
`exit -1073741515`. That happens before any of its own code runs, so nothing names the
missing file and the error lands on whatever step happened to invoke it first. The
`api-ms-win-crt-*` imports are the UCRT and do ship with Windows, so they are not the gap.

The installer ships the DLLs beside `frankenphp.exe`, so an installed app needs nothing.
Running the runtime by hand from an unpacked FrankenPHP bundle does:

```powershell
winget install Microsoft.VCRedist.2015+.x64
```

A development box almost always has the redistributable already, from Visual Studio or
anything built with it. A payload missing it therefore passes every test on a development box
and fails on a clean machine.

Antivirus. FrankenPHP's release is an unsigned Go binary shipping an unsigned native DLL,
`libwatcher-c.dll`, and heuristics eat both. ESET has quarantined them three times on the
development box, once within hours of a restore, when it judged them by their bytes alone.
`frankenphp.exe` then exits with `0xC0000135`, STATUS_DLL_NOT_FOUND, and no message naming the
file, so the service never starts. A signed build signs both, and every other program and library
it installs, with Tabularr's publisher, as docs/PACKAGING.md "Signing the Windows programs" says,
so a signed install is judged by a known publisher. A FrankenPHP copied by hand from the release,
as a development box runs it, stays unsigned, so add an exclusion for its folder there.
`server.worker_watch=false` does not avoid this, because `libwatcher-c.dll` is a load-time
import and must be present whether or not the `watch` directive is rendered.

The service's environment is the SYSTEM environment as it stood at boot. A tool installed
afterwards is invisible to it until a restart, which is why the tool paths are configurable
under Settings → Media Tools, in Custom executable paths, rather than read from `PATH`.

A port that is already taken. The section above covers it, and both the installer and the
supervisor report the clash rather than leaving a service that will not stay up.

The firewall. Setup adds an inbound rule named Tabularr for `server.port`, 7676 by default, so
other devices can reach Tabularr once Reachable From allows them, and the uninstaller removes it.
Setup also adds a rule named Tabularr Server that allows `frankenphp.exe` on that port, so Windows
does not ask about the program at the Server's first start. Before it adds its rules, Setup
removes every other inbound rule for the `frankenphp.exe` it installs, such as the rules Windows
added to block it while it asked about an earlier install, and the uninstaller removes both of
Setup's rules and every inbound rule for that `frankenphp.exe`. Rules of other programs stay,
whatever their names.
`deploy\windows\firewall-rule.ps1` reads the port from `config.json` at each run of Setup, so after
a port change the next run moves the rule to the new port. To move it without running Setup, run
this in PowerShell as an administrator, with the new port:

```powershell
Set-NetFirewallRule -DisplayName Tabularr -LocalPort 7677
```

A hand run of `post-install.ps1` with `-SkipFirewall` adds no rule. To add one by hand:

```powershell
New-NetFirewallRule -DisplayName "Tabularr" -Direction Inbound -LocalPort 7676 -Protocol TCP -Action Allow
```

Long paths. Deep media trees can exceed `MAX_PATH`, and the app opens them without a setting.
PHP opens a long drive-letter path itself, the scan opens a share's folders as
`//./UNC/server/share/...`, and external tools receive the `\\?\` form. `LongPathsEnabled`
changes none of these, measured on Windows 11.

A package never carries a `config.json`. It is a per-machine file that lives inside the data
root, and first boot creates one from `src/Config/.config.json.template`. Shipping one is how
a Windows `db_dir` reaches a Linux server.
