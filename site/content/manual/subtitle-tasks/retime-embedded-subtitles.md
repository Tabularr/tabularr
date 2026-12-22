---
title: Retime Embedded Subtitles
description: Retime Embedded Subtitles moves every cue of the SRT tracks inside a video earlier or later, and can stretch their timing to another frame rate, then puts each track back where it was.
order: 21
covers:
  - task:b3fc5052
  - src/Tasks/User/Subtitles/SyncEmbeddedSubtitles.php
help:
  - task:b3fc5052
---

## When to use it

Reach for it when the SRT subtitles inside a video are early, late, or drift further out as the video plays. It changes the timing as {task:e4fe9391} does, whose page explains the offset and the speeds, and writes the tracks back into the video in one pass. It is the task behind *Basic Sync* in [Edit Subtitles](/manual/media-table/edit-subtitles) for an embedded track. Many players and apps call this a subtitle sync. You set the offset and the speed yourself, and the task finds no timing on its own.

## What it does

For each selected SRT track, the task:

1. Takes the track out of the video.
2. Changes its cue times.
3. Puts it back in its own position, with its own name, language, and flags.

The text of every cue stays as it was.

With the *Sync Method* *Against the Audio*, each track is lined up with the audio of the video instead, and a track the audio does not line up clearly stays as it was, with the reason in the run's list. A video none of whose tracks changed is listed as *Blocked* when the audio could not line up one of them, and as one that needed nothing otherwise, such as when the audio found every track already in sync. With it, *Audio Track* chooses the track to listen to, *Original Language* by default for the track in the film's original language, or a track by its position, such as *Track 2* for the second audio track of the video, and *Speeds to Try* chooses which frame rate changes the check tries, *Changes to and from 25 fps* by default. *Keep Every Line*, on by default, keeps each line the check would take out and moves it with the lines around it, so the sync takes out no line. A line of a scene the video does not have, which has no place between them, is kept after the line before it, where it shows for its own length, and the lines of such a scene follow one another, so they show one at a time. Lines the sync would move to before the start of the video, such as the signs of a cold open, are kept at the start one after another, in their order, before the first line that stays. Each shows for its own length when they fit there, and when they do not, each still shows for at least a second, or its own length when that is shorter, so the ones that do not fit show over the first lines that stay.

## How it works

<!-- task:summary b3fc5052 -->

1. It finds every video whose media information lists an SRT or MP4 timed text track. The run's file types, MKV and the MP4 family by default, narrow that list.
2. It reads the options. With an offset of 0 and the speed at *No Change*, the video is skipped with "No timing change" before any track is read.
3. It reads the video's subtitle tracks and keeps the SRT tracks the *Tracks* options select. A Matroska file is read with mkvmerge. An MP4 is read from FFprobe's subtitle streams, with the track names from the stored media information.
4. It extracts each selected track and changes its cue times. A track with no cue time in it stays as it is. So does a track that would lose every cue, such as a forced track of one early cue, and the video's other tracks are synced.
5. It refuses a change that would keep some but less than half the cues of a track of more than 10 cues, and the video then fails with nothing written. A video whose every track would lose all its cues fails too.
6. It writes every changed track back in one pass and checks the new video before it goes further, then keeps the original video and installs the new one in its place, or holds it in *Staged Files*.

The task monitor's line says "Synced" and the change, with a row that counts the cues it moved. A track left as it was is listed under its reason, such as *Would lose every cue* or *No cue timing*. When no track of the video changed and the tracks were left for different reasons, the line counts both, such as "3 subtitles were left as they were, for 2 different reasons", and a row of tags for each reason names its tracks. It ends with "and some need a look" when the audio could not line up one of them.

A synced track that {page:NewSubtitles} lists waits there until you mark it as checked, also when you synced it in *Edit Subtitles*, because a sync can be the first of several fixes a subtitle needs. A track you had already checked waits again with "A task changed the timing of this subtitle since you checked it."

### Undo

With *Finished Output* at *Always Wait*, the new video waits in [Staged Files](/manual/tasks/staged-files), and the original stays in place and in use. *Accept* installs it, and *Reject* moves it to the trash. At *Wait When Unsure*, a video synced *Against the Audio* waits there only when the match of a track is weak, which the *Sync to Audio* step of *Edit Subtitles* calls *Fairly sure*: the lines fit the place Tabularr found less than 5 times better than anywhere else. Its row names the track and says how much better its lines fit. Every other new video is installed at once.

*Open in Edit Subtitles*, in the *Outputs* of the row in [Staged Files](/manual/tasks/staged-files#adjust-a-tasks-output), opens [Edit Subtitles](/manual/media-table/edit-subtitles) on the original, on the step the run used, *Basic Sync* or *Sync to Audio*, with the options of the run, so you can change an option and apply it again. The new video takes the place of the one that waits in *Staged Files*.

Unless *Finished Output* is *Always Wait*, the original video moves to [the trash](/manual/tasks/trash) and the new one takes its path. [File History](/manual/tasks/file-history) records the new video as the next version, and *Restore* there, or *Restore Original* in the run's task monitor, puts the original back while the trash keeps it.

## What it needs

<!-- task:needs b3fc5052 -->

It needs mkvmerge and mkvextract for a Matroska file, and FFmpeg for an MP4. Each video needs only the tools of its own container, so a video whose tool cannot run is skipped with a reason that names the tool, such as "mkvmerge is not installed, or not on this machine's PATH", and the run goes on. A run in which every video needs a tool that cannot run stops before its first video and names the tool. {page:Settings.Tools} shows where Tabularr finds each tool.

It needs the media information of each video, which a library scan reads, both to find the video and, for an MP4, to read its tracks.

## Options

<!-- task:options b3fc5052 -->

The *Tracks* options choose which SRT tracks of a video are synced. Left blank, every SRT track is. The *Sync* options are those of {task:e4fe9391}, so one preset means the same for a file and a track.

## What it skips

<!-- task:skips b3fc5052 -->

A MOV video with a track in a language that QuickTime's own list of languages does not hold, such as Filipino, is skipped with that reason in a dry run and in a real run, because the rewritten video would lose the language. Run {task:4c0462e8} on it first.

A video left with a reason keeps every track as it was.

## What overrides it

<!-- task:overrides b3fc5052 -->

*Skip Processed Files* starts off, because a video synced once can need another offset. *Skip Files in Use* starts on, because the task rewrites the whole video.

## Pitfalls and quirks

### Only SRT tracks are synced

An ASS, WebVTT, or image-based track inside a video keeps its timing, and *Edit Subtitles* lists it under "Can't be processed". Extract it with {task:df956d14}, sync the file, and embed it again with {task:22da6dcb}.

### An MKV cut out of a longer recording

An MKV cut out of a longer recording can keep the times it had there, so its tracks hold times minutes or hours later than the player shows. The task changes the times as the player and *Edit Subtitles* show them, from 0:00, and writes the track back with the video's own times. A line that ends before the video starts shows in no player, and a sync takes it out.

### A second run moves the tracks again

The task does not remember what it did, so a second run with the same offset moves the cues twice as far.

## Examples

### One second early in an MKV

`Movie (2019).mkv` holds an English SRT track that shows every line a second before it is spoken. With *Subtitle Time Offset* at 1000, its cue at `00:12:04,500` moves to `00:12:05,500`, and the video's other tracks, its chapters, and its attachments stay as they were.
