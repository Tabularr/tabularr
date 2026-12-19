---
title: Get Recent Changes from Managers and Servers
description: Get Recent Changes from Managers and Servers asks Sonarr, Radarr, Lidarr, Plex, Jellyfin, and Emby what changed since its last run, and brings those titles and folders into the library between scans.
order: 11
covers:
  - task:8f33f57a
  - src/Tasks/System/RecentChangesSyncSystemTask.php
  - src/Library/RecentChanges
  - src/Scheduling/RecentChangesScheduleSkips.php
  - src/Connections/Servarr/Services/ServarrHistoryFeed.php
  - src/Connections/Plex/Services/PlexChangeFeed.php
  - src/Connections/Jellyfin/Services/JellyfinFamilyChangeFeed.php
help:
  - task:8f33f57a
---

## When to use it

It runs by itself every 15 minutes, so an import, an upgrade, or a rename in a connected app reaches the library without waiting for the next scan. It also runs by itself about one minute and about five minutes after a scan that left files waiting for Plex, Jellyfin, or Emby to list them. It matters most for a library on a network share, because there the folder monitor sees only the changes this computer makes, and not those made by a Sonarr, Radarr, or Lidarr on the NAS or on another computer.

## What it does

Each media manager and media server keeps its own record of what it changed:

- Sonarr, Radarr, and Lidarr keep their history.
- Plex keeps the time each item was updated, or, for an item Plex has not matched to a title yet, the time it was added.
- Jellyfin and Emby keep the time each item was saved.

This task reads that record from where the last run stopped, and acts on each change it finds. A change of Plex, Jellyfin, or Emby names the item the server saved, so the task reads that item by the server's own ID for it. A changed track of a Plex music library is read with the rest of its album, by Plex's ID for the album, up to 200 albums in one request, so a run does not read every album of the artist or the whole library. A title the server holds under another name than its folder's is therefore read too, and so are both movies of a folder that holds two release files, which Jellyfin and Emby list as two movies.

While it reads a connection, its line on the {page:Tasks} names that connection and how far it got, such as "Reading the recent changes of Jellyfin, connection 2 of 7: 12,500 of 98,000 changed items read." While it reads the changed titles again, the line counts them as each answer arrives, as in "Reading titles again from Sonarr: 1,500 of 3,494." When Plex, Jellyfin, or Emby has so many changed titles that reading its library is quicker than asking for each title, the line counts that library's items page by page instead, as in "Reading 3,494 titles again from Jellyfin (Movies: 1,000 of 3,347 movies)." After the last connection, the line says which titles the run reads next: those whose read from a media manager is due, as in "Reading 12 titles again from Sonarr and Radarr.", and those whose files waited for Plex, Jellyfin, or Emby to list them, counted as each answer arrives, as in "Reading titles again from Jellyfin and Emby: 120 of 355."

## How it works

<!-- task:summary 8f33f57a -->

1. It asks each connection that is turned on for the changes since its last run, going back 10 minutes further so that a change recorded late, or a clock that differs from Tabularr's, is still caught. A change read twice counts once. The first run for a connection only marks where to start, an hour back on Tabularr's clock, so a server whose clock runs behind loses nothing.
2. For a title the library holds, a changed file is read again from the connection that reported it, the way {task:bb3ab062} reads a title it changed.
3. A file the library has not found yet, or still holds after Tabularr deleted it, queues {task:bb3ab062} for its title folder. A queued scan of changed folders absorbs those folders, and a running full scan absorbs the queued scan. When the change came from a media server, the queued scan keeps the ID the server gave the title, so it finds the title on that server even when the server names it otherwise than its folder, and a running full scan leaves that scan to run after it. A folder of a library whose first scan has not started queues nothing, because that first scan reads it.
4. It reads the titles a media manager is still owed a read for:
   - On its next run, a title that a scan of other folders left to it.
   - An hour and a day after the scan that changed it, a title whose file the media manager did not list.

   After those two reads, a file the media manager still does not list is left to it, and the title's media panel says so. A later change the media manager reports for that title, in its history or through a trigger, gets it read once more. While no Sonarr, Radarr, or Lidarr connection is turned on, nothing reads these titles, and the closing line does not count them.
