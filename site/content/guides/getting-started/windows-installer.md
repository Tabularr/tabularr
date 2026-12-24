---
title: Windows installer
description: One installer sets up the server and the desktop app, opens port 7676 in the firewall, and opens Tabularr when it finishes.
order: 8
parent: install-on-windows
facts:
  File: Setup .exe
  Tested on: Windows 10 and 11
  Runs: While you are signed in, or as a service
covers:
  - deploy/windows/installer/tabularr.iss
  - deploy/windows/installer/post-install.ps1
  - deploy/windows/shell/tray
  - deploy/windows/install-service.ps1
  - page:Settings.Desktop
  - page:Settings.Tools
  - page:Settings.Libraries
  - src/Web/Views/partials/settings/desktop/section-window.php
---

The installer carries its own copy of PHP and everything else Tabularr runs on, so you install nothing first. It is tested on Windows 10 and 11.

## Before you start

You need 64-bit Windows 10 or 11 and an account that may install programs, which Windows calls an administrator. To check, open Settings → System → About in Windows. System type under Device specifications reads 64-bit operating system on a computer the installer fits.

## Run the installer

On the download page, pick Windows and save the setup file. Your browser saves it in your `Downloads` folder. [Check a download](check-a-download.md) shows how to make sure it is the published file, if you want to.

Tabularr's setup file is signed, so Windows shows the name of Tabularr's maintainer as its publisher. Windows also counts how often a file has been downloaded, so it may still ask before it lets you open the setup file of a new version that few people have downloaded yet. Check that you saved it from the download page, then:

1. If Edge says the file isn't commonly downloaded, point at that row, choose the three dots, then "Keep". If Edge asks again, choose the arrow beside "Delete", then "Keep anyway".
2. Open the file. If "Windows protected your PC" appears, choose "More info", check that the Publisher line names Tabularr's maintainer, and choose "Run anyway".
3. Windows asks whether *Setup* may make changes to your device, and names its verified publisher. Choose "Yes". *Setup* needs it to register Tabularr with Windows and to keep its data in `C:\ProgramData\Tabularr`.

<!-- fold What does signed mean? -->

A signed program carries a certificate that says who published it, which Windows checks, so a program that was changed after it was signed no longer shows as signed. To see the signature, right-click the setup file in File Explorer, choose "Properties", and open the "Digital Signatures" tab. Windows also counts how often a file has been downloaded, and warns about one it has seldom seen, even when it is signed. Neither check looks for a fault in the program itself.

<!-- /fold -->

<!-- fold What if I use another browser? -->

Another browser asks in its own words when you save the file. Steps 2 and 3 are Windows' own, and come whichever browser saved it.

<!-- /fold -->

## Choose the folder

Setup then asks which folder to install Tabularr in, and offers `C:\Program Files\Tabularr`, which suits most computers. A folder you choose instead may have any letters in its name, accented, Cyrillic, or Japanese letters and emoji included. Setup refuses a name with two or more percent signs, such as `Tabularr %TEMP%`, because Windows reads the text between two percent signs as the name of one of its settings and puts that setting's value in its place when it starts Tabularr, so Tabularr could not start from that folder.

## Choose how it runs

Setup asks how Tabularr should run. The choice decides which drives Tabularr can see and when it is running.

| Choice | Runs | Sees |
|---|---|---|
| In My Windows Account | While you are signed in, from when you sign in | Every drive you see, mapped drives included |
| As a Windows Service | From about two minutes after the computer starts, signed in or not | Local disks, and shares by their `\\` path |

*In My Windows Account* is selected for you, and it suits most computers. Nothing needs setting up, and it is how Plex Media Server runs on Windows too. Its one limit is that Tabularr is not running before you sign in or after you sign out.

As a Windows Service suits a computer that stays on with nobody signed in. It cannot see a mapped drive such as `Z:`, or a drive from RaiDrive, rclone, or Google Drive for desktop. Each library has to be on a local disk or on a share given by its `\\` path, and most network storage needs an account set up for the service before it lets the service in.

When you choose As a Windows Service and Tabularr already has libraries, *Setup* lists each library the service cannot see, by its name and path, and asks whether to go on. Choose *No* to stay on the page and pick *In My Windows Account*. Choose *Yes* to keep the service, then change each of those paths to the share's `\\` path, as [Libraries on network storage](../your-library/libraries-on-network-storage.md#use-the-shares-own-path) shows.

