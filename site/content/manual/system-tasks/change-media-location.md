---
title: Change Media Location
description: Change Media Location moves every stored path under one folder to another, for files reached by a new path, so nothing is rescanned and no history is lost.
order: 52
covers:
  - task:f728f9a2
  - src/Tasks/System/ChangeMediaLocationSystemTask.php
  - src/Web/Controllers/MediaLocationController.php
  - src/Library/Libraries/Location/MediaLocationMover.php
help:
  - task:f728f9a2
  - dialog:media-location
---

## When to use it

Use it after moving a library to a new disk or mount, or after copying the database to a machine that mounts the same files somewhere else. It does not move any files, so move them first.

## What it does

Tabularr knows each file by its path. After the files move, it would see one set of files vanish and another arrive, and a scan would add them all as new files, without their history. This task changes the stored paths instead, so the moved files keep everything Tabularr knows about them.

## How it works

<!-- task:summary f728f9a2 -->

1. It waits for running work to finish, and holds back every other task until it is done.
2. It checks the move again, as the preview did: it looks at up to 400 files, and at least 90 percent of them must be at the new path with the same size and date.
3. In one step, it rewrites:
   - the stored paths
   - the library paths
   - the settings that name a path
   - the folders and files of queued work
4. It updates each connection's path mapping to match.

### Undo

It changes no media file. To go back, run it again the other way round. If anything fails, everything is left as it was.

## What it needs

<!-- task:needs f728f9a2 -->

Start it on {page:Settings.Libraries}: choose *Change Location…* from the arrow beside *Scan Libraries* to move every library, or from the *Advanced* submenu of a library's menu, or change a path in the library's dialog and answer that the files moved. *Run Task* does not offer it.

The dialog has two steps. On *Locations* you enter the two folders, and *Next* checks the move. If the move can go ahead, *Review* opens. It:

- counts the records to update
- lists the checks on the new location and the setting changes
- offers *Update Paths*

If it cannot, the dialog stays on *Locations* and shows the reason under the fields.

## Options

<!-- task:options f728f9a2 -->

### Current Location and New Location

In every stored path at or under *Current Location*, that part is replaced with *New Location*. A neighbor such as `/media2` never matches `/media`. Neither folder may be the root of a drive or filesystem.

### Library to Change

The library whose paths change, or 0 for every library. The dialog fills it in for you.

## What it skips

<!-- task:skips f728f9a2 -->

Records of what already happened stay as they are: finished runs, their logs, and a file's history keep the path it had at the time. A move is refused, and changes nothing, in these cases:

| Refused when | Why |
|---|---|
| *Current Location* splits a library path, or covers none | The rows would land under two roots |
| Files are already indexed under *New Location* | One file would have two rows |
| *New Location* does not open | The folder is not there or not mounted |
| Fewer than 90 percent of the sampled files match | The files have not moved there |

A title that Tabularr still lists at *New Location* but that holds no files there, as one left behind when the library moved away before, does not refuse the move when a title of the library moves to its folder. That title joins the one that moves there, with its history, and its [Title History](../tasks/title-history.md) says why, so *Split Apart* can take the two apart again. A title there that holds files, or a library path there, still refuses the move.

## What overrides it

<!-- task:overrides f728f9a2 -->

No setting overrides the checks, and it has no schedule.

## Pitfalls and quirks

### Tabularr's own folders are refused

A new location that contains Tabularr's data folder or program folder, or sits inside them, is refused, because a library there would let a file task change what Tabularr runs. Those folders are refused under any other name too, such as a share, a drive letter, or a link.

### Tabularr warns about the old path until the move

Between moving the files and running the task, each start of Tabularr warns "Library path does not exist". That is expected, and scans skip that path rather than mark its files missing.

### The .plexmatch files of a whole library moved by hand

Run it right after you move a library's folder by hand, and before a scan or a .plexmatch task. Tabularr knows its [.plexmatch files](../metadata-tasks/write-plexmatch-files.md) by their folders. Where the old folder is gone, a file in the new one looks the same as a copy made while the old disk was away, so Tabularr takes it for someone else's. Until this runs, *Write .plexmatch Files* leaves those series, *Remove .plexmatch Files* leaves their files, and Plex keeps showing the numbers the files give. This task moves Tabularr's record of each file with the paths, and the files are Tabularr's again.

### A new path can change the rules for names

The preview warns, but does not refuse, about:

- names that differ only in letter case, when the new filesystem ignores case
- paths of 260 characters or more
- names Windows reserves

## Examples

A music library of one file moves from `/media/Music` to `/media/moved/Music`. The first run starts before the files are moved, and the second after.

| Run | Closing line |
|---|---|
| Before the files moved | `/media/moved/Music` does not open as a folder. The folder does not exist. The deepest part of that path that does exist is `/media`, so everything below that is missing. That is usually a drive or network share that is not mounted here. |
| After the files moved | The location is now `/media/moved/Music` instead of `/media/Music`. 1 stored path changed. |
