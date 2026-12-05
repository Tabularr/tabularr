---
title: Re-read Release Facts
description: Re-read Release Facts reads the source, the resolution, and the release group from the names of your files again, for each file where one of them is missing or was read by an older version of Tabularr.
order: 29
covers:
  - task:05b7ea32
  - src/Tasks/System/RereadReleaseFactsSystemTask.php
help:
  - task:05b7ea32
---

## When to use it

Use it when the source, resolution, or release group columns are blank for files whose names include them. A scan fills these in for new files, so this task is for files the library already has.

## What it does

Release facts are read from the file name when a file is first added. A name that an older version of Tabularr read keeps the older answer until something reads it again.

A rename does not lose the facts the new name leaves out. A file once named `Show.S01E04.1080p.WEB-DL-GROUP.mkv` still has its group after it becomes `Show - S01E04 - Pilot.mkv`, and this task keeps it.

## How it works

<!-- task:summary 05b7ea32 -->

1. It counts the files on disk that have no facts, or facts read by an older version of Tabularr.
2. A file with no facts gets whatever its name gives.
3. A file whose facts an older version read gets what is missing, and a value that version got wrong is corrected. For example, older versions took an episode title after tags, as in `[HDTV-1080p] - Reunion`, for the release group, and read no group from a name ending in `-x265-GROUP`.
4. Any other fact stays, even if the name lacks it, because it may have come through a rename.

### Undo

It changes no file, so there is nothing to undo.

## What it needs

<!-- task:needs 05b7ea32 -->

It needs only the library. It reads nothing but names, so no tool and no connection is involved.

## Options

<!-- task:options 05b7ea32 -->

Its one option is the time limit. A run stopped by the limit keeps what it wrote, and the next run carries on.

## What it skips

<!-- task:skips 05b7ea32 -->

A file whose facts this version of Tabularr already read is skipped. A file whose facts you changed in *Release Info* is never touched.

## What overrides it

<!-- task:overrides 05b7ea32 -->

It has no schedule.

## Pitfalls and quirks

### It reads the name, not the file

A file wrongly named `1080p` reads as 1080p here. The resolution column from MediaInfo is the one that reflects the file itself.

### It keeps a fact it is unsure of

A wrong value an older version read and a value that came through a rename can look alike. Tabularr tells them apart by the file's earlier names. Where those are not all known, such as after a purge of removed files, the value stays. Correct it in *Release Info*.

### A music file has no release facts

A music file's name is the name of its track, so nothing is read from it.

## Examples

Right after a scan has read every name, nothing is left to update, so the task ends with this line.

```text title="Closing line"
Release facts updated for 0 files.
```
