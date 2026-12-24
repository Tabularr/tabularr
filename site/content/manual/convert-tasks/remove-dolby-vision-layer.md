---
title: Remove Dolby Vision Layer
description: Remove Dolby Vision Layer takes the Dolby Vision data out of a video and keeps its HDR10, HLG, or SDR picture, for players that show Dolby Vision badly, without encoding the picture again.
order: 5
covers:
  - task:8b800b18
  - src/Tasks/User/Convert/RemoveDolbyVisionLayer.php
  - src/MediaProcessing/DolbyVision
help:
  - task:8b800b18
---

## When to use it

Use it when a player shows a Dolby Vision video too dark, with a purple or green tint, or not at all, and plays the same film well in HDR10. Some televisions, projectors, and players claim Dolby Vision and show it badly, and without the Dolby Vision data they show the HDR10 picture under it, which is often better.

<!-- fold What is under the Dolby Vision data? -->
Most Dolby Vision video is an ordinary picture with Dolby Vision data added, which tells a television how bright each scene is. The picture under it is HDR10 in a film from a UHD Blu-ray or a streaming service, HLG in a video from a phone such as an iPhone, and sometimes SDR. A player that cannot read the data shows that picture. Profile 5, which some streaming services use, is the exception: its picture is in a color space only a Dolby Vision player decodes, so it has no picture of its own to keep.
<!-- /fold -->

## What it does

Each video with Dolby Vision is written again without the Dolby Vision data, with the same picture, frame for frame. A player then shows the HDR10, HLG, or SDR picture the video had under the data.

A profile 7 video, copied from a UHD Blu-ray, also loses its enhancement layer, which is part of the Dolby Vision data. A file whose video has no picture under the Dolby Vision data, such as profile 5, is left as it is, because without the data its colors are wrong.

## How it works

<!-- task:summary 8b800b18 -->

1. It finds the files. By default it asks the library for every video MediaInfo reads as Dolby Vision, so the files must have been scanned.
2. It reads which profile the video has and what picture lies under it, from the library's MediaInfo, or from the file when no scan has read it. A video with no HDR10, HLG, or SDR picture under it is skipped.
3. FFmpeg takes the Dolby Vision data out of the video and copies everything else:
   - From the HEVC video of an MKV, FFmpeg copies the video without the data, and mkvmerge writes a new MKV with it at the place of the old video, the time of each frame, and every other track, the chapters, the tags, and the attachments of the source. A profile 7 file whose enhancement layer is a video track of its own is written again without that track.
   - From an MP4, M4V, or MOV, FFmpeg writes the new file in one pass, with every stream and the chapters of the source.
   - From AV1 video, FFmpeg's own Dolby Vision filter takes the data out, because AV1 keeps it beside the HDR10 details, which must stay.

   The new file goes to the `.tmp` folder beside the source.
4. MediaInfo reads the new file, and the task refuses it unless it reads no Dolby Vision, and the video has the source's format, transfer, and number of frames.
5. The new file takes the source's place, and the source goes to the trash. At *Always Wait*, the new file waits in *Staged Files*. At *Wait When Unsure*, this task's default, a file that had a profile 7 enhancement layer waits in *Staged Files*, and its row says so.

The task monitor reports each file as "Removed Dolby Vision profile 8.1 and kept the HDR10 picture", with the file's own profile and picture.

### Undo

At *Always Wait*, and for a profile 7 file at *Wait When Unsure*, nothing in the library changes until you accept. The new file waits in [Staged Files](/manual/tasks/staged-files), and *Reject* moves it to the trash.

Once the new file is installed, the source is in [the trash](/manual/tasks/trash) with its Dolby Vision data. Its [File History](/manual/tasks/file-history) shows the change, and *Restore* on the old version puts the source back and moves the new file to the trash.

## What it needs

<!-- task:needs 8b800b18 -->

The task needs no dovi_tool. FFmpeg 7.1 or later is needed for AV1 video only, and the FFmpeg of some Linux distributions, such as Ubuntu 24.04, is older. A run on a library or a folder looks in the library database, so a video copied in since the last scan is found only by a run that reads the disk: one that names the file, one a trigger or an API call starts, or one with *File List Source* set to *Disk*.

## Options

<!-- task:options 8b800b18 -->

The task has no options of its own.

## What it skips

<!-- task:skips 8b800b18 -->

A transport stream, such as a TS or M2TS file, is not changed. The tools write the Dolby Vision configuration of a transport stream in a way MediaInfo does not read, so the library does not list such a file as Dolby Vision in the first place.

## What overrides it

<!-- task:overrides 8b800b18 -->

The task's own *Finished Output* is *Wait When Unsure*, where most tasks take the setting's, so a run installs most files at once and holds a profile 7 file, whose enhancement layer it drops, for you to accept. With {setting:tasks.default_finished_output} at *Always Wait*, every file waits.

## Pitfalls and quirks

### A profile 7 file is better converted than stripped

A player that cannot play profile 7 often plays profile 8.1. {task:56e572fc} keeps the Dolby Vision data and drops only the enhancement layer, so try it before this task on a copy of a UHD Blu-ray.

### The file name still says Dolby Vision

The task changes the video inside the file and not its name, so a name that says "DV" or "Dolby Vision" no longer fits. The rename tasks name a file from its MediaInfo again.

### Sonarr and Radarr see a changed file

The new file has the same name, but its contents changed. Turn on *Ask Connections to Rescan* for the run, or Sonarr and Radarr show the old details until their own next scan.

## Examples

A run on a film with Dolby Vision profile 8.1 and on a series episode with profile 5.

```text title="Before"
Film (2021).mkv              Video HEVC, Dolby Vision profile 8.1, HDR10
Show - S01E01 - Pilot.mp4    Video HEVC, Dolby Vision profile 5
```

```text title="After"
Removed Dolby Vision profile 8.1 and kept the HDR10 picture
Skipped   Dolby Vision profile 5 has no HDR10, HLG, or SDR picture under it, so its colors are wrong without the Dolby Vision data

Film (2021).mkv              Video HEVC, HDR10
Show - S01E01 - Pilot.mp4    unchanged
Trash:  Film (2021).mkv
```
