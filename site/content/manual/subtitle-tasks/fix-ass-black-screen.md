---
title: Fix ASS Black Screen
description: Fix ASS Black Screen remuxes MKV files with ASS subtitles whose track statistics an older mkvmerge tagged with a language, which makes some TVs play a black screen.
order: 60
covers:
  - task:5eb1adbc
  - src/Tasks/User/Subtitles/FixAssSubtitlePlayback.php
  - src/MediaProcessing/Metadata/Analyzers/LanguageTaggedStatistics.php
help:
  - task:5eb1adbc
---

## When to use it

Reach for it when an MKV with styled subtitles, often an anime episode, plays a black screen or stops on a TV the moment its subtitles are on, while the same file plays on a computer.

## What it does

mkvmerge writes statistics into each track of an MKV: its duration, its size, its frame count. Versions 21 to 55 of mkvmerge tagged those statistics with a language, so a player reads `DURATION-eng` where it expects `DURATION`. Some TVs then refuse the file's ASS subtitles, and play a black screen in their place.

The task remuxes such a file with the current mkvmerge, which writes the statistics without a language. The tracks keep their order, and the picture, sound, subtitles, and fonts are copied as they are.

## How it works

<!-- task:summary 5eb1adbc -->

By default the task looks in the library database for MKV files with an ASS or SSA subtitle track that, by their MediaInfo, mkvmerge 21 to 55 wrote. A run on a folder looks only in that folder, and a run that names files takes those instead. For each file, the task then does this.

1. It checks the library's MediaInfo for which program wrote the file, and whether it has an ASS track. A file another program wrote, or one with no ASS track, is left as it was. A file the scan has not read yet goes on to the next step.
2. FFprobe reads the file's tracks and the tags of each. A file with no ASS track, or with no track whose statistics carry a language, is left as it was.
3. mkvmerge remuxes the file, keeping every track at its place.
4. FFprobe reads the new file. It must have no language-tagged statistics and the same tracks in the same order as the original, or the original stays.
5. Unless *Finished Output* is *Always Wait*, the new file takes the old one's place and the old one goes to the trash.

The task monitor reports "Remuxed to rewrite the statistics of 3 tracks", with a tag for each track, such as "Track 2 ASS", and the program that wrote the original, such as "Written by mkvmerge v25.0.0 ('Prog Noir') 64-bit".

### Undo

With *Finished Output* at *Always Wait*, the new video waits in [Staged Files](/manual/tasks/staged-files), and the original stays in place and in use. *Accept* installs it, and *Reject* moves it to the trash, so nothing has changed.

Unless *Finished Output* is *Always Wait*, the original video moves to [the trash](/manual/tasks/trash) and the new one takes its path. [File History](/manual/tasks/file-history) records the remux as the next version, and *Restore* there puts the original back while the trash keeps it.

## What it needs

<!-- task:needs 5eb1adbc -->

A run on a library or a folder looks in the library database, so a video copied in since the last scan is found only by a run that reads the disk: one that names the file, one a trigger or an API call starts, or one with *File List Source* set to *Disk*.

## Options

<!-- task:options 5eb1adbc -->

## What it skips

<!-- task:skips 5eb1adbc -->

## What overrides it

<!-- task:overrides 5eb1adbc -->

The new file names the current mkvmerge as its writer, so once a scan has read it, later runs pass it over.

## Pitfalls and quirks

### Only mkvmerge 21 to 55 counts

The library check reads the mkvmerge version from the writer MediaInfo stored. A file written by another program, or by mkvmerge before 21 or after 55, is left as it was, even when FFprobe would find language-tagged statistics in it.

### The remux brings the file up to the current mkvmerge

Beside the statistics, the current mkvmerge writes its own name as the writer, and writes a font attachment's type as `font/ttf`. The check after the remux compares fonts by file name for that reason.

## Examples

An anime episode that mkvmerge 25 wrote, with one ASS subtitle track.

```text title="Before"
Track 0  Video  HEVC   DURATION-eng  BPS-eng  NUMBER_OF_FRAMES-eng
Track 1  Audio  AAC    DURATION-eng  BPS-eng  NUMBER_OF_FRAMES-eng
Track 2  Text   ASS    DURATION-eng  BPS-eng  NUMBER_OF_FRAMES-eng
```

```text title="After"
Remuxed to rewrite the statistics of 3 tracks
Language-tagged statistics: Track 0 HEVC, Track 1 AAC, Track 2 ASS
Written by mkvmerge v25.0.0 ('Prog Noir') 64-bit

Track 0  Video  HEVC   DURATION  BPS  NUMBER_OF_FRAMES
Track 1  Audio  AAC    DURATION  BPS  NUMBER_OF_FRAMES
Track 2  Text   ASS    DURATION  BPS  NUMBER_OF_FRAMES
```
