---
title: Delete Title
description: Delete Title moves every file of a series, movie, or album to the trash and can remove the title from Sonarr, Radarr, or Lidarr, so it is gone from the library and is not downloaded again.
order: 17
covers:
  - task:b03d51b3
  - src/Tasks/User/Manage/DeleteTitle.php
help:
  - task:b03d51b3
---

## When to use it

You never pick this task yourself. Choosing *Titles* in [the Delete dialog](move-to-trash.md#the-delete-dialog) starts it for every title the selection touches, and *Delete Title* in the media panel's menu opens that dialog for that one title. It removes a whole title, in one step, from your library and from the media manager that downloads it.

## What it does

Removing a show by hand takes three steps: delete its files, remove it from Sonarr so it is not downloaded again, and clean up the empty folders. Doing only some of them leaves a mess, such as a show Sonarr keeps searching for, or files no app knows about.

The task does all three, in an order that never leaves a title half deleted. Its files go to the trash, where they can be restored, and the title's history in Tabularr stays, so a restore or a later download picks it up again.

## How it works

<!-- task:summary b03d51b3 -->

1. It runs one title at a time.
2. Before anything moves, it checks that the trash can take every file of the title. If the trash would refuse even one file, every file stays where it is, and the run fails with "A file of this title cannot go to the trash" and the reason.
3. With *Remove from Media Manager* on, it finds the title in Sonarr, Radarr, or Lidarr and plans its removal, with an import-list exclusion when *Add Import List Exclusion* is on. A title no connection knows is only deleted from disk. So is a title Sonarr or Radarr holds at another folder, and the run names that folder. An album that Lidarr now holds under another ID, as it can after its database was restored, stops the run before any file moves, and the result asks you to run {task:df67aee3} first.
4. It moves each file to the trash.
5. Once every file of the title is in the trash, it removes the title from Sonarr, Radarr, or Lidarr. Sonarr and Radarr are told not to delete files, because the files are already in the trash. Lidarr removes the album, never the artist.
6. When a file stayed on disk, or the media manager refused the removal, it puts the title's trashed files back, so a title is never removed while its files remain.
7. Once the title's files stay in the trash, it moves the title's NFO files, which Kodi, Jellyfin, and Emby read, to the trash too: every NFO file of a folder in which no video, disc image, or audio file stays, such as the series' `tvshow.nfo`, a season's `season.nfo`, the episodes' NFO files, a film's `movie.nfo`, and an album's `album.nfo`. A folder that holds the files of another title, such as a folder of several films, keeps the NFO files of that title and its own `movie.nfo`, and gives up only the NFO files named for a file the run deleted, and so does the library's own folder for a film whose file lies directly in it. Each NFO file goes to the trash with a video of the title, whether or not the library lists NFO files as files of their own, so restoring that video puts it back. This happens with *Allow Tabularr to Write NFO Files* off too, because a move does not change what an NFO file says. An NFO file that the run deferred, because it changed moments before and may still be open for writing, stays where it is, and *Retry Deferred* moves it later.
8. It removes the folders the title left empty, such as `Show (2020)/Season 01/`. A folder that still holds a file Tabularr does not track, such as `poster.jpg`, stays.

A dry run reports which titles it would remove from which connection, and changes nothing. The *Dry Run* button in the *Delete* dialog starts one, as [Move to Trash](move-to-trash.md#the-delete-dialog) says.

### Undo

Every file is in [the trash](../tasks/trash.md). *Restore* there, or on the file's version in its [File History](../tasks/file-history.md), puts the file back and recreates its folders, and brings back the NFO files that went to the trash with it, each to a path no other file holds now. The title's record in Tabularr was never deleted, so the restored files rejoin it. A title removed from Sonarr, Radarr, or Lidarr has to be added there again by hand, and any import-list exclusion removed there by hand too.

## What it needs

<!-- task:needs b03d51b3 -->

It needs a trash for the library. *Remove from Media Manager* also needs a Sonarr, Radarr, or Lidarr connection with a root folder that holds the title.

## Options

<!-- task:options b03d51b3 -->

### Remove from Media Manager

The option is off by default, because the media manager deletes the title along with its download history, blocklist entries, and settings, and nothing brings those back. In the dialog the option names the media manager, such as *Remove from Sonarr*. Checking it shows a warning with a *Confirm Removal* box, and the delete starts only once that box is checked too.

With it off, only the files go. Sonarr, Radarr, or Lidarr keep the title as missing, and search for it again as long as it is monitored.

### Add Import List Exclusion

An exclusion stops an import list in Sonarr or Radarr, such as a Trakt list or a Plex Watchlist, from adding the title again. Lidarr's exclusion covers only the album. The media manager adds the exclusion while it removes the title, so the option sits under *Remove from Media Manager* and stays off until that is on.

## What it skips

<!-- task:skips b03d51b3 -->

The task skips no file of its own accord. When it cannot delete a whole title, every file of the title fails instead, and the result says why on each.

## What overrides it

<!-- task:overrides b03d51b3 -->

*Skip Processed Files* starts off. {setting:tasks.trash.retention_days} decides how long the files stay in the trash, and {setting:library_read_only} refuses the delete while the library is read only. A [safety policy](../settings/title-tags.md#safety-policies) keeps the files of the titles it protects, whatever its effect.

## Pitfalls and quirks

### A copy under another folder of the Plex library

When another copy of the title sits in a different folder of the same Plex library, Plex is asked to scan that whole library once when the task ends. A scan of the deleted folder alone would make Plex drop the remaining copy too.

### A run that is canceled

A title whose removal from Sonarr, Radarr, or Lidarr had not gone out gets its files put back, within a minute, by {task:54415b89}. Its log names the title, and the files, the media manager, and the list exclusion agree that nothing of it was deleted. A title already removed keeps its files in the trash, and the trash lists each one. With *Remove from Media Manager* off, the files that moved stay in the trash and are listed there.

Plex is still told about the files that stay in the trash within a minute: the background service sends what the stopped run still owed, and keeps trying for an hour if Plex does not answer. A request the run was in the middle of sending is sent again. Jellyfin and Emby were told about each title as it was finished, and find out about the title the run stopped in at their own next scan.

### A title folder or a whole library

A title's own folder is a target like its files. A folder above a title, such as a library or an artist's folder, holds other titles, so its files stay where they are, and a library folder is refused before the task starts. A run over every library is refused in the same way, whether an API call or a script trigger asks for it with `runAll` or the command line with `--run-all`.

### The whole title goes

The task works on titles, not files. Select one episode in the table and choose *Titles* in the *Delete* dialog, and the dialog lists its series as "all 24 files, 1 selected": every one of those files goes. Removing a title from its media manager removes the whole series, movie, or album there.

### A copy of a title another folder holds

Two folders can hold the same series: a copy in a second root folder, such as one left behind when Sonarr moved the series, or a copy from a Mac that spells an accented name differently. Tabularr shows the series for both. Deleting the copy removes only its files and leaves the series in Sonarr, because Sonarr holds it at the other folder. The run's log names that folder.

### The title stays in Tabularr's records

Tabularr keeps a deleted title's record and history on purpose, so a restore or a later download picks them up again. The title disappears from the *Media Table* once none of its files remain. *Purge Scanned Data* on {page:Settings.Libraries} is the only way to remove such records.

## Examples

*Delete Title* on a series in Sonarr, with the removal and *Confirm Removal* checked and *Add Import List Exclusion* off.

| Step | Result |
|---|---|
| 24 episode files | In the trash, each with its folders below the title |
| `tvshow.nfo`, both `season.nfo` files, and the episodes' NFO files | In the trash, each with the episode file it goes with |
| `Season 01/` and `Season 02/` | Removed, now empty |
| `poster.jpg` in the title folder | Stays, with the title folder |
| The series in Sonarr | Removed, so Sonarr no longer searches for it |
