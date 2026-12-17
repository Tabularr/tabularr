---
title: Retime Subtitle Files
description: Retime Subtitle Files moves every cue of a subtitle file earlier or later by an offset, and can stretch its timing to another frame rate, keeping the words and styling as they are.
order: 20
covers:
  - task:e4fe9391
  - src/Tasks/User/Subtitles/SyncSubtitleFiles.php
  - src/Tasks/User/Subtitles/SubtitleSyncTaskOption.php
  - src/Tasks/User/Subtitles/SubtitleSyncReport.php
  - src/MediaProcessing/Subtitles/Timing
help:
  - task:e4fe9391
---

## When to use it

Reach for it when a subtitle file shows each line a little before or after it is spoken, by the same amount all through the video, or drifts further out as the video plays. It is the task behind *Basic Sync* in [Edit Subtitles](/manual/media-table/edit-subtitles), and {task:b3fc5052} does the same for the SRT tracks inside a video. Many players and apps call this a subtitle sync. You set the offset and the speed yourself, and the task finds no timing on its own.

## What it does

The task changes each cue's start and end time, and the times a WebVTT cue shows its words at. A *Subtitle Speed Change* also changes the lengths written inside an ASS or SSA line, which are its karaoke syllables, fades, moves, and transforms, so they keep step with the line. Nothing else changes. These all stay as they were:

- a cue's words and its italics
- an ASS file's styles and positions
- a WebVTT cue's settings
- the file's encoding and its line endings

