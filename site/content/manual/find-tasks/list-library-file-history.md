---
title: List Library File History
description: List Library File History lists the files the library holds, the files it has lost, or the files it held on a date, with when and why each removed file went, and opens no file.
order: 40
covers:
  - task:f40cb90c
  - src/Tasks/User/Report/ListLibraryFiles.php
  - src/Library/History/LibraryHistoryRepository.php
  - src/Tasks/Batch/Contracts/SettlesLibraryFilesInterface.php
help:
  - task:f40cb90c
---

## When to use it

Reach for it after a drive fails, a folder is deleted by mistake, or a sync goes wrong. Tabularr keeps every file it has indexed in its history, a removed one included, so it can still tell you what was there, under which title and with which IDs, after the files themselves are gone.

## What it does

It fixes nothing by itself. It lists what you have lost, so you know what to restore from a backup or add again to Sonarr, Radarr, or Lidarr. Each row is one file, marked Current or Removed in the *Result* column. *Files to List* picks the list, and lists current and removed files when you leave it as it is.

| *Files to List* | Holds |
|---|---|
| *Removed Files* | Each file removed after the *As-of Date*, or every file Tabularr has seen removed when the date is blank |
| *Current Files* | Each file the library holds now |
| *Current and Removed* | Each file the library held at the end of the *As-of Date*, Current when it is still there and Removed when it has gone since. With a blank date, every current file and every removed one |

A removed row is struck through in the table, and its *Removed* and *Why* columns say when Tabularr noticed it go and why. The TMDB, TVDB, IMDb, and MusicBrainz columns beside them hold the IDs you need to add a title back. To add the titles back in one go, select their rows and choose [Add Titles Back to Media Manager](/manual/connection-tasks/add-titles-back-to-media-manager) above the table.

### One row per title or per folder

The results list one row per file. Switch the table to [*Posters View*](/manual/media-table/views) for one card per title, or to the *Folder View* for one row per folder. A card or a folder row says how many of its files were removed, such as 8 files, 3 removed, and one whose files were all removed is struck through like a removed file, so a series you lost whole stands out from one that lost an episode. The views keep the run's results, and *Exit Results* above the table leaves them.

<!-- fold Where does the history come from? -->
Each library scan records every file it finds. When a scan later finds a file gone, Tabularr marks the record removed and keeps it, with the title, season, and episode it belonged to. So the history begins at your first library scan, and a file removed before that is not in it. A file that belongs to no title, such as a picture in an artist's folder of a music library, is listed with its title columns empty, and once it is removed it is in the removed list too. Such a file is Current again when any file is back at its path.
<!-- /fold -->

## How it works

<!-- task:summary f40cb90c -->

1. It reads Tabularr's history of the library, never the disk, so it lists a file whose drive is gone.
2. It lists the files under the folders you chose in *Run Task*, even a folder whose drive is gone, and with *Include Removed Libraries* checked, the files of every library you have removed. Work folders are never listed.
3. It puts each file's row in the *Task Results* view, the removed ones with when and why they went.
4. It ends with the count of removed files among those it listed.

The run opens no file and asks no other app anything, so it is quick.

### Undo

The task changes no file and nothing in another app, so it has nothing to undo.

## What it needs

<!-- task:needs f40cb90c -->

At least one library scan. A library Tabularr has not scanned has no history to list.

## Options

<!-- task:options f40cb90c -->

The *As-of Date* is a day in Tabularr's time zone, and the day counts in full. *Removed Files* with the date set to the 5th lists what went on the 6th or later.

*Include Removed Libraries* adds the files of a library you removed from Tabularr, and of a folder you removed from a library, to whatever you chose in *Run Task*. *Run Task* offers only the libraries and folders you have now, so this option is how a run reaches the others. Their files are all removed, so it adds nothing to *Current Files*.

## What it skips

<!-- task:skips f40cb90c -->

A file that left before your first library scan, or before a purge of the library data, is not in the history.

## What overrides it

<!-- task:overrides f40cb90c -->

## Pitfalls and quirks

### The removal time is when Tabularr noticed

A file deleted while Tabularr was not watching its folder is marked removed at the next scan that looks there. The folder watcher scans within minutes. A library with the watcher off waits for its scheduled scan, so the *Removed* column can read a day or more after the file went.

### A file that comes back forgets it went

When a scan finds a removed file again at its path, Tabularr marks it Current once more, and the history keeps no record of the time it was gone.

### Removing a library is not deleting its files

Removing a library from Tabularr marks its files removed, with the *Why* *The library was removed from Tabularr*, while the files may still be on disk. Removing a folder from a library does the same, with the *Why* *The library path was removed from Tabularr*. *Run Task* offers only the libraries you have, so check *Include Removed Libraries* to list these files.

### A file whose episodes are in another file now

A file counts as removed only while something it held has no file. When two files of one episode each replace a file that held both, no episode is lost, so the old file is not in the removed list. When only one of them is back, the old file stays in the list, and the *Why* column names the episode you still miss, as in `Gone from disk. Still missing: S01E02`. An episode you had in two copies is removed once both copies are gone, and *Removed Files* then lists the copy that left last.

A subtitle, an NFO file, or a poster does not count as its video. When the video goes and its subtitle stays, the video is in the removed list.

### One row per path

Two removed files at the same path list as one row, the one removed last.

### A file replaced in place

A file a task rewrote, such as one converted to another container, lists once, as the version there now. Its earlier versions are in its [file history](/manual/tasks/file-history).

## Examples

Your second drive failed on November 3, and the folder watcher marked its files removed that morning. Run *List Library File History* on every library with *Files to List* set to *Removed Files* and *As-of Date* set to November 2.

| Name | Result | Removed | Why | TVDB |
|---|---|---|---|---|
| `Severance - S01E01.mkv` | Removed | 2026-11-03 08:12 | Gone from disk | 371980 |
| `Severance - S01E02.mkv` | Removed | 2026-11-03 08:12 | Gone from disk | 371980 |
| `The Office - S02E05.mkv` | Removed | 2026-11-03 08:13 | Gone from disk | 73244 |

Sort by the TVDB column to bring each series' files together, then add each series back to Sonarr by its ID.
