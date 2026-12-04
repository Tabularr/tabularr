---
title: Scan and update
description: A scan reads what changed on disk and fills in everything new, and its time follows the changes rather than the size of the library. Scan & Update asks every app about every title again, and runs on a schedule of its own.
order: 2
where:
  - Settings → Libraries
  - Settings → Scanning
covers:
  - task:bb3ab062
  - task:df67aee3
  - task:46b98506
  - task:3dd385ff
  - task:0a44d5f0
  - task:035ebe58
  - task:73a56416
  - task:b299c95a
  - task:aaae34bd
  - task:8f33f57a
  - task:eb7dd9e5
  - page:Settings.Libraries
  - page:Settings.Scanning
  - page:Settings.Schedules
  - page:Settings.Events
  - page:Tasks
  - page:Settings.Connections
  - setting:library.watch_debounce_seconds
  - setting:library.bulk_delete_guard_percent
  - src/Scheduling/ScheduleSeeder.php
  - src/Web/Views/partials/scan-button.php
  - src/Web/Views/pages/settings/libraries.php
  - src/Web/Views/partials/settings/libraries/master-detail.php
  - src/Web/Views/partials/settings/libraries/path-modal.php
  - src/Library/Watch
  - web/assets/js/app/media-table-scan.js
  - web/assets/js/app/path-nav.js
  - web/assets/js/app/context-menus.js
  - route:/libraries/{key}/scan
  - src/Web/Api/V1/Controllers/V1ScanRequest.php
help:
  - subject:scan-kinds#three-scans
---

## Three scans

Each scan reads more than the one before it, and takes longer.

| Scan | What it reads | How long | Runs by itself |
|---|---|---|---|
| {task:bb3ab062} | New, changed, moved, and removed files, and everything those files need from your apps and providers | Seconds when little has changed | Every night at 02:00 |
| {task:df67aee3} | Everything a scan reads, plus every title's metadata from your media managers and media servers again, and the tracks of any file still missing them | As long as the library is large | Every Monday at 03:00 |
| {task:46b98506} | Everything Tabularr holds, checked against every source again except MediaInfo: every Jellyfin and Emby record rather than what changed since the last read, every title from TMDB and TVDB rather than only the missing ones, and every NFO file. It corrects only what is out of date | Hours on a large library | On the 1st of every month at 05:00 |

{page:Settings.SystemSchedules} shows each schedule and lets you change its days and its time. Set a schedule's *Interval Mode* to *Automatic* there, and Tabularr sets its interval from the library's size and how long its recent runs took, so a small library is updated every day and a very large one weekly.

Run a scan whenever you like, because one that finds nothing new does nothing beyond walking the folders. Run {task:df67aee3} when a column from Sonarr, Radarr, or Plex looks out of date, and {task:46b98506} when anything still looks out of date after that. Its closing line says for each source how many titles it checked and how many it corrected, so a library that was already up to date comes back saying "none corrected".

## Start one yourself

*Scan Libraries* scans every library. It sits above the *Media Table* and beside *All Libraries* on {page:Settings.Libraries}, where the arrow beside it holds the longer scans of every library and *Ask Connections to Rescan*.

![The scan menu on Settings → Libraries](shot:scan-menu "The arrow beside Scan Libraries holds the longer scans and Ask Connections to Rescan."){.narrow}

| To scan | Use |
|---|---|
| Every library | *Scan Libraries*, or one of the scans under its arrow |
| One library | *Scan* on the library's panel, and the arrow beside it for the rest |
| One path | The menu at the end of the path's row on {page:Settings.Libraries} |
| One folder or title | Right-click it in the *Media Table* and choose *Scan*, then *Scan & Update*, *Scan* for a plain scan, or another entry. A file's menu offers *Scan Folder* and *Scan & Update Folder* under *Run Task* |
| The folder the table shows | The scan menu in the path bar above the table |

A scan started while another runs waits in the queue behind it, and pressing *Scan Libraries* again while a scan waits adds nothing. The button shows how many scans are running or waiting. A scheduled scan does not queue: it skips its turn while a scan of the same folders runs or waits, and while a library's first scan is under way, then runs at its next time.