*Sync Method* chooses how the times move. *Against the Audio* lines each file up with the audio of its video, the way [Sync to Audio](../media-table/edit-subtitles.md#sync-to-audio) does, and leaves a file the audio does not line up clearly as it was, with the reason in the run's list. Such a file, one with no video to listen to, and one whose read of the audio was stopped are listed as *Blocked*, because nobody knows whether they are in sync, and a file the audio finds already in sync is listed as one that needed nothing. The audio check is the one [New Subtitles](../media-table/new-subtitles.md) shows, so a file whose row reads early or late is moved, and lines less than a quarter of a second early are left as they are. A sign or a song shown beside the dialogue moves with the spoken line nearest it in time. With it, *Audio Track* chooses the track to listen to, *Original Language* by default for the track in the film's original language, or a track by its position, such as *Track 2* for the second audio track of the video, and *Speeds to Try* chooses which frame rate changes the check tries, *Changes to and from 25 fps* by default. *Keep Every Line*, on by default, keeps each line the check would take out and moves it with the lines around it, so the sync takes out no line. A line of a scene the video does not have, which has no place between them, is kept after the line before it, where it shows for its own length, and the lines of such a scene follow one another, so they show one at a time. Lines the sync would move to before the start of the video, such as the signs of a cold open, are kept at the start one after another, in their order, before the first line that stays. Each shows for its own length when they fit there, and when they do not, each still shows for at least a second, or its own length when that is shorter, so the ones that do not fit show over the first lines that stay. *Offset and Speed*, the default, moves every cue as two options say:

- *Subtitle Time Offset* moves every cue by the same number of milliseconds, later for a positive offset and earlier for a negative one.
- *Subtitle Speed Change* stretches or shrinks the whole timeline from the start of the video, for a subtitle timed to a video at another frame rate. The offset then moves the result.

<!-- fold Why does a subtitle drift? -->
A video plays a set number of pictures, called frames, each second. Films are usually 23.976 or 24 frames a second, and European television is 25. A release made for one rate and played at another runs about 4% faster or slower, so its subtitle drifts a little further out with every minute. A subtitle that is early or late by the same amount throughout needs only an offset. One that is right at the start and wrong at the end needs a speed.
<!-- /fold -->

A cue that the change would end before the video starts is removed, and an SRT file then numbers its cues from 1 again. A cue that would start before the video and end after it starts at zero.

## How it works

<!-- task:summary e4fe9391 -->

A run you start on a library or a folder looks in the library database for its files, so a file copied in since the last scan is found only by a run that reads the disk: one that names the file, one that a trigger or an API call starts, or one with *File List Source* set to *Disk*. A folder outside every library, and a library whose first scan has not finished, is read from the disk.

1. It takes each SRT, WebVTT, ASS, and SSA file of the run, or each such file beside a video the run names.
2. It reads the options. With an offset of 0 and the speed at *No Change*, the file is skipped with "No timing change" before it is read.
3. It reads the file and changes every cue time. A file with no cue time in it is skipped with "No cue timing".
4. It refuses a change that would keep less than half the cues of a file of more than 10 cues, or none of them, because an offset in the wrong direction does that. The file is left as it was.
5. It writes the file in place. A file it cannot read or write fails with the system's reason and stays as it was, and the run goes on with the next.

An ASS or SSA file stores times in hundredths of a second, so its cues move by the offset rounded to 10 milliseconds. The task monitor's line says "Synced" and the change, such as "Synced: Later by 1.5 s", with a row that counts the cues it moved and one for the cues it removed.

A synced subtitle waits on {page:NewSubtitles} until you mark it as checked, also when you synced it in *Edit Subtitles*, because a sync can be the first of several fixes a subtitle needs. A subtitle you had already checked waits again with "A task changed the timing of this subtitle since you checked it."

### Undo

With *Finished Output* at *Always Wait*, the retimed subtitle waits in [Staged Files](/manual/tasks/staged-files) and the original stays in place and in use. *Accept* writes it over the original, and *Reject* moves it to the trash, so nothing has changed. At *Wait When Unsure*, a subtitle synced *Against the Audio* waits there only when the match is weak, which the *Sync to Audio* step of *Edit Subtitles* calls *Fairly sure*: the lines fit the place Tabularr found less than 5 times better than anywhere else. Its row says how much better they fit. Every other retimed subtitle takes the original's place at once.

*Open in Edit Subtitles*, in the *Outputs* of the row in [Staged Files](/manual/tasks/staged-files#adjust-a-tasks-output), opens [Edit Subtitles](/manual/media-table/edit-subtitles) on the original, on the step the run used, *Basic Sync* or *Sync to Audio*, with the options of the run, so you can change an option and apply it again. The new subtitle takes the place of the one that waits in *Staged Files*.

Unless *Finished Output* is *Always Wait*, the task copies the original subtitle to [the trash](/manual/tasks/trash) before it writes, and [File History](/manual/tasks/file-history) records the edit as the next version of the subtitle. *Restore* there puts the original back while the trash keeps the copy.

## What it needs

<!-- task:needs e4fe9391 -->

It needs no outside tool, because the timing changes in Tabularr.

## Options

<!-- task:options e4fe9391 -->

### Which speed to pick

Each speed names the frame rate the subtitle was timed for, then the video's. A subtitle made for a 25 fps release, played with a 23.976 fps one, needs *25 to 23.976*: it shows each line later the further the video plays. Line up the first spoken line with *Subtitle Time Offset*, then check one near the end. If the end is still off, the frame rates differ.

*Custom* multiplies every time by *Custom Speed Factor*, so 1.0427 makes the subtitle 4.27% longer. The factor is used only with the *Custom* speed.

## What it skips

<!-- task:skips e4fe9391 -->

A skipped file is left byte for byte as it was.

A subtitle with a second name on disk, such as a file Sonarr hard-linked from its downloads, follows *Hard-Linked Files* on {page:Settings.Tasks}. At the default, *Edit a Copy*, the task gives the subtitle its own copy before it writes, so the other name keeps the original. *Skip* leaves the file with "The hard-linked file was skipped, because Hard-Linked Files is set to Skip", and the next run tries it again. *Edit in Place* changes both names. With *Finished Output* at *Always Wait*, accepting the staged file replaces the subtitle and leaves the other name as it was.

## What overrides it

<!-- task:overrides e4fe9391 -->

*Skip Processed Files* starts off, because a file synced once can need another offset. *Skip Files in Use* starts on, because a player reading the subtitle would see it change.

## Pitfalls and quirks

### A second run moves the file again

The task does not remember what it did, so running it twice with an offset of 1,000 milliseconds moves the cues by 2 seconds. Check the file in [Edit Subtitles](/manual/media-table/edit-subtitles) before running it again.

### The first lines disappear

An offset earlier than the first cue removes it. A credit line at the start, such as "Synced by", often goes this way, which is usually what you want. In a file of more than 10 cues, a change that would remove more than half of them is refused, and the file stays as it was.

## Examples

### Two seconds late

`Show - S01E01.en.srt` shows every line 2 seconds after it is spoken:

```srt
1
00:00:03,000 --> 00:00:05,500
Where were you?

2
00:00:06,000 --> 00:00:08,000
Out.
```

With *Subtitle Time Offset* at -2000, it becomes

```srt
1
00:00:01,000 --> 00:00:03,500
Where were you?

2
00:00:04,000 --> 00:00:06,000
Out.
```

### A PAL subtitle on a film release

A subtitle timed for a 25 fps release has a cue at 1:00:00 that a 23.976 fps release speaks at 1:02:33. With *Subtitle Speed Change* at *25 to 23.976*, every time is multiplied by 1.0427, so the cue at `01:00:00,000` moves to `01:02:33,750`, and one at `00:00:10,000` moves to `00:00:10,427`.
