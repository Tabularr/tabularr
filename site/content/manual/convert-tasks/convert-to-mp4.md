---
title: Convert to MP4
description: Convert to MP4 copies a video's tracks into an MP4 file without encoding the video or audio again, and turns its text subtitles into MP4 subtitles.
order: 2
covers:
  - task:e40c0c9c
  - src/Tasks/User/Convert/ConvertToMp4.php
  - src/Tasks/User/Convert/ConversionReport.php
  - src/MediaProcessing/Pipeline/Processors/FfmpegProcessor.php
  - src/MediaProcessing/Conversion/DurationToleranceValidator.php
help:
  - task:e40c0c9c
---

## When to use it

Reach for it when a device or a player you use plays MP4 and not Matroska, such as some smart TVs and phones. The video and audio are copied as they are, and only the subtitles change form.

## What it does

An MKV or AVI that a device refuses to open, or opens only through a media server that transcodes it, plays directly once it is an MP4 with the same video and audio.

The task rewrites each such file with FFmpeg as an MP4, puts the index at the start so playback can begin before the whole file is read, and turns SRT and ASS subtitles into the MP4 text format.

## How it works

<!-- task:summary e40c0c9c -->

1. It finds the files to convert. By default it asks the library for every video that is not already an MP4, so the files must have been scanned.
2. It reads the source's duration from the library's MediaInfo, or from the file when no scan has read it.
3. It sorts the subtitle tracks the same MediaInfo lists. SRT, ASS, SSA, and other text tracks can go into an MP4. WebVTT tracks and image-based subtitles, such as PGS from a Blu-ray or VobSub from a DVD, cannot.
4. When a track cannot go into an MP4, *Incompatible Subtitle Handling* decides. *Skip File* skips the file and names the tracks, and *Drop Tracks* converts it without them.
5. FFmpeg writes the new file:
   - It copies the video, audio, and data tracks and the chapters. The timecode a camera wrote into a MOV or an M4V reads the same in the MP4.
   - It marks H.265 video the way Apple asks for, `hvc1`, and Dolby Vision profile 5 as `dvh1`.
   - It writes each text subtitle as an MP4 text track.
   - It puts the index at the start of the file.

   The new file goes to the `.tmp` folder beside the source. If the source cannot be read to the end, as on a share that drops or a failing disk, it stays as it was.
6. It reads the new file's duration with MediaInfo and refuses it when the duration drifted further than *Output Duration Tolerance* allows.
7. Unless *Finished Output* is *Always Wait*, the MP4 takes the source's place under the `.mp4` extension, and the source goes to the trash. At *Always Wait*, the MP4 waits in *Staged Files*. At *Wait When Unsure*, an MP4 that leaves out a subtitle it cannot hold, or keeps the words of an ASS or SSA subtitle without its styling, waits in *Staged Files*, and its row says which subtitle and what it loses.

The task monitor reports each file as "Converted MKV to MP4", with the sizes before and after. A row in *Staged Files* shows both sizes itself, so the report there leaves out that sentence.

### Undo

With *Finished Output* at *Always Wait*, nothing in the library changes until you accept. The MP4 waits in [Staged Files](/manual/tasks/staged-files), and *Reject* moves it to the trash.

Once the MP4 is installed, the source is in [the trash](/manual/tasks/trash) under its old name and extension, with every track it had, the ones the MP4 left out included. Its [File History](/manual/tasks/file-history) shows the change, and *Restore* on the old version puts the source back and moves the MP4 to the trash.

## What it needs

<!-- task:needs e40c0c9c -->

MediaInfo is on the list because it reads each new file's duration, so the task does not start until {setting:tools.mediainfo_path} works. A run on a library or a folder looks in the library database, so a video copied in since the last scan is found only by a run that reads the disk: one that names the file, one a trigger or an API call starts, or one with *File List Source* set to *Disk*.

## Options

<!-- task:options e40c0c9c -->

### Incompatible Subtitle Handling

An MP4 holds text subtitles only. *Skip File*, the default, leaves a file with an image-based or WebVTT subtitle track unconverted, so no track is lost without your say. *Drop Tracks* converts it and leaves those tracks out, and the source in the trash still has them.

### Output Duration Tolerance and Minimum Output Duration Tolerance

The allowed drift is the larger of the two: 1% of the runtime, or 1 second on a short file. See {task:4c0462e8}, whose two options work the same.

## What it skips

<!-- task:skips e40c0c9c -->

A default run never reaches an MP4, because *Excluded Extensions* holds `mp4`. You see the task's own reason only when a run clears both extension lists.

## What overrides it

<!-- task:overrides e40c0c9c -->

To rebuild existing MP4 files on purpose, add `mp4` by name to *Required Extensions* and remove it from *Excluded Extensions*. `@video` does not count, though it holds `mp4`. {task:48523bc2} remuxes MP4 files without touching the extension lists. A schedule and a trigger refuse a preset with `mp4` in *Required Extensions*. Each run of a schedule would convert every MP4 file again, and Sonarr and Radarr call a trigger at the import, an upgrade, and a rename of the same video, so each call would convert that video again, and each conversion puts a whole copy of the file in the trash.

## Pitfalls and quirks

### ASS styling cannot be kept in an MP4

An MP4 text track holds text and timing only. The fonts, colors, placement, signs, and karaoke of an ASS or SSA track are dropped, and only the lines remain. That is a limit of MP4 itself. Keep the file as an MKV when the styling matters, as it does for most anime.

### Fonts and other attachments are left out

An MP4 holds no attachments, so the fonts an MKV carries for its ASS subtitles are not copied. The source in the trash keeps them.

### Sonarr and Radarr see a new file

The MP4 is a new file with a new extension. Turn on *Ask Connections to Rescan* for the run, or Sonarr and Radarr list the old file as missing until their own next scan. The MP4 keeps the quality, languages, release group, and edition that Sonarr or Radarr had for the old file, and its episode or movie, at *Install* and when you accept it in *Staged Files*.

## Examples

A run on one MKV with an SRT track and a PGS track, once with each choice of *Incompatible Subtitle Handling*.

```text title="Before"
Movie (2010).mkv    Video HEVC, Audio E-AC-3 English, Subtitles SRT English, Subtitles PGS English
```

```text title="After, with Skip File"
Skipped   MP4 cannot hold subtitle 2 (PGS). Set Incompatible Subtitle Handling to Drop Tracks to convert it without them

Movie (2010).mkv    unchanged
```

```text title="After, with Drop Tracks"
Converted MKV to MP4
6.80 GB to 6.79 GB, about the same size

Movie (2010).mp4    Video HEVC, Audio E-AC-3 English, Subtitles timed text English
Trash:  Movie (2010).mkv
```
