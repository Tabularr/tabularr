---
title: Library Scan
description: Library Scan reads what changed on disk and fills in everything new, and its time follows the changes rather than the size of the library.
order: 2
covers:
  - task:bb3ab062
  - src/Tasks/System/LibraryScanSystemTask.php
  - src/Library/Scanner/LibraryScanner.php
help:
  - task:bb3ab062
---

## When to use it

Use it after adding files by hand. It also runs by itself every night, so most people never need to start one. It shares its machinery with eleven other tasks, which [How the scan tasks work](/manual/system-tasks/scan-tasks) describes.

## What it does

A file added, renamed, or deleted outside Tabularr is not reflected in the library until something looks. A scan looks, then reads the tracks and metadata of what it found.

## How it works

<!-- task:summary bb3ab062 -->

1. It goes through the folders the run covers and compares each file with what the library has on record.
2. It adds new files, follows renamed and moved ones, and marks the ones that are gone as missing.
3. It reads the [NFO files](/manual/settings/libraries#nfo-files) that are new or changed, in library paths set to read them.
4. It reads MediaInfo for each file that has none yet. While {setting:scan.read_mediainfo} is off, it reads none and leaves those files to {task:a3596770}.
5. It asks the media managers, the media servers, TMDB, and TVDB about titles:
   - every title this run found or changed
   - an album whose songs {task:a3596770} moved to the album their tags name since the last scan
   - a title none of them knows, which it searches for by name
   - an older title, only when no app has answered for it yet

   Before it asks Plex, Jellyfin, or Emby, it reads for up to about 30 seconds what that server says it changed since {task:8f33f57a} or the last scan read it, and asks about those titles too, so each change is read once, by whichever comes first. A Jellyfin or Emby movie whose file Radarr replaced gets a new ID on the server, and the scan reads the movie by the ID the server named rather than searching for it by name.
6. It applies the metadata priority order again to those titles, and tells each connection set to *All Changes* what changed.

### Undo

It changes no media file, so there is nothing to undo. It only updates Tabularr's own record of the library, which the next scan would read the same way.

## What it needs

<!-- task:needs bb3ab062 -->

*Run Task* asks for folders. *Scan Libraries* above the *Media Table* and on {page:Settings.Libraries} covers every library. MediaInfo reads the tracks, but a scan without it still indexes the files. Connections are optional.

## Options

<!-- task:options bb3ab062 -->

### Include All Libraries and Libraries to Cover

A run that names folders scans those folders, and a file it names is scanned on its own. With none named, *Include All Libraries* covers every library, and *Libraries to Cover* covers the libraries it lists by ID. *Run Task* asks for folders, so these two matter only to a schedule, a script, and the scan buttons, which set them for you. A run with no folders and neither option set does not start. A run whose libraries have no folder fails with "Nothing to scan" and changes nothing, and when every library it names has been removed, the message says so.

A run from the command line first reads the libraries in `config.json`, as Tabularr's web server does when it starts. So on a data folder Tabularr's web server has never opened, it scans the libraries `config.json` lists.

### Worker Memory Limit

The scan's process stops when it reaches this much memory, and it can never use more than the machine has free. Raise it only when a scan of a large library ends with a memory error.

## What it skips

<!-- task:skips bb3ab062 -->

A file that belongs to no library is counted as skipped and not indexed. A folder or file that an exclusion on {page:Settings.Scanning} names is left out, or indexed without being read. A file marked unreadable is not read again until its size or modified time changes, except that {task:df67aee3} reads once more a file that was marked because its MediaInfo reads timed out.

## What overrides it

<!-- task:overrides bb3ab062 -->

To read every title again, use {task:df67aee3}, and to read every file's tracks again, use {task:3dd385ff}. Its built-in schedule runs it every day at 02:00, and {page:Settings.SystemSchedules} changes that. The scheduled run is skipped while a scan of the same folders is running or waiting, such as one you started by hand, and while any library's first scan is under way.

## Pitfalls and quirks

### Files can wait for MediaInfo on purpose

With {setting:scan.read_mediainfo} off, which helps on disks that read slowly, a scan adds new files and asks your apps about them without reading their tracks, so those files show no tracks, codecs, or durations yet. {page:Settings.Libraries} says how many wait, and {task:a3596770} reads them, or the next scan does once the setting is on again.

### A column that changed on Sonarr's side waits for Scan & Update

A plain scan asks only about titles that changed on disk. A title with nothing new is not asked about, so a column that went out of date on Sonarr's side waits for {task:df67aee3}.

### Tasks warn until a library's first scan finishes

A task run on a library before its first scan finishes reads each file itself and finds no Sonarr, Radarr, Lidarr, or media server IDs, so [Run Task](../tasks/run-task.md) asks before it starts one, and a scheduled run waits for the scan. A library counts as scanned once the scan has gone through each of its folders to the end. A folder on a share that stopped answering partway keeps the warning until a later scan finishes it. An empty or missing folder never warns, because it holds nothing to read. *Purge Scanned Data* on the library's settings row brings the warning back, because the next scan reads every file from scratch.

### A connection added later fills the library at the next scan

A library scanned before you added Plex, Jellyfin, Emby, Sonarr, Radarr, or Lidarr has not been read from that connection. Adding a media server to library paths, or giving a media manager its first library path, starts {task:035ebe58}, {task:73a56416}, {task:b299c95a}, or {task:0a44d5f0} over those libraries straight away. The next *Library Scan* reads that library from that connection once, without asking the other connections again, in three cases:

- That run is canceled.
- The connection is turned back on.
- The connection is checked on another library path.

A restore or an import of settings counts the same as a change on the settings pages.

### A path you change from Other to Movie or Series is matched at the next scan

A title found while its path's *Media Type* was *Other* has no type, so TMDB and TVDB never match it. The next *Library Scan* after you change the path to *Movie* or *Series* gives each of its titles that holds a file the path's new type and matches it in that same scan. A title that already had a type keeps it. In that same scan each file of the title is placed again as a file of the new type, so a film and its subtitles belong to one title, and each episode of a series gets its season and episode number, which Plex, Jellyfin, Emby, and Sonarr link their episodes to. Only Tabularr's own records change, and no file on your disk is moved or renamed. The places the files had under *Other* are kept with nothing in them, and *Remove Empty Titles* on the *Database* page in *Settings* removes a title that is left with no file.

### Statistics are counted again after a scan that added titles

When a scan added titles, the library's statistics are counted again once its last step ends, so *Last 30 days* on {page:Settings.Libraries} and the newest titles in the library's panel include them, even if the statistics were counted while the scan was still running.

### A first scan shows files while it still looks for them

A scan stores each file as it finds it, and an open Media page shows the new files in steps of 2,000 while the scan still goes through the folders. The count at the bottom of the table grows with them, and the banner above the table shows the library's totals once the scan has ended. A table that is sorted, filtered, or has a row selected stays that way as the files arrive.

### A first scan shows titles before it ends

A first scan reads MediaInfo for every file, and on a large library that is most of the scan. Sonarr, Radarr, Lidarr, and the media servers answer alongside and usually finish long before. Once all of them have answered, the scan fills in each movie and series with the name, year, and IDs they gave, and an open library table updates, while MediaInfo carries on. On a library of 138,000 files that happened about an hour into a scan of about three hours. Music waits for its tags, and the end of the scan adds what MediaInfo, TMDB, and TVDB find later.

### A title that only lost files is not asked again

A title whose files were only removed is not read from the connections again, because its own metadata has not changed. It keeps its Sonarr, Radarr, or Lidarr details as a record of what it was, even after that app no longer has it. The run's total counts the files on disk, so a file found missing counts as a change but not in the total.

### A show or film moved to another library keeps its title

When you, Sonarr, or Radarr move a show's or a film's folder to another library, the scan that finds it there moves the title along. The title keeps its tags, its matches, and each episode's or film's history, and the library holds it only once. This works when the folder keeps its name, including the TVDB or TMDB ID in it, such as `{tvdb-473642}`, and the old folder is gone. A folder whose old location still exists, or whose name has no ID, becomes a title of its own. Album folders have no ID, so a moved album becomes a new title.

A move to another drive copies the files and then deletes the old ones, so a scan during the copy finds both folders and adds a second title. Once none of the first title's files is left, [Metadata Matches](/manual/media-table/metadata-matches#titles-found-at-a-new-folder) lists the two under *Moved Titles*, where *Keep as One Title* moves the first title to the new folder with its tags and history. A folder you rename yourself, which no app lists, also becomes a new title, and when the scan moved every file of the old title to it, *Moved Titles* lists the two whatever their names.

### A library added inside a removed one passes its matches on

When you remove a library and add a new one inside its folder whose *Title Folders* setting sits one folder deeper, such as a library of one artist's folder whose albums are its titles where the removed library made the whole artist folder one title, the scan places each file in its new title and keeps every file's history. The old title is left with no file, and each new title takes its tags, the choices made for it, and its Sonarr, Radarr, and Lidarr matches wherever the new title has none of its own. A TMDB or TVDB match names one show or film, so a new title takes it only when all of the old title's files went to that one title. That holds for a match TMDB or TVDB found, for a match you confirmed on the *Metadata Matches* page, and for a title you marked as not on TMDB or TVDB there. When the folder of a movie collection that was one title becomes a title for each film, TMDB and TVDB search for each film instead. A title you hid on the *Metadata Matches* page stays hidden in each new title, and an episode order you chose goes to each new title. The scan's connections then read each new title, so a connection that knows the new title replaces the copied match with its own. A scan that stops before the new titles take the matches, because it was stopped or the computer shut down, leaves them to the next scan, which passes them on before it reads the connections. The old title keeps everything it had, and *Remove Empty Titles* on the *Database* page in *Settings* lists it before it removes anything.

### A file replaced by one of the same size is read again when the watcher saw it

A scan takes a file whose size and modified time match the library's record as unchanged, so it does not read a file twice. A file replaced by another of exactly the same size within the same second keeps both. When *Monitor for Changes* saw the change, the scan it starts reads the start and end of each file the change named and compares them with the record, so the new file gets a record of its own. A plain scan does not read them, as rsync and most scanners do not.

### A library waits for its first scan to start

A change in a library whose first scan has not started starts no scan, and a scheduled scan leaves that library out. That holds for every kind of change:

- A change that *Monitor for Changes* sees.
- A change that {task:8f33f57a} reads.
- A change that a trigger from Sonarr, Radarr, Lidarr, or Bazarr reports.

So a library you added and chose *Later* for in *Setup* stays as it is until you start its first scan. The Media page and {page:Settings.Libraries} name each such library and have a *Start First Scan* button.

A scheduled scan still reads the libraries that have started, and its task log names each library it left out and says why. When no library has started, the schedule starts no run at that time, and {page:Settings.Events} has a warning that names the libraries. *Run Now* on a schedule is a scan you start yourself, so it reads every library.

A scan you start yourself, the scan of a script, or the scan of the API runs as before, and once a scan has started the library, changes start scans again and the schedules read it. When a first scan stops partway, because Tabularr or the computer was restarted, the scan failed, or someone canceled it, the Media page and {page:Settings.Libraries} say that the first scan of that library did not finish and have a *Start First Scan Again* button, and the message of the scan that stopped says the same. The same warning shows when a first scan ends with a folder of the library that it could not open, such as a network share that was not mounted, because the files in that folder have not been read yet. The warning stays until a scan of the whole library finishes, which the button starts, and which a scheduled *Library Scan* of that library does too. A library has started once a library scan has added one of its files. A file that another task adds, such as the new file of a conversion, does not start it, so the library still waits for *Start First Scan*. A first scan stopped before it added any file leaves the library waiting, and one stopped later is finished by the next scheduled scan. Nothing that happened while the library waited is lost, because the first scan reads every file in it. A library you used *Purge Scanned Data* on waits in the same way until you press *Start First Scan*. A library you add at a folder that an earlier library already scanned, or at a folder inside it, does not wait, as long as the earlier library's files in that folder are still in Tabularr, and one you add at a folder whose files were purged waits.

### A watched folder that comes back is scanned

A watched library folder that went away, such as a share that was not mounted, a folder Tabularr could not read, or a share that stopped answering, is watched again when it comes back, and one scan of that folder runs, because a change made while it was away started nothing.

### A folder shown twice by a bind mount is indexed once

<!-- fold What is a bind mount? -->
A bind mount shows one folder at a second place, made with `mount --bind` or a Docker volume. The files are the same files, reached by two paths.
<!-- /fold -->

A scan that finds one folder at two places in a library indexes it once, under the path the library already has its files under, and the log names the other as the same folder under another path. A scan of the other path reads the first one, and a file deleted through either path is marked missing.

### A folder path longer than 4,096 bytes is too long for Linux

Linux opens no path of 4,096 bytes or more. A scan that meets such a folder says so in its closing line, names the folder, and keeps the records already indexed under it. Shorten the folder names to index it.

### A change made during a long scan is scanned by it

A first scan of a large library can run for hours. A change *Monitor for Changes* notices in the meantime is queued as a scan of its own, which waits behind the running one. Until the running scan has read MediaInfo, the {page:Tasks} and the sidebar's *Task Activity* show the queued folders as a line on the running scan, such as "3 folders changed during the running scan", and the queued scan's monitor names the scan that walks them. When the running scan has read MediaInfo, it scans the queued folders inside its own folders, and the queued scan ends with "Scanned by job #N, the library scan that was running." A folder it could not open, such as one on a share that stopped answering, stays in the queued scan, which runs after it. A file Sonarr or Radarr replaced after the scan found it is scanned again the same way, and the closing line counts it apart from files that could not be read. The run's total counts the file once, because the total counts files rather than what happened to them.

### Some albums are not matched to Lidarr yet

To place an album whose folder is not named after its Lidarr artist, the scan has to look up where each artist's files are, with one request per artist. The scan that finds the album does that itself, so the first scan with a Lidarr connection can take a few extra minutes on a large library. Later scans reuse the answers for 14 days. An album the scan could not place, because Lidarr did not answer, is counted in the closing line and on {page:Settings.Status}, and the next scan looks up its artist again.

### A file Sonarr, Radarr, or Lidarr does not list yet

A file renamed or added by hand stays missing in its media manager until that app rescans the title. Later scans read the title again, an hour after the first read and then each time twice as long after the previous one, up to eight reads over about five days, so the file shows up once the media manager has found it. A connection set to *All Changes* is also asked to rescan the title, once for each read that still finds the file missing. A scan stopped before it reached the media managers leaves those titles to the next scan, which reads them whatever folders it walks.

### A new file on a server shows up later

A scan seconds after a file arrives often reads a media server before the server has seen it. {task:aaae34bd} reads that title again later. A server that neither watches its folders nor gets *Scan Requests* finds the file only at its own next library scan, so a later *Library Scan* reads the title once the server names it among what it changed, and, for a server whose changes it could not read to the end, once the server has scanned that library. That can be hours, on the server's schedule.

While a file waits this way, the scan does not read the server's whole library to look for it, because a server that has not named the file's title among what it changed has not scanned the file, and reading its library cannot find it. The scan still reads a whole library when it fills that library on a server for the first time, such as after you add a folder to a library or check a server for it, and when it could not read in 30 seconds everything the server says it changed. When a scan ends with files that wait for a server this way, {task:8f33f57a} runs again about one minute and about five minutes after the scan, so a file the server scans soon after the scan gets read within minutes.

Plex counts as having scanned a library when it scans the library's folders. Jellyfin and Emby count when their task that scans every library finishes, and when a scan started another way, such as a refresh of that one library or a scan of a folder that Sonarr or Radarr asks for, adds or removes something in the library. {task:8f33f57a} checks for these scans too, so the answer does not wait for the next *Library Scan*. When a server scans its library twice without listing the file, Tabularr takes it at its word: the title is matched to TMDB and TVDB by its name, and {task:df67aee3} reads it again. No file waits on a server for more than 14 days.

A server that was down, or failed partway through a read, has not answered, so the wait goes on. A scan that was stopped before it read the media servers leaves its files to the next scan, which reads them. When the scan that was stopped was a library's first scan, the files it had not reached yet are not in Tabularr, so the next scan that goes through all of the library's folders reads the library on the media servers, such as the next scheduled scan or a scan you start. A scan of a few folders that runs before then, such as one that a trigger from Sonarr starts, reads only the titles in its own folders on the media servers. A folder of the library that stays unreachable, such as a share that is not mounted, does not hold this back: a scan that goes through the library and cannot open that folder reads the rest of the library on the media servers, and the files in the folder are read once a scan finds them. The first scan of a library waits on a file a server left out only when the server lists none of the library's files yet, or the file is newer than the server's last scan of the library. A server that lists some files has scanned the folders, and an older file it left out is one it chose not to list.

### A scan of a whole library reads it as a scan of every library does

A scan whose folders hold every folder of a library reads that library as a scan of every library reads it. Three kinds of scan are whole:

- A scan of one library from *Libraries to Cover*.
- A scan whose folders are all the folders of a library.
- A scan of a folder that holds all of them.

On Plex, Jellyfin, and Emby, such a scan reads each server library that holds the library's folders as a whole:

1. It counts the server library.
2. It reads the server library in full when the count differs, or when the server is read for that library for the first time.
3. It removes what Tabularr kept about the items that server library no longer lists.

The scan asks Sonarr, Radarr, or Lidarr, whichever serves the library, for its whole list of titles when a title cannot be found by its ID or by the record of its import, and *Scan & Update* goes through that list for every title of the library. A server library that holds the folders of two Tabularr libraries is read in full for both, as a scan of every library reads it. The other libraries are not read, and the next scan of every library asks a service about this library only what is still owed, as after a scan of every library. A library with a folder the scan was not given, or a folder that Tabularr could not open when the scan started, is not a whole library, so the scan reads only the titles in the folders it was given, as the next section says.

### A scan of some folders reads only those folders

A scan of the folders you pick that does not hold a whole library, such as one started from a folder's menu or by a trigger from Sonarr, asks Plex, Jellyfin, Emby, Sonarr, Radarr, Lidarr, TMDB, and TVDB only about the titles in those folders. It finds each title on a media server by the server's own ID for it, else on Emby by its TVDB or TMDB ID, else by its name, because Jellyfin cannot search by those IDs, and reads only that title's seasons and episodes, so it never reads or counts a whole library. It asks each media server for the list of what changed, which names titles anywhere on the server, and reads only the titles in its folders from that list. Work that Tabularr still owes elsewhere waits for a run that covers it, such as:

- A file that a media server has not listed yet in another library.
- A library that a server has not been read for yet.
- A title that Sonarr has not answered for.
- A title that the changes name outside the folders.

{task:8f33f57a}, {task:aaae34bd}, and the next scan of that library or of every library read them. A title that Sonarr, Radarr, or Lidarr can find only in its whole list of titles, because neither an ID nor the record of its import names it, waits the same way.

### What a scan removes of a Jellyfin or Emby library

A *Library Scan* keeps what Tabularr learned from a media server about a title, even when the server no longer lists it, because a scan reads only part of what the server holds. There is one exception for Jellyfin and Emby. When a scan reads a whole Jellyfin or Emby library, it first counts the library's items and reads only the items saved since the last read. When those numbers no longer add up to the count Tabularr stored, because the server removed items or saved old ones again, the scan checks a TV library show by show. A movie or an episode that reached the library with an old file time, which an import by Sonarr or Radarr keeps, counts as one the server added once Tabularr has read it, so it does not make those numbers differ. It asks the server for the list of the library's shows with the number of episodes each holds, compares each number with the episodes Tabularr knows of from that server, and reads again only the shows whose numbers differ. It then removes what Tabularr kept about the episodes of those shows that the server no longer lists, and stores the new count, so the next scan reads only what changed. A file that Tabularr's own scan finds deleted loses what Tabularr kept about it from the server at once, so its show needs no read. A show that holds a file Tabularr found since the last full read of the library, and that Tabularr has nothing about from the server yet, is read again too, because the server may have read that file before Tabularr found it. A show whose episodes changed in the last five minutes waits for the next scan, because the server may still be reading it, and the scan then keeps the old count, so the next scan checks the library again.

A movie or music library, and a TV library whose shows that differ hold more than half of it, is read whole once instead. When that read saw every item the server counts, the scan removes what Tabularr kept about the items the server no longer lists in that library and stores the new count. A read that saw fewer or more items than the server counts, or that could not read a page, removes nothing. {task:8f33f57a} does the same.

### A list that changes while the scan reads it

Plex, Jellyfin, and Emby hand over a library's items in pages, so an item the server adds or removes while the scan reads the list moves the items after it. When the scan sees that the list changed, it reads that list once more from its start. When the list changes again during that second read, the scan reads the rest of the list as the server then holds it, so every item it reaches is still read, but it removes nothing from that library and does not count the library as read, so the next scan reads it again. The *Events* page then shows a warning that names the server and the list.

## Examples

On a small test library of four files. Each line is the run's closing line in the task monitor.

| What the run found | Closing line |
|---|---|
| A first scan | Completed: 4 checked, 4 changed of 4. |
| Nothing new | Completed: 4 checked of 4. |
| One new file and one renamed file | Completed: 5 checked, 2 changed of 5. |
| A folder named in the run that is gone | Completed, but 1 scanned folder is no longer on disk: `/lib/Series/Gone`. The files indexed under it were marked missing rather than left behind. Identity and history are kept, so putting it back restores them on the next scan. |
| A folder named in the run that is gone, with its library path also gone | Completed: Nothing to scan. None of these paths could be opened: `/lib/Series/Gone`: The folder does not exist. The deepest part of that path that does exist is `/lib`, so everything below that is missing. That is usually a drive or network share that is not mounted here. No files were indexed and nothing was removed from the library. |
| *Include All Libraries* with no library set up | Failed: Nothing to scan. No library folder is set up for this scan, so no file was indexed and nothing was removed. Add a library in *Settings → Libraries*, then scan again. |
| A run of one library, which has been removed | Failed: Nothing to scan. The library this scan covers has been removed, so no file was indexed. Make what starts the scan name a library in *Settings → Libraries*, then scan again. |
| A library path named in the run that cannot be opened | Failed: Nothing to scan. None of these paths could be opened, followed by the path and why. No files were indexed and nothing was removed from the library. |

A run with no folders and neither option set does not start, and says "This scan covers nothing. Add a path under Target Paths, or turn on Include All Libraries". A script or an API call that asks for such a run is refused before it is queued, with a `400` that names `targetPaths` and `runAll`, as [Your first API call](../../guides/scripts/your-first-api-call.md) shows.
