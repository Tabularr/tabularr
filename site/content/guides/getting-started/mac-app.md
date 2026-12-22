---
title: The Mac app
description: A disk image you drag to Applications. Tabularr runs the server in the background while you are signed in, and opens it in a window with a menu bar icon.
order: 11
parent: install-on-a-mac
facts:
  File: Disk image, .dmg
  Needs: A Mac with Apple silicon and macOS 15 or later
  Tested on: macOS 15 and 27
  Runs: While you are signed in
covers:
  - deploy/macos/build-app.sh
  - page:Settings.Desktop
  - page:Settings.Status
  - page:Settings.Libraries
  - src/Web/Views/partials/settings/desktop/section-window.php
---

The Mac app carries the server and its own copy of PHP, so you install nothing first except the media tools. It is tested on macOS 15 and 27, on a Mac with Apple silicon.

## Before you start

You need a Mac with Apple silicon, an M1 or later. Choose About This Mac from the Apple menu, and the Chip line names it. A Mac with an Intel processor runs Tabularr in [Docker Desktop](docker-desktop-on-a-mac.md) instead.

## Download it

On the download page, pick macOS and save the disk image. Safari saves it in your Downloads folder, with a name that ends with `.dmg`.

<!-- fold What is a disk image? -->

A disk image is a file that opens as a disk. Double-click it and Finder opens it in a window, and a Tabularr disk appears in the sidebar of your other Finder windows, under Locations. It is how most Mac apps arrive, as a setup file is on Windows, except that nothing runs when you open it. You copy Tabularr out of it yourself.

<!-- /fold -->

## Drag it to Applications

Double-click the disk image in Downloads. Its window shows the Tabularr app on the left and a shortcut to your Applications folder on the right. Drag Tabularr onto the Applications shortcut, then eject the disk: in the Finder window of your Downloads folder, click the eject button beside Tabularr in the sidebar, under Locations.

