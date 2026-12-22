---
title: Convert ASS Subtitles to SRT Tracks
description: Convert ASS Subtitles to SRT Tracks turns the plain ASS subtitle tracks inside an MKV or MP4 into SRT tracks in the same place, so a TV or player that cannot draw ASS shows them.
order: 6
covers:
  - task:5ae46524
  - src/Tasks/User/Subtitles/ConvertAssToSrt.php
  - src/Tasks/User/Subtitles/SkipsVideosTheConversionLeft.php
  - src/MediaProcessing/Subtitles/Analysis/AssStyling.php
moved_from:
  - /manual/subtitle-tasks/convert-embedded-ass-to-srt
help:
  - task:5ae46524
---

## When to use it

Reach for it when a TV, a Plex client, or a browser shows no subtitle, or makes the server transcode the whole video, because the video's subtitles are ASS tracks. It converts each plain ASS track to SRT in the same position, with its language, name, and flags, and leaves a styled track, such as signs or karaoke, as it is unless you ask. {task:a5f62764} converts the files beside a video.

## What it does

Anime and fan releases usually carry their subtitles as ASS tracks inside the MKV. Many TVs and streaming clients cannot draw ASS, so a media server either burns the subtitle into the picture, which costs a full video transcode, or shows nothing. An SRT track plays everywhere and never forces a transcode.

Most ASS tracks hold plain dialogue in one style, and convert to SRT with nothing lost. A track that places signs on screen, animates karaoke, or draws in several styles loses all of that in SRT, so the task leaves such a track as it is by default.

The converted track takes the ASS track's place. To keep the ASS track and add the SRT track beside it, run {task:b8e4abd5} instead.

## How it works

<!-- task:summary 5ae46524 -->

1. It looks in the library database for videos with an ASS or SSA track in a language of *Track Languages to Convert*. A video the scan has not read yet is missed, unless the run reads the disk: a run a trigger or an API call starts, or one with *File List Source* set to *Disk*.
2. It reads the video's subtitle tracks and keeps the ones the *Tracks* options select. A Matroska file is read with mkvmerge. An MP4 is read from FFprobe's subtitle streams, with the track names from the stored media information.
3. It extracts each ASS track in a language of *Track Languages to Convert* to a working copy. With *Clean Subtitles After Conversion* on, it extracts every SRT track in those languages too.
4. It reads each ASS track. A track is styled, and stays as it is unless *Convert Styled ASS Tracks* is on, when it:
   - uses effects SRT has no form for
   - places overlapping lines on screen
   - uses its own fonts, colors, or margins

   A track with no dialogue line is empty and stays as it is.
5. It converts each plain ASS track to SRT, as {task:a5f62764} converts a file. With *Clean Subtitles After Conversion* on, it cleans each converted track, each SRT track, and each ASS track it left as ASS, in a language of *Subtitle Languages to Clean*, as {task:4b48ea81} cleans a file.
6. It writes every changed track back in one pass, each in its own position with its own language, name, and flags, and checks the new video before it goes further. When no track changes, the video is not rewritten, and it is left with one reason, such as "1 ASS subtitle is styled; Convert Styled ASS Tracks is off".
7. It keeps the original video and installs the new one in its place, or holds it in *Staged Files*.

The task monitor's line says "Converted 2 ASS subtitles to SRT", with a *Converted* tag for each converted track and a tag for each track left as it was.

### Undo

With *Finished Output* at *Always Wait*, the new video waits in [Staged Files](/manual/tasks/staged-files), and the original stays in place and in use. *Accept* installs it, and *Reject* moves it to the trash, so nothing has changed.

Unless *Finished Output* is *Always Wait*, the original video moves to [the trash](/manual/tasks/trash) and the new one takes its path. [File History](/manual/tasks/file-history) records the new video as the next version, and *Restore* there, or *Restore Original* in the run's task monitor, puts the original back while the trash keeps it. The trash holds a whole copy of the video for each converted file.

## What it needs

<!-- task:needs 5ae46524 -->

It needs mkvmerge and mkvextract for a Matroska file, and FFmpeg for the MP4 family. Each video needs the tools of its own container, so a video whose tool cannot run is skipped with a reason that names the tool, such as "mkvmerge is not installed, or not on this machine's PATH", and the run goes on. A run in which every video needs a tool that cannot run stops before its first video and names the tool. {page:Settings.Tools} shows where Tabularr finds each tool.

