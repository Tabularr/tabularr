---
title: Convert Dolby Vision Profile 7 to 8.1
description: Convert Dolby Vision Profile 7 to 8.1 rewrites the Dolby Vision of a UHD Blu-ray copy as profile 8.1, which most players play as Dolby Vision, without encoding the picture again.
order: 4
covers:
  - task:56e572fc
  - src/Tasks/User/Convert/ConvertDolbyVisionProfile7To81.php
  - src/MediaProcessing/DolbyVision
help:
  - task:56e572fc
---

## When to use it

Use it when a film copied from a UHD Blu-ray plays as plain HDR10 on your television or streaming box, though the disc has Dolby Vision. Copies of a UHD Blu-ray carry Dolby Vision profile 7, which only a Blu-ray player and a few media players play as Dolby Vision. Most televisions, streaming boxes, and Plex, Jellyfin, and Emby players play profile 8.1.

<!-- fold What are the profiles of Dolby Vision? -->
Dolby Vision adds data to an HDR10 picture that tells the television how bright each scene is, so it can show the picture as the colorist meant on that screen. The profile says how the data travels. Profile 7, from UHD Blu-ray, carries the HDR10 picture as a base layer, a second picture called the enhancement layer, and the data itself. Profile 8.1 carries the HDR10 picture and the data, with no second picture, which is how streaming services send Dolby Vision. A player that cannot read profile 7 shows its HDR10 base layer and leaves the Dolby Vision data out.
<!-- /fold -->

## What it does

Each video with Dolby Vision profile 7 is written again as profile 8.1 with the same picture, frame for frame. The Dolby Vision data is rewritten for profile 8.1, and the enhancement layer is left out, because profile 8.1 has no place for it.

The enhancement layer is one of two kinds:

- A minimal enhancement layer holds no picture a player shows, so leaving it out changes nothing on screen.
- A full enhancement layer holds a residual picture that a player able to read it adds to the base layer, for detail beyond what the 10-bit base layer holds. Leaving it out leaves the base layer's picture with the Dolby Vision data, which is the picture a player that cannot read profile 7 shows already.

## How it works

<!-- task:summary 56e572fc -->

1. It finds the files to convert. By default it asks the library for every video MediaInfo reads as Dolby Vision profile 7, so the files must have been scanned.
2. It reads the Dolby Vision data of the first frames with dovi_tool, which says whether the enhancement layer is full or minimal. With *Files with a Full Enhancement Layer* at *Skip Them*, a file with a full one is skipped here.
3. It copies the video track out of the file:
   - From an MKV, mkvextract copies the video and the time of each frame.
   - From an MP4, M4V, or MOV, FFmpeg copies the video into an MKV of its own first, and mkvextract copies the video and the frame times from that.
4. dovi_tool rewrites the Dolby Vision data for profile 8.1 and leaves the enhancement layer out. A profile 7 file whose enhancement layer is a video track of its own has its data read from that track and put into the base layer's video.
5. dovi_tool reads the rewritten data again, and the task refuses the result unless it is profile 8 with data for every frame that had it before.
6. The new file is written in the `.tmp` folder beside the source:
   - An MKV is written by mkvmerge, with the new video at the place of the old one and every other track, the chapters, the tags, and the attachments of the source.
   - An MP4, M4V, or MOV is written by FFmpeg, with the new video and every other stream and the chapters of the source.
7. MediaInfo reads the new file, and the task refuses it unless it reads Dolby Vision profile 8.1 on an HDR10 base layer with no enhancement layer, and the same number of frames as the source.
8. The new file takes the source's place, and the source goes to the trash. At *Always Wait*, the new file waits in *Staged Files*. At *Wait When Unsure*, this task's default, a file that had a full enhancement layer waits in *Staged Files*, and its row says so.

The task monitor reports each file as "Converted Dolby Vision profile 7 with a minimal enhancement layer to profile 8.1", or with a full enhancement layer.

### Undo

At *Always Wait*, and for a file with a full enhancement layer at *Wait When Unsure*, nothing in the library changes until you accept. The new file waits in [Staged Files](/manual/tasks/staged-files), and *Reject* moves it to the trash.

Once the new file is installed, the source is in [the trash](/manual/tasks/trash), enhancement layer and all. Its [File History](/manual/tasks/file-history) shows the change, and *Restore* on the old version puts the source back and moves the new file to the trash.

## What it needs

<!-- task:needs 56e572fc -->

dovi_tool is not part of any system's package manager, so Tabularr installs it: open the **Media Tools** page of **Settings**, and select **Install** in the dovi_tool row. The container image carries it already. A run on a library or a folder looks in the library database, so a video copied in since the last scan is found only by a run that reads the disk: one that names the file, one a trigger or an API call starts, or one with *File List Source* set to *Disk*.

## Options

<!-- task:options 56e572fc -->

### Files with a Full Enhancement Layer

*Convert Them*, the default, converts every profile 7 file, because that is what the task's name says, and the detail a full enhancement layer adds is the one thing the conversion gives up. *Wait When Unsure* in *Finished Output*, which this task takes by default, holds each such file in *Staged Files* until you accept it. *Skip Them* leaves every file with a full enhancement layer as it is, for a library you also play on a player that reads it.

## What it skips

<!-- task:skips 56e572fc -->

A transport stream, such as a TS or M2TS file, is not converted. The tools write the Dolby Vision configuration of a transport stream in a way MediaInfo does not read, so the library does not list such a file as Dolby Vision in the first place.

## What overrides it

<!-- task:overrides 56e572fc -->

The task's own *Finished Output* is *Wait When Unsure*, where most tasks take the setting's, so a run converts a file with a minimal enhancement layer at once and holds one with a full enhancement layer for you to accept. With {setting:tasks.default_finished_output} at *Always Wait*, every file waits.

## Pitfalls and quirks

### The file name still says what it held

The task changes the video inside the file and not its name, so a name that says "DV" or "Dolby Vision" stays right, and a name that says "FEL" no longer is. The rename tasks name a file from its MediaInfo again.

### The working copies need room beside the file

The task writes the video and the new file in the `.tmp` folder beside the source while it works, which takes about twice the size of the video until the new file takes the source's place.

### Sonarr and Radarr see a changed file

The new file has the same name, but its contents changed. Turn on *Ask Connections to Rescan* for the run, or Sonarr and Radarr show the old details until their own next scan.

## Examples

A run on one film copied from a UHD Blu-ray, whose enhancement layer is minimal.

```text title="Before"
Film (2019).mkv    Video HEVC, Dolby Vision profile 7, BL+EL+RPU, Blu-ray / HDR10
```

```text title="After"
Converted Dolby Vision profile 7 with a minimal enhancement layer to profile 8.1

Film (2019).mkv    Video HEVC, Dolby Vision profile 8.1, BL+RPU, HDR10
Trash:  Film (2019).mkv
```