![The disk image's window, with the Tabularr app on the left and a shortcut to Applications on the right](shot:mac-disk-image "The disk image's window. Drag Tabularr onto Applications.")

Always open Tabularr from Applications. An app opened from the disk image runs only until the disk is ejected, so it asks you to drag it to Applications first.

## Open it the first time

Open Applications in Finder and double-click Tabularr. macOS asks whether you want to open an app downloaded from the internet, and says that Apple checked it for malicious software and found none. Choose Open. macOS asks only on the first open of each version you download.

!["Tabularr" is an app downloaded from the Internet. Are you sure you want to open it? with Cancel and Open](shot:mac-first-open "macOS asks once for each version you download. Choose Open."){.narrow}

<!-- fold How does macOS know Tabularr is safe? -->

macOS opens an app from the internet only when its developer is known to Apple and Apple has checked that copy, which Apple calls notarization. Tabularr is signed with an Apple Developer ID, and each version is notarized before it is published. The signature also lets macOS tell when a file inside Tabularr was changed after it was signed, and then it refuses to open Tabularr.

<!-- /fold -->

The first person who opens a new install sets up its sign-in in the *Security* step of {page:Setup}, and a new install answers this Mac alone, so that person is you. [The optional claim code](claim-code.md) says how to make a new install ask for a one-time claim code first.

## What the first start does

Tabularr copies its server out of itself into a folder of its own, sets it up as a background service of your account, and starts it. A window shows the Tabularr logo while the server starts, then Tabularr itself. When the server is already running, Tabularr opens at once with no logo. A new install opens {page:Setup}, which connects your apps and adds your libraries, as [Your first hour](your-first-hour.md#connect-your-apps) shows.

![Tabularr's window on the first page of Setup, Let's set up Tabularr](shot:mac-first-page "A new install opens on the first page of Setup.")

macOS says in a notification that Tabularr can run in the background. System Settings → General → Login Items & Extensions then lists the service as Tabularr.

![App Background Activity: "Tabularr" can run in the background](shot:mac-background-notice "The notification macOS shows when Tabularr sets up its background service."){.narrow}

![Login Items in System Settings, with Tabularr running in the background](shot:mac-login-items "Login Items lists the service as Tabularr."){.narrow}

If you installed the server with [Homebrew](homebrew-on-a-mac.md) before, Tabularr opens that server and leaves it as it is, so Homebrew keeps updating it. A Homebrew server from 0.1.0-beta carries no signature of Tabularr's, so the window does not open it and asks you to run `brew upgrade tabularr` in Terminal first. To have Tabularr run its own server instead, run `brew services stop tabularr` in Terminal, then open Tabularr again. Both use the same settings and libraries, and macOS keeps your answers about protected folders, because both servers carry the same signature.

The server keeps running when you close the window. On the Mac itself, `http://localhost:7676` opens it in any browser.

> [!NOTE]
> **A new install answers this Mac alone, and asks no one to sign in.** To use it from another computer or a phone, set a password and choose *Any Device on the Network*, as [Use it from another device](sign-in-and-secure-it.md#use-it-from-another-device) shows. Other computers then reach it at `http://` followed by the Mac's address and `:7676`, such as `http://192.168.1.30:7676`. System Settings shows the address under Wi-Fi or Network.

<!-- fold What is a background service on a Mac? -->

A service is a program that runs with no window. macOS starts a per-user service, which it calls a launch agent, when you sign in and stops it when you sign out. Tabularr writes its agent the first time it opens, so it asks for no password. The server then starts each time you sign in, whether the window is open or not, and comes back by itself if it crashes.

<!-- /fold -->

A Mac that sits in a cupboard with no one signed in runs nothing. Turn on automatic sign-in in System Settings → Users & Groups, and Tabularr starts again after the Mac restarts.

The server keeps working while no one looks, with the window closed or hidden, the display asleep, and the screen locked:

- Schedules start on time.
- *Monitor for Changes* picks up new files.
- Tasks run at full speed.

A Mac that goes to sleep runs nothing, though. To keep it awake for Tabularr, open System Settings, choose Energy, and turn on Prevent your Mac from automatically sleeping when the display is off.

## Install the media tools

Tabularr reads and changes your files with FFmpeg, MediaInfo, and MKVToolNix, watches your folders with fswatch, and reads image-based subtitles as text with Tesseract. Homebrew installs all five. {page:Settings.Status} names any that is missing.

If you do not have Homebrew, install it with the one command on [brew.sh](https://brew.sh) and run the two lines it prints at the end. Then run this in Terminal, which you open from Applications, then Utilities:

```console title="Terminal"
$ brew install ffmpeg media-info mkvtoolnix fswatch tesseract
```

Tabularr finds the new tools by itself, without a restart. FFmpeg, MediaInfo, MKVToolNix, and Tesseract are ready a few seconds after the command is done, and Tabularr starts to watch your folders with fswatch within a minute.

<!-- fold What are Homebrew and Terminal? -->

Terminal is the Mac's window for typing commands, like PowerShell on Windows. Paste a command with Command+V and press Return to run it. A line that starts with `$` is a command, and the `$` is not part of it. Homebrew is a package manager, a tool that downloads command-line programs and keeps them up to date.

<!-- /fold -->

## Let it read your library folders

The server runs as you, so it reads every folder you can read. The first time it opens your Desktop, Documents, or Downloads folder, an external disk, or a network share, macOS asks whether to allow it, and the request names Tabularr, with its icon. Choose Allow, or a library there reads as empty. System Settings → Privacy & Security → Files & Folders lists each answer as Tabularr.

!["Tabularr" would like to access files in your Documents folder, with Don't Allow and Allow](shot:mac-folder-prompt "The request for the Documents folder. Choose Allow."){.narrow}

macOS also asks once whether Tabularr may find devices on local networks, the first time Tabularr looks for apps on your network. Choose Allow, because Tabularr reaches Sonarr, Radarr, Plex, and the other apps you connect through your network, and without it Tabularr cannot reach any app on another computer. Tabularr is listed under System Settings → Privacy & Security → Local Network, where you can turn it on later if you chose Don't Allow.

## Use it day to day

The menu bar icon, at the top right of the screen, opens a window, shows whether the server is running, and stops or starts it. Closing every window leaves Tabularr in the Dock and the server running. Quit, from the Tabularr menu or with Command-Q, closes Tabularr and leaves the server running too, so the library stays reachable from other computers.

![The menu bar icon's menu, with Running on port 7676, Open Tabularr, New Window, Start Server, Stop Server, Open in the Menu Bar When I Sign In, and Quit](shot:mac-menu-bar "The menu bar icon's menu while the server runs."){.narrow}

*Stop Server* asks first, because a running task ends with the server. Click *Keep Running* to leave the server running, or *Stop Server* to stop it.

![Stop Server: Stop Tabularr Server? with Keep Running and Stop Server](shot:mac-stop-server "The question Stop Server asks. Only the Stop Server button stops it."){.narrow}

On {page:Settings.Desktop}, *Open in the Menu Bar When I Sign In* puts the icon back in the menu bar each time you sign in, with no window. The menu bar icon's menu has the same switch as a checkmark, and checking either one checks the other.

![The Tabularr window on Settings → Desktop](shot:mac-window "Tabularr's window, open on Settings → Desktop.")

Tabularr works with Finder as you would expect:

- Drag rows from Tabularr into a Finder window to copy their files there, and drag files from Finder onto a folder in Tabularr.
- Copy rows with Command-C and paste them in Finder with Command-V. Finder's Paste always copies, so to move files, paste with Option-Command-V.
- Right-click a row for Open With, which lists the apps that open its file, and Show in Finder.

A task you started that finishes while Tabularr's window is behind another app says so in a notification, and so does *Check for Updates* when it finds a new version, as [Desktop](../../manual/settings/desktop.md#notifications-when-a-task-ends) says. The first time Tabularr opens, macOS asks in a notification at the top right of the screen whether Tabularr may send notifications. Point at it, click *Options*, and choose *Allow*, and those tasks say when they finish. If none appear, open System Settings, choose Notifications, then Tabularr, and turn on Allow Notifications.

![“Tabularr” Notifications: Notifications may include alerts, sounds, and icon badges, with its Options menu open on Allow and Don't Allow](shot:mac-notification-prompt "The question macOS asks the first time Tabularr opens. Choose Options, then Allow."){.narrow}

<!-- fold Why do no notifications appear while I use the Mac from another computer? -->

Screen Sharing and other remote desktop apps share the Mac's display, and macOS can hide every notification while the display is shared. In System Settings, choose Notifications, and look at the line for mirroring or sharing the display. Set it to show notifications, and they appear in the remote window too.

<!-- /fold -->

## Update it

When {page:Settings.Status} shows a new release, choose *Install Update* there. Tabularr downloads the disk image, checks that Tabularr's developer signed the new Tabularr in it and that Apple notarized it, puts it in place of the old one, and starts the new server, so you do nothing else. Tabularr comes back the way it was, with its window, with its menu bar icon alone, or with neither if you had quit it.

To update by hand instead, quit Tabularr first: open its menu bar icon and choose Quit. Finder cannot replace an app that is open, and says the item "Tabularr" is in use. The server keeps running while you update, so other computers still reach the library. When the new version first opens, the server moves onto it and a task that was running stops, so run it again afterwards.

1. Download the new disk image and open it.
2. Drag Tabularr onto Applications and choose Replace.

   ![An older item named "Tabularr" already exists in this location, with Keep Both, Stop, and Replace](shot:mac-update-replace "Finder asks before it replaces the older Tabularr. Choose Replace.")

3. Open Tabularr from Applications. macOS asks once whether to open the new version, as it did the first time, so choose Open.

Tabularr copies the new server, and the background service restarts on it. Your settings and libraries stay where they are, and macOS does not ask again about the folders you allowed.

## Remove it

Choose *Shut Down* in the menu under the power button at the top right of Tabularr, or *Stop Server* from the menu bar icon, then quit Tabularr and drag it from Applications to the Trash. The server's background service stays registered until it next starts, at the latest the next time you sign in. It then finds Tabularr in the Trash, stays stopped, and removes itself, Tabularr's sign-in item, and the copy of the server Tabularr made, so you never touch `~/Library/LaunchAgents`. System Settings drops Tabularr from Login Items a few minutes later. Moving or renaming Tabularr does not stop it, and an app you put back from the Trash sets itself up again when you open it.

Your settings and databases stay in `~/Library/Application Support/Tabularr`, so a later install picks them up, and macOS does not ask about your folders again.

### Remove everything

To leave nothing behind, choose *Shut Down* and quit Tabularr as above, but leave it in Applications until the end, because the command that deletes your data is inside it. If you moved Tabularr to the Trash already, drag it from the Trash back to Applications first. It does not open by itself, so the server stays stopped.

Run these in Terminal in this order, then drag Tabularr to the Trash and empty the Trash:

```console title="Terminal"
$ launchctl bootout gui/$(id -u)/com.tabularr.tabularr.server
$ rm -f ~/Library/LaunchAgents/com.tabularr.tabularr.*.plist
$ tccutil reset All com.tabularr.tabularr.server
Successfully reset All approval status for com.tabularr.tabularr.server
$ tccutil reset All com.tabularr.tabularr
Successfully reset All approval status for com.tabularr.tabularr
$ bash /Applications/Tabularr.app/Contents/Resources/server/deploy/delete-data-root.sh
Tabularr's data in /Users/you/Library/Application Support/Tabularr was deleted.
$ cd ~/Library
$ rm -rf "Application Support/com.tabularr.tabularr.shell"
$ rm -rf Caches/com.tabularr.tabularr WebKit/com.tabularr.tabularr HTTPStorages/com.tabularr.tabularr.binarycookies
$ defaults delete com.tabularr.tabularr
$ rm -f Preferences/com.tabularr.tabularr.plist
```

The first two lines stop the server's background service and remove it with Tabularr's sign-in item now, rather than at the next sign-in, because the lines after them delete the server it runs. `launchctl` says `Boot-out failed` when the service has already removed itself, which is fine.

The two `tccutil` lines forget your answers about protected folders, disks, and shares, so Files & Folders in System Settings no longer lists Tabularr. They come before the `bash` line because macOS finds the server's name through a file in the data folder, which that line deletes, and once it is gone it answers `No such bundle identifier`. If you also run the server with [Homebrew](homebrew-on-a-mac.md), skip the `launchctl`, `rm -f`, and first `tccutil` lines, because Homebrew's server uses the same service, and its answers are kept under the same name, so the line would forget them too.

The `bash` line deletes your settings, databases, logs, backups, and the tools Tabularr downloaded, and cannot be undone. It deletes only what Tabularr made in `~/Library/Application Support/Tabularr`, so a file you put there yourself stays, and it lists each one it left. It also lists any folder where you had Tabularr keep its database, backups, or other data outside that folder, and deletes nothing in it. The `rm` lines then delete the window's own settings, cache, and web storage. `defaults delete` clears the window's preferences, and says `Domain ... not found` when there are none, and the last line deletes the empty file it leaves.

<!-- fold What do `bash`, `cd`, and `rm -rf` do? -->

`bash` runs the commands in a file, here the one inside Tabularr that deletes its data. `cd` moves Terminal into a folder, so the lines after it name what is inside. `rm` deletes files without moving them to the Trash, and `-rf` lets it delete a folder with everything inside. The quotes keep `Application Support` one name, so Terminal does not read it as two. A path typed wrong can delete the wrong folder, so paste each line rather than typing it.

<!-- /fold -->

<!-- fold What does `~` mean? -->

`~` is your home folder, `/Users/` followed by your account's short name, which holds your own files as `C:\Users\you` does on Windows. A Mac has no drive letters. An external disk or a network share appears as a folder under `/Volumes`, named as Finder names it in its sidebar.

<!-- /fold -->
