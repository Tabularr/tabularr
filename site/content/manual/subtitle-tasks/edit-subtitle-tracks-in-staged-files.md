---
title: Edit Subtitle Tracks in Staged Files
description: Edit Subtitle Tracks in Staged Files writes the cues you changed by hand in the Edit step of Edit Subtitles into a subtitle track of a copy that waits in Staged Files, and the video in your library stays as it is.
order: 27
covers:
  - task:c0729c4a
  - src/Tasks/User/Subtitles/EditSubtitleTracksInStagedFiles.php
  - src/Tasks/Staging/StagedVideoTracks.php
  - src/Tasks/Staging/StagedCopyReplacer.php
help:
  - task:c0729c4a
---

## When to use it

A task that writes subtitle tracks into a video, such as {task:5ae46524}, {task:2cb5ac23}, or {task:b6201732}, can leave its new copy of the video waiting in [Staged Files](/manual/tasks/staged-files) for you to accept. Each track it wrote has an *Edit* button on its row there, and in the *Files* menu of the run in the task monitor. *Edit* opens [Edit Subtitles](/manual/media-table/edit-subtitles) at its *Edit* step with the track's cues as the run left them, and when you save, *Edit Subtitles* runs this task. It never appears in *Run Task*, because it needs the cues the *Edit* step holds.

## What it does

It corrects a track before you accept it, such as a line Tesseract read wrong from an image-based track, so the copy you accept already holds your correction. Only the copy changes: the video in your library keeps every byte until you accept the copy.

## How it works

<!-- task:summary c0729c4a -->

1. It takes the copy the *Edit* step names, with every cue of each track as you left it. A copy that changed since the *Edit* step read it, by its size or modified time, is skipped, and the task monitor and the toast name it and tell you to open it in *Edit Subtitles* again, so your changes never land on text you did not see. A copy that you accepted or rejected in the meantime is skipped too.
2. It reads each track out of the copy in the format the run wrote it in, and a track whose cues are as the copy holds them needs no change.
3. It writes each track's cues in that format. A cue you did not change stays as it was. An ASS or SSA cue keeps its style, and a WebVTT cue keeps its position and its identifier. A cue whose text you empty is left out, and a cue that ends before it starts ends where it starts. In an MP4, M4V, or MOV copy, a cue that overlaps the next one ends where the next one starts, and cues that start at the same time become one cue that holds both texts, because [such a video shows one cue at a time](/manual/subtitle-tasks/edit-embedded-subtitles#an-mp4-shows-one-cue-at-a-time).
4. It writes a new copy of the video with each edited track in its place, and every other track, attachment, and chapter as the copy had them, and it compares the new copy with the old one before it keeps it.
5. The new copy takes the old copy's place in its row of *Staged Files*, which shows its size, and the old copy is deleted.

The task monitor's line says "Wrote 6 cues as they were edited into 1 subtitle track of the copy that waits in Staged Files", and in an MP4 also how many cues it shortened and joined.

The [Task Dashboard](/manual/tasks/task-dashboard), the task monitor, and a chat notification name the copy by the file name of the video it is a copy of and where it waits, as in "Show - S01E08.mkv in Staged Files", because the copy waits in a hidden folder under a name Tabularr gave it.

### Undo

The video in your library is not touched, so there is nothing to undo there, and the task sends nothing to [the trash](/manual/tasks/trash) and records no version in [File History](/manual/tasks/file-history). *Accept* in *Staged Files* places the edited copy as it would have placed the copy the run made, and *Reject* deletes it and leaves your video as it was.

## What it needs

<!-- task:needs c0729c4a -->

For an MKV copy it needs MKVToolNix, and FFmpeg for an MKV that MKVToolNix cannot read whole. For an MP4, M4V, or MOV copy it needs FFmpeg and FFprobe, and MediaInfo, which reads the names of its tracks. It needs the cues of the *Edit* step of *Edit Subtitles*, so it runs only from there.

## Options

<!-- task:options c0729c4a -->

The task takes no options of its own, because the *Edit* step holds every change.

## What it skips

<!-- task:skips c0729c4a -->

A skipped copy keeps its tracks, and keeps waiting in *Staged Files*.

## What overrides it

<!-- task:overrides c0729c4a -->

The options every other task shares are hidden, because the *Edit* step names the copy and each cue, and a copy that waits in *Staged Files* is no file your media manager or media server knows.

## Pitfalls and quirks

### Only the Edit step works on a copy that waits

*Clean*, *Fix*, *Sync*, and the other steps change the video in your library, so on a track of a copy that waits they say that they work once you accept the output. Accept the copy first, then use them on the track in your library.

### The SRT track Tesseract read is edited, not the image-based track

An image-based track, such as PGS or VobSub, has no text to edit, so its *Edit* is not offered. The SRT track a run read from it is the one you correct.

## Examples

### Correcting a word Tesseract misread

{task:2cb5ac23} adds an SRT track read from a PGS track, and its copy waits in *Staged Files*. *View* on the new track's row shows "I was at the hárbor." Select *Edit* on that row, change the cue to "I was at the harbor.", and save. The row now holds the edited copy, and *Accept* places it.
