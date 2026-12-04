---
title: Get Latest from NFO Files
description: Get Latest from NFO Files reads every NFO file again in the library paths that read them.
order: 47
covers:
  - task:7c1de84a
  - src/Tasks/System/LibraryScanSystemTask.php
  - src/Nfo/Scan
help:
  - task:7c1de84a
---

## When to use it

Use it after another program rewrote many NFO files, or when a file you edited was not picked up. A scan already reads NFO files that are new or whose size or modified time changed. [How the scan tasks work](/manual/system-tasks/scan-tasks) covers what it shares with the other scans.

## What it does

It reads all the NFO files in the library paths the run covers that have *Read NFO Files* on, whether or not they changed.

![The task monitor of a finished run of Get Latest from NFO Files](shot:monitor-nfo "A run over one path that read its 88 NFO files, then chose the values of each title again.")

## How it works

<!-- task:summary 7c1de84a -->

1. It goes through the folders the run covers, looking only for NFO files.
2. It reads each one that sits where it describes a title, a season, an episode, or an artist, as [NFO files](/manual/settings/libraries#nfo-files) lists.
3. It stores what each file says now, in place of what it said before. A file that is gone is left for the next scan.
4. For each title whose files changed, it chooses the values again, in the order of [Metadata Priority](/manual/settings/metadata#metadata-priority).

### Undo

It changes no file, so there is nothing to undo. It only updates Tabularr's own record, which the next scan keeps up to date.

## What it needs

<!-- task:needs 7c1de84a -->

It needs a library path with *Read NFO Files* checked under *Metadata* in its dialog on {page:Settings.Libraries}. The videos and albums have to be in the library already, so scan first for new ones.

## Options

<!-- task:options 7c1de84a -->

### Include All Libraries and Libraries to Cover

A run that names folders reads those folders. With none named, *Include All Libraries* covers every library, and *Libraries to Cover* covers the libraries it lists by ID. *Run Task* asks for folders, so these two matter only to a schedule, a script, and the scan buttons, which set them for you. A run with no folders and neither option set does not start.

### Worker Memory Limit

The scan's process stops when it reaches this much memory, and it can never use more than the machine has free. Raise it only when a scan of a large library ends with a memory error.

## What it skips

<!-- task:skips 7c1de84a -->

It skips a library path with *Read NFO Files* off, an NFO file that is not named after a video and does not describe its folder, and any file larger than 1 MB.

## What overrides it

<!-- task:overrides 7c1de84a -->

It has no schedule of its own, and you can add one on {page:Settings.Schedules}.

## Pitfalls and quirks

### A name in capitals is not read

`Movie.nfo` and `TVSHOW.NFO` are passed over. Plex and Kodi read these names only in lower case, and so does Tabularr.

### A file that breaks the rules of XML gives nothing

A file that is cut off, or whose tags are not closed, is ignored completely, and what it said before is dropped too. A lone `&` is fine. A file that contains a document type declaration is never read, because such a file can be crafted to do harm.

### Numbers that differ from the video's give nothing

An episode's NFO file says which season and episode it describes. When the video's name says a different one, the NFO file is left in place but not used.

## Examples

A run that covers no library path set to read NFO files ends at once, and so does one that finds none.

```text title="The closing line"
Completed: no NFO file was found in a library path that reads them.
```
