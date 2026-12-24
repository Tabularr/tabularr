; Inno Setup script for Tabularr (Windows).
;
; Compiled by deploy\windows\installer\build-installer.ps1, which stages the payload and
; passes the version in. Do not run ISCC on this file directly, because it expects a staging
; directory the build script produces.
;
; The user gets one setup.exe. FrankenPHP, WinSW and the app's vendor/ are all in the
; payload, so nothing is installed separately and no runtime has to be present. The media
; tools, ffmpeg, mediainfo and mkvtoolnix, are the exception. See the External tools note in
; the finished-page text.

#ifndef AppVersion
  #define AppVersion "0.0.0"
#endif
#ifndef DbSchemaVersion
  #define DbSchemaVersion "0"
#endif
#ifndef DbMinimumSchemaVersion
  #define DbMinimumSchemaVersion "0"
#endif
#ifndef ConfigSchemaVersion
  #define ConfigSchemaVersion "0"
#endif
#ifndef StageDir
  #define StageDir "stage"
#endif
#ifndef OutputDir
  #define OutputDir "dist"
#endif

#define AppName "Tabularr"
; AppVersion::AUTHOR and AppVersion::WEBSITE, which LicenseDeclarationTest holds this to.
#define AppPublisher "Christian Malazarte"
#define AppURL "https://tabularr.com"
; The four numbers of the version, which is all a Windows file version holds.
#define AppNumericVersion Copy(AppVersion, 1, Pos("-", AppVersion + "-") - 1)
; Split so the GUID is stated once. [Setup] needs the doubled brace, which is Inno's escape
; for a literal '{' in a directive value, while [Code] needs the plain form to build the
; uninstall registry key, and a second copy of a GUID is a second thing to get wrong.
#define AppIdRaw "861B5BB2-6984-4D7A-81D9-9DE43CBCCFAF"
#define AppId "{{" + AppIdRaw + "}"
#define ServiceName "tabularr"
; The scheduled task the Desktop install shape registers. It is stated once here, once in
; deploy\windows\install-logon-task.ps1's -TaskName default and once in the tray, and
; Tests\Unit\Deployment\LogonTaskDeploymentTest holds the three together.
#define TaskName "Tabularr"
#define DefaultPort "7676"
; The app's icon. setup.exe carries the .ico brand/logo/icons.py writes from the logo kit, the
; same file Tauri builds into TabularrShell.exe. Everything installed points at the exe, so
; the uninstall entry and every shortcut show the mark the window shows.
#define SetupIcon SourcePath + "..\..\..\desktop\icons\icon.ico"
#define AppIcon "{app}\deploy\windows\shell\TabularrShell.exe"
; The folder a shortcut starts its program in. Windows cannot remove a folder that a process has as
; its working folder, so one in {app} would leave that folder behind after an uninstall.
#define UserFolder "%USERPROFILE%"
; The first build whose fresh Desktop install writes the "start the Server when I sign in"
; shortcut. Every build before it left a new Desktop install without one, so an absent
; shortcut on those installs records no decision. The upgrade past this version writes it
; once, and from then on an absent shortcut is the answer the user gave in Settings.
; See deploy\windows\README.md, "Why on-by-default is right".
#define SignInDefaultSinceVersion "0.1.0.3900-beta"