The quick scan menus hold the same three actions: {task:df67aee3}, {task:46b98506}, and {task:eb7dd9e5}. They are under the arrow beside *Scan Libraries*, in the scan menu of the path bar, and under *Scan* in a folder's right-click menu. {task:eb7dd9e5} shows only where a connection covers the folder. The scan menu of the path bar and the *Scan* submenu of a folder start with *Scan*, the plain scan of that folder, which reads what changed on disk and asks the other apps only about what none of them has answered yet, so it is the quick choice after you add or rename files. The arrow beside *Scan Libraries* leaves it out, because the button itself is the plain scan of every library.

## Ask your other apps to look again

A scan has Tabularr look at your disk. {task:eb7dd9e5} has the other apps look at it instead: Sonarr, Radarr, Lidarr, Plex, Jellyfin, and Emby, as far as they cover the folder. Use it after a change by hand that they have not noticed. Tabularr then reads what the media managers found.

## Get the latest data from one source

A Get Latest task asks one source about every title again without walking your folders, which suits a fix on one app's side, such as a movie you corrected in Radarr.

| Task | Asks |
|---|---|
| {task:0a44d5f0} | Sonarr, Radarr, and Lidarr |
| {task:035ebe58}, {task:73a56416}, {task:b299c95a} | One media server |
| {task:2522e26c}, {task:92a9f0b3} | TMDB or TVDB, for every movie and series |
| {task:7c1de84a} | The NFO files of the paths that read them |

They are in *Run Task*. Those for your media managers and media servers are also under *Get Latest Data* in a path's menu on {page:Settings.Libraries}, each where the path names that service, and so is {task:7c1de84a} where the path reads its NFO files.

{task:3dd385ff} reads every file with MediaInfo from scratch, and you rarely need it, because a scan already reads again any file whose size, modification time, or edge hash changed. It is in *Run Task*, and under *Advanced* in a path's menu.

### When MediaInfo makes scans slow

A scan that finds up to 100 new files reads the *Detailed MediaInfo* of each one right away. A scan that finds more reads them with a fast MediaInfo read, which takes only the start of each file, and {task:344efb6d} reads the files in detail afterwards, several at once, while no scan runs. That is *Automatic*, and {setting:scan.detailed_mediainfo} on {page:Settings.Scanning} chooses between it, a fast scan alone, and a detailed read during every scan, which can be five to fifteen times slower on a single spinning drive.

Even the fast read takes a little of every new file to learn its tracks, and on disks that read slowly, such as very full or fragmented ones, that can be most of a first scan's time. {setting:scan.read_mediainfo}, in the *Performance* section of {page:Settings.Scanning}, turns that step off. A scan then adds your files and asks your apps about them, and the files wait for their tracks. {page:Settings.Libraries} says how many files wait and has a button that starts {task:a3596770}, which reads them when it suits you. Turn the setting on again and the next scan reads the files still waiting.

<!-- fold Where is the setting, and what are tracks? -->
The setting is an advanced one, so turn on *Show advanced* at the top of {page:Settings.Scanning} to see it. A file's tracks are its video, audio, and subtitle streams, which the *Media Table* shows in its columns.
<!-- /fold -->

## What a scan does with a missing file

A file that is gone from disk is marked missing, and its title and history stay. When the same file comes back to the same path, the next scan finds it again as it was.

A whole path that cannot be opened, such as a share that is not mounted, is skipped, and every file already indexed under it stays as it is. The scan's result on the {page:Tasks} names the path. A scan that would mark more than {setting:library.bulk_delete_guard_percent} of the library missing at once, 50 percent unless you change it on {page:Settings.Scanning}, stops before marking anything. Its result on {page:Tasks} says why, and {page:Settings.Status} shows it until a scan settles it, with what to do.

Scans you did not start, such as one from a schedule, a changed folder, or Sonarr, count together: each adds the files such scans marked missing in the last 24 hours, so many small scans cannot mark missing what one large scan could not. If the files really are gone, scan your libraries yourself. Your scan counts only what it finds missing, and the automatic scans carry on after it.

## Monitor for changes

*Monitor for Changes* is checked on a new path, and a change on disk starts a scan of the title folder that changed. A film saved straight into the library's folder, outside a folder of its own, starts a scan of that one film. The scan waits for {setting:library.watch_debounce_seconds} of quiet in that folder first, 15 seconds unless you change it, so a copy in progress is scanned once it ends. The *Watch* column of the path shows one of three values:

