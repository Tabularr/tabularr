---
title: Install Update
description: Install Update downloads the newest release of Tabularr, checks that it is genuine, and installs it, after which Tabularr restarts on the new version.
order: 57
covers:
  - task:a41edb3f
  - src/Tasks/System/InstallUpdateSystemTask.php
help:
  - task:a41edb3f
---

## When to use it

It is the task behind the *Install Update* button on {page:Settings.Status}, which appears when {task:67c2f357} finds a new release. The sentence under the button says what it does on your installation before you choose it. The button is there on Windows, on the Mac app, and on the .deb, .rpm, and Arch Linux packages. Docker, Podman, and Homebrew are updated their own way, and {page:Settings.Status} shows the commands, as [What it needs](#what-it-needs) describes.

## What it does

It installs the newest release on your update channel, and refuses whenever that would be unsafe. How it installs depends on how Tabularr was installed:

| Installation | What It Does |
|---|---|
| Windows, running as a service | Downloads the installer, checks it, and runs it. A service that runs on an account without administrator rights, such as the one Windows gives a new service, downloads the installer and checks it, and then the Tabularr tray icon of a person signed in to Windows asks them to allow it. |
| Windows, Desktop | Downloads the installer and checks it, and then Windows asks you to allow it. |
| The Mac app | Downloads the disk image, checks it and Apple's notarization of the new Tabularr, and puts the new Tabularr in place of the old one. Its window opens again only if it was open. |
| A Linux package | Asks Tabularr's updater, which runs as root, to check the release and install it with apt, dnf, zypper, or pacman. |

<!-- fold Why does a Linux package need an updater of its own? -->
A Linux package is installed by root, and Tabularr itself runs under its own `tabularr` account, which cannot change the program. The package therefore installs a small updater that runs as root only when Tabularr asks for an update. It reads the signed release list itself and installs only the newest release, so it trusts nothing Tabularr hands it.
<!-- /fold -->

## How it works

<!-- task:summary a41edb3f -->

1. It reads the release feed again and checks its signature, so the checksum of the file it installs comes from a fresh, signed answer. If the feed is refused, the task ends before anything is downloaded.
2. It refuses a release that is not newer than the one you run. It also refuses while other work is running, unless it only downloads the installer, as [What it needs](#what-it-needs) describes.
3. On Windows and the Mac, it downloads the release and checks its checksum. On a Linux package, Tabularr's updater downloads the package into a folder only root can open and checks its checksum, or installs it from the package repository when your system has the repository turned on. A slow download is never stopped for being slow, because the task has no time limit of its own. A download that stands still for a minute ends the task, and the next *Install Update* downloads the release again from its start.
4. It starts the install, which checks this computer first. If the install refuses, the task fails with its reason, Tabularr keeps running, and {page:Settings.Status} shows the reason. An update never installs an older version than the one installed.
5. The install then stops Tabularr, and Tabularr starts again on the new version. On Windows, Tabularr's window closes while the new version is installed, and then opens again by itself on the page it showed, and so does the window of anyone else who is signed in to the computer. Each window comes back where it stood on the screen. A person who had no window open gets none. The tray icon comes back too.

When you allowed the installer yourself, as a desktop app and at the tray icon, a small window shows how far the installer is, from before Tabularr stops until it is back. It asks nothing, has no button, and takes no keyboard from the program you type in. A service that runs the installer itself runs it where Windows shows no window, so you see nothing until Tabularr is back. The update to the first version with this window is still started by the older version, so it shows none.

A page of Tabularr that is open in a browser does not come back by itself, so reload it once Tabularr is back.

On the Mac app, the old Tabularr keeps running until the new one has started. If you choose *Install Update* again in that time, the second run installs nothing when the release is the one being installed. When a newer release came out in the meantime, the second run starts again a minute later and installs it on the new Tabularr.

### Undo

It changes Tabularr, not your media files. To go back, install the older release.

## What it needs

<!-- task:needs a41edb3f -->

It needs an installation that can update itself: Windows, the Mac app, or a .deb, .rpm, or Arch Linux package. Anywhere else it refuses to start, and the message says how to update there.

- On Windows Desktop, Windows asks whether to allow the installer. If you choose *No*, or nobody answers before Windows closes its prompt after about two minutes, nothing is installed and {page:Settings.Status} says so.
- A Windows service under an account that is not an administrator cannot show Windows' prompt, so the Tabularr tray icon of a person signed in to Windows checks the installer against the signed release list itself and shows a notification. When that person chooses the notification, or *Install Update* in the icon's menu, Windows asks them to allow the installer. When two people are signed in, their tray icons ask one at a time. If nobody is signed in with the tray icon running, or nobody chooses *Yes* within 10 minutes, the task stops after the check, says what each person answered, and names the checked installer file for you to run.
- That service downloads even while another task runs, because nothing changes until the installer runs, but then it asks no tray icon and names that task. The installer stops Tabularr before it installs anything, which ends every running task, so run it once the {page:Tasks} page shows no running task.
- The Mac app must be the one signed by Tabularr's developer, as every release is. A Tabularr app you built yourself is refused, so install the update from its disk image instead.
- A Linux package needs its updater's watch, which the package turns on. If an administrator turned it off, `sudo systemctl enable --now tabularr-update.path` turns it on again.

When `updates.feed_url` in config.json is `off`, Tabularr does not check for updates, and the updater of a Linux package refuses to install one.

## Options

<!-- task:options a41edb3f -->

Its one option is the time limit.

## What it skips

<!-- task:skips a41edb3f -->

A release that is not newer is not installed, and a release with no file for your installation ends the task as failed.

## What overrides it

<!-- task:overrides a41edb3f -->

It has no schedule, and never runs on its own.

## Pitfalls and quirks

### It cannot report the restart

The install stops this process, so the run's last line only says that the update installs now, the last thing the task knows, and the notification says "Tabularr is updating". *Last Update* on {page:Settings.Status} says afterwards how the update went.

## Examples

In a Docker container, where it refuses to run.

```text title="The refusal in a Docker container"
This installation cannot install its own updates. In the folder that holds compose.yaml, run docker compose pull, then docker compose up -d.
```