5. When nothing changed, it costs one request per connection, plus one more to Plex, Jellyfin, and Emby to check which server is answering, and writes nothing. Plex costs one more request for each of its movie, TV, and music libraries that holds a folder of a Tabularr library, because Plex leaves a library's own times as they were when it refreshes an item's metadata, so Tabularr asks each such library which of its items Plex updated. A Plex library that holds no folder of a Tabularr library is not asked.
6. When a media server connection is answered by a different server than at its last run, it starts over as on its first run, because the old server's times and changes say nothing about the new one.
7. It reads a connection with many changes in parts, acts on each part before it reads the next, and remembers how far it got, so a run that is stopped or ends early never reads a finished part again. A large batch, such as 20,000 episodes that Plex added within a few minutes, is read once and is not named as changed again by the next run. It reads one connection for about 10 minutes in a run, and the next run carries on with that connection from where this one stopped.
8. A run reads a library of Plex, Jellyfin, or Emby at most once. When a server changed thousands of titles in one library, as Plex does when you switch a library to another metadata agent and Plex saves every item again, the first part of the changes reads that library, because that is quicker than asking for 1,000 titles one by one. Plex reads the library whole, a TV library included, and Jellyfin and Emby read every item they saved since the last read of it, which is all a read needs. Jellyfin and Emby read it once as well when the number of episodes in a TV library differs and the read checks its shows one by one, and when the server added items it has not saved yet, which the next run reads once the server saved them. That read already holds every change the server made in the library before it began, so the later parts read again only the titles they name in other libraries, and the next run asks only for what the server changed after the read began. A title the server changed again while the run went on, or in the same second as the read began, is read by the next run. Jellyfin and Emby give no time for each change, so the read notes which version of each item it read, and the next run reads again only a title of such a library that the server saved again after the read passed it.
9. When Jellyfin or Emby saved more than half of what it holds again since the last run, as it does after its own full refresh, the run reads each library that holds those items once instead of each change, as [Library Scan](library-scan.md#what-a-scan-removes-of-a-jellyfin-or-emby-library) describes for a scan, and the closing line names those libraries.
10. {task:bb3ab062}, a scan of selected folders, and {task:df67aee3} read the changes of Plex, Jellyfin, and Emby too, before they read each server, so a change is read once, by whichever comes first, and a run right after a scan often finds nothing new. A scan leaves to this task what it could not read within about 30 seconds and the changes of titles outside its folders. When the changes a scan reads name a new folder, the scan queues a scan of that folder right away, and no later scan or run of this task queues it again for the same change.
11. A scan that ends with files waiting for Plex, Jellyfin, or Emby to list them starts this task again about one minute and about five minutes after it ends, because a server often scans a new folder within a minute or two of the import that added it. Such a run reads the changes and the titles they name, as every run does, and no whole library. Its row on the {page:Tasks} page says which scan it follows and how many files wait, such as "Runs 1 minute after Library Scan #18, because 2 files wait for Jellyfin to list them." A run is skipped in three cases, so one scan is followed by at most two runs:
    - No file waits any more.
    - A scan or this task is waiting or running, because that reads the changes itself.
    - Its time passed while it could not start.
12. A file that Plex, Jellyfin, or Emby has not listed can wait for that server to scan the library that holds it. Each run checks whether the server scanned that library since the last check, however the scan was started:
    - by the server's schedule
    - by the server's button that scans every library
    - by a library scan of that one library
    - by Sonarr or Radarr asking the server to scan a folder

    A file the server then lists is read. After the server has scanned the library twice without listing the file, Tabularr takes that as the server's answer, stops waiting, and logs that the server did not list the file and that {task:df67aee3} reads it. On Jellyfin and Emby, a library scan of one library or of one folder that finds nothing new leaves no sign Tabularr can read, so it is not counted.
13. A connection that gives a run or a scan no answer, or that the connection monitor holds unavailable, is owed a read of its changes. The connection monitor asks each connection about every five minutes, and when it next sees that connection answer, this task runs once for that connection alone, also while its schedule is turned off, so a new folder its changes name is queued for a scan as soon as the connection answers. That run reads the connection's changes and the titles they name, and nothing of another connection. Its row on the {page:Tasks} page says why, such as "Reads the recent changes of Plex, which answers again after a read of them failed." No such run starts while another run of this task waits or runs, because that run reads the connection itself.

### Undo

It changes no file, so there is nothing to undo.

## What it needs

<!-- task:needs 8f33f57a -->

It needs a Sonarr, Radarr, Lidarr, Plex, Jellyfin, or Emby connection that is turned on, on {page:Settings.Connections}, and a library path that connection serves. Without one, its schedule runs nothing and its row on {page:Settings.SystemSchedules} says “Needs a media manager or media server”, and it starts by itself once you add one. Jellyfin is read as its first user with full access. Emby is read with no user, because Emby shows a user only one of the copies of an episode or a movie that it treats as the same, so when two such copies changed since the last run, the run would read only one of them, and the other would wait for the next full read of its library.

## Options

<!-- task:options 8f33f57a -->

Its option is the time limit, an hour unless you change it. Tabularr sets *Only Connection* itself on the run it starts for a connection that answers again, as item 13 says, and a run without it reads every connection. The run checks the limit, and whether you pressed *Cancel Task*, between two pages of a connection's answer and before it reads the changed titles again, so a run that passes the limit stops there. Every part it finished stays done, and the next run goes on from where this one stopped.

## What it skips

<!-- task:skips 8f33f57a -->

A change to a file outside every library path is left alone, and so is a grab or a failed download, which names no library file. While {task:a5f0a296} runs, it waits in the queue and starts when the vacuum ends, because no task writes the database while it is vacuumed. The schedule skips its turn while a scan of a whole library runs, because that scan reads the same changes, and the next run catches every change the skipped one would have. It also skips while no media manager or media server connection is turned on, and names any connection that only lacks its API key. A media server connection that answers as another server than the one its data came from is paused: it is not read, keeps its place, and the closing line names it.

## What overrides it

<!-- task:overrides 8f33f57a -->

Its schedule runs it every 15 minutes, and {page:Settings.SystemSchedules} changes the interval or turns it off. While it is off, the titles still owed a read from a media manager wait for the next scan that asks that media manager. A connection that does not answer keeps its place, and so does a media server whose read of a changed title fails, so the next run picks up its changes from there, and while the schedule is off, the run that Tabularr starts once the connection answers again does. The first run or scan that reads a change queues a scan of the new folder it names, and no later run or scan queues that folder again for the same change. A media manager whose history takes longer than 10 minutes to arrive is the exception: the next run asks for it again, and when it takes as long again, Tabularr reads that manager's changes from an hour before that run on and leaves the earlier ones to the next library scan, because asking a third time would take as long once more.

## Pitfalls and quirks

### It never proves that nothing changed

An app's record can be trimmed, and a change made outside any app, such as a file copied in by hand, is in no record at all. This task reads what each app says changed and never assumes the rest is unchanged, so {task:bb3ab062} and {task:df67aee3} still run on their own schedules.

### A metadata refresh in a media server reads many titles

A media server that refreshes its metadata on a schedule saves every item it refreshed, so the next run reads each of those titles again from that server. That costs as much as reading those titles, and changes only what the server changed.

### Some edits in Plex wait for Scan & Update

Plex records no new update time for an item when you edit its labels or its summary, so this task cannot see those changes. {task:df67aee3} reads them. A metadata refresh or a media analysis in Plex records one for each item whose details it changed, so the next run reads those titles.

## Examples

When nothing changed since the last run, the task ends with this line.

```text title="Closing line"
6 connections checked; no changes needed.
```

After Sonarr imported one episode the library had not found.

```text title="Closing line"
1 change on 6 connections: 0 titles read again and 1 folder queued for a scan.
```

When a connection did not answer, the closing line names it first, with the address it was asked at and why, and the run ends Completed with errors. Connections that failed the same way are named together in one sentence. A connection the connection monitor already found unavailable is not asked, and the closing line says since when and why. For a connection that gave no answer, the closing line says that Tabularr reads it again once it answers, because the connection monitor then starts a run for it, and for one that answered with something Tabularr could not use, it says that the next run asks it again, or, while the schedule of this task is off, that the next {task:bb3ab062} reads it again, because no run comes until then. A media server that stops answering while the run reads the titles it named, or the titles whose new files it has listed since, also ends the run Completed with errors, and the closing line says how many requests it did not answer and that the next run reads those titles again.

```text title="Closing line"
Sonarr, Radarr, and Lidarr did not answer, so Tabularr reads them again once they answer. Nothing is accepting connections at 127.0.0.1:8989, 127.0.0.1:7878, or 127.0.0.1:8686. No connection was read.
```

When the history of Sonarr took longer than its 10 minutes to arrive in two runs in a row, after a day of many imports.

```text title="Closing line"
No connection was read. The recent changes of Sonarr took longer than 10 minutes to arrive in 2 runs in a row, so Tabularr now reads its changes from an hour ago on, and the earlier changes are left to the next library scan.
```

When Jellyfin had saved its whole library again since the last run.

```text title="Closing line"
Jellyfin had saved 2,200 of the 2,200 items it holds again, so Tabularr read its libraries TV Shows and Movies once rather than each change, and the next run reads only what it saves after that.
```

When Plex had saved 21,560 movies of one library again, after the library was switched to another metadata agent, and saved 12 of them once more while the run read them.

```text title="Closing line"
Found 21,560 changes, so Tabularr looked again at 21,548 titles and queued 0 folders for a scan. Plex named 20,560 more titles in a library that Tabularr had already walked in this run, so Tabularr did not walk the library again: the walk answered 20,548, and the next run reads the 12 that Plex changed after the walk began. 1 connection checked.
```

When Jellyfin had saved many items again and its read passed the limit while it read the titles of its second part again.

```text title="Closing line"
Found 1,000 changes, so Tabularr looked again at 1,000 titles and queued 0 folders for a scan. Tabularr read Jellyfin for 10 minutes 4 seconds, past its limit of 10 minutes for one run, and stopped while it read again the titles of the last part of its changes, so the next run reads that part again.
```
