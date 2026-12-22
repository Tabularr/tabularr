---
title: Fix Embedded Subtitles
description: Fix Embedded Subtitles repairs the timing, line breaks, and placement of the SRT tracks inside an MKV or MP4, and puts each track back where it was with its name, language, and flags.
order: 2
covers:
  - task:2b024fe0
  - src/Tasks/User/Subtitles/FixEmbeddedSubtitles.php
  - src/Tasks/User/Subtitles/SubtitleFixReport.php
  - src/MediaProcessing/Subtitles/Fixing/EmbeddedSubtitleFixer.php
  - src/MediaProcessing/Subtitles/Fixing/FixPreview.php
  - src/MediaProcessing/Subtitles/Embedding/Rewrite
  - src/Tasks/SubtitleApply/VideoSubtitlePlanAdmission.php
  - src/Tasks/SubtitleApply/SkipsFilesOffThePlan.php
  - src/Tasks/SubtitleApply/SkipsMovedPlanTracks.php
  - src/Tasks/TrackSelection/SubtitleTrackSelection.php
help:
  - task:2b024fe0
---

## When to use it

Reach for it when a video carries its subtitles inside, and they blink past too fast, overlap, or run off the screen. It fixes each SRT track with the same steps and options as {task:dca621c0}, whose page explains every step, and writes the tracks back into the video in one pass.

## What it does

A release often carries its subtitles as tracks inside the MKV or MP4, and a player reads them from there before any file beside the video. Those tracks have the same flaws as a subtitle file: cues too short to read, cues that overlap, and rows too long for the screen.

For each SRT track, the task:

1. Takes the track out of the video.
2. Fixes it.
3. Puts it back in its own position, with its own name and language and its default and forced flags.

A track the fix does not change stays as it was, and when no track changes, the video is not rewritten. An empty track, such as a forced track that holds no cue, stays as it was too, and in the task monitor its tag is on a line of its own, *Empty*, so the row says why the track was left. A track that the video says holds subtitles, but from which Tabularr read nothing, is not empty: the read lost what the track holds, so the video fails with "Tabularr read nothing from the subtitle track, although the video says the track holds ..." and the track number, and the video is left as it is.

## How it works

<!-- task:summary 2b024fe0 -->