A run that reads the library database needs the media information a library scan reads, both to find the video and, for an MP4, to read its tracks.

## Options

<!-- task:options 5ae46524 -->

### Track Languages to Convert

It decides which videos the query finds and which ASS tracks are converted, from one list, so the two never disagree. `en` covers every English track, and `en-US` only US English. Some releases tag English tracks `enm`, the code for Middle English, which `en` does not cover, so the default lists `enm` on its own.

### Convert Styled ASS Tracks

When the option is off, a styled track stays ASS, and the video is left with "1 ASS subtitle is styled; Convert Styled ASS Tracks is off" when nothing else changes. When it is on, the task converts it anyway, and its signs and songs become plain lines, most of them at the bottom of the picture.

### Clean Subtitles After Conversion

The option is off by default and sits in the *Advanced* section, because cleaning is what {task:d306d14d} is for. When it is on, each converted track is also cleaned, and so is every SRT or ASS track of the same video in a language of *Track Languages to Convert*. Cleaning runs only beside a conversion, so a video with no ASS track to convert is left as it is, and {task:d306d14d} cleans it. The note of each such SRT track says that Tabularr picked it to clean beside the conversion, or, in a video with no ASS track to convert, that Tabularr did not pick it. *Subtitle Languages to Clean* narrows which of them are cleaned, as in {task:4b48ea81}, whose [Options](/manual/subtitle-tasks/clean-subtitle-files#options) section explains the cleaning. The threshold, the gap, and the grace are always the defaults.

## What it skips

<!-- task:skips 5ae46524 -->

A MOV video with a track in a language that QuickTime's own list of languages does not hold, such as Filipino, is skipped with that reason in a dry run and in a real run, because the rewritten video would lose the language. Run {task:4c0462e8} on it first.

A video left with a reason keeps every track as it was, and the details name each track under its own reason.

## What overrides it

<!-- task:overrides 5ae46524 -->

A run from *Edit Subtitles* names its tracks, which replace *Track Languages to Convert* and the *Tracks* options for that video.

## Pitfalls and quirks

### Media information older than the file skips an MP4

An MP4's tracks are numbered from FFprobe's subtitle streams and named from the stored media information. When the file changed after that information was read, as a share can show for a minute after a write, the video is skipped with "The stored media information is older than the file", because the stored tracks may not be the file's. A later run reads it again.

### A styled track stays ASS by default

A track counts as styled for any font, color, or margin of its own, even when its lines read as plain dialogue. Such a video is left with "1 ASS subtitle is styled; Convert Styled ASS Tracks is off". Turn the option on for a run over a show whose ASS styling only sets a font.

### A script the parser cannot read converts through FFmpeg

An ASS track Tabularr cannot read, such as one with a damaged Events section, cannot be checked for styling. With *Convert Styled ASS Tracks* on, FFmpeg converts it as it converts a styled track. With the option off, the video is left with the parse failure.

### An ASS track with no dialogue is empty

A track that holds no dialogue line, only its Events heading or comments, has nothing to convert. It stays as it is, whatever *Convert Styled ASS Tracks* says, and a video with nothing else to change is left with "1 subtitle is empty".

### The whole video is written again

Changing one track means writing the whole video: the task needs room for a second copy while it works, and the original then takes the same room in the trash. Every other track is copied as it is, never encoded again.

### One format per run

A video holding ASS and VTT tracks converts its ASS tracks here, and {task:4f522198} converts its VTT tracks in a second rewrite.

## Examples

### A plain English track

`Show - S01E01.mkv` holds an English ASS track with the two lines of [the first example of Convert Subtitle Files](/manual/subtitle-tasks/convert-subtitle-files#an-ass-subtitle-to-srt), and a French ASS track. With the defaults, the English track becomes the SRT shown there, in the same position. The French track is outside *Track Languages to Convert*, so it stays ASS. The task monitor's line says "Converted 1 ASS subtitle to SRT".

### A styled track

The same video's English track uses a style with its own font and a sign placed at the top. With the defaults, nothing changes and the video is not rewritten. The task monitor's line says "1 ASS subtitle is styled; Convert Styled ASS Tracks is off", with a *Styled* tag for the track.
