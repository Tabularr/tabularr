---
title: Remove .plexmatch Files
description: Remove .plexmatch Files takes away the .plexmatch files Tabularr wrote and has Plex show each series by its files' own numbers again, with the watch history kept.
order: 2
covers:
  - task:7338df0c
  - src/MediaServer/Plexmatch/PlexmatchLeftovers.php
  - src/MediaServer/Plexmatch/PlexmatchRun.php
help:
  - task:7338df0c
  - subject:remove-plexmatch-keeps-watch-history#keep-watch-history
---

## When to use it

Reach for it when a series no longer needs the file that [Write .plexmatch Files](/manual/metadata-tasks/write-plexmatch-files) wrote, as after you set an order in Plex that has the files at the same episode numbers, or when you want Plex as it was.

## What it does

Plex keeps what a `.plexmatch` said even after the file is deleted. Only emptying the file and then scanning the folder takes that back. The task does both, then deletes the file:

| Before | After |
|---|---|
| `Season 02/Lanternfish - S02E01.mkv` shows as S01E13 | It shows as S02E01 |

## How it works

<!-- task:summary 7338df0c -->

1. It works one series at a time, and each series is one row of the run.
2. It leaves alone a file it did not write, or one that someone changed since.
3. With *Keep Watch History* on, it saves what people watched of the series.
4. It empties the file.
5. With *Scan Series in Plex* on, it asks Plex for a library scan of the series folder, which reads the emptied file and refreshes no metadata, and waits until Plex shows each file at its own number.
6. It deletes the file and puts the watch history back, file by file.
7. It deletes a file of its own that was left in a folder with no video, as after the episodes were moved by hand or deleted. Plex is not asked, because it has no video there. A run on folders searches those folders for such leftovers, and every run also checks the folders of the series it works on. A run narrowed by an option, such as *Required Paths*, checks only those series folders.

### Undo

Run [Write .plexmatch Files](/manual/metadata-tasks/write-plexmatch-files) again. It writes the lines Tabularr would write now. No video changes, so nothing goes to [the trash](/manual/tasks/trash), and [File History](/manual/tasks/file-history) notes the removal on the first video of the series.

## What it needs

<!-- task:needs 7338df0c -->

A Plex connection. *Keep Watch History* needs *Allow Writing Watch History* turned on under Plex Permissions on the connection, in {page:Settings.Connections}.

## Options

<!-- task:options 7338df0c -->

### Keep Watch History

An episode that moves back to its own number can take the marks of the one that stood there. The save and the restore keep each file's own.

## What it skips

<!-- task:skips 7338df0c -->

## What overrides it

<!-- task:overrides 7338df0c -->

Nothing changes in a library path that is read only, or while {setting:library_read_only} is on.

## Pitfalls and quirks

### A library folder moved by hand

Run [Change Media Location](/manual/system-tasks/change-media-location) first. Until then a file of Tabularr's in a folder whose old place is gone counts as someone else's, and this task leaves it.

### When Plex does not answer

With *Keep Watch History* on, a server that does not answer leaves the file as it is, because an emptied file moves the episodes at Plex's next scan and nothing was saved. When Plex stops answering after the file was emptied, the file stays empty and the result says so. The next run deletes it.

### With Scan Series in Plex off

The task empties the file, and Plex reads the empty file at its next scan. Only a run with *Scan Series in Plex* on sees Plex read it, so only such a run deletes the file. Until then the file stays empty, and a run with the option off skips the series with the reason "Its .plexmatch is empty and waits for a run that has Plex scan the series".

A Plex library whose own folder is the series folder is not sent the library scan, even with the option on, so the file of such a series stays empty as it does with the option off.

### Another task on the same series

A series that {task:79e7bc1a} or {task:3b3ffe32} is working on is skipped, and so is one whose watch history is being put back. The result names the task. Run this one again when that has ended. When another task, such as a conversion, is already changing a video of the series, the run waits until it is done, up to {setting:tasks.file_lock_timeout_seconds}, because the file changes what Plex shows for every video of the series.

### When a disk is away

A folder whose videos are on a disk that is not connected looks as if it held none. The file there stays as long as the library still lists a video in the folder, and the library lists one until a scan that can read the disk finds it gone.

### Posters and locks set by hand on moved episodes are lost

As after writing the file, a poster or a lock set by hand on an episode that moves does not move with it.

## Examples

A run over a folder of anime after the files were renamed to TMDB's order.

| Series | Result |
|---|---|
| Lanternfish (2019) | Removed the file |
| Paper Harbor (2011) | Emptied the file, which the next run deletes |
| Cloud Chefs (2004) | Its .plexmatch was written by someone else |
| Harbor Lights (2016), whose episodes were moved by hand | Deleted the file, which was left in a folder with no video |
