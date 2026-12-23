---
title: Fix IsStreamable
description: Fix IsStreamable remuxes video files whose index or track list sits at the end, so a player can start them before it has read the whole file.
order: 13
covers:
  - task:03f0ea67
  - src/Tasks/User/Fix/FixIsStreamable.php
help:
  - task:03f0ea67
---

## When to use it

Reach for it when a file takes long to start over the network, cannot be seeked until it has loaded, or MediaInfo shows *IsStreamable* as No.

## What it does

A video file carries parts a player needs before it can play. In an MP4 that is the index, which tells where each moment of the film lies. In an MKV it is the track list, which says what the file holds. When that part sits at the end of the file, a player streaming it over the network has to read to the end, or jump there, before it can play. Some players and browsers then wait, and some refuse.

The task remuxes the file in its own container, which writes that part at the start. The picture and sound are copied as they are.

## How it works

<!-- task:summary 03f0ea67 -->

By default the task looks in the library database for every file whose MediaInfo says it is not streamable, and a run on a folder looks only in that folder. A run that names files takes those instead, and checks each one's MediaInfo first, leaving a file that is already streamable as it was. For each file, the task then does this.

1. It remuxes the file in its own container: an MKV with mkvmerge, which writes the track list at the start, and any other file with FFmpeg, which moves an MP4's or a MOV's index to the start.
2. It reads the new file's MediaInfo, which must say the file is streamable, or the original stays.
3. Unless *Finished Output* is *Always Wait*, the new file takes the old one's place and the old one goes to the trash.

The task monitor reports "Moved the index to the start of the file", or "Moved the track list to the start of the file" for an MKV.

### Undo

With *Finished Output* at *Always Wait*, the new file waits in [Staged Files](/manual/tasks/staged-files), and *Reject* moves it to the trash.

Once installed, the old file is in [the trash](/manual/tasks/trash). Its [File History](/manual/tasks/file-history) shows the remux, and *Restore* on the old version puts it back.

## What it needs

<!-- task:needs 03f0ea67 -->

An MKV needs {setting:tools.mkvmerge_path}, and any other file needs {setting:tools.ffmpeg_path}. The check after the remux reads the new file with the MediaInfo program, so {setting:tools.mediainfo_path} has to work as well. A run on a library or a folder looks in the library database, so a video copied in since the last scan is found only by a run that reads the disk: one that names the file, one a trigger or an API call starts, or one with *File List Source* set to *Disk*.

## Options

<!-- task:options 03f0ea67 -->

## What it skips

<!-- task:skips 03f0ea67 -->

The default run takes only the files the library database lists as not streamable. So these reasons show only on a run that names its files or reads the disk, and the files a default run leaves out get no line.

## What overrides it

<!-- task:overrides 03f0ea67 -->

## Pitfalls and quirks

### An MKV's index stays at the end

mkvmerge writes an MKV's index after the film, and MediaInfo reports *IsStreamable* for an MKV by its track list alone. So an MKV whose index is at the end is already streamable and is left as it was, and an MKV the task remuxes still has its index at the end. Few MKV files have their track list anywhere but at the start.

### A TS, MPEG, AVI, FLV, or WMV is skipped
<!-- earlier name: A TS, MPEG, or WMV is skipped -->

MediaInfo reports no *IsStreamable* for an MPEG-TS, an MPEG program stream, an AVI, an FLV, or a WMV. A remux keeps the container, so the check after it could never pass. The default run leaves such files out. A run that names one skips it with "MediaInfo reports no IsStreamable for MPEG-TS", and the file is untouched. Use {task:e40c0c9c} to move such a file to a container a player can stream.

### A file the library has not read fails

A run that names a file, and a run that reads the disk, checks each file against the MediaInfo the library holds. A file no scan has read fails with "Could not read the MediaInfo". Scan its folder first.

## Examples

An MP4 whose index sits at the end of the file.

```text title="Before"
Movie (2010).mp4
IsStreamable  No
```

```text title="After"
Moved the index to the start of the file

Movie (2010).mp4
IsStreamable  Yes
```

A run on a folder that holds a TS recording and a WMV clip.

```text title="After"
Clip.ts    Skipped   MediaInfo reports no IsStreamable for MPEG-TS
Clip.wmv   Skipped   MediaInfo reports no IsStreamable for Windows Media
```
