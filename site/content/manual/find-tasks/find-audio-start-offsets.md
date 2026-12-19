---
title: Find Audio Start Offsets
description: Find Audio Start Offsets reads when each audio track starts from mkvmerge, and lists the files with an audio track that starts at or after the Minimum Start Offset.
order: 17
covers:
  - task:3fbf06e9
  - src/Tasks/User/Find/FindAudioStartOffsets.php
help:
  - task:3fbf06e9
---

## When to use it

Use it when the sound is out of step with the picture from the first second, so voices come before or after the lips move through the whole video, or the video opens in silence while the picture plays. It reads where each audio track starts from the container, so it does not have to decode the file.

## What it does

A track that starts late plays out of step with the others in a player that ignores the offset, and some players pad or cut it differently. {task:0add3a7e} moves such a track back to the start.

## How it works

<!-- task:summary 3fbf06e9 -->

1. It asks the library database for every file whose media information lists an audio track starting at or after *Minimum Start Offset*, and every video with an audio track whose start is not recorded. A file no scan has read yet is missed, unless the run reads the disk: a run a trigger starts, or one with *File List Source* set to *Disk*.
2. mkvmerge reads the file's tracks and the first timestamp of each one.
3. A track counts when it starts after 0 ms and at or after *Minimum Start Offset*.
4. A file with such a track is listed as *Offset*, with each such track and its start under *Start offsets*.
5. Any other file is listed as *No offset*.

### Undo

It changes no file, so there is nothing to undo.

## What it needs

<!-- task:needs 3fbf06e9 -->

mkvmerge reads the timestamps. Tabularr keeps each file's reading, so a file read before and unchanged since needs no mkvmerge. Without a working {setting:tools.mkvmerge_path}, *Run Task* says so on the task, and the task still starts, and a file that needs mkvmerge is skipped with a reason that names it, such as "mkvmerge is not installed, or not on this machine's PATH". A run in which every file needs mkvmerge stops before its first file and says so. A file mkvmerge cannot read fails with "Could not read the track timestamps". A run that reads the library database also needs the media information a library scan stores.

## Options

<!-- task:options 3fbf06e9 -->

### Minimum Start Offset

At the default 0, any audio track that starts after 0 ms is listed.

## What it skips

<!-- task:skips 3fbf06e9 -->

## What overrides it

<!-- task:overrides 3fbf06e9 -->

## Pitfalls and quirks

### A missing start reads as 0 ms

When mkvmerge gives no first timestamp for a track, the task counts it as starting at 0 ms, so the file reads as having no offset.

### The result column comes from another reading

The delay column in the results comes from the media information, while the task decides with mkvmerge's reading, so the two can disagree for a file.

### A run finds only scanned files

By default the task finds its files in the library, so a file copied into a folder since its last scan is missed. Scan the folder first, name the file when you start the run, or set *File List Source* to *Disk* under *Advanced* on the *Run Options* tab. A run a trigger starts reads the disk anyway.

## Examples

At the default *Minimum Start Offset* of 0 ms.

| File | Result | Its line in the task monitor |
|---|---|---|
| `Movie (2010).mkv` | *Offset* | Track 1 starts at 250 ms instead of 0 ms |
| `Other (2011).mkv` | *No offset* | Every audio track starts at 0 ms |

Track numbers are mkvmerge's and count from 0, so in a file with one video track the first audio track is Track 1. With *Minimum Start Offset* at 300 ms, the same movie reads "Track 1 starts at 250 ms, under the minimum of 300 ms" under *No offset*.
