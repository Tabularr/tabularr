---
title: Get Latest from NFO Files
description: Get Latest from NFO Files reads every NFO file again in the library paths that read them.
order: 10
covers:
  - task:7c1de84a
  - src/Tasks/System/LibraryScanSystemTask.php
  - src/Nfo/Scan
help:
  - task:7c1de84a
---

## When to use it

Use it after another program rewrote many NFO files, or when a file you edited was not picked up. A scan already reads NFO files that are new or whose size or modified time changed. [How the scan tasks work](scan-tasks.md) covers what it shares with the other scans.

## What it does

It reads all the NFO files in the library paths the run covers that have *Read NFO Files* on, whether or not they changed.

![The task monitor of a finished run of Get Latest from NFO Files](shot:monitor-nfo "A run over one path that read its 88 NFO files, then chose the values of each title again.")

## How it works

<!-- task:summary 7c1de84a -->

1. It goes through the folders the run covers, looking only for NFO files.
2. It reads each one that sits where it describes a title, a season, an episode, or an artist, as [NFO files](../settings/libraries.md#nfo-files) lists.
3. It stores what each file says now, in place of what it said before. A file that is gone is left for the next scan.
4. For each title whose files changed, it chooses the values again, in the order of [Metadata Priority](../settings/metadata.md#metadata-priority).

### Undo

It changes no file, so there is nothing to undo. It only updates Tabularr's own record, which the next scan keeps up to date.

## What it needs

<!-- task:needs 7c1de84a -->

It needs a library path with *Read NFO Files* checked under *Metadata* in its dialog on {page:Settings.Libraries}. The videos and albums have to be in the library already, so scan first for new ones.

## Options
<!-- earlier name: Include All Libraries and Libraries to Cover -->
<!-- earlier name: Worker Memory Limit -->

<!-- task:options 7c1de84a -->

*Include All Libraries*, *Libraries to Cover*, and *Worker Memory Limit* work as they do in every scan, which [Options every scan shares](scan-tasks.md#options-every-scan-shares) describes.

## What it skips

<!-- task:skips 7c1de84a -->

It skips a library path with *Read NFO Files* off, an NFO file that is not named after a video and does not describe its folder, and any file larger than 1 MB.

## What overrides it

<!-- task:overrides 7c1de84a -->

It has no schedule of its own, and you can add one on {page:Settings.Schedules}.

## Pitfalls and quirks

### A name in capitals is not read

`Movie.nfo` and `TVSHOW.NFO` are passed over. Plex and Kodi read `movie.nfo` and `tvshow.nfo` only in lower case, and so does Tabularr, so rename such a file to small letters to have it read.

### A file that breaks the rules of XML gives nothing

A file that is cut off, or whose tags are not closed, is ignored completely, and what it said before is dropped too. A lone `&` is fine. A file that contains a document type declaration is never read, because such a file can be crafted to do harm.

### Numbers that differ from the video's give nothing

An episode's NFO file says which season and episode it describes. When the video's name says a different one, the NFO file is left in place but not used. The NFO file of a video that holds several episodes describes each of them, and when only one of them is wrong, the others are still used.

## Examples

A run that covers no library path set to read NFO files ends at once, and so does one that finds none.

```text title="The closing line"
No NFO file was found in a library path that reads them.
```