<!-- fold Why can a service not see my Z: drive? -->

Windows keeps the drives you map, and the drives RaiDrive, rclone, or Google Drive add, inside your own sign-in. A service starts before anyone signs in and runs on its own, so those drives do not exist for it. Typing the same `Z:` into Tabularr then finds nothing. A share's `\\server\share` path works from a service, because it names the computer and the share directly.

<!-- /fold -->

The desktop app is installed either way. Run *Setup* again to switch from one to the other. An upgrade keeps the choice you made.

## Pick the extras

| Option | Default | What it does |
|---|---|---|
| Show a Tabularr icon in the notification area | On | Shows whether Tabularr is running, and starts, stops, and opens it |
| Create a desktop shortcut | On | Opens the desktop app |
| Allow file paths longer than 260 characters (Windows system setting) | On | Turns on the Windows setting, offered only while it is off |
| Download and install the media tools | On | Downloads the three tools listed below the table |

The media tools are these three:

- MediaInfo (5 MB) reads the details of each file, such as its tracks and their languages.
- FFmpeg (37 MB) converts files and plays them in the browser.
- MKVToolNix (32 MB) edits and extracts the tracks of MKV files.

Setup downloads each media tool from its own project and checks it against a recorded checksum before it unpacks anything. A tool that could not be downloaded is named on *Setup*'s last page. Leave the tools out now and install them later with *Install* on {page:Settings.Tools}.

When *Setup* finds a tool already there, the tool's row says so on the right:

- "Installed by Tabularr" is a copy an earlier install downloaded. It stays checked, so *Setup* updates it when this version ships a newer one, and downloads nothing otherwise.
- "Found on this computer" is a copy you installed yourself. Its box is not checked, and Tabularr uses your copy. Check its box to have *Setup* download Tabularr's own copy, which Tabularr then uses instead.

## Open it

Setup's last page offers to open Tabularr, checked for you, and opening it starts the server. As a Windows Service, the server is already running by then. After that, open Tabularr from the Start menu, or go to `http://localhost:7676` in any browser. Like a web browser, Tabularr opens a new window each time you open it from the Start menu or the desktop icon, or when you hold Shift and click its button on the taskbar. A right-click on that button opens a menu with *New Window* as well, and a plain click on the button brings back the window you already have.

As a Windows Service, another computer on your network reaches it at this computer's address on port 7676, because *Setup* adds a Windows Firewall rule for that port. *In My Windows Account* answers this computer alone until you set a password and choose *Any Device on the Network*, as [Use it from another device](sign-in-and-secure-it.md#use-it-from-another-device) shows.

<!-- fold What else does Setup change in Windows Firewall? -->

*Setup* also adds a rule named Tabularr Server for the program that serves Tabularr, so Windows does not ask whether to allow it when Tabularr first listens for other devices, and does not block it on a network that Windows calls Public. A third rule, named Tabularr PHP, blocks connections from other devices to the program that runs Tabularr's scans and tasks, which never takes any, so Windows does not ask about that program during the first scan either. *Setup* removes any rule Windows added on its own for those two programs, and uninstalling Tabularr removes *Setup*'s rules and every rule for those two programs, and leaves the rules of every other program.

<!-- /fold -->

