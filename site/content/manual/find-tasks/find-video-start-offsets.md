---
title: Find Video Start Offsets
description: Find Video Start Offsets reads when each video track starts from mkvmerge, and lists the files with a video track that starts at or after the Minimum Start Offset.
order: 27
covers:
  - task:2e9d5a3e
  - src/Tasks/User/Find/FindVideoStartOffsets.php
help:
  - task:2e9d5a3e
---

## When to use it

Use it when the picture is out of step with the sound from the first second, so the video opens on a black screen while the sound already plays, or a player shows the first frame frozen until the picture catches up. It reads where each video track starts from the container, so it does not have to decode the file.

## What it does

A track that starts late plays out of step with the others in a player that ignores the offset, and players differ in how they pad or cut it. A remux with mkvmerge keeps the offset, so play the file to judge it.

## How it works

<!-- task:summary 2e9d5a3e -->

1. It asks the library database for every video whose media information lists a video track starting at or after *Minimum Start Offset*, or a video track whose start is not recorded. A video no scan has read yet is missed, unless the run reads the disk: a run a trigger starts, or one with *File List Source* set to *Disk*.
2. mkvmerge reads the file's tracks and the first timestamp of each one.
3. A track counts when it starts after 0 ms and at or after *Minimum Start Offset*.
4. A file with such a track is listed as *Offset*, with each such track and its start under *Start offsets*.
5. Any other file is listed as *No offset*.

### Undo

It changes no file, so there is nothing to undo.

## What it needs

<!-- task:needs 2e9d5a3e -->

mkvmerge reads the timestamps. Tabularr keeps each file's reading, so a file read before and unchanged since needs no mkvmerge. Without a working {setting:tools.mkvmerge_path}, *Run Task* says so on the task, and the task still starts, and a file that needs mkvmerge is skipped with a reason that names it, such as "mkvmerge is not installed, or not on this machine's PATH". A run in which every file needs mkvmerge stops before its first file and says so. A file mkvmerge cannot read fails with "Could not read the track timestamps". A run that reads the library database also needs the media information a library scan stores.

## Options

<!-- task:options 2e9d5a3e -->

### Minimum Start Offset

The default 100 ms passes over the small offsets muxing leaves behind. Set it to 0 to list any video that starts after 0 ms.

## What it skips

<!-- task:skips 2e9d5a3e -->

## What overrides it

<!-- task:overrides 2e9d5a3e -->

## Pitfalls and quirks

### A missing start reads as 0 ms

When mkvmerge gives no first timestamp for a track, the task counts it as starting at 0 ms, so the file reads as having no offset.

### The result column comes from another reading

The delay column in the results comes from the media information, while the task decides with mkvmerge's reading, so the two can disagree for a file.

### A run finds only scanned videos

By default the task finds its videos in the library, so a video copied into a folder since its last scan is missed. Scan the folder first, name the file when you start the run, or set *File List Source* to *Disk* under *Advanced* on the *Run Options* tab. A run a trigger starts reads the disk anyway.

## Examples

At the default *Minimum Start Offset* of 100 ms.

| File | Result | Its line in the task monitor |
|---|---|---|
| `Movie (2010).mkv` | *Offset* | The video starts at 1500 ms, at or over the minimum of 100 ms |
| `Other (2011).mkv` | *No offset* | The video starts at 0 ms, under the minimum of 100 ms |

With *Minimum Start Offset* at 100 ms, a track that starts just under it reads "The video starts at 42 ms, under the minimum of 100 ms".
