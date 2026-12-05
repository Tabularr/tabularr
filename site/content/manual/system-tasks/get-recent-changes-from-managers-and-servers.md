---
title: Get Recent Changes from Managers and Servers
description: Get Recent Changes from Managers and Servers asks Sonarr, Radarr, Lidarr, Plex, Jellyfin, and Emby what changed since its last run, and brings those titles and folders into the library between scans.
order: 44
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

## How it works

<!-- task:summary 8f33f57a -->

1. It asks each connection that is turned on for the changes since its last run, going back 10 minutes further so that a change recorded late, or a clock that differs from Tabularr's, is still caught. A change read twice counts once. The first run for a connection only marks where to start, an hour back on Tabularr's clock, so a server whose clock runs behind loses nothing.
2. For a title the library holds, a changed file is read again from the connection that reported it, the way {task:bb3ab062} reads a title it changed.
3. A file the library has not found yet, or still holds after Tabularr deleted it, queues {task:bb3ab062} for its title folder. A queued scan of changed folders absorbs those folders, and a running full scan absorbs the queued scan. When the change came from a media server, the queued scan keeps the ID the server gave the title, so it finds the title on that server even when the server names it otherwise than its folder, and a running full scan leaves that scan to run after it. A folder of a library whose first scan has not started queues nothing, because that first scan reads it.
4. It reads the titles a media manager is still owed a read for:
   - On its next run, a title that a scan of other folders left to it.
   - An hour and a day after the scan that changed it, a title whose file the media manager did not list.

   After those two reads, a file the media manager still does not list is left to it, and the title's media panel says so. A later change the media manager reports for that title, in its history or through a trigger, gets it read once more. While no Sonarr, Radarr, or Lidarr connection is turned on, nothing reads these titles, and the closing line does not count them.
5. When nothing changed, it costs one request per connection, plus one more to Plex, Jellyfin, and Emby to check which server is answering, and writes nothing.
6. When a media server connection is answered by a different server than at its last run, it starts over as on its first run, because the old server's times and changes say nothing about the new one.
7. It reads a connection with many changes in parts of 5,000 changed items, and a media server's part ends sooner, once its changes name 1,000 titles, so each title of the part is asked for by itself rather than by reading whole libraries. It acts on each part before it reads the next, and remembers how far it got, so a run that is stopped, fails, or is ended by a restart never reads a finished part again. Once the last part is read, it remembers every change all the parts held, so a large batch, such as 20,000 episodes that Plex added within a few minutes, is read once and is not named as changed again by the next run. This matters after Jellyfin or Emby scans its own library, because the server then reports most of its library as saved again. Jellyfin and Emby list their changes in the order of the series, the season, and the episode, so the changes of one series fall in one part, or in two parts that follow each other, and the series is read again once rather than in every part.
8. It reads one connection for about 10 minutes in a run. When a connection takes longer, it keeps what it read, says so, and goes on to the next connection, and the next run reads that connection on from where this one stopped. The 10 minutes never stop the reading of the changed titles of a run's first part, so every run finishes at least one part, even on a server so slow that reading the titles of one part again takes longer than that. The same holds for the read of whole libraries after Jellyfin or Emby saved most of what it holds again, which comes only at the start of a read. From the second part on, the limit is also checked while Plex, Jellyfin, or Emby reads the changed titles again, between two libraries and between two batches of about 15 seconds each, so the read stops within about one batch of the limit. The titles of that last part are then read again by the next run, and the closing line says how long the read took. The task's own time limit and *Cancel* stop the first part too.
9. When Jellyfin or Emby saved more than half of what it holds again since the last run, as it does after its own full refresh, the run does not read those changes one by one. It reads once each library that holds saved items and that Tabularr reads too, and the next run asks only for what the server saved after that. The closing line names those libraries.
10. When Jellyfin or Emby has so many changed titles that the run reads a whole library, it first counts the library's items and reads only the items saved since the last read. When those numbers no longer add up to the count Tabularr stored, because the server removed items or saved old ones again, the run checks a TV library show by show and reads again only the shows whose number of episodes differs from what Tabularr knows, as [Library Scan](library-scan.md#what-a-scan-removes-of-a-jellyfin-or-emby-library) describes. A movie or an episode that reached the library with an old file time, which an import by Sonarr or Radarr keeps, counts as one the server added once Tabularr has read it, so it does not make those numbers differ. It reads a movie or music library whole once. When that read saw every item the server counts, the run removes what Tabularr kept about the items the server no longer lists in that library and stores the new count, so the next run reads only what changed. It reads the whole library at once, without the shorter read first, when more than half of the library was saved again.
11. When Jellyfin or Emby changes the list of a library's items while the run reads it, because the server is still saving or removing items, the run reads that library once more. When the list changes again during that second read, the run still reads the rest of the library as the server then lists it, but it removes nothing from that library and does not count the library as read, so the next run reads it again, and the run ends as Completed with errors.
12. {task:bb3ab062}, a scan of selected folders, and {task:df67aee3} read the changes of Plex, Jellyfin, and Emby from the same place before they read each server, for up to about 30 seconds, and move that place on once they have read the titles the changes name. A change is therefore read once, by whichever comes first, and a run right after a scan often finds nothing new. A scan leaves three things to this task:
    - A server that saved most of what it holds again.
    - The rest of a server whose changes it could not read in 30 seconds.
    - The changes of a scan that was stopped before it read their titles.

    A scan of selected folders reads only the changed titles in its folders, and when the changes name a title elsewhere it does not move that place on, so this task reads those titles. A scan reads the changes after it has gone through its folders, so a folder the changes name that the library does not hold yet arrived after the scan passed it, and the scan queues a scan of that folder, also when it lies in the scan's own folders.
