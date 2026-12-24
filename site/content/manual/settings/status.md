---
title: Status
description: Status lists what needs your attention now, where Tabularr keeps its data and how large it is, what Tabularr runs on, and whether a newer release is out.
order: 24
where:
  - Settings → Status
covers:
  - page:Settings.Status
  - src/Web/Views/pages/settings/status.php
  - src/Web/Views/partials/settings/status
  - web/assets/js/app/settings-health.js
  - web/assets/js/app/settings-storage.js
  - web/assets/js/app/settings-update.js
  - src/Core/Health
  - task:82ba9f5d
  - task:67c2f357
  - task:a41edb3f
  - src/Tools/Provisioning/HostPackageManager.php
  - src/Tools/Provisioning/AppPackageRepository.php
help:
  - page:Settings.Status
---

Come here when the top bar shows a warning badge, or when something stopped working and you want to know whether Tabularr already knows why. The line under the title gives the version, PHP, SQLite, and the operating system, which is the first thing a support request asks for.

## Health

Each item is a problem Tabularr checked for and found, with a sentence on what it affects and a link to the page where you fix it. An item with more to say, such as what fails until a connection is available again, has a help icon after its sentence. The top bar's badge counts the same items. An item clears by itself once its cause is gone, usually within a minute.

A blue item is a reminder rather than a problem. It names a choice you may keep on purpose, such as using Tabularr without a password on a network you trust, or running an older version while a newer one is out, and you can dismiss it. The top bar's badge doesn't count a reminder as a problem: it counts the problems alone, and while only reminders are listed it shows their count in blue. The line under *Health* counts the reminders apart from the items that need attention.

A gray item says that Tabularr could not check something, because a check could not read what it looks at, such as its record of the connections that are unavailable. Nobody knows then whether that problem is there, so the page never says that no problems were detected while a gray item is listed. Its link opens {page:Settings.Events}, which shows why the read failed, and the item goes away by itself once the read works again. While only gray items are listed, the top bar's badge shows their count in gray.

The green line that says no problems were detected means that every check ran and found nothing. When you dismissed an item that is still there, the page says how many dismissed items it hides instead, because a dismissed item is still a problem.

The checks cover, among others:

- A library folder that doesn't exist, that Windows doesn't let Tabularr open, or that can't be read or written to.
- A connection that is unavailable, because it stopped answering or refused its API key, named with the time since when, or one that has no API key. What the connection's check found is on {page:Settings.Connections}, which the item's link opens.
- A metadata provider such as TMDB that refused its key, or kept answering 429 Too Many Requests, in its last pass. The item clears after a pass that finishes without that happening.
- An update feed whose signature doesn't check out.
- A newer release of Tabularr, as a reminder that names the new version and the one you run. Its link opens the release notes on the website in a new tab. A dismissed reminder comes back when a still newer release is found, and it goes away once you install the update.
- A task that failed or finished with errors, and one that failed only because a server on the internet didn't answer. A run whose only problem is a connection that the list names as unavailable isn't listed. One that met the problem first is listed for a few minutes, until Tabularr's own checks find the connection unavailable, and it isn't listed again once the connection is back.
- The trash or [Staged Files](../tasks/staged-files.md) past the size you set on {page:Settings.Trash} and {page:Settings.Tasks}. Until the trash is measured, its item is gray, and its link opens *Storage*, where *Measure Now* measures it.
- A media tool that doesn't work, and one of Tabularr's own folders it can't write to.
- One of Tabularr's own folders where it can add files but can't delete them. The item names the folder and says what that stops there, such as that backups older than the number you chose to keep are never removed, so the folder keeps growing until the disk is full.
- No sign-in while Tabularr is open to the local network, and a proxy in front of it that isn't trusted.
- A trigger that keeps refusing calls from its app, such as Sonarr with a token that was deleted. [Triggers](triggers.md#activity) says which refused calls count.
- A notification target that keeps failing, and a script task or script target whose file changed.
- A scan that stopped instead of marking too many of your files missing. The item names the folders and the numbers, and stays until a scan reads those folders without stopping. {setting:library.bulk_delete_guard_percent} on {page:Settings.Scanning} decides how many is too many.
- A Temp, Trash, or *Transcode Folder* that is a library's own folder or contains one. Tabularr keeps working with it.
- The libraries an update kept, when moving the libraries out of `config.json` would have taken more of your files out of the *Media Table* than the same setting allows. The item names the file that keeps `config.json` as it was, and its link opens {page:Settings.Libraries}, where you check them. [Where the libraries and connections are kept](backups.md#where-the-libraries-and-connections-are-kept) explains.
- On Windows, a media tool Tabularr installed that is older than the version this build of Tabularr would install. The item's link opens {page:Settings.Tools}, where you update it.
- Damage SQLite reported in a database file. A read that failed can't say whether the damage is in `tabularr.db` or in `runtime.db`, so the item names both until {task:a5f0a296} checks each file and names the damaged one. For `tabularr.db` it then says to restore a recent backup. For `runtime.db`, which a backup doesn't hold, it says to restart Tabularr, which sets the damaged file aside and starts a new one, as [Optimize Databases](../system-tasks/optimize-databases.md) explains.
- A restore waiting for the next start, with a *Cancel Restore* button. [Backups](backups.md#a-restore-waits-for-the-next-start) says when that happens.
- A library path left unwatched because of Linux's watch limit, and monitoring close to that limit. The item gives the commands that raise the limit, with copy buttons.
- Webhooks that may still call Tabularr's old port after you change it, with an *Update Webhooks* button, which [Webhooks still call the old port](#webhooks-still-call-the-old-port) explains.

Some items can be dismissed, and a dismissed item comes back if the problem happens again. Dismissing the task alert opens *Dismiss Task Alert*, which can also mark the runs it counts as reviewed, as [the task monitor](../tasks/task-monitor.md#dismiss-a-task-alert) explains. {setting:tasks.health_dismiss_review} on {page:Settings.Tasks} can remember that choice.

## Storage

| Tile | Shows |
|---|---|
| Database | The size of the main database file |
| Latest Backup | When the newest backup on {page:Settings.Backups} was taken |
| Trash | The size of the trash at its last measurement |
| Folders Measured | When the folder sizes were last measured |

Folder sizes aren't live. {task:aa11a5b7} measures them on its daily schedule, and *Measure Now* runs {task:82ba9f5d} right away without deleting anything.

When Tabularr cannot read the last measurement, the *Trash* tile and the line under the tiles say that it could not be read, and *Measure Now* measures the folders again. {page:Settings.Events} shows why the read failed.

## Version

This section shows the version, the build number, the commit, and the database and config schemas. A build of *dev* means Tabularr runs from a source folder rather than a package. *Provider keys* only shows on a package built without the TMDB and TVDB keys, where a connection to either needs your own key.

*License*, beside the Tabularr logo, names the author and the license, the GNU Affero General Public License, version 3 or later, with a link to its text. Its additional terms are in the NOTICE file next to LICENSE in the install folder.

## Runtime

The PHP version and how it runs, SQLite, the operating system, and the data folder. None of this can be changed here.

Under Docker Desktop, and on Podman's slirp4netns network, a *Visitors* row says Tabularr can't tell visitors apart there, so a password is what protects it. Under Docker Desktop with *Local Network Only*, the *Health* list also warns that the setting doesn't keep anyone out there, and suggests publishing the port on `127.0.0.1` or setting a password. With a password set, that warning can be dismissed.

## Updates

Updates follows a release feed, and it is laid out like *Version*, one row for each thing it tells you:

- *Latest Release* says whether something newer is out, with its release notes, or what the last check found when it could not ask.
- *Channel* is the channel this installation follows, which {setting:updates.channel} on {page:Settings.General} chooses.
- *Last Checked* is when Tabularr last asked the feed.
- *Scheduled Check* says when {task:67c2f357} runs, which {page:Settings.SystemSchedules} changes or turns off.
- *What It Sends* says that the request names no version, account, or library.

*Check Now* under the rows asks the feed right away. When a newer release is out, the button beside it, or the steps under it, say what to do on this system, and the top bar's badge shows a reminder on every page until you install it or dismiss the reminder. When a release you would skip asks you to do something first, *Before You Update* lists it above the button. If an update did not install, a *Last Update* row keeps showing the reason until the next update. On a Mac where another account installed Tabularr, the update works but cannot delete the old version, so *Last Update* says where it is and how to delete it, until it is gone. A release that was withdrawn disappears from the card at the next check. [Privacy](../reference/privacy.md) says what the check sends and how to turn it off.

| System | What the card gives |
|---|---|
| Windows | *Install Update*. {task:a41edb3f} downloads the installer, checks it, and runs it, and Tabularr restarts on the new version. A window that was open opens again where it stood, on the page it showed. On Tabularr Desktop, Windows first asks you to allow the installer. A service that runs on an account without administrator rights, such as the one Windows gives a new service, asks the Tabularr tray icon of a person signed in to Windows to start the installer, and Windows asks that person to allow it. Whoever allows the installer sees a small window with its progress until Tabularr is back. When nobody does, it names the checked file for you to run |
| Debian, Ubuntu, Fedora, Rocky, RHEL, openSUSE, and Arch Linux | *Install Update*. Tabularr's updater, which runs as root, checks the release against the signed update feed itself and installs it with the package manager, from Tabularr's package repository when this system has it set up, and Tabularr restarts on the new version |
| Docker and Podman | The commands that pull the new image and start it, one a line, with a *Copy* button |
| The Mac app | *Install Update*. Tabularr downloads the disk image, checks it, replaces itself with the new app, and starts again on the new version. A window that was open opens again, and a Mac where only the menu bar icon was shown, or nothing at all, shows what it did before |
| Homebrew | The two `brew` commands, with a *Copy* button |

## Pitfalls

### Update Checks says it does not check

In place of *Latest Release*, the row *Update Checks* says why nothing is checked. A copy run from source doesn't follow any feed until `updates.feed_url` is set in `config.json`. A packaged install follows the website's feed, unless that setting is `off`.

### The update feed was refused

Tabularr only uses the feed when its signature checks out and it isn't older than one it already used. A refused feed offers nothing and downloads nothing, and the card and the health list give the reason. The next check clears both once a feed passes. If the reason is a key this version doesn't know, the version is too old to check the feed, so update it once by hand from the releases page it names.

### The last check failed

The card gives the reason, and the daily check tries again by itself. Nothing else in Tabularr depends on it.

### Webhooks still call the old port

After you change Tabularr's port, the *Health* list names the apps whose webhooks may still call the old one, and *Update Webhooks* moves them to the new port. While Sonarr and Radarr answer, the button reads *Updating Webhooks…* and cannot be clicked, also in a page you reload meanwhile. Tabularr asks the apps in the background, so leaving the page does not stop the move, and the item shows each app's result as soon as that app answers.

- The note that follows names each app a firewall may hold.
- After some apps moved and others did not, the item names only the apps that are left.
- An app whose connection is turned off keeps the item showing, because its webhook may still call the old port. While only such apps are left, the item has no button, because Tabularr asks no app that is turned off.

[Triggers from other apps](../../guides/connections/triggers-from-sonarr-and-radarr.md#after-you-change-tabularrs-port) says what to do then.

### An item about a library folder will not clear

As far as Tabularr can tell, the folder is still missing or unreadable. On a network share this is often a mount that came up after Tabularr started. The item clears within a minute of the folder answering. [Libraries on network storage](../../guides/your-library/libraries-on-network-storage.md) covers the mount order.