[Setup]
AppId={#AppId}
AppName={#AppName}
AppVersion={#AppVersion}
AppVerName={#AppName} {#AppVersion}
AppPublisher={#AppPublisher}
AppPublisherURL={#AppURL}
AppSupportURL={#AppURL}/guides
AppUpdatesURL={#AppURL}/download
AppCopyright=Copyright (C) 2023-2026 {#AppPublisher}
VersionInfoCompany={#AppPublisher}
VersionInfoProductName={#AppName}
VersionInfoProductTextVersion={#AppVersion}
VersionInfoVersion={#AppNumericVersion}
DefaultDirName={autopf}\{#AppName}
DefaultGroupName={#AppName}
UninstallDisplayName={#AppName}
SetupIconFile={#SetupIcon}
UninstallDisplayIcon={#AppIcon}
OutputDir={#OutputDir}
OutputBaseFilename=Tabularr-{#AppVersion}-setup
Compression=lzma2/max
SolidCompression=yes
; Registering the service and locking %ProgramData%\Tabularr down need administrator
; rights. Asking up front beats failing in the middle of a post-install step.
PrivilegesRequired=admin
ArchitecturesInstallIn64BitMode=x64compatible
ArchitecturesAllowed=x64compatible
WizardStyle=modern
DisableProgramGroupPage=yes
; The GPL page. LICENSE is in the staged payload, so the file the wizard shows is the copy
; the install lands in {app}. Inno reads plain text here and needs no RTF conversion.
LicenseFile={#StageDir}\LICENSE
; Re-running the installer, to repair or to upgrade, lands on the tree it is replacing
; rather than forking a second install under a freshly chosen directory.
UsePreviousAppDir=yes
; A signed build defines SignSetup and passes ISCC a sign tool named tabularr, which runs
; sign-file.ps1, so ISCC signs the uninstaller it embeds and then Setup itself, and Windows
; names the publisher on both. A build without a signing file defines neither.
#ifdef SignSetup
SignTool=tabularr
SignedUninstaller=yes
#endif

[Languages]
Name: "english"; MessagesFile: "compiler:Default.isl"

[Tasks]
; The tray indicator is opt-out rather than mandatory. It is a convenience, and on a headless
; box, which plenty of installs of a server are, it is overhead. The supervisor does not
; depend on it.
;
; It is offered in both shapes, and the Desktop shape needs it most. A window and its taskbar
; button answer the question only while a window is open, and the window is not what runs the
; Server: that is a background process under a scheduled task, and it outlives the window.
; Closing the last window leaves it running unless the user turned that off in
; Settings > Desktop, and a code fault or somebody ending TabularrShell.exe from Task
; Manager has the same result. What is left is a Server serving a library with nothing else
; on screen saying so and nothing else offering to stop it. The offer is therefore the same
; in both shapes, checked by default, and declinable like the desktop shortcut beside it.
;
; What the icon means is identical everywhere, because it reports on the Server rather than
; on the window.
Name: "trayicon"; Description: "Show a Tabularr icon in the notification area"; GroupDescription: "Optional:"

; The desktop shortcut, offered in both shapes and checked by default.
;
; Creating one unconditionally is wrong, because a desktop icon is a matter of taste and
; Windows installers have asked this question for thirty years. Creating none is wrong too,
; because when the app has been shut down and the tray was declined or closed there is
; nothing on the desktop that starts it again.
;
; It points at the window in both shapes. See [Icons]. The shell does the right thing from a
; cold machine: it probes the port, starts the Server itself when it owns it, and attaches
; when it does not.
Name: "desktopicon"; Description: "Create a desktop shortcut"; GroupDescription: "Optional:"

; Windows' 260-character path limit, which a library walks into.
;
; A fresh install walked 942 files and could index 905. The other 37 had paths of 260
; characters or more, and each vanished from the library with nothing but a per-file line in
; the log. Film folders named "<Long Title> (2019) {tmdb-nnnnnn}" holding a file named the
; same again plus the release tags reach 260 characters without trying.
;
; The app cannot work around it in code. The directory walk lists those files, because it
; reads names relative to an open directory, and only the assembled absolute path fails to
; open, because PHP rejects a \\?\-prefixed path in its own stream layer at any length. The
; machine setting is the fix, and this is the one moment the installer can offer it.
;
; It is hidden entirely through Check: when it is already on, rather than shown checked and
; inert, because there is nothing to offer a machine that has it. It is not reverted on
; uninstall, because other software may be relying on it by then.
;
; It is selected by default, so an unattended install, under /VERYSILENT and every upgrade
; run that way, turns a machine-wide Windows setting on without anyone seeing the checkbox.
; The alternative is an install that keeps losing files for a limit the setting exists to
; lift, and this is the moment the installer has the rights to fix it. Adding
; "Flags: unchecked" is the whole change if that trade is revisited.
Name: "longpaths"; Description: "Allow file paths longer than 260 characters (Windows system setting)"; GroupDescription: "Optional:"; Check: not LongPathsAlreadyEnabled

; The media tools, checked by default, because an install without them can index a library and
; cannot process one, and hunting down three separate downloads is what this replaces.
;
; They are downloaded at install time rather than carried in setup.exe, which keeps this
; installer at about 45 MB, leaves each project's security updates with the project, and
; redistributes nothing. The sizes are named in the descriptions because the user is about to
; wait for them, and an unexplained multi-minute pause during setup reads as a hang.
;
; Each is non-fatal. A machine with no internet connection during setup still has to finish
; with a working app, and the same tools are one click away later in Settings. See
; PACKAGING.md "Media tools".
;
; Checked by default is the right default and the wrong presentation on a machine that already
; has these, where the wizard offers to download three tools that are installed with no sign
; that it noticed. post-install.ps1 passes --skip-system-provided, so nothing would be
; downloaded, and that answer arrives long after the question in a log nobody reads.
; ExamineTools() below therefore asks before the page is shown, unchecks what is already
; there, and says so.
Name: "tools"; Description: "Download and install the media tools"; GroupDescription: "External tools:"
Name: "tools\mediainfo"; Description: "MediaInfo - Reading file details (5 MB)"; GroupDescription: "External tools:"
Name: "tools\ffmpeg"; Description: "FFmpeg - Conversion and playback (37 MB)"; GroupDescription: "External tools:"
Name: "tools\mkvtoolnix"; Description: "MKVToolNix - Editing and extracting (32 MB)"; GroupDescription: "External tools:"

[Files]
; The downgrade probe runs before the installed files are replaced.
Source: "{#StageDir}\bin\check-downgrade.php"; Flags: dontcopy noencryption
Source: "{#StageDir}\deploy\windows\installer\check-downgrade.ps1"; Flags: dontcopy noencryption
; The library lister runs when the shape page is left for the service. See ServiceReachList.
Source: "{#StageDir}\deploy\windows\installer\list-library-paths.ps1"; Flags: dontcopy noencryption
; The process sweep, carried in setup.exe as well as installed. PrepareToInstall runs the
; installed copy through the two -Uninstall scripts, so an upgrade is swept by the version
; being replaced and a fix to the sweep would first take effect one upgrade later. This copy
; closes the tray icons first and is the one that runs last. DestName differs from the shipped file's, because
; ExtractTemporaryFile matches on the name and the staged tree carries the same one.
Source: "{#StageDir}\deploy\windows\stop-install-processes.ps1"; DestName: "sweep-install-processes.ps1"; Flags: dontcopy noencryption
; The program folder lock, which runs before anything else touches the program folder. See
; LockProgramFolder. DestName differs from the shipped file's for the same reason.
Source: "{#StageDir}\deploy\windows\installer\lock-program-folder.ps1"; DestName: "setup-lock-program-folder.ps1"; Flags: dontcopy noencryption
; The data root check, which runs before any file is copied. See DataRootRefusal. The
; installed copy is the one post-install.ps1 runs to close the data root.
Source: "{#StageDir}\deploy\windows\installer\lock-data-root.ps1"; DestName: "setup-lock-data-root.ps1"; Flags: dontcopy noencryption
; The data deletion of the wizard's removal, which runs after the installed copy is gone. See
; DeleteStoredData.
Source: "{#StageDir}\deploy\windows\installer\delete-data-root.ps1"; DestName: "setup-delete-data-root.ps1"; Flags: dontcopy noencryption
; The whole staged tree. build-installer.ps1 decides what is in it: the app without .git,
; tests and data, a --no-dev vendor/, and the two bundled runtimes.
Source: "{#StageDir}\*"; DestDir: "{app}"; Flags: ignoreversion recursesubdirs createallsubdirs

[Registry]
; See the longpaths task above for why. It is written before [Run] starts the service, so the
; service process reads the new value at startup rather than needing a reboot. There is no
; uninsdeletevalue flag, because this is a machine capability other software may have come to
; depend on and an uninstall of this app is no reason to withdraw it.
Root: HKLM; Subkey: "SYSTEM\CurrentControlSet\Control\FileSystem"; ValueType: dword; ValueName: "LongPathsEnabled"; ValueData: 1; Tasks: longpaths

; The `tabularr-shell:` scheme, which the still-running notification's Don't Show Again button
; opens. The button is a protocol activation because the process that raised the notification
; has exited by the time anyone clicks it, so Windows starts the shell with the URI instead.
; The shell accepts one URI in this scheme, turns the notification off and opens no window.
; See desktop/src/notice.rs. It is registered in both shapes, like the AppUserModelID, and an
; uninstall removes it.
Root: HKA; Subkey: "Software\Classes\tabularr-shell"; ValueType: string; ValueName: ""; ValueData: "URL:Tabularr Desktop"; Flags: uninsdeletekey
Root: HKA; Subkey: "Software\Classes\tabularr-shell"; ValueType: string; ValueName: "URL Protocol"; ValueData: ""
Root: HKA; Subkey: "Software\Classes\tabularr-shell\DefaultIcon"; ValueType: string; ValueName: ""; ValueData: """{app}\deploy\windows\shell\TabularrShell.exe"",0"
Root: HKA; Subkey: "Software\Classes\tabularr-shell\shell\open\command"; ValueType: string; ValueName: ""; ValueData: """{app}\deploy\windows\shell\TabularrShell.exe"" ""%1"""

; The name and the picture a notification of the window or the tray icon shows for its sender.
; Windows takes them from the Start menu shortcut that declares the app ID, below, but only once its
; Start menu has read that shortcut, and a notification raised before then names its sender
; com.tabularr.tabularr.shell. The tray's notification about a held port does that at the first start
; after an install. This registration names the app ID at once, in both shapes, and an uninstall
; removes it.
Root: HKA; Subkey: "Software\Classes\AppUserModelId\com.tabularr.tabularr.shell"; ValueType: string; ValueName: "DisplayName"; ValueData: "{#AppName}"; Flags: uninsdeletekey
Root: HKA; Subkey: "Software\Classes\AppUserModelId\com.tabularr.tabularr.shell"; ValueType: string; ValueName: "IconUri"; ValueData: "{app}\web\assets\img\brand\tabularr-favicon-32x32.png"

[Dirs]
; The data root. config.json, the databases and the logs live under it and none of them is
; shipped. There is no users-modify grant here, because this folder holds both Mercure JWT
; signing keys, the users-table credential and the auth policy, so handing every local
; account read or write access would let any of them forge hub tokens or rewrite the login
; gate. post-install.ps1 tightens the ACL to SYSTEM and Administrators, install-service.ps1
; grants the service's own account, and settings are edited through the web UI.
Name: "{commonappdata}\Tabularr"
Name: "{commonappdata}\Tabularr\logs"
Name: "{commonappdata}\Tabularr\runtime"

[Icons]
; The finish page offers to open the app for the ten seconds it is on screen, which is not
; the case these two entries cover. The in-app Shut down button stops the app, and from that
; moment there is no UI, no finish page and, when the tray was declined at install time or
; its icon was closed, nothing on the machine that starts it again short of an elevated
; `Start-Service tabularr` typed at a prompt.
;
; Open covers the everyday case and Start covers that one. Start is a script rather than a
; service command, because this installer supports two shapes and the shortcut does not care
; which: start-app.ps1 asks the machine and elevates only for the shape that needs it.
;
; The service shape keeps its browser entry and is the only shape that gets one. There the
; Server is a separate, always-on thing that can be stopped and started independently of any
; window, so opening it in a browser and starting it if it is down are two different acts. In
; the Desktop shape they are one act, because the window starts the Server if it is not up
; and shows the page either way, and the URL entry would be wrong there: clicking it with the
; Server stopped opens a browser tab at a port nothing is listening on. Its port is the one
; config.json names, so an upgrade keeps a port a person set, and the Use Port button of the dialog
; about a held port moves the shortcut with it.
Name: "{group}\{#AppName} in Your Browser"; Filename: "http://localhost:{code:ServedPortParam}/"; \
    Comment: "Open {#AppName} in your browser"; IconFilename: "{#AppIcon}"; Check: ShapeIsService
Name: "{group}\Start {#AppName} Server"; Filename: "powershell.exe"; \
    Parameters: "-NoProfile -WindowStyle Hidden -ExecutionPolicy Bypass -File ""{app}\deploy\windows\start-app.ps1"" -ServerOnly"; \
    WorkingDir: "{#UserFolder}"; Comment: "Start {#AppName} Server if it has been shut down"; \
    IconFilename: "{#AppIcon}"; Flags: runminimized; Check: ShapeIsService

; The desktop app, in both shapes, with no `Check:` at all. This is how Tabularr is
; opened, as docs/DESKTOP.md "Install shapes" says. Someone who chose the
; always-running service still wants a real window rather than a browser tab, and the shell
; is a pure client there: it attaches to whatever is already serving and never touches the
; service's lifecycle.
;
; There is no `runminimized` and no PowerShell wrapper, because this is a GUI executable and
; it is the thing the user thinks of as Tabularr.
;
; AppUserModelID is required, and without it a feature does nothing. The shell raises Windows
; toasts, for a task finishing while the app is not in front and for the note that the Server
; is still running when the last window closes, and each carries the bundle identifier as its
; AUMID. Windows 10 and 11 display a toast only for an AUMID that some Start menu shortcut
; declares, and with no shortcut declaring it the call succeeds and nothing appears. This is
; that declaration, and the string stays identical to `identifier` in
; desktop/tauri.conf.json and to the comment in desktop/src/main.rs. A desktop shortcut
; cannot do this job and only the Start menu one counts.
;
; It stays unconditional for that reason. A `Check:` here would remove the AUMID declaration
; on whichever shape it excluded, and the only symptom would be toasts not appearing on that
; half of installs.
Name: "{group}\{#AppName}"; Filename: "{app}\deploy\windows\shell\TabularrShell.exe"; \
    WorkingDir: "{#UserFolder}"; Comment: "Open {#AppName}"; \
    AppUserModelID: "com.tabularr.tabularr.shell"

; The desktop shortcut: one name, one place and one target in both shapes, which is the
; window. It does the right thing from a cold machine, because the shell probes the port,
; starts the Server itself when it owns it, and attaches when it does not.
Name: "{commondesktop}\{#AppName}"; Filename: "{app}\deploy\windows\shell\TabularrShell.exe"; \
    WorkingDir: "{#UserFolder}"; Comment: "Open {#AppName}"; Tasks: desktopicon

; The tray indicator, in two places for two reasons. Startup brings it back at every logon,
; and the Start Menu lets a user who closed the icon start it again. The names are older than the
; program, and Windows keeps its own Startup apps switch under the first, so both stay as they are.
Name: "{commonstartup}\{#AppName} Tray"; Filename: "{app}\deploy\windows\shell\TabularrTray.exe"; \
    WorkingDir: "{#UserFolder}"; Comment: "Shows whether {#AppName} is running"; Tasks: trayicon
Name: "{group}\{#AppName} Tray Icon"; Filename: "{app}\deploy\windows\shell\TabularrTray.exe"; \
    WorkingDir: "{#UserFolder}"; Comment: "Shows whether {#AppName} is running"; Tasks: trayicon

[Run]
; The configure-and-register step is not here. A [Run] entry's exit code is ignored and this
; one can fail for real reasons: measured, the first build laid the files down, post-install
; died on an unrendered Caddyfile, no service was registered, and the installer reported
; success. An install that produces a non-working app without saying so is the worst outcome
; available, so that step lives in [Code], where its exit code is checked and reported. See
; CurStepChanged below.

; Start the tray now rather than making the user log off and on for it.
;
; `runasoriginaluser` is required. This installer runs elevated, under
; PrivilegesRequired=admin, and without the flag the icon would belong to an elevated process
; in whichever account approved the UAC prompt, which is not necessarily the person sitting
; at the machine and is over-privileged for something that reads a service's status.
;
; That flag alone gives back an elevated process when Setup itself was started from one, such as an
; administrator's prompt. explorer.exe hands the shortcut to the running desktop, which starts it at
; that user's own rights either way.
Filename: "{win}\explorer.exe"; \
    Parameters: """{commonstartup}\{#AppName} Tray.lnk"""; \
    Description: "Show the {#AppName} icon in the notification area"; \
    Flags: postinstall nowait runasoriginaluser skipifsilent; Tasks: trayicon

; The finish page offers the window in both shapes, and in the Desktop shape it is also the
; first thing that starts the Server on this machine, because post-install.ps1 registers the
; task without starting it. In the service shape the service is already up and this attaches
; to it. `runasoriginaluser` and explorer.exe for the reasons the tray has them: this installer runs
; elevated and the app does not. An elevated window could read the claim code's file, which only an
; administrator may open, and would enter the code for whoever sits there.
Filename: "{win}\explorer.exe"; \
    Parameters: """{group}\{#AppName}.lnk"""; \
    Description: "Open {#AppName}"; \
    Flags: postinstall nowait runasoriginaluser skipifsilent

; The other half of declining the tray on a re-run. [InstallDelete] deletes the Startup
; shortcut, and a tray started at this session's logon is still on screen. Without this,
; clearing the checkbox removes the icon's autostart and leaves the icon there until the next
; sign-in, which reads as the checkbox having done nothing.
;
; `Tasks: not trayicon` rather than a shape Check:, because the question is whether the user
; asked for this icon and it is the same question in every shape. When the box is checked the
; [Run] entry above starts a fresh icon instead, and PrepareToInstall has stopped the old
; one, so it cannot be left running old code.
;
; There is no `postinstall`, so this runs on its own rather than as a finish-page checkbox,
; and `runasoriginaluser`, because the icon lives in the user's session and an elevated sweep
; would not be looking at the same one.
Filename: "powershell.exe"; \
    Parameters: "-NoProfile -NonInteractive -ExecutionPolicy Bypass -File ""{app}\deploy\windows\stop-tray.ps1"""; \
    Flags: runhidden waituntilterminated runasoriginaluser; Tasks: not trayicon

[UninstallRun]
; The tray first, because it is the only piece of this install that lives in a user's
; session, so nothing else here reaches it, and an icon reporting on an app that no longer
; exists is the leftover a user notices.
Filename: "powershell.exe"; \
    Parameters: "-NoProfile -NonInteractive -ExecutionPolicy Bypass -File ""{app}\deploy\windows\stop-tray.ps1"""; \
    RunOnceId: "StopTabularrTray"; \
    Flags: runhidden waituntilterminated

; Stop and unregister before the files go, or winsw.exe is deleted from under a running
; service and Windows keeps a phantom entry until the next reboot.
;
; Both shapes, unconditionally. Only one is ever present, neither script knows which, and
; both report that there is nothing to remove and exit zero rather than failing, which makes
; running both the simplest correct thing to do. An uninstall that removed only the shape it
; guessed would leave a scheduled task pointing at a deleted directory, retried three times
; at every logon.
;
; The service goes first. Either script ends every process of this install it finds, and
; the SCM restarts a service whose supervisor was ended under it, so the task's removal
; running first starts the service again 15 seconds later, while its files are deleted.
Filename: "powershell.exe"; \
    Parameters: "-NoProfile -NonInteractive -ExecutionPolicy Bypass -File ""{app}\deploy\windows\install-service.ps1"" -Uninstall"; \
    RunOnceId: "StopTabularrService"; \
    Flags: runhidden waituntilterminated

Filename: "powershell.exe"; \
    Parameters: "-NoProfile -NonInteractive -ExecutionPolicy Bypass -File ""{app}\deploy\windows\install-logon-task.ps1"" -Uninstall"; \
    RunOnceId: "StopTabularrLogonTask"; \
    Flags: runhidden waituntilterminated

; The firewall rules post-install.ps1 added are not installed files, so nothing else removes
; them, and an uninstall does not leave an allow rule pointing at a port something unrelated
; may bind tomorrow. The script removes Setup's three rules by their names and every other
; inbound rule whose program is this install's frankenphp.exe, such as the rules Windows added to
; block it while it asked about the program, and a rule that is missing stops nothing.
Filename: "powershell.exe"; \
    Parameters: "-NoProfile -NonInteractive -ExecutionPolicy Bypass -File ""{app}\deploy\windows\remove-firewall-rules.ps1"" -AppDir ""{app}"""; \
    RunOnceId: "RemoveTabularrFirewallRule"; \
    Flags: runhidden waituntilterminated

[InstallDelete]
; Declining the tray takes both of its shortcuts with it.
;
; Inno removes an icon on uninstall rather than when the task that created it stops being
; selected, so without these two lines clearing the checkbox on a re-run leaves the Startup
; shortcut launching the icon at every logon and the Start Menu entry offering it, and the
; checkbox is a lie. The desktop shortcut below follows the same rule.
;
; The condition is the task rather than the shape. The task is offered in every shape, and a
; shape switch that keeps the tray checked is a switch that keeps the tray.
;
; [InstallDelete] runs before the new files and icons land, so whichever shortcut the new
; selection wants is written back afterwards.
Type: files; Name: "{commonstartup}\{#AppName} Tray.lnk"; Tasks: not trayicon
Type: files; Name: "{group}\{#AppName} Tray Icon.lnk"; Tasks: not trayicon

; An older build named this entry in lower case, and a file written over another keeps its name.
Type: files; Name: "{group}\{#AppName} in your browser.lnk"

; The same rule for the desktop shortcut, for the same reason: Inno removes an icon on
; uninstall rather than when the task that created it stops being checked, so without this,
; clearing the box on a re-run leaves the icon where it was and the checkbox is a lie.
;
; It also covers a shape switch, where one shape's icon points at TabularrShell.exe and
; another's at start-app.ps1. [InstallDelete] runs before the new files and icons land, and
; whichever [Icons] entry the new shape selects writes the shortcut again.
Type: files; Name: "{commondesktop}\{#AppName}.lnk"; Tasks: not desktopicon

; No line here names a program file. Inno does not remove a file a newer payload stopped shipping,
; and post-install.ps1 removes every one of them, as retired-program-files.ps1 says.

[UninstallDelete]
; Rendered per machine at install time, so they are not tracked as installed files.
Type: filesandordirs; Name: "{app}\deploy\windows\service"
Type: files; Name: "{app}\Caddyfile"
; LockProgramFolder creates {app} before Setup does, so Setup records no folder of its own to remove.
; Anything a person keeps there stays, and so does the folder then.
Type: dirifempty; Name: "{app}"

[Messages]
; The data question is not answered here. InitializeUninstallProgressForm puts it on a page
; of its own, right after this confirmation, so the user chooses rather than being told what
; will happen. This message therefore promises nothing about the data root, because saying it
; will be kept here while the next page offers to delete it would contradict itself.
ConfirmUninstall=Remove %1 and all of its components?%n%nYou can choose what happens to your library database, settings, logs, backups, and the tools Tabularr downloaded on the next page.
; Inno shows this one text whether the data was kept or not, so it says only that the program was
; removed. CurUninstallStepChanged says what happened to the data in a message right after it.
UninstalledAll=%1 was removed.
; Inno gives a script's message in the uninstaller this title, which is "Uninstall" by default, while its
; own messages there name the app, so this makes both read the same.
UninstallAppTitle={#AppName} Uninstall

[Code]
// The version-ordering helpers the maintenance page below judges a re-run with:
// VersionCore, VersionSegment and CompareVersions. They are in their own file because
// version-compare-check.iss includes the same file to run the PHP suite's fixture table
// through them, and a second copy pasted here would be a second thing to keep in step.
#include "version-compare.iss"
// ChooseInstallShape, the rule the shape page is preselected by. install-shape-check.iss
// includes the same file to run its table of cases.
#include "install-shape.iss"
// PathOutOfServiceReach and ServiceReachLine, the rule the service warning lists libraries
// by. service-reach-check.iss includes the same file to run its table of cases.
#include "service-reach.iss"
// ProgramFolderRefusal, the rule the folder page and the step before anything is written
// refuse a program folder by. program-folder-check.iss includes the same file to run its
// table of cases.
#include "program-folder.iss"

// The one definition of where user data lives, so the wizard, the uninstaller and the
// post-install arguments cannot drift apart on it. It is also the folder this script may
// delete, which is a second reason to state it once.
function DataRootPath(): String;
begin
  Result := ExpandConstant('{commonappdata}\Tabularr');
end;

// The startup problem post-install.ps1 and the supervisor write, as startup-issue.ps1 names it.
function StartupIssuePath(): String;
begin
  Result := DataRootPath() + '\runtime\startup\startup-issue.txt';
end;

// The file's last write time as one number, or 0 when it is missing.
function LastWriteTime(const Path: String): Int64;
var
  Found: TFindRec;
begin
  Result := 0;
  if FindFirst(Path, Found) then
  begin
    Result := Int64(Found.LastWriteTime.dwHighDateTime) * 4294967296 + Found.LastWriteTime.dwLowDateTime;
    FindClose(Found);
  end;
end;

// The startup problem, or '' when the supervisor's served marker is newer, as startup-issue.ps1
// reads it. Another account may hold an old report open, and the marker outranks it.
function StartupIssueText(): String;
var
  IssueLines: TArrayOfString;
  I: Integer;
begin
  Result := '';
  if LastWriteTime(DataRootPath() + '\runtime\startup\served') > LastWriteTime(StartupIssuePath()) then
    Exit;
  if LoadStringsFromFile(StartupIssuePath(), IssueLines) then
    for I := 0 to GetArrayLength(IssueLines) - 1 do
      Result := Result + IssueLines[I] + #13#10;
end;

// Whether this machine already allows paths past 260 characters.
//
// It decides whether the longpaths task is offered at all. See [Tasks]. There is no 64-bit
// view dance here, unlike in UninstallRootKey() below, because HKLM\SYSTEM is outside the
// WOW6432Node redirect and both views name the same key.
//
// A missing value means off, which is Windows' own default, so a failed read is the answer
// rather than an error.
function LongPathsAlreadyEnabled(): Boolean;
var
  Value: Cardinal;
begin
  Result := RegQueryDWordValue(HKEY_LOCAL_MACHINE, 'SYSTEM\CurrentControlSet\Control\FileSystem', 'LongPathsEnabled', Value)
    and (Value = 1);
end;
// Inno's own uninstall entry for this AppId. Its presence is the answer to whether the app
// is already installed, because the app writes nothing else to the registry and asking
// Windows beats probing for a directory a failed uninstall could leave behind.
function UninstallSubkey(): String;
begin
  Result := 'Software\Microsoft\Windows\CurrentVersion\Uninstall\{' + '{#AppIdRaw}' + '}_is1';
end;

// The 64-bit view, explicitly. ArchitecturesInstallIn64BitMode makes this a 64-bit install,
// so the uninstall entry lives in the 64-bit hive, and reading through the default HKLM view
// looks in the WOW6432Node redirect, finds nothing, and reports that an install which is
// right there is absent.
function UninstallRootKey(): Integer;
begin
  if IsWin64 then
    Result := HKLM64
  else
    Result := HKLM;
end;

// The maintenance page: what a re-run over an existing install offers.
//
// A message box that only announced the re-run left the user one choice, to continue or to
// cancel and go and find Apps & features. With UsePreviousAppDir the wizard skips the
// destination page, so an upgrade otherwise looks much like a first install.
//
// An installer that can remove an install without saying so is a worse failure than one
// that cannot, and the shape answers that rather than the absence of the option:
// repair and upgrade is preselected, removal is an explicit second radio, deleting data is
// an opt-in child of it, and the deletion is confirmed again with No as the default button.
// Nothing here happens by drifting through the wizard.
//
// An upgrade in place already works: PrepareToInstall stops the tray and unregisters the
// service before the files move, UsePreviousAppDir lands on the same tree, and provision.php
// is idempotent, so the Mercure keys and the login survive.
//
// Silent installs never see this page, because Setup does not run the wizard under
// /VERYSILENT, so an unattended upgrade behaves as it did before this page existed.
// verify-install.ps1's reinstall row (T14) depends on that.
var
  MaintenancePage: TInputOptionWizardPage;
  DeleteDataIndex: Integer;
  RemovalDone: Boolean;
  // "How should Tabularr run?" See the block above CreateShapePage.
  //
  // It is a hand-built custom page rather than a CreateInputOptionPage, because the list box
  // that helper creates is a fixed-height scrolling control. The options and their
  // explanations do not fit in one, so the page ships with a scrollbar, and on an upgrade,
  // where the list scrolls itself to the preselected item, the page opens with the first
  // option scrolled off the top and a user re-running Setup cannot see the shape they might
  // want to switch to. Radio buttons laid out down the surface scroll nothing off, because
  // the page grows to hold them.
  ShapePage: TWizardPage;
  ShapeRadios: array[0..1] of TNewRadioButton;
  // Did the install being upgraded start the Server at sign-in? It is primed on the welcome
  // page and read at CurStepChanged. RememberRegisteredLogonTaskUser says why it is a memo.
  MigrateStartAtLogon: Boolean;
  // Whether this run is replacing a Desktop-shape installation. A new Desktop install, and
  // a switch from Service to Desktop, start the Server at sign-in by default. An existing
  // Desktop install keeps whatever its Startup shortcut says, so an upgrade never turns a
  // preference back on. RememberRegisteredLogonTaskUser answers it on both paths.
  HadDesktopInstallation: Boolean;

// Index of the "remove" radio on the maintenance page. It is named because "1" appears in
// NextButtonClick, where being off by one turns a repair into an uninstall.
const
  MaintenanceRepairIndex = 0;
  MaintenanceRemoveIndex = 1;
  // The recommended shape comes first, so the preselected radio on a fresh install is the
  // top one.
  ShapeDesktopIndex = 0;
  ShapeServiceIndex = 1;

// Which supervisor this install uses.
//
// A Windows drive letter, and a virtual drive's UNC name, belongs to the logon session that
// created it. A service logon is a different session, so a `Z:` from RaiDrive, a user-run
// rclone mount or the Google Drive client is invisible to a service whichever account it
// runs as. Running the app inside the user's own session is the only fix, and it is what
// Plex does on Windows for the same reason. docs/NETWORK_STORAGE.md carries the
// measurements.
//
// The Desktop shape is the default for a fresh install. It sees every drive the user sees
// and needs no account set up, while the service runs as a built-in account, which most NAS refuse,
// and starts about two minutes after boot. Its one cost is that nothing runs before sign-in
// or after a sign-out, which is also true of Plex Media Server on Windows. The service stays
// the choice for an always-on machine whose libraries are on local disks or \\ paths.
// install-shape.iss states the rule, and an upgrade keeps whatever shape it finds.

// Is a tabularr service registered? `sc query` exits 1060 when it is not.
function ServiceIsRegistered(): Boolean;
var
  ResultCode: Integer;
begin
  Result := Exec('sc.exe', 'query {#ServiceName}', '', SW_HIDE, ewWaitUntilTerminated, ResultCode)
    and (ResultCode = 0);
end;

// Is the per-user task registered? It has the same shape, and the pair is how an upgrade
// knows which shape it is upgrading, rather than a marker file that can go stale against the
// machine it describes.
function LogonTaskIsRegistered(): Boolean;
var
  ResultCode: Integer;
begin
  Result := Exec('schtasks.exe', '/Query /TN "{#TaskName}"', '', SW_HIDE, ewWaitUntilTerminated, ResultCode)
    and (ResultCode = 0);
end;

// Does that task have a trigger?
//
// It decides nothing about the install and its one job is the upgrade. The Desktop shape's
// task is always triggerless, and "start the Server when I sign in" is a per-user Startup
// shortcut. See docs/DESKTOP.md "Install shapes".
//
// What it answers is whether the install being replaced started at sign-in, which is the
// setting that would otherwise be lost the moment the trigger is dropped. It is asked before
// PrepareToInstall unregisters the task, which is why RememberRegisteredLogonTaskUser is a
// memo.
//
// It is asked through PowerShell rather than by parsing `schtasks /Query /XML`, for the
// reason RememberRegisteredLogonTaskUser records: schtasks writes UTF-16, which
// LoadStringsFromFile reads as ANSI, and `-Encoding ascii` removes the encoding question.
//
// It defaults to False on any failure, which means not writing a Startup shortcut nobody
// asked for, and the user can check the box in Settings > Desktop in two clicks.
function LogonTaskHasTrigger(): Boolean;
var
  TempFile: String;
  Command: String;
  Lines: TArrayOfString;
  ResultCode: Integer;
begin
  Result := False;
  TempFile := ExpandConstant('{tmp}') + '\registered-task-triggers.txt';
  DeleteFile(TempFile);

  // The $null test is required, and `@($t.Triggers).Count` alone is wrong.
  //
  // Get-ScheduledTask returns $null rather than an empty collection for a task with no
  // triggers, and PowerShell's `@($null)` is an array of one element, so that spelling
  // reports 1 for a triggerless task, this function returns True, and a /VERYSILENT upgrade
  // re-registers the task with a logon trigger. deploy\windows\app-port.ps1 carries the same
  // guard for the same reason.
  Command := '-NoProfile -NonInteractive -ExecutionPolicy Bypass -Command "'
    + '$ErrorActionPreference=''Stop''; try { '
    + '$t = Get-ScheduledTask -TaskName ''{#TaskName}''; '
    + 'if ($null -eq $t.Triggers) { 0 } else { @($t.Triggers).Count } } catch { 0 }'
    + '" > "' + TempFile + '"';

  if not Exec(ExpandConstant('{cmd}'), '/C powershell.exe ' + Command, '', SW_HIDE,
      ewWaitUntilTerminated, ResultCode) then
    Exit;

  if not LoadStringsFromFile(TempFile, Lines) then
    Exit;

  if GetArrayLength(Lines) = 0 then
    Exit;

  Result := Trim(Lines[0]) <> '0';
end;

// Does the install being replaced predate the sign-in default?
//
// Builds before SignInDefaultSinceVersion left a new Desktop install with no Startup
// shortcut, so an absent shortcut on one of them records no decision. The upgrade past that
// version writes the shortcut once, and every upgrade after it leaves the shortcut alone.
//
// It reads the uninstall entry rather than a memo, because /VERYSILENT never runs
// InitializeWizard. A version it cannot read sorts as the oldest there is, so the shortcut
// is written and the user clears it in Settings > Desktop.
function ReplacingAnInstallFromBeforeTheSignInDefault(): Boolean;
var
  ExistingVersion: String;
begin
  Result := False;
  if not RegQueryStringValue(UninstallRootKey(), UninstallSubkey(), 'DisplayVersion', ExistingVersion) then
    Exit;

  Result := CompareVersions(ExistingVersion, '{#SignInDefaultSinceVersion}') < 0;
end;

function InteractiveSessionUser(): String; forward;

// The shape this run starts from. It preselects the radio, and under /VERYSILENT, where there
// is no wizard, it is the answer. ChooseInstallShape in install-shape.iss states the order.
//
// It is a memo, answered on first use. PrepareToInstall unregisters the logon task before
// the files move, so asking the machine again afterwards would find a Desktop install gone
// and answer for a fresh one. The first use comes before that, from the shape page, or on
// the silent path at the top of PrepareToInstall, ahead of the removal.
var
  InitialShapeAnswer: String;

function InitialShape(): String;
begin
  if InitialShapeAnswer = '' then
    InitialShapeAnswer := ChooseInstallShape(
      ExpandConstant('{param:Shape|}'),
      ExpandConstant('{param:Mode|}'),
      LogonTaskIsRegistered(),
      ServiceIsRegistered(),
      (ExpandConstant('{param:LogonUser|}') <> '') or (InteractiveSessionUser() <> ''));
  Result := InitialShapeAnswer;
end;

function SelectedShape(): String;
begin
  // The radios are created with the page, so a non-nil page means both exist. With no page
  // at all, which is what /VERYSILENT produces, the machine's own answer stands.
  if ShapePage <> nil then
  begin
    if ShapeRadios[ShapeDesktopIndex].Checked then
      Result := 'desktop'
    else
      Result := 'service';
    Exit;
  end;

  Result := InitialShape();
end;

// The Desktop shape: a per-user task, an account question, and a data-root grant.
function SelectedShapeIsTask(): Boolean;
begin
  Result := SelectedShape() = 'desktop';
end;

// Check: functions for [Tasks] and [Icons].
//
// ShapeIsDesktop does not decide whether the app gets a window, because it gets one in both
// shapes. What it decides is which shortcuts make sense: in the Desktop shape opening
// Tabularr is the window, while a service install also wants the browser entry and the
// wrapper that starts the Server if it is down, because there the Server is something
// separate that may be stopped.
function ShapeIsDesktop(): Boolean;
begin
  Result := SelectedShape() = 'desktop';
end;

function ShapeIsService(): Boolean;
begin
  Result := SelectedShape() <> 'desktop';
end;

// Whether Tabularr's own updater started this Setup on the Desktop shape, which is the run that
// starts the Server's task and the tray again itself, because it is silent.
function IsInAppDesktopUpdate(): Boolean;
begin
  Result := ShapeIsDesktop() and (ExpandConstant('{param:UPDATEOUTCOME|}') <> '');
end;

// An update the Desktop shape started from the app runs this Setup silently, so the finish
// page's entries are skipped, and nothing else starts the Server's task again before the next
// sign-in. This starts it once post-install.ps1 has registered it again, which is why it is not a
// [Run] entry: Inno Setup runs those before ssPostInstall, when the task does not exist yet. The
// task runs as the account it was registered for, whichever administrator approved Windows'
// prompt, and the tray starts through explorer.exe as the person who started the update, as the
// finish page's entry does, and only where the person kept it. Before the tray, Setup asks the
// Server for its first page through open-first-page.ps1, which stops after 90 seconds, so
// Defender reads the new files that page needs now rather than in front of the person.
procedure StartDesktopAgainAfterInAppUpdate();
var
  ResultCode: Integer;
begin
  if not IsInAppDesktopUpdate() then
    Exit;
  if not Exec(ExpandConstant('{sys}\schtasks.exe'), '/Run /TN "{#TaskName}"', '', SW_HIDE, ewNoWait, ResultCode) then
    Log('Could not start the task {#TaskName} again: ' + SysErrorMessage(ResultCode))
  else if not Exec('powershell.exe', '-NoProfile -NonInteractive -ExecutionPolicy Bypass -File "'
      + ExpandConstant('{app}\deploy\windows\open-first-page.ps1') + '" -DataDir "' + DataRootPath() + '"',
      '', SW_HIDE, ewWaitUntilTerminated, ResultCode) then
    Log('Could not ask {#AppName} for its first page: ' + SysErrorMessage(ResultCode));
  if WizardIsTaskSelected('trayicon') then
    if not ExecAsOriginalUser(ExpandConstant('{win}\explorer.exe'), '"' + ExpandConstant('{commonstartup}\{#AppName} Tray.lnk') + '"',
        '', SW_SHOWNORMAL, ewNoWait, ResultCode) then
      Log('Could not start the tray icon again: ' + SysErrorMessage(ResultCode));
end;

// The libraries the Windows service cannot open, one indented line each, or '' for none.
//
// list-library-paths.ps1 reads config.json, and service-reach.iss judges each path against the
// letters every session sees. A data root without config.json is a fresh install with nothing
// to list. The answer is cached, because the wizard's Back button can reach the shape page
// again and nothing it changes moves a library.
//
// The share behind a letter comes from HKCU\Network, where Windows keeps a persistent mapping.
// Elevation keeps the user's own hive, so it is found unless another account approved the UAC
// prompt, and the line then names the letter alone.
var
  ServiceReachAnswer: String;
  ServiceReachAsked: Boolean;

function ServiceReachList(): String;
var
  ReportPath: String;
  Params: String;
  ResultCode: Integer;
  Lines: TArrayOfString;
  GlobalDrives: String;
  I: Integer;
  Tab: Integer;
  Name: String;
  Path: String;
  Remote: String;
  Line: String;
begin
  if ServiceReachAsked then
  begin
    Result := ServiceReachAnswer;
    Exit;
  end;
  ServiceReachAsked := True;
  ServiceReachAnswer := '';
  Result := '';

  if not FileExists(DataRootPath() + '\config.json') then
    Exit;

  ExtractTemporaryFile('list-library-paths.ps1');
  ReportPath := ExpandConstant('{tmp}\library-paths.txt');
  Params := '-NoProfile -NonInteractive -ExecutionPolicy Bypass -File "'
    + ExpandConstant('{tmp}\list-library-paths.ps1') + '"'
    + ' -DataDir "' + DataRootPath() + '"'
    + ' -Report "' + ReportPath + '"';
  if not Exec('powershell.exe', Params, '', SW_HIDE, ewWaitUntilTerminated, ResultCode)
      or (ResultCode <> 0) or not LoadStringsFromFile(ReportPath, Lines) then
  begin
    Log('Setup could not read the library paths in config.json, so it cannot say which ones the Windows service would miss.');
    Exit;
  end;

  GlobalDrives := GlobalDriveLetters();
  for I := 0 to GetArrayLength(Lines) - 1 do
  begin
    Tab := Pos(#9, Lines[I]);
    if Tab = 0 then
      Continue;
    Name := Copy(Lines[I], 1, Tab - 1);
    Path := Copy(Lines[I], Tab + 1, Length(Lines[I]) - Tab);

    Remote := '';
    if PathDriveLetter(Path) <> '' then
      if not RegQueryStringValue(HKEY_CURRENT_USER, 'Network\' + PathDriveLetter(Path), 'RemotePath', Remote) then
        Remote := '';

    Line := ServiceReachLine(Name, Path, Remote, GlobalDrives);
    if Line <> '' then
      ServiceReachAnswer := ServiceReachAnswer + '  ' + Line + #13#10;
  end;

  Result := ServiceReachAnswer;
end;

// What the service warning says about the listed libraries, in the guide's words.
function ServiceReachWarning(const List: String): String;
var
  Subject: String;
begin
  // Each listed library is one line ending in #13#10, so one occurrence means one library.
  if Pos(#13#10, List) = Length(List) - 1 then
    Subject := 'this library'
  else
    Subject := 'these libraries';

  Result := 'The Windows service cannot see ' + Subject + ':' + #13#10 + #13#10
    + List + #13#10
    + 'A drive letter such as a mapped network drive belongs to your Windows sign-in, and the'
    + ' service runs outside it, so scans would find nothing there.' + #13#10 + #13#10
    + 'To keep the service, change each path in Settings ' + #$2192 + ' Libraries to the share'
    + ' itself, such as \\server\share\Movies. Or choose In My Windows Account, which sees'
    + ' every drive you see.';
end;

// Whether the wizard may leave the shape page for the service.
//
// It asks only when the service would miss a library, and No keeps the user on the page with
// both choices in front of them. A silent install has nobody to ask, so CurStepChanged writes
// the same list to the Setup log instead.
function ConfirmServiceReach(): Boolean;
var
  List: String;
begin
  Result := True;
  List := ServiceReachList();
  if List = '' then
    Exit;

  Result := MsgBox(ServiceReachWarning(List) + #13#10 + #13#10 + 'Use the Windows service anyway?',
    mbConfirmation, MB_YESNO or MB_DEFBUTTON2) = IDYES;
end;

// The account a task-shape install is already registered for, cached.
//
// An upgrade does not move the app into a different session. InitialShape() asks the machine
// which shape is installed, and an account taken from the Setup context instead would
// re-register the task for whoever launched it. That bites twice: a /VERYSILENT upgrade
// keeps the shape and reassigns the account, and an interactive re-run by a different
// administrator prefills their name.
//
// It is read through Export-ScheduledTask rather than Get-ScheduledTask. Task Scheduler
// stores the principal as a SID and `Get-ScheduledTask` hands back the bare name,
// "Administrator" rather than "MYPC\Administrator", and a bare name qualified with this
// computer names the wrong account on a domain. The SID is unambiguous, so it is read and
// translated back to a qualified name. `schtasks /Query /XML` would do as well except that
// it writes UTF-16, which LoadStringsFromFile reads as ANSI, and going through PowerShell
// with -Encoding ascii removes the encoding question.
var
  RegisteredTaskUser: String;
  RegisteredTaskUserKnown: Boolean;

function ReadRegisteredLogonTaskUser(): String;
var
  TempFile: String;
  Params: String;
  ResultCode: Integer;
  Lines: TArrayOfString;
  I: Integer;
  Line: String;
begin
  Result := '';
  TempFile := ExpandConstant('{tmp}') + '\registered-logon-user.txt';
  DeleteFile(TempFile);

  // Built by concatenation rather than with ExpandConstant, because the command contains a
  // PowerShell script block whose braces would be read as Inno constants. The file goes by its name
  // in the folder PowerShell starts in, because the folder can have an apostrophe from the account's
  // name, which would end the text it stood in.
  Params := '-NoProfile -NonInteractive -ExecutionPolicy Bypass -Command "& { $u = '
    + '[regex]::Match((Export-ScheduledTask -TaskName ''{#TaskName}'' -ErrorAction Stop), '
    + '''<UserId>(.*?)</UserId>'').Groups[1].Value; if ($u -match ''^S-1-'') { $u = '
    + '(New-Object System.Security.Principal.SecurityIdentifier($u))'
    + '.Translate([System.Security.Principal.NTAccount]).Value }; '
    + '$u | Out-File -LiteralPath ''registered-logon-user.txt'' -Encoding ascii }"';

  if not Exec('powershell.exe', Params, ExpandConstant('{tmp}'), SW_HIDE, ewWaitUntilTerminated, ResultCode) then
    Exit;
  // Non-zero is the ordinary answer for a task that does not exist rather than a fault.
  if ResultCode <> 0 then
    Exit;
  if not LoadStringsFromFile(TempFile, Lines) then
    Exit;

  for I := 0 to GetArrayLength(Lines) - 1 do
  begin
    Line := Trim(Lines[I]);
    if Line <> '' then
    begin
      // '?' is what -Encoding ascii leaves where it could not represent a character.
      // Prefilling a mangled account name is worse than prefilling nothing, because the
      // field would look answered and the answer would be wrong.
      if Pos('?', Line) = 0 then
        Result := Line;
      Exit;
    end;
  end;
end;

// It is called while the task still exists. PrepareToInstall unregisters both supervisors
// before the files are replaced, so anything asking afterwards, such as CurStepChanged, where
// the answer is used, finds nothing. That is why this is a memo, primed early.
procedure RememberRegisteredLogonTaskUser();
begin
  if RegisteredTaskUserKnown then
    Exit;

  RegisteredTaskUserKnown := True;
  // The cheap gate comes first. Every install runs this and most have no task at all, so a
  // fresh install pays one `schtasks /Query`, which InitialShape() asks for anyway, rather
  // than a PowerShell startup on the welcome page.
  if not LogonTaskIsRegistered() then
    Exit;

  // This run is replacing a Desktop install, which is what decides whether the sign-in
  // shortcut is written below. It is answered here rather than in InitializeWizard, because
  // /VERYSILENT never runs the wizard, and False there writes the shortcut on every silent
  // upgrade, including one for a user who turned the setting off.
  HadDesktopInstallation := True;

  RegisteredTaskUser := ReadRegisteredLogonTaskUser();

  // And whether it started at sign-in, for the same reason and at the same moment. The
  // trigger is about to be dropped, because the Desktop shape's task has none, so this is
  // the last point at which the answer exists. Without it, an upgrade from the older logon
  // mode stops starting the Server at sign-in for the people who chose that.
  MigrateStartAtLogon := LogonTaskHasTrigger();
end;

// Who is sitting at this machine, which is not who is running Setup.
//
// The installer requires administrator rights, so on a machine where the person at the
// keyboard is a standard user, Setup runs as whichever administrator approved the UAC
// prompt. GetUserNameString() names that account, and registering the task for it would put
// the app in a session that does not exist and never has the drives the user was trying to
// reach.
//
// Elevation does not change the session. Both tokens belong to the same interactive logon
// session, so asking Windows who that session belongs to names the person at the keyboard
// whoever's credentials opened the prompt. It is also right over RDP, where the console
// user, which is what Win32_ComputerSystem.UserName reports, is not.
//
// This is asked rather than put to the user, because a wizard should not ask a question it
// can answer. /LOGONUSER= remains for the different intent of installing for somebody else.
//
// It uses the A entry point. Inno's Pascal Script has no PChar or PWideChar type, both of
// which are "Unknown type" at compile, so the W function's UTF-16 buffer cannot be
// marshalled: declaring it as PAnsiChar reads "Administrator" as "A", stopping at the first
// NUL byte, and returns a confident one-letter account name. The A function returns an ANSI
// string, which PAnsiChar reads correctly. The cost is that a name with characters outside
// this machine's ANSI codepage comes back with '?' in it, which is checked for below rather
// than used.
const
  WTSUserName = 5;
  WTSDomainName = 7;

function GetCurrentProcessId(): Cardinal;
  external 'GetCurrentProcessId@kernel32.dll stdcall';

function ProcessIdToSessionId(dwProcessId: Cardinal; var pSessionId: Cardinal): Cardinal;
  external 'ProcessIdToSessionId@kernel32.dll stdcall';

function WTSQuerySessionInformationA(hServer: Cardinal; SessionId: Cardinal; WTSInfoClass: Integer;
  var ppBuffer: PAnsiChar; var pBytesReturned: Cardinal): Cardinal;
  external 'WTSQuerySessionInformationA@wtsapi32.dll stdcall';

procedure WTSFreeMemory(pMemory: PAnsiChar);
  external 'WTSFreeMemory@wtsapi32.dll stdcall';

function SessionInfoString(SessionId: Cardinal; InfoClass: Integer): String;
var
  Buffer: PAnsiChar;
  Bytes: Cardinal;
begin
  Result := '';
  Bytes := 0;
  // 0 is WTS_CURRENT_SERVER_HANDLE, which is this machine rather than a terminal server.
  if WTSQuerySessionInformationA(0, SessionId, InfoClass, Buffer, Bytes) = 0 then
    Exit;
  Result := String(Buffer);
  WTSFreeMemory(Buffer);
end;

// The signed-in user of a session, qualified, or '' when it has none or the name cannot be had.
function SessionUser(SessionId: Cardinal): String;
var
  UserName: String;
  DomainName: String;
begin
  Result := '';
  UserName := Trim(SessionInfoString(SessionId, WTSUserName));
  if UserName = '' then
    Exit;

  // '?' is what the ANSI conversion leaves where it could not represent a character. Falling
  // through to the next candidate beats naming an account that does not exist.
  if Pos('?', UserName) > 0 then
    Exit;

  DomainName := Trim(SessionInfoString(SessionId, WTSDomainName));
  if (DomainName <> '') and (Pos('?', DomainName) = 0) then
    Result := DomainName + '\' + UserName
  else
    Result := UserName;
end;

// The interactive user of this process's session, qualified, or '' when it cannot be had.
var
  InteractiveUser: String;
  InteractiveUserKnown: Boolean;

function InteractiveSessionUser(): String;
var
  SessionId: Cardinal;
begin
  if not InteractiveUserKnown then
  begin
    InteractiveUserKnown := True;
    InteractiveUser := '';
    SessionId := 0;
    if ProcessIdToSessionId(GetCurrentProcessId(), SessionId) <> 0 then
      InteractiveUser := SessionUser(SessionId);
  end;
  Result := InteractiveUser;
end;

// Whether this Setup runs in a person's session rather than in session 0, where a service runs.
function RunsInAPersonsSession(): Boolean;
var
  SessionId: Cardinal;
begin
  SessionId := 0;
  Result := (ProcessIdToSessionId(GetCurrentProcessId(), SessionId) <> 0) and (SessionId <> 0);
end;

// A Windows service whose account is not an administrator has the tray icon of a signed-in person
// start its update's Setup through Windows' prompt, so this Setup runs silently in that person's
// session. Like every Setup it closes the tray icons first, and the finish page's entry that starts
// the icon again is skipped in a silent run, so this starts it again for that person, where the
// person kept it. The service's own Setup, on an account that may start it, runs in session 0,
// where no icon belongs.
procedure StartTrayAgainAfterTrayUpdate();
var
  ResultCode: Integer;
begin
  if ShapeIsDesktop() or (ExpandConstant('{param:UPDATEOUTCOME|}') = '') or not RunsInAPersonsSession() then
    Exit;
  if WizardIsTaskSelected('trayicon') then
    if not ExecAsOriginalUser(ExpandConstant('{win}\explorer.exe'), '"' + ExpandConstant('{commonstartup}\{#AppName} Tray.lnk') + '"',
        '', SW_SHOWNORMAL, ewNoWait, ResultCode) then
      Log('Could not start the tray icon again: ' + SysErrorMessage(ResultCode));
end;

// The file Setup's sweep writes the session and the account of each tray icon it closed to.
function ClosedTrayIconsList(): String;
begin
  Result := ExpandConstant('{tmp}\closed-tray-icons.txt');
end;

// The file Setup's two sweeps write the session and the account of each open window to.
function OpenWindowsList(): String;
begin
  Result := ExpandConstant('{tmp}\open-windows.txt');
end;

// Setup closes the tray icon of every signed-in person, and the entries above start it again only in
// Setup's own session. A Setup in session 0, as the Windows service on Local System runs its own update
// and a management tool runs a silent install, starts no icon at all, so on a Windows 11 lab guest every
// icon stayed closed until its person signed in again. This starts each icon the sweep closed again,
// where the person kept the icon, through a one-time task of each account that start-tray-again.ps1
// registers, runs in that person's session, and removes. Setup's own session is left to the finish page
// and to the two entries above when one of them starts the icon there.
procedure StartTrayAgainInOtherSessions();
var
  ResultCode: Integer;
  SessionId: Cardinal;
  ExceptSession: String;
  ReportPath: String;
  Lines: TArrayOfString;
  I: Integer;
begin
  if not WizardIsTaskSelected('trayicon') or not FileExists(ClosedTrayIconsList()) then
    Exit;
  ExceptSession := '-1';
  if RunsInAPersonsSession() and (not WizardSilent or (ExpandConstant('{param:UPDATEOUTCOME|}') <> '')) then
  begin
    SessionId := 0;
    if ProcessIdToSessionId(GetCurrentProcessId(), SessionId) <> 0 then
      ExceptSession := IntToStr(SessionId);
  end;
  ReportPath := ExpandConstant('{tmp}\start-tray-again.txt');
  if not Exec('powershell.exe', '-NoProfile -NonInteractive -ExecutionPolicy Bypass -File "'
      + ExpandConstant('{app}\deploy\windows\start-tray-again.ps1') + '" -List "' + ClosedTrayIconsList()
      + '" -Shortcut "' + ExpandConstant('{commonstartup}\{#AppName} Tray.lnk') + '" -ExceptSession ' + ExceptSession
      + ' -Report "' + ReportPath + '"', '', SW_HIDE, ewWaitUntilTerminated, ResultCode) then
    Log('Could not start the tray icons again: ' + SysErrorMessage(ResultCode))
  else if LoadStringsFromFile(ReportPath, Lines) then
    for I := 0 to GetArrayLength(Lines) - 1 do
      Log(Lines[I]);
end;

// The person signed in at the computer's own screen, qualified, or '' when nobody is.
//
// An OpenSSH session and a remote management tool run Setup in a session with no signed-in user,
// so InteractiveSessionUser has no answer there, and the person at the computer is who the
// Desktop shape runs for. Windows answers 0xFFFFFFFF while no session is attached to the screen.
function WTSGetActiveConsoleSessionId(): Cardinal;
  external 'WTSGetActiveConsoleSessionId@kernel32.dll stdcall';

function ConsoleSessionUser(): String;
var
  SessionId: Cardinal;
begin
  Result := '';
  SessionId := WTSGetActiveConsoleSessionId();
  if SessionId <> $FFFFFFFF then
    Result := SessionUser(SessionId);
end;

// The account running Setup as Windows qualifies it, such as WIN11-LAB\lab or CORP\pat, or the
// bare name, which install-logon-task.ps1 qualifies with this computer's name, when Windows
// cannot say.
//
// USERDOMAIN is not asked, because an OpenSSH session on a computer outside a domain sets it to
// "WORKGROUP", and "WORKGROUP\lab" is no account. GetUserNameExA reads the name from the
// process's own token. It is the A entry point for the reason InteractiveSessionUser's is, and
// its result is a one-byte BOOLEAN, so it is declared as a Byte.
const
  NameSamCompatible = 2;

function GetUserNameExA(NameFormat: Integer; lpNameBuffer: AnsiString; var nSize: Cardinal): Byte;
  external 'GetUserNameExA@secur32.dll stdcall';

function SetupAccountName(): String;
var
  Buffer: AnsiString;
  Size: Cardinal;
begin
  Result := '';
  Size := 512;
  SetLength(Buffer, Size);
  if GetUserNameExA(NameSamCompatible, Buffer, Size) <> 0 then
    Result := Trim(String(Copy(Buffer, 1, Size)));
  if (Result = '') or (Pos('?', Result) > 0) or (Pos('\', Result) = 0) then
    Result := GetUserNameString();
end;

// The account whose session the app will run in.
//
// In order: an explicit /LOGONUSER=, then whoever the installed task already runs as, so an
// upgrade does not move the app into a different session, then the interactive user of this
// session, then the person signed in at the computer's own screen, then the account running
// Setup.
function DefaultLogonUser(): String;
begin
  Result := ExpandConstant('{param:LogonUser|}');
  if Result <> '' then
    Exit;

  RememberRegisteredLogonTaskUser();
  if RegisteredTaskUser <> '' then
  begin
    Result := RegisteredTaskUser;
    Exit;
  end;

  Result := InteractiveSessionUser();
  if Result <> '' then
    Exit;

  Result := ConsoleSessionUser();
  if Result <> '' then
    Exit;

  Result := SetupAccountName();
end;

function SelectedLogonUser(): String;
begin
  Result := DefaultLogonUser();
  // This value is pasted into a PowerShell command line inside a quoted argument, and a
  // stray double quote there shatters the argument list and produces a parameter-binding
  // error naming nothing recognizable rather than failing as a bad account name. No account
  // name contains one, and /LOGONUSER= is user input, so this is the last place to strip it.
  StringChangeEx(Result, '"', '', True);
end;

// The account granted start, stop and query on the service, so its tray icon and Start menu
// shortcut work with no UAC prompt. It is the person at the keyboard, found the way the
// Desktop shape finds its account, or /LOGONUSER= for installing on somebody else's behalf.
//
// It never falls back to the account running Setup. That is the administrator who approved
// the prompt, or SYSTEM when the in-app updater runs this with nobody signed in, and neither
// is the tray's user. With no answer it is '', and install-service.ps1 keeps the grants the
// previous registration held.
function SelectedControlUser(): String;
begin
  Result := ExpandConstant('{param:LogonUser|}');
  if Result = '' then
    Result := InteractiveSessionUser();
  // Quoted into a PowerShell command line, as SelectedLogonUser says.
  StringChangeEx(Result, '"', '', True);
end;

// Is the Edge WebView2 runtime on this machine?
//
// The app's window is a WebView2 host. Without the runtime the app works, because
// TabularrShell.exe opens it in the default browser and keeps a small window whose job is
// quitting, and that is not what the radio describes. Finding it out after the install is not
// the same as being told before choosing.
//
// Nothing is downloaded and nothing is blocked either way. The installer informs, and
// installing a Microsoft redistributable without the user's knowledge is not a decision this
// setup makes.
//
// It reads the registry and never calls Exec(). Inno's Exec runs a message loop while it
// waits, and a pumped message loop during page work is the mechanism behind the
// tools-checkbox flicker NextButtonClick's comment records. This is asked while the shape
// page is being built, which is the worst moment to hand the queue a paint.
// RegQueryStringValue pumps nothing.
function WebView2VersionAt(RootKey: Integer; SubKey: String): Boolean;
var
  Version: String;
begin
  // `0.0.0.0` is not a version. It is what EdgeUpdate leaves behind after the runtime is
  // removed, and the shell's own detection treats it as absent too, because
  // GetAvailableBrowserVersionString returns null on those installs.
  Result := RegQueryStringValue(RootKey, SubKey, 'pv', Version)
    and (Trim(Version) <> '') and (Trim(Version) <> '0.0.0.0');
end;

// The three places Microsoft documents the Evergreen runtime registering itself, asked in the
// order they are likely: the machine-wide 32-bit hive, because EdgeUpdate is a 32-bit updater
// and on 64-bit Windows it writes under WOW6432Node, the plain machine view on 32-bit
// Windows, and the current user for a per-user runtime install.
function WebView2RuntimePresent(): Boolean;
var
  ClientKey: String;
begin
  ClientKey := 'Microsoft\EdgeUpdate\Clients\{F3017226-FE2A-4295-8BDF-00C3A9A7E4C5}';

  Result := True;
  if IsWin64 and WebView2VersionAt(HKLM64, 'SOFTWARE\WOW6432Node\' + ClientKey) then
    Exit;
  if WebView2VersionAt(HKLM, 'SOFTWARE\' + ClientKey) then
    Exit;
  if WebView2VersionAt(HKCU, 'SOFTWARE\' + ClientKey) then
    Exit;

  Result := False;
end;

// One choice: a radio, with the paragraph that explains it immediately under it.
//
// They are grouped this way rather than as radios over a block of paragraphs, so the
// explanation of the option under the cursor is the text beside it rather than the nth
// paragraph of a block to count into.
//
// Limitation is a second paragraph, or '' for none. It opens with a bold "Limitation:" and
// the sentence after it is plain, which marks the one limit a reader must not skim past
// without shouting it. A static text has one font, so the label and the sentence are two
// controls, the sentence wrapping beside the label as a hanging indent.
//
// Top is carried in and out, so each caller stacks below the last. Every offset comes from a
// control's real height after AutoSize has run, for the reason the maintenance page's note
// records: WordWrap with AutoSize means a larger system font, a longer string or a scaled
// display changes these heights, and a fixed offset breaks on somebody's machine.
procedure AddShapeChoice(Index: Integer; var Top: Integer; Caption: String; Description: String;
  Limitation: String);
var
  Radio: TNewRadioButton;
  Text: TNewStaticText;
  LimitLabel: TNewStaticText;
  LimitText: TNewStaticText;
begin
  Radio := TNewRadioButton.Create(ShapePage);
  Radio.Parent := ShapePage.Surface;
  Radio.Left := 0;
  Radio.Top := Top;
  Radio.Width := ShapePage.SurfaceWidth;
  Radio.Height := ScaleY(17);
  Radio.Caption := Caption;
  Radio.Font.Style := [fsBold];
  ShapeRadios[Index] := Radio;

  Text := TNewStaticText.Create(ShapePage);
  Text.Parent := ShapePage.Surface;
  // Indented to the radio's label, so the paragraph reads as belonging to it.
  Text.Left := ScaleX(18);
  Text.Top := Radio.Top + Radio.Height + ScaleY(2);
  Text.Width := ShapePage.SurfaceWidth - ScaleX(18);
  Text.WordWrap := True;
  Text.AutoSize := True;
  // The caption is set last, because AutoSize computes the height from the text and the
  // width the control already has.
  Text.Caption := Description;
  Top := Text.Top + Text.Height;

  if Limitation <> '' then
  begin
    // The label sizes itself to one line first, so the sentence starts where it ends.
    LimitLabel := TNewStaticText.Create(ShapePage);
    LimitLabel.Parent := ShapePage.Surface;
    LimitLabel.Left := Text.Left;
    LimitLabel.Top := Top + ScaleY(4);
    LimitLabel.AutoSize := True;
    LimitLabel.Font.Style := [fsBold];
    LimitLabel.Caption := 'Limitation:';

    LimitText := TNewStaticText.Create(ShapePage);
    LimitText.Parent := ShapePage.Surface;
    LimitText.Left := LimitLabel.Left + LimitLabel.Width + ScaleX(4);
    LimitText.Top := LimitLabel.Top;
    LimitText.Width := Text.Left + Text.Width - LimitText.Left;
    LimitText.WordWrap := True;
    LimitText.AutoSize := True;
    LimitText.Caption := Limitation;

    Top := LimitText.Top + LimitText.Height;
    if LimitLabel.Top + LimitLabel.Height > Top then
      Top := LimitLabel.Top + LimitLabel.Height;
  end;

  Top := Top + ScaleY(12);
end;

// The part of the main screen no taskbar covers.
type
  TWorkArea = record
    Left, Top, Right, Bottom: Integer;
  end;

function SystemParametersInfoW(uiAction, uiParam: Cardinal; var pvParam: TWorkArea; fWinIni: Cardinal): Boolean;
  external 'SystemParametersInfoW@user32.dll stdcall';

// Fits the wizard between the screen's top and the taskbar. At 150% on a screen of 1280 by 800 the
// wizard is taller than that, and its buttons were behind the taskbar. Every page keeps its room,
// because the pages are laid out for more height than they use.
procedure FitWizardToTheScreen();
var
  Area: TWorkArea;
begin
  if not SystemParametersInfoW(48, 0, Area, 0) then
    Exit;
  if WizardForm.Height > Area.Bottom - Area.Top then
  begin
    WizardForm.Height := Area.Bottom - Area.Top;
    WizardForm.Top := Area.Top;
  end;
end;

// Setup's window in front once it shows.
//
// After the User Account Control prompt, Windows gave the foreground back to the window in front
// before it, such as File Explorer or the browser that downloaded Setup, and the wizard opened behind
// that window. Windows lets a process take the foreground only in a few cases, so the wizard is made
// topmost for a moment, which raises it above every other window, and then takes the foreground with
// the input of the thread whose window had it. A timer waits for the wizard to show, because it is
// not on screen yet when InitializeWizard runs, and it gives up after five seconds.
function SetTimer(hWnd, nIDEvent, uElapse, lpTimerFunc: Longword): Longword;
  external 'SetTimer@user32.dll stdcall';
function KillTimer(hWnd, nIDEvent: Longword): Boolean;
  external 'KillTimer@user32.dll stdcall';
function IsWindowVisible(hWnd: HWND): Boolean;
  external 'IsWindowVisible@user32.dll stdcall';
function GetForegroundWindow(): HWND;
  external 'GetForegroundWindow@user32.dll stdcall';
function SetForegroundWindow(hWnd: HWND): Boolean;
  external 'SetForegroundWindow@user32.dll stdcall';
function SetWindowPos(hWnd: HWND; hWndInsertAfter: Integer; X, Y, cx, cy: Integer; uFlags: Cardinal): Boolean;
  external 'SetWindowPos@user32.dll stdcall';
function GetWindowThreadProcessId(hWnd: HWND; var lpdwProcessId: Cardinal): Cardinal;
  external 'GetWindowThreadProcessId@user32.dll stdcall';
function GetCurrentThreadId(): Cardinal;
  external 'GetCurrentThreadId@kernel32.dll stdcall';
function AttachThreadInput(idAttach, idAttachTo: Cardinal; fAttach: Boolean): Boolean;
  external 'AttachThreadInput@user32.dll stdcall';
function GetTopWindow(hWnd: HWND): HWND;
  external 'GetTopWindow@user32.dll stdcall';
function GetWindow(hWnd: HWND; uCmd: Cardinal): HWND;
  external 'GetWindow@user32.dll stdcall';
function GetWindowTextLength(hWnd: HWND): Integer;
  external 'GetWindowTextLengthW@user32.dll stdcall';
function GetWindowStyle(hWnd: HWND; nIndex: Integer): Cardinal;
  external 'GetWindowLongW@user32.dll stdcall';
function IsIconic(hWnd: HWND): Boolean;
  external 'IsIconic@user32.dll stdcall';
function IsWindowEnabled(hWnd: HWND): Boolean;
  external 'IsWindowEnabled@user32.dll stdcall';
function DwmGetWindowAttribute(hWnd: HWND; dwAttribute: Cardinal; var pvAttribute: Cardinal; cbAttribute: Cardinal): Integer;
  external 'DwmGetWindowAttribute@dwmapi.dll stdcall delayload';

const
  HwndTopmost = -1;
  HwndNotTopmost = -2;
  SwpNoSize = $0001;
  SwpNoMove = $0002;
  SwpNoActivate = $0010;
  SwpShowWindow = $0040;
  GwHwndNext = 2;
  GwOwner = 4;
  GwlExStyle = -20;
  WsExTopmost = $00000008;
  WsExToolWindow = $00000080;
  WsExNoActivate = $08000000;
  DwmwaCloaked = 14;

var
  FrontTimer: Longword;
  FrontTries: Integer;

procedure StopFrontTimer();
begin
  if FrontTimer <> 0 then
    KillTimer(0, FrontTimer);
  FrontTimer := 0;
end;

procedure BringSetupToFront(Wnd, Msg, TimerId, Time: Longword);
var
  Foreground: HWND;
  ForegroundThread: Cardinal;
  ThisThread: Cardinal;
  Ignored: Cardinal;
  Attached: Boolean;
begin
  FrontTries := FrontTries + 1;
  if not IsWindowVisible(WizardForm.Handle) then
  begin
    if FrontTries >= 50 then
      StopFrontTimer();
    Exit;
  end;
  StopFrontTimer();

  Foreground := GetForegroundWindow();
  if Foreground = WizardForm.Handle then
    Exit;
  SetWindowPos(WizardForm.Handle, HwndTopmost, 0, 0, 0, 0, SwpNoMove or SwpNoSize or SwpShowWindow);
  SetWindowPos(WizardForm.Handle, HwndNotTopmost, 0, 0, 0, 0, SwpNoMove or SwpNoSize or SwpShowWindow);
  ThisThread := GetCurrentThreadId();
  ForegroundThread := 0;
  if Foreground <> 0 then
    ForegroundThread := GetWindowThreadProcessId(Foreground, Ignored);
  Attached := (ForegroundThread <> 0) and (ForegroundThread <> ThisThread)
    and AttachThreadInput(ThisThread, ForegroundThread, True);
  SetForegroundWindow(WizardForm.Handle);
  if Attached then
    AttachThreadInput(ThisThread, ForegroundThread, False);
  Log('Setup brought its window to the front.');
end;

procedure StartBringingSetupToFront();
begin
  FrontTries := 0;
  FrontTimer := SetTimer(0, 0, 100, CreateCallback(@BringSetupToFront));
end;

procedure CreateShapePage();
var
  Top: Integer;
  Note: TNewStaticText;
  DesktopDescription: String;
begin
  ShapePage := CreateCustomPage(wpSelectDir,
    'How should Tabularr run?',
    'This decides which drives Tabularr can see and when it is running.');

  Top := 0;

  // Two choices rather than three. Whether Windows starts the Server at sign-in is a
  // preference, and it is a switch inside the app, in Settings > Desktop, that needs no
  // reinstall to change. What is left is the question this page can only answer at install
  // time, because it decides which session the Server lives in and a running app cannot move
  // itself between sessions.
  //
  // The option names say where the Server runs, in the user's account or as a service, rather
  // than when, because that is what decides which drives it sees. When it runs is the first
  // thing each description says.
  //
  // The Desktop shape comes first and is recommended, for the reasons the block above
  // ChooseInstallShape gives. Its description is built as a string first, so the WebView2
  // sentence is part of the text AddShapeChoice measures. Appending afterwards leaves the
  // paragraph sized for the shorter version, because the AutoSize height is computed when the
  // Caption is set.
  DesktopDescription := 'Recommended for most computers. Tabularr sees every drive you see,'
    + ' mapped drives and RaiDrive, rclone, or Google Drive included, with nothing to set up. It'
    + ' runs while you are signed in to Windows and starts when you sign in, which you can turn'
    + ' off in Settings. Your account is given access to Tabularr''s settings and database.';

  // It is said on the page where the choice is made, because it is a fact about what this
  // machine gives the user who picks it. Nothing is blocked and nothing is downloaded, and
  // the desktop window is the default browser until the runtime is there. Announcing it
  // after the install would announce it to somebody who can no longer act on it.
  //
  // This page has little room. The surface is 309 px tall at 100% scale, and the note below
  // has to fit under both choices, so re-measure on a lab clone before adding a paragraph.
  if not WebView2RuntimePresent() then
    DesktopDescription := DesktopDescription
      + ' This computer has no Microsoft Edge WebView2 Runtime, so Tabularr opens in your browser.';

  AddShapeChoice(ShapeDesktopIndex, Top,
    'In My Windows Account',
    DesktopDescription,
    '');

  // The limit gets its own labeled paragraph, because a library on a mapped or virtual drive
  // is the most common way a service install ends up scanning nothing, and a reader choosing
  // "always on" skims past it inside the description.
  AddShapeChoice(ShapeServiceIndex, Top,
    'As a Windows Service',
    'For a computer that stays on with nobody signed in. Tabularr starts with Windows, about'
    + ' two minutes after boot, and keeps running after you sign out.',
    'It cannot see mapped drives or drives from RaiDrive, rclone, or Google Drive. Libraries'
    + ' must be on local disks or \\server\share paths, and most NAS shares need an account'
    + ' set up for the service.');

  if InitialShape() = 'desktop' then
    ShapeRadios[ShapeDesktopIndex].Checked := True
  else
    ShapeRadios[ShapeServiceIndex].Checked := True;

  Note := TNewStaticText.Create(ShapePage);
  Note.Parent := ShapePage.Surface;
  Note.Left := 0;
  Note.Top := Top;
  Note.Width := ShapePage.SurfaceWidth;
  Note.WordWrap := True;
  Note.AutoSize := True;
  Note.Caption := 'The desktop app is installed either way. You can change this later by'
    + ' running Setup again.';
end;

// The height of the maintenance page's list, which holds the two options and, below Remove, the
// checkbox that deletes the data, so every row shows whole and the first click on the checkbox
// checks it rather than scrolls the list. The checkbox's caption wraps to as many lines as the
// list's width, the font, and the display's scale give it, so it is measured: a static text of
// the page's font, as wide as the room the list gives a checkbox below an option, is given the
// caption and then one line, and their heights after AutoSize are those of the rows' text. The
// room is the list's width less the indent and the box of a checkbox below an option and less a
// scroll bar, so the measure wraps no later than the list does. Each row adds the space the list
// keeps above and below its text, and the list adds its border.
function MaintenanceListHeight(Page: TInputOptionWizardPage; const CheckCaption: String): Integer;
var
  Probe: TNewStaticText;
  OneLine: Integer;
begin
  Probe := TNewStaticText.Create(Page);
  try
    Probe.Parent := Page.Surface;
    Probe.Left := 0;
    Probe.Top := 0;
    Probe.Width := Page.CheckListBox.Width - ScaleX(64);
    Probe.WordWrap := True;
    Probe.AutoSize := True;
    Probe.Caption := 'Remove';
    OneLine := Probe.Height;
    Probe.Caption := CheckCaption;
    Result := 2 * (OneLine + ScaleY(8)) + Probe.Height + ScaleY(8) + ScaleY(6);
  finally
    Probe.Free;
  end;
end;

// Whether this run shows its progress and asks nothing, which is how an update starts Setup in the session of
// the person who chose it. WizardSilent is true for /VERYSILENT as well, which shows nothing, as in session 0,
// where nobody could see it.
function ShowsProgressAlone(): Boolean;
var
  I: Integer;
begin
  Result := False;
  for I := 1 to ParamCount do
    if CompareText(ParamStr(I), '/SILENT') = 0 then
      Result := True;
end;

// Puts Setup's window in front of the others without the keyboard. The window that has the keyboard stands in
// front of it otherwise, where a maximized one hides the progress.
procedure RaiseWithoutTheKeyboard();
begin
  SetWindowPos(WizardForm.Handle, HwndTopmost, 0, 0, 0, 0, SwpNoMove or SwpNoSize or SwpNoActivate);
  SetWindowPos(WizardForm.Handle, HwndNotTopmost, 0, 0, 0, 0, SwpNoMove or SwpNoSize or SwpNoActivate);
end;

var
  KeyboardGivenBack: Boolean;
  RefusingHolder: HWND;

// Whether a window is one a person could have typed in: an ordinary window of another program that is on the
// screen. Windows keeps the windows of sleeping apps as visible ones and cloaks them.
function IsAnothersWindow(Window: HWND): Boolean;
var
  ProcessId: Cardinal;
  Cloaked: Cardinal;
begin
  ProcessId := 0;
  GetWindowThreadProcessId(Window, ProcessId);
  Result := (ProcessId <> GetCurrentProcessId()) and IsWindowVisible(Window) and IsWindowEnabled(Window)
    and not IsIconic(Window) and (GetWindow(Window, GwOwner) = 0) and (GetWindowTextLength(Window) > 0)
    and (GetWindowStyle(Window, GwlExStyle) and (WsExTopmost or WsExToolWindow or WsExNoActivate) = 0);
  if not Result then
    Exit;
  Cloaked := 0;
  try
    if (DwmGetWindowAttribute(Window, DwmwaCloaked, Cloaked, 4) = 0) and (Cloaked <> 0) then
      Result := False;
  except
    Log('Windows did not say whether a window is cloaked: ' + GetExceptionMessage);
  end;
end;

// Gives the keyboard back to the program the person types in, when Setup has it.
//
// Windows gives it to Setup as Setup starts, before its window shows, so there is no earlier window to
// remember. The program that had it stands on top of the others, so the first ordinary window below Setup's own
// gets it. Windows refuses that to a program that does not have the keyboard itself, as when the hidden window
// that started Setup has it, unless the two share their input for the moment.
procedure GiveTheKeyboardBack();
var
  Holder: HWND;
  Window: HWND;
  ProcessId: Cardinal;
  HolderThread: Cardinal;
  Attached: Boolean;
begin
  Holder := GetForegroundWindow();
  ProcessId := 0;
  HolderThread := 0;
  if Holder <> 0 then
    HolderThread := GetWindowThreadProcessId(Holder, ProcessId);
  if (Holder <> 0) and (ProcessId <> GetCurrentProcessId()) and IsWindowVisible(Holder) then
    Exit;
  // Windows flashes the taskbar button of a window it refuses the keyboard, so it is asked once.
  if (Holder <> 0) and (Holder = RefusingHolder) then
    Exit;
  Window := GetTopWindow(0);
  while Window <> 0 do
  begin
    if IsAnothersWindow(Window) then
    begin
      Attached := (HolderThread <> 0) and (HolderThread <> GetCurrentThreadId())
        and AttachThreadInput(GetCurrentThreadId(), HolderThread, True);
      if not SetForegroundWindow(Window) then
        RefusingHolder := Holder
      else if not KeyboardGivenBack then
      begin
        KeyboardGivenBack := True;
        Log('Setup left the keyboard with the window below its own.');
      end;
      if Attached then
        AttachThreadInput(GetCurrentThreadId(), HolderThread, False);
      if IsWindowVisible(WizardForm.Handle) then
        RaiseWithoutTheKeyboard();
      Exit;
    end;
    Window := GetWindow(Window, GwHwndNext);
  end;
end;

var
  KeyboardTimer: Longword;

procedure StopLeavingTheKeyboard();
begin
  if KeyboardTimer <> 0 then
    KillTimer(0, KeyboardTimer);
  KeyboardTimer := 0;
end;

// Inno Setup shows its window again on each page and with it the button that cancels, and takes the keyboard.
procedure LeaveTheKeyboard(Wnd, Msg, TimerId, Time: Longword);
begin
  if WizardForm.CancelButton.Visible then
    WizardForm.CancelButton.Visible := False;
  GiveTheKeyboardBack();
end;

procedure StartLeavingTheKeyboard();
begin
  if KeyboardTimer = 0 then
    KeyboardTimer := SetTimer(0, 0, 100, CreateCallback(@LeaveTheKeyboard));
end;

// Shows the window with the progress, and leaves the keyboard with the program the person types in.
//
// Setup shows a silent run's window only once it copies files. Stopping {#AppName} comes before that and takes
// much of the time, so the window shows from there on, on the page Setup is on then, with no button, because a
// Cancel could leave {#AppName} half installed and there is nothing to choose.
procedure ShowProgressWithoutTheKeyboard();
begin
  WizardForm.BackButton.Visible := False;
  WizardForm.NextButton.Visible := False;
  WizardForm.CancelButton.Visible := False;
  WizardForm.Show();
  WizardForm.Update();
  GiveTheKeyboardBack();
  RaiseWithoutTheKeyboard();
  StartLeavingTheKeyboard();
end;

procedure InitializeWizard();
var
  ExistingVersion: String;
  Verdict: String;
  RepairCaption: String;
  DeleteDataCaption: String;
  DataNote: TNewStaticText;
  Note: TNewStaticText;
  Direction: Integer;
begin
  MaintenancePage := nil;
  ShapePage := nil;
  MigrateStartAtLogon := False;
  HadDesktopInstallation := False;
  DeleteDataIndex := -1;
  RemovalDone := False;

  // Before any page is created, because a page is laid out for the wizard's size.
  FitWizardToTheScreen();

  // A silent install shows no wizard to bring forward, and one that shows its progress stays behind the keyboard.
  if not WizardSilent then
    StartBringingSetupToFront()
  else if ShowsProgressAlone() then
  begin
    GiveTheKeyboardBack();
    StartLeavingTheKeyboard();
  end;

  // Before the early exit below, because the shape question is asked on every install rather
  // than only over an existing one. On an upgrade it is preselected on whatever is
  // registered, so drifting through the wizard changes nothing.
  CreateShapePage();

  // The uninstall entry's presence is the answer to whether the app is already installed.
  // Nothing is created when it is absent, and ShouldSkipPage below has nothing to skip.
  if not RegQueryStringValue(UninstallRootKey(), UninstallSubkey(), 'DisplayVersion', ExistingVersion) then
    Exit;

  Direction := CompareVersions('{#AppVersion}', ExistingVersion);
  if Direction > 0 then
  begin
    Verdict := 'Setup will upgrade version ' + ExistingVersion + ' to {#AppVersion}.';
    RepairCaption := 'Upgrade to {#AppName} {#AppVersion}';
  end
  else if Direction < 0 then
  begin
    Verdict := 'Setup will downgrade version ' + ExistingVersion + ' to {#AppVersion}.';
    RepairCaption := 'Downgrade to {#AppName} {#AppVersion}';
  end
  else
  begin
    // The same numeric core means either a repair or a changed channel, which are not worth
    // distinguishing to a user, because the files are replaced either way.
    Verdict := 'Setup will reinstall version {#AppVersion} over the existing files.';
    RepairCaption := 'Reinstall {#AppName} {#AppVersion} (repair)';
  end;

  MaintenancePage := CreateInputOptionPage(wpWelcome,
    'Existing installation',
    '{#AppName} ' + ExistingVersion + ' is already installed on this computer.',
    Verdict + #13#10 + 'What would you like to do?',
    True,   // exclusive - these are radio buttons
    False);

  MaintenancePage.Add(RepairCaption);
  MaintenancePage.Add('Remove {#AppName} from this computer');

  // A child of the remove radio, so it is disabled unless removal is selected and cannot be
  // armed by someone who is upgrading. It is unchecked by default, because keeping the data
  // is the outcome nobody regrets.
  DeleteDataCaption := 'Also delete my library database, settings, logs, backups, and the tools Tabularr downloaded';
  DeleteDataIndex := MaintenancePage.CheckListBox.AddCheckBox(DeleteDataCaption, '', 1, False, True, False, False, nil);

  MaintenancePage.SelectedValueIndex := MaintenanceRepairIndex;

  // As tall as its rows, and no taller, so the notes below it start right under it.
  MaintenancePage.CheckListBox.Height := MaintenanceListHeight(MaintenancePage, DeleteDataCaption);

  DataNote := TNewStaticText.Create(MaintenancePage);
  DataNote.Parent := MaintenancePage.Surface;
  DataNote.Left := 0;
  DataNote.Top := MaintenancePage.CheckListBox.Top + MaintenancePage.CheckListBox.Height + ScaleY(10);
  DataNote.Width := MaintenancePage.SurfaceWidth;
  DataNote.WordWrap := True;
  DataNote.AutoSize := True;
  // The last sentence settles it for most people, because an app that indexes a
  // library is one a user would reasonably fear deleting the library.
  DataNote.Caption := 'Deleting removes everything Tabularr stored in ' + DataRootPath()
    + ' - your library index, settings, logins, logs, and backups. It cannot be undone.'
    + ' Your media files are not touched.';

  if Direction < 0 then
  begin
    Note := TNewStaticText.Create(MaintenancePage);
    Note.Parent := MaintenancePage.Surface;
    Note.Left := 0;
    // Anchored to the note above rather than to a fixed offset. A ScaleY(52) below the list
    // is where the data note ends at 96 DPI with the default font and the default data root,
    // which are three variables this code does not own. That caption is WordWrap with
    // AutoSize, so a longer path, a larger system font or a 150% display grows it downwards
    // and the red warning prints through it. Reading Height after AutoSize has run is the
    // only offset that is true on every machine.
    Note.Top := DataNote.Top + DataNote.Height + ScaleY(10);
    Note.Width := MaintenancePage.SurfaceWidth;
    Note.WordWrap := True;
    Note.AutoSize := True;
    Note.Font.Color := clRed;
    // PrepareToInstall checks whether the target build reads the data before it stops the
    // supervisor or replaces a file, and asks before it goes on over newer data.
    Note.Caption := 'Warning: going back a version can lose data. Setup checks whether'
      + ' {#AppVersion} can read the existing database and settings before it replaces any'
      + ' file. When a newer version changed them, Setup says whether a backup from before'
      + ' that update is there to go back to, and what is lost, and asks before it goes on.';
  end;
end;

// There is no ShouldSkipPage. It existed for the account page, which is gone, as
// InteractiveSessionUser above says. The maintenance page never needed it, because on a
// machine with no existing install it is not created at all, which is a stronger guarantee
// than skipping one that exists.

// Deletes what Tabularr stored in the data root with delete-data-root.ps1, which Scripts holds
// beside the lock script it reads links with. Returns what it left, one path a line, and nothing
// only when the script says that nothing is left. The wizard's removal and the uninstaller's data
// page both end here.
function DeleteStoredData(const Scripts: String): TArrayOfString;
var
  ResultCode: Integer;
  ReportPath: String;
  Lines: TArrayOfString;
  I: Integer;
begin
  ReportPath := ExpandConstant('{tmp}\deleted-data.txt');
  DeleteFile(ReportPath);
  if not Exec('powershell.exe',
      '-NoProfile -NonInteractive -ExecutionPolicy Bypass -File "' + Scripts + '\setup-delete-data-root.ps1"'
        + ' -DataDir "' + DataRootPath() + '"'
        + ' -Report "' + ReportPath + '"',
      '', SW_HIDE, ewWaitUntilTerminated, ResultCode) then
    ResultCode := 1;
  SetArrayLength(Result, 0);
  if LoadStringsFromFile(ReportPath, Lines) then
    for I := 0 to GetArrayLength(Lines) - 1 do
      if Trim(Lines[I]) <> '' then
      begin
        SetArrayLength(Result, GetArrayLength(Result) + 1);
        Result[GetArrayLength(Result) - 1] := Trim(Lines[I]);
      end;
  if (GetArrayLength(Result) = 0) and ((ResultCode <> 0) or DirExists(DataRootPath())) then
  begin
    SetArrayLength(Result, 1);
    Result[0] := DataRootPath();
  end;
  for I := 0 to GetArrayLength(Result) - 1 do
    Log('Left: ' + Result[I]);
end;

// Says what a deletion left. A message box holds 20 lines, and a longer list opens in a text file
// on the desktop of the person who ran this.
procedure ShowLeftData(const Intro: String; const Left: TArrayOfString);
var
  Shown: String;
  FilePath: String;
  ErrorCode: Integer;
  I: Integer;
begin
  Shown := '';
  for I := 0 to GetArrayLength(Left) - 1 do
    if I < 20 then
      Shown := Shown + #13#10 + Left[I];
  if GetArrayLength(Left) > 20 then
  begin
    FilePath := ExpandConstant('{userdesktop}\Tabularr files left.txt');
    if SaveStringsToUTF8File(FilePath, Left, False) then
    begin
      Shown := Shown + #13#10 + #13#10 + 'All ' + IntToStr(GetArrayLength(Left)) + ' are listed in ' + FilePath + '.';
      ShellExec('open', FilePath, '', '', SW_SHOWNORMAL, ewNoWait, ErrorCode);
    end
    else
      for I := 20 to GetArrayLength(Left) - 1 do
        Shown := Shown + #13#10 + Left[I];
  end;
  MsgBox(Intro + #13#10 + Shown, mbInformation, MB_OK);
end;

// Run the existing installation's own uninstaller, then optionally delete the data root.
//
// Three things here are not obvious and each was a failure mode:
//
//  1. The command comes from the registry's UninstallString rather than from a guessed
//     unins000.exe path. A repaired or renumbered install has unins001.exe, and a wrong
//     guess reports that an install which is still there has been removed.
//  2. /VERYSILENT and /SUPPRESSMSGBOXES stop the old uninstaller's own prompts, including
//     the data question this script adds, asking the user a second time. This page has
//     collected the answer.
//  3. Exec returns immediately. An Inno uninstaller copies itself to %TEMP% and the process
//     Exec started exits at once, so ewWaitUntilTerminated waits for the stub rather than
//     for the uninstall. Deleting the data root at that point races a service that is still
//     being stopped and files that are still being removed. The wait is therefore on the
//     uninstall registry key disappearing, which is the last thing an Inno uninstall does.
procedure PerformRemoval();
var
  DeleteData: Boolean;
  LeftData: TArrayOfString;
  UninstallCommand: String;
  ResultCode: Integer;
  Waited: Integer;
  DataRoot: String;
begin
  DataRoot := DataRootPath();
  DeleteData := (DeleteDataIndex >= 0) and MaintenancePage.Values[DeleteDataIndex];

  if DeleteData then
  begin
    // MB_DEFBUTTON2 makes No the default, so Enter and a stray double-click on the wizard's
    // Next button cannot carry through into a deletion.
    if MsgBox('Delete all {#AppName} data?' + #13#10 + #13#10
      + 'This permanently deletes what Tabularr stored in ' + DataRoot + ' - your library index, settings,'
      + ' logins, logs, and backups. It cannot be undone.' + #13#10 + #13#10
      + 'Your media files are not touched.' + #13#10 + #13#10
      + 'Continue?', mbConfirmation, MB_YESNO or MB_DEFBUTTON2) <> IDYES then
      Exit;
  end;

  if not RegQueryStringValue(UninstallRootKey(), UninstallSubkey(), 'UninstallString', UninstallCommand) then
  begin
    MsgBox('Setup could not find the uninstaller. Remove {#AppName} in Windows Settings ' + #$2192
      + ' Apps instead. Nothing has been deleted.', mbError, MB_OK);
    Exit;
  end;

  UninstallCommand := RemoveQuotes(UninstallCommand);

  if not Exec(UninstallCommand, '/VERYSILENT /SUPPRESSMSGBOXES /NORESTART', '',
    SW_HIDE, ewWaitUntilTerminated, ResultCode) then
  begin
    MsgBox('Setup could not start the uninstaller. Remove {#AppName} in Windows Settings ' + #$2192
      + ' Apps instead. Nothing has been deleted.', mbError, MB_OK);
    Exit;
  end;

  // 60 seconds, because the uninstall stops a service, waits for it, and removes about
  // 45 MB of files.
  Waited := 0;
  while (Waited < 60000) and RegKeyExists(UninstallRootKey(), UninstallSubkey()) do
  begin
    Sleep(500);
    Waited := Waited + 500;
  end;

  if RegKeyExists(UninstallRootKey(), UninstallSubkey()) then
  begin
    // Nothing is deleted on a timeout. The uninstall may still be running, and pulling the
    // data root from under a service that has not stopped is how a half-removed install
    // becomes an unrecoverable one.
    MsgBox('The uninstaller did not finish within a minute, so your library database, settings, logs,'
      + ' backups, and the tools Tabularr downloaded were not deleted. Check the list of apps in Windows Settings, then try again.',
      mbError, MB_OK);
    Exit;
  end;

  if DeleteData then
  begin
    // Setup runs elevated, under PrivilegesRequired=admin, and the data root is locked to
    // SYSTEM and Administrators, so this is the one context that can remove it. The silent
    // uninstaller above never does this on its own.
    ExtractTemporaryFile('setup-lock-data-root.ps1');
    ExtractTemporaryFile('setup-delete-data-root.ps1');
    LeftData := DeleteStoredData(ExpandConstant('{tmp}'));
    if GetArrayLength(LeftData) = 0 then
      MsgBox('{#AppName} was removed, with everything it stored in ' + DataRoot + '.', mbInformation, MB_OK)
    else
      ShowLeftData('{#AppName} was removed. Its data was deleted, except what is listed here:', LeftData);
  end
  else
    MsgBox('{#AppName} was removed.' + #13#10 + #13#10
      + 'Your library database, settings, logs, backups, and the tools Tabularr downloaded are still in ' + DataRoot + '.',
      mbInformation, MB_OK);

  // Leave. There is no API for finishing a wizard early, so this flags it, closes the form,
  // and has CancelButtonClick skip the confirmation prompt. Setup's exit code reads as
  // user-canceled, which is accurate, because the user chose not to install, and nothing
  // consumes it here.
  RemovalDone := True;
  WizardForm.Close;
end;

// Declared here and defined with the rest of the tools-page code below. NextButtonClick calls
// it, as the comment inside says, and Pascal has to know about it first. Moving the whole
// tools block up here to avoid one forward declaration would separate it from what it belongs
// with.
procedure ExamineTools(); forward;

function NextButtonClick(CurPageID: Integer): Boolean;
var
  Refusal: String;
begin
  Result := True;

  // A folder Tabularr could not start from keeps the wizard on the folder page with the
  // reason, so the person can choose another. A silent install meets the same rule in
  // StopAndPrepare, before anything is written.
  if (CurPageID = wpSelectDir) and not WizardSilent then
  begin
    Refusal := ProgramFolderRefusal(WizardDirValue());
    if Refusal <> '' then
    begin
      MsgBox(Refusal, mbError, MB_OK);
      Result := False;
      Exit;
    end;
  end;

  if (MaintenancePage <> nil) and (CurPageID = MaintenancePage.ID)
    and (MaintenancePage.SelectedValueIndex = MaintenanceRemoveIndex) then
  begin
    PerformRemoval();
    // Never advance. Either the wizard is closing, or the user is looking at the reason it
    // is not, and the page they need is the one they are on.
    Result := False;
    Exit;
  end;

  // The media tools are probed here, on the way out of the shape page, so nothing on the
  // tasks page pumps the message loop while that page is on screen.
  //
  // The symptom is the three tool boxes appearing checked and then unchecking themselves
  // under the user's cursor. Two measurements explain it:
  //
  //   1. WizardForm.TasksList is empty until wpSelectTasks is entered. Items.Count is 0 in
  //      InitializeWizard and still 0 in NextButtonClick on the page before it, because Inno
  //      builds the list on entry, which is also when it evaluates each task's Check:. The
  //      checkbox state therefore cannot be set in advance, which is why
  //      ReflectDetectedTools() stays in CurPageChanged.
  //
  //   2. What lets the intermediate state paint is Inno's Exec(), which runs a message loop
  //      while it waits. ExamineTools() shells out to where.exe up to six times, in
  //      SystemProvidesPackage, and each of those pumped the queue from inside
  //      CurPageChanged, so the page, already visible with its defaults, got a paint in the
  //      middle of the detection. With no Exec in that window, the population, the
  //      unchecking, the list resize and the note land in one paint. A machine whose tools
  //      are all managed never hit this, because that check is a FileExists and pumps
  //      nothing.
  //
  // The work therefore moves to a Next click, where a pumped message loop costs nothing and
  // is invisible, which is why RememberRegisteredLogonTaskUser is primed early too. It runs
  // once, gated by ToolsExamined, so ReflectDetectedTools() on the tasks page has only an
  // answer to apply.
  //
  // The service warning comes first, because No keeps the user on this page and the tools
  // need examining only once they leave it.
  if (ShapePage <> nil) and (CurPageID = ShapePage.ID) then
  begin
    if ShapeIsService() and not WizardSilent and not ConfirmServiceReach() then
    begin
      Result := False;
      Exit;
    end;
    ExamineTools();
  end;
end;

procedure CancelButtonClick(CurPageID: Integer; var Cancel, Confirm: Boolean);
begin
  // A removal that has already succeeded is not something to confirm a cancel about, because
  // the work is done and the question would read as an offer to undo it.
  if RemovalDone then
    Confirm := False;
end;

// The uninstaller's own data question. Apps & features, and everything else that runs
// unins000.exe directly, never reaches the wizard page above.
//
// It is a checkbox on a page rather than a Yes/No box. Clicking Yes on a popup that appeared
// unbidden is a reflex, and checking a box the user reached for is a decision. The wizard's
// own removal path, the maintenance page above, puts the choice the same way round, and two
// surfaces answering one question in two shapes is how one of them ends up answered by
// accident.
//
// It is asked in InitializeUninstallProgressForm below, before anything is removed and while
// the UI is live, and acted on at usPostUninstall, after [UninstallRun] has stopped and
// unregistered the service. Deleting a live SQLite database from under a running service is
// what that ordering avoids.
var
  UninstallDeleteData: Boolean;

// The uninstaller has no wizard and no CreateInputOptionPage. It has one progress form, and
// Inno lets a script dress it before the removal starts, so the page below is built out of
// that form's own parts:
//
//   - A new TNewNotebookPage in InnerNotebook, made active for the duration. It has to be a
//     new page rather than the form's own InnerPage, because on the uninstall form InnerPage
//     is not inside InnerNotebook: it starts at the top of the client area, underneath the
//     header labels, so controls parented to it are drawn through the page heading. Measured
//     with a probe, a control at StatusLabel's own Top lands 58 px higher on InnerPage than
//     on a page of InnerNotebook, across the heading.
//   - PageNameLabel and PageDescriptionLabel, borrowed for a heading and handed back.
//   - An Uninstall button cloned from CancelButton's geometry, because the form ships one
//     button and a page that cannot be confirmed cannot be left.
//   - ShowModal, which turns a progress form into a form that asks something.
//
// Everything borrowed is put back afterwards, including InnerNotebook's previously active
// page, which is read rather than assumed, so the removal that follows draws its normal
// progress UI with none of this left on it.
procedure InitializeUninstallProgressForm();
var
  DataPage: TNewNotebookPage;
  SavedActivePage: TNewNotebookPage;
  DeleteDataCheck: TNewCheckBox;
  Explain: TNewStaticText;
  Consequence: TNewStaticText;
  UninstallButton: TNewButton;
  SavedPageName: String;
  SavedPageDescription: String;
  SavedCancelModalResult: Integer;
  Answer: Integer;
begin
  UninstallDeleteData := False;

  // A silent uninstall keeps the data. There is nobody to ask, and the safe answer to an
  // unasked question about someone's library is no. It is what verify-install.ps1's
  // T12 and T13 rows assert, and what the wizard's own removal path depends
  // on when it drives this uninstaller with /VERYSILENT.
  if UninstallSilent then
    Exit;

  DataPage := TNewNotebookPage.Create(UninstallProgressForm);
  DataPage.Notebook := UninstallProgressForm.InnerNotebook;
  DataPage.Parent := UninstallProgressForm.InnerNotebook;
  DataPage.Align := alClient;

  // StatusLabel's own Left, Top and Width, so this text sits where the progress text will
  // sit a moment later. Hardcoded margins are right at 96 DPI and wrong at 125%.
  Explain := TNewStaticText.Create(UninstallProgressForm);
  Explain.Parent := DataPage;
  Explain.Left := UninstallProgressForm.StatusLabel.Left;
  Explain.Top := UninstallProgressForm.StatusLabel.Top;
  Explain.Width := UninstallProgressForm.StatusLabel.Width;
  Explain.WordWrap := True;
  Explain.AutoSize := True;
  // The caption is set last, and everything below is anchored on the real Height AutoSize
  // then produces, which is the rule the maintenance page's notes follow: a longer data root
  // or a larger system font grows this label downwards.
  Explain.Caption := 'Your library database, settings, logins, logs, backups, and the tools Tabularr downloaded are in'
    + #13#10 + DataRootPath() + #13#10 + #13#10
    + 'They stay unless you say otherwise, so a later reinstall picks them up again.';

  // Unchecked, because keeping the data is the outcome nobody regrets.
  DeleteDataCheck := TNewCheckBox.Create(UninstallProgressForm);
  DeleteDataCheck.Parent := DataPage;
  DeleteDataCheck.Left := UninstallProgressForm.StatusLabel.Left;
  DeleteDataCheck.Top := Explain.Top + Explain.Height + ScaleY(16);
  DeleteDataCheck.Width := UninstallProgressForm.StatusLabel.Width;
  DeleteDataCheck.Height := ScaleY(17);
  DeleteDataCheck.Checked := False;
  DeleteDataCheck.Caption := 'Also delete my library database, settings, logs, backups, and the tools Tabularr downloaded';

  Consequence := TNewStaticText.Create(UninstallProgressForm);
  Consequence.Parent := DataPage;
  Consequence.Left := UninstallProgressForm.StatusLabel.Left + ScaleX(20);
  Consequence.Top := DeleteDataCheck.Top + DeleteDataCheck.Height + ScaleY(6);
  Consequence.Width := UninstallProgressForm.StatusLabel.Width - ScaleX(20);
  Consequence.WordWrap := True;
  Consequence.AutoSize := True;
  Consequence.Caption := 'Permanent, and it cannot be undone.'
    + ' Your media files are not touched.';

  SavedPageName := UninstallProgressForm.PageNameLabel.Caption;
  SavedPageDescription := UninstallProgressForm.PageDescriptionLabel.Caption;
  UninstallProgressForm.PageNameLabel.Caption := 'Your {#AppName} data';
  UninstallProgressForm.PageDescriptionLabel.Caption :=
    'Decide what happens to it before the removal starts.';

  UninstallButton := TNewButton.Create(UninstallProgressForm);
  UninstallButton.Parent := UninstallProgressForm;
  UninstallButton.Left := UninstallProgressForm.CancelButton.Left
    - UninstallProgressForm.CancelButton.Width - ScaleX(10);
  UninstallButton.Top := UninstallProgressForm.CancelButton.Top;
  UninstallButton.Width := UninstallProgressForm.CancelButton.Width;
  UninstallButton.Height := UninstallProgressForm.CancelButton.Height;
  UninstallButton.Caption := '&Uninstall';
  UninstallButton.ModalResult := mrOK;
  // It is safe as the default button because the destructive half is a checkbox: Enter
  // confirms the removal the user asked for and cannot, on its own, delete data.
  UninstallButton.Default := True;

  SavedCancelModalResult := UninstallProgressForm.CancelButton.ModalResult;
  UninstallProgressForm.CancelButton.Enabled := True;
  UninstallProgressForm.CancelButton.ModalResult := mrCancel;

  SavedActivePage := UninstallProgressForm.InnerNotebook.ActivePage;
  UninstallProgressForm.InnerNotebook.ActivePage := DataPage;

  Answer := UninstallProgressForm.ShowModal();

  // The box is read before the page is dismantled, and only when the page was confirmed,
  // because a checked box on a canceled page is not an instruction to delete anything.
  UninstallDeleteData := (Answer <> mrCancel) and DeleteDataCheck.Checked;

  UninstallProgressForm.InnerNotebook.ActivePage := SavedActivePage;
  UninstallProgressForm.PageNameLabel.Caption := SavedPageName;
  UninstallProgressForm.PageDescriptionLabel.Caption := SavedPageDescription;
  UninstallProgressForm.CancelButton.ModalResult := SavedCancelModalResult;
  UninstallButton.Visible := False;

  // Abort rather than Exit, because the uninstall has not started and this is the documented
  // way to stop it from here. Returning normally would remove the program the user declined
  // to remove.
  if Answer = mrCancel then
    Abort();
end;

// What the deletion left, which the message at the end names.
var
  UninstallLeftData: TArrayOfString;

// The scripts are copied before the program's files go, and run once the app has stopped. Inno
// shows UninstalledAll after usPostUninstall and before usDone, with one text whatever the person
// chose, so the message that says what happened to the data comes at usDone, right after it, and
// reads the checkbox.
procedure CurUninstallStepChanged(CurUninstallStep: TUninstallStep);
var
  Installer: String;
begin
  if UninstallDeleteData and (CurUninstallStep = usUninstall) then
  begin
    Installer := ExpandConstant('{app}\deploy\windows\installer');
    CopyFile(Installer + '\lock-data-root.ps1', ExpandConstant('{tmp}\setup-lock-data-root.ps1'), False);
    CopyFile(Installer + '\delete-data-root.ps1', ExpandConstant('{tmp}\setup-delete-data-root.ps1'), False);
  end;
  if UninstallDeleteData and (CurUninstallStep = usPostUninstall) then
    UninstallLeftData := DeleteStoredData(ExpandConstant('{tmp}'));
  if (CurUninstallStep <> usDone) or UninstallSilent then
    Exit;
  if not UninstallDeleteData then
    MsgBox('Your library database, settings, logs, backups, and the tools Tabularr downloaded are still in '
      + DataRootPath() + ', so a later install picks them up again.', mbInformation, MB_OK)
  else if GetArrayLength(UninstallLeftData) = 0 then
    MsgBox('Your library database, settings, logs, backups, and the tools Tabularr downloaded were deleted too.',
      mbInformation, MB_OK)
  else
    ShowLeftData('{#AppName}''s data was deleted, except what is listed here:', UninstallLeftData);
end;

// Whether Setup runs with /CLAIMCODE, which makes a new install ask for a claim code before
// anyone can use it. See App\Config\Deployment\ClaimCodeSwitch.
function ClaimCodeRequested(): Boolean;
var
  I: Integer;
begin
  Result := False;
  for I := 1 to ParamCount do
    if CompareText(ParamStr(I), '/CLAIMCODE') = 0 then
    begin
      Result := True;
      Exit;
    end;
end;

function ForcedDowngradeRequested(): Boolean;
var
  I: Integer;
begin
  Result := False;
  for I := 1 to ParamCount do
    if CompareText(ParamStr(I), '/FORCEDOWNGRADE') = 0 then
    begin
      Result := True;
      Exit;
    end;
end;

// Whether the program folder was open to accounts that are not administrators when this run
// began. Its files may then have been changed, so Setup runs none of them.
var
  ProgramFolderWasOpen: Boolean;

// Close the program folder to accounts that are not administrators, before Setup runs
// anything from it or copies a file into it. A folder outside Program Files, such as
// C:\Tabularr, inherits entries that let every signed-in account change its scripts, and
// Setup and the service run them. lock-program-folder.ps1 says what it changes. Returns ''
// or the reason Setup stops.
function LockProgramFolder(): String;
var
  ResultCode: Integer;
  ReportPath: String;
  Lines: TArrayOfString;
  I: Integer;
begin
  Result := '';
  ProgramFolderWasOpen := False;
  ExtractTemporaryFile('setup-lock-program-folder.ps1');
  ReportPath := ExpandConstant('{tmp}\program-folder.txt');
  if not Exec('powershell.exe',
      '-NoProfile -NonInteractive -ExecutionPolicy Bypass -File "'
        + ExpandConstant('{tmp}\setup-lock-program-folder.ps1') + '"'
        + ' -AppDir "' + ExpandConstant('{app}') + '"'
        + ' -Report "' + ReportPath + '"',
      '', SW_HIDE, ewWaitUntilTerminated, ResultCode) then
    ResultCode := 1;
  if LoadStringsFromFile(ReportPath, Lines) then
    for I := 0 to GetArrayLength(Lines) - 1 do
      Log(Trim(Lines[I]));
  if ResultCode = 10 then
    ProgramFolderWasOpen := True
  else if ResultCode <> 0 then
    Result := 'Setup could not make ' + ExpandConstant('{app}') + ' safe to install into, because other'
      + ' accounts on this PC could change the programs in it. No files were changed.'
      + #13#10 + #13#10 + 'Choose a folder under Program Files.';
end;

// Refuse a data root another account owns when it holds a link, or is one. post-install.ps1
// makes Administrators own such a root with everything in it, and a link there names a
// folder of that account's choosing. lock-data-root.ps1 says what it checks. Returns '' or
// the reason Setup stops.
function DataRootRefusal(): String;
var
  ResultCode: Integer;
  ReportPath: String;
  Lines: TArrayOfString;
  I: Integer;
  Detail: String;
begin
  Result := '';
  ExtractTemporaryFile('setup-lock-data-root.ps1');
  ReportPath := ExpandConstant('{tmp}\data-root.txt');
  if not Exec('powershell.exe',
      '-NoProfile -NonInteractive -ExecutionPolicy Bypass -File "'
        + ExpandConstant('{tmp}\setup-lock-data-root.ps1') + '"'
        + ' -DataDir "' + DataRootPath() + '"'
        + ' -Report "' + ReportPath + '"',
      '', SW_HIDE, ewWaitUntilTerminated, ResultCode) then
    ResultCode := 1;
  Detail := '';
  if LoadStringsFromFile(ReportPath, Lines) then
    for I := 0 to GetArrayLength(Lines) - 1 do
    begin
      Log(Trim(Lines[I]));
      Detail := Detail + Trim(Lines[I]) + ' ';
    end;
  if ResultCode = 0 then
    Exit;
  if Detail = '' then
    Result := 'Setup could not check the data folder ' + DataRootPath() + ', so it stopped. No files were'
      + ' changed. Restart the computer and run Setup again.'
  else
    Result := Trim(Detail) + ' No files were changed.'
      + #13#10 + #13#10 + 'Run Setup again once this is fixed.';
end;

// Create the data root closed, or close an existing one, before any file is copied. Without
// this the root [Dirs] creates keeps %ProgramData%'s entries for the whole copy, so another
// account could plant a link in it that an Administrators-owned root then keeps. It runs last
// in PrepareToInstall, from the same temporary copy as the check, and refuses a link the check
// refuses that was planted since. The Desktop shape's account is named, because a data root an
// earlier Setup closed carries its grant and is left as it is. lock-data-root.ps1 -Prepare says
// what it does. Returns '' or the reason Setup stops.
function DataRootPrepare(): String;
var
  ResultCode: Integer;
  ReportPath: String;
  Lines: TArrayOfString;
  I: Integer;
  Detail: String;
  AccountParam: String;
begin
  Result := '';
  ExtractTemporaryFile('setup-lock-data-root.ps1');
  ReportPath := ExpandConstant('{tmp}\data-root-prepare.txt');
  AccountParam := '';
  if SelectedShapeIsTask() and (SelectedLogonUser() <> '') then
    AccountParam := ' -Account "' + SelectedLogonUser() + '"';
  if not Exec('powershell.exe',
      '-NoProfile -NonInteractive -ExecutionPolicy Bypass -File "'
        + ExpandConstant('{tmp}\setup-lock-data-root.ps1') + '"'
        + ' -DataDir "' + DataRootPath() + '"'
        + ' -Prepare' + AccountParam
        + ' -Report "' + ReportPath + '"',
      '', SW_HIDE, ewWaitUntilTerminated, ResultCode) then
    ResultCode := 1;
  Detail := '';
  if LoadStringsFromFile(ReportPath, Lines) then
    for I := 0 to GetArrayLength(Lines) - 1 do
    begin
      Log(Trim(Lines[I]));
      Detail := Detail + Trim(Lines[I]) + ' ';
    end;
  if ResultCode = 0 then
    Exit;
  if Detail = '' then
    Result := 'Setup could not prepare the data folder ' + DataRootPath() + ', so it stopped. No files were'
      + ' changed. Restart the computer and run Setup again.'
  else
    Result := Trim(Detail) + ' No files were changed.'
      + #13#10 + #13#10 + 'Run Setup again once this is fixed.';
end;

// Tabularr's own updater names /UPDATEOUTCOME=, and nobody else does. It chose this file by
// the feed's word that it is newer, so a file that holds an older version than the installed
// one is not what the feed promised, and Setup refuses it whatever the data would allow. A
// person who runs Setup by hand chose the file, and DowngradeCompatibilityError decides for them.
function UpdateDowngradeRefusal(): String;
var
  ExistingVersion: String;
begin
  Result := '';
  if ExpandConstant('{param:UPDATEOUTCOME|}') = '' then
    Exit;
  if not RegQueryStringValue(UninstallRootKey(), UninstallSubkey(), 'DisplayVersion', ExistingVersion) then
    Exit;
  if CompareVersions('{#AppVersion}', ExistingVersion) >= 0 then
    Exit;
  Result := 'The downloaded Setup holds version {#AppVersion}, which is older than the installed version '
    + ExistingVersion + ', and an update never installs an older version. No files were changed.';
end;

// A downgrade checks the existing data before the old files and supervisor are touched.
function DowngradeCompatibilityError(): String;
var
  ExistingVersion: String;
  ResultCode: Integer;
  ReportPath: String;
  Lines: TArrayOfString;
  I: Integer;
  Detail: String;
  Params: String;
  CheckStarted: Boolean;
  CouldNotCheck: String;
begin
  Result := '';
  if not RegQueryStringValue(UninstallRootKey(), UninstallSubkey(), 'DisplayVersion', ExistingVersion) then
    Exit;
  if CompareVersions('{#AppVersion}', ExistingVersion) >= 0 then
    Exit;

  ExtractTemporaryFile('check-downgrade.php');
  ExtractTemporaryFile('check-downgrade.ps1');
  ReportPath := ExpandConstant('{tmp}\downgrade-check.txt');
  Params := '-NoProfile -NonInteractive -ExecutionPolicy Bypass -File "'
    + ExpandConstant('{tmp}\check-downgrade.ps1') + '"'
    + ' -AppDir "' + ExpandConstant('{app}') + '"'
    + ' -DataDir "' + DataRootPath() + '"'
    + ' -Checker "' + ExpandConstant('{tmp}\check-downgrade.php') + '"'
    + ' -TargetDatabaseSchema {#DbSchemaVersion}'
    + ' -TargetMinimumDatabaseSchema {#DbMinimumSchemaVersion}'
    + ' -TargetConfigSchema {#ConfigSchemaVersion}'
    + ' -TargetVersion "{#AppVersion}"'
    + ' -Report "' + ReportPath + '"';

  // The check runs the installed PHP, which an open program folder may have had replaced.
  CheckStarted := False;
  if not ProgramFolderWasOpen then
    CheckStarted := Exec('powershell.exe', Params, '', SW_HIDE, ewWaitUntilTerminated, ResultCode);
  if not CheckStarted then
    ResultCode := 2;
  if ResultCode = 0 then
    Exit;

  // The report's lines stay lines, because the newer-data report ends with a backup's file
  // name on a line of its own, which the message box would otherwise break inside a sentence.
  Detail := '';
  if LoadStringsFromFile(ReportPath, Lines) then
    for I := 0 to GetArrayLength(Lines) - 1 do
      Detail := Detail + Trim(Lines[I]) + #13#10;
  Detail := Trim(Detail);
  if Detail = '' then
    Detail := 'The database or configuration could not be checked.';
  // Newer data. The older version changes nothing by itself and offers the backup the update
  // made, which the report names with what restoring it loses, so a person who reads that may
  // go on. A silent install has nobody to read it.
  if ResultCode = 3 then
  begin
    if WizardSilent then
    begin
      if ForcedDowngradeRequested() then
        Exit;
      Result := 'A newer version of Tabularr changed this installation''s data. No files were changed.'
        + #13#10 + #13#10 + Trim(Detail) + #13#10 + #13#10
        + 'Run Setup without /SILENT to read this and choose, or with /FORCEDOWNGRADE to install {#AppVersion} anyway.';
      Exit;
    end;
    if MsgBox('A newer version of Tabularr changed this installation''s data.'
        + #13#10 + #13#10 + Trim(Detail) + #13#10 + #13#10
        + 'Install {#AppName} {#AppVersion} anyway?', mbConfirmation, MB_YESNO or MB_DEFBUTTON2) <> IDYES then
      Result := 'Setup did not install the older version. No files were changed.';
    Exit;
  end;

  CouldNotCheck := 'Setup could not check whether this installation is compatible with the downgrade.'
    + #13#10 + #13#10 + Trim(Detail);
  if WizardSilent then
  begin
    if ForcedDowngradeRequested() then
      Exit;
    Result := CouldNotCheck + #13#10 + #13#10
      + 'No files were changed. Run Setup with /FORCEDOWNGRADE to proceed without the compatibility check.';
    Exit;
  end;

  if MsgBox(CouldNotCheck + #13#10 + #13#10
      + 'Continue with the downgrade anyway?', mbConfirmation, MB_YESNO) <> IDYES then
    Result := 'Setup did not downgrade this installation. No files were changed.';
end;

// Says in the file /UPDATEOUTCOME= names how far Setup came. The in-app updater names it and
// waits for it, because a silent Setup has nobody to tell, and src\Updates\UpdateOutcome.php
// reads it. Its first line is 'checked', once nothing is left that stops Setup before it stops
// the app, or 'refused', and the rest is the reason.
procedure ReportUpdateOutcome(const Outcome, Reason: String);
var
  Path: String;
begin
  Path := ExpandConstant('{param:UPDATEOUTCOME|}');
  if Path = '' then
    Exit;
  // Written under another name first, so a reader never sees half of it.
  DeleteFile(Path);
  if not SaveStringToFile(Path + '.new', Utf8Encode(Outcome + #13#10 + Reason), False)
      or not RenameFile(Path + '.new', Path) then
    Log('Could not write the outcome to ' + Path);
end;

// Whether this run stopped the service, so a refusal after that can start it again.
var
  ServiceStoppedHere: Boolean;

// A previous install may still be serving, and uninstalling the service first keeps the
// files being replaced out of use. Otherwise Inno asks for a reboot to finish and the user
// has a half-updated tree until they agree. Returns '' or the reason Setup stops.
function StopAndPrepare(): String;
var
  ResultCode: Integer;
  ServiceScript: String;
  LogonTaskScript: String;
  SweepScript: String;
  KeepShortcut: String;
begin
  // Before the program folder is locked, which creates it, because nothing may be written to
  // a folder Tabularr could not start from. The folder page asks the same, and a silent
  // install given /DIR= meets it only here, as does an upgrade, which skips the folder page and
  // so is told how to move Tabularr rather than to choose a folder.
  Result := ProgramFolderRefusalOver(ExpandConstant('{app}'), WizardForm.PrevAppDir);
  if Result <> '' then
    Exit;

  // First of all, because everything after it runs from the program folder or writes to it.
  Result := LockProgramFolder();
  if Result <> '' then
    Exit;

  Result := DataRootRefusal();
  if Result <> '' then
    Exit;

  Result := UpdateDowngradeRefusal();
  if Result <> '' then
    Exit;

  Result := DowngradeCompatibilityError();
  if Result <> '' then
    Exit;

  // Before anything stops, so the update task the stop below ends has its answer by then.
  ReportUpdateOutcome('checked', '');
  if ShowsProgressAlone() then
    ShowProgressWithoutTheKeyboard();

  // First, before anything is unregistered, read which account the installed task runs as,
  // while there is still a task to ask. CurStepChanged needs the answer after this procedure
  // has removed it, and a silent install never runs InitializeWizard, so this is the only
  // point on the silent path where the question can be answered.
  RememberRegisteredLogonTaskUser();
  // The shape too, for the same reason. InitialShape() keeps its first answer, and asked
  // after the removals below it would take a Desktop install being upgraded for a fresh one.
  InitialShape();

  // The tray icons too, and before the files are replaced, because each is a process in a user's
  // session with the old version's code, which would go on reporting until that user logs out.
  // setup.exe's own copy of the sweep closes them, so an icon closes whichever version it is.
  //
  // The two removals below run the installed scripts, so neither runs when the program folder was
  // open. post-install.ps1, copied fresh into the closed folder, registers the chosen shape
  // afterwards.
  // The sweep writes the session and the account of each icon it closes, so the icons can start again once
  // the install finished, which StartTrayAgainInOtherSessions does. It writes the same of each open
  // window, before the installed scripts below end the windows, for OpenWindowsAgain.
  ExtractTemporaryFile('sweep-install-processes.ps1');
  SweepScript := ExpandConstant('{tmp}\sweep-install-processes.ps1');
  Exec('powershell.exe',
    '-NoProfile -NonInteractive -ExecutionPolicy Bypass -File "' + SweepScript
      + '" -StopIn "' + ExpandConstant('{app}') + '" -IconsAlone -ClosedList "' + ClosedTrayIconsList()
      + '" -WindowList "' + OpenWindowsList() + '"',
    '', SW_HIDE, ewWaitUntilTerminated, ResultCode);

  // The service stops before either removal below runs. Both removal scripts end every
  // process of this install they find, the service's supervisor included, even when their
  // own shape is absent. A supervisor ended under a running service is a crash to the SCM,
  // whose recovery action starts the service again 15 seconds later, in the middle of the
  // file copy, from a half-replaced tree. A stop through the SCM is one it expects, so
  // nothing restarts. This runs from setup.exe, so it holds for an upgrade from any version.
  if ServiceIsRegistered() then
  begin
    ServiceStoppedHere := True;
    Exec('powershell.exe',
      '-NoProfile -NonInteractive -Command "Stop-Service -Name {#ServiceName} -Force -ErrorAction SilentlyContinue"',
      '', SW_HIDE, ewWaitUntilTerminated, ResultCode);
  end;

  // Both shapes, for the reason [UninstallRun] carries: only one is present, nothing here
  // knows which, and both scripts report that there is nothing to remove and exit zero.
  // post-install.ps1 registers whichever shape was chosen afterwards, so removing them here
  // is also what makes switching shapes on a re-run work.
  //
  // -KeepStartupShortcut, because an upgrade is not a removal. The uninstall path takes the
  // user's per-user "start the Server when I sign in" shortcut with the task, which is right
  // when the program is going away and wrong on a routine update, where it would switch that
  // setting off for everyone who had turned it on in the app, with nothing else recording
  // that they did.
  //
  // It applies only while the machine stays in the Desktop shape. Switching to the service is
  // the one re-run where that shortcut must not survive, because nothing in the service shape
  // reads it, so it would sit in Startup running `start-app.ps1 -ServerOnly` at every sign-in
  // for a machine whose Server is already up: a no-op until the day the service is stopped,
  // and then a UAC prompt at logon from a program the user thought they had reconfigured.
  // SelectedShape() is answerable here, because the wizard pages are done by
  // PrepareToInstall, and on the silent path it falls back to /SHAPE= and then to what is
  // registered.
  LogonTaskScript := ExpandConstant('{app}\deploy\windows\install-logon-task.ps1');
  if FileExists(LogonTaskScript) and not ProgramFolderWasOpen then
  begin
    KeepShortcut := '';
    if SelectedShapeIsTask() then
      KeepShortcut := ' -KeepStartupShortcut';

    Exec('powershell.exe',
      '-NoProfile -NonInteractive -ExecutionPolicy Bypass -File "' + LogonTaskScript + '" -Uninstall' + KeepShortcut,
      '', SW_HIDE, ewWaitUntilTerminated, ResultCode);
  end;

  // A run that stays in the service shape keeps the service it stopped above. Its
  // registration and the manifest beside it hold the account the service runs as, with its
  // password, and post-install.ps1 registers the service again on that account. The
  // installed script's removal deletes that manifest, because a shape switch leaves no
  // service to use it.
  ServiceScript := ExpandConstant('{app}\deploy\windows\install-service.ps1');
  if FileExists(ServiceScript) and not ProgramFolderWasOpen
      and not (ShapeIsService() and ServiceIsRegistered()) then
    Exec('powershell.exe',
      '-NoProfile -NonInteractive -ExecutionPolicy Bypass -File "' + ServiceScript + '" -Uninstall',
      '', SW_HIDE, ewWaitUntilTerminated, ResultCode);

  // Last, and from setup.exe rather than from {app}. Everything above runs the installed
  // copy of a script, so an upgrade is swept by the version being replaced, and a machine
  // running a build whose sweep has a hole keeps that hole through the upgrade that fixes
  // it. Builds up to 0.1.0.3780-beta ended the server and left its supervisor running;
  // deploy\run-app.ps1 reads that as a crash and starts a new server five seconds later,
  // which maps {app}\runtime\frankenphp again and stops the file copy with "DeleteFile
  // failed; code 5" over pthreadVC3.dll. This copy covers what the installed one missed.
  //
  // It runs after both removals above rather than before them, because the task and the
  // service are what would start the app again, and sweeping while either is still
  // registered wins a race it does not have to run.
  //
  // A fresh install sweeps nothing and pays three WMI queries for the answer.
  Exec('powershell.exe',
    '-NoProfile -NonInteractive -ExecutionPolicy Bypass -File "' + SweepScript
      + '" -StopIn "' + ExpandConstant('{app}') + '" -WindowList "' + OpenWindowsList() + '"',
    '', SW_HIDE, ewWaitUntilTerminated, ResultCode);

  // Close the data root last, before [Dirs] and the file copy, so it is never open to another
  // account while files land in it. Closing a root no earlier close finished removes the
  // running app's own data-root grant, so it waits until the downgrade check has passed and
  // the app has stopped. A refusal above then leaves the installed app running with its access.
  Result := DataRootPrepare();
end;

// Inno stops Setup when this returns a reason. A service this run stopped and did not remove is
// started again then, since its files are still the installed version's.
function PrepareToInstall(var NeedsRestart: Boolean): String;
var
  ResultCode: Integer;
begin
  Result := StopAndPrepare();
  if Result = '' then
    Exit;
  ReportUpdateOutcome('refused', Result);
  if ServiceStoppedHere and ServiceIsRegistered() then
    Exec('powershell.exe',
      '-NoProfile -NonInteractive -Command "Start-Service -Name {#ServiceName} -ErrorAction SilentlyContinue"',
      '', SW_HIDE, ewWaitUntilTerminated, ResultCode);
end;

// What the tools page knows before it asks.
//
// There are two kinds of already installed, and the wizard tells them apart because they
// lead to different offers:
//
//   Managed. <data root>\tools\<package>\.installed.json exists, so a previous install of
//     this app put it there. The data root survives uninstall, so this is the normal state
//     of every upgrade and every reinstall. The box stays checked, because install-tool.php
//     skips a package already at the pinned version and replaces an older one, which is what
//     an upgrade should do and what a silent upgrade, which never sees this page, already
//     does. The row says it is installed, so the check mark does not read as a download.
//
//   System. The executables resolve on this machine, from chocolatey or the projects' own
//     installers. Checking the box here has a real consequence, because discovery prefers a
//     managed copy over anything on PATH, so installing this app's copy takes over three
//     tools the user has been using. That is why the default flips to unchecked, the row says
//     where the tool was found, and the note below says what checking it would mean.
//
// Detection is shallow and cannot be otherwise, because this runs on the tasks page before
// any file is laid down, so on a fresh install there is no PHP on the machine to ask. The
// two questions it asks need no app: a marker file at a documented path,
// App\Tools\Provisioning\ManagedToolPaths::MARKER_FILE, and Windows' own PATH resolver. The
// authoritative answer is install-tool.php's, at install time, and this decides only what
// the checkbox looks like.
var
  ToolsExamined: Boolean;
  // ',ffmpeg,mediainfo,' is comma-delimited at both ends, so Pos() cannot match a prefix.
  ToolsManaged: String;
  ToolsOnSystem: String;

function ToolListContains(List: String; Package: String): Boolean;
begin
  Result := Pos(',' + Package + ',', List) > 0;
end;

// Does this machine have the executable, the way a shell would find it?
//
// `where.exe` rather than a reimplementation of the search, because it is Windows' own
// resolver, it honors PATHEXT, and getting that wrong produces a checkbox that lies. The
// well-known directories are the ones App\Core\Process\ExecutableSearch searches beyond
// PATH, because these projects' installers, Tesseract's included, do not all add themselves to it, and
// Tests\Unit\Deployment\ExternalToolDeploymentVocabularyTest holds the two lists together.
function ExecutableExists(Exe: String): Boolean;
var
  ResultCode: Integer;
  Dirs: TArrayOfString;
  I: Integer;
begin
  Result := Exec('where.exe', Exe, '', SW_HIDE, ewWaitUntilTerminated, ResultCode)
    and (ResultCode = 0);
  if Result then
    Exit;

  SetArrayLength(Dirs, 5);
  Dirs[0] := ExpandConstant('{commonpf}') + '\MKVToolNix';
  Dirs[1] := ExpandConstant('{commonpf}') + '\MediaInfo';
  Dirs[2] := ExpandConstant('{commonpf}') + '\ffmpeg\bin';
  Dirs[3] := ExpandConstant('{commonappdata}') + '\chocolatey\bin';
  Dirs[4] := ExpandConstant('{commonpf}') + '\Tesseract-OCR';

  for I := 0 to GetArrayLength(Dirs) - 1 do
  begin
    if FileExists(Dirs[I] + '\' + Exe) then
    begin
      Result := True;
      Exit;
    end;
  end;
end;

// All of them, or none. MKVToolNix is three binaries and a half-present package is a broken
// one, because skipping the download when mkvmerge happens to be on PATH leaves every track
// edit failing on a missing mkvpropedit weeks later.
// SystemToolProbe::providesEntirePackage() applies the same rule.
function SystemProvidesPackage(Executables: String): Boolean;
var
  Rest: String;
  Name: String;
  Cut: Integer;
  Checked: Integer;
begin
  Result := False;
  Checked := 0;
  Rest := Executables;

  while Rest <> '' do
  begin
    Cut := Pos(',', Rest);
    if Cut > 0 then
    begin
      Name := Copy(Rest, 1, Cut - 1);
      Rest := Copy(Rest, Cut + 1, Length(Rest) - Cut);
    end
    else
    begin
      Name := Rest;
      Rest := '';
    end;

    if Name <> '' then
    begin
      if not ExecutableExists(Name) then
        Exit;
      Checked := Checked + 1;
    end;
  end;

  // An empty list would otherwise fall out of the loop as all present, which would mark a
  // package installed on every machine.
  Result := Checked > 0;
end;

// The marker install-tool.php writes last, after the tree is in place, so its presence means
// an activated install rather than a half-extracted one.
function ManagedPackageInstalled(Package: String): Boolean;
begin
  Result := FileExists(DataRootPath() + '\tools\' + Package + '\' + '.installed.json');
end;

procedure ExamineToolPackage(Package: String; Executables: String);
begin
  if ManagedPackageInstalled(Package) then
    ToolsManaged := ToolsManaged + Package + ','
  else if SystemProvidesPackage(Executables) then
    ToolsOnSystem := ToolsOnSystem + Package + ',';
end;

// Once per run. Every probe here is a process launch, and Back can revisit the tasks page
// any number of times.
procedure ExamineTools();
begin
  if ToolsExamined then
    Exit;
  ToolsExamined := True;

  ToolsManaged := ',';
  ToolsOnSystem := ',';
  ExamineToolPackage('ffmpeg', 'ffmpeg.exe,ffprobe.exe');
  ExamineToolPackage('mediainfo', 'mediainfo.exe');
  ExamineToolPackage('mkvtoolnix', 'mkvmerge.exe,mkvextract.exe,mkvpropedit.exe');
end;

// Say on each tool's own row what is already here, and uncheck what this machine provides.
//
// The status sits in the list's sub-item column, the right-hand text TNewCheckListBox draws
// beside a caption, so it is read with the box it qualifies. A single note under the list
// naming the tools left the reader matching names back up to rows. The note stays, shorter,
// for the one thing a column cannot say: what checking the box does for that kind of row.
//
// A managed row also loses its size, such as "(34 MB)", because a checked box beside a size
// reads as a download about to happen, and for a current copy nothing is downloaded. The
// [Tasks] descriptions keep the sizes, which a test asserts against the download catalog,
// and this rewrites only what is on screen.
var
  ToolsNote: TNewStaticText;
  ToolsListHeight: Integer;

// The caption without its trailing " (34 MB)", or unchanged when it has none.
function CaptionWithoutSize(Caption: String): String;
var
  Cut: Integer;
begin
  Result := Caption;
  Cut := Length(Caption);
  while (Cut > 1) and (Copy(Caption, Cut - 1, 2) <> ' (') do
    Cut := Cut - 1;
  if (Cut > 1) and (Copy(Caption, Length(Caption) - 3, 4) = ' MB)') then
    Result := Copy(Caption, 1, Cut - 2);
end;

// One row. Lead is the project's own name for itself, which is what ToolPackage::label()
// returns and what the [Tasks] descriptions above open with.
procedure ReflectToolRow(I: Integer; Lead: String; Package: String);
begin
  if Pos(Lead, WizardForm.TasksList.ItemCaption[I]) <> 1 then
    Exit;

  if ToolListContains(ToolsManaged, Package) then
  begin
    WizardForm.TasksList.ItemCaption[I] := CaptionWithoutSize(WizardForm.TasksList.ItemCaption[I]);
    WizardForm.TasksList.ItemSubItem[I] := 'Installed by {#AppName}';
  end
  else if ToolListContains(ToolsOnSystem, Package) then
  begin
    WizardForm.TasksList.Checked[I] := False;
    WizardForm.TasksList.ItemSubItem[I] := 'Found on this computer';
  end;
end;

procedure ReflectDetectedTools();
var
  I: Integer;
  Note: String;
begin
  ExamineTools();
  if (ToolsManaged = ',') and (ToolsOnSystem = ',') then
    Exit;

  for I := 0 to WizardForm.TasksList.Items.Count - 1 do
  begin
    ReflectToolRow(I, 'FFmpeg', 'ffmpeg');
    ReflectToolRow(I, 'MediaInfo', 'mediainfo');
    ReflectToolRow(I, 'MKVToolNix', 'mkvtoolnix');
  end;

  Note := '';
  if ToolsManaged <> ',' then
    Note := 'Installed by {#AppName}: Setup updates it if this version ships a newer one, and'
      + ' otherwise downloads nothing.';
  if ToolsOnSystem <> ',' then
  begin
    // A blank line between the two, because each wraps and they otherwise read as one
    // paragraph.
    if Note <> '' then
      Note := Note + #13#10 + #13#10;
    Note := Note + 'Found on this computer: {#AppName} uses that copy.' + #13#10
      + 'To download {#AppName}''s own copy instead, check its box above.';
  end;

  if ToolsNote = nil then
  begin
    ToolsListHeight := WizardForm.TasksList.Height;
    ToolsNote := TNewStaticText.Create(WizardForm);
    ToolsNote.Parent := WizardForm.TasksList.Parent;
    ToolsNote.Left := WizardForm.TasksList.Left;
    ToolsNote.Width := WizardForm.TasksList.Width;
    ToolsNote.WordWrap := True;
    ToolsNote.AutoSize := True;
  end;
  ToolsNote.Caption := Note;

  // The list gives up exactly the note's real height, measured after the caption is set,
  // because the list fills the page by default and a label placed under it would land off
  // the bottom. WordWrap with AutoSize means a larger system font or a scaled display
  // changes that height, for the reason the maintenance page's note records.
  WizardForm.TasksList.Height := ToolsListHeight - ToolsNote.Height - ScaleY(8);
  ToolsNote.Top := WizardForm.TasksList.Top + WizardForm.TasksList.Height + ScaleY(8);
end;

// The tasks of the Ready page without the size of a tool the page before calls installed, which
// Setup downloads only when this version ships a newer one.
function TasksWithoutInstalledSizes(const Tasks, NewLine: String): String;
var
  Rest: String;
  Line: String;
  Cut: Integer;
begin
  Result := '';
  Rest := Tasks;
  while Rest <> '' do
  begin
    Cut := Pos(NewLine, Rest);
    if Cut = 0 then
      Cut := Length(Rest) + 1;
    Line := Copy(Rest, 1, Cut - 1);
    Rest := Copy(Rest, Cut + Length(NewLine), Length(Rest));
    if ((Pos('FFmpeg - ', Line) > 0) and ToolListContains(ToolsManaged, 'ffmpeg'))
        or ((Pos('MediaInfo - ', Line) > 0) and ToolListContains(ToolsManaged, 'mediainfo'))
        or ((Pos('MKVToolNix - ', Line) > 0) and ToolListContains(ToolsManaged, 'mkvtoolnix')) then
      Line := CaptionWithoutSize(Line);
    if Result <> '' then
      Result := Result + NewLine;
    Result := Result + Line;
  end;
end;

// Ready to Install, with the one choice Inno's own text leaves out first after the folder.
function UpdateReadyMemo(Space, NewLine, MemoUserInfoInfo, MemoDirInfo, MemoTypeInfo, MemoComponentsInfo, MemoGroupInfo, MemoTasksInfo: String): String;
begin
  Result := '';
  if MemoDirInfo <> '' then
    Result := MemoDirInfo + NewLine + NewLine;
  Result := Result + 'How {#AppName} runs:' + NewLine + Space;
  if SelectedShapeIsTask() then
    Result := Result + 'In My Windows Account'
  else
    Result := Result + 'As a Windows Service';
  if MemoTasksInfo <> '' then
    Result := Result + NewLine + NewLine + TasksWithoutInstalledSizes(MemoTasksInfo, NewLine);
end;

// The port the installed app serves on, from its settings file, where the app writes each setting
// on a line of its own.
function ServedPort(): String;
var
  Lines: TArrayOfString;
  Line: String;
  Digits: String;
  I: Integer;
  J: Integer;
begin
  Result := '{#DefaultPort}';
  if not LoadStringsFromFile(DataRootPath() + '\config.json', Lines) then
    Exit;
  for I := 0 to GetArrayLength(Lines) - 1 do
  begin
    Line := Trim(Lines[I]);
    if Pos('"server.port"', Line) <> 1 then
      Continue;
    Line := Copy(Line, Length('"server.port"') + 1, Length(Line));
    Digits := '';
    for J := 1 to Length(Line) do
      if (Line[J] >= '0') and (Line[J] <= '9') then
        Digits := Digits + Line[J];
    if StrToIntDef(Digits, 0) > 0 then
      Result := Digits;
  end;
end;

// ServedPort for a {code:} constant, which passes a parameter this does not need.
function ServedPortParam(Param: String): String;
begin
  Result := ServedPort();
end;

// Where post-install.ps1 writes the names of the media tools it could not download.
function ToolReportPath(): String;
begin
  Result := ExpandConstant('{tmp}\tools-not-installed.txt');
end;

// What the last page says about a media tool that did not download, or ''.
function ToolFailureText(): String;
var
  Lines: TArrayOfString;
  Names: TArrayOfString;
  I: Integer;
  Count: Integer;
begin
  Result := '';
  Count := 0;
  if LoadStringsFromFile(ToolReportPath(), Lines) then
    for I := 0 to GetArrayLength(Lines) - 1 do
      if Trim(Lines[I]) <> '' then
      begin
        Count := Count + 1;
        SetArrayLength(Names, Count);
        Names[Count - 1] := Trim(Lines[I]);
      end;
  if Count = 0 then
    Exit;
  Result := Names[0];
  if Count = 2 then
    Result := Names[0] + ' and ' + Names[1];
  if Count = 3 then
    Result := Names[0] + ', ' + Names[1] + ', and ' + Names[2];
  if Count = 1 then
    Result := Result + ' could not be downloaded. Install it later from Settings ' + #$2192 + ' Media Tools.'
  else
    Result := Result + ' could not be downloaded. Install them later from Settings ' + #$2192 + ' Media Tools.';
end;

// A paragraph of the last page below Inno's own label.
function FinishedParagraph(Top: Integer; Caption: String): TNewStaticText;
begin
  Result := TNewStaticText.Create(WizardForm);
  Result.Parent := WizardForm.FinishedPage;
  Result.AutoSize := False;
  Result.WordWrap := True;
  Result.Left := WizardForm.FinishedLabel.Left;
  Result.Top := Top;
  Result.Width := WizardForm.FinishedLabel.Width;
  Result.Caption := Caption;
  Result.AdjustHeight();
end;

// The last page: where to open the app, the claim code of an install nobody has claimed, and the
// tools that did not download. Only a new install that Setup ran with /CLAIMCODE has a code, so the
// page of every other install says nothing about one. The code stays for both choices, because a
// browser asks for it in both, and the window enters it only in My Windows Account. It stands in a
// read-only field with no border, because a label's text cannot be selected and copied.
procedure ShowFinishedPage();
var
  Code: AnsiString;
  Text: String;
  Tools: String;
  Bottom: Integer;
  CodeLabel: TNewStaticText;
  CodeField: TNewEdit;
  Paragraph: TNewStaticText;
begin
  Text := 'Setup has finished installing {#AppName} on your computer. Open it from the Start menu, or at'
    + ' http://localhost:' + ServedPort() + ' in a browser on this computer.'
    + #13#10 + #13#10 + 'Click Finish to exit Setup.';

  if not LoadStringFromFile(DataRootPath() + '\claim-code.txt', Code) then
    Code := '';
  Code := Trim(Code);

  WizardForm.FinishedLabel.Caption := Text;
  WizardForm.FinishedLabel.AdjustHeight();
  Bottom := WizardForm.FinishedLabel.Top + WizardForm.FinishedLabel.Height;

  if Code <> '' then
  begin
    CodeLabel := TNewStaticText.Create(WizardForm);
    CodeLabel.Parent := WizardForm.FinishedPage;
    CodeLabel.Left := WizardForm.FinishedLabel.Left;
    CodeLabel.Top := Bottom + ScaleY(12);
    CodeLabel.Caption := 'Claim code:';

    CodeField := TNewEdit.Create(WizardForm);
    CodeField.Parent := WizardForm.FinishedPage;
    CodeField.BorderStyle := bsNone;
    CodeField.ReadOnly := True;
    CodeField.Color := WizardForm.FinishedPage.Color;
    CodeField.Left := CodeLabel.Left + CodeLabel.Width + ScaleX(4);
    CodeField.Top := CodeLabel.Top;
    CodeField.Width := WizardForm.FinishedLabel.Left + WizardForm.FinishedLabel.Width - CodeField.Left;
    CodeField.Height := CodeLabel.Height + ScaleY(2);
    CodeField.Text := String(Code);

    if SelectedShapeIsTask() then
      Text := 'The {#AppName} window enters this code for you the first time it opens, and a browser asks for it'
        + ' only until then.'
    else
      Text := '{#AppName} asks for this code when it is first opened. Write it down before you'
        + ' click Finish.';
    Paragraph := FinishedParagraph(CodeField.Top + CodeField.Height, Text);
    Bottom := Paragraph.Top + Paragraph.Height;
  end;

  Tools := ToolFailureText();
  if Tools <> '' then
  begin
    Paragraph := FinishedParagraph(Bottom + ScaleY(12), Tools);
    Bottom := Paragraph.Top + Paragraph.Height;
  end;

  WizardForm.RunList.Top := Bottom + ScaleY(12);
end;

// Setup's exit code after an install whose post-install step failed. Inno uses 1 to 8 for its
// own failures, so these sit above them, and verify-install.ps1 and the in-app updater both
// read a non-zero exit as a failed install.
const
  PostInstallNotStartedExitCode = 10;
  PostInstallFailedExitCode = 11;
  PostInstallPortHeldExitCode = 12;
  // The exit code of port-held.ps1's description when nothing holds the port any more.
  PortHeldFreeNowCode = 4;

var
  PostInstallExitCode: Integer;
  // Whether the Use Port button of the dialog about a held port moved Tabularr, which opened it, so
  // the last page does not open it a second time.
  PortSwitched: Boolean;

// The last page after a step that failed. Inno's own says that Setup has finished and offers to open
// the app, and nothing is registered that could run it.
procedure ShowUnfinishedSetup();
var
  I: Integer;
begin
  WizardForm.FinishedHeadingLabel.Caption := '{#AppName} Is Not Set Up Yet';
  WizardForm.FinishedLabel.Caption := '{#AppName} was installed, but it is not set up yet, so it cannot start.'
    + ' Run Setup again to finish. Your library and settings are kept.'
    + #13#10 + #13#10 + 'Click Finish to exit Setup.';
  WizardForm.FinishedLabel.AdjustHeight();
  // Finish runs what is checked, shown or not.
  for I := 0 to WizardForm.RunList.Items.Count - 1 do
    WizardForm.RunList.Checked[I] := False;
  WizardForm.RunList.Visible := False;
end;

procedure CurPageChanged(CurPageID: Integer);
var
  I: Integer;
begin
  if CurPageID = wpSelectTasks then
    ReflectDetectedTools();
  if CurPageID = wpFinished then
  begin
    if (PostInstallExitCode = PostInstallNotStartedExitCode) or (PostInstallExitCode = PostInstallFailedExitCode) then
      ShowUnfinishedSetup()
    else
      ShowFinishedPage();
    if PortSwitched then
      for I := 0 to WizardForm.RunList.Items.Count - 1 do
        if WizardForm.RunList.ItemCaption[I] = 'Open {#AppName}' then
          WizardForm.RunList.Checked[I] := False;
  end;
end;

// Which media-tool packages were checked, as the comma-separated list post-install.ps1's
// -Tools parameter takes. It is empty when none were.
//
// These names are App\Tools\Provisioning\ToolPackage's case values. They are the directory
// names under <data root>\tools and the CLI's --package= argument, so a typo here is a
// checkbox that installs nothing rather than a compile error.
// Tests\Unit\Deployment\ExternalToolDeploymentVocabularyTest gates this file against the
// enum for that reason.
//
// ForceThisPackage() splits the list in two. A package the machine already provides, checked
// anyway, is an explicit request to install this app's copy instead, and
// --skip-system-provided would throw that request away without a word, so it goes to
// -ForceTools, which is the same install without that flag. Everything else keeps the flag,
// which is what stops the default-checked boxes shadowing a working install on a machine this
// code never examined.
function ForceThisPackage(Package: String): Boolean;
begin
  Result := ToolListContains(ToolsOnSystem, Package);
end;

function ToolPackageList(Forced: Boolean): String;
begin
  Result := '';
  if WizardIsTaskSelected('tools\ffmpeg') and (ForceThisPackage('ffmpeg') = Forced) then
    Result := Result + 'ffmpeg,';
  if WizardIsTaskSelected('tools\mediainfo') and (ForceThisPackage('mediainfo') = Forced) then
    Result := Result + 'mediainfo,';
  if WizardIsTaskSelected('tools\mkvtoolnix') and (ForceThisPackage('mkvtoolnix') = Forced) then
    Result := Result + 'mkvtoolnix,';

  if Result <> '' then
    Result := Copy(Result, 1, Length(Result) - 1);
end;

function SelectedToolPackages(): String;
begin
  Result := ToolPackageList(False);
end;

function ForcedToolPackages(): String;
begin
  Result := ToolPackageList(True);
end;

// Report a failed post-install step to whoever is there to hear it.
//
// The dialog appears only when the wizard is visible. A silent install has nobody to answer
// it: the lab harness and the in-app updater run setup.exe as SYSTEM, with no desktop, and a
// plain MsgBox there waits forever for a click that cannot come. /SUPPRESSMSGBOXES silences
// SuppressibleMsgBox only, and a /VERYSILENT run that omits the switch still blocks on that
// one. A silent install therefore reports through the /LOG= file and the exit code, which
// GetCustomSetupExitCode returns.
procedure ReportPostInstallFailure(Message: String; Code: Integer);
begin
  PostInstallExitCode := Code;
  Log(Message);
  if not WizardSilent then
    MsgBox(Message, mbError, MB_OK);
end;

// The dialog about a held port, which deploy\windows\installer\port-held.ps1 writes and whose Use
// Port button it carries out. The script's description at its top lists the lines it writes.

// Runs port-held.ps1 with $Arguments, and answers its exit code with the lines it wrote, or -1
// when it could not run or wrote nothing.
function RunPortHeldScript(Arguments: String; OutPath: String; var Lines: TArrayOfString): Integer;
var
  Params: String;
  Code: Integer;
begin
  Result := -1;
  SetArrayLength(Lines, 0);
  DeleteFile(OutPath);
  Params := '-NoProfile -NonInteractive -ExecutionPolicy Bypass -File "'
    + ExpandConstant('{app}\deploy\windows\installer\port-held.ps1') + '" ' + Arguments
    + ' -AppDir "' + ExpandConstant('{app}') + '" -DataDir "' + DataRootPath() + '"'
    + ' -Shape ' + SelectedShape() + ' -Out "' + OutPath + '"';
  if not Exec('powershell.exe', Params, '', SW_HIDE, ewWaitUntilTerminated, Code) then
    Exit;
  if not LoadStringsFromFile(OutPath, Lines) then
    Exit;
  Result := Code;
end;

// A line of the script's file without the byte order mark PowerShell writes first.
function PortHeldLine(Lines: TArrayOfString; I: Integer): String;
begin
  Result := Lines[I];
  if (I = 0) and (Length(Result) > 0) and (Ord(Result[1]) = $FEFF) then
    Result := Copy(Result, 2, Length(Result));
end;

// What the line that starts with Key= says, or ''.
function PortHeldValue(Lines: TArrayOfString; Key: String): String;
var
  I: Integer;
  Line: String;
begin
  Result := '';
  for I := 0 to GetArrayLength(Lines) - 1 do
  begin
    Line := PortHeldLine(Lines, I);
    if Pos(Key + '=', Line) = 1 then
    begin
      Result := Copy(Line, Length(Key) + 2, Length(Line));
      Exit;
    end;
  end;
end;

// A paragraph of the dialog, as wide as the dialog's text, at Top.
function PortHeldParagraph(Form: TSetupForm; Top: Integer; Caption: String): TNewStaticText;
begin
  Result := TNewStaticText.Create(Form);
  Result.Parent := Form;
  Result.AutoSize := False;
  Result.WordWrap := True;
  Result.Left := ScaleX(20);
  Result.Top := Top;
  Result.Width := Form.ClientWidth - ScaleX(40);
  Result.Caption := Caption;
  Result.AdjustHeight();
end;

// A field of one line that holds a path or a command, so a person can select and copy it whole.
function PortHeldField(Form: TSetupForm; Top: Integer; Text: String): TNewEdit;
begin
  Result := TNewEdit.Create(Form);
  Result.Parent := Form;
  Result.ReadOnly := True;
  Result.Left := ScaleX(20);
  Result.Top := Top;
  Result.Width := Form.ClientWidth - ScaleX(40);
  Result.Text := Text;
end;

// Shows the dialog, with Failure first when the button's last move failed, and answers whether the
// person clicked Use Port. The button is there only when Free names a port.
function ShowPortHeldForm(Lines: TArrayOfString; Failure: String; Free: Integer): Boolean;
var
  Form: TSetupForm;
  Top: Integer;
  I: Integer;
  Line: String;
  Key: String;
  Value: String;
  Heading: TNewStaticText;
  Paragraph: TNewStaticText;
  Field: TNewEdit;
  UseButton: TNewButton;
  CloseButton: TNewButton;
  Gap: Integer;
begin
  // 720 by the wizard's scale is wide enough that the firewall command and the usual path of
  // config.json stand on one line at 100% and at 150%. CreateCustomForm scales the size it is given
  // by the wizard's scale itself, so the size goes in unscaled, because ScaleX here would scale it
  // twice and make the form 2,000 pixels wide at 150%, wider than a 1920 pixel screen. The form
  // keeps that size rather than grow with WizardSizePercent. The height changes below once the
  // controls are placed, and the ClientHeight it is set to there is not scaled again.
  Form := CreateCustomForm(720, 400, True, True);
  try
    Form.Caption := WizardForm.Caption;
    Top := ScaleY(18);

    Heading := TNewStaticText.Create(Form);
    Heading.Parent := Form;
    Heading.AutoSize := False;
    Heading.WordWrap := True;
    Heading.Left := ScaleX(20);
    Heading.Top := Top;
    Heading.Width := Form.ClientWidth - ScaleX(40);
    Heading.Font.Style := [fsBold];
    Heading.Caption := '{#AppName} is installed, but it cannot start yet.';
    Heading.AdjustHeight();
    Top := Top + Heading.Height + ScaleY(12);

    if Failure <> '' then
    begin
      Paragraph := PortHeldParagraph(Form, Top, Failure);
      Paragraph.Font.Color := $0000A0;
      Top := Top + Paragraph.Height + ScaleY(12);
    end;

    for I := 0 to GetArrayLength(Lines) - 1 do
    begin
      Line := PortHeldLine(Lines, I);
      Key := Copy(Line, 1, Pos('=', Line) - 1);
      Value := Copy(Line, Pos('=', Line) + 1, Length(Line));
      if (Key = 'p') or ((Key = 'offer') and (Free > 0)) then
      begin
        Paragraph := PortHeldParagraph(Form, Top, Value);
        Top := Top + Paragraph.Height + ScaleY(10);
      end
      else if (Key = 'config') or (Key = 'command') then
      begin
        Field := PortHeldField(Form, Top - ScaleY(4), Value);
        Top := Field.Top + Field.Height + ScaleY(14);
      end;
    end;

    Gap := ScaleX(8);
    CloseButton := TNewButton.Create(Form);
    CloseButton.Parent := Form;
    CloseButton.Height := ScaleY(23);
    CloseButton.Top := Top + ScaleY(6);
    CloseButton.Cancel := True;
    if Free > 0 then
    begin
      CloseButton.Caption := 'Close';
      CloseButton.ModalResult := mrCancel;
      UseButton := TNewButton.Create(Form);
      UseButton.Parent := Form;
      UseButton.Caption := 'Use Port ' + IntToStr(Free);
      UseButton.Height := CloseButton.Height;
      UseButton.Top := CloseButton.Top;
      UseButton.ModalResult := mrYes;
      UseButton.Default := True;
      UseButton.Width := Form.CalculateButtonWidth([UseButton.Caption, CloseButton.Caption]);
      CloseButton.Width := UseButton.Width;
      CloseButton.Left := Form.ClientWidth - ScaleX(20) - CloseButton.Width;
      UseButton.Left := CloseButton.Left - Gap - UseButton.Width;
      Form.ActiveControl := UseButton;
    end
    else
    begin
      CloseButton.Caption := 'OK';
      CloseButton.ModalResult := mrOk;
      CloseButton.Default := True;
      CloseButton.Width := Form.CalculateButtonWidth([CloseButton.Caption]);
      CloseButton.Left := Form.ClientWidth - ScaleX(20) - CloseButton.Width;
      Form.ActiveControl := CloseButton;
    end;
    Form.ClientHeight := CloseButton.Top + CloseButton.Height + ScaleY(16);

    Form.FlipAndCenterIfNeeded(True, WizardForm, False);
    Result := Form.ShowModal() = mrYes;
  finally
    Form.Free();
  end;
end;

// The file's lines with free= set to 0, so the dialog shows no button after a move that failed for
// a reason other than the port being taken.
procedure OfferNoPort(var Lines: TArrayOfString);
var
  I: Integer;
begin
  for I := 0 to GetArrayLength(Lines) - 1 do
    if Pos('free=', PortHeldLine(Lines, I)) = 1 then
      Lines[I] := 'free=0';
end;

// Opens Tabularr after the Use Port button moved it, through the Start menu shortcut, as the last
// page's Open Tabularr does and at the person's own rights for the reason given there.
procedure OpenTabularrAfterThePortMoved();
var
  Code: Integer;
begin
  if not ExecAsOriginalUser(ExpandConstant('{win}\explorer.exe'), '"' + ExpandConstant('{group}\{#AppName}.lnk') + '"',
      '', SW_SHOWNORMAL, ewNoWait, Code) then
    Log('Setup could not open {#AppName}: ' + SysErrorMessage(Code));
end;

// Shows the dialog about a held port, and moves Tabularr when the person clicks Use Port. It answers
// False when port-held.ps1 could not describe the port, and the caller then shows its message box.
function OfferPortHeldDialog(): Boolean;
var
  Lines: TArrayOfString;
  Fresh: TArrayOfString;
  Outcome: TArrayOfString;
  Port: Integer;
  Free: Integer;
  Code: Integer;
  Failure: String;
begin
  Result := False;
  Port := StrToIntDef(ServedPort(), {#DefaultPort});
  Code := RunPortHeldScript('-Action Describe -Port ' + IntToStr(Port), ExpandConstant('{tmp}\port-held.txt'), Lines);
  // The port came free since post-install.ps1 looked, as when post-install stopped a copy of
  // {#AppName} left running from the program folder after it checked. {#AppName} can start, so
  // the install ends as one that runs, with nothing to show.
  if Code = PortHeldFreeNowCode then
  begin
    Log('Port ' + IntToStr(Port) + ' is free now, so {#AppName} can start there.');
    PostInstallExitCode := 0;
    Result := True;
    Exit;
  end;
  if Code <> 0 then
    Exit;
  Result := True;
  Failure := '';
  while True do
  begin
    Free := StrToIntDef(PortHeldValue(Lines, 'free'), 0);
    if not ShowPortHeldForm(Lines, Failure, Free) then
      Exit;

    Log('Moving {#AppName} from port ' + IntToStr(Port) + ' to port ' + IntToStr(Free) + ', which the person chose in the dialog.');
    WizardForm.StatusLabel.Caption := 'Moving {#AppName} to port ' + IntToStr(Free) + '...';
    WizardForm.ProgressGauge.Style := npbstMarquee;
    try
      Code := RunPortHeldScript('-Action Switch -Port ' + IntToStr(Port) + ' -To ' + IntToStr(Free)
        + ' -BrowserShortcut "' + ExpandConstant('{group}\{#AppName} in Your Browser.url') + '"',
        ExpandConstant('{tmp}\port-switch.txt'), Outcome);
    finally
      WizardForm.ProgressGauge.Style := npbstNormal;
    end;

    if (Code = 0) and (PortHeldValue(Outcome, 'result') = 'ok') then
    begin
      Log('{#AppName} now uses port ' + IntToStr(Free) + ', and it answers there.');
      PostInstallExitCode := 0;
      PortSwitched := True;
      OpenTabularrAfterThePortMoved();
      Exit;
    end;

    Failure := PortHeldValue(Outcome, 'failure');
    if Failure = '' then
      Failure := 'Setup could not move {#AppName} to port ' + IntToStr(Free) + ' (exit ' + IntToStr(Code) + ').'
        + ' Its log is in the logs folder of ' + DataRootPath() + '.';
    Log(Failure);
    // A port another program took since Setup looked is followed by the next free one.
    if (PortHeldValue(Outcome, 'taken') = '1')
        and (RunPortHeldScript('-Action Describe -Port ' + IntToStr(Port), ExpandConstant('{tmp}\port-held.txt'), Fresh) = 0) then
      Lines := Fresh
    else
      OfferNoPort(Lines);
  end;
end;

// Report a finished install whose port another program holds.
//
// It is a warning, because nothing is left to repair: the supervisor is registered. The service
// waits and starts the app once the port is free, and in the Desktop shape a person starts it. Setup
// still exits non-zero, so a silent caller such as the in-app updater sees that the app is not
// answering.
procedure ReportPortHeld();
var
  IssueText: String;
  Ending: String;
begin
  IssueText := StartupIssueText();
  if SelectedShapeIsTask() then
    Ending := 'Close that program, then open {#AppName}.'
  // The waiting service's own report ends with the sentence.
  else if Pos('starts by itself', IssueText) > 0 then
    Ending := ''
  else
    Ending := '{#AppName} starts by itself once the port is free.';

  PostInstallExitCode := PostInstallPortHeldExitCode;
  Log('{#AppName} is installed, but a port it needs is held by another program.');
  Log(IssueText);
  if WizardSilent then
    Exit;
  // The message box is what a person sees when port-held.ps1 cannot describe the port.
  if not OfferPortHeldDialog() then
    MsgBox('{#AppName} is installed, but it cannot start yet.'
      + #13#10 + #13#10 + IssueText + #13#10 + Ending, mbInformation, MB_OK);
end;

// Inno calls this only after an install that would otherwise exit 0, which a failed
// post-install step is, because every file was installed.
function GetCustomSetupExitCode(): Integer;
begin
  Result := PostInstallExitCode;
end;

// Whether this run copied its files, so the scripts in the program folder are its own.
var
  FilesInstalled: Boolean;
  WindowsOpenedAgain: Boolean;

// Setup ends the window of every signed-in person, because it holds a file Setup replaces, and the finish
// page's entry that opens Tabularr is skipped in a silent run, which every update from the app is. So a
// person who clicked Install Update sat before an empty desktop and started Tabularr by hand. This opens
// Tabularr again for each person whose window the sweep found, in that person's session and with their own
// rights, and a person who had no window open gets none. open-windows-again.ps1 says how.
//
// It runs at Setup's end, however that came. After an update the Server answers by then, and one that did
// not start, or a Setup that stopped halfway, is what the window then says. Setup's own session is left out
// where a person clicked through the pages, because the finish page offers to open Tabularr there. The
// scripts of a program folder that was open to other accounts run only once Setup replaced them. An update
// that shows its progress runs it while that window still stands, so Tabularr is back before it goes, and
// the call at the end then has nothing left to do.
procedure OpenWindowsAgain();
var
  ResultCode: Integer;
  SessionId: Cardinal;
  ExceptSession: String;
  Script: String;
  ReportPath: String;
  Lines: TArrayOfString;
  I: Integer;
begin
  if WindowsOpenedAgain or not FileExists(OpenWindowsList()) or (ProgramFolderWasOpen and not FilesInstalled) then
    Exit;
  WindowsOpenedAgain := True;
  Script := ExpandConstant('{app}\deploy\windows\open-windows-again.ps1');
  if not FileExists(Script) then
    Exit;
  ExceptSession := '-1';
  SessionId := 0;
  if not WizardSilent and (ProcessIdToSessionId(GetCurrentProcessId(), SessionId) <> 0) then
    ExceptSession := IntToStr(SessionId);
  ReportPath := ExpandConstant('{tmp}\open-windows-again.txt');
  if not Exec('powershell.exe', '-NoProfile -NonInteractive -ExecutionPolicy Bypass -File "' + Script
      + '" -List "' + OpenWindowsList() + '" -ExceptSession ' + ExceptSession + ' -Report "' + ReportPath + '"',
      '', SW_HIDE, ewWaitUntilTerminated, ResultCode) then
    Log('Could not open the windows again: ' + SysErrorMessage(ResultCode))
  else if LoadStringsFromFile(ReportPath, Lines) then
    for I := 0 to GetArrayLength(Lines) - 1 do
      Log(Lines[I]);
end;

procedure DeinitializeSetup();
begin
  StopFrontTimer();
  StopLeavingTheKeyboard();
  OpenWindowsAgain();
end;

// Configure the machine and register the service, and report a failure.
//
// It is not a [Run] entry, because those ignore exit codes, so a failure would leave the
// user with an installed-looking app that never starts and no indication why. The log path
// is named in the message, because the reason lives in the step's own output rather than in
// anything the wizard shows.
procedure ConfigureTheInstall();
var
  ResultCode: Integer;
  LogPath: String;
  Params: String;
  Tools: String;
  Forced: String;
  Status: String;
  ExecOk: Boolean;
  IssueText: String;
begin
  FilesInstalled := True;

  // A silent install has nobody to warn, so the libraries the service would miss go to the
  // Setup log, and Settings > Status says the same once the app runs.
  if WizardSilent and ShapeIsService() and (ServiceReachList() <> '') then
    Log('The Windows service cannot see these libraries:' + #13#10 + ServiceReachList());

  LogPath := DataRootPath() + '\logs\install.log';

  // A plain -File call. Wrapping it in `powershell -Command "& powershell -File ... *> log"`
  // to capture the output does not survive the outer parse: the default {app} is
  // "C:\Program Files\Tabularr", it splits at the space, and PowerShell reports
  // "Processing -File 'C:\Program' failed". post-install.ps1 writes its own transcript
  // instead, which keeps this to one level of quoting.
  Params := '-NoProfile -NonInteractive -ExecutionPolicy Bypass -File "'
    + ExpandConstant('{app}\deploy\windows\installer\post-install.ps1') + '"'
    + ' -AppDir "' + ExpandConstant('{app}') + '"'
    + ' -DataDir "' + DataRootPath() + '"'
    + ' -Port ' + ServedPort();

  // Which supervisor to register. It is passed on every install, including silent ones,
  // where SelectedShape() falls back to /SHAPE= and then to whatever is registered, so an
  // unattended upgrade keeps the shape it found rather than reverting to a service.
  Params := Params + ' -Shape ' + SelectedShape();
  // The Desktop shape runs the Server as a named account, so it says which.
  if SelectedShapeIsTask() then
  begin
    Params := Params + ' -LogonUser "' + SelectedLogonUser() + '"';

    // The Server starts at sign-in unless the user has said otherwise, so that a reboot
    // leaves the app running. A new Desktop install passes the flag, and so does a Service
    // install switching to Desktop.
    //
    // An existing Desktop install is the one that has an answer to preserve:
    // PrepareToInstall keeps its shortcut when it is there, and omitting the flag when it is
    // not keeps the user's opt-out. The exception is an install from before the default,
    // whose missing shortcut is nobody's decision.
    //
    // MigrateStartAtLogon carries the older logon mode's trigger across the one upgrade
    // where the mechanism changes.
    if MigrateStartAtLogon or not HadDesktopInstallation
        or ReplacingAnInstallFromBeforeTheSignInDefault() then
      Params := Params + ' -StartAtLogon';
    if not HadDesktopInstallation then
      Params := Params + ' -NewDesktopInstall';
  end
  // The service shape grants the person at the keyboard control of the service.
  else if SelectedControlUser() <> '' then
    Params := Params + ' -ControlUser "' + SelectedControlUser() + '"';
  // The Desktop shape starts no Server in Setup, so the person's first page waited about a minute on a
  // Windows 11 lab guest with two cores after a fresh install, most of it Defender reading the new
  // files. post-install.ps1 then starts the Server once, asks for its first page, and stops it again,
  // inside the step whose progress shows. An update Tabularr started starts the Server again and asks
  // for the page itself, in StartDesktopAgainAfterInAppUpdate.
  if ShapeIsDesktop() and not IsInAppDesktopUpdate() then
    Params := Params + ' -OpenFirstPage';
  // A new install asks for a claim code only when Setup runs with /CLAIMCODE, and an install
  // that already has a config.json is not changed by it.
  if ClaimCodeRequested() then
    Params := Params + ' -ClaimCode';

  // The checked media tools are handed to that script rather than installed from here
  // afterwards. post-install.ps1 starts the service, so anything downloaded after it returns
  // races an app that is already answering, and one request served mid-download caches the
  // tool as absent under a namespace nothing bumps but a config.json write, so the tool
  // arrives and the app goes on saying it did not. Installing inside that script puts the
  // download before the service start, where the question cannot be asked yet. It also
  // renders php.ini first, without which the bundled runtime has no curl to download with.
  Tools := SelectedToolPackages();
  Forced := ForcedToolPackages();
  if Tools <> '' then
    Params := Params + ' -Tools "' + Tools + '"';
  if Forced <> '' then
    Params := Params + ' -ForceTools "' + Forced + '"';
  if (Tools <> '') or (Forced <> '') then
    Params := Params + ' -ToolReport "' + ToolReportPath() + '"';

  // Say what the long silence is, and say something true of this install. A fixed
  // "Configuring the service and downloading the media tools..." makes two claims that do
  // not hold in general, because the Desktop shape registers no service and an install with
  // every tool box cleared downloads nothing. An unexplained multi-minute wait reads as a
  // hang, and a wait explained by something that is not happening is worse.
  if SelectedShape() = 'service' then
    Status := 'Configuring the Windows service'
  else
    Status := 'Setting up {#AppName}';
  if (Tools <> '') or (Forced <> '') then
    Status := Status + ' and downloading the media tools';
  WizardForm.StatusLabel.Caption := Status + '...';

  // And make the bar say what the label says.
  //
  // Everything below is one blocking Exec, so the gauge cannot move and sits at 100%, full
  // and motionless, for the slowest minutes of the install. A full progress bar means
  // finished, and this one meant that 68 MB was about to be downloaded, which is where a
  // user reads the wizard as frozen. A marquee promises nothing about how far along anything
  // is and says that work is happening and its length is unknown.
  //
  // It is restored in a finally, so a post-install that fails leaves a wizard in a normal
  // state rather than an animated bar behind an error box. A per-package bar would mean
  // inventing an IPC protocol to animate a rectangle, because the wizard is blocked inside
  // Exec and post-install.ps1 has no channel back to it.
  WizardForm.ProgressGauge.Style := npbstMarquee;
  try
    ExecOk := Exec('powershell.exe', Params, '', SW_HIDE, ewWaitUntilTerminated, ResultCode);
  finally
    WizardForm.ProgressGauge.Style := npbstNormal;
  end;

  if not ExecOk then
  begin
    ReportPostInstallFailure('{#AppName} was installed, but Setup could not start its last step ('
      + SysErrorMessage(ResultCode) + '). Run Setup again to finish.',
      PostInstallNotStartedExitCode);
    Exit;
  end;

  // The step's exit code goes into the setup log on every install, because a failure the
  // dialog would have explained leaves only this line behind on a silent one.
  Log('post-install.ps1 exited with code ' + IntToStr(ResultCode) + '.');

  // Exit 3 is a finished install whose port is held by another program. The supervisor is
  // registered, so the app starts once the port is free, and the user is told that rather
  // than told the install failed.
  if ResultCode = 3 then
  begin
    ReportPortHeld();
    Exit;
  end;

  if ResultCode = 0 then
  begin
    StartDesktopAgainAfterInAppUpdate();
    StartTrayAgainAfterTrayUpdate();
    StartTrayAgainInOtherSessions();
  end;

  if ResultCode <> 0 then
  begin
    IssueText := StartupIssueText();
    if IssueText <> '' then
      ReportPostInstallFailure('{#AppName} was installed, but it is not set up yet.' + #13#10 + #13#10
        + IssueText + #13#10 + 'Fix that, then run Setup again to finish. Your library and settings are kept.',
        PostInstallFailedExitCode)
    else
      // An administrator, because the data root is restricted to SYSTEM and Administrators, and
      // opening the log from an ordinary account is refused.
      ReportPostInstallFailure('{#AppName} was installed, but Setup could not finish setting it up, so it is not'
        + ' running (exit ' + IntToStr(ResultCode) + '). Your library and settings are kept.' + #13#10 + #13#10
        + 'Run Setup again. If it stops here again, the reason is in ' + LogPath + ', which an administrator can open.',
      PostInstallFailedExitCode);
  end;
end;

// A window that shows the progress of an update closes at the end of the step that configures the install, so
// {#AppName}'s own windows open within that step, and the person sees one or the other all along.
procedure CurStepChanged(CurStep: TSetupStep);
begin
  if (CurStep = ssInstall) and ShowsProgressAlone() then
    ShowProgressWithoutTheKeyboard();
  if CurStep <> ssPostInstall then
    Exit;
  StopLeavingTheKeyboard();
  ConfigureTheInstall();
  if ShowsProgressAlone() and FileExists(OpenWindowsList()) then
  begin
    WizardForm.StatusLabel.Caption := 'Opening {#AppName} again...';
    WizardForm.ProgressGauge.Style := npbstMarquee;
    OpenWindowsAgain();
  end;
end;