13. A scan that ends with files waiting for Plex, Jellyfin, or Emby to list them starts this task again about one minute and about five minutes after it ends, because a server often scans a new folder within a minute or two of the import that added it. Such a run reads the changes and the titles they name, as every run does, and no whole library. Its row on the {page:Tasks} page says which scan it follows and how many files wait, such as "Runs 1 minute after Library Scan #18, because 2 files wait for Jellyfin to list them." A run is skipped in three cases, so one scan is followed by at most two runs:
    - No file waits any more.
    - A scan or this task is waiting or running, because that reads the changes itself.
    - Its time passed while it could not start.
14. A file that Plex, Jellyfin, or Emby has not listed can wait for that server to scan the library that holds it. Each run checks whether the server scanned that library since the last check, however the scan was started:
    - by the server's schedule
    - by the server's button that scans every library
    - by a refresh of that one library
    - by Sonarr or Radarr asking the server to scan a folder

    A file the server then lists is read. After the server has scanned the library twice without listing the file, Tabularr takes that as the server's answer, stops waiting, and logs that the server did not list the file and that {task:df67aee3} reads it. On Jellyfin and Emby, a refresh of one library or a scan of one folder that finds nothing new leaves no sign Tabularr can read, so it is not counted.

### Undo

It changes no file, so there is nothing to undo.

## What it needs

<!-- task:needs 8f33f57a -->

It needs a Sonarr, Radarr, Lidarr, Plex, Jellyfin, or Emby connection that is turned on, on {page:Settings.Connections}, and a library path that connection serves. Jellyfin is read as its first user with full access. Emby is read with no user, because Emby shows a user only one of the copies of an episode or a movie that it treats as the same, so when two such copies changed since the last run, the run would read only one of them, and the other would wait for the next full read of its library.

## Options

<!-- task:options 8f33f57a -->

Its one option is the time limit, an hour unless you change it. The run checks the limit, and whether you pressed *Cancel*, between two pages of a connection's answer and before it reads the changed titles again, so a run that passes the limit stops there. Every part it finished stays done, and the next run goes on from where this one stopped. While it reads a connection, the *Task Dashboard* names that connection and how far it got, such as "Reading the recent changes of Jellyfin, connection 2 of 7: 12,500 of 98,000 changed items read." While it reads the changed titles again, the line counts them as each answer arrives, as in "Reading titles again from Sonarr: 1,500 of 3,494." When Plex, Jellyfin, or Emby has so many changed titles that reading its library is quicker than asking for each title, the line counts that library's items page by page instead, as in "Reading 3,494 titles again from Jellyfin (Movies: 1,000 of 3,347 movies)."

## What it skips

<!-- task:skips 8f33f57a -->

A change to a file outside every library path is left alone, and so is a grab or a failed download, which names no library file. While {task:a5f0a296} runs, it waits in the queue and starts when the vacuum ends, because no task writes the database while it is vacuumed. The schedule skips its turn while a scan of a whole library runs, because that scan reads the same changes, and the next run catches every change the skipped one would have. It also skips while no media manager or media server connection is turned on, and names any connection that only lacks its API key. A media server connection that answers as another server than the one its data came from is paused: it is not read, keeps its place, and the closing line names it.

## What overrides it

<!-- task:overrides 8f33f57a -->

Its schedule runs it every 15 minutes, and {page:Settings.SystemSchedules} changes the interval or turns it off. While it is off, the titles still owed a read from a media manager wait for the next scan that asks that media manager. A connection that does not answer keeps its place, and so does a media server whose read of a changed title fails, so the next run picks up its changes from there. A media manager whose history takes longer than 10 minutes to arrive is the exception: the next run asks for it again, and when it takes as long again, Tabularr reads that manager's changes from an hour before that run on and leaves the earlier ones to the next library scan, because asking a third time would take as long once more.

## Pitfalls and quirks

### It never proves that nothing changed

An app's record can be trimmed, and a change made outside any app, such as a file copied in by hand, is in no record at all. This task reads what each app says changed and never assumes the rest is unchanged, so {task:bb3ab062} and {task:df67aee3} still run on their own schedules.

### A metadata refresh in a media server reads many titles

A media server that refreshes its metadata on a schedule saves every item it refreshed, so the next run reads each of those titles again from that server. That costs as much as reading those titles, and changes only what the server changed.

## Examples

When nothing changed since the last run, the task ends with this line.

```text title="Closing line"
No change on 6 connections.
```

After Sonarr imported one episode the library had not found.

```text title="Closing line"
1 change on 6 connections: 0 titles read again and 1 folder queued for a scan.
```

When a connection could not be read, the closing line says why and what the next run does, and the run ends Completed with errors.

```text title="Closing line"
No connection was read. The request for the recent changes of Jellyfin failed, so the next run asks again from the same place.
```

When the history of Sonarr took longer than its 10 minutes to arrive in two runs in a row, after a day of many imports.

```text title="Closing line"
No connection was read. The recent changes of Sonarr took longer than 10 minutes to arrive in 2 runs in a row, so Tabularr now reads its changes from an hour ago on, and the earlier changes are left to the next library scan.
```

When Jellyfin had saved its whole library again since the last run.

```text title="Closing line"
Jellyfin had saved 2,200 of the 2,200 items it holds again, so Tabularr read its libraries TV Shows and Movies once rather than each change, and the next run reads only what it saves after that.
```

When Jellyfin had saved many items again and its read passed the limit while it read the titles of its second part again.

```text title="Closing line"
1,000 changes on 1 connection: 1,000 titles read again and 0 folders queued for a scan. Tabularr read Jellyfin for 10 minutes 4 seconds, past its limit of 10 minutes for one run, and stopped while it read again the titles of the last part of its changes, so the next run reads that part again.
```
