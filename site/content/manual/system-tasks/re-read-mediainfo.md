---
title: Re-read MediaInfo
description: Re-read MediaInfo reads the tracks of every file in the folders you name again, and replaces what Tabularr holds about them. It is rarely needed.
order: 28
covers:
  - task:3dd385ff
  - src/Tasks/System/RereadMediaInfoSystemTask.php
help:
  - task:3dd385ff
---

## When to use it

You rarely need it. Use it when a file's tracks in the library look wrong, or after upgrading MediaInfo. A scan already reads every new file and every file that changed, so this task fixes what a scan cannot notice.

## What it does

A scan recognizes each file by its size, its modified time, and a checksum of the file's first and last part, and reads the file again when one of them changed. It works out that checksum only when the size or the time differs, or for a file it could not read before. So a file changed in a way its size and time do not show, or one marked unreadable, keeps its stored tracks until something reads it again.

## How it works

<!-- task:summary 3dd385ff -->

1. It takes the folders the run names.
2. It runs MediaInfo on every file under them that is still on disk, and replaces the stored tracks. The run's progress moves as files are read, and every 10 seconds the run's log says how many it has checked.
3. It clears the unreadable mark of a file that can be read now.

### Undo

It changes no media file, so there is nothing to undo. The tracks it overwrites are only Tabularr's copy of what the file says.

## What it needs

<!-- task:needs 3dd385ff -->

It refuses to start, from Tabularr, the API, or the command line, when MediaInfo is not installed. It does not find new files, so run a scan first. Start it from *Run Task*, or from *Advanced* in a library path's menu on {page:Settings.Libraries}, which asks before it starts.

## Options

<!-- task:options 3dd385ff -->

### Folders to Re-read

The folders to read. *Run Task* fills it from the folders you check, and a run without any does not start.

## What it skips

<!-- task:skips 3dd385ff -->

Only files under the named folders that are still on disk are read. A missing file is passed over.

## What overrides it

<!-- task:overrides 3dd385ff -->

Every run already reads every file again. It has no schedule, and it takes longer the larger the folder is.

## Pitfalls and quirks

### A file it cannot read fails alone

A file MediaInfo cannot open counts as failed, and the run carries on and ends with errors rather than stopping, so the other files are still read.

## Examples

Each row is a run and the line it ends with.

| Run | Closing line |
|---|---|
| A folder of two files | Completed: 2 checked, 2 changed of 2. |
| No folder | Does not start, and says "This task needs a path. Add one under Target Paths." |
| MediaInfo not installed | Does not start, and says "Re-read MediaInfo cannot run: MediaInfo is not installed, or not on this machine's PATH" |
