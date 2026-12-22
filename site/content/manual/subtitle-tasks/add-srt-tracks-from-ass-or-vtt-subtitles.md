---
title: Add SRT Tracks from ASS or VTT Subtitles
description: Add SRT Tracks from ASS or VTT Subtitles adds an SRT track converted from each ASS or VTT subtitle track inside an MKV or MP4 beside it, and keeps the ASS or VTT track as it is, so a TV that shows only SRT and a player that shows ASS both have a subtitle.
order: 25
covers:
  - task:b8e4abd5
  - src/Tasks/User/Subtitles/AddSrtTrackFromAssOrVtt.php
  - src/MediaProcessing/Subtitles/Conversion/AddedSrtTrackName.php
  - src/MediaProcessing/Subtitles/Embedding/SubtitleTrackAddition.php
moved_from:
  - /manual/subtitle-tasks/add-srt-track-from-ass-or-vtt
help:
  - task:b8e4abd5
---

## When to use it

Reach for it when a TV, a Plex client, or a browser shows no subtitle, or makes the server transcode the whole video, because the video's subtitles are ASS or WebVTT tracks, and you want to keep those tracks for the players that draw them. {task:5ae46524} and {task:4f522198} replace the track instead, and {task:a5f62764} converts the files beside a video.

## What it does

Anime and fan releases usually carry their subtitles as ASS tracks inside the MKV, and videos from streaming services often carry WebVTT tracks. Many TVs and streaming clients cannot draw either, so a media server burns the subtitle into the picture, which costs a full video transcode, or shows nothing. An SRT track plays everywhere and never forces a transcode.

The task converts each ASS or VTT track to SRT, as the two Convert tasks do, and adds the SRT track right after the track it was converted from. The ASS or VTT track stays in the video as it was, with its language, title, and flags, so a player that draws ASS keeps its styling, and a TV that cannot picks the SRT track.

## How it works

<!-- task:summary b8e4abd5 -->

1. It looks in the library database for videos with an ASS, SSA, or WebVTT track in a language of *Track Languages to Convert*. A video the scan has not read yet is missed, unless the run reads the disk: a run a trigger or an API call starts, or one with *File List Source* set to *Disk*.
2. It reads the video's subtitle tracks and keeps the ones the *Tracks* options select. A Matroska file is read with mkvmerge. An MP4 is read from FFprobe's subtitle streams.
3. It leaves a track whose SRT track is already in the video, which it knows by the language and the title it would give the new track, so a second run adds nothing twice.
4. It extracts each ASS and VTT track to a working copy, and leaves a styled ASS track, such as signs or karaoke, unless *Convert Styled ASS Tracks* is on, as {task:5ae46524} does.
5. It converts each track to SRT, and with *Clean Subtitles After Conversion* on it cleans each new SRT track as {task:4b48ea81} cleans a file. No other track is cleaned.
6. It writes a new video in one pass with every track of the old one, and each SRT track right after the track it was converted from, and checks the new video before it goes further.
7. It keeps the original video and installs the new one in its place, or holds it in *Staged Files*.

Each new track takes the language and the flags of the track it was converted from, and a title that says so, such as "English (Converted from ASS)" beside a track titled English, or "Converted from WebVTT" beside a track with no title. It is not the *Default* track, so a player shows what it showed before, unless *Use as Default Track* is on.

The task monitor's line says "Added 2 SRT tracks", with a *Converted from* tag for each track an SRT track was converted from and a tag for each track left as it was.

### Undo

With *Finished Output* at *Always Wait*, the new video waits in [Staged Files](/manual/tasks/staged-files), and the original stays in place and in use. *Accept* installs it, and *Reject* moves it to the trash, so nothing has changed.

Unless *Finished Output* is *Always Wait*, the original video moves to [the trash](/manual/tasks/trash) and the new one takes its path. [File History](/manual/tasks/file-history) records the new video as the next version, and *Restore* there, or *Restore Original* in the run's task monitor, puts the original back while the trash keeps it. The trash holds a whole copy of the video for each file the task changed.

## What it needs

<!-- task:needs b8e4abd5 -->

It needs mkvmerge and mkvextract for a Matroska file, and FFmpeg for the MP4 family. A WebVTT track in a Matroska file and an ASS track the converter cannot read need FFmpeg too. {page:Settings.Tools} shows where Tabularr finds each tool.

## Options

<!-- task:options b8e4abd5 -->

### Track Languages to Convert

Only ASS and VTT tracks in these languages get an SRT track. The default, `en` and `enm`, covers English, and a track tagged in another language is left.

### Convert Styled ASS Tracks

SRT keeps no position, animation, or style, so a styled ASS track gets an SRT track only with this on, and that SRT track shows the text of the signs and karaoke without their placement and effects.

### Clean Subtitles After Conversion

Each new SRT track is cleaned as {task:4b48ea81} cleans a file, which removes ads and repairs broken text, with the cleaning options below it. The ASS and VTT tracks and every other track stay as they are.

### Use as Default Track

Each new SRT track takes the *Default* flag of the track it was converted from, which gives it up, so a player that shows the *Default* subtitle shows the SRT track. A track that was not the *Default* gives nothing.

## What it skips

<!-- task:skips b8e4abd5 -->

A MOV video with a track in a language that QuickTime's own list of languages does not hold, such as Filipino, is skipped with that reason in a dry run and in a real run, because the rewritten video would lose the language. Run {task:4c0462e8} on it first.

## What overrides it

<!-- task:overrides b8e4abd5 -->

Turn on *Ask Connections to Rescan* for the run, so Sonarr, Radarr, and the media servers read the new tracks.

## Pitfalls and quirks

### An SRT track in an MP4 is timed text

An MP4 holds a text subtitle as timed text, which every MP4 player reads, so the new track of an MP4 is a timed text track with the same cues.

### A track a person renamed is not found again

The task finds the SRT track it added by its title and language. A person who changed that title in {task:c89a360c} or another app makes the next run add another SRT track beside the source.

## Examples

A fan release with one English ASS track, at the defaults.

```text title="Before"
Subtitle 1  English  ASS  English  Default
```

```text title="After"
Added 1 SRT track
Converted from: Track 3, eng, ASS

Subtitle 1  English  ASS  English                         Default
Subtitle 2  English  SRT  English (Converted from ASS)
```

A second run on the same video leaves it as it is.

```text title="Result"
1 subtitle already has its SRT track
```
