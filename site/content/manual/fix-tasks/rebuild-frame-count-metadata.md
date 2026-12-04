---
title: Rebuild Frame Count Metadata
description: Rebuild Frame Count Metadata remuxes MKV files in which MediaInfo finds no frame count, so the file records how many frames it holds.
order: 16
covers:
  - task:229f8faa
  - src/Tasks/User/Fix/RebuildFrameCountMetadata.php
help:
  - task:229f8faa
---

## When to use it

Reach for it when MediaInfo shows no frame count for an MKV, or a tool that reads the frame count, such as an encoder showing its progress, cannot tell how far through a file it is.

## What it does

mkvmerge writes statistics into each track of an MKV, the number of frames among them, and MediaInfo reads an MKV's frame count from them. A file written by a program that leaves them out, or edited after they were written, has none.

The task remuxes such a file with mkvmerge, which counts the frames and writes the statistics again. The picture, sound, and subtitles are copied as they are.

## How it works

<!-- task:summary 229f8faa -->

1. It skips a file that is not an MKV.
2. It reads the file's frame count from MediaInfo, from the library or from the file itself. A file that has one is left as it was.
3. mkvmerge remuxes the file into a new MKV.
4. It reads the new file with MediaInfo, which must now find a frame count, or the original stays.
5. With *Auto-accept Output* on, the new file takes the old one's place and the old one goes to the trash.

The task monitor reports "Rebuilt the frame count", with the count under it, such as "61,384 frames".

### Undo

With *Auto-accept Output* off, the new file waits in [Staged Files](/manual/tasks/staged-files), and *Reject* moves it to the trash.

Once installed, the old file is in [the trash](/manual/tasks/trash). Its [File History](/manual/tasks/file-history) shows the remux, and *Restore* on the old version puts it back.

## What it needs

<!-- task:needs 229f8faa -->

The check after the remux reads the new file with the MediaInfo program, so {setting:tools.mediainfo_path} has to work as well.

A run on a library or a folder looks in the library database for MKV files whose MediaInfo has no frame count. A video copied in since the last scan is found only by a run that reads the disk: one that names the file, one a trigger or an API call starts, or one with *File List Source* set to *Disk*. Such a run reads the file's MediaInfo itself.

## Options

<!-- task:options 229f8faa -->

## What it skips

<!-- task:skips 229f8faa -->

## What overrides it

<!-- task:overrides 229f8faa -->

Turn on *Ask Connections to Rescan* for the run, so Sonarr, Radarr, and the media servers read the new file.

## Pitfalls and quirks

### Few files need it

In a library muxed by mkvmerge, nearly every MKV has a frame count already, so a run on the whole library usually finds few files to fix.

### A file that still has no count fails

A file whose remux still gives MediaInfo no frame count, such as one with no video track, fails with "The output still has no frame count", and the original stays.

### A file can wait for its Detailed MediaInfo

This task looks for videos whose frame count is missing. A library scan that finds more than 100 new files reads them with a fast MediaInfo read, which can leave the frame count of a video empty that a detailed read fills, so this task checks each file before it acts on it. A file whose stored values a detailed read could change is left out, with a line that says why, until {task:344efb6d} has read it. A run that a trigger started reads the file in detail itself and then acts on it. A run you started that left files out this way offers *Read Detailed MediaInfo and Run Again* on the {page:Tasks} and in [the task monitor](/manual/tasks/task-monitor), which reads those files in detail and runs the task on them again. A file whose fast read stored a frame count never waits. The page of {task:344efb6d} has the whole rule.

## Examples

An MKV that a program without track statistics wrote.

```text title="Before"
Movie (2010).mkv
Frame count  (none)
```

```text title="After"
Rebuilt the frame count
61,384 frames

Movie (2010).mkv
Frame count  61384
```
