---
title: Homebrew on a Mac
description: Homebrew installs Tabularr's server on a Mac with Apple silicon, runs it in the background while you are signed in, and you use it in a browser.
order: 12
parent: install-on-a-mac
facts:
  Needs: A Mac with Apple silicon, macOS 15 or later, and Homebrew
  Tested on: macOS 15 and 27 on Apple silicon
  Runs: While you are signed in
  Media tools: Arrive with the formula
covers:
  - deploy/homebrew
  - deploy/macos
  - deploy/run-app.sh
  - src/Library/Watch/FsWatchProcess.php
  - page:Settings.Status
  - page:Settings.Libraries
---

Homebrew installs the server, the media tools it uses, and the background service that runs it, with two commands. You then use Tabularr in a browser, on the Mac itself or on any computer on your network.

## Before you start

You need a Mac with Apple silicon, an M1 or later. Choose About This Mac from the Apple menu, and the Chip line names it. A Mac with an Intel processor runs Tabularr in [Docker Desktop](docker-desktop-on-a-mac.md) instead.

Every step here happens in Terminal, the Mac's window for typing commands, like PowerShell on Windows. Open it from Applications, then Utilities, or press Command+Space, type Terminal, and press Return. To paste a command into Terminal, press Command+V.

<!-- fold How do I read a command block? -->

A line that starts with `$` is a command, and the `$` is not part of it, so leave it out. The other lines show what the Mac prints back. The *Copy* button takes the commands alone. Press Return to run a command, and a new prompt means it has finished.

<!-- /fold -->

## Install Homebrew

Homebrew is a package manager, the tool that installs command-line programs on a Mac. Check whether you have it:

```console title="Terminal"
$ brew --version
Homebrew 7.0.13
```

