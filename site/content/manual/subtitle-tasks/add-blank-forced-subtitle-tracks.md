---
title: Add Blank Forced Subtitle Tracks
description: Add Blank Forced Subtitle Tracks puts an invisible forced subtitle track first in an MKV or MP4 whose default subtitle is in your language, so a player that picks forced subtitles first shows nothing until you choose the full ones.
order: 16
covers:
  - task:e14e526a
  - src/Tasks/User/Subtitles/AddBlankForcedSubtitleTracks.php
  - src/MediaProcessing/Subtitles/Embedding/BlankForcedSubtitleInserter.php
  - src/MediaProcessing/Subtitles/Embedding/BlankSubtitleFormat.php
help:
  - task:e14e526a
---

## When to use it

Reach for it when a player keeps turning on full subtitles in your own language for videos you want to watch without them, because the video marks that track default. Many players pick a forced track in the audio's language before a default one. The task gives them a forced track that shows nothing, so playback starts clean, and the full track stays one choice away in the menu.

## What it does

A video whose subtitle track in your language is flagged default makes many players show it every time, whatever the player's own setting. Removing the flag means rewriting the video and loses the choice some viewers want. A forced track in the same language is what a player shows for the foreign lines of a film, and a player that honors forced tracks picks it first. A forced track whose one cue is invisible satisfies that choice and shows nothing.

The task leaves every existing track and flag as it was.

## How it works

<!-- task:summary e14e526a -->

1. It looks in the library database for videos with a subtitle track in *New Track Language* that is flagged default and not forced. With *Skip Already Forced Files* on, a video with a forced subtitle track is left out, and the run's file filters narrow the list further. A video the scan has not read yet is missed, unless the run reads the disk: a run a trigger or an API call starts, or one with *File List Source* set to *Disk*.
2. It reads the video's tracks, with mkvmerge for an MKV and FFprobe for an MP4 or M4V. Another container is skipped, a MOV among them, because its remux loses the forced flag.
3. It skips the video when a subtitle track is already forced and *Skip Already Forced Files* is on, when an MP4 holds a data stream the remux would drop, such as the GPS track of an action camera, but not a timecode, which it keeps, or when no subtitle track in *New Track Language* is flagged default and not forced.
4. It writes a subtitle of one cue, three seconds long, holding a zero-width space, in *New Track Format*. Automatic takes the one format the video's text subtitles share, or SRT when they differ. An MP4 or M4V converts it to MOV_TEXT.
5. It writes a new video with the blank track before the first subtitle track, flagged forced and not default, in *New Track Language* and named *New Track Title*. Every other track is copied as it is, with its flags.
6. It checks that the new video holds every track of the old one with the same properties and that the old one could be read whole, then installs it in the original's place, unless *Finished Output* is *Always Wait*.

The task monitor's line says "Added a blank forced SRT subtitle track in English".

### Undo

With *Finished Output* at *Always Wait*, the new video waits in [Staged Files](/manual/tasks/staged-files), and the original stays in place and in use. *Accept* installs the new video, and *Reject* moves it to the trash.

Unless *Finished Output* is *Always Wait*, the original video moves to [the trash](/manual/tasks/trash) and the new one takes its path. [File History](/manual/tasks/file-history) records the new video as the next version, and *Restore* there, or *Restore Original* in the run's task monitor, puts the original back while the trash keeps it.

## What it needs

<!-- task:needs e14e526a -->

It needs the media information a library scan reads to find the video, mkvmerge for an MKV, and FFmpeg and FFprobe for an MP4 or M4V. {page:Settings.Tools} shows where Tabularr finds each tool.

## Options

<!-- task:options e14e526a -->

### New Track Language

It names the language of the new track and the language the default subtitle must be in. `en` by default. A name such as `English` is read as its code, and a regional tag such as `en-US` as its language. A run with a language Tabularr does not recognize stops before it looks for videos.

### Skip Already Forced Files

When the option is on, a video that already has a forced subtitle track in any language is left alone, since it already starts with a forced choice. When it is off, such a video gains another blank forced track, before its first subtitle track.

A schedule and a trigger cannot run the task with the option off, because each later run of the same video would add one more blank forced track. Sonarr and Radarr call a trigger again when they upgrade or rename a video, and Bazarr calls once for each subtitle it saves, so three calls would give a video three blank forced tracks. [A trigger whose preset would change the video again at each call](/manual/settings/triggers#a-trigger-whose-preset-would-change-the-video-again-at-each-call) says what happens to a trigger saved with it.

## What it skips

<!-- task:skips e14e526a -->

A video skipped with a reason keeps every track as it was.

## What overrides it

<!-- task:overrides e14e526a -->

*Skip Processed Files* starts off. A video the task changed is still skipped on a second run while *Skip Already Forced Files* is on, because it now has a forced track.

## Pitfalls and quirks

### A player must honor forced tracks

The blank track helps only in a player that picks a forced track in the audio's language before a default one. A player that always shows the default track, or none, behaves as before.

### Forced foreign lines need their own track

The blank track is forced and empty, so a player that picks it shows nothing, not even the foreign lines a full track would carry. A film whose audio switches language keeps its own forced track, and *Skip Already Forced Files* leaves such a video alone.

### The whole video is written again

Adding a track means writing the whole video: the task needs room for a second copy, and the original then takes the same room in the trash.

## Examples

### An episode with an English default subtitle

`Show - S01E01.mkv` holds an English audio track, an English SRT track flagged default, and a French SRT track. With the defaults, the new video's subtitle tracks are:

| Track | Language | Flags | Title |
|---|---|---|---|
| Blank SRT | English | forced | Forced |
| SRT | English | default | as before |
| SRT | French | none | as before |

The task monitor's line says "Added a blank forced SRT subtitle track in English".
