---
title: Edit Embedded Subtitles
description: Edit Embedded Subtitles writes the cues you changed by hand in the Edit step of Edit Subtitles into the subtitle tracks inside a video, and puts each track back where it was with its name, language, and flags.
order: 28
covers:
  - task:b6201732
  - src/Tasks/User/Subtitles/EditEmbeddedSubtitles.php
  - src/MediaProcessing/Subtitles/Editing/EditedTrackWriter.php
  - src/MediaProcessing/Subtitles/Editing/OneCueAtATime.php
help:
  - task:b6201732
---

## When to use it

*Edit Subtitles* runs this task when you save its *Edit* step with a changed subtitle track of a video in your library. In that step you change the text and times of cues, split, merge, insert, and delete them, find and replace text, and shift cues. The task never appears in *Run Task*, because it needs the cues the *Edit* step holds.

## What it does

It corrects a subtitle that is a track inside the video, such as a wrong word or a line that shows too late, without taking the track out of the video first. You make each change yourself and see it on the video, and this task writes the track as you left it. It edits SRT, ASS, SSA, and WebVTT tracks in an MKV, MP4, M4V, or MOV video, and each track keeps its format.

## How it works

<!-- task:summary b6201732 -->

1. It takes the videos the *Edit* step lists, with every cue of each edited track as you left it. A video that changed since the *Edit* step read it, by its size or modified time, is skipped, so your changes never land on text you did not see. Open the video in *Edit Subtitles* again to edit it as it is now.
2. It reads each edited track out of the video. A track whose cues are as the video holds them needs no change.
3. It writes each track's cues in the track's own format. A cue you did not change stays as it was. An ASS or SSA cue keeps its style, and a WebVTT cue keeps its position and its identifier, which the *Edit* step does not show. A cue you inserted takes the style or position of the cue before it, and a cue whose text you empty is left out. A cue that ends before it starts ends where it starts, because a track cannot hold it otherwise.
4. In an MP4, M4V, or MOV video, it ends a cue that overlaps the next one where the next one starts, and joins cues that start at the same time. [An MP4 shows one cue at a time](#an-mp4-shows-one-cue-at-a-time) says why.
5. It writes a new video with every edited track in its place, in one pass however many tracks you edited. Each track keeps its name, language, and flags, and every other track, attachment, and chapter stays as it was. It compares the new video with the old one before it goes further.
6. It keeps the original video and installs the new one in its place, or holds it in *Staged Files*.

The task monitor's line says "Wrote 6 cues as they were edited into 1 subtitle track", and in an MP4 also how many cues it shortened and joined.

An edited track that waits on {page:NewSubtitles} waits there until you mark it as checked. Only you mark a subtitle as checked, so saving an edit does not, and a track you had already checked stays checked.

### Undo

With *Finished Output* at *Always Wait*, the new video waits in [Staged Files](/manual/tasks/staged-files), and the original stays in place and in use. *Accept* installs the new video, and *Reject* moves it to the trash and leaves your video as it was. While it waits, *Edit* on the row of an edited track opens it in *Edit Subtitles* again, and {task:c0729c4a} writes what you change there.

Unless *Finished Output* is *Always Wait*, the original video moves to [the trash](/manual/tasks/trash) and the new one takes its path. [File History](/manual/tasks/file-history) records the new video as the next version, and *Restore* there, or *Restore Original* in the run's task monitor, puts the original back while the trash keeps it. The trash holds a whole copy of the video for each save, so several small corrections saved together take less room than the same corrections saved one at a time.

With {setting:tasks.version_tag.enabled} on {page:Settings.FileNaming}, the file name of the new video carries a version tag, such as `[TBv1]`.

## What it needs

<!-- task:needs b6201732 -->

For an MKV it needs MKVToolNix, and FFmpeg for an MKV that MKVToolNix cannot read whole. For an MP4, M4V, or MOV it needs FFmpeg and FFprobe, and MediaInfo, which reads the names of its tracks. {page:Settings.Tools} shows where Tabularr finds each tool.

It needs the cues of the *Edit* step of *Edit Subtitles*, so it runs only from there.

## Options

<!-- task:options b6201732 -->

The task takes no options of its own, because the *Edit* step holds every change. It takes *Skip Files in Use* and *Ask Connections to Rescan* from the launch.

## What it skips

<!-- task:skips b6201732 -->

A MOV video with a track in a language that QuickTime's own list of languages does not hold, such as Filipino, is skipped with that reason in a dry run and in a real run, because the rewritten video would lose the language. Run {task:4c0462e8} on it first.

A skipped video keeps every track as it was.

## What overrides it

<!-- task:overrides b6201732 -->

The options every other task shares are hidden, because the *Edit* step names each video, each track, and each cue.

## Pitfalls and quirks

### An MP4 shows one cue at a time

A text track in an MP4, M4V, or MOV video can show only one cue at any moment. When a cue starts before the one before it has ended, the earlier cue ends there. When two cues start at the same time, they become one cue that holds both texts, one under the other. The *Edit* step says this on the warning of each such cue before you save, so you can change the times yourself if you want something else. In an MKV and in a subtitle file, cues that overlap are shown together, so they stay as you wrote them.

A cue that shows for 10 seconds with a short cue in the middle therefore ends where the short one starts, and does not come back after it. To keep it on screen, split it into two cues in the *Edit* step, one on each side of the short cue.

### A subtitle with no text left is not saved

When no cue of a subtitle has text anymore, *Save* leaves that subtitle out, and the list on the left marks it *No Cue Left*. To remove a whole track, use *Move to Trash* in *Edit Subtitles*.

### Saving while the video plays

You can save while the video plays in Tabularr, also in another tab. A player that is open plays the video from before the save to its end, and the next player you open plays the new one. On Windows, a player whose video Tabularr converts can pause for a moment at the save, because Windows does not let a file move while a program reads it.

### Image-based tracks and other containers

An image-based track, such as PGS or VobSub, holds pictures and no text. Read its text into an SRT track with {task:2cb5ac23}, and then edit that track.

Tabularr writes tracks only into an MKV, MP4, M4V, or MOV video. Run {task:4c0462e8} on another video first, and then edit the track.

### A whole video is written for one cue

A video holds its tracks and its picture in one file, so a change to one cue writes the whole video again, without converting the picture or the sound. A large video takes longer than a small one, and the run needs free room for a second copy of it. A run that fails or that you stop leaves the video as it was, and *Edit Subtitles* [keeps your edits](/manual/media-table/edit-subtitles#close-with-unsaved-edits) so you can save them again.

## Examples

### Correcting one word in a track

`Movie (2019).mkv` holds an English SRT track with the line "I was at the harbour" that should read "I was at the harbor". Open *Edit Subtitles* on the movie, check the track, and press *Edit*. Change the word in the cue and press *Save*. The movie plays with the corrected line, its other tracks are as they were, and the original video waits in the trash.