If Terminal answers `command not found: brew`, install it with the one command on [brew.sh](https://brew.sh), and run the two lines it prints at the end, which put `brew` on your path.

<!-- fold What are a package manager, a formula, and a dependency? -->

A package manager downloads programs from a list it trusts and keeps them up to date, so you never run a separate installer for each one. Homebrew calls each program's recipe a formula. A dependency is another program a formula needs, and Homebrew installs each one for you.

<!-- /fold -->

## Install Tabularr

```console title="Terminal"
$ brew install tabularr/tap/tabularr
==> Trusted formula tabularr/tap/tabularr
==> Do you want to proceed with the installation? [y/n]
```

Homebrew first says it trusts the formula, then lists what it is about to install and asks whether to go on. Press y. When the media tools below are installed already, Homebrew installs Tabularr alone and asks nothing. It installs the server with FFmpeg, MediaInfo, MKVToolNix, and fswatch, the tools that read and change your files and watch your folders, and ends with the command that starts Tabularr. Tesseract, which reads image-based subtitles as text, does not come with it, so run `brew install tesseract` when you want to convert image-based subtitles.

Type the name in full, as above. If Homebrew answers `Refusing to load formula tabularr/tap/tabularr from untrusted tap tabularr/tap`, the command named Tabularr as `tabularr` alone, so run it again with the full name.

<!-- fold What is a tap, and why does Homebrew trust it? -->

A tap is a list of formulae someone other than Homebrew keeps, and `tabularr/tap` is Tabularr's. Homebrew loads a formula from a tap only once you have said you trust it. Naming the formula in full, `tabularr/tap/tabularr`, says so for this one formula, and Homebrew remembers it for later updates. It trusts nothing else in the tap.

<!-- /fold -->

## Start it

```console title="Terminal"
$ brew services start tabularr
==> Successfully started `tabularr` (label: com.tabularr.tabularr.server)
```

Tabularr now runs in the background, starts again each time you sign in, and comes back by itself if it crashes. *Shut Down*, in the menu under the power button at the top right of Tabularr, stops it until you sign in again or run `brew services start tabularr`.

macOS says in a notification that Tabularr can run in the background, and System Settings → General → Login Items & Extensions lists the service as Tabularr. On macOS 15 and earlier, Login Items can show "Item from unidentified developer" under Tabularr's name. It is still Tabularr's own service, which Homebrew set up, so leave it turned on.

![App Background Activity: "Tabularr" can run in the background](shot:mac-background-notice "The notification macOS shows when the service is set up."){.narrow}

![Login Items in System Settings, with Tabularr running in the background](shot:mac-login-items "Login Items lists the service as Tabularr."){.narrow}

macOS also asks once whether Tabularr may find devices on local networks, the first time Tabularr looks for apps on your network, often within a minute of its first start. Choose Allow, because Tabularr reaches Sonarr, Radarr, Plex, and the other apps you connect through your network, and without it Tabularr cannot reach any app on another computer. Tabularr is listed under System Settings → Privacy & Security → Local Network, where you can turn it on later if you chose Don't Allow.

<!-- fold What is a background service on a Mac? -->

A service is a program that runs with no window. macOS starts a per-user service, which it calls a launch agent, when you sign in and stops it when you sign out. `brew services` writes the agent and asks macOS to run it, so you never edit the file yourself.

<!-- /fold -->

A Mac that sits in a cupboard with no one signed in runs nothing. Turn on automatic sign-in in System Settings → Users & Groups, and Tabularr starts again after the Mac restarts.

Tabularr keeps working while no one looks: with the browser closed, the display asleep, and the screen locked, schedules start on time, *Monitor for Changes* picks up new files, and tasks run at full speed. A Mac that goes to sleep runs nothing, though. To keep it awake for Tabularr, open System Settings, choose Energy, and turn on Prevent your Mac from automatically sleeping when the display is off.

## Open it

Open `http://localhost:7676` in a browser on the Mac. From another computer, use the Mac's address and port 7676, such as `http://192.168.1.30:7676`. System Settings shows the address under Wi-Fi or Network, as the IP address of your connection. A new install opens {page:Setup}, which connects your apps and adds your libraries, as [Your first hour](your-first-hour.md#connect-your-apps) shows.

> [!NOTE]
> **A new install serves your local network only, and asks no one to sign in.** [Sign in and secure it](sign-in-and-secure-it.md) sets a password and opens it to other networks.

The first person who opens a new install sets up its sign-in in the *Security* step of {page:Setup}, so open Tabularr right after you start it. A new install can ask for a one-time claim code first instead, which only your account on the Mac can read, when you turn that on before the first start, as [The optional claim code](claim-code.md) says.

## Let it read your library folders

Tabularr runs as you, so it reads every folder you can read. `~/Movies`, `~/Music`, and `/Users/Shared` need nothing more. Your Desktop, Documents, and Downloads folders, an external disk, and a network share are protected: the first time Tabularr opens one, macOS asks on the Mac's screen whether Tabularr may open it. Until someone answers, a scan of that folder waits, so answer it at the Mac, or keep your libraries in a folder that needs no answer. If you decline, Tabularr cannot read it.

!["Tabularr" would like to access files in your Documents folder, with Don't Allow and Allow](shot:mac-folder-prompt "The request for the Documents folder. Choose Allow."){.narrow}

<!-- fold What do `~` and `/Volumes` mean? -->

`~` is your home folder, `/Users/you`, which holds your own files as `C:\Users\you` does on Windows. A Mac has no drive letters. An external disk or a network share appears as a folder under `/Volumes`, named as Finder names it in its sidebar.

<!-- /fold -->

## Run it day to day

```console title="Terminal"
$ brew services info tabularr
$ brew services restart tabularr
$ brew services stop tabularr
```

- `info` says whether it is running.
- `restart` starts it again.
- `stop` stops it until the next `start`, even after you sign out and in again.

A task that is running when Tabularr stops stops with it, and you run it again from its task page. *Shut Down* in Tabularr stops it until the next `start` or the next time you sign in. Tabularr keeps its settings, databases, and logs in `~/Library/Application Support/Tabularr`, and its own log is `logs/app.log` in that folder.

## Update it

```console title="Terminal"
$ brew update
$ brew upgrade tabularr
```

If Homebrew asks whether to proceed, press y. Your settings and libraries stay where they are. Tabularr moves onto the new version by itself within a few seconds, and a task that was running stops, so run it again once Tabularr answers. macOS keeps your answers for the Desktop, Documents, and Downloads folders, because every release of Tabularr carries the same signature. The first update from 0.1.0-beta, whose server was not signed, asks once more for each of them, still as Tabularr. If Tabularr does not answer a minute after the update, run `brew services restart tabularr`.

If `brew upgrade` answers `Refusing to load formula tabularr/tap/tabularr from untrusted tap tabularr/tap`, Homebrew has no record that you trust the formula. Homebrew 6 began to keep that record when you install a formula by its full name, and Homebrew 7 began to refuse a formula without one, so an install made before Homebrew 6 meets the refusal. It also happens with the check turned off. Trust the formula once, then run `brew upgrade tabularr` again:

```console title="Terminal"
$ brew trust --formula tabularr/tap/tabularr
Trusted formula: tabularr/tap/tabularr
```

## If it does not start

The background service writes what it printed to Homebrew's log folder. Read the newest lines:

```console title="Terminal"
$ tail -n 40 /opt/homebrew/var/log/tabularr.out.log
```

A line that ends in `so the server is not started` says what stopped it. {page:Settings.Status} names a missing media tool and the `brew install` command that adds it.

## Remove it

```console title="Terminal"
$ brew services stop tabularr
$ brew uninstall tabularr
```

`stop` removes the background service, so nothing starts Tabularr at your next sign-in, and System Settings drops it from Login Items within a few minutes. If you uninstall without stopping it first, Tabularr notices within half a minute, stops, and removes its service by itself. `brew uninstall --zap` removes nothing more, because Homebrew's `--zap` applies to apps installed as casks only. Uninstalling also forgets that you trusted the formula, so a later install names it in full again.

Your settings and databases stay in `~/Library/Application Support/Tabularr`, so a later install picks them up, and macOS does not ask about your folders again.

### Remove everything

To leave nothing behind, run these in place of the two lines above, in this order, because the command that deletes your data comes with Tabularr and goes when Homebrew uninstalls it:

```console title="Terminal"
$ brew services stop tabularr
$ tccutil reset All com.tabularr.tabularr.server
Successfully reset All approval status for com.tabularr.tabularr.server
$ bash /opt/homebrew/opt/tabularr/libexec/deploy/delete-data-root.sh
Tabularr's data in /Users/you/Library/Application Support/Tabularr was deleted.
$ brew uninstall tabularr
$ rm -f /opt/homebrew/var/log/tabularr.out.log
```

The `tccutil` line forgets your answers about the Desktop, Documents, and Downloads folders, external disks, and network shares, so Files & Folders in System Settings no longer lists Tabularr. Run it before the `bash` line, because macOS finds Tabularr's name through a file in the data folder, and once that is gone it answers `No such bundle identifier`. If you also use the [Mac app](mac-app.md), skip the `tccutil` line, because the Mac app's server keeps its answers under the same name, and the line would forget them too.

The `bash` line deletes your settings, databases, logs, backups, and the tools Tabularr downloaded, and cannot be undone. It deletes only what Tabularr made in `~/Library/Application Support/Tabularr`, so a file you put there yourself stays, and it lists each one it left. It also lists any folder where you had Tabularr keep its database, backups, or other data outside that folder, and deletes nothing in it. The last line deletes the log the background service wrote. Homebrew deletes the download it kept in its own periodic cleanup.

<!-- fold What do `bash` and `rm -f` do? -->

`bash` runs the commands in a file, here the one that came with Tabularr and deletes its data. `rm` deletes files without moving them to the Trash, and `-f` keeps it quiet when the file is not there. A path typed wrong can delete the wrong file, so paste each line rather than typing it.

<!-- /fold -->
