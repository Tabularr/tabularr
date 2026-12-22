---
title: Trim Embedded Subtitles to Video Duration
description: Trim Embedded Subtitles to Video Duration removes the subtitle cues inside an MKV that start after the video ends, and shortens the one that runs past the end, so a player's seek bar and end of play match the video.
order: 11
covers:
  - task:bc92b037
  - src/Tasks/User/Subtitles/TrimSubtitlesToVideoDuration.php
  - src/Tasks/User/Subtitles/SubtitleTrimReport.php
  - src/MediaProcessing/Subtitles/Trimming
help:
  - task:bc92b037
---

## When to use it

Reach for it when a video's player shows a longer running time than the episode, keeps playing a black screen after the end, or jumps when you seek near the end, because a subtitle track runs past the picture. It trims the text subtitle tracks inside an MKV to the video's own duration.

## What it does

A subtitle track made for a longer cut of an episode, such as one with a preview after the credits, can hold cues after the video's last frame. A Matroska file's duration is the longest of its tracks, so the player reports the subtitle's end as the video's, and plays on with no picture. Some players also seek wrongly in such a file.

The task drops every cue that starts at or after the video's end, and ends the one that spans it at the end. Every other cue stays as it was.

## How it works

<!-- task:summary bc92b037 -->

1. It looks in the library database for videos with a subtitle track in a language of *Track Languages to Trim* and a format of *Subtitle Formats to Trim*, and the run's file filters narrow that list. A video the scan has not read yet is missed, unless the run reads the disk: a run a trigger or an API call starts, or one with *File List Source* set to *Disk*.
2. It reads the video's tracks with mkvmerge, and keeps the subtitle tracks the *Tracks* options select. A file that is not an MKV is skipped.
3. Of those, it keeps each track in a language of *Track Languages to Trim* and a format of *Subtitle Formats to Trim*, English and Middle English SRT and ASS by default.
4. It reads the video's duration from mkvmerge: the video track's own duration where mkvmerge reports one, or else the file's.
5. It extracts each track, drops the cues that start at or after that duration, and ends a cue that runs past it at the duration.
6. It writes every changed track back in one pass, each in its own position with its own name, language, and flags. When no track runs past the video's end, the video is not rewritten.
7. It keeps the original video and installs the new one in its place, or holds it in *Staged Files*.

The task monitor's line says "Trimmed 1 subtitle to 22:00", with a *Trimmed* tag for each changed track and a *Within video duration* tag for each track that already ended in time.

### Undo

With *Finished Output* at *Always Wait*, the new video waits in [Staged Files](/manual/tasks/staged-files), and the original stays in place and in use. *Accept* installs it, and *Reject* moves it to the trash.

Unless *Finished Output* is *Always Wait*, the original video moves to [the trash](/manual/tasks/trash) and the new one takes its path. [File History](/manual/tasks/file-history) records the new video as the next version, and *Restore* there, or *Restore Original* in the run's task monitor, puts the original back while the trash keeps it.

## What it needs

<!-- task:needs bc92b037 -->

It needs the media information a library scan reads to find the video, and mkvmerge and mkvextract. It works on MKV files only, because mkvmerge writes the tracks back and writes Matroska only.

## Options

<!-- task:options bc92b037 -->

### Track Languages to Trim and Subtitle Formats to Trim

Together they choose the tracks the task reads, English SRT and ASS by default. Some releases tag English tracks `enm`, the code for Middle English, which `en` does not cover, so the default lists `enm` on its own. A track outside them stays as it is even when it runs past the end, so add its language to trim it. An image format, such as PGS, has no timing lines to trim, and the task never reads one.

## What it skips

<!-- task:skips bc92b037 -->

A MOV video with a track in a language that QuickTime's own list of languages does not hold, such as Filipino, is skipped with that reason in a dry run and in a real run, because the rewritten video would lose the language. Run {task:4c0462e8} on it first.

A video left with a reason keeps every track as it was, and the details name each track under its own reason.

## What overrides it

<!-- task:overrides bc92b037 -->

## Pitfalls and quirks

### The video track's duration decides

The task trims to the video track's duration, not to the end of the audio. A file whose audio runs a second past its picture keeps no subtitle cue in that second.

### Other tracks can still run long

The task changes subtitle tracks only. A file whose audio track runs past the picture still reports the longer duration after the trim.

### The whole video is written again

Changing one track means writing the whole video: the task needs room for a second copy, and the original then takes the same room in the trash.

## Examples

### A preview after the credits

`Show - S01E01.mkv` has a picture of 22:00, and its English SRT track ends with:

```srt
411
00:21:58,000 --> 00:22:03,000
Thanks for watching.

412
00:22:05,000 --> 00:22:08,000
Next time on the show...
```

becomes

```srt
411
00:21:58,000 --> 00:22:00,000
Thanks for watching.
```

Cue 412 starts after the end and is dropped, and cue 411 ends at the video's end. The task monitor's line says "Trimmed 1 subtitle to 22:00".