- *Live* while the folder is watched.
- *Off* when you turned monitoring off for it.
- *Limit reached* when Linux cannot watch that many folders, which the next section covers.

A change in a library whose first scan has not started yet starts no scan, and a scheduled scan leaves that library out, so a library you chose *Later* for in *Setup* stays as it is until you start its first scan. The Media page and {page:Settings.Libraries} show a notice with a *Start First Scan* button until then.

| Where the library is | What is reported |
|---|---|
| A local disk, on Linux or Windows | Every change |
| A Windows share, from Windows | Every change, from any computer |
| A Samba share, from Windows | Changes made through the share |
| An NFS or SMB mount on Linux | Changes made on this machine only |
| A local or external disk on a Mac | Every change |
| An NFS or SMB mount on a Mac | Changes made on this Mac only |

Monitoring needs the inotify-tools package on Linux and fswatch on a Mac, and the path dialog says so when it is missing. Changes made while Tabularr is stopped are found by the next scheduled scan, so keep the nightly scan for every library, and for every share above all.

### When a library has too many folders to watch

Linux watches each folder with one inotify watch, and allows each account a set number of them, 8,192 on an older system and more on a newer one, depending on its memory. A large music library can hold more folders than that. Tabularr counts the folders of each monitored path and watches the paths that fit, in the order the libraries list them, so the paths before a large one stay watched.

A path that does not fit shows *Limit reached* in its *Watch* column, and its changes wait for its scheduled scan. {page:Settings.Status} then names the path, how many folders the monitored paths need, the limit, and the number to raise it to. It warns too when the watched folders use 80 percent of the limit, before a growing library passes it.

<!-- fold What are sysctl and /etc/sysctl.d? -->

The Linux kernel, the core of the system, has settings that programs can read and change while it runs. `sysctl` is the command that changes one, and a change made with it lasts until the computer restarts. Each file in the folder `/etc/sysctl.d` holds settings the computer applies again at every start, so a line written there keeps the change.

<!-- /fold -->

To raise the limit, open a terminal and run the two commands *Status* shows, with the number it gives. The first raises the limit now, and the second keeps it after a restart. With 524,288 as the number they read:

```bash
sudo sysctl fs.inotify.max_user_watches=524288
```

```bash
echo fs.inotify.max_user_watches=524288 | sudo tee /etc/sysctl.d/60-tabularr-inotify.conf
```

`sudo` asks for your password and shows nothing as you type it. Tabularr reads the new limit within half a minute, watches the path, and the item on *Status* clears by itself. Each watch takes about a kilobyte of memory, and only while a folder is watched, so a higher limit costs nothing until it is used.

In Docker or Podman the limit belongs to the computer that runs the container, which the container cannot change. Run the same two commands on that computer, not inside the container.

If you would rather not raise it, open the path's menu on {page:Settings.Libraries}, choose *Edit*, and uncheck *Monitor for Changes* on a path that changes rarely. Its folders are freed for the other paths, and its scheduled scan still finds every change.

## When an app has not caught up yet

A scan that starts seconds after a file arrives often reads the media servers before they have seen the file. Tabularr reads that title again later with {task:aaae34bd}, up to six times over about two hours, until each server lists the new file. A server that does not watch its folders finds the file at its own next library scan, and the next *Library Scan* after it reads the title.

Sonarr, Radarr, and Lidarr find a file renamed outside them only when they rescan its title. Whatever a connection's *Scan Requests* says, {task:8f33f57a} reads such a title again an hour and a day after the scan, so the file shows up once the media manager finds it on its own. After that the title is left to the media manager, and a change the media manager reports for it reads it once more. With *All Changes*, a scan that finds such a file also asks for a rescan with {task:eb7dd9e5}, and reads the title again once the rescan ends. More than 25 such titles at once queues another run for the rest, chained until every one has been asked. A title whose file is still being copied, such as one Sonarr is moving to another drive, waits until the copy has finished, for up to 12 hours, so the media manager does not record part of it. When the titles are more than a quarter of a Sonarr, Radarr, or Lidarr library, Tabularr asks for one rescan of the whole library instead. It asks title by title while the media manager is moving a title or one of those titles is still being copied, because a rescan of the whole library would reach that copy too.

---

## From a script

[Scan a library](/api/library/scan-library) starts a scan of one library from a script, as a plain scan or as *Scan & Update*.
