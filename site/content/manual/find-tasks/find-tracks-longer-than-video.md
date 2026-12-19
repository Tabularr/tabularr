---
title: Find Tracks Longer Than Video
description: Find Tracks Longer Than Video reads each file's stored media information and lists the files with an audio or subtitle track that runs past the video by more than the Track Overrun Tolerance.
order: 25
covers:
  - task:ced1521b
  - src/Tasks/User/Find/FindTracksLongerThanVideo.php
help:
  - task:ced1521b
---

## When to use it

Use it when a player shows a black screen after the end of a film, or its progress bar runs past the last scene. Both happen when an audio or subtitle track runs on after the picture.

## What it does

The task lists the files whose audio or subtitle tracks end well after the video, so you can decide what to do with each one. From the results, select the files and run {task:8721b91f} on them, which cuts those tracks at the end of the video.

<!-- fold What is a track's duration? -->

A video file is a container that holds several streams, called tracks: usually one video track, one or more audio tracks, and some subtitle tracks. Each track has its own length, and the container states a length for the whole file. A player uses the container's length for its progress bar, so a track that runs on after the picture makes the file look longer than the film.

<!-- /fold -->

## How it works

<!-- task:summary ced1521b -->

1. It asks the library for the videos with a track of the kind *Tracks to Compare* names, an audio track, a subtitle track, or either, that ends more than *Track Overrun Tolerance* after the longest video track. A video no scan has read yet is missed, unless the run reads the disk: a run a trigger starts, or one with *File List Source* set to *Disk*. A run that names files checks those files instead.
2. It reads the tracks from the library's media information, or with MediaInfo when the library has none.
3. It takes the duration of the longest video track. A file with no video duration is skipped, and so is a file with no track of the kind *Tracks to Compare* names when that is *Audio* or *Subtitles*, such as a file with no subtitle track in a run that compares subtitles. A file in which no track of the compared kind has a duration is skipped too, because nothing in it can be compared.
4. A track of the kind *Tracks to Compare* names counts when it ends more than *Track Overrun Tolerance* after the video. A track of the other kind is not compared.
5. A file with such a track is listed as *Long track*, with each of those tracks and how far it runs past the video under *Past the video*. A track of the compared kind that has no duration is named under *No duration to check*.
6. Any other file is listed as *Within video*.

The results add the columns *Longest Overrun* and *Long Tracks*, sorted with the longest overrun first.

### Undo

It changes no file, so there is nothing to undo.

## What it needs

<!-- task:needs ced1521b -->

The tracks come from the media information a library scan reads, and {task:3dd385ff} reads it again. A file the library holds none for is read with MediaInfo during the run.

## Options

<!-- task:options ced1521b -->

### Tracks to Compare

*Audio and Subtitles*, the default, compares both kinds of track with the video. Choose *Audio* or *Subtitles* to look for one kind only. With *Audio*, a file whose only long track is a subtitle track is never listed, and with *Subtitles*, a file whose only long track is an audio track is never listed. A schedule, a trigger, or a preset that does not set this option compares both kinds.

{task:8721b91f} has no such choice, so when you run it from these results, it repairs every track that runs past the video, audio and subtitle alike.

### Track Overrun Tolerance

The default 10 seconds matches the allowance {task:8721b91f} gives. Most tracks end within a second of the video, so a lower value lists many files whose difference no viewer would notice.

## What it skips

<!-- task:skips ced1521b -->

By default the run leaves out every file under a folder named `Specials`, through the *Excluded Paths* filter `#/Specials/#`.

## What overrides it

<!-- task:overrides ced1521b -->

## Pitfalls and quirks

### Repair Duration Mismatch has its own tolerance

{task:8721b91f} uses its own *Duration Difference Tolerance*, 10 seconds by default, rather than this task's *Track Overrun Tolerance*. If you lowered *Track Overrun Tolerance* here, a listed file can read "The durations already match" there. Lower its tolerance too, or remove the track with {task:c89a360c}. A track that runs on by more than its *Auto-trim Limit*, a minute by default, is reported there and left as it was, because a gap that big usually means a damaged file, or a subtitle that is the wrong one for the video.

### Which subtitles carry a duration

MediaInfo gives a duration for the text and image-based subtitles stored inside a file: SRT, ASS, SSA, WebVTT, PGS, VobSub, and DVB subtitles in a Matroska file, and timed text in an MP4 file. The task compares these with the video.

### What it cannot see

- A subtitle file beside the video, such as `Movie (2010).en.srt`, is not part of the video's media information, so the task never reads it.
- Closed captions carried inside the video stream, such as EIA-608, share the video's duration, so they always fit.
- A track with no duration, or an empty track that reads 0, cannot be compared. The file report names it under *No duration to check*. When no other track runs past the video, the file reads "Every track that has a duration ends within 10.0 s of the video" and is listed under *Blocked*, because nobody knows where the track without a duration ends. A file whose every compared track has no duration is skipped as "No track to compare has a duration".
- In an MKV that mkvmerge wrote, a subtitle track's duration runs from its first line to its last. A track whose first line comes late can end after the video while its duration still reads shorter, and the task misses it. In an MKV that FFmpeg wrote, the duration runs to the end of the last line, so the track is caught.

## Examples

At the default *Track Overrun Tolerance* of 10 seconds.

| File | Tracks | Result | Its line in the task monitor |
|---|---|---|---|
| `Movie (2010).mkv` | Video 1:52:10, English audio 1:53:05 | *Long track* | 1 track runs past the video, the longest by 55.0 s |
| `Other (2011).mkv` | Video 1:40:00, English audio 1:40:02 | *Within video* | Every audio and subtitle track ends within 10.0 s of the video |
