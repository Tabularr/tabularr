---
covers:
  - src/Core/Utils/PathReachability.php
  - src/Core/Utils/DriveLetterResolver.php
  - src/Web/Presenters/PathStatusPresenter.php
  - src/Core/Lifecycle/InstallShape.php
  - src/Config/Model/PathMapper.php
  - src/Config/LibraryPathSpelling.php
  - src/Connections/Registry/ConnectionPathMappingStore.php
  - src/Web/Services/ConnectionPathMappingReport.php
  - src/Web/Services/MediaServerFolderCheck.php
  - deploy/windows/install-service.ps1
  - deploy/windows/install-logon-task.ps1
  - deploy/windows/installer/post-install.ps1
  - deploy/windows/installer/service-reach.iss
  - deploy/windows/installer/list-library-paths.ps1
  - src/Library/Health/MissingLibraryRootHealthCheck.php
---

# Network storage — putting a library on a NAS or a share

A library can live on a NAS or a share, and on Windows the account and the session the app
runs in decide whether it can see one. This page is the reference for that rule, the fixes
the app offers, the two install shapes, and how the app matches its paths to the services
that describe the same files. The rows of the mount table marked unmeasured are reasoning
from the mechanism rather than results.

Nothing in this app treats a network path differently from a local one. A library path is
whatever [`PathNormalizer::normalize()`](../src/Core/Utils/PathNormalizer.php) produced, and
the only question ever asked about it is whether `is_dir()` opens it. There is no allowlist
of drive letters, no local-disk check, no exclusion to lift.

What there is, on Windows, is a rule about who is asking.

## The rule: a service has no drive letters

A Windows drive letter belongs to a login session rather than to the machine.
`net use Z: \\nas\media` creates `Z:` inside the session that ran it and nowhere else,
neither in another user's session nor in the service logon session the app runs under. Tabularr
is registered as the `tabularr` service and runs as a built-in account, NetworkService on a
new install, so it does not see your `Z:` at all. `is_dir('Z:/Videos/Anime')` is `false` for it, the settings
page refuses to save the path, and every diagnosis that starts from "but the folder is right
there" is looking at the wrong session.

Measured on a Windows development machine on 2026-08-16, same machine, same instant:

