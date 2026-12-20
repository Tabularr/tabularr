---
title: Export Library List
description: Export Library List writes every title and file the library held on a day, with each title's IDs, plus the list files Radarr, Sonarr, and Lidarr import.
order: 53
covers:
  - task:f1a3180f
  - src/Tasks/System/LibraryListExportSystemTask.php
  - src/Backup/LibraryList
  - src/Core/Utils/CsvWriter.php
  - src/Library/History/FileRemovalWording.php
  - src/Web/Views/partials/settings/backups/library-list-export-modal.php
  - src/Web/Views/partials/settings/backups/library-list-table.php
help:
  - task:f1a3180f
  - dialog:library-list-export
---

## When to use it

Run it before you need it. If a disk dies and takes its films with it, this list says what was there and holds the IDs Radarr, Sonarr, and Lidarr need to get it all back. Its button, *Export Library List*, is in the *Backup History* header on {page:Settings.Backups}, and {setting:backups.export_library_list} runs it after every backup.

## What it does

A database backup holds the library, but only Tabularr can read it, and only while Tabularr runs. This list is plain files that a spreadsheet can open and the media managers can import, so it still helps when Tabularr, its database, and the media are all gone.

## How it works

<!-- task:summary f1a3180f -->

1. It reads the library as it was at the end of the chosen day, from the record Tabularr keeps of every file it has ever indexed and removed.
2. It writes every file to a compressed CSV and every title to a plain CSV. A file or title that is still there is marked *Current*, as [List Library File History](../find-tasks/list-library-file-history.md) calls it, and one that has gone since then is marked *Removed*, with when and why.
3. It writes three list files from the titles' IDs: movies by TMDB ID for Radarr, series by TVDB ID for Sonarr, and artists by MusicBrainz ID for Lidarr.
4. It moves the finished files into a new folder under the *Library List Folder* in one step, so a half-written list is never on disk. Then it deletes the oldest lists beyond {setting:backups.library_list_retention_count}.

| File | What it holds |
|---|---|
| `tabularr-titles-DATE.csv` | One row per title: its status, kind, name, year, TMDB, TVDB, IMDb, and MusicBrainz IDs, library, root folder, title folder, quality profile, monitored state, files then and now, size, and when and why it was removed. |
| `tabularr-files-DATE.csv.gz` | One row per file: its status, title and IDs, season and episode or disc and track, path, size, the dates it was added, indexed, and removed, and why. |
| `radarr-list.json` | Every movie's TMDB ID, as Radarr's Custom Lists reads it. |
| `sonarr-list.json` | Every series' TVDB ID with its name, as Sonarr's Custom List reads it. |
| `lidarr-list.json` | Every artist's MusicBrainz ID, as Lidarr's Custom List reads it. |

The *Library Lists* section of {page:Settings.Backups} shows each list, with a download button for each file.

<!-- fold How do I open a .csv.gz file? -->
A `.gz` file is a single file compressed to about a tenth of its size. Windows 11 and macOS open it with a double click, and on Linux `gunzip tabularr-files-2026-11-15.csv.gz` gives back the `.csv`. A spreadsheet such as LibreOffice Calc or Excel then opens the `.csv`.
<!-- /fold -->

### Undo

It changes no media file. An older list it deletes under the retention setting is gone for good.

## What it needs

<!-- task:needs f1a3180f -->

It needs a library scanned at least once, and room in the *Library List Folder*. A library of 138,000 files makes about 7 MB per list, about 4 MB of it the compressed files list.

## Options

<!-- task:options f1a3180f -->

| Option | What it does |
|---|---|
| *As-of Date* | The day to list. Blank means today. The earliest day is the one this database first scanned the library, because it knows nothing about files removed before then. |
| *Write Removed Files Only* | Lists only the files and titles that have gone since the date, rather than everything that was there. |

The dialog asks for both, as *Date* and *Files*.

## What it skips

<!-- task:skips f1a3180f -->

Work folders are never listed. A title with no TMDB, TVDB, or MusicBrainz artist ID is in the titles CSV but in no list file, because a media manager could not find it again from the list.

## What overrides it

<!-- task:overrides f1a3180f -->

It has no schedule of its own. {page:Settings.Backups} sets the folder, how many lists to keep, and whether a list follows each backup.

## Pitfalls and quirks

### The media managers read a list from a web address

Radarr, Sonarr, and Lidarr fetch lists from a web address and cannot read a file from disk. To import one, make the folder reachable as a web address for the media manager, then add a list of that type in the media manager with the file's address.

<!-- fold How do I serve a folder as a web address? -->
Any small web server will do. If Python is installed, run this in the folder that holds the list files, and the files appear at `http://<this computer's address>:8000/radarr-list.json` and so on:

```bash
python3 -m http.server 8000
```

Stop it with Ctrl+C once the import is done. In Radarr the list type is Custom Lists, in Sonarr and Lidarr Custom List.
<!-- /fold -->

Add the list with searching turned off at first, because adding thousands of titles with search on floods the indexers.

### A list in a library folder

The *Library List Folder* cannot be inside a library, because the next scan would add the exports as library files. The folder field says so as you type, and the page refuses to save it.

### A list on the same disk as the database

The default folder is `library-lists` in the data folder, on the same disk as the database, so a failure of that disk takes both. The folder field warns when the folder you choose shares a disk with the database or the backups.

### A list that fails after a backup

With {setting:backups.export_library_list} on, a failed list never fails the backup. The backup's closing line says the list was not written and why, and {page:Settings.Events} shows a warning.

## Examples

A library on 2026-11-15, written in about 3 seconds. The folder is shortened here.

```text title="Closing line"
Wrote the library list for 2026-11-15 to /data/library-lists/library-list-20261116-052711, 6.93 MB, with 138,000 files. 13,800 titles listed.
```
