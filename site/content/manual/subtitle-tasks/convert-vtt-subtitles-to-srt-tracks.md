---
title: Convert VTT Subtitles to SRT Tracks
description: Convert VTT Subtitles to SRT Tracks turns the WebVTT subtitle tracks inside an MKV or MP4 into SRT tracks in the same place, which every player reads.
order: 7
covers:
  - task:4f522198
  - src/Tasks/User/Subtitles/ConvertVttToSrt.php
moved_from:
  - /manual/subtitle-tasks/convert-embedded-vtt-to-srt
help:
  - task:4f522198
---

## When to use it

Reach for it when a video from a streaming source carries WebVTT subtitle tracks that a TV or player shows wrongly or not at all. It converts each VTT track to SRT in the same position, with its language, name, and flags. It works as {task:5ae46524} does, and that page explains the steps they share.

## What it does

A release taken from a streaming service often carries its subtitles as WebVTT tracks inside the MKV. Many players read SRT tracks and skip VTT ones, and some show VTT cue settings as text. An SRT track holds the same lines and timing, and plays everywhere. The converted track takes the VTT track's place, and {task:b8e4abd5} adds the SRT track beside the VTT track instead.

## How it works

<!-- task:summary 4f522198 -->

It runs the steps of [Convert ASS Subtitles to SRT Tracks](/manual/subtitle-tasks/convert-ass-subtitles-to-srt-tracks#how-it-works) with VTT in place of ASS. A run that reads the library database:

1. Finds every video whose media information lists a WebVTT track in a language of *Track Languages to Convert*.
2. Extracts those tracks.
3. Converts each one.
4. Cleans it, with *Clean Subtitles After Conversion* on.
5. Writes every changed track back in one pass.

A VTT track has no styled form, so every VTT track converts. The cue text and its italic, bold, and underline tags stay. The cue settings, such as `line:10%` or `align:start`, the voice, class, and timestamp tags, and the notes are dropped, and an entity such as `&amp;` becomes its character.

With *Clean Subtitles After Conversion* on, the task also cleans the video's SRT and ASS tracks in those languages. A video with no VTT track to convert is left as it is, and {task:d306d14d} is the task that cleans such a video. The note of each such SRT or ASS track says that Tabularr picked it to clean beside the conversion, or, in a video with no VTT track to convert, that Tabularr did not pick it. A styled ASS track that cleaning does not change is named as styled, so a video with nothing else to change is left with "1 ASS subtitle is styled".

The task monitor's line says "Converted 1 VTT subtitle to SRT", with a *Converted* tag for each converted track.

### Undo

With *Finished Output* at *Always Wait*, the new video waits in [Staged Files](/manual/tasks/staged-files), and the original stays in place and in use. *Accept* installs it, and *Reject* moves it to the trash, so nothing has changed.

Unless *Finished Output* is *Always Wait*, the original video moves to [the trash](/manual/tasks/trash) and the new one takes its path. [File History](/manual/tasks/file-history) records the new video as the next version, and *Restore* there, or *Restore Original* in the run's task monitor, puts the original back while the trash keeps it.

## What it needs

<!-- task:needs 4f522198 -->

It needs mkvmerge and mkvextract for a Matroska file, and FFmpeg for the MP4 family and for extracting a WebVTT track from Matroska. A run that reads the library database needs the media information a library scan reads.

## Options

<!-- task:options 4f522198 -->

*Track Languages to Convert*, the *Tracks* options, *Clean Subtitles After Conversion*, and *Subtitle Languages to Clean* work as they do in {task:5ae46524}, whose [Options](/manual/subtitle-tasks/convert-ass-subtitles-to-srt-tracks#options) section explains them. The task has no styled-track option, because a VTT track has no styling SRT loses.

## What it skips

<!-- task:skips 4f522198 -->

A MOV video with a track in a language that QuickTime's own list of languages does not hold, such as Filipino, is skipped with that reason in a dry run and in a real run, because the rewritten video would lose the language. Run {task:4c0462e8} on it first.

A video left with a reason keeps every track as it was, and the details name each track under its own reason.

## What overrides it

<!-- task:overrides 4f522198 -->

A run from *Edit Subtitles* names its tracks, which replace *Track Languages to Convert* and the *Tracks* options for that video.

## Pitfalls and quirks

### Media information older than the file skips an MP4

An MP4's tracks are numbered from FFprobe's subtitle streams and named from the stored media information. When the file changed after that information was read, as a share can show for a minute after a write, the video is skipped with "The stored media information is older than the file", because the stored tracks may not be the file's. A later run reads it again.

### Cue settings are lost

A VTT cue can sit at a given height or side of the picture. SRT keeps none of that, so a converted cue shows at the bottom center. The text and its timing stay.

### The whole video is written again

Changing one track means writing the whole video, as for {task:5ae46524}: the task needs room for a second copy, and the original then takes the same room in the trash.

## Examples

### A streaming release

`Movie (2024).mkv` holds an English WebVTT track with two cues, the second in italics and placed near the top:

```vtt
00:00:01.000 --> 00:00:03.500
Where were you last night?

00:00:04.000 --> 00:00:06.000 line:10%
<i>At the lake.</i>
With Sam.
```

With the defaults, the track becomes this SRT track in the same position. The cue's place on the screen is dropped, so it shows at the bottom. The task monitor's line says "Converted 1 VTT subtitle to SRT".

```srt
1
00:00:01,000 --> 00:00:03,500
Where were you last night?

2
00:00:04,000 --> 00:00:06,000
<i>At the lake.</i>
With Sam.
```