| Path | Interactive Administrator | `nt authority\system` (the service) |
|---|---|---|
| `F:\Youtube\FlexiejayAnime` (local disk) | visible | visible |
| `Z:\Videos\Anime` (mapped drive) | visible | absent |
| `\\RaiDrive-Administrator\media` (the drive's own UNC) | visible | absent |

Note the third row. A drive letter is not the only per-session thing. A virtual drive
(RaiDrive, rclone's `mount`, the Google Drive and OneDrive clients, anything built on a
user-mode filesystem driver) publishes its UNC name into one session too. Rewriting the path
does not help there. Either the mount is made machine-wide by whatever that tool calls it,
or the app runs inside the session that owns it, which is what
["In My Windows Account"](#the-install-shape-question-a-service-or-your-own-session)
below does.

The rule underneath all of this is that whoever creates the mount decides who can see it.
Which account it belongs to is irrelevant, and running the service as the same user does not
help, because a service logon is a new session with no mappings in it. A mount made by a
SYSTEM-context process is global and every session sees it, and a mount made by a process in
your session is yours alone. That is why a VirtualBox shared folder works from the service,
since VBoxService runs as SYSTEM, while RaiDrive does not.

`EnableLinkedConnections` is not the fix, whatever the internet says. It links the elevated
and unelevated tokens of one interactive session so an admin's elevated programs see the
drives their unelevated ones mapped. It does nothing for a service. It is the reason the
logon task below runs unelevated, which that section covers.

Accepting the path without a word would not help either, because a library the service
cannot open produces a scan that finds nothing and reports success. The app therefore says
which of the three things is wrong
([`PathReachability`](../src/Core/Utils/PathReachability.php)), and offers a working path
where there is one.

## What works

First, use the share's UNC path rather than a drive letter.

```
\\nas\media\Anime
```

Type it in Settings, Libraries exactly like that. It is stored canonically as
`//nas/media/Anime`; PHP on Windows opens both spellings identically. Settings and every message
show it as `\\nas\media\Anime` again, because on a Tabularr that runs on Windows
`PathNormalizer::forDisplay()` reads a `//` path as a share, as PATHS.md says.

The app offers this for you when it can. Type a drive letter that is a real network mapping
and the path field names the share behind it and gives you a button that fills it in. It
works by asking the registry what the letter means, reading `Network\<letter>` in the
mapping user's hive across every loaded hive, so a service can find a mapping made in a
session it has no access to
([`DriveLetterResolver`](../src/Core/Utils/DriveLetterResolver.php)). The share is probed
once before anything is offered, so a button never appears for a target that would fail
exactly as the letter did.

On a service install the advice also names the other way out, running Setup again and
choosing In My Windows Account, because that shape sees the letter as the user does.

Nothing is offered for a virtual drive, and that is the answer rather than a gap. A RaiDrive
or CBFS or rclone mount is absent from `Network\<letter>` entirely, which is measured,
because it is not an SMB mapping at all. There is no spelling of that path which reaches it
from another session, as the third row of the table above shows. Those need the app run
inside the session that owns the mount, which is what
["In My Windows Account"](#the-install-shape-question-a-service-or-your-own-session)
is for.

Or add the path anyway, on purpose.

A path this machine cannot open right now is not the same thing as a wrong path, because a
NAS that is asleep, or a drive only your login session can see, is a real library. Every
unreachable path in the dialog therefore offers Add anyway, which saves it after a
confirmation naming the path.

That acknowledgment is narrow. It covers that one path in that one save. Editing the field
withdraws it, nothing is remembered afterwards, there is no setting for it, and a different
broken path in the same save is still refused. Afterwards, Settings, Libraries lists any
configured path it cannot currently open, checked after the page paints, because probing a
dead share costs about 30 seconds and doing it during the render would make a sleeping NAS
look like a hung page. A scan that skips such a path says so in its closing line rather than
reporting a clean run over a library it never walked.

Or run the app in your own session, where `Z:` works.

That is the answer for a mount no service can see: RaiDrive's free tier, an rclone mount you
started yourself, Google Drive for desktop. See
[the install-shape section](#the-install-shape-question-a-service-or-your-own-session) below.
It is a choice made when you install, or by re-running Setup, rather than a setting inside
the app.

Second, give the service an account that can reach the share.

NetworkService and LocalSystem authenticate to a remote host as the machine account
(`DOMAIN\HOST$`) on a domain, and anonymously in a workgroup. A NAS usually accepts neither. Reinstall the service
under an account that has access, from an elevated PowerShell:

```powershell
& 'C:\Program Files\Tabularr\deploy\windows\install-service.ps1' `
    -DataDir         C:\ProgramData\Tabularr `
    -ServiceAccount  .\mediasvc `
    -ServicePassword '<password>'
```

On an installed app the script uses the WinSW and FrankenPHP that Setup put under
`runtime\`. A source checkout passes them as `-WinSw` and `-FrankenPhp`, and the WinSW must
be a 2.x release, because the account is written in the form WinSW 2 reads.

The script does the four things that otherwise fail without a word. It has WinSW grant the
account Log on as a service, and it grants the service access to the data root, which
`post-install.ps1` otherwise restricts to SYSTEM and Administrators. Without that the
service starts and dies on every boot, complaining about config.json rather than about
permissions. It also reads the account back from the service registration, and stops
before starting the service when Windows recorded another one. Last, it lets the service stop
itself, which is how the app stops after the in-app Shut down or a start it refuses. Each
grant names the service's own identity, as "The service's own identity" below describes, and
the account itself is granted nothing.

Before it changes anything, the script refuses a data root, a program folder, a service folder,
or a file whose path has two percent signs, such as `C:\Tabularr %TEMP% data`. WinSW and the
service manager read the text between two percent signs as the name of an environment variable
and put its value in its place, so the service would run from another path, and the old
registration would already be gone.

A share that allows guest or anonymous access needs neither, because the built-in account can
open it.

The password is stored in clear text in the rendered `tabularr.xml`, because WinSW
accepts it no other way. The script tightens that file's ACL to Administrators, SYSTEM, and
the service's identity, but a machine administrator can still read it, so use a dedicated
account whose only privilege is reading the share.

An update or a repair by Setup keeps the account, so this is a one-time step. Setup stops the
service rather than removing it, and registers it again on the account named in that
manifest, with its password, and grants it the data root again. An account set in
services.msc or with `sc.exe` instead has no password Setup can read, so Setup keeps that
registration as it is. The install log, `C:\ProgramData\Tabularr\logs\install.log`, says
which account was kept.

An update from inside the app cannot start the installer itself while the service runs as an
account that is not an administrator, because the installer needs administrator rights a service
cannot ask for. The app downloads and verifies the release and asks the Tabularr tray icon of a
person signed in to Windows to start it, and Windows asks that person to allow it. When nobody
does, the app says why and names the verified `setup.exe`, which you then run yourself as an
administrator. NetworkService is such an account, so this is how a new service install updates.

Third, or run the library on the Linux deployment, where the media is mounted normally and
none of this applies.

A share you mounted read only is a library the app can index and enrich and must not write
to, and that is a setting rather than something to discover one failed task at a time. Set
the path's Access field to Read Only in Settings, Libraries, or the whole install's Library
access on Settings, General. Scanning, metadata, playback, and the media-server updates keep
working, and every task, menu item, and button that would change a file says why it will not.
[LIBRARY_ACCESS.md](LIBRARY_ACCESS.md) is the contract.

### The account a new service runs as

A new service runs as `NT AUTHORITY\NetworkService`, which holds no administrator rights. It
reaches a share as the machine account, as LocalSystem does, so what a NAS accepts is the same
under either. Setup grants the service the data root, and Modify on each local folder
the data root names that does not already let it change files: the library folders, which
`libraries-and-connections.json` lists, and the folders `config.json` sets for the database, backups, library lists, trash, temporary files, and transcodes.
A folder on a drive's root usually lets every signed-in account change it already, so the
grant mostly lands on folders under a user profile.

A library added later in a folder that refuses the service, such as one under your user
profile, does not scan until the service can open it. Run Setup again and choose Reinstall
(repair) to grant it.

### The service's own identity

Every grant Setup makes names `NT SERVICE\tabularr`, the service's own identity, rather than
the account it runs as. `install-service.ps1` sets the service's SID type to unrestricted
with `sc.exe sidtype`, and reads it back, so Windows adds that identity to the service's
token and to every process the service starts. Another program running as NetworkService
does not carry it, so it reaches none of the folders Setup granted and cannot stop the
service. The grants are written through .NET rather than icacls, because Windows names the
identity only once the service is registered and icacls refuses a SID it cannot name.

The identity is granted:

- full control of the data root, and of each folder a link below it leads to that Setup closes,
  which a folder where a library is never is;
- Modify on each local folder `config.json` names that does not already let the service
  change files;
- List folder and Synchronize on each folder above one of those that refuses a listing,
  on that folder alone, nearest first, up to the first folder the service can already list;
- the right to stop the service, and read access to a manifest that holds a password.

A folder whose path holds a junction, a symbolic link, or a mount point is granted where the
path leads, because an entry on a link reaches nothing in the folder it names. The link
itself, the folders above it, and the folders above the one it leads to get List folder where
they refuse a listing. A link that leads to a share is left alone, like a UNC path.

Nothing is granted through a link a standard account made, because that account chose where
it leads. The install log names the library and the link. Set the library to the folder the
link leads to, or have an administrator make the link again, then run Setup's repair.

PHP looks each part of a path up in the folder above it, so a granted folder inside
`C:\Users\name` stays unseen while that folder refuses a listing, and so does every folder
inside it. Measured on a Windows 11 lab clone on 2026-11-20, List folder with Synchronize on
each folder above was the smallest grant that let PHP see the folder. Read attributes, List
folder alone, and Read attributes with Synchronize each left it unseen.

A grant on a folder above lets the service read the names, sizes, and dates of everything that
folder holds, such as the files and folders at the top of a user profile. It never lets the
service open a file there, and it carries to nothing below that folder.

`install-service.ps1` records every folder it grants in `granted-folders.txt` beside the
service's manifest, the data root first, and logs each grant into
`C:\ProgramData\Tabularr\logs\install.log`. Removing the service, by an uninstall or by a
switch to the Desktop shape, takes every entry for the identity off each recorded folder and
appends each removal to the same log. A deny entry someone else added stays.

PHP reports a folder Windows keeps the account out of as one that does not exist, for the
folder and everything inside it. `PathReachability::refusesAccess()` tells the two apart by
listing the folder: Windows answers error 5 to a refused account, and 2 or 3 to a missing
folder. The write probe records such a folder as not writable with
`DirectoryWriteProbe::REFUSED_DETAIL`, and every report of it on the service adds the sentence
`ServiceFolderAdvice` owns, which names Setup's repair:

- the Status page's refused library item, and the rows for a library or an app folder that
  cannot be written;
- an Events row when the path is saved, when the presence recheck first finds it refused, and
  when a boot finds an app folder refused for the first time;
- the scan's reason for a root it could not open.

A local folder that takes new files and refuses to delete them gets the same advice, which then
says that the folder does not let the account delete files, because the account is let in.
A share keeps its own advice, because Setup grants nothing on one.

A service an update keeps stays on the account it runs as, because an update is not a request to
move it off the account that reaches its library's share.

## The install-shape question: a service, or your own session

The Windows installer asks, on a page after the destination folder, and a re-run of Setup
is how you change your mind. A fresh install preselects "In My Windows Account". Existing
installs are detected and preselected, so an upgrade keeps whatever it finds.

| | In My Windows Account, the default | As a Windows Service |
|---|---|---|
| Starts | when that account signs in, unless the user turns that off in Settings, Desktop | about two minutes after boot |
| Runs while signed out | no | yes |
| Sees `Z:`, RaiDrive, rclone, Google Drive | yes, what that session sees | never |
| Sees `\\nas\media` | yes, as that user | yes, with an account that can open it |
| Needs administrator rights to start and stop | no | only for an account other than the one that installed it |
| Can install its own updates | no, as below | yes |
| Data root readable by | SYSTEM and Administrators, plus the chosen account | SYSTEM and Administrators |
| Registered as | a "Tabularr" Task Scheduler task and a Startup shortcut | the `tabularr` service, through WinSW |

Keep the default unless the machine has to serve with nobody signed in. It sees every drive
the user sees and needs no account set up, which is what a library on a NAS or a virtual
drive needs. The service runs as a built-in account, which most NAS refuse, so each share then
needs a dedicated account and its password, and no account at all reaches a mapped drive or
a RaiDrive, rclone, or Google Drive mount. Plex Media Server has no service mode on Windows,
so a typical user's Plex is not running before sign-in either, and the Servarr wiki gives
Sonarr users the same advice for the same reason. Pick the service for an always-on machine
whose libraries are on local disks or `\\` paths.

Switching shapes on a re-run is verified rather than assumed. `post-install.ps1` removes the
other supervisor first and then reads the registration back before registering the new one,
refusing to finish if both would survive, because two supervisors is two servers on one port
and one data root. `install-service.ps1 -Uninstall` falls back to `sc delete` and reports a
registration Windows holds until the next reboot as exactly that, exit 4, rather than as a
failure.

Getting the app back after stopping it does not depend on which shape you chose. The in-app
Shut down button leaves no interface to start from, so setup.exe installs a Start menu Start
Tabularr entry, and the tray icon's Start item runs the same script. It works out which
supervisor this machine has, elevates only for a service the account was not granted, waits
for the port, and opens the app.

"In My Windows Account" is the only choice that reaches media behind something only your
session can see, and it is the same thing Plex does on Windows.

The account matters more than it looks. The wizard offers the account running Setup and
lets you change it, because those are not always the same person. Setup requires
administrator rights, so on a machine where you are a standard user it runs as whichever
admin approved the prompt, and registering the task for that account would put the app in a
session that has none of your mounts. Name the account you sign in with.

Three consequences follow:

- The task runs unelevated, and has to. UAC gives an administrator two tokens, and drive
  mappings belong to the unelevated one, which is what `EnableLinkedConnections` exists to
  change. A task set to "run with highest privileges" would stop seeing the `Z:` this shape
  exists to reach, without a word, and only for administrators.
- It therefore cannot start an installer that requires elevation without asking. Install
  Update downloads the release, verifies the SHA-256, and starts `setup.exe` through Windows'
  administrator prompt in the account's own session, so the person there allows it, as
  PACKAGING.md's `WindowsPrompt` route describes.
- The chosen account is granted access to `%ProgramData%\Tabularr`, because the app runs
  as that account and has to read its own `config.json` and database. That folder holds the
  Mercure signing keys, the auth policy, and the login credential, so this is a real widening
  of the default posture, and it is why the default install grants nobody. Switching back to
  the service, or to a different account, takes the grant away again: Setup removes every
  other account's permission on that folder before it re-registers a supervisor, so an
  account you have stopped using does not keep reading your database.

Both shapes run the app at normal process priority. The scheduled task sets this explicitly,
because Task Scheduler's own default is below normal and it is inherited by every `ffmpeg`
the app starts, which would make one shape slower than the other.

Everything else is unchanged: the same payload, the same data root, the same supervisor
(`deploy/run-app.ps1`), the same in-app Restart and Shut down buttons, and the same tray
icon, whose Start, Restart, and Exit items drive the task instead of the service, because a
per-user task is yours to control.

```powershell
# What the installer runs; usable by hand for a repair, from an elevated PowerShell.
deploy\windows\install-logon-task.ps1 `
    -FrankenPhp C:\Progra~1\Media~1\runtime\frankenphp\frankenphp.exe `
    -DataDir    C:\ProgramData\Tabularr `
    -LogonUser  MYPC\me
```

```powershell
# Back to the service, or off it: re-run Setup and pick the other option. Or by hand -
# post-install.ps1 removes whichever shape it is not registering.
deploy\windows\installer\post-install.ps1 -AppDir "C:\Program Files\Tabularr" `
    -DataDir C:\ProgramData\Tabularr -Shape desktop -LogonUser MYPC\me -StartAtLogon
```

A silent install picks a shape too, with `/SHAPE=desktop /LOGONUSER=MYPC\me` on setup.exe's
command line. `/MODE=` from the older installer is still read, so an unattended script
written against it keeps working. With neither given, an unattended upgrade keeps both the
shape and the account already registered, because Setup reads them off the installed task
rather than assuming whoever launched it. A fresh unattended install with neither takes the
Desktop shape for the signed-in user, and the service when Setup runs with nobody signed
in, as SYSTEM under a deployment tool does.

There is one installation per machine rather than one per user. The task is registered
for exactly one account, and a second user signing in does not get a second copy. There is
one port and one data root, and two servers sharing them is a broken install rather than a
degraded one. This is about which session the app runs in and not about who may use it:
everyone on the network reaches the same instance at `http://<machine>:7676/` however they
are signed in, as long as the chosen account is logged on.

If you want it up before anyone signs in, that is what the service shape is for. Windows
auto-logon (`netplwiz`, or `AutoAdminLogon` in the registry) will also do it, and some people
run a media box that way, but it stores a password on the machine and leaves the desktop
unlocked at boot, so it is a security trade to make on your own terms. The installer neither
configures nor recommends it.

The supervisor's own output goes to different places by shape. The service has WinSW to
capture it. The Desktop shape has nothing to capture it and no console to print to, so
`run-app.ps1` writes it to `%ProgramData%\Tabularr\logs\tabularr.out.log`, with the
server's own streams in `tabularr.server.out.log` and `tabularr.server.err.log`
beside it, and the previous launch's pair as `.1`. Those are the first place to look when the
icon says "not running" and you want to know why. The application's own log is `app.log`.

### Setup names the libraries the service would miss

Leaving the shape page with the service chosen, Setup lists every library the service cannot
see, by name and path, and asks whether to use the service anyway. No keeps the wizard on the
page. The list says which share a mapped letter stands for when the user's registry records
it, and the message names both fixes: the share's own path in Settings, Libraries, or In My
Windows Account.

Setup decides with the service's own view rather than the user's. `list-library-paths.ps1`
reads the library paths from the data root's `libraries-and-connections.json`, or from its
`config.json` while there is no copy yet, as after a version that kept them there, and `PathOutOfServiceReach` in
`service-reach.iss` flags a path on a drive letter that `QueryDosDeviceW` cannot find under
`Global\`. That namespace holds local disks and mounts made by SYSTEM, which is what a
service sees, and an elevated Setup gets the same answer as the service would. Measured on
2026-11-08: the local disks resolved there, and an SMB mapping and two RaiDrive letters did
not. A UNC path is not judged, because only the share can say whether the service's account
may open it.

A silent install has nobody to ask, so it writes the same list to the Setup log. A data root
with no `config.json` is a fresh install, and Setup lists nothing.

The app says it too, for a library added after Setup or a service install that predates the
warning. On a service, Settings, Status names each library whose drive letter the service
cannot see, with the same two fixes, instead of calling the folder missing. The row clears
within a minute of the path changing.

## Will my mount work?

Apply the rule that whoever creates the mount decides who sees it, and the answers fall
out. Rows marked measured are results, and the rest are reasoning from the mechanism. Where a row
says no for the service, "In My Windows Account" is the fix.

| Mount | Service | In My Windows Account |
|---|---|---|
| Local disk (`D:\Media`) | yes | yes |
| SMB share by UNC (`\\nas\media`) | yes, with an account that can open it | yes |
| SMB share by drive letter (`T:`) | no, and the app offers the UNC behind it | yes |
| VirtualBox shared folder | yes, measured. VBoxService runs as SYSTEM, so the mapping is global. | yes |
| RaiDrive free, a CBFS virtual drive | no, measured, and its own `\\RaiDrive-...` name is no better | yes |
| RaiDrive paid "local disk" mode | yes by the vendor's claim, unmeasured. A global mount is what the paid tier sells. | yes |
| rclone `mount` you started | no, unmeasured. WinFsp mounts per session by default. | yes |
| rclone mounted as a service or a SYSTEM task | yes, unmeasured, by the same rule | yes |
| Google Drive for desktop | no, unmeasured. It is a per-user client. | yes |
| OneDrive | partly, unmeasured. The folder is a real path a service can read, and a dehydrated placeholder hydrates only while the sync engine runs. | yes |

For anything headless, the durable answer is a mount created by something running as
SYSTEM, usually rclone as a service, rather than a user-session tool the app has to be moved
to reach.

## Things to know before you commit to it

- Monitoring for changes works on a UNC path when the service account can open the share and
  the server supports change notification. A Windows server reports every change. A Samba
  server reports a change made through SMB, and a change made on the server itself only
  directly in the share's top folder. A file written through Samba reports nothing when its
  write ends, so its size and media details can be read mid-write and stay stale until the
  next scan. Keep a scheduled scan for every share. Under a built-in account the watcher leaves
  share paths out and watches local ones. [FILESYSTEM_WATCHING.md](FILESYSTEM_WATCHING.md)
  has the full table.
- Scans get slower, and mediainfo much slower. Every file is opened over SMB, and
  `mediainfo` and `ffprobe` read headers and, for a completeness probe, seek near the end of
  the file. Budget for it before pointing a scan at a large library over Wi-Fi.
- A sleeping NAS looks like a deleted library. A missing library path is a warning at boot
  and a failed run for the library scan, never a fatal one, but the Settings page refuses to
  save or re-save a path while the share is down, because it verifies existence at the point
  of entry. The refusal offers *Add Anyway*, which saves that one path as it is, and
  `ConfigNormalizer` exempts only the paths a person acknowledged that way, so another broken
  path in the same save is still refused. Otherwise wake the share first.
- Boot ordering matters. The service is `delayedAutoStart`, which is the reason it comes up
  after the network rather than alongside it. A NAS that takes minutes to wake can still
  lose the first scheduled scan after a reboot.
- `MAX_PATH` arrives sooner. A deep tree under a long UNC prefix passes 260 characters sooner
  than the same tree on `D:\`. The scan opens a share's folders in the spelling
  `//./UNC/server/share/...`, which PHP opens past that length, and external tools receive the
  `\\?\UNC\` form. `LongPathsEnabled` changes neither, measured on Windows 11. A file the scan
  still cannot open is counted in its closing line, and shorter names are the remedy.
- A Samba share whose server changes files itself, such as a Tabularr, Sonarr, or Plex on the NAS,
  gives a Windows client old bytes. With Samba's defaults the client keeps a lease on a file it read,
  the server never breaks it for its own change, and the client then reads the old content under the
  new size for as long as it keeps opening the file, over 75 seconds measured. `kernel oplocks = yes`
  or `oplocks = no` in the share's section of `smb.conf` ends it, both measured on the Samba of
  Debian 13 with a Windows 11 client. The app refuses an NFO file whose bytes are not of its size,
  and reads it again later, which catches a change of size and no other.
- A share follows a symlink. Samba presents a link to a folder as a real folder, so a link to
  a folder above it is a loop. The scan indexes a folder it reaches again once, under the first
  path, and logs the second path at notice level.
- Keep the app's own directories local. The data root, the databases, the trash, and the
  transcode directory stay on a local disk, because SQLite over SMB is a corruption risk,
  and the same warning that forbids opening the databases over a remote mount applies here.
- Two libraries can be one tree. The UNC path and a mapped drive's path are the same folder
  under two names, and configuring both is how a library double-counts. The path dialog
  says when a new path is inside a library path, holds one, or is one already.
- The case you type is not always the case the share reports. A VirtualBox shared folder
  answers as `\\VBOXSVR\Z_DRIVE` however you spelled it, and SMB servers generally return
  their own canonical casing. That does not matter to the filesystem, because Windows is
  case-insensitive, and it does not matter to matching either: library ownership is a
  filesystem-identity question, and a path is resolved but never re-cased
  (`PathNormalizer::resolveReal()`). It is worth knowing anyway, because a share that
  reports its own casing is why the log can show you a spelling you never typed.
- A Mac asks before the app reads a share. The first open of a path under `/Volumes` shows a
  privacy prompt that names Tabularr, and a scan waits 2 min for someone to answer it, then
  goes on without that share and keeps its rows. After Don't
  Allow, every read fails with EPERM, not EACCES, so `PathState::PrivacyRefused` gets its own
  sentence that names the Network Volumes switch in Files & Folders rather than the folder's
  permissions. `UnreachableRootGuard` reads a Mac's mounts from the `mount` listing, so a
  share mounted inside a library folder is a root of its own, and it treats each
  `/Volumes/<name>` as its own root even when the listing names no share there. A volume
  that is not connected is named as not mounted rather than misspelled. The Mac's SMB client also reports names in decomposed
  Unicode whatever the server stores, so rows from such a share hold the decomposed spelling.
  While a share unmounts, its mount point stays for a moment as a folder no one may list, on
  the same device as `/Volumes`. `PathReachability::isEmptyMacMountPoint()` names it, and the
  watcher, the scan's scope, and the path sentences read it as nothing mounted. While the
  privacy prompt waits, the path dialog asks through a `PathAnswerProbe` child and says after
  3 s that the folder has not answered, with Check Again, rather than holding the request.
  The child gets the same 3 s to start. One not started by then leaves the folder not checked
  yet, with Check Again, and the request never asks the folder itself, so the dialog waits at
  most 6 s on a busy computer.
  A waiting prompt and a silent share look the same, so every sentence about a silent
  `/Volumes`, Documents, Desktop, or Downloads path on a Mac adds that macOS may be asking on
  the Mac's screen and that a share that is not answering looks the same, through
  `PathReachability::privacyPromptHint()`. That covers the scan, the watcher, a waiting task,
  and the path dialog, and none of them reads as only a prompt. All measured on macOS 27 with an SMB share served by a macOS 15 guest on
  2026-11-11.
- A share that stops answering never holds a page. A request that reads a library path asks
  a share from a child process, `bin/disk-answer.php`, and waits at most 3 s, where a stat in
  the request itself waits out the mount's timeout. On Linux and macOS a child that answered
  stays for 15 s and answers the next request for the same share, so a player seeking through
  a film on a share starts no process per request. The server ends a kept child older than
  15 s after its next request, and the child ends itself after 20 s without a question. Each web
  worker keeps at most one child per share, about 33 MB of its own memory each, so two workers
  and four shares kept 8 children and 254 MB at most under a seeking player and sixteen tabs,
  measured on Debian 13 on 2026-11-12. A worker that serves no further request keeps a child
  that ended itself as a defunct process, which holds no memory, until it serves one. Windows
  starts a child per request. A share that gives no answer reads as not
  answering, and the page says so without asking it again. The child says it is ready before
  it touches the share, and a share is marked only when its child asked it for 250 ms or more
  and gave no answer at all. A child that answered some of its questions marks nothing, because
  a busy share still answers, and the questions it had not reached get no answer. A child that
  answered its stats and then waits on a read marks its share all the same, because a Mac's
  SMB client answers a stat from its cache after the server goes silent and holds the open.
  Its watch asks that read, so the play it refused marks the share and the next play is refused
  at once rather than waiting 3 s again. The Media Table waits 1 s rather than 3 s for each
  block of rows and shows a row the share had not answered for unchecked, as on a share that
  is not answering. On a Windows SMB share read by eight processes on 2026-11-21, a block of
  200 stats took 13 to 28 s, and the old rule marked the share at every block, so the mark
  flapped and each flap held a request 3 s. Each wait counts from the request's question, so
  the time Windows takes to start the child on a busy computer is part of it.
  A local disk is asked in the request's own process, and an answer from it marks nothing
  however long it took, because a busy disk still serves its files. On 2026-12-08 a ZFS pool on
  a server's own disks, busy with a library scan and three subtitle tasks, took 311 ms for one
  stat, and the mark that answer used to set refused every file of the library to Edit
  Subtitles and to playback for five minutes.
  A child that had not started within the 3 s leaves that page's answer out and marks nothing,
  because with three busy processes per core a Windows PHP start took a median 6 s on
  2026-11-12, and every such start marked a healthy share. The child that ran out of patience
  stays to watch the share, so the first request after the share answers again reads it as
  answering. A Windows child closes its output before it exits, because Windows drops what a
  child wrote and the server had not read from a socket the exit closes. The watch reads the
  answer whenever it is next asked, and the child is gone at once, so another thread or task
  process that finds the watch gone asks the share itself. While the watch still waits, the
  share has not answered, so its 5-minute mark is renewed rather than asked again: a share
  that stays silent holds one request 3 s once and keeps one child on it. A watch gives up
  once it has waited the whole 5 minutes. That proves the share still silent, so the mark is
  renewed and a new watch starts. Only a mark that could keep no watch expires and is asked
  again with the 3 s wait. Every PHP thread of the web server and every task process reads
  the same mark, which `App\Core\Files\SilentShares` keeps as one small file per share under
  the data root's `runtime/silent-shares/` folder.
  The record names the watch's pid and when that process started, so a record left by a
  server that stopped is not held by another process that took the pid since.
  Each thread keeps its own marks in memory, so before that record a thread that had not yet
  met the share waited the 3 s again and started a child of its own. A thread that finds the
  watch has ended asks the share with a 0.5 s patience. A share that answers again then reads
  as answering at once, and a child still asking becomes the new watch. A child ended while it waits in the kernel is reaped by
  a later end rather than left a zombie. A share that fails its calls at once, as the Windows SMB client does after its first
  timeout, reads as not answering too, because the child says a path is missing only once the
  share's root opens or its server refuses a connection. A Linux share that unmounted leaves
  its empty mount point, which opens, so a file under a folder where a scan would keep the
  share's rows reads as not answering too: an `/etc/fstab` or systemd `.mount` point without its
  indexed files, a mount a scan recorded that is now an empty folder, an automount with
  nothing mounted over it, or a library or work folder that is missing or lists nothing while
  files are indexed under it, as a share mounted by hand on the library folder itself leaves. A
  missing work folder with nothing indexed under it is gone instead, so a move into it makes its
  folders, but only while the nearest folder above it that is there opens and lists something,
  because an empty one is what a share that is not mounted leaves, even one no scan saw mounted.
  An upload asks again with each chunk. A path counts as a share when
  it is a UNC path, a mapped network drive, a network mount such as CIFS or NFS, a systemd or
  autofs automount point, mounted or idle, or a `/Volumes` path on a Mac, and a local disk is
  asked in the request. An idle automount waits for its share to mount on first access, which
  systemd gives 90 s. A request reads a share's files in its
  own process only after the share has just answered. A file that is playing or downloading
  still waits when its share drops mid-transfer, and under FrankenPHP the web server streams
  it rather than PHP (`App\Web\Http\FileHandoff`), so however many streams wait, every page
  keeps answering. A background task asks the disk
  itself and waits for a sleeping share to wake.
- A share can drop mid-scan. A root that stops answering or empties while the scan walks it
  keeps every row the walk had not reached, as
  [LIBRARY_SCAN_CONTRACT.md](LIBRARY_SCAN_CONTRACT.md#a-root-that-goes-away-during-the-scan)
  describes.
- A Linux SMB mount whose server stops answering stays mounted for minutes. Measured on Debian 13
  on 2026-11-27 with a soft CIFS mount, a stat waited over 30 s for about 3.5 minutes and then
  failed with EHOSTDOWN after 10 to 20 s, and at times the mount point opened and listed nothing
  with no error. `ScanScopeResolver` keeps the rows of such an empty folder by the empty-root rule
  and, because `ShareMountPoints::isOnMountedShare()` finds a network mount there, says the share
  lists nothing rather than that it looks unmounted. A library path that is itself a share's mount
  point and does not open is named with `PathReachability::unansweredMessage()`, as a share that
  did not answer, rather than as a folder that does not exist. Once the client has marked the
  server down, each stat fails after 10.24 s, measured on Debian 13 on 2026-12-03, which ends the
  child that asks about a path as an answer would. `PathSilences::answeredLate()` names such an
  answer, one that came only after the pass that asked had stopped waiting, and the checks of the
  library paths in the background runner leave those paths for their next pass rather than stat
  each one in the runner, which held it for 4 minutes with 23 library paths on the share. The
  folder watcher does the same with a watched folder and with the look at a folder's settling
  files, so a watched folder whose question ends late keeps what the last check knew about it
  until a question answers in time.
- At startup, before the database opens, a library path that is missing below a folder that
  exists is named with both readings: the folder was renamed, moved, or misspelled, or a share
  mounted on the folder above it is not mounted now. `DirectoryValidator` passes `mountsUnknown`
  to `PathReachability::explain()`, because the mount a scan recorded is in the database, and
  the next library scan of the path says which reading holds.
- A copy to or from such a share waits in the kernel until the bytes it handed over are sent
  or given up, which can take many minutes. The copy then fails with a sentence that names the
  share and says what to do, because `PathReachability::isLostShareError()` reads the error as a
  share that stopped answering. [FILE_TRANSFER.md](FILE_TRANSFER.md#a-share-that-stops-answering-during-a-copy)
  has the measured waits.
- Your configured spelling is the one that gets stored. Whatever casing a share reports, and
  whatever casing you paste into the path-scan box, a scan writes its rows using the library
  path as you configured it, with the filesystem's own casing below that root
  (`App\Config\LibraryPathSpelling`). That is what keeps a scan of one folder from
  re-indexing files a library-wide scan already stored. A task run on a folder reads the
  library and walks the folder under that stored spelling too, so a folder typed in another case
  lists its files, on a Linux share that finds names in any case as well.
  Separators are a settled and separate convention, because stored paths use `/` throughout,
  so the same file gets the same path no matter which folder a scan was pointed at, as
  [PATHS.md](PATHS.md) describes.

## When the app cannot write to a share

A share can be readable and not writable, and no permission bit says so reliably.
`is_writable()` answers from the mode bits, so it says yes for an NFS export that squashes
the app's uid, yes for a Windows folder whose ACL denies the service account, and whatever
the mount reports for an SMB share mounted read only. The app therefore writes a small file
into a library path when the path is saved on Settings, Libraries, reads it back, deletes it, and
records what happened, so you hear about it when you configure the library rather than after the
first task fails.

A root that refuses the write becomes a Warning on Settings, Status naming the path, and the
app treats that library as read only until a later probe succeeds. Every control a read-only
library disables is disabled here too, carrying "Tabularr cannot write to this library" as
the reason, and the path on Settings, Libraries has a warning beside it with the operating
system's own words in the tooltip.

There are two fixes and the row offers both:

- Mark the library read only, on Settings, Libraries, if the share is meant to be read only.
  The row clears at once, because a library you chose to leave alone is not a fault.
- Fix the ownership and permissions on the server, in which case the next scan clears the
  row on its own. In a container the app also has to be a member of the group that owns the
  files, which is what `PGID` is for.

A share can also take new files and refuse their delete, as a drop box does. Tabularr treats
it as not writable, because every task that replaces a file deletes one, and the row of its
own says that Tabularr can add files to the folder but not delete them. Its fix is the delete
permission on the server, such as Modify on a Windows share. The test files the refused delete
left start with `.write-probe-` and are safe to delete. Once the share allows deletes, the next
probe removes the ones an hour old.

An unreachable share is not a share that refuses. A root the app could not probe in time is
recorded as not checked rather than as unwritable, and a root nobody has measured is treated
as writable, so a fresh install refuses nothing until it has something to go on. A write
that fails anyway fails with the operating system's message.

## How the app matches your files to Sonarr, Radarr, Plex, Jellyfin, and Emby

Every one of these services describes your library in its own paths. Radarr on a Linux box
says `/srv/library/media/Videos/Anime/…`, and this app, running on Windows against the same
share, says `Z:/Videos/Anime/…`. Nothing in either path says they are the same file, so a
path mapping, under Settings, Connections and the connection's action menu, is what joins
them.

There are three separate matching questions, and they do not all depend on the mapping:

| What is being matched | How | Needs a path mapping? |
|---|---|---|
| A title to a Sonarr, Radarr, or Lidarr entry | The stored ID of an earlier match, the `{tmdb-...}` or `{tvdb-...}` token in the folder name, the service's import history, and failing those a path match against the service's catalog | Yes. Every route takes an entry only where the service's path of it, mapped, is the title's folder. |
| A file to a `mediamanager_files` row, for quality, custom formats, release group, and edition | Exact path equality | Yes. Without one, nothing matches. |
| A media server library to your library | The library's locations, mapped, overlapping a configured library path, then exact path equality per file | Yes, unless both see identical paths |

A missing or wrong mapping leaves the titles of the folders it covers without a match. A
connection that has none of the titles of a library folder, or none of any, gets a warning on
the Events page and in the run's closing line. Where the service's own list holds those titles,
found by their TMDB or TheTVDB ID, at a path that leads to no folder Tabularr can see, the warning
names that path and the titles stay managed by the service, because the mapping is what is wrong
([`ServarrTitlesElsewhere`](../src/Connections/Servarr/Resolution/ServarrTitlesElsewhere.php)).
Where the list does not hold them, they are titles nobody added there, and no warning is written.
A scan also warns when a connection returned file records and matched none of them, and a media
server that could not overlap any of your libraries names the comparison it failed.

A file record that names a file this app indexed and has since seen leave is stale rather than
mismapped. A file renamed or moved outside Sonarr, Radarr, or Lidarr keeps its old record until
that manager rescans the title, and the old path, mapped, is exactly the place the app indexed.
Such a record counts toward neither side of the warning, and only records that name no file the
app ever indexed can raise it.

One remote path may have several local answers. If a server keeps everything under
`/srv/library/media` and this machine reaches parts of that tree through `Z:`, `V:` and a UNC
share, add all three rows with the same remote prefix. Each is tried
([`PathMapper::toLocalCandidates()`](../src/Config/Model/PathMapper.php)), and the one
that names a file you indexed wins.

A mapping does not fix case, because path matching is case-insensitive and a stored path
keeps your configured spelling. It does not fix separators either: translate to whichever
style the local path uses and the app normalizes the rest.

### Setting one up

The dialog does not ask you to type both halves. It lists the folders the service itself
reports, which are Sonarr, Radarr, and Lidarr root folders, Plex section locations, and
Jellyfin and Emby virtual folders, and asks only where each one is on this machine, offering
your configured library paths and their parent folders as suggestions. Leave a row blank when
both sides already agree on the path. If the service is switched off the rows are still
there to fill in by hand, because discovery is a convenience rather than a requirement.

They are stored in their connection's row in the database, as `path_mappings` in its
settings, so they travel with the connection they belong to, in a backup and in the copy of the
libraries and the connections, which a new database imports with every mapping.

The local path, the one you already know because you typed it into a library, is on the
left, and the path the service reports is on the right. The arrow between them points both
ways on purpose: the rule says the two names are the same folder, and the code reads it in
whichever direction the question needs.

"Test Mappings" in the same dialog puts each rule to two sources of evidence and reports one
of three verdicts:

| The index says | The disk says | Verdict |
|---|---|---|
| n files | not asked | the rule works, and those files are indexed here |
| nothing | the folder is there | the rule is right, and nothing under it is in a library here |
| nothing | no such folder | the rule translates to a path this machine does not have |

Only the third is a fault, and it is the only one shown as a warning, with the reason where
there is one, because "drive Z: is invisible to this process" is a different repair from
"that folder is missing", and on a service install it is the likely one.

The middle row is why the disk is consulted at all. Counting indexed files alone gives two
answers to a three-way question, so a Sonarr whose nineteen series folders are all
translated perfectly, but none of whose folders this app indexes, would report "0 of 19
folders resolve to files here (0 files in total)" with nothing wrong and no evidence to say
so. Folders the service reports that this machine does not have are still listed, and are
usually fine: a Plex server with thirty-five language sections against a library that
indexes two reports thirty-three it holds nothing for.

### Turning a path's media servers off entirely

Each library path, under Settings, Libraries and editing a path, checks the Plex, Jellyfin, or
Emby connections that serve it. With none checked, no media server decorates that path or
receives its scan requests, whatever its own libraries include. A checked server still reads
only the parts of the path its own library folders hold. The Servers column of the path table
shows the choice.

Once the path names a folder, the dialog asks each server which folders its libraries hold,
maps them through the connection's path mappings, and shows the answer on the server's card.
A new path, or a saved path whose text changed, gets the servers that hold the folder or part
of it checked. A saved path opened without a change keeps its check marks. A server that cannot be
reached is never checked by the dialog and can still be checked by hand.

A media server added later joins no path by itself. Once a new Plex, Jellyfin, or Emby
connection is saved, its dialog goes on to a Library paths step that lists every library path
with that server's answer, and checks the paths it holds or holds part of. Add names the server
on the checked paths in one config.json save, and Skip leaves every path as it was. Editing an
existing server shows no such step.

## Where this is enforced in code

| Surface | File |
|---|---|
| Live hint while typing a path | `LibraryController::validatePath()`, which asks a `PathAnswerProbe` first |
| Save-time rejection | `ConfigNormalizer::normalizeLibraryPaths()` (`requirePathsExist`) |
| Boot-time warning | `DirectoryValidator::validate()` |
| The explanation all three share | `App\Core\Utils\PathReachability` |
| What a drive letter maps to | `App\Core\Utils\DriveLetterResolver` (registry, not the mount table) |
| The status line and its two buttons | `App\Web\Presenters\PathStatusPresenter` |
| Honoring an "Add anyway" | `LibraryController::acknowledgedPaths()` then `saveLibraries(acknowledgedPaths:)` |
| Which configured paths are unreachable | `LibraryController::pathReachability()` (lazy, never on render) |
| Saying a scan skipped a root | `App\Library\Scanner\ScanOutcomeSentence` |
| Keeping the rows of a root lost mid-scan | `ScannedFilePipeline::finalizeMissingFiles()` |
| Telling a Mac's privacy refusal from a permission | `PathReachability::isPrivacyRefusal()` and `privacyAdvice()` |
| The install shape choice | `deploy\windows\installer\tabularr.iss` (wizard) then `post-install.ps1 -Shape` |
| Setup's list of libraries the service cannot see | `ConfirmServiceReach()` in `tabularr.iss`, `list-library-paths.ps1`, then `PathOutOfServiceReach` in `service-reach.iss` |
| The Status row naming those libraries | `MissingLibraryRootHealthCheck`, reading `LibraryRootWriteVerifier::DRIVE_INVISIBLE_DETAIL` |
| Registering the per-user task | `deploy\windows\install-logon-task.ps1` + `tabularr-task.xml` |
| Which shape this process runs in | `App\Core\Lifecycle\InstallShape` (`APP_INSTALL_SHAPE`, set by `run-app.ps1`) |
| Refusing to self-update unelevated | `App\Updates\UpdateInstaller::handOffReason()`, which reads `App\Core\Lifecycle\AdministratorToken` |
| Resolving a path without re-spelling it | `App\Core\Utils\PathNormalizer::resolveReal()` |
| Case-insensitive library ownership | `App\Config\LibraryPathMatcher::match()` |
| The spelling a scan stores and scopes by | `App\Config\LibraryPathSpelling` |
| Translating a service's paths to yours | `App\Config\Model\PathMapper` (`toLocalCandidates()` / `toRemoteCandidates()`) |
| The one canonical spelling of a mapping prefix | `PathMapper::normalizePrefix()`, enforced by `ConfigNormalizer::normalizePathMappings()`; mirrored on blur by `normalizePathPrefix()` in `settings-connections.js` |
| Reading and writing the rules | `App\Connections\Registry\ConnectionPathMappingStore` (the connection's row, keyed by its key) |
| Asking a service which folders it holds | `App\Web\Services\ConnectionRootFolderProbe` |
| "Test Mappings" | `App\Web\Services\ConnectionPathMappingReport` |
| Asking the disk whether a translated path exists | `App\Core\Utils\LocalDirectoryProbe` (memoised per report, never on the service), after `UnreachableRootGuard` |
| Keeping a request off a silent share | `UnreachableRootGuard::ask()`, which hands a share's questions to `App\Core\Files\DiskQuestions` and `bin/disk-answer.php` |
| The questions a request asks the disk | `App\Core\Files\DiskOps` |
| Telling a missing path from a share that fails at once | `App\Core\Files\ShareRootCheck` |
| Containment and listing for a request | `LibraryPathGuard::bounded()` |
| The media servers that serve a path, and None | `LibraryPath::$mediaServers` then `MediaServerPathPolicy::pathsFor()` |
| Which media servers hold a path the dialog names | `App\Web\Services\MediaServerFolderCheck` |
| Which library paths a new media server holds, and adding it to them | `MediaServerFolderCheck::forConnection()`, then `LibrariesAndConnectionsSave::addMediaServerToPaths()` |
| Whether a Web URL leads to the right service | `App\Web\Services\WebUrlIdentityProbe` (advisory) beside `WebUrlValidator` (blocking) |
| Matching a Sonarr/Radarr file to yours | `ServarrFileSync::syncFiles()` then `MediaManagerSatelliteRepository::findMediaFileIdAmongPaths()` |
| Saying a connection matched no files | `ServarrSyncService::warnIfNoFileMatched()` |
| Saying a media server overlapped nothing | `App\MediaServer\Support\MediaServerOverlapDiagnostic` |
| Reading a path past `MAX_PATH` with an external tool | `App\Core\Process\WindowsLongPath` |
| A lane child's memory ceiling | `LaneSupervisor::MEMORY_LIMIT_ENV` then `bin/scan-enrich.php` |

A settings bundle import and a backup restore pass `requirePathsExist: false`, because they
routinely land on a host whose media is not mounted yet, and they report the unresolvable
paths instead of refusing the whole import.