1. It looks in the library database for videos with an SRT track, which in an MP4 is a timed text track, and the run's file filters narrow that list. A video the scan has not read yet is missed, unless the run reads the disk: a run a trigger or an API call starts, or one with *File List Source* set to *Disk*.
2. It reads the video's subtitle tracks and keeps the SRT tracks the *Tracks* options select. A Matroska file is read with mkvmerge. An MP4 is read from FFprobe's subtitle streams, with the track names from the stored media information.
3. It extracts each selected track to a working copy, with mkvextract for Matroska and FFmpeg for MP4.
4. It fixes each track as the Fix step of *Edit Subtitles* previews it, with this task's options, so the track it writes is the *After* text the preview shows. A change you left out there with *Undo* is not made, and a cue you edited with its pencil keeps your text. The track's language tag decides whether *Subtitle Cleaning* cleans it, and its text, or its tag where the text is too short to tell, decides which language's OCR repairs run, as a file's text and name do for {task:dca621c0}.
5. A track whose cues all stay as they were is kept as it is and listed under *No fix needed*, with its reason on hover. A track the fix would leave with no cue at all, or with less than half of more than 10 cues, is kept as it is too and listed under *Would lose too many cues*, with the number of cues it would keep on hover. A track of one cue, such as a forced track of one sign, is fixed like any other.
6. In an MP4, it checks that no two cues of a fixed track overlap. [MP4 shows one cue at a time](#mp4-shows-one-cue-at-a-time) says why.
7. It writes every fixed track back in one pass: mkvmerge for Matroska, which copies every other track as it is and keeps each track's ID, or FFmpeg for MP4. It then checks that the new video holds the same tracks in the same positions with the same properties, its chapters and attachments included, before it goes further. A Matroska file with a track mkvmerge cannot read, such as a DVB subtitle track without its headers, is read with FFprobe and written with FFmpeg, which copies that track too and gives the tracks new IDs, and the check also compares its tags. When FFmpeg would lose any of them, the run changes nothing and says what would be lost.
8. It keeps the original video and installs the new one in its place, or holds it in *Staged Files*.

The task monitor's line says "Fixed 2 subtitles", with a tag for each fixed track such as "Track 3, eng, SRT", a *No fix needed* tag for each track that needs no fix, an *Empty* tag for each empty track, and a *Would lose too many cues* tag for each track the fix would take too much from. When no track of the video changed, the line gives the one reason the tracks share, such as "2 subtitles need no fix". Where the tracks were left for different reasons, it counts both, such as "3 subtitles were left as they were, for 2 different reasons", and ends with "and some need a look" when the fix would take too many cues out of one of them. Such a video is listed as *Blocked*.

### Undo

With *Finished Output* at *Always Wait*, the new video waits in [Staged Files](/manual/tasks/staged-files), and the original stays in place and in use. *Accept* installs it, and *Reject* moves it to the trash, so nothing has changed. At *Wait When Unsure*, with *Subtitle Cleaning* on, a new video waits there only when the cleaner removed a cue whose score is exactly the *Removal Score Threshold*, as [Clean Embedded Subtitles](/manual/subtitle-tasks/clean-embedded-subtitles) holds such a cue, and its row names the cue by its time, its track, and its words. Every other new video is installed at once.

*Open in Edit Subtitles*, in the *Outputs* of the row in [Staged Files](/manual/tasks/staged-files#adjust-a-tasks-output), opens [Edit Subtitles](/manual/media-table/edit-subtitles) on the original, on the *Fix* step with the options of the run, so you can change an option or undo a change to one cue and apply it again. The new video takes the place of the one that waits in *Staged Files*.

Unless *Finished Output* is *Always Wait*, the original video moves to [the trash](/manual/tasks/trash) and the new one takes its path. [File History](/manual/tasks/file-history) records the new video as the next version, and *Restore* there, or *Restore Original* in the run's task monitor, puts the original back while the trash keeps it. The trash holds a whole copy of the video for each fixed file, so a run over a season takes as much room in the trash as the season.

With {setting:tasks.version_tag.enabled} on {page:Settings.FileNaming}, the new video's name carries a version tag, such as `[TBv1]`. The run option of the same name decides it for one run.

## What it needs

<!-- task:needs 2b024fe0 -->

It needs mkvmerge and mkvextract for a Matroska file, FFmpeg and FFprobe for a Matroska file with a track mkvmerge cannot read, and FFmpeg for an MP4. Each video needs only the tools of its own container, so a video whose tool cannot run is skipped with a reason that names the tool, such as "mkvmerge is not installed, or not on this machine's PATH", and the run goes on. A run in which every video needs a tool that cannot run stops before its first video and names the tool. {page:Settings.Tools} shows where Tabularr finds each tool.

It needs the media information of each video, which a library scan reads, both to find the video and, for an MP4, to read its tracks.

## Options

<!-- task:options 2b024fe0 -->

Every option under *Mode*, *Cleaning*, *Merging*, *Wrapping*, *Splitting*, *Placement*, *Reading Speed*, *Timing*, and *Text Rewrites* is the option of the same name in {task:dca621c0}, with the same default, and the three presets are the same three. Its [Options](/manual/subtitle-tasks/fix-subtitle-files#options) section explains the presets and how the switches combine.

### Tracks

*Required Track Roles*, *Excluded Track Roles*, and *Required Track Positions* choose which SRT tracks of a video are fixed. Left blank, every SRT track is. A role is what a track is for, such as forced or for the hearing impaired, and a position counts the video's subtitle tracks from 1. A track the choices leave out stays as it is, and the task monitor's details say why each was left out. *Excluded Track Roles* and *Required Track Positions* sit under *Advanced*.

### Remove MP4 Cue Overlaps

The option sits under *Advanced* and is on by default. An MP4 timed text track shows one cue at a time, so a cue that starts before the previous one ends is lost. When the option is on, the fix ends with a step that shortens or merges each overlap. When it is off, a video whose fixed track would still have overlapping cues fails, and the video stays as it was. A Matroska track shows overlapping cues together, so the option does nothing there.

## What it skips

<!-- task:skips 2b024fe0 -->

A MOV video with a track in a language that QuickTime's own list of languages does not hold, such as Filipino, is skipped with that reason in a dry run and in a real run, because the rewritten video would lose the language. Run {task:4c0462e8} on it first.

The run starts with *Skip Files in Use* on for this task, because it rewrites a whole video, which fails while a player or an encoder holds it.

A track outside *Subtitle Languages to Clean* is not skipped. Only its cleaning is, and the fix still runs.

## What overrides it

<!-- task:overrides 2b024fe0 -->

*Skip Processed Files* starts off for it, so a video whose subtitles were replaced after the last run is fixed again, and a video already fixed normally comes out the same and is left with *1 subtitle needs no fix* or its count.

## Pitfalls and quirks

### Media information older than the file skips an MP4

An MP4's tracks are numbered from FFprobe's subtitle streams and named from the stored media information. When the file changed after that information was read, as a share can show for a minute after a write, the video is skipped with "The stored media information is older than the file", because the stored tracks may not be the file's. A later run reads it again.

### The quirks of the fix apply here

Every step is the same as in {task:dca621c0}, and so are its [pitfalls](/manual/subtitle-tasks/fix-subtitle-files#pitfalls-and-quirks). In particular, a track gets the OCR repairs of the language its text reads as, whatever its tag says, a track too short to tell whose tag names no language gets none, and a fix that keeps less than half the cues of a track of more than 10 is refused.

### MP4 shows one cue at a time

Steps such as *Move SDH to Top*, *Separate SDH Cues*, and *Separate Lyrics* give a sound description or lyrics a cue of their own beside the dialogue, at the same time. A Matroska track shows both. An MP4 shows only one, so *Remove MP4 Cue Overlaps* merges them back into one cue at the end of the fix. *Safe Text Normalization* turns the removal off, so with that preset an MP4 whose subtitles overlap fails rather than lose a cue.

### Only SRT tracks are fixed

An ASS, PGS, or VobSub track is never touched, and a video with no SRT track among its subtitles is left with *No subtitle track matches the Tracks options*. {task:5ae46524} turns an ASS track into SRT first.

### The whole video is written again

Changing one track means writing the whole video: the task needs room for a second copy of the video while it works, and the original then takes the same room in the trash. The tracks other than the fixed subtitles are copied as they are, never encoded again.

### An MP4's chapters are written again

FFmpeg writes the chapter track of an MP4 again from its chapter list, so the chapter names and times stay while the track's own bytes may differ.

## Examples

### A Matroska file with two English tracks

`Show - S01E01.mkv` holds a full English SRT track and a forced English SRT track of one cue. With the defaults, the full track is fixed as in [the first example of Fix Subtitle Files](/manual/subtitle-tasks/fix-subtitle-files#standard-fix), and the forced track stays as it is, because *Extend Short Cues* is off, as in [its forced subtitle example](/manual/subtitle-tasks/fix-subtitle-files#a-forced-subtitle-of-one-sign). The task monitor's line says "Fixed 1 subtitle", with a *Fixed* tag for the full track. With *Extend Short Cues* on, the forced track's cue lasts a second as well, and the line says "Fixed 2 subtitles".

### Advanced One-Line Reshape in an MP4

The sound description of [the last example of Fix Subtitle Files](/manual/subtitle-tasks/fix-subtitle-files#standard-fix-against-advanced-one-line-reshape) moves to a cue of its own at the top of the screen. In a Matroska track the result stays so. In an MP4, *Remove MP4 Cue Overlaps* merges the two cues that share their times back into one cue with two rows, and the move to the top is undone:

```srt
1
00:00:01,000 --> 00:00:03,000
Where are you going?

2
00:00:04,000 --> 00:00:05,000
[DOOR SLAMS]
Get back here!

3
00:00:05,000 --> 00:00:05,675
No.

4
00:00:05,700 --> 00:00:06,700
Not now.
```