A new install opens {page:Setup}, which connects your apps and adds your libraries. [Your first hour](your-first-hour.md#connect-your-apps) walks through it.

When Sonarr, Radarr, or Bazarr runs in a container, it reaches Tabularr at a different address, which [Choose the address](../monitoring/uptime-monitors.md#choose-the-address) lists.

> [!NOTE]
> **A new install asks no one to sign in.** As a Windows Service it serves your local network, and *In My Windows Account* this computer alone. [Sign in and secure it](sign-in-and-secure-it.md) sets a password and opens it further.

The first person who opens a new install sets up its sign-in in the *Security* step of {page:Setup}, so let *Setup*'s last page open Tabularr when it finishes. A new install can ask for a one-time claim code first instead, which only an administrator of this computer can read, when you run *Setup* with `/CLAIMCODE`, as [The optional claim code](claim-code.md) says.

## Run it day to day

The notification area icon shows Tabularr's state, such as running on port 7676. A teal square circles the icon's grid while Tabularr starts, a red one while it shuts down, and a gold one while a task runs. The middle row turns gray when Tabularr is not running. In another Windows account its menu names the address to open in a browser while the server runs. Such an account may not read Tabularr's settings, so the icon can also say that the port is unknown, and the person who installed Tabularr can say which port it uses. Its menu opens Tabularr, opens a new Tabularr window, and starts, restarts, or stops the server, and it has a checkmark for starting at sign-in. The menu is dark when Windows uses its dark mode and light when Windows uses its light mode. An open Tabularr window says when the server stops or restarts, and offers to start it again.

As a Windows Service, the Windows account that ran *Setup* starts and stops the server without a Windows permission prompt. Another account on the same computer sees the prompt, and needs an administrator to approve it.

When Tabularr runs while you are signed in, two switches decide when its server runs. Open the desktop app and go to {page:Settings.Desktop}. A browser shows that page too, but only the desktop app can change it.

- *Start the Server When I Sign In* starts Tabularr in the background at sign-in. It is on after an install. The notification area icon's menu has the same checkmark, and checking either one checks the other.
- *Keep Running When I Close the Window* leaves the server running when you close the last window, so scans and schedules carry on.

As a Windows Service the server starts with the computer, so the sign-in switch there is *Open the Window and Tray Icon When I Sign In*, in the page and in the icon's menu. It opens Tabularr's window and its notification area icon each time you sign in, and it is off after an install.

To upgrade, run the newer installer. It keeps your choice of how Tabularr runs, and your data. It removes the program files the new version no longer has, and leaves any file you put in the program folder yourself.

You can also choose *Install Update* on {page:Settings.Status} when it shows a new release. Tabularr downloads the newer installer, checks it, and runs it, and starts again on the new version. Tabularr's window closes while the new version is installed, and then opens again by itself on the page it showed and where it stood on the screen. When you allowed the installer yourself, a small window with no button shows how far it is until then. As a desktop app, Windows first asks whether to allow the installer, so choose *Yes*. As a Windows Service on the Network Service account, which cannot run the installer, Tabularr's tray icon checks the installer again and shows a notification. Choose it, or *Install Update* in the icon's menu, and Windows asks you to allow the installer. If nobody signed in to Windows chooses *Yes* within 10 minutes, {page:Settings.Status} names the checked installer for you to run.

Setup puts the program in `C:\Program Files\Tabularr` unless you choose another folder. Wherever it goes, *Setup* makes sure only administrators can change the program's files, because *Setup* and the service run them. Choose Program Files, or a new folder directly on a drive such as `C:\Tabularr`. A folder inside one that other people on this computer can change, such as `C:\Tools\Tabularr`, could be swapped for theirs, and *Setup* notes that in its log.

## If it does not start

A port Tabularr needs may be taken by another program. *Setup* still finishes, and then shows a dialog that names the program holding the port by its full path. The dialog offers two ways on.

- Click the button whose name starts with Use Port, such as the button Use Port 7677, to give Tabularr the free port it names. *Setup* saves the port in Tabularr's settings file, moves the Windows Firewall rule named Tabularr to it, starts Tabularr, and opens it. If one of those steps fails, *Setup* puts everything back on the old port, says which step failed and why, and keeps the steps you can take by hand.
- Click *Close* to keep the port, and close the program that holds it. As a Windows Service, Tabularr then starts by itself. *In My Windows Account*, open Tabularr, which starts it. *Setup* does not need to run again.

When the program that holds the port is another copy of Tabularr, the dialog says how to open that copy or how to stop it, and offers no other port.

To give Tabularr another port by hand, open its settings file, `C:\ProgramData\Tabularr\config.json`, in Notepad opened as an administrator, set `"server.port"` to a free port, such as 7677, and save. That one edit is enough: Tabularr starts on the new port within a few seconds, and an open Tabularr window and the notification area icon follow it. If Tabularr is not waiting for the port, start it again from its window or its notification area icon. {setting:server.app_address} on {page:Settings.General} moves to the new port by itself when it named this computer. When {page:Setup}'s *Automation* step added webhooks to Sonarr, Radarr, or Bazarr, {page:Settings.Status} then offers *Update Webhooks*, which moves those webhooks to the new port.

Other devices on your network reach the new port once the Windows Firewall rule named Tabularr, which *Setup* added, allows it. Running *Setup* again moves the rule to the new port, or an administrator moves it by running this command in PowerShell, with your port in place of 7677:

```powershell
Set-NetFirewallRule -DisplayName Tabularr -LocalPort 7677
```

The dialog about a port in use gives the same command, in a field you can copy it from.

If another program takes the port later, the notification area icon says Tabularr has a startup problem, and its menu shows the whole message, which names that program. An open Tabularr window names it too, with a *Start Server* button, and shows Tabularr by itself once the port is free. Tabularr waits as long as that takes, so there is nothing to start again.

<!-- fold What if the program is wslrelay.exe or Docker? -->

`wslrelay.exe` passes ports from WSL, the Linux that runs inside Windows, to this computer. Something running in WSL or Docker Desktop is using port 7676, often a Tabularr container you tried earlier. Stop that container, or give it another port, and then start Tabularr.

<!-- /fold -->

If *Setup*, Tabularr's window, or the notification area icon's menu says that Tabularr's PHP runtime is missing a file, an antivirus program has most likely taken that file away because it mistook it for a threat. Restore the file the message names in the antivirus program, and tell the antivirus program to leave Tabularr's program folder alone, which the message names too. Then start Tabularr again from its window or its notification area icon. Running *Setup* again and choosing Reinstall (repair) also puts every file of Tabularr back.

<!-- fold How do I restore a file in Windows Security? -->

Windows Security is the antivirus program that comes with Windows. To restore the file, open it from the Start menu, choose "Virus & threat protection" and then "Protection history", select the entry that names the file, and choose "Restore" in its "Actions" menu. To keep it from taking the file again, go back to "Virus & threat protection" and choose "Manage settings" under "Virus & threat protection settings". Then choose "Add or remove exclusions", and add Tabularr's program folder as a folder. Another antivirus program has the same two steps under its own names.

<!-- /fold -->

If *Setup*'s last page says that Tabularr is not set up yet, or the notification area icon says that setup did not finish, the install stopped before it registered the server, so nothing can start Tabularr. Tabularr's window shows the reason where there is one. Run *Setup* again to finish it. Your library and settings are kept.

As a Windows Service, Tabularr runs as the Network Service account, which cannot change Windows or other people's files. Setup lets the Tabularr service change Tabularr's own data and the library folders Tabularr already has. If you add a library later in a folder only you can open, such as one inside your user folder, run *Setup* again and choose Reinstall (repair) so the service can open it too. Tabularr tells you when this is needed: the path shows Cannot open on the *Libraries* page, and the *Status* and *Events* pages name the folder and the fix. The same goes for a folder you set for backups, trash, or temporary files. An update found inside Tabularr is downloaded for you, and you run it yourself, because this account cannot install programs.

For a folder inside your user folder, *Setup* also lets the service list each folder above it, such as `C:\Users\you` and `C:\Users\you\Videos`. The service can then see the names, sizes, and dates of what those folders hold, but it cannot open those files or anything else inside them. A library on its own drive or in a folder like `C:\Media` needs none of this.

<!-- fold Who else gets these permissions? -->

Nobody else. Setup gives each permission to the Tabularr service itself, which Windows calls `NT SERVICE\tabularr`, not to the Network Service account. Other Windows services also run as Network Service, and they get nothing. Setup notes each permission in `C:\ProgramData\Tabularr\logs\install.log`, and uninstalling Tabularr removes every one of them.

<!-- /fold -->

When Tabularr runs as a Windows service, it uses the computer's own account on the network, which most network storage turns away. [Libraries on network storage](../your-library/libraries-on-network-storage.md) covers how to give the service an account that can reach the share.

## Remove it

In Windows, open Settings → Apps → Installed apps, which Windows 10 calls Apps & features. Find Tabularr, open the menu beside it, and choose Uninstall. The uninstaller keeps your library database, settings, logs, backups, and the tools Tabularr downloaded in `C:\ProgramData\Tabularr`, so a later install picks them up again. It deletes them only when you check its box to delete them as well, which cannot be undone. It then deletes what Tabularr stored there, also where you moved the folder to another drive with a link, and lists anything it left, such as a file you put there yourself. Your library files are never touched.
